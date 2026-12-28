<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\DeliveryRequest;
use App\Models\Delivery;
use App\Models\DeliveryDetail;
use App\Models\PurchaseRequest;
use App\Models\Reception;
use Backpack\CRUD\app\Http\Controllers\CrudController;
use Backpack\CRUD\app\Library\CrudPanel\CrudPanelFacade as CRUD;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Class DeliveryCrudController
 * @package App\Http\Controllers\Admin
 * @property-read \Backpack\CRUD\app\Library\CrudPanel\CrudPanel $crud
 */
class DeliveryCrudController extends CrudController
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
        CRUD::setModel(\App\Models\Delivery::class);
        CRUD::setRoute(config('backpack.base.route_prefix') . '/delivery');
        CRUD::setEntityNameStrings('entrega', 'entregas');
    }

    /**
     * Define what happens when the List operation is loaded.
     * 
     * @see  https://backpackforlaravel.com/docs/crud-operation-list-entries
     * @return void
     */
    protected function setupListOperation()
    {
        // Cargar relaciones para evitar N+1 queries
        CRUD::addClause('with', ['reception', 'generalRequest', 'purchaseRequest', 'receivedBy', 'deliveredBy']);
        
        // Ocultar botones de editar y eliminar para role_admin_institucion
        $user = backpack_user();
        if ($user && $user->hasRole('role_admin_institucion', 'backpack')) {
            CRUD::removeButton('update');
            CRUD::removeButton('delete');
        }
        
        // Si el usuario tiene rol role_personal, solo mostrar entregas donde él es el receptor
        if ($user && $user->hasRole('role_personal')) {
            CRUD::addClause('where', 'received_by', $user->id);
            
            // Ocultar botones de crear, editar y eliminar para role_personal
            CRUD::removeButton('create');
            CRUD::removeButton('update');
            CRUD::removeButton('delete');
        } elseif ($user && $user->hasResponsableAreaOrInstituteAuthorityRole()) {
            // role_responsable_area puede ver todas las entregas y crearlas
            // No se aplica filtro adicional
        }
        
        // Si el usuario es role_responsable_compras, usar botón de editar personalizado
        if ($user && $user->hasRole('role_responsable_compras', 'backpack')) {
            CRUD::removeButton('update');
            CRUD::addButton('line', 'edit_delivery', 'view', 'crud::buttons.edit_delivery', 'beginning');
            CRUD::removeButton('delete');
            CRUD::addButton('line', 'delete_delivery', 'view', 'crud::buttons.delete_delivery', 'end');
        }
        
        // Columna para mostrar la solicitud relacionada (General o Purchase)
        CRUD::addColumn([
            'name' => 'request_info',
            'label' => 'Solicitud',
            'type' => 'closure',
            'function' => function($entry) {
                if ($entry->generalRequest) {
                    return '<span class="badge bg-info">SG: ' . e($entry->generalRequest->number) . '</span>';
                } elseif ($entry->purchaseRequest) {
                    return '<span class="badge bg-primary">SC: ' . e($entry->purchaseRequest->request_number) . '</span>';
                }
                return '<span class="badge bg-secondary">Sin solicitud</span>';
            },
            'escaped' => false,
        ]);
        
        // Columna opcional para número de recepción (si existe)
        CRUD::addColumn([
            'name' => 'reception_id',
            'label' => 'Recepción',
            'type' => 'closure',
            'function' => function($entry) {
                if ($entry->reception) {
                    return '<span class="badge bg-success">REC-' . $entry->reception->id . '</span>';
                }
                return '<span class="badge bg-secondary">Sin recepción</span>';
            },
            'escaped' => false,
        ]);
        
        CRUD::column('delivery_date')->label('Fecha');
        
        CRUD::addColumn([
            'name' => 'delivered_by',
            'label' => 'Entregado por',
            'type' => 'select',
            'entity' => 'deliveredBy',
            'attribute' => 'name',
            'model' => 'App\Models\User',
        ]);

        CRUD::addColumn([
            'name' => 'received_by',
            'label' => 'Recibido por',
            'type' => 'select',
            'entity' => 'receivedBy',
            'attribute' => 'name',
            'model' => 'App\Models\User',
        ]);
        
        // Agregar botón PDF en la lista
        CRUD::addColumn([
            'name' => 'pdf_button',
            'label' => 'PDF',
            'type' => 'custom_html',
            'value' => function($entry) {
                return '<a href="' . route('delivery.pdf', $entry->id) . '" class="btn btn-sm" target="_blank" data-toggle="tooltip" title="Descargar Comprobante de Entrega" style="background-color: #800020; border-color: #800020; color: white !important;">
                    <i class="la la-file-pdf" style="color: white !important;"></i> <span style="color: white !important;">PDF</span>
                </a>';
            },
            'escaped' => false,
        ]);
    }

    /**
     * Define what happens when the Create operation is loaded.
     * 
     * @see https://backpackforlaravel.com/docs/crud-operation-create
     * @return void
     */
    protected function setupCreateOperation()
    {
        // Si el usuario tiene rol role_personal, no puede crear entregas
        $user = backpack_user();
        if ($user && $user->hasRole('role_personal')) {
            abort(403, 'No tienes permiso para crear entregas. Solo puedes ver las entregas que recibes.');
        }
        // role_responsable_area puede crear entregas, no se bloquea
        
        CRUD::setValidation(DeliveryRequest::class);
        
        // Verificar si viene desde una solicitud general, una solicitud de compra o una recepción
        $generalRequestId = request()->get('general_request_id');
        $purchaseRequestId = request()->get('purchase_request_id');
        $receptionId = request()->get('reception_id');
        $generalRequest = null;
        if ($generalRequestId) {
            $generalRequest = \App\Models\GeneralRequest::with(['createdBy', 'requestingUser'])->find($generalRequestId);
        }
        if ($receptionId && ! $purchaseRequestId) {
            $linkedReception = Reception::with('purchase_order')->find($receptionId);
            $purchaseRequestId = $linkedReception?->purchase_order?->purchase_request_id;
        }
        $fromPurchase = $purchaseRequestId && ! $generalRequestId;
        $stockProductId = request()->get('product_id');
        $stockLocationId = request()->get('location_id');
        $stockAreaIds = collect();
        if ($stockLocationId && ! $fromPurchase && ! $generalRequestId) {
            $stockLocation = \App\Models\Location::find($stockLocationId);
            if ($stockLocation) {
                $locationAreaNames = [
                    'Insumos de Salud' => ['Salud', 'Insumos de Salud'],
                ];
                $areaNames = $locationAreaNames[$stockLocation->name] ?? [$stockLocation->name];
                $stockAreaIds = \App\Models\ResponsibilityArea::whereIn('name', $areaNames)->pluck('id');
            }
        }
        
        // Campo informativo
        $infoMessage = '<div class="alert alert-info">
            <i class="la la-info-circle"></i> <strong>Nota:</strong> Las entregas pueden realizarse desde stock disponible o desde una recepción. 
            Debe seleccionar una solicitud general o una solicitud de compra. La recepción es opcional.
        </div>';
        
        if ($generalRequest) {
            $infoMessage = '<div class="alert alert-success">
                <i class="la la-info-circle"></i> <strong>Registrando entrega para:</strong> ' . e($generalRequest->number) . ' - ' . e($generalRequest->title) . '
            </div>';
        } elseif ($stockProductId && ! $fromPurchase) {
            $stockProduct = \App\Models\Product::find($stockProductId);
            $stockLocation = isset($stockLocation) ? $stockLocation : \App\Models\Location::find($stockLocationId);
            $infoMessage = '<div class="alert alert-success">
                <i class="la la-people-carry"></i> <strong>Entrega desde stock:</strong> '
                .e($stockProduct->name ?? 'producto')
                .' en '.e($stockLocation->name ?? 'depósito')
                .'. Elegí la solicitud general y la cantidad a entregar.
            </div>';
        }
        
        CRUD::addField([
            'name' => 'delivery_info',
            'label' => 'Información',
            'type' => 'custom_html',
            'value' => $infoMessage,
        ]);
        
        // Campo para seleccionar tipo de solicitud
        CRUD::addField([
            'name' => 'request_type',
            'label' => 'Tipo de Solicitud',
            'type' => 'select_from_array',
            'options' => [
                'general' => 'Solicitud General',
                'purchase' => 'Solicitud de Compra',
            ],
            'default' => $fromPurchase ? 'purchase' : 'general',
            'allows_null' => false,
            'attributes' => [
                'id' => 'request_type_select',
            ],
        ]);
        
        // Campo para solicitud general (mostrar/ocultar según tipo)
        // Si viene desde una solicitud general específica, pre-seleccionarla
        $user = backpack_user();
        $generalRequestOptions = function ($query) use ($generalRequestId, $user, $stockProductId, $stockAreaIds, $fromPurchase) {
            // Incluye entregas parciales. Oculta las que ya no admiten más entregas.
            $query->whereNotIn('status', ['entregada_totalmente', 'archivada'])
                ->orderByDesc('id');

            $seesAllAreas = $user && $user->canRegisterDeliveryForAnyArea();
            // El responsable de área solo ve solicitudes de su área. Administración y compras ven todas.
            if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole() && ! $seesAllAreas) {
                $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->pluck('id');
                if ($userAreas->isNotEmpty()) {
                    $query->whereIn('area_id', $userAreas);
                } else {
                    $query->where('id', 0);
                }
            }

            if (! $generalRequestId && ! $fromPurchase && $stockProductId) {
                if ($stockAreaIds->isNotEmpty()) {
                    $query->whereIn('area_id', $stockAreaIds);
                }
            }
            
            if ($generalRequestId) {
                return $query->where('id', $generalRequestId)->get();
            }

            return $query->get();
        };
        
        CRUD::addField([
            'name' => 'general_request_id',
            'label' => 'Solicitud General',
            'type' => 'select',
            'model' => 'App\Models\GeneralRequest',
            'attribute' => 'number',
            'allows_null' => false,
            'default' => $generalRequestId ?: ($stockProductId && ! $fromPurchase
                ? \App\Models\GeneralRequest::query()
                    ->whereNotIn('status', ['entregada_totalmente', 'archivada'])
                    ->when($stockAreaIds->isNotEmpty(), function ($q) use ($stockAreaIds) {
                        $q->whereIn('area_id', $stockAreaIds);
                    })
                    ->orderByDesc('id')
                    ->value('id')
                : null),
            'options' => $generalRequestOptions,
            'attributes' => [
                'id' => 'general_request_select',
                'style' => 'display: block;',
            ],
        ]);
        
        // Campo para solicitud de compra (mostrar/ocultar según tipo)
        // Solo mostrar solicitudes que no tienen entregas asociadas
        CRUD::addField([
            'name' => 'purchase_request_id',
            'label' => 'Solicitud de Compra',
            'type' => 'select',
            'model' => 'App\Models\PurchaseRequest',
            'attribute' => 'request_number',
            'allows_null' => false,
            'default' => $purchaseRequestId,
            'options' => function ($query) use ($purchaseRequestId) {
                $query->orderByDesc('id');
                if ($purchaseRequestId) {
                    return $query->where(function ($q) use ($purchaseRequestId) {
                        $q->whereDoesntHave('deliveries')->orWhere('id', $purchaseRequestId);
                    })->get();
                }

                return $query->whereDoesntHave('deliveries')->get();
            },
            'attributes' => [
                'id' => 'purchase_request_select',
            ],
        ]);
        
        // Campo opcional para recepción
        // Si es role_responsable_area, solo mostrar sus propias recepciones
        $receptionOptions = function ($query) use ($user) {
            if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole() && ! $user->canRegisterDeliveryForAnyArea()) {
                // Solo mostrar recepciones donde el usuario es el area_manager_id
                return $query->where('area_manager_id', $user->id)->get();
            }
            // Para otros roles, mostrar todas las recepciones
            return $query->get();
        };
        
        CRUD::addField([
            'name' => 'reception_id',
            'label' => 'Recepción (Opcional)',
            'type' => 'select',
            'entity' => 'reception',
            'attribute' => 'number',
            'model' => 'App\Models\Reception',
            'allows_null' => true,
            'default' => $receptionId,
            'hint' => 'Opcional: Solo si la entrega proviene de una recepción específica',
            'options' => $receptionOptions,
        ]);
        
        $productsFormUrl = json_encode(route('delivery.products-form'));
        $stockProductQuery = $stockProductId ? '&product_id='.(int) $stockProductId : '';
        // Script para mostrar/ocultar campos y cargar cantidades al elegir la solicitud general
        CRUD::addField([
            'name' => 'request_type_script',
            'type' => 'custom_html',
            'value' => '
            <script>
            document.addEventListener("DOMContentLoaded", function() {
                const requestTypeSelect = document.getElementById("request_type_select");
                const generalRequestSelectEl = document.getElementById("general_request_select");
                const purchaseRequestSelectEl = document.getElementById("purchase_request_select");
                const generalRequestSelect = generalRequestSelectEl.closest(".form-group");
                const purchaseRequestSelect = purchaseRequestSelectEl.closest(".form-group");
                const productsUrl = '.$productsFormUrl.';
                const isEdit = /\\/delivery\\/\\d+\\/edit/.test(window.location.pathname);

                function loadDeliveryProducts(generalRequestId) {
                    const slot = document.getElementById("delivery-products-slot");
                    if (!slot || isEdit) {
                        return;
                    }
                    if (!generalRequestId) {
                        slot.innerHTML = "<div class=\"alert alert-secondary mb-0\">Elegí una solicitud general para agregar los productos a entregar.</div>";
                        return;
                    }
                    slot.innerHTML = "<div class=\"alert alert-info mb-0\">Cargando productos...</div>";
                    fetch(productsUrl + "?general_request_id=" + encodeURIComponent(generalRequestId) + "'.($stockProductQuery).'", {
                        headers: { "X-Requested-With": "XMLHttpRequest", "Accept": "text/html" },
                        credentials: "same-origin"
                    }).then(function(response) {
                        if (!response.ok) {
                            throw new Error("load failed");
                        }
                        return response.text();
                    }).then(function(html) {
                        slot.innerHTML = html;
                        slot.querySelectorAll("script").forEach(function(oldScript) {
                            const newScript = document.createElement("script");
                            newScript.textContent = oldScript.textContent;
                            oldScript.replaceWith(newScript);
                        });
                        const box = document.getElementById("delivery-products-container");
                        const receivedBy = box ? box.getAttribute("data-received-by") : "";
                        const receivedSelect = document.querySelector("select[name=\\"received_by\\"]");
                        if (receivedBy && receivedSelect) {
                            receivedSelect.value = receivedBy;
                            if (window.jQuery) {
                                window.jQuery(receivedSelect).trigger("change");
                            }
                        }
                        if (typeof window.initGeneralDeliveryProductPicker === "function") {
                            window.initGeneralDeliveryProductPicker();
                        }
                    }).catch(function() {
                        slot.innerHTML = "<div class=\"alert alert-danger mb-0\">No se pudieron cargar los productos de la solicitud.</div>";
                    });
                }
                
                function toggleRequestFields() {
                    if (requestTypeSelect.value === "general") {
                        generalRequestSelect.style.display = "block";
                        purchaseRequestSelect.style.display = "none";
                        purchaseRequestSelectEl.value = "";
                        loadDeliveryProducts(generalRequestSelectEl.value);
                    } else {
                        generalRequestSelect.style.display = "none";
                        purchaseRequestSelect.style.display = "block";
                        generalRequestSelectEl.value = "";
                        loadPurchaseDeliveryProducts(purchaseRequestSelectEl.value);
                    }
                }

                function loadPurchaseDeliveryProducts(purchaseRequestId) {
                    const slot = document.getElementById("delivery-products-slot");
                    if (!slot || isEdit) {
                        return;
                    }
                    if (!purchaseRequestId) {
                        slot.innerHTML = "<div class=\"alert alert-secondary mb-0\">Elegí una solicitud de compra para indicar las cantidades a entregar.</div>";
                        return;
                    }
                    slot.innerHTML = "<div class=\"alert alert-info mb-0\">Cargando productos...</div>";
                    fetch(productsUrl + "?purchase_request_id=" + encodeURIComponent(purchaseRequestId), {
                        headers: { "X-Requested-With": "XMLHttpRequest", "Accept": "text/html" },
                        credentials: "same-origin"
                    }).then(function(response) {
                        if (!response.ok) {
                            throw new Error("load failed");
                        }
                        return response.text();
                    }).then(function(html) {
                        slot.innerHTML = html;
                        const box = document.getElementById("delivery-products-container");
                        const receivedBy = box ? box.getAttribute("data-received-by") : "";
                        const receivedSelect = document.querySelector("select[name=\\"received_by\\"]");
                        if (receivedBy && receivedSelect) {
                            receivedSelect.value = receivedBy;
                            if (window.jQuery) {
                                window.jQuery(receivedSelect).trigger("change");
                            }
                        }
                    }).catch(function() {
                        slot.innerHTML = "<div class=\"alert alert-danger mb-0\">No se pudieron cargar los productos de la solicitud de compra.</div>";
                    });
                }
                
                requestTypeSelect.addEventListener("change", toggleRequestFields);
                generalRequestSelectEl.addEventListener("change", function() {
                    if (requestTypeSelect.value === "general") {
                        loadDeliveryProducts(generalRequestSelectEl.value);
                    }
                });
                purchaseRequestSelectEl.addEventListener("change", function() {
                    if (requestTypeSelect.value === "purchase") {
                        loadPurchaseDeliveryProducts(purchaseRequestSelectEl.value);
                    }
                });
                if (window.jQuery) {
                    window.jQuery(generalRequestSelectEl).on("select2:select", function() {
                        if (requestTypeSelect.value === "general") {
                            loadDeliveryProducts(generalRequestSelectEl.value);
                        }
                    });
                    window.jQuery(purchaseRequestSelectEl).on("select2:select", function() {
                        if (requestTypeSelect.value === "purchase") {
                            loadPurchaseDeliveryProducts(purchaseRequestSelectEl.value);
                        }
                    });
                }
                toggleRequestFields();
            });
            </script>
            ',
        ]);
        CRUD::field('delivery_date')->label('Fecha');
        
        // Campo oculto para asignar automáticamente el usuario logueado como entregado por
        $user = backpack_user();
        if ($user) {
            CRUD::addField([
                'name' => 'delivered_by',
                'type' => 'hidden',
                'value' => $user->id,
            ]);
        }
        
        // Validar que la solicitud general no esté totalmente entregada
        if ($generalRequest && $generalRequest->status === 'entregada_totalmente') {
            abort(403, 'No se puede crear una entrega para una solicitud que ya está totalmente entregada.');
        }
        
        // Pre-llenar received_by con el solicitante efectivo de la solicitud general si viene desde ahí
        $receivedByDefault = null;
        if ($generalRequest) {
            $receivedByDefault = $generalRequest->solicitingUserId();
        }
        
        CRUD::addField([
            'name' => 'received_by',
            'label' => 'Recibido por',
            'type' => 'select',
            'entity' => 'receivedBy',
            'attribute' => 'name',
            'model' => 'App\Models\User',
            'default' => $receivedByDefault,
        ]);
        if ($this->crud->getCurrentOperation() !== 'update') {
            CRUD::addField([
                'name' => 'delivery_products_slot',
                'label' => 'Productos a Entregar',
                'type' => 'custom_html',
                'value' => '<div id="delivery-products-slot"></div>',
            ]);
        }
    }

    /**
     * HTML de cantidades a entregar para la solicitud general elegida en el formulario.
     */
    public function productsForm()
    {
        $user = backpack_user();
        if ($user && $user->hasRole('role_personal')) {
            abort(403, 'No tienes permiso para registrar entregas.');
        }

        if (request()->filled('purchase_request_id')) {
            $purchaseRequest = PurchaseRequest::with('details.product')->find(request()->query('purchase_request_id'));
            if (! $purchaseRequest) {
                return response('<div class="alert alert-warning mb-0">Seleccioná una solicitud de compra.</div>', 404);
            }

            return response($this->getPurchaseDeliveryProductsHtml($purchaseRequest));
        }

        $generalRequestId = request()->query('general_request_id');
        $generalRequest = \App\Models\GeneralRequest::with(['details.product', 'area', 'deliveries.details.product'])->find($generalRequestId);
        if (! $generalRequest) {
            return response('<div class="alert alert-warning mb-0">Seleccioná una solicitud general.</div>', 404);
        }

        if (in_array($generalRequest->status, ['entregada_totalmente', 'archivada'], true)) {
            return response('<div class="alert alert-success mb-0">Esta solicitud ya no admite nuevas entregas.</div>');
        }

        $seesAllAreas = $user && $user->canRegisterDeliveryForAnyArea();
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole() && ! $seesAllAreas) {
            $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->pluck('id');
            if ($generalRequest->area_id && ! $userAreas->contains($generalRequest->area_id)) {
                abort(403, 'No puedes registrar entregas para solicitudes de otras áreas.');
            }
        }

        return response($this->getDeliveryProductsHtml($generalRequest));
    }

    /**
     * Stock disponible del producto en el depósito del área de la solicitud.
     */
    private function stockAvailableForGeneralRequest(\App\Models\GeneralRequest $generalRequest, int $productId): int
    {
        $location = null;
        if ($generalRequest->area) {
            $areaLocationMap = [
                'Informática' => \App\Models\Location::WAREHOUSE_GENERAL,
                'Mantenimiento' => \App\Models\Location::WAREHOUSE_MAINTENANCE,
                'Salud' => \App\Models\Location::WAREHOUSE_HEALTH,
                'Insumos de Salud' => \App\Models\Location::WAREHOUSE_HEALTH,
                'Insumos Generales' => \App\Models\Location::WAREHOUSE_GENERAL,
            ];
            $areaName = $generalRequest->area->name;
            $locationName = $areaLocationMap[$areaName] ?? $areaName;
            $location = \App\Models\Location::where('name', $locationName)->first();
        }

        $query = \App\Models\StockLevel::where('product_id', $productId);
        if ($location) {
            $query->where('location_id', $location->id);
        }

        return (int) $query->sum('quantity');
    }

    /**
     * Cantidades a entregar de una solicitud de compra (permite entrega parcial).
     */
    private function getPurchaseDeliveryProductsHtml(PurchaseRequest $purchaseRequest): string
    {
        $purchaseRequest->loadMissing('details.product');
        $receivedById = (int) ($purchaseRequest->requesting_user_id ?? 0);
        $html = '<div id="delivery-products-container" data-received-by="'.$receivedById.'">';
        $html .= '<div class="alert alert-info">';
        $html .= '<i class="la la-info-circle"></i> <strong>Nota:</strong> Podés entregar cantidades parciales. Lo pendiente descuenta lo ya entregado de esta solicitud de compra.';
        $html .= '</div>';
        $html .= '<table class="table table-bordered">';
        $html .= '<thead style="background-color: #871f1f; color: white;"><tr>';
        $html .= '<th>Producto</th><th class="text-center">Solicitado</th><th class="text-center">Ya entregado</th><th class="text-center">Pendiente</th><th class="text-center">Cantidad a entregar</th><th>Observaciones</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($purchaseRequest->details as $detail) {
            if (! $detail->product_id) {
                continue;
            }
            $requestedQty = (int) ($detail->requested_quantity ?? 0);
            $deliveredQty = (int) DeliveryDetail::query()
                ->whereHas('delivery', function ($q) use ($purchaseRequest) {
                    $q->where('purchase_request_id', $purchaseRequest->id);
                })
                ->where('product_id', $detail->product_id)
                ->sum('delivered_quantity');
            $pendingQty = max(0, $requestedQty - $deliveredQty);
            $productName = $detail->product->name ?? ('Producto #'.$detail->product_id);
            if (is_array($productName)) {
                $productName = 'Producto #'.$detail->product_id;
            }

            $html .= '<tr>';
            $html .= '<td><strong>'.e($productName).'</strong></td>';
            $html .= '<td class="text-center"><span class="badge bg-primary">'.number_format($requestedQty).'</span></td>';
            $html .= '<td class="text-center"><span class="badge bg-'.($deliveredQty > 0 ? 'success' : 'secondary').'">'.number_format($deliveredQty).'</span></td>';
            $html .= '<td class="text-center"><span class="badge bg-warning">'.number_format($pendingQty).'</span></td>';
            $html .= '<td class="text-center">';
            $html .= '<input type="number" name="delivery_products['.$detail->product_id.'][quantity]" class="form-control" min="0" max="'.$pendingQty.'" value="'.$pendingQty.'" style="width: 100px; margin: 0 auto;"'.($pendingQty <= 0 ? ' disabled' : '').'>';
            $html .= '</td>';
            $html .= '<td><input type="text" name="delivery_products['.$detail->product_id.'][observations]" class="form-control" placeholder="Observaciones (opcional)"'.($pendingQty <= 0 ? ' disabled' : '').'></td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table></div>';

        return $html;
    }
    
    private function deliveryProductsHaveQuantity($deliveryProducts): bool
    {
        if (! is_array($deliveryProducts)) {
            return false;
        }

        foreach ($deliveryProducts as $productData) {
            if ((int) ($productData['quantity'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Generate HTML for delivery products selection
     */
    private function getDeliveryProductsHtml($generalRequest)
    {
        return $this->buildGeneralRequestDeliveryProductsHtml($generalRequest);
    }

    /**
     * Generate HTML for delivery products selection (for edit)
     */
    private function getDeliveryProductsHtmlForEdit($generalRequest, $delivery)
    {
        $current = [];
        $delivery->load('details');
        foreach ($delivery->details as $detail) {
            $current[(int) $detail->product_id] = [
                'quantity' => (int) $detail->delivered_quantity,
                'observations' => (string) ($detail->observations ?? ''),
                'name' => $detail->product->name ?? null,
            ];
        }
        $delivery->loadMissing('details.product');
        foreach ($delivery->details as $detail) {
            $current[(int) $detail->product_id]['name'] = $detail->product->name ?? ('Producto #'.$detail->product_id);
            $current[(int) $detail->product_id]['unit'] = $detail->product->unit_measurement ?? '';
        }

        return $this->buildGeneralRequestDeliveryProductsHtml($generalRequest, $current, (int) $delivery->id);
    }

    /**
     * Entrega desde solicitud general: se agregan productos a mano.
     *
     * @param  array<int, array<string, mixed>>  $currentDelivery
     */
    private function buildGeneralRequestDeliveryProductsHtml($generalRequest, array $currentDelivery = [], ?int $excludeDeliveryId = null): string
    {
        $generalRequest->loadMissing(['area', 'deliveries.details.product', 'details.product']);
        $receivedById = (int) $generalRequest->solicitingUserId();
        $areaId = (int) ($generalRequest->area_id ?? 0);
        $prefillProductId = (int) request()->query('product_id', 0);

        $alreadyDelivered = [];
        foreach ($generalRequest->deliveries as $delivery) {
            if ($excludeDeliveryId && (int) $delivery->id === $excludeDeliveryId) {
                continue;
            }
            foreach ($delivery->details as $deliveryDetail) {
                $productId = (int) $deliveryDetail->product_id;
                if (! isset($alreadyDelivered[$productId])) {
                    $alreadyDelivered[$productId] = [
                        'name' => $deliveryDetail->product->name ?? ('Producto #'.$productId),
                        'quantity' => 0,
                    ];
                }
                $alreadyDelivered[$productId]['quantity'] += (int) ($deliveryDetail->delivered_quantity ?? 0);
            }
        }

        $productsUrl = backpack_url('api/productos').($areaId ? '?area_id='.$areaId : '');
        $currentJson = json_encode(array_values(array_map(function ($productId, $row) use ($generalRequest) {
            return [
                'product_id' => (int) $productId,
                'name' => $row['name'] ?? ('Producto #'.$productId),
                'unit' => $row['unit'] ?? '',
                'quantity' => (int) ($row['quantity'] ?? 0),
                'observations' => (string) ($row['observations'] ?? ''),
                'stock' => $this->stockAvailableForGeneralRequest($generalRequest, (int) $productId),
            ];
        }, array_keys($currentDelivery), $currentDelivery)));

        $html = '<div id="delivery-products-container" data-received-by="'.$receivedById.'" data-area-id="'.$areaId.'">';
        $html .= '<div class="alert alert-info">';
        $html .= '<i class="la la-info-circle"></i> <strong>Detalle de lo solicitado:</strong><div class="mt-1">'.nl2br(e($generalRequest->description ?? '')).'</div>';
        $html .= '<div class="mt-2">Agregá los productos a entregar. La cantidad no puede superar el stock disponible.</div>';
        $html .= '</div>';

        if ($alreadyDelivered !== []) {
            $html .= '<div class="mb-3"><strong>Ya entregado en esta solicitud:</strong><ul class="mb-0">';
            foreach ($alreadyDelivered as $row) {
                $html .= '<li>'.e($row['name']).': '.number_format($row['quantity']).'</li>';
            }
            $html .= '</ul></div>';
        }

        $html .= '<div class="row mb-3">';
        $html .= '<div class="col-md-5"><label class="form-label">Producto</label><select id="delivery-product-select" class="form-control"><option value="">Seleccionar un producto...</option></select></div>';
        $html .= '<div class="col-md-2"><label class="form-label">Cantidad</label><input type="number" id="delivery-product-quantity" class="form-control" min="1" value="1"></div>';
        $html .= '<div class="col-md-2"><label class="form-label">Stock</label><div id="delivery-product-stock" class="form-control-plaintext"><span class="badge bg-secondary">Elegí un producto</span></div></div>';
        $html .= '<div class="col-md-3"><label class="form-label">&nbsp;</label><button type="button" id="delivery-add-product-btn" class="btn btn-primary w-100"><i class="la la-plus"></i> Agregar producto</button></div>';
        $html .= '</div>';
        $html .= '<div class="table-responsive"><table class="table table-bordered" id="delivery-selected-products-table">';
        $html .= '<thead style="background-color: #871f1f; color: white;"><tr><th>Producto</th><th class="text-center">Stock</th><th class="text-center">Cantidad a entregar</th><th>Observaciones</th><th></th></tr></thead>';
        $html .= '<tbody id="delivery-selected-products-body"><tr class="delivery-empty-row"><td colspan="5" class="text-muted">Todavía no agregaste productos.</td></tr></tbody>';
        $html .= '</table></div></div>';

        $html .= '<script>
        window.initGeneralDeliveryProductPicker = function() {
            const select = document.getElementById("delivery-product-select");
            const qtyInput = document.getElementById("delivery-product-quantity");
            const stockInfo = document.getElementById("delivery-product-stock");
            const addBtn = document.getElementById("delivery-add-product-btn");
            const tbody = document.getElementById("delivery-selected-products-body");
            if (!select || !addBtn || !tbody || select.dataset.ready === "1") {
                return;
            }
            select.dataset.ready = "1";
            const currentDelivery = '.$currentJson.';
            const prefillProductId = '.(int) $prefillProductId.';
            const productsUrl = '.json_encode($productsUrl).';

            function selectedStock() {
                const option = select.options[select.selectedIndex];
                return option ? parseInt(option.getAttribute("data-stock") || "0", 10) : 0;
            }

            function refreshStockInfo() {
                if (!select.value) {
                    stockInfo.innerHTML = "<span class=\\"badge bg-secondary\\">Elegí un producto</span>";
                    return;
                }
                const stock = selectedStock();
                stockInfo.innerHTML = stock > 0
                    ? "<span class=\\"badge bg-success\\">" + stock + "</span>"
                    : "<span class=\\"badge bg-danger\\">Sin stock</span>";
            }

            function refreshEmptyRow() {
                const rows = tbody.querySelectorAll("tr[data-product-id]");
                let empty = tbody.querySelector(".delivery-empty-row");
                if (rows.length === 0) {
                    if (!empty) {
                        empty = document.createElement("tr");
                        empty.className = "delivery-empty-row";
                        empty.innerHTML = "<td colspan=\\"5\\" class=\\"text-muted\\">Todavía no agregaste productos.</td>";
                        tbody.appendChild(empty);
                    }
                } else if (empty) {
                    empty.remove();
                }
            }

            function addProductRow(product) {
                if (!product || !product.product_id) {
                    return;
                }
                if (tbody.querySelector("tr[data-product-id=\\"" + product.product_id + "\\"]")) {
                    return;
                }
                const stock = parseInt(product.stock || 0, 10);
                const quantity = Math.max(1, parseInt(product.quantity || 1, 10));
                const maxQty = Math.max(stock, quantity);
                const tr = document.createElement("tr");
                tr.setAttribute("data-product-id", product.product_id);
                tr.innerHTML = "<td><strong>" + (product.name || ("Producto #" + product.product_id)) + "</strong>"
                    + (product.unit ? "<br><small class=\\"text-muted\\">(" + product.unit + ")</small>" : "")
                    + "</td>"
                    + "<td class=\\"text-center\\"><span class=\\"badge bg-" + (stock > 0 ? "success" : "danger") + "\\">" + stock + "</span></td>"
                    + "<td class=\\"text-center\\"><input type=\\"number\\" class=\\"form-control\\" min=\\"1\\" max=\\"" + maxQty + "\\" name=\\"delivery_products[" + product.product_id + "][quantity]\\" value=\\"" + quantity + "\\" style=\\"width:100px;margin:0 auto;\\"></td>"
                    + "<td><input type=\\"text\\" class=\\"form-control\\" name=\\"delivery_products[" + product.product_id + "][observations]\\" value=\\"" + (product.observations || "").replace(/"/g, "&quot;") + "\\" placeholder=\\"Observaciones (opcional)\\"></td>"
                    + "<td class=\\"text-center\\"><button type=\\"button\\" class=\\"btn btn-sm btn-outline-danger delivery-remove-product\\">Quitar</button></td>";
                tbody.appendChild(tr);
                refreshEmptyRow();
            }

            fetch(productsUrl, { headers: { "Accept": "application/json" }, credentials: "same-origin" })
                .then(function(response) { return response.json(); })
                .then(function(products) {
                    (products || []).forEach(function(product) {
                        const option = document.createElement("option");
                        option.value = product.id;
                        option.textContent = product.name + (product.unit_measurement ? " (" + product.unit_measurement + ")" : "");
                        option.setAttribute("data-stock", product.stock_total || 0);
                        option.setAttribute("data-unit", product.unit_measurement || "");
                        option.setAttribute("data-name", product.name || "");
                        select.appendChild(option);
                    });
                    (currentDelivery || []).forEach(addProductRow);
                    if (prefillProductId) {
                        const prefill = (products || []).find(function(product) { return parseInt(product.id, 10) === prefillProductId; });
                        if (prefill) {
                            addProductRow({
                                product_id: prefill.id,
                                name: prefill.name,
                                unit: prefill.unit_measurement || "",
                                quantity: 1,
                                observations: "",
                                stock: prefill.stock_total || 0
                            });
                        }
                    }
                    refreshStockInfo();
                });

            select.addEventListener("change", refreshStockInfo);
            addBtn.addEventListener("click", function() {
                if (!select.value) {
                    return;
                }
                const option = select.options[select.selectedIndex];
                const stock = selectedStock();
                const quantity = parseInt(qtyInput.value || "1", 10);
                if (stock <= 0) {
                    alert("Ese producto no tiene stock disponible.");
                    return;
                }
                if (quantity > stock) {
                    alert("La cantidad no puede superar el stock disponible (" + stock + ").");
                    return;
                }
                addProductRow({
                    product_id: select.value,
                    name: option.getAttribute("data-name") || option.textContent,
                    unit: option.getAttribute("data-unit") || "",
                    quantity: quantity,
                    observations: "",
                    stock: stock
                });
            });
            tbody.addEventListener("click", function(event) {
                const btn = event.target.closest(".delivery-remove-product");
                if (!btn) {
                    return;
                }
                const row = btn.closest("tr");
                if (row) {
                    row.remove();
                    refreshEmptyRow();
                }
            });
        };
        window.initGeneralDeliveryProductPicker();
        </script>';

        return $html;
    }

    protected function setupUpdateOperation()
    {
        // Si el usuario tiene rol role_personal, no puede editar entregas
        $user = backpack_user();
        if ($user && $user->hasRole('role_personal')) {
            abort(403, 'No tienes permiso para editar entregas. Solo puedes ver las entregas que recibes.');
        }
        
        // Verificar permisos para role_responsable_compras
        $entry = $this->crud->getCurrentEntry();
        if ($user && $user->hasRole('role_responsable_compras', 'backpack')) {
            // El responsable de compras solo puede editar entregas que creó
            if ($entry && $entry->delivered_by != $user->id) {
                abort(403, 'Solo puedes editar las entregas que creaste.');
            }
        }
        
        // role_responsable_area puede editar entregas, no se bloquea
        
        $this->setupCreateOperation();
        
        // Establecer el valor del tipo de solicitud según la entrada actual
        $entryId = $this->crud->getCurrentEntryId();
        if ($entryId) {
            // Cargar el modelo explícitamente
            $entry = \App\Models\Delivery::with('generalRequest.details.product', 'generalRequest.deliveries.details.product', 'details.product')->find($entryId);
            if ($entry) {
                if ($entry->general_request_id) {
                    $generalRequestId = $entry->general_request_id;
                    $generalRequest = $entry->generalRequest;
                    CRUD::modifyField('request_type', ['default' => 'general']);
                    
                    // En edición, incluir la solicitud actual aunque tenga entregas
                    CRUD::modifyField('general_request_id', [
                        'options' => function ($query) use ($generalRequestId) {
                            return $query->whereDoesntHave('deliveries')
                                ->orWhere('id', $generalRequestId)
                                ->get();
                        },
                        'default' => $generalRequestId,
                    ]);
                    
                    // El campo de productos solo se crea en el alta si la URL trae general_request_id.
                    // En la edición esa query no viene, así que hay que agregarlo si no existe.
                    if ($generalRequest) {
                        $productsHtml = $this->getDeliveryProductsHtmlForEdit($generalRequest, $entry);
                        if (request()->filled('general_request_id')) {
                            CRUD::modifyField('delivery_products', [
                                'value' => $productsHtml,
                            ]);
                        } else {
                            CRUD::addField([
                                'name' => 'delivery_products',
                                'label' => 'Productos a Entregar',
                                'type' => 'custom_html',
                                'value' => $productsHtml,
                            ]);
                        }
                    }
                } elseif ($entry->purchase_request_id) {
                    $purchaseRequestId = $entry->purchase_request_id;
                    CRUD::modifyField('request_type', ['default' => 'purchase']);
                    
                    // En edición, incluir la solicitud actual aunque tenga entregas
                    CRUD::modifyField('purchase_request_id', [
                        'options' => function ($query) use ($purchaseRequestId) {
                            return $query->whereDoesntHave('deliveries')
                                ->orWhere('id', $purchaseRequestId)
                                ->get();
                        },
                        'default' => $purchaseRequestId,
                    ]);
                }
            }
        }
    }
    
    /**
     * Setup delete operation - block for role_personal and restrict for role_responsable_compras
     */
    protected function setupDeleteOperation()
    {
        // Si el usuario tiene rol role_personal, no puede eliminar entregas
        $user = backpack_user();
        if ($user && $user->hasRole('role_personal')) {
            abort(403, 'No tienes permiso para eliminar entregas. Solo puedes ver las entregas que recibes.');
        }
        
        // Verificar permisos para role_responsable_compras
        $entry = $this->crud->getCurrentEntry();
        if ($user && $user->hasRole('role_responsable_compras', 'backpack')) {
            // El responsable de compras solo puede eliminar entregas que creó
            if ($entry && $entry->delivered_by != $user->id) {
                abort(403, 'Solo puedes eliminar las entregas que creaste.');
            }
        }
        
        // role_responsable_area puede eliminar entregas, no se bloquea
    }
    
    /**
     * Store a newly created resource in storage.
     */
    public function store()
    {
        // Verificar que no sea role_personal antes de permitir crear
        $user = backpack_user();
        if ($user && $user->hasRole('role_personal')) {
            abort(403, 'No tienes permiso para crear entregas. Solo puedes ver las entregas que recibes.');
        }
        // role_responsable_area puede crear entregas, pero solo para solicitudes de su área
        
        $this->crud->hasAccessOrFail('create');
        
        $request = $this->crud->validateRequest();
        $this->crud->registerFieldEvents();
        
        // El responsable de área solo entrega solicitudes de su área. Compras y administración, cualquiera.
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole() && ! $user->canRegisterDeliveryForAnyArea()) {
            $generalRequestId = $request->input('general_request_id');
            if ($generalRequestId) {
                $generalRequest = \App\Models\GeneralRequest::find($generalRequestId);
                if ($generalRequest) {
                    // Validar que la solicitud no esté totalmente entregada
                    if ($generalRequest->status === 'entregada_totalmente') {
                        abort(403, 'No se puede crear una entrega para una solicitud que ya está totalmente entregada.');
                    }
                    
                    // Validar que pertenezca a su área
                    if ($generalRequest->area_id) {
                        $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->pluck('id');
                        if (!$userAreas->contains($generalRequest->area_id)) {
                            abort(403, 'No puedes crear entregas para solicitudes de otras áreas.');
                        }
                    }
                }
            }
            
            // Validar que si se selecciona una recepción, sea propia
            $receptionId = $request->input('reception_id');
            if ($receptionId) {
                $reception = \App\Models\Reception::find($receptionId);
                if ($reception && $reception->area_manager_id != $user->id) {
                    abort(403, 'No puedes crear entregas con recepciones que no te pertenecen.');
                }
            }
        }
        
        // Obtener datos y remover request_type (solo es para UI)
        $dataToSave = $this->crud->getStrippedSaveRequest($request);
        unset($dataToSave['request_type']);
        // Al registrar la entrega en este flujo, queda como efectivamente realizada (evita default DB "pendiente" en PDF/listados)
        $dataToSave['status'] = 'entregada';
        
        // Obtener productos a entregar
        $deliveryProducts = $request->input('delivery_products', []);
        if (! empty($dataToSave['general_request_id']) && ! $this->deliveryProductsHaveQuantity($deliveryProducts)) {
            \Alert::error('Agregá al menos un producto para registrar la entrega.')->flash();

            return redirect()->back()->withInput();
        }
        
        \Log::info('Delivery store: Iniciando creación de entrega', [
            'deliveryProducts' => $deliveryProducts,
            'general_request_id' => $dataToSave['general_request_id'] ?? null
        ]);
        
        // Insert item in the db
        $item = $this->crud->create($dataToSave);
        $this->data['entry'] = $this->crud->entry = $item;
        
        \Log::info('Delivery store: Entrega creada', [
            'delivery_id' => $item->id,
            'general_request_id' => $item->general_request_id
        ]);
        
        // Procesar detalles de entrega
        $this->processDeliveryDetails($item, $deliveryProducts, $request);
        $item->refresh();
        $this->fillDeliveryDetailsFromPurchaseRequestIfEmpty($item);

        // Restar del stock los productos entregados
        $this->updateStockLevels($item, $deliveryProducts, true);
        
        // Actualizar estado de la solicitud general si corresponde
        if ($item->general_request_id) {
            $this->updateGeneralRequestStatus($item->general_request_id);
        }
        
        \Alert::success(trans('backpack::crud.insert_success'))->flash();
        $this->crud->setSaveAction();
        
        // Asegurar que $item es un modelo antes de llamar getKey()
        $itemId = is_object($item) && method_exists($item, 'getKey') ? $item->getKey() : $item;
        return $this->crud->performSaveAction($itemId);
    }
    
    /**
     * Process delivery details (products and quantities)
     */
    private function processDeliveryDetails($delivery, $deliveryProducts, $request)
    {
        if (empty($deliveryProducts) || !is_array($deliveryProducts)) {
            return;
        }
        
        foreach ($deliveryProducts as $productId => $productData) {
            $quantity = isset($productData['quantity']) ? (int)$productData['quantity'] : 0;
            $observations = $productData['observations'] ?? null;
            
            // Solo crear detalle si hay cantidad a entregar
            if ($quantity > 0) {
                // Validar que no se entregue más de lo solicitado
                if ($delivery->general_request_id) {
                    $generalRequestDetail = \App\Models\GeneralRequestDetail::where('general_request_id', $delivery->general_request_id)
                        ->where('product_id', $productId)
                        ->first();
                    
                    if ($generalRequestDetail) {
                        $requestedQty = $generalRequestDetail->requested_quantity;
                        // Calcular lo ya entregado excluyendo esta entrega si estamos editando
                        $allDeliveries = \App\Models\Delivery::where('general_request_id', $delivery->general_request_id)
                            ->where('id', '!=', $delivery->id) // Excluir esta entrega
                            ->with('details')
                            ->get();
                        
                        $alreadyDelivered = 0;
                        foreach ($allDeliveries as $otherDelivery) {
                            $otherDetail = $otherDelivery->details->where('product_id', $productId)->first();
                            if ($otherDetail) {
                                $alreadyDelivered += $otherDetail->delivered_quantity;
                            }
                        }
                        
                        // Calcular stock disponible solo de la ubicación del área de la solicitud
                        $stockAvailable = 0;
                        if ($delivery->general_request_id) {
                            $generalRequest = \App\Models\GeneralRequest::with('area')->find($delivery->general_request_id);
                            if ($generalRequest && $generalRequest->area) {
                                // Mapeo entre nombres de áreas y nombres de ubicaciones
                                $areaLocationMap = [
                                    'Informática' => \App\Models\Location::WAREHOUSE_GENERAL,
                                    'Mantenimiento' => 'Mantenimiento',
                                    'Salud' => 'Insumos de Salud',
                                    'Insumos de Salud' => 'Insumos de Salud',
                                    'Insumos Generales' => 'Insumos Generales',
                                ];
                                
                                $areaName = $generalRequest->area->name;
                                $locationName = $areaLocationMap[$areaName] ?? $areaName;
                                $location = \App\Models\Location::where('name', $locationName)->first();
                                
                                if ($location) {
                                    // Stock solo de la ubicación del área
                                    $stockAvailable = (int) \App\Models\StockLevel::where('product_id', $productId)
                                        ->where('location_id', $location->id)
                                        ->sum('quantity');
                                } else {
                                    // Si no hay ubicación, sumar todas (comportamiento anterior)
                                    $stockAvailable = (int) \App\Models\StockLevel::where('product_id', $productId)->sum('quantity');
                                }
                            } else {
                                // Si no hay área, sumar todas (comportamiento anterior)
                                $stockAvailable = (int) \App\Models\StockLevel::where('product_id', $productId)->sum('quantity');
                            }
                        } else {
                            // Si no hay solicitud general, sumar todas (comportamiento anterior)
                            $stockAvailable = (int) \App\Models\StockLevel::where('product_id', $productId)->sum('quantity');
                        }
                        
                        // El máximo a entregar es el mínimo entre lo pendiente y el stock disponible
                        $pendingQty = $requestedQty - $alreadyDelivered;
                        $maxToDeliver = min($pendingQty, $stockAvailable);
                        
                        if ($quantity > $maxToDeliver) {
                            \Alert::warning("La cantidad a entregar excede lo disponible. Máximo: {$maxToDeliver} (Pendiente: {$pendingQty}, Stock: {$stockAvailable})")->flash();
                            $quantity = max(0, $maxToDeliver);
                        }
                    } else {
                        $generalRequest = \App\Models\GeneralRequest::with('area')->find($delivery->general_request_id);
                        $stockAvailable = $generalRequest
                            ? $this->stockAvailableForGeneralRequest($generalRequest, (int) $productId)
                            : (int) \App\Models\StockLevel::where('product_id', $productId)->sum('quantity');
                        if ($quantity > $stockAvailable) {
                            \Alert::warning("La cantidad a entregar excede el stock disponible. Máximo: {$stockAvailable}")->flash();
                            $quantity = max(0, $stockAvailable);
                        }
                    }
                } elseif ($delivery->purchase_request_id) {
                    $purchaseDetail = \App\Models\PurchaseRequestDetail::where('purchase_request_id', $delivery->purchase_request_id)
                        ->where('product_id', $productId)
                        ->first();
                    if ($purchaseDetail) {
                        $alreadyDelivered = (int) DeliveryDetail::query()
                            ->whereHas('delivery', function ($q) use ($delivery) {
                                $q->where('purchase_request_id', $delivery->purchase_request_id)
                                    ->where('id', '!=', $delivery->id);
                            })
                            ->where('product_id', $productId)
                            ->sum('delivered_quantity');
                        $pendingQty = max(0, (int) $purchaseDetail->requested_quantity - $alreadyDelivered);
                        if ($quantity > $pendingQty) {
                            \Alert::warning("La cantidad a entregar excede lo pendiente. Máximo: {$pendingQty}")->flash();
                            $quantity = $pendingQty;
                        }
                    }
                }
                
                \App\Models\DeliveryDetail::create([
                    'delivery_id' => $delivery->id,
                    'product_id' => $productId,
                    'delivered_quantity' => $quantity,
                    'observations' => $observations,
                ]);
            }
        }
    }

    /**
     * Si no hay líneas de entrega (típico: flujo solicitud de compra / recepción sin formulario de productos),
     * genera detalles desde la solicitud de compra con cantidades pendientes por producto.
     */
    private function fillDeliveryDetailsFromPurchaseRequestIfEmpty(Delivery $delivery): void
    {
        if (request()->exists('delivery_products')) {
            return;
        }

        $delivery->loadMissing('details');
        if ($delivery->details->isNotEmpty()) {
            return;
        }
        if ($delivery->general_request_id) {
            return;
        }

        $purchaseRequestId = $delivery->purchase_request_id;
        if (! $purchaseRequestId && $delivery->reception_id) {
            $reception = Reception::with('purchase_order')->find($delivery->reception_id);
            $purchaseRequestId = $reception?->purchase_order?->purchase_request_id;
        }
        if (! $purchaseRequestId) {
            return;
        }

        $purchaseRequest = PurchaseRequest::with('details')->find($purchaseRequestId);
        if (! $purchaseRequest) {
            return;
        }

        if (! $delivery->purchase_request_id) {
            $delivery->update(['purchase_request_id' => $purchaseRequestId]);
        }

        foreach ($purchaseRequest->details as $prDetail) {
            if (! $prDetail->product_id) {
                continue;
            }
            $alreadyDelivered = (int) DeliveryDetail::query()
                ->whereHas('delivery', function ($q) use ($purchaseRequestId, $delivery) {
                    $q->where('purchase_request_id', $purchaseRequestId);
                    if ($delivery->id) {
                        $q->where('id', '!=', $delivery->id);
                    }
                })
                ->where('product_id', $prDetail->product_id)
                ->sum('delivered_quantity');

            $pending = max(0, (int) $prDetail->requested_quantity - $alreadyDelivered);
            if ($pending <= 0) {
                continue;
            }

            DeliveryDetail::create([
                'delivery_id' => $delivery->id,
                'product_id' => $prDetail->product_id,
                'delivered_quantity' => $pending,
                'observations' => null,
            ]);
        }
    }
    
    /**
     * Update the status of a general request based on delivery status
     */
    private function updateGeneralRequestStatus($generalRequestId)
    {
        $generalRequest = \App\Models\GeneralRequest::with('details.product', 'deliveries.details')->find($generalRequestId);
        
        if (!$generalRequest) {
            return;
        }
        
        // No actualizar si está archivada
        if ($generalRequest->status === 'archivada') {
            return;
        }
        
        $allDelivered = true;
        $hasAnyDelivery = false;
        $hasDetails = false;
        
        // Verificar el estado de entrega de cada producto
        foreach ($generalRequest->details as $detail) {
            $requestedQty = $detail->requested_quantity ?? 0;
            
            if ($requestedQty <= 0) {
                continue; // Saltar productos sin cantidad solicitada
            }
            
            $hasDetails = true; // Hay al menos un producto con cantidad solicitada
            
            // Calcular cantidad entregada
            $deliveredQty = 0;
            foreach ($generalRequest->deliveries as $delivery) {
                $deliveryDetail = $delivery->details->where('product_id', $detail->product_id)->first();
                if ($deliveryDetail) {
                    $deliveredQty += $deliveryDetail->delivered_quantity ?? 0;
                }
            }
            
            if ($deliveredQty > 0) {
                $hasAnyDelivery = true; // Hay al menos una entrega
            }
            
            // Si este producto no está completamente entregado, entonces no todos están entregados
            if ($deliveredQty < $requestedQty) {
                $allDelivered = false;
            }
        }
        
        // Actualizar status según corresponda
        // No actualizar si está archivada
        if ($generalRequest->status === 'archivada') {
            return;
        }
        
        if (! $hasDetails) {
            $hasAnyDelivery = $generalRequest->deliveries->contains(function ($delivery) {
                return $delivery->details && $delivery->details->contains(function ($detail) {
                    return (int) ($detail->delivered_quantity ?? 0) > 0;
                });
            });
        }

        if ($hasAnyDelivery) {
            if ($hasDetails && $allDelivered) {
                // Todos los productos están completamente entregados
                $generalRequest->status = 'entregada_totalmente';
                $generalRequest->save();
            } else {
                // Sin líneas de producto en la solicitud general, la entrega queda abierta como parcial.
                $generalRequest->status = 'entregada_parcialmente';
                $generalRequest->save();
            }
        } else {
            // Si no hay entregas, establecer como sin_entrega (solo si no está en otro estado del flujo)
            if (!in_array($generalRequest->status, ['creada', 'revisada_area', 'archivada'])) {
                $generalRequest->status = 'sin_entrega';
                $generalRequest->save();
            }
        }
    }
    
    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $this->crud->hasAccessOrFail('delete');
        
        // Obtener la entrega antes de eliminarla para revertir el stock y actualizar el estado
        $entry = $this->crud->getEntry($id);
        $entry->load('details');
        $generalRequestId = $entry->general_request_id ?? null;
        
        // Revertir el stock antes de eliminar
        $this->revertStockLevels($entry, $entry->details->keyBy('product_id'));
        
        // Eliminar la entrega
        $response = $this->crud->delete($id);
        
        // Actualizar estado de la solicitud general si corresponde
        if ($generalRequestId) {
            $this->updateGeneralRequestStatus($generalRequestId);
        }
        
        return $response;
    }
    
    /**
     * Get location for delivery based on general request area
     */
    private function getLocationForDelivery($delivery)
    {
        if (!$delivery->general_request_id) {
            \Log::warning('getLocationForDelivery: No hay general_request_id', [
                'delivery_id' => $delivery->id ?? null
            ]);
            return null;
        }
        
        $generalRequest = \App\Models\GeneralRequest::with('area')->find($delivery->general_request_id);
        if (!$generalRequest) {
            \Log::warning('getLocationForDelivery: Solicitud general no encontrada', [
                'delivery_id' => $delivery->id ?? null,
                'general_request_id' => $delivery->general_request_id
            ]);
            return null;
        }
        
        if (!$generalRequest->area) {
            \Log::warning('getLocationForDelivery: Solicitud general no tiene área', [
                'delivery_id' => $delivery->id ?? null,
                'general_request_id' => $delivery->general_request_id
            ]);
            return null;
        }
        
        // Mapeo entre nombres de áreas y nombres de ubicaciones
        $areaLocationMap = [
            'Informática' => \App\Models\Location::WAREHOUSE_GENERAL,
            'Mantenimiento' => 'Mantenimiento',
            'Salud' => 'Insumos de Salud',
            'Insumos de Salud' => 'Insumos de Salud',
            'Insumos Generales' => 'Insumos Generales',
        ];
        
        $areaName = $generalRequest->area->name;
        $locationName = $areaLocationMap[$areaName] ?? $areaName;
        
        // Buscar la ubicación usando el mapeo
        $location = \App\Models\Location::where('name', $locationName)->first();
        
        if (!$location) {
            \Log::warning('getLocationForDelivery: Ubicación no encontrada para el área', [
                'delivery_id' => $delivery->id ?? null,
                'area_name' => $areaName,
                'location_name_buscado' => $locationName,
                'general_request_id' => $delivery->general_request_id
            ]);
        } else {
            \Log::info('getLocationForDelivery: Ubicación encontrada', [
                'delivery_id' => $delivery->id ?? null,
                'location_id' => $location->id,
                'location_name' => $location->name,
                'area_name' => $areaName
            ]);
        }
        
        return $location;
    }
    
    /**
     * Update stock levels when delivery is created or updated
     */
    private function updateStockLevels($delivery, $deliveryProducts, $subtract = true)
    {
        if (empty($deliveryProducts) || !is_array($deliveryProducts)) {
            \Log::warning('updateStockLevels: deliveryProducts está vacío o no es un array', [
                'delivery_id' => $delivery->id ?? null,
                'deliveryProducts' => $deliveryProducts
            ]);
            return;
        }
        
        $location = $this->getLocationForDelivery($delivery);
        if (!$location) {
            \Log::warning('No se pudo encontrar la ubicación para la entrega', [
                'delivery_id' => $delivery->id ?? null,
                'general_request_id' => $delivery->general_request_id ?? null
            ]);
            return;
        }
        
        \Log::info('updateStockLevels: Iniciando actualización de stock', [
            'delivery_id' => $delivery->id,
            'location_id' => $location->id,
            'location_name' => $location->name,
            'subtract' => $subtract,
            'deliveryProducts_count' => count($deliveryProducts)
        ]);
        
        // Cargar la relación generalRequest si no está cargada
        if (!$delivery->relationLoaded('generalRequest') && $delivery->general_request_id) {
            $delivery->load('generalRequest');
        }
        
        foreach ($deliveryProducts as $productId => $productData) {
            // Convertir productId a entero si es string
            $productId = (int)$productId;
            $quantity = isset($productData['quantity']) ? (int)$productData['quantity'] : 0;
            
            if ($quantity <= 0) {
                \Log::info('updateStockLevels: Saltando producto con cantidad 0', [
                    'product_id' => $productId,
                    'quantity' => $quantity
                ]);
                continue;
            }
            
            \Log::info('updateStockLevels: Procesando producto', [
                'product_id' => $productId,
                'quantity' => $quantity,
                'location_id' => $location->id,
                'subtract' => $subtract
            ]);
            
            // Buscar o crear el stock level para este producto y ubicación
            $stockLevel = \App\Models\StockLevel::firstOrCreate(
                [
                    'product_id' => $productId,
                    'location_id' => $location->id,
                ],
                [
                    'quantity' => 0,
                    'last_updated_by' => backpack_user()->id ?? null,
                ]
            );
            
            $oldQuantity = $stockLevel->quantity;
            
            if ($subtract) {
                // Restar del stock
                $stockLevel->quantity = max(0, $stockLevel->quantity - $quantity);
            } else {
                // Sumar al stock (revertir)
                $stockLevel->quantity += $quantity;
            }
            
            $stockLevel->last_updated_by = backpack_user()->id ?? null;
            $stockLevel->save();
            
            \Log::info('updateStockLevels: Stock actualizado', [
                'product_id' => $productId,
                'old_quantity' => $oldQuantity,
                'new_quantity' => $stockLevel->quantity,
                'quantity_change' => $subtract ? -$quantity : $quantity
            ]);
            
            // Crear movimiento de inventario
            $requestNumber = $delivery->generalRequest->number ?? 'N/A';
            try {
                \App\Models\InventoryMovement::create([
                    'product_id' => $productId,
                    'location_id' => $location->id,
                    'quantity' => $subtract ? -$quantity : $quantity,
                    'type' => 'uso',
                    'reference' => $delivery->number ?? 'ENT-' . $delivery->id,
                    'user_id' => backpack_user()->id ?? null,
                    'notes' => $subtract 
                        ? "Entrega de productos - Solicitud: " . $requestNumber
                        : "Reversión de entrega - Solicitud: " . $requestNumber,
                ]);
                \Log::info('updateStockLevels: Movimiento de inventario creado', [
                    'product_id' => $productId,
                    'quantity' => $subtract ? -$quantity : $quantity
                ]);
            } catch (\Exception $e) {
                \Log::error('updateStockLevels: Error al crear movimiento de inventario', [
                    'product_id' => $productId,
                    'error' => $e->getMessage()
                ]);
            }
        }
        
        \Log::info('updateStockLevels: Proceso completado');
    }
    
    /**
     * Revert stock levels when delivery is updated or deleted
     */
    private function revertStockLevels($delivery, $oldDeliveryDetails)
    {
        if ($oldDeliveryDetails->isEmpty()) {
            return;
        }
        
        $location = $this->getLocationForDelivery($delivery);
        if (!$location) {
            \Log::warning('No se pudo encontrar la ubicación para revertir el stock de la entrega', ['delivery_id' => $delivery->id]);
            return;
        }
        
        // Cargar la relación generalRequest si no está cargada
        if (!$delivery->relationLoaded('generalRequest') && $delivery->general_request_id) {
            $delivery->load('generalRequest');
        }
        
        foreach ($oldDeliveryDetails as $productId => $detail) {
            $quantity = $detail->delivered_quantity ?? 0;
            
            if ($quantity <= 0) {
                continue;
            }
            
            // Buscar el stock level para este producto y ubicación
            $stockLevel = \App\Models\StockLevel::where('product_id', $productId)
                ->where('location_id', $location->id)
                ->first();
            
            if ($stockLevel) {
                // Revertir: sumar al stock
                $stockLevel->quantity += $quantity;
                $stockLevel->last_updated_by = backpack_user()->id ?? null;
                $stockLevel->save();
                
                // Crear movimiento de inventario para la reversión
                $requestNumber = $delivery->generalRequest->number ?? 'N/A';
                \App\Models\InventoryMovement::create([
                    'product_id' => $productId,
                    'location_id' => $location->id,
                    'quantity' => $quantity,
                    'type' => 'ajuste',
                    'reference' => $delivery->number ?? 'ENT-' . $delivery->id,
                    'user_id' => backpack_user()->id ?? null,
                    'notes' => "Reversión de entrega - Solicitud: " . $requestNumber,
                ]);
            }
        }
    }
    
    /**
     * Update the specified resource in storage.
     */
    public function update()
    {
        // Verificar que no sea role_personal antes de permitir editar
        $user = backpack_user();
        if ($user && $user->hasRole('role_personal')) {
            abort(403, 'No tienes permiso para editar entregas. Solo puedes ver las entregas que recibes.');
        }
        // role_responsable_area puede editar entregas, pero solo para solicitudes de su área
        
        $this->crud->hasAccessOrFail('update');
        
        $request = $this->crud->validateRequest();
        $this->crud->registerFieldEvents();
        
        // El responsable de área solo edita entregas de su área. Compras y administración, cualquiera.
        if ($user && $user->hasResponsableAreaOrInstituteAuthorityRole() && ! $user->canRegisterDeliveryForAnyArea()) {
            $entry = $this->crud->getCurrentEntry();
            if ($entry && $entry->general_request_id) {
                $generalRequest = \App\Models\GeneralRequest::find($entry->general_request_id);
                if ($generalRequest && $generalRequest->area_id) {
                    $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->pluck('id');
                    if (!$userAreas->contains($generalRequest->area_id)) {
                        abort(403, 'No puedes editar entregas para solicitudes de otras áreas.');
                    }
                }
            }
            
            // Validar que si se selecciona una recepción, sea propia
            $receptionId = $request->input('reception_id');
            if ($receptionId) {
                $reception = \App\Models\Reception::find($receptionId);
                if ($reception && $reception->area_manager_id != $user->id) {
                    abort(403, 'No puedes editar entregas con recepciones que no te pertenecen.');
                }
            }
        }
        
        // Obtener datos y remover request_type (solo es para UI)
        $dataToSave = $this->crud->getStrippedSaveRequest($request);
        unset($dataToSave['request_type']);
        $dataToSave['status'] = 'entregada';
        
        // Obtener productos a entregar
        $deliveryProducts = $request->input('delivery_products', []);
        if ($itemGeneralRequestId = ($this->crud->getCurrentEntry()->general_request_id ?? null)) {
            if (! $this->deliveryProductsHaveQuantity($deliveryProducts)) {
                \Alert::error('Agregá al menos un producto para registrar la entrega.')->flash();

                return redirect()->back()->withInput();
            }
        }
        
        // Update item in the db
        $item = $this->crud->update($this->crud->getCurrentEntryId(), $dataToSave);
        $this->data['entry'] = $this->crud->entry = $item;
        
        // Obtener las cantidades anteriores antes de actualizar
        $oldDeliveryDetails = $item->details()->get()->keyBy('product_id');
        
        // Eliminar detalles existentes y recrearlos
        $item->details()->delete();
        
        // Revertir stock anterior
        $this->revertStockLevels($item, $oldDeliveryDetails);
        
        // Procesar detalles de entrega
        $this->processDeliveryDetails($item, $deliveryProducts, $request);
        $item->refresh();
        $this->fillDeliveryDetailsFromPurchaseRequestIfEmpty($item);

        // Restar del stock los productos entregados
        $this->updateStockLevels($item, $deliveryProducts, true);
        
        // Actualizar estado de la solicitud general si corresponde
        if ($item->general_request_id) {
            $this->updateGeneralRequestStatus($item->general_request_id);
        }
        
        \Alert::success(trans('backpack::crud.update_success'))->flash();
        $this->crud->setSaveAction();
        
        // Asegurar que $item es un modelo antes de llamar getKey()
        $itemId = is_object($item) && method_exists($item, 'getKey') ? $item->getKey() : $item;
        return $this->crud->performSaveAction($itemId);
    }

    protected function setupShowOperation()
    {
        CRUD::addClause('with', [
            'reception.purchase_order',
            'generalRequest.area',
            'generalRequest.requestingUser',
            'generalRequest.createdBy',
            'generalRequest.details.product',
            'purchaseRequest.responsibilityArea',
            'purchaseRequest.requestingUser',
            'purchaseRequest.details.product',
            'receivedBy',
            'deliveredBy',
            'details.product',
        ]);

        CRUD::addColumn([
            'name' => 'number',
            'label' => 'Número',
            'type' => 'closure',
            'function' => function ($entry) {
                return e($entry->number);
            },
        ]);

        CRUD::addColumn([
            'name' => 'status',
            'label' => 'Estado',
            'type' => 'closure',
            'function' => function ($entry) {
                $status = (string) ($entry->status ?? '');
                [$class, $label] = match ($status) {
                    'entregada' => ['bg-success', 'Entregada'],
                    'cancelada' => ['bg-secondary', 'Cancelada'],
                    'pendiente' => ['bg-warning text-dark', 'Pendiente'],
                    default => ['bg-secondary', $status !== '' ? ucfirst(str_replace('_', ' ', $status)) : 'Sin estado'],
                };

                return '<span class="badge '.$class.'">'.e($label).'</span>';
            },
            'escaped' => false,
        ]);

        CRUD::column('delivery_date')->label('Fecha')->type('date');

        CRUD::addColumn([
            'name' => 'delivery_origin',
            'label' => 'Origen',
            'type' => 'closure',
            'function' => function ($entry) {
                $fromPurchase = (bool) ($entry->purchase_request_id || $entry->reception_id);
                if ($fromPurchase) {
                    $html = '<span class="badge bg-primary">Por compra</span>';
                    $html .= '<div class="small text-muted mt-1">Los productos salieron de una compra.</div>';

                    return $html;
                }

                return '<span class="badge bg-info">Desde stock</span>'
                    .'<div class="small text-muted mt-1">Los productos salieron del depósito.</div>';
            },
            'escaped' => false,
        ]);

        CRUD::addColumn([
            'name' => 'request_info',
            'label' => 'Solicitud',
            'type' => 'closure',
            'function' => function ($entry) {
                return $this->deliveryShowRequestHtml($entry);
            },
            'escaped' => false,
        ]);

        CRUD::addColumn([
            'name' => 'reception_info',
            'label' => 'Recepción',
            'type' => 'closure',
            'function' => function ($entry) {
                if ($entry->reception) {
                    $label = e($entry->reception->number ?? ('REC-'.$entry->reception->id));
                    $html = '<a href="'.backpack_url('reception/'.$entry->reception->id.'/show').'" class="text-primary">'.$label.'</a>';
                    if ($entry->reception->purchase_order) {
                        $oc = e($entry->reception->purchase_order->number ?? ('OC-'.$entry->reception->purchase_order->id));
                        $html .= '<br><small class="text-muted">Orden de compra: <a href="'
                            .backpack_url('purchase-order/'.$entry->reception->purchase_order->id.'/show')
                            .'" class="text-primary">'.$oc.'</a></small>';
                    }

                    return $html;
                }

                return '<span class="text-muted">Sin recepción (desde stock)</span>';
            },
            'escaped' => false,
        ]);

        CRUD::addColumn([
            'name' => 'delivered_by',
            'label' => 'Entregado por',
            'type' => 'select',
            'entity' => 'deliveredBy',
            'attribute' => 'name',
            'model' => 'App\Models\User',
        ]);

        CRUD::addColumn([
            'name' => 'received_by',
            'label' => 'Recibido por',
            'type' => 'select',
            'entity' => 'receivedBy',
            'attribute' => 'name',
            'model' => 'App\Models\User',
        ]);

        CRUD::addColumn([
            'name' => 'observations',
            'label' => 'Observaciones',
            'type' => 'closure',
            'function' => function ($entry) {
                $text = trim((string) ($entry->observations ?? ''));
                if ($text === '') {
                    return '<span class="text-muted">Sin observaciones</span>';
                }

                return '<div class="text-break" style="white-space: pre-wrap;">'.e($text).'</div>';
            },
            'escaped' => false,
        ]);

        CRUD::addColumn([
            'name' => 'delivery_products_show',
            'label' => 'Productos entregados',
            'type' => 'closure',
            'function' => function ($entry) {
                return $this->deliveryShowProductsHtml($entry);
            },
            'escaped' => false,
        ]);

        CRUD::addButton('top', 'pdf', 'view', 'crud::buttons.delivery_pdf', 'end');
    }

    private function deliveryShowRequestHtml(Delivery $entry): string
    {
        $html = '';
        if ($entry->generalRequest) {
            $general = $entry->generalRequest;
            $html .= '<a href="'.backpack_url('general-request/'.$general->id.'/show').'" class="text-primary"><strong>'
                .e($general->number ?? 'SG-'.$general->id).'</strong></a>';
            if ($general->title) {
                $html .= '<br>'.e($general->title);
            }
            $bits = array_filter([
                $general->area->name ?? null,
                $general->requestingUser->name ?? $general->createdBy->name ?? null,
                $general->status ? ucfirst(str_replace('_', ' ', (string) $general->status)) : null,
            ]);
            if ($bits !== []) {
                $html .= '<br><small class="text-muted">'.e(implode(' · ', $bits)).'</small>';
            }
        }

        if ($entry->purchaseRequest) {
            $purchase = $entry->purchaseRequest;
            if ($html !== '') {
                $html .= '<hr class="my-2">';
            }
            $html .= '<a href="'.backpack_url('purchase-request/'.$purchase->id.'/show').'" class="text-primary"><strong>'
                .e($purchase->request_number ?? 'SC-'.$purchase->id).'</strong></a>';
            $bits = array_filter([
                $purchase->status,
                $purchase->responsibilityArea->name ?? null,
                $purchase->requestingUser->name ?? null,
            ]);
            if ($bits !== []) {
                $html .= '<br><small class="text-muted">'.e(implode(' · ', $bits)).'</small>';
            }
        }

        return $html !== '' ? $html : '<span class="text-muted">Sin solicitud asociada</span>';
    }

    private function deliveryShowProductsHtml(Delivery $entry): string
    {
        $entry->loadMissing([
            'details.product',
            'generalRequest.area',
            'generalRequest.details.product',
            'purchaseRequest.responsibilityArea',
            'purchaseRequest.details.product',
        ]);

        $rows = [];
        $seen = [];

        if ($entry->generalRequest && $entry->generalRequest->details->isNotEmpty()) {
            $areaName = $entry->generalRequest->area->name ?? null;
            foreach ($entry->generalRequest->details as $detail) {
                if (! $detail->product_id || ! $detail->product) {
                    continue;
                }
                $requested = (int) ($detail->requested_quantity ?? 0);
                $deliveredAll = (int) $detail->delivered_quantity;
                $current = $entry->details->firstWhere('product_id', $detail->product_id);
                $currentQty = (int) ($current->delivered_quantity ?? 0);
                $rows[] = [
                    'name' => $detail->product->name,
                    'unit' => $detail->product->unit_measurement,
                    'requested' => $requested,
                    'delivered_other' => max(0, $deliveredAll - $currentQty),
                    'pending' => max(0, $requested - $deliveredAll),
                    'stock' => $this->stockForAreaName($areaName, (int) $detail->product_id),
                    'quantity' => $currentQty,
                    'observations' => $current->observations ?? '',
                ];
                $seen[(int) $detail->product_id] = true;
            }
        } elseif ($entry->purchaseRequest && $entry->purchaseRequest->details->isNotEmpty()) {
            $areaName = $entry->purchaseRequest->responsibilityArea->name ?? null;
            $purchaseId = (int) $entry->purchaseRequest->id;
            foreach ($entry->purchaseRequest->details as $detail) {
                if (! $detail->product_id) {
                    continue;
                }
                $requested = (int) ($detail->requested_quantity ?? 0);
                $deliveredAll = (int) DeliveryDetail::query()
                    ->where('product_id', $detail->product_id)
                    ->whereHas('delivery', function ($query) use ($purchaseId) {
                        $query->where('purchase_request_id', $purchaseId);
                    })
                    ->sum('delivered_quantity');
                $current = $entry->details->firstWhere('product_id', $detail->product_id);
                $currentQty = (int) ($current->delivered_quantity ?? 0);
                $productName = $detail->product->name ?? ('Producto #'.$detail->product_id);
                $rows[] = [
                    'name' => is_array($productName) ? 'Producto #'.$detail->product_id : $productName,
                    'unit' => $detail->product->unit_measurement ?? null,
                    'requested' => $requested,
                    'delivered_other' => max(0, $deliveredAll - $currentQty),
                    'pending' => max(0, $requested - $deliveredAll),
                    'stock' => $this->stockForAreaName($areaName, (int) $detail->product_id),
                    'quantity' => $currentQty,
                    'observations' => $current->observations ?? '',
                ];
                $seen[(int) $detail->product_id] = true;
            }
        }

        foreach ($entry->details as $detail) {
            $productId = (int) $detail->product_id;
            if ($productId && isset($seen[$productId])) {
                continue;
            }
            $rows[] = [
                'name' => $detail->product->name ?? ('Producto #'.$productId),
                'unit' => $detail->product->unit_measurement ?? null,
                'requested' => null,
                'delivered_other' => null,
                'pending' => null,
                'stock' => null,
                'quantity' => (int) ($detail->delivered_quantity ?? 0),
                'observations' => $detail->observations ?? '',
            ];
        }

        if ($rows === []) {
            return '<div class="alert alert-info mb-0">No hay productos registrados en esta entrega.</div>';
        }

        $html = '<div class="card border-primary mb-0">';
        $html .= '<div class="card-header bg-primary text-white">';
        $html .= '<h6 class="mb-0"><i class="la la-people-carry"></i> Productos de la entrega</h6>';
        $html .= '</div>';
        $html .= '<div class="card-body p-0"><div class="table-responsive">';
        $html .= '<table class="table table-sm table-bordered mb-0">';
        $html .= '<thead class="table-light"><tr>';
        $html .= '<th>Producto</th>';
        $html .= '<th class="text-center">Solicitado</th>';
        $html .= '<th class="text-center">Ya entregado</th>';
        $html .= '<th class="text-center">Pendiente</th>';
        $html .= '<th class="text-center">Stock</th>';
        $html .= '<th class="text-center">Cantidad de esta entrega</th>';
        $html .= '<th>Observaciones</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $html .= '<tr>';
            $html .= '<td><strong>'.e($row['name']).'</strong>';
            if (! empty($row['unit'])) {
                $html .= '<br><small class="text-muted">'.e($row['unit']).'</small>';
            }
            $html .= '</td>';
            $html .= '<td class="text-center">'.($row['requested'] === null ? '<span class="text-muted">—</span>' : '<span class="badge bg-primary">'.number_format($row['requested']).'</span>').'</td>';
            $html .= '<td class="text-center">'.($row['delivered_other'] === null ? '<span class="text-muted">—</span>' : '<span class="badge bg-'.($row['delivered_other'] > 0 ? 'success' : 'secondary').'">'.number_format($row['delivered_other']).'</span>').'</td>';
            $html .= '<td class="text-center">'.($row['pending'] === null ? '<span class="text-muted">—</span>' : '<span class="badge bg-warning text-dark">'.number_format($row['pending']).'</span>').'</td>';
            $html .= '<td class="text-center">'.($row['stock'] === null ? '<span class="text-muted">—</span>' : '<span class="badge bg-'.($row['stock'] > 0 ? 'info' : 'secondary').'">'.number_format($row['stock']).'</span>').'</td>';
            $html .= '<td class="text-center"><span class="badge bg-success fs-6">'.number_format($row['quantity']).'</span></td>';
            $obs = trim((string) $row['observations']);
            $html .= '<td>'.($obs === '' ? '<span class="text-muted">Sin observaciones</span>' : e($obs)).'</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table></div></div></div>';

        return $html;
    }

    private function stockForAreaName(?string $areaName, int $productId): int
    {
        $map = [
            'Informática' => \App\Models\Location::WAREHOUSE_GENERAL,
            'Mantenimiento' => 'Mantenimiento',
            'Salud' => 'Insumos de Salud',
            'Insumos de Salud' => 'Insumos de Salud',
            'Insumos Generales' => 'Insumos Generales',
        ];
        $locationName = $areaName ? ($map[$areaName] ?? $areaName) : null;
        $query = \App\Models\StockLevel::query()->where('product_id', $productId);
        if ($locationName) {
            $locationId = \App\Models\Location::query()->where('name', $locationName)->value('id');
            if ($locationId) {
                $query->where('location_id', $locationId);
            }
        }

        return (int) $query->sum('quantity');
    }
    
    /**
     * Generate PDF for a delivery
     */
    public function generatePdf($id)
    {
        $delivery = \App\Models\Delivery::with([
            'generalRequest.area',
            'generalRequest.createdBy',
            'generalRequest.details.product',
            'purchaseRequest.responsibilityArea',
            'purchaseRequest.requestingUser',
            'purchaseRequest.details.product',
            'reception.purchase_order.supplier',
            'reception.purchase_order.details.input',
            'reception.purchase_order.details.supplier',
            'deliveredBy',
            'receivedBy',
            'details.product'
        ])->findOrFail($id);

        $prId = $delivery->purchase_request_id;
        if (! $prId && $delivery->reception?->purchase_order) {
            $prId = $delivery->reception->purchase_order->purchase_request_id;
        }
        if ($prId && ! $delivery->purchaseRequest) {
            $pr = PurchaseRequest::with([
                'responsibilityArea',
                'requestingUser',
                'details.product',
            ])->find($prId);
            if ($pr) {
                $delivery->setRelation('purchaseRequest', $pr);
            }
        }

        $deliveryPdfFallbackDetails = collect();
        if ($delivery->details->isEmpty() && $delivery->purchaseRequest) {
            $deliveryPdfFallbackDetails = $delivery->purchaseRequest->details ?? collect();
        }

        $pdf = Pdf::loadView('delivery-pdf', compact('delivery', 'deliveryPdfFallbackDetails'));

        return $pdf->stream('comprobante-entrega-' . $delivery->number . '.pdf');
    }
}
