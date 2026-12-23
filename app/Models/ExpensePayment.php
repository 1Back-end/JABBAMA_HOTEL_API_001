<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ExpensePayment extends Model
{
    use SoftDeletes,HasFactory,HasUuids;

    protected $table = 'expense_payments';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $syncingModule = false;
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'restaurant_expense_type_uuid',
        'restaurant_expense_family_uuid',
        'regulation_method_uuid',
        'amount',
        'name',
        'description',
        'paid_at',
        'created_by',
        'updated_by',
        'status',
        'hierarchy_uuids',
        'created_at',
        'updated_at',
        'category_document',
        'type_document',
        'slug',
        'module',
    ];

    protected $casts = [
        'paid_at' => 'datetime',
        'amount'   => 'decimal:2',
        'hierarchy_uuids' => 'array',
        'module' => 'array',
    ];
    protected $appends = [
        'hierarchy_families',
        'category_document_url',
        'type_document_url',
    ];

    public function getHierarchyFamiliesAttribute()
    {
        $uuids = $this->hierarchy_uuids;

        if (empty($uuids) || !is_array($uuids)) {
            return collect();
        }

        return RestaurantExpenseFamily::whereIn('uuid', $uuids)
            ->get()
            ->sortBy('level')
            ->values();
    }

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

            $label = $model->expenseLabel();
            $actorId = $model->created_by ?? auth()->id();

            $model->recordActivity("Création de la dépense « {$label} »", $actorId);
        });

        static::updated(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $model->getChanges();
            unset($changes['updated_at'], $changes['updated_by'], $changes['module']);

            if (empty($changes)) {
                return;
            }

            $label = $model->expenseLabel();
            $actorId = $model->updated_by ?? auth()->id();

            if (array_key_exists('status', $changes)) {
                $status = strtolower((string) $model->status);

                if ($status === 'validated') {
                    $model->recordActivity("Validation de la dépense « {$label} »", $actorId);
                    return;
                }

                if ($status === 'cancelled') {
                    $model->recordActivity("Annulation de la dépense « {$label} »", $actorId);
                    return;
                }
            }

            $model->recordActivity("Modification de la dépense « {$label} »", $actorId);
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $model->expenseLabel();
            $actorId = $model->updated_by ?? auth()->id();

            $description = $model->isForceDeleting()
                ? "Suppression définitive de la dépense « {$label} »"
                : "Suppression de la dépense « {$label} »";

            $model->recordActivity($description, $actorId);
        });
    }

    protected function expenseLabel(): string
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



    public function expenseType()
    {
        return $this->belongsTo(
            RestaurantExpenseType::class,
            'restaurant_expense_type_uuid',
            'uuid'
        );
    }

    public function family()
    {
        return $this->belongsTo(
            RestaurantExpenseFamily::class,
            'restaurant_expense_family_uuid',
            'uuid'
        );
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

    public function medias(): MorphMany
    {
        return $this->morphMany(Medias::class, 'mediable');
    }

    public function getCategoryDocumentUrlAttribute(): ?string
    {
        $media = $this->medias()->where('filename', 'LIKE', '%_cat_%')->latest()->first();
        if ($media) {
            return Storage::disk($media->disk)->url($media->path);
        }

        return null;
    }

    public function getTypeDocumentUrlAttribute(): ?string
    {
        $media = $this->medias()->where('filename', 'LIKE', '%_type_%')->latest()->first();
        if ($media) {
            return Storage::disk($media->disk)->url($media->path);
        }

        return null;
    }
}
