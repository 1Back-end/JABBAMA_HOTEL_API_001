<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PaymentRegulation extends Model
{
    use SoftDeletes,HasUuids;

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $syncingModule = false;

    protected $fillable = [
        'uuid',
        'payment_uuid',
        'regulation_method_uuid',
        'cash_receipt_type_uuid',
        'restaurant_expense_type_uuid',
        'cash_receipt_families_uuid',
        'other_cash_ins_uuid',
        'recouvrement_uuid',
        'amount',
        'phone_number',
        'reference',
        'detail',
        'reason_for_cancel_or_update',
        'created_by',
        'updated_by',
        'type',
        'source_type',
        'source_uuid',
        'created_at',
        'updated_at',
        'slug',
        'attachment',
        'module',
    ];

    protected $appends = ['attachment_image'];

    public function getAttachmentImageAttribute()
    {
        $media = $this->medias()->first();
        if ($media) {
            return Storage::disk($media->disk)->url($media->path);
        }
        return null;
    }

    public function medias(): MorphMany
    {
        return $this->morphMany(Medias::class, 'mediable');
    }

    protected $casts = [
        'status' => PaymentStatus::class,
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

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
    public function cashReceiptType()
    {
        return $this->belongsTo(
            CashReceiptType::class,
            'cash_receipt_type_uuid',
            'uuid'
        );
    }

    public function expenseType()
    {
        return $this->belongsTo(
            RestaurantExpenseType::class,
            'restaurant_expense_type_uuid',
            'uuid'
        );
    }
    public function restaurantExpenseType()
    {
        return $this->belongsTo(
            RestaurantExpenseType::class,
            'restaurant_expense_type_uuid',
            'uuid'
        );
    }

    public function expenseDetails()
    {
        return $this->hasMany(
            RestaurantExpenseDetail::class,
            'payment_regulation_uuid',
            'uuid'
        );
    }

    public function sourceType()
    {
        return $this->belongsTo(ExpensePayment::class, 'source_uuid', 'uuid');
    }

    public function cashReceiptFamily()
    {
        return $this->belongsTo(
            CashReceiptFamily::class,
            'cash_receipt_families_uuid',
            'uuid'
        );
    }
    public function paymentLines() {
        return $this->hasMany(PaymentLine::class, 'payment_regulation_uuid', 'uuid');
    }
    public function recouvrement()
    {
        return $this->belongsTo(Recouvrement::class, 'recouvrement_uuid', 'uuid');
    }
    public function othersInCash()
    {
        return $this->belongsTo(OtherCashIn::class, 'other_cash_in_uuid', 'uuid');
    }

}
