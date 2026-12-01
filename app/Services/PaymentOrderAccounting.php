<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\AccountingEntry;
use App\Models\AccountingPeriod;
use App\Models\PaymentOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Asiento de una orden de pago: el debe es Proveedores y el haber es el medio de pago.
 */
final class PaymentOrderAccounting
{
    public function payablesAccount(PaymentOrder $order): ?AccountingAccount
    {
        $payables = app(SupplierInvoiceAccounting::class)->payablesAccount();
        if ($payables) {
            return $payables;
        }

        $imputation = $order->imputation_account_id
            ? AccountingAccount::query()->find($order->imputation_account_id)
            : null;

        return $imputation && ! $imputation->is_grouping ? $imputation : null;
    }

    public function postedEntry(PaymentOrder $order): ?AccountingEntry
    {
        return $order->accountingEntries()
            ->with('lines.account')
            ->where('kind', AccountingEntry::KIND_PAYMENT_ORDER)
            ->where('status', AccountingEntry::STATUS_POSTED)
            ->latest('id')
            ->first();
    }

    /**
     * @return list<array{accounting_account_id: int|string, debit: string, credit: string, label: string}>
     */
    public function proposedLines(PaymentOrder $order, ?AccountingAccount $payables = null): array
    {
        $payables = $payables ?: $this->payablesAccount($order);
        $amount = $this->money((float) $order->total_amount);
        $funds = $order->funds_account_id
            ? AccountingAccount::query()->find($order->funds_account_id)
            : null;

        return [
            [
                'accounting_account_id' => $payables?->id ?? '',
                'debit' => $amount,
                'credit' => '0,00',
                'label' => $payables?->identifying_label ?: 'Proveedores',
            ],
            [
                'accounting_account_id' => $funds?->id ?? '',
                'debit' => '0,00',
                'credit' => $amount,
                'label' => $funds?->identifying_label ?: 'Medio de pago',
            ],
        ];
    }

