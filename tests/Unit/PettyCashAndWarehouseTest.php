<?php

namespace Tests\Unit;

use App\Models\AccountingAccount;
use App\Models\Location;
use App\Models\ResponsibilityArea;
use Tests\TestCase;

class PettyCashAndWarehouseTest extends TestCase
{
    public function test_only_compras_and_admin_petty_cash_are_selectable(): void
    {
        $options = AccountingAccount::pettyCashOptions();
        $labels = implode("\n", $options);

        $this->assertCount(2, $options);
        $this->assertStringContainsString('FONDO FIJO AREA ADMIN', $labels);
        $this->assertStringContainsString('FONDO FIJO AREA COMPRAS', $labels);
        $this->assertStringNotContainsString('CAJA', $labels);

        $admin = AccountingAccount::query()->where('name', 'like', '%FONDO FIJO%ADMIN%')->first();
        $compras = AccountingAccount::query()->where('name', 'like', '%FONDO FIJO%COMPRA%')->first();
        $caja = AccountingAccount::query()->where('name', 'like', '%CAJA%')->first();

        $this->assertTrue(AccountingAccount::isPettyCashAccount($admin));
        $this->assertTrue(AccountingAccount::isPettyCashAccount($compras));
        $this->assertFalse(AccountingAccount::isPettyCashAccount($caja));
        $this->assertSame(
            'Solo se permiten los fondos fijos de Compras y de Administración.',
            AccountingAccount::pettyCashNameError('FONDO FIJO OTRO')
        );
        $this->assertSame('Ya existe el fondo fijo de Compras.', AccountingAccount::pettyCashNameError('FONDO FIJO COMPRAS EXTRA'));
    }

    public function test_only_three_warehouses_are_canonical(): void
    {
        $this->assertSame(
            ['Insumos Generales', 'Insumos de Salud', 'Informática'],
            Location::warehouseNames()
        );
        $this->assertSame('Informática', Location::locationNameForArea('Informática'));
        $this->assertSame('Insumos de Salud', Location::locationNameForArea('Salud'));
        $this->assertSame('Insumos Generales', Location::locationNameForArea('Insumos Generales'));

        $names = Location::warehouses()->pluck('name')->sort()->values()->all();
        $this->assertSame(['Informática', 'Insumos Generales', 'Insumos de Salud'], $names);
        $this->assertFalse(Location::query()->where('name', 'Mantenimiento')->exists());
    }

    public function test_responsibility_areas_match_the_three_warehouses(): void
    {
        $this->assertSame(Location::warehouseNames(), ResponsibilityArea::canonicalNames());

        $names = ResponsibilityArea::query()->orderBy('name')->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Insumos Generales', 'Insumos de Salud', 'Informática'], $names);
        $this->assertFalse(ResponsibilityArea::query()->whereIn('name', ['Mantenimiento', 'Salud'])->exists());

        $it = ResponsibilityArea::query()->where('name', 'Informática')->first();
        $this->assertNotNull($it);
        $this->assertSame('I', $it->purchaseOrderLetter());

        $health = ResponsibilityArea::query()->where('name', 'Insumos de Salud')->first();
        $this->assertNotNull($health);
        $this->assertSame('S', $health->purchaseOrderLetter());
    }
}
