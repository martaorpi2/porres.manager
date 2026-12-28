<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\SupplierRequest;
use App\Models\PaymentOrder;
use App\Models\Supplier;
use App\Models\SuppliersHeading;
use App\Models\User;
use Backpack\CRUD\app\Http\Controllers\CrudController;
use Backpack\CRUD\app\Library\CrudPanel\CrudPanelFacade as CRUD;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Class SupplierCrudController
 * @package App\Http\Controllers\Admin
 * @property-read \Backpack\CRUD\app\Library\CrudPanel\CrudPanel $crud
 */
class SupplierCrudController extends CrudController
{
    use \Backpack\CRUD\app\Http\Controllers\Operations\ListOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\CreateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\UpdateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\DeleteOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\ShowOperation;

    /**
     * Configure the CrudPanel object. Apply settings to all operations.
     * 
     * @return void
     */
    public function setup()
    {
        CRUD::setModel(\App\Models\Supplier::class);
        CRUD::setRoute(config('backpack.base.route_prefix') . '/supplier');
        CRUD::setEntityNameStrings('proveedor', 'proveedores');
    }

    /**
     * Define what happens when the List operation is loaded.
     * 
     * @see  https://backpackforlaravel.com/docs/crud-operation-list-entries
     * @return void
     */
    protected function setupListOperation()
    {
        CRUD::removeButton('show');
        
        // Habilitar tabla responsiva
        CRUD::enableResponsiveTable();
        
        // Filtrar proveedores por área si el usuario es responsable de área
        $user = backpack_user();
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            // Obtener las áreas de responsabilidad del usuario con sus nombres
            $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->get();
            
            if ($userAreas->isNotEmpty()) {
                // Mapeo de áreas a rubros permitidos
                $areaRubroMap = [
                    'Informática' => ['Tecnología', 'Plataforma de e-commerce', 'Plataforma e-commerce'],
                    'Salud' => ['Salud'],
                    'Insumos de Salud' => ['Salud'],
                    'Mantenimiento' => ['Herramientas'],
                    'Insumos Generales' => ['Oficina', 'Insumos Generales', 'Tecnología', 'Plataforma de e-commerce', 'Plataforma e-commerce'],
                ];
                
                // Obtener todos los rubros permitidos para las áreas del usuario
                $allowedRubroNames = collect();
                
                foreach ($userAreas as $area) {
                    $areaName = $area->name;
                    if (isset($areaRubroMap[$areaName])) {
                        $allowedRubroNames = $allowedRubroNames->merge($areaRubroMap[$areaName]);
                    }
                }
                
                // Obtener los IDs de rubros permitidos
                $allowedRubroIds = \App\Models\SuppliersHeading::whereIn('name', $allowedRubroNames->unique())
                    ->pluck('id');
                
                // Filtrar proveedores por rubro
                if ($allowedRubroIds->isNotEmpty()) {
                    CRUD::addClause('whereIn', 'supplier_heading_id', $allowedRubroIds);
                } else {
                    // Si no hay rubros relacionados, no mostrar ningún proveedor
                    CRUD::addClause('where', 'id', 0);
                }
            } else {
                // Si no tiene áreas asignadas, no mostrar ningún proveedor
                CRUD::addClause('where', 'id', 0);
            }
        }
        
        CRUD::addButton('line', 'invoices', 'view', 'crud::buttons.supplier_invoices', 'end');
        CRUD::addButton('line', 'account', 'view', 'crud::buttons.supplier_account', 'end');