    /**
     * @return list<array{accounting_account_id: int|string, debit: string, credit: string, label: string}>
     */
    public function linesFromEntry(AccountingEntry $entry): array
    {
        $entry->loadMissing('lines.account');

        return $entry->lines->map(function ($line) {
            return [
                'accounting_account_id' => (int) $line->accounting_account_id,
                'debit' => $this->money((float) $line->debit),
                'credit' => $this->money((float) $line->credit),
                'label' => $line->account?->identifying_label ?: 'Cuenta',
            ];
        })->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function present(PaymentOrder $order, bool $useOldInput = true): array
    {
        $order->loadMissing(['supplier', 'fundsAccount', 'imputationAccount', 'supplierInvoice']);
        $payables = $this->payablesAccount($order);
        $entry = $this->postedEntry($order);
        $proposal = $this->proposedLines($order, $payables);
        $keepsSaved = $entry && $entry->manually_adjusted;
        $lines = $keepsSaved ? $this->linesFromEntry($entry) : $proposal;
        $formLines = $useOldInput ? old('lines') : null;
        if (! is_array($formLines)) {
            $formLines = $keepsSaved ? $lines : $proposal;
        }

        $creditLines = [];
        foreach ($formLines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $debit = $this->cents((string) ($line['debit'] ?? 0));
            $credit = $this->cents((string) ($line['credit'] ?? 0));
            if ($debit > 0 && $credit < 1) {
                continue;
            }
            $creditLines[] = $line;
        }
        if ($creditLines === []) {
            $creditLines[] = $proposal[1];
        }

        $media = $this->mediaOptions($creditLines);
        $missingMedia = ($creditLines[0]['accounting_account_id'] ?? '') === '' || ($creditLines[0]['accounting_account_id'] ?? null) === null;
        $date = $order->payment_date?->toDateString() ?: $order->date?->toDateString() ?: now()->toDateString();
        $savedDebit = $entry ? (int) round((float) $entry->lines->sum('debit') * 100) : 0;
        $orderCents = $this->cents((string) $order->total_amount);

        return [
            'order' => $order,
            'payables' => $payables,
            'media' => $media,
            'lines' => $lines,
            'creditLines' => $creditLines,
            'entry' => $entry,
            'showEditor' => $missingMedia || ($useOldInput && (session()->has('errors') || request()->boolean('editar'))),
            'keepsSaved' => $keepsSaved,
            'amountDiffers' => $keepsSaved && $savedDebit !== $orderCents,
            'periodError' => AccountingPeriod::entryDateError($date),
            'description' => $this->description($order),
            'canViewJournal' => backpack_user() instanceof User && backpack_user()->canViewAccounting(),
            'totalLabel' => $this->money((float) $order->total_amount),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function store(PaymentOrder $order, array $rows, bool $edited, ?User $user): AccountingEntry
    {
        $payables = $this->payablesAccount($order);
        if (! $payables) {
            throw new RuntimeException('No está la cuenta Proveedores en el plan de cuentas.');
        }

        $date = $order->payment_date?->toDateString() ?: $order->date?->toDateString() ?: now()->toDateString();
        $periodError = AccountingPeriod::entryDateError($date);
        if ($periodError !== null) {
            throw new RuntimeException($periodError);
        }

        $prepared = AccountingEntryEditor::prepare($rows);
        if ($prepared['error'] !== null) {
            throw new RuntimeException($prepared['error']);
        }

        $this->assertLines($order, $payables, $prepared['lines']);

        return DB::transaction(function () use ($order, $prepared, $edited, $user, $date) {
            $entry = $order->accountingEntries()
                ->where('kind', AccountingEntry::KIND_PAYMENT_ORDER)
                ->where('status', AccountingEntry::STATUS_POSTED)
                ->lockForUpdate()
                ->latest('id')
                ->first();

            $description = $this->description($order);
            if (! $entry) {
                $entry = $order->accountingEntries()->create([
                    'entry_number' => AccountingEntry::nextEntryNumber(),
                    'date' => $date,
                    'kind' => AccountingEntry::KIND_PAYMENT_ORDER,
                    'status' => AccountingEntry::STATUS_POSTED,
                    'description' => $description,
                    'manually_adjusted' => $edited,
                    'created_by_id' => $user?->id,
                ]);
            } else {
                $entry->lines()->delete();
                $entry->update([
                    'date' => $date,
                    'description' => $description,
                    'manually_adjusted' => $edited || $entry->manually_adjusted,
                ]);
            }

            foreach ($prepared['lines'] as $line) {
                $entry->lines()->create([
                    'accounting_account_id' => $line['accounting_account_id'],
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                ]);
            }

            return $entry->load('lines');
        });
    }

    public function description(PaymentOrder $order): string
    {
        $order->loadMissing('supplier');
        $supplier = $order->supplier?->company_name ?: $order->resolvedSupplierName();

        return mb_substr('Orden de pago '.$order->payment_number.' — '.$supplier, 0, 255);
    }

    /**
     * @param  list<array{accounting_account_id: int, debit: string, credit: string}>  $lines
     */
    private function assertLines(PaymentOrder $order, AccountingAccount $payables, array $lines): void
    {
        $ids = array_map(fn (array $line) => (int) $line['accounting_account_id'], $lines);
        $grouping = AccountingAccount::groupingUsedMessage($ids);
        if ($grouping !== null) {
            throw new RuntimeException($grouping);
        }

        $found = AccountingAccount::query()->whereIn('id', array_values(array_unique($ids)))->get()->keyBy('id');
        if ($found->count() !== count(array_unique($ids))) {
            throw new RuntimeException('Hay una cuenta que no existe en el plan.');
        }
        foreach ($ids as $id) {
            if (! $found->get($id)?->is_active) {
                throw new RuntimeException('Hay una cuenta que no está activa.');
            }
        }

        $debits = array_values(array_filter($lines, fn (array $line) => $this->cents($line['debit']) > 0));
        if (count($debits) !== 1) {
            throw new RuntimeException('El debe tiene que ser una sola línea en '.$payables->identifying_label.'.');
        }
        $debit = $debits[0];
        if ((int) $debit['accounting_account_id'] !== (int) $payables->id) {
            throw new RuntimeException('El debe tiene que ir a la cuenta '.$payables->identifying_label.'.');
        }
        $totalCents = $this->cents((string) $order->total_amount);
        if ($this->cents($debit['debit']) !== $totalCents) {
            throw new RuntimeException('El debe tiene que ser el monto de la orden de pago.');
        }

        $credits = array_values(array_filter($lines, fn (array $line) => $this->cents($line['credit']) > 0));
        if ($credits === []) {
            throw new RuntimeException('El haber tiene que indicar el medio de pago.');
        }
        $creditTotal = 0;
        foreach ($credits as $credit) {
            $account = $found->get((int) $credit['accounting_account_id']);
            if ((int) $credit['accounting_account_id'] === (int) $payables->id || ! $this->isPaymentMedium($account)) {
                throw new RuntimeException('El haber tiene que ser el medio de pago: un banco o un fondo fijo.');
            }
            $creditTotal += $this->cents($credit['credit']);
        }
        if ($creditTotal !== $totalCents) {
            throw new RuntimeException('El haber tiene que sumar el monto de la orden de pago.');
        }
    }

    private function isPaymentMedium(?AccountingAccount $account): bool
    {
        return $account && (AccountingAccount::isBankAccount($account) || AccountingAccount::isPettyCashAccount($account));
    }

    /**
     * @param  list<array<string, mixed>>  $creditLines
     * @return array<int, string>
     */
    private function mediaOptions(array $creditLines): array
    {
        $options = AccountingAccount::bankOptions() + AccountingAccount::pettyCashOptions();
        foreach ($creditLines as $line) {
            $id = (int) ($line['accounting_account_id'] ?? 0);
            if ($id > 0 && ! array_key_exists($id, $options)) {
                $extra = AccountingAccount::query()->whereKey($id)->where('is_grouping', false)->first();
                if ($extra && $this->isPaymentMedium($extra)) {
                    $options[$extra->id] = $extra->identifying_label;
                }
            }
        }

        return $options;
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, ',', '.');
    }

    private function cents(string $amount): int
    {
        $value = trim(str_replace(' ', '', $amount));
        if ($value === '') {
            return 0;
        }
        if (str_contains($value, ',') && str_contains($value, '.')) {
            $value = str_replace('.', '', $value);
        }
        $value = str_replace(',', '.', $value);

        return (int) round(((float) $value) * 100);
    }
}
