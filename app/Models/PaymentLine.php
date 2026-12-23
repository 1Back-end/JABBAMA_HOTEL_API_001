<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class PaymentLine extends Model
{
    use SoftDeletes,HasUuids,HasFactory;

    protected $table = 'payment_lines';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'payment_uuid',
        'payable_type',
        'payable_uuid',
        'amount',
        'regulation_method_uuid',
        'payment_regulation_uuid',
        'phone_number',
        'reference',
        'detail',
        'created_by',
        'updated_by',
        'created_at',
        'updated_at',
        'slug',
        'type'
    ];

    protected static function boot()
    {
        parent::boot();

        static::created(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }
        });

        static::updated(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $model->getChanges();
            unset($changes['updated_at'], $changes['updated_by']);

            if (empty($changes)) {
                return;
            }

            $actorId = $model->updated_by ?? auth()->id();
            $description = $model->lineActivityDescription('update');

            $model->recordActivity($description, $actorId);
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $actorId = $model->updated_by ?? auth()->id();
            $mode = $model->isForceDeleting() ? 'force_delete' : 'delete';
            $description = $model->lineActivityDescription($mode);

            $model->recordActivity($description, $actorId);
        });
    }

    protected function lineActivityDescription(string $action): string
    {
        [$kind, $label] = $this->resolveLineTarget();

        return match ($action) {
            'update' => "Annulation de l'encaissement {$kind} « {$label} »",
            'force_delete' => "Suppression définitive {$kind} « {$label} »",
            default => "Suppression {$kind} « {$label} »",
        };
    }

    /**
     * @return array{0: string, 1: string} [article + type, nom affiché]
     */
    protected function resolveLineTarget(): array
    {
        if ($this->payable_type === OrderRestaurantDrink::class) {
            $drink = $this->drink;
            $name = $drink ? $this->resolveDrinkDisplayName($drink) : 'Boisson';

            return ['de la boisson', $name];
        }

        if ($this->payable_type === OrderMenuRestaurantItem::class) {
            $name = $this->item?->menu?->name ?? $this->detail ?? 'Plat';

            return ['du plat', $name];
        }

        if ($this->payable_type === RoomService::class) {
            $name = $this->roomService?->name ?? $this->detail ?? 'Service chambre';

            return ['du service chambre', $name];
        }

        $fallback = $this->reference ?: ($this->detail ?: "Ligne #{$this->uuid}");

        return ['de la ligne', $fallback];
    }

    protected function resolveDrinkDisplayName(OrderRestaurantDrink $drink): string
    {
        if (! empty($drink->product?->name)) {
            return $drink->product->name;
        }

        $configDisplayName = $drink->drinkConfig?->display_name;
        if (! empty($configDisplayName) && $configDisplayName !== '') {
            return $configDisplayName;
        }

        return $drink->attributes['drink_name'] ?? $drink->drink_name ?? 'Boisson';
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


    public function payment()
    {
        return $this->belongsTo(Payment::class, 'payment_uuid', 'uuid');
    }

    public function method()
    {
        return $this->belongsTo(
            RegulationMethod::class,
            'regulation_method_uuid',
            'uuid'
        );
    }


    public function payable()
    {
        return $this->morphTo(null, 'payable_type', 'payable_uuid');
    }

    public function item()
    {
        return $this->belongsTo(
            OrderMenuRestaurantItem::class,
            'payable_uuid',
            'uuid'
        );
    }

    public function drink()
    {
        return $this->belongsTo(
            OrderRestaurantDrink::class,
            'payable_uuid',
            'uuid'
        );
    }

    public function roomService()
    {
        return $this->belongsTo(
            RoomService::class,
            'payable_uuid',
            'uuid'
        );
    }

    public function payment_regulation()
    {
        return $this->belongsTo(PaymentRegulation::class, 'payment_regulation_uuid', 'uuid');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
