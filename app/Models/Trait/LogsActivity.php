<?php

namespace App\Models\Trait;

use App\Models\ActivityLogSystem;

trait LogsActivity
{
    protected function logBusinessAction(
        string $description,
        ?string $reference = null,
        ?string $entityType = null,
        ?string $entityUuid = null,
        ?string $permission = null,
        int $statusCode = 200
    ): ?ActivityLogSystem {
        return ActivityLogSystem::logAction(
            description: $description,
            permission: $permission,
            moduleCode: static::auditModuleCode(),
            statusCode: $statusCode,
            reference: $reference,
            entityType: $entityType,
            entityUuid: $entityUuid
        );
    }

    /**
     * Chaque contrôleur doit retourner son code module (ex: STOCK_ADJUSTMENT, ORDER, SUPPLY).
     */
    abstract protected static function auditModuleCode(): string;
}
