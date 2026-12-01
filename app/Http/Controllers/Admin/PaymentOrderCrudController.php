<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\PaymentOrderInvoiceImputeRequest;
use App\Http\Requests\PaymentOrderRequest;
use App\Models\AccountingAccount;
use App\Models\OpDetail;
use App\Models\PaymentOrder;
use App\Models\PaymentOrderCheck;
use App\Models\Remito;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\AccountingOutflowService;
use App\Services\PaymentOrderAccounting;
use App\Services\PaymentOrderInvoiceImputationService;
use App\Services\SupplierInvoiceAccounting;
use Backpack\CRUD\app\Http\Controllers\CrudController;
use Backpack\CRUD\app\Library\CrudPanel\CrudPanelFacade as CRUD;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Class PaymentOrderCrudController
 * @package App\Http\Controllers\Admin
 * @property-read \Backpack\CRUD\app\Library\CrudPanel\CrudPanel $crud
 */
class PaymentOrderCrudController extends CrudController
{
    /** @var list<array{id: int, open: string, total: string}> */
    protected array $invoiceAmountChoices = [];
    use \Backpack\CRUD\app\Http\Controllers\Operations\ListOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\CreateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\ShowOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\UpdateOperation {
        edit as protected backpackEdit;
        update as protected backpackUpdate;
    }

    /**
     * Configure the CrudPanel object. Apply settings to all operations.
     * 
     * @return void
     */
    public function setup()
    {
        // Bloquear acceso para role_responsable_area
        $user = backpack_user();
        if ($user && ! ($user instanceof User && $user->isAdminSistema()) && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            abort(403, 'No tienes permiso para acceder a órdenes de pago.');
        }

        if ($user instanceof User && ! $user->canCreatePaymentOrder()) {
            CRUD::denyAccess('create');
        }
        
        CRUD::setModel(\App\Models\PaymentOrder::class);
        CRUD::setRoute(config('backpack.base.route_prefix') . '/payment-order');
        CRUD::setEntityNameStrings('orden de pago', 'ordenes de pago');
    }

    /**
     * Define what happens when the List operation is loaded.
     * 
     * @see  https://backpackforlaravel.com/docs/crud-operation-list-entries
     * @return void
     */
    protected function setupListOperation()
    {
        // Habilitar tabla responsiva
        CRUD::enableResponsiveTable();
        
        // Las órdenes de pago no se eliminan; solo se pueden anular (solo la administradora).
        CRUD::removeButton('delete');
        CRUD::addClause('with', ['supplier', 'purchase_order.supplier', 'imputationAccount']);

        // Ocultar crear/editar para admin institucional / apoderado / representante legal, salvo que también sea responsable de compras (cuenta típica «compras» del seeder).
        $user = backpack_user();
        $esSoloPerfilRestringidoSinCompras = $user instanceof User
            && ! $user->isAdminSistema()
            && ! $user->hasResponsableComprasRole()
            && (
                $user->hasRole('role_admin_institucion', 'backpack')
                || $user->hasRole('role_apoderado', 'backpack')
                || $user->hasRole('role_representante_legal', 'backpack')
            );
        if ($esSoloPerfilRestringidoSinCompras) {
            CRUD::removeButton('update');
        }

        // Reemplazar botón Editar por uno que se oculta cuando está anulada
        CRUD::removeButton('update');
        CRUD::addButton('line', 'update', 'view', 'crud::buttons.payment_order_update', 'end');
        // Botón Anular: solo administradora (role_admin_institucion), solo si no está anulada
        CRUD::addButton('line', 'anular', 'view', 'crud::buttons.payment_order_anular', 'end');
        CRUD::addButton('line', 'imputar', 'view', 'crud::buttons.payment_order_impute', 'end');

        CRUD::column('payment_number')->label('Número');
        CRUD::column('date')->label('Fecha');
        CRUD::column('total_amount')->label('Monto Total');
        CRUD::addColumn([
            'name' => 'currency_code',
            'label' => 'Moneda',
            'type' => 'closure',
            'function' => function (PaymentOrder $entry) {
                $c = strtoupper(trim((string) ($entry->currency_code ?? '')));

                return e($c !== '' ? $c : 'ARS');
            },
        ]);
        CRUD::addColumn([
            'name' => 'billing_kind',
            'label' => 'Tipo',
            'type' => 'closure',
            'function' => function ($entry) {
                $label = $entry->billingKindLabel();
                $class = $entry->billing_kind === 'anticipo' ? 'bg-info' : ($entry->isPartial() ? 'bg-warning' : 'bg-secondary');

                return '<span class="badge '.$class.'">'.e($label).'</span>';
            },
            'escaped' => false,
        ]);
        CRUD::column('status')->label('Estado');
        CRUD::addColumn([
            'name' => 'supplier_id',
            'label' => 'Proveedor',
            'type' => 'closure',
            'function' => function (PaymentOrder $entry) {
                return e($entry->resolvedSupplierName());
            },
        ]);
        CRUD::addColumn([
            'name' => 'imputation_account_id',
            'label' => 'Cuenta imputación',
            'type' => 'select',
            'entity' => 'imputationAccount',
            'attribute' => 'identifying_label',
            'model' => AccountingAccount::class,
        ]);
        CRUD::addColumn([
            'name' => 'purchase_order_id',
            'label' => 'Orden de Compra',
            'type' => 'select',
            'entity' => 'purchase_order',
            'attribute' => 'number',
            'model' => 'App\Models\PurchaseOrder',
        ]);
        CRUD::addColumn([
            'name' => 'authorizing_user_id',
            'label' => 'Autoriza',
            'type' => 'select',
            'entity' => 'user',
            'attribute' => 'name',
            'model' => 'App\Models\User',
        ]);
        /*CRUD::addColumn([
            'name' => 'observations',
            'label' => 'Observaciones',
            'type' => 'text',
            'limit' => 50,
        ]);*/
        
        // Add PDF button
        CRUD::addButton('line', 'pdf', 'view', 'crud::buttons.payment_order_pdf', 'end');

        // Filtro personalizado por número usando parámetros de URL
        if (request()->has('numero')) {
            $numero = request()->get('numero');
            if ($numero) {
                CRUD::addClause('where', 'payment_number', 'like', '%' . $numero . '%');
            }
        }

        // Filtro personalizado por fecha usando parámetros de URL
        if (request()->has('fecha')) {
            $fecha = request()->get('fecha');
            if ($fecha) {
                CRUD::addClause('whereDate', 'date', $fecha);
            }
        }

        // Filtro personalizado por estado usando parámetros de URL
        if (request()->has('estado')) {
            $estado = request()->get('estado');
            if ($estado) {
                CRUD::addClause('where', 'status', $estado);
            }
        }

        // Filtro personalizado por orden de compra usando parámetros de URL
        if (request()->has('orden_compra')) {
            $ordenCompraId = request()->get('orden_compra');
            if ($ordenCompraId) {
                CRUD::addClause('where', 'purchase_order_id', $ordenCompraId);
            }
        }
        
        /**
         * Columns can be defined using the fluent syntax:
         * - CRUD::column('price')->type('number');
         */
    }

