<?php

namespace App\Models;

use App\Enums\OrderMenuRestaurantItemStatus;
use App\Enums\PaymentOrderItemStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Str;

class OrderMenuRestaurantItem extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'orders_menu_restaurant_items';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $syncingModule = false;

    protected $fillable = [
        'uuid',
        'cart_line_uuid',
        'order_menu_restaurant_uuid',
        'menus_restaurant_uuid',
        'quantity',
        'quantity_delivered',
        'has_been_validated',
        'unit_price',
        'total_price',
        'is_free',
        'description',
        'status',
        'created_by',
        'updated_by',
        'quantity_exactly',
        'quantity_final_used',
        'rejected_by',
        'rejected_at',
        'is_rejected',
        'reason',
        'is_new_items',
        'is_last_items',
        'make_in_preparation_at',
        'is_stock_deducted',
        'is_defective',
        'reason_of_defective',
        'is_restored',
        'reason_of_restoration',
        'defective_by',
        'defective_at',
        'restorated_by',
        'restorated_at',
        'cancel_for_new_update_at',
        'reason_of_cancel_for_new_update',
        'is_reason_of_cancel_for_new_update',
        'cancel_for_new_update_by',
        'rejected_after_validation_by',
        'rejected_after_validation_at',
        'is_reason_of_cancel_for_new_update',
        'rejected_after_validation_at',
        'rejected_after_validation_by',
        'reason_of_rejected_after_validation',
        'is_reason_of_rejected_after_validation',
        'regulation_status',
        'price_for_room_service',
        'is_room_service',
        'snapshot_additional_cost',
        'snapshot_composition_cost',
        'snapshot_complements_cost',
        'module'
    ];

    /**
     * Casts
     */
    protected $casts = [
        'quantity'    => 'integer',
        'unit_price'  => 'integer',
        'total_price' => 'integer',
        'is_free'     => 'boolean',
        'is_last_items' => 'boolean',
        'is_new_items' => 'boolean',
        'is_stock_deducted' => 'boolean',
        'module' => 'array',

    ];

    protected $appends = ['status_item_order_label','total_reserved_quantity','status_payment_label'];


    public function getStatusItemOrderLabelAttribute(): string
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


    protected static function boot()
    {
        parent::boot();

        static::addGlobalScope(new \App\Models\Scopes\ActiveModuleScope());

        static::creating(function ($model) {
            if (!$model->uuid) {
                $model->uuid = (string) \Str::uuid();
            }
        });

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
    }

    /**
     * Relations
     */
    public function order()
    {
        return $this->belongsTo(OrderMenuRestaurant::class, 'order_menu_restaurant_uuid', 'uuid');
    }

    public function menu()
    {
        return $this->belongsTo(MenuRestaurant::class, 'menus_restaurant_uuid', 'uuid');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
    public function virtuals()
    {
        return $this->hasMany(VirtualOrderMenuRestaurant::class, 'item_uuid', 'uuid')
            ->whereNull('deleted_at');
    }
    public function rejector()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
    public function statuses()
    {
        return $this->hasMany(OrderMenuItemStatus::class, 'order_menu_restaurant_item_uuid', 'uuid');
    }
    public function statistics()
    {
        return $this->hasMany(StatisticsOrderStatusMenuRestaurant::class, 'order_menu_restaurant_item_uuid', 'uuid');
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
    public function complements()
    {
        return $this->hasMany(
            OrderMenuRestaurantItemComplement::class,
            'order_menu_restaurant_item_uuid',
            'uuid'
        );
    }

    public function paymentLines()
    {
        return $this->hasMany(
            PaymentLine::class,
            'payable_uuid',
            'uuid'
        )->where('payable_type', OrderMenuRestaurantItem::class);
    }

    public function defectiveItems(): HasMany
    {
        return $this->hasMany(
            OrderMenuRestaurantDefectiveItem::class,
            'order_menu_restaurant_item_uuid',
            'uuid'
        );
    }

}
