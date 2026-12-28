<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('purchase_requests', 'purchase_modality')) {
            Schema::table('purchase_requests', function (Blueprint $table) {
                $table->enum('purchase_modality', ['normal', 'internet'])
                    ->default('normal')
                    ->after('purchase_type')
                    ->comment('Modalidad: normal o por internet');
            });
        }

        DB::table('purchase_requests')
            ->where('purchase_type', 'internet')
            ->update(['purchase_modality' => 'internet']);

        $internetRows = DB::table('purchase_requests')
            ->where('purchase_type', 'internet')
            ->get(['id', 'status', 'total_amount', 'is_direct_purchase', 'direct_purchase_authorized_by']);

        foreach ($internetRows as $row) {
            $type = 'normal';
            if ($row->is_direct_purchase && $row->direct_purchase_authorized_by) {
                $type = 'directa';
            } elseif (
                (string) $row->status === 'Completada'
                && (float) $row->total_amount > 0
                && (float) $row->total_amount <= 60000
            ) {
                $type = 'rapida';
            }

            DB::table('purchase_requests')->where('id', $row->id)->update([
                'purchase_type' => $type,
            ]);
        }

        DB::statement("ALTER TABLE purchase_requests MODIFY COLUMN purchase_type ENUM('normal', 'rapida', 'directa') DEFAULT 'normal' COMMENT 'Tipo de compra: normal, rápida o directa'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE purchase_requests MODIFY COLUMN purchase_type ENUM('normal', 'rapida', 'directa', 'internet') DEFAULT 'normal' COMMENT 'Tipo de compra: normal, rápida, directa o internet (ej. Mercado Libre)'");

        DB::table('purchase_requests')
            ->where('purchase_modality', 'internet')
            ->update(['purchase_type' => 'internet']);

        if (Schema::hasColumn('purchase_requests', 'purchase_modality')) {
            Schema::table('purchase_requests', function (Blueprint $table) {
                $table->dropColumn('purchase_modality');
            });
        }
    }
};
