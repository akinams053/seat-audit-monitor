<?php

// /var/www/seat/vendor/akinams053/seat-audit-monitor/src/Services/Audit/ItemNames.php

namespace Seat\SeatAuditMonitor\Services\Audit;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 在展示层按 type_id 解析名称。翻译表是可选的本地数据来源，不加载 Fitting 的任何类。
 * 服务按请求使用，避免在长驻进程中把某位用户的语言或字典可用状态留给其他请求。
 */
final class ItemNames
{
    private const DICTIONARY = 'crypta_tech_seat_translations';
    private ?bool $available = null;

    private function hasDictionary(): bool
    {
        return $this->available ??= Schema::hasColumns(self::DICTIONARY, ['source', 'source_id', 'locale', 'name']);
    }

    private function chinese(): bool
    {
        return in_array(strtolower(str_replace('_', '-', app()->getLocale())), ['zh', 'zh-cn', 'zh-hans', 'zh-hans-cn'], true);
    }

    /** 唯一键 (source, source_id, locale) 使关联不会改变分页行数。列名只来自内部调用。 */
    private function joinChinese(Builder $query, string $column): void
    {
        $query->leftJoin(self::DICTIONARY . ' as audit_zh', function ($join) use ($column): void {
            $join->on('audit_zh.source_id', '=', $column)
                ->where('audit_zh.source', 'invTypes')
                ->where('audit_zh.locale', 'zh-CN');
        });
    }

    /** 老版记录和监控名单有英文快照，仅追加展示列，绝不回写原文。 */
    public function withSnapshotName(Builder $query, string $table): void
    {
        if ($this->chinese() && $this->hasDictionary()) {
            $this->joinChinese($query, $table . '.type_id');
            $query->selectRaw("COALESCE(NULLIF(TRIM(audit_zh.name), ''), {$table}.item_name) AS display_item_name");
        } else {
            $query->addSelect($table . '.item_name as display_item_name');
        }
    }

    /** 成员合同没有名称快照，批量从当前 SDE 取英文兜底；导出按块调用。 */
    public function resolve(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $items = DB::table('invTypes as it')->whereIn('it.typeID', $ids)->select('it.typeID');
        if ($this->chinese() && $this->hasDictionary()) {
            $this->joinChinese($items, 'it.typeID');
            $items->selectRaw("COALESCE(NULLIF(TRIM(audit_zh.name), ''), it.typeName) AS label");
        } else {
            $items->addSelect('it.typeName as label');
        }

        return $items->pluck('label', 'typeID')->all();
    }

    /** 允许任意界面语言按中英文匹配。关键字通过参数绑定，不能变成 SQL 标识符。 */
    private function matchNames(Builder $query, string $like): void
    {
        $translated = $this->hasDictionary();
        if ($translated) {
            $this->joinChinese($query, 'it.typeID');
        }
        $query->where(function (Builder $names) use ($like, $translated): void {
            $names->where('it.typeName', 'like', $like);
            if ($translated) {
                $names->orWhere('audit_zh.name', 'like', $like);
            }
        });
    }

    /** 调用方已将所有关键词字段放在同一组 OR 中，白名单、日期和权限条件仍在外层。 */
    public function matchSnapshot(Builder $keywords, string $like): void
    {
        $keywords->orWhere('seat_audit_violations.item_name', 'like', $like)
            ->orWhereExists(function (Builder $items) use ($like): void {
                $items->selectRaw('1')->from('invTypes as it')
                    ->whereColumn('it.typeID', 'seat_audit_violations.type_id');
                $this->matchNames($items, $like);
            });
    }

    /** 只查历史快照中的物品，不用当前合同明细替代；EXISTS 避免同一合同多个匹配导致重复行。 */
    public function matchContract(Builder $keywords, string $like): void
    {
        $keywords->orWhereExists(function (Builder $items) use ($like): void {
            $items->selectRaw('1')->fromRaw(<<<'SQL'
JSON_TABLE(IF(JSON_VALID(seat_audit_violations.details), seat_audit_violations.details, '{}'),
    '$.items[*]' COLUMNS (type_id BIGINT PATH '$.type_id' NULL ON EMPTY NULL ON ERROR)) AS snapshot_items
SQL)
                ->join('invTypes as it', 'it.typeID', '=', 'snapshot_items.type_id');
            $this->matchNames($items, $like);
        });
    }

    /** 按名称添加物品时提供明确的 ID，避免中英文重名误选。 */
    public function suggestions(string $term): array
    {
        $items = DB::table('invTypes as it')->select('it.typeID', 'it.typeName')->where('it.typeID', '>', 0);
        $this->matchNames($items, '%' . $term . '%');
        if ($this->hasDictionary()) {
            $items->addSelect('audit_zh.name as chinese');
        }

        return $items->orderByDesc('it.published')->orderBy('it.typeName')->orderBy('it.typeID')->limit(20)->get()->all();
    }
}
