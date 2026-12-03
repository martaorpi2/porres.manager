<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\AccountingEntry;
use App\Models\AccountingPeriod;
use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Asiento de una factura de proveedor: el debe es la imputación y el haber es Proveedores a pagar.
 */
final class SupplierInvoiceAccounting
{
    public function payablesAccount(): ?AccountingAccount
    {
        $accounts = AccountingAccount::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get();

        $named = $accounts->filter(fn (AccountingAccount $account) => $this->isPayablesName($account->name));
        $leaf = $named->first(fn (AccountingAccount $account) => ! $account->is_grouping);
        if ($leaf) {
            return $leaf;
        }

        $group = $named->first();
        if (! $group) {
            return $accounts->first(function (AccountingAccount $account) {
                if ($account->is_grouping || $account->account_type !== 'pasivo') {
                    return false;
                }
                $name = $this->normalize($account->name);

                return str_contains($name, 'PROVEEDORES') && ! str_contains($name, 'ANTICIPO');
            });
        }

        return app(AccountingChartReport::class)
            ->descendantAccounts($group->code)
            ->filter(fn (AccountingAccount $account) => $account->is_active && ! $account->is_grouping)
            ->sortBy('code')
            ->first();
    }

    public function postedEntry(SupplierInvoice $invoice): ?AccountingEntry
    {
        return $invoice->accountingEntries()
            ->with('lines.account')
            ->where('kind', AccountingEntry::KIND_SUPPLIER_INVOICE)
            ->where('status', AccountingEntry::STATUS_POSTED)
            ->latest('id')
            ->first();
    }

    /**
     * @return list<array{accounting_account_id: int|string, debit: string, credit: string, label: string}>
     */
    public function proposedLines(SupplierInvoice $invoice, ?AccountingAccount $payables = null): array
    {
        $payables = $payables ?: $this->payablesAccount();
        $amount = $this->money((float) $invoice->total_amount);
        $imputation = $invoice->accounting_account_id
            ? AccountingAccount::query()->find($invoice->accounting_account_id)
            : null;

        return [
            [
                'accounting_account_id' => $imputation?->id ?? '',
                'debit' => $amount,
                'credit' => '0,00',
                'label' => $imputation?->identifying_label ?: 'Imputación sin elegir',
            ],
            [
                'accounting_account_id' => $payables?->id ?? '',
                'debit' => '0,00',
                'credit' => $amount,
                'label' => $payables?->identifying_label ?: 'Proveedores a pagar',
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
     * @param  list<array<string, mixed>>  $rows
     */
    public function store(SupplierInvoice $invoice, array $rows, bool $edited, ?User $user): AccountingEntry
    {
        $payables = $this->payablesAccount();
        if (! $payables) {
            throw new RuntimeException('No está la cuenta Proveedores a pagar en el plan de cuentas.');
        }

        $date = $invoice->invoice_date?->toDateString() ?: now()->toDateString();
        $periodError = AccountingPeriod::entryDateError($date);
        if ($periodError !== null) {
            throw new RuntimeException($periodError);
        }

        $prepared = AccountingEntryEditor::prepare($rows);
        if ($prepared['error'] !== null) {
            throw new RuntimeException($prepared['error']);
        }

        $this->assertLines($invoice, $payables, $prepared['lines']);

        return DB::transaction(function () use ($invoice, $prepared, $edited, $user, $date) {
            $entry = $invoice->accountingEntries()
                ->where('kind', AccountingEntry::KIND_SUPPLIER_INVOICE)
                ->where('status', AccountingEntry::STATUS_POSTED)
                ->lockForUpdate()
                ->latest('id')
                ->first();

            $description = $this->description($invoice);
            if (! $entry) {
                $entry = $invoice->accountingEntries()->create([
                    'entry_number' => AccountingEntry::nextEntryNumber(),
                    'date' => $date,
                    'kind' => AccountingEntry::KIND_SUPPLIER_INVOICE,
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

    public function description(SupplierInvoice $invoice): string
    {
        $invoice->loadMissing('supplier');
        $supplier = $invoice->supplier?->company_name ?: 'Proveedor';

        return mb_substr('Factura '.$invoice->invoice_number.' — '.$supplier, 0, 255);
    }

    /**
     * @param  list<array{accounting_account_id: int, debit: string, credit: string}>  $lines
     */
    private function assertLines(SupplierInvoice $invoice, AccountingAccount $payables, array $lines): void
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

        $credits = array_values(array_filter($lines, fn (array $line) => $this->cents($line['credit']) > 0));
        if (count($credits) !== 1) {
            throw new RuntimeException('El haber tiene que ser una sola línea en '.$payables->identifying_label.'.');
        }
        $credit = $credits[0];
        if ((int) $credit['accounting_account_id'] !== (int) $payables->id) {
            throw new RuntimeException('El haber tiene que ir a la cuenta '.$payables->identifying_label.'.');
        }
        $invoiceCents = $this->cents((string) $invoice->total_amount);
        if ($this->cents($credit['credit']) !== $invoiceCents) {
            throw new RuntimeException('El haber tiene que ser el monto total de la factura.');
        }

        foreach ($lines as $line) {
            if ($this->cents($line['debit']) > 0 && (int) $line['accounting_account_id'] === (int) $payables->id) {
                throw new RuntimeException('La imputación tiene que ser una cuenta distinta de '.$payables->identifying_label.'.');
            }
        }
    }

    private function isPayablesName(string $name): bool
    {
        $name = $this->normalize($name);

        return $name === 'PROVEEDORES' || str_contains($name, 'PROVEEDORES A PAGAR');
    }

    private function normalize(string $name): string
    {
        $name = mb_strtoupper(trim($name));

        return strtr($name, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        ]);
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
