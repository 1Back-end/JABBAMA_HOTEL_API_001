<?php

namespace App\Http\Controllers\Authorization;

use App\Http\Controllers\Controller;
use App\Http\Requests\Authorization\RoleRequest;
use App\Models\Centre;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * @permission_category Gestion des roles
 * @permission_module Gestion des stocks
 * @code_module STOCK
 * @permission_module Gestion du restaurant
 * @code_module RESTAURANT
 * @permission_module Gestion du bar
 * @code_module BAR
 */
class RoleController extends Controller
{
    /**
     * @return JsonResponse
     *
     * @permission RoleController::index
     * @code STOCK, BAR, RESTAURANT
     * @permission_desc Afficher la liste des roles
     */
    public function index(Request $request): JsonResponse
    {
        $auth = auth()->user();
        $perPage = $request->input('limit', 25);
        $page = $request->input('page', 1);

        $query = Role::with([
            'createdBy:id,nom_utilisateur',
            'updatedBy:id,nom_utilisateur',
            'permissions:id,name,description',
        ]);

        if ($search = trim($request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('id', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('guard_name', 'like', "%{$search}%")

                    // 🔹 Permissions
                    ->orWhereHas('permissions', function ($qw) use ($search) {
                        $qw->where('id', 'like', "%{$search}%")
                            ->orWhere('name', 'like', "%{$search}%")
                            ->orWhere('description', 'like', "%{$search}%");
                    });
            });
        }

        $data = $query->latest()->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data'         => $data->items(),
            'current_page' => $data->currentPage(),
            'last_page'    => $data->lastPage(),
            'total'        => $data->total(),
        ]);

    }

    /**
     * @param RoleRequest $request
     * @return JsonResponse
     *
     * @permission RoleController::store
     * @code STOCK, BAR, RESTAURANT
     * @permission_desc Créer un role
     * @throws \Throwable
     */
    public function store(RoleRequest $request)
    {
        DB::beginTransaction();
        try {
            $roleData = $request->validated();
            $roleData['name'] = strtoupper($roleData['name']);
            $role = Role::create($roleData);
            if ($request->input('permissions')) {
                foreach ($request->input('permissions') as $permission) {
                    $role->permissions()->attach($permission['id'], [
                        'created_by' => auth()->id(),
                        'updated_by' => auth()->id(),
                    ]);
                }
            }
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());

            return response()->json([
                'message' => __("Une erreur s'est produite lors de la création du rôle !")
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        DB::commit();

        return response()->json([
            'message' => __("Le rôle a été créé avec succès !")
        ], Response::HTTP_CREATED);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission RoleController::import
     * @code STOCK, BAR, RESTAURANT
     * @permission_desc Importer des rôles et permissions
     * @throws \Throwable
     */
    public function import(Request $request)
    {
        $rolesInput = $request->input('roles', []);

        if (!is_array($rolesInput) || empty($rolesInput)) {
            return response()->json([
                'message' => __("Aucun rôle à importer.")
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $createdCount = 0;
        $updatedCount = 0;
        $errors = [];

        DB::beginTransaction();
        try {
            foreach ($rolesInput as $index => $item) {
                $roleName = strtoupper(trim($item['name'] ?? ''));

                if ($roleName === '' || empty($item['description'])) {
                    $errors[] = [
                        'ligne' => $index + 1,
                        'name' => $roleName ?: null,
                        'message' => __("Les champs 'name' et 'description' sont obligatoires.")
                    ];
                    continue;
                }

                $roleData = [
                    'name' => $roleName,
                    'description' => $item['description'],
                    'accueil_url' => $item['accueil_url'] ?? null,
                ];

                $existingRole = Role::where('name', $roleName)->first();

                if ($existingRole) {
                    $existingRole->update($roleData);
                    $role = $existingRole;
                    $updatedCount++;
                } else {
                    $role = Role::create($roleData);
                    $createdCount++;
                }

                if (!empty($item['permissions']) && is_array($item['permissions'])) {
                    $syncData = [];
                    $authId = auth()->id();

                    foreach ($item['permissions'] as $perm) {
                        $permissionId = is_array($perm) ? ($perm['id'] ?? null) : $perm;

                        if (!is_numeric($permissionId)) {
                            $foundPerm = \App\Models\Permission::where('name', $perm)->first();
                            $permissionId = $foundPerm?->id;
                        }

                        if ($permissionId && \App\Models\Permission::whereKey($permissionId)->exists()) {
                            $syncData[$permissionId] = [
                                'created_by' => $authId,
                                'updated_by' => $authId,
                            ];
                        }
                    }

                    $role->permissions()->sync($syncData);
                }
            }

            if (!empty($errors)) {
                DB::rollBack();

                return response()->json([
                    'message' => __("Erreur lors de l'importation des rôles."),
                    'errors' => $errors,
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            DB::commit();

            return response()->json([
                'message' => __("Importation des rôles et permissions effectuée avec succès !"),
                'created' => $createdCount,
                'updated' => $updatedCount,
            ], Response::HTTP_CREATED);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());

            return response()->json([
                'message' => __("Une erreur s'est produite lors de l'importation des rôles !")
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }



    public function show(Role $role)
    {
        return response()->json([
            'role' => $role->load(['permissions:id,name']),
        ]);
    }

    /**
     * @param RoleRequest $request
     * @param Role $role
     * @return JsonResponse
     *
     * @permission RoleController::update
     * @code STOCK, BAR, RESTAURANT
     * @permission_desc Modifier un role
     * @throws \Throwable
     */
    public function update(RoleRequest $request, Role $role)
    {
        DB::beginTransaction();

        try {
            $data = $request->validated();

            if ($role->id === 1) {
                unset($data['name']);
            } else {
                if (isset($data['name'])) {
                    $data['name'] = strtoupper($data['name']);
                }
            }

            $role->update($data);


            $permissions = collect($request->input('permissions', []))
                ->pluck('id')
                ->toArray();

            $now = now();
            $userId = auth()->id();

            $syncData = [];

            foreach ($permissions as $permissionId) {
                $syncData[$permissionId] = [
                    'created_by' => $userId,
                    'updated_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $role->permissions()->sync($syncData);

            app()[\Spatie\Permission\PermissionRegistrar::class]
                ->forgetCachedPermissions();

            DB::commit();

            return response()->json([
                'message' => __("Mise à jour du rôle effectuée avec succès !"),
                'role' => $role->fresh('permissions'),
                'validated' => $request->validated()
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error($e->getMessage());

            return response()->json([
                'message' => __("Une erreur s'est produite lors de la mise à jour du rôle !"),
                'error' => $e->getMessage() // Optionnel pour le debug
            ], 500);
        }
    }


    /**
     * @param Role $role
     * @param int $activate
     * @return JsonResponse
     *
     * @permission RoleController::activate
     * @code STOCK, BAR, RESTAURANT
     * @permission_desc Activer / Désactiver un role
     */
    public function activate(Role $role, int $activate)
    {
        $role->update([
            'active' => $activate,
        ]);

        return \response()->json([
            'message' => __("Le role a été " . $activate ? 'activé' : 'désactivé' . " avec succès !"),
        ]);
    }

    public function assignRoleToPermission(Role $role, Request $request)
    {
        $request->validate([
            'permission_ids' => ['required', 'array'],
        ]);

        $role->permissions()->syncWithPivotValues($request->input('permission_ids'), [
            'created_by' => auth()->id(),
            'updated_by' => auth()->id()
        ], false);

        return \response()->json([
            'message' => __("Permissions assignées avec succès !")
        ]);
    }

    public function activateRoleToPermission(Role $role, Permission $permission, int $activate)
    {
        $role->permissions()->updateExistingPivot($permission->id, [
            'active' => $activate,
            'updated_by' => auth()->id()
        ]);

        return \response()->json([
            'message' => __("La permission a été " . $activate ? 'activé' : 'désactivé' . " avec succès pour ce rôle !"),
        ]);
    }

    /**
     * @param Role $role
     * @param Request $request
     * @return JsonResponse
     *
     * @permission RoleController::assignRoleToUser
     * @code STOCK, BAR, RESTAURANT
     * @permission_desc Assigner un rôle à un ou plusieurs utilisateurs
     */
    public function assignRoleToUser(Role $role, Request $request)
    {
        $request->validate([
            'user_ids' => ['required', 'array'],
        ]);

        $role->users()->syncWithPivotValues($request->input('user_ids'), [
            'created_by' => auth()->id(),
            'updated_by' => auth()->id()
        ], false);

        return \response()->json([
            'message' => __("Rôle assigné avec succès !")
        ]);
    }

    /**
     * @param Role $role
     * @param User $user
     * @param int $activate
     * @return JsonResponse
     *
     * @permission RoleController::activateRoleToUser
     * @code STOCK, BAR, RESTAURANT
     * @permission_desc Activate / Désactiver un rôle à un utilisateur
     */
    public function activateRoleToUser(Role $role, User $user, int $activate)
    {
        $role->permissions()->updateExistingPivot($user->id, [
            'active' => $activate,
            'updated_by' => auth()->id()
        ]);

        return \response()->json([
            'message' => __("Le rôle a été " . $activate ? 'activé' : 'désactivé' . " avec succès pour cet utilisateur !"),
        ]);
    }
}
