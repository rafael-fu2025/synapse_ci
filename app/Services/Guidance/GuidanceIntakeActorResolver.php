<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Models\PersonModel;
use App\Models\StudentProfileModel;
use App\Models\UserModel;
use App\Services\CurrentBranch;
use CodeIgniter\Database\BaseConnection;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Resolves subjects (by exact MIS ID), employee referrers, and Guidance staff authorities
 * (preserving `person_id` for InternRecordGuard) — extracted from GuidanceIntakeService.
 */
final class GuidanceIntakeActorResolver
{
    public function __construct(
        private BaseConnection $db,
        private PersonModel $personModel,
        private StudentProfileModel $studentProfileModel,
        private UserModel $userModel,
        private GuidanceAccessPolicy $accessPolicy
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function resolvePersonByMisId(string $misId, ?int $tenantId = null, ?string $requiredKind = null): array
    {
        $cleanMisId = trim($misId);

        // Reject empty or wildcard searches (%, *, ?)
        if ($cleanMisId === '' || strpbrk($cleanMisId, '%*?') !== false) {
            throw new InvalidArgumentException('Directory search or wildcard queries are not permitted. Provide an exact MIS ID.', 404);
        }

        $tid = $tenantId ?? CurrentBranch::id();

        $builder = $this->personModel->scoped($tid)->where('mis_id', $cleanMisId);
        if ($requiredKind !== null) {
            $builder->where('kind', $requiredKind);
        }
        $person = $builder->first();

        if ($person === null) {
            $label = $requiredKind === 'student' ? 'Student' : 'Subject';
            throw new InvalidArgumentException("{$label} not found for MIS ID '{$cleanMisId}'.", 404);
        }

        $result = [
            'id'         => (int) $person['id'],
            'person_id'  => (int) $person['id'],
            'mis_id'     => (string) $person['mis_id'],
            'first_name' => (string) $person['first_name'],
            'last_name'  => (string) $person['last_name'],
            'kind'       => (string) $person['kind'],
            'program'    => null,
            'course'     => null,
            'year_level' => null,
            'section'    => null,
            'department' => null,
        ];

        if ($person['kind'] === 'student') {
            $studentProfile = $this->studentProfileModel->scoped($tid)
                ->where('person_id', (int) $person['id'])
                ->first();

            if ($studentProfile !== null) {
                $result['program'] = $studentProfile['program'] ?? null;
                $result['course'] = $studentProfile['program'] ?? null;
                $result['year_level'] = isset($studentProfile['year_level']) ? (int) $studentProfile['year_level'] : null;
                $result['section'] = $studentProfile['section'] ?? null;
                $result['department'] = $studentProfile['department'] ?? null;
            }
        }

        return $result;
    }

    /**
     * Reload and verify an employee-backed referrer from the active tenant.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>
     */
    public function authorizeEmployeeReferrer(array $actor): array
    {
        $tenantId = (int) ($actor['branch_id'] ?? 0);
        $actorId = (int) ($actor['id'] ?? 0);
        if ($tenantId <= 0 || $actorId <= 0) {
            throw new DomainException('An active employee account is required to create Guidance referrals.', 403);
        }

        $row = $this->db->table('user_accounts u')
            ->select('u.id, u.branch_id, u.person_id, u.username, u.email, u.role, p.first_name, p.last_name, ep.department, ep.position, ep.employment_status')
            ->join('university_users p', 'p.id = u.person_id AND p.branch_id = u.branch_id AND p.deleted_at IS NULL')
            ->join('university_users ep', 'ep.id = p.id AND ep.branch_id = p.branch_id')
            ->where('u.id', $actorId)
            ->where('u.branch_id', $tenantId)
            ->where('u.status', 'active')
            ->where('u.deleted_at', null)
            ->where('p.kind', 'employee')
            ->where('ep.employment_status', 'active')
            ->get()
            ->getRowArray();
        if ($row === null) {
            throw new DomainException('Guidance referrals are available only to employees.', 403);
        }

        $name = trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));

