<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Services\Database\SchemaCapabilities;
use App\Services\Scheduling\SchedulingClock;
use CodeIgniter\Database\BaseConnection;

/**
 * Dynamic per-intern capability catalog and permission resolver.
 *
 * Baseline front-desk access (queue Call, Skip/Recall, walk-in ticket creation, schedule view)
 * is always included for active intern placements. Optional capabilities are explicitly granted
 * per placement in Intern Management and intersected with hard safety boundaries:
 * - Interns can never mark queue tickets complete, seal encounters, or access their own records.
 * - Guidance interns are strictly barred from confidential cases, counseling notes, intake
 *   narratives, referrals, call slips, and clinical/psychosocial forms.
 */
final class InternCapabilities
{
    public const CLINIC_PATIENTS_READ      = 'clinic_patients_read';
    public const CLINIC_ENCOUNTERS_DRAFT   = 'clinic_encounters_draft';
    public const CLINIC_INVENTORY_READ     = 'clinic_inventory_read';
    public const CLINIC_INVENTORY_DISPENSE = 'clinic_inventory_dispense';
    public const CLINIC_INVENTORY_RECEIVE  = 'clinic_inventory_receive';
    public const CLINIC_ISOLATION_READ     = 'clinic_isolation_read';
    public const CLINIC_TEAMS              = 'clinic_teams';

    public const GUIDANCE_TEAMS            = 'guidance_teams';

    /** @var array<string, list<string>> */
    private const BASELINE_PERMISSIONS = [
        'clinic' => [
            'clinic.queue.read',
            'clinic.queue.manage',
            'clinic.appointments.read',
        ],
        'guidance' => [
            'guidance.queue.read',
            'guidance.queue.manage',
            'guidance.schedule.read',
        ],
        'bmg' => [
            'facilities.read',
            'facilities.manage',
        ],
    ];

    /**
     * Toggleable capabilities grouped by unit.
     *
     * @var array<string, array<string, array{label: string, category: string, description: string, permissions: list<string>}>>
     */
    private const CATALOG = [
        'clinic' => [
            self::CLINIC_PATIENTS_READ => [
                'label'       => 'View Patient Directory & Charts',
                'category'    => 'Clinical Read',
                'description' => 'Look up patients and view read-only visit history & clearances (own record always excluded).',
                'permissions' => ['clinic.patients.read', 'clinic.clearances.read'],
            ],
            self::CLINIC_ENCOUNTERS_DRAFT => [
                'label'       => 'Open Chart & Record Vitals / Draft Notes',
                'category'    => 'Clinical Assist',
                'description' => 'Open encounters from the queue, enter Triage & Vitals and draft notes, and send for Attending Review (cannot seal).',
                'permissions' => ['clinic.encounters.read', 'clinic.encounters.create', 'clinic.encounters.write', 'clinic.patients.read'],
            ],
            self::CLINIC_INVENTORY_READ => [
                'label'       => 'View Inventory & Stock Alerts',
                'category'    => 'Inventory Read',
                'description' => 'View medicine catalog, batch expiry dates, and low-stock alerts (read-only).',
                'permissions' => ['clinic.inventory.read'],
            ],
            self::CLINIC_INVENTORY_DISPENSE => [
                'label'       => 'Dispense Medicine (Supervised)',
                'category'    => 'Dispensing',
                'description' => 'Select FEFO batches and record medicine dispensing during an active encounter under staff supervision.',
                'permissions' => ['clinic.inventory.read', 'clinic.inventory.dispense'],
            ],
            self::CLINIC_INVENTORY_RECEIVE => [
                'label'       => 'Receive / Add Medicine Stock',
                'category'    => 'Inventory Write',
                'description' => 'Receive new medicine batches into inventory (cannot void ledger entries or delete medicines).',
                'permissions' => ['clinic.inventory.read', 'clinic.inventory.receive'],
            ],
            self::CLINIC_ISOLATION_READ => [
                'label'       => 'View Communicable Isolation Watch',
                'category'    => 'Isolation Read',
                'description' => 'View active isolation/communicable disease watchlist (read-only; cannot log or clear cases).',
                'permissions' => ['clinic.isolation.read'],
            ],
            self::CLINIC_TEAMS => [
                'label'       => 'Clinic Team Board (Trainee)',
                'category'    => 'Teams',
                'description' => 'View Clinic Team tasks, comment, and self-assign trainee tasks.',
                'permissions' => ['teams.clinic.access'],
            ],
        ],
        'guidance' => [
            self::GUIDANCE_TEAMS => [
                'label'       => 'Guidance Team Board (Trainee)',
                'category'    => 'Teams',
                'description' => 'View internal Guidance office/event tasks, comment, and self-assign trainee tasks (no student clinical records).',
                'permissions' => ['teams.guidance.access'],
            ],
        ],
        'bmg' => [],
    ];

    /**
     * @return array<string, array<string, array{label: string, category: string, description: string, permissions: list<string>}>>
     */
    public static function catalogByUnit(): array
    {
        return self::CATALOG;
    }

    /**
     * @return array<string, array{label: string, category: string, description: string, permissions: list<string>}>
     */
    public static function catalogForUnit(string $unit): array
    {
        return self::CATALOG[$unit] ?? [];
    }

