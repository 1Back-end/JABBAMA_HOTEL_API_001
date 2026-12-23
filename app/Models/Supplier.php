<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Supplier extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $table = 'suppliers';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'ref',
        'first_name',
        'last_name',
        'email',
        'phone_number',
        'phone_number_2',
        'address',
        'cni_number',
        'description',
        'is_active',
        'company_name',
        'company_email',
        'company_phone',
        'created_by',
        'updated_by',
        'full_name'
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($supplier) {
            $supplier->ref = self::generateRef();

            $supplier->full_name = trim(
                ($supplier->first_name ?? '') . ' ' . ($supplier->last_name ?? '')
            );
        });
        static::updating(function ($supplier) {
            $supplier->full_name = trim(
                ($supplier->first_name ?? '') . ' ' . ($supplier->last_name ?? '')
            );
        });
        static::created(function (self $supplier): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $supplier->supplierLabel();
            $actorId = $supplier->created_by ?? auth()->id();

            $supplier->recordActivity("Création du fournisseur « {$label} »", $actorId);
        });
        
        static::updated(function (self $supplier): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $supplier->getChanges();
            unset($changes['updated_at'], $changes['updated_by'], $changes['full_name']);

            if (empty($changes)) {
                return;
            }

            $label = $supplier->supplierLabel();
            $actorId = $supplier->updated_by ?? auth()->id();

            if (array_key_exists('is_active', $changes)) {
                $action = $supplier->is_active ? 'Activation' : 'Désactivation';
                $supplier->recordActivity("{$action} du fournisseur « {$label} »", $actorId);
                return;
            }

            $supplier->recordActivity("Modification du fournisseur « {$label} »", $actorId);
        });

        static::deleted(function (self $supplier): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $supplier->supplierLabel();
            $actorId = $supplier->updated_by ?? auth()->id();

            $description = $supplier->isForceDeleting()
                ? "Suppression définitive du fournisseur « {$label} »"
                : "Suppression du fournisseur « {$label} »";

            $supplier->recordActivity($description, $actorId);
        });
    }
    protected function supplierLabel(): string
    {
        if (!empty($this->company_name)) {
            return $this->company_name;
        }

        $fullName = trim((string) ($this->full_name ?: (($this->first_name ?? '') . ' ' . ($this->last_name ?? ''))));

        return $fullName !== '' ? $fullName : ($this->ref ?? "Fournisseur #{$this->uuid}");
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

    public static function generateRef(): string
    {

        $last = self::withTrashed()->orderBy('created_at', 'desc')->first();
        if ($last && preg_match('/\d+$/', $last->ref, $matches)) {
            $number = (int)$matches[0] + 1;
        } else {
            $number = 1;
        }

        return '#'  . date('Ymd') . str_pad($number, 4, '0', STR_PAD_LEFT);
    }


    public function orders()
    {
        return $this->hasMany(PurchaseOrder::class, 'supplier_uuid', 'uuid');
    }
    public function suppliers()
    {
        return $this->hasMany(SupplySupplier::class, 'supply_uuid', 'uuid')->with('supplier');
    }


}
