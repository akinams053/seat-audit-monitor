<?php

// /var/www/seat/vendor/akinams053/seat-audit-monitor/src/Jobs/AuditDonationsJob.php
// 扫描固定军团 98588384 成员与外部方之间的 ISK 捐赠，并以原子 cursor 保证增量处理

namespace Seat\SeatAuditMonitor\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Seat\SeatAuditMonitor\Enums\AuditType;
use Seat\SeatAuditMonitor\Models\AuditCorporation;
use Seat\SeatAuditMonitor\Models\AuditCursor;
use Seat\SeatAuditMonitor\Repositories\CursorRepository;
use Seat\SeatAuditMonitor\Services\Audit\DonationCursorPosition;
use Seat\SeatAuditMonitor\Services\Audit\DonationJournalBatch;
use Seat\SeatAuditMonitor\Services\Audit\DonationJournalScanner;
use Seat\SeatAuditMonitor\Services\Audit\ScanProgressStore;
use Seat\SeatAuditMonitor\Services\Audit\ViolationWriter;

class AuditDonationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * 当前成员审查仅针对一个明确的 EVE 军团；该值不能替换为 seat_audit_corporations 的自增主键。
     */
    private const AUDIT_CORPORATION_ID = AuditCorporation::TARGET_CORPORATION_ID;

    // release() 也会增加 attempts，不能把正常分页当成一次失败。Laravel 在首次入队时
    // 固化 retryUntil；Redis 释放原载荷时保留截止时间。真实异常仍然单独限次。
    // 单批若仍触及宿主硬超时，应立即报告真实超时；管理员可从上次提交处恢复，
    // 避免卡在 Redis reserved 队列中等待 retry_after。普通异常最多允许两次。
    public bool $failOnTimeout = true;
    public int $maxExceptions = 2;
    public int $backoff = 10;

    private const WINDOW_MINUTES = 60;

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(self::WINDOW_MINUTES);
    }

    /**
     * 网页提交与 CLI 共用的启动锁。网页用随机进度 UUID 标识锁的所有者，跨进程安全释放。
     * 锁比队列截止时间多留五分钟；即使进程崩溃也会自动失效。数据幂等由数据库独立保证。
     */
    public static function scanLock(?string $owner = null): Lock
    {
        return Cache::lock(
            'seat-audit:donations:active:' . self::AUDIT_CORPORATION_ID,
            (self::WINDOW_MINUTES + 5) * 60,
            $owner,
        );
    }

    public function __construct(
        private readonly ?string $scanToken = null,
    ) {
    }

    public function handle(
        DonationJournalScanner $donationJournalScanner,
        CursorRepository $cursorRepository,
        ScanProgressStore $scanProgressStore,
        ViolationWriter $violationWriter,
    ): void {
        // CLI 由命令持锁，同步消费到末尾。Web 仅在成功、跳过或最终失败时释放启动锁，
        // 普通分批让出 worker 或异常等待重试时均保留所有权。
        $this->scan($donationJournalScanner, $cursorRepository, $scanProgressStore, $violationWriter);
        if ($this->scanToken !== null && ! $this->job?->isReleased()) {
            self::scanLock($this->scanToken)->release();
        }
    }

    private function scan(
        DonationJournalScanner $donationJournalScanner,
        CursorRepository $cursorRepository,
        ScanProgressStore $scanProgressStore,
        ViolationWriter $violationWriter,
    ): void {
        $scanProgressStore->markRunning($this->scanToken);

        $auditCorporation = AuditCorporation::query()
            ->where('corporation_id', self::AUDIT_CORPORATION_ID)
            ->first();

        // 启用与 audit_from 都由部署时人工确认；未满足前安全 no-op，绝不创建 cursor 或写入违规。
        if ($auditCorporation === null
            || ! $auditCorporation->enabled
            || ! $auditCorporation->audit_donations
            || $auditCorporation->audit_from === null) {
            // 浏览器只接收稳定原因码；完整上下文仍保留在服务器日志中，避免运行配置细节通过状态 API 泄露。
            $scanProgressStore->markSkipped($this->scanToken, match (true) {
                $auditCorporation === null => 'audit_corporation_not_configured',
                ! $auditCorporation->enabled => 'audit_disabled',
                ! $auditCorporation->audit_donations => 'audit_type_disabled',
                default => 'audit_from_missing',
            });
            Log::warning('[seat-audit:donations] 跳过扫描：98588384 未配置、未启用、未开启捐赠审计或缺少 audit_from。');

            return;
        }

        $auditFrom = CarbonImmutable::parse($auditCorporation->audit_from);
        $memberIds = $this->idSet(
            DB::table('corporation_members')
                ->where('corporation_id', self::AUDIT_CORPORATION_ID)
                ->pluck('character_id')
                ->all()
        );

        // 空名册更可能表示 SeAT 成员同步失败。此时推进 cursor 会永久跳过真实成员事件，必须停止。
        if ($memberIds === []) {
            $scanProgressStore->markSkipped($this->scanToken, 'member_roster_empty');
            Log::warning('[seat-audit:donations] 跳过扫描：98588384 当前成员名册为空，未推进 cursor。');

            return;
        }

        $characterWhitelistIds = $this->idSet(
            DB::table('seat_audit_whitelist')->pluck('character_id')->all()
        );
        $corporationWhitelistIds = $this->idSet(
            DB::table('seat_audit_corporation_whitelist')->pluck('corporation_id')->all()
        );
        $async = $this->job !== null && ! ($this->job instanceof SyncJob);
        // 只在首次入队或首次尝试未能提交时记录启动时间，正常续页不改写本轮起点。
        $started = false;
        $firstAttempt = ! $async || $this->attempts() === 1;

        while (true) {
            /** @var array{batch: DonationJournalBatch, inserted: int}|null $batchResult */
            $batchResult = DB::transaction(function () use (
                $donationJournalScanner,
                $cursorRepository,
                $violationWriter,
                $memberIds,
                $auditFrom,
                $characterWhitelistIds,
                $corporationWhitelistIds,
                $firstAttempt,
                &$started,
            ): ?array {
                $cursor = $cursorRepository->lockOrCreateForUpdate(
                    AuditType::IskDonations->value,
                    self::AUDIT_CORPORATION_ID,
                );

                if (! $started && ($firstAttempt || $cursor->last_started_at === null
                    || ($cursor->last_succeeded_at !== null && $cursor->last_started_at <= $cursor->last_succeeded_at))) {
                    $cursorRepository->markStarted($cursor);
                    $started = true;
                }

                $batch = $donationJournalScanner->nextBatch(
                    memberIds: $memberIds,
                    auditFrom: $auditFrom,
                    characterWhitelistIds: $characterWhitelistIds,
                    corporationWhitelistIds: $corporationWhitelistIds,
                    afterPosition: $this->donationCursorPosition($cursor),
                );

                if ($batch === null) {
                    $cursorRepository->markSucceeded($cursor);

                    return null;
                }

                // insertOrIgnore() 与 advance() 必须处在同一事务：无候选/无效来源也会推进，
                // 任一异常则两项操作同时回滚，下次重试仍从同一安全位置开始。
                $writeResult = $violationWriter->insertOrIgnore($batch->violations);
                $cursorRepository->advance(
                    $cursor,
                    CarbonImmutable::parse($batch->lastSourcePosition->occurredAt),
                    $batch->lastSourcePosition->characterId,
                    $this->positiveInteger($batch->lastSourcePosition->canonicalDonationId, 'canonical donation ID'),
                );

                return [
                    'batch'    => $batch,
                    'inserted' => $writeResult->inserted,
                ];
            });

            if ($batchResult === null) {
                break;
            }

            // 仅在来源写入与 cursor 推进均提交后更新体验层 Cache，避免回滚批次被误报为已处理。
            $batch = $batchResult['batch'];
            $scanProgressStore->recordBatch($this->scanToken, $batchResult['inserted']);

            if ($batch->invalidReasons !== []) {
                Log::warning('[seat-audit:donations] 已跳过无法安全规范的捐赠来源。', [
                    'source_rows' => $batch->sourceRows,
                    'invalid'     => $batch->invalidReasons,
                ]);
            }

            // 只在事务已提交且进度已累计后让出 worker。下一次从数据库读取三段游标；
            // 本批零命中、镜像合并后不足 500 组都不能当作结束，必须读到空批才算成功。
            if ($async) {
                $this->release(1);

                return;
            }
        }

        $scanProgressStore->markSucceeded($this->scanToken);
    }

    /**
     * 队列重试全部耗尽时才会触发；不能在 handle() 内捕获后提前标失败，否则可重试异常会误导页面。
     */
    public function failed(\Throwable $exception): void
    {
        if ($this->scanToken === null) {
            return;
        }

        try {
            Log::error('[seat-audit:donations] 扫描最终失败，重启后将从已提交的位置继续。', [
                'exception_class' => $exception::class,
            ]);
            app(ScanProgressStore::class)->markFailed($this->scanToken);
        } finally {
            self::scanLock($this->scanToken)->release();
        }
    }

    /**
     * 将已锁定 cursor 还原为 donation scanner 的复合位置；半缺失 cursor 是数据损坏，不能降级为首扫。
     */
    private function donationCursorPosition(AuditCursor $cursor): ?DonationCursorPosition
    {
        if ($cursor->cursor_at === null) {
            return null;
        }

        if ((int) $cursor->cursor_id <= 0 || (int) $cursor->cursor_sub_id <= 0) {
            throw new RuntimeException('ISK donation cursor 数据不完整，已拒绝扫描以避免重复或漏审。');
        }

        return new DonationCursorPosition(
            occurredAt: CarbonImmutable::parse($cursor->cursor_at)->toDateTimeString(),
            characterId: (int) $cursor->cursor_id,
            canonicalDonationId: (string) $cursor->cursor_sub_id,
        );
    }

    /**
     * 将数据库 ID 列表转为严格正整数集合，便于成员 XOR 和白名单 O(1) 查询。
     *
     * @param array<int, int|string|null> $ids
     * @return array<int, true>
     */
    private function idSet(array $ids): array
    {
        $idSet = [];

        foreach ($ids as $id) {
            $normalized = trim((string) ($id ?? ''));
            if (preg_match('/^[1-9][0-9]*$/', $normalized) === 1) {
                $idSet[(int) $normalized] = true;
            }
        }

        return $idSet;
    }

    private function positiveInteger(string $value, string $field): int
    {
        if (preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
            throw new RuntimeException($field . ' 不是正整数。');
        }

        $integer = (int) $value;
        if ($integer <= 0 || (string) $integer !== $value) {
            throw new RuntimeException($field . ' 超出当前 PHP 整数范围。');
        }

        return $integer;
    }
}
