<?php

namespace App\Http\Middleware;

use App\Models\License;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ResolveActiveModuleMiddleware
{
    private const ALLOWED_MODULES = ['RESTAURANT', 'BAR'];

    public function handle(Request $request, Closure $next): Response
    {
        $eligibleModules = $this->getEligibleModulesFromLicense();
        $requestedHeader = $request->header('X-Module');
        $requestedModule = ($requestedHeader !== null && trim((string) $requestedHeader) !== '')
            ? strtoupper(trim((string) $requestedHeader))
            : null;

        if ($requestedModule !== null) {
            if (! in_array($requestedModule, $eligibleModules, true)) {
                Log::warning('[ResolveActiveModuleMiddleware] Module non autorisé par la licence', [
                    'requested_module' => $requestedModule,
                    'eligible_modules' => $eligibleModules,
                    'path' => $request->path(),
                ]);

                return response()->json([
                    'message' => 'Module non autorisé par la licence active.',
                    'requested_module' => $requestedModule,
                    'allowed_modules' => $eligibleModules,
                ], 403);
            }

            $activeModule = $requestedModule;
        } else {
            $activeModule = count($eligibleModules) === 1 ? $eligibleModules[0] : null;
        }

        if ($activeModule !== null) {
            app()->instance('active_module', $activeModule);
            $request->attributes->set('active_module', $activeModule);
        }

        return $next($request);
    }

    private function getEligibleModulesFromLicense(): array
    {
        $license = License::query()
            ->where('status', 'active')
            ->latest('generated_at')
            ->first()
            ?? License::query()->latest('generated_at')->first();

        if (! $license) {
            return [];
        }

        $rawModules = is_array($license->modules)
            ? $license->modules
            : (is_array($d = json_decode((string) $license->modules, true)) ? $d : []);

        $entitlements = is_array($license->module_entitlements)
            ? $license->module_entitlements
            : (is_array($e = json_decode((string) $license->module_entitlements, true)) ? $e : []);

        $codesFromModules = array_map(
            fn ($m) => strtoupper(trim((string) $m)),
            $rawModules
        );

        $codesFromEntitlements = [];
        foreach ($entitlements as $item) {
            if (! is_array($item)) {
                continue;
            }

            $code = strtoupper(trim((string) ($item['code'] ?? '')));
            $status = strtoupper(trim((string) ($item['status'] ?? 'ACTIVE')));
            $revoked = filter_var($item['revoked'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $revocationStatus = strtoupper(trim((string) ($item['revocation_status'] ?? 'NOT_REVOKED')));

            if ($code !== '' && $status === 'ACTIVE' && ! $revoked && $revocationStatus !== 'REVOKED') {
                $codesFromEntitlements[] = $code;
            }
        }

        $allCodes = array_values(array_unique(array_merge($codesFromModules, $codesFromEntitlements)));

        return array_values(array_intersect(self::ALLOWED_MODULES, $allCodes));
    }
}
