<?php

namespace App\Models;

use App\Enums\ConsumptionType;
use App\Enums\MenuOrderStatus;
use App\Enums\OrderMenuRestaurantItemStatus;
use App\Enums\PaymentOrderItemStatus;
use App\Enums\PaymentOrderMenusStatus;
use App\Enums\PurchaseOrdersStatus;
use App\Enums\TypeClientsForPaiment;
use App\Support\ReportWindow;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OrderMenuRestaurant extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $table = 'orders_menu_restaurants';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $syncingModule = false;
    protected static bool $loggingActivity = false;
    protected static ?array $reportCutoffCache = null;


    protected $fillable = [
        'uuid',
        'code',
        'status',
        'unit_price',
        'total_price',
        'is_for_sale_free',
        'consumption_type',
        'description',
        'reason_cancel',
        'validated_at',
        'cancelled_at',
        'restaurant_table_uuid',
        'created_by',
        'updated_by',
        'validated_by',
        'cancelled_by',
        'type_clients_for_payment',
        'order_menu_restaurant_date',
        'remise',
        'partners_restaurant_uuid',
        'warehouse_uuid',
        'restaurant_room_uuid',
        'menu_restaurant_uuid',
        'free_client_for_restaurant_uuid',
        'quantity',
        'full_name',
        'amount_allocated',
        'transfered_at',
        'received_by',
        'transfered_by',
        'rejected_at',
        'rejected_by',
        'reason_rejected',
        'quantity_exactly',
        'full_name_for_client_free',
        'is_adjustment',
        'reservation_uuid',
        'kitchen_user_id',
        'bar_user_id',
        'is_in_editing',
        'editing_by',
        'editing_started_at',
        'rollback_at',
        'is_restored',
        'sales_category_type',
        'sales_category_uuid',
        'others_informations',
        'regulation_status',
        'created_at',
        'updated_at',
        'is_recouvrement',
        'room_service_uuid',
        'price_for_room_service',
        'is_room_service',
        'quantity_for_room_service',
        'room_service_type',
        'is_used_restaurant_rooms',
        'module',
        'defective_by',
        'quantity_in_defective'
    ];

    /**
     * Casts
     */
    protected $casts = [
        'is_for_sale_free' => 'boolean',
        'unit_price'       => 'integer',
        'total_price'     => 'integer',
        'validated_at'    => 'datetime',
        'cancelled_at'    => 'datetime',
        'order_menu_restaurant_date' => 'datetime',
        'module' => 'array',
    ];

    protected $appends = [
        'debtor_amount_allocated',
        'items_and_drinks_status',
        'free_client_amount_allocated',
        'total_cumul_arrhes',
        'status_payment_label',
        'partner_amount_allocated',
        'consumption_type_label',
        'clients_for_payment_label',
        'status_label',
        'status_payment_label',
        'total_items',
        'total_drinks',
        'total_order',
        'summary_items',
        'remaining_amount',
        'computed_paid_amount',
        'global_status_label',
        'global_regulation_status',
        'total_defective_items',
        'total_defective_drinks',
        'total_defective',
        'total_defective_order',
    ];
    public function getGlobalStatusLabelAttribute(): string
    {
        $isRoomServiceActive = ($this->is_room_service);

        if ($isRoomServiceActive) {
            $total = (float) str_replace(',', '.', $this->price_for_room_service ?? 0) * (int) ($this->quantity_for_room_service ?? 0);
            if ($total <= 0) {
                return PaymentOrderItemStatus::NOT_PAID->label();
            }

            if (!$this->relationLoaded('payment') || !$this->payment) {
                return PaymentOrderItemStatus::NOT_PAID->label();
            }

            $paid = 0.0;
            $paymentUuid = $this->payment->uuid;

            if ($paymentUuid && $this->room_service_uuid) {
                $paid = (float) \DB::table('payment_lines')
                    ->where('payable_type', \App\Models\RoomService::class)
                    ->where('payable_uuid', $this->room_service_uuid)
                    ->where('payment_uuid', $paymentUuid)
                    ->whereNull('deleted_at')
                    ->sum('amount');
            }

            if ($paid <= 0) {
                return PaymentOrderItemStatus::NOT_PAID->label();
            }

            if ($paid >= $total) {
                return PaymentOrderItemStatus::PAID->label();
            }
            return PaymentOrderItemStatus::PARTIALLY_PAID->label();
        }

        return PaymentOrderItemStatus::NOT_PAID->label();
    }

    public function getGlobalRegulationStatusAttribute(): string
    {
        $isRoomServiceActive = ($this->is_room_service);

        if ($isRoomServiceActive) {
            $total = (float) str_replace(',', '.', $this->price_for_room_service ?? 0) * (int) ($this->quantity_for_room_service ?? 0);
            if ($total <= 0) {
                return 'not_paid';
            }
            if (!$this->relationLoaded('payment') || !$this->payment) {
                return 'not_paid';
            }

            $paid = 0.0;
            $paymentUuid = $this->payment->uuid;

            if ($paymentUuid && $this->room_service_uuid) {
                $paid = (float) \DB::table('payment_lines')
                    ->where('payable_type', \App\Models\RoomService::class)
                    ->where('payable_uuid', $this->room_service_uuid)
                    ->where('payment_uuid', $paymentUuid)
                    ->whereNull('deleted_at')
                    ->sum('amount');
            }

            if ($paid <= 0) {
                return 'not_paid';
            }

            if ($paid >= $total) {
                return 'paid';
            }

            return 'partially_paid';
        }

        return 'not_paid';
    }
    public function getTotalCumulArrhesAttribute()
    {
        return $this->free_client_amount_allocated
            + $this->partner_amount_allocated
            + $this->debtor_amount_allocated;
    }

    public function getFreeClientAmountAllocatedAttribute()
    {
        $allocated = $this->free_client_for_restaurant?->amount_allocated ?? 0;

        if ($allocated == 0 && in_array($this->regulation_status, [
                PaymentOrderMenusStatus::PAID->value,
                PaymentOrderMenusStatus::PARTIALLY_PAID->value,
            ])) {
            return $this->payment?->paid_amount ?? 0;
        }
        return $allocated;
    }

    public function getPartnerAmountAllocatedAttribute()
    {
        $allocated = $this->partners_restaurant?->amount_allocated ?? 0;

        if ($allocated == 0 && in_array($this->regulation_status, [
                PaymentOrderMenusStatus::PAID->value,
                PaymentOrderMenusStatus::PARTIALLY_PAID->value,
            ])) {
            return $this->payment?->paid_amount ?? 0;
        }
        return $allocated;
    }

    public function getDebtorAmountAllocatedAttribute()
    {
        return self::sum('amount_allocated') ?? 0;
    }

    public function getRemainingAmountAttribute(): int
    {
        $paid = $this->payment->paid_amount ?? 0;
        return max(0, $this->total_order - $paid);
    }
    public function getConsumptionTypeLabelAttribute(): string
    {
        return ConsumptionType::safeLabel($this->consumption_type);
    }
    public function getClientsForPaymentLabelAttribute(): string
    {
        return TypeClientsForPaiment::safeLabel($this->type_clients_for_payment);
    }
    public function getStatusLabelAttribute(): string
    {
        return MenuOrderStatus::safeLabel($this->status);
    }

    public function getStatusPaymentLabelAttribute(): string
    {
        return PaymentOrderMenusStatus::safeLabel($this->regulation_status);
    }

    public function getTotalItemsAttribute(): float
    {
        return $this->items->sum(function ($item) {
            return (
                ($item->unit_price ?? 0) *
                ($item->quantity_exactly ?? 0)
            );
        });
    }

    public function getTotalDrinksAttribute(): float
    {
        return $this->drinks->sum(function ($drink) {
            return (
                ($drink->unit_price ?? 0) *
                ($drink->quantity_exactly ?? 0)
            );
        });
    }

    public function getItemsAndDrinksStatusAttribute(): array
    {
        return [
            'items' => $this->items->pluck('status')->toArray(),
            'drinks' => $this->drinks->pluck('status')->toArray(),
        ];
    }

    public function getTotalOrderAttribute(): int
    {
        $total = (int) ($this->total_items + $this->total_drinks);

        if ($this->is_room_service) {
            $total += (int) $this->price_for_room_service * (int) $this->quantity_for_room_service;
        }
        return $total;
    }

    public function getComputedPaidAmountAttribute(): int
    {
        return $this->total_order - $this->remaining_amount;
    }

    public function getSummaryItemsAttribute(): string
    {
        $menusCount = $this->items()->count();

        $drinksCount = $this->drinks()->count();

        $menusLabel = $menusCount > 1 ? 'plats' : 'plat';
        $drinksLabel = $drinksCount > 1 ? 'boissons' : 'boisson';

        return "{$menusCount} {$menusLabel} et {$drinksCount} {$drinksLabel}";
    }

    public function getTotalDefectiveItemsAttribute(): float
    {
        return (float) $this->items->sum(function ($item) {
            return ($item->unit_price ?? 0) * ($item->quantity_in_defective ?? 0);
        });
    }

    public function getTotalDefectiveDrinksAttribute(): float
    {
        return (float) $this->drinks->sum(function ($drink) {
            return ($drink->unit_price ?? 0) * ($drink->quantity_in_defective ?? 0);
        });
    }

    public function getTotalDefectiveAttribute(): float
    {
        return $this->total_defective_items + $this->total_defective_drinks;
    }

    public function getTotalDefectiveOrderAttribute(): float
    {
        return $this->total_defective;
    }


    protected static function boot(): void
    {
        static::resolvedCutoff();

        SettingRestaurant::saved(function (SettingRestaurant $setting) {
            if ($setting->key === ReportWindow::SETTING_KEY) {
                static::resetReportCutoffCache();
            }
        });

        SettingRestaurant::deleted(function (SettingRestaurant $setting) {
            if ($setting->key === ReportWindow::SETTING_KEY) {
                static::resetReportCutoffCache();
            }
        });
        parent::boot();
        static::addGlobalScope(new \App\Models\Scopes\ActiveModuleScope());

        static::saving(function (self $order): void {
            if (static::$syncingModule) {
                return;
            }

            static::$syncingModule = true;

            try {
                app(\App\Services\ModuleLicenseService::class)
                    ->applyToModel($order, 'module');
            } finally {
                static::$syncingModule = false;
            }
        });

        static::creating(function ($model) {
            $prefix = '#';
            $timestamp = now()->format('yY-m-d');
            $random = strtoupper(Str::random(7));
            $model->code = $prefix . $timestamp . $random;
        });

        static::created(function (self $order): void {
            if (static::$loggingActivity) {
                return;
            }

            $order->recordActivity(
                "Création de la commande « {$order->code} »",
                $order->created_by
            );
        });

        static::updated(function (self $order): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = collect($order->getChanges())
                ->except(['updated_at', 'deleted_at'])
                ->all();

            if ($changes === []) {
                return;
            }

            $actorId = $order->updated_by ?? auth()->id();

            if (array_key_exists('status', $changes)) {
                $status = (string) $order->status;
                $reason = match ($status) {
                    MenuOrderStatus::CANCELLED->value => $order->reason_cancel,
                    MenuOrderStatus::REJECTED->value,
                    MenuOrderStatus::REJECTED_FOR_NEW_UPDATE->value,
                    MenuOrderStatus::REJECTED_AFTER_VALIDATION->value => $order->reason_rejected,
                    default => null,
                };
                $suffix = $reason ? " (motif : {$reason})" : '';

                $description = match ($status) {
                    MenuOrderStatus::IN_PREPARATION->value => "Mise en préparation de la commande « {$order->code} »",
                    MenuOrderStatus::PARTIAL_COMPLETED->value => "Commande « {$order->code} » prête partiellement",
                    MenuOrderStatus::TOTAL_DELIVERED->value => "Commande « {$order->code} » prête",
                    MenuOrderStatus::PARTIAL_DELIVERED->value => "Service partiel de la commande « {$order->code} »",
                    MenuOrderStatus::DELIVERED->value => "Service complet de la commande « {$order->code} »",
                    MenuOrderStatus::TRANSFERRED->value => "Transfert de la commande « {$order->code} »",
                    MenuOrderStatus::REJECTED->value => "Rejet de la commande « {$order->code} »{$suffix}",
                    MenuOrderStatus::REJECTED_FOR_NEW_UPDATE->value => "Rejet du prêt de la commande « {$order->code} »{$suffix}",
                    MenuOrderStatus::REJECTED_AFTER_VALIDATION->value => "Rejet du servi de la commande « {$order->code} »{$suffix}",
                    MenuOrderStatus::CANCELLED->value => "Annulation de la commande « {$order->code} »{$suffix}",
                    MenuOrderStatus::DEFECTIVE->value => "Signalement défectueux de la commande « {$order->code} »",
                    MenuOrderStatus::FACTURATE->value => "Facturation de la commande « {$order->code} »",
                    MenuOrderStatus::PAID->value => "Règlement de la commande « {$order->code} »",
                    default => "Changement de statut de la commande « {$order->code} » (" .
                        MenuOrderStatus::safeLabel($order->getOriginal('status')) .
                        ' → ' .
                        MenuOrderStatus::safeLabel($status) . ')',
                };

                $order->recordActivity($description, $actorId);

                $otherChanges = collect($changes)
                    ->except([
                        'status',
                        'validated_by',
                        'validated_at',
                        'cancelled_by',
                        'cancelled_at',
                        'reason_cancel',
                        'rejected_by',
                        'rejected_at',
                        'reason_rejected',
                        'transfered_by',
                        'transfered_at',
                        'received_by',
                        'defective_by',
                        'updated_by',
                    ])
                    ->all();

                if ($otherChanges === []) {
                    return;
                }
            }

            $order->recordActivity(
                "Modification de la commande « {$order->code} »",
                $actorId
            );
        });

        static::deleted(function (self $order): void {
            if (static::$loggingActivity) {
                return;
            }

            $description = $order->isForceDeleting()
                ? "Suppression définitive de la commande « {$order->code} »"
                : "Suppression de la commande « {$order->code} »";

            $order->recordActivity($description, $order->updated_by ?? auth()->id());
        });

        static::restored(function (self $order): void {
            if (static::$loggingActivity) {
                return;
            }

            $order->recordActivity(
                "Restauration de la commande « {$order->code} »",
                $order->updated_by ?? auth()->id()
            );
        });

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

    public function recordActivity(string $description, int|string|null $userId = null): void
    {
        $this->runWithoutAutoLog(function () use ($description, $userId): void {
            ActivityLogSystem::record(
                description: $description,
                userId: $userId
            );
        });
    }

    public static function resolvedCutoff(): array
    {
        if (static::$reportCutoffCache === null) {
            static::$reportCutoffCache = ReportWindow::cutoffParts();
        }

        return static::$reportCutoffCache;
    }

    public static function resetReportCutoffCache(): void
    {
        static::$reportCutoffCache = null;
        ReportWindow::clearCache();
    }

    /**
     * Scope réutilisable dans index(), statistiques, exports, etc.
     */
    public function scopeForReportWindow($query, ?string $date = null, string $column = 'created_at')
    {
        [$start, $end] = ReportWindow::boundsFor($date);

        return $query->whereBetween($column, [$start, $end]);
    }



    public static function generateCode(): string
    {
        $datePart = now()->format('Ydm');
        $prefix = '#' . $datePart;
        $last = self::withTrashed()->orderBy('created_at', 'desc')->first();

        if ($last && preg_match('/(\d{8})$/', $last->code, $matches)) {
            $number = (int) $matches[1] + 1;
        } else {
            $number = 1;
        }
        do {
            $generatedCode = $prefix . str_pad($number, 8, '0', STR_PAD_LEFT);
            $exists = self::withTrashed()->where('code', $generatedCode)->exists();

            if ($exists) {
                $number++;
            }
        } while ($exists);

        return $generatedCode;
    }

    /**
     * Relations
     */
    public function restaurantTable()
    {
        return $this->belongsTo(RestaurantTable::class, 'restaurant_table_uuid', 'uuid');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function validator()
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function cancelor()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
    public function partners_restaurant()
    {
        return $this->belongsTo(RestaurantPartner::class, 'partners_restaurant_uuid', 'uuid');
    }
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }
    public function restaurant_room()
    {
        return $this->belongsTo(RestaurantRoom::class, 'restaurant_room_uuid', 'uuid');
    }
    public function menu_restaurant()
    {
        return $this->belongsTo(MenuRestaurant::class, 'menu_restaurant_uuid', 'uuid');
    }
    public function items()
    {
        return $this->hasMany(OrderMenuRestaurantItem::class, 'order_menu_restaurant_uuid', 'uuid');
    }

    public function received()
    {
        return $this->belongsTo(User::class, 'received_by', 'id');
    }
    public function transfered()
    {
        return $this->belongsTo(User::class, 'transfered_by', 'id');
    }

    public function rejected()
    {
        return $this->belongsTo(User::class, 'rejected_by', 'id');
    }

    public function drinks()
    {
        return $this->hasMany(OrderRestaurantDrink::class, 'order_menu_restaurant_uuid', 'uuid');
    }

    public function free_client_for_restaurant()
    {
        return $this->belongsTo(FreeClientRestaurant::class, 'free_client_for_restaurant_uuid', 'uuid');
    }

    public function notifications()
    {
        return $this->hasMany(OrderNotification::class, 'order_menu_restaurant_uuid', 'uuid');
    }

    public function complements()
    {
        return $this->hasMany(ComplementVirtualTemp::class, 'order_menu_restaurant_uuid', 'uuid');
    }

    public function bar_users()
    {
        return $this->belongsToMany(User::class, 'bar_user_id', 'bar_user_id');
    }
    public function kitchen_users()
    {
        return $this->belongsToMany(User::class, 'kitchen_user_id', 'bar_user_id');
    }

    public function editing_orders()
    {
        return $this->belongsToMany(User::class, 'editing_by', 'editing_by');
    }

    public function complementVirtualTemps()
    {
        return $this->hasMany(ComplementVirtualTemp::class, 'order_menu_restaurant_uuid', 'uuid');
    }
    public function salesCategory()
    {
        return $this->belongsTo(SalesCategory::class, 'sales_category_uuid', 'uuid');
    }

    public function payment()
    {
        return $this->hasOne(Payment::class, 'order_menu_restaurant_uuid', 'uuid');
    }
    public function roomService()
    {
        return $this->belongsTo(RoomService::class, 'room_service_uuid', 'uuid');
    }

    public function deletedItems(): HasMany
    {
        return $this->hasMany(
            DeletedOrderMenuRestaurantItem::class,
            'order_menu_restaurant_uuid',
            'uuid'
        );
    }
    public function defectiveBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'defective_by');
    }



}
