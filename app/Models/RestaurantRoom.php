<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class RestaurantRoom extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'code',
        'rooms_number',
        'description',
        'type',
        'capacity',
        'is_active',
        'created_by',
        'updated_by',
        'floor_uuid',
    ];

    protected $casts = [
        'capacity' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (! $model->uuid) {
                $model->code = self::generateCode();
            }
        });

        static::created(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $model->roomLabel();
            $actorId = $model->created_by ?? auth()->id();

            $model->recordActivity("Création de la chambre « {$label} »", $actorId);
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

            $label = $model->roomLabel();
            $actorId = $model->updated_by ?? auth()->id();

            if (array_key_exists('is_active', $changes)) {
                $action = $model->is_active ? 'Activation' : 'Désactivation';
                $model->recordActivity("{$action} de la chambre « {$label} »", $actorId);
                return;
            }

            $model->recordActivity("Modification de la chambre « {$label} »", $actorId);
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $model->roomLabel();
            $actorId = $model->updated_by ?? auth()->id();

            $description = $model->isForceDeleting()
                ? "Suppression définitive de la chambre « {$label} »"
                : "Suppression de la chambre « {$label} »";

            $model->recordActivity($description, $actorId);
        });
    }

    protected function roomLabel(): string
    {
        if ($this->rooms_number !== null && $this->rooms_number !== '') {
            return "{$this->rooms_number}";
        }

        return $this->code ?: "#{$this->uuid}";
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

    public static function generateCode(): string
    {
        $datePart = now()->format('Ydm');
        $prefix = '#' . $datePart;
        $last = self::withTrashed()->orderBy('created_at', 'desc')->first();

        if ($last && preg_match('/(\d{8})$/', $last->code, $matches)) {
            $number = (int) $matches[1] + 1;
        } else {
            $number = 1;
        }

        do {
            $generatedCode = $prefix . str_pad($number, 8, '0', STR_PAD_LEFT);
            $exists = self::withTrashed()->where('code', $generatedCode)->exists();

            if ($exists) {
                $number++;
            }
        } while ($exists);

        return $generatedCode;
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function floor()
    {
        return $this->belongsTo(Floor::class, 'floor_uuid');
    }
}
