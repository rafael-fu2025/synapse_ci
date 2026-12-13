<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;

/** Builds additive mobile Personal/Work entitlements from authoritative TeamAccess. */
final class TeamEntitlements
{
    private BaseConnection $db;

    public function __construct(private TeamAccess $access, private bool $workspaceEnabled, ?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    /** @return array{personal:array{enabled:bool},work:array{enabled:bool,units:list<array<string,mixed>>}} */
    public function forIdentity(array $identity): array
    {
        return [
            'personal' => ['enabled' => $this->personalEnabled($identity)],
            'work' => $this->work($identity),
        ];
    }

    private function personalEnabled(array $identity): bool
    {
        $personId = (int) ($identity['person_id'] ?? 0);
        $tenantId = (int) ($identity['branch_id'] ?? 0);
        return $personId > 0 && $tenantId > 0
            && $this->db->table('university_users')->where('id', $personId)->where('branch_id', $tenantId)
                ->whereIn('kind', ['student', 'employee'])->where('deleted_at', null)->countAllResults() === 1;
    }

    /** @return array{enabled:bool,units:list<array<string,mixed>>} */
    private function work(array $identity = []): array
    {
        if (!$this->workspaceEnabled) {
            return ['enabled' => false, 'units' => []];
        }
        $permissions = is_array($identity['permissions'] ?? null) ? $identity['permissions'] : [];
        $units = [];
        foreach ([
            'clinic' => 'Clinic',
            'guidance' => 'Guidance',
            'facilities' => 'BMG Facilities',
        ] as $unit => $label) {
            try {
                $actor = $this->access->actor($unit);
            } catch (\RuntimeException $error) {
                if ($error->getCode() === 403) {
                    continue;
                }
                throw $error;
            }
            $features = [
                'team_board' => true,
                'my_tasks' => true,
                'team_chat' => true,
                'team_calendar' => true,
            ];
            if ($unit === 'facilities'
                && PortalContext::isRolePermitted((string) $actor['role'], PortalContext::PORTAL_BMG)
                && in_array('facilities.read', $permissions, true)) {
                $features['bmg_operations'] = true;
            }
            $units[] = [
                'unit' => $unit,
                'label' => $label,
                'can_manage' => TeamAccess::managesRole($unit, (string) $actor['role']),
                'features' => $features,
            ];
        }
        return ['enabled' => $units !== [], 'units' => $units];
    }
}
