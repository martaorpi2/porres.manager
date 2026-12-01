@php
    $totalLabel = $totalLabel ?? number_format((float) $order->total_amount, 2, ',', '.');
    $canSave = $payables && $periodError === null;
    $firstMedium = $lines[1]['accounting_account_id'] ?? ($creditLines[0]['accounting_account_id'] ?? null);
@endphp
<div class="card invoice-entry-card mb-4" id="payment-entry-card">
    <div class="card-body">
        <h2 class="h5">Asiento de la orden de pago {{ $order->payment_number }}</h2>
        <p class="mb-2">
            Debe <strong>{{ $payables?->identifying_label ?: 'Proveedores' }}</strong>
            y haber el medio de pago.
        </p>
        <p class="text-muted mb-3">
            {{ $order->supplier?->company_name ?: $order->resolvedSupplierName() }}
            · {{ $order->payment_date?->format('d/m/Y') ?: $order->date?->format('d/m/Y') }}
            · {{ $description }}
            · Total ${{ $totalLabel }}
            @if($order->supplierInvoice)
                · Factura {{ $order->supplierInvoice->invoice_number }}
            @endif
        </p>

        @if($periodError)
            <div class="alert alert-danger">{{ $periodError }}</div>
        @endif
        @if(! $payables)
            <div class="alert alert-warning mb-0">No está la cuenta Proveedores en el plan de cuentas. No se puede registrar el asiento hasta que esa cuenta exista.</div>
        @endif
        @if($errors->has('lines') && request()->is('*/payment-order/*/asiento'))
            <div class="alert alert-danger">{{ $errors->first('lines') }}</div>
        @endif
        @if($keepsSaved)
            <div class="alert alert-info">
                Este asiento ya fue editado. Guardar lo deja como está. Editar permite cambiar el medio de pago.
                @if($amountDiffers)
                    El monto de la orden de pago ya no coincide: en Editar hay que repartir el monto nuevo.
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

            <div class="d-flex gap-2 mb-4" id="pay-entry-actions">
                @if(! $showEditor)
                    <form method="post" action="{{ backpack_url('payment-order/'.$order->id.'/asiento') }}" class="d-inline">
                        @csrf
                        <input type="hidden" name="edited" value="0">
                        @foreach($lines as $index => $line)
                            <input type="hidden" name="lines[{{ $index }}][accounting_account_id]" value="{{ $line['accounting_account_id'] }}">
                            <input type="hidden" name="lines[{{ $index }}][debit]" value="{{ $line['debit'] }}">
                            <input type="hidden" name="lines[{{ $index }}][credit]" value="{{ $line['credit'] }}">
                        @endforeach
                        <button type="submit" class="btn btn-primary" @disabled(! $canSave || blank($firstMedium))>Guardar</button>
                    </form>
                    <button type="button" class="btn btn-outline-primary" id="pay-edit-entry">Editar</button>
                @endif
            </div>

            <form method="post" action="{{ backpack_url('payment-order/'.$order->id.'/asiento') }}" id="pay-entry-editor" @if(! $showEditor) hidden @endif>
                @csrf
                <input type="hidden" name="edited" value="1">
                <h3 class="h6">Editar asiento</h3>
                <p class="text-muted">El debe sigue siendo el total en {{ $payables->identifying_label }}. En el haber se elige el medio de pago y se puede agregar otro.</p>

                <div class="table-responsive">
                    <table class="table invoice-entry-lines">
                        <thead>
                            <tr>
                                <th>Medio de pago</th>
                                <th class="text-end" style="width: 9rem;">Haber</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody id="pay-credit-lines">
                            @foreach($creditLines as $index => $line)
                                <tr>
                                    <td>
                                        <select name="lines[{{ $index }}][accounting_account_id]" class="form-control" required>
                                            <option value="">Elegir medio de pago</option>
                                            @foreach($media as $id => $label)
                                                <option value="{{ $id }}" @selected((int) ($line['accounting_account_id'] ?? 0) === (int) $id)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                        <input type="hidden" name="lines[{{ $index }}][debit]" value="0,00">
                                    </td>
                                    <td>
                                        <input type="text" name="lines[{{ $index }}][credit]" class="form-control text-end pay-line-credit" inputmode="decimal" value="{{ $line['credit'] ?? '0,00' }}">
                                    </td>
                                    <td class="text-end">
                                        @if($index > 0)
                                            <button type="button" class="btn btn-sm btn-outline-danger pay-line-remove">Quitar</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="3">
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="pay-add-medium">Agregar medio de pago</button>
                                </td>
                            </tr>
                            <tr>
                                <td>{{ $payables->identifying_label }}</td>
                                <td class="text-end">{{ $totalLabel }}</td>
                                <td>
                                    <input type="hidden" name="lines[{{ count($creditLines) }}][accounting_account_id]" id="pay-debit-account" value="{{ $payables->id }}">
                                    <input type="hidden" name="lines[{{ count($creditLines) }}][debit]" id="pay-debit-amount" value="{{ $totalLabel }}">
                                    <input type="hidden" name="lines[{{ count($creditLines) }}][credit]" id="pay-debit-credit" value="0,00">
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p id="pay-balance-note" class="mb-3"></p>
                <button type="submit" class="btn btn-primary" id="pay-save-edited" @disabled(! $canSave)>Guardar</button>
            </form>
        @endif
    </div>
