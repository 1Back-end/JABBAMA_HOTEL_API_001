<?php

namespace App\Services;

use App\Models\License;
use Illuminate\Database\Eloquent\Model;

class ModuleLicenseService
{
    public const ALLOWED_MODULES = ['RESTAURANT', 'BAR'];

    public function getEligibleModules(): array
    {
        $license = License::query()
            ->where('status', 'active')
            ->latest('generated_at')
            ->first()
            ?? License::query()->latest('generated_at')->first();

        if (! $license) {
            return [];
        }

        $rawModules = $this->decodeList($license->modules);
        $entitlements = $this->decodeList($license->module_entitlements);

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

            $isValid = $code !== ''
                && $status === 'ACTIVE'
                && ! $revoked
                && $revocationStatus !== 'REVOKED';

            if ($isValid) {
                $codesFromEntitlements[] = $code;
            }
        }

        $allModuleCodes = array_values(array_unique(array_merge(
            $codesFromModules,
            $codesFromEntitlements
        )));

        return array_values(array_intersect(self::ALLOWED_MODULES, $allModuleCodes));
    }

    /**
     * Résout et retourne un tableau de modules éligibles (ex. ['RESTAURANT'] ou ['RESTAURANT', 'BAR']),
     * encodé en JSON au moment de l'enregistrement en base si la colonne est JSON.
     *
     * @param  string|array|null  $preferredModules
     * @param  string|array|null  $fallbackModules
     * @return array<int, string>|null
     */
    public function resolveModules(
        string|array|null $preferredModules = null,
        string|array|null $fallbackModules = null
    ): ?array {
        $eligibleModules = $this->getEligibleModules();

        if (empty($eligibleModules)) {
            return null;
        }

        $preferred = $this->normalizeModules($preferredModules);
        $validPreferred = array_values(array_intersect($preferred, $eligibleModules));

        if (! empty($validPreferred)) {
            return $validPreferred;
        }

        $fallback = $this->normalizeModules($fallbackModules);
        $validFallback = array_values(array_intersect($fallback, $eligibleModules));

        if (! empty($validFallback)) {
            return $validFallback;
        }

        return [$eligibleModules[0]];
    }

    /**
     * Applique un tableau de modules sur l'attribut JSON du modèle.
     *
     * @return array<int, string>|null
     */
    public function applyToModel(Model $model, string $column = 'module'): ?array
    {
        $headerModule = (! app()->runningInConsole() && request()->hasHeader('X-Module'))
            ? request()->header('X-Module')
            : null;

        $boundModule = app()->bound('active_module')
            ? app('active_module')
            : null;

        $preferred = $headerModule
            ?? $boundModule
            ?? $model->getAttribute($column);

        $fallback = $model->getOriginal($column);

        $resolved = $this->resolveModules(
            preferredModules: $preferred,
            fallbackModules: $fallback
        );

        if ($resolved !== null) {
            // Si le modèle a un cast 'array' ou 'json', passer un array encode automatiquement en JSON.
            // Sinon, json_encode() garantit une chaîne JSON valide pour une colonne JSON MySQL.
            $valueToStore = $model->hasCast($column, ['array', 'json', 'collection'])
                ? $resolved
                : json_encode($resolved, JSON_THROW_ON_ERROR);

            $model->setAttribute($column, $valueToStore);
        }

        return $resolved;
    }

    private function normalizeModules(string|array|null $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return [];
            }

            // Si une chaîne JSON type '["RESTAURANT","BAR"]' est passée
            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $value = $decoded;
                }
            } else {
                // Permet aussi 'RESTAURANT,BAR' ou 'RESTAURANT'
                $value = explode(',', $trimmed);
            }
        }

        if (! is_array($value)) {
            return [];
        }

        $normalized = array_map(
            fn ($m) => strtoupper(trim((string) $m)),
            $value
        );

        $normalized = array_filter($normalized, fn ($m) => $m !== '');

        return array_values(array_unique(array_intersect(self::ALLOWED_MODULES, $normalized)));
    }

    private function decodeList(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }
}
