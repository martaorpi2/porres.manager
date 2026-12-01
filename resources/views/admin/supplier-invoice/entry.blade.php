@extends(backpack_view('blank'))

@section('header')
    <section class="header-operation container-fluid animated fadeIn d-flex mb-2 align-items-center d-print-none" bp-section="page-header">
        <h1 class="mb-0" bp-section="page-heading">Asiento de la factura {{ $invoice->invoice_number }}</h1>
        <a href="{{ backpack_url('supplier-invoice/'.$invoice->id.'/show') }}" class="btn btn-outline-secondary ms-3 ml-3">Volver a la factura</a>
    </section>
@endsection

@section('content')
@php
    $totalLabel = number_format((float) $invoice->total_amount, 2, ',', '.');
    $canSave = $payables && $periodError === null;
    $firstAccount = $lines[0]['accounting_account_id'] ?? null;
@endphp
<div class="row">
    <div class="col-lg-10">
        <div class="card invoice-entry-card">
            <div class="card-body">
                <p class="mb-2">
                    La factura ya está guardada. Este es el asiento que se va a registrar:
                    debe la imputación y haber <strong>{{ $payables?->identifying_label ?: 'Proveedores a pagar' }}</strong>.
                </p>
                <p class="text-muted mb-3">
                    {{ $invoice->supplier?->company_name ?: 'Proveedor' }}
                    · {{ $invoice->invoice_date?->format('d/m/Y') }}
                    · {{ $description }}
                    · Total ${{ $totalLabel }}
                    @if($invoice->purchaseOrder)
                        · OC {{ $invoice->purchaseOrder->number }}
                    @endif
                </p>

                @if(! empty($paymentEntry))
                    @include('admin.payment-order.entry-card', $paymentEntry)
                @endif

                @if($periodError)
                    <div class="alert alert-danger">{{ $periodError }}</div>
                @endif
                @if(! $payables)
                    <div class="alert alert-warning mb-0">No está la cuenta Proveedores a pagar en el plan de cuentas. No se puede registrar el asiento hasta que esa cuenta exista.</div>
                @endif
                @if($errors->has('lines'))
                    <div class="alert alert-danger">{{ $errors->first('lines') }}</div>
                @endif
                @if($keepsSaved)
                    <div class="alert alert-info">
                        Este asiento ya fue editado. Guardar lo deja como está. Editar permite cambiar las imputaciones.
                        @if($amountDiffers)
                            El total de la factura ya no coincide: en Editar hay que repartir el monto nuevo.
                        @endif
                    </div>
                @endif

                @if($payables)
                    <div class="table-responsive mb-3">
                        <table class="table invoice-entry-lines mb-0">
                            <thead>
                                <tr>
                                    <th>Cuenta</th>
                                    <th class="text-end">Debe</th>
                                    <th class="text-end">Haber</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($lines as $line)
                                    <tr>
                                        <td>{{ $line['label'] ?: '—' }}</td>
                                        <td class="text-end">{{ $line['debit'] }}</td>
                                        <td class="text-end">{{ $line['credit'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if($entry && $canViewJournal)
                        <p class="mb-3"><a href="{{ backpack_url('accounting-journal/'.$entry->id) }}">Abrir {{ $entry->entry_number }} en el libro diario</a></p>
                    @endif

                    <div class="d-flex gap-2 mb-4" id="entry-actions">
                        @if(! $showEditor)
                            <form method="post" action="{{ backpack_url('supplier-invoice/'.$invoice->id.'/asiento') }}" class="d-inline">
                                @csrf
                                <input type="hidden" name="edited" value="0">
                                @foreach($lines as $index => $line)
                                    <input type="hidden" name="lines[{{ $index }}][accounting_account_id]" value="{{ $line['accounting_account_id'] }}">
                                    <input type="hidden" name="lines[{{ $index }}][debit]" value="{{ $line['debit'] }}">
                                    <input type="hidden" name="lines[{{ $index }}][credit]" value="{{ $line['credit'] }}">
                                @endforeach
                                <button type="submit" class="btn btn-primary" @disabled(! $canSave || blank($firstAccount))>Guardar</button>
                            </form>
                            <button type="button" class="btn btn-outline-primary" id="edit-entry">Editar</button>
                        @endif
                    </div>

                    <form method="post" action="{{ backpack_url('supplier-invoice/'.$invoice->id.'/asiento') }}" id="entry-editor" @if(! $showEditor) hidden @endif>
                        @csrf
                        <input type="hidden" name="edited" value="1">
                        <h2 class="h5">Editar asiento</h2>
                        <p class="text-muted">La imputación del proveedor queda en el debe. Podés agregar otra imputación y repartir el monto. El haber sigue siendo el total de la factura en {{ $payables->identifying_label }}.</p>

                        <div class="table-responsive">
                            <table class="table invoice-entry-lines">
                                <thead>
                                    <tr>
                                        <th>Imputación</th>
                                        <th class="text-end" style="width: 9rem;">Debe</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody id="debit-lines">
                                    @foreach($debitLines as $index => $line)
                                        <tr>
                                            <td>
                                                <select name="lines[{{ $index }}][accounting_account_id]" class="form-control" required>
                                                    <option value="">Elegir imputación</option>
                                                    @foreach($accounts as $id => $label)
                                                        <option value="{{ $id }}" @selected((int) ($line['accounting_account_id'] ?? 0) === (int) $id)>{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                                <input type="hidden" name="lines[{{ $index }}][credit]" value="0,00">
                                            </td>
                                            <td>
                                                <input type="text" name="lines[{{ $index }}][debit]" class="form-control text-end line-debit" inputmode="decimal" value="{{ $line['debit'] ?? '0,00' }}">
                                            </td>
                                            <td class="text-end">
                                                @if($index > 0)
                                                    <button type="button" class="btn btn-sm btn-outline-danger line-remove">Quitar</button>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td colspan="3">
                                            <button type="button" class="btn btn-sm btn-outline-primary" id="add-imputation">Agregar imputación</button>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td>{{ $payables->identifying_label }}</td>
                                        <td class="text-end">{{ $totalLabel }}</td>
                                        <td>
                                            <input type="hidden" name="lines[{{ count($debitLines) }}][accounting_account_id]" id="payables-account" value="{{ $payables->id }}">
                                            <input type="hidden" name="lines[{{ count($debitLines) }}][debit]" id="payables-debit" value="0,00">
                                            <input type="hidden" name="lines[{{ count($debitLines) }}][credit]" id="payables-credit" value="{{ $totalLabel }}">
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        <p id="balance-note" class="mb-3"></p>
                        <button type="submit" class="btn btn-primary" id="save-edited" @disabled(! $canSave)>Guardar</button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>

@if($payables)
    <template id="imputation-template">
        <tr>
            <td>
                <select name="lines[__INDEX__][accounting_account_id]" class="form-control" required>
                    <option value="">Elegir imputación</option>
                    @foreach($accounts as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
                <input type="hidden" name="lines[__INDEX__][credit]" value="0,00">
            </td>
            <td>
                <input type="text" name="lines[__INDEX__][debit]" class="form-control text-end line-debit" inputmode="decimal" value="0,00">
            </td>
            <td class="text-end">
                <button type="button" class="btn btn-sm btn-outline-danger line-remove">Quitar</button>
            </td>
        </tr>
    </template>
@endif
@endsection

@if($payables)
@section('after_scripts')
<script>
(function () {
    var editor = document.getElementById('entry-editor');
    var editButton = document.getElementById('edit-entry');
    var body = document.getElementById('debit-lines');
    var template = document.getElementById('imputation-template');
    var note = document.getElementById('balance-note');
    var save = document.getElementById('save-edited');
    var creditField = document.getElementById('payables-credit');
    var creditCents = Math.round(parseAmount(creditField.value) * 100);
    var nextIndex = body.querySelectorAll('tr').length;

    if (editButton) {
        editButton.addEventListener('click', function () {
            editor.hidden = false;
            var actions = document.getElementById('entry-actions');
            if (actions) {
                actions.hidden = true;
            }
            editor.scrollIntoView({ block: 'start' });
        });
    }

    function parseAmount(value) {
        var text = String(value || '').trim().replace(/\s/g, '');
        if (text === '') return 0;
        if (text.indexOf(',') !== -1 && text.indexOf('.') !== -1) {
            text = text.replace(/\./g, '');
        }
        text = text.replace(',', '.');
        var number = Number(text);
        return Number.isFinite(number) ? number : 0;
    }

    function formatAmount(number) {
        return number.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function reindex() {
        var rows = body.querySelectorAll('tr');
        rows.forEach(function (row, index) {
            row.querySelectorAll('[name]').forEach(function (field) {
                field.name = field.name.replace(/lines\[\d+\]/, 'lines[' + index + ']');
            });
        });
        var payablesIndex = rows.length;
        document.getElementById('payables-account').name = 'lines[' + payablesIndex + '][accounting_account_id]';
        document.getElementById('payables-debit').name = 'lines[' + payablesIndex + '][debit]';
        document.getElementById('payables-credit').name = 'lines[' + payablesIndex + '][credit]';
        nextIndex = payablesIndex;
    }

    function refresh() {
        var debit = 0;
        var missingAccount = false;
        body.querySelectorAll('tr').forEach(function (row) {
            debit += Math.round(parseAmount(row.querySelector('.line-debit').value) * 100);
            if (!row.querySelector('select').value) {
                missingAccount = true;
            }
        });
        var balanced = debit === creditCents && debit > 0 && !missingAccount;
        save.disabled = !balanced;
        if (balanced) {
            note.textContent = 'El debe y el haber coinciden.';
        } else if (missingAccount) {
            note.textContent = 'Cada imputación tiene que tener una cuenta.';
        } else {
            note.textContent = 'Las imputaciones suman ' + formatAmount(debit / 100) + ' y el haber es ' + formatAmount(creditCents / 100) + '. Tienen que ser iguales para guardar.';
        }
    }

    body.addEventListener('input', refresh);
    body.addEventListener('change', refresh);
    body.addEventListener('click', function (event) {
        var button = event.target.closest('.line-remove');
        if (!button) return;
        button.closest('tr').remove();
        reindex();
        refresh();
    });

    document.getElementById('add-imputation').addEventListener('click', function () {
        var html = template.innerHTML.replaceAll('__INDEX__', String(nextIndex));
        body.insertAdjacentHTML('beforeend', html);
        reindex();
        refresh();
    });

    refresh();
})();
</script>
@endsection
@endif

@section('after_styles')
<style>
    .invoice-entry-card {
        border: 1px solid #e6e8ee;
        border-left: 4px solid #871f1f;
    }
    .invoice-entry-lines thead th {
        background: #871f1f;
        color: #fff;
    }
</style>
@endsection
