<?php

namespace App\Models;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class CashReceiptFamily extends Model
{
    use HasUuids, SoftDeletes,HasUuids;

    protected $table = 'cash_receipt_families';

    protected $primaryKey = 'uuid';

    public $incrementing = false;

    protected $keyType = 'string';
    protected static bool $syncingModule = false;

    protected $fillable = [
        'uuid',
        'name',
        'code',
        'cash_receipt_type_uuid',
        'indexation',
        'is_family',
        'is_sub_family',
        'description',
        'created_by',
        'updated_by',
        'parent_uuid',
        'level',
        'is_used',
        'module',
    ];

    protected $casts = [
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

    public function cashReceiptType()
    {
        return $this->belongsTo(
            CashReceiptType::class,
            'cash_receipt_type_uuid',
            'uuid'
        );
    }

    public function creator()
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }

    public function updater()
    {
        return $this->belongsTo(
            User::class,
            'updated_by'
        );
    }
    public function parent()
    {
        return $this->belongsTo(
            CashReceiptFamily::class,
            'parent_uuid',
            'uuid'
        );
    }
    public function children()
    {
        return $this->hasMany(
            CashReceiptFamily::class,
            'parent_uuid',
            'uuid'
        );
    }
    public function childrenRecursive()
    {
        return $this->children()->with('childrenRecursive');
    }
    public function paymentRegulations()
    {
        return $this->hasMany(
            PaymentRegulation::class,
            'cash_receipt_families_uuid',
            'uuid'
        );
    }
}
