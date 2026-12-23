<?php

namespace App\Http\Controllers;

use App\Models\ActivityLogSystem;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ActivityLogController extends Controller
{

    public function index(Request $request)
    {
        $perPage = (int) $request->input('limit', 25);
        $page = (int) $request->input('page', 1);

        $logs = ActivityLogSystem::with(['creator', 'updater'])
            ->when($request->filled('method'), fn ($q) => $q->where('method', strtoupper((string) $request->input('method'))))
            ->when($request->filled('module_code'), fn ($q) => $q->where('module_code', $request->input('module_code')))
            ->when($request->filled('status_code'), fn ($q) => $q->where('status_code', (int) $request->input('status_code')))
            ->when($request->filled('created_by'), fn ($q) => $q->where('created_by', $request->input('created_by')))
            ->when(
                $request->filled('date'),
                function ($q) use ($request) {
                    $date = Carbon::createFromFormat('d-m-Y', (string) $request->input('date'))->format('Y-m-d');
                    $q->whereDate('created_at', $date);
                },
                function ($q) use ($request) {
                    if ($request->filled('performed_at')) {
                        $date = Carbon::createFromFormat('d-m-Y', (string) $request->input('performed_at'))->format('Y-m-d');
                        $q->whereDate('performed_at', $date);
                    } else {
                        $q->whereDate('created_at', Carbon::today());
                    }
                }
            )
            ->when(trim((string) $request->input('search', '')), function ($q, $search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('description', 'like', "%{$search}%")
                        ->orWhere('permission', 'like', "%{$search}%")
                        ->orWhere('module_code', 'like', "%{$search}%")
                        ->orWhere('path', 'like', "%{$search}%")
                        ->orWhere('ip_address', 'like', "%{$search}%");
                });
            })
            ->orderBy('description', 'asc')
            ->orderByDesc('performed_at')
            ->orderByDesc('created_at')
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data'         => $logs->items(),
            'current_page' => $logs->currentPage(),
            'last_page'    => $logs->lastPage(),
            'total'        => $logs->total(),
        ]);
    }
}
