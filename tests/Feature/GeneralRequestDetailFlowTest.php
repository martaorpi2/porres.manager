<?php

namespace Tests\Feature;

use App\Models\GeneralRequest;
use App\Models\Product;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestDetail;
use App\Models\ResponsibilityArea;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Tests\TestCase;

class GeneralRequestDetailFlowTest extends TestCase
{
    public function test_general_request_create_form_asks_for_detail_without_product_lines(): void
    {
        $page = $this->actingAs($this->adminUser(), 'backpack')->get('/admin/general-request/create');

        $page->assertOk();
        $page->assertSee('Detalle de lo solicitado');
        $page->assertDontSee('Productos Solicitados');
        $page->assertDontSee('id="product-select"', false);
    }

    public function test_general_request_can_be_created_with_only_the_detail_text(): void
    {
        $user = $this->adminUser();
        $area = ResponsibilityArea::query()->first();
        $this->assertNotNull($area);

        $this->withoutMiddleware(ValidateCsrfToken::class);
        $number = GeneralRequest::generateNextNumber();
        $title = 'Pedido de prueba '.substr(uniqid(), -6);

        $store = $this->actingAs($user, 'backpack')->post('/admin/general-request', [
            'number' => $number,
            'title' => $title,
            'description' => "10 resmas A4\n2 tóner para el aula 3",
            'area_id' => $area->id,
            'created_by' => $user->id,
            'priority' => 'Media',
            'status' => 'creada',
        ]);

        $generalRequest = GeneralRequest::query()->where('title', $title)->first();

        try {
            $store->assertRedirect();
            $this->assertNotNull($generalRequest);
            $this->assertSame("10 resmas A4\n2 tóner para el aula 3", $generalRequest->description);
            $this->assertSame(0, $generalRequest->details()->count());
        } finally {
            $generalRequest?->details()->delete();
            $generalRequest?->delete();
        }
    }

    public function test_conversion_form_requires_manual_products_and_scope(): void
    {
        $user = $this->adminUser();
        $generalRequest = $this->makeGeneralRequest($user);

        try {
            $page = $this->actingAs($user, 'backpack')
                ->get('/admin/purchase-request/create?converted_from='.$generalRequest->id);

            $page->assertOk();
            $page->assertSee('Detalle de lo solicitado');
            $page->assertSee($generalRequest->description);
            $page->assertSee('Alcance de la conversión');
            $page->assertSee('Conversión parcial');
            $page->assertSee('Conversión total');
            $page->assertSee('Seleccionar Producto');
        } finally {
            $generalRequest->delete();
        }
    }

    public function test_conversion_without_products_is_rejected(): void
    {
        $user = $this->adminUser();
        $area = ResponsibilityArea::query()->first();
        $generalRequest = $this->makeGeneralRequest($user);
        $this->assertNotNull($area);

        $this->withoutMiddleware(ValidateCsrfToken::class);
        $number = PurchaseRequest::generateNextNumber();

        try {
            $store = $this->actingAs($user, 'backpack')->post('/admin/purchase-request', [
                'request_number' => $number,
                'request_date' => now()->toDateString(),
                'responsibility_area_id' => $area->id,
                'requesting_user_id' => $user->id,
                'priority' => 'Media',
                'purchase_type' => 'normal',
                'purchase_modality' => 'normal',
                'justification' => $generalRequest->description,
                'status' => 'Pendiente',
                'total_amount' => 0,
                'converted_from_general_request_id' => $generalRequest->id,
                'general_conversion_scope' => 'parcial',
                'selected_products' => '[]',
            ]);

            $store->assertRedirect();
            $this->assertNull(PurchaseRequest::query()->where('request_number', $number)->first());
            $this->assertFalse($generalRequest->fresh()->isFullyConverted());
        } finally {
            PurchaseRequest::query()->where('request_number', $number)->delete();
            $generalRequest->delete();
        }
    }

