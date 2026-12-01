<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingEntry;
use App\Models\Input;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderDetail;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SuppliersHeading;
use App\Models\User;
use App\Services\SupplierInvoiceAccounting;
use Tests\TestCase;

class SupplierInvoiceEntryTest extends TestCase
{
    public function test_an_invoice_lists_only_that_suppliers_orders_and_posts_the_entry(): void
    {
        $user = User::query()->get()->first(fn (User $candidate) => $candidate->canManageSupplierInvoices());
        $this->assertNotNull($user);

        $suffix = substr(uniqid(), -8);
        $heading = SuppliersHeading::query()->first() ?: SuppliersHeading::query()->create([
            'name' => 'Rubro prueba '.$suffix,
        ]);
        $createdHeading = $heading->wasRecentlyCreated;
        $input = Input::query()->create([
            'name' => 'Insumo prueba '.$suffix,
            'unit' => 'unidad',
            'price' => 10,
        ]);
        $expense = AccountingAccount::query()->create([
            'code' => '5199'.$suffix,
            'name' => 'Gasto prueba '.$suffix,
            'is_active' => true,
            'is_grouping' => false,
            'account_type' => 'gasto',
            'balance_nature' => 'deudor',
        ]);
        $otherExpense = AccountingAccount::query()->create([
            'code' => '5198'.$suffix,
            'name' => 'Otra imputación '.$suffix,
            'is_active' => true,
            'is_grouping' => false,
            'account_type' => 'gasto',
            'balance_nature' => 'deudor',
        ]);
        $payablesExisted = app(SupplierInvoiceAccounting::class)->payablesAccount();
        $createdPayables = null;
        if (! $payablesExisted) {
            $createdPayables = AccountingAccount::query()->create([
                'code' => '2119'.$suffix,
                'name' => 'PROVEEDORES A PAGAR',
                'is_active' => true,
                'is_grouping' => false,
                'account_type' => 'pasivo',
                'balance_nature' => 'acreedor',
            ]);
        }

        $supplier = Supplier::query()->create([
            'company_name' => 'Proveedor prueba '.$suffix,
            'cuit' => '30'.$suffix.'1',
            'supplier_heading_id' => $heading->id,
            'accounting_account_id' => $expense->id,
        ]);
        $other = Supplier::query()->create([
            'company_name' => 'Otro proveedor '.$suffix,
            'cuit' => '30'.$suffix.'2',
            'supplier_heading_id' => $heading->id,
        ]);
        $ownOrder = PurchaseOrder::query()->create([
            'number' => 'OC-PROPIA-'.$suffix,
            'date' => '2099-06-01',
            'status' => 'Pendiente',
            'supplier_id' => $supplier->id,
            'authorizing_user_id' => $user->id,
        ]);
        PurchaseOrderDetail::query()->create([
            'purchase_order_id' => $ownOrder->id,
            'supplier_id' => $supplier->id,
            'input_id' => $input->id,
            'quantity' => 2,
            'unit_price' => 150.25,
        ]);
        $foreignOrder = PurchaseOrder::query()->create([
            'number' => 'OC-AJENA-'.$suffix,
            'date' => '2099-06-01',
            'status' => 'Pendiente',
            'supplier_id' => $other->id,
            'authorizing_user_id' => $user->id,
        ]);
        $invoice = null;
        $entry = null;

        try {
            $this->assertSame(300.50, $ownOrder->fresh()->amountForSupplier($supplier->id));

            $create = $this->actingAs($user, 'backpack')->get('/admin/supplier-invoice/create');
            $create->assertOk();
            $create->assertDontSee('OC-AJENA-'.$suffix);
            $create->assertDontSee('OC-PROPIA-'.$suffix);
            $create->assertSee('supplier-invoice\/ordenes', false);

            $filtered = $this->actingAs($user, 'backpack')
                ->get('/admin/supplier-invoice/create?supplier_id='.$supplier->id);
            $filtered->assertOk();
            $filtered->assertSee('OC-PROPIA-'.$suffix);
            $filtered->assertDontSee('OC-AJENA-'.$suffix);
            $filtered->assertSee('300,50', false);

            $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
            $orders = $this->actingAs($user, 'backpack')
                ->getJson('/admin/supplier-invoice/ordenes?supplier_id='.$supplier->id);
            $orders->assertOk();
            $numbers = collect($orders->json('orders'))->pluck('number');
            $this->assertTrue($numbers->contains('OC-PROPIA-'.$suffix));
            $this->assertFalse($numbers->contains('OC-AJENA-'.$suffix));
            $own = collect($orders->json('orders'))->firstWhere('number', 'OC-PROPIA-'.$suffix);
            $this->assertSame('300.50', $own['amount']);

            $invoice = SupplierInvoice::query()->create([
                'supplier_id' => $supplier->id,
                'purchase_order_id' => $ownOrder->id,
                'accounting_account_id' => $expense->id,
                'invoice_number' => 'A-'.$suffix,
                'invoice_date' => '2099-06-15',
                'total_amount' => 300.50,
                'currency_code' => 'ARS',
            ]);

            $page = $this->actingAs($user, 'backpack')
                ->get('/admin/supplier-invoice/'.$invoice->id.'/asiento');
            $page->assertOk();
            $page->assertSee('Asiento de la factura A-'.$suffix);
            $page->assertSee('name="edited" value="0"', false);
            $page->assertSee('>Guardar<', false);
            $page->assertSee('id="edit-entry"', false);
            $page->assertSee('Agregar imputación');
            $payables = app(SupplierInvoiceAccounting::class)->payablesAccount();
            $this->assertNotNull($payables);
            $page->assertSee($payables->identifying_label);
            $page->assertSee($expense->identifying_label);

            $saved = $this->actingAs($user, 'backpack')
                ->post('/admin/supplier-invoice/'.$invoice->id.'/asiento', [
                    'edited' => '0',
                    'lines' => [
                        ['accounting_account_id' => $expense->id, 'debit' => '300,50', 'credit' => '0'],
                        ['accounting_account_id' => $payables->id, 'debit' => '0', 'credit' => '300,50'],
                    ],
                ]);
            $entry = AccountingEntry::query()
                ->where('source_type', $invoice->getMorphClass())
                ->where('source_id', $invoice->id)
                ->first();
            $this->assertNotNull($entry);
            $saved->assertRedirect('/admin/supplier-invoice/'.$invoice->id.'/show');
            $this->assertSame(AccountingEntry::KIND_SUPPLIER_INVOICE, $entry->kind);
            $this->assertContains(AccountingEntry::KIND_SUPPLIER_INVOICE, AccountingEntry::bookKinds());
            $this->assertFalse($entry->manually_adjusted);
            $this->assertSame('2099-06-15', $entry->date->toDateString());
            $this->assertCount(2, $entry->lines);
            $this->assertSame($expense->id, (int) $entry->lines[0]->accounting_account_id);
            $this->assertSame('300.50', number_format((float) $entry->lines[0]->debit, 2, '.', ''));
            $this->assertSame($payables->id, (int) $entry->lines[1]->accounting_account_id);
            $this->assertSame('300.50', number_format((float) $entry->lines[1]->credit, 2, '.', ''));

            $edited = $this->actingAs($user, 'backpack')
                ->post('/admin/supplier-invoice/'.$invoice->id.'/asiento', [
                    'edited' => '1',
                    'lines' => [
                        ['accounting_account_id' => $expense->id, 'debit' => '200,50', 'credit' => '0'],
                        ['accounting_account_id' => $otherExpense->id, 'debit' => '100,00', 'credit' => '0'],
                        ['accounting_account_id' => $payables->id, 'debit' => '0', 'credit' => '300,50'],
                    ],
                ]);
            $edited->assertRedirect('/admin/supplier-invoice/'.$invoice->id.'/show');
            $entry->refresh();
            $this->assertTrue($entry->manually_adjusted);
            $this->assertCount(3, $entry->lines);
            $this->assertSame('200.50', number_format((float) $entry->lines[0]->debit, 2, '.', ''));
            $this->assertSame('100.00', number_format((float) $entry->lines[1]->debit, 2, '.', ''));
            $this->assertSame('300.50', number_format((float) $entry->lines[2]->credit, 2, '.', ''));
        } finally {
            if ($entry) {
                $entry->lines()->delete();
                $entry->delete();
            }
            if ($invoice) {
                $invoice->delete();
            }
            PurchaseOrderDetail::query()->whereIn('purchase_order_id', [$ownOrder->id, $foreignOrder->id])->delete();
            $ownOrder->delete();
            $foreignOrder->delete();
            $supplier->delete();
            $other->delete();
            $input->delete();
            $otherExpense->delete();
            $expense->delete();
            if ($createdPayables) {
                $createdPayables->delete();
            }
            if ($createdHeading) {
                $heading->delete();
            }
        }
    }
}
