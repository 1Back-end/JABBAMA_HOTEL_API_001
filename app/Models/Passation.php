<?php

namespace App\Models;

use App\Enums\PassationStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Passation extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $table = 'passations';
    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'created_by',
        'updated_by',
        'agent_from_id',
        'agent_to_id',
        'warehouse_uuid',
        'status',
        'validated_by',
        'rejected_by',
        'cancelled_by',
        'reason_rejected',
        'reason_validated',
        'reason_cancelled',
        'rejected_at',
        'cancelled_at',
        'validated_at',
        'quantity_sent',
        'quantity_counted',
        'difference',
        'reference'
    ];
    protected $appends = ['status_label'];

    public function getStatusLabelAttribute(): string
    {
        return PassationStatus::safeLabel($this->status);
    }
    protected $casts = [
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'validated_at' => 'datetime',
    ];

    public static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model): void {

            if (empty($model->reference)) {
                $prefix = '#';
                $timestamp = now()->format('dYmd');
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
                "Création de la passation « {$model->reference} »{$context}",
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

                $reason = match ($status) {
                    PassationStatus::REJECTED->value => $model->reason_rejected,
                    PassationStatus::CANCEL->value => $model->reason_cancelled,
                    PassationStatus::NO_GAP->value,
                    PassationStatus::WITH_GAP->value,
                    PassationStatus::CLOSED->value => $model->reason_validated,
                    default => null,
                };
                $suffix = $reason ? " (motif : {$reason})" : '';

                $description = match ($status) {
                    PassationStatus::PENDING->value => "Mise en brouillon de la passation « {$model->reference} »{$context}",
                    PassationStatus::IN_DISCUSS->value => "Mise en discussion de la passation « {$model->reference} »{$context}",
                    PassationStatus::NO_GAP->value => "Validation de la passation « {$model->reference} »{$context} sans écart{$suffix}",
                    PassationStatus::WITH_GAP->value => "Validation de la passation « {$model->reference} »{$context} avec écart{$suffix}",
                    PassationStatus::CLOSED->value => "Clôture de la passation « {$model->reference} »{$context}{$suffix}",
                    PassationStatus::REJECTED->value => "Rejet de la passation « {$model->reference} »{$context}{$suffix}",
                    PassationStatus::CANCEL->value => "Annulation de la passation « {$model->reference} »{$context}{$suffix}",
                    default => "Changement de statut de la passation « {$model->reference} »{$context} (" .
                        PassationStatus::safeLabel($model->getOriginal('status')) .
                        ' → ' .
                        PassationStatus::safeLabel($status) . ')',
                };

                $model->recordActivity($description, $actorId);

                $otherChanges = collect($changes)
                    ->except([
                        'status',
                        'validated_by',
                        'validated_at',
                        'reason_validated',
                        'rejected_by',
                        'rejected_at',
                        'reason_rejected',
                        'cancelled_by',
                        'cancelled_at',
                        'reason_cancelled',
                        'updated_by',
                    ])
                    ->all();

                if ($otherChanges === []) {
                    return;
                }
            }

            $model->recordActivity(
                "Modification de la passation « {$model->reference} »{$context}",
                $actorId
            );
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->warehouseContext();
            $description = $model->isForceDeleting()
                ? "Suppression définitive de la passation « {$model->reference} »{$context}"
                : "Suppression de la passation « {$model->reference} »{$context}";

            $model->recordActivity($description, $model->updated_by ?? auth()->id());
        });

        static::restored(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->warehouseContext();

            $model->recordActivity(
                "Restauration de la passation « {$model->reference} »{$context}",
                $model->updated_by ?? auth()->id()
            );
        });
    }

    public function validatePassation(int|string $userId, bool $hasGap = false, ?string $reason = null): void
    {
        $status = $hasGap ? PassationStatus::WITH_GAP : PassationStatus::NO_GAP;

        $this->runWithoutAutoLog(function () use ($userId, $status, $reason): void {
            $payload = [
                'status' => $status->value,
                'validated_by' => $userId,
                'validated_at' => now(),
                'updated_by' => $userId,
            ];

            if ($reason !== null && $reason !== '') {
                $payload['reason_validated'] = $reason;
            }

            $this->update($payload);
        });

        $context = $this->warehouseContext();
        $gapLabel = $hasGap ? 'avec écart' : 'sans écart';
        $suffix = $reason ? " (motif : {$reason})" : '';

        $this->recordActivity(
            "Validation de la passation « {$this->reference} »{$context} {$gapLabel}{$suffix}",
            $userId
        );
    }

    public function reject(int|string $userId, string $reason): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $reason): void {
            $this->update([
                'status' => PassationStatus::REJECTED->value,
                'rejected_by' => $userId,
                'rejected_at' => now(),
                'reason_rejected' => $reason,
                'updated_by' => $userId,
            ]);
        });

        $context = $this->warehouseContext();
        $this->recordActivity(
            "Rejet de la passation « {$this->reference} »{$context} (motif : {$reason})",
            $userId
        );
    }

    public function cancel(int|string $userId, ?string $reason = null): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $reason): void {
            $payload = [
                'status' => PassationStatus::CANCEL->value,
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
                'updated_by' => $userId,
            ];

            if ($reason !== null && $reason !== '') {
                $payload['reason_cancelled'] = $reason;
            }

            $this->update($payload);
        });

        $context = $this->warehouseContext();
        $suffix = $reason ? " (motif : {$reason})" : '';
        $this->recordActivity(
            "Annulation de la passation « {$this->reference} »{$context}{$suffix}",
            $userId
        );
    }

    public function close(int|string $userId, ?string $reason = null): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $reason): void {
            $payload = [
                'status' => PassationStatus::CLOSED->value,
                'updated_by' => $userId,
            ];

            if ($reason !== null && $reason !== '') {
                $payload['reason_validated'] = $reason;
            }

            $this->update($payload);
        });

        $context = $this->warehouseContext();
        $suffix = $reason ? " (motif : {$reason})" : '';
        $this->recordActivity(
            "Clôture de la passation « {$this->reference} »{$context}{$suffix}",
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


    public function validator()
    {
        return $this->belongsTo(User::class, 'validated_by');
    }
    public function rejector()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
    public function cancellor()
    {
        return $this->belongsTo(User::class, 'cancelled_by');

    }

    // Relations
    public function items()
    {
        return $this->hasMany(PassationItem::class, 'passation_uuid', 'uuid');
    }

    public function agentFrom()
    {
        return $this->belongsTo(User::class, 'agent_from_id');
    }

    public function agentTo()
    {
        return $this->belongsTo(User::class, 'agent_to_id');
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
    public function managers()
    {
        return $this->belongsToMany(
            User::class,
            'passation_managers',
            'passation_uuid',
            'manager_id'
        )->withPivot(['uuid', 'status'])
            ->withTimestamps();
    }

}
