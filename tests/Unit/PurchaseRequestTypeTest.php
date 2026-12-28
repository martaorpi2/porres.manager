<?php

namespace Tests\Unit;

use App\Models\PurchaseRequest;
use Tests\TestCase;

class PurchaseRequestTypeTest extends TestCase
{
    public function test_type_and_modality_are_separate_and_small_orders_become_quick(): void
    {
        $this->assertSame('Rápida', PurchaseRequest::selectableTypeOptions()['rapida']);
        $this->assertArrayNotHasKey('directa', PurchaseRequest::selectableTypeOptions());
        $this->assertArrayNotHasKey('internet', PurchaseRequest::selectableTypeOptions());
        $this->assertSame('Directa', PurchaseRequest::selectableTypeOptions('directa')['directa']);
        $this->assertSame('Por internet (Mercado Libre, etc.)', PurchaseRequest::selectableModalityOptions()['internet']);

        $quickInternet = new PurchaseRequest([
            'purchase_type' => 'rapida',
            'purchase_modality' => 'internet',
            'total_amount' => 10000,
        ]);
        $this->assertSame('rapida', $quickInternet->typeAfterPurchaseOrder(10000));
        $this->assertSame('internet', $quickInternet->resolvedPurchaseModality());
        $this->assertStringContainsString('Rápida', $quickInternet->typeBadgeHtml());
        $this->assertStringContainsString('Por internet', $quickInternet->modalityBadgeHtml());

        $smallNormal = new PurchaseRequest([
            'purchase_type' => 'normal',
            'purchase_modality' => 'normal',
            'total_amount' => 10000,
        ]);
        $this->assertSame('rapida', $smallNormal->typeAfterPurchaseOrder(10000));

        $direct = new PurchaseRequest([
            'purchase_type' => 'directa',
            'purchase_modality' => 'internet',
            'total_amount' => 5000,
        ]);
        $this->assertSame('directa', $direct->typeAfterPurchaseOrder(5000));
        $this->assertSame('internet', $direct->resolvedPurchaseModality());

        $this->assertTrue($quickInternet->isQuickPurchase());
        $this->assertTrue($quickInternet->skipsQuotationRequirement());
        $this->assertTrue($quickInternet->meetsMandatoryQuotationCoveragePerProduct());
        $this->assertFalse($smallNormal->skipsQuotationRequirement());
    }
}
