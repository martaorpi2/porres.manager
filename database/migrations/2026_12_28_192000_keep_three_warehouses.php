<?php

use App\Models\Location;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $warehouses = [
            Location::WAREHOUSE_GENERAL => 'Depósito de material de oficina y limpieza',
            Location::WAREHOUSE_HEALTH => 'Depósito de material médico y reactivos',
            Location::WAREHOUSE_MAINTENANCE => 'Depósito de herramientas y repuestos',
        ];

        foreach ($warehouses as $name => $description) {
            $existing = DB::table('locations')->where('name', $name)->first();
            if ($existing) {
                DB::table('locations')->where('id', $existing->id)->update([
                    'description' => $existing->description ?: $description,
                    'updated_at' => now(),
                ]);
                continue;
            }

            DB::table('locations')->insert([
                'name' => $name,
                'description' => $description,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $generalId = (int) DB::table('locations')->where('name', Location::WAREHOUSE_GENERAL)->value('id');
        $extraIds = DB::table('locations')
            ->whereNotIn('name', Location::warehouseNames())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($generalId <= 0 || $extraIds === []) {
            return;
        }

        if (Schema::hasTable('stock_levels')) {
            $extraStocks = DB::table('stock_levels')->whereIn('location_id', $extraIds)->get();
            foreach ($extraStocks as $stock) {
                $target = DB::table('stock_levels')
                    ->where('product_id', $stock->product_id)
                    ->where('location_id', $generalId)
                    ->first();

                if ($target) {
                    DB::table('stock_levels')->where('id', $target->id)->update([
                        'quantity' => (float) $target->quantity + (float) $stock->quantity,
                        'updated_at' => now(),
                    ]);
                    DB::table('stock_levels')->where('id', $stock->id)->delete();
                } else {
                    DB::table('stock_levels')->where('id', $stock->id)->update([
                        'location_id' => $generalId,
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        if (Schema::hasTable('inventory_movements')) {
            DB::table('inventory_movements')
                ->whereIn('location_id', $extraIds)
                ->update(['location_id' => $generalId]);
        }

        DB::table('locations')->whereIn('id', $extraIds)->delete();
    }

    public function down(): void
    {
        if (! DB::table('locations')->where('name', 'Informática')->exists()) {
            DB::table('locations')->insert([
                'name' => 'Informática',
                'description' => 'Depósito de equipos informáticos',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
};
