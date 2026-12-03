<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\PaymentOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SuppliersHeading;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Tests\TestCase;

class PaymentOrderChecksTest extends TestCase
{
    public function test_checks_must_cover_the_payment_before_the_order_can_continue(): void
    {
        $user = User::query()->get()->first(fn (User $candidate) => $candidate->canCreatePaymentOrder());
        $this->assertNotNull($user);
        $bankId = array_key_first(AccountingAccount::bankOptions());
        $this->assertNotNull($bankId);

        $suffix = substr(uniqid(), -8);
        $heading = SuppliersHeading::query()->first() ?: SuppliersHeading::query()->create([
            'name' => 'Rubro cheques '.$suffix,
        ]);
        $createdHeading = $heading->wasRecentlyCreated;
        $supplier = Supplier::query()->create([
            'company_name' => 'Proveedor cheques '.$suffix,
            'cuit' => '24'.$suffix.'1',
            'supplier_heading_id' => $heading->id,
        ]);
        $invoice = SupplierInvoice::query()->create([
            'supplier_id' => $supplier->id,
            'invoice_number' => 'CH-'.$suffix,
            'invoice_date' => '2099-06-15',
            'total_amount' => 150,
            'currency_code' => 'ARS',
        ]);
        $paymentOrder = null;

        try {
            $this->withoutMiddleware(ValidateCsrfToken::class);
            $page = $this->actingAs($user, 'backpack')->get('/admin/payment-order/create?supplier_id='.$supplier->id);
            $page->assertOk();
            $page->assertSee('Cheques');
            $page->assertSee('Cargar cheque');
            $page->assertSee('Nº de cheque');

            $base = [
                'payment_number' => 'OP-TEST',
                'date' => '2099-06-20',
                'billing_kind' => 'normal',
                'support_document_kind' => 'factura',
                'supplier_invoice_id' => $invoice->id,
                'supplier_id' => $supplier->id,
                'total_amount' => '150.00',
                'status' => 'Pendiente',
                'payment_method' => PaymentOrder::METHOD_CHECK,
                'funds_account_id' => $bankId,
                'authorizing_user_id' => $user->id,
                'currency_code' => 'ARS',
            ];

            $missing = $this->actingAs($user, 'backpack')->post('/admin/payment-order', $base);
            $missing->assertSessionHasErrors('checks');

            $short = $base;
            $short['checks'] = [
                ['number' => '1001', 'payment_date' => '2099-07-01', 'amount' => '40.00'],
            ];
            $blocked = $this->actingAs($user, 'backpack')->post('/admin/payment-order', $short);
            $blocked->assertSessionHasErrors('checks');
            $this->assertNull(PaymentOrder::query()->where('supplier_invoice_id', $invoice->id)->first());

            $complete = $base;
            $complete['checks'] = [
                ['number' => '1001', 'payment_date' => '2099-07-01', 'amount' => '40.00'],
                ['number' => '1002', 'payment_date' => '2099-08-01', 'amount' => '110.00'],
            ];
            $saved = $this->actingAs($user, 'backpack')->post('/admin/payment-order', $complete);
            $saved->assertSessionDoesntHaveErrors();
            $paymentOrder = PaymentOrder::query()->where('supplier_invoice_id', $invoice->id)->first();
            $this->assertNotNull($paymentOrder);
            $this->assertSame(PaymentOrder::METHOD_CHECK, $paymentOrder->payment_method);
            $this->assertCount(2, $paymentOrder->checks);
            $this->assertSame('1001', $paymentOrder->checks[0]->number);
            $this->assertSame('110.00', number_format((float) $paymentOrder->checks[1]->amount, 2, '.', ''));
        } finally {
            if ($paymentOrder) {
                $paymentOrder->delete();
            }
            $invoice->delete();
            $supplier->delete();
            if ($createdHeading) {
                $heading->delete();
            }
        }
    }
}
