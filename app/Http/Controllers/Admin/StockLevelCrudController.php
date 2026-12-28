<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\StockLevelRequest;
use Backpack\CRUD\app\Http\Controllers\CrudController;
use Backpack\CRUD\app\Library\CrudPanel\CrudPanelFacade as CRUD;

/**
 * Class StockLevelCrudController
 * @package App\Http\Controllers\Admin
 * @property-read \Backpack\CRUD\app\Library\CrudPanel\CrudPanel $crud
 */
class StockLevelCrudController extends CrudController
{
    use \Backpack\CRUD\app\Http\Controllers\Operations\ListOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\CreateOperation { store as traitStore; }
    use \Backpack\CRUD\app\Http\Controllers\Operations\UpdateOperation { update as traitUpdate; }
    use \Backpack\CRUD\app\Http\Controllers\Operations\DeleteOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\ShowOperation;

    /**
     * Configure the CrudPanel object. Apply settings to all operations.
     * 
     * @return void
     */
    public function setup()
    {
        CRUD::setModel(\App\Models\StockLevel::class);
        CRUD::setRoute(config('backpack.base.route_prefix') . '/stock-level');
        CRUD::setEntityNameStrings('stock', 'stock');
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
        
        // Cargar relación location para evitar problemas con whereHas
        CRUD::addClause('with', ['location', 'product', 'supplierInvoice.supplier', 'remito.supplier']);
        CRUD::addClause('whereHas', 'location', function ($query) {
            $query->whereIn('name', \App\Models\Location::warehouseNames());
        });
        
        // Ocultar botones de editar y eliminar para role_admin_institucion y role_representante_legal
        $user = backpack_user();
        if ($user && ($user->hasRole('role_admin_institucion', 'backpack') || $user->hasRole('role_representante_legal', 'backpack'))) {
            CRUD::removeButton('update');
            CRUD::removeButton('delete');
        }
        
        // Solo el administrador del sistema puede eliminar stock
        if (!$user || !$user->hasRole('role_admin_sistema', 'backpack')) {
            CRUD::removeButton('delete');
        }
        
        // Si el usuario tiene rol role_responsable_area, solo mostrar stock de sus áreas
        
        // Debug: Log para verificar usuario
        \Log::info('StockLevelCrudController - setupListOperation', [
            'user_id' => $user ? $user->id : null,
            'user_email' => $user ? $user->email : null,
            'has_role' => $user ? $user->hasResponsableAreaOrInstituteAuthorityRole() : false,
        ]);
        
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            // Obtener las áreas de responsabilidad del usuario
            $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->pluck('name');
            
            \Log::info('StockLevelCrudController - Áreas del usuario', [
                'user_id' => $user->id,
                'areas' => $userAreas->toArray(),
            ]);
            
            if ($userAreas->isNotEmpty()) {
                // Mapear nombres de áreas a nombres de ubicaciones
                $areaLocationMap = [
                    'Informática' => \App\Models\Location::WAREHOUSE_GENERAL,
                    'Mantenimiento' => \App\Models\Location::WAREHOUSE_MAINTENANCE,
                    'Salud' => \App\Models\Location::WAREHOUSE_HEALTH,
                    'Insumos de Salud' => \App\Models\Location::WAREHOUSE_HEALTH,
                    'Insumos Generales' => \App\Models\Location::WAREHOUSE_GENERAL,
                ];
                
                $locationNames = [];
                foreach ($userAreas as $areaName) {
                    if (isset($areaLocationMap[$areaName])) {
                        $locationNames[] = $areaLocationMap[$areaName];
                    } else {
                        // Si no hay mapeo, usar el nombre del área directamente
                        $locationNames[] = $areaName;
                    }
                }
                
                \Log::info('StockLevelCrudController - Ubicaciones filtradas', [
                    'location_names' => $locationNames,
                ]);
                
                // Obtener IDs de ubicaciones para filtrar directamente
                $locationIds = \App\Models\Location::whereIn('name', $locationNames)->pluck('id');
                
                \Log::info('StockLevelCrudController - IDs de ubicaciones', [
                    'location_ids' => $locationIds->toArray(),
                ]);
                
                // Filtrar stock por IDs de ubicaciones (más eficiente que whereHas)
                if ($locationIds->isNotEmpty()) {
                    CRUD::addClause('whereIn', 'location_id', $locationIds);
                } else {
                    // Si no hay ubicaciones, no mostrar nada
                    CRUD::addClause('where', 'id', 0);
                }
            } else {
                // Si no tiene áreas asignadas, no mostrar nada
                \Log::warning('StockLevelCrudController - Usuario sin áreas asignadas', [
                    'user_id' => $user->id,
                ]);
                CRUD::addClause('where', 'id', 0);
            }
        }
        