        // Agregar botón personalizado de exportación
        CRUD::addButton('top', 'export_excel', 'view', 'crud::buttons.export_excel', 'end');
        CRUD::addButton('top', 'export_pdf', 'view', 'crud::buttons.export_pdf', 'end');
        //CRUD::setFromDb(); // set columns from db columns.
        CRUD::column('company_name')->label('Nombre');
        CRUD::column('cuit')->label('Cuit');
        CRUD::column('address')->label('Dirección');
        CRUD::column('cvu')->label('CBU/CVU');
        CRUD::column('alias')->label('Alias');
        CRUD::addColumn([
            'name' => 'supplier_heading_id',
            'label' => 'Rubro',
            'type' => 'select',
            'entity' => 'heading',
            'attribute' => 'name',
            'model' => 'App\Models\SuppliersHeading',
            'searchLogic' => function ($query, $column, $searchTerm) {
                $query->orWhereHas('heading', function ($q) use ($searchTerm) {
                    $q->where('name', 'like', '%'.$searchTerm.'%');
                });
            },
        ]);
        CRUD::addColumn([
            'name' => 'accounting_account_id',
            'label' => 'Imputación contable',
            'type' => 'select',
            'entity' => 'accountingAccount',
            'attribute' => 'identifying_label',
            'model' => 'App\Models\AccountingAccount',
            'searchLogic' => function ($query, $column, $searchTerm) {
                $query->orWhereHas('accountingAccount', function ($q) use ($searchTerm) {
                    $q->where('code', 'like', '%'.$searchTerm.'%')
                        ->orWhere('name', 'like', '%'.$searchTerm.'%');
                });
            },
        ]);
        CRUD::addColumn([
            'name' => 'average_rating',
            'label' => 'Calificación',
            'type' => 'closure',
            'function' => function($entry) {
                $avg = $entry->average_rating;
                $total = $entry->total_ratings;
                
                if ($total == 0) {
                    return '<span class="text-muted">Sin calificaciones</span>';
                }
                
                $stars = '';
                for ($i = 1; $i <= 5; $i++) {
                    if ($i <= round($avg)) {
                        $stars .= '<i class="la la-star text-warning"></i>';
                    } else {
                        $stars .= '<i class="la la-star text-secondary"></i>';
                    }
                }
                
                return $stars . ' <small class="text-muted">(' . number_format($avg, 1) . '/5)</small> <br><small class="text-muted">' . $total . ' evaluación(es)</small>';
            },
            'escaped' => false,
        ]);

        // Filtro personalizado por rubro usando parámetros de URL
        if (request()->has('rubro')) {
            $rubroId = request()->get('rubro');
            if ($rubroId) {
                CRUD::addClause('where', 'supplier_heading_id', $rubroId);
            }
        }

        // Filtro personalizado por nombre usando parámetros de URL
        if (request()->has('nombre')) {
            $nombre = request()->get('nombre');
            if ($nombre) {
                CRUD::addClause('where', 'company_name', 'like', '%' . $nombre . '%');
            }
        }