    /**
     * Al crear una orden de pago, asigna un número consecutivo dentro de una transacción.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function store()
    {
        $this->crud->hasAccessOrFail('create');

        $user = backpack_user();
        if (! $user instanceof User || ! $user->canCreatePaymentOrder()) {
            \Alert::error('No tienes permiso para crear órdenes de pago.')->flash();

            return redirect()->back()->withInput();
        }

        return DB::transaction(function () {
            $request = $this->crud->validateRequest();
            $this->crud->registerFieldEvents();

            $request->merge(['payment_number' => PaymentOrder::getNextPaymentNumber()]);

            $data = $this->crud->getStrippedSaveRequest($request);
            $paymentDetailsRaw = $request->input('payment_details', []);
            unset($data['payment_details']);
            $data = $this->fillSupplierFromPurchaseOrder($data);

            $item = $this->crud->create($data);
            $this->data['entry'] = $this->crud->entry = $item;

            $this->syncOpDetailsFromRequest(
                $item,
                is_array($paymentDetailsRaw) ? $paymentDetailsRaw : [],
                (string) ($request->input('payment_method') ?? '')
            );

            if ($item->purchase_order_id) {
                \App\Models\PurchaseOrder::find($item->purchase_order_id)?->markAsRecibidaIfHasConformeReception();
            }

            app(AccountingOutflowService::class)->syncForPaymentOrder($item);
            $this->syncPartialPayment($item);
            $item->syncChecks(PaymentOrderCheck::rowsFromInput($request->input('checks')));

            \Alert::success(trans('backpack::crud.insert_success'))->flash();

            return redirect()->to(backpack_url('payment-order/'.$item->getKey().'/asiento'));
        });
    }

    /**
     * Define what happens when the Create operation is loaded.
     * 
     * @see https://backpackforlaravel.com/docs/crud-operation-create
     * @return void
     */
    protected function setupCreateOperation()
    {
        CRUD::setValidation(PaymentOrderRequest::class);
        
        // OC: desde URL, desde el registro en edición, o desde el select (solo persistido en update)
        $purchaseOrderId = request()->get('purchase_order_id');
        $supplierId = request()->get('supplier_id');
        $entry = $this->crud->getCurrentEntry();
        if ($entry instanceof PaymentOrder && $entry->exists) {
            $purchaseOrderId = $purchaseOrderId ?: $entry->purchase_order_id;
            $supplierId = $supplierId ?: $entry->supplier_id;
        }
        $purchaseOrder = null;
        $defaultTotal = 0;

        if ($purchaseOrderId) {
            $purchaseOrder = \App\Models\PurchaseOrder::with(['details', 'supplierInvoices.supplier'])->find($purchaseOrderId);
        if ($purchaseOrder) {
            $defaultTotal = $purchaseOrder->total ?? 0;
            $supplierId = $supplierId ?: $purchaseOrder->supplier_id;
        }
        }
        
        $nro = PaymentOrder::getNextPaymentNumberPreview();
        CRUD::addField([
            'name'  => 'payment_number',
            'label' => 'Número',
            'type'  => 'text',
            'default' => $nro,
            'attributes' => [
                'readonly' => 'readonly',
            ],
        ]);
        CRUD::field('date')->label('Fecha');
        CRUD::addField([
            'name' => 'billing_kind',
            'label' => 'Tipo de orden de pago',
            'type' => 'select_from_array',
            'options' => [
                'normal' => 'Normal (cancela deuda al imputarse a la factura)',
                'parcial' => 'Pago parcial',
                'anticipo' => 'Anticipo (pago sin factura; genera crédito hasta imputar)',
            ],
            'default' => 'normal',
            'allows_null' => false,
            'hint' => 'Pago parcial: el monto es la parte que se paga ahora. Arranca en el saldo de la factura y se puede bajar.',
        ]);
        $this->addSupportDocumentFields($entry instanceof PaymentOrder ? $entry : null, $purchaseOrderId ? (int) $purchaseOrderId : null, $supplierId ? (int) $supplierId : null);
        CRUD::addField([
            'name' => 'total_amount',
            'label' => 'Monto Total',
            'type' => 'number',
            'default' => $defaultTotal,
            'attributes' => ['step' => '0.01', 'min' => '0.01', 'id' => 'total_amount'],
            'hint' => 'En pago parcial se puede modificar. No puede superar el saldo de la factura ni el total de la orden de compra.',
        ]);
        CRUD::addField([
            'name' => 'partial_amount_script',
            'type' => 'custom_html',
            'label' => false,
            'wrapper' => false,
            'value' => $this->partialAmountScript(),
        ]);
        CRUD::addField([
            'name' => 'status',
            'label' => 'Estado',
            'type' => 'select_from_array',
            'options' => [
                'Pendiente' => 'Pendiente',
                'Ejecutada' => 'Ejecutada',
                'Anulada' => 'Anulada',
            ],
            'default' => 'Pendiente',
            'allows_null' => false,
        ]);
        CRUD::addField([
            'name' => 'purchase_order_id',
            'label' => 'Orden de Compra (opcional)',
            'type' => 'select',
            'entity' => 'purchase_order',
            'attribute' => 'number',
            'model' => 'App\Models\PurchaseOrder',
            'default' => $purchaseOrderId,
            'allows_null' => true,
            'hint' => 'No es obligatoria. Para un servicio o gasto sin compra (ej. internet, honorarios) deje este campo vacío y elija el proveedor.',
            'attributes' => ($purchaseOrderId && ! ($entry instanceof PaymentOrder && $entry->exists && ! $entry->purchase_order_id)) ? [] : [],
        ]);
        CRUD::addField([
            'name' => 'supplier_id',
            'label' => 'Proveedor',
            'type' => 'select',
            'entity' => 'supplier',
            'attribute' => 'company_name',
            'model' => 'App\Models\Supplier',
            'default' => $supplierId,
            'allows_null' => true,
            'hint' => 'Obligatorio si no hay orden de compra. Si elige una OC, se toma el proveedor de esa compra.',
        ]);
        
        // Mostrar información de la orden de compra si viene desde ahí
        if ($purchaseOrder) {
            CRUD::addField([
                'name' => 'purchase_order_info',
                'label' => 'Información de la Orden de Compra',
                'type' => 'custom_html',
                'value' => '<div class="alert alert-info">
                    <strong>Orden de Compra:</strong> ' . e($purchaseOrder->number) . '<br>
                    <strong>Proveedor:</strong> ' . e($purchaseOrder->supplier_display_name) . '<br>
                    <strong>Total de la Orden:</strong> $' . number_format($purchaseOrder->total ?? 0, 2) . '
                </div>',
            ]);
            CRUD::addField([
                'name' => 'oc_supplier_invoices_summary',
                'label' => 'Facturas e imputaciones (contexto OC)',
                'type' => 'custom_html',
                'value' => $this->htmlPurchaseOrderInvoicesSummary($purchaseOrder),
            ]);
        }
        if ($entry instanceof PaymentOrder && $entry->exists) {
            CRUD::addField([
                'name' => 'payment_order_imputaciones_summary',
                'label' => 'Imputaciones desde esta orden de pago',
                'type' => 'custom_html',
                'value' => $this->htmlPaymentOrderImputacionesSummary($entry),
            ]);
            $user = backpack_user();
            if ($user instanceof User && $user->canManageSupplierInvoices() && $entry->status !== 'Anulada') {
                CRUD::addField([
                    'name' => 'payment_order_imputar_action',
                    'label' => 'Imputar a factura',
                    'type' => 'custom_html',
                    'value' => $this->htmlPaymentOrderImputarAction($entry),
                ]);
            }
        }
        CRUD::addField([
            'name' => 'authorizing_user_id',
            'label' => 'Autoriza',
            'type' => 'select',
            'entity' => 'user',
            'attribute' => 'name',
            'model' => 'App\Models\User',
        ]);
        CRUD::addField([
            'name' => 'observations',
            'label' => 'Observaciones',
            'type' => 'textarea',
            'attributes' => [
                'rows' => 3,
                'placeholder' => 'Ingrese observaciones adicionales...'
            ],
        ]);
        $savedFundsId = $entry instanceof PaymentOrder && $entry->exists && $entry->funds_account_id
            ? (int) $entry->funds_account_id
            : null;
        $savedFunds = $savedFundsId ? AccountingAccount::query()->find($savedFundsId) : null;
        $paymentMethod = PaymentOrder::METHOD_TRANSFER;
        if ($entry instanceof PaymentOrder && $entry->exists) {
            if ($entry->payment_method === PaymentOrder::METHOD_CHECK) {
                $paymentMethod = PaymentOrder::METHOD_CHECK;
            } elseif ($entry->payment_method === PaymentOrder::METHOD_PETTY_CASH || AccountingAccount::isPettyCashAccount($savedFunds)) {
                $paymentMethod = PaymentOrder::METHOD_PETTY_CASH;
            }
        }
        $fundOptions = $paymentMethod === PaymentOrder::METHOD_PETTY_CASH
            ? AccountingAccount::pettyCashOptions($savedFundsId)
            : AccountingAccount::bankOptions($savedFundsId);
        $defaultFundsId = $savedFundsId ?: (
            $paymentMethod === PaymentOrder::METHOD_PETTY_CASH
                ? AccountingAccount::defaultPettyCashAccountId()
                : AccountingAccount::defaultBankAccountId()
        );

        CRUD::addField([
            'name' => 'payment_method',
            'label' => 'Forma de Pago',
            'type' => 'select_from_array',
            'options' => [
                PaymentOrder::METHOD_TRANSFER => PaymentOrder::METHOD_TRANSFER,
                PaymentOrder::METHOD_CHECK => PaymentOrder::METHOD_CHECK,
                PaymentOrder::METHOD_PETTY_CASH => PaymentOrder::METHOD_PETTY_CASH,
            ],
            'default' => $paymentMethod,
            'allows_null' => false,
        ]);
        CRUD::addField([
            'name' => 'funds_account_id',
            'label' => $paymentMethod === PaymentOrder::METHOD_PETTY_CASH ? 'Fondo fijo' : 'Banco',
            'type' => 'select_from_array',
            'options' => $fundOptions,
            'allows_null' => true,
            'default' => $defaultFundsId,
            'wrapper' => ['id' => 'funds-account-field'],
        ]);
        CRUD::addField([
            'name' => 'payment_method_accounts_script',
            'type' => 'custom_html',
            'label' => false,
            'wrapper' => false,
            'value' => $this->paymentMethodAccountsScript(),
        ]);
        $savedChecks = is_array(old('checks'))
            ? PaymentOrderCheck::rowsFromInput(old('checks'))
            : ($entry instanceof PaymentOrder && $entry->exists
                ? $entry->checks()->get()->map(fn (PaymentOrderCheck $check) => [
                    'number' => $check->number,
                    'payment_date' => $check->payment_date?->toDateString(),
                    'amount' => number_format((float) $check->amount, 2, '.', ''),
                ])->all()
                : []);
        CRUD::addField([
            'name' => 'checks_loader',
            'type' => 'custom_html',
            'label' => false,
            'wrapper' => false,
            'value' => view('admin.payment-order.checks', [
                'prefix' => 'payment',
                'methodName' => 'payment_method',
                'amountName' => 'total_amount',
                'fieldName' => 'checks',
                'method' => $paymentMethod,
                'checks' => $savedChecks,
            ])->render(),
        ]);
        $payables = app(SupplierInvoiceAccounting::class)->payablesAccount();
        CRUD::addField([
            'name' => 'accounting_outflow_hint',
            'label' => 'Impacto contable del egreso',
            'type' => 'custom_html',
            'value' => $payables
                ? '<div class="alert alert-info mb-0"><p class="mb-0">Con la factura cargada, la orden de pago imputa a <strong>'.e($payables->identifying_label).'</strong>. Al ejecutarla, el debe es Proveedores y el haber es el banco o el fondo fijo.</p></div>'
                : '<div class="alert alert-warning mb-0"><p class="mb-0">No está la cuenta Proveedores en el plan de cuentas. No se puede generar la orden de pago.</p></div>',
        ]);
        CRUD::addField([
            'name' => 'imputation_account_id',
            'label' => 'Cuenta de imputación',
            'type' => 'select_from_array',
            'options' => $payables ? [$payables->id => $payables->identifying_label] : [],
            'allows_null' => false,
            'default' => $payables?->id,
            'value' => $payables?->id,
            'hint' => 'Si la factura ya está cargada, la imputación es Proveedores. Sin factura no se puede generar la orden de pago.',
        ]);
        CRUD::addField([
            'name' => 'payment_date',
            'label' => 'Fecha de Pago',
            'type' => 'date',
        ]);

        CRUD::addField([
            'name' => 'payment_details',
            'label' => 'Detalle de pagos (opcional: varias cuotas o parcialidades)',
            'type' => 'view',
            'view' => 'vendor.backpack.crud.fields.payment_order_op_details',
            'fake' => true,
            'rows' => [],
            'hint' => 'Si agrega líneas, la suma de los montos debe coincidir con el <strong>monto total</strong> de la cabecera. Si no agrega líneas, use solo el monto total. Si queda vacío el método por línea, se usa la forma de pago de la cabecera.',
        ]);

        $currencyCode = 'ARS';
        if ($entry instanceof PaymentOrder && $entry->exists) {
            $currencyCode = strtoupper(trim((string) ($entry->currency_code ?? ''))) ?: 'ARS';
        }
        CRUD::addField([
            'name' => 'currency_code',
            'type' => 'hidden',
            'value' => $currencyCode,
            'default' => $currencyCode,
            'label' => false,
            'wrapper' => false,
        ]);

        /**
         * Fields can be defined using the fluent syntax:
         * - CRUD::field('price')->type('number');
         */
    }

