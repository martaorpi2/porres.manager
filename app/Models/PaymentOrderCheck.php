<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentOrderCheck extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'payment_date' => 'date',
        'amount' => 'decimal:2',
    ];

    public function paymentOrder(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class);
    }

    /**
     * @return list<array{number: string, payment_date: string, amount: string}>
     */
    public static function rowsFromInput(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $rows = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $number = trim((string) ($row['number'] ?? ''));
            $date = trim((string) ($row['payment_date'] ?? ''));
            $amount = str_replace(',', '.', trim((string) ($row['amount'] ?? '')));
            if ($number === '' && $date === '' && ($amount === '' || (float) $amount === 0.0)) {
                continue;
            }
            $rows[] = [
                'number' => $number,
                'payment_date' => $date,
                'amount' => $amount,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array{number: string, payment_date: string, amount: string}>  $rows
     */
    public static function coverageError(array $rows, float $total): ?string
    {
        if ($rows === []) {
            return 'Cargá todos los cheques. Los importes tienen que sumar el monto de la orden de pago.';
        }

        $sum = 0.0;
        foreach ($rows as $row) {
            if ($row['number'] === '' || $row['payment_date'] === '' || (float) $row['amount'] <= 0) {
                return 'Cada cheque tiene que tener número, fecha de pago e importe.';
            }
            $sum += (float) $row['amount'];
        }

        if (abs(round($sum, 2) - round($total, 2)) > 0.01) {
            return 'Cargá todos los cheques. Los importes tienen que sumar el monto de la orden de pago ($'.number_format($total, 2, ',', '.').').';
        }

        return null;
    }
}
