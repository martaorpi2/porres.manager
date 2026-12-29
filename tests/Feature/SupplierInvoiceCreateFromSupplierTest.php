<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\SuppliersHeading;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SupplierInvoiceCreateFromSupplierTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_filtered_invoice_list_keeps_the_supplier_on_the_create_link(): void
    {
        $user = $this->invoiceManager();
        $supplier = $this->makeSupplier();

        $list = $this->actingAs($user, 'backpack')->get('/admin/supplier-invoice?supplier_id='.$supplier->id);
        $list->assertOk();
        $list->assertSee('/admin/supplier-invoice/create?supplier_id='.$supplier->id, false);
    }

    public function test_the_unfiltered_invoice_list_keeps_the_plain_create_link(): void
    {
        $user = $this->invoiceManager();

        $plainList = $this->actingAs($user, 'backpack')->get('/admin/supplier-invoice');
        $plainList->assertOk();
        $plainList->assertSee('/admin/supplier-invoice/create"', false);
        $plainList->assertDontSee('/admin/supplier-invoice/create?supplier_id=', false);
    }

    public function test_the_create_form_preselects_the_supplier_from_the_url(): void
    {
        $user = $this->invoiceManager();
        $supplier = $this->makeSupplier();

        $create = $this->actingAs($user, 'backpack')
            ->get('/admin/supplier-invoice/create?supplier_id='.$supplier->id);
        $create->assertOk();
        $create->assertSee('value="'.$supplier->id.'" selected', false);
        $create->assertSee($supplier->company_name);
    }

    private function invoiceManager(): User
    {
        $user = User::query()->get()->first(fn (User $candidate) => $candidate->canManageSupplierInvoices());
        $this->assertNotNull($user);

        return $user;
    }

    private function makeSupplier(): Supplier
    {
        $headingId = SuppliersHeading::query()->value('id');
        $this->assertNotNull($headingId);

        $suffix = uniqid();

        return Supplier::query()->create([
            'company_name' => 'Proveedor factura '.$suffix,
            'cuit' => '30'.$suffix,
            'supplier_heading_id' => $headingId,
        ]);
    }
}