    /**
     * Define what happens when the Update operation is loaded.
     * 
     * @see https://backpackforlaravel.com/docs/crud-operation-update
     * @return void
     */
    protected function setupUpdateOperation()
    {
        $this->setupCreateOperation();

        $entry = $this->crud->getCurrentEntry();
        if ($entry instanceof PaymentOrder) {
            $entry->load('opDetails');
            $default = $entry->opDetails->map(function (OpDetail $d) {
                return [
                    'concept' => $d->concept,
                    'amount' => (string) $d->amount,
                    'method_payment' => $d->method_payment,
                    'expiration_date' => $d->expiration_date ? $d->expiration_date->format('Y-m-d') : '',
                    'actual_payment_date' => $d->actual_payment_date ? $d->actual_payment_date->format('Y-m-d') : '',
                ];
            })->toArray();
            CRUD::modifyField('payment_details', ['rows' => $default]);
        }
    }

    /**
     * No se puede editar una orden de pago anulada.
     */
    public function edit($id)
    {
        $entry = PaymentOrder::findOrFail($id);
        if ($entry->status === 'Anulada') {
            abort(403, 'No se puede editar una orden de pago anulada.');
        }

        return $this->backpackEdit($id);
    }

    /**
     * No se puede actualizar una orden de pago anulada.
     */
    public function update()
    {
        $id = request()->input($this->crud->model->getKeyName());
        $entry = PaymentOrder::find($id);
        if ($entry && $entry->status === 'Anulada') {
            abort(403, 'No se puede editar una orden de pago anulada.');
        }

        return DB::transaction(function () {
            $id = request()->input($this->crud->model->getKeyName());
            $this->crud->hasAccessOrFail('update');
            $this->crud->registerFieldEvents();
            $request = $this->crud->validateRequest();

            $data = $this->crud->getStrippedSaveRequest($request);
            $paymentDetailsRaw = $request->input('payment_details', []);
            unset($data['payment_details']);
            $data = $this->fillSupplierFromPurchaseOrder($data);

            $this->crud->entry = $this->crud->update($id, $data);
            $this->data['entry'] = $this->crud->entry;

            $this->syncOpDetailsFromRequest(
                $this->crud->entry,
                is_array($paymentDetailsRaw) ? $paymentDetailsRaw : [],
                (string) ($request->input('payment_method') ?? '')
            );

            app(AccountingOutflowService::class)->syncForPaymentOrder($this->crud->entry);
            $this->syncPartialPayment($this->crud->entry);
            $this->crud->entry->syncChecks(PaymentOrderCheck::rowsFromInput($request->input('checks')));

            \Alert::success(trans('backpack::crud.update_success'))->flash();

            return redirect()->to(backpack_url('payment-order/'.$this->crud->entry->getKey().'/asiento'));
        });
    }

