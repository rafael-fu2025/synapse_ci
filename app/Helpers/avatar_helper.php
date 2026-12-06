<?php

declare(strict_types=1);

use App\Services\StudentInternService;
use Config\Services;

if (! function_exists('synapse_person_photo_url')) {
    /**
     * Resolves a person's avatar URL through the shared DI-managed ProfilePhotoService
     * so views never instantiate services directly.
     */
    function synapse_person_photo_url(int $tenantId, int $personId): ?string
    {
        if ($tenantId <= 0 || $personId <= 0) {
            return null;
        }

        return Services::profilePhoto()->personPhotoUrl($tenantId, $personId);
    }
}

if (! function_exists('synapse_person_photo_exists')) {
    /**
     * Checks whether a person has an uploaded profile photo via the shared ProfilePhotoService.
     */
    function synapse_person_photo_exists(int $tenantId, int $personId): bool
    {
        if ($tenantId <= 0 || $personId <= 0) {
            return false;
        }

        return Services::profilePhoto()->exists($tenantId, $personId);
    }
}

if (! function_exists('synapse_active_intern_placement')) {
    /**
     * Resolves the active supervision placement for a signed-in intern user, preferring
     * the pre-populated session payload and falling back to the shared DI service.
     *
     * @param array<string, mixed> $internUser
     * @return array<string, mixed>|null
     */
    function synapse_active_intern_placement(array $internUser): ?array
    {
        if (is_array($internUser['intern_placement'] ?? null)) {
            return $internUser['intern_placement'];
        }

        $role = (string) ($internUser['role'] ?? '');
        $userId = (int) ($internUser['id'] ?? 0);
        $tenantId = (int) ($internUser['tenant_id'] ?? 0);
        if (! in_array($role, StudentInternService::INTERN_ROLES, true) || $userId <= 0 || $tenantId <= 0) {
            return null;
        }

        return Services::studentInternService()->activePlacementForUser($userId, $tenantId);
    }
}
