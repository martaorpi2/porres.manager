<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class SupplierInvoiceListColumnsTest extends TestCase
{
    public function test_the_invoice_list_hides_the_days_column(): void
    {
        $user = User::query()->get()->first(fn (User $candidate) => $candidate->canManageSupplierInvoices());
        $this->assertNotNull($user);

        $list = $this->actingAs($user, 'backpack')->get('/admin/supplier-invoice');
        $list->assertOk();
        $list->assertSee('Saldo factura');
        $list->assertDontSee('>Días</', false);
    }
}
