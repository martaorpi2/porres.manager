<?php

namespace Tests\Feature;

use App\Models\PurchaseRequest;
use App\Models\ResponsibilityArea;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Tests\TestCase;

class PurchaseRequestQuickTypeTest extends TestCase
{
    public function test_the_create_form_offers_type_and_modality_separately(): void
    {
        $user = $this->adminUser();

        $create = $this->actingAs($user, 'backpack')->get('/admin/purchase-request/create');
        $create->assertOk();
        $create->assertSee('Tipo de compra');
        $create->assertSee('Modalidad');
        $create->assertSee('Rápida');
        $create->assertSee('Por internet');
        $create->assertSee('name="purchase_type"', false);
        $create->assertSee('name="purchase_modality"', false);
        $create->assertSee('value="rapida"', false);
        $create->assertSee('value="internet"', false);
    }

    public function test_a_quick_internet_purchase_can_be_saved_from_the_form(): void
    {
        $user = $this->adminUser();
        $area = ResponsibilityArea::query()->first();
        $this->assertNotNull($area);

        $suffix = substr(uniqid(), -6);
        $number = 'SC-TEST-'.$suffix;

        $this->withoutMiddleware(ValidateCsrfToken::class);
        $store = $this->actingAs($user, 'backpack')->post('/admin/purchase-request', [
            'request_number' => $number,
            'request_date' => now()->toDateString(),
            'responsibility_area_id' => $area->id,
            'requesting_user_id' => $user->id,
            'priority' => 'Media',
            'purchase_type' => 'rapida',
            'purchase_modality' => 'internet',
            'justification' => 'Prueba compra rápida por internet',
            'status' => 'Pendiente',
            'total_amount' => 0,
        ]);

        $purchaseRequest = PurchaseRequest::query()->where('request_number', $number)->first();

        try {
            $store->assertRedirect();
            $this->assertNotNull($purchaseRequest);
            $this->assertSame('rapida', $purchaseRequest->purchase_type);
            $this->assertSame('internet', $purchaseRequest->purchase_modality);
        } finally {
            $purchaseRequest?->delete();
        }
    }

    public function test_a_quick_purchase_is_visible_on_the_preview(): void
    {
        $user = $this->adminUser();
        $purchaseRequest = $this->makeQuickPurchase($user);

        try {
            $show = $this->actingAs($user, 'backpack')->get('/admin/purchase-request/'.$purchaseRequest->id.'/show');
            $show->assertOk();
            $show->assertSee('Tipo de compra');
            $show->assertSee('Modalidad');
            $show->assertSee('Rápida');
            $show->assertSee('Por internet');
        } finally {
            $purchaseRequest->delete();
        }
    }

    public function test_a_quick_purchase_does_not_require_a_quotation(): void
    {
        $user = $this->adminUser();
        $area = ResponsibilityArea::query()->first();
        $this->assertNotNull($area);

        $suffix = substr(uniqid(), -6);
        $product = \App\Models\Product::query()->first();
        $this->assertNotNull($product);
        $supplier = \App\Models\Supplier::query()->first();
        $this->assertNotNull($supplier);

        $purchaseRequest = PurchaseRequest::query()->create([
            'request_number' => 'SC-TEST-'.$suffix,
            'request_date' => now()->toDateString(),
            'status' => 'Pendiente',
            'priority' => 'Media',
            'responsibility_area_id' => $area->id,
            'requesting_user_id' => $user->id,
            'created_by' => $user->id,
            'purchase_type' => 'rapida',
            'purchase_modality' => 'normal',
            'justification' => 'Prueba compra rápida sin cotización',
            'total_amount' => 1500,
        ]);
        $detail = \App\Models\PurchaseRequestDetail::query()->create([
            'purchase_request_id' => $purchaseRequest->id,
            'product_id' => $product->id,
            'requested_quantity' => 1,
            'estimated_unit_price' => 1500,
            'estimated_total' => 1500,
        ]);

        try {
            $show = $this->actingAs($user, 'backpack')->get('/admin/purchase-request/'.$purchaseRequest->id.'/show');
            $show->assertOk();
            $show->assertSee('La compra rápida no requiere cotización');
            $show->assertDontSee('Debe seleccionar al menos una cotización');

            $this->withoutMiddleware(ValidateCsrfToken::class);
            $approve = $this->actingAs($user, 'backpack')->post('/admin/purchase-request/'.$purchaseRequest->id.'/approve', [
                'approval_justification' => 'Compra rápida sin cotización',
                'line_decision' => [$detail->id => \App\Models\PurchaseRequestDetail::LINE_AUTH_APPROVED],
            ]);
            $approve->assertRedirect();
            $this->assertSame('Aprobada', $purchaseRequest->fresh()->status);

            $generate = $this->actingAs($user, 'backpack')->post('/admin/purchase-request/'.$purchaseRequest->id.'/generate-purchase-order', [
                'issue_date' => now()->toDateString(),
                'supplier_id' => $supplier->id,
            ]);
            $generate->assertRedirect();
            $this->assertSame('Completada', $purchaseRequest->fresh()->status);
            $this->assertTrue($purchaseRequest->purchaseOrders()->exists());
        } finally {
            foreach ($purchaseRequest->purchaseOrders as $order) {
                $order->details()->delete();
                $order->delete();
            }
            $detail->delete();
            $purchaseRequest->delete();
        }
    }

    public function test_a_quick_purchase_appears_in_the_list(): void
    {
        $user = $this->adminUser();
        $purchaseRequest = $this->makeQuickPurchase($user);

        try {
            $list = $this->actingAs($user, 'backpack')->get('/admin/purchase-request');
            $list->assertOk();
            $list->assertSee('Tipo de Compra');
            $list->assertSee('Modalidad');

            $this->withoutMiddleware(ValidateCsrfToken::class);
            $search = $this->actingAs($user, 'backpack')->post('/admin/purchase-request/search', [
                'draw' => 1,
                'start' => 0,
                'length' => 10,
                'search' => ['value' => $purchaseRequest->request_number],
            ]);
            $search->assertOk();
            $row = implode('', $search->json('data.0') ?? []);
            $this->assertStringContainsString($purchaseRequest->request_number, $row);
            $this->assertStringContainsString('Rápida', $row);
            $this->assertStringContainsString('Por internet', $row);
        } finally {
            $purchaseRequest->delete();
        }
    }

    private function adminUser(): User
    {
        $user = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'role_admin_sistema'))
            ->first();
        $this->assertNotNull($user);

        return $user;
    }

    private function makeQuickPurchase(User $user): PurchaseRequest
    {
        $area = ResponsibilityArea::query()->first();
        $this->assertNotNull($area);

        return PurchaseRequest::query()->create([
            'request_number' => 'SC-TEST-'.substr(uniqid(), -6),
            'request_date' => now()->toDateString(),
            'status' => 'Pendiente',
            'priority' => 'Media',
            'responsibility_area_id' => $area->id,
            'requesting_user_id' => $user->id,
            'created_by' => $user->id,
            'purchase_type' => 'rapida',
            'purchase_modality' => 'internet',
            'justification' => 'Prueba compra rápida por internet',
            'total_amount' => 10000,
        ]);
    }
}
