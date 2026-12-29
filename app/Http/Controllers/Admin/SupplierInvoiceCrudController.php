<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\SupplierInvoiceImputeRequest;
use App\Http\Requests\SupplierInvoiceRequest;
use App\Models\AccountingAccount;
use App\Models\AccountingPeriod;
use App\Models\Category;
use App\Models\PaymentOrder;
use App\Models\PaymentOrderCheck;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\AccountingOutflowService;
use App\Services\PaymentOrderAccounting;
use App\Services\PaymentOrderInvoiceImputationService;
use App\Services\SupplierInvoiceAccounting;
use Backpack\CRUD\app\Http\Controllers\CrudController;
use Backpack\CRUD\app\Library\CrudPanel\CrudPanelFacade as CRUD;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Facturas de proveedor (deuda contable) e imputación de órdenes de pago (normal / anticipo).
 *
 * @property-read \Backpack\CRUD\app\Library\CrudPanel\CrudPanel $crud
 */
class SupplierInvoiceCrudController extends CrudController
{
    use \Backpack\CRUD\app\Http\Controllers\Operations\ListOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\CreateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\UpdateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\DeleteOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\ShowOperation;

    public function setup(): void
    {
        $user = backpack_user();
        if (! $this->userCanManageSupplierInvoices($user)) {
            abort(403, 'Solo la administradora del instituto, el sector de compras o el administrador del sistema pueden gestionar facturas de proveedor.');
        }

        CRUD::setModel(SupplierInvoice::class);
        CRUD::setRoute(config('backpack.base.route_prefix') . '/supplier-invoice');
        CRUD::setEntityNameStrings('factura de proveedor', 'facturas de proveedor');
    }

    protected function setupListOperation(): void
    {
        CRUD::enableResponsiveTable();
        CRUD::addClause('with', ['purchaseOrder', 'supplier', 'accountingAccount']);

        if (request()->filled('supplier_id')) {
            CRUD::addClause('where', 'supplier_id', (int) request()->query('supplier_id'));
        }

        CRUD::removeButton('create');
        CRUD::addButton('top', 'supplier_invoice_create', 'view', 'crud::buttons.supplier_invoice_create', 'beginning');

        if (request()->boolean('impagas_20_dias')) {
            CRUD::addClause('overdueUnpaid');
            $this->crud->setHeading('Facturas impagas ('.SupplierInvoice::UNPAID_ALERT_AFTER_DAYS.' días o más)');
        }

        CRUD::addColumn([
            'name' => 'purchase_order_id',
            'label' => 'Orden de compra',
            'type' => 'closure',
            'function' => function (SupplierInvoice $entry) {
                return $entry->purchase_order_id
                    ? e($entry->purchaseOrder?->number ?? ('OC #'.$entry->purchase_order_id))
                    : '<span class="text-muted">—</span>';
            },
            'escaped' => false,
        ]);
        CRUD::addColumn([
            'name' => 'supplier_id',
            'label' => 'Proveedor',
            'type' => 'select',
            'entity' => 'supplier',
            'attribute' => 'company_name',
            'model' => \App\Models\Supplier::class,
        ]);
        CRUD::addColumn([
            'name' => 'accounting_account_id',
            'label' => 'Imputación contable',
            'type' => 'select',
            'entity' => 'accountingAccount',
            'attribute' => 'identifying_label',
            'model' => AccountingAccount::class,
        ]);
        CRUD::column('invoice_number')->label('Nº factura');
        CRUD::column('invoice_date')->label('Fecha')->type('date');
        CRUD::column('total_amount')->label('Monto total')->type('number')->decimals(2)->prefix('$');
        CRUD::column('currency_code')->label('Moneda');
        CRUD::addColumn([
            'name' => 'attachment',
            'label' => 'Adjunto',
            'type' => 'closure',
            'function' => function (SupplierInvoice $entry) {
                if (! $entry->attachment) {
                    return '<span class="text-muted">—</span>';
                }
                $url = \Storage::disk('public')->url($entry->attachment);

                return '<a href="'.e($url).'" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary"><i class="la la-paperclip"></i> Ver</a>';
            },
            'escaped' => false,
        ]);
        CRUD::addColumn([
            'name' => 'open_balance',
            'label' => 'Saldo factura',
            'type' => 'closure',
            'function' => function (SupplierInvoice $entry) {
                return '$' . number_format($entry->openBalance(), 2);
            },
        ]);
    }

    protected function setupCreateOperation(): void
    {
        CRUD::setValidation(SupplierInvoiceRequest::class);

        $supplierIdFromUrl = request()->query('supplier_id') ? (int) request()->query('supplier_id') : null;
        $purchaseOrderIdFromUrl = request()->query('purchase_order_id') ? (int) request()->query('purchase_order_id') : null;

        $supplierQuery = Supplier::query()->orderBy('company_name');
        $user = backpack_user();
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            $supplierQuery->visibleForBackpackUser($user);
        }
        $supplierOptions = $supplierQuery->pluck('company_name', 'id')->toArray();

        CRUD::addField([
            'name' => 'supplier_id',
            'label' => 'Proveedor',
            'type' => 'select_from_array',
            'options' => $supplierOptions,
            'allows_null' => false,
            'default' => $supplierIdFromUrl,
        ]);

        $defaultAccountId = null;
        if ($this->crud->getOperation() === 'update') {
            $entry = $this->crud->getCurrentEntry();
            $defaultAccountId = $entry?->accounting_account_id
                ?: Supplier::query()->whereKey($entry?->supplier_id)->value('accounting_account_id');
        } elseif ($supplierIdFromUrl) {
            $defaultAccountId = Supplier::query()->whereKey($supplierIdFromUrl)->value('accounting_account_id');
        }

        CRUD::addField([
            'name' => 'accounting_account_id',
            'label' => 'Imputación contable',
            'type' => 'select_from_array',
            'options' => AccountingAccount::optionsForSelect($defaultAccountId ? (int) $defaultAccountId : null),
            'allows_null' => true,
            'default' => $defaultAccountId,
            'hint' => 'Por defecto se toma la imputación del proveedor. Puede rectificarla solo para esta factura.',
        ]);

