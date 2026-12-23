<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class OtherCashIn extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $table = 'other_cash_ins';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $syncingModule = false;
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'name',
        'amount',
        'status',
        'slug',
        'attachment',
        'regulation_method_uuid',
        'cash_receipt_family_uuid',
        'family_hierarchy_uuids',
        'created_by',
        'updated_by',
        'cancelled_by',
        'validated_by',
        'reason_of_cancelled',
        'created_at',
        'updated_at',
        'module',
    ];

    protected $casts = [
        'family_hierarchy_uuids' => 'array',
        'module' => 'array',
    ];

    protected $appends = ['attachment_image', 'family_hierarchy_names', 'family_hierarchy_string'];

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
            if (static::$loggingActivity) {
                return;
            }

            $label = $model->cashInLabel();
            $actorId = $model->created_by ?? auth()->id();

            $model->recordActivity("Création de l'autre encaissement « {$label} »", $actorId);
        });

        static::updated(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $model->getChanges();
            unset($changes['updated_at'], $changes['updated_by']);

            if (empty($changes)) {
                return;
            }

            $label = $model->cashInLabel();

            if (array_key_exists('status', $changes)) {
                $status = strtolower((string) $model->status);

                if ($status === 'validated') {
                    $actorId = $model->validated_by ?? $model->updated_by ?? auth()->id();
                    $model->recordActivity("Validation de l'autre encaissement « {$label} »", $actorId);
                    return;
                }

                if ($status === 'cancelled') {
                    $actorId = $model->cancelled_by ?? $model->updated_by ?? auth()->id();
                    $reason = $model->reason_of_cancelled ? " (motif : {$model->reason_of_cancelled})" : '';
                    $model->recordActivity("Annulation de l'autre encaissement « {$label} »{$reason}", $actorId);
                    return;
                }
            }

            $actorId = $model->updated_by ?? auth()->id();
            $model->recordActivity("Modification de l'autre encaissement « {$label} »", $actorId);
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $model->cashInLabel();
            $actorId = $model->updated_by ?? $model->cancelled_by ?? auth()->id();

            $description = $model->isForceDeleting()
                ? "Suppression définitive de l'autre encaissement « {$label} »"
                : "Suppression de l'autre encaissement « {$label} »";

            $model->recordActivity($description, $actorId);
        });
    }

    protected function cashInLabel(): string
    {
        return $this->name ?: '';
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

    protected function recordActivity(string $description, int|string|null $userId = null): void
    {
        $this->runWithoutAutoLog(function () use ($description, $userId): void {
            ActivityLogSystem::record(
                description: $description,
                userId: $userId
            );
        });
    }

    public function getFamilyHierarchyNamesAttribute(): array
    {
        if (empty($this->family_hierarchy_uuids) || !is_array($this->family_hierarchy_uuids)) {
            return [];
        }
        return CashReceiptFamily::whereIn('uuid', $this->family_hierarchy_uuids)
            ->get()
            ->sortBy(function ($family) {
                return array_search($family->uuid, $this->family_hierarchy_uuids);
            })
            ->pluck('name')
            ->toArray();
    }

    public function getFamilyHierarchyStringAttribute(): string
    {
        $names = $this->family_hierarchy_names;
        return !empty($names) ? implode(' > ', $names) : '';
    }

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

    public function regulationMethod()
    {
        return $this->belongsTo(RegulationMethod::class, 'regulation_method_uuid', 'uuid');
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

    public function canceller()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
