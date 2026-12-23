<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Warehouse extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'ref',
        'name',
        'stock_type',
        'address',
        'is_active',
        'created_by',
        'updated_by',
        'total_stock',
        'is_primary',
        'is_used_for_restaurant',
        'is_bar_warehouse',
        'is_used_for_drinks_transformation',
        'is_used_for_stock_flow'
    ];

    protected $appends = ['total_stock'];



    protected static function boot()
    {
        parent::boot();

        static::creating(function ($warehouse) {
            $warehouse->ref = self::generateRef();
        });
        static::created(function (self $warehouse): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $warehouse->warehouseLabel();
            $actorId = $warehouse->created_by ?? auth()->id();

            $warehouse->recordActivity("Ajout de l'entrepôt « {$label} »", $actorId);
        });

        static::updated(function (self $warehouse): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $warehouse->getChanges();
            unset($changes['updated_at'], $changes['updated_by']);

            if (empty($changes)) {
                return;
            }

            $label = $warehouse->warehouseLabel();
            $actorId = $warehouse->updated_by ?? auth()->id();

            if (array_key_exists('is_active', $changes)) {
                $action = $warehouse->is_active ? 'Activation' : 'Désactivation';
                $warehouse->recordActivity("{$action} de l'entrepôt « {$label} »", $actorId);
                return;
            }

            $warehouse->recordActivity("Modification de l'entrepôt « {$label} »", $actorId);
        });

        static::deleted(function (self $warehouse): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $warehouse->warehouseLabel();
            $actorId = $warehouse->updated_by ?? auth()->id();

            $description = $warehouse->isForceDeleting()
                ? "Suppression définitive de l'entrepôt « {$label} »"
                : "Suppression de l'entrepôt « {$label} »";

            $warehouse->recordActivity($description, $actorId);
        });
    }
    protected function warehouseLabel(): string
    {
        $name = $this->name ?: 'Entrepôt';

        return $this->ref ? "{$name} [{$this->ref}]" : $name;
    }

    protected function runWithoutAutoLog(callable $callback): void
    {
        static::$loggingActivity = true;

        try {
            $callback();
        } finally {
            static::$loggingActivity = false;
        }
    }

    protected function recordActivity(string $description, int|string|null $userId = null): void
    {
        $this->runWithoutAutoLog(function () use ($description, $userId): void {
            ActivityLogSystem::record(
                description: $description,
                userId: $userId
            );
        });
    }

    public static function generateRef(): string
    {
        $last = self::withTrashed()->orderBy('created_at', 'desc')->first();

        if ($last && preg_match('/(\d{4})$/', $last->ref, $matches)) {
            $number = (int)$matches[1] + 1;
        } else {
            $number = 1;
        }

        return '#' . date('Ymd') . str_pad($number, 4, '0', STR_PAD_LEFT);
    }

    /** Relations **/

    // Créateur
    public function creator() {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater() {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function managers()
    {
        return $this->belongsToMany(
            User::class,
            'warehouse_managers',
            'warehouse_uuid',
            'user_id'
        )
            ->using(WarehouseManager::class)
            ->withPivot(['uuid', 'created_by', 'updated_by', 'deleted_at'])
            ->withTimestamps()
            ->whereNull('warehouse_managers.deleted_at');
    }

    public function natures()
    {
        return $this->belongsToMany(
            NatureEntrepot::class,
            'nature_warehouse',
            'warehouse_uuid',
            'nature_uuid'
        )
            ->withPivot(['is_active', 'created_by', 'updated_by'])
            ->withTimestamps()
            ->using(NatureWarehouse::class);
    }
    public function orders()
    {
        return $this->hasMany(PurchaseOrder::class, 'warehouse_from', 'uuid');
    }
    public function products()
    {
        return $this->belongsToMany(
            Product::class,
            'produit_point',
            'point_uuid',
            'produit_uuid'
        )
            ->withPivot('uuid', 'quantity', 'is_active')
            ->withTimestamps()
            ->using(ProductPoint::class);
    }
    public function getTotalStockAttribute()
    {
        return $this->products()
            ->where('produit_point.is_active', true)
            ->sum('produit_point.quantity');
    }



}
