<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class RestaurantTable extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $table = 'restaurant_tables';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'code',
        'table_number',
        'capacity',
        'is_available',
        'created_by',
        'updated_by',
        'description'
    ];

    protected $casts = [
        'is_available' => 'boolean',
        'capacity'     => 'integer',
    ];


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
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($Table) {
            $Table->code = self::generateCode();
        });
        static::created(function (self $table): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $table->tableLabel();
            $actorId = $table->created_by ?? auth()->id();

            $table->recordActivity("Création de la table « {$label} »", $actorId);
        });

        static::updated(function (self $table): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $table->getChanges();
            unset($changes['updated_at'], $changes['updated_by']);

            if (empty($changes)) {
                return;
            }

            $label = $table->tableLabel();
            $actorId = $table->updated_by ?? auth()->id();

            if (array_key_exists('is_available', $changes)) {
                $action = $table->is_available ? 'Activation' : 'Désactivation';
                $table->recordActivity("{$action} de la table « {$label} »", $actorId);
                return;
            }

            $table->recordActivity("Modification de la table « {$label} »", $actorId);
        });

        static::deleted(function (self $table): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $table->tableLabel();
            $actorId = $table->updated_by ?? auth()->id();

            $description = $table->isForceDeleting()
                ? "Suppression définitive de la table « {$label} »"
                : "Suppression de la table « {$label} »";

            $table->recordActivity($description, $actorId);
        });
    }
    protected function tableLabel(): string
    {
        if ($this->table_number !== null && $this->table_number !== '') {
            return "{$this->table_number}";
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

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
