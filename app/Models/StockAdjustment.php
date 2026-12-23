<?php

namespace App\Models;

use App\Enums\StockAdjustmentAction;
use App\Enums\StocksAdjustmentStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Str;

class StockAdjustment extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $table = 'stock_adjustments';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'reference',
        'warehouse_uuid',
        'notes',
        'comment',
        'action',
        'created_by',
        'updated_by',
        'validated_by',
        'validated_at',
        'status',
        'cancelled_by',
        'cancelled_at',
    ];

    protected $appends = ['status_label'];

    public function getStatusLabelAttribute(): string
    {
        return StocksAdjustmentStatus::safeLabel($this->status);
    }

    /**
     * Auto-génération UUID
     */
    public static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model): void {

            if (empty($model->reference)) {
                $prefix = '#';
                $timestamp = now()->format('ymdHi');
                $random = strtoupper(Str::random(7));
                $model->reference = $prefix . $timestamp . $random;
            }
        });

        static::created(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->warehouseContext();
            $actionContext = $model->actionContext();

            $model->recordActivity(
                "Création de la régularisation de stock « {$model->reference} »{$actionContext}{$context}",
                $model->created_by
            );
        });

        static::updated(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = collect($model->getChanges())
                ->except(['updated_at', 'deleted_at'])
                ->all();

            if ($changes === []) {
                return;
            }

            $actorId = $model->updated_by ?? auth()->id();
            $context = $model->warehouseContext();
            $actionContext = $model->actionContext();

            if (array_key_exists('status', $changes)) {
                $status = (string) $model->status;
                $motif = $model->comment ? " (motif : {$model->comment})" : '';

                $description = match ($status) {
                    StocksAdjustmentStatus::VALIDATED->value => "Validation de la régularisation de stock « {$model->reference} »{$actionContext}{$context}",
                    StocksAdjustmentStatus::CANCELLED->value => "Annulation de la régularisation de stock « {$model->reference} »{$actionContext}{$context}{$motif}",
                    StocksAdjustmentStatus::PENDING->value => "Mise en attente de la régularisation de stock « {$model->reference} »{$actionContext}{$context}",
                    default => "Changement de statut de la régularisation de stock « {$model->reference} »{$context} (" .
                        StocksAdjustmentStatus::safeLabel($model->getOriginal('status')) .
                        ' → ' .
                        StocksAdjustmentStatus::safeLabel($status) . ')',
                };

                $model->recordActivity($description, $actorId);

                $otherChanges = collect($changes)
                    ->except([
                        'status',
                        'validated_by',
                        'validated_at',
                        'cancelled_by',
                        'cancelled_at',
                        'comment',
                        'updated_by',
                    ])
                    ->all();

                if ($otherChanges === []) {
                    return;
                }
            }

            $model->recordActivity(
                "Modification de la régularisation de stock « {$model->reference} »{$actionContext}{$context}",
                $actorId
            );
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->warehouseContext();
            $description = $model->isForceDeleting()
                ? "Suppression définitive de la régularisation de stock « {$model->reference} »{$context}"
                : "Suppression de la régularisation de stock « {$model->reference} »{$context}";

            $model->recordActivity($description, $model->updated_by ?? auth()->id());
        });

        static::restored(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->warehouseContext();

            $model->recordActivity(
                "Restauration de la régularisation de stock « {$model->reference} »{$context}",
                $model->updated_by ?? auth()->id()
            );
        });
    }

    public function validateRegularization(int|string $userId): void
    {
        $this->runWithoutAutoLog(function () use ($userId): void {
            $this->update([
                'status' => StocksAdjustmentStatus::VALIDATED->value,
                'validated_by' => $userId,
                'validated_at' => now(),
                'updated_by' => $userId,
            ]);
        });

        $context = $this->warehouseContext();
        $actionContext = $this->actionContext();
        $this->recordActivity(
            "Validation de la régularisation de stock « {$this->reference} »{$actionContext}{$context}",
            $userId
        );
    }

    public function cancel(int|string $userId, ?string $reason = null): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $reason): void {
            $payload = [
                'status' => StocksAdjustmentStatus::CANCELLED->value,
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
                'updated_by' => $userId,
            ];

            if ($reason !== null && $reason !== '') {
                $payload['comment'] = $reason;
            }

            $this->update($payload);
        });

        $context = $this->warehouseContext();
        $actionContext = $this->actionContext();
        $suffix = $reason ? " (motif : {$reason})" : '';

        $this->recordActivity(
            "Annulation de la régularisation de stock « {$this->reference} »{$actionContext}{$context}{$suffix}",
            $userId
        );
    }

    protected function actionContext(): string
    {
        if (! is_numeric($this->action)) {
            return '';
        }

        $label = StockAdjustmentAction::LABEL((int) $this->action);

        return $label !== 'Inconnu' ? " ({$label})" : '';
    }

    protected function warehouseContext(): string
    {
        $warehouseName = $this->warehouse?->name
            ?? ($this->warehouse_uuid
                ? Warehouse::where('uuid', $this->warehouse_uuid)->value('name')
                : null);

        return $warehouseName ? " pour l'entrepôt « {$warehouseName} »" : '';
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
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }

    public function items()
    {
        return $this->hasMany(StockAdjustmentItem::class, 'stock_adjustment_uuid', 'uuid');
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
    public function cancelled()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
