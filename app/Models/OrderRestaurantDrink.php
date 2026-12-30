<?php

namespace App\Models;

use App\Enums\MenuOrderStatus;
use App\Enums\OrderMenuRestaurantItemStatus;
use App\Enums\PaymentOrderItemStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class OrderRestaurantDrink extends Model
{
    use HasFactory, SoftDeletes,HasFactory,HasUuids;

    protected $table = 'order_restaurannts_drinks';
    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $syncingModule = false;
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'order_menu_restaurant_uuid',
        'drink_restaurant_uuid',
        'quantity',
        'unit_price',
        'total_price',
        'status',
        'regulation_status',
        'created_by',
        'updated_by',
        'quantity_delivered',
        'quantity_exactly',
        'has_been_validated',
        'quantity_final_used',
        'rejected_by',
        'rejected_at',
        'is_rejected',
        'reason',
        'is_new_items',
        'is_last_items',
        'make_in_preparation_at',
        'is_defective',
        'reason_of_defective',
        'defective_by',
        'defective_at',
        'is_restored',
        'reason_of_restoration',
        'restorated_by',
        'restorated_at',
        'cancel_for_new_update_at',
        'reason_of_cancel_for_new_update',
        'is_reason_of_cancel_for_new_update',
        'cancel_for_new_update_by',
        'is_reason_of_rejected_after_validation',
        'reason_of_rejected_after_validation',
        'rejected_after_validation_by',
        'rejected_after_validation_at',
        'price_for_room_service',
        'is_room_service',
        'snapshot_additional_cost',
        'snapshot_composition_cost',
        'snapshot_complements_cost',
        'module',
        'quantity_in_defective',
        'is_deleted_for_defective'
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price' => 'integer',
        'total_price' => 'integer',
        'is_last_items' => 'boolean',
        'is_new_items' => 'boolean',
        'module' => 'array',
    ];

    protected $appends = ['status_label','total_reserved_quantity','status_payment_label','display_name'];
    public function getStatusLabelAttribute(): string
    {
        return OrderMenuRestaurantItemStatus::safeLabel($this->status);
    }
    public function getStatusPaymentLabelAttribute(): string
    {
        return PaymentOrderItemStatus::safeLabel($this->regulation_status);
    }

    public function getTotalReservedQuantityAttribute(): array
    {
        return ['total' => (int) $this->virtuals()->whereNull('deleted_at')->sum('quantity_reserved'),
            'status' => 'pending'
        ];
    }

    public function getDisplayNameAttribute(): string
    {
        if ($this->product?->name) {
            return $this->product->name;
        }

        $configDisplayName = $this->drinkConfig?->display_name;
        if ($configDisplayName && $configDisplayName !== 'Boisson') {
            return $configDisplayName;
        }

        return $this->attributes['drink_name'] ?? 'Boisson';
    }


    protected static function boot()
    {
        parent::boot();

        static::addGlobalScope(new \App\Models\Scopes\ActiveModuleScope());

        static::saving(function (self $model): void {
            unset($model->total_price);

            if (static::$syncingModule) {
                return;
            }

            static::$syncingModule = true;

            try {
                app(\App\Services\ModuleLicenseService::class)
                    ->applyToModel($model, 'module');
            } finally {
                static::$syncingModule = false;
            }
        });

        static::updated(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            if (! $model->wasChanged('status')) {
                return;
            }

            $actorId = $model->updated_by ?? auth()->id();
            $drinkName = $model->drinkLabel();
            $orderContext = $model->orderContext();
            $status = (string) $model->status;

            $reason = match ($status) {
                OrderMenuRestaurantItemStatus::REJECTED->value,
                OrderMenuRestaurantItemStatus::NEW_REJECTED->value => $model->reason,
                OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value => $model->reason_of_cancel_for_new_update,
                OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value => $model->reason_of_rejected_after_validation,
                OrderMenuRestaurantItemStatus::DEFECTIVE->value => $model->reason_of_defective,
                default => null,
            };
            $suffix = $reason ? " (motif : {$reason})" : '';

            $description = match ($status) {
                OrderMenuRestaurantItemStatus::IN_PREPARATION->value => "Mise en préparation de la boisson « {$drinkName} »{$orderContext}",
                OrderMenuRestaurantItemStatus::PARTIAL_COMPLETED->value => "Boisson « {$drinkName} » servie partiellement{$orderContext}",
                OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value => "Mise en prêt de la « {$drinkName} » {$orderContext}",
                OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value => "Service partiel de la boisson « {$drinkName} »{$orderContext}",
                OrderMenuRestaurantItemStatus::DELIVERED->value => "Mise en servi de la boisson « {$drinkName} »{$orderContext}",
                OrderMenuRestaurantItemStatus::DELIVERED_IN_PREPARATION->value => "Boisson « {$drinkName} » servie (en préparation){$orderContext}",
                OrderMenuRestaurantItemStatus::NOT_DELIVERED->value => "Boisson « {$drinkName} » non servie{$orderContext}",
                OrderMenuRestaurantItemStatus::TRANSFERRED->value => "Transfert de la boisson « {$drinkName} »{$orderContext}",
                OrderMenuRestaurantItemStatus::REJECTED->value,
                OrderMenuRestaurantItemStatus::NEW_REJECTED->value => "Rejet de la boisson « {$drinkName} »{$orderContext}{$suffix}",
                OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value => "Rejet du prêt de la boisson « {$drinkName} »{$orderContext}{$suffix}",
                OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value => "Rejet du servi de la boisson « {$drinkName} »{$orderContext}{$suffix}",
                OrderMenuRestaurantItemStatus::DEFECTIVE->value => "Mise en défectueux de la boisson « {$drinkName} »{$orderContext}{$suffix}",
                OrderMenuRestaurantItemStatus::FACTURATE->value => "Facturation de la boisson « {$drinkName} »{$orderContext}",
                default => "Changement de statut de la boisson « {$drinkName} »{$orderContext} (" .
                    OrderMenuRestaurantItemStatus::safeLabel($model->getOriginal('status')) .
                    ' → ' .
                    OrderMenuRestaurantItemStatus::safeLabel($status) . ')',
            };

            $model->recordActivity($description, $actorId);
        });
        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $drinkName = $model->drinkLabel();
            $orderContext = $model->orderContext();

            $description = $model->isForceDeleting()
                ? "Suppression définitive de la boisson « {$drinkName} »{$orderContext}"
                : "Suppression de la boisson « {$drinkName} »{$orderContext}";

            $model->recordActivity($description, $model->updated_by ?? auth()->id());
        });
    }

    protected function drinkLabel(): string
    {
        $label = $this->drinkConfig?->display_name
            ?? $this->display_name;

        return $label;
    }

    protected function orderContext(): string
    {
        $orderCode = $this->order?->code
            ?? ($this->order_menu_restaurant_uuid
                ? OrderMenuRestaurant::where('uuid', $this->order_menu_restaurant_uuid)->value('code')
                : null);

        return $orderCode ? " de la commande « {$orderCode} »" : '';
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

    public function order()
    {
        return $this->belongsTo(OrderMenuRestaurant::class, 'order_menu_restaurant_uuid', 'uuid');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by', 'id');
    }
    public function rejector()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function statuses()
    {
        return $this->hasMany(OrderMenuItemStatusForDrink::class, 'order_restaurant_drink_uuid', 'uuid');
    }

    public function virtuals()
    {
        return $this->hasMany(VirtualOrderMenuRestaurant::class, 'item_uuid', 'uuid');
    }
    public function drinkConfig()
    {
        return $this->belongsTo(
            RestaurantDrinkConfiguration::class,
            'drink_restaurant_uuid',
            'uuid'
        )->withDefault([
            'drink_name' => 'Non défini',
        ]);
    }

    public function defectiveByUser()
    {
        return $this->belongsTo(User::class, 'defective_by');
    }

    public function restoredByUser()
    {
        return $this->belongsTo(User::class, 'restorated_by');
    }
    public function cancelForNewUpdateBy()
    {
        return $this->belongsTo(User::class, 'cancel_for_new_update_by');
    }
    public function rejectedAfterValidationByUser()
    {
        return $this->belongsTo(User::class, 'rejected_after_validation_by');
    }


    public function lastStatus()
    {
        return $this->hasOne(LastStatusDrinksMenusRestaurant::class, 'order_restaurant_drink_uuid', 'uuid');
    }
    public function defectives()
    {
        return $this->hasMany(OrderMenuRestaurantDefectiveDrink::class, 'order_restaurant_drink_uuid', 'uuid');
    }
    public function statistics()
    {
        return $this->hasMany(StatisticsOrderStatusDrink::class, 'order_restaurant_drink_uuid', 'uuid');
    }
    public function paymentLines()
    {
        return $this->hasMany(
            PaymentLine::class,
            'payable_uuid',
            'uuid'
        )->where('payable_type', self::class);
    }
    public function defectiveDrinks(): HasMany
    {
        return $this->hasMany(
            OrderMenuRestaurantDefectiveDrink::class,
            'order_menu_restaurant_drink_uuid',
            'uuid'
        );
    }
}