        /**
         * Columns can be defined using the fluent syntax:
         * - CRUD::column('price')->type('number');
         */
    }

    /**
     * Define what happens when the Create operation is loaded.
     * 
     * @see https://backpackforlaravel.com/docs/crud-operation-create
     * @return void
     */
    protected function setupCreateOperation()
    {
        CRUD::setValidation(SupplierRequest::class);
        $this->crud->removeAllFields();
        //CRUD::setFromDb(); // set fields from db columns.
        CRUD::field('company_name')->label('Nombre')
            ->wrapper(['class' => 'form-group col-sm-12 col-md-6']);
        CRUD::field('cuit')->label('Cuit')
            ->attributes(['required' => 'required', 'placeholder' => 'Ej: 30-12345678-9'])
            ->hint('Obligatorio y único.')
            ->wrapper(['class' => 'form-group col-sm-12 col-md-6']);
        CRUD::field('address')->label('Dirección')
            ->wrapper(['class' => 'form-group col-sm-12']);
        CRUD::field('email')->label('Email')->type('email')
            ->wrapper(['class' => 'form-group col-sm-12 col-md-6']);
        CRUD::field('contact')->label('Teléfono')
            ->wrapper(['class' => 'form-group col-sm-12 col-md-6']);
        CRUD::field('cvu')->label('CBU/CVU')->attributes(['placeholder' => 'Ej: 0000003100123456789012'])
            ->wrapper(['class' => 'form-group col-sm-12 col-md-6']);
        CRUD::field('alias')->label('Alias')->attributes(['placeholder' => 'Ej: proveedor.cbu.alias'])
            ->wrapper(['class' => 'form-group col-sm-12 col-md-6']);
        
        // Filtrar rubros según el área del responsable
        $user = backpack_user();
        $rubroOptions = null;
        
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            // Obtener las áreas de responsabilidad del usuario con sus nombres
            $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->get();
            
            if ($userAreas->isNotEmpty()) {
                // Mapeo de áreas a rubros permitidos
                $areaRubroMap = [
                    'Informática' => ['Tecnología', 'Plataforma de e-commerce', 'Plataforma e-commerce'],
                    'Salud' => ['Salud'],
                    'Insumos de Salud' => ['Salud'],
                    'Mantenimiento' => ['Herramientas'],
                    'Insumos Generales' => ['Oficina', 'Insumos Generales', 'Tecnología', 'Plataforma de e-commerce', 'Plataforma e-commerce'],
                ];
                
                // Obtener todos los rubros permitidos para las áreas del usuario
                $allowedRubroNames = collect();
                
                foreach ($userAreas as $area) {
                    $areaName = $area->name;
                    if (isset($areaRubroMap[$areaName])) {
                        $allowedRubroNames = $allowedRubroNames->merge($areaRubroMap[$areaName]);
                    }
                }
                
                // Obtener los rubros permitidos
                $rubros = \App\Models\SuppliersHeading::whereIn('name', $allowedRubroNames->unique())
                    ->pluck('name', 'id')
                    ->toArray();
                
                if (!empty($rubros)) {
                    $rubroOptions = $rubros;
                }
            }
        }
        
        // Configurar el campo de rubro
        if ($rubroOptions !== null && is_array($rubroOptions)) {
            CRUD::addField([
                'name' => 'supplier_heading_id',
                'label' => 'Rubro',
                'type' => 'select_from_array',
                'options' => $rubroOptions,
                'allows_null' => false,
                'wrapper' => ['class' => 'form-group col-sm-12'],
            ]);
        } else {
            CRUD::addField([
                'name' => 'supplier_heading_id',
                'label' => 'Rubro',
                'type' => 'select',
                'entity' => 'heading',
                'model' => 'App\Models\SuppliersHeading',
                'attribute' => 'name',
                'wrapper' => ['class' => 'form-group col-sm-12'],
            ]);
        }

        $currentAccountId = null;
        if ($this->crud->getOperation() === 'update') {
            $currentAccountId = $this->crud->getCurrentEntry()?->accounting_account_id;
        }

        $accountOptions = \App\Models\AccountingAccount::optionsForSelect($currentAccountId ? (int) $currentAccountId : null);

        CRUD::addField([
            'name' => 'accounting_account_id',
            'label' => 'Imputación contable',
            'type' => 'select_from_array',
            'options' => $accountOptions,
            'allows_null' => true,
            'hint' => 'Opcional. Si todavía no está el plan de cuentas, puede dejarlo sin asignar.',
            'wrapper' => ['class' => 'form-group col-sm-12'],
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
    }

    /**
     * Facturas y pagos de un proveedor.
     */
    public function account(int $id)
    {
        $user = backpack_user();
        if (! $user instanceof User || ! $user->canManageSupplierInvoices()) {
            abort(403, 'Solo la administradora del instituto, el sector de compras o el administrador del sistema pueden ver la cuenta del proveedor.');
        }

        $query = Supplier::query()->with('heading');
        if ($user->hasResponsableAreaOrInstituteAuthorityRole()) {
            $query->visibleForBackpackUser($user);
        }

        $supplier = $query->findOrFail($id);

        $invoices = $supplier->invoices()
            ->with('purchaseOrder')
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->get();

        $allocatedByInvoice = collect();
        if ($invoices->isNotEmpty()) {
            $allocatedByInvoice = DB::table('payment_order_invoice as poi')
                ->join('payment_orders as po', 'po.id', '=', 'poi.payment_order_id')
                ->whereIn('poi.supplier_invoice_id', $invoices->modelKeys())
                ->where('po.status', '!=', 'Anulada')
                ->groupBy('poi.supplier_invoice_id')
                ->selectRaw('poi.supplier_invoice_id as invoice_id, SUM(poi.amount_applied) as allocated')
                ->pluck('allocated', 'invoice_id');
        }

        $payments = PaymentOrder::query()
            ->forSupplier($supplier->id)
            ->with(['supplierInvoices' => fn ($q) => $q->orderBy('invoice_number')])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $summaries = [];

        foreach ($invoices as $invoice) {
            $currency = strtoupper(trim((string) ($invoice->currency_code ?: 'ARS'))) ?: 'ARS';
            if (! isset($summaries[$currency])) {
                $summaries[$currency] = ['invoiced' => 0.0, 'paid' => 0.0];
            }
            $summaries[$currency]['invoiced'] += (float) $invoice->total_amount;
        }

        foreach ($payments as $payment) {
            if ($payment->status === 'Anulada') {
                continue;
            }
            $currency = strtoupper(trim((string) ($payment->currency_code ?: 'ARS'))) ?: 'ARS';
            if (! isset($summaries[$currency])) {
                $summaries[$currency] = ['invoiced' => 0.0, 'paid' => 0.0];
            }
            $summaries[$currency]['paid'] += (float) $payment->total_amount;
        }

        foreach ($summaries as $currency => $row) {
            $summaries[$currency]['invoiced'] = round($row['invoiced'], 2);
            $summaries[$currency]['paid'] = round($row['paid'], 2);
            $summaries[$currency]['balance'] = round($row['invoiced'] - $row['paid'], 2);
        }
        ksort($summaries);

        return view('admin.supplier.account', [
            'supplier' => $supplier,
            'invoices' => $invoices,
            'allocatedByInvoice' => $allocatedByInvoice,
            'payments' => $payments,
            'summaries' => $summaries,
        ]);
    }

    /**
     * Export suppliers to Excel
     */
    public function exportExcel()
    {
        $query = \App\Models\Supplier::with(['heading']);
        
        // Filtrar proveedores por área si el usuario es responsable de área
        $user = backpack_user();
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            // Obtener las áreas de responsabilidad del usuario con sus nombres
            $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->get();
            
            if ($userAreas->isNotEmpty()) {
                // Mapeo de áreas a rubros permitidos
                $areaRubroMap = [
                    'Informática' => ['Tecnología', 'Plataforma de e-commerce', 'Plataforma e-commerce'],
                    'Salud' => ['Salud'],
                    'Insumos de Salud' => ['Salud'],
                    'Mantenimiento' => ['Herramientas'],
                    'Insumos Generales' => ['Oficina', 'Insumos Generales', 'Tecnología', 'Plataforma de e-commerce', 'Plataforma e-commerce'],
                ];
                
                // Obtener todos los rubros permitidos para las áreas del usuario
                $allowedRubroNames = collect();
                
                foreach ($userAreas as $area) {
                    $areaName = $area->name;
                    if (isset($areaRubroMap[$areaName])) {
                        $allowedRubroNames = $allowedRubroNames->merge($areaRubroMap[$areaName]);
                    }
                }
                
                // Obtener los IDs de rubros permitidos
                $allowedRubroIds = \App\Models\SuppliersHeading::whereIn('name', $allowedRubroNames->unique())
                    ->pluck('id');
                
                // Filtrar proveedores por rubro
                if ($allowedRubroIds->isNotEmpty()) {
                    $query->whereIn('supplier_heading_id', $allowedRubroIds);
                } else {
                    // Si no hay rubros relacionados, no mostrar ningún proveedor
                    $query->where('id', 0);
                }
            } else {
                // Si no tiene áreas asignadas, no mostrar ningún proveedor
                $query->where('id', 0);
            }
        }
        
        // Aplicar los mismos filtros que en el listado
        if (request()->has('rubro')) {
            $rubroId = request()->get('rubro');
            if ($rubroId) {
                $query->where('supplier_heading_id', $rubroId);
            }
        }

        if (request()->has('nombre')) {
            $nombre = request()->get('nombre');
            if ($nombre) {
                $query->where('company_name', 'like', '%' . $nombre . '%');
            }
        }

        $suppliers = $query->get();

        $filename = 'proveedores_' . date('Y-m-d_H-i-s') . '.xlsx';
        
        return response()->streamDownload(function() use ($suppliers) {
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            
            // Headers
            $sheet->setCellValue('A1', 'Nombre');
            $sheet->setCellValue('B1', 'CUIT');
            $sheet->setCellValue('C1', 'Dirección');
            $sheet->setCellValue('D1', 'Rubro');
            
            // Data
            $row = 2;
            foreach ($suppliers as $supplier) {
                $sheet->setCellValue('A' . $row, $supplier->company_name);
                $sheet->setCellValue('B' . $row, $supplier->cuit);
                $sheet->setCellValue('C' . $row, $supplier->address);
                $sheet->setCellValue('D' . $row, $supplier->heading->name ?? '');
                $row++;
            }
            
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Export suppliers to PDF
     */
    public function exportPdf()
    {
        $query = \App\Models\Supplier::with(['heading']);
        
        // Filtrar proveedores por área si el usuario es responsable de área
        $user = backpack_user();
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            // Obtener las áreas de responsabilidad del usuario con sus nombres
            $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->get();
            
            if ($userAreas->isNotEmpty()) {
                // Mapeo de áreas a rubros permitidos
                $areaRubroMap = [
                    'Informática' => ['Tecnología', 'Plataforma de e-commerce', 'Plataforma e-commerce'],
                    'Salud' => ['Salud'],
                    'Insumos de Salud' => ['Salud'],
                    'Mantenimiento' => ['Herramientas'],
                    'Insumos Generales' => ['Oficina', 'Insumos Generales', 'Tecnología', 'Plataforma de e-commerce', 'Plataforma e-commerce'],
                ];
                
                // Obtener todos los rubros permitidos para las áreas del usuario
                $allowedRubroNames = collect();
                
                foreach ($userAreas as $area) {
                    $areaName = $area->name;
                    if (isset($areaRubroMap[$areaName])) {
                        $allowedRubroNames = $allowedRubroNames->merge($areaRubroMap[$areaName]);
                    }
                }
                
                // Obtener los IDs de rubros permitidos
                $allowedRubroIds = \App\Models\SuppliersHeading::whereIn('name', $allowedRubroNames->unique())
                    ->pluck('id');
                
                // Filtrar proveedores por rubro
                if ($allowedRubroIds->isNotEmpty()) {
                    $query->whereIn('supplier_heading_id', $allowedRubroIds);
                } else {
                    // Si no hay rubros relacionados, no mostrar ningún proveedor
                    $query->where('id', 0);
                }
            } else {
                // Si no tiene áreas asignadas, no mostrar ningún proveedor
                $query->where('id', 0);
            }
        }
        
        // Aplicar los mismos filtros que en el listado
        if (request()->has('rubro')) {
            $rubroId = request()->get('rubro');
            if ($rubroId) {
                $query->where('supplier_heading_id', $rubroId);
            }
        }

        if (request()->has('nombre')) {
            $nombre = request()->get('nombre');
            if ($nombre) {
                $query->where('company_name', 'like', '%' . $nombre . '%');
            }
        }

        $suppliers = $query->get();

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('supplier-pdf', compact('suppliers'));
        $filename = 'proveedores_' . date('Y-m-d_H-i-s') . '.pdf';
        
        return $pdf->download($filename);
    }

    /**
     * Alta mínima de proveedor desde el formulario de cotización (nombre, CUIT y rubro).
     */
    public function quickStore(Request $request)
    {
        $user = backpack_user();
        $allowedHeadingIds = SuppliersHeading::query()
            ->visibleForBackpackUser($user)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $request->merge([
            'cuit' => trim((string) $request->input('cuit', '')),
            'company_name' => trim((string) $request->input('company_name', '')),
        ]);

        $validated = $request->validate(
            [
                'company_name' => ['required', 'string', 'max:255'],
                'cuit' => ['required', 'string', 'max:20', 'unique:suppliers,cuit'],
                'supplier_heading_id' => ['required', Rule::in($allowedHeadingIds ?: [0])],
            ],
            [
                'company_name.required' => 'El nombre es obligatorio.',
                'cuit.required' => 'El CUIT es obligatorio.',
                'cuit.unique' => 'Ya existe un proveedor con este CUIT.',
                'supplier_heading_id.required' => 'El rubro es obligatorio.',
                'supplier_heading_id.in' => 'El rubro seleccionado no está permitido.',
            ],
            [
                'company_name' => 'nombre',
                'cuit' => 'CUIT',
                'supplier_heading_id' => 'rubro',
            ]
        );

        $validated['cuit'] = trim((string) $validated['cuit']);

        $supplier = Supplier::create([
            'company_name' => trim((string) $validated['company_name']),
            'cuit' => $validated['cuit'],
            'supplier_heading_id' => (int) $validated['supplier_heading_id'],
        ]);

        return response()->json([
            'id' => $supplier->id,
            'company_name' => $supplier->company_name,
        ]);
    }
}
