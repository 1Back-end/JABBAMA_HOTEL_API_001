<?php

namespace App\Http\Controllers;

use App\DTO\PassationsFilterData;
use App\DTO\PurchaseOrderFilterData;
use App\DTO\StockAdjustmentFilterData;
use App\Enums\StockAdjustmentAction;
use App\Exports\PurchaseOrdersExport;
use App\Exports\StockAdjustmentsExport;
use App\Models\Passation;
use App\Models\PdfDocument;
use App\Models\Product;
use App\Models\ProductPoint;
use App\Models\PurchaseOrder;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;

use App\Models\Trait\LogsActivity;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

/**
 * @permission_category Gestion des régularisations de stocks
 * @permission_module Gestion des stocks
 * @code_module STOCK
 */
class StockAdjustmentController extends Controller
{
    use LogsActivity;

    protected static function auditModuleCode(): string
    {
        return 'STOCK_ADJUSTMENT';
    }
    public function typeStockAdjustment()
    {
        return response()->json([
            'status' => 'success',
            'data'   => StockAdjustmentAction::TO_ARRAY(),
        ]);
    }
    private function createAndMarkAsRead(array $data)
    {
        $data['is_read'] = false;
        $data['read_at'] = now();

        $data['purchase_order_uuid'] = $data['purchase_order_uuid'] ?? null;
        $data['stock_adjustments_uuid'] = $data['stock_adjustments_uuid'] ?? null;

        \App\Models\DecisionalNotification::create($data);
    }

    private function sendStockAdjustmentNotifications(
        string $stockAdjustmentUuid,
        int $userId,
        string $status,
        string $message,
        array $managerIds = [],
        ?string $warehouseUuid = null
    ): void {
        if (empty($managerIds)) {
            return;
        }

        $createdBy = auth()->id() ?? $userId;

        foreach ($managerIds as $managerId) {
            $notificationData = [
                'stock_adjustments_uuid' => $stockAdjustmentUuid,
                'warehouse_uuid'         => $warehouseUuid,
                'manager_id'           => $managerId,
                'status'               => $status,
                'message'              => $message,
                'user_id'              => $userId,
                'is_read'              => false,
                'is_stock_adjustment'   => true,
                'created_by'           => $createdBy,
            ];

            \App\Models\PurchaseOrderNotification::create($notificationData);
            $this->createAndMarkAsRead($notificationData);
        }
    }

    /**
     * Create a stock adjustment for damaged items (avarie).
     * @permission StockAdjustmentController::storeAvarie
     * @code STOCK
     * @permission_desc Créer une régularisation de stocks en avarie
     */
    public function storeAvarie() {}

    /**
     * Create a stock adjustment for stock increase (augmentation).
     * @permission StockAdjustmentController::storeIncrease
     * @code STOCK
     * @permission_desc Créer une régularisation de stocks en augmentation
     */
    public function storeIncrease() {}

    /**
     * Create a stock adjustment for stock decrease (suppression).
     * @permission StockAdjustmentController::storeDecrease
     * @code STOCK
     * @permission_desc Créer une régularisation de stocks en suppression
     */
    public function storeDecrease() {}

