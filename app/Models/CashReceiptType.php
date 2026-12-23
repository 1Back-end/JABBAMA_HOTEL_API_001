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
    protected static bool $loggingActivity = false;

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
        'is_active' => 'boolean',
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
        static::created(function (self $model): void {
            $name = mb_strtoupper((string) $model->name);

            $model->recordActivity(
                "Création de la catégorie d'encaissement « {$name} »"
            );
        });

        static::updated(function (self $model): void {
            $changes = collect($model->getChanges())
                ->except(['updated_at', 'deleted_at', 'module'])
                ->all();

            if ($changes === []) {
                return;
            }

            $name = mb_strtoupper((string) $model->name);

            if (array_key_exists('is_active', $changes)) {
                $wasActive = (bool) $model->getOriginal('is_active');
                $isActive = (bool) $model->is_active;

                if ($wasActive !== $isActive) {
                    $description = $isActive
                        ? "Activation de la catégorie d'encaissement « {$name} »"
                        : "Désactivation de la catégorie d'encaissement « {$name} »";

                    $model->recordActivity($description);

                    $otherChanges = collect($changes)->except(['is_active'])->all();
                    if ($otherChanges === []) {
                        return;
                    }
                }
            }

            $model->recordActivity(
                "Modification de la catégorie d'encaissement « {$name} »"
            );
        });

        static::deleted(function (self $model): void {
            $name = mb_strtoupper((string) $model->name);

            $description = $model->isForceDeleting()
                ? "Suppression définitive de la catégorie d'encaissement « {$name} »"
                : "Suppression de la catégorie d'encaissement « {$name} »";

            $model->recordActivity($description);
        });

        static::restored(function (self $model): void {
            $name = mb_strtoupper((string) $model->name);

            $model->recordActivity(
                "Restauration de la catégorie d'encaissement « {$name} »"
            );
        });
    }
    protected function recordActivity(string $description): void
    {
        if (static::$loggingActivity) {
            return;
        }

        static::$loggingActivity = true;

        try {
            ActivityLogSystem::record(description: $description);
        } finally {
            static::$loggingActivity = false;
        }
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
