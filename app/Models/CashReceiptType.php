<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class CashReceiptType extends Model
{
    use HasUuids, SoftDeletes,HasUuids;

    protected $table = 'cash_receipt_types';

    protected $primaryKey = 'uuid';

    public $incrementing = false;

    protected $keyType = 'string';
    protected static bool $syncingModule = false;

    protected $fillable = [
        'code',
        'name',
        'is_linked_to_turnover',
        'have_family',
        'status',
        'created_by',
        'updated_by',
        'is_active',
        'slug',
        'module',
    ];

    protected $casts = [
        'is_linked_to_turnover' => 'boolean',
        'have_family' => 'boolean',
        'status' => 'boolean',
        'module' => 'array',
    ];

    protected static function booted()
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

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function families()
    {
        return $this->hasMany(
            CashReceiptFamily::class,
            'cash_receipt_type_uuid',
            'uuid'
        );
    }

    public function cashReceiptFamily()
    {
        return $this->hasMany(CashCollectionFamily::class, 'cash_receipt_type_uuid');
    }
    public function paymentRegulations()
    {
        return $this->hasMany(
            PaymentRegulation::class,
            'cash_receipt_type_uuid',
            'uuid'
        );
    }

}