    public static function unitForRole(string $role): ?string
    {
        return match ($role) {
            'clinic_intern'   => 'clinic',
            'guidance_intern' => 'guidance',
            'bmg_intern'      => 'bmg',
            default           => null,
        };
    }

    public static function isInternRole(string $role): bool
    {
        return self::unitForRole($role) !== null;
    }

    /**
     * Validate and normalize submitted capability keys for a unit.
     *
     * @return list<string>
     */
    public static function normalize(string $unit, mixed $raw): array
    {
        $allowed = self::CATALOG[$unit] ?? [];
        if ($allowed === [] || ! is_array($raw)) {
            return [];
        }

        $selected = [];
        foreach ($raw as $item) {
            if (! is_string($item)) {
                continue;
            }
            $key = trim($item);
            if (isset($allowed[$key])) {
                $selected[$key] = true;
            }
        }

        // Preserve catalog order for deterministic JSON & audit diffs.
        $ordered = [];
        foreach (array_keys($allowed) as $key) {
            if (isset($selected[$key])) {
                $ordered[] = $key;
            }
        }

        return $ordered;
    }

    /**
     * Decode stored JSON capabilities for a unit.
     *
     * @return list<string>
     */
    public static function decode(mixed $stored, string $unit): array
    {
        if (is_array($stored)) {
            return self::normalize($unit, $stored);
        }
        if (! is_string($stored) || trim($stored) === '') {
            return [];
        }
        $decoded = json_decode($stored, true);

        return is_array($decoded) ? self::normalize($unit, $decoded) : [];
    }

    /**
     * Encode normalized capabilities for storage in `unit_staff.granted_capabilities`.
     *
     * @param list<string> $capabilities
     */
    public static function encode(string $unit, array $capabilities): string
    {
        return (string) json_encode(self::normalize($unit, $capabilities), JSON_UNESCAPED_SLASHES);
    }

    /**
     * Compute effective RBAC permission codes for an intern role and active placement.
     *
     * @param array<string, mixed>|null $placement
     * @return list<string>
     */
    public static function effectivePermissions(string $role, ?array $placement): array
    {
        $unit = self::unitForRole($role);
        if ($unit === null) {
            return [];
        }

        $perms = self::BASELINE_PERMISSIONS[$unit] ?? [];
        $granted = is_array($placement)
            ? self::decode($placement['granted_capabilities'] ?? null, $unit)
            : [];

        $catalog = self::CATALOG[$unit] ?? [];
        foreach ($granted as $capKey) {
            if (isset($catalog[$capKey])) {
                foreach ($catalog[$capKey]['permissions'] as $code) {
                    $perms[] = $code;
                }
            }
        }

        return array_values(array_unique($perms));
    }

    /**
     * Check whether a session user array holds a specific intern capability.
     * Non-intern roles return false (they use standard staff RBAC).
     *
     * @param array<string, mixed>|null $actor
     */
    public static function has(?array $actor, string $capability): bool
    {
        if (! is_array($actor)) {
            return false;
        }
        $role = (string) ($actor['role'] ?? '');
        $unit = self::unitForRole($role);
        if ($unit === null) {
            return false;
        }

        if (isset($actor['intern_capabilities']) && is_array($actor['intern_capabilities'])) {
            return in_array($capability, $actor['intern_capabilities'], true);
        }

        if (isset($actor['intern_placement']) && is_array($actor['intern_placement'])) {
            $caps = self::decode($actor['intern_placement']['granted_capabilities'] ?? null, $unit);
            return in_array($capability, $caps, true);
        }

        return false;
    }

    /**
     * Resolve active granted capabilities for an intern directly from `unit_staff`.
     *
     * @return list<string>
     */
    public static function grantedForUser(BaseConnection $db, int $userId, string $role, int $branchId): array
    {
        $unit = self::unitForRole($role);
        if ($unit === null || $userId <= 0 || $branchId <= 0) {
            return [];
        }
        if (! SchemaCapabilities::tableExists($db, 'unit_staff')
            || ! SchemaCapabilities::fieldExists($db, 'granted_capabilities', 'unit_staff')) {
            return [];
        }

        $now = SchedulingClock::now()->format('Y-m-d H:i:s');
        $row = $db->table('unit_staff')
            ->select('granted_capabilities')
            ->where('staff_kind', 'intern')
            ->where('branch_id', $branchId)
            ->where('user_id', $userId)
            ->where('unit', $unit)
            ->where('status', 'active')
            ->where('starts_at <=', $now)
            ->where('ends_at >', $now)
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();

        if (! is_array($row)) {
            return [];
        }

        return self::decode($row['granted_capabilities'] ?? null, $unit);
    }

    /**
     * Resolve effective permission codes for an intern directly from `unit_staff`.
     *
     * @return list<string>
     */
    public static function effectivePermissionsForUser(BaseConnection $db, int $userId, string $role, int $branchId): array
    {
        $unit = self::unitForRole($role);
        if ($unit === null) {
            return [];
        }

        $granted = self::grantedForUser($db, $userId, $role, $branchId);

        return self::effectivePermissions($role, ['granted_capabilities' => $granted]);
    }
}
