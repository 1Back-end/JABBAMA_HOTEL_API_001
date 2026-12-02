<?php

namespace App\Http\Controllers;

use App\Enums\MenuOrderStatus;
use App\Enums\PurchaseOrdersStatus;
use App\Enums\StockAdjustmentAction;
use App\Enums\StocksAdjustmentStatus;
use App\Enums\StocksDeductionsStatus;
use App\Enums\SupplyStatus;
use App\Models\ComplementVirtualTemp;
use App\Models\Product;
use App\Models\ProductPoint;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockDeductionItem;
use App\Models\SupplyItem;
use App\Models\VirtualOrderMenuRestaurant;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @permission_category Gestion des articles
 * @permission_module Gestion des stocks
 * @code_module STOCK
 */
class ProductController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @permission ProductController::index
     * @code STOCK
     * @permission_desc Afficher la liste des articles
     */
    public function index(Request $request)
    {
        $auth = auth()->user();
        $perPage = (int) $request->input('limit', 25);
        $page = (int) $request->input('page', 1);

        $pointUuid = $request->input('point_uuid');

        $query = Product::with([
            'creator',
            'updater',
            'category',
            'unitMeasure',
            'subCategories',
            'medias',
            'points' => function ($q) use ($auth, $pointUuid) {
                if (!$auth->is_super_admin) {
                    $q->whereHas('managers', function ($m) use ($auth) {
                        $m->where('warehouse_managers.user_id', $auth->id)
                            ->whereNull('warehouse_managers.deleted_at');
                    });
                }

                if ($pointUuid && $pointUuid !== 'all') {
                    $q->where('warehouses.uuid', $pointUuid);
                }
            }
        ]);

        if (!$auth->is_super_admin) {
            $query->whereHas('points', function ($q) use ($auth, $pointUuid) {
                $q->whereHas('managers', function ($m) use ($auth) {
                    $m->where('warehouse_managers.user_id', $auth->id)
                        ->whereNull('warehouse_managers.deleted_at');
                });

                if ($pointUuid && $pointUuid !== 'all') {
                    $q->where('warehouses.uuid', $pointUuid);
                }
            });
        } elseif ($pointUuid && $pointUuid !== 'all') {
            $query->whereHas('points', function ($q) use ($pointUuid) {
                $q->where('warehouses.uuid', $pointUuid);
            });
        }

        if ($request->filled('category_uuid')) {
            $query->where('category_uuid', $request->category_uuid);
        }

        if ($request->filled('unit_uuid')) {
            $query->where('unit_uuid', $request->unit_uuid);
        }

        if ($search = trim($request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhereHas('unitMeasure', fn ($u) => $u->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('category', fn ($c) => $c->where('name', 'like', "%{$search}%"));
            });
        }

        $products = $query->orderBy('name', 'asc')
            ->paginate(
                perPage: $perPage,
                page: $page
            );

        return response()->json([
            'data'         => $products->items(),
            'current_page' => $products->currentPage(),
            'last_page'    => $products->lastPage(),
            'total'        => $products->total(),
        ]);
    }


    /**
     * Display a listing of the resource.
     * @permission ProductController::store
     * @code STOCK
     * @permission_desc Créer un article
     */
    public function store(Request $request)
    {
        $auth = auth()->user();

        DB::beginTransaction();

        try {
            // Validation des champs
            $validated = $request->validate([
                'name' => 'required|string|max:255|unique:produits,name',
                'description' => 'nullable|string',
                'category_uuid' => 'nullable|exists:categories,uuid',
                'unit_uuid' => 'nullable|exists:units,uuid',
                'purchase_price' => 'nullable|numeric|min:0',
                'sale_price' => 'nullable|numeric|min:0',
                'stock_quantity' => 'nullable|integer|min:0',
                'minimum_stock' => 'required|integer|min:0',
                'sub_categories' => 'nullable|array',
                'sub_categories.*' => 'exists:sub_categories,uuid',
                'points' => 'nullable|array',
                'points.*.uuid' => 'required|exists:warehouses,uuid',
                'points.*.quantity' => 'nullable|integer|min:0',
                'image_file' => 'nullable|file|max:2048|mimes:jpg,jpeg,png,svg',
                'category_json' => 'nullable|array',
                'category_json.*' => 'string',
            ], [
                'name.required' => 'Le nom du produit est obligatoire.',
                'name.unique' => 'Ce nom de produit existe déjà.',
                'minimum_stock.required' => 'Le stock minimal est obligatoire.',
                'category_uuid.exists' => 'La catégorie sélectionnée n\'existe pas.',
                'unit_uuid.exists' => 'L\'unité de mesure sélectionnée n\'existe pas.',
                'sub_categories.*.exists' => 'Une sous-catégorie sélectionnée est invalide.',
                'points.*.uuid.exists' => 'Un point de dépôt sélectionné est invalide.',
                'points.*.quantity.min' => 'La quantité pour chaque point doit être au moins 0.',
                'image_file.max' => 'La taille maximale de l\'image du produit doit être de 2Mo',
                'image_file.mimes' => 'L\'image du produit doit être de type jpg, jpeg, png ou svg',
            ]);

            $validated['created_by'] = $auth->id;

            $product = Product::create($validated);

            if (!empty($validated['sub_categories'])) {
                $pivotData = [];
                foreach ($validated['sub_categories'] as $sub_uuid) {
                    $pivotData[$sub_uuid] = [
                        'is_active' => true,
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                    ];
                }
                $product->subCategories()->sync($pivotData);
            }

            if (!empty($validated['points'])) {
                $pivotData = [];
                foreach ($validated['points'] as $point) {
                    $pivotData[$point['uuid']] = [
                        'quantity' => $point['quantity'] ?? 0,
                        'stocks_minimal' => $point['stocks_minimal'] ?? $validated['minimum_stock'], // prend la valeur envoyée pour chaque point ou le minimum_stock global
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                    ];
                }
                $product->points()->sync($pivotData);
            }

            if ($request->hasFile('image_file')) {
                $file = $request->file('image_file');
                $filename = time() . '_' . $file->getClientOriginalName();
                $path = $file->store('products', 'public');

                $product->medias()->create([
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
                'success' => true,
                'message' => "Le produit '{$product->name}' a été créé avec succès !",
                'product' => $product->load(['subCategories', 'points']),
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur de validation. Veuillez vérifier les champs saisis.',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Impossible de créer le produit pour le moment. Veuillez réessayer plus tard.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display a listing of the resource.
     * @permission ProductController::update_status
     * @code STOCK
     * @permission_desc Activer/Désactiver un article
     */
    public function update_status(Request $request, $uuid)
    {
        $auth = auth()->user();

        try {
            $product = Product::findOrFail($uuid);

            $request->validate([
                'is_active' => 'required|boolean',
            ], [
                'is_active.required' => 'Le statut du produit est obligatoire.',
                'is_active.boolean' => 'Le statut doit être vrai ou faux.',
            ]);

            $product->is_active = $request->is_active;
            $product->updated_by = $auth->id;
            $product->save();

            $statusText = $product->is_active ? 'activé' : 'désactivé';

            return response()->json([
                'success' => true,
                'message' => "Le produit '{$product->name}' a été {$statusText} avec succès !",
                'product' => $product
            ], 200);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur de validation. Veuillez vérifier le statut fourni.',
                'errors' => $e->errors()
            ], 422);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Produit introuvable.',
            ], 404);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de mettre à jour le statut du produit pour le moment. Veuillez réessayer plus tard.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Display a listing of the resource.
     * @permission ProductController::show
     * @code STOCK
     * @permission_desc Afficher le détail d'un article
     */
    public function show($uuid)
    {
        try {
            $product = Product::with(['category', 'unitMeasure', 'creator', 'updater','subCategories','points'])
                ->findOrFail($uuid);

            return response()->json([
                'success' => true,
                'message' => "Détails du produit '{$product->name}' récupérés avec succès.",
                'data' => $product
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Produit introuvable.',
            ], 404);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de récupérer les détails du produit pour le moment. Veuillez réessayer plus tard.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Display a listing of the resource.
     * @permission ProductController::update
     * @code STOCK
     * @permission_desc Modifier un article
     */
    public function update_products(Request $request, $uuid)
    {
        $auth = auth()->user();
        DB::beginTransaction();

        try {
            $product = Product::where('uuid', $uuid)->firstOrFail();

            $validated = $request->validate([
                'name' => 'required|string|max:255|unique:produits,name,' . $product->uuid . ',uuid',
                'description' => 'nullable|string',
                'category_uuid' => 'nullable|exists:categories,uuid',
                'unit_uuid' => 'nullable|exists:units,uuid',
                'purchase_price' => 'nullable|numeric|min:0',
                'sale_price' => 'nullable|numeric|min:0',
                'stock_quantity' => 'nullable|integer|min:0',
                'minimum_stock' => 'required|integer|min:0',
                'sub_categories' => 'nullable|array',
                'sub_categories.*' => 'exists:sub_categories,uuid',
                'points' => 'nullable|array',
                'points.*.uuid' => 'required|exists:warehouses,uuid',
                'points.*.quantity' => 'nullable|integer|min:0',
                'points.*.stocks_minimal' => 'nullable|integer|min:0',
                'image_file' => 'nullable|file|max:2048|mimes:jpg,jpeg,png,svg',
                'category_json' => 'nullable|array',
                'category_json.*' => 'string',
            ], [
                'name.required' => 'Le nom du produit est obligatoire.',
                'name.unique' => 'Ce nom de produit existe déjà.',
                'minimum_stock.required' => 'Le stock minimal est obligatoire.',
            ]);

            $validated['updated_by'] = $auth->id;
            $product->update($validated);


            $subCategories = $request->input('sub_categories', []);
            $pivotSub = [];
            foreach ($subCategories as $sub_uuid) {
                $pivotSub[$sub_uuid] = [
                    'is_active' => true,
                    'updated_by' => $auth->id,
                ];
            }
            $product->subCategories()->sync($pivotSub);

            $points = $request->input('points', []);
            $existingUuids = $product->points()
                ->withPivot('is_active')
                ->get()
                ->pluck('pivot.point_uuid')
                ->toArray();
            $incomingUuids = collect($points)->pluck('uuid')->toArray();

            $removedUuids = array_diff($existingUuids, $incomingUuids);

            foreach ($removedUuids as $removedUuid) {
                $product->points()->updateExistingPivot(
                    $removedUuid,
                    [
                        'is_active' => 0,
                        'updated_by' => $auth->id,
                    ]
                );
            }

            foreach ($points as $point) {

                $pointUuid = $point['uuid'];

                $existingPivot = $product->points()
                    ->withPivot('quantity', 'stocks_minimal')
                    ->wherePivot('point_uuid', $pointUuid)
                    ->first();


                if ($existingPivot) {

                    $product->points()->updateExistingPivot(
                        $pointUuid,
                        [
                            'quantity' => array_key_exists('quantity', $point)
                                ? $point['quantity']
                                : $existingPivot->pivot->quantity,

                            'stocks_minimal' => array_key_exists('stocks_minimal', $point)
                                ? $point['stocks_minimal']
                                : $existingPivot->pivot->stocks_minimal,

                            'is_active' => 1,
                            'updated_by' => $auth->id,
                        ]
                    );

                } else {
                    $product->points()->attach(
                        $pointUuid,
                        [
                            'quantity' => $point['quantity'] ?? 0,
                            'stocks_minimal' => $point['stocks_minimal'] ?? $validated['minimum_stock'],
                            'is_active' => 1,
                            'updated_by' => $auth->id,
                        ]
                    );
                }
            }
            if ($request->hasFile('image_file')) {
                $product->medias()->delete();

                $file = $request->file('image_file');
                $filename = time() . '_' . $file->getClientOriginalName();
                $path = $file->store('products', 'public');

                $product->medias()->create([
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
                'success' => true,
                'message' => "Le produit '{$product->name}' a été mis à jour avec succès.",
                'product' => $product->load(['subCategories', 'points', 'medias']),
            ], 200);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la mise à jour.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display a listing of the resource.
     * @permission ProductController::destroy
     * @code STOCK
     * @permission_desc Supprimer un article
     */
    public function destroy(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $request->validate([
            'password' => 'required|string'
        ]);

        if (!Hash::check($request->password, $auth->password)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Mot de passe incorrect.'
            ], 422);
        }

        $product = Product::findOrFail($uuid);

        $used = $product->purchaseOrderItems()->exists();

        if ($used) {
            return response()->json([
                'status' => 'error',
                'message' => "Impossible de supprimer ce produit car il est déjà utilisé dans des commandes."
            ], 409);
        }

        // Supprime l'entrepôt
        $product->forceDelete();

        return response()->json([
            'success' => true,
            'message' => "Produit a été supprimé avec succès."
        ]);
        //
    }

    /**
     * Display a listing of the resource.
     * @permission ProductController::export_products_by_points_uuid
     * @code STOCK
     * @permission_desc Imprimer l'inventaire des articles par entrepots en PDF
     */
    public function export_products_by_points_uuid(Request $request, ?string $warehouse_uuid = null)
    {
        try {

            if ($warehouse_uuid && $warehouse_uuid !== 'all') {

                $warehouse = Warehouse::where('uuid', $warehouse_uuid)->first();

                if (!$warehouse) {
                    return response()->json([
                        'message' => 'Entrepôt introuvable'
                    ], 404);
                }

                $product_points = ProductPoint::with([
                    'product.unitMeasure',
                    'product.category',
                    'point',
                    'creator',
                    'updater'
                ])
                    ->where('point_uuid', $warehouse_uuid)
                    ->get();

                if ($product_points->isEmpty()) {
                    return response()->json([
                        'message' => 'Aucun article trouvé pour cet entrepôt'
                    ], 404);
                }

                $fileName = 'INVENTAIRE-DE-L-ENTREPOT-'
                    . strtoupper($warehouse->name) . '-'
                    . now()->format('YmdHis') . '.pdf';

                $folderPath = 'storage/inventory-warehouse/' . $warehouse->uuid;
            }

            else {

                $product_points = ProductPoint::select(
                    'produit_uuid',
                    DB::raw('SUM(quantity) as quantity'),
                    DB::raw('MAX(stocks_minimal) as stocks_minimal')
                )
                    ->with([
                        'product.unitMeasure',
                        'product.category'
                    ])
                    ->groupBy('produit_uuid')
                    ->get();

                if ($product_points->isEmpty()) {
                    return response()->json([
                        'message' => 'Aucun article trouvé'
                    ], 404);
                }

                $warehouse = null;

                $fileName = 'INVENTAIRE-DE-TOUS-LES-ENTREPOTS-'
                    . now()->format('YmdHis') . '.pdf';

                $folderPath = 'storage/inventory-warehouse/all';
            }

            if (!is_dir($folderPath)) {
                mkdir($folderPath, 0755, true);
            }

            $filePath = $folderPath . '/' . $fileName;

            $data = [
                'warehouse'      => $warehouse,
                'product_points' => $product_points,
            ];

            $footer = 'pdfs.reports.factures.footer';

            save_browser_shot_pdf(
                view: 'pdfs.inventory-warehouse.inventory-warehouse',
                data: $data,
                folderPath: $folderPath,
                path: $filePath,
                margins: [10, 10, 10, 10],
                footer: $footer
            );

            $pdfContent = file_get_contents($filePath);

            return response()->json([
                'base64'   => base64_encode($pdfContent),
                'filename' => $fileName,
                'url'      => $filePath,
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Erreur lors de la génération du PDF',
                'details' => $e->getMessage(),
            ], 500);
        }
    }



    /**
     * Display a listing of the resource.
     * @permission ProductController::print_inventory_by_day_and_warehouses
     * @code STOCK
     * @permission_desc Imprimer l'inventaire des articles par entrepots en PDF par période
     */
    public function print_inventory_by_day_and_warehouses(Request $request, ?string $warehouse_uuid = null)
    {
        try {
            $warehouse_uuid = $warehouse_uuid ?? $request->query('warehouse_uuid');

            $end_date = $request->filled('end_date')
                ? Carbon::createFromFormat('d-m-Y', $request->end_date)->endOfDay()
                : now()->endOfDay();

            $warehouse_uuids = $warehouse_uuid === 'all'
                ? Warehouse::pluck('uuid')->toArray()
                : Warehouse::where('uuid', $warehouse_uuid)->pluck('uuid')->toArray();

            if (empty($warehouse_uuids)) {
                return response()->json(['status' => 'error', 'message' => 'Entrepôt introuvable'], 404);
            }

            $warehouses = Warehouse::whereIn('uuid', $warehouse_uuids)->get();

            // Approvisionnements externes par entrepôt et produit
            $supplies = SupplyItem::join('supplies', 'supply_items.supply_uuid', '=', 'supplies.uuid')
                ->whereIn('supplies.status', [SupplyStatus::VALIDATED, SupplyStatus::PARTIALLY_VALIDATED])
                ->where('supplies.supply_date', '<=', $end_date)
                ->where('supplies.type', 'internal')
                ->whereIn('supplies.warehouse_uuid', $warehouse_uuids)
                ->whereNull('supply_items.deleted_at')
                ->whereNull('supplies.deleted_at')
                ->select('supplies.warehouse_uuid', 'supply_items.product_uuid', DB::raw('SUM(supply_items.quantity_supplied) as total'))
                ->groupBy('supplies.warehouse_uuid', 'supply_items.product_uuid')
                ->get()
                ->groupBy('warehouse_uuid')
                ->map(fn ($rows) => $rows->pluck('total', 'product_uuid'));

            // Approvisionnements internes par entrepôt et produit
            $internalSupplies = SupplyItem::join('supplies', 'supply_items.supply_uuid', '=', 'supplies.uuid')
                ->whereIn('supplies.status', [SupplyStatus::VALIDATED, SupplyStatus::PARTIALLY_VALIDATED])
                ->where('supplies.supply_date', '<=', $end_date)
                ->where('supplies.type', 'internal')
                ->whereIn('supplies.warehouse_uuid', $warehouse_uuids)
                ->whereNull('supply_items.deleted_at')
                ->whereNull('supplies.deleted_at')
                ->select('supplies.warehouse_uuid', 'supply_items.product_uuid', DB::raw('SUM(supply_items.quantity_supplied) as total'))
                ->groupBy('supplies.warehouse_uuid', 'supply_items.product_uuid')
                ->get()
                ->groupBy('warehouse_uuid')
                ->map(fn ($rows) => $rows->pluck('total', 'product_uuid'));

            // Ajustements par entrepôt, produit et action
            $adjustments = StockAdjustmentItem::join('stock_adjustments as adjustments', 'stock_adjustments_items.stock_adjustment_uuid', '=', 'adjustments.uuid')
                ->whereIn('adjustments.warehouse_uuid', $warehouse_uuids)
                ->where('adjustments.status', StocksAdjustmentStatus::VALIDATED->value)
                ->where('adjustments.created_at', '<=', $end_date)
                ->whereNull('stock_adjustments_items.deleted_at')
                ->whereNull('adjustments.deleted_at')
                ->select(
                    'adjustments.warehouse_uuid',
                    'stock_adjustments_items.product_uuid',
                    'adjustments.action',
                    DB::raw('SUM(stock_adjustments_items.quantity) as total')
                )
                ->groupBy('adjustments.warehouse_uuid', 'stock_adjustments_items.product_uuid', 'adjustments.action')
                ->get()
                ->groupBy('warehouse_uuid')
                ->map(fn ($rows) => $rows->groupBy('product_uuid'));

            // Déductions par entrepôt et produit
            $deductions = StockDeductionItem::join('stocks_deductions', 'stocks_deductions_items.stocks_deduction_uuid', '=', 'stocks_deductions.uuid')
                ->whereIn('stocks_deductions.warehouse_uuid', $warehouse_uuids)
                ->where('stocks_deductions.status', StocksDeductionsStatus::VALIDATED->value)
                ->where('stocks_deductions.created_at', '<=', $end_date)
                ->whereNull('stocks_deductions_items.deleted_at')
                ->whereNull('stocks_deductions.deleted_at')
                ->select('stocks_deductions.warehouse_uuid', 'stocks_deductions_items.product_uuid', DB::raw('SUM(stocks_deductions_items.quantity) as total'))
                ->groupBy('stocks_deductions.warehouse_uuid', 'stocks_deductions_items.product_uuid')
                ->get()
                ->groupBy('warehouse_uuid')
                ->map(fn ($rows) => $rows->pluck('total', 'product_uuid'));

            // Ventes par entrepôt et produit
            $sales = VirtualOrderMenuRestaurant::whereIn('warehouse_uuid', $warehouse_uuids)
                ->where('status', MenuOrderStatus::DELIVERED->value)
                ->where('created_at', '<=', $end_date)
                ->select('warehouse_uuid', 'product_uuid', DB::raw('SUM(quantity_reserved) as total'))
                ->groupBy('warehouse_uuid', 'product_uuid')
                ->get()
                ->groupBy('warehouse_uuid')
                ->map(fn ($rows) => $rows->pluck('total', 'product_uuid'));

            // Compléments par entrepôt et produit
            $complements = ComplementVirtualTemp::whereIn('warehouse_uuid', $warehouse_uuids)
                ->where('status', MenuOrderStatus::DELIVERED->value)
                ->where('created_at', '<=', $end_date)
                ->select('warehouse_uuid', 'product_uuid', DB::raw('SUM(menu_quantity) as total'))
                ->groupBy('warehouse_uuid', 'product_uuid')
                ->get()
                ->groupBy('warehouse_uuid')
                ->map(fn ($rows) => $rows->pluck('total', 'product_uuid'));

            $all_products = Product::with(['unitMeasure', 'category'])
                ->when($warehouse_uuid !== 'all', function ($query) use ($warehouse_uuids) {
                    $query->whereIn('uuid', function ($sub) use ($warehouse_uuids) {
                        $sub->select('produit_uuid')
                            ->from('produit_point')
                            ->whereIn('point_uuid', $warehouse_uuids)
                            ->whereNull('deleted_at');
                    });
                })
                ->get()
                ->filter(fn ($product) => $product !== null)
                ->sortBy(fn ($product) => mb_strtolower(trim($product->name ?? $product->label ?? ''), 'UTF-8'))
                ->values();

            $inventories_by_warehouse = $warehouses->map(function ($wh) use (
                $all_products,
                $supplies,
                $internalSupplies,
                $adjustments,
                $deductions,
                $sales,
                $complements
            ) {
                $whUuid = $wh->uuid;
                $isPrimary = (bool) ($wh->is_primary ?? false);

                $whSupplies         = $supplies->get($whUuid, collect());
                $whInternalSupplies = $internalSupplies->get($whUuid, collect());
                $whAdjustments      = $adjustments->get($whUuid, collect());
                $whDeductions       = $deductions->get($whUuid, collect());
                $whSales            = $sales->get($whUuid, collect());
                $whComplements      = $complements->get($whUuid, collect());

                $productPoints = $all_products->map(function ($product) use (
                    $wh,
                    $isPrimary,
                    $whSupplies,
                    $whInternalSupplies,
                    $whAdjustments,
                    $whDeductions,
                    $whSales,
                    $whComplements
                ) {
                    $uuid = $product->uuid;

                    $prodDeducted         = (float) $whDeductions->get($uuid, 0);
                    $prodSales            = (float) $whSales->get($uuid, 0);
                    $prodComplements      = (float) $whComplements->get($uuid, 0);
                    $prodInternal         = (float) $whInternalSupplies->get($uuid, 0);
                    $prodExternalSupplies = (float) $whSupplies->get($uuid, 0);

                    $prodAdjusts  = $whAdjustments->get($uuid, collect());
                    $prodAdjPlus  = (float) $prodAdjusts->where('action', StockAdjustmentAction::AJUSTEMENT_PLUS->value)->sum('total');
                    $prodAdjMinus = (float) $prodAdjusts->where('action', StockAdjustmentAction::AJUSTEMENT_MOINS->value)->sum('total');
                    $prodAvaries  = (float) $prodAdjusts->where('action', StockAdjustmentAction::AVARIE->value)->sum('total');

                    if ($isPrimary) {
                        // Entrepôt principal : approvisionnements internes retirés du stock
                        $totalIn  = $prodExternalSupplies + $prodAdjPlus;
                        $totalOut = $prodInternal + $prodAdjMinus + $prodAvaries + $prodDeducted + $prodSales + $prodComplements;
                    } else {
                        // Autres entrepôts : approvisionnements internes ajoutés au stock
                        $totalIn  = $prodInternal + $prodAdjPlus;
                        $totalOut = $prodAdjMinus + $prodAvaries + $prodDeducted + $prodSales + $prodComplements;
                    }

                    $finalQuantity = $totalIn - $totalOut;

                    return (object) [
                        'produit_uuid' => $uuid,
                        'product'      => $product,
                        'quantity'     => max(0, $finalQuantity),
                    ];
                })->values();

                return (object) [
                    'warehouse'      => $wh,
                    'product_points' => $productPoints,
                    'total_quantity' => $productPoints->sum('quantity'),
                ];
            })->values();

            $all_products_points = $warehouse_uuid !== 'all'
                ? ($inventories_by_warehouse->first()->product_points ?? collect())
                : $all_products->map(function ($product) use ($inventories_by_warehouse) {
                    $uuid = $product->uuid;
                    $totalQty = $inventories_by_warehouse->sum(function ($inv) use ($uuid) {
                        $item = $inv->product_points->firstWhere('produit_uuid', $uuid);
                        return $item ? $item->quantity : 0;
                    });

                    return (object) [
                        'produit_uuid' => $uuid,
                        'product'      => $product,
                        'quantity'     => $totalQty,
                    ];
                })->values();

            $fileName = $warehouse_uuid === 'all'
                ? 'INVENTAIRE-GLOBAL-' . now()->format('YmdHis') . '.pdf'
                : 'INVENTAIRE-ENTREPOT-' . strtoupper($warehouses->first()->name ?? 'ENTREPOT') . '-' . now()->format('YmdHis') . '.pdf';

            $folderPath = $warehouse_uuid === 'all'
                ? 'storage/inventory_warehouses_day'
                : 'storage/inventory_warehouse_day/' . $warehouses->first()->uuid;

            if (!is_dir($folderPath)) {
                mkdir($folderPath, 0755, true);
            }

            $filePath = $folderPath . '/' . $fileName;

            $data = [
                'warehouse'                => $warehouse_uuid === 'all' ? null : $warehouses->first(),
                'warehouses'               => $warehouses,
                'is_all_warehouses'        => $warehouse_uuid === 'all',
                'product_points'           => $all_products_points,
                'inventories_by_warehouse' => $inventories_by_warehouse,
                'end_date'                 => $end_date,
            ];

            save_browser_shot_pdf(
                view: 'pdfs.inventory_warehouse_day.inventory_warehouse_day',
                data: $data,
                folderPath: $folderPath,
                path: $filePath,
                margins: [5, 5, 5, 5],
                footer: 'pdfs.reports.factures.footer'
            );

            return response()->json([
                'status'   => 'success',
                'base64'   => base64_encode(file_get_contents($filePath)),
                'filename' => $fileName,
                'url'      => $filePath,
                'data'     => $data
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Erreur lors de la génération de l\'inventaire',
                'details' => $e->getMessage(),
                'line'    => $e->getLine()
            ], 500);
        }
    }


    public function getLastSellPriceForProduct($product_uuid)
    {
        $item = SupplyItem::where('product_uuid', $product_uuid)
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->with('product')
            ->first();

        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => 'Aucun enregistrement trouvé pour ce produit.'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'product_uuid' => $item->product_uuid,
                'product_name' => $item->product?->name,
                'sell_price'   => $item->sell_price,
                'date'         => $item->created_at,
            ]
        ]);
    }



























}
