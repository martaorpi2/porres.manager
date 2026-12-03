<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingEntry;
use App\Models\FundMovement;
use App\Models\PaymentOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SuppliersHeading;
use App\Models\User;
use App\Services\SupplierInvoiceAccounting;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Tests\TestCase;

class InvoiceImmediatePaymentOrderTest extends TestCase
{
    public function test_paying_the_invoice_now_opens_a_payment_order_with_its_data(): void
    {
        $user = User::query()->get()->first(
            fn (User $candidate) => $candidate->canManageSupplierInvoices() && $candidate->canCreatePaymentOrder()
        );
        $this->assertNotNull($user);

        $payables = app(SupplierInvoiceAccounting::class)->payablesAccount();
        $this->assertNotNull($payables);
        $bankId = array_key_first(AccountingAccount::bankOptions());
        $this->assertNotNull($bankId);

        $suffix = substr(uniqid(), -8);
        $heading = SuppliersHeading::query()->first() ?: SuppliersHeading::query()->create([
            'name' => 'Rubro prueba '.$suffix,
        ]);
        $createdHeading = $heading->wasRecentlyCreated;
        $supplier = Supplier::query()->create([
            'company_name' => 'Proveedor contado '.$suffix,
            'cuit' => '23'.$suffix.'1',
            'supplier_heading_id' => $heading->id,
        ]);
        $invoice = null;
        $paymentOrder = null;

        try {
            $this->withoutMiddleware(ValidateCsrfToken::class);

            $page = $this->actingAs($user, 'backpack')->get('/admin/supplier-invoice/create?supplier_id='.$supplier->id);
            $page->assertOk();
            $page->assertSee('En el momento');
            $page->assertSee('Orden de pago');
            $page->assertSee($payables->identifying_label);
            $page->assertSee($supplier->company_name);

            $saved = $this->actingAs($user, 'backpack')->post('/admin/supplier-invoice', [
                'supplier_id' => $supplier->id,
                'invoice_number' => 'FAC-'.$suffix,
                'invoice_date' => '2099-06-15',
                'total_amount' => '150.00',
                'currency_code' => 'ARS',
                'pay_now' => 'en_el_momento',
                'op_payment_method' => PaymentOrder::METHOD_TRANSFER,
                'op_funds_account_id' => $bankId,
            ]);
            $saved->assertSessionDoesntHaveErrors();

            $invoice = SupplierInvoice::query()->where('invoice_number', 'FAC-'.$suffix)->first();
            $this->assertNotNull($invoice);
            $paymentOrder = PaymentOrder::query()->where('supplier_invoice_id', $invoice->id)->first();
            $this->assertNotNull($paymentOrder);
            $this->assertSame($supplier->id, (int) $paymentOrder->supplier_id);
            $this->assertSame('150.00', number_format((float) $paymentOrder->total_amount, 2, '.', ''));
            $this->assertSame($payables->id, (int) $paymentOrder->imputation_account_id);
            $this->assertSame('2099-06-15', $paymentOrder->date?->toDateString());
            $this->assertSame(0.0, $invoice->fresh()->openBalance());

            $entry = $this->actingAs($user, 'backpack')->get('/admin/supplier-invoice/'.$invoice->id.'/asiento');
            $entry->assertOk();
            $entry->assertSee($paymentOrder->payment_number);
            $entry->assertSee('FAC-'.$suffix);
            $entry->assertSee($payables->identifying_label);
            $entry->assertSee('id="pay-edit-entry"', false);
            $entry->assertSee('>Guardar<', false);

            $paymentPage = $this->actingAs($user, 'backpack')->get('/admin/payment-order/'.$paymentOrder->id.'/asiento');
            $paymentPage->assertOk();
            $paymentPage->assertSee('Debe');
            $paymentPage->assertSee($payables->identifying_label);
            $bank = AccountingAccount::query()->find($bankId);
            $paymentPage->assertSee($bank->identifying_label);
            $paymentPage->assertSee('id="pay-edit-entry"', false);

            $posted = $this->actingAs($user, 'backpack')->post('/admin/payment-order/'.$paymentOrder->id.'/asiento', [
                'edited' => '0',
                'lines' => [
                    ['accounting_account_id' => $payables->id, 'debit' => '150,00', 'credit' => '0'],
                    ['accounting_account_id' => $bankId, 'credit' => '150,00', 'debit' => '0'],
                ],
            ]);
            $posted->assertRedirect('/admin/payment-order/'.$paymentOrder->id.'/show');
            $journal = AccountingEntry::query()
                ->where('source_type', $paymentOrder->getMorphClass())
                ->where('source_id', $paymentOrder->id)
                ->where('kind', AccountingEntry::KIND_PAYMENT_ORDER)
                ->first();
            $this->assertNotNull($journal);
            $this->assertContains(AccountingEntry::KIND_PAYMENT_ORDER, AccountingEntry::bookKinds());
            $this->assertSame($payables->id, (int) $journal->lines[0]->accounting_account_id);
            $this->assertSame('150.00', number_format((float) $journal->lines[0]->debit, 2, '.', ''));
            $this->assertSame((int) $bankId, (int) $journal->lines[1]->accounting_account_id);
            $this->assertSame('150.00', number_format((float) $journal->lines[1]->credit, 2, '.', ''));
        } finally {
            if ($paymentOrder) {
                FundMovement::query()->where('payment_order_id', $paymentOrder->id)->delete();
                AccountingEntry::query()
                    ->where('source_type', $paymentOrder->getMorphClass())
                    ->where('source_id', $paymentOrder->id)
                    ->each(function (AccountingEntry $entry) {
                        $entry->lines()->delete();
                        $entry->delete();
                    });
                $paymentOrder->supplierInvoices()->detach();
                $paymentOrder->delete();
            }
            if ($invoice) {
                $invoice->delete();
            }
            $supplier->delete();
            if ($createdHeading) {
                $heading->delete();
            }
        }
    }
}