        CRUD::addField([
            'name' => 'accounting_account_from_supplier_script',
            'type' => 'custom_html',
            'label' => false,
            'wrapper' => false,
            'value' => $this->accountingAccountFromSupplierScript(),
        ]);

        $orderSupplierId = $supplierIdFromUrl;
        if ($this->crud->getOperation() === 'update') {
            $orderSupplierId = (int) ($this->crud->getCurrentEntry()?->supplier_id ?: 0) ?: $orderSupplierId;
        }
        $poOptions = $orderSupplierId ? $this->purchaseOrderOptionsForSupplier($orderSupplierId) : [];
        CRUD::addField([
            'name' => 'purchase_order_id',
            'label' => 'Orden de compra (opcional)',
            'type' => 'select_from_array',
            'options' => $poOptions,
            'allows_null' => true,
            'default' => $purchaseOrderIdFromUrl,
            'hint' => 'Solo se listan las órdenes del proveedor elegido. Al elegir una, se cargan sus ítems y el monto total, y se pueden modificar.',
        ]);
        CRUD::addField([
            'name' => 'purchase_order_amount_script',
            'type' => 'custom_html',
            'label' => false,
            'wrapper' => false,
            'value' => $this->purchaseOrderAmountScript($orderSupplierId),
        ]);
        CRUD::addField([
            'name' => 'invoice_items',
            'label' => 'Ítems de la factura',
            'type' => 'view',
            'view' => 'admin.supplier-invoice.items',
            'fake' => true,
            'items' => $this->invoiceItemsForForm(),
        ]);
        CRUD::field('invoice_number')->label('Número de factura');
        CRUD::field('invoice_date')->label('Fecha de factura')->type('date');
        CRUD::field('total_amount')->label('Monto total')
            ->type('number')
            ->attributes(['step' => '0.01', 'min' => '0.01'])
            ->hint('Cargue el monto total de la factura, sin discriminar IVA.');
        $currencyCode = 'ARS';
        if ($this->crud->getOperation() === 'update') {
            $entry = $this->crud->getCurrentEntry();
            $currencyCode = strtoupper(trim((string) ($entry?->currency_code ?? ''))) ?: 'ARS';
        }
        CRUD::addField([
            'name' => 'currency_code',
            'type' => 'hidden',
            'value' => $currencyCode,
            'default' => $currencyCode,
            'label' => false,
            'wrapper' => false,
        ]);
        CRUD::field('observations')->label('Observaciones')->type('textarea');
        $this->addImmediatePaymentOrderFields();
        CRUD::field('attachment')->label('Archivo de factura (PDF o imagen)')->type('upload')
            ->disk('public')
            ->path('supplier-invoices')
            ->hint('Opcional.');
    }

    protected function setupUpdateOperation(): void
    {
        $this->setupCreateOperation();
    }

    public function store()
    {
        $this->crud->hasAccessOrFail('create');
        $request = $this->crud->validateRequest();
        $this->crud->registerFieldEvents();

        $item = DB::transaction(function () use ($request) {
            $item = $this->crud->create($this->crud->getStrippedSaveRequest($request));
            $this->syncInvoiceItems($item, $request);
            if ($request->input('pay_now') === 'en_el_momento') {
                $this->createImmediatePaymentOrder($item, $request);
            }

            return $item;
        });

        $this->data['entry'] = $this->crud->entry = $item;
        \Alert::success(trans('backpack::crud.insert_success'))->flash();

        return redirect()->to(backpack_url('supplier-invoice/'.$item->getKey().'/asiento'));
    }

    public function update()
    {
        $this->crud->hasAccessOrFail('update');
        $request = $this->crud->validateRequest();
        $this->crud->registerFieldEvents();

        $item = DB::transaction(function () use ($request) {
            $item = $this->crud->update(
                $request->get($this->crud->model->getKeyName()),
                $this->crud->getStrippedSaveRequest($request)
            );
            $this->syncInvoiceItems($item, $request);
            if ($request->input('pay_now') === 'en_el_momento' && ! $this->activePaymentOrder($item)) {
                $this->createImmediatePaymentOrder($item, $request);
            }

            return $item;
        });

        $this->data['entry'] = $this->crud->entry = $item;
        \Alert::success(trans('backpack::crud.update_success'))->flash();

        return redirect()->to(backpack_url('supplier-invoice/'.$item->getKey().'/asiento'));
    }

    protected function addImmediatePaymentOrderFields(): void
    {
        $entry = $this->crud->getCurrentEntry();
        $existing = $entry instanceof SupplierInvoice ? $this->activePaymentOrder($entry) : null;
        if ($existing) {
            $existing->loadMissing(['fundsAccount', 'imputationAccount', 'supplier']);
            CRUD::addField([
                'name' => 'existing_payment_order',
                'type' => 'custom_html',
                'label' => 'Orden de pago',
                'value' => $this->paymentOrderSummaryHtml($existing),
            ]);

            return;
        }

        $payables = app(SupplierInvoiceAccounting::class)->payablesAccount();
        $banks = AccountingAccount::bankOptions();
        $funds = AccountingAccount::pettyCashOptions();
        CRUD::addField([
            'name' => 'pay_now',
            'label' => 'Pago',
            'type' => 'select_from_array',
            'options' => [
                'despues' => 'Después',
                'en_el_momento' => 'En el momento',
            ],
            'default' => 'despues',
            'allows_null' => false,
            'fake' => true,
            'hint' => 'Si se paga en el momento, se despliega la orden de pago con los datos de esta factura.',
        ]);
        CRUD::addField([
            'name' => 'immediate_payment_order_summary',
            'type' => 'custom_html',
            'label' => 'Orden de pago',
            'fake' => true,
            'wrapper' => ['class' => 'form-group col-sm-12 js-pay-now', 'style' => 'display:none'],
            'value' => '<div class="alert alert-info mb-0" id="immediate-payment-order">'
                .'<p class="mb-1"><strong>Orden de pago</strong> de esta factura.</p>'
                .'<p class="mb-1">Proveedor: <span data-op="supplier">—</span></p>'
                .'<p class="mb-1">Factura: <span data-op="invoice">—</span></p>'
                .'<p class="mb-1">Fecha: <span data-op="date">—</span></p>'
                .'<p class="mb-1">Monto: <span data-op="amount">—</span></p>'
                .'<p class="mb-1">Orden de compra: <span data-op="order">—</span></p>'
                .'<p class="mb-0">Cuenta de imputación: <strong>'.e($payables?->identifying_label ?: 'Proveedores').'</strong></p>'
                .'</div>',
        ]);
        CRUD::addField([
            'name' => 'op_payment_method',
            'label' => 'Forma de pago',
            'type' => 'select_from_array',
            'options' => [
                PaymentOrder::METHOD_TRANSFER => PaymentOrder::METHOD_TRANSFER,
                PaymentOrder::METHOD_CHECK => PaymentOrder::METHOD_CHECK,
                PaymentOrder::METHOD_PETTY_CASH => PaymentOrder::METHOD_PETTY_CASH,
            ],
            'default' => PaymentOrder::METHOD_TRANSFER,
            'allows_null' => false,
            'fake' => true,
            'wrapper' => ['class' => 'form-group col-sm-12 js-pay-now', 'style' => 'display:none'],
        ]);
        CRUD::addField([
            'name' => 'op_funds_account_id',
            'label' => 'Banco',
            'type' => 'select_from_array',
            'options' => $banks,
            'default' => AccountingAccount::defaultBankAccountId(),
            'allows_null' => true,
            'fake' => true,
            'wrapper' => ['class' => 'form-group col-sm-12 js-pay-now', 'id' => 'op-funds-account-field', 'style' => 'display:none'],
        ]);
        CRUD::addField([
            'name' => 'immediate_payment_order_script',
            'type' => 'custom_html',
            'label' => false,
            'wrapper' => false,
            'fake' => true,
            'value' => $this->immediatePaymentOrderScript($banks, $funds),
        ]);
        CRUD::addField([
            'name' => 'op_checks_loader',
            'type' => 'custom_html',
            'label' => false,
            'fake' => true,
            'wrapper' => ['class' => 'form-group col-sm-12 js-pay-now', 'style' => 'display:none'],
            'value' => view('admin.payment-order.checks', [
                'prefix' => 'invoice',
                'methodName' => 'op_payment_method',
                'amountName' => 'total_amount',
                'fieldName' => 'op_checks',
                'method' => PaymentOrder::METHOD_TRANSFER,
                'checks' => is_array(old('op_checks')) ? PaymentOrderCheck::rowsFromInput(old('op_checks')) : [],
            ])->render(),
        ]);
    }

    protected function activePaymentOrder(SupplierInvoice $invoice): ?PaymentOrder
    {
        return PaymentOrder::query()
            ->where('supplier_invoice_id', $invoice->id)
            ->where('status', '!=', 'Anulada')
            ->latest('id')
            ->first();
    }

    protected function createImmediatePaymentOrder(SupplierInvoice $invoice, Request $request): PaymentOrder
    {
        $payables = app(SupplierInvoiceAccounting::class)->payablesAccount();
        $user = backpack_user();
        $date = $invoice->invoice_date?->toDateString() ?: now()->toDateString();
        $order = PaymentOrder::create([
            'payment_number' => PaymentOrder::getNextPaymentNumber(),
            'date' => $date,
            'payment_date' => $date,
            'total_amount' => $invoice->total_amount,
            'status' => 'Ejecutada',
            'purchase_order_id' => $invoice->purchase_order_id,
            'supplier_id' => $invoice->supplier_id,
            'supplier_invoice_id' => $invoice->id,
            'support_document_kind' => 'factura',
            'billing_kind' => 'normal',
            'currency_code' => $invoice->currency_code ?: 'ARS',
            'payment_method' => $request->input('op_payment_method'),
            'funds_account_id' => $request->input('op_funds_account_id'),
            'imputation_account_id' => $payables?->id,
            'authorizing_user_id' => $user instanceof User ? $user->id : null,
            'observations' => $invoice->observations,
        ]);

        app(PaymentOrderInvoiceImputationService::class)->apply(
            $order,
            $invoice,
            (float) $invoice->total_amount,
            $date
        );
        app(AccountingOutflowService::class)->syncForPaymentOrder($order);
        $order->syncChecks(PaymentOrderCheck::rowsFromInput($request->input('op_checks')));

        return $order;
    }

    protected function paymentOrderSummaryHtml(PaymentOrder $order): string
    {
        return '<div class="alert alert-info mb-0">'
            .'<p class="mb-1"><strong>'.e($order->payment_number).'</strong> · '.e($order->payment_method ?: '—').'</p>'
            .'<p class="mb-1">Proveedor: '.e($order->supplier?->company_name ?: $order->resolvedSupplierName()).'</p>'
            .'<p class="mb-1">Monto: $'.number_format((float) $order->total_amount, 2, ',', '.').'</p>'
            .'<p class="mb-1">Fecha: '.e($order->date?->format('d/m/Y') ?: '—').'</p>'
            .'<p class="mb-0">Cuenta de imputación: '.e($order->imputationAccount?->identifying_label ?: 'Proveedores').'</p>'
            .'</div>';
    }

    /**
     * @param  array<int, string>  $banks
     * @param  array<int, string>  $funds
     */
    protected function immediatePaymentOrderScript(array $banks, array $funds): string
    {
        $payload = json_encode([
            'transfer' => PaymentOrder::METHOD_TRANSFER,
            'petty' => PaymentOrder::METHOD_PETTY_CASH,
            'banks' => $this->accountChoices($banks),
            'funds' => $this->accountChoices($funds),
            'defaultBank' => AccountingAccount::defaultBankAccountId(),
            'defaultFund' => AccountingAccount::defaultPettyCashAccountId(),
        ], JSON_UNESCAPED_UNICODE);

        return <<<HTML
<script>
document.addEventListener('DOMContentLoaded', function () {
    var config = {$payload};
    var payNow = document.querySelector('[name="pay_now"]');
    var methodSelect = document.querySelector('[name="op_payment_method"]');
    var accountSelect = document.querySelector('[name="op_funds_account_id"]');
    if (!payNow) {
        return;
    }

    function textOf(select) {
        if (!select) {
            return '—';
        }
        var option = select.options[select.selectedIndex];
        return option && option.value ? option.textContent : '—';
    }

    function fillSummary() {
        var box = document.getElementById('immediate-payment-order');
        if (!box) {
            return;
        }
        var supplier = document.querySelector('[name="supplier_id"]');
        var number = document.querySelector('[name="invoice_number"]');
        var date = document.querySelector('[name="invoice_date"]');
        var amount = document.querySelector('[name="total_amount"]');
        var order = document.querySelector('[name="purchase_order_id"]');
        box.querySelector('[data-op="supplier"]').textContent = textOf(supplier);
        box.querySelector('[data-op="invoice"]').textContent = number && number.value ? number.value : '—';
        box.querySelector('[data-op="date"]').textContent = date && date.value ? date.value : '—';
        box.querySelector('[data-op="amount"]').textContent = amount && amount.value ? amount.value : '—';
        box.querySelector('[data-op="order"]').textContent = textOf(order);
    }

    function refill(choices, selected, label) {
        if (!accountSelect) {
            return;
        }
        accountSelect.innerHTML = '';
        choices.forEach(function (choice) {
            var option = document.createElement('option');
            option.value = String(choice.id);
            option.textContent = choice.label;
            if (String(choice.id) === String(selected)) {
                option.selected = true;
            }
            accountSelect.appendChild(option);
        });
        var group = document.getElementById('op-funds-account-field');
        var fieldLabel = group ? group.querySelector('label') : null;
        if (fieldLabel) {
            fieldLabel.textContent = label;
        }
        if (window.jQuery && jQuery(accountSelect).hasClass('select2-hidden-accessible')) {
            jQuery(accountSelect).val(selected ? String(selected) : '').trigger('change');
        }
    }

    function applyMethod() {
        if (!methodSelect) {
            return;
        }
        if (methodSelect.value === config.petty) {
            refill(config.funds, config.defaultFund, 'Fondo fijo');
            return;
        }
        refill(config.banks, config.defaultBank, 'Banco');
    }

    function toggle() {
        var show = payNow.value === 'en_el_momento';
        document.querySelectorAll('.js-pay-now').forEach(function (node) {
            node.style.display = show ? '' : 'none';
        });
        if (show) {
            fillSummary();
        }
    }

    ['supplier_id', 'invoice_number', 'invoice_date', 'total_amount', 'purchase_order_id'].forEach(function (name) {
        var field = document.querySelector('[name="' + name + '"]');
        if (!field) {
            return;
        }
        field.addEventListener('change', fillSummary);
        field.addEventListener('input', fillSummary);
    });
    if (methodSelect) {
        if (window.jQuery) {
            jQuery(methodSelect).on('change', applyMethod);
        } else {
            methodSelect.addEventListener('change', applyMethod);
        }
    }
    if (window.jQuery) {
        jQuery(payNow).on('change', toggle);
    } else {
        payNow.addEventListener('change', toggle);
    }
    toggle();
});
</script>
HTML;
    }

    /**
     * @param  array<int, string>  $options
     * @return list<array{id: int, label: string}>
     */
    protected function accountChoices(array $options): array
    {
        $choices = [];
        foreach ($options as $id => $label) {
            $choices[] = ['id' => (int) $id, 'label' => $label];
        }

        return $choices;
    }

    protected function setupShowOperation(): void
    {
        CRUD::addClause('with', ['purchaseOrder', 'supplier', 'paymentOrders', 'accountingAccount', 'fundMovements', 'items']);

        CRUD::column('invoice_number')->label('Número de factura');
        CRUD::column('invoice_date')->label('Fecha')->type('date');
        CRUD::column('total_amount')->label('Monto total')->type('number')->decimals(2)->prefix('$');
        CRUD::column('currency_code')->label('Moneda');
        CRUD::addColumn([
            'name' => 'open_balance',
            'label' => 'Saldo pendiente',
            'type' => 'closure',
            'function' => function (SupplierInvoice $entry) {
                return '$' . number_format($entry->openBalance(), 2);
            },
        ]);
        CRUD::addColumn([
            'name' => 'purchase_order_id',
            'label' => 'Orden de compra',
            'type' => 'closure',
            'function' => function (SupplierInvoice $entry) {
                return $entry->purchase_order_id
                    ? e($entry->purchaseOrder?->number ?? ('OC #'.$entry->purchase_order_id))
                    : '<span class="text-muted">—</span>';
            },
            'escaped' => false,
        ]);
        CRUD::addColumn([
            'name' => 'attachment',
            'label' => 'Adjunto',
            'type' => 'closure',
            'function' => function (SupplierInvoice $entry) {
                if (! $entry->attachment) {
                    return '—';
                }
                $url = \Storage::disk('public')->url($entry->attachment);

                return '<a href="'.e($url).'" target="_blank" rel="noopener">'.e(basename($entry->attachment)).'</a>';
            },
            'escaped' => false,
        ]);
        CRUD::addColumn([
            'name' => 'supplier_id',
            'label' => 'Proveedor',
            'type' => 'select',
            'entity' => 'supplier',
            'attribute' => 'company_name',
            'model' => \App\Models\Supplier::class,
        ]);
        CRUD::addColumn([
            'name' => 'accounting_account_id',
            'label' => 'Imputación contable',
            'type' => 'select',
            'entity' => 'accountingAccount',
            'attribute' => 'identifying_label',
            'model' => AccountingAccount::class,
        ]);
        CRUD::addColumn([
            'name' => 'asiento',
            'label' => 'Asiento',
            'type' => 'closure',
            'escaped' => false,
            'function' => function (SupplierInvoice $entry) {
                $posted = $entry->postedAccountingEntry();
                $label = $posted ? 'Ver asiento '.$posted->entry_number : 'Generar asiento';

                return '<a class="btn btn-sm btn-outline-primary" href="'.e(backpack_url('supplier-invoice/'.$entry->id.'/asiento')).'">'.e($label).'</a>';
            },
        ]);
        CRUD::addColumn([
            'name' => 'invoice_items_list',
            'label' => 'Ítems',
            'type' => 'closure',
            'escaped' => false,
            'function' => function (SupplierInvoice $entry) {
                if ($entry->items->isEmpty()) {
                    return '<p class="text-muted mb-0">Sin ítems cargados.</p>';
                }
                $html = '<div class="table-responsive"><table class="table table-sm table-bordered mb-0"><thead><tr>'
                    .'<th>Descripción</th><th class="text-end">Cantidad</th><th class="text-end">Precio unitario</th><th class="text-end">Subtotal</th></tr></thead><tbody>';
                foreach ($entry->items as $item) {
                    $html .= '<tr><td>'.e($item->description).'</td>'
                        .'<td class="text-end">'.e(number_format((float) $item->quantity, 2, ',', '.')).($item->unit ? ' '.e($item->unit) : '').'</td>'
                        .'<td class="text-end">$'.e(number_format((float) $item->unit_price, 2, ',', '.')).'</td>'
                        .'<td class="text-end">$'.e(number_format($item->subtotal(), 2, ',', '.')).'</td></tr>';
                }

                return $html.'</tbody></table></div>';
            },
        ]);
        CRUD::column('observations')->label('Observaciones');

        CRUD::addColumn([
            'name' => 'imputaciones',
            'label' => 'Imputaciones (órdenes de pago)',
            'type' => 'closure',
            'function' => function (SupplierInvoice $entry) {
                $rows = $entry->paymentOrders()->where('payment_orders.status', '!=', 'Anulada')->get();
                if ($rows->isEmpty()) {
                    return '<p class="text-muted mb-0">Sin imputaciones registradas.</p>';
                }
                $html = '<div class="table-responsive"><table class="table table-sm table-bordered mb-0"><thead><tr>'
                    . '<th>OP</th><th>Tipo</th><th>Monto imputado</th><th>Fecha imputación</th></tr></thead><tbody>';
                foreach ($rows as $po) {
                    $kind = $po->billingKindLabel();
                    $html .= '<tr><td>' . e($po->payment_number) . '</td><td>' . e($kind) . '</td>'
                        . '<td class="text-end">$' . number_format((float) $po->pivot->amount_applied, 2) . '</td>'
                        . '<td>' . e($po->pivot->imputed_at) . '</td></tr>';
                }
                $html .= '</tbody></table></div>';

                return $html;
            },
            'escaped' => false,
        ]);

        $user = backpack_user();
        if ($this->userCanManageSupplierInvoices($user)) {
            CRUD::addColumn([
                'name' => 'fund_movements',
                'label' => 'Egresos',
                'type' => 'closure',
                'escaped' => false,
                'function' => function (SupplierInvoice $entry) {
                    $user = backpack_user();
                    if (! ($user instanceof User && $user->canManageFundMovements())) {
                        return '—';
                    }
                    $rows = $entry->relationLoaded('fundMovements')
                        ? $entry->fundMovements
                        : $entry->fundMovements()->get();
                    $createUrl = backpack_url('fund-movement/create?supplier_invoice_id='.$entry->id);

                    return FundMovementCrudController::htmlRelatedTable($rows, $createUrl);
                },
            ]);
            CRUD::addColumn([
                'name' => 'imputar_action',
                'label' => '',
                'type' => 'closure',
                'function' => function (SupplierInvoice $entry) {
                    $html = '';
                    $user = backpack_user();
                    if ($entry->openBalance() < 0.01) {
                        $html .= '<p class="text-muted mb-2">Factura sin saldo pendiente.</p>';
                    } else {
                        $candidates = app(PaymentOrderInvoiceImputationService::class)
                            ->candidatePaymentOrdersForInvoice($entry);
                        if ($candidates->isEmpty()) {
                            $html .= '<div class="alert alert-warning mb-2">No hay órdenes de pago con saldo imputable del mismo proveedor y moneda. No hace falta que tengan la misma orden de compra.</div>';
                            if ($user instanceof User && $user->canCreatePaymentOrder()) {
                                $html .= '<a href="'.backpack_url('payment-order/create?supplier_id='.$entry->supplier_id.'&supplier_invoice_id='.$entry->id).'" class="btn btn-outline-primary me-1"><i class="la la-plus"></i> Crear orden de pago</a>';
                            }
                        } else {
                            $html .= '<a href="'.backpack_url('supplier-invoice/'.$entry->id.'/imputar').'" class="btn btn-primary me-1"><i class="la la-link"></i> Imputar orden de pago a esta factura</a>';
                        }
                    }

                    return $html !== '' ? $html : '—';
                },
                'escaped' => false,
            ]);
        }
    }

    public function showImputeForm(int $id)
    {
        $user = backpack_user();
        if (! $this->userCanManageSupplierInvoices($user)) {
            abort(403, 'Solo la administradora del instituto, el sector de compras o el administrador del sistema pueden registrar imputaciones.');
        }

        $invoice = SupplierInvoice::with(['purchaseOrder', 'supplier'])->findOrFail($id);
        if ($invoice->openBalance() < 0.01) {
            \Alert::warning('Esta factura no tiene saldo pendiente.')->flash();

            return redirect()->to(backpack_url('supplier-invoice/' . $invoice->id . '/show'));
        }

        $service = app(PaymentOrderInvoiceImputationService::class);
        $candidates = $service->candidatePaymentOrdersForInvoice($invoice);

        if ($candidates->isEmpty()) {
            \Alert::error('No hay órdenes de pago con saldo imputable del mismo proveedor y moneda. Puede crear una OP sin orden de compra.')->flash();

            return redirect()->to(backpack_url('supplier-invoice/' . $invoice->id . '/show'));
        }

        $options = [];
        foreach ($candidates as $po) {
            $cap = $service->remainingImputableCapacityOnPaymentOrder($po);
            $label = $po->payment_number . ' — ' . $po->billingKindLabel()
                . ' — disponible $' . number_format($cap, 2);
            $options[$po->id] = $label;
        }

        $this->data['invoice'] = $invoice;
        $this->data['paymentOrderOptions'] = $options;
        $this->data['title'] = 'Imputar pago a factura ' . $invoice->invoice_number;
        $this->data['breadcrumbs'] = [
            trans('backpack::crud.admin') => backpack_url('dashboard'),
            'Facturas proveedor' => backpack_url('supplier-invoice'),
            $invoice->invoice_number => backpack_url('supplier-invoice/' . $invoice->id . '/show'),
            'Imputar' => false,
        ];

        return view('vendor.backpack.crud.supplier_invoice_impute', $this->data);
    }

    public function storeImputation(int $id, SupplierInvoiceImputeRequest $request)
    {
        $user = backpack_user();
        if (! $this->userCanManageSupplierInvoices($user)) {
            abort(403, 'Solo la administradora del instituto, el sector de compras o el administrador del sistema pueden registrar imputaciones.');
        }

        $invoice = SupplierInvoice::findOrFail($id);
        $validated = $request->validated();

        $paymentOrder = PaymentOrder::findOrFail((int) $validated['payment_order_id']);

        try {
            app(PaymentOrderInvoiceImputationService::class)->apply(
                $paymentOrder,
                $invoice,
                (float) $validated['amount'],
                $validated['imputed_at']
            );
        } catch (\InvalidArgumentException $e) {
            \Alert::error($e->getMessage())->flash();

            return redirect()->back()->withInput();
        }

        \Alert::success('Imputación registrada correctamente.')->flash();

        return redirect()->to(backpack_url('supplier-invoice/' . $invoice->id . '/show'));
    }

    private function userCanManageSupplierInvoices($user): bool
    {
        return $user instanceof User && $user->canManageSupplierInvoices();
    }

    public function purchaseOrders(Request $request)
    {
        $user = backpack_user();
        if (! $this->userCanManageSupplierInvoices($user)) {
            abort(403, 'Solo la administradora del instituto, el sector de compras o el administrador del sistema pueden gestionar facturas de proveedor.');
        }

        $supplierId = (int) $request->query('supplier_id');
        if ($supplierId < 1) {
            return response()->json(['orders' => []]);
        }

        return response()->json([
            'orders' => $this->purchaseOrderChoices($supplierId),
        ]);
    }

    public function purchaseOrderItems(Request $request)
    {
        $user = backpack_user();
        if (! $this->userCanManageSupplierInvoices($user)) {
            abort(403, 'Solo la administradora del instituto, el sector de compras o el administrador del sistema pueden gestionar facturas de proveedor.');
        }

        return response()->json([
            'items' => $this->invoiceItemsFromPurchaseOrder(
                (int) $request->query('purchase_order_id'),
                (int) $request->query('supplier_id')
            ),
        ]);
    }

    public function showEntry(int $id)
    {
        $user = backpack_user();
        if (! $this->userCanManageSupplierInvoices($user)) {
            abort(403, 'Solo la administradora del instituto, el sector de compras o el administrador del sistema pueden gestionar facturas de proveedor.');
        }

        $invoice = SupplierInvoice::with(['supplier', 'accountingAccount', 'purchaseOrder'])->findOrFail($id);
        $accounting = app(SupplierInvoiceAccounting::class);
        $payables = $accounting->payablesAccount();
        $entry = $accounting->postedEntry($invoice);
        $proposal = $accounting->proposedLines($invoice, $payables);
        $keepsSaved = $entry && $entry->manually_adjusted;
        $lines = $keepsSaved ? $accounting->linesFromEntry($entry) : $proposal;
        $formLines = old('lines');
        if (! is_array($formLines)) {
            $formLines = $keepsSaved ? $lines : $proposal;
        }
        $debitLines = [];
        foreach ($formLines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $credit = $this->amountCents($line['credit'] ?? 0);
            $debit = $this->amountCents($line['debit'] ?? 0);
            if ($credit > 0 && $debit < 1) {
                continue;
            }
            $debitLines[] = $line;
        }
        if ($debitLines === []) {
            $debitLines[] = $proposal[0];
        }

        $missingImputation = ($debitLines[0]['accounting_account_id'] ?? '') === '' || ($debitLines[0]['accounting_account_id'] ?? null) === null;
        $periodError = AccountingPeriod::entryDateError($invoice->invoice_date?->toDateString() ?: now()->toDateString());

        $this->data['title'] = 'Asiento de la factura '.$invoice->invoice_number;
        $this->data['breadcrumbs'] = [
            trans('backpack::crud.admin') => backpack_url('dashboard'),
            'Facturas proveedor' => backpack_url('supplier-invoice'),
            $invoice->invoice_number => backpack_url('supplier-invoice/'.$invoice->id.'/show'),
            'Asiento' => false,
        ];
        $this->data['invoice'] = $invoice;
        $this->data['entry'] = $entry;
        $this->data['payables'] = $payables;
        $this->data['lines'] = $lines;
        $this->data['debitLines'] = $debitLines;
        $accounts = AccountingAccount::optionsForSelect($invoice->accounting_account_id ? (int) $invoice->accounting_account_id : null);
        foreach ($debitLines as $line) {
            $accountId = (int) ($line['accounting_account_id'] ?? 0);
            if ($accountId > 0 && ! array_key_exists($accountId, $accounts)) {
                $extra = AccountingAccount::query()->whereKey($accountId)->where('is_grouping', false)->first();
                if ($extra) {
                    $accounts[$extra->id] = $extra->identifying_label;
                }
            }
        }
        if ($payables) {
            unset($accounts[$payables->id]);
        }
        $this->data['accounts'] = $accounts;
        $this->data['showEditor'] = $missingImputation || session()->has('errors') || request()->boolean('editar');
        $savedCredit = $entry ? (int) round((float) $entry->lines->sum('credit') * 100) : 0;
        $invoiceCents = (int) round((float) $invoice->total_amount * 100);
        $this->data['keepsSaved'] = $keepsSaved;
        $this->data['amountDiffers'] = $keepsSaved && $savedCredit !== $invoiceCents;
        $this->data['periodError'] = $periodError;
        $this->data['description'] = $accounting->description($invoice);
        $this->data['canViewJournal'] = $user instanceof User && $user->canViewAccounting();
        $paymentOrder = $this->activePaymentOrder($invoice);
        $this->data['paymentEntry'] = $paymentOrder
            ? app(PaymentOrderAccounting::class)->present($paymentOrder, false)
            : null;

        return view('admin.supplier-invoice.entry', $this->data);
    }

    public function storeEntry(int $id, Request $request)
    {
        $user = backpack_user();
        if (! $this->userCanManageSupplierInvoices($user)) {
            abort(403, 'Solo la administradora del instituto, el sector de compras o el administrador del sistema pueden gestionar facturas de proveedor.');
        }

        $invoice = SupplierInvoice::with('supplier')->findOrFail($id);
        $accounting = app(SupplierInvoiceAccounting::class);
        $edited = $request->boolean('edited');
        $existing = $accounting->postedEntry($invoice);

        if (! $edited && $existing && $existing->manually_adjusted) {
            \Alert::success('El asiento '.$existing->entry_number.' se mantiene como fue editado.')->flash();

            return redirect()->to(backpack_url('supplier-invoice/'.$invoice->id.'/show'));
        }

        try {
            $entry = $accounting->store($invoice, (array) $request->input('lines', []), $edited, $user instanceof User ? $user : null);
        } catch (RuntimeException $exception) {
            return redirect()
                ->to(backpack_url('supplier-invoice/'.$invoice->id.'/asiento?editar=1'))
                ->withInput()
                ->withErrors(['lines' => $exception->getMessage()]);
        }

        \Alert::success('El asiento '.$entry->entry_number.' quedó registrado.')->flash();

        $paymentOrder = $this->activePaymentOrder($invoice);
        if ($paymentOrder && ! app(PaymentOrderAccounting::class)->postedEntry($paymentOrder)) {
            return redirect()->to(backpack_url('payment-order/'.$paymentOrder->id.'/asiento'));
        }

        return redirect()->to(backpack_url('supplier-invoice/'.$invoice->id.'/show'));
    }

    /**
     * @return list<array{purchase_order_detail_id: int|string, input_id: int|string, description: string, unit: string, quantity: string, unit_price: string}>
     */
    protected function invoiceItemsForForm(): array
    {
        $old = old('items');
        if (is_array($old)) {
            return array_values(array_filter($old, 'is_array'));
        }

        if ($this->crud->getOperation() === 'update') {
            $entry = $this->crud->getCurrentEntry();
            if (! $entry instanceof SupplierInvoice) {
                return [];
            }

            $entry->loadMissing('items');
            if ($entry->items->isNotEmpty()) {
                return $entry->items->map(fn ($item) => [
                    'purchase_order_detail_id' => $item->purchase_order_detail_id ?: '',
                    'input_id' => $item->input_id ?: '',
                    'description' => (string) $item->description,
                    'unit' => (string) ($item->unit ?? ''),
                    'quantity' => number_format((float) $item->quantity, 2, '.', ''),
                    'unit_price' => number_format((float) $item->unit_price, 2, '.', ''),
                ])->all();
            }

            if ($entry->purchase_order_id && $entry->supplier_id) {
                return $this->invoiceItemsFromPurchaseOrder((int) $entry->purchase_order_id, (int) $entry->supplier_id);
            }

            return [];
        }

        $orderId = (int) request()->query('purchase_order_id');
        $supplierId = (int) request()->query('supplier_id');
        if ($orderId > 0 && $supplierId > 0) {
            return $this->invoiceItemsFromPurchaseOrder($orderId, $supplierId);
        }

        return [];
    }

    /**
     * @return list<array{purchase_order_detail_id: int, input_id: int|null, description: string, unit: string, quantity: string, unit_price: string}>
     */
    protected function invoiceItemsFromPurchaseOrder(int $orderId, int $supplierId): array
    {
        if ($orderId < 1 || $supplierId < 1) {
            return [];
        }

        $order = PurchaseOrder::query()->with(['details.input'])->find($orderId);
        if (! $order) {
            return [];
        }

        $belongs = (int) $order->supplier_id === $supplierId
            || $order->details->contains(fn ($detail) => (int) $detail->supplier_id === $supplierId);
        if (! $belongs) {
            return [];
        }

        $items = [];
        foreach ($order->details as $detail) {
            $lineSupplier = $detail->supplier_id ? (int) $detail->supplier_id : (int) $order->supplier_id;
            if ($lineSupplier !== $supplierId) {
                continue;
            }

            $items[] = [
                'purchase_order_detail_id' => (int) $detail->id,
                'input_id' => $detail->input_id ? (int) $detail->input_id : null,
                'description' => trim((string) ($detail->input?->name ?: 'Ítem')),
                'unit' => trim((string) ($detail->input?->unit ?: '')),
                'quantity' => number_format((float) $detail->quantity, 2, '.', ''),
                'unit_price' => number_format((float) ($detail->getAttributes()['unit_price'] ?? 0), 2, '.', ''),
            ];
        }

        return $items;
    }

    protected function syncInvoiceItems(SupplierInvoice $invoice, Request $request): void
    {
        $rows = $request->input('items', []);
        if (! is_array($rows)) {
            $rows = [];
        }

        $invoice->items()->delete();
        $position = 0;
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $description = trim((string) ($row['description'] ?? ''));
            if ($description === '') {
                continue;
            }

            $unit = trim((string) ($row['unit'] ?? '')) ?: null;
            $product = $this->findOrCreateProductForInvoiceItem($description, $unit);

            $invoice->items()->create([
                'purchase_order_detail_id' => ((int) ($row['purchase_order_detail_id'] ?? 0)) ?: null,
                'input_id' => ((int) ($row['input_id'] ?? 0)) ?: null,
                'product_id' => $product->id,
                'description' => $description,
                'unit' => $unit,
                'quantity' => (float) ($row['quantity'] ?? 1),
                'unit_price' => (float) ($row['unit_price'] ?? 0),
                'position' => $position,
            ]);
            $position++;
        }
    }

    protected function findOrCreateProductForInvoiceItem(string $name, ?string $unit): Product
    {
        $product = Product::query()->where('name', $name)->first();
        if ($product) {
            return $product;
        }

        $categoryId = (int) (Category::query()->orderBy('id')->value('id') ?: 0);
        if ($categoryId < 1) {
            throw new RuntimeException('No hay una categoría para crear el producto de la factura.');
        }

        return Product::query()->create([
            'name' => $name,
            'description' => $name,
            'unit_measurement' => $unit ?: 'unidad',
            'minimum_stock' => 0,
            'category_id' => $categoryId,
        ]);
    }

    /**
     * @return array<int|string, string>
     */
    protected function purchaseOrderOptionsForSupplier(?int $supplierId): array
    {
        if (! $supplierId) {
            return [];
        }

        $options = [];
        foreach ($this->purchaseOrderChoices($supplierId) as $order) {
            $options[$order['id']] = $order['label'];
        }

        return $options;
    }

    /**
     * @return list<array{id: int, number: string, amount: string, label: string}>
     */
    protected function purchaseOrderChoices(int $supplierId): array
    {
        return PurchaseOrder::query()
            ->with('details')
            ->where(function ($query) use ($supplierId) {
                $query->where('supplier_id', $supplierId)
                    ->orWhereHas('details', fn ($details) => $details->where('supplier_id', $supplierId));
            })
            ->orderByDesc('id')
            ->limit(400)
            ->get()
            ->map(function (PurchaseOrder $order) use ($supplierId) {
                $amount = $order->amountForSupplier($supplierId);

                return [
                    'id' => $order->id,
                    'number' => $order->number,
                    'amount' => number_format($amount, 2, '.', ''),
                    'label' => $order->number.' — $'.number_format($amount, 2, ',', '.'),
                ];
            })
            ->all();
    }

    protected function amountCents(mixed $amount): int
    {
        if (is_int($amount) || is_float($amount)) {
            return (int) round(((float) $amount) * 100);
        }
        $value = trim(str_replace(' ', '', (string) $amount));
        if ($value === '') {
            return 0;
        }
        if (str_contains($value, ',') && str_contains($value, '.')) {
            $value = str_replace('.', '', $value);
        }
        $value = str_replace(',', '.', $value);

        return (int) round(((float) $value) * 100);
    }

    /**
     * Al cambiar el proveedor, propone su cuenta contable. En edición no pisa el valor ya guardado hasta que cambien el proveedor.
     */
    protected function accountingAccountFromSupplierScript(): string
    {
        $map = Supplier::query()
            ->whereNotNull('accounting_account_id')
            ->pluck('accounting_account_id', 'id');

        $json = json_encode((object) $map->all(), JSON_UNESCAPED_UNICODE);
        $isUpdate = $this->crud->getOperation() === 'update' ? 'true' : 'false';

        return <<<HTML
<script>
document.addEventListener('DOMContentLoaded', function () {
    var supplierAccounts = {$json};
    var isUpdate = {$isUpdate};
    var supplierSelect = document.querySelector('[name="supplier_id"]');
    var accountSelect = document.querySelector('[name="accounting_account_id"]');
    if (!supplierSelect || !accountSelect) {
        return;
    }

    function applySupplierAccount() {
        var supplierId = supplierSelect.value;
        var accountId = supplierAccounts[supplierId];
        accountSelect.value = (accountId === undefined || accountId === null) ? '' : String(accountId);
        if (window.jQuery) {
            jQuery(accountSelect).trigger('change');
        }
    }

    if (window.jQuery) {
        jQuery(supplierSelect).on('change', applySupplierAccount);
    } else {
        supplierSelect.addEventListener('change', applySupplierAccount);
    }

    if (!isUpdate && supplierSelect.value && !accountSelect.value) {
        applySupplierAccount();
    }
});
</script>
HTML;
    }

    protected function purchaseOrderAmountScript(?int $supplierId): string
    {
        $amounts = [];
        if ($supplierId) {
            foreach ($this->purchaseOrderChoices($supplierId) as $order) {
                $amounts[$order['id']] = $order['amount'];
            }
        }
        $json = json_encode((object) $amounts, JSON_UNESCAPED_UNICODE);
        $url = json_encode(backpack_url('supplier-invoice/ordenes'), JSON_UNESCAPED_UNICODE);

        return <<<HTML
<script>
document.addEventListener('DOMContentLoaded', function () {
    var amounts = {$json};
    var ordersUrl = {$url};
    var supplierSelect = document.querySelector('[name="supplier_id"]');
    var orderSelect = document.querySelector('[name="purchase_order_id"]');
    var amountInput = document.querySelector('[name="total_amount"]');
    if (!supplierSelect || !orderSelect || !amountInput) {
        return;
    }

    function amountFor(id) {
        var option = orderSelect.querySelector('option[value="' + id + '"]');
        if (option && option.dataset.amount) {
            return option.dataset.amount;
        }
        return amounts[id] === undefined ? '' : amounts[id];
    }

    function applyAmount() {
        var amount = amountFor(orderSelect.value);
        if (amount === '' || amount === null) {
            return;
        }
        amountInput.value = Number(amount).toFixed(2);
    }

    function refill(orders, selected) {
        orderSelect.dataset.silent = '1';
        orderSelect.innerHTML = '';
        var empty = document.createElement('option');
        empty.value = '';
        empty.textContent = '—';
        orderSelect.appendChild(empty);
        orders.forEach(function (order) {
            var option = document.createElement('option');
            option.value = String(order.id);
            option.textContent = order.label;
            option.dataset.amount = order.amount;
            amounts[String(order.id)] = order.amount;
            if (String(order.id) === String(selected)) {
                option.selected = true;
            }
            orderSelect.appendChild(option);
        });
        if (window.jQuery && jQuery(orderSelect).hasClass('select2-hidden-accessible')) {
            jQuery(orderSelect).val(selected ? String(selected) : '').trigger('change');
        }
        delete orderSelect.dataset.silent;
        if (orderSelect.value) {
            applyAmount();
        }
    }

    function loadOrders() {
        var supplierId = supplierSelect.value;
        var previous = orderSelect.value;
        if (!supplierId) {
            refill([], '');
            return;
        }
        fetch(ordersUrl + '?supplier_id=' + encodeURIComponent(supplierId), {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        }).then(function (response) {
            return response.json();
        }).then(function (payload) {
            var orders = payload.orders || [];
            var stillThere = orders.some(function (order) {
                return String(order.id) === String(previous);
            });
            refill(orders, stillThere ? previous : '');
        }).catch(function () {});
    }

    function onOrderChange() {
        if (orderSelect.dataset.silent) {
            return;
        }
        applyAmount();
    }

    if (window.jQuery) {
        jQuery(supplierSelect).on('change', loadOrders);
        jQuery(orderSelect).on('change', onOrderChange);
    } else {
        supplierSelect.addEventListener('change', loadOrders);
        orderSelect.addEventListener('change', onOrderChange);
    }

    if (!amountInput.value && orderSelect.value) {
        applyAmount();
    }
});
</script>
HTML;
    }
}
