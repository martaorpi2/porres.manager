<?php

namespace App\Models;

use Backpack\CRUD\app\Models\Traits\CrudTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AccountingEntry extends Model
{
    use CrudTrait;

    public const KIND_OUTFLOW = 'outflow';

    public const KIND_REVERSAL = 'reversal';

    public const KIND_QUOTA_ACCRUAL = 'quota_accrual';

    public const KIND_QUOTA_GRANT = 'quota_grant';

    public const KIND_QUOTA_COLLECTION = 'quota_collection';

    public const KIND_QUOTA_PLAN = 'quota_plan';

    public const KIND_QUOTA_PLAN_COLLECTION = 'quota_plan_collection';

    public const KIND_QUOTA_MP_SETTLEMENT = 'quota_mp_settlement';

    public const KIND_QUOTA_NX_SETTLEMENT = 'quota_nx_settlement';

    public const KIND_QUOTA_SOL_SETTLEMENT = 'quota_sol_settlement';

    public const KIND_QUOTA_QR_SETTLEMENT = 'quota_qr_settlement';

    public const KIND_PAYROLL_ACCRUAL = 'payroll_accrual';

    public const KIND_PAYROLL_PAYMENT = 'payroll_payment';

    public const KIND_BANK_EXPENSE = 'bank_expense';

    public const KIND_MANUAL = 'manual';

    public const KIND_SUPPLIER_INVOICE = 'supplier_invoice';

    public const KIND_PAYMENT_ORDER = 'payment_order';

    public const STATUS_POSTED = 'posted';

    public const STATUS_REVERSED = 'reversed';

    /**
     * Asientos que arma el libro a partir de ePorres.
     * La factura de proveedor y la orden de pago entran como asiento propio.
     *
     * @return list<string>
     */
    public static function quotaKinds(): array
    {
        return [
            self::KIND_QUOTA_ACCRUAL,
            self::KIND_QUOTA_GRANT,
            self::KIND_QUOTA_COLLECTION,
            self::KIND_QUOTA_PLAN,
            self::KIND_QUOTA_PLAN_COLLECTION,
            self::KIND_QUOTA_MP_SETTLEMENT,
            self::KIND_QUOTA_NX_SETTLEMENT,
            self::KIND_QUOTA_SOL_SETTLEMENT,
            self::KIND_QUOTA_QR_SETTLEMENT,
        ];
    }

    /**
     * Asientos que se listan en el libro diario y entran en sumas y saldos.
     *
     * @return list<string>
     */
    public static function bookKinds(): array
    {
        return array_merge(self::quotaKinds(), [self::KIND_MANUAL, self::KIND_SUPPLIER_INVOICE, self::KIND_PAYMENT_ORDER]);
    }

    /**
     * Contrapartida de la cobranza, tomada de la fecha de acreditación del archivo.
     *
     * @return list<string>
     */
    public static function accreditationKinds(): array
    {
        return [
            self::KIND_QUOTA_MP_SETTLEMENT,
            self::KIND_QUOTA_NX_SETTLEMENT,
            self::KIND_QUOTA_SOL_SETTLEMENT,
            self::KIND_QUOTA_QR_SETTLEMENT,
        ];
    }

    public function showsCollectionCoupons(): bool
    {
        return in_array($this->kind, array_merge(
            [self::KIND_QUOTA_COLLECTION, self::KIND_QUOTA_PLAN_COLLECTION],
            self::accreditationKinds(),
        ), true);
    }

    public function showsPaymentPlans(): bool
    {
        return in_array($this->kind, array_merge(
            [self::KIND_QUOTA_PLAN, self::KIND_QUOTA_PLAN_COLLECTION],
            self::accreditationKinds(),
        ), true);
    }

    protected $table = 'accounting_entries';

    protected $guarded = ['id'];

    protected $casts = [
        'date' => 'date',
        'manually_adjusted' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $entry): void {
            if ($entry->exists && ! $entry->isDirty('date')) {
                return;
            }

            $raw = $entry->getAttributes()['date'] ?? null;
            if ($raw === null || $raw === '') {
                return;
            }

            $message = AccountingPeriod::entryDateError(Carbon::parse($raw)->toDateString());
            if ($message !== null) {
                throw new RuntimeException($message);
            }
        });
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(AccountingEntryLine::class)->orderBy('id');
    }

    public function batch(): HasOne
    {
        return $this->hasOne(QuotaAccountingBatch::class, 'accounting_entry_id');
    }

    public function relatedEntries(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'accounting_entry_links', 'accounting_entry_id', 'related_entry_id')
            ->withPivot('automatic')
            ->withTimestamps()
            ->orderBy('accounting_entries.date')
            ->orderBy('accounting_entries.id');
    }

    public function citingEntries(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'accounting_entry_links', 'related_entry_id', 'accounting_entry_id')
            ->withTimestamps()
            ->orderBy('accounting_entries.date')
            ->orderBy('accounting_entries.id');
    }

    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_entry_id');
    }

    public function relationLabel(): string
    {
        $date = $this->date?->format('d/m/Y') ?? '';

        return trim($this->entry_number.' · '.$date.' · '.$this->kind_label.' · '.$this->description, ' ·');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function getKindLabelAttribute(): string
    {
        return match ($this->kind) {
            self::KIND_QUOTA_ACCRUAL => 'Devengamiento de cuotas',
            self::KIND_QUOTA_GRANT => 'Becas otorgadas',
            self::KIND_QUOTA_COLLECTION => 'Cobranza de cuotas',
            self::KIND_QUOTA_PLAN => 'Alta de plan de pago',
            self::KIND_QUOTA_PLAN_COLLECTION => 'Cobranza de plan de pago',
            self::KIND_QUOTA_MP_SETTLEMENT => 'Acreditación Mercado Pago',
            self::KIND_QUOTA_NX_SETTLEMENT => 'Acreditación Naranja X',
            self::KIND_QUOTA_SOL_SETTLEMENT => 'Acreditación Sol Pago',
            self::KIND_QUOTA_QR_SETTLEMENT => 'Acreditación QR',
            self::KIND_PAYROLL_ACCRUAL => 'Devengamiento de Sueldos',
            self::KIND_PAYROLL_PAYMENT => 'Pago de Sueldos',
            self::KIND_BANK_EXPENSE => 'Gastos Bancarios',
            self::KIND_MANUAL => 'Asiento manual',
            self::KIND_SUPPLIER_INVOICE => 'Factura de proveedor',
            self::KIND_PAYMENT_ORDER => 'Orden de pago',
            self::KIND_OUTFLOW => 'Egreso',
            self::KIND_REVERSAL => 'Reverso',
            default => (string) $this->kind,
        };
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            self::STATUS_POSTED => 'Registrado',
            self::STATUS_REVERSED => 'Revertido',
            default => (string) $this->status,
        };
    }

    public static function nextEntryNumber(): string
    {
        $year = date('Y');
        $prefix = "AS-{$year}-";

        $last = self::query()
            ->where('entry_number', 'like', $prefix.'%')
            ->orderByRaw('CAST(SUBSTRING_INDEX(entry_number, "-", -1) AS UNSIGNED) DESC')
            ->lockForUpdate()
            ->first();

        $nextSeq = 1;
        if ($last && preg_match('/^AS-\d{4}-(\d+)$/', $last->entry_number, $m)) {
            $nextSeq = (int) $m[1] + 1;
        }

        return $prefix.str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
    }
}
