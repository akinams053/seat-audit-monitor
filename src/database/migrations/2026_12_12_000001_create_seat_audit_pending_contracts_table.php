<?php

// /var/www/seat/vendor/akinams053/seat-audit-monitor/src/database/migrations/2026_12_12_000001_create_seat_audit_pending_contracts_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('seat_audit_pending_contracts', function (Blueprint $table): void {
            // 两条审计路径可独立处理同一合同。只持久化复查线索，不复制物品、金额或成员数据。
            $table->string('scanner', 32);
            $table->unsignedBigInteger('contract_id');
            $table->string('reason', 16);
            $table->primary(['scanner', 'contract_id']);
        });
    }

    public function down(): void
    {
        // 有待复查线索时拒绝丢弃，代码回退可以保留此表。
        if (\Illuminate\Support\Facades\DB::table('seat_audit_pending_contracts')->exists()) {
            throw new RuntimeException('合同待复查表非空，不能直接回退该迁移。');
        }

        Schema::drop('seat_audit_pending_contracts');
    }
};