    /**
     * Persiste filas en op_details (reemplaza las existentes). Si no hay líneas, deja la tabla vacía.
     */
    protected function syncOpDetailsFromRequest(PaymentOrder $paymentOrder, array $rows, string $headerPaymentMethod): void
    {
        $paymentOrder->opDetails()->delete();

        $header = trim($headerPaymentMethod) !== '' ? trim($headerPaymentMethod) : '—';

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $amount = isset($row['amount']) ? (float) $row['amount'] : 0;
            if ($amount <= 0) {
                continue;
            }
            $concept = $row['concept'] ?? 'partiality';
            if (! in_array($concept, ['advance', 'residue', 'partiality'], true)) {
                $concept = 'partiality';
            }
            $method = trim((string) ($row['method_payment'] ?? ''));
            if ($method === '') {
                $method = $header;
            }

            $exp = $row['expiration_date'] ?? null;
            $exp = ($exp === '' || $exp === null) ? null : $exp;
            $paid = $row['actual_payment_date'] ?? null;
            $paid = ($paid === '' || $paid === null) ? null : $paid;

            OpDetail::create([
                'payment_order_id' => $paymentOrder->id,
                'concept' => $concept,
                'amount' => $amount,
                'method_payment' => $method !== '' ? $method : '—',
                'expiration_date' => $exp,
                'actual_payment_date' => $paid,
            ]);
        }
    }

    /**
     * Define what happens when the Show operation is loaded.
     * 
     * @see https://backpackforlaravel.com/docs/crud-operation-show
     * @return void
     */
    protected function setupShowOperation()
    {
        CRUD::addClause('with', ['opDetails', 'checks', 'supplierInvoices', 'supplierInvoice.supplier', 'remito.supplier', 'imputationAccount', 'fundsAccount', 'accountingEntries.lines.account', 'internalVouchers', 'fundMovements', 'supplier', 'purchase_order.supplier', 'purchase_order.purchaseRequest']);

        // Configurar las columnas que se mostrarán en la vista de detalles
        CRUD::column('payment_number')->label('Número de Orden de Pago');
        CRUD::addColumn([
            'name' => 'support_document',
            'label' => 'Comprobante asociado',
            'type' => 'closure',
            'function' => function ($entry) {
                if ($entry->support_document_kind === 'factura' && $entry->supplierInvoice) {
                    $invoice = $entry->supplierInvoice;

                    return '<a href="'.backpack_url('supplier-invoice/'.$invoice->id.'/show').'" class="text-primary">Factura '
                        .e($invoice->invoice_number).'</a>'
                        .'<br><small class="text-muted">'.e($invoice->identifying_label).'</small>';
                }
                if ($entry->support_document_kind === 'remito' && $entry->remito) {
                    $remito = $entry->remito;

                    return '<a href="'.backpack_url('remito/'.$remito->id.'/show').'" class="text-primary">Remito '
                        .e($remito->number).'</a>'
                        .'<br><small class="text-muted">'.e($remito->identifying_label).'</small>';
                }

                return '<span class="text-muted">Sin factura ni remito</span>';
            },
            'escaped' => false,
        ]);
        CRUD::column('date')->label('Fecha');
        CRUD::column('total_amount')->label('Monto Total');
        CRUD::addColumn([
            'name' => 'billing_kind',
            'label' => 'Tipo',
            'type' => 'closure',
            'function' => function ($entry) {
                $label = $entry->billingKindLabel();
                if ($entry->billing_kind === 'anticipo') {
                    $label = 'Anticipo (crédito hasta imputar a factura)';
                }

                return e($label);
            },
            'escaped' => false,
        ]);
        CRUD::addColumn([
            'name' => 'imputaciones_facturas',
            'label' => 'Imputaciones a facturas',
            'type' => 'closure',
            'function' => function ($entry) {
                $rows = $entry->relationLoaded('supplierInvoices')
                    ? $entry->supplierInvoices
                    : $entry->supplierInvoices()->get();
                if ($rows->isEmpty()) {
                    $empty = '<p class="text-muted mb-0">Sin imputaciones a facturas registradas en la tabla pivote.</p>';
                    $user = backpack_user();
                    if ($user instanceof User && $user->canManageSupplierInvoices() && $entry->status !== 'Anulada') {
                        $empty .= $this->htmlPaymentOrderImputarAction($entry, true);
                    }

                    return $empty;
                }
                $html = '<div class="table-responsive"><table class="table table-sm table-bordered mb-0"><thead><tr>'
                    . '<th>Factura</th><th>Fecha fact.</th><th>Monto imputado</th><th>Fecha imputación</th></tr></thead><tbody>';
                foreach ($rows as $inv) {
                    $html .= '<tr><td>' . e($inv->invoice_number) . '</td><td>' . e($inv->invoice_date?->format('d/m/Y') ?? '') . '</td>'
                        . '<td class="text-end">$' . number_format((float) $inv->pivot->amount_applied, 2) . '</td>'
                        . '<td>' . e($inv->pivot->imputed_at) . '</td></tr>';
                }
                $html .= '</tbody></table></div>';
                if ($entry->billing_kind === 'anticipo') {
                    $imputed = (float) $rows->sum(fn ($i) => (float) $i->pivot->amount_applied);
                    $avail = max(0, (float) $entry->total_amount - $imputed);
                    $html .= '<p class="mt-2 mb-0"><strong>Anticipo disponible:</strong> $' . number_format($avail, 2) . '</p>';
                }

                $user = backpack_user();
                if ($user instanceof User && $user->canManageSupplierInvoices() && $entry->status !== 'Anulada') {
                    $html .= $this->htmlPaymentOrderImputarAction($entry, true);
                }

                return $html;
            },
            'escaped' => false,
        ]);
        CRUD::addColumn([
            'name' => 'internal_vouchers',
            'label' => 'Comprobantes internos',
            'type' => 'closure',
            'function' => function (PaymentOrder $entry) {
                $user = backpack_user();
                if (! ($user instanceof User && $user->canManageInternalVouchers())) {
                    return '—';
                }
                $createUrl = $entry->status !== 'Anulada'
                    ? backpack_url('internal-voucher/create?payment_order_id='.$entry->id.($entry->purchase_order_id ? '&purchase_order_id='.$entry->purchase_order_id : ''))
                    : null;
                $rows = $entry->relationLoaded('internalVouchers')
                    ? $entry->internalVouchers
                    : $entry->internalVouchers()->get();

                return InternalVoucherCrudController::htmlRelatedTable($rows, $createUrl);
            },
            'escaped' => false,
        ]);
        CRUD::addColumn([
            'name' => 'fund_movements',
            'label' => 'Egresos',
            'type' => 'closure',
            'function' => function (PaymentOrder $entry) {
                $user = backpack_user();
                if (! ($user instanceof User && $user->canManageFundMovements())) {
                    return '—';
                }
                $createUrl = $entry->status !== 'Anulada'
                    ? backpack_url('fund-movement/create?payment_order_id='.$entry->id)
                    : null;
                $rows = $entry->relationLoaded('fundMovements')
                    ? $entry->fundMovements
                    : $entry->fundMovements()->get();

                return FundMovementCrudController::htmlRelatedTable($rows, $createUrl);
            },
            'escaped' => false,
        ]);
        CRUD::column('currency_code')->label('Moneda');
        CRUD::column('status')->label('Estado');
        
        CRUD::addColumn([
            'name' => 'supplier_id',
            'label' => 'Proveedor',
            'type' => 'closure',
            'function' => function (PaymentOrder $entry) {
                return e($entry->resolvedSupplierName());
            },
        ]);
        CRUD::addColumn([
            'name' => 'purchase_order_id',
            'label' => 'Orden de Compra Relacionada',
            'type' => 'closure',
            'function' => function (PaymentOrder $entry) {
                $purchaseOrder = $entry->purchase_order;
                if (! $purchaseOrder) {
                    return '—';
                }
                $html = '<a href="'.e(backpack_url('purchase-order/'.$purchaseOrder->id.'/show')).'">'.e($purchaseOrder->number).'</a>';
                $purchaseRequest = $purchaseOrder->purchaseRequest;
                if ($purchaseRequest) {
                    $html .= '<br><a href="'.e(backpack_url('purchase-request/'.$purchaseRequest->id.'/show')).'">'.e($purchaseRequest->request_number).'</a>';
                }

                return $html;
            },
            'escaped' => false,
        ]);
        
        CRUD::addColumn([
            'name' => 'authorizing_user_id',
            'label' => 'Usuario Autorizador',
            'type' => 'select',
            'entity' => 'user',
            'attribute' => 'name',
            'model' => 'App\Models\User',
        ]);
        
        CRUD::column('payment_method')->label('Forma de Pago');
        CRUD::addColumn([
            'name' => 'checks',
            'label' => 'Cheques',
            'type' => 'closure',
            'escaped' => false,
            'function' => function (PaymentOrder $entry) {
                $checks = $entry->relationLoaded('checks') ? $entry->checks : $entry->checks()->get();
                if ($checks->isEmpty()) {
                    return '—';
                }
                $html = '<ul class="mb-0 ps-3">';
                foreach ($checks as $check) {
                    $html .= '<li>Nº '.e($check->number).' · '.e($check->payment_date?->format('d/m/Y')).' · $'.number_format((float) $check->amount, 2, ',', '.').'</li>';
                }

                return $html.'</ul>';
            },
        ]);
        CRUD::column('bank')->label('Banco');
        CRUD::addColumn([
            'name' => 'payment_date',
            'label' => 'Fecha de Pago',
            'type' => 'date',
        ]);
        CRUD::addColumn([
            'name' => 'accounting_outflow',
            'label' => 'Impacto contable',
            'type' => 'closure',
            'function' => function ($entry) {
                return $this->htmlPaymentOrderAccountingOutflow($entry);
            },
            'escaped' => false,
        ]);

        // Información de anulación (si está anulada)
        CRUD::addColumn([
            'name' => 'annulment_info',
            'label' => 'Anulación',
            'type' => 'closure',
            'function' => function ($entry) {
                if ($entry->status !== 'Anulada') {
                    $user = backpack_user();
                    if ($user instanceof User && $user->canActAsAdministradoraInstitucion()) {
                        return '<a href="' . backpack_url('payment-order/' . $entry->id . '/anular') . '" class="btn btn-sm btn-warning"><i class="la la-ban"></i> Anular orden de pago</a>';
                    }
                    return '—';
                }
                $html = '<div class="alert alert-secondary mb-0">';
                $html .= '<p class="mb-1"><strong>Anulada el:</strong> ' . ($entry->annulled_at ? $entry->annulled_at->format('d/m/Y H:i') : '—') . '</p>';
                $html .= '<p class="mb-1"><strong>Motivo:</strong> ' . e($entry->annulment_reason ?? '—') . '</p>';
                if ($entry->annulledBy) {
                    $html .= '<p class="mb-0"><strong>Anulada por:</strong> ' . e($entry->annulledBy->name) . '</p>';
                }
                $html .= '</div>';
                return $html;
            },
            'escaped' => false,
        ]);

        // Mostrar información de la orden de compra relacionada
        CRUD::addColumn([
            'name' => 'purchase_order_info',
            'label' => 'Información de la Orden de Compra',
            'type' => 'closure',
            'function' => function($entry) {
                $purchaseOrder = $entry->purchase_order;
                if ($purchaseOrder) {
                    $html = '<div class="card border-primary">';
                    $html .= '<div class="card-header bg-primary text-white">';
                    $html .= '<h6 class="mb-0"><i class="la la-shopping-cart"></i> Orden de Compra Relacionada</h6>';
                    $html .= '</div>';
                    $html .= '<div class="card-body">';
                    $html .= '<div class="row">';
                    $html .= '<div class="col-md-6">';
                    $ocUrl = backpack_url('purchase-order/'.$purchaseOrder->id.'/show');
                    $html .= '<p class="mb-1"><strong>Número:</strong> <a href="'.e($ocUrl).'">'.e($purchaseOrder->number).'</a></p>';
                    $html .= '<p class="mb-1"><strong>Proveedor:</strong> ' . e($purchaseOrder->supplier_display_name) . '</p>';
                    $html .= '</div>';
                    $html .= '<div class="col-md-6">';
                    $html .= '<p class="mb-1"><strong>Fecha:</strong> ' . ($purchaseOrder->date ? $purchaseOrder->date->format('d/m/Y') : '—') . '</p>';
                    $html .= '<p class="mb-1"><strong>Estado:</strong> <span class="badge bg-info">' . e($purchaseOrder->status) . '</span></p>';
                    $purchaseRequest = $purchaseOrder->purchaseRequest;
                    if ($purchaseRequest) {
                        $scUrl = backpack_url('purchase-request/'.$purchaseRequest->id.'/show');
                        $html .= '<p class="mb-1"><strong>Solicitud de compra:</strong> <a href="'.e($scUrl).'">'.e($purchaseRequest->request_number).'</a></p>';
                    }
                    $html .= '</div>';
                    $html .= '</div>';
                    $html .= '<div class="row mt-2">';
                    $html .= '<div class="col-12">';
                    $html .= '<p class="mb-2"><strong>Total:</strong> <span class="h5 text-success">$' . number_format($purchaseOrder->total, 2) . '</span></p>';
                    $html .= '<a href="'.e($ocUrl).'" class="btn btn-sm btn-primary"><i class="la la-shopping-cart"></i> Ver orden de compra</a>';
                    if ($purchaseRequest) {
                        $html .= ' <a href="'.e($scUrl).'" class="btn btn-sm btn-outline-primary"><i class="la la-file-alt"></i> Ver solicitud de compra</a>';
                    }
                    $html .= '</div>';
                    $html .= '</div>';
                    $html .= '</div></div>';
                    return $html;
                }
                return '<div class="alert alert-warning">No hay orden de compra relacionada</div>';
            },
            'escaped' => false
        ]);

        // Mostrar detalles de pagos
        CRUD::addColumn([
            'name' => 'payment_details',
            'label' => 'Detalles de Pagos',
            'type' => 'closure',
            'function' => function($entry) {
                $details = $entry->relationLoaded('opDetails')
                    ? $entry->opDetails
                    : $entry->opDetails()->get();

                if ($details->isEmpty()) {
                    return '<div class="alert alert-info">No hay detalles de pago</div>';
                }
                
                $html = '<div class="card border-success">';
                $html .= '<div class="card-header bg-success text-white">';
                $html .= '<h6 class="mb-0"><i class="la la-credit-card"></i> Detalles de Pagos</h6>';
                $html .= '</div>';
                $html .= '<div class="card-body p-0">';
                $html .= '<div class="table-responsive">';
                $html .= '<table class="table table-sm table-bordered mb-0">';
                $html .= '<thead class="table-light">';
                $html .= '<tr>';
                $html .= '<th style="width: 20%;">Concepto</th>';
                $html .= '<th style="width: 15%;">Monto</th>';
                $html .= '<th style="width: 25%;">Método de Pago</th>';
                $html .= '<th style="width: 20%;">Vencimiento</th>';
                $html .= '<th style="width: 20%;">Estado</th>';
                $html .= '</tr>';
                $html .= '</thead>';
                $html .= '<tbody>';
                
                foreach ($details as $detail) {
                    $html .= '<tr>';
                    $html .= '<td><span class="badge bg-secondary">' . e(OpDetail::conceptLabel($detail->concept)) . '</span></td>';
                    $html .= '<td class="text-end"><strong>$' . number_format((float) $detail->amount, 2) . '</strong></td>';
                    $html .= '<td>' . e($detail->method_payment) . '</td>';
                    $exp = $detail->expiration_date;
                    $html .= '<td>' . ($exp ? $exp->format('d/m/Y') : '<span class="text-muted">N/A</span>') . '</td>';
                    
                    $paid = $detail->actual_payment_date;
                    if ($paid) {
                        $html .= '<td><span class="badge bg-success"><i class="la la-check"></i> Pagado</span><br><small class="text-muted">' . $paid->format('d/m/Y') . '</small></td>';
                    } else {
                        $html .= '<td><span class="badge bg-warning"><i class="la la-clock"></i> Pendiente</span></td>';
                    }
                    
                    $html .= '</tr>';
                }
                
                $html .= '</tbody>';
                $html .= '</table>';
                $html .= '</div>';
                $html .= '</div>';
                $html .= '</div>';
                
                return $html;
            },
            'escaped' => false
        ]);
    }

    /**
     * Resumen HTML: facturas de proveedor cargadas contra la OC (montos y saldo).
     */
    protected function addSupportDocumentFields(?PaymentOrder $entry, ?int $purchaseOrderId, ?int $supplierId): void
    {
        $invoiceQuery = SupplierInvoice::query()->with('supplier')->orderByDesc('invoice_date')->orderByDesc('id');
        if ($purchaseOrderId) {
            $invoiceQuery->where('purchase_order_id', $purchaseOrderId);
        } elseif ($supplierId) {
            $invoiceQuery->where('supplier_id', $supplierId);
        }

        $invoices = $invoiceQuery->get();
        if ($entry?->supplier_invoice_id && ! $invoices->contains('id', $entry->supplier_invoice_id)) {
            $currentInvoice = SupplierInvoice::query()->with('supplier')->find($entry->supplier_invoice_id);
            if ($currentInvoice) {
                $invoices->prepend($currentInvoice);
            }
        }

        $selectedInvoiceId = $entry?->supplier_invoice_id ? (int) $entry->supplier_invoice_id : null;
        if (! $selectedInvoiceId && request()->filled('supplier_invoice_id')) {
            $selectedInvoiceId = (int) request()->get('supplier_invoice_id');
        }
        if ($selectedInvoiceId && ! $invoices->contains('id', $selectedInvoiceId)) {
            $selectedInvoice = SupplierInvoice::query()->with('supplier')->find($selectedInvoiceId);
            if ($selectedInvoice) {
                $invoices->prepend($selectedInvoice);
            }
        }

        $appliedByInvoice = $entry?->exists
            ? DB::table('payment_order_invoice')->where('payment_order_id', $entry->id)->pluck('amount_applied', 'supplier_invoice_id')
            : collect();
        $this->invoiceAmountChoices = $invoices->map(function (SupplierInvoice $invoice) use ($appliedByInvoice) {
            $open = $invoice->openBalance() + (float) ($appliedByInvoice[$invoice->id] ?? 0);

            return [
                'id' => (int) $invoice->id,
                'open' => number_format($open, 2, '.', ''),
                'total' => number_format((float) $invoice->total_amount, 2, '.', ''),
            ];
        })->values()->all();

        $invoiceOptions = $invoices->mapWithKeys(fn (SupplierInvoice $invoice) => [$invoice->id => $invoice->identifying_label])->all();

        CRUD::addField([
            'name' => 'support_document_kind',
            'label' => 'Comprobante asociado',
            'type' => 'select_from_array',
            'options' => [
                'factura' => 'Factura',
            ],
            'default' => 'factura',
            'value' => 'factura',
            'allows_null' => false,
            'hint' => 'Sin una factura cargada no se puede generar la orden de pago.',
        ]);
        CRUD::addField([
            'name' => 'supplier_invoice_id',
            'label' => 'Factura',
            'type' => 'select_from_array',
            'options' => $invoiceOptions,
            'default' => $selectedInvoiceId,
            'value' => $selectedInvoiceId,
            'allows_null' => true,
            'wrapper' => ['class' => 'form-group col-sm-12 js-op-doc-factura'],
            'hint' => $invoiceOptions === []
                ? 'No hay facturas cargadas. Cargue la factura antes de generar la orden de pago.'
                : 'Elegí la factura cargada. La cuenta de imputación queda en Proveedores.',
        ]);
    }

    protected function htmlPurchaseOrderInvoicesSummary(\App\Models\PurchaseOrder $purchaseOrder): string
    {
        $invoices = $purchaseOrder->relationLoaded('supplierInvoices')
            ? $purchaseOrder->supplierInvoices
            : $purchaseOrder->supplierInvoices()->with('supplier')->orderByDesc('invoice_date')->get();

        if ($invoices->isEmpty()) {
            return '<div class="alert alert-warning mb-0"><p class="mb-1"><strong>Facturas en esta OC:</strong> todavía no hay facturas de proveedor vinculadas a esta orden de compra.</p>'
                . '<p class="mb-0 small text-muted">Sin una factura cargada no se puede generar la orden de pago.</p></div>';
        }

        $html = '<div class="card border-secondary mb-0"><div class="card-header py-2"><strong><i class="la la-file-invoice-dollar"></i> Facturas vinculadas a esta OC</strong></div>';
        $html .= '<div class="card-body p-0"><div class="table-responsive"><table class="table table-sm table-bordered mb-0">';
        $html .= '<thead class="table-light"><tr><th>Nº factura</th><th>Fecha</th><th>Proveedor</th><th class="text-end">Monto</th><th class="text-end">Saldo pend.</th></tr></thead><tbody>';
        foreach ($invoices as $inv) {
            $html .= '<tr><td>' . e($inv->invoice_number) . '</td><td>' . e($inv->invoice_date?->format('d/m/Y') ?? '—') . '</td>'
                . '<td>' . e($inv->supplier?->company_name ?? '—') . '</td>'
                . '<td class="text-end">$' . number_format((float) $inv->total_amount, 2) . '</td>'
                . '<td class="text-end">$' . number_format($inv->openBalance(), 2) . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
        $html .= '<div class="p-2 small text-muted mb-0">Para aplicar esta u otras OP a una factura use <strong>Facturas proveedor</strong> → Ver → <em>Imputar orden de pago</em>, o <strong>Imputar a factura</strong> en esta orden de pago (después de guardar).</div></div></div>';

        return $html;
    }

    protected function paymentMethodAccountsScript(): string
    {
        $banks = AccountingAccount::bankOptions();
        $funds = AccountingAccount::pettyCashOptions();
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
    var methodSelect = document.querySelector('[name="payment_method"]');
    var accountSelect = document.querySelector('[name="funds_account_id"]');
    if (!methodSelect || !accountSelect) {
        return;
    }

    function refill(choices, selected, label) {
        accountSelect.dataset.silent = '1';
        accountSelect.innerHTML = '';
        var empty = document.createElement('option');
        empty.value = '';
        empty.textContent = '—';
        accountSelect.appendChild(empty);
        choices.forEach(function (choice) {
            var option = document.createElement('option');
            option.value = String(choice.id);
            option.textContent = choice.label;
            if (String(choice.id) === String(selected)) {
                option.selected = true;
            }
            accountSelect.appendChild(option);
        });
        var group = document.getElementById('funds-account-field');
        var fieldLabel = group ? group.querySelector('label') : null;
        if (fieldLabel) {
            fieldLabel.textContent = label;
        }
        if (window.jQuery && jQuery(accountSelect).hasClass('select2-hidden-accessible')) {
            jQuery(accountSelect).val(selected ? String(selected) : '').trigger('change');
        }
        delete accountSelect.dataset.silent;
    }

    function applyMethod() {
        if (methodSelect.value === config.petty) {
            refill(config.funds, config.defaultFund, 'Fondo fijo');
            return;
        }
        refill(config.banks, config.defaultBank, 'Banco');
    }

    if (window.jQuery) {
        jQuery(methodSelect).on('change', applyMethod);
    } else {
        methodSelect.addEventListener('change', applyMethod);
    }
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

    /**
     * Resumen HTML: montos de esta OP ya imputados a cada factura (tabla pivote).
     */
    protected function htmlPaymentOrderImputacionesSummary(PaymentOrder $paymentOrder): string
    {
        $paymentOrder->loadMissing('supplierInvoices');
        $rows = $paymentOrder->supplierInvoices;
        if ($rows->isEmpty()) {
            return '<div class="alert alert-light border mb-0"><strong>Imputaciones desde esta OP:</strong> todavía no hay montos imputados a facturas desde esta orden de pago.</div>';
        }

        $html = '<div class="card border-info mb-0"><div class="card-header py-2 bg-light"><strong><i class="la la-link"></i> Imputaciones registradas (esta OP → facturas)</strong></div>';
        $html .= '<div class="card-body p-0"><div class="table-responsive"><table class="table table-sm table-bordered mb-0">';
        $html .= '<thead class="table-light"><tr><th>Factura</th><th>Fecha fact.</th><th class="text-end">Monto imputado</th><th>Fecha imputación</th></tr></thead><tbody>';
        foreach ($rows as $inv) {
            $html .= '<tr><td>' . e($inv->invoice_number) . '</td><td>' . e($inv->invoice_date?->format('d/m/Y') ?? '—') . '</td>'
                . '<td class="text-end">$' . number_format((float) $inv->pivot->amount_applied, 2) . '</td>'
                . '<td>' . e($inv->pivot->imputed_at ?? '—') . '</td></tr>';
        }
        $html .= '</tbody></table></div></div></div>';

        return $html;
    }

    protected function partialAmountScript(): string
    {
        $payload = json_encode($this->invoiceAmountChoices, JSON_UNESCAPED_UNICODE);

        return <<<HTML
<script>
document.addEventListener('DOMContentLoaded', function () {
    var invoices = {$payload};
    var kind = document.querySelector('[name="billing_kind"]');
    var invoice = document.querySelector('[name="supplier_invoice_id"]');
    var amount = document.querySelector('[name="total_amount"]');
    if (!kind || !amount) {
        return;
    }

    function choice() {
        if (!invoice) {
            return null;
        }
        return invoices.find(function (row) {
            return String(row.id) === String(invoice.value);
        }) || null;
    }

    function fill() {
        var row = choice();
        if (!row) {
            return;
        }
        amount.value = kind.value === 'parcial' ? row.open : row.total;
    }

    function onKind() {
        if (kind.value === 'parcial' || kind.value === 'normal') {
            fill();
        }
    }

    if (window.jQuery) {
        jQuery(kind).on('change', onKind);
        if (invoice) {
            jQuery(invoice).on('change', function () {
                if (kind.value === 'parcial') {
                    fill();
                }
            });
        }
    } else {
        kind.addEventListener('change', onKind);
        if (invoice) {
            invoice.addEventListener('change', function () {
                if (kind.value === 'parcial') {
                    fill();
                }
            });
        }
    }
});
</script>
HTML;
    }

    protected function syncPartialPayment(PaymentOrder $order): void
    {
        if (! $order->isPartial() || $order->status === 'Anulada' || ! $order->supplier_invoice_id) {
            return;
        }

        $invoice = SupplierInvoice::query()->find($order->supplier_invoice_id);
        if (! $invoice) {
            return;
        }

        $order->supplierInvoices()->detach();
        app(PaymentOrderInvoiceImputationService::class)->apply(
            $order,
            $invoice,
            (float) $order->total_amount,
            $order->payment_date?->toDateString() ?: $order->date?->toDateString() ?: now()->toDateString()
        );
    }

    public function showEntry(int $id)
    {
        $user = backpack_user();
        if (! $user instanceof User || ! $user->canCreatePaymentOrder()) {
            abort(403, 'No tienes permiso para ver el asiento de la orden de pago.');
        }

        $order = PaymentOrder::with(['supplier', 'fundsAccount', 'imputationAccount', 'supplierInvoice'])->findOrFail($id);
        $this->data['title'] = 'Asiento de la orden de pago '.$order->payment_number;
        $this->data['breadcrumbs'] = [
            trans('backpack::crud.admin') => backpack_url('dashboard'),
            'Ordenes de pago' => backpack_url('payment-order'),
            $order->payment_number => backpack_url('payment-order/'.$order->id.'/show'),
            'Asiento' => false,
        ];
        foreach (app(PaymentOrderAccounting::class)->present($order) as $key => $value) {
            $this->data[$key] = $value;
        }

        return view('admin.payment-order.entry', $this->data);
    }

    public function storeEntry(int $id, Request $request)
    {
        $user = backpack_user();
        if (! $user instanceof User || ! $user->canCreatePaymentOrder()) {
            abort(403, 'No tienes permiso para registrar el asiento de la orden de pago.');
        }

        $order = PaymentOrder::with(['supplier', 'fundsAccount'])->findOrFail($id);
        $accounting = app(PaymentOrderAccounting::class);
        $edited = $request->boolean('edited');
        $existing = $accounting->postedEntry($order);

        if (! $edited && $existing && $existing->manually_adjusted) {
            \Alert::success('El asiento '.$existing->entry_number.' se mantiene como fue editado.')->flash();

            return redirect()->to(backpack_url('payment-order/'.$order->id.'/show'));
        }

        try {
            $entry = $accounting->store($order, (array) $request->input('lines', []), $edited, $user);
        } catch (RuntimeException $exception) {
            return redirect()
                ->to(backpack_url('payment-order/'.$order->id.'/asiento?editar=1'))
                ->withInput()
                ->withErrors(['lines' => $exception->getMessage()]);
        }

        \Alert::success('El asiento '.$entry->entry_number.' quedó registrado.')->flash();

        return redirect()->to(backpack_url('payment-order/'.$order->id.'/show'));
    }

    /**
     * Cuentas propuestas en la OP. El asiento se confirma en la pantalla de la orden de pago.
     */
    protected function htmlPaymentOrderAccountingOutflow(PaymentOrder $paymentOrder): string
    {
        $service = app(AccountingOutflowService::class);
        $preview = app(PaymentOrderAccounting::class)->proposedLines($paymentOrder);
        $html = '<p class="small mb-2">Debe Proveedores y haber el medio de pago. Se confirma con Guardar o Editar.</p>';
        $html .= '<p class="mb-2"><a class="btn btn-sm btn-outline-primary" href="'.e(backpack_url('payment-order/'.$paymentOrder->id.'/asiento')).'">Ver asiento</a></p>';
        $html .= '<div class="table-responsive mb-2"><table class="table table-sm table-bordered mb-0"><thead><tr>'
            . '<th>Cuenta</th><th class="text-end">Debe</th><th class="text-end">Haber</th></tr></thead><tbody>';
        foreach ($preview as $line) {
            $html .= '<tr><td>'.e($line['label']).'</td>'
                . '<td class="text-end">'.e($line['debit']).'</td>'
                . '<td class="text-end">'.e($line['credit']).'</td></tr>';
        }
        $html .= '</tbody></table></div>';

        $posted = app(PaymentOrderAccounting::class)->postedEntry($paymentOrder);
        if ($posted) {
            $html .= '<p class="mb-0 small">Asiento registrado: '.e($posted->entry_number).'.</p>';
        } elseif (! $service->chartIsLoaded()) {
            $html .= '<p class="text-muted small mb-0">Sin asiento: el plan de cuentas todavía no está cargado.</p>';
        }

        return $html;
    }

    /**
     * Botón o aviso para imputar esta OP a una factura (misma OC, saldo, misma moneda).
     */
    protected function htmlPaymentOrderImputarAction(PaymentOrder $paymentOrder, bool $compact = false): string
    {
        if ($paymentOrder->status === 'Anulada') {
            return '';
        }

        $wrapStart = $compact ? '<div class="mt-2">' : '';
        $wrapEnd = $compact ? '</div>' : '';

        $service = app(PaymentOrderInvoiceImputationService::class);
        $remaining = $service->remainingImputableCapacityOnPaymentOrder($paymentOrder);
        if ($remaining < 0.01) {
            return $wrapStart . '<p class="text-muted mb-0">Esta orden de pago no tiene saldo imputable.</p>' . $wrapEnd;
        }

        $candidates = $service->candidateInvoicesForPaymentOrder($paymentOrder);
        if ($candidates->isEmpty()) {
            return $wrapStart . '<div class="alert alert-warning mb-0">No hay facturas con saldo pendiente (mismo proveedor y moneda). Cárguelas en <strong>Facturas proveedor</strong>; no es necesario que tengan orden de compra.</div>' . $wrapEnd;
        }

        $btn = '<a href="' . backpack_url('payment-order/' . $paymentOrder->id . '/imputar') . '" class="btn btn-primary' . ($compact ? ' btn-sm' : '') . '"><i class="la la-link"></i> Imputar a factura</a>'
            . ' <span class="text-muted small">Saldo imputable: $' . number_format($remaining, 2) . '</span>';

        return $wrapStart . $btn . $wrapEnd;
    }

    /**
     * Muestra el formulario para imputar esta OP a una factura (total o parcial).
     */
    public function showImputeForm(int $id)
    {
        $user = backpack_user();
        if (! $user instanceof User || ! $user->canManageSupplierInvoices()) {
            abort(403, 'Solo la administradora del instituto, el sector de compras o el administrador del sistema pueden registrar imputaciones.');
        }

        $paymentOrder = PaymentOrder::with('purchase_order')->findOrFail($id);
        if ($paymentOrder->status === 'Anulada') {
            \Alert::warning('No se puede imputar una orden de pago anulada.')->flash();

            return redirect()->to(backpack_url('payment-order/' . $paymentOrder->id . '/show'));
        }

        $service = app(PaymentOrderInvoiceImputationService::class);
        $remaining = $service->remainingImputableCapacityOnPaymentOrder($paymentOrder);
        if ($remaining < 0.01) {
            \Alert::warning('Esta orden de pago no tiene saldo imputable.')->flash();

            return redirect()->to(backpack_url('payment-order/' . $paymentOrder->id . '/show'));
        }

        $candidates = $service->candidateInvoicesForPaymentOrder($paymentOrder);
        if ($candidates->isEmpty()) {
            \Alert::error('No hay facturas con saldo pendiente del mismo proveedor y moneda. Puede cargar la factura sin orden de compra.')->flash();

            return redirect()->to(backpack_url('payment-order/' . $paymentOrder->id . '/show'));
        }

        $options = [];
        foreach ($candidates as $invoice) {
            $saldo = $invoice->openBalance();
            $label = $invoice->invoice_number
                . ($invoice->invoice_date ? ' — ' . $invoice->invoice_date->format('d/m/Y') : '')
                . ' — saldo $' . number_format($saldo, 2);
            $options[$invoice->id] = [
                'label' => $label,
                'saldo' => $saldo,
            ];
        }

        $this->data['paymentOrder'] = $paymentOrder;
        $this->data['remaining'] = $remaining;
        $this->data['invoiceOptions'] = $options;
        $this->data['title'] = 'Imputar a factura — ' . $paymentOrder->payment_number;
        $this->data['breadcrumbs'] = [
            trans('backpack::crud.admin') => backpack_url('dashboard'),
            'Ordenes de pago' => backpack_url('payment-order'),
            $paymentOrder->payment_number => backpack_url('payment-order/' . $paymentOrder->id . '/show'),
            'Imputar' => false,
        ];

        return view('vendor.backpack.crud.payment_order_impute', $this->data);
    }

    public function storeImputation(int $id, PaymentOrderInvoiceImputeRequest $request)
    {
        $user = backpack_user();
        if (! $user instanceof User || ! $user->canManageSupplierInvoices()) {
            abort(403, 'Solo la administradora del instituto, el sector de compras o el administrador del sistema pueden registrar imputaciones.');
        }

        $paymentOrder = PaymentOrder::findOrFail($id);
        $validated = $request->validated();
        $invoice = SupplierInvoice::findOrFail((int) $validated['supplier_invoice_id']);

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

        return redirect()->to(backpack_url('payment-order/' . $paymentOrder->id . '/show'));
    }

    /**
     * Muestra el formulario para anular una orden de pago (solo administradora).
     */
    public function showAnularForm($id)
    {
        $paymentOrder = PaymentOrder::with('purchase_order')->findOrFail($id);
        $user = backpack_user();

        if (! $user instanceof User || ! $user->canActAsAdministradoraInstitucion()) {
            abort(403, 'Solo la administradora puede anular órdenes de pago.');
        }

        if ($paymentOrder->status === 'Anulada') {
            \Alert::warning('Esta orden de pago ya está anulada.')->flash();
            return redirect()->to(backpack_url('payment-order/' . $paymentOrder->id . '/show'));
        }

        $this->data['paymentOrder'] = $paymentOrder;
        $this->data['title'] = 'Anular orden de pago ' . $paymentOrder->payment_number;
        $this->data['crud'] = $this->crud;

        return view('vendor.backpack.crud.payment_order_anular_form', $this->data);
    }

    /**
     * Procesa la anulación de una orden de pago (solo administradora, motivo obligatorio).
     */
    public function anular($id)
    {
        $paymentOrder = PaymentOrder::findOrFail($id);
        $user = backpack_user();

        if (! $user instanceof User || ! $user->canActAsAdministradoraInstitucion()) {
            abort(403, 'Solo la administradora puede anular órdenes de pago.');
        }

        if ($paymentOrder->status === 'Anulada') {
            \Alert::warning('Esta orden de pago ya está anulada.')->flash();
            return redirect()->to(backpack_url('payment-order/' . $paymentOrder->id . '/show'));
        }

        $validated = request()->validate([
            'annulment_reason' => 'required|string|min:10|max:2000',
        ], [
            'annulment_reason.required' => 'El motivo de la anulación es obligatorio.',
            'annulment_reason.min' => 'El motivo debe tener al menos 10 caracteres.',
            'annulment_reason.max' => 'El motivo no puede superar 2000 caracteres.',
        ]);

        $paymentOrder->update([
            'status' => 'Anulada',
            'annulled_at' => now(),
            'annulment_reason' => $validated['annulment_reason'],
            'annulled_by_id' => $user->id,
        ]);

        app(AccountingOutflowService::class)->syncForPaymentOrder($paymentOrder);

        \Alert::success('La orden de pago ha sido anulada correctamente.')->flash();
        return redirect()->to(backpack_url('payment-order/' . $paymentOrder->id . '/show'));
    }

    /**
     * Generate PDF for a payment order
     */
    public function generatePdf($id)
    {
        $paymentOrder = PaymentOrder::with([
            'opDetails',
            'purchase_order.supplier',
            'purchase_order.details.supplier',
            'supplierInvoices',
            'imputationAccount',
            'fundsAccount',
        ])->findOrFail($id);

        $pdf = Pdf::loadView('payment-order-pdf', compact('paymentOrder'));

        return $pdf->stream('orden-pago-' . $paymentOrder->payment_number . '.pdf');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function fillSupplierFromPurchaseOrder(array $data): array
    {
        if (empty($data['supplier_id']) && ! empty($data['purchase_order_id'])) {
            $data['supplier_id'] = \App\Models\PurchaseOrder::query()
                ->whereKey($data['purchase_order_id'])
                ->value('supplier_id');
        }

        return $data;
    }
}