</div>

@if($payables)
    <template id="pay-medium-template">
        <tr>
            <td>
                <select name="lines[__INDEX__][accounting_account_id]" class="form-control" required>
                    <option value="">Elegir medio de pago</option>
                    @foreach($media as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
                <input type="hidden" name="lines[__INDEX__][debit]" value="0,00">
            </td>
            <td>
                <input type="text" name="lines[__INDEX__][credit]" class="form-control text-end pay-line-credit" inputmode="decimal" value="0,00">
            </td>
            <td class="text-end">
                <button type="button" class="btn btn-sm btn-outline-danger pay-line-remove">Quitar</button>
            </td>
        </tr>
    </template>
    <script>
    (function () {
        var editor = document.getElementById('pay-entry-editor');
        var editButton = document.getElementById('pay-edit-entry');
        var body = document.getElementById('pay-credit-lines');
        var template = document.getElementById('pay-medium-template');
        var note = document.getElementById('pay-balance-note');
        var save = document.getElementById('pay-save-edited');
        var debitField = document.getElementById('pay-debit-amount');
        if (!editor || !body || !template || !debitField) {
            return;
        }
        var debitCents = Math.round(parseAmount(debitField.value) * 100);
        var nextIndex = body.querySelectorAll('tr').length;

        if (editButton) {
            editButton.addEventListener('click', function () {
                editor.hidden = false;
                var actions = document.getElementById('pay-entry-actions');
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
            var debitIndex = rows.length;
            document.getElementById('pay-debit-account').name = 'lines[' + debitIndex + '][accounting_account_id]';
            document.getElementById('pay-debit-amount').name = 'lines[' + debitIndex + '][debit]';
            document.getElementById('pay-debit-credit').name = 'lines[' + debitIndex + '][credit]';
            nextIndex = debitIndex;
        }

        function refresh() {
            var credit = 0;
            var missingAccount = false;
            body.querySelectorAll('tr').forEach(function (row) {
                credit += Math.round(parseAmount(row.querySelector('.pay-line-credit').value) * 100);
                if (!row.querySelector('select').value) {
                    missingAccount = true;
                }
            });
            var balanced = credit === debitCents && credit > 0 && !missingAccount;
            save.disabled = !balanced;
            if (balanced) {
                note.textContent = 'El debe y el haber coinciden.';
            } else if (missingAccount) {
                note.textContent = 'Cada medio de pago tiene que tener una cuenta.';
            } else {
                note.textContent = 'Los medios de pago suman ' + formatAmount(credit / 100) + ' y el debe es ' + formatAmount(debitCents / 100) + '. Tienen que ser iguales para guardar.';
            }
        }

        body.addEventListener('input', refresh);
        body.addEventListener('change', refresh);
        body.addEventListener('click', function (event) {
            var button = event.target.closest('.pay-line-remove');
            if (!button) return;
            button.closest('tr').remove();
            reindex();
            refresh();
        });

        document.getElementById('pay-add-medium').addEventListener('click', function () {
            var html = template.innerHTML.replaceAll('__INDEX__', String(nextIndex));
            body.insertAdjacentHTML('beforeend', html);
            reindex();
            refresh();
        });

        refresh();
    })();
    </script>
@endif