        CRUD::column('product')->label('Producto');
        CRUD::column('location')->label('Depósito');
        CRUD::addColumn([
            'name' => 'quantity',
            'label' => 'Cantidad',
            'type' => 'number',
        ]);
        CRUD::addColumn([
            'name' => 'date',
            'label' => 'Fecha de ingreso',
            'type' => 'date',
        ]);
        CRUD::addColumn([
            'name' => 'document_label',
            'label' => 'Comprobante',
            'type' => 'closure',
            'function' => function ($entry) {
                return e($entry->document_label);
            },
        ]);
        CRUD::addColumn([
            'name' => 'deliver_button',
            'label' => 'Entrega',
            'type' => 'closure',
            'function' => function ($entry) {
                return $this->stockDeliveryActionHtml($entry, true);
            },
            'escaped' => false,
        ]);

        CRUD::addColumn([
            'name' => 'last_updated_by',
            'label' => 'Actualizado por',
            'type' => 'select',
            'entity' => 'lastUpdatedBy',
            'attribute' => 'name',
            'model' => 'App\Models\User',
            'searchLogic' => function ($query, $column, $searchTerm) {
                $query->orWhereHas('lastUpdatedBy', function ($q) use ($searchTerm) {
                    $q->where('name', 'like', '%'.$searchTerm.'%');
                });
            },
        ]);

        // Filtro personalizado por depósito usando parámetros de URL
        if (request()->has('deposito')) {
            $depositoId = request()->get('deposito');
            if ($depositoId) {
                CRUD::addClause('where', 'location_id', $depositoId);
            }
        }

        // Filtro personalizado por nombre de producto usando parámetros de URL
        if (request()->has('producto')) {
            $producto = request()->get('producto');
            if ($producto) {
                CRUD::addClause('whereHas', 'product', function($query) use ($producto) {
                    $query->where('name', 'like', '%' . $producto . '%');
                });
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
        // Bloquear creación para role_representante_legal
        $user = backpack_user();
        if ($user && $user->hasRole('role_representante_legal', 'backpack')) {
            abort(403, 'No tienes permiso para crear stock.');
        }
        CRUD::setValidation(StockLevelRequest::class);
        
        // Filtrar productos según el área del responsable
        $user = backpack_user();
        $productOptions = null;
        
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            // Obtener las áreas de responsabilidad del usuario con sus nombres
            $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->get();
            
            if ($userAreas->isNotEmpty()) {
                // Mapeo de áreas a categorías permitidas
                $areaCategoryMap = [
                    'Informática' => ['Equipos Informáticos', 'Software'],
                    'Salud' => ['Material Médico', 'Reactivos'],
                    'Insumos de Salud' => ['Material Médico', 'Reactivos'],
                    'Mantenimiento' => ['Herramientas', 'Repuestos', 'Limpieza'],
                    'Insumos Generales' => ['Material de Oficina', 'Limpieza', 'Insumos Generales', 'Equipos Informáticos', 'Software'],
                ];
                
                // Obtener todas las categorías permitidas para las áreas del usuario
                $allowedCategoryNames = collect();
                foreach ($userAreas as $area) {
                    $areaName = $area->name;
                    if (isset($areaCategoryMap[$areaName])) {
                        $allowedCategoryNames = $allowedCategoryNames->merge($areaCategoryMap[$areaName]);
                    }
                }
                
                // Obtener los IDs de las categorías permitidas
                $categoryIds = \App\Models\Category::whereIn('name', $allowedCategoryNames->unique())
                    ->pluck('id');
                
                if ($categoryIds->isNotEmpty()) {
                    // Obtener los productos filtrados por categorías
                    $products = \App\Models\Product::whereIn('category_id', $categoryIds)
                        ->pluck('name', 'id')
                        ->toArray();
                    
                    if (!empty($products)) {
                        $productOptions = $products;
                    }
                }
            }
        }
        
        // El request valida product_id (no el nombre de la relación "product").
        if ($productOptions !== null && is_array($productOptions)) {
            CRUD::addField([
                'name' => 'product_id',
                'label' => 'Producto',
                'type' => 'select_from_array',
                'options' => $productOptions,
                'allows_null' => false,
            ]);
        } else {
            CRUD::addField([
                'name' => 'product_id',
                'label' => 'Producto',
                'type' => 'select',
                'entity' => 'product',
                'model' => \App\Models\Product::class,
                'attribute' => 'name',
                'allows_null' => false,
            ]);
        }
        
        // Si el usuario tiene rol role_responsable_area, solo mostrar ubicaciones de sus áreas
        $locationOptions = function ($query) use ($user) {
            if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
                // Obtener las áreas de responsabilidad del usuario
                $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->pluck('name');
                
                if ($userAreas->isNotEmpty()) {
                    // Mapear nombres de áreas a nombres de ubicaciones
                    $areaLocationMap = [
                        'Informática' => \App\Models\Location::WAREHOUSE_GENERAL,
                        'Mantenimiento' => 'Mantenimiento',
                        'Salud' => 'Insumos de Salud',
                        'Insumos de Salud' => 'Insumos de Salud',
                        'Insumos Generales' => 'Insumos Generales',
                    ];
                    
                    $locationNames = [];
                    foreach ($userAreas as $areaName) {
                        if (isset($areaLocationMap[$areaName])) {
                            $locationNames[] = $areaLocationMap[$areaName];
                        } else {
                            $locationNames[] = $areaName;
                        }
                    }
                    
                    // Filtrar solo las ubicaciones que coinciden con los nombres mapeados
                    return $query->whereIn('name', $locationNames)->get();
                } else {
                    // Si no tiene áreas asignadas, no mostrar ubicaciones
                    return collect();
                }
            } else {
                // Para otros roles, mostrar todas las ubicaciones de áreas de responsabilidad
                return $query->whereIn('name', \App\Models\Location::warehouseNames())->get();
            }
        };
        
