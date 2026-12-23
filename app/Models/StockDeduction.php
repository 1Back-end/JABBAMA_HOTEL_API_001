<?php

namespace App\Models;

use App\Enums\StocksDeductionsStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class StockDeduction extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'stocks_deductions';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'reference',
        'warehouse_uuid',
        'comment',
        'action',
        'created_by',
        'updated_by',
        'validated_by',
        'validated_at',
        'cancelled_by',
        'cancelled_at',
        'status',
        'reason_of_cancel'
    ];

    protected $appends = ['status_label'];

    public function getStatusLabelAttribute(): string
    {
        return StocksDeductionsStatus::safeLabel($this->status);
    }

    /* ================= RELATIONS ================= */

    public function items()
    {
        return $this->hasMany(
            StockDeductionItem::class,
            'stocks_deduction_uuid',
            'uuid'
        );
    }
    public static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model): void {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }

            if (empty($model->reference)) {
                $prefix = '#';
                $timestamp = now()->format('ymdHi');
                $random = strtoupper(Str::random(5));
                $model->reference = $prefix . $timestamp . $random;
            }
        });

        static::created(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->warehouseContext();

            $model->recordActivity(
                "Création de la déduction de stock « {$model->reference} »{$context}",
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

            if (array_key_exists('status', $changes)) {
                $status = (string) $model->status;
                $motif = $model->reason_of_cancel ? " (motif : {$model->reason_of_cancel})" : '';

                $description = match ($status) {
                    StocksDeductionsStatus::VALIDATED->value => "Validation de la déduction de stock « {$model->reference} »{$context}",
                    StocksDeductionsStatus::REJECTED->value => "Rejet de la déduction de stock « {$model->reference} »{$context}{$motif}",
                    StocksDeductionsStatus::CANCELLED->value => "Annulation de la déduction de stock « {$model->reference} »{$context}{$motif}",
                    StocksDeductionsStatus::PENDING->value => "Mise en attente de la déduction de stock « {$model->reference} »{$context}",
                    StocksDeductionsStatus::DRAFT->value => "Remise en brouillon de la déduction de stock « {$model->reference} »{$context}",
                    default => "Changement de statut de la déduction de stock « {$model->reference} »{$context} (" .
                        StocksDeductionsStatus::safeLabel($model->getOriginal('status')) .
                        ' → ' .
                        StocksDeductionsStatus::safeLabel($status) . ')',
                };

                $model->recordActivity($description, $actorId);

                $otherChanges = collect($changes)
                    ->except([
                        'status',
                        'validated_by',
                        'validated_at',
                        'cancelled_by',
                        'cancelled_at',
                        'reason_of_cancel',
                        'updated_by',
                    ])
                    ->all();

                if ($otherChanges === []) {
                    return;
                }
            }

            $model->recordActivity(
                "Modification de la déduction de stock « {$model->reference} »{$context}",
                $actorId
            );
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->warehouseContext();
            $description = $model->isForceDeleting()
                ? "Suppression définitive de la déduction de stock « {$model->reference} »{$context}"
                : "Suppression de la déduction de stock « {$model->reference} »{$context}";

            $model->recordActivity($description, $model->updated_by ?? auth()->id());
        });

        static::restored(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->warehouseContext();

            $model->recordActivity(
                "Restauration de la déduction de stock « {$model->reference} »{$context}",
                $model->updated_by ?? auth()->id()
            );
        });
    }

    public function validateDeduction(int|string $userId): void
    {
        $this->runWithoutAutoLog(function () use ($userId): void {
            $this->update([
                'status' => StocksDeductionsStatus::VALIDATED->value,
                'validated_by' => $userId,
                'validated_at' => now(),
                'updated_by' => $userId,
            ]);
        });

        $context = $this->warehouseContext();
        $this->recordActivity(
            "Validation de la déduction de stock « {$this->reference} »{$context}",
            $userId
        );
    }

    public function reject(int|string $userId, string $reason): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $reason): void {
            $this->update([
                'status' => StocksDeductionsStatus::REJECTED->value,
                'reason_of_cancel' => $reason,
                'updated_by' => $userId,
            ]);
        });

        $context = $this->warehouseContext();
        $this->recordActivity(
            "Rejet de la déduction de stock « {$this->reference} »{$context} (motif : {$reason})",
            $userId
        );
    }

    public function cancel(int|string $userId, ?string $reason = null): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $reason): void {
            $payload = [
                'status' => StocksDeductionsStatus::CANCELLED->value,
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
                'updated_by' => $userId,
            ];

            if ($reason !== null && $reason !== '') {
                $payload['reason_of_cancel'] = $reason;
            }

            $this->update($payload);
        });

        $context = $this->warehouseContext();
        $suffix = $reason ? " (motif : {$reason})" : '';
        $this->recordActivity(
            "Annulation de la déduction de stock « {$this->reference} »{$context}{$suffix}",
            $userId
        );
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

    public function canceler()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
    //
}
