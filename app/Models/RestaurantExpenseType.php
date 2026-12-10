<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class RestaurantExpenseType extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $table = 'restaurant_expense_types';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $syncingModule = false;

    protected $fillable = [
        'uuid',
        'code',
        'name',
        'is_active',
        'created_by',
        'updated_by',
        'is_linked_to_activity',
        'slug',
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

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
