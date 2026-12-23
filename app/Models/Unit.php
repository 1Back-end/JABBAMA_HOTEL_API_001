<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Unit extends Model
{
    use SoftDeletes,HasFactory,HasUuids;

    protected $table = 'units';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'code',
        'name',
        'abbreviation',
        'description',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];


    protected static function boot()
    {
        parent::boot();
        static::creating(function ($unit) {
            $unit->code = self::generateCode();
        });
        static::created(function (self $unit): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $unit->unitLabel();
            $actorId = $unit->created_by ?? auth()->id();

            $unit->recordActivity("Ajout de l'unité « {$label} »", $actorId);
        });

        static::updated(function (self $unit): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $unit->getChanges();
            unset($changes['updated_at'], $changes['updated_by']);

            if (empty($changes)) {
                return;
            }

            $label = $unit->unitLabel();
            $actorId = $unit->updated_by ?? auth()->id();

            if (array_key_exists('is_active', $changes)) {
                $action = $unit->is_active ? 'Activation' : 'Désactivation';
                $unit->recordActivity("{$action} de l'unité « {$label} »", $actorId);
                return;
            }

            $unit->recordActivity("Modification de l'unité « {$label} »", $actorId);
        });

        static::deleted(function (self $unit): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $unit->unitLabel();
            $actorId = $unit->updated_by ?? auth()->id();

            $description = $unit->isForceDeleting()
                ? "Suppression définitive de l'unité « {$label} »"
                : "Suppression de l'unité « {$label} »";

            $unit->recordActivity($description, $actorId);
        });
    }

    protected function unitLabel(): string
    {
        $name = $this->name ?: 'Unité';

        return $this->code ? "{$name} [{$this->code}]" : $name;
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



    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
    public static function generateCode(): string
    {
        $last = self::withTrashed()->orderBy('created_at', 'desc')->first();
        if ($last && preg_match('/\d+$/', $last->code, $matches)) {
            $number = (int)$matches[0] + 1;
        } else {
            $number = 1;
        }

        return '#' . str_pad($number, 4, '0', STR_PAD_LEFT);
    }
    //
}
