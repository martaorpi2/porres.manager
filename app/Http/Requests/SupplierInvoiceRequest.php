<?php

namespace App\Http\Requests;

use App\Models\AccountingAccount;
use App\Models\PaymentOrder;
use App\Models\PaymentOrderCheck;
use App\Models\User;
use App\Services\SupplierInvoiceAccounting;
use Illuminate\Foundation\Http\FormRequest;
class SupplierInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $u = backpack_user();

        return $u instanceof User && $u->canManageSupplierInvoices();
    }

    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'purchase_order_id' => ['nullable', 'exists:purchase_orders,id'],
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'accounting_account_id' => ['nullable', 'exists:accounting_accounts,id'],
            'invoice_number' => ['required', 'string', 'max:64'],
            'invoice_date' => ['required', 'date'],
            'total_amount' => ['required', 'numeric', 'min:0.01'],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'observations' => ['nullable', 'string'],
            'items' => ['nullable', 'array'],
            'items.*.purchase_order_detail_id' => ['nullable', 'integer', 'exists:oc_details,id'],
            'items.*.input_id' => ['nullable', 'integer', 'exists:inputs,id'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.unit' => ['nullable', 'string', 'max:50'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'pay_now' => ['nullable', 'in:despues,en_el_momento'],
            'op_payment_method' => ['nullable', 'required_if:pay_now,en_el_momento', 'in:'.PaymentOrder::METHOD_TRANSFER.','.PaymentOrder::METHOD_CHECK.','.PaymentOrder::METHOD_PETTY_CASH],
            'op_funds_account_id' => ['nullable', 'required_if:pay_now,en_el_momento', 'exists:accounting_accounts,id'],
            'op_checks' => [
                'nullable',
                'array',
                function ($attribute, $value, $fail) {
                    if ($this->input('pay_now') !== 'en_el_momento' || $this->input('op_payment_method') !== PaymentOrder::METHOD_CHECK) {
                        return;
                    }
                    $error = PaymentOrderCheck::coverageError(
                        is_array($value) ? $value : [],
                        (float) $this->input('total_amount')
                    );
                    if ($error) {
                        $fail($error);
                    }
                },
            ],
            'op_checks.*.number' => 'required|string|max:64',
            'op_checks.*.payment_date' => 'required|date',
            'op_checks.*.amount' => 'required|numeric|min:0.01',
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('purchase_order_id') && ($this->input('purchase_order_id') === '' || $this->input('purchase_order_id') === '0')) {
            $this->merge(['purchase_order_id' => null]);
        }

        if ($this->input('accounting_account_id') === '' || $this->input('accounting_account_id') === '0') {
            $this->merge(['accounting_account_id' => null]);
        }

        $paysWithChecks = $this->input('pay_now') === 'en_el_momento'
            && $this->input('op_payment_method') === PaymentOrder::METHOD_CHECK;
        $this->merge([
            'op_checks' => $paysWithChecks ? PaymentOrderCheck::rowsFromInput($this->input('op_checks')) : [],
        ]);

        $c = strtoupper(trim((string) $this->input('currency_code', '')));
        if ($c === '') {
            $this->merge(['currency_code' => 'ARS']);
        } else {
            $this->merge(['currency_code' => $c]);
        }

        $items = $this->input('items');
        if (is_array($items)) {
            $clean = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $description = trim((string) ($item['description'] ?? ''));
                $detailId = (int) ($item['purchase_order_detail_id'] ?? 0);
                if ($description === '' && $detailId < 1) {
                    continue;
                }
                $clean[] = $item;
            }
            $this->merge(['items' => array_values($clean)]);
        }
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $sid = (int) $this->input('supplier_id');
            $poid = $this->input('purchase_order_id');
            $num = trim((string) $this->input('invoice_number'));
            $id = $this->route('id');
            $po = null;

            if ($poid) {
                $po = \App\Models\PurchaseOrder::query()->with('details')->find((int) $poid);
                if ($po) {
                    $ok = ((int) $po->supplier_id === $sid) || $po->details()->where('supplier_id', $sid)->exists();
                    if (! $ok) {
                        $validator->errors()->add('supplier_id', 'El proveedor seleccionado no coincide con la orden de compra elegida.');
                    }
                }
            }

            $items = $this->input('items', []);
            if (is_array($items)) {
                foreach ($items as $index => $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $description = trim((string) ($item['description'] ?? ''));
                    if ($description === '') {
                        $validator->errors()->add('items.'.$index.'.description', 'Cada ítem tiene que tener una descripción.');
                    }
                    $detailId = (int) ($item['purchase_order_detail_id'] ?? 0);
                    if ($detailId < 1) {
                        continue;
                    }
                    if (! $poid) {
                        $validator->errors()->add('items.'.$index.'.purchase_order_detail_id', 'Un ítem de la orden de compra solo puede quedar si la factura tiene esa orden.');
                        continue;
                    }
                    $detail = \App\Models\PurchaseOrderDetail::query()->find($detailId);
                    $lineSupplier = $detail?->supplier_id ? (int) $detail->supplier_id : (int) ($po->supplier_id ?? 0);
                    if (! $detail || (int) $detail->purchase_order_id !== (int) $poid || $lineSupplier !== $sid) {
                        $validator->errors()->add('items.'.$index.'.purchase_order_detail_id', 'El ítem no pertenece a la orden de compra de este proveedor.');
                    }
                }
            }

            $dup = \App\Models\SupplierInvoice::query()
                ->where('supplier_id', $sid)
                ->where('invoice_number', $num)
                ->when($poid, fn ($q) => $q->where('purchase_order_id', (int) $poid), fn ($q) => $q->whereNull('purchase_order_id'));
            if ($id) {
                $dup->where('id', '!=', $id);
            }
            if ($dup->exists()) {
                $validator->errors()->add('invoice_number', 'Ya existe una factura con este número para el mismo proveedor y orden de compra (o sin OC).');
            }

            if ($this->input('pay_now') !== 'en_el_momento') {
                return;
            }

            $user = backpack_user();
            if (! ($user instanceof User) || ! $user->canCreatePaymentOrder()) {
                $validator->errors()->add('pay_now', 'No se puede generar la orden de pago.');

                return;
            }

            $payables = app(SupplierInvoiceAccounting::class)->payablesAccount();
            if (! $payables) {
                $validator->errors()->add('pay_now', 'No está la cuenta Proveedores en el plan de cuentas. No se puede generar la orden de pago.');

                return;
            }

            $fundsId = (int) $this->input('op_funds_account_id');
            $isPettyCash = $this->input('op_payment_method') === PaymentOrder::METHOD_PETTY_CASH;
            if ($this->input('op_payment_method') === PaymentOrder::METHOD_CHECK && $fundsId < 1) {
                $validator->errors()->add('op_funds_account_id', 'Para pagar con cheques debe indicar el banco.');

                return;
            }
            $options = $isPettyCash
                ? AccountingAccount::pettyCashOptions($fundsId ?: null)
                : AccountingAccount::bankOptions($fundsId ?: null);
            if (! array_key_exists($fundsId, $options)) {
                $validator->errors()->add(
                    'op_funds_account_id',
                    $isPettyCash ? 'Elegí un fondo fijo del plan de cuentas.' : 'Elegí un banco del plan de cuentas.'
                );
            }
        });
    }

    public function attributes(): array
    {
        return [
            'purchase_order_id' => 'orden de compra',
            'supplier_id' => 'proveedor',
            'accounting_account_id' => 'imputación contable',
            'invoice_number' => 'número de factura',
            'invoice_date' => 'fecha de factura',
            'total_amount' => 'monto total',
            'currency_code' => 'moneda',
            'items' => 'ítems',
            'items.*.description' => 'descripción del ítem',
            'items.*.quantity' => 'cantidad',
            'items.*.unit_price' => 'precio unitario',
            'pay_now' => 'pago',
            'op_payment_method' => 'forma de pago',
            'op_funds_account_id' => 'banco o fondo fijo',
        ];
    }

    public function messages(): array
    {
        return [
            'op_payment_method.required_if' => 'Si la factura se paga en el momento, elegí la forma de pago.',
            'op_funds_account_id.required_if' => 'Si la factura se paga en el momento, elegí el banco o el fondo fijo.',
        ];
    }
}
