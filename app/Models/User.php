<?php

namespace App\Models;

use App\Models\Trait\UpdatingUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Events\RoleAttached;
use Spatie\Permission\Events\RoleDetached;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, HasRoles, SoftDeletes, HasApiTokens, Notifiable;
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'created_by',
        'updated_by',
        'login',
        'email',
        'password',
        'nom_utilisateur',
        'prenom',
        'status',
        'connexion_counter',
        'password_expiated_at',
        'connected',
        'default',
        'is_super_admin'
    ];

    protected $hidden = [
        'password'
    ];

    protected $casts = [
        'password_expiated_at' => 'datetime'
    ];

    protected static function booted(): void
    {
        parent::booted();

        static::created(function (self $user): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $user->userLabel();
            $actorId = $user->created_by ?? auth()->id();

            $user->recordActivity("Ajout de l'utilisateur « {$label} »", $actorId);
        });

        static::updated(function (self $user): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $user->getChanges();
            unset(
                $changes['updated_at'],
                $changes['updated_by'],
                $changes['connexion_counter'],
                $changes['connected'],
                $changes['remember_token']
            );

            if (empty($changes)) {
                return;
            }

            $label = $user->userLabel();
            $actorId = $user->updated_by ?? auth()->id();

            if (array_key_exists('status', $changes)) {
                $action = $user->isUserActive() ? 'Activation' : 'Désactivation';
                $user->recordActivity("{$action} de l'utilisateur « {$label} »", $actorId);
                return;
            }

            $user->recordActivity("Modification de l'utilisateur « {$label} »", $actorId);
        });

        static::deleted(function (self $user): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $user->userLabel();
            $actorId = $user->updated_by ?? auth()->id();

            $description = $user->isForceDeleting()
                ? "Suppression définitive de l'utilisateur « {$label} »"
                : "Suppression de l'utilisateur « {$label} »";

            $user->recordActivity($description, $actorId);
        });
    }

    protected function isUserActive(): bool
    {
        $status = $this->status;

        if (is_bool($status)) {
            return $status;
        }

        if (is_numeric($status)) {
            return (int) $status === 1;
        }

        return in_array(strtolower((string) $status), ['active', 'actif', 'enabled', '1', 'true'], true);
    }

    protected function userLabel(): string
    {
        $fullName = trim(($this->prenom ?? '') . ' ' . ($this->nom_utilisateur ?? ''));

        return $fullName !== ''
            ? $fullName
            : ($this->login ?? $this->email ?? "ID #{$this->id}");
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



    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }


    public function createRoles(): HasMany
    {
        return $this->hasMany(Role::class, 'created_by');
    }

    public function updateRoles(): HasMany
    {
        return $this->hasMany(Role::class, 'updated_by');
    }

    public function roles(): BelongsToMany
    {
        $relation = $this->morphToMany(
            config('permission.models.role'),
            'model',
            config('permission.table_names.model_has_roles'),
            config('permission.column_names.model_morph_key'),
            app(PermissionRegistrar::class)->pivotRole
        )->withPivot(['created_by', 'updated_by', 'active'])
            ->withTimestamps();

        if (!app(PermissionRegistrar::class)->teams) {
            return $relation;
        }

        $teamsKey = app(PermissionRegistrar::class)->teamsKey;
        $relation->withPivot($teamsKey);
        $teamField = config('permission.table_names.roles') . '.' . $teamsKey;

        return $relation->wherePivot($teamsKey, getPermissionsTeamId())
            ->where(fn($q) => $q->whereNull($teamField)->orWhere($teamField, getPermissionsTeamId()));
    }

    /**
     * Get the permissions that belong to the user.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function permissions(): BelongsToMany
    {
        $relation = $this->morphToMany(
            config('permission.models.permission'),
            'model',
            config('permission.table_names.model_has_permissions'),
            config('permission.column_names.model_morph_key'),
            app(PermissionRegistrar::class)->pivotPermission
        )->withPivot(['created_by', 'updated_by', 'active'])
            ->withTimestamps();

        if (!app(PermissionRegistrar::class)->teams) {
            return $relation;
        }

        $teamsKey = app(PermissionRegistrar::class)->teamsKey;
        $relation->withPivot($teamsKey);

        return $relation->wherePivot($teamsKey, getPermissionsTeamId());
    }

    public function hasRoleName($roleName)
    {
        return $this->roles()->pluck('name')->contains($roleName);
    }
    public function warehouses()
    {
        return $this->belongsToMany(Warehouse::class, 'warehouse_managers', 'user_id', 'warehouse_uuid')
            ->withTimestamps()
            ->withPivot(['uuid'])
            ->using(WarehouseManager::class);
    }
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_uuid', 'uuid');
    }


}
