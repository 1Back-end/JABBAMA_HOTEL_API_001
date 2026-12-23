<?php

namespace App\Models;

use App\Enums\SupplyStatus;
use App\Enums\SupplyType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Supply extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'supplies';
    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'purchase_order_uuid',
        'warehouse_uuid',
        'supplier_uuid',
        'reference',
        'supply_date',
        'status',
        'notes',
        'scanned_documents',
        'created_by',
        'updated_by',
        'validated_by',
        'partially_validated_by',
        'partial_validation_reason',
        'rejected_by',
        'rejection_reason',
        'type',
        'reason_cancel',
        'cancelled_by',
        'unit_price',
        'transferred_at',
        'transferred_by',
        'receiver_by',
        'unit_price',
        'sell_price',
        'validated_at'
    ];

    protected $casts = [
        'scanned_documents' => 'array',
        'supply_date' => 'datetime',
        'validated_at' => 'datetime',
    ];

    protected $appends = ['scanned_documents_purchase_orders','status_label','type_label'];


    public function getStatusLabelAttribute(): string
    {
        return SupplyStatus::safeLabel($this->status);
    }
    public function getTypeLabelAttribute(): string
    {
        return SupplyType::safeLabel($this->type);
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
                $random = strtoupper(Str::random(7));
                $model->reference = $prefix . $timestamp . $random;
            }
        });

        static::created(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->orderContext();

            $model->recordActivity(
                "Création de l'approvisionnement de stocks « {$model->reference} »{$context}",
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
            $context = $model->orderContext();

            if (array_key_exists('status', $changes)) {
                $status = (string) $model->status;

                $reason = match ($status) {
                    SupplyStatus::REJECTED->value => $model->rejection_reason,
                    SupplyStatus::CANCELLED->value => $model->reason_cancel,
                    SupplyStatus::PARTIALLY_VALIDATED->value => $model->partial_validation_reason,
                    default => null,
                };
                $suffix = $reason ? " (motif : {$reason})" : '';

                $description = match ($status) {
                    SupplyStatus::VALIDATED->value => "Validation complète de l'approvisionnement de stocks « {$model->reference} »{$context}",
                    SupplyStatus::PARTIALLY_VALIDATED->value => "Validation partielle de l'approvisionnement de stocks « {$model->reference} »{$context}{$suffix}",
                    SupplyStatus::REJECTED->value => "Rejet de l'approvisionnement de stocks « {$model->reference} »{$context}{$suffix}",
                    SupplyStatus::CANCELLED->value => "Annulation de l'approvisionnement de stocks « {$model->reference} »{$context}{$suffix}",
                    SupplyStatus::IN_PROGRESS->value => "Mise en cours de l'approvisionnement de stocks « {$model->reference} »{$context}",
                    SupplyStatus::IN_DISCUSS->value => "Mise en discussion de l'approvisionnement de stocks « {$model->reference} »{$context}",
                    SupplyStatus::DRAFT->value => "Remise en brouillon de l'approvisionnement de stocks « {$model->reference} »{$context}",
                    default => "Changement de statut de l'approvisionnement de stocks « {$model->reference} »{$context} (" .
                        SupplyStatus::safeLabel($model->getOriginal('status')) .
                        ' → ' .
                        SupplyStatus::safeLabel($status) . ')',
                };

                $model->recordActivity($description, $actorId);

                $otherChanges = collect($changes)
                    ->except([
                        'status',
                        'validated_by',
                        'validated_at',
                        'partially_validated_by',
                        'partial_validation_reason',
                        'rejected_by',
                        'rejection_reason',
                        'cancelled_by',
                        'reason_cancel',
                        'transferred_by',
                        'transferred_at',
                        'receiver_by',
                        'updated_by',
                    ])
                    ->all();

                if ($otherChanges === []) {
                    return;
                }
            }

            $model->recordActivity(
                "Modification de l'approvisionnement de stocks « {$model->reference} »{$context}",
                $actorId
            );
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->orderContext();
            $description = $model->isForceDeleting()
                ? "Suppression définitive de l'approvisionnement de stocks « {$model->reference} »{$context}"
                : "Suppression de l'approvisionnement de stocks « {$model->reference} »{$context}";

            $model->recordActivity($description, $model->updated_by ?? auth()->id());
        });

        static::restored(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $context = $model->orderContext();

            $model->recordActivity(
                "Restauration de l'approvisionnement de stocks « {$model->reference} »{$context}",
                $model->updated_by ?? auth()->id()
            );
        });
    }

    public function validateSupply(int|string $userId): void
    {
        $this->runWithoutAutoLog(function () use ($userId): void {
            $this->update([
                'status' => SupplyStatus::VALIDATED->value,
                'validated_by' => $userId,
                'validated_at' => now(),
                'updated_by' => $userId,
            ]);
        });

        $context = $this->orderContext();
        $this->recordActivity(
            "Validation complète de l'approvisionnement de stocks « {$this->reference} »{$context}",
            $userId
        );
    }

    public function partiallyValidate(int|string $userId, ?string $reason = null): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $reason): void {
            $payload = [
                'status' => SupplyStatus::PARTIALLY_VALIDATED->value,
                'partially_validated_by' => $userId,
                'updated_by' => $userId,
            ];

            if ($reason !== null && $reason !== '') {
                $payload['partial_validation_reason'] = $reason;
            }

            $this->update($payload);
        });

        $context = $this->orderContext();
        $suffix = $reason ? " (motif : {$reason})" : '';
        $this->recordActivity(
            "Validation partielle de l'approvisionnement de stocks « {$this->reference} »{$context}{$suffix}",
            $userId
        );
    }

    public function reject(int|string $userId, string $reason): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $reason): void {
            $this->update([
                'status' => SupplyStatus::REJECTED->value,
                'rejected_by' => $userId,
                'rejection_reason' => $reason,
                'updated_by' => $userId,
            ]);
        });

        $context = $this->orderContext();
        $this->recordActivity(
            "Rejet de l'approvisionnement de stocks « {$this->reference} »{$context} (motif : {$reason})",
            $userId
        );
    }

    public function cancel(int|string $userId, ?string $reason = null): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $reason): void {
            $payload = [
                'status' => SupplyStatus::CANCELLED->value,
                'cancelled_by' => $userId,
                'updated_by' => $userId,
            ];

            if ($reason !== null && $reason !== '') {
                $payload['reason_cancel'] = $reason;
            }

            $this->update($payload);
        });

        $context = $this->orderContext();
        $suffix = $reason ? " (motif : {$reason})" : '';
        $this->recordActivity(
            "Annulation de l'approvisionnement de stocks « {$this->reference} »{$context}{$suffix}",
            $userId
        );
    }

    public function markTransferred(int|string $userId, int|string|null $receiverId = null): void
    {
        $this->runWithoutAutoLog(function () use ($userId, $receiverId): void {
            $payload = [
                'transferred_by' => $userId,
                'transferred_at' => now(),
                'updated_by' => $userId,
            ];

            if ($receiverId !== null) {
                $payload['receiver_by'] = $receiverId;
            }

            $this->update($payload);
        });

        $context = $this->orderContext();
        $this->recordActivity(
            "Transfert de l'approvisionnement de stocks « {$this->reference} »{$context}",
            $userId
        );
    }

    protected function orderContext(): string
    {
        $orderRef = $this->purchaseOrder?->reference
            ?? ($this->purchase_order_uuid
                ? PurchaseOrder::where('uuid', $this->purchase_order_uuid)->value('reference')
                : null);

        return $orderRef ? " pour la commande « {$orderRef} »" : '';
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

    // 🔗 Relations
    public function purchaseOrder()
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_uuid', 'uuid');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_uuid', 'uuid');
    }
    public function supply()
    {
        return $this->hasMany(Supply::class, 'supply_uuid', 'uuid');
    }

    // 🔗 Relation vers les items de l'approvisionnement
    public function items()
    {
        return $this->hasMany(SupplyItem::class, 'supply_uuid', 'uuid');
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
    public function cancelled(){
        return $this->belongsTo(User::class, 'cancelled_by');
    }
    public function rejector()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
    public function partially_validated()
    {
        return $this->belongsTo(User::class, 'partially_validated_by');
    }
    public function medias(): MorphMany
    {
        return $this->morphMany(Medias::class, 'mediable');
    }
    public function getScannedDocumentsPurchaseOrdersAttribute()
    {
        return $this->medias()
            ->get()
            ->map(function ($media) {
                return [
                    'name' => $media->name,
                    'extension' => $media->extension,
                    'path' => $media->path,
                    'url' => Storage::disk($media->disk)->url($media->path),
                ];
            });
    }

    public function invoices()
    {
        return $this->hasMany(SupplyInvoice::class, 'supply_uuid', 'uuid');
    }
    public function transferredBy()
    {
        return $this->belongsTo(User::class, 'transferred_by');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'receiver_by');
    }
    public function supplySuppliers()
    {
        return $this->hasMany(SupplySupplier::class, 'supply_uuid', 'uuid');

    }
    public function suppliers()
    {
        return $this->belongsToMany(Supplier::class, 'supplier_uuid', 'uuid');
    }








}
