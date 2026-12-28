<?php

use App\Models\ResponsibilityArea;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $fallbackUserId = (int) (DB::table('responsibility_areas')->whereNotNull('responsible_user_id')->value('responsible_user_id')
            ?: DB::table('users')->orderBy('id')->value('id'));

        $definitions = [
            ResponsibilityArea::canonicalNames()[0] => 'Responsable de material de oficina, limpieza y suministros generales',
            ResponsibilityArea::canonicalNames()[1] => 'Responsable de material médico, reactivos y equipos de laboratorio',
            ResponsibilityArea::canonicalNames()[2] => 'Responsable de herramientas, repuestos y materiales de mantenimiento',
        ];

        $salud = DB::table('responsibility_areas')->where('name', 'Salud')->first();
        $saludWarehouse = DB::table('responsibility_areas')->where('name', 'Insumos de Salud')->first();
        if ($salud && ! $saludWarehouse) {
            DB::table('responsibility_areas')->where('id', $salud->id)->update([
                'name' => 'Insumos de Salud',
                'updated_at' => now(),
            ]);
        } elseif ($salud && $saludWarehouse) {
            $this->reassignArea((int) $salud->id, (int) $saludWarehouse->id);
            DB::table('responsibility_areas')->where('id', $salud->id)->delete();
        }

        foreach ($definitions as $name => $description) {
            $existing = DB::table('responsibility_areas')->where('name', $name)->first();
            if ($existing) {
                DB::table('responsibility_areas')->where('id', $existing->id)->update([
                    'description' => $existing->description ?: $description,
                    'is_active' => true,
                    'updated_at' => now(),
                ]);
                continue;
            }

            if ($fallbackUserId <= 0) {
                continue;
            }

            DB::table('responsibility_areas')->insert([
                'name' => $name,
                'description' => $description,
                'responsible_user_id' => $fallbackUserId,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $generalId = (int) DB::table('responsibility_areas')->where('name', 'Insumos Generales')->value('id');
        $extraIds = DB::table('responsibility_areas')
            ->whereNotIn('name', ResponsibilityArea::canonicalNames())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($generalId > 0) {
            foreach ($extraIds as $extraId) {
                $this->reassignArea($extraId, $generalId);
            }
        }

        if ($extraIds !== []) {
            DB::table('responsibility_areas')->whereIn('id', $extraIds)->delete();
        }
    }

    public function down(): void
    {
        if (! DB::table('responsibility_areas')->where('name', 'Salud')->exists()) {
            DB::table('responsibility_areas')->where('name', 'Insumos de Salud')->update([
                'name' => 'Salud',
                'updated_at' => now(),
            ]);
        }

        if (! DB::table('responsibility_areas')->where('name', 'Informática')->exists()) {
            $userId = (int) (DB::table('responsibility_areas')->whereNotNull('responsible_user_id')->value('responsible_user_id')
                ?: DB::table('users')->orderBy('id')->value('id'));
            if ($userId > 0) {
                DB::table('responsibility_areas')->insert([
                    'name' => 'Informática',
                    'description' => 'Responsable de equipos de cómputo, software y sistemas informáticos',
                    'responsible_user_id' => $userId,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function reassignArea(int $fromId, int $toId): void
    {
        DB::table('purchase_requests')->where('responsibility_area_id', $fromId)->update([
            'responsibility_area_id' => $toId,
        ]);
        DB::table('general_requests')->where('area_id', $fromId)->update([
            'area_id' => $toId,
        ]);
    }
};
