<?php

namespace Tests\Feature;

use App\Models\PaymentOrder;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SuppliersHeading;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SupplierAccountTest extends TestCase
{
    use DatabaseTransactions;

    public function test_supplier_account_lists_invoices_and_payments_and_ignores_annulled_orders(): void
    {
        $user = User::query()->get()->first(function (User $candidate) {
            return $candidate->canManageSupplierInvoices()
                && ! $candidate->hasResponsableAreaOrInstituteAuthorityRole();
        });
        $this->assertNotNull($user);

        $headingId = SuppliersHeading::query()->value('id');
        $this->assertNotNull($headingId);

        $suffix = uniqid();
        $supplier = Supplier::query()->create([
            'company_name' => 'Proveedor cuenta '.$suffix,
            'cuit' => '30'.$suffix,
            'supplier_heading_id' => $headingId,
        ]);

        $invoice = SupplierInvoice::query()->create([
            'supplier_id' => $supplier->id,
            'invoice_number' => 'A-'.$suffix,
            'invoice_date' => '2026-03-01',
            'total_amount' => 1000,
            'currency_code' => 'ARS',
        ]);
        SupplierInvoice::query()->create([
            'supplier_id' => $supplier->id,
            'invoice_number' => 'USD-'.$suffix,
            'invoice_date' => '2026-03-02',
            'total_amount' => 50,
            'currency_code' => 'USD',
        ]);

        $applied = PaymentOrder::query()->create([
            'payment_number' => 'OP-CTA-'.$suffix,
            'date' => '2026-03-10',
            'payment_date' => '2026-03-11',
            'total_amount' => 400,
            'status' => 'Ejecutada',
            'billing_kind' => 'normal',
            'currency_code' => 'ARS',
            'supplier_id' => $supplier->id,
            'authorizing_user_id' => $user->id,
        ]);
        $applied->supplierInvoices()->attach($invoice->id, [
            'amount_applied' => 400,
            'imputed_at' => '2026-03-11',
        ]);

        PaymentOrder::query()->create([
            'payment_number' => 'OP-ANT-'.$suffix,
            'date' => '2026-03-12',
            'total_amount' => 250,
            'status' => 'Pendiente',
            'billing_kind' => 'anticipo',
            'currency_code' => 'ARS',
            'supplier_id' => $supplier->id,
            'authorizing_user_id' => $user->id,
        ]);

        PaymentOrder::query()->create([
            'payment_number' => 'OP-ANU-'.$suffix,
            'date' => '2026-03-13',
            'total_amount' => 999,
            'status' => 'Anulada',
            'billing_kind' => 'normal',
            'currency_code' => 'ARS',
            'supplier_id' => $supplier->id,
            'authorizing_user_id' => $user->id,
        ]);

        $purchaseOrder = PurchaseOrder::query()->create([
            'number' => 'OC-CTA-'.$suffix,
            'date' => '2026-03-05',
            'status' => 'Aprobada',
            'supplier_id' => $supplier->id,
            'authorizing_user_id' => $user->id,
        ]);
        PaymentOrder::query()->create([
            'payment_number' => 'OP-OC-'.$suffix,
            'date' => '2026-03-14',
            'total_amount' => 100,
            'status' => 'Ejecutada',
            'billing_kind' => 'normal',
            'currency_code' => 'ARS',
            'supplier_id' => null,
            'purchase_order_id' => $purchaseOrder->id,
            'authorizing_user_id' => $user->id,
        ]);

        $other = Supplier::query()->create([
            'company_name' => 'Otro proveedor '.$suffix,
            'cuit' => '33'.$suffix,
            'supplier_heading_id' => $headingId,
        ]);
        PaymentOrder::query()->create([
            'payment_number' => 'OP-OTRO-'.$suffix,
            'date' => '2026-03-15',
            'total_amount' => 777,
            'status' => 'Ejecutada',
            'billing_kind' => 'normal',
            'currency_code' => 'ARS',
            'supplier_id' => $other->id,
            'authorizing_user_id' => $user->id,
        ]);

        $page = $this->actingAs($user, 'backpack')->get('/admin/supplier/'.$supplier->id.'/cuenta');
        $page->assertOk();
        $page->assertSee('Cuenta de '.$supplier->company_name);
        $page->assertSee('A-'.$suffix);
        $page->assertSee('USD-'.$suffix);
        $page->assertSee('OP-CTA-'.$suffix);
        $page->assertSee('OP-ANT-'.$suffix);
        $page->assertSee('OP-ANU-'.$suffix);
        $page->assertSee('OP-OC-'.$suffix);
        $page->assertSee('Sin imputar');
        $page->assertSee('Anulada');
        $page->assertSee('$1.000,00');
        $page->assertSee('$750,00');
        $page->assertSee('$250,00');
        $page->assertSee('$400,00');
        $page->assertSee('$600,00');
        $page->assertSee('$100,00');
        $page->assertSee('$0,00');
        $page->assertSee('$50,00');
        $page->assertDontSee('OP-OTRO-'.$suffix);

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $list = $this->actingAs($user, 'backpack')->post('/admin/supplier/search?nombre='.urlencode($supplier->company_name), [
            'start' => 0,
            'length' => 10,
        ]);
        $list->assertOk();
        $buttons = implode('', $list->json('data.0') ?? []);
        $this->assertStringContainsString('/admin/supplier/'.$supplier->id.'/cuenta', $buttons);
        $this->assertStringContainsString('Cuenta', $buttons);

        $blocked = User::query()->get()->first(fn (User $candidate) => ! $candidate->canManageSupplierInvoices());
        if ($blocked) {
            $this->actingAs($blocked, 'backpack')
                ->get('/admin/supplier/'.$supplier->id.'/cuenta')
                ->assertForbidden();
        }
    }
}
