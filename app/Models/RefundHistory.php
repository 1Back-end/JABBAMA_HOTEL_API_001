<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class RefundHistory extends Model
{
    use SoftDeletes,HasFactory,HasUuids;

    protected $table = 'refund_histories';

    protected $primaryKey = 'uuid';

    public $incrementing = false;

    protected $keyType = 'string';
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'client_allocation_uuid',
        'source_type',
        'source_uuid',
        'amount',
        'created_by',
        'note'
    ];

    protected static function boot()
    {
        parent::boot();

        static::created(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $model->refundLabel();
            $actorId = $model->created_by ?? auth()->id();

            $model->recordActivity("Création du remboursement d'arrhes « {$label} »", $actorId);
        });

        static::updated(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $model->getChanges();
            unset($changes['updated_at']);

            if (empty($changes)) {
                return;
            }

            $label = $model->refundLabel();
            $actorId = auth()->id() ?? $model->created_by;

            $model->recordActivity("Modification du remboursement d'arrhes « {$label} »", $actorId);
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $model->refundLabel();
            $actorId = auth()->id() ?? $model->created_by;

            $description = $model->isForceDeleting()
                ? "Suppression définitive du remboursement d'arrhes « {$label} »"
                : "Suppression du remboursement d'arrhes « {$label} »";

            $model->recordActivity($description, $actorId);
        });
    }

    protected function refundLabel(): string
    {
        if (!empty($this->note)) {
            return $this->note;
        }

        if ($this->amount !== null && $this->amount !== '') {
            return "Montant {$this->amount}";
        }

        return "#{$this->uuid}";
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

    public function allocation()
    {
        return $this->belongsTo(
            ClientAllocation::class,
            'client_allocation_uuid',
            'uuid'
        );
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
