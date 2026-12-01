<?php

namespace Tests\Feature;

use App\Models\PaymentOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SuppliersHeading;
use App\Models\User;
use App\Services\SupplierInvoiceAccounting;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Tests\TestCase;

class PaymentOrderImputationTest extends TestCase
{
    public function test_a_payment_order_requires_an_invoice_and_imputes_payables(): void
    {
        $user = User::query()->get()->first(fn (User $candidate) => $candidate->canCreatePaymentOrder());
        $this->assertNotNull($user);

        $payables = app(SupplierInvoiceAccounting::class)->payablesAccount();
        $this->assertNotNull($payables);

        $suffix = substr(uniqid(), -8);
        $heading = SuppliersHeading::query()->first() ?: SuppliersHeading::query()->create([
            'name' => 'Rubro prueba '.$suffix,
        ]);
        $createdHeading = $heading->wasRecentlyCreated;
        $supplier = Supplier::query()->create([
            'company_name' => 'Proveedor op '.$suffix,
            'cuit' => '27'.$suffix.'1',
            'supplier_heading_id' => $heading->id,
        ]);
        $invoice = SupplierInvoice::query()->create([
            'supplier_id' => $supplier->id,
            'invoice_number' => 'FAC-'.$suffix,
            'invoice_date' => '2099-06-15',
            'total_amount' => 150,
            'currency_code' => 'ARS',
        ]);
        $paymentOrder = null;

        try {
            $this->withoutMiddleware(ValidateCsrfToken::class);

            $page = $this->actingAs($user, 'backpack')
                ->get('/admin/payment-order/create?supplier_id='.$supplier->id.'&supplier_invoice_id='.$invoice->id);
            $page->assertOk();
            $page->assertSee($payables->identifying_label);
            $page->assertSee('FAC-'.$suffix);
            $page->assertSee('value="'.$payables->id.'" selected', false);
            $page->assertSee('Sin una factura cargada no se puede generar la orden de pago.');

            $blocked = $this->actingAs($user, 'backpack')->post('/admin/payment-order', $this->payload($user, $supplier, null));
            $blocked->assertSessionHasErrors('supplier_invoice_id');

            $saved = $this->actingAs($user, 'backpack')->post('/admin/payment-order', $this->payload($user, $supplier, $invoice->id));
            $saved->assertSessionDoesntHaveErrors();
            $paymentOrder = PaymentOrder::query()->where('supplier_invoice_id', $invoice->id)->first();
            $this->assertNotNull($paymentOrder);
            $this->assertSame($payables->id, (int) $paymentOrder->imputation_account_id);
            $this->assertSame('factura', $paymentOrder->support_document_kind);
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

    /**
     * @return array<string, mixed>
     */
    private function payload(User $user, Supplier $supplier, ?int $invoiceId): array
    {
        return [
            'payment_number' => 'OP-TEST',
            'date' => '2099-06-20',
            'billing_kind' => 'normal',
            'support_document_kind' => 'factura',
            'supplier_invoice_id' => $invoiceId,
            'supplier_id' => $supplier->id,
            'total_amount' => '150.00',
            'status' => 'Pendiente',
            'payment_method' => PaymentOrder::METHOD_TRANSFER,
            'authorizing_user_id' => $user->id,
            'currency_code' => 'ARS',
        ];
    }
}
