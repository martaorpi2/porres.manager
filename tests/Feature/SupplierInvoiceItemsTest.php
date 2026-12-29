<?php

namespace Tests\Feature;

use App\Models\Input;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderDetail;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SuppliersHeading;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SupplierInvoiceItemsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_create_from_a_purchase_order_preloads_that_supplier_items(): void
    {
        [$user, $supplier, $order, $keep, $drop] = $this->makeOrderWithTwoItems();

        $page = $this->actingAs($user, 'backpack')
            ->get('/admin/supplier-invoice/create?supplier_id='.$supplier->id.'&purchase_order_id='.$order->id);
        $page->assertOk();
        $page->assertSee('Ítems de la factura');
        $page->assertSee('supplier-invoice\/items', false);
        $page->assertSee($keep->name, false);
        $page->assertSee($drop->name, false);
        $page->assertSee('value="'.$order->id.'" selected', false);

        $payload = $this->actingAs($user, 'backpack')
            ->getJson('/admin/supplier-invoice/items?purchase_order_id='.$order->id.'&supplier_id='.$supplier->id);
        $payload->assertOk();
        $descriptions = collect($payload->json('items'))->pluck('description');
        $this->assertTrue($descriptions->contains($keep->name));
        $this->assertTrue($descriptions->contains($drop->name));
    }

    public function test_a_supplier_with_several_orders_does_not_preselect_one_or_load_items(): void
    {
        [$user, $supplier, $order] = $this->makeOrderWithTwoItems();
        $second = PurchaseOrder::query()->create([
            'number' => 'OC-ITEMS-B-'.$supplier->id,
            'date' => '2099-07-05',
            'status' => 'Pendiente',
            'supplier_id' => $supplier->id,
            'authorizing_user_id' => $user->id,
        ]);

        $page = $this->actingAs($user, 'backpack')
            ->get('/admin/supplier-invoice/create?supplier_id='.$supplier->id);
        $page->assertOk();
        $page->assertSee($order->number, false);
        $page->assertSee($second->number, false);
        $page->assertDontSee('value="'.$order->id.'" selected', false);
        $page->assertDontSee('value="'.$second->id.'" selected', false);
        $page->assertSee('Agregar ítem');
        $page->assertSee('var initialItems = []', false);
    }

    public function test_create_without_a_purchase_order_starts_with_an_empty_item_list(): void
    {
        [$user, $supplier] = $this->makeSupplierUser();

        $page = $this->actingAs($user, 'backpack')
            ->get('/admin/supplier-invoice/create?supplier_id='.$supplier->id);
        $page->assertOk();
        $page->assertSee('Ítems de la factura');
        $page->assertSee('Agregar ítem');
        $page->assertSee('var initialItems = []', false);
        $page->assertSee('data-browse="Elegir archivo"', false);
        $page->assertDontSee('content: "Browse"', false);
    }

    public function test_saving_an_invoice_can_drop_a_purchase_order_item_without_deleting_the_order_line(): void
    {
        [$user, $supplier, $order, $keep, $drop, $keepDetail, $dropDetail] = $this->makeOrderWithTwoItems();

        $this->withoutMiddleware(ValidateCsrfToken::class);
        $saved = $this->actingAs($user, 'backpack')->post('/admin/supplier-invoice', [
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $order->id,
            'invoice_number' => 'FAC-OC-'.$keep->id,
            'invoice_date' => '2099-07-02',
            'total_amount' => '20.00',
            'currency_code' => 'ARS',
            'items' => [
                [
                    'purchase_order_detail_id' => $keepDetail->id,
                    'input_id' => $keep->id,
                    'description' => $keep->name,
                    'unit' => 'unidad',
                    'quantity' => '2',
                    'unit_price' => '10',
                ],
            ],
        ]);
        $saved->assertSessionDoesntHaveErrors();

        $invoice = SupplierInvoice::query()->where('invoice_number', 'FAC-OC-'.$keep->id)->first();
        $this->assertNotNull($invoice);
        $this->assertCount(1, $invoice->items);
        $this->assertSame($keep->name, $invoice->items->first()->description);
        $this->assertSame($keepDetail->id, (int) $invoice->items->first()->purchase_order_detail_id);
        $this->assertNotNull(PurchaseOrderDetail::query()->find($dropDetail->id));
        $this->assertSame($drop->name, PurchaseOrderDetail::query()->find($dropDetail->id)?->input?->name);

        $product = Product::query()->where('name', $keep->name)->first();
        $this->assertNotNull($product);
        $this->assertSame($product->id, (int) $invoice->items->first()->product_id);
        $this->assertSame('unidad', $product->unit_measurement);
        $this->assertNull(Product::query()->where('name', $drop->name)->first());
    }

    public function test_a_manual_invoice_without_a_purchase_order_saves_hand_entered_items(): void
    {
        [$user, $supplier] = $this->makeSupplierUser();

        $this->withoutMiddleware(ValidateCsrfToken::class);
        $manualSave = $this->actingAs($user, 'backpack')->post('/admin/supplier-invoice', [
            'supplier_id' => $supplier->id,
            'invoice_number' => 'FAC-MAN-'.$supplier->id,
            'invoice_date' => '2099-07-03',
            'total_amount' => '15.00',
            'currency_code' => 'ARS',
            'items' => [
                [
                    'description' => 'Servicio '.$supplier->id,
                    'quantity' => '3',
                    'unit_price' => '5',
                ],
            ],
        ]);
        $manualSave->assertSessionDoesntHaveErrors();

        $manual = SupplierInvoice::query()->where('invoice_number', 'FAC-MAN-'.$supplier->id)->first();
        $this->assertNotNull($manual);
        $this->assertCount(1, $manual->items);
        $this->assertSame('Servicio '.$supplier->id, $manual->items->first()->description);
        $this->assertNull($manual->items->first()->purchase_order_detail_id);

        $product = Product::query()->where('name', 'Servicio '.$supplier->id)->first();
        $this->assertNotNull($product);
        $this->assertSame($product->id, (int) $manual->items->first()->product_id);
        $this->assertSame('unidad', $product->unit_measurement);
    }

    public function test_saving_an_invoice_reuses_an_existing_product_with_the_same_name(): void
    {
        [$user, $supplier] = $this->makeSupplierUser();
        $name = 'Producto existente '.$supplier->id;
        $existing = Product::query()->create([
            'name' => $name,
            'description' => 'Ya estaba en el catálogo',
            'unit_measurement' => 'caja',
            'minimum_stock' => 0,
            'category_id' => 1,
        ]);

        $this->withoutMiddleware(ValidateCsrfToken::class);
        $saved = $this->actingAs($user, 'backpack')->post('/admin/supplier-invoice', [
            'supplier_id' => $supplier->id,
            'invoice_number' => 'FAC-PROD-'.$supplier->id,
            'invoice_date' => '2099-07-06',
            'total_amount' => '12.00',
            'currency_code' => 'ARS',
            'items' => [
                [
                    'description' => $name,
                    'unit' => 'unidad',
                    'quantity' => '2',
                    'unit_price' => '6',
                ],
            ],
        ]);
        $saved->assertSessionDoesntHaveErrors();

        $invoice = SupplierInvoice::query()->where('invoice_number', 'FAC-PROD-'.$supplier->id)->first();
        $this->assertNotNull($invoice);
        $this->assertSame($existing->id, (int) $invoice->items->first()->product_id);
        $this->assertSame(1, Product::query()->where('name', $name)->count());
        $this->assertSame('caja', $existing->fresh()->unit_measurement);
    }

    public function test_the_invoice_show_page_lists_saved_items(): void
    {
        [$user, $supplier, $order, $keep] = $this->makeOrderWithTwoItems();

        $invoice = SupplierInvoice::query()->create([
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $order->id,
            'invoice_number' => 'FAC-SHOW-'.$keep->id,
            'invoice_date' => '2099-07-04',
            'total_amount' => 20,
            'currency_code' => 'ARS',
        ]);
        $invoice->items()->create([
            'description' => $keep->name,
            'unit' => 'unidad',
            'quantity' => 2,
            'unit_price' => 10,
            'position' => 0,
        ]);

        $show = $this->actingAs($user, 'backpack')->get('/admin/supplier-invoice/'.$invoice->id.'/show');
        $show->assertOk();
        $show->assertSee($keep->name);
        $show->assertSee('Ítems');
    }

    /**
     * @return array{0: User, 1: Supplier}
     */
    private function makeSupplierUser(): array
    {
        $user = User::query()->get()->first(fn (User $candidate) => $candidate->canManageSupplierInvoices());
        $this->assertNotNull($user);

        $suffix = substr(uniqid(), -8);
        $heading = SuppliersHeading::query()->first() ?: SuppliersHeading::query()->create([
            'name' => 'Rubro items '.$suffix,
        ]);
        $supplier = Supplier::query()->create([
            'company_name' => 'Proveedor items '.$suffix,
            'cuit' => '30'.$suffix,
            'supplier_heading_id' => $heading->id,
        ]);

        return [$user, $supplier];
    }

    /**
     * @return array{0: User, 1: Supplier, 2: PurchaseOrder, 3: Input, 4: Input, 5: PurchaseOrderDetail, 6: PurchaseOrderDetail}
     */
    private function makeOrderWithTwoItems(): array
    {
        [$user, $supplier] = $this->makeSupplierUser();
        $suffix = substr(uniqid(), -8);
        $keep = Input::query()->create([
            'name' => 'Resma '.$suffix,
            'unit' => 'unidad',
            'price' => 10,
        ]);
        $drop = Input::query()->create([
            'name' => 'Toner '.$suffix,
            'unit' => 'unidad',
            'price' => 20,
        ]);
        $order = PurchaseOrder::query()->create([
            'number' => 'OC-ITEMS-'.$suffix,
            'date' => '2099-07-01',
            'status' => 'Pendiente',
            'supplier_id' => $supplier->id,
            'authorizing_user_id' => $user->id,
        ]);
        $keepDetail = PurchaseOrderDetail::query()->create([
            'purchase_order_id' => $order->id,
            'supplier_id' => $supplier->id,
            'input_id' => $keep->id,
            'quantity' => 2,
            'unit_price' => 10,
        ]);
        $dropDetail = PurchaseOrderDetail::query()->create([
            'purchase_order_id' => $order->id,
            'supplier_id' => $supplier->id,
            'input_id' => $drop->id,
            'quantity' => 1,
            'unit_price' => 20,
        ]);

        return [$user, $supplier, $order, $keep, $drop, $keepDetail, $dropDetail];
    }
}
