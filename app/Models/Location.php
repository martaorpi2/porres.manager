<?php

namespace App\Models;

use Backpack\CRUD\app\Models\Traits\CrudTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Location extends Model
{
    use CrudTrait;
    use HasFactory;

    public const WAREHOUSE_GENERAL = 'Insumos Generales';

    public const WAREHOUSE_HEALTH = 'Insumos de Salud';

    public const WAREHOUSE_IT = 'Informática';

    protected $fillable = [
        'name',
        'description',
    ];

    /**
     * @return list<string>
     */
    public static function warehouseNames(): array
    {
        return [
            self::WAREHOUSE_GENERAL,
            self::WAREHOUSE_HEALTH,
            self::WAREHOUSE_IT,
        ];
    }

    public static function warehouses()
    {
        return static::query()
            ->whereIn('name', self::warehouseNames())
            ->orderBy('name')
            ->get();
    }

    public static function locationNameForArea(?string $areaName): string
    {
        return match ($areaName) {
            'Salud', 'Insumos de Salud' => self::WAREHOUSE_HEALTH,
            'Informática' => self::WAREHOUSE_IT,
            default => self::WAREHOUSE_GENERAL,
        };
    }

    public static function locationForArea(?string $areaName): ?self
    {
        return static::query()->where('name', self::locationNameForArea($areaName))->first()
            ?? static::query()->where('name', self::WAREHOUSE_GENERAL)->first();
    }

    /**
     * Get the stock levels for the location.
     */
    public function stockLevels()
    {
        return $this->hasMany(StockLevel::class);
    }

    /**
     * Get the inventory movements for the location.
     */
    public function inventoryMovements()
    {
        return $this->hasMany(InventoryMovement::class);
    }
}
