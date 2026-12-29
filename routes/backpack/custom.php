<?php

use Illuminate\Support\Facades\Route;

// --------------------------
// Custom Backpack Routes
// --------------------------
// This route file is loaded automatically by Backpack\CRUD.
// Routes you generate using Backpack\Generators will be placed here.

Route::group([
    'prefix' => config('backpack.base.route_prefix', 'admin'),
    /*'middleware' => array_merge(
        (array) config('backpack.base.web_middleware', 'web'),
        (array) config('backpack.base.middleware_key', 'admin')
    ),*/
    'middleware' => ['web', 'admin'],
    'namespace' => 'App\Http\Controllers\Admin',
], function () { // custom admin routes
    Route::get('supplier/{id}/cuenta', 'SupplierCrudController@account')->whereNumber('id')->name('supplier.account');
    Route::crud('supplier', 'SupplierCrudController');
    Route::get('supplier/export/excel', 'SupplierCrudController@exportExcel')->name('supplier.export.excel');
    Route::get('supplier/export/pdf', 'SupplierCrudController@exportPdf')->name('supplier.export.pdf');
    Route::crud('supplier-rating', 'SupplierRatingCrudController');
    Route::crud('suppliers-heading', 'SuppliersHeadingCrudController');
    Route::crud('accounting-period', 'AccountingPeriodCrudController');
    Route::post('accounting-account/guardar', 'AccountingAccountCrudController@saveAccount')->name('accounting-account.save');
    Route::post('accounting-account/quitar', 'AccountingAccountCrudController@removeAccount')->name('accounting-account.remove');
    Route::post('accounting-account/reordenar', 'AccountingAccountCrudController@renumberAccounts')->name('accounting-account.renumber');
    Route::get('accounting-account/export/pdf', 'AccountingAccountCrudController@exportPdf')->name('accounting-account.export.pdf');
    Route::crud('accounting-account', 'AccountingAccountCrudController');
    Route::get('accounting-journal', 'AccountingJournalController@index')->name('accounting-journal.index');
    Route::get('accounting-journal/create', 'AccountingJournalController@create')->name('accounting-journal.create');
    Route::get('accounting-journal/search', 'AccountingJournalController@search')->name('accounting-journal.search');
    Route::post('accounting-journal', 'AccountingJournalController@store')->name('accounting-journal.store');
    Route::post('accounting-journal/refresh', 'AccountingJournalController@refresh')->name('accounting-journal.refresh');
    Route::get('accounting-reconciliation/entries', 'AccountingJournalController@reconciliationEntries')->name('accounting-reconciliation.entries');
    Route::get('accounting-journal/{accountingEntry}/coupons', 'AccountingJournalController@collectionCoupons')->name('accounting-journal.coupons');
    Route::get('accounting-journal/{accountingEntry}/plans', 'AccountingJournalController@entryPlans')->name('accounting-journal.plans');
    Route::get('accounting-journal/{accountingEntry}/edit', 'AccountingJournalController@edit')->name('accounting-journal.edit');
    Route::put('accounting-journal/{accountingEntry}', 'AccountingJournalController@update')->name('accounting-journal.update');
    Route::get('accounting-journal/{accountingEntry}', 'AccountingJournalController@show')->name('accounting-journal.show');
    Route::get('accounting-ledger', 'AccountingJournalController@ledger')->name('accounting-ledger');
    Route::get('accounting-delinquency/{anio}/pdf', 'AccountingDelinquencyController@pdf')->whereNumber('anio')->name('accounting-delinquency.pdf');
    Route::get('accounting-delinquency/{anio}/resumen.xlsx', 'AccountingDelinquencyController@exportResumen')->whereNumber('anio')->name('accounting-delinquency.resumen');
    Route::get('accounting-delinquency/{anio}/matricula.xlsx', 'AccountingDelinquencyController@exportMatricula')->whereNumber('anio')->name('accounting-delinquency.matricula');
    Route::get('accounting-delinquency/{anio}/deudores.xlsx', 'AccountingDelinquencyController@exportDeudores')->whereNumber('anio')->name('accounting-delinquency.deudores');
    Route::get('accounting-delinquency/{anio}/deudores/{cuotas}.xlsx', 'AccountingDelinquencyController@exportDeudoresTramo')->whereNumber('anio')->where('cuotas', '[0-9]+|mas-de-6')->name('accounting-delinquency.deudores-tramo');
    Route::get('accounting-delinquency/{anio}/egresados.xlsx', 'AccountingDelinquencyController@exportEgresados')->whereNumber('anio')->name('accounting-delinquency.egresados');
    Route::get('accounting-delinquency/{anio?}', 'AccountingDelinquencyController@index')->whereNumber('anio')->name('accounting-delinquency.index');
    Route::get('accounting-payment-plans/excel', 'AccountingPaymentPlansController@excel')->name('accounting-payment-plans.excel');
    Route::get('accounting-payment-plans', 'AccountingPaymentPlansController@index')->name('accounting-payment-plans.index');
    Route::get('accounting-tariff-reductions/excel', 'AccountingTariffReductionController@excel')->name('accounting-tariff-reductions.excel');
    Route::get('accounting-tariff-reductions', 'AccountingTariffReductionController@index')->name('accounting-tariff-reductions.index');
    Route::get('accounting-becas/excel', 'AccountingBecaController@excel')->name('accounting-becas.excel');
    Route::get('accounting-becas', 'AccountingBecaController@index')->name('accounting-becas.index');
    Route::get('accounting-daily-payments/excel', 'AccountingDailyPaymentsController@excel')->name('accounting-daily-payments.excel');
    Route::get('accounting-daily-payments', 'AccountingDailyPaymentsController@index')->name('accounting-daily-payments.index');
    Route::get('accounting-mercadopago-releases', 'AccountingMercadoPagoReleaseController@index')->name('accounting-mercadopago-releases.index');
    Route::get('accounting-mercadopago', function () {
        return redirect(backpack_url('accounting-settlement/mercadopago'));
    })->name('accounting-mercadopago.index');
    Route::get('accounting-settlement', 'PaymentSettlementController@choose')->name('accounting-settlement.choose');
    Route::get('accounting-settlement/{channel}', 'PaymentSettlementController@index')->whereIn('channel', ['mercadopago', 'naranja', 'sol', 'qr'])->name('accounting-settlement.index');
    Route::post('accounting-settlement/{channel}/preview', 'PaymentSettlementController@preview')->whereIn('channel', ['mercadopago', 'naranja', 'sol', 'qr'])->name('accounting-settlement.preview');
    Route::post('accounting-settlement/{channel}', 'PaymentSettlementController@store')->whereIn('channel', ['mercadopago', 'naranja', 'sol', 'qr'])->name('accounting-settlement.store');
    Route::crud('purchase-order', 'PurchaseOrderCrudController');
    Route::get('purchase-order/{id}/pdf', 'PurchaseOrderCrudController@generatePdf')->name('purchase-order.pdf');
    Route::crud('payment-order', 'PaymentOrderCrudController');
    Route::get('payment-order/{id}/asiento', 'PaymentOrderCrudController@showEntry')->whereNumber('id')->name('payment-order.asiento');
    Route::post('payment-order/{id}/asiento', 'PaymentOrderCrudController@storeEntry')->whereNumber('id')->name('payment-order.asiento.store');
    Route::get('payment-order/{id}/pdf', 'PaymentOrderCrudController@generatePdf')->name('payment-order.pdf');
    Route::get('payment-order/{id}/anular', 'PaymentOrderCrudController@showAnularForm')->name('payment-order.anular');
    Route::post('payment-order/{id}/anular', 'PaymentOrderCrudController@anular')->name('payment-order.anular.store');
    Route::get('payment-order/{id}/imputar', 'PaymentOrderCrudController@showImputeForm')->name('payment-order.imputar');
    Route::post('payment-order/{id}/imputar', 'PaymentOrderCrudController@storeImputation')->name('payment-order.imputar.store');
    Route::get('supplier-invoice/ordenes', 'SupplierInvoiceCrudController@purchaseOrders')->name('supplier-invoice.ordenes');
    Route::get('supplier-invoice/items', 'SupplierInvoiceCrudController@purchaseOrderItems')->name('supplier-invoice.items');
    Route::get('supplier-invoice/{id}/asiento', 'SupplierInvoiceCrudController@showEntry')->whereNumber('id')->name('supplier-invoice.asiento');
    Route::post('supplier-invoice/{id}/asiento', 'SupplierInvoiceCrudController@storeEntry')->whereNumber('id')->name('supplier-invoice.asiento.store');
    Route::get('supplier-invoice/{id}/imputar', 'SupplierInvoiceCrudController@showImputeForm')->name('supplier-invoice.imputar');
    Route::post('supplier-invoice/{id}/imputar', 'SupplierInvoiceCrudController@storeImputation')->name('supplier-invoice.imputar.store');
    Route::crud('supplier-invoice', 'SupplierInvoiceCrudController');
    Route::get('internal-voucher/{id}/pdf', 'InternalVoucherCrudController@generatePdf')->name('internal-voucher.pdf');
    Route::get('internal-voucher/{id}/anular', 'InternalVoucherCrudController@showAnularForm')->name('internal-voucher.anular');
    Route::post('internal-voucher/{id}/anular', 'InternalVoucherCrudController@anular')->name('internal-voucher.anular.store');
    Route::crud('internal-voucher', 'InternalVoucherCrudController');
    Route::get('fund-movement/{id}/anular', 'FundMovementCrudController@showAnularForm')->name('fund-movement.anular');
    Route::post('fund-movement/{id}/anular', 'FundMovementCrudController@anular')->name('fund-movement.anular.store');
    Route::crud('fund-movement', 'FundMovementCrudController');
    Route::crud('sector', 'SectorCrudController');
    Route::crud('product', 'ProductCrudController');
    Route::get('product/export/excel', 'ProductCrudController@exportExcel')->name('product.export.excel');
    Route::get('product/export/pdf', 'ProductCrudController@exportPdf')->name('product.export.pdf');
    Route::crud('category', 'CategoryCrudController');
    Route::crud('location', 'LocationCrudController');
    Route::crud('stock-level', 'StockLevelCrudController');
    Route::crud('remito', 'RemitoCrudController');
    Route::crud('inventory-movement', 'InventoryMovementCrudController');
    Route::crud('application', 'ApplicationCrudController');
    Route::get('api/productos', 'ApplicationCrudController@getProductos')->name('api.productos');
    Route::get('api/productos-por-area', 'PurchaseRequestCrudController@getProductosByArea')->name('api.productos-por-area');
    Route::crud('request-detail', 'RequestDetailCrudController');
    // Antes del CRUD: ruta fija para no depender del orden de registro ni de backpack_url().
    Route::get('market-rate/{id}/uploaded-file/{index?}', 'MarketRateCrudController@showUploadedFile')->name('market-rate.uploaded-file');
    Route::crud('market-rate', 'MarketRateCrudController');
    Route::crud('quote-detail', 'QuoteDetailCrudController');
    Route::crud('reception', 'ReceptionCrudController');
    Route::get('reception/{id}/pdf', 'ReceptionCrudController@generatePdf')->name('reception.pdf');
    Route::crud('devolution', 'DevolutionCrudController');
    Route::get('devolution/{id}/pdf', 'DevolutionCrudController@generatePdf')->name('devolution.pdf');
    Route::crud('responsibility-area', 'ResponsibilityAreaCrudController');
    // Rutas fijas de solicitud de compra antes del CRUD (mismo criterio que market-rate: orden de registro).
    Route::get('purchase-request/{id}/comparative-excel', 'PurchaseRequestCrudController@generateComparativeExcel')->name('purchase-request.comparative-excel');
    Route::get('purchase-request/{id}/select-market-rate/{marketRateId}', 'PurchaseRequestCrudController@showSelectMarketRateForm')->name('purchase-request.show-select-market-rate');
    Route::post('purchase-request/{id}/select-market-rate/{marketRateId}', 'PurchaseRequestCrudController@storeMarketRateSelection')->name('purchase-request.store-market-rate-selection');
    Route::post('purchase-request/{id}/toggle-market-rate/{marketRateId}', 'PurchaseRequestCrudController@toggleMarketRateSelection')->name('purchase-request.toggle-market-rate');
    Route::get('purchase-request/{id}/market-rate/{marketRateId}/edit-data', 'PurchaseRequestCrudController@editLoadedMarketRateData')->name('purchase-request.market-rate.edit-data');
    Route::post('purchase-request/{id}/market-rate/{marketRateId}', 'PurchaseRequestCrudController@updateLoadedMarketRate')->name('purchase-request.market-rate.update');
    Route::post('purchase-request/{id}/request-quotation-superior-authorization', 'PurchaseRequestCrudController@requestQuotationSuperiorAuthorization')->name('purchase-request.request-quotation-superior-authorization');
    Route::post('purchase-request/{id}/request-quotation-higher-level-authorization', 'PurchaseRequestCrudController@requestQuotationHigherLevelAuthorization')->name('purchase-request.request-quotation-higher-level-authorization');
    Route::post('purchase-request/{id}/request-superior-reapproval-after-revision', 'PurchaseRequestCrudController@requestSuperiorReapprovalAfterRevision')->name('purchase-request.request-superior-reapproval-after-revision');
    Route::post('purchase-request/{id}/notify-compras-intervention', 'PurchaseRequestCrudController@notifyComprasIntervention')->name('purchase-request.notify-compras-intervention');
    Route::get('purchase-request/{id}/suggest-supplier', 'PurchaseRequestCrudController@showSuggestSupplierForm')->name('purchase-request.suggest-supplier');
    Route::post('purchase-request/{id}/suggest-supplier', 'PurchaseRequestCrudController@storeSupplierSuggestion')->name('purchase-request.store-supplier-suggestion');
    Route::post('purchase-request/{id}/assign-quotations', 'PurchaseRequestCrudController@assignQuotations')->name('purchase-request.assign-quotations');
    Route::post('purchase-request/{id}/generate-purchase-order', 'PurchaseRequestCrudController@generatePurchaseOrder')->name('purchase-request.generate-purchase-order');
    Route::post('purchase-request/{id}/approve', 'PurchaseRequestCrudController@approvePurchaseRequest')->name('purchase-request.approve');
    Route::post('purchase-request/{id}/reject', 'PurchaseRequestCrudController@rejectPurchaseRequest')->name('purchase-request.reject');
    Route::post('purchase-request/{id}/cancel-approval', 'PurchaseRequestCrudController@cancelPurchaseRequestApproval')->name('purchase-request.cancel-approval');
    Route::post('purchase-request/{id}/mark-direct-purchase', 'PurchaseRequestCrudController@markAsDirectPurchase')->name('purchase-request.mark-direct-purchase');
    Route::post('purchase-request/{id}/request-direct-purchase-authorization', 'PurchaseRequestCrudController@requestDirectPurchaseAuthorization')->name('purchase-request.request-direct-purchase-authorization');
    Route::post('purchase-request/{id}/approve-direct-purchase', 'PurchaseRequestCrudController@approveDirectPurchase')->name('purchase-request.approve-direct-purchase');
    Route::post('purchase-request/{id}/reject-direct-purchase-authorization', 'PurchaseRequestCrudController@rejectDirectPurchaseAuthorization')->name('purchase-request.reject-direct-purchase-authorization');
    Route::get('api/purchase-request/{id}', 'PurchaseRequestCrudController@getPurchaseRequestData')->name('api.purchase-request.data');
    Route::crud('purchase-request', 'PurchaseRequestCrudController');
    Route::get('api/suppliers', 'PurchaseRequestCrudController@getSuppliers')->name('api.suppliers');
    Route::post('api/suppliers', 'SupplierCrudController@quickStore')->name('api.suppliers.store');
    Route::crud('general-request', 'GeneralRequestCrudController');
    Route::get('general-request-converted', 'GeneralRequestCrudController@showConverted')->name('general-request.converted');
    Route::post('general-request/{id}/approve-by-analyst', 'GeneralRequestCrudController@approveByAnalyst')->name('general-request.approve-by-analyst');
    Route::post('general-request/{id}/reject-by-analyst', 'GeneralRequestCrudController@rejectByAnalyst')->name('general-request.reject-by-analyst');

    // Product Assignment Routes
    Route::crud('product-assignment', 'ProductAssignmentController');
    Route::get('product-assignment/{generalRequest}/assign', 'ProductAssignmentController@showAssignment')->name('product-assignment.show-assignment');
    Route::post('product-assignment/{generalRequest}/assign', 'ProductAssignmentController@assign')->name('product-assignment.assign');
    Route::get('product-assignment/get-stock', 'ProductAssignmentController@getStock')->name('product-assignment.get-stock');

    // User Management
    Route::crud('user', 'UserCrudController');

    // Role Management
    Route::crud('role', 'RoleCrudController');

    // Permission Management
    Route::crud('permission', 'PermissionCrudController');

    // Dashboard custom route
    Route::get('dashboard', 'DashboardController@index')->name('dashboard');
    Route::get('delivery/products-form', 'DeliveryCrudController@productsForm')->name('delivery.products-form');
    Route::crud('delivery', 'DeliveryCrudController');
    Route::get('delivery/{id}/pdf', 'DeliveryCrudController@generatePdf')->name('delivery.pdf');
}); // this should be the absolute last line of this file

/**
 * DO NOT ADD ANYTHING HERE.
 */
