<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class ActiveModuleScope implements Scope
{
    /**
     * Tableau des modules autorisés et des motifs de recherche associés.
     *
     * @var array<int, string>
     */
    private const ALLOWED_MODULES = [
        'RESTAURANT',
        'BAR',
    ];

    /**
     * Séparateurs acceptés lorsqu'une chaîne contient plusieurs modules.
     */
    private const MODULE_SEPARATORS = '/[\s,;|]+/';

    public function apply(Builder $builder, Model $model): void
    {
        if (app()->runningInConsole()) {
            return;
        }

        $activeModules = $this->resolveActiveModules();

        if ($activeModules === []) {
            return;
        }

        $column = $model->qualifyColumn('module');
        $patternsByModule = $this->buildSearchPatterns($activeModules);

        $builder->where(function (Builder $query) use ($column, $patternsByModule): void {
            foreach ($patternsByModule as $module => $patterns) {
                $query->orWhere(function (Builder $sub) use ($column, $module, $patterns): void {
                    $sub->where($column, $module);

                    foreach ($patterns as $pattern) {
                        $sub->orWhere($column, 'like', $pattern);
                    }
                });
            }
        });
    }

    /**
     * Construit le tableau des motifs LIKE par module.
     *
     * @param  array<int, string>  $modules
     * @return array<string, array<int, string>>
     */
    private function buildSearchPatterns(array $modules): array
    {
        $table = [];

        foreach ($modules as $module) {
            $table[$module] = [
                $module . ',%',
                '%,' . $module . ',%',
                '%,' . $module,
                '%"' . $module . '"%',
            ];
        }

        return $table;
    }

    /**
     * Résout le tableau des modules actifs depuis le conteneur et l'en-tête HTTP.
     *
     * @return array<int, string>
     */
    private function resolveActiveModules(): array
    {
        $sources = [
            app()->bound('active_module') ? app('active_module') : null,
            request()?->hasHeader('X-Module') ? request()->header('X-Module') : null,
        ];

        $tokens = [];

        foreach ($sources as $source) {
            if ($source !== null) {
                array_push($tokens, ...$this->extractTokens($source));
            }
        }

        $filtered = array_filter(
            array_unique($tokens),
            static fn (string $token): bool => in_array($token, self::ALLOWED_MODULES, true)
        );

        return array_values($filtered);
    }

    /**
     * Transforme une valeur (chaîne, tableau ou scalaire) en tableau de codes normalisés.
     *
     * @param  mixed  $value
     * @return array<int, string>
     */
    private function extractTokens(mixed $value): array
    {
        if (is_array($value)) {
            $items = [];
            foreach ($value as $entry) {
                array_push($items, ...$this->extractTokens($entry));
            }
            return $items;
        }

        if (! is_string($value) && ! is_numeric($value)) {
            return [];
        }

        $normalized = strtoupper(trim((string) $value));
        if ($normalized === '') {
            return [];
        }

        $rawParts = preg_split(self::MODULE_SEPARATORS, $normalized) ?: [];

        return array_values(array_filter(
            array_map(
                static fn (string $part): string => trim($part, " \t\n\r\0\x0B\"'[]"),
                $rawParts
            ),
            static fn (string $part): bool => $part !== ''
        ));
    }
}
