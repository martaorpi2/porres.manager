<?php

namespace App\Models;

use App\Services\AccountingChartReport;
use Backpack\CRUD\app\Models\Traits\CrudTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AccountingAccount extends Model
{
    use CrudTrait;
    use HasFactory;

    protected $table = 'accounting_accounts';

    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
        'is_grouping' => 'boolean',
    ];

    public function suppliers()
    {
        return $this->hasMany(Supplier::class);
    }

    public function invoices()
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    public function internalVouchers()
    {
        return $this->hasMany(InternalVoucher::class);
    }

    public function imputationPaymentOrders()
    {
        return $this->hasMany(PaymentOrder::class, 'imputation_account_id');
    }

    public function fundsPaymentOrders()
    {
        return $this->hasMany(PaymentOrder::class, 'funds_account_id');
    }

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return [
            'activo' => 'Activo (caja, banco, bienes de uso)',
            'pasivo' => 'Pasivo',
            'patrimonio' => 'Patrimonio neto',
            'ingreso' => 'Ingreso',
            'gasto' => 'Gasto',
            'egreso' => 'Egreso',
        ];
    }

    public static function defaultBalanceNature(?string $accountType): ?string
    {
        return match ($accountType) {
            'activo', 'gasto', 'egreso' => 'deudor',
            'pasivo', 'patrimonio', 'ingreso' => 'acreedor',
            default => null,
        };
    }

    /**
     * Lado en el que se carga la cuenta por defecto: el de su saldo.
     */
    public function entrySide(): ?string
    {
        $nature = $this->balance_nature ?: self::defaultBalanceNature($this->account_type);

        return match ($nature) {
            'deudor' => 'debit',
            'acreedor' => 'credit',
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function balanceNatureByType(): array
    {
        $map = [];
        foreach (array_keys(self::typeOptions()) as $type) {
            $nature = self::defaultBalanceNature($type);
            if ($nature !== null) {
                $map[$type] = $nature;
            }
        }

        return $map;
    }

    /**
     * @return array<string, string>
     */
    public static function balanceNatureOptions(): array
    {
        return [
            'deudor' => 'Deudor',
            'acreedor' => 'Acreedor',
        ];
    }

    public function getBalanceNatureLabelAttribute(): string
    {
        $options = self::balanceNatureOptions();

        return $options[$this->balance_nature] ?? '';
    }

    public function getTypeLabelAttribute(): string
    {
        $types = self::typeOptions();

        return $types[$this->account_type] ?? ($this->account_type ?: '—');
    }

    public static function chartIsLoaded(): bool
    {
        return static::query()->where('is_active', true)->where('is_grouping', false)->exists();
    }

    /**
     * @param  list<int>  $ids
     */
    public static function groupingUsedMessage(array $ids): ?string
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return null;
        }

        $labels = static::query()
            ->whereIn('id', $ids)
            ->where('is_grouping', true)
            ->orderBy('code')
            ->get()
            ->map(fn (self $account) => $account->identifying_label)
            ->all();

        if ($labels === []) {
            return null;
        }

        $subject = count($labels) === 1
            ? $labels[0].' es un rubro o subrubro'
            : implode(', ', $labels).' son rubros o subrubros';

        return $subject.'. El asiento solo puede usar cuentas.';
    }

    /**
     * @return array<int, string>
     */
    public static function optionsForSelect(?int $includeId = null): array
    {
        return static::query()
            ->where(function ($query) use ($includeId) {
                $query->where('is_active', true)->where('is_grouping', false);
                if ($includeId) {
                    $query->orWhere(function ($inner) use ($includeId) {
                        $inner->whereKey($includeId)->where('is_grouping', false);
                    });
                }
            })
            ->orderBy('code')
            ->get()
            ->mapWithKeys(function (self $account) {
                return [$account->id => $account->identifying_label];
            })
            ->all();
    }

    public function getIdentifyingLabelAttribute(): string
    {
        $code = trim((string) $this->code);
        $name = trim((string) $this->name);

        if ($code === '') {
            return $name;
        }

        if ($name === '') {
            return $code;
        }

        return $code.' - '.$name;
    }

    /**
     * Cuentas de banco del plan: cuelgan de Bancos o se llaman banco, sin deudas ni anticipos.
     *
     * @return array<int, string>
     */
    public static function bankOptions(?int $includeId = null): array
    {
        $ids = app(AccountingChartReport::class)
            ->descendantAccounts('11102000')
            ->filter(fn (self $account) => self::isBankAccount($account))
            ->pluck('id')
            ->all();

        $named = static::query()
            ->where('is_active', true)
            ->where('is_grouping', false)
            ->orderBy('code')
            ->get()
            ->filter(fn (self $account) => self::isBankAccount($account))
            ->pluck('id')
            ->all();

        $ids = array_values(array_unique(array_map('intval', array_merge($ids, $named))));
        if ($includeId && ! in_array($includeId, $ids, true)) {
            $ids[] = $includeId;
        }
        if ($ids === []) {
            return [];
        }

        return static::query()
            ->whereIn('id', $ids)
            ->where('is_grouping', false)
            ->orderBy('code')
            ->get()
            ->mapWithKeys(fn (self $account) => [$account->id => $account->identifying_label])
            ->all();
    }

    public static function defaultBankAccountId(): ?int
    {
        foreach (static::bankOptions() as $id => $label) {
            if (str_contains(self::fold((string) $label), 'SANTANDER')) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public static function pettyCashOptions(?int $includeId = null): array
    {
        $ids = static::query()
            ->where('is_active', true)
            ->where('is_grouping', false)
            ->orderBy('code')
            ->get()
            ->filter(fn (self $account) => self::isPettyCashAccount($account))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($includeId && ! in_array($includeId, $ids, true)) {
            $ids[] = $includeId;
        }
        if ($ids === []) {
            return [];
        }

        return static::query()
            ->whereIn('id', $ids)
            ->where('is_grouping', false)
            ->orderBy('code')
            ->get()
            ->mapWithKeys(fn (self $account) => [$account->id => $account->identifying_label])
            ->all();
    }

    public static function defaultPettyCashAccountId(): ?int
    {
        foreach (static::pettyCashOptions() as $id => $label) {
            $name = self::fold((string) $label);
            if (str_contains($name, 'FONDO FIJO') && str_contains($name, 'ADMIN')) {
                return (int) $id;
            }
        }

        return null;
    }

    public static function isPettyCashAccount(?self $account): bool
    {
        if (! $account || ! $account->is_active || $account->is_grouping) {
            return false;
        }

        return in_array(self::pettyCashKind($account->name), ['compras', 'admin'], true);
    }

    public static function pettyCashKind(?string $name): ?string
    {
        $folded = self::fold((string) $name);
        if (! str_contains($folded, 'FONDO FIJO')) {
            return null;
        }
        if (str_contains($folded, 'COMPRA')) {
            return 'compras';
        }
        if (str_contains($folded, 'ADMIN')) {
            return 'admin';
        }

        return 'other';
    }

    public static function pettyCashNameError(?string $name, ?int $ignoreId = null): ?string
    {
        $kind = self::pettyCashKind($name);
        if ($kind === null) {
            return null;
        }
        if ($kind === 'other') {
            return 'Solo se permiten los fondos fijos de Compras y de Administración.';
        }

        $duplicate = static::query()
            ->where('is_grouping', false)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->get()
            ->first(fn (self $account) => self::pettyCashKind($account->name) === $kind);

        if ($duplicate) {
            return $kind === 'compras'
                ? 'Ya existe el fondo fijo de Compras.'
                : 'Ya existe el fondo fijo de Administración.';
        }

        return null;
    }

    public static function isBankAccount(self $account): bool
    {
        if (! $account->is_active || $account->is_grouping) {
            return false;
        }

        $name = self::fold($account->name);
        if (! str_contains($name, 'BANCO')) {
            return false;
        }

        foreach (['DESCUBIERTO', 'PRESTAMO', 'ANTICIPO', 'TARJETA'] as $excluded) {
            if (str_contains($name, $excluded)) {
                return false;
            }
        }

        return true;
    }

    private static function fold(string $name): string
    {
        $name = mb_strtoupper(trim($name));

        return strtr($name, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        ]);
    }
}
