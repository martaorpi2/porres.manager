<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Tests\TestCase;

class PettyCashAndWarehousePagesTest extends TestCase
{
    public function test_location_list_shows_only_the_three_warehouses(): void
    {
        $user = $this->adminUser();
        $page = $this->actingAs($user, 'backpack')->get('/admin/location');
        $page->assertOk();
        $page->assertDontSee('/admin/location/create');

        $this->withoutMiddleware(ValidateCsrfToken::class);
        $list = $this->actingAs($user, 'backpack')->post('/admin/location/search', [
            'start' => 0,
            'length' => 10,
        ]);
        $list->assertOk();
        $rows = json_encode($list->json('data'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Insumos Generales', $rows);
        $this->assertStringContainsString('Insumos de Salud', $rows);
        $this->assertStringContainsString('Informática', $rows);
        $this->assertStringNotContainsString('Mantenimiento', $rows);
    }

    public function test_stock_list_filter_shows_only_the_three_warehouses(): void
    {
        $page = $this->actingAs($this->adminUser(), 'backpack')->get('/admin/stock-level');
        $page->assertOk();
        $page->assertSee('Insumos Generales');
        $page->assertSee('Insumos de Salud');
        $page->assertSee('Informática');
        $page->assertDontSee('Mantenimiento');
    }

    public function test_stock_create_offers_only_the_three_warehouses(): void
    {
        $page = $this->actingAs($this->adminUser(), 'backpack')->get('/admin/stock-level/create');
        $page->assertOk();
        $page->assertSee('Insumos Generales');
        $page->assertSee('Insumos de Salud');
        $page->assertSee('Informática');
        $page->assertDontSee('Mantenimiento');
    }

    public function test_payment_order_create_offers_only_the_two_petty_cash_funds(): void
    {
        $user = User::query()->get()->first(fn (User $candidate) => $candidate->canCreatePaymentOrder());
        $this->assertNotNull($user);

        $page = $this->actingAs($user, 'backpack')->get('/admin/payment-order/create');
        $page->assertOk();
        $page->assertSee('FONDO FIJO AREA ADMIN');
        $page->assertSee('FONDO FIJO AREA COMPRAS');
        $page->assertDontSee('FONDO FIJO OTRO');
    }

    public function test_responsibility_area_list_shows_only_the_three_areas(): void
    {
        $user = $this->adminUser();
        $page = $this->actingAs($user, 'backpack')->get('/admin/responsibility-area');
        $page->assertOk();
        $page->assertDontSee('/admin/responsibility-area/create');

        $this->withoutMiddleware(ValidateCsrfToken::class);
        $list = $this->actingAs($user, 'backpack')->post('/admin/responsibility-area/search', [
            'start' => 0,
            'length' => 10,
        ]);
        $list->assertOk();
        $rows = json_encode($list->json('data'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Insumos Generales', $rows);
        $this->assertStringContainsString('Insumos de Salud', $rows);
        $this->assertStringContainsString('Informática', $rows);
        $this->assertStringNotContainsString('Mantenimiento', $rows);
        $this->assertStringNotContainsString('"Salud"', $rows);
    }

    public function test_purchase_request_create_offers_only_the_three_areas(): void
    {
        $page = $this->actingAs($this->adminUser(), 'backpack')->get('/admin/purchase-request/create');
        $page->assertOk();
        $page->assertSee('Insumos Generales');
        $page->assertSee('Insumos de Salud');
        $page->assertSee('Informática');
        $page->assertDontSee('Mantenimiento');
    }

    public function test_an_extra_petty_cash_account_cannot_be_created(): void
    {
        $user = User::query()->get()->first(fn (User $candidate) => $candidate->canViewAccounting() && ! $candidate->hasAdministradoraInstitucionRole());
        $this->assertNotNull($user);
        $this->withoutMiddleware(ValidateCsrfToken::class);

        $code = '11101998';
        AccountingAccount::query()->where('code', $code)->delete();

        $response = $this->actingAs($user, 'backpack')->from('/admin/accounting-account')->post('/admin/accounting-account/guardar', [
            'code' => $code,
            'name' => 'FONDO FIJO OTRO',
            'account_type' => 'activo',
            'balance_nature' => 'deudor',
            'is_active' => '1',
            'parent_code' => '11101000',
        ]);

        $response->assertRedirect('/admin/accounting-account');
        $response->assertSessionHasErrors('name');
        $this->assertFalse(AccountingAccount::query()->where('code', $code)->exists());
    }

    private function adminUser(): User
    {
        $user = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'role_admin_sistema'))
            ->first();
        $this->assertNotNull($user);

        return $user;
    }
}
