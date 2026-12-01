@php
    $boxId = $prefix.'-checks-box';
    $modalId = $prefix.'-check-modal';
    $initial = array_values($checks ?? []);
@endphp
<div id="{{ $boxId }}" class="js-checks-box mb-3" @if(($method ?? '') !== \App\Models\PaymentOrder::METHOD_CHECK) style="display:none" @endif>
    <button type="button" class="btn btn-outline-primary js-open-check">Cargar cheque</button>
    <p class="text-muted small mb-2 mt-2">Cargá cada cheque. Para avanzar, todos tienen que estar cargados y los importes tienen que sumar el monto de la orden.</p>
    <div class="table-responsive">
        <table class="table table-sm table-bordered mb-2">
            <thead>
                <tr>
                    <th>Nº de cheque</th>
                    <th>Fecha de pago</th>
                    <th class="text-end">Importe</th>
                    <th></th>
                </tr>
            </thead>
            <tbody class="js-check-rows"></tbody>
        </table>
    </div>
    <p class="js-checks-note mb-0"></p>
    <div class="js-check-inputs"></div>
</div>

<div id="{{ $modalId }}" class="check-modal" hidden>
    <div class="check-modal-card" role="dialog" aria-modal="true" aria-labelledby="{{ $modalId }}-title">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="h5 mb-0" id="{{ $modalId }}-title">Detalle del cheque</h2>
            <button type="button" class="btn-close js-close-check" aria-label="Cerrar"></button>
        </div>
        <div class="mb-3">
            <label class="form-label">Nº de cheque</label>
            <input type="text" class="form-control js-check-number" maxlength="64">
        </div>
        <div class="mb-3">
            <label class="form-label">Fecha de pago</label>
            <input type="date" class="form-control js-check-date">
        </div>
        <div class="mb-3">
            <label class="form-label">Importe</label>
            <input type="number" class="form-control js-check-amount" step="0.01" min="0.01">
        </div>
        <div class="d-flex justify-content-end gap-2">
            <button type="button" class="btn btn-outline-secondary js-close-check">Cancelar</button>
            <button type="button" class="btn btn-primary js-add-check">Agregar</button>
        </div>
    </div>
</div>
<style>
    .check-modal[hidden] { display: none !important; }
    .check-modal:not([hidden]) {
        display: flex;
        position: fixed;
        inset: 0;
        z-index: 3000;
        align-items: center;
        justify-content: center;
        padding: 1rem;
        background: rgba(15, 23, 42, .45);
    }
    .check-modal-card {
        width: min(28rem, 100%);
        background: #fff;
        border-radius: .5rem;
        padding: 1.25rem;
        box-shadow: 0 12px 40px rgba(0, 0, 0, .2);
    }
</style>

