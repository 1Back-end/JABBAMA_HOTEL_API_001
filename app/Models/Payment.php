<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payment extends Model
{
    use SoftDeletes, HasFactory, HasUuids;

    protected $table = 'payments';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected static bool $syncingModule = false;
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'order_menu_restaurant_uuid',
        'total_amount',
        'paid_amount',
        'remaining_amount',
        'status',
        'created_by',
        'updated_by',
        'created_at',
        'updated_at',
        'module',
    ];

    protected $casts = [
        'module' => 'array',
        'status' => PaymentStatus::class,
    ];

    protected static function boot()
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

            $status = $model->resolvedStatus();
            if (! $status) {
                return;
            }

            $label = $model->paymentLabel();
            $actorId = $model->created_by ?? auth()->id();

            $message = match ($status) {
                PaymentStatus::PAID => "Commande soldée « {$label} »",
                PaymentStatus::PARTIALLY_PAID => "Encaissement partiel de la commande « {$label} »",
                PaymentStatus::UNPAID => "Commande impayée « {$label} »",
            };

            $model->recordActivity($message, $actorId);
        });

        static::updated(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $model->getChanges();
            unset($changes['updated_at'], $changes['updated_by'], $changes['module']);

            if (empty($changes) || ! array_key_exists('status', $changes)) {
                return;
            }

            $status = $model->resolvedStatus();
            if (! $status) {
                return;
            }

            $label = $model->paymentLabel();
            $actorId = $model->updated_by ?? auth()->id();

            $message = match ($status) {
                PaymentStatus::PAID => "Commande soldée « {$label} »",
                PaymentStatus::PARTIALLY_PAID => "Encaissement partiel de la commande « {$label} »",
                PaymentStatus::UNPAID => "Annulation de l'encaissement de la commande « {$label} »",
            };

            $model->recordActivity($message, $actorId);
        });
    }

    protected function paymentLabel(): string
    {
        return $this->order?->reference
            ?? $this->order?->code
            ?? "Commande #{$this->uuid}";
    }
    protected function resolvedStatus(): ?PaymentStatus
    {
        if ($this->status instanceof PaymentStatus) {
            return $this->status;
        }

        if (is_string($this->status) && $this->status !== '') {
            return PaymentStatus::tryFrom(strtolower($this->status));
        }

        return null;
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

    public function order()
    {
        return $this->belongsTo(OrderMenuRestaurant::class, 'order_menu_restaurant_uuid', 'uuid');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function updateStatus()
    {
        if ($this->paid_amount <= 0) {
            $this->status = 'unpaid';
        } elseif ($this->paid_amount < $this->total_amount) {
            $this->status = 'partial';
        } else {
            $this->status = 'paid';
        }

        $this->remaining_amount = max(
            0,
            $this->total_amount - $this->paid_amount
        );
    }

    public function regulations()
    {
        return $this->hasMany(PaymentRegulation::class, 'payment_uuid', 'uuid')
            ->orderBy('created_at', 'desc');
    }
}