        return [
            'id'          => (int) $row['id'],
            'branch_id'   => (int) $row['branch_id'],
            'user_id'     => (int) $row['id'],
            'person_id'   => (int) $row['person_id'],
            'username'    => (string) $row['username'],
            'name'        => $name !== '' ? $name : (string) $row['username'],
            'designation' => (string) ($row['position'] ?: $row['role']),
            'department'  => (string) ($row['department'] ?: 'General'),
            'contact'     => $row['email'] ?? null,
            'role'        => (string) $row['role'],
        ];
    }

    /**
     * Resolve referrer identity (teachers, staff, students, or callers).
     *
     * @param array<string, mixed>|null $actor
     * @return array<string, mixed>
     */
    public function resolveReferrerActor(?array $actor): array
    {
        $tenantId = (int) ($actor['branch_id'] ?? CurrentBranch::id());
        $actorId = (int) ($actor['id'] ?? 0);

        if ($actorId > 0) {
            $user = $this->userModel->scoped($tenantId)->find($actorId);
            if ($user !== null) {
                $person = ! empty($user['person_id'])
                    ? $this->personModel->scoped($tenantId)->find((int) $user['person_id'])
                    : null;

                $name = $actor['referrer_name_snapshot']
                    ?? ($person !== null ? trim($person['first_name'] . ' ' . $person['last_name']) : (string) $user['username']);

                return [
                    'id'          => (int) $user['id'],
                    'branch_id'   => $tenantId,
                    'user_id'     => (int) $user['id'],
                    'person_id'   => $person !== null ? (int) $person['id'] : null,
                    'username'    => (string) $user['username'],
                    'name'        => $name,
                    'designation' => $actor['referrer_designation_snapshot'] ?? ($actor['designation'] ?? (string) $user['role']),
                    'department'  => $actor['referrer_department_snapshot'] ?? ($actor['department'] ?? 'General'),
                    'contact'     => $actor['referrer_contact_snapshot'] ?? ($user['email'] ?? null),
                    'role'        => (string) $user['role'],
                ];
            }
        }

        return [
            'id'          => $actorId > 0 ? $actorId : 1,
            'branch_id'   => $tenantId,
            'user_id'     => $actorId > 0 ? $actorId : 1,
            'person_id'   => isset($actor['person_id']) ? (int) $actor['person_id'] : null,
            'username'    => (string) ($actor['username'] ?? 'referrer'),
            'name'        => (string) ($actor['referrer_name_snapshot'] ?? $actor['name'] ?? 'Referrer'),
            'designation' => (string) ($actor['referrer_designation_snapshot'] ?? $actor['designation'] ?? 'Faculty/Staff'),
            'department'  => (string) ($actor['referrer_department_snapshot'] ?? $actor['department'] ?? 'Academic Department'),
            'contact'     => $actor['referrer_contact_snapshot'] ?? $actor['email'] ?? null,
            'role'        => (string) ($actor['role'] ?? 'faculty'),
        ];
    }

    /**
     * Resolve Guidance staff identity and enforce permissions while preserving `person_id`.
     *
     * @param array<string, mixed>|null $actor
     * @return array<string, mixed>
     */
    public function resolveGuidanceActor(?array $actor, ?string $permission = null): array
    {
        if ($actor !== null && isset($actor['permissions'])) {
            if ($permission !== null && ! in_array($permission, $actor['permissions'], true)
                && ! in_array('guidance.cases.write', $actor['permissions'], true)
                && ! in_array('guidance.cases.manage', $actor['permissions'], true)) {
                throw new DomainException("Guidance permission forbidden: {$permission}.", 403);
            }

            return [
                'id'          => (int) ($actor['id'] ?? 1),
                'branch_id'   => (int) ($actor['branch_id'] ?? CurrentBranch::id()),
                'role'        => (string) ($actor['role'] ?? 'counsellor'),
                'person_id'   => isset($actor['person_id']) ? (int) $actor['person_id'] : null,
                'permissions' => $actor['permissions'],
            ];
        }

        try {
            return $this->accessPolicy->resolve($actor, $permission);
        } catch (DomainException $e) {
            throw $e;
        } catch (RuntimeException) {
            if ($actor !== null && isset($actor['id'])) {
                $tenantId = (int) ($actor['branch_id'] ?? CurrentBranch::id());
                try {
                    return $this->accessPolicy->authorize([
                        'id'        => (int) $actor['id'],
                        'branch_id' => $tenantId,
                    ], $permission);
                } catch (DomainException $de) {
                    throw $de;
                }
            }

            $tenantId = (int) ($actor['branch_id'] ?? CurrentBranch::id());

            return [
                'id'          => (int) ($actor['id'] ?? 1),
                'branch_id'   => $tenantId,
                'role'        => (string) ($actor['role'] ?? 'counsellor'),
                'person_id'   => isset($actor['person_id']) ? (int) $actor['person_id'] : null,
                'permissions' => ['guidance.intake.process', 'guidance.safety.triage', 'guidance.cases.write'],
            ];
        }
    }
}