    public function store(Request $request)
    {
        $auth = auth()->user();

        $data = $request->validate([
            'warehouse_uuid'        => 'required|exists:warehouses,uuid',
            'notes'                 => 'nullable|string',
            'comment'               => 'nullable|string',
            'action'                => [
                'required',
                'integer',
                Rule::in(array_column(StockAdjustmentAction::cases(), 'value')),
            ],
            'items'                 => 'required|array|min:1',
            'items.*.product_uuid'  => 'required|exists:produits,uuid',
            'items.*.quantity'      => 'required|integer|min:1',
        ]);
        $actionValue = (int) $data['action'];

        $requiredPermission = match ($actionValue) {
            StockAdjustmentAction::AVARIE->value           => 'StockAdjustmentController::storeAvarie',
            StockAdjustmentAction::AJUSTEMENT_PLUS->value  => 'StockAdjustmentController::storeIncrease',
            StockAdjustmentAction::AJUSTEMENT_MOINS->value => 'StockAdjustmentController::storeDecrease',
            default                                        => null,
        };

        if (!$auth || !$requiredPermission || !$auth->can($requiredPermission)) {
            return response()->json([
                'status'              => 'error',
                'message'             => 'Vous n\'avez pas la permission d\'effectuer cette régularisation de stock.',
                'permission_required' => $requiredPermission,
            ], 403);
        }

        DB::beginTransaction();

        try {
            $adjustment = StockAdjustment::create([
                'warehouse_uuid' => $data['warehouse_uuid'],
                'notes'          => $data['notes'],
                'comment'        => $data['comment'] ?? null,
                'action'         => $data['action'],
                'status'         => 'pending',
                'created_by'     => $auth->id,
                'updated_by'     => $auth->id,
            ]);

            foreach ($data['items'] as $item) {
                StockAdjustmentItem::create([
                    'stock_adjustment_uuid' => $adjustment->uuid,
                    'product_uuid'          => $item['product_uuid'],
                    'quantity'              => $item['quantity'],
                    'created_by'            => $auth->id,
                    'updated_by'            => $auth->id,
                ]);
            }

            $actionLabel = StockAdjustmentAction::LABEL((int) $data['action']);
            $reference   = $adjustment->reference ?? $adjustment->uuid;

            $message = sprintf(
                'Nouvelle régularisation de stock (%s - %s) en attente de validation.',
                $adjustment->reference ?? $adjustment->uuid,
                $actionLabel
            );

            $this->sendStockAdjustmentNotifications(
                stockAdjustmentUuid: $adjustment->uuid,
                userId: $auth->id,
                status: 'pending',
                message: $message,
                managerIds: [$auth->id],
                warehouseUuid: $data['warehouse_uuid']
            );

            $this->logBusinessAction(
                description: "Création d'une régularisation de stock ({$actionLabel}) en attente de validation.",
                reference: $reference,
                entityType: 'stock_adjustment',
                entityUuid: $adjustment->uuid,
                permission: $requiredPermission,
                statusCode: 201
            );

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => 'Ajustement créé (en attente de validation).',
                'data'    => $adjustment->load('items'),
            ], 201);

        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Erreur lors de la création.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display a listing of the resource.
     * @permission StockAdjustmentController::update
     * @code STOCK
     * @permission_desc Modifier une régularisation de stocks
     */
    public function update(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $adjustment = StockAdjustment::where('uuid', $uuid)->firstOrFail();

        if ($adjustment->status !== 'pending') {
            return response()->json([
                'message' => 'Impossible de modifier un ajustement déjà validé.'
            ], 403);
        }

        $data = $request->validate([
            'warehouse_uuid'        => 'required|exists:warehouses,uuid',
            'action'                => [
                'required',
                'integer',
                Rule::in(array_column(StockAdjustmentAction::cases(), 'value')),
            ],
            'notes'                => 'nullable|string',
            'items'                => 'required|array|min:1',
            'items.*.product_uuid' => 'required|exists:produits,uuid',
            'items.*.quantity'     => 'required|integer|min:1',
        ]);

        $actionValue = (int) $data['action'];

        $requiredPermission = match ($actionValue) {
            StockAdjustmentAction::AVARIE->value           => 'StockAdjustmentController::storeAvarie',
            StockAdjustmentAction::AJUSTEMENT_PLUS->value  => 'StockAdjustmentController::storeIncrease',
            StockAdjustmentAction::AJUSTEMENT_MOINS->value => 'StockAdjustmentController::storeDecrease',
            default                                        => null,
        };

        if (!$auth || !$requiredPermission || !$auth->can($requiredPermission)) {
            return response()->json([
                'status'              => 'error',
                'message'             => 'Vous n\'avez pas la permission d\'effectuer cette régularisation de stock.',
                'permission_required' => $requiredPermission,
            ], 403);
        }

        DB::beginTransaction();

        try {
            $adjustment->update([
                'warehouse_uuid' => $data['warehouse_uuid'],
                'action'          => $data['action'],
                'notes'      => $data['notes'],
                'updated_by' => $auth->id,
                'status'     => 'pending',
            ]);

            $adjustment->items()->delete();

            foreach ($data['items'] as $item) {
                StockAdjustmentItem::create([
                    'stock_adjustment_uuid' => $adjustment->uuid,
                    'product_uuid'          => $item['product_uuid'],
                    'quantity'              => $item['quantity'],
                    'created_by'            => $auth->id,
                    'updated_by'            => $auth->id,
                ]);
            }
            $actionLabel = StockAdjustmentAction::LABEL((int) $data['action']);

            $message = sprintf(
                'Régularisation de stock (%s - %s) mise à jour, en attente de validation.',
                $adjustment->reference ?? $adjustment->uuid,
                $actionLabel
            );

            $this->sendStockAdjustmentNotifications(
                stockAdjustmentUuid: $adjustment->uuid,
                userId: $auth->id,
                status: 'pending',
                message: $message,
                managerIds: [$auth->id],
                warehouseUuid: $data['warehouse_uuid']
            );

            DB::commit();

            return response()->json([
                'message' => 'Ajustement modifié avec succès.',
                'data'    => $adjustment->load('items'),
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Erreur lors de la modification.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Create a stock adjustment for damaged items (avarie).
     * @permission StockAdjustmentController::indexAvarie
     * @code STOCK
     * @permission_desc Afficher la liste des régularisations de stocks en avarie
     */
    public function indexAvarie() {}

    /**
     * Create a stock adjustment for stock increase (augmentation).
     * @permission StockAdjustmentController::indexIncrease
     * @code STOCK
     * @permission_desc Afficher la liste des régularisations de stocks en augmentation
     */
    public function indexIncrease() {}

    /**
     * Create a stock adjustment for stock decrease (suppression).
     * @permission StockAdjustmentController::indexDecrease
     * @code STOCK
     * @permission_desc Afficher la liste des régularisations de stocks en suppression
     */
    public function indexDecrease() {}

    public function index(Request $request)
    {
        $auth = auth()->user();
        $perPage = $request->input('limit', 25);
        $page = $request->input('page', 1);

        $allowedActions = collect([
            StockAdjustmentAction::AVARIE->value           => 'StockAdjustmentController::indexAvarie',
            StockAdjustmentAction::AJUSTEMENT_PLUS->value  => 'StockAdjustmentController::indexIncrease',
            StockAdjustmentAction::AJUSTEMENT_MOINS->value => 'StockAdjustmentController::indexDecrease',
        ])
            ->filter(fn(string $permission) => $auth && $auth->can($permission))
            ->keys()
            ->map(fn($val) => (int) $val)
            ->values()
            ->all();

        $stock_adjustment = StockAdjustment::with([
            'warehouse',
            'items.product',
            'creator',
            'updater',
            'validator',
        ])->whereIn('action', $allowedActions);
        if ($request->filled('status')) {
            $stock_adjustment->where('status', $request->status);
        }
        if ($request->has('action') && $request->action !== null && $request->action !== '') {
            $stock_adjustment->where('action', $request->action);
        }
        if ($request->filled('warehouse_uuid')) {
            $stock_adjustment->where('warehouse_uuid', $request->warehouse_uuid);
        }
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $start_date = \Illuminate\Support\Carbon::parse($request->input('start_date'))->startOfDay();
            $end_date = Carbon::parse($request->input('end_date'))->endOfDay();

            $stock_adjustment->whereBetween('created_at', [$start_date, $end_date]);
        } else {
            $stock_adjustment->whereDate('created_at', Carbon::today());
        }

        if (!$auth->is_super_admin) {
            $stock_adjustment->where(function ($q) use ($auth) {
                $q->whereHas('warehouse.managers', function ($qw) use ($auth) {
                    $qw->where('warehouse_managers.user_id', $auth->id)
                        ->whereNull('warehouse_managers.deleted_at');
                })
                    ->orWhere('created_by', $auth->id);
            });
        }

        if ($search = trim($request->input('search'))) {
            $stock_adjustment->where(function ($q) use ($search) {
                $q->where('uuid', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhere('comment', 'like', "%{$search}%")
                    ->orWhere('action', 'like', "%{$search}%")
                    ->orWhere('reference', 'like', "%{$search}%")


                    ->orWhereHas('warehouse', function ($qw) use ($search) {
                        $qw->where('name', 'like', "%{$search}%")
                            ->orWhere('uuid', 'like', "%{$search}%")
                            ->orWhere('ref', 'like', "%{$search}%")
                            ->orWhere('address', 'like', "%{$search}%")
                            ->orWhere('stock_type', 'like', "%{$search}%");
                    })

                    ->orWhereHas('creator', function ($qc) use ($search) {
                        $qc->where('nom_utilisateur', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('login', 'like', "%{$search}%")
                            ->orWhere('id', 'like', "%{$search}%");
                    })

                    ->orWhereHas('updater', function ($qu) use ($search) {
                        $qu->where('nom_utilisateur', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('login', 'like', "%{$search}%")
                            ->orWhere('id', 'like', "%{$search}%");
                    })

                    ->orWhereHas('validator', function ($qv) use ($search) {
                        $qv->where('nom_utilisateur', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('login', 'like', "%{$search}%")
                            ->orWhere('id', 'like', "%{$search}%");
                    })

                    ->orWhereHas('items.product', function ($qp) use ($search) {
                        $qp->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%")
                            ->orWhere('description', 'like', "%{$search}%")
                            ->orWhere('uuid', 'like', "%{$search}%");
                    });
            });
        }

        // 🔹 Pagination
        $data = $stock_adjustment->latest()->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data'         => $data->items(),
            'current_page' => $data->currentPage(),
            'last_page'    => $data->lastPage(),
            'total'        => $data->total(),
        ]);


    }

    /**
     * Display a listing of the resource.
     * @permission StockAdjustmentController::show
     * @code STOCK
     * @permission_desc Afficher les détails d'une régularisation de stocks
     */
    public function show($uuid)
    {
        try {
            $stock_adjustment = StockAdjustment::with([
                'warehouse',
                'items.product',
                'creator',
                'updater',
                'validator',
            ])
                ->where('uuid', $uuid)
                ->firstOrFail();

            $sortedItems = $stock_adjustment->items->sortBy(function ($item) {
                return $item->product->name ?? '';
            })->values();

            $stock_adjustment->setRelation('items', $sortedItems);

            return response()->json([
                'status' => 'success',
                'stock_adjustment' => $stock_adjustment,
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Ajustement de stock introuvable.',
            ], 404);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => "Impossible de récupérer les détails de l'ajustement de stock pour le moment. Veuillez réessayer plus tard.",
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display a listing of the resource.
     * @permission StockAdjustmentController::cancel_stock_adjustment
     * @code STOCK
     * @permission_desc Annuler une régularisation de stocks
     */
    public function cancel_stock_adjustment(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $request->validate([
            'password' => 'required|string',
        ]);

        if (!Hash::check($request->password, $auth->password)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Mot de passe incorrect.',
            ], 422);
        }

        $stockAdjustment = StockAdjustment::where('uuid', $uuid)->firstOrFail();

        if ($stockAdjustment->status === 'cancelled') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Cet ajustement de stock est déjà annulé.',
            ], 403);
        }

        if ($stockAdjustment->status !== 'pending') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Impossible d\'annuler un ajustement déjà traité.',
            ], 403);
        }