<script>
function bootCheckLoader_{{ $prefix }}() {
    var box = document.getElementById(@json($boxId));
    var modal = document.getElementById(@json($modalId));
    if (!box || !modal) {
        return;
    }
    var methodName = @json($methodName);
    var amountName = @json($amountName);
    var fieldName = @json($fieldName);
    var checkMethod = @json(\App\Models\PaymentOrder::METHOD_CHECK);
    var rows = @json($initial);
    var body = box.querySelector('.js-check-rows');
    var inputs = box.querySelector('.js-check-inputs');
    var note = box.querySelector('.js-checks-note');
    var form = box.closest('form');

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

    function money(number) {
        return number.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function methodSelect() {
        return document.querySelector('[name="' + methodName + '"]');
    }

    function isChecks() {
        var select = methodSelect();
        return select && select.value === checkMethod;
    }

    function render() {
        body.innerHTML = '';
        inputs.innerHTML = '';
        rows.forEach(function (row, index) {
            var tr = document.createElement('tr');
            tr.innerHTML = '<td></td><td></td><td class="text-end"></td><td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger js-remove-check">Quitar</button></td>';
            tr.children[0].textContent = row.number;
            tr.children[1].textContent = row.payment_date;
            tr.children[2].textContent = money(parseAmount(row.amount));
            tr.querySelector('.js-remove-check').addEventListener('click', function () {
                rows.splice(index, 1);
                render();
            });
            body.appendChild(tr);
            ['number', 'payment_date', 'amount'].forEach(function (key) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = fieldName + '[' + index + '][' + key + ']';
                input.value = row[key];
                inputs.appendChild(input);
            });
        });
        if (rows.length === 0) {
            var empty = document.createElement('tr');
            empty.innerHTML = '<td colspan="4" class="text-muted">Todavía no hay cheques cargados.</td>';
            body.appendChild(empty);
        }
    }

    function problem() {
        if (!isChecks()) {
            return '';
        }
        if (rows.length === 0) {
            return 'Cargá todos los cheques. Los importes tienen que sumar el monto de la orden de pago.';
        }
        var amountField = document.querySelector('[name="' + amountName + '"]');
        var target = Math.round(parseAmount(amountField ? amountField.value : 0) * 100);
        var sum = 0;
        for (var i = 0; i < rows.length; i++) {
            if (!rows[i].number || !rows[i].payment_date || parseAmount(rows[i].amount) <= 0) {
                return 'Cada cheque tiene que tener número, fecha de pago e importe.';
            }
            sum += Math.round(parseAmount(rows[i].amount) * 100);
        }
        if (sum !== target) {
            return 'Cargá todos los cheques. Los importes tienen que sumar el monto de la orden de pago.';
        }
        return '';
    }

    function refreshNote() {
        var message = problem();
        note.textContent = message;
        note.className = 'js-checks-note mb-0' + (message ? ' text-danger' : '');
    }

    function toggle() {
        box.style.display = isChecks() ? '' : 'none';
        refreshNote();
    }

    function showModal() {
        document.body.appendChild(modal);
        modal.hidden = false;
        var number = modal.querySelector('.js-check-number');
        if (number) {
            number.focus();
        }
    }

    function hideModal() {
        modal.hidden = true;
    }

    box.querySelector('.js-open-check').addEventListener('click', function (event) {
        event.preventDefault();
        showModal();
    });
    modal.addEventListener('click', function (event) {
        if (event.target === modal) {
            hideModal();
        }
    });
    modal.querySelectorAll('.js-close-check').forEach(function (button) {
        button.addEventListener('click', hideModal);
    });
    modal.querySelector('.js-add-check').addEventListener('click', function () {
        var number = modal.querySelector('.js-check-number').value.trim();
        var date = modal.querySelector('.js-check-date').value;
        var amount = modal.querySelector('.js-check-amount').value;
        if (!number || !date || parseAmount(amount) <= 0) {
            note.textContent = 'Cada cheque tiene que tener número, fecha de pago e importe.';
            note.className = 'js-checks-note mb-0 text-danger';
            return;
        }
        rows.push({ number: number, payment_date: date, amount: String(parseAmount(amount)) });
        modal.querySelector('.js-check-number').value = '';
        modal.querySelector('.js-check-date').value = '';
        modal.querySelector('.js-check-amount').value = '';
        render();
        refreshNote();
        hideModal();
    });

    var select = methodSelect();
    if (select) {
        if (window.jQuery) {
            window.jQuery(select).on('change', toggle);
        } else {
            select.addEventListener('change', toggle);
        }
    }
    var amountField = document.querySelector('[name="' + amountName + '"]');
    if (amountField) {
        amountField.addEventListener('input', refreshNote);
        amountField.addEventListener('change', refreshNote);
    }
    if (form) {
        form.addEventListener('submit', function (event) {
            var message = problem();
            if (!message) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            refreshNote();
            box.scrollIntoView({ block: 'center' });
        }, true);
    }

    render();
    toggle();
}
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootCheckLoader_{{ $prefix }});
} else {
    bootCheckLoader_{{ $prefix }}();
}
</script>
