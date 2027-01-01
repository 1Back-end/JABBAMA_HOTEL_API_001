<?php

namespace App\Http\Controllers;

use App\DTO\OrderMenuRestaurantFilterData;
use App\Enums\ChooseRubriquesSall;
use App\Enums\ConsumptionType;
use App\Enums\HistoricsEncaissementsOrRecouvrements;
use App\Enums\MenuOrderStatus;
use App\Enums\OrderMenuRestaurantItemStatus;
use App\Enums\PaymentOrderItemStatus;
use App\Enums\PaymentOrderMenusStatus;
use App\Enums\RoomServiceEnum;
use App\Enums\StatusRecouvrements;
use App\Enums\TypeClientsForPaiment;
use App\Enums\VirtualOrderMenuRestaurantStatus;
use App\Exports\OrderMenuRestaurantExport;
use App\Models\ComplementComposition;
use App\Models\ComplementVirtualTemp;
use App\Models\ComplementVirtualTempsBackup;
use App\Models\ConfigurationsComplement;
use App\Models\DrinkComposition;
use App\Models\DrinkCompositionItem;
use App\Models\DrinksVirtualTemp;
use App\Models\FreeClientRestaurant;
use App\Models\InvoiceForMenuOrder;
use App\Models\LastStatusDrinksMenusRestaurant;
use App\Models\LastStatusItemsMenusRestaurant;
use App\Models\MenuOrder;
use App\Models\MenuOrderItem;
use App\Models\MenuRestaurant;
use App\Models\MenuVirtualTemp;
use App\Models\NotificationOrderRestaurantForDecisional;
use App\Models\OrderMenuItemStatus;
use App\Models\OrderMenuItemStatusForDrink;
use App\Models\OrderMenuRestaurant;
use App\Models\OrderMenuRestaurantDefectiveDrink;
use App\Models\OrderMenuRestaurantDefectiveItem;
use App\Models\OrderMenuRestaurantItem;
use App\Models\OrderMenuRestaurantItemComplement;
use App\Models\OrderRestaurantDrink;
use App\Models\Payment;
use App\Models\PdfDocument;
use App\Models\Product;
use App\Models\ProductPoint;
use App\Models\RestaurantDrinkConfiguration;
use App\Models\RestaurantPartner;
use App\Models\Role;
use App\Models\SalesCategory;
use App\Models\SettingRestaurant;
use App\Models\StatisticsOrderStatusDrink;
use App\Models\StatisticsOrderStatusMenuRestaurant;
use App\Models\User;
use App\Models\VirtualOrderMenuRestaurant;
use App\Models\Warehouse;
use App\Notifications\OrderNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * @permission_category Gestion des commandes du restaurant
 * @permission_module Gestion du restaurant
 * @code_module RESTAURANT
 * @permission_module Gestion du bar
 * @code_module BAR
 */
class OrderMenuRestaurantController extends Controller
{

    private function checkStockComplement(
        $productUuid,
        $warehouseUuid,
        $quantity,
        $orderUuid = null,
        $reservationUuid = null
    ) {

        $realStock = (float) ProductPoint::where('produit_uuid', $productUuid)
            ->where('point_uuid', $warehouseUuid)
            ->value('quantity') ?? 0;

        $reservedStock = (float) ComplementVirtualTemp::where('product_uuid', $productUuid)
            ->where('status', 'pending')
            ->where('type', '!=', 'not_used')
            ->when($reservationUuid, function ($q) use ($reservationUuid) {
                $q->where(function ($sub) use ($reservationUuid) {
                    $sub->where('reservation_uuid', $reservationUuid)
                        ->orWhere(function ($s) use ($reservationUuid) {
                            $s->whereNotNull('reservation_uuid')
                                ->where('reservation_uuid', '!=', $reservationUuid);
                        });
                });
            })
            ->sum('quantity_used');

        $MenuStocksreservedStock = (float) MenuVirtualTemp::where('product_uuid', $productUuid)
            ->where('status', 'pending')
            ->where('type', '!=', 'not_used')
            ->when($reservationUuid, function ($q) use ($reservationUuid) {
                $q->where(function ($sub) use ($reservationUuid) {
                    $sub->where('reservation_uuid', $reservationUuid)
                        ->orWhere(function ($s) use ($reservationUuid) {
                            $s->whereNotNull('reservation_uuid')
                                ->where('reservation_uuid', '!=', $reservationUuid);
                        });
                });
            })
            ->sum('quantity_used');


        $availableStock = max(0, $realStock - $reservedStock - $MenuStocksreservedStock);

        if ($availableStock < 0) {
            $availableStock = 0;
        }
        if ($quantity > $availableStock) {

            $productName = Product::where('uuid', $productUuid)
                ->value('name') ?? '';

            throw new \Exception(
                "Stock insuffisant pour « {$productName} ». Disponible : {$availableStock}, Requis : {$quantity}"
            );
        }

        return $availableStock;
    }

    public function check_stock_form_complement(Request $request)
    {
        $auth = auth()->user();
        $reservationUuid = null;
        $menuUuid = null;

        try {

            if (!$request->filled('reservation_uuid')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'reservation_uuid obligatoire'
                ], 422);
            }

            $reservationUuid = $request->reservation_uuid;

            $validated = $request->validate([
                'reservation_uuid' => ['required', 'uuid'],
                'menu_uuid' => ['required', 'uuid', 'exists:menus_restaurants,uuid'],
                'menu_quantity' => ['required', 'integer', 'min:1'],
                'complements' => ['required', 'array', 'min:0'],
                'complements.*.uuid' => ['required', 'uuid'],
                'complements.*.quantity' => ['required', 'integer', 'min:0'],
                'complements.*.cart_line_uuid' => ['required', 'uuid'],
            ]);

            $reservationUuid = $validated['reservation_uuid'];
            $menuUuid = $validated['menu_uuid'];
            $menuQty = (int) $validated['menu_quantity'];

            $complementUuids = collect($validated['complements'])
                ->pluck('uuid')
                ->toArray();

            $compositions = ComplementComposition::with(['items.product', 'warehouse'])
                ->whereIn('commplements_restaurant_uuid', $complementUuids)
                ->get()
                ->groupBy('commplements_restaurant_uuid');

            $cartLineUuids = collect($validated['complements'])
                ->pluck('cart_line_uuid')
                ->unique();

            ComplementVirtualTemp::where('reservation_uuid', $reservationUuid)
                ->whereIn('cart_line_uuid', $cartLineUuids)
                ->where('status', 'pending')
                ->forceDelete();

            ComplementVirtualTempsBackup::where('reservation_uuid', $reservationUuid)
                ->whereIn('cart_line_uuid', $cartLineUuids)
                ->where('status', 'pending')
                ->forceDelete();

            $stockErrors = [];

            foreach ($validated['complements'] as $input) {

                $complementUuid = $input['uuid'];
                $quantity = (int) $input['quantity'];

                if (!isset($compositions[$complementUuid]) || $compositions[$complementUuid]->isEmpty()) {
                    continue;
                }

                foreach ($compositions[$complementUuid] as $composition) {

                    $warehouseUuid = $composition->warehouse_uuid;

                    foreach ($composition->items as $item) {

                        $totalUsed = $menuQty * $quantity * $item->quantity_used;

                        try {
                            $this->checkStockComplement(
                                $item->product_uuid,
                                $warehouseUuid,
                                $totalUsed,
                                $reservationUuid
                            );

                        } catch (\Exception $e) {

                            Log::error('STOCK ERROR COMPLEMENT', [
                                'complement_uuid' => $complementUuid,
                                'product_uuid' => $item->product_uuid,
                                'message' => $e->getMessage(),
                            ]);

                            $stockErrors[] = [
                                'complement_uuid' => $complementUuid,
                                'product_name' => $item->product?->name ?? 'Inconnu',
                                'error' => $e->getMessage(),
                            ];
                        }
                    }
                }
            }

            if (!empty($stockErrors)) {
                return response()->json([
                    'status' => 'error',
                    'message' => collect($stockErrors)->pluck('error')->implode(' | '),
                    'details' => $stockErrors
                ], 422);
            }


            DB::transaction(function () use ($validated, $auth, $reservationUuid, $menuUuid, $menuQty, $compositions) {

                foreach ($validated['complements'] as $input) {

                    $complementUuid = $input['uuid'];
                    $complementQty = (int) $input['quantity'];
                    if (!isset($compositions[$complementUuid]) || $compositions[$complementUuid]->isEmpty()) {
                        continue;
                    }

                    foreach ($compositions[$complementUuid] as $composition) {
                        foreach ($composition->items as $item) {
                            $warehouseUuid = $composition->warehouse_uuid;

                            $totalUsed = $menuQty * $complementQty * $item->quantity_used;

                            $data = [
                                'cart_line_uuid' => $input['cart_line_uuid'],
                                'reservation_uuid' => $reservationUuid,
                                'warehouse_uuid' => $warehouseUuid,
                                'menu_uuid' => $menuUuid,
                                'complement_uuid' => $complementUuid,
                                'product_uuid' => $item->product_uuid,
                                'type' => 'initial',
                                'status' => 'pending',
                                'quantity' => $complementQty,
                                'menu_quantity' => $menuQty,
                                'quantity_used' => $totalUsed,
                                'updated_by' => $auth->id,
                                'created_by' => $auth->id,
                                'last_activity_at' => now(),
                            ];
                            ComplementVirtualTemp::create($data);
                            ComplementVirtualTempsBackup::create($data);
                        }
                    }
                }
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Stock OK pour les compléments',
                'reservation_uuid' => $reservationUuid,
                'expires_in_minutes' => $this->getLogoutMinutes(),
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {

            Log::warning('VALIDATION ERROR COMPLEMENT STOCK', [
                'errors' => $e->errors()
            ]);

            return response()->json([
                'status' => 'validation_error',
                'errors' => $e->errors(),
            ], 422);

        } catch (\Exception $e) {

            Log::error('CHECK COMPLEMENT STOCK FATAL ERROR', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'reservation_uuid' => $reservationUuid,
                'menu_uuid' => $menuUuid,
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Erreur serveur',
            ], 500);
        }
    }

    public function getSavedComplements(Request $request)
    {
        $validated = $request->validate([
            'cart_line_uuid'              => ['required', 'uuid'],
            'reservation_uuid'            => ['nullable', 'uuid'],
            'order_menu_restaurant_uuid'  => ['nullable', 'uuid'],
        ]);

        try {
            $query = ComplementVirtualTemp::where('cart_line_uuid', $validated['cart_line_uuid'])
                ->where('status', 'pending');

            if (!empty($validated['order_menu_restaurant_uuid'])) {
                $query->where('order_menu_restaurant_uuid', $validated['order_menu_restaurant_uuid']);
            } elseif (!empty($validated['reservation_uuid'])) {
                $query->where('reservation_uuid', $validated['reservation_uuid']);
            } else {
                return response()->json([
                    'status' => 'error',
                    'message' => 'reservation_uuid ou order_menu_restaurant_uuid requis.'
                ], 422);
            }

            $savedTemps = $query->get();

            if ($savedTemps->isEmpty()) {
                return response()->json([
                    'status' => 'success',
                    'complements' => []
                ]);
            }

            $formattedComplements = $savedTemps->groupBy('complement_uuid')
                ->map(function ($items, $complementUuid) {
                    $firstItem = $items->first();

                    return [
                        'uuid'                  => $complementUuid,
                        'complement_uuid'       => $complementUuid,
                        'quantity'              => (int) $firstItem->quantity,
                        'cart_line_uuid'        => $firstItem->cart_line_uuid,
                    ];
                })->values();

            return response()->json([
                'status' => 'success',
                'complements' => $formattedComplements
            ]);

        } catch (\Exception $e) {
            Log::error('ERROR GET SAVED COMPLEMENTS LIGHT', [
                'message' => $e->getMessage(),
                'payload' => $validated
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Erreur lors de la récupération des compléments.'
            ], 500);
        }
    }

    public function check_stock_form_complement_to_new(Request $request)
    {
        $auth = auth()->user();

        try {

            $validated = $request->validate([
                'order_menu_restaurant_uuid'   => ['required', 'uuid'],
                'menu_uuid'                    => ['required', 'uuid', 'exists:menus_restaurants,uuid'],
                'menu_quantity'                => ['required', 'integer', 'min:1'],
                'complements'                  => ['required', 'array'],
                'complements.*.uuid'           => ['required', 'uuid'],
                'complements.*.quantity'       => ['required', 'integer', 'min:0'],
                'complements.*.cart_line_uuid' => ['required', 'uuid'],
            ]);

            $menuUuid = $validated['menu_uuid'];
            $menuQty  = (int) $validated['menu_quantity'];

            $orderUuid = $validated['order_menu_restaurant_uuid'];
            $order = OrderMenuRestaurant::where('uuid', $orderUuid)->firstOrFail();

            $reservationUuid     = $order->reservation_uuid;
            $defaultCartLineUuid = $order->cart_line_uuid;

            $normalizedComplements = collect($validated['complements'])->map(function ($c) use ($defaultCartLineUuid) {
                return [
                    'uuid'           => $c['uuid'],
                    'quantity'       => (int) $c['quantity'],
                    'cart_line_uuid' => $c['cart_line_uuid'] ?? $defaultCartLineUuid,
                ];
            });

            $complementUuids = $normalizedComplements->pluck('uuid')->unique()->toArray();
            $cartLineUuids   = $normalizedComplements->pluck('cart_line_uuid')->unique()->toArray();

            $primaryCartLineUuid = $cartLineUuids[0] ?? $defaultCartLineUuid;


            $compositions = ComplementComposition::with(['items.product', 'warehouse'])
                ->whereIn('commplements_restaurant_uuid', $complementUuids)
                ->get()
                ->groupBy('commplements_restaurant_uuid');

            ComplementVirtualTemp::where('reservation_uuid', $reservationUuid)
                ->whereIn('cart_line_uuid', $cartLineUuids)
                ->where('status', 'pending')
                ->forceDelete();

            $stockErrors = [];
            foreach ($normalizedComplements as $input) {
                $complementUuid = $input['uuid'];
                $quantity       = $input['quantity'];
                if ($quantity <= 0) continue;
                if (!isset($compositions[$complementUuid]) || $compositions[$complementUuid]->isEmpty()) {
                    continue;
                }
                foreach ($compositions[$complementUuid] as $composition) {
                    $warehouseUuid = $composition->warehouse_uuid;

                    foreach ($composition->items as $item) {
                        $totalUsed = $menuQty * $quantity * $item->quantity_used;

                        try {
                            $this->checkStockComplement(
                                $item->product_uuid,
                                $warehouseUuid,
                                $totalUsed,
                                $reservationUuid
                            );
                        } catch (\Exception $e) {
                            $msg       = $e->getMessage();
                            $available = null;

                            if (preg_match('/Disponible\s*:\s*(\d+)/i', $msg, $matches)) {
                                $available = (int)$matches[1];
                            }

                            $stockErrors[] = [
                                'complement_uuid'    => $complementUuid,
                                'product_name'       => $item->product?->name ?? 'Inconnu',
                                'quantity_required'  => $totalUsed,
                                'quantity_available' => $available ?? 0,
                                'error'              => $msg
                            ];
                        }
                    }
                }
            }

            if (!empty($stockErrors)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => collect($stockErrors)->pluck('error')->implode(' | '),
                    'details' => $stockErrors
                ], 422);
            }

            foreach ($normalizedComplements as $input) {
                $complementUuid = $input['uuid'];
                $quantity       = $input['quantity'];
                $lineUuid       = $input['cart_line_uuid'];

                if ($quantity <= 0) continue;

                if (!isset($compositions[$complementUuid]) || $compositions[$complementUuid]->isEmpty()) {
                    continue;
                }

                if (isset($compositions[$complementUuid])) {
                    foreach ($compositions[$complementUuid] as $composition) {
                        $warehouseUuid = $composition->warehouse_uuid;
                        foreach ($composition->items as $item) {
                            $totalUsed = $menuQty * $quantity * $item->quantity_used;

                            ComplementVirtualTemp::create([
                                'reservation_uuid'           => $reservationUuid,
                                'cart_line_uuid'             => $lineUuid,
                                'order_menu_restaurant_uuid' => $order->uuid,
                                'menu_uuid'                  => $menuUuid,
                                'menu_quantity'              => $menuQty,
                                'complement_uuid'            => $complementUuid,
                                'product_uuid'               => $item->product_uuid,
                                'type'                       => 'initial',
                                'status'                     => 'pending',
                                'quantity'                   => $quantity,
                                'quantity_used'              => $totalUsed,
                                'updated_by'                 => $auth->id,
                                'created_by'                 => $auth->id,
                                'last_activity_at'           => now(),
                                'warehouse_uuid'              => $warehouseUuid,
                            ]);
                        }
                    }
                }
            }

            return response()->json([
                'status'             => 'success',
                'message'            => 'Compléments mis à jour avec succès',
                'cart_line_uuid'     => $primaryCartLineUuid,
                'reservation_uuid'   => $reservationUuid,
                'expires_in_minutes' => method_exists($this, 'getLogoutMinutes') ? $this->getLogoutMinutes() : 30,
            ]);

        } catch (\Exception $e) {
            Log::error('UPDATE COMPLEMENT ERROR', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine()
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage() ?: 'Erreur serveur'
            ], 500);
        }
    }

    public function check_stock_form_complement_update(Request $request)
    {
        $auth = auth()->user();

        try {
            $validated = $request->validate([
                'order_menu_restaurant_uuid' => ['required', 'uuid'],
                'menu_uuid'                  => ['required', 'uuid', 'exists:menus_restaurants,uuid'],
                'menu_quantity'              => ['required', 'integer', 'min:1'],
                'cart_line_uuid'             => ['nullable', 'uuid'],
                'complements'                => ['required', 'array'],
                'complements.*.uuid'         => ['required', 'uuid'],
                'complements.*.quantity'     => ['required', 'integer', 'min:0'],
            ]);

            $order = OrderMenuRestaurant::where('uuid', $validated['order_menu_restaurant_uuid'])->firstOrFail();
            $reservationUuid = $order->reservation_uuid;
            $cartLineUuid = $validated['cart_line_uuid'] ?? (string) Str::uuid();
            $menuQty = (int) $validated['menu_quantity'];

            $complementUuids = collect($validated['complements'])
                ->pluck('uuid')
                ->unique()
                ->values();

            ComplementVirtualTemp::where('order_menu_restaurant_uuid', $order->uuid)
                ->where('cart_line_uuid', $cartLineUuid)
                ->where('status', 'pending')
                ->forceDelete();

            $compositions = ComplementComposition::with(['items.product', 'warehouse'])
                ->whereIn('commplements_restaurant_uuid', $complementUuids)
                ->get()
                ->groupBy('commplements_restaurant_uuid');

            foreach ($validated['complements'] as $input) {

                $complementUuid = $input['uuid'];
                $quantity = (int) $input['quantity'];

                if (!isset($compositions[$complementUuid]) || $compositions[$complementUuid]->isEmpty()) {
                    continue;
                }

                foreach ($compositions[$complementUuid] as $composition) {

                    $warehouseUuid = $composition->warehouse_uuid;

                    foreach ($composition->items as $item) {

                        $totalUsed = $menuQty * $quantity * $item->quantity_used;

                        try {
                            $this->checkStockComplement(
                                $item->product_uuid,
                                $warehouseUuid,
                                $totalUsed,
                                $reservationUuid
                            );

                        } catch (\Exception $e) {

                            $msg = $e->getMessage();
                            $available = null;
                            $required = $totalUsed;

                            if (preg_match('/Disponible\s*:\s*(\d+)/i', $msg, $matches)) {
                                $available = (int)$matches[1];
                            }

                            $stockErrors[] = [
                                'complement_uuid'    => $complementUuid,
                                'product_name'       => $item->product?->name ?? 'Inconnu',
                                'quantity_required'  => $required,
                                'quantity_available' => $available ?? 0,
                                'error'              => $msg
                            ];
                        }
                    }
                }
            }

            if (!empty($stockErrors)) {
                return response()->json([
                    'status' => 'error',
                    'message' => collect($stockErrors)->pluck('error')->implode(' | '),
                    'details' => $stockErrors
                ], 422);
            }

            foreach ($validated['complements'] as $input) {
                $complementUuid = $input['uuid'];
                $quantity = (int) $input['quantity'];

                if (!isset($compositions[$complementUuid]) || $compositions[$complementUuid]->isEmpty()) {
                    continue;
                }

                if (isset($compositions[$complementUuid])) {
                    foreach ($compositions[$complementUuid] as $composition) {
                        $warehouseUuid = $composition->warehouse_uuid;
                        foreach ($composition->items as $item) {
                            $totalUsed = $menuQty * $quantity * $item->quantity_used;

                            ComplementVirtualTemp::create([
                                'reservation_uuid' => $reservationUuid,
                                'cart_line_uuid'   => $cartLineUuid,
                                'order_menu_restaurant_uuid' => $order->uuid,
                                'menu_uuid'        => $validated['menu_uuid'],
                                'menu_quantity'    => $menuQty,
                                'complement_uuid'  => $complementUuid,
                                'product_uuid'     => $item->product_uuid,
                                'type'             => 'initial',
                                'status'           => 'pending',
                                'quantity'         => $quantity,
                                'quantity_used'    => $totalUsed,
                                'updated_by'       => $auth->id,
                                'created_by'       => $auth->id,
                                'last_activity_at' => now(),
                                'warehouse_uuid'   => $warehouseUuid,
                            ]);
                        }
                    }
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Compléments mis à jour avec succès',
                'cart_line_uuid' => $cartLineUuid,
                'reservation_uuid' => $reservationUuid,
                'expires_in_minutes' => $this->getLogoutMinutes(),
            ]);

        } catch (\Exception $e) {
            Log::error('UPDATE COMPLEMENT ERROR', [
                'message' => $e->getMessage(),
                'line' => $e->getLine()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage() ?: 'Erreur serveur'
            ], 500);
        }
    }
    public function updateActivity(Request $request)
    {
        $request->validate([
            'reservation_uuid' => ['required', 'uuid']
        ]);

        MenuVirtualTemp::where('reservation_uuid', $request->reservation_uuid)
            ->update([
                'last_activity_at' => now()
            ]);

        DrinksVirtualTemp::where('reservation_uuid', $request->reservation_uuid)
            ->update([
                'last_activity_at' => now()
            ]);

        ComplementVirtualTemp::where('reservation_uuid', $request->reservation_uuid)
            ->update([
                'last_activity_at' => now()
            ]);

        ComplementVirtualTempsBackup::where('reservation_uuid', $request->reservation_uuid)
            ->update([
                'last_activity_at' => now()
            ]);

        return response()->json([
            'status' => 'success'
        ]);
    }
    public function updateActivityForOrder(Request $request)
    {
        $request->validate([
            'order_menu_restaurant_uuid' => ['required', 'uuid']
        ]);

        $now = now();
        OrderMenuRestaurant::where('uuid', $request->order_menu_restaurant_uuid)
            ->update([
                'editing_started_at' => $now,
                'rollback_at' => null,
            ]);
        return response()->json([
            'status' => 'success'
        ]);
    }
    private function getLogoutMinutes()
    {
        $setting = SettingRestaurant::where('key', 'logout_period')
            ->where('is_active', true)
            ->first();
        return $setting ? (int)$setting->value : 30;
    }
    public function removeReservationItem(Request $request)
    {
        $auth = auth()->user();

        $validated = $request->validate([
            'reservation_uuid' => ['required', 'uuid'],
            'cart_line_uuid' => ['required', 'uuid'],
        ]);

        $deleted = MenuVirtualTemp::where('reservation_uuid', $validated['reservation_uuid'])
            ->where('cart_line_uuid', $validated['cart_line_uuid'])
            ->forceDelete();

        $deleted_complements = ComplementVirtualTemp::where('reservation_uuid', $validated['reservation_uuid'])
            ->where('cart_line_uuid', $validated['cart_line_uuid'])
            ->forceDelete();

        $deleted_complements_backups = ComplementVirtualTempsBackup::where('reservation_uuid', $validated['reservation_uuid'])
            ->where('cart_line_uuid', $validated['cart_line_uuid'])
            ->forceDelete();

        return response()->json([
            'status' => 'success',
            'message' => 'Ligne de panier supprimée avec succès',
            'deleted_rows' => $deleted,
            'deleted_complements' => $deleted_complements,
            'deleted_complements_backups' => $deleted_complements_backups
        ]);
    }
    public function removeDrinkReservationItem(Request $request)
    {
        $auth = auth()->user();
        $validated = $request->validate([
            'reservation_uuid' => ['required', 'uuid'],
            'drink_restaurant_uuid' => ['required', 'uuid'],
        ]);
        $deleted = DrinksVirtualTemp::where('reservation_uuid', $validated['reservation_uuid'])
            ->where('drink_restaurant_uuid', $validated['drink_restaurant_uuid'])
            ->forceDelete();

        return response()->json([
            'status' => 'success',
            'message' => 'Boisson supprimée de la réservation',
            'deleted_rows' => $deleted
        ]);
    }
    private function verifyBarStock(array $drinks, string $warehouseDrinkUuid, string $warehouseTransformationUuid, ?string $reservationUuid = null): array {
        $stockErrors = [];

        foreach ($drinks as $drink) {

            $drinkConfig = RestaurantDrinkConfiguration::with('product')
                ->find($drink['drink_restaurant_uuid']);

            if (!$drinkConfig) {
                continue;
            }

            $qty = (float) $drink['quantity'];

            if ($drinkConfig->is_transformable_product) {

                $composition = DrinkComposition::with('items.product')
                    ->where('drinks_restaurant_uuid', $drinkConfig->uuid)
                    ->first();

                if (!$composition) {
                    $stockErrors[] = [
                        'product_name' => $drinkConfig->drink_name,
                        'quantity_required' => $qty,
                        'quantity_available' => 0,
                        'error' => 'Aucune composition trouvée',
                    ];
                    continue;
                }

                foreach ($composition->items as $item) {

                    $requiredQty = $qty * (float) $item->quantity_used;

                    $realStock = (float) ProductPoint::where(
                        'produit_uuid',
                        $item->product_uuid
                    )
                        ->where(
                            'point_uuid',
                            $warehouseTransformationUuid
                        )
                        ->value('quantity') ?? 0;

                    $reservedStock = DrinksVirtualTemp::where(
                        'product_uuid',
                        $item->product_uuid
                    )
                        ->where('status', 'pending')
                        ->where('type', '!=', 'not_used')

                        ->when($reservationUuid, function ($q) use ($reservationUuid) {
                            $q->where(function ($sub) use ($reservationUuid) {
                                $sub->whereNull('reservation_uuid')
                                    ->orWhere(
                                        'reservation_uuid',
                                        '!=',
                                        $reservationUuid
                                    );
                            });
                        })

                        ->sum('quantity_used');

                    $availableStock =
                        max(0, $realStock - $reservedStock);

                    if ($requiredQty > $availableStock) {
                        $stockErrors[] = [
                            'product_name' =>
                                $item->product?->name ?? 'Inconnu',
                            'quantity_required' =>
                                $requiredQty,
                            'quantity_available' =>
                                $availableStock,
                        ];
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | 🥤 DRINK SIMPLE
            |--------------------------------------------------------------------------
            */
            else {

                if (!$drinkConfig->product_uuid) {
                    $stockErrors[] = [
                        'product_name' => $drinkConfig->drink_name,
                        'quantity_required' => $qty,
                        'quantity_available' => 0,
                        'error' => 'Produit introuvable',
                    ];
                    continue;
                }

                $realStock = (float) ProductPoint::where(
                    'produit_uuid',
                    $drinkConfig->product_uuid
                )
                    ->where(
                        'point_uuid',
                        $warehouseDrinkUuid
                    )
                    ->value('quantity') ?? 0;

                $reservedStock = DrinksVirtualTemp::where(
                    'product_uuid',
                    $drinkConfig->product_uuid
                )
                    ->where('status', 'pending')
                    ->where('type', '!=', 'not_used')

                    ->when($reservationUuid, function ($q) use ($reservationUuid) {
                        $q->where(function ($sub) use ($reservationUuid) {
                            $sub->whereNull('reservation_uuid')
                                ->orWhere(
                                    'reservation_uuid',
                                    '!=',
                                    $reservationUuid
                                );
                        });
                    })

                    ->sum('quantity_used');

                $availableStock =
                    max(0, $realStock - $reservedStock);

                if ($qty > $availableStock) {
                    $stockErrors[] = [
                        'product_name' =>
                            $drinkConfig->product?->name
                            ?? $drinkConfig->drink_name,
                        'quantity_required' =>
                            $qty,
                        'quantity_available' =>
                            $availableStock,
                    ];
                }
            }
        }

        return $stockErrors;
    }
    private function verifyMenuStock(array $menus, string $warehouseUuid): array
    {
        $stockErrors = [];

        foreach ($menus as $menuInput) {
            $menu = MenuRestaurant::find($menuInput['menus_restaurant_uuid']);
            $menuItems = MenuOrderItem::with('product')
                ->where('menus_restaurant_uuid', $menuInput['menus_restaurant_uuid'])
                ->get();

            $menuQuantity = $menuInput['quantity'] ?? 0;

            foreach ($menuItems as $item) {
                $productUuid = $item->product_uuid ?? null;
                $productName = $item->product?->name ?? 'Inconnu';
                $totalQuantityUsed = $menuQuantity * ($item->quantity_used ?? 0);

                $pointStock = (float) ProductPoint::where('produit_uuid', $productUuid)
                    ->where('point_uuid', $warehouseUuid)
                    ->value('quantity') ?? 0;

                if ($totalQuantityUsed > $pointStock) {
                    $stockErrors[] = [
                        'menu_uuid' => $menuInput['menus_restaurant_uuid'],
                        'menu_name' => $menu->name ?? 'Menu inconnu',
                        'product_uuid' => $productUuid,
                        'product_name' => $productName,
                        'quantity_required' => $totalQuantityUsed,
                        'quantity_in_stock' => $pointStock,
                    ];
                }
            }
        }

        return $stockErrors;
    }

    public function checkBarStockOnly(Request $request)
    {
        $auth = auth()->user();

        $reservationUuid = $request->reservation_uuid ?? (string) Str::uuid();

        DB::beginTransaction();

        try {

            $validated = $request->validate([
                'reservation_uuid' => ['nullable', 'uuid'],

                'drinks' => ['required', 'array', 'min:1'],

                'drinks.*.drink_restaurant_uuid' => [
                    'required',
                    'uuid',
                    'exists:restaurant_drink_configurations,uuid'
                ],

                'drinks.*.quantity' => [
                    'required',
                    'numeric',
                    'min:1'
                ],
            ]);

            $warehouseDistribution = Warehouse::where(
                'is_bar_warehouse',
                true
            )->firstOrFail();

            $warehouseTransformation = Warehouse::where(
                'is_used_for_drinks_transformation',
                true
            )->firstOrFail();

            foreach ($validated['drinks'] as $drinkInput) {
                DrinksVirtualTemp::where('reservation_uuid', $reservationUuid)
                    ->where(
                        'drink_restaurant_uuid',
                        $drinkInput['drink_restaurant_uuid']
                    )
                    ->where('status', 'pending')
                    ->forceDelete();
            }

            $stockErrors = [];

            foreach ($validated['drinks'] as $drinkInput) {

                $drinkConfig = RestaurantDrinkConfiguration::with('product')
                    ->find($drinkInput['drink_restaurant_uuid']);

                if (!$drinkConfig) {
                    continue;
                }

                $qty = (float) $drinkInput['quantity'];

                if ($drinkConfig->is_transformable_product) {

                    $composition = DrinkComposition::with([
                        'items.product'
                    ])
                        ->where(
                            'drinks_restaurant_uuid',
                            $drinkConfig->uuid
                        )
                        ->first();

                    if (!$composition) {

                        $stockErrors[] = [
                            'drink_name' => $drinkConfig->drink_name,
                            'error' => 'Aucune composition trouvée'
                        ];

                        continue;
                    }

                    foreach ($composition->items as $item) {

                        if (!$item->product_uuid) {
                            continue;
                        }

                        $requiredQty =
                            $qty * (float) $item->quantity_used;

                        $available = $this->getDrinkAvailableStock(
                            $item->product_uuid,
                            $warehouseTransformation->uuid,
                            0,
                            $reservationUuid
                        );

                        if ($requiredQty > $available) {

                            $stockErrors[] = [
                                'drink_name' => $drinkConfig->drink_name,
                                'product_name' => $item->product?->name,
                                'quantity_required' => $requiredQty,
                                'quantity_in_stock' => $available,
                                'error' => "Stock insuffisant pour {$item->product?->name}"
                            ];

                            continue;
                        }
                        DrinksVirtualTemp::create([
                            'reservation_uuid' => $reservationUuid,
                            'drink_restaurant_uuid' => $drinkConfig->uuid,
                            'product_uuid' => $item->product_uuid,
                            'quantity' => $qty,
                            'quantity_used' => $requiredQty,
                            'type' => 'initial',
                            'status' => 'pending',
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                            'last_activity_at' => now()
                        ]);
                    }
                }

                else {

                    if (!$drinkConfig->product_uuid) {

                        $stockErrors[] = [
                            'drink_name' => $drinkConfig->drink_name,
                            'error' => 'Produit introuvable'
                        ];

                        continue;
                    }
                    $available = $this->getDrinkAvailableStock(
                        $drinkConfig->product_uuid,
                        $warehouseDistribution->uuid,
                        0,
                        $reservationUuid
                    );

                    if ($qty > $available) {

                        $stockErrors[] = [
                            'drink_name' => $drinkConfig->drink_name,
                            'product_name' => $drinkConfig->product?->name,
                            'quantity_required' => $qty,
                            'quantity_in_stock' => $available,
                            'error' => "Stock insuffisant pour {$drinkConfig->product?->name}"
                        ];

                        continue;
                    }

                    DrinksVirtualTemp::create([
                        'reservation_uuid' => $reservationUuid,
                        'drink_restaurant_uuid' => $drinkConfig->uuid,
                        'product_uuid' => $drinkConfig->product_uuid,
                        'quantity' => $qty,
                        'quantity_used' => $qty,
                        'type' => 'initial',
                        'status' => 'pending',
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                        'last_activity_at' => now()
                    ]);
                }
            }

            if (!empty($stockErrors)) {

                DB::rollBack();

                return response()->json([
                    'status' => 'error',

                    'message' => collect($stockErrors)
                        ->pluck('error')
                        ->implode(' | '),

                    'details' => $stockErrors,
                ], 422);
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Stock OK + réservation mise à jour',
                'reservation_uuid' => $reservationUuid,
                'expires_in_minutes' => $this->getLogoutMinutes(),
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {

            DB::rollBack();

            return response()->json([
                'status' => 'validation_error',
                'errors' => $e->errors(),
            ], 422);

        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error('checkBarStockOnly ERROR', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function checkStockOnly(Request $request)
    {
        $auth = auth()->user();

        if (!$request->filled('reservation_uuid')) {
            return response()->json([
                'status' => 'error',
                'message' => 'reservation_uuid obligatoire'
            ], 422);
        }

        $reservationUuid = $request->reservation_uuid;

        try {
            $validated = $request->validate([
                'reservation_uuid' => ['required', 'uuid'],
                'menus' => ['required', 'array', 'min:1'],
                'menus.*.menus_restaurant_uuid' => ['required', 'uuid', 'exists:menus_restaurants,uuid'],
                'menus.*.quantity' => ['required', 'numeric', 'min:1'],
                'menus.*.cart_line_uuid' => ['required', 'uuid'],
            ]);

            $menusInput = $validated['menus'];
            $menusUuids = collect($menusInput)->pluck('menus_restaurant_uuid')->unique()->values();
            $cartLineUuids = collect($menusInput)->pluck('cart_line_uuid')->unique()->values();

            $warehouseUuid = Warehouse::where('is_used_for_restaurant', true)->value('uuid');

            $menusByUuid = MenuRestaurant::whereIn('uuid', $menusUuids)->get()->keyBy('uuid');
            $menuItems = MenuOrderItem::with('product:uuid,name')
                ->whereIn('menus_restaurant_uuid', $menusUuids)
                ->get()
                ->groupBy('menus_restaurant_uuid');

            MenuVirtualTemp::where('reservation_uuid', $reservationUuid)
                ->whereIn('cart_line_uuid', $cartLineUuids)
                ->where('status', 'pending')
                ->forceDelete();

            $stockErrors = [];
            $rowsToInsert = [];
            $now = now();

            foreach ($menusInput as $menuInput) {
                $menuUuid = $menuInput['menus_restaurant_uuid'];
                $menu = $menusByUuid->get($menuUuid);
                if (!$menu || !$menuItems->has($menuUuid) || $menuItems[$menuUuid]->isEmpty()) {
                    continue;
                }

                $menuQuantity = (float) $menuInput['quantity'];

                foreach ($menuItems[$menuUuid] as $item) {
                    $totalUsed = $menuQuantity * (float) $item->quantity_used;

                    try {
                        $this->checkStock(
                            $item->product_uuid,
                            $warehouseUuid,
                            $totalUsed,
                            $reservationUuid
                        );

                        $rowsToInsert[] = [
                            'cart_line_uuid' => $menuInput['cart_line_uuid'],
                            'reservation_uuid' => $reservationUuid,
                            'menus_restaurant_uuid' => $menuUuid,
                            'product_uuid' => $item->product_uuid,
                            'type' => 'initial',
                            'quantity' => $menuInput['quantity'],
                            'quantity_used' => $totalUsed,
                            'status' => 'pending',
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                            'last_activity_at' => $now,
                        ];
                    } catch (\Exception $e) {
                        $stockErrors[] = [
                            'menu_name' => $menu->name,
                            'product_name' => $item->product->name ?? 'Inconnu',
                            'quantity_required' => $totalUsed,
                            'quantity_in_stock' => 0,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            }

            if (!empty($stockErrors)) {
                return response()->json([
                    'status' => 'error',
                    'message' => collect($stockErrors)->pluck('error')->implode(' | '),
                    'details' => $stockErrors
                ], 422);
            }

            \Illuminate\Support\Facades\DB::transaction(function () use ($rowsToInsert) {
                foreach ($rowsToInsert as $row) {
                    MenuVirtualTemp::create($row);
                }
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Stock OK + panier mis à jour',
                'reservation_uuid' => $reservationUuid,
                'expires_in_minutes' => $this->getLogoutMinutes(),
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'validation_error',
                'errors' => $e->errors(),
            ], 422);

        } catch (\Exception $e) {
            \Log::error('checkStockOnly ERROR', [
                'message' => $e->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Erreur serveur',
            ], 500);
        }
    }

    private function getDrinkAvailableStock($productUuid, $warehouseUuid, $quantity, $reservationUuid = null, $orderUuid = null) {
        $realStock = (float) ProductPoint::where('produit_uuid', $productUuid)
            ->where('point_uuid', $warehouseUuid)
            ->value('quantity') ?? 0;

        $reservedStock = DrinksVirtualTemp::where('product_uuid', $productUuid)
            ->where('status', 'pending')
            ->where('type', '!=', 'not_used')

            ->when($reservationUuid, function ($q) use ($reservationUuid) {
                $q->where(function ($sub) use ($reservationUuid) {
                    $sub->where('reservation_uuid', $reservationUuid)
                        ->orWhere(function ($s) use ($reservationUuid) {
                            $s->whereNotNull('reservation_uuid')
                                ->where('reservation_uuid', '!=', $reservationUuid);
                        });
                });
            })
            ->when($orderUuid, function ($q) use ($orderUuid) {
                $q->where(function ($sub) use ($orderUuid) {
                    $sub->where('order_menu_restaurant_uuid', $orderUuid)
                        ->orWhere(function ($s) use ($orderUuid) {
                            $s->whereNotNull('order_menu_restaurant_uuid')
                                ->where('order_menu_restaurant_uuid', '!=', $orderUuid);
                        });
                });
            })
            ->sum('quantity_used');

        $availableStock = max(0, $realStock - $reservedStock);
        if ($quantity > $availableStock) {
            $productName = Product::where('uuid', $productUuid)->value('name')
                ?? 'Produit inconnu';

            throw new \Exception(
                "Stock insuffisant pour « {$productName} ». Disponible : {$availableStock}, Requis : {$quantity}"
            );
        }
        return $availableStock;
    }

    public function forceReleaseStock(Request $request)
    {
        $request->validate(['reservation_uuid' => 'required|uuid']);
        MenuVirtualTemp::where('reservation_uuid', $request->reservation_uuid)->forceDelete();
        DrinksVirtualTemp::where('reservation_uuid', $request->reservation_uuid)->forceDelete();
        ComplementVirtualTemp::where('reservation_uuid', $request->reservation_uuid)->forceDelete();
        ComplementVirtualTempsBackup::where('reservation_uuid', $request->reservation_uuid)->forceDelete();
        return response()->json([
            'status' => 'success',
            'message' => 'Stock libéré avec succès'
        ]);
    }
    public function forceReleaseOrderMenuRestaurant(Request $request)
    {
        $request->validate(['order_menu_restaurant_uuid' => 'nullable|uuid']);
        MenuVirtualTemp::where('order_menu_restaurant_uuid', $request->order_menu_restaurant_uuid)
            ->where('type', 'initial')->update(['is_not_used_stock' => false]);

        MenuVirtualTemp::where('order_menu_restaurant_uuid', $request->order_menu_restaurant_uuid)
            ->where('type', 'editing')
            ->forceDelete();

        ComplementVirtualTemp::where('order_menu_restaurant_uuid', $request->order_menu_restaurant_uuid)
            ->whereIn('type', ['editing', 'initial'])
            ->forceDelete();

        ComplementVirtualTempsBackup::where('order_menu_restaurant_uuid', $request->order_menu_restaurant_uuid)
            ->whereIn('type', ['editing', 'initial'])
            ->forceDelete();

        return response()->json([
            'status' => 'success',
            'message' => 'Stock libéré avec succès'
        ]);
    }

    public function checkStockByOrder(Request $request)
    {
        $auth = auth()->user();

        $validated = $request->validate([
            'order_menu_restaurant_uuid' => ['required', 'uuid'],
            'menus' => ['required', 'array', 'min:1'],
            'menus.*.menus_restaurant_uuid' => ['required', 'uuid'],
            'menus.*.quantity' => ['required', 'numeric', 'min:1'],
        ]);

        $orderUuid = $validated['order_menu_restaurant_uuid'];
        $order = OrderMenuRestaurant::where('uuid', $orderUuid)->firstOrFail();

        $warehouseUuid = Warehouse::where('is_used_for_restaurant', true)
            ->value('uuid');
        $stockErrors = [];
        $menusUuid = collect($validated['menus'])->pluck('menus_restaurant_uuid');

        $menuItems = MenuOrderItem::with('product')
            ->whereIn('menus_restaurant_uuid', $menusUuid)
            ->get()
            ->groupBy('menus_restaurant_uuid');

        $MenuUuids = collect($validated['menus'])
            ->pluck('menus_restaurant_uuid')
            ->unique()
            ->toArray();

        MenuVirtualTemp::where('order_menu_restaurant_uuid', $orderUuid)
            ->where('status', 'pending')
            ->whereIn('menus_restaurant_uuid', $MenuUuids)
            ->forceDelete();

        foreach ($validated['menus'] as $menuInput) {
            $menuUuid = $menuInput['menus_restaurant_uuid'];
            if (!isset($menuItems[$menuUuid]) || $menuItems[$menuUuid]->isEmpty()) {
                continue;
            }

            foreach ($menuItems[$menuInput['menus_restaurant_uuid']] ?? [] as $item) {

                $requiredQty = (int) $menuInput['quantity'] * (int) $item->quantity_used;

                $realStock = (float) ProductPoint::where('produit_uuid', $item->product_uuid)
                    ->where('point_uuid', $warehouseUuid)
                    ->value('quantity') ?? 0;

                $reservedStock = (float) MenuVirtualTemp::where('product_uuid', $item->product_uuid)
                    ->where('status', 'pending')
                    ->where('type', '!=', 'not_used')
                    ->when($orderUuid, function ($q) use ($orderUuid) {
                        $q->where(function ($sub) use ($orderUuid) {
                            $sub->where('order_menu_restaurant_uuid', $orderUuid)
                                ->orWhere(function ($s) use ($orderUuid) {
                                    $s->whereNotNull('order_menu_restaurant_uuid')
                                        ->where('order_menu_restaurant_uuid', '!=', $orderUuid);
                                });
                        });
                    })
                    ->sum('quantity_used');

                $ComplementreservedStock = (float) ComplementVirtualTemp::where('product_uuid', $item->product_uuid)
                    ->where('status', 'pending')
                    ->where('type', '!=', 'not_used')
                    ->when($orderUuid, function ($q) use ($orderUuid) {
                        $q->where(function ($sub) use ($orderUuid) {
                            $sub->where('order_menu_restaurant_uuid', $orderUuid)
                                ->orWhere(function ($s) use ($orderUuid) {
                                    $s->whereNotNull('order_menu_restaurant_uuid')
                                        ->where('order_menu_restaurant_uuid', '!=', $orderUuid);
                                });
                        });
                    })
                    ->sum('quantity_used');

                $availableStock = max(0, $realStock - $reservedStock - $ComplementreservedStock);

                if ($requiredQty > $availableStock) {
                    $stockErrors[] = [
                        'product_name' => $item->product->name ?? 'Inconnu',
                        'quantity_required' => $requiredQty,
                        'quantity_available' => $availableStock,
                    ];
                }
            }
        }

        // ❌ ERREUR STOCK
        if (!empty($stockErrors)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Stock insuffisant',
                'details' => $stockErrors
            ], 422);
        }

        foreach ($validated['menus'] as $menuInput) {
            $menuUuid = $menuInput['menus_restaurant_uuid'];
            if (!isset($menuItems[$menuUuid]) || $menuItems[$menuUuid]->isEmpty()) {
                continue;
            }

            foreach ($menuItems[$menuInput['menus_restaurant_uuid']] ?? [] as $item) {
                MenuVirtualTemp::create([
                    'order_menu_restaurant_uuid' => $orderUuid,
                    'menus_restaurant_uuid' => $menuInput['menus_restaurant_uuid'],
                    'product_uuid' => $item->product_uuid,
                    'type' => 'initial',
                    'reservation_uuid' => $order->reservation_uuid,
                    'quantity' => $menuInput['quantity'],
                    'quantity_used' => $menuInput['quantity'] * $item->quantity_used,
                    'created_by' => $auth->id,
                    'updated_by' => $auth->id,
                    'status' => 'pending',
                    'last_activity_at' => now(),
                ]);
            }
        }

        $order->update([
            'is_in_editing' => true,
            'editing_by' => $auth->id,
            'editing_started_at' => now(),
            'rollback_at' => null
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Stock OK pour modification commande',
            'expires_in_minutes' => $this->getLogoutMinutes(),

        ]);
    }

    public function appendDrinksToOrder(Request $request)
    {
        $auth = auth()->user();

        DB::beginTransaction();

        try {

            $validated = $request->validate([
                'order_menu_restaurant_uuid' => ['required', 'uuid'],
                'drinks' => ['required', 'array', 'min:1'],
                'drinks.*.drink_restaurant_uuid' => ['required', 'uuid', 'exists:restaurant_drink_configurations,uuid'],
                'drinks.*.quantity' => ['required', 'numeric', 'min:1'],
            ]);

            $orderUuid = $validated['order_menu_restaurant_uuid'];

            $warehouseDistribution = Warehouse::where('is_bar_warehouse', true)->firstOrFail();
            $warehouseTransformation = Warehouse::where('is_used_for_drinks_transformation', true)->firstOrFail();
            $order = OrderMenuRestaurant::where('uuid', $orderUuid)->firstOrFail();
            $reservationUuid = $order->reservation_uuid;

            $stockErrors = [];

            foreach ($validated['drinks'] as $drinkInput) {

                $drinkConfig = RestaurantDrinkConfiguration::with('product')
                    ->find($drinkInput['drink_restaurant_uuid']);

                if (!$drinkConfig) {
                    continue;
                }

                $qty = (float) $drinkInput['quantity'];

                if ($drinkConfig->is_transformable_product) {

                    $composition = DrinkComposition::with('items.product')
                        ->where(
                            'drinks_restaurant_uuid',
                            $drinkConfig->uuid
                        )
                        ->first();

                    if (!$composition || $composition->items->isEmpty()) {

                        $stockErrors[] = [
                            'drink_name' => $drinkConfig->drink_name,
                            'quantity_required' => $qty,
                            'quantity_in_stock' => 0,
                            'error' => 'Aucune composition trouvée'
                        ];

                        continue;
                    }

                    foreach ($composition->items as $item) {

                        if (!$item->product_uuid) {
                            continue;
                        }

                        $requiredQty =
                            $qty * (float) $item->quantity_used;

                        /*
                        |--------------------------------------------------------------------------
                        | STOCK DISPONIBLE
                        |--------------------------------------------------------------------------
                        */
                        $available = $this->getDrinkAvailableStock(
                            $item->product_uuid,
                            $warehouseTransformation->uuid,
                            0,
                            null,
                            $orderUuid
                        );

                        /*
                        |--------------------------------------------------------------------------
                        | CHECK
                        |--------------------------------------------------------------------------
                        */
                        if ($requiredQty > $available) {

                            $stockErrors[] = [
                                'drink_name' => $drinkConfig->drink_name,
                                'product_name' => $item->product?->name,
                                'quantity_required' => $requiredQty,
                                'quantity_in_stock' => $available,
                                'error' => "{$item->product?->name} : demandé {$requiredQty}, disponible {$available}",
                            ];

                            continue;
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | 💾 SAVE TEMP
                        |--------------------------------------------------------------------------
                        */
                        DrinksVirtualTemp::create([
                            'reservation_uuid' => $reservationUuid,
                            'order_menu_restaurant_uuid' => $orderUuid,
                            'drink_restaurant_uuid' => $drinkConfig->uuid,
                            'product_uuid' => $item->product_uuid,
                            'quantity' => $qty,
                            'quantity_used' => $requiredQty,
                            'type' => 'initial',
                            'status' => 'pending',
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                            'last_activity_at' => now()
                        ]);
                    }

                }

                /*
                |--------------------------------------------------------------------------
                | 🍺 SIMPLE
                |--------------------------------------------------------------------------
                */
                else {

                    if (!$drinkConfig->product_uuid) {

                        $stockErrors[] = [
                            'drink_name' => $drinkConfig->drink_name,
                            'quantity_required' => $qty,
                            'quantity_in_stock' => 0,
                            'error' => 'Produit introuvable'
                        ];

                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | STOCK DISPONIBLE
                    |--------------------------------------------------------------------------
                    */
                    $available = $this->getDrinkAvailableStock(
                        $drinkConfig->product_uuid,
                        $warehouseDistribution->uuid,
                        0,
                        null,
                        $orderUuid
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | CHECK
                    |--------------------------------------------------------------------------
                    */
                    if ($qty > $available) {

                        $stockErrors[] = [
                            'drink_name' => $drinkConfig->drink_name,
                            'product_name' => $drinkConfig->product?->name,
                            'quantity_required' => $qty,
                            'quantity_in_stock' => $available,
                            'error' => "{$drinkConfig->drink_name} : demandé {$qty}, disponible {$available}",
                        ];

                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | 💾 SAVE TEMP
                    |--------------------------------------------------------------------------
                    */
                    DrinksVirtualTemp::create([
                        'reservation_uuid' => $reservationUuid,
                        'order_menu_restaurant_uuid' => $orderUuid,
                        'drink_restaurant_uuid' => $drinkConfig->uuid,
                        'product_uuid' => $drinkConfig->product_uuid,
                        'quantity' => $qty,
                        'quantity_used' => $qty,
                        'type' => 'initial',
                        'status' => 'pending',
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                        'last_activity_at' => now()
                    ]);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | ERRORS
            |--------------------------------------------------------------------------
            */
            if (!empty($stockErrors)) {

                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => collect($stockErrors)
                        ->pluck('error')
                        ->implode(' | '),
                    'details' => $stockErrors,
                ], 422);
            }
            $order->update(['is_in_editing' => true, 'editing_by' => $auth->id, 'editing_started_at' => now(),'rollback_at' => null, ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Stock boissons OK pour commande',
                'expires_in_minutes' => $this->getLogoutMinutes(),
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {

            DB::rollBack();

            return response()->json([
                'status' => 'validation_error',
                'errors' => $e->errors(),
            ], 422);

        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error('checkDrinksStockByOrder ERROR', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function appendMenusToOrder(Request $request)
    {
        $auth = auth()->user();

        $validated = $request->validate([
            'order_menu_restaurant_uuid' => ['required', 'uuid'],
            'menus' => ['required', 'array', 'min:1'],
            'menus.*.menus_restaurant_uuid' => ['required', 'uuid'],
            'menus.*.quantity' => ['required', 'numeric', 'min:1'],
        ]);

        $orderUuid = $validated['order_menu_restaurant_uuid'];
        $order = OrderMenuRestaurant::where('uuid', $orderUuid)->firstOrFail();
        $reservationUuid = $order->reservation_uuid;

        $warehouseUuid = Warehouse::where('is_used_for_restaurant', true)
            ->value('uuid');

        $stockErrors = [];

        // 🔥 charger UNE FOIS toutes les compositions
        $menusUuid = collect($validated['menus'])->pluck('menus_restaurant_uuid');

        $menuItems = MenuOrderItem::with('product')
            ->whereIn('menus_restaurant_uuid', $menusUuid)
            ->get()
            ->groupBy('menus_restaurant_uuid');

        foreach ($validated['menus'] as $menuInput) {

            foreach ($menuItems[$menuInput['menus_restaurant_uuid']] ?? [] as $item) {

                $requiredQty = (int) $menuInput['quantity'] * (int) $item->quantity_used;

                // 🔥 stock réel
                $realStock = (float) ProductPoint::where('produit_uuid', $item->product_uuid)
                    ->where('point_uuid', $warehouseUuid)
                    ->value('quantity') ?? 0;

                $reservedStock = (float) MenuVirtualTemp::where('product_uuid', $item->product_uuid)
                    ->where('status', 'pending')
                    ->where('type', '!=', 'not_used')
                    ->when($orderUuid, function ($q) use ($orderUuid) {
                        $q->where(function ($sub) use ($orderUuid) {
                            $sub->where('order_menu_restaurant_uuid', $orderUuid)
                                ->orWhere(function ($s) use ($orderUuid) {
                                    $s->whereNotNull('order_menu_restaurant_uuid')
                                        ->where('order_menu_restaurant_uuid', '!=', $orderUuid);
                                });
                        });
                    })

                    ->sum('quantity_used');

                $availableStock = max(0, $realStock - $reservedStock);

                if ($requiredQty > $availableStock) {
                    $stockErrors[] = [
                        'product_name' => $item->product->name ?? 'Inconnu',
                        'quantity_required' => $requiredQty,
                        'quantity_available' => $availableStock,
                    ];
                }
            }
        }

        // ❌ ERREUR STOCK
        if (!empty($stockErrors)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Stock insuffisant',
                'details' => $stockErrors
            ], 422);
        }

        foreach ($validated['menus'] as $menuInput) {

            foreach ($menuItems[$menuInput['menus_restaurant_uuid']] ?? [] as $item) {

                MenuVirtualTemp::create([
                    'reservation_uuid' => $reservationUuid,
                    'order_menu_restaurant_uuid' => $orderUuid,
                    'menus_restaurant_uuid' => $menuInput['menus_restaurant_uuid'],
                    'product_uuid' => $item->product_uuid,
                    'type' => 'initial',
                    'quantity' => $menuInput['quantity'],
                    'quantity_used' => $menuInput['quantity'] * $item->quantity_used,
                    'status' => 'pending',
                    'created_by' => $auth->id,
                    'updated_by' => $auth->id,
                    'last_activity_at' => now()
                ]);
            }
        }
        $order->update(['is_in_editing' => true, 'editing_by' => $auth->id, 'editing_started_at' => now(),'rollback_at' => null, ]);
        return response()->json([
            'status' => 'success',
            'message' => 'Stock OK pour modification commande',
            'expires_in_minutes' => $this->getLogoutMinutes(),

        ]);
    }
    public function checkDrinksStockByOrder(Request $request)
    {
        $auth = auth()->user();

        DB::beginTransaction();

        try {

            $validated = $request->validate([
                'order_menu_restaurant_uuid' => ['required', 'uuid'],

                'drinks' => ['required', 'array', 'min:1'],

                'drinks.*.drink_restaurant_uuid' => [
                    'required',
                    'uuid',
                    'exists:restaurant_drink_configurations,uuid'
                ],

                'drinks.*.quantity' => ['required', 'numeric', 'min:1'],
            ]);

            $orderUuid = $validated['order_menu_restaurant_uuid'];
            $order = OrderMenuRestaurant::where('uuid', $orderUuid)->firstOrFail();

            /*
            |--------------------------------------------------------------------------
            | ENTREPÔTS
            |--------------------------------------------------------------------------
            */
            $warehouseDistribution = Warehouse::where(
                'is_bar_warehouse',
                true
            )->firstOrFail();

            $warehouseTransformation = Warehouse::where(
                'is_used_for_drinks_transformation',
                true
            )->firstOrFail();

            /*
            |--------------------------------------------------------------------------
            | 🔥 DRINKS ENVOYÉS
            |--------------------------------------------------------------------------
            */
            $drinkUuids = collect($validated['drinks'])
                ->pluck('drink_restaurant_uuid')
                ->unique()
                ->toArray();

            DrinksVirtualTemp::where('order_menu_restaurant_uuid', $orderUuid)
                ->where('status', 'pending')
                ->whereIn('drink_restaurant_uuid', $drinkUuids)
                ->forceDelete();


            $stockErrors = [];

            /*
            |--------------------------------------------------------------------------
            | CHECK STOCK
            |--------------------------------------------------------------------------
            */
            foreach ($validated['drinks'] as $drinkInput) {

                $drinkConfig = RestaurantDrinkConfiguration::with('product')
                    ->find($drinkInput['drink_restaurant_uuid']);

                if (!$drinkConfig) {
                    continue;
                }

                $qty = (float) $drinkInput['quantity'];

                /*
                |--------------------------------------------------------------------------
                | 🍹 TRANSFORMABLE
                |--------------------------------------------------------------------------
                */
                if ($drinkConfig->is_transformable_product) {

                    $composition = DrinkComposition::with('items.product')
                        ->where(
                            'drinks_restaurant_uuid',
                            $drinkConfig->uuid
                        )
                        ->first();

                    if (!$composition || $composition->items->isEmpty()) {

                        $stockErrors[] = [
                            'drink_name' => $drinkConfig->drink_name,
                            'quantity_required' => $qty,
                            'quantity_in_stock' => 0,
                            'error' => 'Aucune composition trouvée'
                        ];

                        continue;
                    }

                    foreach ($composition->items as $item) {

                        if (!$item->product_uuid) {
                            continue;
                        }

                        $requiredQty =
                            $qty * (float) $item->quantity_used;

                        /*
                        |--------------------------------------------------------------------------
                        | STOCK DISPONIBLE
                        |--------------------------------------------------------------------------
                        */
                        $available = $this->getDrinkAvailableStock(
                            $item->product_uuid,
                            $warehouseTransformation->uuid,
                            0,
                            null,
                            $orderUuid
                        );

                        /*
                        |--------------------------------------------------------------------------
                        | CHECK
                        |--------------------------------------------------------------------------
                        */
                        if ($requiredQty > $available) {

                            $stockErrors[] = [
                                'drink_name' => $drinkConfig->drink_name,
                                'product_name' => $item->product?->name,
                                'quantity_required' => $requiredQty,
                                'quantity_in_stock' => $available,
                                'error' => "{$item->product?->name} : demandé {$requiredQty}, disponible {$available}",
                            ];

                            continue;
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | 💾 SAVE TEMP
                        |--------------------------------------------------------------------------
                        */
                        DrinksVirtualTemp::create([
                            'reservation_uuid' => $order->reservation_uuid,
                            'order_menu_restaurant_uuid' => $orderUuid,
                            'drink_restaurant_uuid' => $drinkConfig->uuid,
                            'product_uuid' => $item->product_uuid,
                            'quantity' => $qty,
                            'quantity_used' => $requiredQty,
                            'type' => 'editing',
                            'status' => 'pending',
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                            'last_activity_at' => now(),
                        ]);
                    }

                }

                /*
                |--------------------------------------------------------------------------
                | 🍺 SIMPLE
                |--------------------------------------------------------------------------
                */
                else {

                    if (!$drinkConfig->product_uuid) {

                        $stockErrors[] = [
                            'drink_name' => $drinkConfig->drink_name ?? 'Boisson inconnue',
                            'quantity_required' => $qty,
                            'quantity_in_stock' => 0,
                            'error' => 'Produit introuvable'
                        ];

                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | STOCK DISPONIBLE
                    |--------------------------------------------------------------------------
                    */
                    $available = $this->getDrinkAvailableStock(
                        $drinkConfig->product_uuid,
                        $warehouseDistribution->uuid,
                        0,
                        null,
                        $orderUuid
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | CHECK
                    |--------------------------------------------------------------------------
                    */
                    if ($qty > $available) {

                        $stockErrors[] = [
                            'drink_name' => $drinkConfig->drink_name ?? 'Boisson inconnue',
                            'product_name' => optional($drinkConfig->product)->name,
                            'quantity_required' => $qty,
                            'quantity_in_stock' => $available,
                            'error' => ($drinkConfig->drink_name ?? 'Boisson')
                                . " : demandé {$qty}, disponible {$available}",
                        ];

                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | 💾 SAVE TEMP
                    |--------------------------------------------------------------------------
                    */
                    DrinksVirtualTemp::create([
                        'order_menu_restaurant_uuid' => $orderUuid,
                        'reservation_uuid' => $order->reservation_uuid,
                        'drink_restaurant_uuid' => $drinkConfig->uuid,
                        'product_uuid' => $drinkConfig->product_uuid,
                        'quantity' => $qty,
                        'quantity_used' => $qty,
                        'type' => 'editing',
                        'status' => 'pending',
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                        'last_activity_at' => now()
                    ]);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | ERRORS
            |--------------------------------------------------------------------------
            */
            if (!empty($stockErrors)) {

                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => collect($stockErrors)
                        ->pluck('error')
                        ->implode(' | '),
                    'details' => $stockErrors,
                ], 422);
            }

            $order->update([
                'is_in_editing' => true,
                'editing_by' => $auth->id,
                'editing_started_at' => now(),
                'rollback_at' => null,
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Stock boissons OK pour commande',
                'expires_in_minutes' => $this->getLogoutMinutes(),
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {

            DB::rollBack();

            return response()->json([
                'status' => 'validation_error',
                'errors' => $e->errors(),
            ], 422);

        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error('checkDrinksStockByOrder ERROR', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function checkStock(
        $productUuid,
        $warehouseUuid,
        $quantity,
        $orderUuid = null,
        $reservationUuid = null
    ) {

        $realStock = (float) ProductPoint::where('produit_uuid', $productUuid)
            ->where('point_uuid', $warehouseUuid)
            ->value('quantity') ?? 0;

        $reservedStock = (float) MenuVirtualTemp::where('product_uuid', $productUuid)
            ->where('status', 'pending')
            ->where('type', '!=', 'not_used')
            ->when($reservationUuid, function ($q) use ($reservationUuid) {
                $q->where(function ($sub) use ($reservationUuid) {
                    $sub->where('reservation_uuid', $reservationUuid)
                        ->orWhere(function ($s) use ($reservationUuid) {
                            $s->whereNotNull('reservation_uuid')
                                ->where('reservation_uuid', '!=', $reservationUuid);
                        });
                });
            })

            ->sum('quantity_used');

        $ComplementreservedStock = (float) ComplementVirtualTemp::where('product_uuid', $productUuid)
            ->where('status', 'pending')
            ->where('type', '!=', 'not_used')
            ->when($reservationUuid, function ($q) use ($reservationUuid) {
                $q->where(function ($sub) use ($reservationUuid) {
                    $sub->where('reservation_uuid', $reservationUuid)
                        ->orWhere(function ($s) use ($reservationUuid) {
                            $s->whereNotNull('reservation_uuid')
                                ->where('reservation_uuid', '!=', $reservationUuid);
                        });
                });
            })

            ->sum('quantity_used');

        $availableStock = max(0, $realStock - $reservedStock - $ComplementreservedStock);

        if ($availableStock < 0) {
            $availableStock = 0;
        }

        if ($quantity > $availableStock) {

            $productName = Product::where('uuid', $productUuid)
                ->value('name') ?? 'Produit inconnu';

            throw new \Exception(
                "Stock insuffisant pour « {$productName} ». Disponible : {$availableStock}, Requis : {$quantity}"
            );
        }

        return $availableStock;
    }

    public function reserveStock($orderUuid, $itemUuid, $itemType, $productUuid, $quantity, $auth, $warehouseUuid, $quantityUsed) {
        $realStock = (float) ProductPoint::where('produit_uuid', $productUuid)
            ->where('point_uuid', $warehouseUuid)
            ->value('quantity') ?? 0;

        $reservedStock = (float) VirtualOrderMenuRestaurant::where('product_uuid', $productUuid)
            ->where('status', 'pending')
            ->where('item_type', 'menu')
            ->sum('quantity_reserved');

        $availableStock = max(0, $realStock - $reservedStock);

        if ($quantityUsed > $availableStock) {
            $productName = Product::where('uuid', $productUuid)->value('name') ?? 'Produit inconnu';

            throw new \Exception(
                "Stock insuffisant pour « {$productName} ». Disponible : {$availableStock}, Requis : {$quantityUsed}"
            );
        }

        VirtualOrderMenuRestaurant::create([
            'orders_menu_restaurant_uuid' => $orderUuid,
            'item_uuid' => $itemUuid,
            'item_type' => $itemType,
            'product_uuid' => $productUuid,
            'quantity' => $quantity,
            'quantity_reserved' => $quantityUsed,
            'quantity_exactly' => $quantityUsed,
            'quantity_delivered_exactly' => 0,
            'status' => 'pending',
            'created_by' => $auth->id,
            'updated_by' => $auth->id,
            'is_last_items' => true,
            'warehouse_uuid' => $warehouseUuid
        ]);
    }
    public function releaseStock($orderUuid, $itemUuid, $itemType, $productUuid, $quantity, $auth, $warehouseUuid)
    {
        // 🔹 On récupère les réservations en attente
        $reservations = VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $orderUuid)
            ->where('item_uuid', $itemUuid)
            ->where('product_uuid', $productUuid)
            ->where('status', 'pending')
            ->orderBy('created_at', 'desc')
            ->get();

        $remainingToRelease = $quantity;

        foreach ($reservations as $reservation) {

            if ($remainingToRelease <= 0) break;

            $deduct = min($reservation->quantity_reserved, $remainingToRelease);

            $reservation->quantity_reserved -= $deduct;
            $reservation->updated_by = $auth->id;

            if ($reservation->quantity_reserved <= 0) {
                $reservation->delete();
            } else {
                $reservation->save();
            }

            $remainingToRelease -= $deduct;
        }
    }
    private function reserveDrinkStock($orderUuid, $drinkOrderUuid, $productUuid, $quantity, $auth, $warehouseUuid, $quantityUsed) {
        $realStock = (float) ProductPoint::where('produit_uuid', $productUuid)
            ->where('point_uuid', $warehouseUuid)
            ->value('quantity') ?? 0;

        $reservedStock = (float) VirtualOrderMenuRestaurant::where('product_uuid', $productUuid)
            ->where('status', 'pending')
            ->where('item_type', 'drink')
            ->sum('quantity_reserved');

        $availableStock = max(0, $realStock - $reservedStock);

        if ($quantityUsed > $availableStock) {
            $productName = Product::where('uuid', $productUuid)->value('name') ?? 'Produit inconnu';

            throw new \Exception(
                "Stock insuffisant pour « {$productName} ». Disponible : {$availableStock}, Requis : {$quantityUsed}"
            );
        }

        VirtualOrderMenuRestaurant::create([
            'orders_menu_restaurant_uuid' => $orderUuid,
            'item_type' => 'drink',
            'item_uuid' => $drinkOrderUuid,
            'product_uuid' => $productUuid,
            'quantity_reserved' => $quantityUsed,
            'quantity_exactly' => $quantityUsed,
            'quantity_delivered_exactly' => 0,
            'quantity' => $quantity,
            'status' => 'pending',
            'created_by' => $auth->id,
            'updated_by' => $auth->id,
            'is_last_items' => true,
            'warehouse_uuid' => $warehouseUuid
        ]);
    }
    public function cancelRervationsAfterValidation(Request $request)
    {
        $validated = $request->validate([
            'order_menu_restaurant_uuid' => ['nullable', 'uuid'],
        ]);

        $orderUuid = $validated['order_menu_restaurant_uuid'];
        $order = OrderMenuRestaurant::where('uuid', $orderUuid)->firstOrFail();

        DB::transaction(function () use ($orderUuid, $order) {

            ComplementVirtualTemp::where('order_menu_restaurant_uuid', $orderUuid)
                ->where(function ($query) {
                    $query->whereIn('type', ['initial', 'editing', 'not_used'])
                        ->orWhereNull('reservation_uuid');
                })
                ->forceDelete();

            $complements = ComplementVirtualTempsBackup::where('order_menu_restaurant_uuid', $orderUuid)
                ->where(function ($query) {
                    $query->whereIn('type', ['initial', 'editing', 'not_used'])
                        ->orWhereNull('reservation_uuid');
                })
                ->get();

            foreach ($complements as $item) {
                ComplementVirtualTemp::create([
                    'uuid' => $item->uuid,
                    'cart_line_uuid' => $item->cart_line_uuid,
                    'reservation_uuid' => $item->reservation_uuid,
                    'order_menu_restaurant_uuid' => $orderUuid,
                    'menu_uuid' => $item->menu_uuid,
                    'complement_uuid' => $item->complement_uuid,
                    'product_uuid' => $item->product_uuid,
                    'type' => $item->type,
                    'status' => $item->status,
                    'quantity' => $item->quantity,
                    'menu_quantity' => $item->menu_quantity,
                    'quantity_used' => $item->quantity_used,
                    'created_by' => $item->created_by,
                    'updated_by' => auth()->id(),
                    'last_activity_at' => now(),
                ]);
            }

            MenuVirtualTemp::where('order_menu_restaurant_uuid', $orderUuid)
                ->where(function ($query) {
                    $query->whereIn('type', ['initial', 'editing', 'not_used'])
                        ->orWhereNull('reservation_uuid');
                })
                ->forceDelete();

            $virtualItems = VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $orderUuid)
                ->where('status', 'pending')
                ->where('item_type', 'menu')
                ->get();

            $ItemMenu = OrderMenuRestaurantItem::where('order_menu_restaurant_uuid', $orderUuid)->get();

            foreach ($virtualItems as $item) {
                $menuItem = $ItemMenu->firstWhere('uuid', $item->item_uuid);
                if (!$menuItem) continue;

                MenuVirtualTemp::create([
                    'order_menu_restaurant_uuid' => $orderUuid,
                    'reservation_uuid' => $order->reservation_uuid,
                    'menus_restaurant_uuid' => $menuItem->menus_restaurant_uuid,
                    'product_uuid' => $item->product_uuid,
                    'type' => 'initial',
                    'quantity' => $item->quantity,
                    'quantity_used' => $item->quantity_exactly,
                    'status' => 'pending',
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                    'last_activity_at' => now()
                ]);
            }

            DrinksVirtualTemp::where('order_menu_restaurant_uuid', $orderUuid)
                ->where(function ($query) {
                    $query->whereIn('type', ['initial', 'editing'])
                        ->orWhereNull('reservation_uuid');
                })
                ->forceDelete();

            $virtualItemsDrinks = VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $orderUuid)
                ->where('status', 'pending')
                ->where('item_type', 'drink')
                ->get();

            $itemDrinks = OrderRestaurantDrink::where('order_menu_restaurant_uuid', $orderUuid)->get();

            foreach ($virtualItemsDrinks as $item) {
                $realDrink = $itemDrinks->firstWhere('uuid', $item->item_uuid);
                if (!$realDrink) continue;

                DrinksVirtualTemp::create([
                    'order_menu_restaurant_uuid' => $orderUuid,
                    'reservation_uuid' => $order->reservation_uuid,
                    'product_uuid' => $item->product_uuid,
                    'drink_restaurant_uuid' => $realDrink->drink_restaurant_uuid,
                    'type' => 'initial',
                    'quantity' => $item->quantity,
                    'quantity_used' => $item->quantity_exactly,
                    'status' => 'pending',
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                    'last_activity_at' => now()
                ]);
            }

            OrderMenuRestaurant::where('uuid', $orderUuid)
                ->update([
                    'is_in_editing' => false,
                    'editing_by' => null,
                    'editing_started_at' => null,
                ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Modifications annulées, retour à l’état initial'
        ]);
    }
    public function cancelCurrentRervations(Request $request)
    {
        $validated = $request->validate([
            'reservation_uuid' => ['nullable', 'uuid'],
        ]);

        $reservationUuid = $validated['reservation_uuid'];
        MenuVirtualTemp::where('reservation_uuid', $reservationUuid)->where('type', 'initial')
            ->whereNull('order_menu_restaurant_uuid')->forceDelete();

        DrinksVirtualTemp::where('reservation_uuid', $reservationUuid)->where('type', 'initial')
            ->whereNull('order_menu_restaurant_uuid')->forceDelete();

        ComplementVirtualTemp::where('reservation_uuid', $reservationUuid)->where('type', 'initial')
            ->whereNull('order_menu_restaurant_uuid')->forceDelete();

        ComplementVirtualTempsBackup::where('reservation_uuid', $reservationUuid)->where('type', 'initial')
            ->whereNull('order_menu_restaurant_uuid')->forceDelete();

        return response()->json([
            'status' => 'success',
            'message' => 'Retour à l’état initial effectué'
        ]);
    }

    public function removeAbandonedReservation(Request $request)
    {
        $validated = $request->validate([
            'reservation_uuid' => ['required', 'uuid'],
        ]);

        $reservationUuid = $validated['reservation_uuid'];

        MenuVirtualTemp::where('reservation_uuid', $reservationUuid)
            ->where('type', 'initial')
            ->whereNull('order_menu_restaurant_uuid')
            ->forceDelete();

        DrinksVirtualTemp::where('reservation_uuid', $reservationUuid)
            ->where('type', 'initial')
            ->whereNull('order_menu_restaurant_uuid')
            ->forceDelete();

        ComplementVirtualTemp::where('reservation_uuid', $reservationUuid)
            ->where('type', 'initial')
            ->whereNull('order_menu_restaurant_uuid')
            ->forceDelete();

        ComplementVirtualTempsBackup::where('reservation_uuid', $reservationUuid)
            ->where('type', 'initial')
            ->whereNull('order_menu_restaurant_uuid')
            ->forceDelete();

        return response()->json([
            'status' => 'success',
            'message' => 'Réservation temporaire supprimée'
        ]);
    }

    private function calculateMenuCostSnapshot($menu, array $mInput, \Carbon\Carbon $orderDate): array
    {
        $compositionItemsCost = 0;

        $menuItems = \App\Models\MenuOrderItem::with('product')
            ->where('menus_restaurant_uuid', $menu->uuid)
            ->get();

        foreach ($menuItems as $compItem) {
            $productUuid = $compItem->product_uuid;
            $latestSupplyItem = DB::table('supply_items as si')
                ->join('supplies as s', 's.uuid', '=', 'si.supply_uuid')
                ->where('si.product_uuid', $productUuid)
                ->whereNotNull('si.unit_price')
                ->whereNull('si.deleted_at')
                ->whereIn('s.status', [
                    \App\Enums\SupplyStatus::VALIDATED->value,
                    \App\Enums\SupplyStatus::PARTIALLY_VALIDATED->value
                ])
                ->where('si.quantity_supplied', '>', 0)
                ->orderBy('s.supply_date', 'desc')
                ->orderBy('s.created_at', 'desc')
                ->select('si.unit_price', 'si.quantity_supplied', 's.supply_date')
                ->first();

            $supplyDate = null;
            if ($latestSupplyItem) {
                $unitPrice = floatval($latestSupplyItem->unit_price);
            } else {
                $unitPrice = floatval($compItem->product->purchase_cost ?? 0);
            }
            $quantityUsed = floatval($compItem->quantity_used ?? 0);

            $compositionItemsCost += ($unitPrice * $quantityUsed);
        }

        $snapshotAdditionalCost = floatval($menu->additional_cost ?? 0);
        $snapshotCompositionCost = $snapshotAdditionalCost + $compositionItemsCost;
        $snapshotComplementsCost = 0;

        if (!empty($mInput['complements']) && is_array($mInput['complements'])) {
            foreach ($mInput['complements'] as $compInput) {
                $complementModel = \App\Models\ConfigurationsComplement::where('uuid', $compInput['complement_uuid'])->first();
                $compCost = floatval($complementModel->additional_cost ?? $complementModel->production_cost ?? 0);
                $snapshotComplementsCost += $compCost;
            }
        }

        return [
            'snapshot_additional_cost'  => $snapshotAdditionalCost,
            'snapshot_composition_cost' => $snapshotCompositionCost,
            'snapshot_complements_cost' => $snapshotComplementsCost,
        ];
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::store
     * @code BAR, RESTAURANT
     * @permission_desc Créer une commande
     */
    public function store(Request $request)
    {
        $auth = auth()->user();
        DB::beginTransaction();

        try {
            $validated = $request->validate([
                'reservation_uuid' => ['nullable', 'uuid'],
                'others_informations' => ['nullable', 'string'],
                'type_clients_for_payment' => ['required', 'string', new Enum(TypeClientsForPaiment::class)],
                'restaurant_table_uuid' => ['nullable','uuid','required_if:type_clients_for_payment,' . ConsumptionType::DINE_IN->value, 'exists:restaurant_tables,uuid'],
                'order_menu_restaurant_date' => ['nullable', 'date'],
                'consumption_type' => ['required', 'string', new Enum(ConsumptionType::class)],
                'partners_restaurant_uuid' => ['nullable', 'uuid', 'required_if:type_clients_for_payment,' . TypeClientsForPaiment::PARTNER->value, 'exists:restaurant_partners,uuid'],
                'free_client_for_restaurant_uuid' => ['nullable', 'uuid', 'required_if:type_clients_for_payment,' . TypeClientsForPaiment::FREE->value, 'exists:free_clients_restaurants,uuid'],
                'warehouse_uuid' => ['nullable', 'uuid', 'exists:warehouses,uuid'],
                'restaurant_room_uuid' => ['nullable', 'uuid', 'exists:restaurant_rooms,uuid'],

                'menus' => ['nullable', 'array', 'required_without:drinks'],
                'menus.*.menus_restaurant_uuid' => ['required_with:menus', 'uuid', 'exists:menus_restaurants,uuid'],
                'menus.*.quantity' => ['required_with:menus', 'numeric', 'min:1'],
                'menus.*.unit_price' => ['nullable', 'numeric', 'min:0'],

                'menus.*.complements' => ['nullable', 'array'],
                'menus.*.complements.*.complement_uuid' => ['required', 'uuid', 'exists:configurations_complements,uuid'],
                'menus.*.complements.*.quantity' => ['nullable', 'numeric', 'min:0'],
                'menus.*.complements.*.menu_uuid' => ['nullable', 'uuid', 'exists:menus_restaurants,uuid'],

                'remise' => ['nullable', 'numeric', 'min:0'],
                'full_name' => ['nullable', 'string', 'max:255'],

                'drinks' => ['nullable', 'array', 'required_without:menus'],
                'drinks.*.drink_restaurant_uuid' => ['required_with:drinks', 'uuid', 'exists:restaurant_drink_configurations,uuid'],
                'drinks.*.quantity' => ['required_with:drinks', 'numeric', 'min:1'],
                'drinks.*.unit_price' => ['nullable', 'numeric', 'min:0'],

                'sales_category_type' => ['required', new Enum(ChooseRubriquesSall::class)],
                'sales_category_uuid' => ['nullable', 'uuid', 'exists:sales_categories,uuid'],
                'room_service_uuid' => ['nullable', 'uuid', 'exists:room_services,uuid'],
                'price_for_room_service' => ['nullable', 'numeric'],
                'is_room_service' => ['nullable', 'boolean'],
                'quantity_for_room_service' => ['nullable', 'integer', 'min:0'],
                'room_service_type' => ['nullable', new Enum(RoomServiceEnum::class)],
            ]);

            $warehouse = Warehouse::where('is_used_for_restaurant', true)->firstOrFail();
            $warehouseUuid = $warehouse->uuid;

            $warehouseDrinks = Warehouse::where('is_bar_warehouse', true)->firstOrFail();
            $warehouseDrinkUuid = $warehouseDrinks->uuid;

            $warehouseTransformation = Warehouse::where('is_used_for_drinks_transformation', true)->firstOrFail();
            $warehouseTransformationUuid = $warehouseTransformation->uuid;


            if (!$warehouse || !$warehouseDrinks || !$warehouseTransformation) {
                throw new \Exception("Configuration des entrepôts incomplète");
            }

            if (!empty($validated['menus'])) {
                $errors = $this->verifyMenuStock(
                    $validated['menus'],
                    $warehouseUuid
                );
                if (!empty($errors)) {
                    $message = collect($errors)
                        ->map(function ($e) {
                            return "{$e['menu_name']} : demandé {$e['quantity_required']}, disponible {$e['quantity_available']}";
                        })
                        ->implode(' | ');
                    return response()->json([
                        'status' => 'error',
                        'message' => $message,
                        'details' => $errors
                    ], 422);
                }
            }

            if (!empty($validated['drinks'])) {
                $errors = $this->verifyBarStock(
                    $validated['drinks'],
                    $warehouseDrinkUuid,
                    $warehouseTransformationUuid,
                    $validated['reservation_uuid'] ?? null
                );
                if (!empty($errors)) {
                    $message = collect($errors)
                        ->map(fn($e) =>
                        "{$e['product_name']} : demandé {$e['quantity_required']}, disponible {$e['quantity_available']}"
                        )
                        ->implode(' | ');
                    return response()->json([
                        'status' => 'error',
                        'message' => $message,
                        'details' => $errors
                    ], 422);
                }
            }

            $salesCategoryUuid = null;
            $now = Carbon::now('Africa/Douala');
            $orderTimeStr = $now->format('H:i:s');


            if ($validated['sales_category_type'] === ChooseRubriquesSall::MANUAL->value) {
                $salesCategoryUuid = $validated['sales_category_uuid'] ?? null;
            } else {
                $salesCategories = SalesCategory::where('type', 'time_based')
                    ->where('is_active', true)
                    ->get();

                foreach ($salesCategories as $category) {
                    $startStr = Carbon::parse($category->start_time)->format('H:i:s');
                    $endStr   = Carbon::parse($category->end_time)->format('H:i:s');


                    if ($startStr <= $endStr) {
                        if ($orderTimeStr >= $startStr && $orderTimeStr <= $endStr) {
                            $salesCategoryUuid = $category->uuid;
                            break;
                        }
                    }
                    else {
                        if ($orderTimeStr >= $startStr || $orderTimeStr <= $endStr) {
                            $salesCategoryUuid = $category->uuid;
                            break;
                        }
                    }
                }

                if (!$salesCategoryUuid) {
                    $salesCategoryUuid = SalesCategory::where('type', 'time_based')
                        ->where('is_active', true)
                        ->orderBy('start_time')
                        ->first()?->uuid;
                }

                if (!$salesCategoryUuid) {
                    $salesCategoryUuid = SalesCategory::where('is_active', true)->first()?->uuid;
                }
            }


            $inputDate = $validated['order_menu_restaurant_date'] ?? null;
            if ($inputDate) {
                $orderDate = Carbon::parse($inputDate)->setTimeFrom(now());
            } else {
                $orderDate = now();
            }
            $order = OrderMenuRestaurant::create([
                'status' => \App\Enums\MenuOrderStatus::TRANSFERRED->value,
                'regulation_status' => \App\Enums\MenuOrderStatus::TRANSFERRED->value,
                'others_informations' => $validated['others_informations'],
                'type_clients_for_payment' => $validated['type_clients_for_payment'],
                'consumption_type' => $validated['consumption_type'],
                'restaurant_table_uuid' => $validated['restaurant_table_uuid'] ?? null,
                'warehouse_uuid' => $warehouseUuid,
                'partners_restaurant_uuid' => $validated['partners_restaurant_uuid'] ?? null,
                'restaurant_room_uuid' => $validated['restaurant_room_uuid'] ?? null,
                'is_used_restaurant_rooms' => !empty($validated['restaurant_room_uuid']) ? true : false,
                'free_client_for_restaurant_uuid' => $validated['free_client_for_restaurant_uuid'] ?? null,
                'order_menu_restaurant_date' => $orderDate,
                'remise' => $validated['remise'] ?? 0,
                'full_name' => $validated['full_name'] ?? null,
                'full_name_for_client_free' => $validated['full_name'] ?? null,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
                'reservation_uuid' => $validated['reservation_uuid'] ?? null,
                'sales_category_uuid' => $salesCategoryUuid,
                'sales_category_type' => $validated['sales_category_type'],
                'room_service_uuid' => $validated['room_service_uuid'] ?? null,
                'price_for_room_service' => $validated['price_for_room_service'] ?? null,
                'is_room_service' => isset($validated['room_service_type']) && $validated['room_service_type'] === \App\Enums\RoomServiceEnum::YES->value,
                'room_service_type' => $validated['room_service_type'] ?? null,
                'quantity_for_room_service' => $validated['quantity_for_room_service'] ?? null,
            ]);
            $order->timestamps = false;
            $order->created_at = $orderDate;
            $order->updated_at = $orderDate;
            $order->save();


            if (!empty($validated['menus']) && is_array($validated['menus'])) {

                if ($errors = $this->verifyMenuStock($validated['menus'], $warehouseUuid)) {
                    $message = collect($errors)->map(function ($e) {
                        return "{$e['menu_name']} : demandé {$e['quantity_required']}, disponible {$e['quantity_available']}";
                    })->implode(' | ');

                    return response()->json([
                        'status' => 'error',
                        'message' => $message,
                        'details' => $errors
                    ], 422);
                }

                foreach ($validated['menus'] as $mInput) {
                    $menu = MenuRestaurant::where('uuid', $mInput['menus_restaurant_uuid'])->first();

                    if (!$menu) continue;
                    $isFree = $validated['type_clients_for_payment'] === TypeClientsForPaiment::FREE->value;
                    $unitPrice = $mInput['unit_price'] ?? $menu->price ?? 0;
                    $costs = $this->calculateMenuCostSnapshot($menu, $mInput, $orderDate);

                    $orderItem = OrderMenuRestaurantItem::create([
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'cart_line_uuid'             => $mInput['cart_line_uuid'] ?? (string) \Illuminate\Support\Str::uuid(),
                        'menus_restaurant_uuid'      => $menu->uuid,
                        'quantity'                   => $mInput['quantity'],
                        'quantity_exactly'           => $mInput['quantity'],
                        'snapshot_additional_cost'   => $costs['snapshot_additional_cost'],
                        'snapshot_composition_cost'  => $costs['snapshot_composition_cost'],
                        'snapshot_complements_cost'  => $costs['snapshot_complements_cost'],
                        'unit_price'                 => $unitPrice,
                        'is_free'                    => $isFree,
                        'status'                     => \App\Enums\OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                        'created_by'                 => $auth->id,
                        'updated_by'                 => $auth->id,
                        'is_last_items'              => true,
                        'price_for_room_service'     => $order->price_for_room_service,
                        'is_room_service'            => $order->is_room_service,
                    ]);

                    if (!empty($mInput['complements']) && is_array($mInput['complements'])) {
                        foreach ($mInput['complements'] as $compInput) {
                            \App\Models\OrderMenuRestaurantItemComplement::create([
                                'order_menu_restaurant_item_uuid' => $orderItem->uuid,
                                'configuration_complement_uuid'  => $compInput['complement_uuid'],
                                'quantity' => $compInput['quantity'],
                                'menu_uuid' => $menu->uuid,
                                'reservation_uuid' => $validated['reservation_uuid'] ?? null,
                                'order_menu_restaurant_uuid' => $order->uuid,
                                'created_by'                      => $auth->id,
                                'updated_by'                      => $auth->id,
                            ]);
                        }
                    }

                    OrderMenuItemStatus::create([
                        'order_menu_restaurant_item_uuid' => $orderItem->uuid,
                        'order_menu_restaurant_uuid'      => $order->uuid,
                        'status'                          => \App\Enums\OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                        'quantity'                        => $orderItem->quantity,
                        'quantity_exactly'                => $orderItem->quantity,
                        'quantity_accumulated'            => $orderItem->quantity,
                        'created_by'                      => $auth->id,
                        'updated_by'                      => $auth->id,
                    ]);

                    StatisticsOrderStatusMenuRestaurant::create([
                        'order_menu_restaurant_item_uuid' => $orderItem->uuid,
                        'order_menu_restaurant_uuid'      => $order->uuid,
                        'status'                          => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                        'quantity'                        => $orderItem->quantity,
                        'created_by'                      => $auth->id,
                        'updated_by'                      => $auth->id,
                        'transferred_at'                  => $orderDate,
                        'make_transferred_by'             => $auth->id,
                    ]);

                    $compositions = MenuOrderItem::where('menus_restaurant_uuid', $menu->uuid)->get();
                    foreach ($compositions as $comp) {
                        $requiredQty = $mInput['quantity'] * $comp->quantity_used;
                        $this->reserveStock(
                            $order->uuid,
                            $orderItem->uuid,
                            'menu',
                            $comp->product_uuid,
                            $mInput['quantity'],
                            $auth,
                            $warehouseUuid,
                            $requiredQty
                        );
                    }
                }
            }

            if (!empty($validated['drinks'])) {

                foreach ($validated['drinks'] as $drinkInput) {

                    $drinkConfig = RestaurantDrinkConfiguration::with(['product'])
                        ->find($drinkInput['drink_restaurant_uuid']);


                    if (!$drinkConfig) {


                        continue;
                    }

                    $quantity = (float) ($drinkInput['quantity'] ?? 0);
                    $uPrice   = (float) ($drinkInput['unit_price'] ?? 0);


                    if ($quantity <= 0) {
                        continue;
                    }


                    $snapshotAdditionalCost  = floatval($drinkConfig->additional_cost ?? 0);
                    $snapshotCompositionCost = floatval($drinkConfig->calculated_production_cost ?? 0);
                    $drinkOrder = OrderRestaurantDrink::create([
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'drink_restaurant_uuid' => $drinkConfig->uuid,
                        'quantity' => $quantity,
                        'quantity_exactly' => $quantity,
                        'unit_price' => $uPrice,
                        'snapshot_additional_cost'   => $snapshotAdditionalCost,
                        'snapshot_composition_cost'  => $snapshotCompositionCost,
                        'status' => \App\Enums\OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                        'is_last_items' => true,
                        'price_for_room_service' => $order->price_for_room_service,
                        'is_room_service' => $order->is_room_service,
                    ]);

                    OrderMenuItemStatusForDrink::create([
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'order_restaurant_drink_uuid' => $drinkOrder->uuid,
                        'status' => \App\Enums\OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                        'quantity' => $quantity,
                        'quantity_exactly' => $quantity,
                        'quantity_accumulated' => $quantity,
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                    ]);


                    if ($drinkConfig->is_transformable_product) {

                        $composition = DrinkComposition::with(['items.product'])
                            ->where('drinks_restaurant_uuid', $drinkConfig->uuid)
                            ->first();

                        if (!$composition || $composition->items->isEmpty()) {

                            continue;
                        }

                        StatisticsOrderStatusDrink::create([
                            'order_menu_restaurant_uuid' => $order->uuid,
                            'order_restaurant_drink_uuid' => $drinkOrder->uuid,
                            'status' => \App\Enums\OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                            'quantity' => $quantity,
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                            'transferred_at' => $orderDate,
                            'make_transferred_by' => $auth->id,
                        ]);

                        foreach ($composition->items as $item) {

                            if (empty($item->product_uuid)) {
                                continue;
                            }

                            $quantityUsed = $quantity * (float) $item->quantity_used;
                            $this->reserveDrinkStock(
                                orderUuid: $order->uuid,
                                drinkOrderUuid: $drinkOrder->uuid,
                                productUuid: $item->product_uuid,
                                quantity: $quantity,
                                auth: $auth,
                                warehouseUuid: $warehouseTransformationUuid,
                                quantityUsed: $quantityUsed
                            );
                        }

                    }

                    else {

                        if (empty($drinkConfig->product_uuid)) {
                            continue;
                        }

                        $quantityUsed = $quantity;
                        StatisticsOrderStatusDrink::create([
                            'order_menu_restaurant_uuid' => $order->uuid,
                            'order_restaurant_drink_uuid' => $drinkOrder->uuid,
                            'status' => \App\Enums\OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                            'quantity' => $quantityUsed,
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                            'transferred_at' => $orderDate,
                            'make_transferred_by' => $auth->id,
                        ]);

                        $this->reserveDrinkStock(
                            orderUuid: $order->uuid,
                            drinkOrderUuid: $drinkOrder->uuid,
                            productUuid: $drinkConfig->product_uuid,
                            quantity: $quantity,
                            auth: $auth,
                            warehouseUuid: $warehouseDrinkUuid,
                            quantityUsed: $quantityUsed
                        );
                    }
                }
            }

            $hasMenus = !empty($validated['menus']);
            $hasDrinks = !empty($validated['drinks']);

            if ($hasMenus || $hasDrinks) {
                $target = match (true) {
                    $hasMenus && $hasDrinks => 'all',
                    $hasMenus => 'kitchen',
                    $hasDrinks => 'bar',
                    default => 'all',
                };

                $message = match (true) {
                    $hasMenus && $hasDrinks => "Commande cuisine + bar {$order->code} enregistrée.",
                    $hasMenus => "Commande cuisine {$order->code} enregistrée.",
                    $hasDrinks => "Commande bar {$order->code} enregistrée.",
                    default => null,
                };

                $notificationStandard = \App\Models\OrderNotification::createOrUpdateNotification(
                    $order->uuid,
                    MenuOrderStatus::TRANSFERRED->value,
                    $message,
                    $auth->id,
                    $target
                );

                if ($notificationStandard) {
                    broadcast(new \App\Events\NotificationCreated($notificationStandard))->toOthers();
                }

                $decisionnel = User::findOrFail(1);
                $notificationDecisional = NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                    orderUuid: $order->uuid,
                    status: MenuOrderStatus::TRANSFERRED->value,
                    message: $message,
                    recipientId: $decisionnel->id,
                    updatedBy: $auth->id
                );

                if ($notificationDecisional) {
                    broadcast(new \App\Events\NotificationCreated($notificationDecisional))->toOthers();
                }
            }

            $reservationUuid = $request->reservation_uuid;
            $affectedMenus = \DB::table('menu_virtuals_temp')
                ->where('reservation_uuid', $reservationUuid)
                ->whereNull('order_menu_restaurant_uuid')
                ->update([
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'updated_by' => $auth->id,
                    'updated_at' => now(),
                ]);

            $affectedDrinks = \DB::table('drinks_virtuals_temp')
                ->where('reservation_uuid', $reservationUuid)
                ->whereNull('order_menu_restaurant_uuid')
                ->update([
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'updated_by' => $auth->id,
                    'updated_at' => now(),
                ]);


            $affectedComplement = \DB::table('complement_virtual_temps')
                ->where('reservation_uuid', $reservationUuid)
                ->whereNull('order_menu_restaurant_uuid')
                ->update([
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'updated_by' => $auth->id,
                    'updated_at' => now(),
                ]);

            $affectedComplementBackup = \DB::table('complement_virtual_temps_backup')
                ->where('reservation_uuid', $reservationUuid)
                ->whereNull('order_menu_restaurant_uuid')
                ->update([
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'updated_by' => $auth->id,
                    'updated_at' => now(),
                ]);


            $cuisinierRole = Role::where('name', 'CUISINIER')->first();
            $barmanRole = Role::where('name', 'BARMAN')->first();

            if ($cuisinierRole || $barmanRole) {
                if ($cuisinierRole && $hasMenus) {
                    $firstCuisinier = $cuisinierRole->first();
                    if ($firstCuisinier) {
                        $order->update([
                            'status' => MenuOrderStatus::TRANSFERRED->value,
                            'transfered_at' => now(),
                            'transfered_by' => $auth->id,
                            'kitchen_user_id' => $firstCuisinier->id,
                        ]);
                    }
                }

                if ($barmanRole && $hasDrinks) {
                    $firstBarman = $barmanRole->first();
                    if ($firstBarman) {
                        $order->update([
                            'status' => MenuOrderStatus::TRANSFERRED->value,
                            'transfered_at' => now(),
                            'transfered_by' => $auth->id,
                            'bar_user_id' => $firstBarman->id,
                        ]);
                    }
                }
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Commande enregistrée et transférée avec succès',
                'order_uuid' => $order->uuid
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            \Log::error('Erreur Store Order:', [
                'msg' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            $message = $e->getMessage();

            if (str_contains($message, 'Stock insuffisant')) {
                return response()->json([
                    'status' => 'error',
                    'message' => $message,
                ], 422);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Erreur serveur, veuillez réessayer.',
            ], 500);
        }
    }

    public function checkStatusForMenus(Request $request, string $uuid)
    {
        $order = OrderMenuRestaurant::where('uuid', $uuid)->firstOrFail();

        $validated = $request->validate([
            'menus' => ['required', 'array'],
            'menus.*.menus_restaurant_uuid' => ['required', 'uuid', 'exists:menus_restaurants,uuid'],
            'menus.*.quantity' => ['required', 'numeric', 'min:0'],
        ]);

        $warehouse = Warehouse::where('is_used_for_restaurant', true)->firstOrFail();
        $warehouseUuid = $warehouse->uuid;

        foreach ($validated['menus'] as $m) {

            $existingItem = OrderMenuRestaurantItem::where('order_menu_restaurant_uuid', $order->uuid)->where('menus_restaurant_uuid', $m['menus_restaurant_uuid'])->first();

            if (!$existingItem) continue;

            $menu = MenuRestaurant::findOrFail($m['menus_restaurant_uuid']);

            $statuses = OrderMenuItemStatus::where('order_menu_restaurant_item_uuid', $existingItem->uuid)->get();

            $newQty = (int) $m['quantity'];
            $oldQty = (int) $existingItem->quantity_exactly;

            $qtyRejected = $statuses->where('status', OrderMenuRestaurantItemStatus::REJECTED->value)->sum('quantity');

            $qtyTransferred = $statuses->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)->sum('quantity');

            $editableQty = $qtyRejected + $qtyTransferred;

            $qtyToRemove = max(0, $oldQty - $newQty);

            if ($editableQty <= 0 && $qtyToRemove > 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Aucune quantité disponible à réduire pour \"{$menu->name}\".",
                ], 422);
            }

            if ($qtyToRemove > 0 && $qtyToRemove > $editableQty) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Impossible de supprimer {$qtyToRemove} \"{$menu->name}\". Maximum autorisé : {$editableQty}.",
                ], 422);
            }

            if ($existingItem->status === OrderMenuRestaurantItemStatus::DELIVERED->value) {
                if ($m['quantity'] < $existingItem->quantity) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Réduction impossible : \"{$menu->name}\" est déjà servi. Vous ne pouvez qu'augmenter la quantité.",
                    ], 422);
                }
            }

        }
        return response()->json(['status' => 'success']);
    }

    public function checkStatusForDrinks(Request $request, string $uuid)
    {
        $order = OrderMenuRestaurant::where('uuid', $uuid)->firstOrFail();

        $validated = $request->validate([
            'drinks' => ['nullable', 'array', 'required_without:menus'],
            'drinks.*.drink_restaurant_uuid' => ['required', 'uuid', 'exists:restaurant_drink_configurations,uuid'],
            'drinks.*.quantity' => ['required', 'numeric', 'min:1'],
        ]);

        foreach ($validated['drinks'] as $d) {

            $drinkConfig = RestaurantDrinkConfiguration::findOrFail($d['drink_restaurant_uuid']);
            $existingDrink = OrderRestaurantDrink::where('order_menu_restaurant_uuid', $order->uuid)
                ->where('drink_restaurant_uuid', $d['drink_restaurant_uuid'])
                ->first();

            if (!$existingDrink) {
                continue;
            }


            $statuses = OrderMenuItemStatusForDrink::where('order_restaurant_drink_uuid', $existingDrink->uuid)->get();

            $newQty = (int) $d['quantity'];

            $oldQty = (int) $existingDrink->quantity_exactly;

            $qtyRejected = $statuses->where('status', OrderMenuRestaurantItemStatus::REJECTED->value)
                ->sum('quantity');

            $qtyTransferred = $statuses->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)
                ->sum('quantity');

            $editableQty = $qtyRejected + $qtyTransferred;

            $qtyToRemove = max(0, $oldQty - $newQty);
            if ($editableQty <= 0 && $qtyToRemove > 0) {
                return response()->json([
                    'status' => 'error',
                    'message' =>
                        "Aucune quantité disponible à réduire pour \"{$drinkConfig->drink_name}\".",
                ], 422);
            }

            if ($qtyToRemove > 0 && $qtyToRemove > $editableQty) {
                return response()->json([
                    'status' => 'error',
                    'message' =>
                        "Impossible de supprimer {$qtyToRemove} \"{$drinkConfig->drink_name}\". Maximum autorisé : {$editableQty}.",
                ], 422);
            }

            if (
                $existingDrink->status ===
                OrderMenuRestaurantItemStatus::DELIVERED->value
            ) {

                if (
                    $newQty < $existingDrink->quantity
                ) {

                    return response()->json([
                        'status' => 'error',
                        'message' =>
                            "Réduction impossible : \"{$drinkConfig->drink_name}\" est déjà servi. Vous ne pouvez qu'augmenter la quantité.",
                    ], 422);
                }
            }
        }

        return response()->json([
            'status' => 'success'
        ]);
    }


    private function syncItemComplements($orderItem, $menu, $order, $m, $auth)
    {
        if (!$orderItem || !$menu) {
            return;
        }

        if (empty($m['complements']) || !is_array($m['complements'])) {
            return;
        }

        foreach ($m['complements'] as $compInput) {

            $existing = OrderMenuRestaurantItemComplement::where([
                'order_menu_restaurant_item_uuid' => $orderItem->uuid,
                'configuration_complement_uuid' => $compInput['complement_uuid'],
            ])->first();

            if ($existing) {

                $existing->update([
                    'quantity' => $compInput['quantity'] ?? 0,
                    'updated_by' => $auth->id,
                ]);

            } else {

                // CREATE
                OrderMenuRestaurantItemComplement::create([
                    'order_menu_restaurant_item_uuid' => $orderItem->uuid,
                    'configuration_complement_uuid'  => $compInput['complement_uuid'],
                    'quantity' => $compInput['quantity'] ?? 0,
                    'menu_uuid' => $menu->uuid,
                    'reservation_uuid' => $order->reservation_uuid,
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'created_by' => $auth->id,
                    'updated_by' => $auth->id,
                ]);
            }
        }
    }

    private function backupVirtualComplements($order, $auth)
    {
        ComplementVirtualTempsBackup::where('order_menu_restaurant_uuid', $order->uuid)
            ->whereIn('type', ['initial', 'editing', 'not_used'])
            ->forceDelete();

        $complements = ComplementVirtualTemp::where('order_menu_restaurant_uuid', $order->uuid)
            ->where('type', 'initial')
            ->get();

        foreach ($complements as $item) {
            ComplementVirtualTempsBackup::updateOrCreate(
                [
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'cart_line_uuid'             => $item->cart_line_uuid,
                    'complement_uuid'            => $item->complement_uuid,
                    'product_uuid'               => $item->product_uuid,
                    'warehouse_uuid'             => $item->warehouse_uuid,
                    'type'                       => $item->type,
                ],
                [
                    'reservation_uuid'  => $item->reservation_uuid,
                    'menu_uuid'         => $item->menu_uuid,
                    'status'            => $item->status,
                    'quantity'          => $item->quantity,
                    'menu_quantity'     => $item->menu_quantity,
                    'quantity_used'     => $item->quantity_used,
                    'created_by'        => $auth->id,
                    'updated_by'        => $auth->id,
                    'last_activity_at'  => now(),
                ]
            );
        }
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::addItemsToOrder
     * @code BAR, RESTAURANT
     * @permission_desc Editer une commande(Ajout , Suppression , Modification)
     */
    public function addItemsToOrder(Request $request, string $uuid)
    {
        $auth = auth()->user();
        DB::beginTransaction();

        try {

            $order = OrderMenuRestaurant::where('uuid', $uuid)->first();

            if (!$order) {
                DB::commit();
                return response()->json([
                    'status' => 'success',
                    'message' => 'Opération enregistrée avec succès.'
                ]);
            }

            $validated = $request->validate([
                'type_clients_for_payment' => ['required', 'string', new Enum(TypeClientsForPaiment::class)],
                'others_informations' => ['nullable', 'string'],
                'restaurant_table_uuid' => ['nullable','uuid','required_if:type_clients_for_payment,' . ConsumptionType::DINE_IN->value, 'exists:restaurant_tables,uuid'],
                'order_menu_restaurant_date' => ['required', 'date'],
                'consumption_type' => ['required', 'string', new Enum(ConsumptionType::class)],
                'partners_restaurant_uuid' => ['nullable', 'uuid', 'required_if:type_clients_for_payment,' . TypeClientsForPaiment::PARTNER->value, 'exists:restaurant_partners,uuid'],
                'free_client_for_restaurant_uuid' => ['nullable', 'uuid', 'required_if:type_clients_for_payment,' . TypeClientsForPaiment::FREE->value, 'exists:free_clients_restaurants,uuid'],
                'warehouse_uuid' => ['nullable', 'uuid', 'exists:warehouses,uuid'],
                'restaurant_room_uuid' => ['nullable', 'uuid', 'exists:restaurant_rooms,uuid'],

                'remise' => ['nullable', 'numeric', 'min:0'],
                'full_name' => ['nullable', 'string', 'max:255'],

                'menus'                         => ['nullable', 'array'],
                'menus.*.menus_restaurant_uuid' => ['required_with:menus', 'uuid', 'exists:menus_restaurants,uuid'],
                'menus.*.quantity'              => ['required_with:menus', 'numeric', 'min:0'],
                'menus.*.unit_price'            => ['required_with:menus', 'numeric', 'min:0'],


                'menus.*.complements' => ['nullable', 'array'],
                'menus.*.complements.*.complement_uuid' => ['required', 'uuid', 'exists:configurations_complements,uuid'],
                'menus.*.complements.*.quantity' => ['nullable', 'numeric', 'min:0'],
                'menus.*.complements.*.menu_uuid' => ['nullable', 'uuid', 'exists:menus_restaurants,uuid'],

                'drinks'                         => ['nullable', 'array', 'required_without:menus'],
                'drinks.*.drink_restaurant_uuid' => ['required', 'uuid', 'exists:restaurant_drink_configurations,uuid'],
                'drinks.*.quantity'              => ['required', 'numeric', 'min:1'],
                'drinks.*.unit_price'            => ['required', 'numeric', 'min:0'],

                'sales_category_type' => ['required', new Enum(ChooseRubriquesSall::class)],
                'sales_category_uuid' => ['nullable', 'uuid', 'exists:sales_categories,uuid'],

                'room_service_uuid' => ['nullable', 'uuid', 'exists:room_services,uuid'],
                'price_for_room_service' => ['nullable', 'numeric'],
                'is_room_service' => ['nullable', 'boolean'],
                'quantity_for_room_service' => ['nullable', 'integer', 'min:0'],
                'room_service_type' => ['nullable', new Enum(RoomServiceEnum::class)],
            ]);
            $menus = $validated['menus'] ?? [];
            $drinks = $validated['drinks'] ?? [];

            if (empty($menus) && empty($drinks)) {
                $order->items()->delete();
                $order->drinks()->delete();

                VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $order->uuid)->delete();
                $order->delete();

                DB::commit();

                return response()->json([
                    'status' => 'success',
                    'message' => 'Le panier est vide, la commande a été supprimée avec succès.'
                ]);
            }


            $salesCategoryUuid = null;
            $now = Carbon::now('Africa/Douala');
            $orderTimeStr = $now->format('H:i:s');


            if ($validated['sales_category_type'] === ChooseRubriquesSall::MANUAL->value) {
                $salesCategoryUuid = $validated['sales_category_uuid'] ?? null;
            } else {
                $salesCategories = SalesCategory::where('type', 'time_based')
                    ->where('is_active', true)
                    ->get();

                foreach ($salesCategories as $category) {
                    $startStr = Carbon::parse($category->start_time)->format('H:i:s');
                    $endStr   = Carbon::parse($category->end_time)->format('H:i:s');

                    if ($startStr <= $endStr) {
                        if ($orderTimeStr >= $startStr && $orderTimeStr <= $endStr) {
                            $salesCategoryUuid = $category->uuid;
                            break;
                        }
                    }
                    else {
                        if ($orderTimeStr >= $startStr || $orderTimeStr <= $endStr) {
                            $salesCategoryUuid = $category->uuid;
                            break;
                        }
                    }
                }

                if (!$salesCategoryUuid) {
                    $salesCategoryUuid = SalesCategory::where('type', 'time_based')
                        ->where('is_active', true)
                        ->orderBy('start_time')
                        ->first()?->uuid;
                }

                if (!$salesCategoryUuid) {
                    $salesCategoryUuid = SalesCategory::where('is_active', true)->first()?->uuid;
                }
            }

            $isRoomService = isset($validated['room_service_type']) && $validated['room_service_type'] === \App\Enums\RoomServiceEnum::YES->value;
            $orderDate = $validated['order_menu_restaurant_date'] ?? now();
            $formattedOrderDate = \Carbon\Carbon::createFromFormat('d-m-Y', $orderDate)->format('Y-m-d H:i:s');
            $carbonOrderDate = \Carbon\Carbon::parse($orderDate);
            $order->update([
                'regulation_status' => \App\Enums\MenuOrderStatus::TRANSFERRED->value,
                'type_clients_for_payment' => $validated['type_clients_for_payment'],
                'others_informations' => $validated['others_informations'],
                'consumption_type' => $validated['consumption_type'],
                'restaurant_table_uuid' => $validated['restaurant_table_uuid'] ?? null,
                'partners_restaurant_uuid' => $validated['partners_restaurant_uuid'] ?? null,
                'is_used_restaurant_rooms' => !empty($validated['restaurant_room_uuid']) ? true : false,
                'free_client_for_restaurant_uuid' => $validated['free_client_for_restaurant_uuid'] ?? null,
                'order_menu_restaurant_date' => $formattedOrderDate,
                'remise' => $validated['remise'] ?? 0,
                'full_name' => $validated['full_name'] ?? null,
                'full_name_for_client_free' => $validated['full_name'] ?? null,
                'updated_by' => $auth->id,
                'sales_category_uuid' => $salesCategoryUuid,
                'sales_category_type' => $validated['sales_category_type'],
                'room_service_uuid' => $validated['room_service_uuid'] ?? null,
                'price_for_room_service' => $isRoomService ? ($validated['price_for_room_service'] ?? 0) : 0,
                'is_room_service' => $isRoomService,
                'room_service_type' => $validated['room_service_type'] ?? null,
                'quantity_for_room_service' => $isRoomService ? ($validated['quantity_for_room_service'] ?? 1) : 1,
            ]);
            $order->refresh();
            $order->items()->update([
                'price_for_room_service' => $order->price_for_room_service,
                'is_room_service' => $order->is_room_service,
            ]);
            $order->drinks()->update([
                'price_for_room_service' => $order->price_for_room_service,
                'is_room_service' => $order->is_room_service,
            ]);
            $order->timestamps = false;
            $order->updated_at = $formattedOrderDate;
            $order->save();


            $warehouses = Warehouse::where(function ($query) {
                $query->where('is_used_for_restaurant', true)
                    ->orWhere('is_bar_warehouse', true)
                    ->orWhere('is_used_for_drinks_transformation', true);
            })->get();

            $warehouse = $warehouses->firstWhere('is_used_for_restaurant', true);
            $warehouseDrinks = $warehouses->firstWhere('is_bar_warehouse', true);
            $warehouseTransformation = $warehouses->firstWhere('is_used_for_drinks_transformation', true);

            if (!$warehouse || !$warehouseDrinks || !$warehouseTransformation) {
                throw new \Exception("Configuration des entrepôts incomplète");
            }

            $warehouseUuid = $warehouse->uuid;
            $warehouseDrinkUuid = $warehouseDrinks->uuid;
            $warehouseTransformationUuid = $warehouseTransformation->uuid;


            $menus = $validated['menus'] ?? [];
            $menuWasProcessed = false;
            if (!empty($menus)) {

                $menuUuids = collect($menus)
                    ->pluck('menus_restaurant_uuid')
                    ->toArray();

                $menusCollection = MenuRestaurant::whereIn('uuid', $menuUuids)->get()->keyBy('uuid');
                $existingItems = OrderMenuRestaurantItem::where('order_menu_restaurant_uuid', $order->uuid)->get()->keyBy('menus_restaurant_uuid');

                foreach ($menus as $m) {
                    if ($m['is_last_items'] ?? false) {
                        continue;
                    }

                    $menu = $menusCollection[$m['menus_restaurant_uuid']] ?? null;

                    if (!$menu) {
                        continue;
                    }
                    $unitPrice = $m['unit_price'] ?? $menu->price ?? 0;
                    $existingItem = $existingItems[$menu->uuid] ?? null;
                    $orderItem = null;
                    $costs = $this->calculateMenuCostSnapshot($menu, $m,$carbonOrderDate);

                    if ($existingItem) {

                        $newQty = $m['quantity'];
                        $oldQty = $existingItem->quantity_exactly;
                        $orderItem = $existingItem;

                        $orderItem->update([
                            'snapshot_additional_cost'  => $costs['snapshot_additional_cost'],
                            'snapshot_composition_cost' => $costs['snapshot_composition_cost'],
                            'snapshot_complements_cost' => $costs['snapshot_complements_cost'],
                        ]);

                        $isRejectedGroup = in_array($existingItem->status, [
                            OrderMenuRestaurantItemStatus::REJECTED->value,
                            OrderMenuRestaurantItemStatus::NEW_REJECTED->value,
                            OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
                            OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value,
                            OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value,
                            OrderMenuRestaurantItemStatus::DEFECTIVE->value,
                        ]);

                        $isPartialCompletedOrReaday = in_array($existingItem->status, [
                            OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value,
                            OrderMenuRestaurantItemStatus::PARTIAL_COMPLETED->value,
                        ]);

                        $isTransferred = $existingItem->status === OrderMenuRestaurantItemStatus::TRANSFERRED->value;
                        $isInPreparation = $existingItem->status === OrderMenuRestaurantItemStatus::IN_PREPARATION->value;
                        $isDelivered = $existingItem->status === OrderMenuRestaurantItemStatus::DELIVERED->value;
                        $menuWasProcessed = true;

                        if ($newQty == $oldQty && !$isRejectedGroup && !$isDelivered && !$isTransferred && !$isInPreparation) {
                            $this->syncItemComplements($orderItem, $menu, $order, $m, $auth);
                            continue;
                        }

                        if ($isRejectedGroup) {
                            $this->handleRejected($existingItem, $m, $menu, $order, $unitPrice, $auth);
                            $this->syncItemComplements($orderItem, $menu, $order, $m, $auth);
                            continue;
                        }

                        if ($isPartialCompletedOrReaday) {
                            $this->handleQuantityUpdate($existingItem, $m, $menu, $order, $unitPrice, $auth);
                            $this->syncItemComplements($orderItem, $menu, $order, $m, $auth);
                            continue;
                        }

                        if ($isTransferred) {
                            $this->handleTransferred($existingItem, $m, $menu, $order, $unitPrice, $auth);
                            $this->syncItemComplements($orderItem, $menu, $order, $m, $auth);
                            continue;
                        }

                        if ($isInPreparation) {
                            $this->handleInPreparation($existingItem, $m, $menu, $order, $unitPrice, $auth);
                            $this->syncItemComplements($orderItem, $menu, $order, $m, $auth);
                            continue;
                        }

                        if ($isDelivered) {
                            $this->handleDeliveredOrPartial($existingItem, $m, $menu, $order, $unitPrice, $auth);
                            $this->syncItemComplements($orderItem, $menu, $order, $m, $auth);
                            continue;
                        }

                        $this->updateExistingMenuItem($existingItem, $menu, $order, $newQty, $unitPrice, $auth, $warehouseUuid);
                        $this->syncItemComplements($orderItem, $menu, $order, $m, $auth);
                        continue;
                    }
                    $menuWasProcessed = true;
                    $this->createNewMenuItem($m, $menu, $order, $unitPrice, $auth);
                    $this->syncItemComplements($orderItem, $menu, $order, $m, $auth);
                }


                $this->backupVirtualComplements($order, $auth);
            }

            $drinks = $validated['drinks'] ?? [];
            $drinkWasProcessed = false;
            if (!empty($drinks)) {

                $drinkUuids = collect($drinks)
                    ->pluck('drink_restaurant_uuid')
                    ->toArray();

                $drinksCollection = RestaurantDrinkConfiguration::whereIn('uuid', $drinkUuids)
                    ->get()
                    ->keyBy('uuid');

                $existingDrinks = OrderRestaurantDrink::where('order_menu_restaurant_uuid', $order->uuid)
                    ->get()
                    ->keyBy('drink_restaurant_uuid');


                foreach ($drinks as $d) {
                    if ($d['is_last_items'] ?? false) {
                        continue;
                    }
                    $drinkConfig = $drinksCollection[$d['drink_restaurant_uuid']] ?? null;

                    if (!$drinkConfig) {
                        continue;
                    }
                    $unitPrice = $d['unit_price'] ?? 0;

                    $existingDrink = $existingDrinks[$drinkConfig->uuid] ?? null;
                    $snapshotAdditionalCost  = floatval($drinkConfig->additional_cost ?? 0);
                    $snapshotCompositionCost = floatval($drinkConfig->calculated_production_cost ?? 0);

                    if ($existingDrink) {

                        $newQty = $d['quantity'];
                        $oldQty = $existingDrink->quantity_exactly;
                        $existingDrink->update([
                            'snapshot_additional_cost'  => $snapshotAdditionalCost,
                            'snapshot_composition_cost' => $snapshotCompositionCost,
                        ]);

                        if ($newQty == $oldQty) {
                            continue;
                        }

                        $isRejectedGroupDrinks = in_array($existingDrink->status, [
                            OrderMenuRestaurantItemStatus::REJECTED->value,
                            OrderMenuRestaurantItemStatus::NEW_REJECTED->value,
                            OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
                            OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value,
                            OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value,
                            OrderMenuRestaurantItemStatus::DEFECTIVE->value,
                        ]);

                        $isPartialCompletedOrReadyDrinks = in_array($existingDrink->status, [
                            OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value,
                            OrderMenuRestaurantItemStatus::PARTIAL_COMPLETED->value,
                        ]);

                        $isTransferredDrinks = $existingDrink->status === OrderMenuRestaurantItemStatus::TRANSFERRED->value;
                        $isInPreparationDrinks = $existingDrink->status === OrderMenuRestaurantItemStatus::IN_PREPARATION->value;
                        $isDeliveredDrinks = $existingDrink->status === OrderMenuRestaurantItemStatus::DELIVERED->value;

                        if (
                            $newQty == $oldQty &&
                            !$isRejectedGroupDrinks &&
                            !$isPartialCompletedOrReadyDrinks &&
                            !$isTransferredDrinks &&
                            !$isInPreparationDrinks &&
                            !$isDeliveredDrinks
                        ) {
                            continue;
                        }

                        $drinkWasProcessed = true;
                        if ($isRejectedGroupDrinks) {
                            $this->handleRejectedDrink($existingDrink, $d, $unitPrice, $auth, $order);
                            continue;
                        }

                        if ($isPartialCompletedOrReadyDrinks) {
                            $this->handleQuantityUpdateDrink($existingDrink, $d, $unitPrice, $auth, $order);
                            continue;
                        }

                        if ($isTransferredDrinks) {
                            $this->handleTransferredDrink($existingDrink, $d, $unitPrice, $auth, $order);
                            continue;
                        }

                        if ($isInPreparationDrinks) {
                            $this->handleInPreparationDrink($existingDrink, $d, $unitPrice, $auth, $order);
                            continue;
                        }

                        if ($isDeliveredDrinks) {
                            $this->handleDeliveredOrPartialDrink($existingDrink, $d, $unitPrice, $auth, $order);
                            continue;
                        }

                        $this->updateExistingDrink($existingDrink, $d, $drinkConfig, $unitPrice, $auth, $warehouseDrinkUuid
                        );

                        continue;
                    }
                    $drinkWasProcessed = true;
                    $this->createNewDrink($d, $order, $drinkConfig, $unitPrice, $auth, $warehouseDrinkUuid, $warehouseTransformationUuid);
                }
            }

            $order->update([
                'updated_by' => $auth->id,
                'is_in_editing' => false,
                'editing_by' => null,
                'editing_started_at' => null,
                'rollback_at' => null
            ]);

            $status = $order->status;
            $statusLabel = MenuOrderStatus::safeLabel($status);

            if ($menuWasProcessed) {
                \App\Models\OrderNotification::createOrUpdateNotification(
                    $order->uuid,
                    $status,
                    "Les menus de la commande {$order->code} ont été mis à jour (Statut : {$statusLabel}).",
                    $auth->id,
                    'kitchen'
                );

                $decisionnel = User::findOrFail(1);
                NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                    orderUuid: $order->uuid,
                    status: MenuOrderStatus::REJECTED->value,
                    message: "Les menus de la commande {$order->code} ont été mis à jour (Statut : {$statusLabel}).",
                    recipientId: $decisionnel->id,
                    updatedBy: $auth->id
                );
            }

            if ($drinkWasProcessed) {
                \App\Models\OrderNotification::createOrUpdateNotification(
                    $order->uuid,
                    $status,
                    "Les boissons de la commande {$order->code} ont été mises à jour (Statut : {$statusLabel}).",
                    $auth->id,
                    'bar'
                );
                $decisionnel = User::findOrFail(1);
                NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                    orderUuid: $order->uuid,
                    status: MenuOrderStatus::REJECTED->value,
                    message:  "Les boissons de la commande {$order->code} ont été mises à jour (Statut : {$statusLabel}).",
                    recipientId: $decisionnel->id,
                    updatedBy: $auth->id
                );
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'La commande a été mise à jour correctement'
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Erreur lors de l’ajout des éléments à la commande', [
                'order_uuid' => $uuid,
                'user_id' => $auth->id ?? null,
                'error_message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'status' => 'error',
                'message' => 'Erreur lors de l’ajout des éléments : ' . $e->getMessage(),
            ], 500);
        }
    }
    /**
     * Helper central la gestion des boissons par statut
     */
    private function resolveDrinkStatusFromStatuses(OrderRestaurantDrink $drink): string
    {
        $requiredQty = (int) $drink->quantity_exactly;

        $allStatuses = $drink->statuses()
            ->whereNull('deleted_at')
            ->get()
            ->groupBy('status')
            ->map(fn($rows) => (int) $rows->sum('quantity'))
            ->toArray();

        $statuses = collect($allStatuses)
            ->only(OrderMenuRestaurantItemStatus::priorityList())
            ->filter(fn($qty) => $qty > 0)
            ->toArray();

        $finalStatus = $this->weightedRandomWithConditions(
            $statuses,
            $allStatuses,
            $requiredQty
        );
        return $finalStatus;
    }
    private function computeDeliveryDrinksStatus(OrderRestaurantDrink $drink): ?string
    {
        $drink->refresh();

        $deliveredQty = (int) $drink->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
            ->whereNull('deleted_at')
            ->sum('quantity');

        $requiredQty = (int) $drink->quantity_exactly;

        if ($requiredQty > 0 && $deliveredQty === $requiredQty) {
            return OrderMenuRestaurantItemStatus::DELIVERED->value;
        }
        if ($deliveredQty > 0) {
            return OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value;
        }
        return null;
    }
    private function resolveItemDrinksStatus(OrderRestaurantDrink $drink, int $diff, int $newQty, $auth)
    {
        $drink->refresh();

        if ($diff > 0) {
            return OrderMenuRestaurantItemStatus::TRANSFERRED->value;
        }

        if ($diff < 0) {
            $deliveredQty = (int) $drink->statuses()->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
                ->whereNull('deleted_at')->sum('quantity');

            if ($newQty > 0 && $deliveredQty === $newQty) {
                return OrderMenuRestaurantItemStatus::DELIVERED->value;
            }
            $status = $this->resolveDrinkStatusFromStatuses($drink);
            return $status;
        }

        $status = $this->computeDeliveryDrinksStatus($drink)
            ?? $this->resolveDrinkStatusFromStatuses($drink);
        return $status;
    }
    private function updateVirtualDrinkStock($order, $drink, $diffQuantity, $auth)
    {
        $barWarehouse = Warehouse::where('is_bar_warehouse', true)->firstOrFail();
        $transformationWarehouse = Warehouse::where('is_used_for_drinks_transformation', true)->firstOrFail();

        $drinkConfig = RestaurantDrinkConfiguration::where('uuid', $drink->drink_restaurant_uuid)->first();
        if (!$drinkConfig) return;

        $finalQuantity = (float) $drink->quantity_exactly;

        if ($drinkConfig->is_transformable_product) {

            $composition = DrinkComposition::with('items.product')
                ->where('drinks_restaurant_uuid', $drinkConfig->uuid)
                ->first();

            if (!$composition) {
                throw new \Exception("Composition introuvable pour {$drinkConfig->drink_name}");
            }

            foreach ($composition->items as $item) {

                if (!$item->product_uuid) continue;

                $totalQtyUsed = $finalQuantity * (float) $item->quantity_used;

                $virtualEntry = VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $order->uuid)
                    ->where('item_uuid', $drink->uuid)
                    ->where('product_uuid', $item->product_uuid)
                    ->where('status', 'pending')
                    ->first();

                if ($virtualEntry) {

                    $virtualEntry->update([
                        'quantity_reserved' => $totalQtyUsed,
                        'quantity_exactly'   => $finalQuantity,
                        'quantity'           => $finalQuantity,
                        'updated_by'         => $auth->id,
                        'type'               => 'drink',
                    ]);

                } else {

                    $this->reserveDrinkStock(
                        orderUuid: $order->uuid,
                        drinkOrderUuid: $drink->uuid,
                        productUuid: $item->product_uuid,
                        quantity: $finalQuantity,
                        auth: $auth,
                        warehouseUuid: $transformationWarehouse->uuid,
                        quantityUsed: $totalQtyUsed,
                    );

                    VirtualOrderMenuRestaurant::create([
                        'orders_menu_restaurant_uuid' => $order->uuid,
                        'item_uuid'                   => $drink->uuid,
                        'product_uuid'                => $item->product_uuid,
                        'quantity_reserved'           => $totalQtyUsed,
                        'quantity_exactly'            => $finalQuantity,
                        'quantity'                    => $finalQuantity,
                        'status'                      => 'pending',
                        'type'                        => 'drink',
                        'created_by'                  => $auth->id,
                        'updated_by'                  => $auth->id,
                    ]);
                }

                DrinksVirtualTemp::updateOrCreate(
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'drink_restaurant_uuid'      => $drink->drink_restaurant_uuid,
                        'product_uuid'               => $item->product_uuid,
                    ],
                    [
                        'reservation_uuid' => $order->reservation_uuid,
                        'quantity'         => $finalQuantity,
                        'quantity_used'    => $totalQtyUsed,
                        'type'             => 'initial',
                        'status'           => 'pending',
                        'updated_by'       => $auth->id,
                        'created_by'       => $auth->id,
                    ]
                );
            }
        }

        else {

            $productUuid = $drinkConfig->product_uuid ?? $drink->product_uuid;
            $totalQtyUsed = $finalQuantity;

            $virtualEntry = VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $order->uuid)
                ->where('item_uuid', $drink->uuid)
                ->where('product_uuid', $productUuid)
                ->where('status', 'pending')
                ->first();

            if ($virtualEntry) {

                $virtualEntry->update([
                    'quantity_reserved' => $totalQtyUsed,
                    'quantity_exactly'   => $finalQuantity,
                    'quantity'           => $finalQuantity,
                    'updated_by'         => $auth->id,
                    'type'               => 'drink',
                ]);

            } else {

                $this->reserveDrinkStock(
                    orderUuid: $order->uuid,
                    drinkOrderUuid: $drink->uuid,
                    productUuid: $productUuid,
                    quantity: $finalQuantity,
                    auth: $auth,
                    warehouseUuid: $barWarehouse->uuid,
                    quantityUsed: $finalQuantity,
                );

                VirtualOrderMenuRestaurant::create([
                    'orders_menu_restaurant_uuid' => $order->uuid,
                    'item_uuid'                   => $drink->uuid,
                    'product_uuid'                => $productUuid,
                    'quantity_reserved'           => $finalQuantity,
                    'quantity_exactly'            => $finalQuantity,
                    'quantity'                    => $finalQuantity,
                    'status'                      => 'pending',
                    'type'                        => 'drink',
                    'created_by'                  => $auth->id,
                    'updated_by'                  => $auth->id,
                ]);
            }

            DrinksVirtualTemp::updateOrCreate(
                [
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'drink_restaurant_uuid'      => $drink->drink_restaurant_uuid,
                    'product_uuid'               => $productUuid,
                ],
                [
                    'reservation_uuid' => $order->reservation_uuid,
                    'quantity'         => $finalQuantity,
                    'quantity_used'    => $finalQuantity,
                    'type'             => 'initial',
                    'status'           => 'pending',
                    'updated_by'       => $auth->id,
                    'created_by'       => $auth->id,
                ]
            );
        }
    }
    private function handleDeliveredOrPartialDrink(OrderRestaurantDrink $drink, array $data, float $unitPrice, $auth, OrderMenuRestaurant $order) {
        $newQty = (int) $data['quantity'];
        $oldQty = (int) $drink->quantity_exactly;

        if ($newQty === $oldQty) {
            return null;
        }

        if ($newQty < $oldQty) {
            return response()->json([
                'status' => 'error',
                'message' => "Impossible de réduire. Vous ne pouvez que augmenter la quantité.",
            ], 422);
        }

        $diff = $newQty - $oldQty;

        $drink->update([
            'quantity' => $newQty,
            'quantity_exactly' => $newQty,
            'total_price' => $unitPrice * $newQty,
            'updated_by' => $auth->id,
        ]);
        $newStatus = $this->resolveItemDrinksStatus($drink, $diff, $newQty, $auth);
        $drink->update([
            'status' => $newStatus,
        ]);

        $this->refreshOrderStatus($order);
        if ($diff !== 0) {
            $this->syncIncreasedStatusDrink($drink, $diff, $auth, $order);
            $this->updateVirtualDrinkStock($order, $drink, $diff, $auth);
        }
        return null;
    }
    private function syncIncreasedStatusDrink(OrderRestaurantDrink $drink, int $diff, $auth, OrderMenuRestaurant $order) {
        $statusModel = $drink->statuses()->firstOrCreate(
            [
                'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                'order_restaurant_drink_uuid' => $drink->uuid,
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'quantity_exactly' => 0,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );

        $statusModel->update([
            'quantity' => $statusModel->quantity + $diff,
            'quantity_accumulated' => $statusModel->quantity_accumulated + $diff,
            'updated_by' => $auth->id
        ]);

        StatisticsOrderStatusDrink::where('order_restaurant_drink_uuid', $drink->uuid)
            ->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)
            ->delete();

        StatisticsOrderStatusDrink::create([
            'order_restaurant_drink_uuid' => $drink->uuid,
            'order_menu_restaurant_uuid' => $order->uuid,
            'product_uuid' => $drink->product_uuid,
            'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            'quantity' => $drink->quantity_exactly,
            'transferred_at' => now(),
            'make_transferred_by' => $auth->id,
            'created_by' => $auth->id,
            'updated_by' => $auth->id,
        ]);
    }
    private function updateExistingDrink(OrderRestaurantDrink $drink, int $newQty , Product $product, float $unitPrice, $auth, string $warehouseDrinkUuid) {
        $oldQty = $drink->quantity;
        $drink->update([
            'quantity' => $newQty,
            'quantity_exactly' => $newQty,
            'total_price' => $unitPrice * $newQty,
            'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            'updated_by' => $auth->id,
        ]);

        $diffQty = $newQty - $oldQty;

        if ($diffQty !== 0) {
            if ($diffQty > 0) {
                $this->reserveDrinkStock($drink->order_menu_restaurant_uuid, $drink->uuid, $product->uuid, $diffQty, $auth, $warehouseDrinkUuid,$newQty);
            }
            if ($diffQty < 0) {
                // réduction → libération stock virtuel
                \DB::table('drinks_virtuals_temp')
                    ->where('order_restaurant_drink_uuid', $drink->uuid)
                    ->where('product_uuid', $product->uuid)
                    ->decrement('quantity_used', abs($diffQty));
            }
        }
        return $drink;
    }
    private function createNewDrink(array $d, OrderMenuRestaurant $order, RestaurantDrinkConfiguration $drinkConfig, float $unitPrice, $auth, string $warehouseDrinkUuid, string $warehouseTransformationUuid): OrderRestaurantDrink {
        $quantity = (float) ($d['quantity'] ?? 0);
        if ($quantity <= 0) {
            throw new \Exception("Quantité invalide pour le drink");
        }

        $drinkOrder = OrderRestaurantDrink::create([
            'order_menu_restaurant_uuid' => $order->uuid,
            'drink_restaurant_uuid' => $drinkConfig->uuid,
            'quantity' => $quantity,
            'quantity_exactly' => $quantity,
            'unit_price' => $unitPrice,
            'total_price' => $unitPrice * $quantity,
            'status' => \App\Enums\OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            'created_by' => $auth->id,
            'updated_by' => $auth->id,
            'is_new_items' => true,
            'is_last_items' => true,
        ]);

        OrderMenuItemStatusForDrink::create([
            'order_menu_restaurant_uuid' => $order->uuid,
            'order_restaurant_drink_uuid' => $drinkOrder->uuid,
            'status' => \App\Enums\OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            'quantity' => $quantity,
            'quantity_exactly' => $quantity,
            'quantity_accumulated' => $quantity,
            'created_by' => $auth->id,
            'updated_by' => $auth->id,
        ]);

        if ($drinkConfig->is_transformable_product) {

            $composition = DrinkComposition::with(['items.product'])
                ->where('drinks_restaurant_uuid', $drinkConfig->uuid)
                ->first();

            if (!$composition || $composition->items->isEmpty()) {
                throw new \Exception("Composition introuvable pour ce drink");
            }

            StatisticsOrderStatusDrink::create([
                'order_menu_restaurant_uuid' => $order->uuid,
                'order_restaurant_drink_uuid' => $drinkOrder->uuid,
                'status' => \App\Enums\OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                'quantity' => $quantity,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
                'transferred_at' => now(),
                'make_transferred_by' => $auth->id,
            ]);

            foreach ($composition->items as $item) {

                if (empty($item->product_uuid)) {
                    continue;
                }

                $quantityUsed = $quantity * (float) $item->quantity_used;

                $this->reserveDrinkStock(
                    orderUuid: $order->uuid,
                    drinkOrderUuid: $drinkOrder->uuid,
                    productUuid: $item->product_uuid,
                    quantity: $quantity,
                    auth: $auth,
                    warehouseUuid: $warehouseTransformationUuid,
                    quantityUsed: $quantityUsed
                );
            }

        } else {

            if (empty($drinkConfig->product_uuid)) {
                throw new \Exception("Produit introuvable pour ce drink simple");
            }

            StatisticsOrderStatusDrink::create([
                'order_menu_restaurant_uuid' => $order->uuid,
                'order_restaurant_drink_uuid' => $drinkOrder->uuid,
                'status' => \App\Enums\OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                'quantity' => $quantity,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
                'transferred_at' => now(),
                'make_transferred_by' => $auth->id,
            ]);

            $this->reserveDrinkStock(
                orderUuid: $order->uuid,
                drinkOrderUuid: $drinkOrder->uuid,
                productUuid: $drinkConfig->product_uuid,
                quantity: $quantity,
                auth: $auth,
                warehouseUuid: $warehouseDrinkUuid,
                quantityUsed: $quantity
            );
        }
        $order->update([
            'status' => MenuOrderStatus::TRANSFERRED->value,
            'updated_by' => $auth->id,
        ]);

        $barmanRole = Role::where('name', 'BARMAN')->first();
        if ($barmanRole) {
            $firstBarman = User::whereHas('roles', function ($q) use ($barmanRole) {
                $q->where('roles.id', $barmanRole->id);
            })->first();

            if ($firstBarman) {
                $order->update([
                    'transfered_at' => now(),
                    'transfered_by' => $auth->id,
                    'bar_user_id' => $firstBarman->id,
                ]);
            }
        }
        return $drinkOrder;
    }
    private function handleRejectedDrink(OrderRestaurantDrink $drink, array $data, float $unitPrice, $auth, OrderMenuRestaurant $order) {
        $newQtyRequested = (int) $data['quantity'];
        $oldTotalQty = (int) $drink->quantity_exactly;

        if ($newQtyRequested === $oldTotalQty) {
            return null;
        }

        $statuses = $drink->statuses;

        $qtyRejected = $statuses->whereIn('status', OrderMenuRestaurantItemStatus::REJECTED->value)->sum('quantity');

        $qtyTransferred = $statuses->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)->sum('quantity');

        $totalMutable = $qtyRejected + $qtyTransferred;
        $diff = $newQtyRequested - $oldTotalQty;

        DB::transaction(function () use ($drink, $newQtyRequested, $oldTotalQty, $totalMutable, $auth, $order) {

            if ($newQtyRequested < $oldTotalQty) {
                $qtyToRemove = $oldTotalQty - $newQtyRequested;
                if ($qtyToRemove > $totalMutable) {
                    throw new \Exception(
                        "Action impossible. Vous ne pouvez réduire que {$totalMutable} quantité(s) rejetée(s) ou transférée(s)."
                    );
                }
                $this->removeQuantitiesDrink($drink, $qtyToRemove);
            }

            if ($newQtyRequested > $oldTotalQty) {
                $qtyToAdd = $newQtyRequested - $oldTotalQty;
                $this->incrementStatusWithHistoryDrink(
                    $drink,
                    OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                    $qtyToAdd,
                    $auth,
                    $order,
                    $newQtyRequested
                );
            }
        });

        $drink->update([
            'quantity' => $newQtyRequested,
            'quantity_exactly' => $newQtyRequested,
            'total_price' => $newQtyRequested * $unitPrice,
            'updated_by' => $auth->id,
        ]);

        $newStatus = $this->resolveItemDrinksStatus($drink, $diff, $newQtyRequested, $auth);
        $drink->update([
            'status' => $newStatus,
        ]);

        $this->refreshOrderStatus($order);

        // 🔥 STATS
        $quantityForStats = abs($diff);

        if ($diff === 0) {
            $quantityForStats = 0;
        }

        StatisticsOrderStatusDrink::updateOrCreate(
            [
                'order_restaurant_drink_uuid' => $drink->uuid,
                'status' => $newStatus
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => $quantityForStats,
                'rejected_at' => now(),
                'make_rejected_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );

        if ($diff !== 0) {
            $this->updateVirtualDrinkStock($order, $drink, $diff, $auth);
        }

        return null;
    }
    private function incrementStatusWithHistoryDrink($drink, $status, $qty, $auth, $order, $newQtyExactly)
    {
        $statusModel = $drink->statuses()->firstOrCreate(
            [
                'status' => $status,
                'order_restaurant_drink_uuid' => $drink->uuid,
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid, // 🔥 IMPORTANT
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'quantity_exactly' => 0,
                'created_by' => $auth->id,
            ]
        );

        $statusModel->update([
            'quantity' => $statusModel->quantity + $qty,
            'quantity_accumulated' => $statusModel->quantity_accumulated + $qty,
            'quantity_exactly' => $newQtyExactly,
            'updated_by' => $auth->id,
        ]);
    }
    private function removeQuantitiesDrink(OrderRestaurantDrink $drink, int $qtyToRemove)
    {
        $remainingToRemove = $qtyToRemove;

        $reductionOrder = [
            OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            OrderMenuRestaurantItemStatus::REJECTED->value
        ];

        foreach ($reductionOrder as $statusType) {
            if ($remainingToRemove <= 0) break;

            $statusModel = $drink->statuses()
                ->where('status', $statusType)
                ->first();

            if ($statusModel && $statusModel->quantity > 0) {

                $take = min($remainingToRemove, (int)$statusModel->quantity);

                $statusModel->decrement('quantity', $take);
                $remainingToRemove -= $take;

                if ($statusModel->fresh()->quantity <= 0) {
                    $statusModel->update(['quantity_accumulated' => 0]);
                }
            }
        }
    }
    private function handleQuantityUpdateDrink(OrderRestaurantDrink $drink, array $data, float $unitPrice, $auth, OrderMenuRestaurant $order) {
        $newTotalQty = (int) $data['quantity'];
        $oldTotalQty = (int) $drink->quantity_exactly;

        if ($newTotalQty === $oldTotalQty && ((float)$drink->unit_price !== (float)$unitPrice)) {
            $drink->update([
                'unit_price'  => $unitPrice,
                'total_price' => $unitPrice * $newTotalQty,
                'updated_by'  => $auth->id,
            ]);
        }


        if ($newTotalQty === $oldTotalQty) {
            return null;
        }

        $diff = $newTotalQty - $oldTotalQty;

        // --- LOGIQUE DE RÉDUCTION ---
        if ($diff < 0) {
            $remainingToRemove = abs($diff);
            $statuses = $drink->statuses;

            // 1. Priorité aux REJECTED
            $rejectedStatuses = $statuses->whereIn('status', OrderMenuRestaurantItemStatus::REJECTED->value);

            foreach ($rejectedStatuses as $status) {
                $deduct = min($status->quantity, $remainingToRemove);
                $status->quantity -= $deduct;
                $status->save();
                $remainingToRemove -= $deduct;
                if ($remainingToRemove <= 0) break;
            }

            // 2. Ensuite les TRANSFERRED (si encore des quantités à retirer)
            if ($remainingToRemove > 0) {
                $transferredStatuses = $statuses->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value);
                foreach ($transferredStatuses as $status) {
                    $deduct = min($status->quantity, $remainingToRemove);
                    $status->quantity -= $deduct;
                    $status->save();
                    $remainingToRemove -= $deduct;
                    if ($remainingToRemove <= 0) break;
                }
            }
        }

        $status = $drink->statuses()->firstOrCreate(
            [
                'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                'order_restaurant_drink_uuid' => $drink->uuid,
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'quantity_exactly' => 0,
                'created_by' => $auth->id,
            ]
        );

        // Si augmentation, on ajoute au stock transféré
        if ($diff > 0) {
            $status->quantity += $diff;
        }

        // On synchronise avec la nouvelle valeur envoyée par l'utilisateur
        $status->quantity_accumulated = $newTotalQty;
        $status->quantity_exactly = $newTotalQty;
        $status->updated_by = $auth->id;
        $status->save();


        $drink->update([
            'quantity'         => $newTotalQty,
            'quantity_exactly' => $newTotalQty,
            'total_price'      => $unitPrice * $newTotalQty,
            'updated_by'       => $auth->id,
        ]);

        $newStatus = $this->resolveItemDrinksStatus($drink, $diff, $newTotalQty, $auth);
        $drink->update([
            'status' => $newStatus,
        ]);

        $this->refreshOrderStatus($order);

        StatisticsOrderStatusDrink::where('order_restaurant_drink_uuid', $drink->uuid)
            ->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)
            ->delete();

        StatisticsOrderStatusDrink::create([
            'order_restaurant_drink_uuid' => $drink->uuid,
            'order_menu_restaurant_uuid' => $order->uuid,
            'product_uuid' => $drink->product_uuid,
            'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            'quantity' => $newTotalQty,
            'transferred_at' => now(),
            'make_transferred_by' => $auth->id,
            'created_by' => $auth->id,
            'updated_by' => $auth->id,
        ]);

        if ($diff !== 0) {
            $this->updateVirtualDrinkStock($order, $drink, $diff, $auth);
        }

        return null;
    }
    private function handleInPreparationDrink(OrderRestaurantDrink $drink, array $data, float $unitPrice, $auth, OrderMenuRestaurant $order) {
        $newQty = (int) $data['quantity'];
        $oldQty = (int) $drink->quantity_exactly;

        if ($newQty === $oldQty && ((float)$drink->unit_price !== (float)$unitPrice)) {
            $drink->update([
                'unit_price'  => $unitPrice,
                'total_price' => $unitPrice * $newQty,
                'updated_by'  => $auth->id,
            ]);
        }

        if ($newQty === $oldQty) {
            return null;
        }

        $diff = $newQty - $oldQty;

        // ✅ LOGIQUE DE RÉDUCTION (Même logique que pour handleTransferred/QuantityUpdate)
        if ($diff < 0) {
            $remainingToRemove = abs($diff);
            $statuses = $drink->statuses;

            // 1. On tape d'abord dans les REJECTED
            $rejectedStatuses = $statuses->whereIn('status',OrderMenuRestaurantItemStatus::REJECTED->value);

            foreach ($rejectedStatuses as $status) {
                $deduct = min($status->quantity, $remainingToRemove);
                $status->quantity -= $deduct;
                $status->save();
                $remainingToRemove -= $deduct;
                if ($remainingToRemove <= 0) break;
            }

            // 2. Si pas assez, on tape dans les TRANSFERRED
            if ($remainingToRemove > 0) {
                $transferredStatuses = $statuses->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value);
                foreach ($transferredStatuses as $status) {
                    $deduct = min($status->quantity, $remainingToRemove);
                    $status->quantity -= $deduct;
                    $status->save();
                    $remainingToRemove -= $deduct;
                    if ($remainingToRemove <= 0) break;
                }
            }
        }

        $transferredStatus = $drink->statuses()->firstOrCreate(
            [
                'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                'order_restaurant_drink_uuid' => $drink->uuid,
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'quantity_exactly' => 0,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );

        if ($diff > 0) {
            $transferredStatus->quantity += $diff;
        }

        $transferredStatus->quantity_exactly = $newQty;
        $transferredStatus->quantity_accumulated = $newQty;
        $transferredStatus->updated_by = $auth->id;
        $transferredStatus->save();


        $drink->update([
            'quantity' => $newQty,
            'quantity_exactly' => $newQty,
            'total_price' => $unitPrice * $newQty,
            'updated_by' => $auth->id,
        ]);

        $newStatus = $this->resolveItemDrinksStatus($drink, $diff, $newQty, $auth);
        $drink->update([
            'status' => $newStatus,
        ]);

        $this->refreshOrderStatus($order);

        // 📊 STATS DRINKS
        StatisticsOrderStatusDrink::updateOrCreate(
            [
                'order_restaurant_drink_uuid' => $drink->uuid,
                'status' => OrderMenuRestaurantItemStatus::IN_PREPARATION->value,
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => $transferredStatus->quantity,
                'in_preparation_at' => now(),
                'make_in_preparation_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );

        if ($diff !== 0) {
            $this->updateVirtualDrinkStock($order, $drink, $diff, $auth);
        }

        return null;
    }
    private function handleTransferredDrink(OrderRestaurantDrink $drink, array $data, float $unitPrice, $auth, OrderMenuRestaurant $order) {
        $newQty = (int) $data['quantity'];
        $oldQty = (int) $drink->quantity_exactly;

        if ($newQty === $oldQty && ((float)$drink->unit_price !== (float)$unitPrice)) {
            $drink->update([
                'unit_price'  => $unitPrice,
                'total_price' => $unitPrice * $newQty,
                'updated_by'  => $auth->id,
            ]);
        }

        if ($newQty === $oldQty) {
            return null;
        }

        $qtyToRemove = $oldQty - $newQty;
        $statuses = $drink->statuses;

        // Récupération des deux groupes
        $rejectedStatuses = $statuses->whereIn('status', OrderMenuRestaurantItemStatus::REJECTED->value);
        $transferredStatuses = $statuses->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value);

        $qtyRejected = $rejectedStatuses->sum('quantity');
        $qtyTransferred = $transferredStatuses->sum('quantity');
        $qtyAvailableToRemove = $qtyRejected + $qtyTransferred;

        if ($qtyToRemove > 0 && $qtyToRemove > $qtyAvailableToRemove) {
            return response()->json([
                'status' => 'error',
                'message' => "Impossible de supprimer {$qtyToRemove} \"{$drink->product->name}\". Maximum autorisé : {$qtyAvailableToRemove} (rejetées + transférées).",
            ], 422);
        }

        $remainingToRemove = $qtyToRemove;

        // ✅ 1. D'ABORD : Déduire des quantités REJECTED
        if ($remainingToRemove > 0 && $qtyRejected > 0) {
            foreach ($rejectedStatuses as $status) {
                $deduct = min($status->quantity, $remainingToRemove);
                $status->quantity -= $deduct;
                $status->save();
                $remainingToRemove -= $deduct;

                if ($remainingToRemove <= 0) break;
            }
        }

        // ✅ 2. ENSUITE : Déduire des quantités TRANSFERRED (si nécessaire)
        if ($remainingToRemove > 0 && $qtyTransferred > 0) {
            foreach ($transferredStatuses as $status) {
                $deduct = min($status->quantity, $remainingToRemove);
                $status->quantity -= $deduct;
                $status->save();
                $remainingToRemove -= $deduct;

                if ($remainingToRemove <= 0) break;
            }
        }

        // 🔹 TRANSFERRED principal
        $status = $drink->statuses()->firstOrCreate(
            [
                'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                'order_restaurant_drink_uuid' => $drink->uuid,
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'quantity_exactly' => 0,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );

        $diff = $newQty - $oldQty;

        // Si augmentation, on ajoute au stock transféré
        if ($diff > 0) {
            $status->quantity += $diff;
        }

        // Mise à jour des compteurs totaux
        $status->quantity_accumulated = $newQty;
        $status->quantity_exactly = $newQty;
        $status->updated_by = $auth->id;
        $status->save();

        $drink->update([
            'quantity' => $newQty,
            'quantity_exactly' => $newQty,
            'total_price' => $unitPrice * $newQty,
            'updated_by' => $auth->id,
        ]);

        $newStatus = $this->resolveItemDrinksStatus($drink, $diff, $newQty, $auth);

        $drink->update([
            'status' => $newStatus,
        ]);

        $this->refreshOrderStatus($order);

        // 📊 STATS DRINKS
        StatisticsOrderStatusDrink::updateOrCreate(
            [
                'order_restaurant_drink_uuid' => $drink->uuid,
                'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => $newQty,
                'transferred_at' => now(),
                'make_transferred_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );

        if ($diff !== 0) {
            $this->updateVirtualDrinkStock($order, $drink, $diff, $auth);
        }

        return null;
    }

    /**
     * Helper central pour ajouter de la quantité à un statut en gérant le cumul historique
     */

    private function computeDeliveryStatus(OrderMenuRestaurantItem $item): ?string
    {
        $item->refresh();

        $deliveredQty = (int) $item->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
            ->whereNull('deleted_at')
            ->sum('quantity');

        $requiredQty = (int) $item->quantity_exactly;

        if ($requiredQty > 0 && $deliveredQty === $requiredQty) {
            return OrderMenuRestaurantItemStatus::DELIVERED->value;
        }

        if ($deliveredQty > 0) {
            return OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value;
        }
        return null;
    }
    private function resolveItemStatusFromStatuses(OrderMenuRestaurantItem $item): string
    {
        $requiredQty = (int) $item->quantity_exactly;

        $allStatuses = $item->statuses()
            ->whereNull('deleted_at')
            ->get()
            ->groupBy('status')
            ->map(fn($rows) => (int) $rows->sum('quantity'))
            ->toArray();

        $statuses = collect($allStatuses)
            ->only(OrderMenuRestaurantItemStatus::priorityList())
            ->filter(fn($qty) => $qty > 0)
            ->toArray();

        $finalStatus = $this->weightedRandomWithConditions(
            $statuses,
            $allStatuses,
            $requiredQty
        );

        return $finalStatus;
    }
    private function weightedRandomWithConditions(array $statuses, array $allStatuses, int $requiredQty): string
    {
        while (!empty($statuses)) {

            $picked = $this->pickByMaxWithPriority($statuses);

            if ($picked === OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value) {
                $qty = $allStatuses[$picked] ?? 0;
                if ($qty === $requiredQty && $requiredQty > 0) {
                    return $picked;
                }
                if ($qty > 0) {
                    return OrderMenuRestaurantItemStatus::PARTIAL_COMPLETED->value;
                }
            }
            if ($picked === OrderMenuRestaurantItemStatus::DELIVERED->value) {

                $qty = $allStatuses[$picked] ?? 0;

                if ($qty === $requiredQty && $requiredQty > 0) {
                    return $picked;
                }
                if ($qty > 0) {
                    return OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value;
                }
            }

            if (!in_array($picked, [
                OrderMenuRestaurantItemStatus::DELIVERED->value,
                OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value
            ], true)) {
                return $picked;
            }
            unset($statuses[$picked]);
        }

        return OrderMenuRestaurantItemStatus::TRANSFERRED->value;
    }
    private function pickByMaxWithPriority(array $statuses): string
    {
        $maxQty = max($statuses);
        $candidates = array_keys(
            array_filter($statuses, fn($qty) => $qty === $maxQty)
        );
        if (count($candidates) === 1) {
            return $candidates[0];
        }
        foreach (OrderMenuRestaurantItemStatus::priorityList() as $priority) {
            if (in_array($priority, $candidates, true)) {
                return $priority;
            }
        }
        return $candidates[0];
    }
    private function updateExistingMenuItem(OrderMenuRestaurantItem $item, MenuRestaurant $menu, OrderMenuRestaurant $order, int $newQty, float $unitPrice, $auth, $warehouseUuid) {
        $oldQty = (int) $item->quantity_exactly;

        if ($newQty === $oldQty) {
            return $item;
        }

        $diffQty = $newQty - $oldQty;

        $deliveredQty = (int) $item->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
            ->whereNull('deleted_at')
            ->sum('quantity');

        if ($deliveredQty === $newQty && $newQty > 0) {
            $newStatus = OrderMenuRestaurantItemStatus::DELIVERED->value;
        } elseif ($deliveredQty > 0) {
            $newStatus = OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value;
        } else {
            $newStatus = OrderMenuRestaurantItemStatus::TRANSFERRED->value;
        }

        $item->update([
            'quantity' => $newQty,
            'quantity_exactly' => $newQty,
            'total_price' => $unitPrice * $newQty,
            'status' => $newStatus,
            'updated_by' => $auth->id,
        ]);

        if ($diffQty !== 0) {

            $components = MenuOrderItem::where('menus_restaurant_uuid', $menu->uuid)->get();

            foreach ($components as $comp) {

                $qty = $diffQty * $comp->quantity_used;

                if ($diffQty > 0) {
                    $this->reserveStock(
                        $order->uuid,
                        $item->uuid,
                        'menu',
                        $comp->product_uuid,
                        $qty,
                        $auth,
                        $warehouseUuid,
                        $qty
                    );
                } else {
                    $this->releaseStock(
                        $order->uuid,
                        $item->uuid,
                        'menu',
                        $comp->product_uuid,
                        abs($qty),
                        $auth,
                        $warehouseUuid
                    );
                }
            }
        }

        return $item;
    }
    private function createNewMenuItem(array $m, MenuRestaurant $menu, OrderMenuRestaurant $order, float $unitPrice, $auth) {
        $orderDate = $order->order_menu_restaurant_date ? \Carbon\Carbon::parse($order->order_menu_restaurant_date) : now();
        $costs = $this->calculateMenuCostSnapshot($menu, $m, $orderDate);
        $item = OrderMenuRestaurantItem::create([
            'order_menu_restaurant_uuid' => $order->uuid,
            'menus_restaurant_uuid' => $menu->uuid,
            'quantity' => $m['quantity'],
            'quantity_exactly' => $m['quantity'],
            'unit_price' => $unitPrice,
            'total_price' => $unitPrice * $m['quantity'],
            'snapshot_additional_cost'   => $costs['snapshot_additional_cost'],
            'snapshot_composition_cost'  => $costs['snapshot_composition_cost'],
            'snapshot_complements_cost'  => $costs['snapshot_complements_cost'],
            'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            'created_by' => $auth->id,
            'updated_by' => $auth->id,
            'is_new_items' => true,
        ]);
        $warehouse = Warehouse::where('is_used_for_restaurant', true)->first();
        $compositions = MenuOrderItem::where('menus_restaurant_uuid', $menu->uuid)->get();
        foreach ($compositions as $comp) {
            $requiredQty = $m['quantity'] * $comp->quantity_used;
            $this->reserveStock(
                $order->uuid,
                $item->uuid,
                'menu',
                $comp->product_uuid,
                $m['quantity'],
                $auth,
                $warehouse->uuid,
                $requiredQty,
            );
        }
        OrderMenuItemStatus::create([
            'order_menu_restaurant_item_uuid' => $item->uuid,
            'order_menu_restaurant_uuid'      => $order->uuid,
            'status'                          => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            'quantity'                        => $item->quantity,
            'quantity_exactly'                => $item->quantity,
            'quantity_accumulated'            => $item->quantity,
            'created_by'                      => $auth->id,
            'updated_by'                      => $auth->id,
        ]);
        StatisticsOrderStatusMenuRestaurant::create([
            'order_menu_restaurant_item_uuid' => $item->uuid,
            'order_menu_restaurant_uuid'      => $order->uuid,
            'status'                          => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            'quantity'                        => $item->quantity,
            'created_by'                      => $auth->id,
            'updated_by'                      => $auth->id,
            'transferred_at'                  => now(),
            'make_transferred_by'             => $auth->id,
        ]);
        \App\Models\OrderNotification::createOrUpdateNotification(
            $order->uuid,
            MenuOrderStatus::TRANSFERRED->value,
            "Menu(s) ajouté à la commande {$order->code} et transmis en cuisine.",
            $auth->id,
            'kitchen'
        );
        $order->update([
            'status' => MenuOrderStatus::TRANSFERRED->value,
            'updated_by' => $auth->id,
        ]);
        $cuisinierRole = Role::where('name', 'CUISINIER')->first();
        if ($cuisinierRole) {
            $firstCuisinier = User::whereHas('roles', function ($q) use ($cuisinierRole) {
                $q->where('roles.id', $cuisinierRole->id);
            })->first();
            if ($firstCuisinier) {
                $order->update([
                    'transfered_at' => now(),
                    'transfered_by' => $auth->id,
                    'kitchen_user_id' => $firstCuisinier->id,
                ]);
            }
        }
        return $item;
    }
    private function resolveItemStatus(OrderMenuRestaurantItem $item, int $diff, int $newQty, $auth)
    {
        $item->refresh();

        if ($diff > 0) {
            return OrderMenuRestaurantItemStatus::TRANSFERRED->value;
        }

        if ($diff < 0) {
            $deliveredQty = (int) $item->statuses()->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
                ->whereNull('deleted_at')->sum('quantity');

            if ($newQty > 0 && $deliveredQty === $newQty) {
                return OrderMenuRestaurantItemStatus::DELIVERED->value;
            }
            $status = $this->resolveItemStatusFromStatuses($item);
            return $status;
        }

        $status = $this->computeDeliveryStatus($item)
            ?? $this->resolveItemStatusFromStatuses($item);
        return $status;
    }
    private function updateVirtualStock($menu, $order, $item, $diffQuantity, $auth)
    {
        $components = MenuOrderItem::where('menus_restaurant_uuid', $menu->uuid)->get();
        $warehouse = Warehouse::where('is_used_for_restaurant', true)->first();

        $finalQuantity = (int) $item->quantity_exactly;

        foreach ($components as $comp) {

            $qtyPerUnit = $comp->quantity_used;

            // 🔥 quantité totale requise pour ce item
            $totalQtyUsed = $finalQuantity * $qtyPerUnit;

            // 🔥 delta (uniquement si modification)
            $qtyDelta = $diffQuantity * $qtyPerUnit;

            $virtualEntry = VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $order->uuid)
                ->where('item_uuid', $item->uuid)
                ->where('status', 'pending')
                ->where('product_uuid', $comp->product_uuid)
                ->first();

            if ($virtualEntry) {

                // 🔥 CAS UPDATE (on recalcule proprement, PAS increment)
                $virtualEntry->update([
                    'quantity_reserved' => $totalQtyUsed,
                    'quantity_exactly' => $finalQuantity,
                    'quantity' => $finalQuantity,
                    'updated_by' => $auth->id,
                ]);

            } else {

                // 🔥 CAS CREATE (nouvel item)
                if ($qtyDelta > 0) {
                    $this->reserveStock(
                        $order->uuid,
                        $item->uuid,
                        'menu',
                        $comp->product_uuid,
                        $totalQtyUsed,
                        $auth,
                        $warehouse->uuid,
                        $finalQuantity
                    );
                }
            }

            // 🔥 synchro temp table
            MenuVirtualTemp::updateOrCreate(
                [
                    'menus_restaurant_uuid' => $menu->uuid,
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'product_uuid' => $comp->product_uuid,
                    'type' => 'initial'
                ],
                [
                    'quantity' => $finalQuantity,
                    'quantity_used' => $totalQtyUsed,
                    'status' => 'pending',
                    'updated_by' => $auth->id,
                    'created_by' => $auth->id,
                ]
            );
        }
    }
    private function handleRejected(OrderMenuRestaurantItem $item, array $data, MenuRestaurant $menu, OrderMenuRestaurant $order, float $unitPrice, $auth) {
        $newQty = (int) $data['quantity'];
        $oldQty = (int) $item->quantity_exactly;


        if ($newQty === $oldQty && ((float)$item->unit_price !== (float)$unitPrice)) {
            $item->update([
                'unit_price'  => $unitPrice,
                'total_price' => $unitPrice * $newQty,
                'updated_by'  => $auth->id,
            ]);
        }

        if ($newQty === $oldQty) {
            return;
        }

        $statuses = $item->statuses;

        $qtyRejected = $statuses->where('status', OrderMenuRestaurantItemStatus::REJECTED->value)->sum('quantity');

        $qtyTransferred = $statuses->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)->sum('quantity');

        $totalMutable = $qtyRejected + $qtyTransferred;

        $diff = $newQty - $oldQty;

        DB::transaction(function () use ($item, $newQty, $oldQty, $totalMutable, $auth, $order, $diff) {

            /**
             * 🔥 CAS 1 : RÉDUCTION
             */
            if ($diff < 0) {
                $qtyToRemove = abs($diff);

                if ($qtyToRemove > $totalMutable) {
                    throw new \Exception("Réduction impossible. Max autorisé: {$totalMutable}");
                }
                $this->removeQuantities($item, $qtyToRemove);
            }

            /**
             * 🔥 CAS 2 : AUGMENTATION => TRANSFERRED OBLIGATOIRE
             */
            if ($diff > 0) {
                $this->incrementStatusWithHistory(
                    $item,
                    OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                    $diff,
                    $auth,
                    $order,
                    $newQty
                );
            }
        });

        $item->update([
            'quantity' => $newQty,
            'quantity_exactly' => $newQty,
            'total_price' => $newQty * $unitPrice,
            'updated_by' => $auth->id,
        ]);
        $newStatus = $this->resolveItemStatus($item, $diff, $newQty, $auth);

        $item->update([
            'status' => $newStatus,
        ]);
        $this->refreshOrderStatus($order);

        StatisticsOrderStatusMenuRestaurant::updateOrCreate(
            [
                'order_menu_restaurant_item_uuid' => $item->uuid,
                'status' => $newStatus
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'quantity' => abs($diff),
                'rejected_at' => now(),
                'make_rejected_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );

        if ($diff !== 0) {
            $this->updateVirtualStock($menu, $order, $item, $diff, $auth);
        }
    }
    private function incrementStatusWithHistory($item, $status, $qty, $auth, $order, $newQtyExactly)
    {
        $statusModel = $item->statuses()->firstOrCreate(
            ['status' => $status],
            [
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'quantity_exactly' => 0,
                'created_by' => $auth->id,
                'order_menu_restaurant_uuid' => $order->uuid,
            ]
        );

        $statusModel->update([
            'quantity' => $statusModel->quantity + $qty,
            'quantity_accumulated' => $statusModel->quantity_accumulated + $qty,
            'quantity_exactly' => $newQtyExactly,
            'updated_by' => $auth->id,
        ]);
    }
    private function removeQuantities(OrderMenuRestaurantItem $item, int $qtyToRemove)
    {
        $remainingToRemove = $qtyToRemove;
        $reductionOrder = [
            OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            OrderMenuRestaurantItemStatus::REJECTED->value
        ];

        foreach ($reductionOrder as $statusType) {
            if ($remainingToRemove <= 0) break;

            $statusModel = $item->statuses()->where('status', $statusType)->first();

            if ($statusModel && $statusModel->quantity > 0) {
                $take = min($remainingToRemove, (int)$statusModel->quantity);

                $statusModel->decrement('quantity', $take);
                $remainingToRemove -= $take;
                if ($statusModel->fresh()->quantity <= 0) {
                    $statusModel->update(['quantity_accumulated' => 0]);
                }
            }
        }
    }
    private function handleDeliveredOrPartial(OrderMenuRestaurantItem $item, array $data, MenuRestaurant $menu, OrderMenuRestaurant $order, float $unitPrice, $auth) {
        $newQty = (int) $data['quantity'];
        $oldQty = (int) $item->quantity_exactly;

        if ($newQty === $oldQty && ((float)$item->unit_price !== (float)$unitPrice)) {
            $item->update([
                'unit_price'  => $unitPrice,
                'total_price' => $unitPrice * $newQty,
                'updated_by'  => $auth->id,
            ]);
        }

        if ($newQty === $oldQty) {
            return null;
        }

        /**
         * ❌ INTERDICTION DE DIMINUER
         */
        if ($newQty < $oldQty) {
            return response()->json([
                'status' => 'error',
                'message' => "Impossible de réduire \"{$menu->name}\" déjà servie.",
            ], 422);
        }

        $diff = $newQty - $oldQty;

        /**
         * 🔹 AJOUT → TRANSFERRED
         */
        if ($diff > 0) {
            $this->syncIncreasedStatus($item, $diff, $auth, $order);
        }

        $item->update([
            'quantity' => $newQty,
            'quantity_exactly' => $newQty,
            'total_price' => $unitPrice * $newQty,
            'updated_by' => $auth->id,
        ]);
        $newStatus = $this->resolveItemStatus($item, $diff, $newQty, $auth);

        $item->update([
            'status' => $newStatus,
        ]);

        $this->refreshOrderStatus($order);

        /**
         * 📊 STATS (clean)
         */
        StatisticsOrderStatusMenuRestaurant::updateOrCreate(
            [
                'order_menu_restaurant_item_uuid' => $item->uuid,
                'status' => $newStatus
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'quantity' => $newQty,
                'updated_by' => $auth->id,
                'created_by' => $auth->id,
            ]
        );

        /**
         * 🔄 STOCK
         */
        if ($diff !== 0) {
            $this->updateVirtualStock($menu, $order, $item, $diff, $auth);
        }

        return null;
    }
    private function syncIncreasedStatus(OrderMenuRestaurantItem $item, int $diff, $auth, OrderMenuRestaurant $order)
    {
        $statusModel = $item->statuses()->firstOrCreate(
            ['status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value],
            [
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'created_by' => $auth->id,
                'order_menu_restaurant_uuid' => $order->uuid,
            ]
        );
        $statusModel->update([
            'quantity'             => $statusModel->quantity + $diff,
            'quantity_accumulated' => $statusModel->quantity_accumulated + $diff,
            'updated_by'           => $auth->id
        ]);

        StatisticsOrderStatusMenuRestaurant::where('order_menu_restaurant_item_uuid', $item->uuid)
            ->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)
            ->delete();

        StatisticsOrderStatusMenuRestaurant::create([
            'order_menu_restaurant_item_uuid' => $item->uuid,
            'order_menu_restaurant_uuid'      => $order->uuid,
            'status'                          => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
            'quantity'                        => $item->quantity_exactly,
            'transferred_at'                  => now(),
            'make_transferred_by'             => $auth->id,
            'created_by'                       => $auth->id,
            'updated_by'                       => $auth->id,
        ]);
    }
    private function handleInPreparation(OrderMenuRestaurantItem $item, array $data, MenuRestaurant $menu, OrderMenuRestaurant $order, float $unitPrice, $auth) {
        $newQty = (int) $data['quantity'];
        $oldQty = (int) $item->quantity_exactly;

        if ($newQty === $oldQty && ((float)$item->unit_price !== (float)$unitPrice)) {
            $item->update([
                'unit_price'  => $unitPrice,
                'total_price' => $unitPrice * $newQty,
                'updated_by'  => $auth->id,
            ]);
        }

        if ($newQty === $oldQty) {
            return null;
        }

        $diff = $newQty - $oldQty;

        $statuses = $item->statuses;

        if ($diff < 0) {
            $remainingToRemove = abs($diff);

            foreach ($statuses->whereIn('status',OrderMenuRestaurantItemStatus::REJECTED->value) as $status) {

                if ($status->deleted_at) continue;

                $deduct = min($status->quantity, $remainingToRemove);
                $status->quantity -= $deduct;
                $status->updated_by = $auth->id;
                $status->save();

                $remainingToRemove -= $deduct;
                if ($remainingToRemove <= 0) break;
            }

            if ($remainingToRemove > 0) {
                foreach ($statuses->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value) as $status) {

                    if ($status->deleted_at) continue;

                    $deduct = min($status->quantity, $remainingToRemove);
                    $status->quantity -= $deduct;
                    $status->updated_by = $auth->id;
                    $status->save();

                    $remainingToRemove -= $deduct;
                    if ($remainingToRemove <= 0) break;
                }
            }
        }

        if ($diff > 0) {
            $status = $item->statuses()->firstOrCreate(
                ['status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value],
                [
                    'quantity' => 0,
                    'quantity_accumulated' => 0,
                    'quantity_exactly' => 0,
                    'created_by' => $auth->id,
                    'order_menu_restaurant_uuid' => $order->uuid
                ]
            );

            $status->quantity += $diff;
            $status->quantity_accumulated = $newQty;
            $status->quantity_exactly = $newQty;
            $status->updated_by = $auth->id;
            $status->save();
        }

        $item->update([
            'quantity' => $newQty,
            'quantity_exactly' => $newQty,
            'total_price' => $unitPrice * $newQty,
            'updated_by' => $auth->id,
        ]);
        $newStatus = $this->resolveItemStatus($item, $diff, $newQty, $auth);

        $item->update([
            'status' => $newStatus,
        ]);

        $this->refreshOrderStatus($order);

        StatisticsOrderStatusMenuRestaurant::where('order_menu_restaurant_item_uuid', $item->uuid)
            ->where('status', OrderMenuRestaurantItemStatus::IN_PREPARATION->value)
            ->delete();

        StatisticsOrderStatusMenuRestaurant::create([
            'order_menu_restaurant_item_uuid' => $item->uuid,
            'order_menu_restaurant_uuid' => $order->uuid,
            'status' => OrderMenuRestaurantItemStatus::IN_PREPARATION->value,
            'quantity' => $newQty,
            'in_preparation_at' => now(),
            'make_in_preparation_by' => $auth->id,
            'created_by' => $auth->id,
            'updated_by' => $auth->id,
        ]);

        if ($diff !== 0) {
            $this->updateVirtualStock($menu, $order, $item, $diff, $auth);
        }

        return null;
    }
    private function handleTransferred(OrderMenuRestaurantItem $item, array $data, MenuRestaurant $menu, OrderMenuRestaurant $order, float $unitPrice, $auth) {
        $newQty = (int) $data['quantity'];
        $oldQty = (int) $item->quantity_exactly;

        if ($newQty === $oldQty && ((float)$item->unit_price !== (float)$unitPrice)) {
            $item->update([
                'unit_price'  => $unitPrice,
                'total_price' => $unitPrice * $newQty,
                'updated_by'  => $auth->id,
            ]);
        }

        if ($newQty === $oldQty) {
            return;
        }

        $diff = $newQty - $oldQty;

        DB::transaction(function () use ($item, $diff, $newQty, $oldQty, $auth, $order) {

            // 🔻 DIMINUTION
            if ($diff < 0) {

                $remainingToRemove = abs($diff);

                // 🔒 quantité DELIVERED (non touchable)
                $deliveredQty = (int) $item->statuses()
                    ->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
                    ->sum('quantity');

                $maxRemovable = $oldQty - $deliveredQty;

                if ($remainingToRemove > $maxRemovable) {
                    throw new \Exception("Impossible de réduire. Une partie est déjà servie.");
                }

                // 🔹 REJECTED
                $rejectedStatuses = $item->statuses()
                    ->where('status', OrderMenuRestaurantItemStatus::REJECTED->value)
                    ->get();

                foreach ($rejectedStatuses as $status) {
                    if ($remainingToRemove <= 0) break;

                    $deduct = min($status->quantity, $remainingToRemove);
                    $status->quantity -= $deduct;
                    $status->updated_by = $auth->id;
                    $status->save();

                    $remainingToRemove -= $deduct;
                }

                // 🔹 TRANSFERRED
                if ($remainingToRemove > 0) {
                    $transferredStatuses = $item->statuses()
                        ->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)
                        ->get();

                    foreach ($transferredStatuses as $status) {
                        if ($remainingToRemove <= 0) break;

                        $deduct = min($status->quantity, $remainingToRemove);
                        $status->quantity -= $deduct;
                        $status->updated_by = $auth->id;
                        $status->save();

                        $remainingToRemove -= $deduct;
                    }
                }

                if ($remainingToRemove > 0) {
                    throw new \Exception("Impossible de réduire cette quantité.");
                }
            }

            // 🔺 AUGMENTATION
            if ($diff > 0) {
                $status = $item->statuses()->firstOrCreate(
                    ['status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value],
                    [
                        'quantity' => 0,
                        'quantity_accumulated' => 0,
                        'quantity_exactly' => 0,
                        'created_by' => $auth->id,
                        'order_menu_restaurant_uuid' => $order->uuid
                    ]
                );

                $status->quantity += $diff;
                $status->quantity_accumulated = $newQty;
                $status->quantity_exactly = $newQty;
                $status->updated_by = $auth->id;
                $status->save();
            }
        });


        /**
         * 🔥 UPDATE ITEM
         */
        $item->update([
            'quantity' => $newQty,
            'quantity_exactly' => $newQty,
            'unit_price'  => $unitPrice,
            'total_price' => $unitPrice * $newQty,
            'updated_by' => $auth->id,
        ]);
        $newStatus = $this->resolveItemStatus($item, $diff, $newQty, $auth);

        $item->update([
            'status' => $newStatus,
        ]);
        $this->refreshOrderStatus($order);

        /**
         * 🔥 STATS
         */
        StatisticsOrderStatusMenuRestaurant::updateOrCreate(
            [
                'order_menu_restaurant_item_uuid' => $item->uuid,
                'status' => $newStatus
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'quantity' => abs($diff),
                'transferred_at' => now(),
                'make_transferred_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );

        /**
         * 🔥 STOCK
         */
        if ($diff !== 0) {
            $this->updateVirtualStock($menu, $order, $item, $diff, $auth);
        }
    }
    private function handleQuantityUpdate(OrderMenuRestaurantItem $item, array $data, MenuRestaurant $menu, OrderMenuRestaurant $order, float $unitPrice, $auth) {
        $newTotalQty = (int) $data['quantity'];
        $oldTotalQty = (int) $item->quantity_exactly;


        if ($newTotalQty === $oldTotalQty && ((float)$item->unit_price !== (float)$unitPrice)) {
            $item->update([
                'unit_price'  => $unitPrice,
                'total_price' => $unitPrice * $newTotalQty,
                'updated_by'  => $auth->id,
            ]);
        }

        if ($newTotalQty === $oldTotalQty) {
            return;
        }

        $diff = $newTotalQty - $oldTotalQty;

        DB::transaction(function () use ($item, $diff, $newTotalQty, $oldTotalQty, $auth, $order) {

            // 🔻 DIMINUTION
            if ($diff < 0) {
                $remainingToRemove = abs($diff);

                // 🔹 1. REJECTED
                $rejectedStatuses = $item->statuses()
                    ->where('status', OrderMenuRestaurantItemStatus::REJECTED->value)
                    ->get();

                foreach ($rejectedStatuses as $status) {
                    if ($remainingToRemove <= 0) break;

                    $deduct = min($status->quantity, $remainingToRemove);
                    $status->quantity -= $deduct;
                    $status->updated_by = $auth->id;
                    $status->save();

                    $remainingToRemove -= $deduct;
                }

                // 🔹 2. TRANSFERRED
                if ($remainingToRemove > 0) {
                    $transferredStatuses = $item->statuses()
                        ->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)
                        ->get();

                    foreach ($transferredStatuses as $status) {
                        if ($remainingToRemove <= 0) break;

                        $deduct = min($status->quantity, $remainingToRemove);
                        $status->quantity -= $deduct;
                        $status->updated_by = $auth->id;
                        $status->save();

                        $remainingToRemove -= $deduct;
                    }
                }

                // ❌ protection
                if ($remainingToRemove > 0) {
                    throw new \Exception("Impossible de réduire cette quantité.");
                }
            }

            // 🔺 AUGMENTATION
            if ($diff > 0) {
                $status = $item->statuses()->firstOrCreate(
                    ['status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value],
                    [
                        'quantity' => 0,
                        'quantity_accumulated' => 0,
                        'quantity_exactly' => 0,
                        'created_by' => $auth->id,
                        'order_menu_restaurant_uuid' => $order->uuid
                    ]
                );

                $status->quantity += $diff;
                $status->quantity_accumulated = $newTotalQty;
                $status->quantity_exactly = $newTotalQty;
                $status->updated_by = $auth->id;
                $status->save();
            }
        });

        /**
         * 🔥 UPDATE ITEM
         */
        $item->update([
            'quantity' => $newTotalQty,
            'quantity_exactly' => $newTotalQty,
            'unit_price' => $unitPrice,
            'total_price' => $unitPrice * $newTotalQty,
            'updated_by' => $auth->id,
        ]);
        $newStatus = $this->resolveItemStatus($item, $diff, $newTotalQty, $auth);

        $item->update([
            'status' => $newStatus,
        ]);
        $this->refreshOrderStatus($order);

        /**
         * 🔥 STATS CLEAN
         */
        StatisticsOrderStatusMenuRestaurant::updateOrCreate(
            [
                'order_menu_restaurant_item_uuid' => $item->uuid,
                'status' => $newStatus
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'quantity' => abs($diff),
                'updated_by' => $auth->id,
                'created_by' => $auth->id,
            ]
        );

        /**
         * 🔥 STOCK
         */
        if ($diff !== 0) {
            $this->updateVirtualStock($menu, $order, $item, $diff, $auth);
        }
    }
    public function verify_to_delete_items_menu(Request $request, $order_uuid, $item_uuid)
    {
        $auth = auth()->user();

        $request->validate([
            'password' => 'required|string',
        ]);

        if (!Hash::check($request->input('password'), $auth->password)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Mot de passe incorrect. Suppression refusée.'
            ], 403);
        }

        DB::beginTransaction();

        try {
            $order = OrderMenuRestaurant::where('uuid', $order_uuid)->firstOrFail();

            $item = OrderMenuRestaurantItem::where('menus_restaurant_uuid', $item_uuid)
                ->where('order_menu_restaurant_uuid', $order->uuid)
                ->with(['virtuals', 'statuses'])
                ->first();

            if (!$item) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Item introuvable.'
                ], 404);
            }

            if ($item->quantity_final_used > 0) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Suppression impossible : une quantité a déjà été servie.'
                ], 403);
            }

            $statuses = $item->statuses->pluck('quantity', 'status');
            $totalQty = array_sum($statuses->toArray());
            $rejectedQty = $statuses[OrderMenuRestaurantItemStatus::REJECTED->value] ?? 0;
            $transferredQty = $statuses[OrderMenuRestaurantItemStatus::TRANSFERRED->value] ?? 0;

            $allowedQty = $rejectedQty + $transferredQty;

            if ($allowedQty !== $totalQty) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Suppression impossible : certaines quantités sont encore actives.'
                ], 403);
            }

            $cartLineUuid = $item->cart_line_uuid;
            \App\Models\DeletedOrderMenuRestaurantItem::create([
                'order_menu_restaurant_uuid' => $item->order_menu_restaurant_uuid,
                'menus_restaurant_uuid'      => $item->menus_restaurant_uuid,
                'cart_line_uuid'             => $cartLineUuid,
                'quantity_ordered'           => $item->quantity ?? 0,
                'unit_price'                 => $item->unit_price ?? 0,
                'created_by'                 => $item->created_by ?? $auth->id,
                'updated_by'                 => $item->updated_by ?? $auth->id,
                'deleted_by'                 => $auth->id,
                'deletion_reason'            => $request->input('deletion_reason', 'Suppression manuelle autorisée par mot de passe'),
            ]);

            $item->virtuals()->delete();
            $item->complements()->delete();

            MenuVirtualTemp::where('order_menu_restaurant_uuid', $order_uuid)
                ->where('menus_restaurant_uuid', $item_uuid)
                ->delete();

            ComplementVirtualTemp::where('order_menu_restaurant_uuid', $order_uuid)
                ->where('cart_line_uuid', $cartLineUuid)
                ->delete();

            $item->statuses()->delete();
            $item->statistics()->delete();
            $item->delete();

            $remainingItems = OrderMenuRestaurantItem::where('order_menu_restaurant_uuid', $order_uuid)->count();

            if ($remainingItems === 0) {
                VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $order_uuid)->delete();
                $order->delete();

                DB::commit();

                return response()->json([
                    'status' => 'success',
                    'message' => 'Item supprimé et commande supprimée (dernier élément).'
                ]);
            }

            $order->update([
                'updated_by' => $auth->id,
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Item supprimé avec succès.'
            ]);

        } catch (\Exception $e) {

            DB::rollBack();

            \Log::error('Delete item error', [
                'message' => $e->getMessage(),
                'order_uuid' => $order_uuid,
                'item_uuid' => $item_uuid
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Erreur lors de la suppression.',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function verify_to_delete_items_drink(Request $request, $order_uuid, $drink_uuid)
    {
        $auth = auth()->user();

        $request->validate([
            'password' => 'required|string',
        ]);

        if (!Hash::check($request->input('password'), $auth->password)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Mot de passe incorrect. Suppression refusée.'
            ], 403);
        }

        DB::beginTransaction();

        try {
            $order = OrderMenuRestaurant::where('uuid', $order_uuid)->firstOrFail();

            $drinks = OrderRestaurantDrink::where('uuid', $drink_uuid)
                ->where('order_menu_restaurant_uuid', $order->uuid)
                ->with(['virtuals', 'statuses'])
                ->get();

            if ($drinks->isEmpty()) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Boisson introuvable.'
                ], 404);
            }

            foreach ($drinks as $drink) {
                if ($drink->quantity_final_used > 0) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => 'La suppression est impossible car une quantité a déjà été servie.'
                    ], 403);
                }

                $statuses = $drink->statuses->pluck('quantity', 'status');
                $totalQty = array_sum($statuses->toArray());


                $rejectedQty = $statuses[OrderMenuRestaurantItemStatus::REJECTED->value] ?? 0;
                $transferredQty = $statuses[OrderMenuRestaurantItemStatus::TRANSFERRED->value] ?? 0;
                $defectiveQty = $statuses[OrderMenuRestaurantItemStatus::DEFECTIVE->value] ?? 0;
                $inPreparationQty = $statuses[OrderMenuRestaurantItemStatus::IN_PREPARATION->value] ?? 0;

                $allowedQty = $rejectedQty + $transferredQty + $defectiveQty + $inPreparationQty;

                if ($totalQty > 0 && $allowedQty !== $totalQty) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Suppression impossible : certaines quantités sont encore actives.'
                    ], 403);
                }

                \DB::table('deleted_order_restaurant_drinks')->insert([
                    'uuid'                       => (string) \Illuminate\Support\Str::uuid(),
                    'order_menu_restaurant_uuid' => $drink->order_menu_restaurant_uuid,
                    'drink_restaurant_uuid'      => $drink->drink_restaurant_uuid,
                    'quantity_ordered'           => $drink->quantity ?? ($drink->quantity_exactly ?? 0),
                    'unit_price'                 => $drink->unit_price ?? 0,
                    'deleted_by'                 => $auth->id,
                    'deletion_reason'            => $request->input('deletion_reason', 'Suppression de boisson sécurisée par mot de passe'),
                    'created_at'                 => now(),
                    'updated_at'                 => now(),
                ]);

                $drink->virtuals()->delete();

                DrinksVirtualTemp::where('order_menu_restaurant_uuid', $order_uuid)
                    ->where('drink_restaurant_uuid', $drink->drink_restaurant_uuid)
                    ->delete();

                $drink->statuses()->delete();
                $drink->statistics()->delete();
                $drink->delete();
            }

            $remainingDrinks = OrderRestaurantDrink::where('order_menu_restaurant_uuid', $order_uuid)->count();
            $remainingMenus = OrderMenuRestaurantItem::where('order_menu_restaurant_uuid', $order_uuid)->count();

            if ($remainingDrinks === 0 && $remainingMenus === 0) {
                VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $order_uuid)->delete();
                $order->delete();

                DB::commit();

                return response()->json([
                    'status' => 'success',
                    'message' => 'Boisson supprimée, archivée et commande supprimée (dernier élément).'
                ]);
            }

            $order->update([
                'updated_by' => $auth->id,
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Boisson supprimée et archivée avec succès.'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            \Log::error('Delete drink error', [
                'message' => $e->getMessage(),
                'order_uuid' => $order_uuid,
                'drink_uuid' => $drink_uuid
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Erreur lors de la suppression.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::index
     * @code BAR, RESTAURANT
     * @permission_desc Afficher l'interface de prise de commandes
     */
    public function index(Request $request)
    {
        $auth = auth()->user();

        $perPage = $request->input('limit', 25);
        $page = $request->input('page', 1);


        $query = OrderMenuRestaurant::with([
            'restaurantTable:uuid,code,table_number',
            'creator:id,nom_utilisateur,email',
            'updater:id,nom_utilisateur,email',
            'validator:id,nom_utilisateur,email',
            'cancelor:id,nom_utilisateur,email',
            'partners_restaurant:uuid,code,full_name',
            'restaurant_room:uuid,code,rooms_number',
            'menu_restaurant:uuid,name,code,type_complement_boisson',
            'items.menu',
            'items.complements.complement',
            'drinks.drinkConfig.product',
            'free_client_for_restaurant:uuid,code,full_name,cni_number_file',
            'notifications',
            'payment.regulations.method'
        ]);

        if ($request->filled('date')) {
            $date = Carbon::createFromFormat('d-m-Y', $request->date)->format('Y-m-d');
            $query->forReportWindow($date, 'created_at');
        } else {
            $query->forReportWindow(null, 'created_at');
        }

        if ($request->filled('menu_restaurant_uuid')) {
            $query->where('menu_restaurant_uuid', $request->menu_restaurant_uuid);
        }
        if ($request->filled('hosted_client')) {
            if ($request->hosted_client === 'yes') {
                $query->where('is_used_restaurant_rooms', true)
                    ->whereNotNull('restaurant_room_uuid');
            } elseif ($request->hosted_client === 'no') {
                $query->where(function($q) {
                    $q->where('is_used_restaurant_rooms', false)
                        ->orWhereNull('restaurant_room_uuid');
                });
            }
        }

        if ($request->filled('restaurant_room_uuid')) {
            $query->where('restaurant_room_uuid', $request->restaurant_room_uuid);
        }
        if ($request->filled('partners_restaurant_uuid')) {
            $query->where('partners_restaurant_uuid', $request->partners_restaurant_uuid);
        }

        if ($request->filled('consumption_type')) {
            $query->where('consumption_type', $request->consumption_type);
        }

        if ($request->filled('type_clients_for_payment')) {
            $query->where('type_clients_for_payment', $request->type_clients_for_payment);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }


        if (
            !$auth->is_super_admin
        ) {
            $query->where(function ($q) use ($auth) {
                $hasVisibilityPermission = false;

                if ($auth->can('view_kitchen_orders')) {
                    $hasVisibilityPermission
                        ? $q->orWhereNotNull('kitchen_user_id')
                        : $q->whereNotNull('kitchen_user_id');
                    $hasVisibilityPermission = true;
                }
                if ($auth->can('view_bar_orders')) {
                    $hasVisibilityPermission
                        ? $q->orWhereNotNull('bar_user_id')
                        : $q->whereNotNull('bar_user_id');

                    $hasVisibilityPermission = true;
                }

                if (!$hasVisibilityPermission) {
                    $q->where('created_by', $auth->id);
                }
            });
        }

        if ($search = trim($request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('uuid', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%")
                    ->orWhere('unit_price', 'like', "%{$search}%")
                    ->orWhere('total_price', 'like', "%{$search}%")
                    ->orWhere('is_for_sale_free', 'like', "%{$search}%")
                    ->orWhere('consumption_type', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('reason_cancel', 'like', "%{$search}%")
                    ->orWhere('validated_at', 'like', "%{$search}%")
                    ->orWhere('cancelled_at', 'like', "%{$search}%")
                    ->orWhere('restaurant_table_uuid', 'like', "%{$search}%")
                    ->orWhere('created_by', 'like', "%{$search}%")
                    ->orWhere('updated_by', 'like', "%{$search}%")
                    ->orWhere('validated_by', 'like', "%{$search}%")
                    ->orWhere('cancelled_by', 'like', "%{$search}%")
                    ->orWhere('type_clients_for_payment', 'like', "%{$search}%")
                    ->orWhere('order_menu_restaurant_date', 'like', "%{$search}%")
                    ->orWhere('remise', 'like', "%{$search}%")
                    ->orWhere('partners_restaurant_uuid', 'like', "%{$search}%")
                    ->orWhere('warehouse_uuid', 'like', "%{$search}%")
                    ->orWhere('restaurant_room_uuid', 'like', "%{$search}%")
                    ->orWhere('menu_restaurant_uuid', 'like', "%{$search}%")
                    ->orWhere('quantity', 'like', "%{$search}%");


            });
        }
        $data = $query->latest()->paginate($perPage, ['*'], 'page', $page);

        session()->save();

        return response()->json([
            'data'         => $data->items(),
            'current_page' => $data->currentPage(),
            'last_page'    => $data->lastPage(),
            'total'        => $data->total(),
        ]);



    }


    public function index_defectieux(Request $request)
    {
        $auth = auth()->user();

        $perPage = $request->input('limit', 25);
        $page = $request->input('page', 1);
        $defectiveStatus = OrderMenuRestaurantItemStatus::DEFECTIVE->value;

        $query = OrderMenuRestaurant::with([
            'deletedItems.menu',
            'deletedItems.deletedBy:id,nom_utilisateur,email',
            'restaurantTable:uuid,code,table_number',
            'creator:id,nom_utilisateur,email',
            'updater:id,nom_utilisateur,email',
            'defectiveBy:id,nom_utilisateur,email',
            'validator:id,nom_utilisateur,email',
            'cancelor:id,nom_utilisateur,email',
            'partners_restaurant:uuid,code,full_name',
            'restaurant_room:uuid,code,rooms_number',
            'menu_restaurant:uuid,name,code,type_complement_boisson',
            'items.menu',
            'items.complements.complement',
            'drinks.drinkConfig.product',
            'free_client_for_restaurant:uuid,code,full_name,cni_number_file',
            'notifications',
            'payment.regulations.method'
        ])
            ->where(function ($q) {
                $q->whereHas('items', function ($itemQuery) {
                    $itemQuery->where('is_deleted_for_defective', true);
                })
                    ->orWhereHas('drinks', function ($drinkQuery) {
                        $drinkQuery->where('is_deleted_for_defective', true);
                    });
            });

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $startDate = Carbon::createFromFormat('d-m-Y', $request->start_date)->format('Y-m-d');
            $endDate = Carbon::createFromFormat('d-m-Y', $request->end_date)->format('Y-m-d');
            $query->whereBetween('created_at', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ]);
        } elseif ($request->filled('order_menu_restaurant_date')) {
            $date = Carbon::createFromFormat('d-m-Y', $request->order_menu_restaurant_date)->format('Y-m-d');
            $query->whereDate('order_menu_restaurant_date', $date);
        } else {
            $query->whereDate('created_at', Carbon::today());
        }

        if ($request->filled('menu_restaurant_uuid')) {
            $query->where('menu_restaurant_uuid', $request->menu_restaurant_uuid);
        }
        if ($request->filled('hosted_client')) {
            if ($request->hosted_client === 'yes') {
                $query->where('is_used_restaurant_rooms', true)
                    ->whereNotNull('restaurant_room_uuid');
            } elseif ($request->hosted_client === 'no') {
                $query->where(function($q) {
                    $q->where('is_used_restaurant_rooms', false)
                        ->orWhereNull('restaurant_room_uuid');
                });
            }
        }

        if ($request->filled('restaurant_room_uuid')) {
            $query->where('restaurant_room_uuid', $request->restaurant_room_uuid);
        }
        if ($request->filled('partners_restaurant_uuid')) {
            $query->where('partners_restaurant_uuid', $request->partners_restaurant_uuid);
        }

        if ($request->filled('consumption_type')) {
            $query->where('consumption_type', $request->consumption_type);
        }

        if ($request->filled('type_clients_for_payment')) {
            $query->where('type_clients_for_payment', $request->type_clients_for_payment);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }


        if (
            !$auth->is_super_admin
        ) {
            $query->where(function ($q) use ($auth) {
                $hasVisibilityPermission = false;

                if ($auth->can('view_kitchen_orders')) {
                    $hasVisibilityPermission
                        ? $q->orWhereNotNull('kitchen_user_id')
                        : $q->whereNotNull('kitchen_user_id');
                    $hasVisibilityPermission = true;
                }
                if ($auth->can('view_bar_orders')) {
                    $hasVisibilityPermission
                        ? $q->orWhereNotNull('bar_user_id')
                        : $q->whereNotNull('bar_user_id');

                    $hasVisibilityPermission = true;
                }

                if (!$hasVisibilityPermission) {
                    $q->where('created_by', $auth->id);
                }
            });
        }

        if ($search = trim($request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('uuid', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%")
                    ->orWhere('unit_price', 'like', "%{$search}%")
                    ->orWhere('total_price', 'like', "%{$search}%")
                    ->orWhere('is_for_sale_free', 'like', "%{$search}%")
                    ->orWhere('consumption_type', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('reason_cancel', 'like', "%{$search}%")
                    ->orWhere('validated_at', 'like', "%{$search}%")
                    ->orWhere('cancelled_at', 'like', "%{$search}%")
                    ->orWhere('restaurant_table_uuid', 'like', "%{$search}%")
                    ->orWhere('created_by', 'like', "%{$search}%")
                    ->orWhere('updated_by', 'like', "%{$search}%")
                    ->orWhere('validated_by', 'like', "%{$search}%")
                    ->orWhere('cancelled_by', 'like', "%{$search}%")
                    ->orWhere('type_clients_for_payment', 'like', "%{$search}%")
                    ->orWhere('order_menu_restaurant_date', 'like', "%{$search}%")
                    ->orWhere('remise', 'like', "%{$search}%")
                    ->orWhere('partners_restaurant_uuid', 'like', "%{$search}%")
                    ->orWhere('warehouse_uuid', 'like', "%{$search}%")
                    ->orWhere('restaurant_room_uuid', 'like', "%{$search}%")
                    ->orWhere('menu_restaurant_uuid', 'like', "%{$search}%")
                    ->orWhere('quantity', 'like', "%{$search}%");


            });
        }
        $data = $query->latest()->paginate($perPage, ['*'], 'page', $page);

        session()->save();

        return response()->json([
            'data'         => $data->items(),
            'current_page' => $data->currentPage(),
            'last_page'    => $data->lastPage(),
            'total'        => $data->total(),
        ]);



    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::show
     * @code BAR, RESTAURANT
     * @permission_desc Afficher les détails d'une commande
     */
    public function show($uuid)
    {
        try {
            $OrderMenu = OrderMenuRestaurant::with([
                'deletedItems.deletedBy:id,nom_utilisateur,email',
                'roomService:uuid,prices',
                'restaurantTable:uuid,code,table_number',
                'creator:id,nom_utilisateur',
                'updater:id,nom_utilisateur',
                'validator:id,nom_utilisateur',
                'cancelor:id,nom_utilisateur',
                'restaurant_room:uuid,code,rooms_number',
                'partners_restaurant:uuid,code,full_name,amount_allocated,amount_allocated_total',
                'restaurant_room:uuid,code,type,rooms_number',
                'menu_restaurant:uuid,code,name',
                'free_client_for_restaurant:uuid,code,full_name,amount_allocated,amount_allocated_total',
                'items.menu:uuid,code,name,have_complements,type_complement_menu,have_complements,have_drinks',
                'items.virtuals.product:uuid,name,code',
                'items.rejector:id,nom_utilisateur',
                'items.statuses',
                'items.defectiveItems',
                'items.defectiveByUser:id,nom_utilisateur',
                'items.restoredByUser:id,nom_utilisateur',
                'items.cancelForNewUpdateBy:id,nom_utilisateur',
                'items.rejectedAfterValidationByUser:id,nom_utilisateur',
                'drinks.drinkConfig.product',
                'drinks.rejector:id,nom_utilisateur',
                'drinks.statuses',
                'drinks.defectiveDrinks',
                'drinks.defectiveByUser:id,nom_utilisateur',
                'drinks.restoredByUser:id,nom_utilisateur',
                'drinks.cancelForNewUpdateBy:id,nom_utilisateur',
                'drinks.rejectedAfterValidationByUser:id,nom_utilisateur',
                'items.complements.complement',
                'salesCategory:uuid,name,start_time,end_time',
                'payment.regulations.method',
                'items.paymentLines',
                'drinks.paymentLines',
                'roomService.paymentLines' => function ($query) use ($uuid) {
                    $query->whereHas('payment', function ($q) use ($uuid) {
                        $q->where('order_menu_restaurant_uuid', $uuid);
                    })->whereNull('deleted_at');
                },
                'payment'
            ])
                ->where('uuid', $uuid)
                ->firstOrFail();

            session()->save();

            return response()->json([
                'success' => true,
                'message' => "Détails de la commande '{$OrderMenu->code}' récupérés avec succès.",
                'data' => $OrderMenu
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Commande introuvable.',
            ], 404);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de récupérer les détails de la commande pour le moment. Veuillez réessayer plus tard.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function show_defective(string $uuid)
    {
        try {
            $defective = OrderMenuRestaurantItemStatus::DEFECTIVE->value;

            $orderMenu = OrderMenuRestaurant::with([
                'deletedItems.deletedBy:id,nom_utilisateur,email',
                'roomService:uuid,prices',
                'restaurantTable:uuid,code,table_number',
                'creator:id,nom_utilisateur',
                'updater:id,nom_utilisateur',
                'validator:id,nom_utilisateur',
                'cancelor:id,nom_utilisateur',
                'restaurant_room:uuid,code,type,rooms_number',
                'partners_restaurant:uuid,code,full_name,amount_allocated,amount_allocated_total',
                'menu_restaurant:uuid,code,name',
                'free_client_for_restaurant:uuid,code,full_name,amount_allocated,amount_allocated_total',
                'salesCategory:uuid,name,start_time,end_time',
                'payment.regulations.method',
                'payment',
                'roomService.paymentLines' => fn ($q) => $q
                    ->whereNull('deleted_at')
                    ->whereHas('payment', fn ($p) => $p->where('order_menu_restaurant_uuid', $uuid)),
                'items' => fn ($q) => $q->where('is_deleted_for_defective', true)->with([
                    'menu:uuid,code,name,have_complements,type_complement_menu,have_drinks',
                    'virtuals.product:uuid,name,code',
                    'rejector:id,nom_utilisateur',
                    'statuses',
                    'defectiveItems',
                    'defectiveByUser:id,nom_utilisateur',
                    'restoredByUser:id,nom_utilisateur',
                    'cancelForNewUpdateBy:id,nom_utilisateur',
                    'rejectedAfterValidationByUser:id,nom_utilisateur',
                    'complements.complement',
                    'paymentLines',
                ]),
                'drinks' => fn ($q) => $q->where('is_deleted_for_defective', true)->with([
                    'drinkConfig.product',
                    'rejector:id,nom_utilisateur',
                    'statuses',
                    'defectiveDrinks',
                    'defectiveByUser:id,nom_utilisateur',
                    'restoredByUser:id,nom_utilisateur',
                    'cancelForNewUpdateBy:id,nom_utilisateur',
                    'rejectedAfterValidationByUser:id,nom_utilisateur',
                    'paymentLines',
                ]),
            ])->where('uuid', $uuid)->firstOrFail();

            return response()->json([
                'success' => true,
                'message' => "Détails de la commande '{$orderMenu->code}' récupérés avec succès.",
                'data'    => $orderMenu,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json(['success' => false, 'message' => 'Commande introuvable.'], 404);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de récupérer les détails de la commande pour le moment.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::rejectMenuItems
     * @code RESTAURANT
     * @permission_desc Rejetter les menus sélectionnées d'une commande
     */
    public function rejectMenuItems(Request $request, $uuid)
    {
        $auth = auth()->user();

        $validatedItems = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            '*.item_uuid' => 'required|uuid|exists:orders_menu_restaurant_items,uuid',
            '*.quantity_to_deliver' => 'required|integer|min:1',
            '*.reason' => 'required|string|max:255',
        ])->validate();

        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $now = now();
        $sentDate = $validated['date'] ?? $request->input('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();
        try {
            $order = OrderMenuRestaurant::where('uuid', $uuid)
                ->with(['items.statuses'])
                ->firstOrFail();

            foreach ($validatedItems as $selection) {
                $item = $order->items->where('uuid', $selection['item_uuid'])->first();
                if (!$item) continue;

                $qtyToReject = (int) $selection['quantity_to_deliver'];
                $originalQtyToReject = $qtyToReject;
                $reason = $selection['reason'];

                $this->deductFromStatus($item, OrderMenuRestaurantItemStatus::TRANSFERRED->value, $qtyToReject);
                if ($qtyToReject > 0) {
                    $this->deductFromStatus($item, OrderMenuRestaurantItemStatus::IN_PREPARATION->value, $qtyToReject);
                }
                $rejectedStatus = $item->statuses()->firstOrCreate(
                    ['status' => OrderMenuRestaurantItemStatus::REJECTED->value],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'quantity'             => 0,
                        'quantity_accumulated' => 0,
                        'created_by'           => $auth->id
                    ]
                );

                $rejectedStatus->increment('quantity', $originalQtyToReject);
                $rejectedStatus->increment('quantity_accumulated', $originalQtyToReject);
                $rejectedStatus->updated_by = $auth->id;
                $rejectedStatus->save();

                StatisticsOrderStatusMenuRestaurant::updateOrCreate(
                    [
                        'order_menu_restaurant_item_uuid' => $item->uuid,
                        'status' => OrderMenuRestaurantItemStatus::REJECTED->value,
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'quantity' => $rejectedStatus->quantity,
                        'rejected_at' => $date_or_action,
                        'make_rejected_by' => $auth->id,
                        'updated_by' => $auth->id,
                        'created_by' => $auth->id,
                    ]
                );
                $item->update([
                    'is_rejected' => true,
                    'rejected_by' => $auth->id,
                    'rejected_at' => $date_or_action,
                    'status'      => OrderMenuRestaurantItemStatus::REJECTED->value,
                    'reason' =>  $reason,
                ]);
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::REJECTED->value,
                "Commande {$order->code} rejetée en cuisine. Action requise.",
                $auth->id,
                'kitchen'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: MenuOrderStatus::REJECTED->value,
                message: "La commande {$order->code} est de nouveau au statut : " . MenuOrderStatus::safeLabel($order->status) . ".",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $this->refreshOrderStatus($order);
            $order->update(['updated_by' => $auth->id]);

            DB::commit();
            return response()->json(['status' => 'success', 'message' => 'Rejet traité avec succès.']);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    private function deductFromStatus($item, $statusValue, &$qtyToReject)
    {
        $statusRow = $item->statuses()->where('status', $statusValue)->first();
        if ($statusRow && $statusRow->quantity > 0) {
            $deductible = min($qtyToReject, $statusRow->quantity);

            $statusRow->decrement('quantity', $deductible);
            $statusRow->decrement('quantity_accumulated', $deductible);

            $qtyToReject -= $deductible;

            // Optionnel : supprimer la ligne si quantité = 0
            if ($statusRow->fresh()->quantity <= 0) {
                $statusRow->delete();
            }
        }
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::getItemsStatuses
     * @code RESTAURANT
     * @permission_desc Afficher l'historique des statuts d’un item d'une commande
     */
    public function getItemsStatuses(Request $request, $orderUuid)
    {
        $itemUuids = $request->query('items', []);
        if (is_string($itemUuids)) $itemUuids = explode(',', $itemUuids);
        if (empty($itemUuids)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Aucun item spécifié'
            ], 422);
        }

        $items = OrderMenuRestaurantItem::with('statuses', 'menu')
            ->where('order_menu_restaurant_uuid', $orderUuid)
            ->whereIn('uuid', $itemUuids)
            ->get();

        $result = [];

        foreach ($items as $item) {
            $statuses = [];

            foreach ($item->statuses as $status) {
                $key = $status->status;
                $label = OrderMenuRestaurantItemStatus::safeLabel($status->status);

                if (!isset($statuses[$key])) {
                    $statuses[$key] = [
                        'quantity' => 0,
                        'exactly' => 0,
                        'label' => $label,
                    ];
                }

                $statuses[$key]['quantity'] += $status->quantity;
                $statuses[$key]['exactly'] += $status->quantity_exactly;
            }

            $result[$item->uuid] = [
                'item_uuid' => $item->uuid,
                'name' => $item->menu->name ?? $item->name,
                'statuses' => $statuses,
            ];
        }

        return response()->json([
            'status' => 'success',
            'items' => $result
        ]);
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::rejectDrinks
     * @code BAR
     * @permission_desc Rejetter les boissons sélectionnées d'une commande
     */
    public function rejectDrinks(Request $request, $uuid)
    {
        $auth = auth()->user();

        $validatedItems = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            '*.drink_uuid' => 'required|uuid|exists:order_restaurannts_drinks,uuid',
            '*.quantity_to_deliver' => 'required|integer|min:1',
            '*.reason' => 'required|string|max:255',
        ])->validate();

        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();

        try {
            $order = OrderMenuRestaurant::where('uuid', $uuid)
                ->with(['drinks.statuses'])
                ->firstOrFail();

            foreach ($validatedItems as $selection) {

                $drink = $order->drinks->where('uuid', $selection['drink_uuid'])->first();
                if (!$drink) continue;

                $qtyToReject = (int) $selection['quantity_to_deliver'];
                $originalQtyToReject = $qtyToReject;
                $reason = $selection['reason'];

                $this->deductFromDrinkStatus($drink, OrderMenuRestaurantItemStatus::TRANSFERRED->value, $qtyToReject);

                if ($qtyToReject > 0) {
                    $this->deductFromDrinkStatus($drink, OrderMenuRestaurantItemStatus::IN_PREPARATION->value, $qtyToReject);
                }

                $rejectedStatus = $drink->statuses()->firstOrCreate(
                    [
                        'order_restaurant_drink_uuid' => $drink->uuid,
                        'status' => OrderMenuRestaurantItemStatus::REJECTED->value
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'product_uuid' => $drink->product_uuid,
                        'quantity' => 0,
                        'quantity_accumulated' => 0,
                        'created_by' => $auth->id
                    ]
                );

                $rejectedStatus->increment('quantity', $originalQtyToReject);
                $rejectedStatus->increment('quantity_accumulated', $originalQtyToReject);
                $rejectedStatus->update([
                    'updated_by' => $auth->id
                ]);

                StatisticsOrderStatusDrink::updateOrCreate(
                    [
                        'order_restaurant_drink_uuid' => $drink->uuid,
                        'status' => OrderMenuRestaurantItemStatus::REJECTED->value,
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'drink_restaurant_uuid' => $drink->drink_restaurant_uuid,
                        'quantity' => $rejectedStatus->quantity,
                        'rejected_at' => $date_or_action,
                        'make_rejected_by' => $auth->id,
                        'updated_by' => $auth->id,
                        'created_by' => $auth->id,
                    ]
                );

                $drink->update([
                    'is_rejected' => true,
                    'rejected_by' => $auth->id,
                    'rejected_at' => $date_or_action,
                    'status' => OrderMenuRestaurantItemStatus::REJECTED->value,
                    'updated_by' => $auth->id,
                    'reason' => $reason
                ]);
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::REJECTED->value,
                "Commande {$order->code} rejetée. Action requise.",
                $auth->id,
                'bar'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: MenuOrderStatus::REJECTED->value,
                message: "La commande {$order->code} est de nouveau au statut : " . MenuOrderStatus::safeLabel($order->status) . ".",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $this->refreshOrderStatus($order);
            $order->update(['updated_by' => $auth->id]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Rejet des boissons effectué avec succès.'
            ]);

        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 422);
        }
    }
    private function deductFromDrinkStatus($drink, $statusValue, &$qtyToReject)
    {
        $statusRow = $drink->statuses()
            ->where('status', $statusValue)
            ->first();

        if ($statusRow && $statusRow->quantity > 0) {

            $deductible = min($qtyToReject, $statusRow->quantity);

            $statusRow->decrement('quantity', $deductible);
            $statusRow->decrement('quantity_accumulated', $deductible);

            $qtyToReject -= $deductible;
            if ($statusRow->fresh()->quantity <= 0) {
                $statusRow->delete();
            }
        }
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::SetItemsInPreparation
     * @code RESTAURANT
     * @permission_desc Mettre en cours de préparation les menus sélectionnées d'une commande
     */
    public function validateItemMenusInPreparation(Request $request, $uuid)
    {
        $auth = auth()->user();
        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            '*.item_uuid' => 'required|uuid|exists:orders_menu_restaurant_items,uuid',
            '*.quantity_to_deliver' => 'required|integer|min:1',
        ])->validate();

        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $order = OrderMenuRestaurant::where('uuid', $uuid)->with(['items.statuses'])->firstOrFail();
        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();
        try {
            foreach ($validated as $itemData) {
                $item = $order->items->where('uuid', $itemData['item_uuid'])->first();
                if (!$item) continue;

                $qtyRequested = (int) $itemData['quantity_to_deliver'];

                $availableQty = $item->statuses()
                    ->whereIn('status', [
                        OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                        OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
                        OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value
                    ])
                    ->sum('quantity');

                if ($qtyRequested > $availableQty) {
                    throw new \Exception(
                        "Erreur sur {$item->menu->name} : La quantité demandée ({$qtyRequested}) dépasse le nombre de portions en attente ({$availableQty})."
                    );
                }

                $qtyRemainingToProcess = $qtyRequested;
                $sourceStatuses = [
                    OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                    OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
                    OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value
                ];

                foreach ($sourceStatuses as $statusType) {
                    if ($qtyRemainingToProcess <= 0) break;

                    $statusModel = $item->statuses()->where('status', $statusType)->first();
                    if ($statusModel && $statusModel->quantity > 0) {
                        $take = min($qtyRemainingToProcess, $statusModel->quantity);
                        $statusModel->decrement('quantity', $take);

                        $statusModel->quantity_accumulated = $statusModel->quantity;
                        $statusModel->updated_by = $auth->id;
                        $statusModel->save();


                        $qtyRemainingToProcess -= $take;
                    }
                }
                $prepStatus = $item->statuses()->firstOrCreate(
                    ['status' => OrderMenuRestaurantItemStatus::IN_PREPARATION->value],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'quantity' => 0,
                        'quantity_accumulated' => 0,
                        'created_by' => $auth->id
                    ]
                );

                $totalInPrep = $item->statuses()
                    ->where('status', OrderMenuRestaurantItemStatus::IN_PREPARATION->value)
                    ->sum('quantity');

                $prepStatus->update([
                    'quantity' => $prepStatus->quantity + $qtyRequested,
                    'quantity_accumulated' => $prepStatus->quantity_accumulated + $qtyRequested,
                    'updated_by' => $auth->id
                ]);

                StatisticsOrderStatusMenuRestaurant::updateOrCreate(
                    [
                        'order_menu_restaurant_item_uuid' => $item->uuid,
                        'status' => OrderMenuRestaurantItemStatus::IN_PREPARATION->value
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'quantity' => $prepStatus->quantity,
                        'in_preparation_at' => $date_or_action,
                        'make_in_preparation_by' => $auth->id,
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                    ]
                );

                $item->update([
                    'status' => OrderMenuRestaurantItemStatus::IN_PREPARATION->value,
                    'make_in_preparation_at' => $date_or_action,
                    'updated_by' => $auth->id,
                    'updated_at' => now()
                ]);
            }
            $order->update([
                'updated_by' => $auth->id,
            ]);
            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::IN_PREPARATION->value,
                "Commande {$order->code} mise en préparation. Veuillez commencer.",
                $auth->id,
                'kitchen'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: MenuOrderStatus::IN_PREPARATION->value,
                message: "Commande {$order->code} mise en préparation. Veuillez commencer.",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );
            $this->refreshOrderStatus($order);
            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Mise en cuisine validée avec succès.',
                'order' => $order->fresh(['items.statuses'])
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 422);
        }
    }
    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::transferRejectedItems
     * @code RESTAURANT
     * @permission_desc Remettre en transféré des menus rejettés d'une commande
     */
    public function transferRejectedItems(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.item_uuid' => 'required|uuid|exists:orders_menu_restaurant_items,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
        ]);

        $order = OrderMenuRestaurant::where('uuid', $uuid)
            ->with('items.statuses')
            ->firstOrFail();

        return DB::transaction(function () use ($validated, $order, $auth) {

            foreach ($validated['items'] as $itemData) {

                $item = $order->items->where('uuid', $itemData['item_uuid'])->first();
                if (!$item) continue;

                $qtyToTransfer = (int) $itemData['quantity_to_deliver'];

                $rejected = $item->statuses()->where('status', OrderMenuRestaurantItemStatus::REJECTED->value)->first();

                if (!$rejected || $rejected->quantity <= 0) continue;

                if ($qtyToTransfer > $rejected->quantity) {
                    throw new \Exception(
                        "Quantité invalide pour {$item->uuid}. Maximum autorisé : {$rejected->quantity}"
                    );
                }

                $rejected->quantity -= $qtyToTransfer;
                $rejected->quantity_accumulated = max(0, $rejected->quantity_accumulated - $qtyToTransfer);
                $rejected->updated_by = $auth->id;
                $rejected->save();

                $transferred = $item->statuses()->firstOrCreate(
                    ['status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value],
                    [
                        'order_menu_restaurant_item_uuid' => $item->uuid,
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'quantity' => 0,
                        'quantity_exactly' => 0,
                        'quantity_accumulated' => 0,
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                    ]
                );

                $transferred->quantity += $qtyToTransfer;
                $transferred->updated_by = $auth->id;
                $transferred->save();

                $item->update([
                    'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                    'updated_by' => $auth->id,
                ]);
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::TRANSFERRED->value,
                "Commande {$order->code} retranférée en cuisine. Action requise.",
                $auth->id,
                'kitchen'
            );

            $this->refreshOrderStatus($order->fresh());

            return response()->json([
                'status' => 'success',
                'message' => 'Les menus rejetés ont été transférés avec succès.'
            ]);
        });
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::GenerateFacture
     * @code RESTAURANT,BAR
     * @permission_desc Générer la facture d'une commande
     */
    public function GenerateFacture(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'password' => 'required|string'
        ])->validate();

        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        if (!Hash::check($request->password, $auth->password)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Mot de passe incorrect'
            ], 403);
        }

        return DB::transaction(function () use ($uuid, $auth,$date_or_action) {

            $order = OrderMenuRestaurant::where('uuid', $uuid)
                ->with(['items.virtuals', 'drinks.virtuals', 'drinks.drinkConfig'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->status === MenuOrderStatus::FACTURATE->value) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Cette commande a déjà été facturée.'
                ], 403);
            }

            $warehouseRestaurant = Warehouse::where('is_used_for_restaurant', true)
                ->lockForUpdate()
                ->firstOrFail();

            $warehouseBar = Warehouse::where('is_bar_warehouse', true)
                ->lockForUpdate()
                ->firstOrFail();

            $warehouseTransformation = Warehouse::where('is_used_for_drinks_transformation', true)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$warehouseRestaurant || !$warehouseBar || !$warehouseTransformation) {
                throw new \Exception("Configuration des entrepôts incomplète");
            }

            $topRestaurant = ProductPoint::where('point_uuid', $warehouseRestaurant->uuid)
                ->orderBy('quantity', 'desc')
                ->first();
            $currentPlafondRestaurant = $topRestaurant ? max((float) $topRestaurant->quantity, 1) : 1;

            $topBar = ProductPoint::where('point_uuid', $warehouseBar->uuid)
                ->orderBy('quantity', 'desc')
                ->first();
            $currentPlafondBar = $topBar ? max((float) $topBar->quantity, 1) : 1;

            $topTransformation = ProductPoint::where('point_uuid', $warehouseTransformation->uuid)
                ->orderBy('quantity', 'desc')
                ->first();
            $currentPlafondTransformation = $topTransformation ? max((float) $topTransformation->quantity, 1) : 1;


            foreach ($order->items as $item) {
                $isFree = ((float) $item->total_price) === 0.0;
                $itemRegulationStatus = $isFree ? PaymentOrderMenusStatus::PAID->value : PaymentOrderMenusStatus::NOT_PAID->value;
                $item->update([
                    'regulation_status' => $itemRegulationStatus,
                    'updated_by'        => $auth->id
                ]);

                StatisticsOrderStatusMenuRestaurant::create([
                    'order_menu_restaurant_uuid'      => $order->uuid,
                    'order_menu_restaurant_item_uuid' => $item->uuid,
                    'type'                            => 'menu',
                    'quantity'                        => (int) ($item->quantity_exactly ?? $item->quantity ?? 0),
                    'status'                          => OrderMenuRestaurantItemStatus::FACTURATE->value,
                    'facturated_at'                   => $date_or_action,
                    'facturated_by'                   => $auth->id,
                    'created_by'                      => $auth->id,
                    'updated_by'                      => $auth->id,
                ]);

                if ($item->is_stock_deducted || $item->virtuals->isEmpty()) {
                    continue;
                }

                foreach ($item->virtuals as $virtual) {
                    $qty = (float) $virtual->quantity_reserved;
                    if ($qty <= 0) {
                        continue;
                    }

                    $stock = ProductPoint::where('point_uuid', $warehouseRestaurant->uuid)
                        ->where('produit_uuid', $virtual->product_uuid)
                        ->lockForUpdate()
                        ->first();

                    if (!$stock) {
                        throw new \Exception("Stock RESTAURANT introuvable produit {$virtual->product_uuid}");
                    }

                    if ($stock->quantity < $qty) {
                        throw new \Exception("Stock RESTAURANT insuffisant produit {$virtual->product_uuid}");
                    }

                    $stockAuMomentFacture = (float) $stock->quantity;

                    $stock->update([
                        'quantity'   => $stock->quantity - $qty,
                        'updated_by' => $auth->id
                    ]);

                    $virtual->update([
                        'status'             => OrderMenuRestaurantItemStatus::DELIVERED->value,
                        'stock_at_billing'   => $stockAuMomentFacture,
                        'plafond_at_billing' => $currentPlafondRestaurant,
                        'updated_by'         => $auth->id
                    ]);

                    MenuVirtualTemp::where('order_menu_restaurant_uuid', $order->uuid)
                        ->where('product_uuid', $virtual->product_uuid)
                        ->where('status', 'pending')
                        ->where('type', 'initial')
                        ->update([
                            'status'     => OrderMenuRestaurantItemStatus::DELIVERED->value,
                            'updated_by' => $auth->id
                        ]);
                }

                $virtualComplements = ComplementVirtualTemp::where('order_menu_restaurant_uuid', $order->uuid)
                    ->where('type', 'initial')
                    ->where('status', 'pending')
                    ->where('quantity_used', '>', 0)
                    ->lockForUpdate()
                    ->get();

                foreach ($virtualComplements as $vComp) {
                    $qtyComp = (float) $vComp->quantity_used;

                    $composition = ComplementComposition::where('commplements_restaurant_uuid', $vComp->complement_uuid)->first();
                    $targetWarehouseUuid = $composition ? $composition->warehouse_uuid : $warehouseRestaurant->uuid;

                    $productPointComp = ProductPoint::where('produit_uuid', $vComp->product_uuid)
                        ->where('point_uuid', $targetWarehouseUuid)
                        ->lockForUpdate()
                        ->first();

                    if (!$productPointComp) {
                        throw new \Exception(
                            "Stock introuvable pour l'ingrédient du complément {$vComp->product_uuid}"
                        );
                    }

                    if ($productPointComp->quantity < $qtyComp) {
                        throw new \Exception(
                            "Stock insuffisant pour l'ingrédient du complément {$vComp->product_uuid}"
                        );
                    }

                    $productPointComp->update([
                        'quantity'   => $productPointComp->quantity - $qtyComp,
                        'updated_by' => $auth->id
                    ]);

                    ComplementVirtualTemp::where('uuid', $vComp->uuid)
                        ->update([
                            'status'           => OrderMenuRestaurantItemStatus::DELIVERED->value,
                            'updated_by'       => $auth->id,
                            'last_activity_at' => now()
                        ]);

                    \App\Models\ComplementVirtualTempsBackup::where('order_menu_restaurant_uuid', $order->uuid)
                        ->whereIn('type', ['initial', 'delivered'])
                        ->forceDelete();
                }

                $item->update([
                    'is_stock_deducted' => true,
                    'updated_by'        => $auth->id
                ]);
            }

            foreach ($order->drinks as $drink) {
                $isFree = ((float) $drink->total_price) === 0.0;
                $drinkRegulationStatus = $isFree ? PaymentOrderMenusStatus::PAID->value : PaymentOrderMenusStatus::NOT_PAID->value;

                $drink->update([
                    'regulation_status' => $drinkRegulationStatus,
                    'updated_by'        => $auth->id
                ]);

                StatisticsOrderStatusDrink::create([
                    'order_menu_restaurant_uuid'   => $order->uuid,
                    'order_restaurant_drink_uuid'  => $drink->uuid,
                    'quantity'                     => (int) ($drink->quantity_exactly ?? $drink->quantity ?? 0),
                    'status'                       => OrderMenuRestaurantItemStatus::FACTURATE->value,
                    'facturated_at'                => $date_or_action,
                    'facturated_by'                => $auth->id,
                    'created_by'                   => $auth->id,
                    'updated_by'                   => $auth->id,
                ]);

                if ($drink->is_stock_deducted || $drink->virtuals->isEmpty()) {
                    continue;
                }

                $isTransformation = ($drink->drinkConfig && $drink->drinkConfig->is_transformable_product);

                $warehouseUsed = $isTransformation ? $warehouseTransformation : $warehouseBar;
                $warehouseName = $isTransformation ? 'TRANSFORMATION' : 'BAR';

                $currentDrinkPlafond = $isTransformation ? $currentPlafondTransformation : $currentPlafondBar;

                foreach ($drink->virtuals as $virtual) {
                    $qty = (float) $virtual->quantity_reserved;
                    if ($qty <= 0) {
                        continue;
                    }

                    $stock = ProductPoint::where('point_uuid', $warehouseUsed->uuid)
                        ->where('produit_uuid', $virtual->product_uuid)
                        ->lockForUpdate()
                        ->first();

                    if (!$stock) {
                        throw new \Exception("Stock {$warehouseName} introuvable produit {$virtual->product_uuid}");
                    }

                    if ($stock->quantity < $qty) {
                        throw new \Exception("Stock {$warehouseName} insuffisant produit {$virtual->product_uuid}");
                    }

                    $stockDrinkAuMomentFacture = (float) $stock->quantity;

                    $stock->update([
                        'quantity'   => $stock->quantity - $qty,
                        'updated_by' => $auth->id
                    ]);

                    $virtual->update([
                        'status'             => OrderMenuRestaurantItemStatus::DELIVERED->value,
                        'stock_at_billing'   => $stockDrinkAuMomentFacture,
                        'plafond_at_billing' => $currentDrinkPlafond,
                        'updated_by'         => $auth->id
                    ]);

                    DrinksVirtualTemp::where('order_menu_restaurant_uuid', $order->uuid)
                        ->where('product_uuid', $virtual->product_uuid)
                        ->where('status', 'pending')
                        ->where('type', 'initial')
                        ->update([
                            'status'     => OrderMenuRestaurantItemStatus::DELIVERED->value,
                            'updated_by' => $auth->id
                        ]);
                }

                $drink->update([
                    'is_stock_deducted' => true,
                    'updated_by'        => $auth->id
                ]);
            }

            $paidCount = $order->items()->where('regulation_status', PaymentOrderItemStatus::PAID->value)->count();
            $paidCount += $order->drinks()->where('regulation_status', PaymentOrderItemStatus::PAID->value)->count();

            $totalCount = $order->items()->count() + $order->drinks()->count();

            if ($totalCount > 0 && $paidCount === $totalCount) {
                $orderRegulationStatus = PaymentOrderItemStatus::PAID->value;
            } elseif ($paidCount > 0) {
                $orderRegulationStatus = PaymentOrderItemStatus::PARTIALLY_PAID->value;
            } else {
                $orderRegulationStatus = PaymentOrderItemStatus::NOT_PAID->value;
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::FACTURATE->value,
                "Facture générée pour la commande {$order->code}.",
                $auth->id,
                'all'
            );

            $order->update([
                'status'            => MenuOrderStatus::FACTURATE->value,
                'regulation_status' => $orderRegulationStatus,
                'updated_by'        => $auth->id,
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'Facture validée avec succès (stocks et plafonds figés par entrepôt)'
            ]);
        });
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::transferRejectedDrinks
     * @code BAR
     * @permission_desc Remettre en transféré des boissons rejettés d'une commande
     */
    public function transferRejectedDrinks(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.drink_uuid' => 'required|uuid|exists:order_restaurannts_drinks,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
        ]);

        $order = OrderMenuRestaurant::where('uuid', $uuid)
            ->with('drinks.statuses')
            ->firstOrFail();

        return DB::transaction(function () use ($validated, $order, $auth) {

            foreach ($validated['items'] as $drinkData) {

                $drink = $order->drinks->firstWhere('uuid', $drinkData['drink_uuid']);
                if (!$drink) continue;

                $qtyToTransfer = (int) $drinkData['quantity_to_deliver'];

                $rejected = $drink->statuses()
                    ->where('status', OrderMenuRestaurantItemStatus::REJECTED->value)
                    ->first();

                if (!$rejected || $rejected->quantity <= 0) continue;

                if ($qtyToTransfer > $rejected->quantity) {
                    throw new \Exception(
                        "Quantité invalide pour {$drink->product->name}. Max : {$rejected->quantity}"
                    );
                }

                $rejected->update([
                    'quantity' => $rejected->quantity - $qtyToTransfer,
                    'quantity_accumulated' => max(0, $rejected->quantity_accumulated - $qtyToTransfer),
                    'updated_by' => $auth->id,
                ]);

                // 🔥 2. TRANSFERRED STATUS
                $transferred = $drink->statuses()->firstOrCreate(
                    [
                        'order_restaurant_drink_uuid' => $drink->uuid,
                        'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'product_uuid' => $drink->product_uuid,
                        'quantity' => 0,
                        'quantity_accumulated' => 0,
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                    ]
                );

                $transferred->update([
                    'quantity' => $transferred->quantity + $qtyToTransfer,
                    'updated_by' => $auth->id,
                ]);

                // 🔥 4. update DRINK PRINCIPAL
                $drink->update([
                    'status' => OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                    'updated_by' => $auth->id,
                ]);
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::TRANSFERRED->value,
                "Commande {$order->code} retranférée. Action requise.",
                $auth->id,
                'bar'
            );

            $this->refreshOrderStatus($order->fresh());

            return response()->json([
                'status' => 'success',
                'message' => 'Les boissons rejetées ont été transférées avec succès.'
            ]);
        });
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::SetDrinksInPreparation
     * @code BAR
     * @permission_desc Mettre en cours de préparation les boissons selectionnées d'une commande
     */
    public function SetDrinksInPreparation(Request $request, $uuid)
    {
        $auth = auth()->user();
        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            '*.drink_uuid' => 'required|uuid|exists:order_restaurannts_drinks,uuid',
            '*.quantity_to_deliver' => 'required|integer|min:1',
        ])->validate();

        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $order = OrderMenuRestaurant::where('uuid', $uuid)
            ->with(['drinks.statuses', 'drinks.drinkConfig'])
            ->firstOrFail();

        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();

        try {

            foreach ($validated as $drinkData) {

                $drink = $order->drinks->firstWhere('uuid', $drinkData['drink_uuid']);
                if (!$drink) continue;

                $qtyRequested = (int) $drinkData['quantity_to_deliver'];

                $availableQty = $drink->statuses()
                    ->whereIn('status', [
                        OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                        OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
                        OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value
                    ])
                    ->sum('quantity');

                if ($qtyRequested > $availableQty) {
                    throw new \Exception(
                        "Erreur sur {$drink->drinkConfig?->drink_name} : demandé ({$qtyRequested}) > disponible ({$availableQty})."
                    );
                }
                $qtyRemaining = $qtyRequested;

                $sourceStatuses = [
                    OrderMenuRestaurantItemStatus::TRANSFERRED->value,
                    OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
                    OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value

                ];

                foreach ($sourceStatuses as $statusType) {

                    if ($qtyRemaining <= 0) break;

                    $statusModel = $drink->statuses()
                        ->where('status', $statusType)
                        ->first();

                    if ($statusModel && $statusModel->quantity > 0) {

                        $take = min($qtyRemaining, $statusModel->quantity);

                        $statusModel->decrement('quantity', $take);

                        $statusModel->quantity_accumulated = $statusModel->quantity;
                        $statusModel->updated_by = $auth->id;
                        $statusModel->save();

                        $qtyRemaining -= $take;
                    }
                }
                $prepStatus = $drink->statuses()->firstOrCreate(
                    [
                        'order_restaurant_drink_uuid' => $drink->uuid,
                        'status' => OrderMenuRestaurantItemStatus::IN_PREPARATION->value,
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'order_restaurant_drink_uuid' => $drink->uuid,
                        'quantity' => 0,
                        'quantity_accumulated' => 0,
                        'created_by' => $auth->id
                    ]
                );

                $prepStatus->update([
                    'quantity' => $prepStatus->quantity + $qtyRequested,
                    'quantity_accumulated' => $prepStatus->quantity_accumulated + $qtyRequested,
                    'updated_by' => $auth->id
                ]);

                StatisticsOrderStatusDrink::updateOrCreate(
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'order_restaurant_drink_uuid' => $drink->uuid,
                        'status' => OrderMenuRestaurantItemStatus::IN_PREPARATION->value
                    ],
                    [
                        'drink_restaurant_uuid' => $drink->drink_restaurant_uuid,
                        'quantity' => $prepStatus->quantity,
                        'in_preparation_at' => $date_or_action,
                        'make_in_preparation_by' => $auth->id,
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                    ]
                );
                $drink->update([
                    'status' => OrderMenuRestaurantItemStatus::IN_PREPARATION->value,
                    'make_in_preparation_at' => $date_or_action,
                    'updated_by' => $auth->id
                ]);
            }

            $order->update([
                'updated_by' => $auth->id,
            ]);

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::IN_PREPARATION->value,
                "Commande {$order->code} mise en préparation. Veuillez commencer.",
                $auth->id,
                'bar'
            );
            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: MenuOrderStatus::IN_PREPARATION->value,
                message: "Commande {$order->code} mise en préparation. Veuillez commencer.",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $this->refreshOrderStatus($order);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Mise en préparation réussie.',
                'order' => $order->fresh(['drinks.statuses', 'drinks.drinkConfig'])
            ]);

        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 422);
        }
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::CancelOrderMenuRestaurant
     * @code RESTAURANT,BAR
     * @permission_desc Annuler une commande
     */
    public function CancelOrderMenuRestaurant(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = $request->validate([
            'reason_cancel' => 'required|string|max:1000',
        ], [
            'reason_cancel.required' => "La raison de l'annulation est obligatoire.",
            'reason_cancel.string'   => "La raison doit être une chaîne de caractères.",
            'reason_cancel.max'      => "La raison ne doit pas dépasser 1000 caractères.",
        ]);

        $order = OrderMenuRestaurant::where('uuid', $uuid)->firstOrFail();

        try {
            $order->update([
                'status'          => MenuOrderStatus::CANCELLED->value,
                'reason_cancel' => $validated['reason_cancel'],
                'cancelled_at'     => now(),
                'cancelled_by'     => $auth->id,
                'updated_by'      => $auth->id,
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'Commande annulée avec succès.',
                'data'    => $order,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Erreur lors de l\'annulation de la commande.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::CancelOrderMenuRestaurantBySuperAdmin
     * @code RESTAURANT,BAR
     * @permission_desc Annuler une commande par le SUPER ADMIN
     */
    public function CancelOrderMenuRestaurantBySuperAdmin(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = $request->validate([
            'reason_cancel' => 'required|string|max:1000',
        ], [
            'reason_cancel.required' => "La raison de l'annulation est obligatoire.",
            'reason_cancel.string'   => "La raison doit être une chaîne de caractères.",
            'reason_cancel.max'      => "La raison ne doit pas dépasser 1000 caractères.",
        ]);

        $order = OrderMenuRestaurant::where('uuid', $uuid)->firstOrFail();

        try {
            $order->update([
                'status'          => MenuOrderStatus::CANCELLED->value,
                'reason_cancel' => $validated['reason_cancel'],
                'cancelled_at'     => now(),
                'cancelled_by'     => $auth->id,
                'updated_by'      => $auth->id,
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'Commande annulée avec succès.',
                'data'    => $order,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Erreur lors de l\'annulation de la commande.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    private function updateItemStatusFromPreparation(OrderMenuRestaurantItem $item, int $qtyValidated, $auth,OrderMenuRestaurant $order,?\Carbon\Carbon $actionDate = null)
    {
        $effectiveDate = $actionDate ?? now();
        $prepStatus = $item->statuses()->where('status', OrderMenuRestaurantItemStatus::IN_PREPARATION->value)->first();

        if (!$prepStatus || $prepStatus->quantity <= 0) return;

        $qtyToProcess = min($qtyValidated, (int)$prepStatus->quantity);
        $prepStatus->decrement('quantity', $qtyToProcess);
        $deliveryStatus = $item->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value)
            ->first();

        if ($deliveryStatus) {
            $deliveryStatus->update([
                'quantity'             => $deliveryStatus->quantity + $qtyToProcess,
                'quantity_accumulated' => $deliveryStatus->quantity_accumulated + $qtyToProcess,
                'updated_by'           => $auth->id
            ]);
            $finalQty = $deliveryStatus->quantity;
        } else {
            $item->statuses()->create([
                'status'               => OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value,
                'quantity'             => $qtyToProcess,
                'quantity_accumulated' => $qtyToProcess,
                'created_by'           => $auth->id,
                'order_menu_restaurant_uuid' => $order->uuid
            ]);

            $finalQty = $qtyToProcess;
        }

        $item->update([
            'status'     => OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value,
            'updated_by' => $auth->id
        ]);

        StatisticsOrderStatusMenuRestaurant::updateOrCreate(
            [
                'order_menu_restaurant_item_uuid' => $item->uuid,
                'status' => OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'quantity'                   => $finalQty,
                'ready_at'               => $effectiveDate,
                'make_ready_by'          => $auth->id,
                'created_by'                 => $auth->id,
                'updated_by'                 => $auth->id,
            ]
        );

    }

    private function updateDrinkStatusFromPreparation(OrderRestaurantDrink $drink, int $qtyValidated, $auth, OrderMenuRestaurant $order,?\Carbon\Carbon $actionDate = null) {
        $effectiveDate = $actionDate ?? now();
        $prepStatus = $drink->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::IN_PREPARATION->value)
            ->first();

        if (!$prepStatus || $prepStatus->quantity <= 0) {
            return;
        }

        $qtyToProcess = min($qtyValidated, (int) $prepStatus->quantity);
        $prepStatus->decrement('quantity', $qtyToProcess);

        $deliveryStatus = $drink->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value)
            ->first();

        if ($deliveryStatus) {
            $deliveryStatus->update([
                'quantity'             => $deliveryStatus->quantity + $qtyToProcess,
                'quantity_accumulated' => $deliveryStatus->quantity_accumulated + $qtyToProcess,
                'updated_by'           => $auth->id,
            ]);

            $finalQty = $deliveryStatus->quantity;
        } else {
            $deliveryStatus = $drink->statuses()->create([
                'uuid' => (string) \Str::uuid(),
                'order_menu_restaurant_uuid' => $order->uuid,
                'order_restaurant_drink_uuid' => $drink->uuid,
                'product_uuid' => $drink->product_uuid,
                'status' => OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value,
                'quantity' => $qtyToProcess,
                'quantity_accumulated' => $qtyToProcess,
                'created_by' => $auth->id,
            ]);

            $finalQty = $qtyToProcess;
        }
        $drink->update([
            'status' => OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value,
            'updated_by' => $auth->id,
        ]);

        StatisticsOrderStatusDrink::updateOrCreate(
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'order_restaurant_drink_uuid' => $drink->uuid,
                'status' => OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value,
            ],
            [
                'product_uuid' => $drink->product_uuid,
                'quantity' => $finalQty,
                'ready_at' => $effectiveDate,
                'make_ready_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::validateMenusForOrder
     * @code RESTAURANT
     * @permission_desc Mettre en prêt les menus sélectionnées d'une commande
     */
    public function validateMenusForOrder(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            '*.item_uuid' => ['required', 'uuid'],
            '*.quantity_to_deliver' => ['required', 'integer', 'min:1'],
        ], [
            '*.item_uuid.required' => "L'identifiant de l'élément est obligatoire.",
            '*.item_uuid.uuid' => "L'identifiant de l'élément doit être un UUID valide.",
            '*.quantity_to_deliver.required' => "La quantité à livrer est obligatoire.",
            '*.quantity_to_deliver.integer' => "La quantité à livrer doit être un nombre entier.",
            '*.quantity_to_deliver.min' => "La quantité à livrer doit être au moins 1.",
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();

        try {
            $order = OrderMenuRestaurant::where('uuid', $uuid)->with(['items', 'items.menu'])->firstOrFail();

            $allDeliveryLogs = [];

            foreach ($validated as $pItem) {
                $itemUuid = $pItem['item_uuid'];
                $qtyToDeliver = (int) $pItem['quantity_to_deliver'];

                $item = $order->items->firstWhere('uuid', $itemUuid);

                if (!$item) {
                    $allDeliveryLogs[] = [
                        'item_uuid' => $itemUuid,
                        'error' => 'Menu non trouvé dans la commande'
                    ];
                    continue;
                }

                $totalOrdered = (int) $item->quantity ?? 1;
                $remainingQty = $item->quantity;

                if ($qtyToDeliver > $remainingQty) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => "Impossible de livrer {$qtyToDeliver} menus pour l'item, quantité restante : {$remainingQty}"
                    ], 422);
                }

                $this->updateItemStatusFromPreparation($item, $qtyToDeliver, $auth,$order,$date_or_action);

                $newDeliveredTotal = $item->quantity_delivered + $qtyToDeliver;
                $newRemaining = max(0, $item->quantity - $qtyToDeliver);
                $item->quantity_delivered = $newDeliveredTotal;
                $item->quantity_final_used += $qtyToDeliver;
                $item->quantity = $newRemaining;
                $item->save();
                $this->refreshItemForPartialStatusStatus($item, $auth);
                $item->refresh();

                $allDeliveryLogs[] = [
                    'item_uuid' => $item->uuid,
                    'item_name' => $item->menu->name,
                    'item_type' => 'menu',
                    'quantity_ordered' => $totalOrdered,
                    'quantity_delivered_total' => $item->quantity_delivered,
                    'quantity_remaining' => $item->quantity,
                    'quantity_to_deliver' => $qtyToDeliver,
                    'status_item' => $item->status,
                ];
            }

            $itemsStatus = collect($allDeliveryLogs)->pluck('status_item');

            if ($itemsStatus->isEmpty()) {
                $orderStatus = OrderMenuRestaurantItemStatus::NOT_DELIVERED->value;
                $allFinished = false;
            } else {
                $allFinished = $itemsStatus->every(
                    fn($status) =>
                        $status === OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value
                );
                $orderStatus = $allFinished
                    ? OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value
                    : OrderMenuRestaurantItemStatus::PARTIAL_COMPLETED->value;
            }

            $notificationStatus = $allFinished
                ? MenuOrderStatus::TOTAL_DELIVERED->value
                : MenuOrderStatus::PARTIAL_COMPLETED->value;

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                $notificationStatus,
                $allFinished
                    ? "La commande commande {$order->code} est déjà prête."
                    : "La commande {$order->code} est déjà prête partiellement.",
                $auth->id,
                'kitchen'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: $notificationStatus,
                message: $allFinished
                    ? "La commande commande {$order->code} est déjà prête."
                    : "La commande {$order->code} est déjà prête partiellement.",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $this->refreshOrderStatus($order);

            $order->update([
                'updated_by' => $auth->id,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'order_status' => $orderStatus,
                'delivery_log' => $allDeliveryLogs,
                'message' => 'Validation des menus effectuée avec succès!.'
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 422);
        }
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::validateDrinksForOrder
     * @code BAR
     * @permission_desc Mettre en prêt les boissons selectionnés d'une commande
     */
    public function validateDrinksForOrder(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            '*.item_uuid' => ['required', 'uuid'],
            '*.quantity_to_deliver' => ['required', 'integer', 'min:1'],
        ], [
            '*.item_uuid.required' => "L'identifiant de l'élément est obligatoire.",
            '*.item_uuid.uuid' => "L'identifiant de l'élément doit être un UUID valide.",
            '*.quantity_to_deliver.required' => "La quantité à livrer est obligatoire.",
            '*.quantity_to_deliver.integer' => "La quantité à livrer doit être un nombre entier.",
            '*.quantity_to_deliver.min' => "La quantité à livrer doit être au moins 1.",
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);
        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();

        try {

            $order = OrderMenuRestaurant::where('uuid', $uuid)
                ->with([
                    'drinks',
                    'drinks.drinkConfig',
                    'drinks.statuses'
                ])
                ->firstOrFail();

            $allDeliveryLogs = [];

            foreach ($validated as $pItem) {

                $itemUuid = $pItem['item_uuid'];
                $qtyToDeliver = (int) $pItem['quantity_to_deliver'];

                $item = $order->drinks->firstWhere('uuid', $itemUuid);

                if (!$item) {

                    $allDeliveryLogs[] = [
                        'item_uuid' => $itemUuid,
                        'error' => 'Boisson non trouvée dans la commande'
                    ];

                    continue;
                }

                $inPreparationQty = (int) $item->statuses
                    ->where('status', OrderMenuRestaurantItemStatus::IN_PREPARATION->value)
                    ->sum('quantity');

                if ($qtyToDeliver > $inPreparationQty) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => "Impossible de livrer {$qtyToDeliver} boissons. Quantité disponible en préparation : {$inPreparationQty}"
                    ], 422);
                }

                $this->updateDrinkStatusFromPreparation(
                    $item,
                    $qtyToDeliver,
                    $auth,
                    $order,
                    $date_or_action
                );

                $item->refresh();

                $newDeliveredTotal = (int) $item->quantity_delivered + $qtyToDeliver;

                $remaining = max(
                    0,
                    ((int) $item->quantity_exactly) - $newDeliveredTotal
                );

                $item->update([
                    'quantity_delivered' => $newDeliveredTotal,
                    'quantity_final_used' => (int) $item->quantity_final_used + $qtyToDeliver,
                    'quantity' => $remaining,
                    'updated_by' => $auth->id,
                ]);

                $this->refreshDrinkForPartialStatus($item, $auth);

                $item->refresh();

                $drinkName =
                    $item->drinkConfig?->drink_name
                    ?? 'Boisson supprimée';

                $allDeliveryLogs[] = [
                    'item_uuid' => $item->uuid,
                    'item_name' => $drinkName,
                    'item_type' => 'drink',
                    'quantity_ordered' => (int) $item->quantity_exactly,
                    'quantity_delivered_total' => (int) $item->quantity_delivered,
                    'quantity_remaining' => (int) $item->quantity,
                    'quantity_to_deliver' => $qtyToDeliver,
                    'status_item' => $item->status,
                ];
            }

            $itemsStatus = collect($allDeliveryLogs)->pluck('status_item');

            if ($itemsStatus->isEmpty()) {
                $orderStatus = OrderMenuRestaurantItemStatus::NOT_DELIVERED->value;
                $allFinished = false;
            } else {
                $allFinished = $itemsStatus->every(
                    fn($status) =>
                        $status === OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value
                );
                $orderStatus = $allFinished
                    ? OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value
                    : OrderMenuRestaurantItemStatus::PARTIAL_COMPLETED->value;
            }

            $notificationStatus = $allFinished
                ? MenuOrderStatus::TOTAL_DELIVERED->value
                : MenuOrderStatus::PARTIAL_COMPLETED->value;

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                $notificationStatus,
                $allFinished
                    ? "La commande commande {$order->code} est déjà prête."
                    : "La commande {$order->code} est déjà prête partiellement.",
                $auth->id,
                'bar'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: $notificationStatus,
                message: $allFinished
                    ? "La commande commande {$order->code} est déjà prête."
                    : "La commande {$order->code} est déjà prête partiellement.",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $this->refreshOrderStatus($order);

            $order->update([
                'updated_by' => $auth->id,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'order_status' => $orderStatus,
                'delivery_log' => $allDeliveryLogs,
                'message' => 'Validation des boissons effectuée avec succès!.'
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 422);
        }
    }

    private function updateItemStatusToFinalDelivery(OrderMenuRestaurantItem $item, int $qtyValidated, $auth,OrderMenuRestaurant $order,?\Carbon\Carbon $actionDate = null)
    {
        $effectiveDate = $actionDate ?? now();
        $sourceStatus = $item->statuses()->where('status', OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value)->first();

        if (!$sourceStatus || $sourceStatus->quantity <= 0) return;
        $qtyToProcess = min($qtyValidated, $sourceStatus->quantity);
        $sourceStatus->decrement('quantity', $qtyToProcess);
        $deliveredStatus = $item->statuses()->firstOrCreate(
            ['status' => OrderMenuRestaurantItemStatus::DELIVERED->value],
            [
                'quantity'             => 0,
                'quantity_accumulated' => 0,
                'created_by'           => $auth->id,
                'order_menu_restaurant_uuid' => $order->uuid
            ]
        );
        $deliveredStatus->increment('quantity', $qtyToProcess);
        $deliveredStatus->increment('quantity_accumulated', $qtyToProcess);
        $deliveredStatus->update(['updated_by' => $auth->id, 'order_menu_restaurant_uuid' => $order->uuid]);
        $item->update([
            'status'     => OrderMenuRestaurantItemStatus::DELIVERED->value,
            'updated_by' => $auth->id
        ]);
        StatisticsOrderStatusMenuRestaurant::updateOrCreate(
            [
                'order_menu_restaurant_item_uuid' => $item->uuid,
                'status' => OrderMenuRestaurantItemStatus::DELIVERED->value
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'quantity' => $deliveredStatus->quantity,
                'delivered_at' => $effectiveDate,
                'make_delivered_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );
    }

    private function updateDrinkStatusToFinalDelivery(OrderRestaurantDrink $drink, int $qtyValidated, $auth, OrderMenuRestaurant $order,?\Carbon\Carbon $actionDate = null) {
        $effectiveDate = $actionDate ?? now();
        $sourceStatus = $drink->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value)
            ->first();

        if (!$sourceStatus || $sourceStatus->quantity <= 0) return;
        $qtyToProcess = min($qtyValidated, $sourceStatus->quantity);
        $sourceStatus->decrement('quantity', $qtyToProcess);

        $deliveredStatus = $drink->statuses()->firstOrCreate(
            [
                'status' => OrderMenuRestaurantItemStatus::DELIVERED->value,
                'order_restaurant_drink_uuid' => $drink->uuid,
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );

        $deliveredStatus->increment('quantity', $qtyToProcess);
        $deliveredStatus->increment('quantity_accumulated', $qtyToProcess);

        $deliveredStatus->update([
            'updated_by' => $auth->id,
        ]);

        $drink->update([
            'status' => OrderMenuRestaurantItemStatus::DELIVERED->value,
            'updated_by' => $auth->id,
        ]);

        StatisticsOrderStatusDrink::updateOrCreate(
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'order_restaurant_drink_uuid' => $drink->uuid,
                'status' => OrderMenuRestaurantItemStatus::DELIVERED->value,
            ],
            [
                'product_uuid' => $drink->product_uuid,
                'quantity' => $deliveredStatus->quantity,
                'delivered_at' => $effectiveDate,
                'make_delivered_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );
    }


    private function rejectFromTotalDelivered(OrderMenuRestaurantItem $item, int $qtyToReject, $auth,OrderMenuRestaurant $order,?\Carbon\Carbon $actionDate = null)
    {
        $effectiveDate = $actionDate ?? now();
        $sourceStatus = $item->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value)
            ->first();

        if (!$sourceStatus || $sourceStatus->quantity <= 0) return;
        $qtyToProcess = min($qtyToReject, $sourceStatus->quantity);

        $sourceStatus->decrement('quantity', $qtyToProcess);
        $rejectedStatus = $item->statuses()->firstOrCreate(
            ['status' => OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value],
            [
                'quantity'             => 0,
                'quantity_accumulated' => 0,
                'created_by'           => $auth->id,
                'order_menu_restaurant_uuid' => $order->uuid
            ]
        );

        $rejectedStatus->increment('quantity', $qtyToProcess);
        $rejectedStatus->increment('quantity_accumulated', $qtyToProcess);
        $rejectedStatus->update(['updated_by' => $auth->id, 'order_menu_restaurant_uuid' => $order->uuid]);

        $item->update([
            'status'       => OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
            'rejected_by'  => $auth->id,
            'rejected_at'  => $effectiveDate,
            'updated_by'   => $auth->id
        ]);
        StatisticsOrderStatusMenuRestaurant::updateOrCreate(
            [
                'order_menu_restaurant_item_uuid' => $item->uuid,
                'status' => OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'quantity' => $rejectedStatus->quantity,
                'cancel_for_new_update_at' => $effectiveDate,
                'make_cancel_for_new_update_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );
    }

    private function rejectDrinkFromTotalDelivered(OrderRestaurantDrink $drink, int $qtyToReject, $auth, OrderMenuRestaurant $order,?\Carbon\Carbon $actionDate = null)
    {
        $effectiveDate = $actionDate ?? now();
        $source = $drink->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value)
            ->first();

        if (!$source || $source->quantity <= 0) return;

        $qty = min($qtyToReject, $source->quantity);

        $source->decrement('quantity', $qty);

        $rejected = $drink->statuses()->firstOrCreate(
            [
                'status' => OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'order_restaurant_drink_uuid' => $drink->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'created_by' => $auth->id,
            ]
        );

        $rejected->increment('quantity', $qty);
        $rejected->increment('quantity_accumulated', $qty);

        $rejected->update([
            'updated_by' => $auth->id,
            'rejected_by'  => $auth->id,
            'rejected_at'  => $effectiveDate,
        ]);

        StatisticsOrderStatusDrink::updateOrCreate(
            [
                'order_restaurant_drink_uuid' => $drink->uuid,
                'status' => OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => $rejected->quantity,
                'cancel_for_new_update_at' => $effectiveDate,
                'make_cancel_for_new_update_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );
    }

    private function rejectFromDelivered(OrderMenuRestaurantItem $item, int $qtyToReject, $auth, OrderMenuRestaurant $order,?\Carbon\Carbon $actionDate = null) {
        $effectiveDate = $actionDate ?? now();
        $sourceStatus = $item->statuses()->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)->first();
        if (!$sourceStatus || $sourceStatus->quantity <= 0) return;

        $qtyToProcess = min($qtyToReject, $sourceStatus->quantity);

        $sourceStatus->decrement('quantity', $qtyToProcess);

        if ($sourceStatus->fresh()->quantity <= 0) {
            $sourceStatus->update(['quantity_accumulated' => 0]);
        }

        $rejectedStatus = $item->statuses()->firstOrCreate(
            ['status' => OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value],
            [
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'created_by' => $auth->id,
                'order_menu_restaurant_uuid' => $order->uuid
            ]
        );

        $rejectedStatus->update([
            'quantity' => $rejectedStatus->quantity + $qtyToProcess,
            'updated_by' => $auth->id,
        ]);

        $item->update([
            'status' => OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value,
            'rejected_by' => $auth->id,
            'rejected_at' => $effectiveDate,
            'updated_by' => $auth->id
        ]);
        StatisticsOrderStatusMenuRestaurant::updateOrCreate(
            [
                'order_menu_restaurant_item_uuid' => $item->uuid,
                'status' => OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'quantity' => $rejectedStatus->quantity,
                'rejected_after_validation_at' => $effectiveDate,
                'rejected_after_validation_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );
    }

    private function rejectDrinkFromDelivered(OrderRestaurantDrink $drink, int $qtyToReject, $auth, OrderMenuRestaurant $order,?\Carbon\Carbon $actionDate = null) {
        $effectiveDate = $actionDate ?? now();
        $sourceStatus = $drink->statuses()->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)->first();

        if (!$sourceStatus || $sourceStatus->quantity <= 0) return;

        $qtyToProcess = min($qtyToReject, $sourceStatus->quantity);

        $sourceStatus->decrement('quantity', $qtyToProcess);
        if ($sourceStatus->fresh()->quantity <= 0) {
            $sourceStatus->update(['quantity_accumulated' => 0]);
        }

        $rejectedStatus = $drink->statuses()->firstOrCreate(
            [
                'status' => OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value,
                'order_restaurant_drink_uuid' => $drink->uuid
            ],
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'product_uuid' => $drink->product_uuid,
                'quantity' => 0,
                'quantity_accumulated' => 0,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );

        $rejectedStatus->update([
            'quantity' => $rejectedStatus->quantity + $qtyToProcess,
            'updated_by' => $auth->id,
        ]);

        $drink->update([
            'status' => OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value,
            'is_rejected' => true,
            'rejected_by' => $auth->id,
            'rejected_at' => $effectiveDate,
            'updated_by' => $auth->id
        ]);

        StatisticsOrderStatusDrink::updateOrCreate(
            [
                'order_menu_restaurant_uuid' => $order->uuid,
                'order_restaurant_drink_uuid' => $drink->uuid,
                'status' => OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value
            ],
            [
                'product_uuid' => $drink->product_uuid,
                'quantity' => $rejectedStatus->quantity,
                'rejected_after_validation_at' => $effectiveDate,
                'rejected_after_validation_by' => $auth->id,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
            ]
        );
    }

    private function refreshItemStatus(OrderMenuRestaurantItem $item, $auth)
    {
        $item->refresh();

        $deliveredQty = (int) $item->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
            ->whereNull('deleted_at')
            ->sum('quantity');

        $requiredQty = (int) $item->quantity_exactly;

        if ($deliveredQty === $requiredQty && $requiredQty > 0) {
            $item->status = OrderMenuRestaurantItemStatus::DELIVERED->value;

        } elseif ($deliveredQty > 0) {

            $item->status = OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value;
        }

        $item->updated_by = $auth->id;
        $item->save();
    }
    private function refreshItemForPartialStatusStatus(OrderMenuRestaurantItem $item, $auth)
    {
        $item->refresh();
        $deliveredQty = (int) $item->statuses()->where('status', OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value)
            ->whereNull('deleted_at')
            ->sum('quantity');
        $requiredQty = (int) $item->quantity_exactly;
        if ($deliveredQty === $requiredQty && $requiredQty > 0) {
            $item->status = OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value;
        } elseif ($deliveredQty > 0) {
            $item->status = OrderMenuRestaurantItemStatus::PARTIAL_COMPLETED->value;
        }
        $item->updated_by = $auth->id;
        $item->save();
    }
    private function refreshDrinkForPartialStatus(OrderRestaurantDrink $drink, $auth)
    {
        $drink->refresh();

        $deliveredQty = (int) $drink->statuses()->where('status', OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value)
            ->whereNull('deleted_at')->sum('quantity');

        $requiredQty = (int) $drink->quantity_exactly;
        if ($deliveredQty === $requiredQty && $requiredQty > 0) {
            $drink->status = OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value;
        } elseif ($deliveredQty > 0) {
            $drink->status = OrderMenuRestaurantItemStatus::PARTIAL_COMPLETED->value;
        }
        $drink->updated_by = $auth->id;
        $drink->save();
    }

    private function refreshDrinkStatus(OrderRestaurantDrink $drink, $auth)
    {
        $drink->refresh();

        $deliveredQty = (int) $drink->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
            ->whereNull('deleted_at')
            ->sum('quantity');

        $requiredQty = (int) $drink->quantity_exactly;

        if ($deliveredQty === $requiredQty && $requiredQty > 0) {
            $drink->status = OrderMenuRestaurantItemStatus::DELIVERED->value;
        } elseif ($deliveredQty > 0) {
            $drink->status = OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value;
        }
        $drink->updated_by = $auth->id;
        $drink->save();
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::validateAndDeductStockMenus
     * @code RESTAURANT
     * @permission_desc Mettre en servie les menus sélectionnés d'une commande
     */
    public function validateAndDeductStockMenus(Request $request ,string $orderUuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'items' => 'required|array',
            'items.*.item_uuid' => 'required|uuid|exists:orders_menu_restaurant_items,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);
        $sentDate = $request->query('date');

        $now = now();
        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();
        try {
            $order = OrderMenuRestaurant::where('uuid', $orderUuid)
                ->with(['items.virtuals', 'items.statuses', 'items.menu'])
                ->firstOrFail();

            $stockLogs = [];

            foreach ($validated['items'] as $pItem) {
                $item = $order->items->firstWhere('uuid', $pItem['item_uuid']);
                if (!$item) continue;

                $qtyToDeliver = (int) $pItem['quantity_to_deliver'];

                $this->updateItemStatusToFinalDelivery($item, $qtyToDeliver, $auth,$order,$date_or_action);

                $this->refreshItemStatus($item, $auth);
            }

            $allDelivered = collect($order->items)->every(
                fn ($i) => $i->status === OrderMenuRestaurantItemStatus::DELIVERED->value
            );
            $hasPartial = collect($order->items)->contains(
                fn ($i) => $i->status === OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value
            );

            if ($allDelivered) {
                $notificationStatus = MenuOrderStatus::DELIVERED->value;
                $message = "Les menus de la commande {$order->code} ont été servis avec succès.";
            } elseif ($hasPartial) {
                $notificationStatus = MenuOrderStatus::PARTIAL_DELIVERED->value;
                $message = "Les menus de la commande {$order->code} ont été servis partiellement.";
            } else {
                $notificationStatus = MenuOrderStatus::TRANSFERRED->value;
                $message = "Les menus de la commande {$order->code} sont en cours de préparation.";
            }
            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                $notificationStatus,
                $message,
                $auth->id,
                'kitchen'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: $notificationStatus,
                message: $message,
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $this->refreshOrderStatus($order);
            $order->update(['updated_by' => $auth->id]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Validation effectuée avec succès !',
                'order_status' => $order->status,
                'logs' => $stockLogs
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur : ' . $e->getMessage()
            ], 422);
        }
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::validateAndDeductStockDrinks
     * @code BAR
     * @permission_desc Mettre en servie les boissons d'une commande marqué prête
     */
    public function validateAndDeductStockDrinks(Request $request, string $orderUuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'items' => 'required|array|min:1',
            'items.*.item_uuid' => 'required|uuid|exists:order_restaurannts_drinks,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);
        $sentDate = $request->query('date');

        $now = now();
        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();

        try {
            $order = OrderMenuRestaurant::where('uuid', $orderUuid)->with(['drinks'])->firstOrFail();

            $stockLogs = [];
            $items = collect($validated['items']);

            foreach ($items as $itemData) {

                $drink = $order->drinks->firstWhere('uuid', $itemData['item_uuid']);

                if (!$drink) continue;

                $toDeduct = (int) $itemData['quantity_to_deliver'];

                if ($toDeduct <= 0) continue;

                $this->updateDrinkStatusToFinalDelivery($drink, $toDeduct, $auth, $order,$date_or_action);

                $this->refreshDrinkStatus($drink, $auth);
            }

            $this->refreshOrderStatus($order);

            $allDelivered = collect($order->drinks)->every(
                fn ($d) => $d->status === OrderMenuRestaurantItemStatus::DELIVERED->value
            );

            $hasPartial = collect($order->drinks)->contains(
                fn ($d) => $d->status === OrderMenuRestaurantItemStatus::PARTIAL_DELIVERED->value
            );

            if ($allDelivered) {
                $notificationStatus = MenuOrderStatus::DELIVERED->value;
                $message = "Les boissons de la commande {$order->code} ont été servies avec succès.";
            } elseif ($hasPartial) {
                $notificationStatus = MenuOrderStatus::PARTIAL_DELIVERED->value;
                $message = "Les boissons de la commande {$order->code} ont été servies partiellement.";
            } else {
                $notificationStatus = MenuOrderStatus::TRANSFERRED->value;
                $message = "Les boissons de la commande {$order->code} sont en cours de transfert.";
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                $notificationStatus,
                $message,
                $auth->id,
                'bar'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: $notificationStatus,
                message: $message,
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $order->update([
                'updated_by' => $auth->id,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Validation effectuée avec succès.',
                'order_status' => $order->status,
                'logs' => $stockLogs
            ]);

        } catch (\Throwable $e) {

            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la validation des boissons : ' . $e->getMessage()
            ], 422);
        }
    }



    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::cancelMenuValidation
     * @code RESTAURANT
     * @permission_desc Rejetter un menu marqué prêt d'une commande
     */
    public function cancelMenuValidation(Request $request, string $orderUuid)
    {
        $auth = auth()->user();
        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'items' => 'required|array',
            'items.*.item_uuid' => 'required|exists:orders_menu_restaurant_items,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
            'items.*.reason' => 'required|string|max:255',
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);
        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();
        try {
            $order = OrderMenuRestaurant::where('uuid', $orderUuid)
                ->with(['items.virtuals', 'items.statuses'])
                ->firstOrFail();

            $restorationLogs = [];
            $selectedItems = collect($request->items)->keyBy('item_uuid');

            foreach ($order->items as $item) {
                if (!isset($selectedItems[$item->uuid])) continue;

                $data = $selectedItems[$item->uuid];
                $reason = $data['reason'];
                $qtyToCancel = (int) $data['quantity_to_deliver'];

                $this->rejectFromTotalDelivered($item, $qtyToCancel, $auth,$order,$date_or_action);

                $actuallyDelivered = (int) $item->quantity_delivered;
                $restoreAmount = min($qtyToCancel, $actuallyDelivered);

                if ($restoreAmount > 0) {
                    $item->quantity_delivered -= $restoreAmount;
                    $item->quantity_final_used -= $restoreAmount;
                    $item->quantity += $restoreAmount;
                }

                $item->status = OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value;
                $item->updated_by = $auth->id;
                $item->is_reason_of_cancel_for_new_update = true;
                $item->cancel_for_new_update_at = $date_or_action;
                $item->reason_of_cancel_for_new_update = $reason;
                $item->cancel_for_new_update_by = $auth->id;
                $item->save();
            }

            $order->update([
                'status' => MenuOrderStatus::REJECTED_FOR_NEW_UPDATE->value,
                'updated_by' => $auth->id,
            ]);
            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::REJECTED_FOR_NEW_UPDATE->value,
                "La commande {$order->code} est de nouveau au statut : " . MenuOrderStatus::safeLabel($order->status) . ".",
                $auth->id,
                'kitchen'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: MenuOrderStatus::REJECTED_FOR_NEW_UPDATE->value,
                message: "La commande {$order->code} est de nouveau au statut : " . MenuOrderStatus::safeLabel($order->status) . ".",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );


            $this->refreshOrderStatus($order);
            DB::commit();

            return response()->json(['success' => true, 'message' => 'Rejet du prêt réussie avec succès', 'logs' => $restorationLogs]);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }



    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::cancelMenuValidationAfterValidation
     * @code RESTAURANT
     * @permission_desc Rejetter des menus déjà servis d'une commande
     */
    public function cancelMenuValidationAfterValidation(Request $request, string $orderUuid)
    {
        $auth = auth()->user();
        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'items' => 'required|array',
            'items.*.item_uuid' => 'required|exists:orders_menu_restaurant_items,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
            'items.*.reason' => 'required|string|max:255',
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);
        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();
        try {
            $order = OrderMenuRestaurant::where('uuid', $orderUuid)
                ->with(['items.virtuals', 'items.statuses'])
                ->firstOrFail();

            $restorationLogs = [];
            $selectedItems = collect($validated['items'])->keyBy('item_uuid');

            foreach ($order->items as $item) {
                if (!isset($selectedItems[$item->uuid])) continue;

                $data = $selectedItems[$item->uuid];
                $reason = $data['reason'];
                $qtyToCancel = (int) $data['quantity_to_deliver'];

                $this->rejectFromDelivered($item, $qtyToCancel, $auth,$order,$date_or_action);

                $actuallyDelivered = (int) $item->quantity_final_used;
                $restoreAmount = min($qtyToCancel, $actuallyDelivered);

                if ($restoreAmount > 0) {
                    $item->quantity_delivered = 0;
                    $item->quantity_final_used -= $restoreAmount;
                    $item->quantity = $item->quantity + $restoreAmount;
                }

                $item->status = OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value;
                $item->updated_by = $auth->id;
                $item->rejected_after_validation_by = $auth->id;
                $item->rejected_after_validation_at = $date_or_action;
                $item->reason_of_rejected_after_validation = $reason;
                $item->is_reason_of_rejected_after_validation = true;
                $item->save();
            }

            $order->update([
                'status' => MenuOrderStatus::REJECTED_AFTER_VALIDATION->value,
                'updated_by' => $auth->id,
            ]);

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::REJECTED_AFTER_VALIDATION->value,
                "La commande {$order->code} est de nouveau au statut : " . MenuOrderStatus::safeLabel($order->status) . ".",
                $auth->id,
                'kitchen'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: MenuOrderStatus::REJECTED_AFTER_VALIDATION->value,
                message: "La commande {$order->code} est de nouveau au statut : " . MenuOrderStatus::safeLabel($order->status) . ".",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );


            $this->refreshOrderStatus($order);
            DB::commit();

            return response()->json(['success' => true, 'message' => 'Rejet du prêt réussie avec succès', 'logs' => $restorationLogs]);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::cancelDrinkValidationAfterValidation
     * @code BAR
     * @permission_desc Rejetter les boissons d'une commande déjà servie(s)
     */
    public function cancelDrinkValidationAfterValidation(Request $request, string $orderUuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'items' => 'required|array',
            'items.*.item_uuid' => 'required|exists:order_restaurannts_drinks,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
            'items.*.reason' => 'required|string|max:255',
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);
        $sentDate = $request->query('date');

        $now = now();
        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();

        try {
            $order = OrderMenuRestaurant::where('uuid', $orderUuid)
                ->with(['drinks.virtuals', 'drinks.statuses', 'drinks.product'])
                ->firstOrFail();

            $restorationLogs = [];
            $selectedItems = collect($validated['items'])->keyBy('item_uuid');

            foreach ($order->drinks as $drink) {

                if (!isset($selectedItems[$drink->uuid])) continue;

                $data = $selectedItems[$drink->uuid];
                $reason = $data['reason'];
                $qtyToCancel = (int) $data['quantity_to_deliver'];

                $this->rejectDrinkFromDelivered($drink, $qtyToCancel, $auth, $order,$date_or_action);

                $actuallyDelivered = (int) $drink->quantity_final_used;
                $restoreAmount = min($qtyToCancel, $actuallyDelivered);

                if ($restoreAmount > 0) {
                    $drink->quantity_delivered = 0;
                    $drink->quantity_final_used -= $restoreAmount;
                    $drink->quantity += $restoreAmount;
                }

                $drink->status = OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value;
                $drink->updated_by = $auth->id;
                $drink->rejected_after_validation_by = $auth->id;
                $drink->rejected_after_validation_at = $date_or_action;
                $drink->reason_of_rejected_after_validation = $reason;
                $drink->is_reason_of_rejected_after_validation = true;
                $drink->save();
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::REJECTED_AFTER_VALIDATION->value,
                "La commande {$order->code} est de nouveau au statut : " . MenuOrderStatus::safeLabel($order->status) . ".",
                $auth->id,
                'bar'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: MenuOrderStatus::REJECTED_AFTER_VALIDATION->value,
                message: "La commande {$order->code} est de nouveau au statut : " . MenuOrderStatus::safeLabel($order->status) . ".",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $order->update([
                'status' => MenuOrderStatus::REJECTED_AFTER_VALIDATION->value,
                'updated_by' => $auth->id,
            ]);

            $this->refreshOrderStatus($order);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Annulation des boissons après validation effectuée avec succès',
                'logs' => $restorationLogs
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 422);
        }
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::cancelDrinkValidation
     * @code BAR
     * @permission_desc Rejetter des boissons marquées comme prêtes d'une commande
     */
    public function cancelDrinkValidation(Request $request, string $orderUuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'items' => 'required|array',
            'items.*.item_uuid' => 'required|exists:order_restaurannts_drinks,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
            'items.*.reason' => 'required|string|max:255',
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);
        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        DB::beginTransaction();

        try {
            $order = OrderMenuRestaurant::where('uuid', $orderUuid)
                ->with(['drinks.virtuals', 'drinks.statuses', 'drinks.product'])
                ->firstOrFail();

            $logs = [];
            $selected = collect($validated['items'])->keyBy('item_uuid');

            foreach ($order->drinks as $drink) {

                if (!isset($selected[$drink->uuid])) continue;

                $data = $selected[$drink->uuid];
                $reason = $data['reason'];
                $qtyToCancel = (int) $data['quantity_to_deliver'];

                $this->rejectDrinkFromTotalDelivered($drink, $qtyToCancel, $auth, $order,$date_or_action);

                $actuallyDelivered = (int) $drink->quantity_final_used;
                $restoreAmount = min($qtyToCancel, $actuallyDelivered);

                if ($restoreAmount > 0) {
                    $drink->quantity_delivered = 0;
                    $drink->quantity_final_used -= $restoreAmount;
                    $drink->quantity += $restoreAmount;
                }

                $drink->status = OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value;
                $drink->updated_by = $auth->id;
                $drink->is_reason_of_cancel_for_new_update = true;
                $drink->cancel_for_new_update_at = $date_or_action;
                $drink->reason_of_cancel_for_new_update = $reason;
                $drink->cancel_for_new_update_by = $auth->id;
                $drink->save();
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::REJECTED_FOR_NEW_UPDATE->value,
                "La commande {$order->code} est de nouveau au statut : " . MenuOrderStatus::safeLabel($order->status) . ".",
                $auth->id,
                'bar'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: MenuOrderStatus::REJECTED_FOR_NEW_UPDATE->value,
                message: "La commande {$order->code} est de nouveau au statut : " . MenuOrderStatus::safeLabel($order->status) . ".",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $order->update([
                'status' => MenuOrderStatus::REJECTED_FOR_NEW_UPDATE->value,
                'updated_by' => $auth->id,
            ]);

            $this->refreshOrderStatus($order);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Annulation après validation des boissons réussie.',
                'logs' => $logs
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 422);
        }
    }

    /**
     * Détermine si un article (menu ou boisson) ne bloque plus le passage
     * de la commande globale au statut « Servi ».
     *
     * @param  mixed  $item  Ligne de commande (item ou drink)
     */
    private function isLineEffectivelyDelivered($line): bool
    {
        $requiredQty = (int) ($line->quantity_exactly ?? 0);
        if ($line->status === OrderMenuRestaurantItemStatus::DEFECTIVE->value && $requiredQty <= 0) {
            return true;
        }
        if ($requiredQty <= 0) {
            return true;
        }

        return $this->deliveredQty($line) >= $requiredQty;
    }

    private function deliveredQty($line): int
    {
        if ($line->relationLoaded('statuses')) {
            return (int) $line->statuses
                ->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
                ->whereNull('deleted_at')
                ->sum('quantity');
        }

        return (int) $line->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
            ->whereNull('deleted_at')
            ->sum('quantity');
    }
    /**
     * Rafraîchit le statut global d'une commande.
     * @param string $type Type d'items à considérer ('menu' ou 'drink')
     */
    private function checkIfAllOrderIsDelivered($allItems): string
    {
        if ($allItems->isEmpty()) {
            return MenuOrderStatus::TRANSFERRED->value;
        }

        $isAllDone = $allItems->every(function ($item) {
            $deliveredQty = (int) $item->statuses()
                ->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
                ->whereNull('deleted_at')
                ->sum('quantity');

            return $deliveredQty >= (int) $item->quantity_exactly && (int) $item->quantity_exactly > 0;
        });

        return $isAllDone
            ? MenuOrderStatus::DELIVERED->value
            : MenuOrderStatus::PARTIAL_DELIVERED->value;
    }

    private function checkIfAllOrderIsReady($allItems): string
    {
        if ($allItems->isEmpty()) {
            return MenuOrderStatus::TRANSFERRED->value;
        }
        $isAllDone = $allItems->every(function ($item) {
            $deliveredQty = (int) $item->statuses()
                ->where('status', OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value)
                ->whereNull('deleted_at')
                ->sum('quantity');
            return $deliveredQty >= (int) $item->quantity_exactly && (int) $item->quantity_exactly > 0;
        });
        return $isAllDone
            ? MenuOrderStatus::TOTAL_DELIVERED->value
            : MenuOrderStatus::PARTIAL_COMPLETED->value;
    }

    private function refreshOrderStatus(OrderMenuRestaurant $order): void
    {
        $order->load(['items.statuses', 'drinks.statuses']);
        $allItems = $order->items->toBase()->concat($order->drinks);

        if ($allItems->isEmpty()) {
            return;
        }

        $deliveredQty = fn ($item) => (int) $item->statuses()
            ->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)
            ->whereNull('deleted_at')
            ->sum('quantity');

        $isEmptyDefective = fn ($item) =>
            $item->status === OrderMenuRestaurantItemStatus::DEFECTIVE->value
            && (int) $item->quantity_exactly === 0;

        $hasEmptyDefective = $allItems->contains($isEmptyDefective);
        $remainingItems = $hasEmptyDefective
            ? $allItems->reject($isEmptyDefective)->values()
            : $allItems->values();

        // Exception : si tous les articles sont des défectueux à quantité 0, on garde $allItems
        $scopeItems = $remainingItems->isNotEmpty() ? $remainingItems : $allItems;

        if ($hasEmptyDefective && $remainingItems->isNotEmpty()) {
            $allRemainingDelivered = $remainingItems->every(
                fn ($item) => (int) $item->quantity_exactly > 0
                    && $deliveredQty($item) >= (int) $item->quantity_exactly
            );

            if ($allRemainingDelivered) {
                $order->status = MenuOrderStatus::DELIVERED->value;
                $order->save();
                return;
            }

            if ($remainingItems->contains(fn ($item) => $deliveredQty($item) > 0)) {
                $order->status = MenuOrderStatus::PARTIAL_DELIVERED->value;
                $order->save();
                return;
            }

            $allRemainingReady = $remainingItems->every(
                fn ($item) => $item->status === OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value
            );

            if ($allRemainingReady) {
                $order->status = $this->checkIfAllOrderIsReady($remainingItems);
                $order->save();
                return;
            }
        }

        $allDelivered = $scopeItems->every(
            fn ($item) => (int) $item->quantity_exactly > 0
                && $deliveredQty($item) === (int) $item->quantity_exactly
        );

        if ($allDelivered) {
            $order->status = MenuOrderStatus::DELIVERED->value;
            $order->save();
            return;
        }

        $anyDelivered = $scopeItems->contains(fn ($item) => $deliveredQty($item) > 0);

        if ($anyDelivered) {
            $order->status = MenuOrderStatus::PARTIAL_DELIVERED->value;
            $order->save();
            return;
        }

        // Exception : si le dernier item modifié est un défectueux vide alors qu'il reste des items actifs
        $lastItem = ($hasEmptyDefective && $remainingItems->isNotEmpty()
            ? $remainingItems
            : $allItems
        )->sortByDesc('updated_at')->first();

        if ($lastItem) {
            $order->status = match ($lastItem->status) {
                OrderMenuRestaurantItemStatus::REJECTED->value => MenuOrderStatus::REJECTED->value,
                OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value => MenuOrderStatus::REJECTED_AFTER_VALIDATION->value,
                OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value => MenuOrderStatus::REJECTED_FOR_NEW_UPDATE->value,
                OrderMenuRestaurantItemStatus::IN_PREPARATION->value => MenuOrderStatus::IN_PREPARATION->value,
                OrderMenuRestaurantItemStatus::TRANSFERRED->value => MenuOrderStatus::TRANSFERRED->value,
                OrderMenuRestaurantItemStatus::DEFECTIVE->value => MenuOrderStatus::DEFECTIVE->value,
                OrderMenuRestaurantItemStatus::PARTIAL_COMPLETED->value => MenuOrderStatus::PARTIAL_COMPLETED->value,
                OrderMenuRestaurantItemStatus::TOTAL_DELIVERED->value => $this->checkIfAllOrderIsReady($scopeItems),
                OrderMenuRestaurantItemStatus::DELIVERED->value => $this->checkIfAllOrderIsDelivered($scopeItems),
                default => $order->status,
            };
        }

        $order->save();
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::markItemsDefective
     * @code RESTAURANT
     * @permission_desc Mettre en défectueux les menus sélectionnées d'une commande
     */
    public function markItemsDefective(Request $request, string $uuid)
    {
        $auth = auth()->user();
        $priorityStatuses = [
            OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value,
            OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
            OrderMenuRestaurantItemStatus::IN_PREPARATION->value,
        ];

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'items' => 'required|array|min:1',
            'items.*.uuid' => 'required|uuid|exists:orders_menu_restaurant_items,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
            'items.*.reason' => 'nullable|string|max:255',
        ])->validate();

        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        $order = OrderMenuRestaurant::where('uuid', $uuid)->with('items')->firstOrFail();

        return DB::transaction(function () use ($validated, $auth, $order, $priorityStatuses,$date_or_action) {

            foreach ($validated['items'] as $data) {

                $item = OrderMenuRestaurantItem::where('uuid', $data['uuid'])->with('statuses')->first();

                if (!$item) continue;

                $lastStatus = $item->status;

                if ($lastStatus) {
                   LastStatusItemsMenusRestaurant::updateOrCreate(
                        [
                            'order_menu_restaurant_item_uuid' => $item->uuid,
                        ],
                        [
                            'order_menu_restaurant_uuid' => $order->uuid,
                            'type' => 'menu',
                            'last_status' => $lastStatus,
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                        ]
                    );
                }

                $qtyToDefect = (int) $data['quantity_to_deliver'];

                $availableQty = $item->statuses()
                    ->whereIn('status', $priorityStatuses)
                    ->sum('quantity');

                if ($qtyToDefect > $availableQty) {
                    throw new \Exception("Quantité insuffisante pour {$item->uuid}");
                }

                $remaining = $qtyToDefect;

                foreach ($priorityStatuses as $status) {

                    if ($remaining <= 0) break;

                    $row = $item->statuses()->where('status', $status)->first();

                    if (!$row || $row->quantity <= 0) continue;
                    $take = min($remaining, $row->quantity);
                    $row->quantity -= $take;
                    $row->save();

                    $defective = $item->statuses()->firstOrCreate(
                        [
                            'status' => OrderMenuRestaurantItemStatus::DEFECTIVE->value,
                        ],
                        [
                            'order_menu_restaurant_item_uuid' => $item->uuid,
                            'order_menu_restaurant_uuid' => $order->uuid,
                            'quantity' => 0,
                            'quantity_exactly' => 0,
                            'quantity_accumulated' => 0,
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                        ]
                    );

                    $defective->quantity += $take;
                    $defective->updated_by = $auth->id;
                    $defective->save();

                    $deletedItem = new \App\Models\OrderMenuRestaurantDefectiveItem([
                        'order_menu_restaurant_item_uuid' => $item->uuid,
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'status' => $status,
                        'quantity' => $take,
                        'reason' => $data['reason'] ?? null,
                        'type' => 'menu',
                        'created_by' => $auth->id,
                        'created_at' => $date_or_action,
                        'updated_at' => $date_or_action,
                    ]);
                    $deletedItem->timestamps = false;
                    $deletedItem->save();
                    $item->quantity_in_defective = ((int) ($item->quantity_in_defective ?? 0)) + $take;
                    $remaining -= $take;
                }
                StatisticsOrderStatusMenuRestaurant::updateOrCreate(
                    [
                        'order_menu_restaurant_item_uuid' => $item->uuid,
                        'status' => OrderMenuRestaurantItemStatus::DEFECTIVE->value,
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'quantity' => $defectiveStatusRow?->quantity ?? $qtyToDefect,
                        'make_defectve_at' => $date_or_action,
                        'make_defective_by' => $auth->id,
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                    ]
                );

                $compositions = MenuOrderItem::where('menus_restaurant_uuid', $item->menus_restaurant_uuid)->get();
                foreach ($compositions as $comp) {
                    $qtyToSave = $qtyToDefect * $comp->quantity_used;
                    $virtual = VirtualOrderMenuRestaurant::firstOrCreate(
                        [
                            'item_uuid' => $item->uuid,
                            'orders_menu_restaurant_uuid' => $order->uuid,
                            'product_uuid' => $comp->product_uuid,
                        ],
                        [
                            'quantity_in_defective' => 0,
                            'item_type' => 'menu',
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                        ]
                    );
                    $virtual->increment('quantity_in_defective', $qtyToSave);
                    $virtual->increment('quantity_to_remove', $qtyToDefect);
                }


                if ($item->complements && $item->complements->count() > 0) {
                    foreach ($item->complements as $orderComplement) {

                        $complementUuid = $orderComplement->configuration_complement_uuid;
                        $compRecords = \App\Models\ComplementComposition::with('items')
                            ->where('commplements_restaurant_uuid', $complementUuid)
                            ->get();

                        foreach ($compRecords as $composition) {
                            foreach ($composition->items as $compItem) {
                                $totalComplementDefectiveUsed = $qtyToDefect * $compItem->quantity_used;
                                $virtualComplement = ComplementVirtualTemp::firstOrCreate(
                                    [
                                        'order_menu_restaurant_uuid' => $order->uuid,
                                        'menu_uuid'                  => $item->menus_restaurant_uuid,
                                        'complement_uuid'            => $complementUuid,
                                        'product_uuid'               => $compItem->product_uuid,
                                        'reservation_uuid'           => $order->reservation_uuid,
                                        'type'                       => 'initial',
                                    ],
                                    [
                                        'cart_line_uuid'        => $orderComplement->cart_line_uuid ?? (string) \Illuminate\Support\Str::uuid(),
                                        'status'                => 'pending',
                                        'quantity'              => 0,
                                        'menu_quantity'         => $item->quantity_exactly,
                                        'quantity_used'         => 0,
                                        'quantity_in_defective' => 0,
                                        'created_by'            => $auth->id,
                                        'updated_by'            => $auth->id,
                                        'last_activity_at'      => now(),
                                    ]
                                );

                                $virtualComplement->increment('quantity_in_defective', $totalComplementDefectiveUsed);
                            }
                        }
                    }
                }

                $item->update([
                    'quantity_in_defective' => (int) ($item->quantity_in_defective ?? 0),
                    'status' => OrderMenuRestaurantItemStatus::DEFECTIVE->value,
                    'updated_by' => $auth->id,
                    'is_defective' => true,
                    'reason_of_defective' => $data['reason'] ?? null,
                    'defective_by' => $auth->id,
                    'defective_at' => $date_or_action,
                ]);
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::DEFECTIVE->value,
                "Commande {$order->code} marquée comme défectueuse en cuisine. Action requise",
                $auth->id,
                'kitchen'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: MenuOrderStatus::DEFECTIVE->value,
                message: "Commande {$order->code} marquée comme défectueuse en cuisine. Action requise",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $this->refreshOrderStatus($order->fresh());
            $order->update([
                'updated_by' => $auth->id,
                'defective_by' => auth()->id(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Items marqués comme défectueux avec priorité.'
            ]);
        });
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::restoreDefectiveItems
     * @code RESTAURANT
     * @permission_desc Restaurer des menus en défectueux  d'une commande
     */
    public function restoreDefectiveItems(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'items' => 'required|array|min:1',
            'items.*.uuid' => 'required|uuid|exists:orders_menu_restaurant_items,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
            'items.*.reason' => 'nullable|string|max:255',
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $order = OrderMenuRestaurant::where('uuid', $uuid)->first();

        if (!$order) {
            return response()->json([
                'status' => 'success',
                'message' => 'Opération enregistrée avec succès.'
            ]);
        }

        $sentDate = $request->query('date');

        $now = now();
        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        return DB::transaction(function () use ($validated, $auth, $order,$date_or_action) {

            foreach ($validated['items'] as $data) {

                $item = OrderMenuRestaurantItem::where('uuid', $data['uuid'])->with('statuses')->first();

                if (!$item) continue;

                $qtyToRestore = (int) $data['quantity_to_deliver'];
                $reason = $data['reason'] ?? null;

                $defectiveRow = $item->statuses()->where('status', OrderMenuRestaurantItemStatus::DEFECTIVE->value)->first();

                if (!$defectiveRow || $qtyToRestore > $defectiveRow->quantity) {
                    throw new \Exception("Quantité DEFECTIVE insuffisante pour {$item->uuid}");
                }

                $defectHistories = OrderMenuRestaurantDefectiveItem::where('order_menu_restaurant_item_uuid', $item->uuid)
                    ->orderByDesc('created_at')
                    ->get();

                $remaining = $qtyToRestore;

                foreach ($defectHistories as $history) {

                    if ($remaining <= 0) break;

                    $available = (int) $history->quantity;
                    if ($available <= 0) continue;

                    $take = min($remaining, $available);

                    $statusRow = $item->statuses()->firstOrCreate(
                        ['status' => $history->status],
                        [
                            'quantity' => 0,
                            'quantity_exactly' => 0,
                            'quantity_accumulated' => 0,
                            'created_by' => $auth->id,
                            'order_menu_restaurant_uuid' => $order->uuid,
                        ]
                    );

                    $statusRow->increment('quantity', $take);
                    $statusRow->update([
                        'updated_by' => $auth->id,
                    ]);

                    $defectiveRow->decrement('quantity', $take);
                    $currentDefectiveQty = (int) ($item->quantity_in_defective ?? 0);
                    $item->quantity_in_defective = max(0, $currentDefectiveQty - $take);
                    $item->save();

                    OrderMenuRestaurantDefectiveItem::create([
                        'order_menu_restaurant_item_uuid' => $item->uuid,
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'status' => 'restore_'.$history->status,
                        'quantity' => $take,
                        'reason' => $reason,
                        'type' => 'menu',
                        'created_by' => $auth->id,
                        'is_deleted' => false,
                    ]);

                    $history->quantity -= $take;

                    if ($history->quantity <= 0) {
                        $history->delete();
                    } else {
                        $history->save();
                    }
                    $remaining -= $take;
                }

                if ($defectiveRow->fresh()->quantity <= 0) {
                    $defectiveRow->update(['quantity_accumulated' => 0]);
                }
                $compositions = MenuOrderItem::where('menus_restaurant_uuid', $item->menus_restaurant_uuid)->get();

                foreach ($compositions as $comp) {

                    $qtyToRestoreStock = $qtyToRestore * $comp->quantity_used;

                    $virtual = VirtualOrderMenuRestaurant::firstOrCreate(
                        [
                            'item_uuid' => $item->uuid,
                            'orders_menu_restaurant_uuid' => $order->uuid,
                            'product_uuid' => $comp->product_uuid,
                        ],
                        [
                            'quantity_in_defective' => 0,
                            'item_type' => 'menu',
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                        ]
                    );

                    $virtual->decrement('quantity_in_defective', $qtyToRestoreStock);
                    if ($virtual->fresh()->quantity_in_defective < 0) {
                        $virtual->update(['quantity_in_defective' => 0]);
                    }
                }


                if ($item->complements && $item->complements->count() > 0) {
                    foreach ($item->complements as $orderComplement) {

                        $complementUuid = $orderComplement->configuration_complement_uuid;
                        $compRecords = \App\Models\ComplementComposition::with('items')
                            ->where('commplements_restaurant_uuid', $complementUuid)
                            ->get();

                        foreach ($compRecords as $composition) {
                            foreach ($composition->items as $compItem) {
                                $totalComplementRestoredUsed = $qtyToRestore * $compItem->quantity_used;

                                $virtualComplement = ComplementVirtualTemp::where([
                                    'order_menu_restaurant_uuid' => $order->uuid,
                                    'menu_uuid'                  => $item->menus_restaurant_uuid,
                                    'complement_uuid'            => $complementUuid,
                                    'product_uuid'               => $compItem->product_uuid,
                                    'type'                       => 'initial',
                                ])->first();

                                if ($virtualComplement) {
                                    $virtualComplement->decrement('quantity_in_defective', $totalComplementRestoredUsed);
                                    if ($virtualComplement->fresh()->quantity_in_defective < 0) {
                                        $virtualComplement->update(['quantity_in_defective' => 0]);
                                    }
                                    $virtualComplement->update([
                                        'updated_by'       => $auth->id,
                                        'last_activity_at' => now()
                                    ]);
                                }
                            }
                        }
                    }
                }

                $item->update([
                    'quantity_in_defective' => max(0, (int) ($item->quantity_in_defective ?? 0)),
                    'status' => $this->resolveItemStatusFromStatuses($item),
                    'updated_by' => $auth->id,
                    'is_restored' => true,
                    'reason_of_restoration' => $data['reason'] ?? null,
                    'restorated_by' => $auth->id,
                    'restorated_at' => $date_or_action,
                ]);
            }
            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::TRANSFERRED->value,
                "Commande {$order->code} restaurée avec succès en cuisine.",
                $auth->id,
                'kitchen'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status:  MenuOrderStatus::TRANSFERRED->value,
                message: "Commande {$order->code} restaurée avec succès en cuisine.",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $this->refreshOrderStatus($order);
            $order->update([
                'updated_by' => $auth->id,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Quantités restaurées depuis DEFECTIVE avec succès.'
            ]);
        });
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::restoreDefectiveDrinks
     * @code BAR
     * @permission_desc Restaurer des boissons en défectueux  d'une commande
     */
    public function restoreDefectiveDrinks(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'items' => 'required|array|min:1',
            'items.*.uuid' => 'required|uuid|exists:order_restaurannts_drinks,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
            'items.*.reason' => 'nullable|string|max:255',
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);
        $sentDate = $request->query('date');

        $now = now();
        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        $order = OrderMenuRestaurant::where('uuid', $uuid)->firstOrFail();

        return DB::transaction(function () use ($validated, $auth, $order,$date_or_action) {

            foreach ($validated['items'] as $data) {
                $drink = OrderRestaurantDrink::where('uuid', $data['uuid'])
                    ->with(['statuses', 'drinkConfig'])
                    ->first();

                if (!$drink || !$drink->drinkConfig) continue;

                $qtyDrinksToRestore = (int) $data['quantity_to_deliver'];
                $drinkConfig = $drink->drinkConfig;

                $defectiveRow = $drink->statuses()
                    ->where('status', OrderMenuRestaurantItemStatus::DEFECTIVE->value)
                    ->first();

                if (!$defectiveRow || $qtyDrinksToRestore > $defectiveRow->quantity) {
                    throw new \Exception("Quantité DEFECTIVE insuffisante pour {$drinkConfig->drink_name}.");
                }


                $defectHistories = OrderMenuRestaurantDefectiveDrink::where('order_restaurant_drink_uuid', $drink->uuid)
                    ->where('type', 'drink')
                    ->where('is_deleted', false)
                    ->orderByDesc('created_at')
                    ->get();

                $remainingToRestore = $qtyDrinksToRestore;

                foreach ($defectHistories as $history) {
                    if ($remainingToRestore <= 0) break;

                    $factor = $this->getConversionFactor($drinkConfig, $history->product_uuid);

                    $canRestoreFromHistory = floor($history->quantity / $factor);

                    if ($canRestoreFromHistory <= 0) continue;

                    $takeDrinks = min($remainingToRestore, $canRestoreFromHistory);
                    $volumeToReturn = $takeDrinks * $factor;

                    $statusRow = $drink->statuses()->firstOrCreate(
                        ['status' => $history->status, 'order_restaurant_drink_uuid' => $drink->uuid],
                        [
                            'order_menu_restaurant_uuid' => $order->uuid,
                            'drink_restaurant_uuid' => $drink->drink_restaurant_uuid,
                            'quantity' => 0, 'quantity_exactly' => 0, 'quantity_accumulated' => 0,
                            'created_by' => $auth->id,
                        ]
                    );
                    $statusRow->increment('quantity', $takeDrinks);
                    $history->update([
                        'is_deleted' => false,
                        'updated_by' => $auth->id,
                    ]);
                    $defectiveRow->decrement('quantity', $takeDrinks);
                    $currentDefectiveQty = (int) ($drink->quantity_in_defective ?? 0);
                    $drink->quantity_in_defective = max(0, $currentDefectiveQty - $takeDrinks);
                    $drink->save();
                    $this->syncVirtualStockAndHistory($order, $drink, $history, $takeDrinks, $auth);
                    $remainingToRestore -= $takeDrinks;
                }

                $drink->update([
                    'quantity_in_defective' => max(0, (int) ($drink->quantity_in_defective ?? 0)),
                    'status' => $this->resolveDrinkStatusFromStatuses($drink->fresh()),
                    'updated_by' => $auth->id,
                    'is_restored' => true,
                    'reason_of_restoration' => $data['reason'] ?? null,
                    'restorated_by' => $auth->id,
                    'restorated_at' => $date_or_action,
                ]);
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::TRANSFERRED->value,
                "Commande {$order->code} restaurée avec succès.",
                $auth->id,
                'bar'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status:  MenuOrderStatus::TRANSFERRED->value,
                message: "Commande {$order->code} restaurée avec succès en au bar.",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $this->refreshOrderStatus($order->fresh());

            return response()->json(['status' => 'success', 'message' => 'Restauration terminée.']);
        });
    }

    /**
     * Gère le mouvement dans VirtualOrderMenuRestaurant et le nettoyage de DefectiveDrink (Historique)
     */
    private function syncVirtualStockAndHistory($order, $drink, $history, $qtyDrinksRestored, $auth)
    {
        $drinkConfig = $drink->drinkConfig;

        if ($drinkConfig->is_transformable_product) {

            $composition = DrinkComposition::where('drinks_restaurant_uuid', $drinkConfig->uuid)->first();
            if (!$composition) {
                return;
            }
            $items = DrinkCompositionItem::where('drink_composition_uuid', $composition->uuid)->get();
            foreach ($items as $item) {
                $volumeToReturn = $qtyDrinksRestored * $item->quantity_used;
                $virtual = VirtualOrderMenuRestaurant::where([
                    'item_uuid' => $drink->uuid,
                    'orders_menu_restaurant_uuid' => $order->uuid,
                    'product_uuid' => $item->product_uuid,
                    'status' => 'pending'
                ])->first();
                if ($virtual) {
                    $newQty = max(0, $virtual->quantity_in_defective - $volumeToReturn);
                    $virtual->update([
                        'quantity_in_defective' => $newQty
                    ]);
                }

                $defectiveHistory = OrderMenuRestaurantDefectiveDrink::where([
                    'order_restaurant_drink_uuid' => $drink->uuid,
                    'product_uuid' => $item->product_uuid,
                    'type' => 'drink'])->latest()->first();

                if ($defectiveHistory) {

                    if ($defectiveHistory->quantity <= $volumeToReturn) {
                        $defectiveHistory->delete();
                    } else {
                        $defectiveHistory->decrement(
                            'quantity',
                            $volumeToReturn
                        );
                    }
                }
            }

            return;
        }

        $virtual = VirtualOrderMenuRestaurant::where([
            'item_uuid' => $drink->uuid,
            'orders_menu_restaurant_uuid' => $order->uuid,
            'product_uuid' => $history->product_uuid,
            'status' => 'pending'
        ])->first();

        if ($virtual) {

            $newQty = max(
                0,
                $virtual->quantity_in_defective - $qtyDrinksRestored
            );

            $virtual->update([
                'quantity_in_defective' => $newQty
            ]);
        }
        if ($history->quantity <= $qtyDrinksRestored) {
            $history->delete();
        } else {
            $history->decrement('quantity', $qtyDrinksRestored);
        }
    }

    /**
     * Détermine le ratio (Quantité utilisée par unité de boisson)
     */
    private function getConversionFactor($drinkConfig, $productUuid)
    {
        if ($drinkConfig->is_transformable_product) {
            $composition = DrinkComposition::where('drinks_restaurant_uuid', $drinkConfig->uuid)->first();
            if ($composition) {
                $item = DrinkCompositionItem::where('drink_composition_uuid', $composition->uuid)
                    ->where('product_uuid', $productUuid)
                    ->first();
                return $item ? (float) $item->quantity_used : 1.0;
            }
        }
        return 1.0;
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::markDrinksDefective
     * @code BAR
     * @permission_desc Mettre en défectueux les boissons sélectionnées d'une commande
     */
    public function markDrinksDefective(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $priorityStatuses = [
            OrderMenuRestaurantItemStatus::REJECTED_AFTER_VALIDATION->value,
            OrderMenuRestaurantItemStatus::REJECTED_FOR_NEW_UPDATE->value,
            OrderMenuRestaurantItemStatus::IN_PREPARATION->value,
        ];

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'items' => 'required|array|min:1',
            'items.*.uuid' => 'required|uuid|exists:order_restaurannts_drinks,uuid',
            'items.*.quantity_to_deliver' => 'required|integer|min:1',
            'items.*.reason' => 'nullable|string|max:255',
        ])->validate();
        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $sentDate = $request->query('date');

        $now = now();
        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        $order = OrderMenuRestaurant::where('uuid', $uuid)->firstOrFail();


        return DB::transaction(function () use ($validated, $auth, $order, $priorityStatuses,$date_or_action) {

            foreach ($validated['items'] as $data) {
                $drink = $order->drinks()
                    ->where('uuid', $data['uuid'])
                    ->with(['statuses', 'drinkConfig'])
                    ->first();

                if (!$drink) {
                    continue;
                }

                $drinkConfig = $drink->drinkConfig;
                $qtyDrinksToDefect = (int) $data['quantity_to_deliver'];

                $availableQty = $drink->statuses()
                    ->whereIn('status', $priorityStatuses)
                    ->sum('quantity');

                if ($qtyDrinksToDefect > $availableQty) {
                    throw new \Exception(
                        "Quantité insuffisante pour {$drink->uuid}"
                    );
                }

                LastStatusDrinksMenusRestaurant::updateOrCreate(
                    [
                        'order_restaurant_drink_uuid' => $drink->uuid,
                        'type' => 'drink',
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'drink_restaurant_uuid' => $drink->drink_restaurant_uuid,
                        'last_status' => $drink->status,
                        'updated_by' => $auth->id,
                    ]
                );

                $remainingDrinksToProcess = $qtyDrinksToDefect;

                foreach ($priorityStatuses as $statusName) {

                    if ($remainingDrinksToProcess <= 0) {
                        break;
                    }

                    $statusRow = $drink->statuses()->where('status', $statusName)->first();

                    if (!$statusRow || $statusRow->quantity <= 0) {
                        continue;
                    }

                    $takeDrinks = min($remainingDrinksToProcess, $statusRow->quantity);

                    $statusRow->quantity -= $takeDrinks;
                    $statusRow->updated_by = $auth->id;
                    $statusRow->save();

                    $defective = $drink->statuses()->firstOrCreate(
                        [
                            'status' => OrderMenuRestaurantItemStatus::DEFECTIVE->value,
                            'order_restaurant_drink_uuid' => $drink->uuid,
                        ],
                        [
                            'order_menu_restaurant_uuid' => $order->uuid,
                            'drink_restaurant_uuid' => $drink->drink_restaurant_uuid,
                            'quantity' => 0,
                            'quantity_exactly' => 0,
                            'quantity_accumulated' => 0,
                            'created_by' => $auth->id,
                            'updated_by' => $auth->id,
                        ]
                    );

                    $defective->quantity += $takeDrinks;
                    $defective->updated_by = $auth->id;
                    $defective->save();

                    if ($drinkConfig) {
                        $this->updateVirtualStockForDefective(
                            $order,
                            $drink,
                            $drinkConfig,
                            $takeDrinks,
                            $statusName,
                            $data['reason'] ?? null,
                            $auth,
                            $date_or_action
                        );
                    }

                    $drink->quantity_in_defective = ((int) ($drink->quantity_in_defective ?? 0)) + $takeDrinks;

                    $remainingDrinksToProcess -= $takeDrinks;
                }

                StatisticsOrderStatusDrink::updateOrCreate(
                    [
                        'order_restaurant_drink_uuid' => $drink->uuid,
                        'status' => OrderMenuRestaurantItemStatus::DEFECTIVE->value,
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'drink_restaurant_uuid' => $drink->drink_restaurant_uuid,
                        'quantity' => $defectiveDrinkRow?->quantity ?? $qtyDrinksToDefect,
                        'make_defectve_at' => $date_or_action,
                        'make_defective_by' => $auth->id,
                        'created_by' => $auth->id,
                        'updated_by' => $auth->id,
                    ]
                );

                $drink->update([
                    'status' => OrderMenuRestaurantItemStatus::DEFECTIVE->value,
                    'quantity_in_defective' => (int) ($drink->quantity_in_defective ?? 0),
                    'updated_by' => $auth->id,
                    'is_defective' => true,
                    'reason_of_defective' => $data['reason'] ?? null,
                    'defective_by' => $auth->id,
                    'defective_at' => $date_or_action,
                ]);
            }

            \App\Models\OrderNotification::createOrUpdateNotification(
                $order->uuid,
                MenuOrderStatus::DEFECTIVE->value,
                "Commande {$order->code} marquée comme défectueuse. Action requise",
                $auth->id,
                'bar'
            );

            $decisionnel = User::findOrFail(1);
            NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
                orderUuid: $order->uuid,
                status: MenuOrderStatus::DEFECTIVE->value,
                message: "Commande {$order->code} marquée comme défectueuse. Action requise",
                recipientId: $decisionnel->id,
                updatedBy: $auth->id
            );

            $this->refreshOrderStatus($order->fresh());
            $order->update([
                'updated_by' => $auth->id,
                'defective_by' => auth()->id(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'OK',
            ]);
        });
    }

    /**
    |--------------------------------------------------------------------------
    | 📌 UPDATE VIRTUAL + HISTORY
    |--------------------------------------------------------------------------
     */
    private function updateVirtualStockForDefective($order, $drink, $drinkConfig, $qtyDrinks, $fromStatus, $reason, $auth,$actionDate = null) {
        $formattedDate = $actionDate
            ? \Carbon\Carbon::parse($actionDate)->format('Y-m-d H:i:s')
            : now()->format('Y-m-d H:i:s');

        $ingredients = [];

        if ($drinkConfig->is_transformable_product) {

            $composition = DrinkComposition::where(
                'drinks_restaurant_uuid',
                $drinkConfig->uuid
            )
                ->with('items')
                ->first();

            if (!$composition || $composition->items->isEmpty()) {
                return;
            }

            foreach ($composition->items as $item) {

                if (!$item->product_uuid) {
                    continue;
                }

                $ingredients[] = [
                    'product_uuid' => $item->product_uuid,
                    'qty_to_remove' => $qtyDrinks * (float) $item->quantity_used,
                ];
            }

        } else {

            if (!$drinkConfig->product_uuid) {
                return;
            }

            $ingredients[] = [
                'product_uuid' => $drinkConfig->product_uuid,
                'qty_to_remove' => (float) $qtyDrinks,
            ];
        }

        foreach ($ingredients as $ing) {

            OrderMenuRestaurantDefectiveDrink::withoutTimestamps(function () use (
                $drink,
                $order,
                $ing,
                $fromStatus,
                $reason,
                $auth,
                $formattedDate
            ) {
                return OrderMenuRestaurantDefectiveDrink::create([
                    'order_restaurant_drink_uuid' => $drink->uuid,
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'product_uuid' => $ing['product_uuid'],
                    'status' => $fromStatus,
                    'quantity' => $ing['qty_to_remove'],
                    'reason' => $reason,
                    'type' => 'drink',
                    'created_by' => $auth->id,
                    'created_at' => $formattedDate,
                    'updated_at' => $formattedDate,
                ]);
            });

            $virtual = VirtualOrderMenuRestaurant::firstOrCreate(
                [
                    'item_uuid' => $drink->uuid,
                    'orders_menu_restaurant_uuid' => $order->uuid,
                    'product_uuid' => $ing['product_uuid'],
                    'item_type' => 'drink',
                    'status' => 'pending',
                ],
                [
                    'quantity_in_defective' => 0,
                    'quantity_reserved' => 0,
                    'quantity_exactly' => 0,
                    'quantity_to_remove' => 0,
                    'created_by' => $auth->id,
                    'updated_by' => $auth->id,
                ]
            );

            $virtual->quantity_in_defective += $ing['qty_to_remove'];
            $virtual->quantity_to_remove += $ing['qty_to_remove'];

            $virtual->updated_by = $auth->id;

            $virtual->save();
        }
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::deleteDefectiveItems
     * @code RESTAURANT
     * @permission_desc Supprimer des menus en défectueux d'une commande
     */
    public function deleteDefectiveItems(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'password' => 'required|string',
            'items' => 'required|array|min:1',
            'items.*.uuid' => 'required|uuid|exists:orders_menu_restaurant_items,uuid',
        ])->validate();

        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        if (!Hash::check($request->password, $auth->password)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Mot de passe incorrect.'
            ], 403);
        }

        $order = OrderMenuRestaurant::where('uuid', $uuid)
            ->with('items')
            ->first();

        if (!$order) {
            return response()->json([
                'status' => 'success',
                'message' => 'Opération enregistrée avec succès.'
            ]);
        }

        return DB::transaction(function () use ($request, $order, $auth,$date_or_action) {

            $warehouse = Warehouse::where('is_used_for_restaurant', true)
                ->lockForUpdate()
                ->firstOrFail();

            foreach ($request->items as $data) {

                $item = OrderMenuRestaurantItem::where('uuid', $data['uuid'])->with(['statuses', 'virtuals'])->lockForUpdate()->first();

                if (!$item) continue;

                $defective = $item->statuses->where('status', OrderMenuRestaurantItemStatus::DEFECTIVE->value)->first();

                if (!$defective || $defective->quantity <= 0) continue;

                $qty = (int) $defective->quantity;

                \App\Models\DeletedOrderMenuRestaurantItem::withoutTimestamps(function () use (
                    $order,
                    $item,
                    $qty,
                    $auth,
                    $request,
                    $date_or_action
                ) {
                    return \App\Models\DeletedOrderMenuRestaurantItem::create([
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'menus_restaurant_uuid'      => $item->menus_restaurant_uuid,
                        'cart_line_uuid'             => $item->cart_line_uuid ?? null,
                        'quantity_ordered'           => $qty,
                        'unit_price'                 => $item->unit_price ?? 0,
                        'created_by'                 => $item->created_by ?? $auth->id,
                        'updated_by'                 => $auth->id,
                        'deleted_by'                 => $auth->id,
                        'deletion_reason'            => $request->input('deletion_reason', 'Suppression d\'éléments défectueux autorisée par mot de passe'),
                        'created_at'                 => $date_or_action,
                        'updated_at'                 => $date_or_action,
                    ]);
                });

                foreach ($item->virtuals->where('item_type', 'menu') as $v) {

                    $toDeduct = $v->quantity_in_defective;
                    $toDeductExactly = $v->quantity_to_remove;

                    if ($toDeduct <= 0) continue;

                    $productPoint = ProductPoint::where('produit_uuid', $v->product_uuid)
                        ->where('point_uuid', $warehouse->uuid)
                        ->lockForUpdate()
                        ->first();

                    if (!$productPoint) {
                        throw new \Exception("Stock introuvable pour produit {$v->product_uuid}");
                    }
                    $productPoint->decrement('quantity', $toDeduct);
                    $v->decrement('quantity_in_defective', $toDeduct);
                    $v->decrement('quantity_reserved', $toDeduct);
                    $v->decrement('quantity', $toDeductExactly);
                    $v->decrement('quantity_to_remove', $toDeductExactly);

                }

                $virtualComplements = ComplementVirtualTemp::where([
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'menu_uuid'                  => $item->menus_restaurant_uuid,
                    'type'                       => 'initial'
                ])->where('quantity_in_defective', '>', 0)->lockForUpdate()->get();

                foreach ($virtualComplements as $vComp) {
                    $toDeductComp = $vComp->quantity_in_defective;
                    $composition = \App\Models\ComplementComposition::where('commplements_restaurant_uuid', $vComp->complement_uuid)
                        ->first();
                    $targetWarehouseUuid = $composition ? $composition->warehouse_uuid : $warehouse->uuid;

                    $productPointComp = ProductPoint::where('produit_uuid', $vComp->product_uuid)
                        ->where('point_uuid', $targetWarehouseUuid)
                        ->lockForUpdate()
                        ->first();

                    if (!$productPointComp) {
                        throw new \Exception("Stock introuvable dans l'entrepôt ciblé pour l'ingrédient du complément {$vComp->product_uuid}");
                    }

                    $productPointComp->decrement('quantity', $toDeductComp);

                    $vComp->update([
                        'quantity_used'         => max(0, $vComp->quantity_used - $toDeductComp),
                        'quantity_in_defective' => max(0, $vComp->quantity_in_defective - $toDeductComp),
                        'menu_quantity'         => max(0, $vComp->menu_quantity - $toDeductComp),
                        'updated_by'            => $auth->id,
                        'last_activity_at'      => now()
                    ]);
                }
                $this->backupVirtualComplements($order, $auth);

                MenuVirtualTemp::where('order_menu_restaurant_uuid', $order->uuid)
                    ->where(function ($query) {
                        $query->whereIn('type', ['initial', 'editing','not_used'])
                            ->orWhereNull('reservation_uuid');
                    })
                    ->forceDelete();

                $virtualItems = VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $order->uuid)
                    ->where('status', 'pending')
                    ->where('item_type', 'menu')
                    ->get();

                $ItemMenu = OrderMenuRestaurantItem::where('order_menu_restaurant_uuid', $order->uuid)->get();

                foreach ($virtualItems as $virtualItem) {
                    $menuItem = $ItemMenu->firstWhere('uuid', $virtualItem->item_uuid);

                    if (!$menuItem) {
                        continue;
                    }

                    MenuVirtualTemp::create([
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'reservation_uuid' => $order->reservation_uuid,
                        'menus_restaurant_uuid' => $menuItem->menus_restaurant_uuid,
                        'product_uuid' => $virtualItem->product_uuid,
                        'type' => 'initial',
                        'quantity' => $virtualItem->quantity,
                        'quantity_used' => $virtualItem->quantity_reserved,
                        'status' => 'pending',
                        'created_by' => auth()->id(),
                        'updated_by' => auth()->id(),
                        'last_activity_at' => now(),
                    ]);
                }

                $item->update([
                    'quantity_exactly' => max(0, $item->quantity_exactly - $qty),
                    'quantity' => max(0, $item->quantity - $qty),
                    'updated_by' => $auth->id,
                    'is_deleted_for_defective' => true,
                ]);
                $this->refreshItemStatusAfterDelete($item, $auth, $order);

                $item->statuses()
                    ->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)
                    ->update([
                        'quantity_exactly' => DB::raw("GREATEST(quantity_exactly - {$qty}, 0)"),
                        'quantity_accumulated' => DB::raw("GREATEST(quantity_accumulated - {$qty}, 0)"),
                        'updated_by' => $auth->id,
                    ]);

                \App\Models\OrderMenuRestaurantDefectiveItem::where('order_menu_restaurant_item_uuid', $item->uuid)
                    ->update(['is_deleted' => true]);

                StatisticsOrderStatusMenuRestaurant::updateOrCreate(
                    [
                        'order_menu_restaurant_item_uuid' => $item->uuid,
                        'status' => OrderMenuRestaurantItemStatus::DELETED_DEFECTIVE->value
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'quantity' => ($existingStat?->quantity ?? 0) + $qty,
                        'deleted_defective_at' => $date_or_action,
                        'deleted_defective_by' => $auth->id,
                        'updated_by' => $auth->id,
                        'created_by' => $existingStat?->created_by ?? $auth->id,
                    ]
                );

                $defective->delete();

                $hasRemaining = $item->statuses()
                    ->where('status', '!=', OrderMenuRestaurantItemStatus::DEFECTIVE->value)
                    ->exists();

                if (!$hasRemaining) {
                    $item->statuses()->delete();
                    $item->delete();
                }
            }

            $remainingItemsCount = OrderMenuRestaurantItem::where('order_menu_restaurant_uuid', $order->uuid)->count();
            $remainingDrinksCount = OrderRestaurantDrink::where('order_menu_restaurant_uuid', $order->uuid)->count();

            if ($remainingItemsCount === 0 && $remainingDrinksCount === 0) {
                VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $order->uuid)->delete();
                $order->delete();

                return response()->json([
                    'status' => 'success',
                    'message' => 'Dernier élément supprimé : la commande a été vidée et supprimée avec succès.'
                ]);
            }

            $this->refreshOrderStatus($order);

            $order->update([
                'updated_by' => $auth->id,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Défectueux supprimés + stock restauré correctement.'
            ]);
        });
    }

    private function refreshItemStatusAfterDelete(OrderMenuRestaurantItem $item, $auth,$order)
    {
        $item->refresh();
        $deliveredQty = (int) $item->statuses()->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)->whereNull('deleted_at')
            ->sum('quantity');
        $requiredQty = (int) $item->quantity_exactly;
        $currentStatus = $this->resolveItemStatusFromStatuses($item);

        if ($requiredQty > 0 && $deliveredQty === $requiredQty) {
            $status = OrderMenuRestaurantItemStatus::DELIVERED->value;
            $notificationStatus = MenuOrderStatus::TOTAL_DELIVERED->value;
            $message = "Commande {$order->code} est servie.";
        } else {
            $status = $currentStatus;
            $notificationStatus = $currentStatus;
            $message = "Commande {$order->code} au statut " . MenuOrderStatus::safeLabel($currentStatus);
        }
        $item->update([
            'status' => $status,
            'updated_by' => $auth->id
        ]);
        \App\Models\OrderNotification::createOrUpdateNotification(
            $order->uuid,
            $notificationStatus,
            $message,
            $auth->id,
            'kitchen'
        );
        $decisionnel = User::findOrFail(1);
        NotificationOrderRestaurantForDecisional::createDecisionalOrUpdateNotification(
            orderUuid: $order->uuid,
            status: $notificationStatus,
            message: $message,
            recipientId: $decisionnel->id,
            updatedBy: $auth->id
        );
    }

    private function refreshDrinksStatusAfterDelete(OrderRestaurantDrink $drink, $auth,$order)
    {
        $drink->refresh();

        $deliveredQty = (int) $drink->statuses()->where('status', OrderMenuRestaurantItemStatus::DELIVERED->value)->whereNull('deleted_at')
            ->sum('quantity');
        $requiredQty = (int) $drink->quantity_exactly;
        $currentStatus = $this->resolveDrinkStatusFromStatuses($drink);
        if ($requiredQty > 0 && $deliveredQty === $requiredQty) {
            $status = OrderMenuRestaurantItemStatus::DELIVERED->value;
            $notificationStatus = MenuOrderStatus::TOTAL_DELIVERED->value;
            $message = "Commande {$order->code} est servie.";
        } else {
            $status = $currentStatus;
            $notificationStatus = $currentStatus;
            $message = "Commande {$order->code} au statut " . MenuOrderStatus::safeLabel($currentStatus);
        }
        $drink->update([
            'status' => $status,
            'updated_by' => $auth->id
        ]);
        $notification = \App\Models\OrderNotification::createOrUpdateNotification(
            $order->uuid,
            $notificationStatus,
            $message,
            $auth->id,
            'bar'
        );

        if ($notification) {
            broadcast(new \App\Events\NotificationCreated($notification))->toOthers();
        }
    }



    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::deleteDefectiveDrinks
     * @code BAR
     * @permission_desc Supprimer des boissons en défectueux d'une commande
     */
    public function deleteDefectiveDrinks(Request $request, string $uuid)
    {
        $auth = auth()->user();

        $validated = \Illuminate\Support\Facades\Validator::make($request->json()->all(), [
            'password' => 'required|string',
            'items' => 'required|array|min:1',
            'items.*.uuid' => 'required|uuid|exists:order_restaurannts_drinks,uuid',
        ])->validate();

        $request->validate([
            'date' => 'nullable|date_format:d-m-Y',
        ]);

        $now = now();
        $sentDate = $request->query('date');

        $date_or_action = $sentDate
            ? \Carbon\Carbon::createFromFormat('d-m-Y', $sentDate)->setTime($now->hour, $now->minute, $now->second)
            : $now;

        if (!Hash::check($request->password, $auth->password)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Mot de passe incorrect.'
            ], 403);
        }

        $order = OrderMenuRestaurant::where('uuid', $uuid)->first();

        if (!$order) {
            return response()->json([
                'status' => 'success',
                'message' => 'Opération enregistrée avec succès.'
            ]);
        }

        return DB::transaction(function () use ($request, $order, $auth,$date_or_action) {

            foreach ($request->items as $data) {

                $drink = OrderRestaurantDrink::where('uuid', $data['uuid'])
                    ->with(['statuses', 'virtuals', 'drinkConfig'])->first();

                if (!$drink) {
                    continue;
                }

                $defective = $drink->statuses()->where('status', OrderMenuRestaurantItemStatus::DEFECTIVE->value)->first();

                if (!$defective || $defective->quantity <= 0) {
                    continue;
                }

                $qty = (int) $defective->quantity;

                $deletedDrink = new \App\Models\DeletedOrderRestaurantDrink([
                    'order_menu_restaurant_uuid' => $order->uuid,
                    'drink_restaurant_uuid'      => $drink->drink_restaurant_uuid,
                    'quantity_ordered'           => $qty,
                    'unit_price'                 => $drink->unit_price ?? 0,
                    'created_by'                 => $drink->created_by ?? $auth->id,
                    'updated_by'                 => $auth->id,
                    'deleted_by'                 => $auth->id,
                    'deletion_reason'            => $request->input('deletion_reason', 'Suppression de boissons défectueuses autorisée par mot de passe'),
                    'created_at'                 => $date_or_action,
                    'updated_at'                 => $date_or_action,
                ]);
                $deletedDrink->timestamps = false;
                $deletedDrink->save();

                $drinkConfig = $drink->drinkConfig;

                if ($drinkConfig && $drinkConfig->is_transformable_product) {
                    $warehouse = Warehouse::where('is_used_for_drinks_transformation', true)->lockForUpdate()->firstOrFail();
                } else {
                    $warehouse = Warehouse::where('is_bar_warehouse', true)->lockForUpdate()->firstOrFail();
                }

                foreach ($drink->virtuals->where('item_type', 'drink') as $v) {

                    $toDeduct = (float) $v->quantity_in_defective;
                    $toDeductExactly = (float) $v->quantity_to_remove;
                    if ($toDeduct <= 0) {
                        continue;
                    }

                    $productPoint = ProductPoint::where('produit_uuid', $v->product_uuid)->where('point_uuid', $warehouse->uuid)->lockForUpdate()->first();
                    if (!$productPoint) {
                        throw new \Exception("Stock introuvable pour produit {$v->product_uuid}");
                    }

                    $productPoint->decrement('quantity', $toDeduct);
                    $v->decrement('quantity_in_defective', $toDeduct);
                    $v->decrement('quantity_reserved', $toDeduct);
                    $v->decrement('quantity', $toDeductExactly);
                    $v->decrement('quantity_to_remove', $toDeductExactly);

                }

                DrinksVirtualTemp::where('order_menu_restaurant_uuid', $order->uuid)
                    ->where(function ($query) {
                        $query->whereIn('type', ['initial', 'editing'])
                            ->orWhereNull('reservation_uuid');
                    })
                    ->forceDelete();

                $virtualItemsDrinks = VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $order->uuid)
                    ->where('status', 'pending')
                    ->where('item_type', 'drink')
                    ->get();

                $itemDrinks = OrderRestaurantDrink::where('order_menu_restaurant_uuid', $order->uuid)
                    ->get();

                foreach ($virtualItemsDrinks as $virtualDrink) {

                    $realDrink = $itemDrinks->firstWhere('uuid', $virtualDrink->item_uuid);

                    if (!$realDrink) {
                        continue;
                    }

                    DrinksVirtualTemp::create([
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'reservation_uuid' => $order->reservation_uuid,
                        'drink_restaurant_uuid' => $realDrink->drink_restaurant_uuid,
                        'product_uuid' => $virtualDrink->product_uuid,
                        'type' => 'initial',
                        'status' => 'pending',
                        'quantity' => $virtualDrink->quantity,
                        'quantity_used' => $virtualDrink->quantity_reserved,
                        'created_by' => auth()->id(),
                        'updated_by' => auth()->id(),
                        'last_activity_at' => now(),
                    ]);
                }

                $drink->update([
                    'quantity_exactly' => max(0, $drink->quantity_exactly - $qty),
                    'quantity'         => max(0, $drink->quantity - $qty),
                    'updated_by'       => $auth->id,
                    'is_deleted_for_defective' => true
                ]);

                $this->refreshDrinksStatusAfterDelete($drink, $auth, $order);

                $drink->statuses()->where('status', OrderMenuRestaurantItemStatus::TRANSFERRED->value)
                    ->update([
                        'quantity_exactly' => DB::raw("GREATEST(quantity_exactly - {$qty}, 0)"),
                        'quantity_accumulated' => DB::raw("GREATEST(quantity_accumulated - {$qty}, 0)"),
                        'updated_by' => $auth->id,
                    ]);

                OrderMenuRestaurantDefectiveDrink::where('order_restaurant_drink_uuid', $drink->uuid)
                    ->update([
                        'is_deleted' => true,
                        'updated_by' => $auth->id,
                    ]);

                \App\Models\StatisticsOrderStatusDrink::updateOrCreate(
                    [
                        'order_restaurant_drink_uuid' => $drink->uuid,
                        'status' => OrderMenuRestaurantItemStatus::DELETED_DEFECTIVE->value
                    ],
                    [
                        'order_menu_restaurant_uuid' => $order->uuid,
                        'quantity' => ($existingStat?->quantity ?? 0) + $qty,
                        'deleted_defective_at' => $date_or_action,
                        'deleted_defective_by' => $auth->id,
                        'created_by' => $existingStat?->created_by ?? $auth->id,
                        'updated_by' => $auth->id,
                    ]
                );

                $defective->delete();

                $hasRemaining = $drink->statuses()->where('status', '!=', OrderMenuRestaurantItemStatus::DEFECTIVE->value)
                    ->exists();

                if (!$hasRemaining) {
                    $drink->statuses()->delete();
                    $drink->delete();
                }
            }

            $remainingItemsCount = OrderMenuRestaurantItem::where('order_menu_restaurant_uuid', $order->uuid)->count();
            $remainingDrinksCount = OrderRestaurantDrink::where('order_menu_restaurant_uuid', $order->uuid)->count();

            if ($remainingItemsCount === 0 && $remainingDrinksCount === 0) {
                VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $order->uuid)->delete();
                $order->delete();

                return response()->json([
                    'status' => 'success',
                    'message' => 'Boissons défectueuses supprimées et commande vidée puis supprimée avec succès.'
                ]);
            }

            $this->refreshOrderStatus($order->fresh());

            $order->update([
                'updated_by' => $auth->id,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Les boissons défectueuses ont été supprimées avec succès.'
            ]);
        });
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::destroy
     * @code RESTAURANT,BAR
     * @permission_desc Supprimer définitivement une commande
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

        $order = OrderMenuRestaurant::where('uuid', $uuid)->firstOrFail();

        if ($order->is_in_editing) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cette commande est actuellement en cours de modification.',
            ], 409);
        }

        DB::beginTransaction();

        try {

            $this->deleteOrderRelations($order->uuid);

            $order->delete();

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Commande supprimée avec succès.',
            ]);

        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ], 500);
        }
    }

    private function deleteOrderRelations(string $orderUuid): void
    {
        MenuVirtualTemp::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        DrinksVirtualTemp::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        OrderRestaurantDrink::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        OrderMenuRestaurantItem::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        OrderMenuItemStatusForDrink::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        OrderMenuItemStatus::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        LastStatusDrinksMenusRestaurant::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        LastStatusItemsMenusRestaurant::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        OrderMenuRestaurantDefectiveDrink::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        OrderMenuRestaurantDefectiveItem::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        \App\Models\OrderNotification::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        StatisticsOrderStatusMenuRestaurant::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        StatisticsOrderStatusDrink::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        VirtualOrderMenuRestaurant::where('orders_menu_restaurant_uuid', $orderUuid)->delete();
        ComplementVirtualTemp::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        OrderMenuRestaurantItemComplement::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        Payment::where('order_menu_restaurant_uuid', $orderUuid)->delete();
        NotificationOrderRestaurantForDecisional::where('order_menu_restaurant_uuid',$orderUuid)->delete();
    }



    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::generate_facture
     * @code RESTAURANT,BAR
     * @permission_desc Imprimer la facture d'une commande
     */
    public function generate_facture(Request $request, string $uuid)
    {
        $auth = auth()->user();
        try {
            DB::beginTransaction();

            $order = OrderMenuRestaurant::with([
                'restaurantTable:uuid,code,table_number',
                'creator:id,nom_utilisateur',
                'updater:id,nom_utilisateur',
                'validator:id,nom_utilisateur',
                'cancelor:id,nom_utilisateur',
                'partners_restaurant:uuid,code,full_name',
                'restaurant_room:uuid,code,type',
                'menu_restaurant:uuid,code,name',
                'free_client_for_restaurant:uuid,code,full_name',
                'items.menu:uuid,code,name,have_complements,type_complement_menu,have_complements,have_drinks',
                'items.virtuals.product:uuid,name,code',
                'items.rejector:id,nom_utilisateur',
                'items.statuses',
                'drinks.drinkConfig.product',
                'drinks.rejector:id,nom_utilisateur',
                'drinks.statuses',
                'items.complements.complement',
                'payment.regulations.method'
            ])->findOrFail($uuid);


            $fileName   = strtoupper('COMMANDE-RESTAURANTS-N°-' . strtoupper($order->code) . '-'. '.pdf');
            $folderPath = 'storage/details-orders-restaurants/' . $order->uuid;
            $filePath   = $folderPath . '/' . $fileName;

            if (!is_dir($folderPath)) {
                if (!mkdir($folderPath, 0755, true) && !is_dir($folderPath)) {
                    throw new \RuntimeException("Impossible de créer le répertoire : {$folderPath}");
                }
            }


            $data = ['order' => $order];

            $footer = 'pdfs.reports.factures.footer';

            save_browser_shot_pdf(
                view: 'pdfs.details-orders-restaurants.details-orders-restaurants',
                data: $data,
                folderPath: $folderPath,
                path: $filePath,
                format: [80, 200],
                margins: [5, 2, 5, 2],
                footer: $footer
            );

            DB::commit();

            if (!file_exists($filePath)) {
                return response()->json(['message' => "Le fichier PDF n'a pas été généré."], 500);
            }

            // Chercher si le document existe déjà
            $pdf = PdfDocument::where('order_uuid', $order->uuid)
                ->where('name', 'DETAILS-ORDERS')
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
                    'name'       => 'DETAILS-ORDERS-RESTAURANTS',
                    'order_uuid' => $order->uuid,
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


    public function generate_factureA4(Request $request, string $uuid)
    {
        $auth = auth()->user();
        try {
            DB::beginTransaction();

            $order = OrderMenuRestaurant::with([
                'restaurantTable:uuid,code,table_number',
                'creator:id,nom_utilisateur',
                'updater:id,nom_utilisateur',
                'validator:id,nom_utilisateur',
                'cancelor:id,nom_utilisateur',
                'partners_restaurant:uuid,code,full_name',
                'restaurant_room:uuid,code,type',
                'menu_restaurant:uuid,code,name',
                'free_client_for_restaurant:uuid,code,full_name',
                'items.menu:uuid,code,name,have_complements,type_complement_menu,have_complements,have_drinks',
                'items.virtuals.product:uuid,name,code',
                'items.rejector:id,nom_utilisateur',
                'items.statuses',
                'drinks.drinkConfig.product',
                'drinks.rejector:id,nom_utilisateur',
                'drinks.statuses',
                'items.complements.complement',
            ])->findOrFail($uuid);


            $fileName   = strtoupper('COMMANDE-RESTAURANTS-N°-' . strtoupper($order->code) . '-'. '.pdf');
            $folderPath = 'storage/details-orders-restaurants-a4/' . $order->uuid;
            $filePath   = $folderPath . '/' . $fileName;

            if (!is_dir($folderPath)) {
                if (!mkdir($folderPath, 0755, true) && !is_dir($folderPath)) {
                    throw new \RuntimeException("Impossible de créer le répertoire : {$folderPath}");
                }
            }


            $data = ['order' => $order];

            $footer = 'pdfs.reports.factures.footer';

            save_browser_shot_pdf(
                view: 'pdfs.details-orders-restaurants-a4.details-orders-restaurants-a4',
                data: $data,
                folderPath: $folderPath,
                path: $filePath,
                format: 'A4',
                margins: [10, 10, 10, 10],
                footer: $footer
            );

            DB::commit();

            if (!file_exists($filePath)) {
                return response()->json(['message' => "Le fichier PDF n'a pas été généré."], 500);
            }

            // Chercher si le document existe déjà
            $pdf = PdfDocument::where('order_uuid', $order->uuid)
                ->where('name', 'DETAILS-ORDERS')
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
                    'name'       => 'DETAILS-ORDERS-RESTAURANTS',
                    'order_uuid' => $order->uuid,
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

    public function get_facture_for_clients(Request $request)
    {
        $auth = auth()->user();

        $perPage = (int) $request->input('limit', 25);
        $page = (int) $request->input('page', 1);

        $query = OrderMenuRestaurant::with([
            'restaurantTable:uuid,code,table_number',
            'creator:id,nom_utilisateur,email',
            'updater:id,nom_utilisateur,email',
            'validator:id,nom_utilisateur,email',
            'cancelor:id,nom_utilisateur,email',
            'partners_restaurant:uuid,code,full_name,amount_allocated,amount_allocated_total',
            'restaurant_room:uuid,code,rooms_number',
            'menu_restaurant:uuid,name,code,type_complement_boisson',
            'items.menu',
            'drinks.drinkConfig.product',
            'free_client_for_restaurant:uuid,code,full_name,cni_number_file,amount_allocated,amount_allocated_total',
            'payment.regulations.method'
        ]);
           if ($request->filled('regulation_status')) {
               $statuses = is_array($request->regulation_status)
                   ? $request->regulation_status
                   : [$request->regulation_status];

               $query->whereIn('regulation_status', $statuses);
           } else {
               $query->whereIn('regulation_status', [
                   PaymentOrderMenusStatus::PARTIALLY_PAID->value,
                   PaymentOrderMenusStatus::PAID->value,
                   PaymentOrderMenusStatus::NOT_PAID->value,
                   PaymentOrderMenusStatus::FACTURATE->value,
               ]);
           }

        if ($request->filled('client_type')) {
            $clientType = $request->client_type;

            if ($clientType === TypeClientsForPaiment::FREE->value) {
                $query->whereNotNull('free_client_for_restaurant_uuid');

                if ($request->filled('free_client_for_restaurant_uuid')) {
                    $query->where('free_client_for_restaurant_uuid', $request->free_client_for_restaurant_uuid);
                }
            }
            elseif ($clientType === TypeClientsForPaiment::PARTNER->value) {
                $query->whereNotNull('partners_restaurant_uuid');

                if ($request->filled('partners_restaurant_uuid')) {
                    $query->where('partners_restaurant_uuid', $request->partners_restaurant_uuid);
                }
            }
            elseif ($clientType === TypeClientsForPaiment::DEBTOR->value) {
                $query->whereNull('partners_restaurant_uuid')
                    ->whereNull('free_client_for_restaurant_uuid');
            }
        } else {
            if ($request->filled('free_client_for_restaurant_uuid')) {
                $query->where('free_client_for_restaurant_uuid', $request->free_client_for_restaurant_uuid);
            }

            if ($request->filled('partners_restaurant_uuid')) {
                $query->where('partners_restaurant_uuid', $request->partners_restaurant_uuid);
            }
        }

        if ($request->filled('debtor')) {
            $debtor = trim($request->debtor);
            $query->where('full_name', 'LIKE', "%{$debtor}%");
        }

        if ($request->filled('date')) {
            $date = Carbon::createFromFormat('d-m-Y', $request->date)->format('Y-m-d');
            $query->whereDate('created_at', $date);
        } elseif ($request->filled('order_menu_restaurant_date')) {
            $date = Carbon::createFromFormat('d-m-Y', $request->order_menu_restaurant_date)->format('Y-m-d');
            $query->whereDate('order_menu_restaurant_date', $date);
        } else {
            $query->whereDate('created_at', Carbon::today());
        }

        $data = $query->latest('created_at')->paginate($perPage, ['*'], 'page', $page);

        session()->save();

        return response()->json([
            'success'      => true,
            'data'         => $data->items(),
            'current_page' => $data->currentPage(),
            'last_page'    => $data->lastPage(),
            'per_page'     => $data->perPage(),
            'total'        => $data->total(),
        ]);
    }


    public function get_types_encaissements_recouvrements(Request $request)
    {
        $auth = auth()->user();

        $date = $request->filled('date')
            ? Carbon::createFromFormat('d-m-Y', $request->date)->toDateString()
            : now()->toDateString();

        $perPage = (int) $request->input('limit', 25);
        $page = (int) $request->input('page', 1);

        $dateFilter = function ($subQuery) use ($request, $date) {
            if ($request->filled('date')) {
                $formattedDate = Carbon::createFromFormat('d-m-Y', $request->date)->toDateString();
                $subQuery->whereDate('created_at', $formattedDate);
            } else {
                $subQuery->whereDate('created_at', $date);
            }
        };

        $query = OrderMenuRestaurant::with([
            'restaurantTable:uuid,code,table_number',
            'creator:id,nom_utilisateur,email',
            'updater:id,nom_utilisateur,email',
            'validator:id,nom_utilisateur,email',
            'cancelor:id,nom_utilisateur,email',
            'partners_restaurant:uuid,code,full_name,amount_allocated,amount_allocated_total',
            'restaurant_room:uuid,code,rooms_number',
            'menu_restaurant:uuid,name,code,type_complement_boisson',
            'items.menu',
            'drinks.drinkConfig.product',
            'free_client_for_restaurant:uuid,code,full_name,cni_number_file,amount_allocated,amount_allocated_total',
            'payment.regulations.method'
        ]);

        $query->whereIn('regulation_status', [
            PaymentOrderMenusStatus::PAID->value,
        ])
            ->where('is_recouvrement', true)
            ->whereHas('payment.regulations', $dateFilter);

        if ($request->filled('client_type')) {
            $clientType = $request->client_type;

            if ($clientType === TypeClientsForPaiment::FREE->value) {
                $query->whereNotNull('free_client_for_restaurant_uuid');

                if ($request->filled('free_client_for_restaurant_uuid')) {
                    $query->where('free_client_for_restaurant_uuid', $request->free_client_for_restaurant_uuid);
                }
            }
            elseif ($clientType === TypeClientsForPaiment::PARTNER->value) {
                $query->whereNotNull('partners_restaurant_uuid');

                if ($request->filled('partners_restaurant_uuid')) {
                    $query->where('partners_restaurant_uuid', $request->partners_restaurant_uuid);
                }
            }
            elseif ($clientType === TypeClientsForPaiment::DEBTOR->value) {
                $query->whereNull('partners_restaurant_uuid')
                    ->whereNull('free_client_for_restaurant_uuid');
            }
        } else {
            if ($request->filled('free_client_for_restaurant_uuid')) {
                $query->where('free_client_for_restaurant_uuid', $request->free_client_for_restaurant_uuid);
            }

            if ($request->filled('partners_restaurant_uuid')) {
                $query->where('partners_restaurant_uuid', $request->partners_restaurant_uuid);
            }
        }

        if ($request->filled('invoice_code')) {
            $query->where('code', $request->invoice_code);
        }

        if ($request->filled('debtor')) {
            $debtor = trim($request->debtor);
            $query->where('full_name', 'LIKE', "%{$debtor}%");
        }

        $data = $query
            ->orderByRaw('
        CASE
            WHEN partners_restaurant_uuid IS NOT NULL THEN 1
            WHEN free_client_for_restaurant_uuid IS NOT NULL THEN 2
            ELSE 3
        END ASC,
        created_at DESC
    ')
            ->paginate($perPage, ['*'], 'page', $page);

        $globalDebtQuery = OrderMenuRestaurant::whereIn('regulation_status', [
            PaymentOrderMenusStatus::PARTIALLY_PAID->value,
            PaymentOrderMenusStatus::NOT_PAID->value,
            PaymentOrderMenusStatus::FACTURATE->value,
        ])
            ->whereHas('payment.regulations', $dateFilter);

        $allInvoicesForGlobalDebt = $globalDebtQuery->with('payment')->get();
        $totalSystemDebt = $allInvoicesForGlobalDebt->sum(function($item) {
            $totalOrder = $item->total_order ?? 0;
            $paidAmount = $item->payment?->paid_amount ?? 0;
            return max(0, $totalOrder - $paidAmount);
        });

        session()->save();

        return response()->json([
            'success'           => true,
            'data'              => $data->items(),
            'total_system_debt' => $totalSystemDebt,
            'current_page'      => $data->currentPage(),
            'last_page'         => $data->lastPage(),
            'per_page'          => $data->perPage(),
            'total'             => $data->total(),
        ]);
    }

    public function get_recouvrements_facture_for_clients(Request $request)
    {
        $auth = auth()->user();

        $date = now()->toDateString();
        if ($request->filled('date')) {
            try {
                $date = Carbon::createFromFormat('d-m-Y', $request->date)->toDateString();
            } catch (\Exception $e) {
                $date = Carbon::parse($request->date)->toDateString();
            }
        }
        $todayCarbon = Carbon::today();
        $today = $todayCarbon->format('d-m-Y');

        $perPage = (int) $request->input('limit', 25);
        $page = (int) $request->input('page', 1);

        $query = OrderMenuRestaurant::with([
            'restaurantTable:uuid,code,table_number',
            'creator:id,nom_utilisateur,email',
            'updater:id,nom_utilisateur,email',
            'validator:id,nom_utilisateur,email',
            'cancelor:id,nom_utilisateur,email',
            'partners_restaurant:uuid,code,full_name,amount_allocated,amount_allocated_total',
            'restaurant_room:uuid,code,rooms_number',
            'menu_restaurant:uuid,name,code,type_complement_boisson',
            'items.menu',
            'drinks.drinkConfig.product',
            'free_client_for_restaurant:uuid,code,full_name,cni_number_file,amount_allocated,amount_allocated_total',
            'payment.regulations.method'
        ]);

        if ($request->filled('recouvrements_status')) {
            $recouvrementStatus = $request->recouvrements_status;

            if ($recouvrementStatus === StatusRecouvrements::REGLE->value) {
                $query->where('regulation_status', PaymentOrderMenusStatus::PAID->value)
                    ->where('is_recouvrement', true);
            } elseif ($recouvrementStatus === StatusRecouvrements::NON_REGLE->value) {
                $query->whereIn('regulation_status', [
                    PaymentOrderMenusStatus::PARTIALLY_PAID->value,
                    PaymentOrderMenusStatus::NOT_PAID->value,
                    PaymentOrderMenusStatus::FACTURATE->value,
                ]);
            }
        } else {
            if ($request->filled('regulation_status')) {
                $statuses = is_array($request->regulation_status)
                    ? $request->regulation_status
                    : [$request->regulation_status];

                $allowedStatuses = array_intersect($statuses, [
                    PaymentOrderMenusStatus::PARTIALLY_PAID->value,
                    PaymentOrderMenusStatus::NOT_PAID->value,
                    PaymentOrderMenusStatus::FACTURATE->value,
                ]);

                $query->whereIn('regulation_status', empty($allowedStatuses) ? ['__none__'] : $allowedStatuses);
            } else {
                $query->whereIn('regulation_status', [
                    PaymentOrderMenusStatus::PARTIALLY_PAID->value,
                    PaymentOrderMenusStatus::NOT_PAID->value,
                    PaymentOrderMenusStatus::FACTURATE->value,
                ]);
            }
        }

        $query->whereDate('created_at', '<', $todayCarbon);

        if ($request->filled('client_type')) {
            $clientType = $request->client_type;

            if ($clientType === TypeClientsForPaiment::FREE->value) {
                $query->whereNotNull('free_client_for_restaurant_uuid');

                if ($request->filled('free_client_for_restaurant_uuid')) {
                    $query->where('free_client_for_restaurant_uuid', $request->free_client_for_restaurant_uuid);
                }
            }
            elseif ($clientType === TypeClientsForPaiment::PARTNER->value) {
                $query->whereNotNull('partners_restaurant_uuid');

                if ($request->filled('partners_restaurant_uuid')) {
                    $query->where('partners_restaurant_uuid', $request->partners_restaurant_uuid);
                }
            }
            elseif ($clientType === TypeClientsForPaiment::DEBTOR->value) {
                $query->whereNull('partners_restaurant_uuid')
                    ->whereNull('free_client_for_restaurant_uuid');
            }
        } else {
            if ($request->filled('free_client_for_restaurant_uuid')) {
                $query->where('free_client_for_restaurant_uuid', $request->free_client_for_restaurant_uuid);
            }

            if ($request->filled('partners_restaurant_uuid')) {
                $query->where('partners_restaurant_uuid', $request->partners_restaurant_uuid);
            }
        }

        if ($request->filled('invoice_code')) {
            $query->where('code', $request->invoice_code);
        }

        if ($request->filled('debtor')) {
            $debtor = trim($request->debtor);
            $query->where('full_name', 'LIKE', "%{$debtor}%");
        }

        $data = $query
            ->orderByRaw('
            CASE
                WHEN partners_restaurant_uuid IS NOT NULL THEN 1
                WHEN free_client_for_restaurant_uuid IS NOT NULL THEN 2
                ELSE 3
            END ASC,
            created_at DESC
        ')
            ->paginate($perPage, ['*'], 'page', $page);

        $globalDebtQuery = OrderMenuRestaurant::whereIn('regulation_status', [
            PaymentOrderMenusStatus::PARTIALLY_PAID->value,
            PaymentOrderMenusStatus::NOT_PAID->value,
            PaymentOrderMenusStatus::FACTURATE->value,
        ])
            ->whereDate('created_at', '<', $todayCarbon);

        $allInvoicesForGlobalDebt = $globalDebtQuery->with('payment')->get();
        $totalSystemDebt = $allInvoicesForGlobalDebt->sum(function($item) {
            $totalOrder = $item->total_order ?? 0;
            $paidAmount = $item->payment?->paid_amount ?? 0;
            return max(0, $totalOrder - $paidAmount);
        });

        session()->save();

        return response()->json([
            'success'           => true,
            'data'              => $data->items(),
            'total_system_debt' => $totalSystemDebt,
            'current_page'      => $data->currentPage(),
            'last_page'         => $data->lastPage(),
            'per_page'          => $data->perPage(),
            'total'             => $data->total(),
        ]);
    }

    public function addAllocation(Request $request)
    {
        $auth = auth()->user();

        $request->validate([
            'order_menu_restaurant_uuid' => 'required|uuid',
            'amount_allocated' => 'required|numeric|min:1',
        ]);

        $order = OrderMenuRestaurant::where('uuid', $request->order_menu_restaurant_uuid)->firstOrFail();

        $amount = $request->amount_allocated;

        $isPartner = !empty($order->partners_restaurant_uuid);
        $isFreeClient = !empty($order->free_client_for_restaurant_uuid);

        if ($isPartner || $isFreeClient) {

            if ($isPartner) {

                $partner = RestaurantPartner::where('uuid', $order->partners_restaurant_uuid)->first();

                if ($partner) {
                    $partner->amount_allocated = ($partner->amount_allocated ?? 0) + $amount;
                    $partner->amount_allocated_total = ($partner->amount_allocated_total ?? 0) + $amount;
                    $partner->save();
                }
            }

            if ($isFreeClient) {

                $freeClient = FreeClientRestaurant::where('uuid', $order->free_client_for_restaurant_uuid)->first();

                if ($freeClient) {
                    $freeClient->amount_allocated = ($freeClient->amount_allocated ?? 0) + $amount;
                    $freeClient->amount_allocated_total = ($freeClient->amount_allocated_total ?? 0) + $amount;
                    $freeClient->save();
                }
            }

        } else {


            $order->amount_allocated = ($order->amount_allocated ?? 0) + $amount;
            $order->updated_by = $auth->id;
            $order->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Arrhes ajoutées avec succès',
            'data' => $order
        ]);
    }


    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::export_orders
     * @code RESTAURANT,BAR
     * @permission_desc Exporter les commandes au format Excel
     */
    public function export_orders(Request $request)
    {
        $filter = OrderMenuRestaurantFilterData::fromRequestPassationsFilterData($request);

        $filename = 'LISTE-DES-COMMANDES-' . now()->format('dmY') . '.xlsx';
        $baseQuery = OrderMenuRestaurant::query();
        $ordersQuery = filter_orders_menu_restaurants($baseQuery, $filter, false);
        Excel::store(new OrderMenuRestaurantExport($ordersQuery), $filename, 'orders_menus_restaurants');

        return response()->json([
            "message"  => "Exportation des données effectuée avec succès",
            "filename" => $filename,
            "url"      => Storage::disk('orders_menus_restaurants')->url($filename)
        ]);
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::get_historics_recouvrements
     * @code RESTAURANT,BAR
     * @permission_desc Afficher l'historique de facturations des commandes
     */
    public function get_historics_recouvrements(Request $request)
    {
        $auth = auth()->user();

        $perPage = (int) $request->input('limit', 25);
        $page = (int) $request->input('page', 1);

        $startDate = null;
        $endDate = null;

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $startDate = Carbon::createFromFormat('d-m-Y', $request->start_date)->startOfDay()->toDateTimeString();
            $endDate = Carbon::createFromFormat('d-m-Y', $request->end_date)->endOfDay()->toDateTimeString();
        } elseif ($request->filled('date')) {
            $startDate = Carbon::createFromFormat('d-m-Y', $request->date)->startOfDay()->toDateTimeString();
            $endDate = Carbon::createFromFormat('d-m-Y', $request->date)->endOfDay()->toDateTimeString();
        } else {
            $startDate = now()->startOfDay()->toDateTimeString();
            $endDate = now()->endOfDay()->toDateTimeString();
        }

        $dateFilter = function ($subQuery) use ($request, $startDate, $endDate) {
            if ($request->filled('start_date') && $request->filled('end_date')) {
                $subQuery->whereBetween('created_at', [
                    Carbon::createFromFormat('d-m-Y', $request->start_date)->toDateString(),
                    Carbon::createFromFormat('d-m-Y', $request->end_date)->toDateString()
                ]);
            } elseif ($request->filled('date')) {
                $targetDate = Carbon::createFromFormat('d-m-Y', $request->date)->toDateString();
                $subQuery->whereDate('created_at', $targetDate);
            } else {
                $subQuery->whereDate('created_at', now()->toDateString());
            }
        };

        $query = OrderMenuRestaurant::with([
            'restaurantTable:uuid,code,table_number',
            'creator:id,nom_utilisateur,email',
            'updater:id,nom_utilisateur,email',
            'validator:id,nom_utilisateur,email',
            'cancelor:id,nom_utilisateur,email',
            'partners_restaurant:uuid,code,full_name,amount_allocated,amount_allocated_total',
            'restaurant_room:uuid,code,rooms_number',
            'menu_restaurant:uuid,name,code,type_complement_boisson',
            'items.menu',
            'drinks.drinkConfig.product',
            'free_client_for_restaurant:uuid,code,full_name,cni_number_file,amount_allocated,amount_allocated_total',
            'payment.regulations.method'
        ]);

        $query->whereBetween('created_at', [$startDate, $endDate]);

        if ($request->filled('client_type')) {
            $clientType = $request->client_type;

            if ($clientType === TypeClientsForPaiment::FREE->value) {
                $query->whereNotNull('free_client_for_restaurant_uuid');
                if ($request->filled('free_client_for_restaurant_uuid')) {
                    $query->where('free_client_for_restaurant_uuid', $request->free_client_for_restaurant_uuid);
                }
            } elseif ($clientType === TypeClientsForPaiment::PARTNER->value) {
                $query->whereNotNull('partners_restaurant_uuid');
                if ($request->filled('partners_restaurant_uuid')) {
                    $query->where('partners_restaurant_uuid', $request->partners_restaurant_uuid);
                }
            } elseif ($clientType === TypeClientsForPaiment::DEBTOR->value) {
                $query->whereNull('partners_restaurant_uuid')
                    ->whereNull('free_client_for_restaurant_uuid');
            }
        } else {
            if ($request->filled('free_client_for_restaurant_uuid')) {
                $query->where('free_client_for_restaurant_uuid', $request->free_client_for_restaurant_uuid);
            }
            if ($request->filled('partners_restaurant_uuid')) {
                $query->where('partners_restaurant_uuid', $request->partners_restaurant_uuid);
            }
        }

        if ($request->filled('invoice_code')) {
            $query->where('code', $request->invoice_code);
        }

        if ($request->filled('debtor')) {
            $debtor = trim($request->debtor);
            $query->where('full_name', 'LIKE', "%{$debtor}%");
        }

        $data = $query
            ->orderByRaw('
            CASE
                WHEN partners_restaurant_uuid IS NOT NULL THEN 1
                WHEN free_client_for_restaurant_uuid IS NOT NULL THEN 2
                ELSE 3
            END ASC,
            created_at DESC
        ')
            ->paginate($perPage, ['*'], 'page', $page);


        $totalSystemDebt = OrderMenuRestaurant::whereIn('regulation_status', [
            PaymentOrderMenusStatus::PARTIALLY_PAID->value,
            PaymentOrderMenusStatus::NOT_PAID->value,
            PaymentOrderMenusStatus::FACTURATE->value,
        ])
            ->whereHas('payment.regulations', $dateFilter)
            ->with('payment')
            ->get()
            ->sum(function($item) {
                $totalOrder = $item->total_order ?? 0;
                $paidAmount = $item->payment?->paid_amount ?? 0;
                return max(0, $totalOrder - $paidAmount);
            });

        session()->save();

        return response()->json([
            'success'           => true,
            'data'              => $data->items(),
            'total_system_debt' => $totalSystemDebt,
            'current_page'      => $data->currentPage(),
            'last_page'         => $data->lastPage(),
            'per_page'          => $data->perPage(),
            'total'             => $data->total(),
        ]);
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::getByItem
     * @code RESTAURANT
     * @permission_desc Afficher l'historique de facturation d'un menu
     */
    public function getByItem($orderUuid, $itemUuid): JsonResponse
    {
        $statistics = StatisticsOrderStatusMenuRestaurant::with([
            'order.items.menu:uuid,name',
            'order.items:uuid',
            'orderItem' => function ($query) {
                $query->select('uuid', 'order_menu_restaurant_uuid', 'status');
            },
            'orderItem.menu:uuid,name',
            'orderItem:uuid',
            'order:uuid,code',
            'creator:id,nom_utilisateur',
            'updater:id,nom_utilisateur',
            'make_transferred_by:id,nom_utilisateur',
            'make_in_preparation_by:id,nom_utilisateur',
            'make_rejected_by:id,nom_utilisateur',
            'make_delivered_by:id,nom_utilisateur',
            'make_ready_by:id,nom_utilisateur',
            'make_cancel_for_new_update_by:id,nom_utilisateur',
            'make_new_rejected_by:id,nom_utilisateur',
            'rejected_after_validation_by:id,nom_utilisateur',
            'make_defective_by:id,nom_utilisateur',
            'facturated_by:id,nom_utilisateur',
            'deleted_defective_by:id,nom_utilisateur'
        ])
            ->where('order_menu_restaurant_uuid', $orderUuid)
            ->where('order_menu_restaurant_item_uuid', $itemUuid)
            ->orderBy('created_at', 'desc')
            ->get();

        if ($statistics->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Aucune statistique trouvée pour cet item dans cette commande.'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Historique des statistiques de l\'item récupéré avec succès.',
            'data' => $statistics
        ]);
    }

    /**
     * Display a listing of the resource.
     * @permission OrderMenuRestaurantController::getByDrinks
     * @code BAR
     * @permission_desc Afficher l'historique de facturation d'une boisson
     */
    public function getByDrinks($orderUuid, $itemUuid): JsonResponse
    {
        $statistics = StatisticsOrderStatusDrink::with([
            'drink' => function ($query) {
                $query->select('uuid', 'order_menu_restaurant_uuid', 'drink_restaurant_uuid', 'status');
            },
            'drink.drinkConfig' => function ($query) {
                $query->select('uuid', 'product_uuid', 'drink_name');
            },
            'creator:id,nom_utilisateur',
            'updater:id,nom_utilisateur',
            'make_transferred_by:id,nom_utilisateur',
            'make_in_preparation_by:id,nom_utilisateur',
            'make_rejected_by:id,nom_utilisateur',
            'make_delivered_by:id,nom_utilisateur',
            'make_ready_by:id,nom_utilisateur',
            'make_cancel_for_new_update_by:id,nom_utilisateur',
            'make_new_rejected_by:id,nom_utilisateur',
            'rejected_after_validation_by:id,nom_utilisateur',
            'make_defective_by:id,nom_utilisateur',
            'facturated_by:id,nom_utilisateur',
            'deleted_defective_by:id,nom_utilisateur'
        ])
            ->where('order_menu_restaurant_uuid', $orderUuid)
            ->where('order_restaurant_drink_uuid', $itemUuid)
            ->orderBy('created_at', 'desc')
            ->get();

        if ($statistics->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Aucune statistique trouvée pour cette boisson dans cette commande.'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Historique des statistiques de la boisson récupéré avec succès.',
            'data' => $statistics
        ]);
    }









}