        CRUD::addField([
            'name' => 'location_id',
            'label' => 'Depósito',
            'type' => 'select',
            'entity' => 'location',
            'model' => 'App\Models\Location',
            'attribute' => 'name',
            'options' => $locationOptions,
        ]);
        
        CRUD::addField([
            'name' => 'quantity',
            'label' => 'Cantidad',
            'type' => 'number',
            'attributes' => [
                'step' => 1,
                'min' => 0,
            ],
        ]);

        CRUD::addField([
            'name' => 'date',
            'label' => 'Fecha de ingreso',
            'type' => 'date',
            'default' => now()->format('Y-m-d'),
        ]);

        $current = $this->crud->getOperation() === 'update' ? $this->crud->getCurrentEntry() : null;

        CRUD::addField([
            'name' => 'document_kind',
            'label' => 'Comprobante de ingreso',
            'type' => 'select_from_array',
            'options' => [
                'factura' => 'Factura',
                'remito' => 'Remito',
            ],
            'allows_null' => true,
            'default' => $current?->document_kind,
            'hint' => 'El ingreso de stock debe quedar asociado a una factura de proveedor o a un remito.',
            'wrapper' => ['class' => 'form-group col-sm-12'],
        ]);
        CRUD::addField([
            'name' => 'supplier_invoice_id',
            'label' => 'Factura',
            'type' => 'select_from_array',
            'options' => \App\Models\SupplierInvoice::optionsForSelect(),
            'allows_null' => true,
            'default' => $current?->supplier_invoice_id,
            'wrapper' => ['class' => 'form-group col-sm-12 js-stock-doc-factura'],
        ]);
        CRUD::addField([
            'name' => 'remito_id',
            'label' => 'Remito',
            'type' => 'select_from_array',
            'options' => \App\Models\Remito::optionsForSelect(),
            'allows_null' => true,
            'default' => $current?->remito_id,
            'hint' => 'Si el remito todavía no está cargado, créelo desde Remitos.',
            'wrapper' => ['class' => 'form-group col-sm-12 js-stock-doc-remito'],
        ]);
        CRUD::addField([
            'name' => 'stock_document_kind_script',
            'type' => 'custom_html',
            'label' => false,
            'wrapper' => false,
            'value' => <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', function () {
    var kindSelect = document.querySelector('[name="document_kind"]');
    var facturaWrap = document.querySelector('.js-stock-doc-factura');
    var remitoWrap = document.querySelector('.js-stock-doc-remito');
    if (!kindSelect || !facturaWrap || !remitoWrap) {
        return;
    }

    function toggleDocumentFields() {
        var kind = kindSelect.value;
        facturaWrap.style.display = kind === 'factura' ? '' : 'none';
        remitoWrap.style.display = kind === 'remito' ? '' : 'none';
    }

    if (window.jQuery) {
        jQuery(kindSelect).on('change', toggleDocumentFields);
    } else {
        kindSelect.addEventListener('change', toggleDocumentFields);
    }
    toggleDocumentFields();
});
</script>
HTML,
        ]);
        
        // Campo hidden para asignar automáticamente el usuario actual
        $user = backpack_user();
        if ($user) {
            CRUD::addField([
                'name' => 'last_updated_by',
                'type' => 'hidden',
                'value' => $user->id,
            ]);
        }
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
        // Bloquear edición para role_representante_legal
        $user = backpack_user();
        if ($user && $user->hasRole('role_representante_legal', 'backpack')) {
            abort(403, 'No tienes permiso para editar stock.');
        }
        
        $this->setupCreateOperation();
        
        // En actualización, también asignar automáticamente el usuario actual
        $user = backpack_user();
        if ($user) {
            CRUD::modifyField('last_updated_by', [
                'value' => $user->id,
            ]);
        }

        $entry = $this->crud->getCurrentEntry();
        $deliveryHtml = $entry instanceof \App\Models\StockLevel ? $this->stockDeliveryActionHtml($entry) : '';
        if ($deliveryHtml !== '') {
            CRUD::addField([
                'name' => 'delivery_from_stock',
                'type' => 'custom_html',
                'value' => $deliveryHtml,
            ]);
        }
    }

    /**
     * Entrega desde este stock: administración del sistema, administración del instituto y compras.
     */
    protected function stockDeliveryActionHtml(\App\Models\StockLevel $stock, bool $compact = false): string
    {
        $user = backpack_user();
        if (! $user || ! $user->canRegisterDeliveryForAnyArea() || (int) $stock->quantity <= 0) {
            return '';
        }

        $url = backpack_url('delivery/create?product_id='.$stock->product_id.'&location_id='.$stock->location_id);
        if ($compact) {
            return '<a href="'.e($url).'" class="btn btn-sm btn-success"><i class="la la-people-carry"></i> Entregar</a>';
        }

        $stock->loadMissing(['product', 'location']);
        $productName = $stock->product->name ?? 'este producto';
        $locationName = $stock->location->name ?? 'este depósito';

        return '<div class="card mb-0" style="border-left: 4px solid #28a745;">'
            .'<div class="card-body">'
            .'<h5 class="card-title"><i class="la la-people-carry"></i> Registrar entrega</h5>'
            .'<p class="card-text">Hay <strong>'.number_format((int) $stock->quantity).'</strong> de '.e($productName).' en '.e($locationName).'. Podés entregarlas a una solicitud general pendiente, también en forma parcial.</p>'
            .'<a href="'.e($url).'" class="btn btn-success"><i class="la la-plus"></i> Registrar entrega</a>'
            .'</div></div>';
    }

    /**
     * Store the resource in the database.
     */
    public function store()
    {
        // Si el usuario tiene rol role_responsable_area, verificar que solo pueda crear stock en sus áreas
        $user = backpack_user();
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            $locationId = request()->input('location_id');
            if ($locationId) {
                $location = \App\Models\Location::find($locationId);
                if ($location) {
                    // Obtener las áreas de responsabilidad del usuario
                    $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->pluck('name');
                    
                    // Mapear nombres de áreas a nombres de ubicaciones
                    $areaLocationMap = [
                        'Informática' => \App\Models\Location::WAREHOUSE_GENERAL,
                        'Mantenimiento' => 'Mantenimiento',
                        'Salud' => 'Insumos de Salud',
                        'Insumos de Salud' => 'Insumos de Salud',
                        'Insumos Generales' => 'Insumos Generales',
                    ];
                    
                    $locationNames = [];
                    foreach ($userAreas as $areaName) {
                        if (isset($areaLocationMap[$areaName])) {
                            $locationNames[] = $areaLocationMap[$areaName];
                        } else {
                            $locationNames[] = $areaName;
                        }
                    }
                    
                    // Verificar que la ubicación pertenezca a una de sus áreas
                    if (!in_array($location->name, $locationNames)) {
                        abort(403, 'No tienes permiso para crear stock en esta ubicación. Solo puedes crear stock en tus áreas de responsabilidad.');
                    }
                }
            }
        }
        
        // Asegurar que el last_updated_by esté asignado antes de guardar
        if ($user && !request()->has('last_updated_by')) {
            request()->merge(['last_updated_by' => $user->id]);
        }
        
        return $this->traitStore();
    }

    /**
     * Update the specified resource in storage.
     */
    public function update()
    {
        $this->crud->hasAccessOrFail('update');
        
        // Si el usuario tiene rol role_responsable_area, verificar que solo pueda actualizar stock de sus áreas
        $user = backpack_user();
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            $entry = $this->crud->getCurrentEntry();
            if ($entry) {
                $location = $entry->location;
                if ($location) {
                    // Obtener las áreas de responsabilidad del usuario
                    $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->pluck('name');
                    
                    // Mapear nombres de áreas a nombres de ubicaciones
                    $areaLocationMap = [
                        'Informática' => \App\Models\Location::WAREHOUSE_GENERAL,
                        'Mantenimiento' => 'Mantenimiento',
                        'Salud' => 'Insumos de Salud',
                        'Insumos de Salud' => 'Insumos de Salud',
                        'Insumos Generales' => 'Insumos Generales',
                    ];
                    
                    $locationNames = [];
                    foreach ($userAreas as $areaName) {
                        if (isset($areaLocationMap[$areaName])) {
                            $locationNames[] = $areaLocationMap[$areaName];
                        } else {
                            $locationNames[] = $areaName;
                        }
                    }
                    
                    // Verificar que la ubicación pertenezca a una de sus áreas
                    if (!in_array($location->name, $locationNames)) {
                        abort(403, 'No tienes permiso para modificar el stock de esta ubicación. Solo puedes modificar el stock de tus áreas de responsabilidad.');
                    }
                }
            }
            
            // También verificar la nueva ubicación si se está cambiando
            $locationId = request()->input('location_id');
            if ($locationId) {
                $newLocation = \App\Models\Location::find($locationId);
                if ($newLocation) {
                    $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->pluck('name');
                    
                    $areaLocationMap = [
                        'Informática' => \App\Models\Location::WAREHOUSE_GENERAL,
                        'Mantenimiento' => 'Mantenimiento',
                        'Salud' => 'Insumos de Salud',
                        'Insumos de Salud' => 'Insumos de Salud',
                        'Insumos Generales' => 'Insumos Generales',
                    ];
                    
                    $locationNames = [];
                    foreach ($userAreas as $areaName) {
                        if (isset($areaLocationMap[$areaName])) {
                            $locationNames[] = $areaLocationMap[$areaName];
                        } else {
                            $locationNames[] = $areaName;
                        }
                    }
                    
                    if (!in_array($newLocation->name, $locationNames)) {
                        abort(403, 'No tienes permiso para modificar el stock de esta ubicación. Solo puedes modificar el stock de tus áreas de responsabilidad.');
                    }
                }
            }
        }
        
        // Asegurar que el last_updated_by esté asignado antes de actualizar
        if ($user) {
            request()->merge(['last_updated_by' => $user->id]);
        }
        
        // Llamar al método del trait
        return $this->traitUpdate();
    }
    
    /**
     * Setup delete operation - verificar permisos para role_responsable_area
     */
    protected function setupDeleteOperation()
    {
        // Solo el administrador del sistema puede eliminar stock
        $user = backpack_user();
        if (!$user || !$user->hasRole('role_admin_sistema', 'backpack')) {
            abort(403, 'Solo el administrador del sistema puede eliminar stock.');
        }
    }
    
    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $this->crud->hasAccessOrFail('delete');
        
        // Solo el administrador del sistema puede eliminar stock
        $user = backpack_user();
        if (!$user || !$user->hasRole('role_admin_sistema', 'backpack')) {
            abort(403, 'Solo el administrador del sistema puede eliminar stock.');
        }
        
        return $this->crud->delete($id);
    }
}
