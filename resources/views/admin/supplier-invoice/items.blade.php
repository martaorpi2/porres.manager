@php
    $items = old('items', $field['items'] ?? []);
    if (! is_array($items)) {
        $items = [];
    }
@endphp
<label class="form-label">{!! $field['label'] !!}</label>
<p class="help-block text-muted small mb-2" id="invoice-items-hint">Si hay una orden de compra, se cargan sus ítems y se puede quitar alguno. Si no hay orden, agregá cada ítem a mano.</p>
<div class="table-responsive border rounded p-2 mb-2">
    <table class="table table-sm align-middle mb-2" id="invoice-items-table">
        <thead>
            <tr>
                <th>Descripción</th>
                <th style="width: 8rem;">Cantidad</th>
                <th style="width: 9rem;">Precio unitario</th>
                <th class="text-end" style="width: 8rem;">Subtotal</th>
                <th style="width: 5rem;"></th>
            </tr>
        </thead>
        <tbody id="invoice-items-body"></tbody>
    </table>
    <button type="button" class="btn btn-sm btn-outline-primary" id="invoice-item-add">
        <i class="la la-plus"></i> Agregar ítem
    </button>
    <p class="text-muted small mb-0 mt-2" id="invoice-items-empty">Todavía no hay ítems.</p>
</div>
@push('crud_fields_scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var initialItems = @json(array_values($items));
    var itemsUrl = @json(backpack_url('supplier-invoice/items'));
    var body = document.getElementById('invoice-items-body');
    var addBtn = document.getElementById('invoice-item-add');
    var emptyNote = document.getElementById('invoice-items-empty');
    var hint = document.getElementById('invoice-items-hint');
    var supplierSelect = document.querySelector('[name="supplier_id"]');
    var orderSelect = document.querySelector('[name="purchase_order_id"]');
    var amountInput = document.querySelector('[name="total_amount"]');
    if (!body || !addBtn || !orderSelect) {
        return;
    }

    var fromOrder = false;

    function money(value) {
        var number = Number(value);
        if (!isFinite(number)) {
            return 0;
        }
        return Math.round(number * 100) / 100;
    }

    function rowSubtotal(row) {
        var quantity = money(row.querySelector('.js-item-quantity').value);
        var price = money(row.querySelector('.js-item-price').value);
        return money(quantity * price);
    }

    function refreshTotals(updateAmount) {
        var rows = body.querySelectorAll('tr');
        var sum = 0;
        rows.forEach(function (row, index) {
            row.querySelectorAll('[data-item-field]').forEach(function (input) {
                input.name = 'items[' + index + '][' + input.getAttribute('data-item-field') + ']';
            });
            var subtotal = rowSubtotal(row);
            sum += subtotal;
            row.querySelector('.js-item-subtotal').textContent = subtotal.toFixed(2);
        });
        emptyNote.hidden = rows.length > 0;
        addBtn.hidden = fromOrder;
        hint.textContent = fromOrder
            ? 'Estos ítems vienen de la orden de compra. Podés quitar los que esta factura no incluye.'
            : 'No hay orden de compra. Agregá cada ítem de la factura.';
        if (updateAmount && amountInput && sum > 0) {
            amountInput.value = sum.toFixed(2);
        }
    }

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function addRow(item, locked) {
        var row = document.createElement('tr');
        var description = item && item.description ? String(item.description) : '';
        var quantity = item && item.quantity ? String(item.quantity) : '1';
        var price = item && (item.unit_price || item.unit_price === 0 || item.unit_price === '0') ? String(item.unit_price) : '0';
        var unit = item && item.unit ? String(item.unit) : '';
        var detailId = item && item.purchase_order_detail_id ? String(item.purchase_order_detail_id) : '';
        var inputId = item && item.input_id ? String(item.input_id) : '';
        var readonly = locked ? ' readonly' : '';
        row.innerHTML = ''
            + '<td>'
            + '<input type="hidden" data-item-field="purchase_order_detail_id" value="' + escapeHtml(detailId) + '">'
            + '<input type="hidden" data-item-field="input_id" value="' + escapeHtml(inputId) + '">'
            + '<input type="hidden" data-item-field="unit" value="' + escapeHtml(unit) + '">'
            + '<input type="text" class="form-control form-control-sm js-item-description" data-item-field="description" value="' + escapeHtml(description) + '"' + readonly + ' required>'
            + (unit ? '<small class="text-muted">' + escapeHtml(unit) + '</small>' : '')
            + '</td>'
            + '<td><input type="number" step="0.01" min="0.01" class="form-control form-control-sm js-item-quantity" data-item-field="quantity" value="' + escapeHtml(quantity) + '"' + readonly + ' required></td>'
            + '<td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-item-price" data-item-field="unit_price" value="' + escapeHtml(price) + '"' + readonly + ' required></td>'
            + '<td class="text-end js-item-subtotal">0.00</td>'
            + '<td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger js-item-remove">Quitar</button></td>';
        body.appendChild(row);
    }

    function render(items, locked, updateAmount) {
        fromOrder = !!locked;
        body.innerHTML = '';
        (items || []).forEach(function (item) {
            addRow(item, locked);
        });
        refreshTotals(updateAmount);
    }

    function loadFromOrder(updateAmount) {
        var orderId = orderSelect.value;
        var supplierId = supplierSelect ? supplierSelect.value : '';
        if (!orderId || !supplierId) {
            render([], false, false);
            return;
        }
        fetch(itemsUrl + '?purchase_order_id=' + encodeURIComponent(orderId) + '&supplier_id=' + encodeURIComponent(supplierId), {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        }).then(function (response) {
            return response.json();
        }).then(function (payload) {
            render(payload.items || [], true, updateAmount);
        }).catch(function () {
            render([], true, false);
        });
    }

    addBtn.addEventListener('click', function () {
        addRow({ description: '', quantity: '1', unit_price: '0' }, false);
        refreshTotals(true);
    });

    body.addEventListener('click', function (event) {
        var button = event.target.closest('.js-item-remove');
        if (!button) {
            return;
        }
        var row = button.closest('tr');
        if (row) {
            row.remove();
            refreshTotals(true);
        }
    });

    body.addEventListener('input', function () {
        refreshTotals(true);
    });

    function onOrderChange() {
        loadFromOrder(!orderSelect.dataset.silent);
    }

    if (window.jQuery) {
        jQuery(orderSelect).on('change', onOrderChange);
    } else {
        orderSelect.addEventListener('change', onOrderChange);
    }

    var orderObserver = new MutationObserver(function () {
        if (orderSelect.value) {
            loadFromOrder(!orderSelect.dataset.silent);
        } else {
            render([], false, false);
        }
    });
    orderObserver.observe(orderSelect, { childList: true });

    if (initialItems.length) {
        var locked = initialItems.some(function (item) {
            return item && item.purchase_order_detail_id;
        });
        render(initialItems, locked, false);
    } else if (orderSelect.value) {
        loadFromOrder(!amountInput || !amountInput.value);
    } else {
        render([], false, false);
    }
});
</script>
@endpush