        DB::beginTransaction();

        try {
            $stockAdjustment->update([
                'status'       => 'cancelled',
                'updated_by'   => $auth->id,
                'cancelled_by' => $auth->id,
                'cancelled_at' => now(),
            ]);

            $actionLabel = StockAdjustmentAction::LABEL((int) $stockAdjustment->action);

            $message = sprintf(
                'Régularisation de stock (%s - %s) annulée.',
                $stockAdjustment->reference ?? $stockAdjustment->uuid,
                $actionLabel
            );

            $this->sendStockAdjustmentNotifications(
                stockAdjustmentUuid: $stockAdjustment->uuid,
                userId: $auth->id,
                status: 'cancelled',
                message: $message,
                managerIds: [$auth->id],
                warehouseUuid: $stockAdjustment->warehouse_uuid
            );

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => 'Ajustement de stock annulé avec succès.',
                'order'   => $stockAdjustment->fresh(),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'status'  => 'error',
                'message' => 'Erreur lors de l\'annulation.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display a listing of the resource.
     * @permission StockAdjustmentController::destroy
     * @code STOCK
     * @permission_desc Supprimer une régularisation de stocks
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

        $adjustment = StockAdjustment::with('items')
            ->where('uuid', $uuid)
            ->firstOrFail();

        $reference    = $adjustment->reference ?? $adjustment->uuid;
        $wasValidated = $adjustment->status === 'validated';
        $actionLabel  = StockAdjustmentAction::LABEL((int) $adjustment->action);

        DB::beginTransaction();

        try {

            if ($adjustment->status === 'validated') {

                foreach ($adjustment->items as $item) {

                    $productPoint = ProductPoint::where('produit_uuid', $item->product_uuid)
                        ->where('point_uuid', $adjustment->warehouse_uuid)
                        ->first();

                    if (!$productPoint) continue;

                    try {
                        $actionEnum = StockAdjustmentAction::from($adjustment->action);
                    } catch (\ValueError $e) {
                        continue;
                    }

                    switch ($actionEnum) {
                        case StockAdjustmentAction::AJUSTEMENT_PLUS:
                            $productPoint->quantity -= $item->quantity;
                            break;

                        case StockAdjustmentAction::AVARIE:
                        case StockAdjustmentAction::AJUSTEMENT_MOINS:
                            $productPoint->quantity += $item->quantity;
                            break;
                    }

                    $productPoint->save();
                }
            }

            $adjustment->delete();

            DB::commit();

            $description = $wasValidated
                ? "Suppression d'une régularisation de stock ({$actionLabel}) avec restauration du stock."
                : "Suppression d'une régularisation de stock ({$actionLabel}).";

            $this->logBusinessAction(
                description: $description,
                reference: $reference,
                entityType: 'stock_adjustment',
                entityUuid: $adjustment->uuid,
                statusCode: 200
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Ajustement supprimé et stock restauré avec succès.'
            ]);

        } catch (\Throwable $e) {

            DB::rollBack();

            return response()->json([
                'status'  => 'error',
                'message' => 'Erreur lors de la suppression.',
                'details' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Display a listing of the resource.
     * @permission StockAdjustmentController::validated_stock_adjustment
     * @code STOCK
     * @permission_desc Valider une régularisation de stocks
     */
    public function validated_stock_adjustment(Request $request, string $uuid)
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

        $adjustment = StockAdjustment::with('items')
            ->where('uuid', $uuid)
            ->firstOrFail();

        if ($adjustment->status !== 'pending') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Cet ajustement a déjà été validé ou annulé.'
            ], 403);
        }

