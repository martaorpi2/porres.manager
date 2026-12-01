<?php

namespace Tests\Unit;

use App\Models\AccountingAccount;
use App\Models\User;
use Tests\TestCase;

class PaymentOrderBanksTest extends TestCase
{
    public function test_the_payment_order_lists_chart_banks_and_defaults_santander(): void
    {
        $banks = AccountingAccount::bankOptions();
        $labels = implode("\n", $banks);

        $this->assertStringContainsString('BANCO S. RIO', $labels);
        $this->assertStringContainsString('BANCO BSE', $labels);
        $this->assertStringContainsString('BANCO BBVA FRANCES', $labels);
        $this->assertStringNotContainsString('DESCUBIERTO', $labels);
        $this->assertStringNotContainsString('TARJETA CRED SANTANDER', $labels);
        $this->assertStringNotContainsString('CAJA CHICA', $labels);

        $suffix = substr(uniqid(), -8);
        $santander = AccountingAccount::query()->create([
            'code' => '111029'.$suffix,
            'name' => 'BANCO SANTANDER '.$suffix,
            'is_active' => true,
            'is_grouping' => false,
            'account_type' => 'activo',
            'balance_nature' => 'deudor',
        ]);

        try {
            $this->assertSame($santander->id, AccountingAccount::defaultBankAccountId());

            $user = User::query()->get()->first(fn (User $candidate) => $candidate->canCreatePaymentOrder());
            $this->assertNotNull($user);
            $page = $this->actingAs($user, 'backpack')->get('/admin/payment-order/create');
            $page->assertOk();
            $page->assertSee('Banco');
            $page->assertSee('Transferencia bancaria');
            $page->assertSee('Fondo fijo');
            $page->assertSee('FONDO FIJO AREA ADMIN');
            $page->assertSee('FONDO FIJO AREA COMPRAS');
            $page->assertSee('BANCO S. RIO');
            $page->assertSee('BANCO SANTANDER '.$suffix);
            $page->assertSee('value="'.$santander->id.'" selected', false);
            $adminId = AccountingAccount::defaultPettyCashAccountId();
            $this->assertNotNull($adminId);
            $this->assertStringContainsString('ADMIN', AccountingAccount::query()->find($adminId)->name);
        } finally {
            $santander->delete();
        }
    }
}
