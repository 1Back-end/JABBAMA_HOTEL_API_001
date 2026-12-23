<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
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

    public static function record(
        string $description,
        int|string|null $userId = null
    ): self {
        $resolvedUserId = $userId ?? auth()->id();

        return static::create([
            'created_by'   => $resolvedUserId,
            'updated_by'   => $resolvedUserId,
            'description'  => $description,
            'performed_at' => now(),
        ]);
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
