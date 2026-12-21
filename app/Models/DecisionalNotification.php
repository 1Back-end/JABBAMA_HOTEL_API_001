<?php

namespace App\Models;

use App\Enums\PurchaseOrdersStatus;
use App\Enums\PurchaseOrdersType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class DecisionalNotification extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'purchase_orders_decisional_notifications';
    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'purchase_order_uuid',
        'passation_uuid',
        'stock_adjustments_uuid',
        'is_stock_adjustment',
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
        'stocks_deductions_uuid',
        'is_deduction_stock',
        'is_passation'
    ];

    protected $casts = [
        'is_read' => 'boolean',
        'read_at' => 'datetime',
        'is_deduction_stock' => 'boolean',
        'is_stock_adjustment' => 'boolean',
        'is_for_orders' => 'boolean',
        'is_for_approvisionnements' => 'boolean',
        'is_passation' => 'boolean',
    ];

    protected $appends = ['status_label'];

    public function getStatusLabelAttribute(): string
    {
        return PurchaseOrdersStatus::safeLabel($this->status);
    }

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
    public function stockAdjustment()
    {
        return $this->belongsTo(StockAdjustment::class, 'stock_adjustments_uuid', 'uuid');
    }
    public function passation()
    {
        return $this->belongsTo(Passation::class, 'passation_uuid', 'uuid');
    }
}