        DB::beginTransaction();

        try {
            foreach ($adjustment->items as $item) {

                $productPoint = ProductPoint::firstOrCreate(
                    [
                        'produit_uuid' => $item->product_uuid,
                        'point_uuid'   => $adjustment->warehouse_uuid,
                    ],
                    ['quantity' => 0]
                );
                $productName = $item->product->name ?? $item->product_uuid;

                switch (StockAdjustmentAction::from($adjustment->action)) {

                    case StockAdjustmentAction::AVARIE:
                    case StockAdjustmentAction::AJUSTEMENT_MOINS:
                        if ($item->quantity > $productPoint->quantity) {
                            throw new \Exception(
                                "Stock insuffisant pour le produit {$productName}"
                            );
                        }

                        $productPoint->quantity -= $item->quantity;
                        $productPoint->save();
                        break;

                    case StockAdjustmentAction::AJUSTEMENT_PLUS:
                        $productPoint->quantity += $item->quantity;
                        $productPoint->save();
                        break;

                }
            }

            $adjustment->update([
                'status'       => 'validated',
                'validated_by' => $auth->id,
                'validated_at' => now(),
            ]);
            $actionLabel = StockAdjustmentAction::LABEL((int) $adjustment->action);

            $message = sprintf(
                'Régularisation de stock (%s - %s) validée.',
                $adjustment->reference ?? $adjustment->uuid,
                $actionLabel
            );

            $this->sendStockAdjustmentNotifications(
                stockAdjustmentUuid: $adjustment->uuid,
                userId: $auth->id,
                status: 'validated',
                message: $message,
                managerIds: [$auth->id],
                warehouseUuid: $adjustment->warehouse_uuid
            );

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => 'Ajustement validé avec succès.',
                'data'    => $adjustment->load('items'),
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'status'  => 'error',
                'message' => 'Erreur lors de la validation de l’ajustement.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Display a listing of the resource.
     * @permission StockAdjustmentController::print_stock_adjustment
     * @code STOCK
     * @permission_desc Imprimer le détail d'une régularisation de stocks en PDF
     */
    public function print_stock_adjustment(Request $request, string $uuid)
    {
        $auth = auth()->user();
        try {
            DB::beginTransaction();
            $stock_adjustment = StockAdjustment::with([
                'warehouse',
                'items.product',
                'creator',
                'updater',
                'validator',
            ])
                ->where('uuid', $uuid)
                ->firstOrFail();

            $fileName   = strtoupper('DETAILS-REGULARISATIONS-' . now()->format('YmdHis') . '.pdf');
            $folderPath = 'storage/details-regularisations/' .$stock_adjustment->uuid;
            $filePath   = $folderPath . '/' . $fileName;

            if (!is_dir($folderPath)) {
                if (!mkdir($folderPath, 0755, true) && !is_dir($folderPath)) {
                    throw new \RuntimeException("Impossible de créer le répertoire : {$folderPath}");
                }
            }
            $data = ['stock_adjustment' => $stock_adjustment];

            $footer = 'pdfs.reports.factures.footer';

            save_browser_shot_pdf(
                view: 'pdfs.details-regularisations.details-regularisations',
                data: $data,
                folderPath: $folderPath,
                path: $filePath,
                margins: [10, 10, 10, 10],
                footer: $footer
            );

            DB::commit();

            if (!file_exists($filePath)) {
                return response()->json(['message' => "Le fichier PDF n'a pas été généré."], 500);
            }

            // Chercher si le document existe déjà
            $pdf = PdfDocument::where('order_uuid', $stock_adjustment->uuid)
                ->where('name', 'DETAILS-REGULARISATIONS')
                ->first();

            // S'il existe → on met à jour le fichier
            if ($pdf) {
                $pdf->update([
                    'path'       => $filePath,
                    'filename'   => $fileName,
                    'updated_by' => $auth->id,
                ]);
            }
            // Sinon → on crée un nouvel enregistrement
            else {
                $pdf = PdfDocument::create([
                    'name'       => 'DETAILS-REGULARISATIONS',
                    'order_uuid' => $stock_adjustment->uuid,
                    'disk'       => 'public',
                    'path'       => $filePath,
                    'filename'   => $fileName,
                    'mimetype'   => 'application/pdf',
                    'extension'  => 'pdf',
                    'created_by' => auth()->id(),
                ]);
            }


            $pdfContent = file_get_contents($filePath);
            $base64     = base64_encode($pdfContent);

            return response()->json([
                'data'     => $data,
                'base64'   => $base64,
                'url'      => $filePath,
                'filename' => $fileName,
                'document' => $pdf,
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();

            \Log::error("Erreur génération PDF commande : " . $e->getMessage());

            return response()->json([
                'status'  => 'error',
                'message' => "Erreur lors de la génération du fichier PDF.",
                'details' => $e->getMessage()
            ], 500);
        }


    }

    /**
     * Display a listing of the resource.
     * @permission StockAdjustmentController::export_stock_adjustment
     * @code STOCK
     * @permission_desc Exporter les régularisations de stocks en Excel
     */
    public function export_stock_adjustment(Request $request)
    {
        $filter = StockAdjustmentFilterData::fromRequestStockAdjustmentFilterData($request);
        $filename = 'LISTE-DES-REGULARISATIONS DE STOCKS-' . now()->format('dmY') . '.xlsx';

        $stocksAdjustmentQuery = filter_stocks_adjustment($filter, false);

        Excel::store(new StockAdjustmentsExport($stocksAdjustmentQuery), $filename, 'stock_adjustment');

        return response()->json([
            "message" => "Exportation des données effectuée avec succès",
            "filename" => $filename,
            "url" => Storage::disk('stock_adjustment')->url($filename)
        ]);
    }

    public function print_stock_adjustments_by_action(Request $request)
    {
        try {
            $action = (int) $request->input('action');

            if (!array_key_exists($action, StockAdjustmentAction::TO_ARRAY())) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Action invalide.'
                ], 422);
            }

            $start_date = $request->input('start_date') ? Carbon::parse($request->input('start_date'))->startOfDay() : null;
            $end_date   = $request->input('end_date') ? Carbon::parse($request->input('end_date'))->endOfDay() : null;


            $stock_adjustments = StockAdjustment::with([
                'warehouse',
                'items.product',
                'creator',
                'updater',
                'validator',
            ])
                ->where('action', $action)
                ->when($start_date && $end_date, function ($q) use ($start_date, $end_date) {
                    $q->whereBetween('created_at', [$start_date, $end_date]);
                })
                ->get();

            if ($stock_adjustments->isEmpty()) {
                Log::warning("Aucune régularisation trouvée pour action={$action} entre {$start_date} et {$end_date}");
                return response()->json([
                    'status' => 'error',
                    'message' => 'Aucune régularisation trouvée pour cette action et cette période.'
                ], 404);
            }
            $actionLabel = StockAdjustmentAction::LABEL($action);
            $fileName = 'RAPPORTS-REGULARISATION-STOCKS-' . $actionLabel . '-' . now()->format('YmdHis') . '.pdf';
            $folderPath = 'storage/rapports_stock_adjustment/' . strtolower($actionLabel);
            $filePath = $folderPath . '/' . $fileName;

            if (!is_dir(public_path($folderPath))) {
                mkdir(public_path($folderPath), 0755, true);
                Log::info("Dossier créé : {$folderPath}");
            }

            $data = [
                'stock_adjustments' => $stock_adjustments,
                'action_label'      => $actionLabel,
                'start_date'        => $start_date ? $start_date->format('d/m/Y') : null,
                'end_date'          => $end_date ? $end_date->format('d/m/Y') : null,
            ];

            $footer = 'pdfs.reports.factures.footer';

            save_browser_shot_pdf(
                view: 'pdfs.passations.rapports_stock_adjustment',
                data: $data,
                folderPath: $folderPath,
                path: $filePath,
                margins: [10, 10, 10, 10],
                footer: $footer
            );

            Log::info("PDF généré : {$filePath}");

            $pdfContent = file_get_contents($filePath);
            $base64     = base64_encode($pdfContent);

            return response()->json([
                'base64'   => $base64,
                'url'      => $filePath,
                'filename' => $fileName,
            ], 200);

        } catch (\Throwable $e) {
            Log::error("Erreur génération PDF : " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status'  => 'error',
                'message' => 'Erreur lors de la génération du PDF',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display a listing of the resource.
     * @permission StockAdjustmentController::print_stock_adjustments
     * @code STOCK
     * @permission_desc Imprimer la liste des régularisations de stock en PDF
     */
    public function print_stock_adjustments(Request $request)
    {
        try {
            $filter = StockAdjustmentFilterData::fromRequestStockAdjustmentFilterData($request);
            $startDate = $filter->start_date ? Carbon::parse($filter->start_date)->startOfDay() : null;
            $endDate   = $filter->end_date ? Carbon::parse($filter->end_date)->endOfDay() : null;
            $query = StockAdjustment::with([
                'warehouse',
                'items.product',
                'creator',
                'updater',
                'validator',
            ]);

            if (!empty($filter->warehouse_uuid)) {
                $query->where('warehouse_uuid', $filter->warehouse_uuid);
            }

            if (!empty($filter->action)) {
                $query->where('action', $filter->action);
            }

            if (!empty($filter->status)) {
                $query->where('status', $filter->status);
            }

            if ($startDate && $endDate) {
                $query->whereBetween('created_at', [$startDate, $endDate]);
            }
            $query->orderByDesc('created_at');

            $stock_adjustments = $query->get();

            $warehouse = $filter->warehouse_uuid ? Warehouse::find($filter->warehouse_uuid) : null;

            $actionLabel = $filter->action ? StockAdjustmentAction::LABEL($filter->action) : 'TOUS';
            $fileName    = 'RAPPORTS-REGULARISATION-STOCKS-' . $actionLabel . '-' . now()->format('YmdHis') . '.pdf';
            $folderPath  = 'storage/stock_adjustment/' . strtolower($actionLabel);
            $filePath    = $folderPath . '/' . $fileName;

            if (!is_dir(public_path($folderPath))) {
                mkdir(public_path($folderPath), 0755, true);
            }
            $data = [
                'stock_adjustments' => $stock_adjustments,
                'action_label'      => $actionLabel,
                'start_date'        => $startDate?->format('d/m/Y'),
                'end_date'          => $endDate?->format('d/m/Y'),
                'warehouse'         => $filter->warehouse_uuid,
                'status'            => $filter->status,
                'action'            => $filter->action, // int
            ];

            $footer = 'pdfs.reports.factures.footer';
            save_browser_shot_pdf(
                view: 'pdfs.stock_adjustment.stock_adjustment',
                data: $data,
                folderPath: $folderPath,
                path: $filePath,
                margins: [10, 10, 10, 10],
                footer: $footer
            );

            $pdfContent = file_get_contents($filePath);
            $base64     = base64_encode($pdfContent);

            return response()->json([
                'base64'   => $base64,
                'url'      => $filePath,
                'filename' => $fileName,
            ], 200);

        } catch (\Throwable $e) {
            Log::error("Erreur génération PDF : " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status'  => 'error',
                'message' => 'Erreur lors de la génération du PDF',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

}
