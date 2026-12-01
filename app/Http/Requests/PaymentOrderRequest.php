<?php

namespace App\Http\Requests;

use App\Models\PaymentOrder;
use App\Models\PaymentOrderCheck;
use App\Services\SupplierInvoiceAccounting;
use Illuminate\Foundation\Http\FormRequest;

class PaymentOrderRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        // only allow updates if the user is logged in
        return backpack_auth()->check();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $paymentOrderId = $this->route('id') ?? $this->payment_order_id ?? null;

        return [
            'purchase_order_id' => [
                'nullable',
                'exists:purchase_orders,id',
            ],
            'supplier_id' => [
                'nullable',
                'exists:suppliers,id',
                function ($attribute, $value, $fail) {
                    if (! $this->input('purchase_order_id') && empty($value)) {
                        $fail('Indique el proveedor o una orden de compra.');
                    }
                },
            ],
            'billing_kind' => ['required', 'in:normal,anticipo,parcial'],
            'support_document_kind' => ['required', 'in:factura'],
            'supplier_invoice_id' => [
                'required',
                'exists:supplier_invoices,id',
            ],
            'remito_id' => [
                'nullable',
                'exists:remitos,id',
                'required_if:support_document_kind,remito',
            ],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'total_amount' => [
                'required',
                'numeric',
                'min:0.01',
                function ($attribute, $value, $fail) use ($paymentOrderId) {
                    if (($this->input('billing_kind') ?? 'normal') === 'anticipo') {
                        return;
                    }

                    if ($this->input('billing_kind') === 'parcial') {
                        $invoiceId = $this->input('supplier_invoice_id');
                        $invoice = $invoiceId ? \App\Models\SupplierInvoice::query()->find($invoiceId) : null;
                        if ($invoice) {
                            $open = $invoice->openBalance();
                            if ($paymentOrderId) {
                                $already = (float) \Illuminate\Support\Facades\DB::table('payment_order_invoice')
                                    ->where('payment_order_id', $paymentOrderId)
                                    ->where('supplier_invoice_id', $invoice->id)
                                    ->value('amount_applied');
                                $open += $already;
                            }
                            if ((float) $value - $open > 0.01) {
                                $fail('El pago parcial no puede superar el saldo pendiente de la factura ($'.number_format($open, 2).').');
                            }
                        }
                    }

                    // Obtener el purchase_order_id del input
                    $purchaseOrderId = $this->input('purchase_order_id');

                    if (! $purchaseOrderId) {
                        return;
                    }

                    $purchaseOrder = \App\Models\PurchaseOrder::with('details')->find($purchaseOrderId);

                    if (! $purchaseOrder) {
                        return;
                    }

                    // Calcular el total de la orden de compra
                    $purchaseOrderTotal = $purchaseOrder->total;

                    // Obtener todas las órdenes de pago relacionadas (excluyendo la actual si es una actualización)
                    $existingPaymentOrders = \App\Models\PaymentOrder::where('purchase_order_id', $purchaseOrderId);

                    if ($paymentOrderId) {
                        $existingPaymentOrders->where('id', '!=', $paymentOrderId);
                    }

                    // Calcular el total pagado sumando los detalles (op_details) de las órdenes de pago existentes
                    $existingPaymentOrderIds = $existingPaymentOrders->pluck('id')->toArray();
                    $totalPaidFromDetails = 0;
                    if (! empty($existingPaymentOrderIds)) {
                        $totalPaidFromDetails = \Illuminate\Support\Facades\DB::table('op_details')
                            ->whereIn('payment_order_id', $existingPaymentOrderIds)
                            ->sum('amount');
                    }

                    // Suma de líneas de pago (ya normalizadas en prepareForValidation)
                    $paymentDetails = $this->input('payment_details', []);
                    $detailsTotal = 0;
                    if (! empty($paymentDetails) && is_array($paymentDetails)) {
                        foreach ($paymentDetails as $detail) {
                            if (isset($detail['amount'])) {
                                $detailsTotal += (float) $detail['amount'];
                            }
                        }
                    }

                    // Monto que aporta esta orden de pago: líneas si hay; si no, el monto total del formulario
                    $amountToUse = $detailsTotal > 0 ? $detailsTotal : (float) $value;

                    // totalPaidFromDetails solo incluye otras OP de la misma OC (la actual ya está excluida del query)
                    $newTotalPaid = $totalPaidFromDetails + $amountToUse;

                    if ($newTotalPaid > $purchaseOrderTotal + 0.01) {
                        $remaining = max(0, $purchaseOrderTotal - $totalPaidFromDetails);
                        $fail("El monto total de las órdenes de pago ($" . number_format($newTotalPaid, 2) . ") no puede superar el total de la orden de compra ($" . number_format($purchaseOrderTotal, 2) . "). Monto máximo permitido para esta orden: $" . number_format($remaining, 2));
                    }

                    if ($detailsTotal > 0 && abs($detailsTotal - (float) $value) > 0.01) {
                        $fail("La suma de los montos de los detalles ($" . number_format($detailsTotal, 2) . ") debe coincidir con el monto total de la orden de pago ($" . number_format((float) $value, 2) . ").");
                    }
                },
            ],
            'date' => 'required|date',
            'payment_date' => 'nullable|date',
            'payment_method' => 'required|in:'.PaymentOrder::METHOD_TRANSFER.','.PaymentOrder::METHOD_CHECK.','.PaymentOrder::METHOD_PETTY_CASH,
            'checks' => [
                'nullable',
                'array',
                function ($attribute, $value, $fail) {
                    if ($this->input('payment_method') !== PaymentOrder::METHOD_CHECK) {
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
            'checks.*.number' => 'required|string|max:64',
            'checks.*.payment_date' => 'required|date',
            'checks.*.amount' => 'required|numeric|min:0.01',
            'bank' => 'nullable|string|max:255',
            'observations' => 'nullable|string',
            'payment_number' => 'required|string|max:255',
            'status' => 'required|in:Pendiente,Ejecutada,Anulada',
            'authorizing_user_id' => 'required|exists:users,id',
            'payment_details' => 'nullable|array',
            'imputation_account_id' => [
                'nullable',
                'exists:accounting_accounts,id',
                function ($attribute, $value, $fail) {
                    if (empty($this->input('supplier_invoice_id'))) {
                        return;
                    }
                    $payables = app(SupplierInvoiceAccounting::class)->payablesAccount();
                    if (! $payables) {
                        $fail('No está la cuenta Proveedores en el plan de cuentas. No se puede generar la orden de pago.');

                        return;
                    }
                    if ((int) $value !== (int) $payables->id) {
                        $fail('Con la factura cargada, la cuenta de imputación debe ser '.$payables->identifying_label.'.');
                    }
                },
            ],
            'funds_account_id' => [
                'nullable',
                'exists:accounting_accounts,id',
                function ($attribute, $value, $fail) {
                    $chartLoaded = app(\App\Services\AccountingOutflowService::class)->chartIsLoaded();
                    $isPettyCash = $this->input('payment_method') === PaymentOrder::METHOD_PETTY_CASH;
                    $isCheck = $this->input('payment_method') === PaymentOrder::METHOD_CHECK;
                    if ($isCheck && empty($value)) {
                        $fail('Para pagar con cheques debe indicar el banco.');

                        return;
                    }
                    if ($chartLoaded && ($this->input('status') === 'Ejecutada') && empty($value)) {
                        $fail($isPettyCash
                            ? 'Para ejecutar el egreso debe indicar el fondo fijo.'
                            : 'Para ejecutar el egreso debe indicar el banco.');
                    }
                    if ($value === null || $value === '') {
                        return;
                    }
                    $currentId = $this->route('id')
                        ? PaymentOrder::query()->whereKey($this->route('id'))->value('funds_account_id')
                        : null;
                    $options = $isPettyCash
                        ? \App\Models\AccountingAccount::pettyCashOptions($currentId ? (int) $currentId : null)
                        : \App\Models\AccountingAccount::bankOptions($currentId ? (int) $currentId : null);
                    if (! array_key_exists((int) $value, $options)) {
                        $fail($isPettyCash
                            ? 'Elegí un fondo fijo del plan de cuentas.'
                            : 'Elegí un banco del plan de cuentas.');
                    }
                },
            ],
            'payment_details.*.concept' => 'required|in:advance,residue,partiality',
            'payment_details.*.amount' => 'required|numeric|min:0.01',
            'payment_details.*.method_payment' => 'nullable|string|max:255',
            'payment_details.*.expiration_date' => 'nullable|date',
            'payment_details.*.actual_payment_date' => 'nullable|date',
        ];
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        if ($this->has('payment_date') && $this->input('payment_date') === '') {
            $merge['payment_date'] = null;
        }

        $bk = $this->input('billing_kind');
        if (! in_array($bk, ['normal', 'anticipo', 'parcial'], true)) {
            $merge['billing_kind'] = 'normal';
        }

        $cc = strtoupper(trim((string) $this->input('currency_code', '')));
        $merge['currency_code'] = $cc === '' ? 'ARS' : $cc;

        $kind = $this->input('support_document_kind');
        if ($kind === 'factura') {
            $merge['remito_id'] = null;
        } elseif ($kind === 'remito') {
            $merge['supplier_invoice_id'] = null;
        }

        foreach (['imputation_account_id', 'funds_account_id', 'purchase_order_id', 'supplier_id', 'supplier_invoice_id', 'remito_id'] as $accountField) {
            $rawAccount = $this->input($accountField);
            if ($rawAccount === '' || $rawAccount === '0') {
                $merge[$accountField] = null;
            }
        }

        $merge['checks'] = $this->input('payment_method') === PaymentOrder::METHOD_CHECK
            ? PaymentOrderCheck::rowsFromInput($this->input('checks'))
            : [];

        $invoiceId = $merge['supplier_invoice_id'] ?? $this->input('supplier_invoice_id');
        if ($invoiceId) {
            $merge['support_document_kind'] = 'factura';
            $merge['imputation_account_id'] = app(SupplierInvoiceAccounting::class)->payablesAccount()?->id;
        }

        $raw = $this->input('payment_details');
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        } elseif (! is_array($raw)) {
            $raw = [];
        }

        $normalized = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $amount = isset($row['amount']) ? (float) str_replace(',', '.', (string) $row['amount']) : 0.0;
            if ($amount <= 0) {
                continue;
            }
            $concept = $row['concept'] ?? 'partiality';
            if (! in_array($concept, ['advance', 'residue', 'partiality'], true)) {
                $concept = 'partiality';
            }
            $method = trim((string) ($row['method_payment'] ?? ''));
            $exp = $row['expiration_date'] ?? null;
            $exp = ($exp === '' || $exp === null) ? null : $exp;
            $paid = $row['actual_payment_date'] ?? null;
            $paid = ($paid === '' || $paid === null) ? null : $paid;

            $normalized[] = [
                'concept' => $concept,
                'amount' => $amount,
                'method_payment' => $method,
                'expiration_date' => $exp,
                'actual_payment_date' => $paid,
            ];
        }

        $merge['payment_details'] = $normalized;
        if (count($normalized) > 0) {
            $sum = 0.0;
            foreach ($normalized as $n) {
                $sum += (float) $n['amount'];
            }
            $merge['total_amount'] = round($sum, 2);
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * Get the validation attributes that apply to the request.
     *
     * @return array
     */
    public function attributes()
    {
        return [
            'purchase_order_id' => 'orden de compra',
            'supplier_id' => 'proveedor',
            'billing_kind' => 'tipo de orden de pago',
            'support_document_kind' => 'comprobante',
            'supplier_invoice_id' => 'factura',
            'remito_id' => 'remito',
            'currency_code' => 'moneda',
            'total_amount' => 'monto total',
            'date' => 'fecha',
            'payment_date' => 'fecha de pago',
            'payment_method' => 'forma de pago',
            'bank' => 'banco',
            'observations' => 'observaciones',
            'payment_number' => 'número de orden de pago',
            'status' => 'estado',
            'authorizing_user_id' => 'usuario autorizador',
            'imputation_account_id' => 'cuenta de imputación',
            'funds_account_id' => 'cuenta de fondos',
        ];
    }

    /**
     * Get the validation messages that apply to the request.
     *
     * @return array
     */
    public function messages()
    {
        return [
            'purchase_order_id.exists' => 'La orden de compra seleccionada no existe.',
            'support_document_kind.required' => 'No se puede generar la orden de pago sin una factura cargada.',
            'support_document_kind.in' => 'No se puede generar la orden de pago sin una factura cargada.',
            'supplier_invoice_id.required' => 'No se puede generar la orden de pago sin una factura cargada.',
            'remito_id.required_if' => 'Debe seleccionar el remito.',
            'total_amount.required' => 'El campo monto total es obligatorio.',
            'total_amount.numeric' => 'El campo monto total debe ser un número.',
            'total_amount.min' => 'El campo monto total debe ser mayor a 0.',
            'date.required' => 'El campo fecha es obligatorio.',
            'date.date' => 'El campo fecha debe ser una fecha válida.',
            'status.required' => 'El campo estado es obligatorio.',
            'status.in' => 'El campo estado debe ser: Pendiente, Ejecutada o Anulada.',
            'authorizing_user_id.required' => 'El campo usuario autorizador es obligatorio.',
            'authorizing_user_id.exists' => 'El usuario autorizador seleccionado no existe.',
            'payment_date.date' => 'La fecha de pago debe ser una fecha válida.',
            'payment_number.required' => 'El número de orden de pago es obligatorio.',
        ];
    }
}