    public function test_partial_conversion_keeps_the_general_request_open(): void
    {
        $user = $this->adminUser();
        $area = ResponsibilityArea::query()->first();
        $product = Product::query()->first();
        $generalRequest = $this->makeGeneralRequest($user);
        $this->assertNotNull($area);
        $this->assertNotNull($product);

        $this->withoutMiddleware(ValidateCsrfToken::class);
        $number = PurchaseRequest::generateNextNumber();

        $store = $this->actingAs($user, 'backpack')->post('/admin/purchase-request', [
            'request_number' => $number,
            'request_date' => now()->toDateString(),
            'responsibility_area_id' => $area->id,
            'requesting_user_id' => $user->id,
            'priority' => 'Media',
            'purchase_type' => 'normal',
            'purchase_modality' => 'normal',
            'justification' => $generalRequest->description,
            'status' => 'Pendiente',
            'total_amount' => 0,
            'converted_from_general_request_id' => $generalRequest->id,
            'general_conversion_scope' => 'parcial',
            'selected_products' => json_encode([[
                'product_id' => $product->id,
                'quantity' => 2,
                'price' => 0,
            ]]),
        ]);

        $purchaseRequest = PurchaseRequest::query()->where('request_number', $number)->first();

        try {
            $store->assertRedirect();
            $this->assertNotNull($purchaseRequest);
            $this->assertSame('parcial', $purchaseRequest->general_conversion_scope);
            $this->assertSame(1, $purchaseRequest->details()->count());
            $generalRequest->refresh();
            $this->assertSame('parcial', $generalRequest->conversion_scope);
            $this->assertFalse($generalRequest->is_converted);
            $this->assertTrue($generalRequest->isPartiallyConverted());
        } finally {
            if ($purchaseRequest) {
                PurchaseRequestDetail::query()->where('purchase_request_id', $purchaseRequest->id)->delete();
                $purchaseRequest->delete();
            }
            $generalRequest->delete();
        }
    }

    public function test_delivery_from_general_request_offers_to_add_products(): void
    {
        $user = $this->adminUser();
        $generalRequest = $this->makeGeneralRequest($user);

        try {
            $page = $this->actingAs($user, 'backpack')
                ->get('/admin/delivery/products-form?general_request_id='.$generalRequest->id);

            $page->assertOk();
            $page->assertSee('Detalle de lo solicitado');
            $page->assertSee('Agregar producto');
            $page->assertSee($generalRequest->description);
        } finally {
            $generalRequest->delete();
        }
    }

    public function test_delivery_from_purchase_request_keeps_the_detailed_products(): void
    {
        $user = $this->adminUser();
        $area = ResponsibilityArea::query()->first();
        $product = Product::query()->first();
        $this->assertNotNull($area);
        $this->assertNotNull($product);

        $purchaseRequest = PurchaseRequest::query()->create([
            'request_number' => 'SC-TEST-'.substr(uniqid(), -6),
            'request_date' => now()->toDateString(),
            'status' => 'Pendiente',
            'priority' => 'Media',
            'responsibility_area_id' => $area->id,
            'requesting_user_id' => $user->id,
            'created_by' => $user->id,
            'purchase_type' => 'normal',
            'purchase_modality' => 'normal',
            'justification' => 'Entrega desde compra',
            'total_amount' => 0,
        ]);
        $detail = PurchaseRequestDetail::query()->create([
            'purchase_request_id' => $purchaseRequest->id,
            'product_id' => $product->id,
            'requested_quantity' => 3,
            'estimated_unit_price' => 0,
            'estimated_total' => 0,
        ]);

        try {
            $page = $this->actingAs($user, 'backpack')
                ->get('/admin/delivery/products-form?purchase_request_id='.$purchaseRequest->id);

            $page->assertOk();
            $page->assertSee($product->name);
            $page->assertSee('Cantidad a entregar');
            $page->assertDontSee('Agregar producto');
        } finally {
            $detail->delete();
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

    private function makeGeneralRequest(User $user): GeneralRequest
    {
        $area = ResponsibilityArea::query()->first();
        $this->assertNotNull($area);

        return GeneralRequest::query()->create([
            'number' => GeneralRequest::generateNextNumber(),
            'created_by' => $user->id,
            'area_id' => $area->id,
            'title' => 'Solicitud detalle '.substr(uniqid(), -6),
            'description' => 'Necesito insumos de librería para el aula 2',
            'priority' => 'Media',
            'status' => 'revisada_area',
        ]);
    }
}
