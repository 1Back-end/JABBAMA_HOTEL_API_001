<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ActivityLogSystem extends Model
{
    use HasUuids,SoftDeletes,HasFactory;

    protected $table = 'activity_logs_system';

    protected $primaryKey = 'uuid';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'uuid',
        'created_by',
        'updated_by',
        'permission',
        'module_code',
        'description',
        'method',
        'path',
        'status_code',
        'ip_address',
        'user_agent',
        'request_payload',
        'performed_at',
    ];

    protected $casts = [
        'request_payload' => 'array',
        'status_code' => 'integer',
        'performed_at' => 'datetime',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model): void {
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = (string) Str::uuid();
            }

            $authId = auth()->id();

            if ($authId !== null) {
                if (empty($model->created_by)) {
                    $model->created_by = $authId;
                }

                if (empty($model->updated_by)) {
                    $model->updated_by = $authId;
                }
            }
        });

        static::updating(function (self $model): void {
            $authId = auth()->id();

            if ($authId !== null) {
                $model->updated_by = $authId;
            }
        });
    }

    public static function logAction(
        string $description,
        ?string $permission = null,
        ?string $moduleCode = null,
        ?int $statusCode = 200,
        ?string $reference = null,
        ?string $entityType = null,
        ?string $entityUuid = null
    ): ?self {
        try {
            $user = auth()->user();
            $userName = $user?->nom_utilisateur ?? $user?->login ?? '';

            $prefixRef = $reference ? "[{$reference}] " : '';

            return static::create([
                'permission'   => $permission,
                'module_code'  => $moduleCode,
                'reference'    => $reference,
                'entity_type'  => $entityType,
                'entity_uuid'  => $entityUuid,
                'description'  => "{$userName} : {$prefixRef}{$description}",
                'status_code'  => $statusCode,
                'performed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
            return null;
        }
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
