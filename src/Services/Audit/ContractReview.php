<?php

// /var/www/seat/vendor/akinams053/seat-audit-monitor/src/Services/Audit/ContractReview.php

namespace Seat\SeatAuditMonitor\Services\Audit;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Seat\SeatAuditMonitor\Enums\AuditType;

/**
 * 两类审计的复查线索分别保存。记录待查、解除待查、写快照和推进主游标必须共用一笔事务。
 * 只查询 SeAT 已同步的数据，不在审计流程中派发 ESI 请求。
 */
final class ContractReview
{
    private const TABLE = 'seat_audit_pending_contracts';
    private const SETTLE_MINUTES = 2;

    private static function pending(AuditType $scanner): Builder
    {
        return DB::table(self::TABLE)->where('scanner', $scanner->value);
    }

    /** 页面只提示已完成但仍等明细的数量，正常待成交合同不属于同步异常。 */
    public static function waitingItems(AuditType $scanner): int
    {
        return self::pending($scanner)->where('reason', 'items')->count();
    }

    /**
     * 以主键向前遍历旧线索，各批独立提交。仍缺明细的行不会在同一轮反复读取。
     * 状态没有变化的未完成合同只做索引关联，避免重复加载整份合同和快照。
     *
     * @return array<int, int>
     */
    public static function nextIds(AuditType $scanner, int $afterId, int $limit): array
    {
        return DB::table(self::TABLE . ' as p')
            ->leftJoin('contract_details as d', 'd.contract_id', '=', 'p.contract_id')
            ->where('p.scanner', $scanner->value)
            ->where('p.contract_id', '>', $afterId)
            ->where(function (Builder $query): void {
                $query->whereNull('d.contract_id')
                    ->orWhereNotIn('d.status', ['outstanding', 'in_progress', 'finished_issuer', 'finished_contractor']);
            })
            ->orderBy('p.contract_id')
            ->limit($limit)
            ->pluck('p.contract_id')->all();
    }

    /**
     * @param array<int, object> $contracts 本批所有来源（含暂不可审计的合同）
     * @return array<int, object> 可进入各自审计规则的已完成合同
     */
    public static function ready(?AuditType $scanner, array $contracts, array $reviewIds = []): array
    {
        $completed = [];
        $waiting = [];
        foreach ($contracts as $contract) {
            $id = (int) $contract->contract_id;
            if ($contract->status === 'finished' && $contract->date_completed !== null) {
                $completed[$id] = $contract;
            } elseif (in_array($contract->status, [
                'outstanding', 'in_progress', 'finished_issuer', 'finished_contractor', 'finished',
            ], true)) {
                // 映射 firstOrCreate 后很可能不再更新；已关联但尚未完成的合同需按 ID 复查。
                $waiting[$id] = 'status';
            }
        }

        // 按全部物品判断是否已同步，不能只看命中监控清单的行。EveAPI 逐行写入，最近两分钟
        // 有新行时延后取快照，降低读取半批数据的概率；宿主没有预期行数，不能证明绝对完整。
        $latest = $completed === [] ? [] : DB::table('contract_items')
            ->whereIn('contract_id', array_keys($completed))
            ->selectRaw('contract_id, MAX(created_at) AS last_item_at')
            ->groupBy('contract_id')
            ->pluck('last_item_at', 'contract_id')->all();
        $cutoff = now()->subMinutes(self::SETTLE_MINUTES)->toDateTimeString();
        foreach ($completed as $id => $contract) {
            $hasRows = array_key_exists($id, $latest);
            // 零体积不派发 Items；没有物品也应允许其参加成员低价判定。
            if ((! $hasRows && $contract->volume > 0) || ($latest[$id] ?? '') >= $cutoff) {
                $waiting[$id] = 'items';
                unset($completed[$id]);
            }
        }

        // --since 仅作独立回扫，既不创建线索，也不消费常规扫描的线索。
        if ($scanner === null) {
            return array_values($completed);
        }

        $rows = [];
        foreach ($waiting as $id => $reason) {
            $rows[] = ['scanner' => $scanner->value, 'contract_id' => $id, 'reason' => $reason];
        }
        if ($rows !== []) {
            DB::table(self::TABLE)->upsert($rows, ['scanner', 'contract_id'], ['reason']);
        }
        // 只移除本批已就绪或取消、删除等终态的线索。业务写入异常时一起回滚。
        // 只有复查批次需要解绑旧线索；增量批次不对每个新合同执行无效删除。
        $resolved = array_diff($reviewIds, array_keys($waiting));
        if ($resolved !== []) {
            self::pending($scanner)->whereIn('contract_id', $resolved)->delete();
        }

        return array_values($completed);
    }
}
