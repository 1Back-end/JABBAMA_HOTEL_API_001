<?php

namespace App\Models;

use App\Enums\PurchaseOrdersStatus;
use App\Enums\PurchaseOrdersType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class PurchaseOrder extends Model
{
    use SoftDeletes, HasFactory,HasUuids;

    protected $table = 'purchase_orders';
    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected static bool $loggingActivity = false;

    protected $fillable = [
        'reference',
        'type',
        'status',
        'warehouse_from',
        'warehouse_to',
        'supplier_uuid',
        'notes',
        'created_by',
        'updated_by',
        'approved_by',
        'approved_at',
        'closed_at',
        'transfered_by',
        'transfered_at',
        'motif_rejet',
        'unit_price',
        'parent_uuid',
        'is_parent',
    ];
    protected $appends = ['status_label','type_label'];

    public function getStatusLabelAttribute(): string
    {
        return PurchaseOrdersStatus::safeLabel($this->status);
    }
    public function getTypeLabelAttribute(): string
    {
        return PurchaseOrdersType::safeLabel($this->type);
    }

    public static function boot(): void
    {
        parent::boot();

        static::creating(function ($model) {
            $prefix = '#';
            $timestamp = now()->format('ymdHi');

            $random = strtoupper(Str::random(7));
            $model->reference = $prefix . $timestamp . $random;
            $model->uuid = (string) Str::uuid();
        });

        static::created(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $model->recordActivity(
                "Création de la commande de stocks « {$model->reference} »",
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

            $actorId = $model->updated_by;

            if (array_key_exists('status', $changes)) {
                $status = (string) $model->status;
                $motif = $model->motif_rejet ? " (motif : {$model->motif_rejet})" : '';

                $description = match ($status) {
                    PurchaseOrdersStatus::VALIDATED->value => "Validation de la commande de stocks « {$model->reference} »",
                    PurchaseOrdersStatus::REJECTED->value => "Rejet de la commande de stocks « {$model->reference} »{$motif}",
                    PurchaseOrdersStatus::CANCEL->value => "Annulation de la commande de stocks « {$model->reference} »{$motif}",
                    PurchaseOrdersStatus::CLOSED->value => "Clôture de la commande de stocks « {$model->reference} »",
                    PurchaseOrdersStatus::PARTIALLY_CLOSED->value => "Clôture partielle de la commande de stocks « {$model->reference} »",
                    PurchaseOrdersStatus::OPEN->value => "Transfert de la commande de stocks « {$model->reference} »",
                    PurchaseOrdersStatus::IN_DISCUSS->value => "Mise en discussion de la commande de stocks « {$model->reference} »",
                    PurchaseOrdersStatus::DRAFT->value => "Remise en brouillon de la commande de stocks « {$model->reference} »",
                    default => "Changement de statut de la commande de stocks « {$model->reference} » (" .
                        PurchaseOrdersStatus::safeLabel($model->getOriginal('status')) .
                        ' → ' .
                        PurchaseOrdersStatus::safeLabel($status) . ')',
                };

                $model->recordActivity($description, $actorId);

                $otherChanges = collect($changes)
                    ->except([
                        'status',
                        'approved_by',
                        'approved_at',
                        'closed_at',
                        'transfered_by',
                        'transfered_at',
                        'motif_rejet',
                        'updated_by',
                    ])
                    ->all();

                if ($otherChanges === []) {
                    return;
                }
            }

            $model->recordActivity("Modification de la commande de stocks « {$model->reference} »", $actorId);
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $description = $model->isForceDeleting()
                ? "Suppression définitive de la commande de stocks « {$model->reference} »"
                : "Suppression de la commande de stocks « {$model->reference} »";

            $model->recordActivity($description, $model->updated_by ?? auth()->id());
        });

        static::restored(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $model->recordActivity(
                "Restauration de la commande de stocks « {$model->reference} »",
                $model->updated_by ?? auth()->id()
            );
        });
    }

    public function approve(int|string $userId): void
    {
        $this->runWithoutAutoLog(function () use ($userId): void {
            $this->update([
                'status' => PurchaseOrdersStatus::VALIDATED->value,
                'approved_by' => $userId,
                'approved_at' => now(),
                'updated_by' => $userId,
            ]);
        });

        $this->recordActivity("Validation de la commande de stocks « {$this->reference} »", $userId);
    }

    public function reject(int|string $userId, string $motif): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $motif): void {
            $this->update([
                'status' => PurchaseOrdersStatus::REJECTED->value,
                'motif_rejet' => $motif,
                'updated_by' => $userId,
            ]);
        });

        $this->recordActivity("Rejet de la commande de stocks « {$this->reference} » (motif : {$motif})", $userId);
    }

    public function cancel(int|string $userId, ?string $motif = null): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $motif): void {
            $payload = [
                'status' => PurchaseOrdersStatus::CANCEL->value,
                'updated_by' => $userId,
            ];

            if ($motif !== null && $motif !== '') {
                $payload['motif_rejet'] = $motif;
            }

            $this->update($payload);
        });

        $suffix = $motif ? " (motif : {$motif})" : '';
        $this->recordActivity("Annulation de la commande de stocks « {$this->reference} »{$suffix}", $userId);
    }

    public function close(int|string $userId, bool $partial = false): void
    {
        $status = $partial
            ? PurchaseOrdersStatus::PARTIALLY_CLOSED
            : PurchaseOrdersStatus::CLOSED;

        $this->runWithoutAutoLog(function () use ($userId, $status): void {
            $this->update([
                'status' => $status->value,
                'closed_at' => now(),
                'updated_by' => $userId,
            ]);
        });

        $label = $partial ? 'Clôture partielle' : 'Clôture';
        $this->recordActivity("{$label} de la commande de stocks « {$this->reference} »", $userId);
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


    public function items()
    {
        return $this->hasMany(PurchaseOrderItem::class, 'purchase_order_uuid', 'uuid');
    }


    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_uuid', 'uuid');
    }

    public function warehouseFrom()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_from', 'uuid');
    }

    public function warehouseTo()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_to', 'uuid');
    }


    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by','id');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by','id');
    }
    public function transfered()
    {
        return $this->belongsTo(User::class, 'transfered_by');
    }


    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
    public function medias(): MorphMany
    {
        return $this->morphMany(Medias::class, 'mediable');
    }
    public function children()
    {
        return $this->hasMany(PurchaseOrder::class, 'parent_uuid', 'uuid');
    }

    public function parent()
    {
        return $this->belongsTo(PurchaseOrder::class, 'parent_uuid', 'uuid');
    }



}
?>
