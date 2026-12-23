<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class RestaurantPartner extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $table = 'restaurant_partners';
    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected static bool $loggingActivity = false;

    protected $fillable = [
        'uuid',
        'code',
        'first_name',
        'last_name',
        'full_name',
        'email',
        'phone_number',
        'second_phone_number',
        'address',
        'logo',
        'description',
        'active',
        'created_by',
        'updated_by',
        'cni_number',
        'is_whatsapp',
        'is_second_whatsapp',
        'amount_allocated',
        'amount_allocated_total',
    ];

    protected $casts = [
        'active' => 'boolean',
        'is_whatsapp' => 'boolean',
        'is_second_whatsapp' => 'boolean',
    ];

    protected $appends = ['logo_partners'];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($partenaire) {

            if (! $partenaire->code) {
                $partenaire->code = self::generateCode();
            }

            if (empty($partenaire->full_name)) {
                $partenaire->full_name = strtoupper(trim($partenaire->first_name . ' ' . ($partenaire->last_name ?? '')));
            }
        });

        static::updating(function ($partenaire) {
            $partenaire->full_name = strtoupper(trim($partenaire->first_name . ' ' . ($partenaire->last_name ?? '')));
        });

        static::created(function (self $partenaire): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $partenaire->partnerLabel();
            $actorId = $partenaire->created_by ?? auth()->id();

            $partenaire->recordActivity("Création du partenaire « {$label} »", $actorId);
        });

        static::updated(function (self $partenaire): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $partenaire->getChanges();
            unset($changes['updated_at'], $changes['updated_by'], $changes['full_name']);

            if (empty($changes)) {
                return;
            }

            $label = $partenaire->partnerLabel();
            $actorId = $partenaire->updated_by ?? auth()->id();

            if (array_key_exists('active', $changes)) {
                $action = $partenaire->active ? 'Activation' : 'Désactivation';
                $partenaire->recordActivity("{$action} du partenaire « {$label} »", $actorId);
                return;
            }

            $partenaire->recordActivity("Modification du partenaire « {$label} »", $actorId);
        });

        static::deleted(function (self $partenaire): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $partenaire->partnerLabel();
            $actorId = $partenaire->updated_by ?? auth()->id();

            $description = $partenaire->isForceDeleting()
                ? "Suppression définitive du partenaire « {$label} »"
                : "Suppression du partenaire « {$label} »";

            $partenaire->recordActivity($description, $actorId);
        });
    }

    protected function partnerLabel(): string
    {
        $fullName = trim((string) ($this->full_name ?: (($this->first_name ?? '') . ' ' . ($this->last_name ?? ''))));

        if ($fullName !== '') {
            return $fullName;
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

    /** ===========================
     *  CODE GENERATOR
     *  =========================== */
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

    public function getLogoPartnersAttribute()
    {
        $media = $this->medias()->first(); // premier média
        if ($media) {
            return Storage::disk($media->disk)->url($media->path);
        }

        return null;
    }

    public function medias(): MorphMany
    {
        return $this->morphMany(Medias::class, 'mediable');
    }
}
