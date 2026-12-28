<?php

use App\Models\Location;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->replaceName(
            'locations',
            'Mantenimiento',
            Location::WAREHOUSE_IT,
            'Depósito de equipos informáticos'
        );
        $this->replaceName(
            'responsibility_areas',
            'Mantenimiento',
            'Informática',
            'Responsable de equipos de cómputo, software y sistemas informáticos'
        );
    }

    public function down(): void
    {
        $this->replaceName(
            'locations',
            Location::WAREHOUSE_IT,
            'Mantenimiento',
            'Depósito de herramientas y repuestos'
        );
        $this->replaceName(
            'responsibility_areas',
            'Informática',
            'Mantenimiento',
            'Responsable de herramientas, repuestos y materiales de mantenimiento'
        );
    }

    private function replaceName(string $table, string $from, string $to, string $description): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $source = DB::table($table)->where('name', $from)->first();
        $target = DB::table($table)->where('name', $to)->first();

        if ($source && ! $target) {
            DB::table($table)->where('id', $source->id)->update([
                'name' => $to,
                'description' => $description,
                'updated_at' => now(),
            ]);

            return;
        }

        if (! $target) {
            $row = [
                'name' => $to,
                'description' => $description,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($table === 'responsibility_areas') {
                $userId = (int) (DB::table('responsibility_areas')->whereNotNull('responsible_user_id')->value('responsible_user_id')
                    ?: DB::table('users')->orderBy('id')->value('id'));
                if ($userId <= 0) {
                    return;
                }
                $row['responsible_user_id'] = $userId;
                $row['is_active'] = true;
            }
            DB::table($table)->insert($row);
            $target = DB::table($table)->where('name', $to)->first();
        }

        if ($source && $target && (int) $source->id !== (int) $target->id) {
            $this->reassign((int) $source->id, (int) $target->id, $table);
            DB::table($table)->where('id', $source->id)->delete();
        }
    }

    private function reassign(int $fromId, int $toId, string $table): void
    {
        if ($table === 'locations') {
            if (Schema::hasTable('stock_levels')) {
                $stocks = DB::table('stock_levels')->where('location_id', $fromId)->get();
                foreach ($stocks as $stock) {
                    $existing = DB::table('stock_levels')
                        ->where('product_id', $stock->product_id)
                        ->where('location_id', $toId)
                        ->first();
                    if ($existing) {
                        DB::table('stock_levels')->where('id', $existing->id)->update([
                            'quantity' => (float) $existing->quantity + (float) $stock->quantity,
                            'updated_at' => now(),
                        ]);
                        DB::table('stock_levels')->where('id', $stock->id)->delete();
                    } else {
                        DB::table('stock_levels')->where('id', $stock->id)->update([
                            'location_id' => $toId,
                            'updated_at' => now(),
                        ]);
                    }
                }
            }
            if (Schema::hasTable('inventory_movements')) {
                DB::table('inventory_movements')->where('location_id', $fromId)->update(['location_id' => $toId]);
            }

            return;
        }

        if (Schema::hasTable('purchase_requests')) {
            DB::table('purchase_requests')->where('responsibility_area_id', $fromId)->update([
                'responsibility_area_id' => $toId,
            ]);
        }
        if (Schema::hasTable('general_requests')) {
            DB::table('general_requests')->where('area_id', $fromId)->update([
                'area_id' => $toId,
            ]);
        }
    }
};
