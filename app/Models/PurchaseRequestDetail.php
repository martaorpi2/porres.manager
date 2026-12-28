<?php

namespace App\Models;

use App\Models\MarketRate;
use Backpack\CRUD\app\Models\Traits\CrudTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class PurchaseRequestDetail extends Model
{
    use CrudTrait;
    use HasFactory;

    public const LINE_AUTH_PENDING = 'pending';

    public const LINE_AUTH_APPROVED = 'approved';

    public const LINE_AUTH_REJECTED = 'rejected';

    protected $fillable = [
        'purchase_request_id',
        'product_id',
        'selected_market_rate_id',
        'product_description',
        'requested_quantity',
        'specifications',
        'justification',
        'estimated_unit_price',
        'estimated_total',
        'status',
        'line_authorization_status',
        'line_authorization_rejection_reason',
        'line_authorized_by',
        'line_authorized_at',
    ];

    protected $casts = [
        'estimated_unit_price' => 'decimal:2',
        'estimated_total' => 'decimal:2',
        'line_authorized_at' => 'datetime',
    ];

    /**
     * Get the purchase request that owns this detail.
     */
    public function purchaseRequest()
    {
        return $this->belongsTo(PurchaseRequest::class);
    }

    /**
     * Get the product for this detail.
     */
    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Cotización seleccionada para este producto (al generar OC con varios proveedores).
     */
    public function selectedMarketRate()
    {
        return $this->belongsTo(\App\Models\MarketRate::class, 'selected_market_rate_id');
    }

    /**
     * Usuario que registró la decisión de autorización por ítem (Fase A).
     */
    public function lineAuthorizedByUser()
    {
        return $this->belongsTo(User::class, 'line_authorized_by');
    }

    /**
     * Línea incluida en la generación de orden de compra (autorización de compra aprobada).
     */
    public function isAuthorizedForPurchaseOrder(): bool
    {
        if ($this->line_authorization_status === self::LINE_AUTH_APPROVED) {
            return true;
        }
        if ($this->line_authorization_status === self::LINE_AUTH_REJECTED) {
            return false;
        }

        $this->loadMissing('purchaseRequest');
        $pr = $this->purchaseRequest;
        if ($pr && $pr->is_direct_purchase && $pr->direct_purchase_authorized_by && ! $pr->direct_purchase_authorization_rejected) {
            return true;
        }
        if ($pr && $pr->isQuickPurchase() && $pr->status === 'Aprobada') {
            return $this->line_authorization_status !== self::LINE_AUTH_REJECTED;
        }

        return false;
    }

    /**
     * Subtotal de cotización asociado a este ítem (línea de cotización del producto), para topes y totales parciales.
     */
    public function quotationSubtotalForPurchase(PurchaseRequest $purchaseRequest): float
    {
        if (! $this->product_id) {
            return 0.0;
        }

        $marketRate = null;
        if ($this->selected_market_rate_id) {
            $this->loadMissing('selectedMarketRate.quoteDetails');
            $marketRate = $this->selectedMarketRate;
        } elseif (! empty($purchaseRequest->selected_market_rate_id)) {
            $marketRate = MarketRate::with('quoteDetails')->find($purchaseRequest->selected_market_rate_id);
        }

        if (! $marketRate) {
            return 0.0;
        }

        $qd = $marketRate->quoteDetails->firstWhere('product_id', $this->product_id);
        if (! $qd) {
            return 0.0;
        }

        return (float) $qd->quantity * (float) $qd->unit_price;
    }

    /**
     * Asegura que exista selected_market_rate_id (BD sin migración 2026_02_13 / ensure).
     */
    public static function ensureSelectedMarketRateIdColumnExists(): void
    {
        $tableName = (new static)->getTable();
        if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'selected_market_rate_id')) {
            return;
        }
        Schema::table($tableName, function (Blueprint $blueprint) {
            $blueprint->foreignId('selected_market_rate_id')
                ->nullable()
                ->constrained('market_rates')
                ->nullOnDelete();
        });
    }

    /**
     * Calculate the estimated total based on quantity and unit price.
     */
    public function calculateEstimatedTotal()
    {
        if ($this->estimated_unit_price && $this->requested_quantity) {
            $this->estimated_total = $this->estimated_unit_price * $this->requested_quantity;
        }
    }

    /**
     * Get the total received quantity from receptions for this detail.
     * Para solicitudes de compra, la cantidad recibida viene de las recepciones de las órdenes de compra.
     */
    public function getDeliveredQuantityAttribute()
    {
        if (!$this->purchase_request_id || !$this->product_id) {
            return 0;
        }

        // Obtener todas las órdenes de compra relacionadas con esta solicitud de compra
        $purchaseOrders = \App\Models\PurchaseOrder::where('purchase_request_id', $this->purchase_request_id)
            ->with(['receptions', 'details.input'])
            ->get();

        $totalReceived = 0;
        
        foreach ($purchaseOrders as $purchaseOrder) {
            // Solo contar recepciones que estén conforme
            $receptions = $purchaseOrder->receptions->where('according', 'Si');
            
            if ($receptions->isEmpty()) {
                continue;
            }
            
            // Para cada recepción conforme, obtener la cantidad del producto desde los detalles de la orden
            foreach ($purchaseOrder->details as $orderDetail) {
                if (!$orderDetail->input) {
                    continue;
                }
                
                // Buscar el producto correspondiente al input
                $product = \App\Models\Product::where('name', $orderDetail->input->name)->first();
                
                if ($product && $product->id == $this->product_id) {
                    // Si hay al menos una recepción conforme, sumar la cantidad de la orden
                    $totalReceived += $orderDetail->quantity ?? 0;
                    break; // Solo contar una vez por orden
                }
            }
        }

        return $totalReceived;
    }

    /**
     * Check if this detail is fully delivered.
     */
    public function getIsFullyDeliveredAttribute()
    {
        return $this->delivered_quantity >= $this->requested_quantity;
    }

    /**
     * Get delivery status text.
     */
    public function getDeliveryStatusAttribute()
    {
        $delivered = $this->delivered_quantity;
        $requested = $this->requested_quantity;

        if ($delivered == 0) {
            return 'Pendiente';
        } elseif ($delivered >= $requested) {
            return 'Completo';
        } else {
            return 'Parcial';
        }
    }
}
