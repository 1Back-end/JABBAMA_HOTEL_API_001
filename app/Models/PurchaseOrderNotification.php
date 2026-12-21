<?php

namespace App\Models;

use App\Enums\PurchaseOrdersStatus;
use App\Enums\PurchaseOrdersType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class  PurchaseOrderNotification extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'purchase_orders_notifications';
    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'purchase_order_uuid',
        'passation_uuid',
        'stock_adjustments_uuid',
        'warehouse_uuid',
        'is_stock_adjustment',
        'manager_id',
        'status',
        'message',
        'target',
        'user_id',
        'is_read',
        'read_at',
        'created_by',
        'updated_by',
        'is_for_orders',
        'is_for_approvisionnements',
        'is_deduction_stock',
        'stocks_deductions_uuid',
        'is_passation'
    ];

    protected $appends = ['status_label'];

    public function getStatusLabelAttribute(): string
    {
        return PurchaseOrdersStatus::safeLabel($this->status);
    }

    protected $casts = [
        'is_read' => 'boolean',
        'read_at' => 'datetime',
        'is_passation' => 'boolean',
        'is_deduction_stock' => 'boolean',
        'is_for_approvisionnements' => 'boolean',
        'is_for_orders' => 'boolean',
        'is_stock_adjustment' => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_uuid', 'uuid');
    }
    public function stock_adjustments():BelongsTo
    {
        return $this->belongsTo(StockAdjustment::class, 'stock_adjustments_uuid', 'uuid');
    }
    public function passations():BelongsTo
    {
        return $this->belongsTo(Passation::class, 'passation_uuid', 'uuid');
    }
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }

    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id', 'id');
    }
    public function stockAdjustment()
    {
        return $this->belongsTo(StockAdjustment::class, 'stock_adjustments_uuid', 'uuid');
    }
    public function stockDeduction()
    {
        return $this->belongsTo(StockDeduction::class, 'stocks_deductions_uuid', 'uuid');
    }
}
