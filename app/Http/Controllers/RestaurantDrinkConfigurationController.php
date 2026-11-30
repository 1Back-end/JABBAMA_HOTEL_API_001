<?php

namespace App\Http\Controllers;

use App\Models\DrinkComposition;
use App\Models\DrinkCompositionItem;
use App\Models\MenuOrder;
use App\Models\RestaurantDrinkConfiguration;
use App\Models\SupplyItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * @permission_category Configuration des boissons
 * @permission_module Gestion du bar
 * @code_module BAR
 */
class RestaurantDrinkConfigurationController extends Controller
{
    /**
     * Display a listing of transformable drinks.
     * @permission RestaurantDrinkConfigurationController::indexTransformable
     * @code BAR
     * @permission_desc Afficher la liste des boissons à préparer
     */
    public function indexTransformable() {}

    /**
     * Display a listing of direct consumption drinks.
     * @permission RestaurantDrinkConfigurationController::indexFinished
     * @code BAR
     * @permission_desc Afficher la liste des boissons prêtes à boire
     */
    public function indexFinished() {}

    public function index(Request $request)
    {
        $user = auth()->user() ?? $request->user();
        $canViewTransformable = $user?->can('RestaurantDrinkConfigurationController::indexTransformable') ?? false;
        $canViewFinished = $user?->can('RestaurantDrinkConfigurationController::indexFinished') ?? false;

        if (!$canViewTransformable && !$canViewFinished) {
            return response()->json([
                'message' => 'Accès non autorisé aux boissons.',
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'total' => 0,
            ], 403);
        }

        $perPage = (int) $request->input('limit', 25);
        $page = (int) $request->input('page', 1);
        $search = trim($request->input('search', ''));
        $status = $request->input('status');

        $query = RestaurantDrinkConfiguration::with([
            'creator',
            'updater',
            'product'
        ])
            ->where(function ($q) use ($canViewTransformable, $canViewFinished) {
                if ($canViewTransformable && $canViewFinished) {
                    $q->where(function ($sub) {
                        $sub->where('is_transformable_product', true)
                            ->orWhere('is_finished_product', true);
                    });
                } elseif ($canViewTransformable) {
                    $q->where('is_transformable_product', true);
                } else {
                    $q->where('is_finished_product', true);
                }
            })
            ->when($request->has('is_active'), function ($query) use ($request) {
                $query->where(
                    'is_active',
                    filter_var(
                        $request->input('is_active'),
                        FILTER_VALIDATE_BOOLEAN
                    )
                );
            })
            ->when(!empty($status), function ($query) use ($status, $canViewTransformable, $canViewFinished) {
                switch ($status) {
                    case 'transformable':
                        if ($canViewTransformable) {
                            $query->where('is_transformable_product', true);
                        } else {
                            $query->whereRaw('1 = 0');
                        }
                        break;
                    case 'finished':
                        if ($canViewFinished) {
                            $query->where('is_finished_product', true);
                        } else {
                            $query->whereRaw('1 = 0');
                        }
                        break;
                }
            })
            ->when(!empty($search), function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('code', 'like', "%{$search}%")
                        ->orWhere('uuid', 'like', "%{$search}%")
                        ->orWhere('product_uuid', 'like', "%{$search}%")
                        ->orWhere('drink_name', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhereHas('product', function ($productQuery) use ($search) {
                            $productQuery->where('name', 'like', "%{$search}%")
                                ->orWhere('code', 'like', "%{$search}%");
                        });
                });
            });

        $config = $query->latest()->paginate($perPage, ['*'], 'page', $page);

        $sortedItems = collect($config->items())
            ->sortBy('display_name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        return response()->json([
            'data' => $sortedItems,
            'current_page' => $config->currentPage(),
            'last_page' => $config->lastPage(),
            'total' => $config->total(),
        ]);
    }

    public function get_sall_drinks_for_restaurants(Request $request)
    {
        $perPage = $request->input('limit', 5);
        $page = $request->input('page', 1);

        $query = RestaurantDrinkConfiguration::with([
            'creator',
            'updater',
            'product'
        ])


            ->when($request->has('is_active'), function ($query) use ($request) {
                $query->where(
                    'is_active',
                    filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN)
                );
            })


            ->when($search = trim($request->input('search')), function ($query) use ($search) {

                $query->where(function ($q) use ($search) {

                    $q->where('code', 'like', "%{$search}%")
                        ->orWhere('uuid', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('drink_name', 'like', "%{$search}%");

                    $q->orWhereHas('product', function ($pq) use ($search) {
                        $pq->where('uuid', 'like', "%{$search}%")
                            ->orWhere('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%")
                            ->orWhere('description', 'like', "%{$search}%");

                    });

                });

            });

        $config = $query->latest()->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data' => $config->items(),
            'current_page' => $config->currentPage(),
            'last_page' => $config->lastPage(),
            'total' => $config->total(),
        ]);
    }

    private function getLastSellPrice(string $product_uuid): ?float
    {
        return SupplyItem::where('product_uuid', $product_uuid)
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->value('sell_price');
    }

    /**
     * Display a listing of the resource.
     * @permission RestaurantDrinkConfigurationController::store
     * @code BAR
     * @permission_desc Créer une boisson prête à boire
     */
    public function store(Request $request)
    {
        $auth = auth()->user();
        DB::beginTransaction();

        try {
            $validated = $request->validate([
                'product_uuid' => ['nullable', 'uuid', 'exists:produits,uuid', 'required_without:drink_name'],
                'drink_name' => ['nullable', 'string', 'required_without:product_uuid'],
                'prices_for_clients_debtor' => ['nullable', 'array'],
                'prices_for_clients_partner' => ['nullable', 'array'],
                'prices_for_clients_free' => ['nullable', 'array'],
                'description' => ['nullable', 'string'],
                'production_cost' => ['nullable', 'numeric'],
                'additional_cost' => ['nullable', 'numeric'],
                'is_active' => ['nullable', 'boolean'],
                'quantity' => ['nullable', 'integer', 'min:0'],
            ]);

            if (!empty($validated['product_uuid'])) {
                $existingConfig = RestaurantDrinkConfiguration::where('product_uuid', $validated['product_uuid'])->first();
                if ($existingConfig) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Cette boisson a déjà une configuration de prix.'
                    ], 400);
                }
            } elseif (!empty($validated['drink_name'])) {
                $existingConfig = RestaurantDrinkConfiguration::where('drink_name', $validated['drink_name'])->first();
                if ($existingConfig) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Cette boisson a déjà une configuration de prix.'
                    ], 400);
                }
            }

            if (!empty($validated['drink_name'])) {
                $validated['is_transformable_product'] = true;
                $validated['is_finished_product'] = false;
            } else {
                $validated['is_transformable_product'] = false;
                $validated['is_finished_product'] = true;
            }

            $validated['prices_for_clients_debtor'] = array_values(
                array_unique(
                    array_filter(
                        $validated['prices_for_clients_debtor'] ?? [],
                        fn ($v) => $v !== null
                    )
                )
            );

            $validated['prices_for_clients_partner'] = array_values(
                array_unique(
                    array_filter(
                        $validated['prices_for_clients_partner'] ?? [],
                        fn ($v) => $v !== null
                    )
                )
            );

            $validated['prices_for_clients_free'] = array_values(
                array_unique(
                    array_filter(
                        $validated['prices_for_clients_free'] ?? [],
                        fn ($v) => $v !== null
                    )
                )
            );

            $validated['created_by'] = $auth->id;
            $validated['has_prices'] = true;

            $config = RestaurantDrinkConfiguration::create($validated);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Configuration enregistrée avec succès',
                'data' => $config
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'validation_error',
                'errors' => $e->errors(),
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Une erreur est survenue lors de la création.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display a listing of the resource.
     * @permission RestaurantDrinkConfigurationController::update
     * @code BAR
     * @permission_desc Modifier une boisson prête à boire
     */
    public function update(Request $request, string $uuid)
    {
        $auth = auth()->user();
        DB::beginTransaction();

        try {
            $config = RestaurantDrinkConfiguration::where('uuid', $uuid)->firstOrFail();

            $validated = $request->validate([
                'product_uuid' => ['nullable', 'uuid', 'exists:produits,uuid', 'required_without:drink_name'],
                'drink_name' => ['nullable', 'string', 'required_without:product_uuid'],
                'prices_for_clients_debtor' => ['nullable', 'array'],
                'prices_for_clients_partner' => ['nullable', 'array'],
                'prices_for_clients_free' => ['nullable', 'array'],
                'description' => ['nullable', 'string'],
                'production_cost' => ['nullable', 'numeric'],
                'additional_cost' => ['nullable', 'numeric'],
                'is_active' => ['nullable', 'boolean'],
            ]);

            if (!empty($validated['product_uuid'])) {
                $exists = RestaurantDrinkConfiguration::where('product_uuid', $validated['product_uuid'])
                    ->where('uuid', '!=', $uuid)
                    ->exists();

                if ($exists) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Ce produit possède déjà une configuration de prix.'
                    ], 400);
                }
                $validated['drink_name'] = null;
            } elseif (!empty($validated['drink_name'])) {
                $exists = RestaurantDrinkConfiguration::where('drink_name', $validated['drink_name'])
                    ->where('uuid', '!=', $uuid)
                    ->exists();

                if ($exists) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Cette boisson possède déjà une configuration de prix.'
                    ], 400);
                }
                $validated['product_uuid'] = null;
            }

            if (!empty($validated['drink_name'])) {
                $validated['is_transformable_product'] = true;
                $validated['is_finished_product'] = false;
            } else {
                $validated['is_transformable_product'] = false;
                $validated['is_finished_product'] = true;
            }

            $validated['prices_for_clients_debtor'] = array_values(
                array_unique(
                    array_filter(
                        $validated['prices_for_clients_debtor'] ?? [],
                        fn ($v) => $v !== null
                    )
                )
            );

            $validated['prices_for_clients_partner'] = array_values(
                array_unique(
                    array_filter(
                        $validated['prices_for_clients_partner'] ?? [],
                        fn ($v) => $v !== null
                    )
                )
            );

            $validated['prices_for_clients_free'] = array_values(
                array_unique(
                    array_filter(
                        $validated['prices_for_clients_free'] ?? [],
                        fn ($v) => $v !== null
                    )
                )
            );

            $validated['updated_by'] = $auth->id;
            $validated['has_prices'] = true;

            $config->update($validated);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Configuration mise à jour avec succès',
                'data' => $config->fresh()
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'validation_error',
                'errors' => $e->errors(),
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Une erreur est survenue lors de la mise à jour.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    /**
     * Display a listing of the resource.
     * @permission RestaurantDrinkConfigurationController::update_status
     * @code BAR
     * @permission_desc Activer/Désactiver une boisson
     */
    public function update_status(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        DB::beginTransaction();

        try {

            $config = RestaurantDrinkConfiguration::findOrFail($uuid);

            $config->update([
                'is_active' => $validated['is_active'],
                'updated_by' => $auth->id,
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Statut mis à jour avec succès',
                'data' => $config
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Erreur lors de la mise à jour du statut : ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display a transformable drink configuration.
     * @permission RestaurantDrinkConfigurationController::showTransformable
     * @code BAR
     * @permission_desc Afficher le détail d'une boisson à préparer
     */
    public function showTransformable() {}

    /**
     * Display a finished drink configuration.
     * @permission RestaurantDrinkConfigurationController::showFinished
     * @code BAR
     * @permission_desc Afficher le détail d'une boisson prête à boire
     */
    public function showFinished() {}

    public function show(string $uuid)
    {
        try {
            $user = auth()->user();
            $canViewTransformable = $user?->can('RestaurantDrinkConfigurationController::showTransformable') ?? false;
            $canViewFinished = $user?->can('RestaurantDrinkConfigurationController::showFinished') ?? false;

            if (!$canViewTransformable && !$canViewFinished) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Accès non autorisé à cette configuration.',
                ], 403);
            }

            $config = RestaurantDrinkConfiguration::with([
                'creator',
                'updater',
                'product',
                'medias',
                'composition.drink',
                'composition.warehouse'
            ])->findOrFail($uuid);

            $isTransformable = (bool) $config->is_transformable_product;
            $isFinished = (bool) $config->is_finished_product;

            $isAuthorizedForItem = ($isTransformable && $canViewTransformable)
                || ($isFinished && $canViewFinished);

            if (!$isAuthorizedForItem) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Vous n\'avez pas la permission de consulter ce type de boisson.',
                ], 403);
            }

            return response()->json([
                'status' => 'success',
                'config' => $config
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Configuration introuvable.'
            ], 404);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Erreur lors de la récupération : ' . $e->getMessage()
            ], 500);
        }
    }

    public function getTransformableProductByUuid($uuid)
    {
        $data = RestaurantDrinkConfiguration::with(['creator','updater','product'])
            ->where('is_transformable_product', true)
            ->where('uuid', $uuid)
            ->first();

        if (!$data) {
            return response()->json([
                'status' => 'error',
                'message' => 'Not found'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data
        ]);
    }

    /**
     * Display a listing of the resource.
     * @permission RestaurantDrinkConfigurationController::upsert
     * @code BAR
     * @permission_desc Confectionner une boisson à préparer
     */
    public function upsert(Request $request, $drinks_restaurant_uuid)
    {
        $request->validate([
            'warehouse_uuid' => 'required|uuid',
            'items' => 'required|array',
            'items.*.product_uuid' => 'required|uuid',
            'items.*.quantity_used' => 'required|numeric|min:0',
        ]);

        $userId = auth()->id();

        DB::beginTransaction();

        try {

            $composition = DrinkComposition::updateOrCreate(
                [
                    'drinks_restaurant_uuid' => $drinks_restaurant_uuid,
                    'warehouse_uuid' => $request->warehouse_uuid,
                ],
                [
                    'updated_by' => $userId,
                    'created_by' => $userId,
                ]
            );

            DrinkCompositionItem::where('drink_composition_uuid', $composition->uuid)->delete();

            foreach ($request->items as $item) {
                DrinkCompositionItem::create([
                    'drink_composition_uuid' => $composition->uuid,
                    'product_uuid' => $item['product_uuid'],
                    'quantity_used' => $item['quantity_used'],
                    'is_optional' => $item['is_optional'] ?? false,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
            }

            $productionCost = $request->input('production_cost', 0);
            $additionalCost = $request->input('additional_cost', 0);
            $productionCostFinal = $productionCost + $additionalCost;

            RestaurantDrinkConfiguration::where('uuid', $drinks_restaurant_uuid)->update([
                'production_cost' => $productionCost,
                'additional_cost' => $additionalCost,
                'production_cost_final' => $productionCostFinal,
                'updated_by' => $userId,
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Composition enregistrée avec succès',
                'data' => $composition->load(['warehouse', 'items'])
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function get_compositions_drinks_by_uuid(string $drinks_restaurant_uuid)
    {
        $DrinksOrder = DrinkComposition::with([
            'drink',
            'items.product',
            'creator',
            'updater',
            'warehouse'
        ])->where('drinks_restaurant_uuid', $drinks_restaurant_uuid)->first();

        if (!$DrinksOrder) {
            return response()->json([
                'success' => false,
                'message' => 'Aucune confection trouvée pour cette boisson.'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'drinks_orders' => $DrinksOrder,
            'message' => 'Composition de boissons récupérée avec succès.'
        ]);
    }

    /**
     * Display a listing of the resource.
     * @permission RestaurantDrinkConfigurationController::storeTransformableByName
     * @code BAR
     * @permission_desc Créer une boisson à préparer
     */
    public function storeTransformableByName(Request $request)
    {
        $auth = auth()->user();
        DB::beginTransaction();

        try {
            $validated = $request->validate([
                'drink_name' => ['required', 'string', 'max:255'],

                'prices_for_clients_debtor' => ['nullable', 'array'],
                'prices_for_clients_partner' => ['nullable', 'array'],
                'prices_for_clients_free' => ['nullable', 'array'],

                'description' => ['nullable', 'string'],
                'is_active' => ['nullable', 'boolean'],
                'default_price' => ['nullable', 'numeric', 'min:0'],
                'image_file' => 'nullable|file|max:2048|mimes:jpg,jpeg,png,svg',
            ]);

            $existingConfig = RestaurantDrinkConfiguration::where('drink_name', $validated['drink_name'])
                ->where('is_transformable_product', true)
                ->first();

            if ($existingConfig) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Cette boisson transformable existe déjà.'
                ], 400);
            }

            $defaultPrice = isset($validated['default_price']) ? $validated['default_price'] : 0;
            $validated['default_price'] = $defaultPrice;

            $filterPrices = function($value) {
                return $value !== null && $value !== '';
            };

            $sanitizeAndCastToString = function($prices) use ($defaultPrice, $filterPrices) {
                $merged = array_merge([$defaultPrice], $prices ?? []);
                $filtered = array_filter($merged, $filterPrices);
                $stringified = array_map('strval', $filtered);

                return array_values(array_unique($stringified));
            };

            $validated['prices_for_clients_debtor'] = $sanitizeAndCastToString($validated['prices_for_clients_debtor'] ?? null);
            $validated['prices_for_clients_partner'] = $sanitizeAndCastToString($validated['prices_for_clients_partner'] ?? null);
            $validated['prices_for_clients_free'] = $sanitizeAndCastToString($validated['prices_for_clients_free'] ?? null);

            $validated['is_transformable_product'] = true;
            $validated['is_finished_product'] = false;

            $validated['created_by'] = $auth->id;
            $validated['has_prices'] = true;

            $config = RestaurantDrinkConfiguration::create($validated);

            if ($request->hasFile('image_file')) {
                $file = $request->file('image_file');
                $filename = time() . '_' . $file->getClientOriginalName();
                $path = $file->store('drinks', 'public');

                $config->medias()->create([
                    'name' => $filename,
                    'disk' => 'public',
                    'path' => $path,
                    'filename' => $filename,
                    'mimetype' => $file->getClientMimeType(),
                    'extension' => $file->getClientOriginalExtension(),
                ]);
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Boisson transformable enregistrée avec succès',
                'data' => $config
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            \Log::error('STORE TRANSFORMABLE ERROR', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display a listing of the resource.
     * @permission RestaurantDrinkConfigurationController::updateTransformableByName
     * @code BAR
     * @permission_desc Modifier une boisson à préparer
     */
    public function updateTransformableByName(Request $request, $uuid)
    {
        $auth = auth()->user();
        DB::beginTransaction();

        try {
            $config = RestaurantDrinkConfiguration::where('uuid', $uuid)
                ->where('is_transformable_product', true)
                ->firstOrFail();

            $validated = $request->validate([
                'drink_name' => ['required', 'string', 'max:255'],

                'prices_for_clients_debtor' => ['nullable', 'array'],
                'prices_for_clients_partner' => ['nullable', 'array'],
                'prices_for_clients_free' => ['nullable', 'array'],

                'description' => ['nullable', 'string'],
                'is_active' => ['nullable', 'boolean'],
                'default_price' => ['nullable', 'numeric', 'min:0'],
            ]);

            if (array_key_exists('default_price', $validated)) {
                $validated['default_price'] = $validated['default_price'] !== null
                    ? (float) $validated['default_price']
                    : null;
            }

            $filterPrices = function($value) {
                return $value !== null && $value !== '';
            };

            $sanitizePrices = function($prices) use ($filterPrices) {
                if ($prices === null) {
                    return null;
                }

                $filtered = array_filter($prices, $filterPrices);
                $stringified = array_map('strval', $filtered);

                return array_values(array_unique($stringified));
            };

            if ($request->has('prices_for_clients_debtor')) {
                $validated['prices_for_clients_debtor'] = $sanitizePrices($request->input('prices_for_clients_debtor'));
            }
            if ($request->has('prices_for_clients_partner')) {
                $validated['prices_for_clients_partner'] = $sanitizePrices($request->input('prices_for_clients_partner'));
            }
            if ($request->has('prices_for_clients_free')) {
                $validated['prices_for_clients_free'] = $sanitizePrices($request->input('prices_for_clients_free'));
            }

            $validated['is_transformable_product'] = true;
            $validated['is_finished_product'] = false;
            $validated['updated_by'] = $auth->id;

            $config->update($validated);

            if ($request->hasFile('image_file')) {
                $oldMedia = $config->medias()->latest()->first();

                if ($oldMedia) {
                    \Storage::disk($oldMedia->disk)->delete($oldMedia->path);
                    $oldMedia->delete();
                }
                $file = $request->file('image_file');
                $filename = time() . '_' . $file->getClientOriginalName();
                $path = $file->store('drinks', 'public');

                $config->medias()->create([
                    'name' => $filename,
                    'disk' => 'public',
                    'path' => $path,
                    'filename' => $filename,
                    'mimetype' => $file->getClientMimeType(),
                    'extension' => $file->getClientOriginalExtension(),
                ]);
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Boisson transformable mise à jour avec succès',
                'data' => $config->fresh()
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Boisson transformable introuvable.'
            ], 404);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }



}
