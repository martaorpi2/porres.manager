@extends(backpack_view('blank'))

@php
    $money = function ($amount) {
        return '$'.number_format((float) $amount, 2, ',', '.');
    };
@endphp

@section('header')
    <section class="header-operation container-fluid animated fadeIn d-flex mb-2 align-items-baseline d-print-none" bp-section="page-header">
        <h1 class="mb-0" bp-section="page-heading">Cuenta de {{ $supplier->company_name }}</h1>
        <p class="mb-0 ms-2 ml-2" bp-section="page-subheading-back-button">
            <small>
                <a href="{{ backpack_url('supplier') }}" class="d-print-none font-sm">
                    <span><i class="la la-angle-double-left"></i> Volver a proveedores</span>
                </a>
            </small>
        </p>
    </section>
@endsection

@section('content')
<div class="row">
    <div class="col-12">
        <div class="card mb-3">
            <div class="card-body">
                <div class="row">
                    <div class="col-md-4">
                        <div class="text-muted small">Proveedor</div>
                        <strong>{{ $supplier->company_name }}</strong>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">CUIT</div>
                        <strong>{{ $supplier->cuit ?: '—' }}</strong>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">Rubro</div>
                        <strong>{{ $supplier->heading?->name ?: '—' }}</strong>
                    </div>
                </div>
            </div>
        </div>

        @if($summaries === [])
            <div class="alert alert-secondary" style="color: #000;">Este proveedor no tiene facturas ni órdenes de pago.</div>
        @else
            <div class="row">
                @foreach($summaries as $currency => $row)
                    <div class="col-md-6 col-xl-4">
                        <div class="card mb-3">
                            <div class="card-header"><strong>{{ $currency }}</strong></div>
                            <div class="card-body">
                                <div class="d-flex justify-content-between mb-2">
                                    <span>Facturado</span>
                                    <strong>{{ $money($row['invoiced']) }}</strong>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                    <span>Pagado</span>
                                    <strong>{{ $money($row['paid']) }}</strong>
                                </div>
                                <div class="d-flex justify-content-between">
                                    <span>Saldo</span>
                                    <strong class="{{ $row['balance'] < 0 ? 'text-success' : '' }}">
                                        {{ $money($row['balance']) }}
                                        @if($row['balance'] < 0)
                                            <small class="d-block text-end">A favor</small>
                                        @endif
                                    </strong>
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
            <p class="text-muted small">El saldo descuenta las órdenes de pago que no están anuladas, incluidos los anticipos que todavía no se imputaron a una factura.</p>
        @endif

        <div class="card mb-3">
            <div class="card-header"><strong>Facturas</strong></div>
            <div class="card-body table-responsive p-0">
                <table class="table table-striped mb-0">
                    <thead>
                        <tr>
                            <th>Número</th>
                            <th>Fecha</th>
                            <th>Orden de compra</th>
                            <th>Moneda</th>
                            <th class="text-end">Total</th>
                            <th class="text-end">Imputado</th>
                            <th class="text-end">Saldo factura</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($invoices as $invoice)
                            @php
                                $allocated = round((float) ($allocatedByInvoice[$invoice->id] ?? 0), 2);
                                $open = round(max(0, (float) $invoice->total_amount - $allocated), 2);
                                $currency = strtoupper(trim((string) ($invoice->currency_code ?: 'ARS'))) ?: 'ARS';
                            @endphp
                            <tr>
                                <td>
                                    <a href="{{ backpack_url('supplier-invoice/'.$invoice->id.'/show') }}">{{ $invoice->invoice_number }}</a>
                                </td>
                                <td>{{ $invoice->invoice_date?->format('d/m/Y') ?: '—' }}</td>
                                <td>
                                    @if($invoice->purchase_order_id)
                                        <a href="{{ backpack_url('purchase-order/'.$invoice->purchase_order_id.'/show') }}">{{ $invoice->purchaseOrder?->number ?: ('OC #'.$invoice->purchase_order_id) }}</a>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                                <td>{{ $currency }}</td>
                                <td class="text-end">{{ $money($invoice->total_amount) }}</td>
                                <td class="text-end">{{ $money($allocated) }}</td>
                                <td class="text-end">{{ $money($open) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-muted">No hay facturas de este proveedor.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header"><strong>Pagos</strong></div>
            <div class="card-body table-responsive p-0">
                <table class="table table-striped mb-0">
                    <thead>
                        <tr>
                            <th>Orden de pago</th>
                            <th>Fecha</th>
                            <th>Fecha de pago</th>
                            <th>Tipo</th>
                            <th>Estado</th>
                            <th>Moneda</th>
                            <th class="text-end">Monto</th>
                            <th>Imputado a facturas</th>
                            <th class="text-end">Saldo</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($payments as $payment)
                            @php
                                $annulled = $payment->status === 'Anulada';
                                $imputed = round((float) $payment->supplierInvoices->sum(fn ($linked) => (float) $linked->pivot->amount_applied), 2);
                                $paymentBalance = $annulled ? null : round(max(0, (float) $payment->total_amount - $imputed), 2);
                                $currency = strtoupper(trim((string) ($payment->currency_code ?: 'ARS'))) ?: 'ARS';
                                $statusClass = match ($payment->status) {
                                    'Ejecutada' => 'bg-success',
                                    'Anulada' => 'bg-danger',
                                    'Aprobada' => 'bg-info',
                                    default => 'bg-warning text-dark',
                                };
                            @endphp
                            <tr class="{{ $annulled ? 'text-muted' : '' }}">
                                <td>
                                    <a href="{{ backpack_url('payment-order/'.$payment->id.'/show') }}">{{ $payment->payment_number }}</a>
                                </td>
                                <td>{{ $payment->date?->format('d/m/Y') ?: '—' }}</td>
                                <td>{{ $payment->payment_date?->format('d/m/Y') ?: '—' }}</td>
                                <td>
                                    @if($payment->billing_kind === 'anticipo')
                                        <span class="badge bg-info">Anticipo</span>
                                    @else
                                        <span class="badge bg-secondary">Normal</span>
                                    @endif
                                </td>
                                <td><span class="badge {{ $statusClass }}">{{ $payment->status }}</span></td>
                                <td>{{ $currency }}</td>
                                <td class="text-end">{{ $money($payment->total_amount) }}</td>
                                <td>
                                    @if($payment->supplierInvoices->isEmpty())
                                        <span class="text-muted">Sin imputar</span>
                                    @else
                                        <ul class="mb-0 ps-3 pl-3">
                                            @foreach($payment->supplierInvoices as $linked)
                                                <li>
                                                    <a href="{{ backpack_url('supplier-invoice/'.$linked->id.'/show') }}">{{ $linked->invoice_number }}</a>
                                                    {{ $money($linked->pivot->amount_applied) }}
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </td>
                                <td class="text-end">{{ $paymentBalance === null ? '—' : $money($paymentBalance) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-muted">No hay órdenes de pago de este proveedor.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="card-footer text-muted small">Las órdenes anuladas se muestran, pero no entran en el total pagado.</div>
        </div>
    </div>
</div>
@endsection
