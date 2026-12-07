<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class OrderMenuRestaurantItemComplement extends Model
{
    use SoftDeletes,HasUuids,HasFactory;

    protected $table = 'orders_items_complements';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $syncingModule = false;

    protected $fillable = [
        'uuid',
        'created_by',
        'updated_by',
        'quantity',
        'order_menu_restaurant_item_uuid',
        'configuration_complement_uuid',
        'menu_uuid',
        'reservation_uuid',
        'order_menu_restaurant_uuid',
        'module',
    ];
    protected $casts = [
        'module' => 'array',
    ];

    protected static function boot()
    {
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

    }

    public function orderItem()
    {
        return $this->belongsTo(
            OrderMenuRestaurantItem::class,
            'order_menu_restaurant_item_uuid',
            'uuid'
        );
    }

    public function complement()
    {
        return $this->belongsTo(
            ConfigurationsComplement::class,
            'configuration_complement_uuid',
            'uuid'
        );
    }

    public function order()
    {
        return $this->belongsTo(OrderMenuRestaurant::class, 'order_menu_restaurant_uuid', 'uuid');
    }

    public function menu()
    {
        return $this->belongsTo(MenuRestaurant::class, 'menu_uuid', 'uuid');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    //
}
