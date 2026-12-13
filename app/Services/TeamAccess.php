<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Api\ApiContext;
use App\Services\Database\SchemaCapabilities;
use Closure;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use RuntimeException;

/**
 * Authoritative Team Workspace access independent of HTTP transport.
 *
 * Browser callers use the refreshed session identity by default. Bearer API
 * callers must opt in through bearer(), which reads ApiContext. In both cases
 * only the identity's id and branch_id select the actor; role and other grants
 * are reloaded from the database. CurrentBranch is never an authority here.
 */
final class TeamAccess
{
    public const UNITS = ['clinic', 'guidance', 'facilities'];

    private BaseConnection $db;
    private Closure $identitySource;

    /** @param null|callable():?array<string,mixed> $identitySource */
    public function __construct(?callable $identitySource = null, ?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
        $this->identitySource = Closure::fromCallable($identitySource
            ?? static fn (): ?array => (new AuthenticatedUser())->current());
    }

    public static function bearer(?BaseConnection $db = null): self
    {
        return new self(static fn (): array => ApiContext::identity(), $db);
    }

    /**
     * @return array{
     *   actor:array<string,mixed>,
     *   members:list<array{id:int,name:string,role:string,tier:string}>,
     *   canManage:bool,
     *   tier:string,
     *   tierRank:int,
     *   canCreateEvent:bool,
     *   canAnnounce:bool,
     *   allowedPriorities:list<string>
     * }
     */
    public function context(string $unit, bool $lock = false): array
    {
        $actor = $this->actor($unit, $lock);
        $role = (string) $actor['role'];
        $tier = TeamCapabilities::tier($unit, $role);
        return [
            'actor' => $actor,
            'members' => $this->members($unit, $actor),
            'canManage' => TeamCapabilities::isManager($unit, $role),
            'tier' => $tier,
            'tierRank' => TeamCapabilities::rank($tier),
            'canCreateEvent' => TeamCapabilities::canCreateEvent($unit, $role),
            'canAnnounce' => TeamCapabilities::canAnnounce($unit, $role),
            'allowedPriorities' => TeamCapabilities::allowedPriorities($unit, $role),
        ];
    }

    /**
     * Reload the transport identity from its tenant and optionally lock its
     * tenant/user rows. Call with $lock=true only inside a write transaction.
     *
     * @return array<string,mixed>
     */
    public function actor(string $unit, bool $lock = false): array
    {
        $roles = self::rolesFor($unit);
        $actor = $this->authoritativeIdentity($lock);
        if (!in_array($actor['role'] ?? null, $roles, true)) {
            throw new RuntimeException('Department membership required.', 403);
        }
        return $actor;
    }

    /** @return list<array{id:int,name:string,role:string,tier:string}> */
    public function members(string $unit, array $actor): array
    {
        $roles = self::rolesFor($unit);
        $tenantId = self::positiveId($actor['branch_id'] ?? null);
        if ($tenantId === null) {
            throw new RuntimeException('Authentication required.', 401);
        }
        $builder = $this->db->table('user_accounts u')->select('u.id,u.username,u.role')
            ->where('u.branch_id', $tenantId)->where('u.status', 'active')->where('u.deleted_at', null)
            ->whereIn('u.role', $roles);
        $names = SchemaCapabilities::hasColumns($this->db, 'university_users', ['id', 'branch_id', 'first_name', 'last_name', 'deleted_at'])
            && SchemaCapabilities::fieldExists($this->db, 'person_id', 'user_accounts');
        if ($names) {
            $builder->select('p.first_name,p.last_name')->join('university_users p',
                'p.id = u.person_id AND p.branch_id = u.branch_id AND p.deleted_at IS NULL', 'left');
        }
        $members = [];
        foreach ($builder->orderBy('u.id', 'ASC')->get()->getResultArray() as $row) {
            $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
            $role = (string) $row['role'];
            $members[] = [
                'id' => (int) $row['id'],
                'name' => $name !== '' ? $name : (string) $row['username'],
                'role' => $role,
                'tier' => TeamCapabilities::tier($unit, $role),
            ];
        }
        return $members;
    }

    /** @return array<int,string> Map of user_id => team-scoped photo URL for members with an uploaded photo. */
    public function memberPhotos(string $unit, array $actor, array $extraUserIds = []): array
    {
        $tenantId = self::positiveId($actor['branch_id'] ?? null);
        if ($tenantId === null || !SchemaCapabilities::fieldExists($this->db, 'person_id', 'user_accounts')) {
            return [];
        }
        $ids = [];
        foreach ($this->members($unit, $actor) as $member) {
            if (($uid = self::positiveId($member['id'] ?? null)) !== null) {
                $ids[$uid] = true;
            }
        }
        foreach ($extraUserIds as $raw) {
            if (($uid = self::positiveId($raw)) !== null) {
                $ids[$uid] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $photos = new ProfilePhotoService();
        $map = [];
        $rows = $this->db->table('user_accounts')
            ->select('id, person_id')
            ->where('branch_id', $tenantId)
            ->where('deleted_at', null)
            ->where('person_id IS NOT NULL', null, false)
            ->whereIn('id', array_keys($ids))
            ->get()->getResultArray();
        foreach ($rows as $row) {
            $url = $photos->teamMemberPhotoUrl($tenantId, (int) ($row['person_id'] ?? 0), $unit, (int) $row['id']);
            if ($url !== null) {
                $map[(int) $row['id']] = $url;
            }
        }
        return $map;
    }

    /** @return array{branch_id:int,person_id:int,person:array<string,mixed>}|null */
    public function memberPhotoTarget(string $unit, array $actor, int $userId): ?array
    {
        $roles = self::rolesFor($unit);
        $tenantId = self::positiveId($actor['branch_id'] ?? null);
        if ($tenantId === null || $userId <= 0 || !SchemaCapabilities::fieldExists($this->db, 'person_id', 'user_accounts')) {
            return null;
        }
        $builder = $this->db->table('user_accounts u')
            ->select('u.id, u.username, u.person_id')
            ->where('u.branch_id', $tenantId)
            ->where('u.id', $userId)
            ->where('u.deleted_at', null)
            ->whereIn('u.role', $roles);
        if (SchemaCapabilities::hasColumns($this->db, 'university_users', ['id', 'branch_id', 'first_name', 'last_name', 'deleted_at'])) {
            $builder->select('p.first_name, p.last_name')
                ->join('university_users p', 'p.id = u.person_id AND p.branch_id = u.branch_id AND p.deleted_at IS NULL', 'left');
        }
        $row = $builder->get()->getRowArray();
        if ($row === null) {
            return null;
        }
        return [
            'branch_id' => $tenantId,
            'person_id' => (int) ($row['person_id'] ?? 0),
            'person' => $row,
        ];
    }

    /** @return list<string> */
    public static function rolesFor(string $unit): array
    {
        if (!in_array($unit, self::UNITS, true)) {
            throw new RuntimeException('Invalid team department.', 422);
        }
        return PortalContext::allowedRoles($unit === 'facilities' ? PortalContext::PORTAL_BMG : $unit);
    }

    /**
     * Manager tier membership. Retained for callers that only need the binary
     * administrator answer; new code should use TeamCapabilities::tier() so the
     * lead/member/trainee rungs are visible.
     */
    public static function managesRole(string $unit, string $role): bool
    {
        self::rolesFor($unit);
        return TeamCapabilities::isManager($unit, $role);
    }

    /** True when the actor holds archive read/manage scope for this department. */
    public static function canViewArchived(string $unit, array $actor): bool
    {
        $perms = is_array($actor['permissions'] ?? null) ? $actor['permissions'] : [];
        $scope = (new \App\Services\Archive\ArchiveAccessPolicy())->allowedScope($actor);
        return in_array($actor['role'] ?? '', \App\Services\Archive\ArchiveAccessPolicy::ROLES_MAIN, true)
            && in_array($unit, $scope['units'] ?? [], true)
            && (($actor['role'] ?? '') === 'superadmin'
                || in_array('archive.read', $perms, true)
                || in_array('archive.manage', $perms, true));
    }

    /** True when the actor holds archive manage (archive/restore) scope for this department. */
    public static function canArchive(string $unit, array $actor): bool
    {
        $scope = (new \App\Services\Archive\ArchiveAccessPolicy())->allowedScope($actor);
        return in_array($actor['role'] ?? '', \App\Services\Archive\ArchiveAccessPolicy::ROLES_MAIN, true)
            && (bool) ($scope['can_manage'] ?? false)
            && in_array($unit, $scope['units'] ?? [], true);
    }

    /** @return array<string,mixed> */
    public function authoritativeIdentity(bool $lock = false): array
    {
        $source = ($this->identitySource)();
        if (!is_array($source)) {
            throw new RuntimeException('Authentication required.', 401);
        }
        $id = self::positiveId($source['id'] ?? null);
        $tenantId = self::positiveId($source['branch_id'] ?? null);
        if ($id === null || $tenantId === null) {
            throw new RuntimeException('Authentication required.', 401);
        }

        $tenant = $this->row($this->db->table('branches')->where('id', $tenantId)
            ->where('is_active', 1)->where('deleted_at', null), $lock);
        $user = $this->row($this->db->table('user_accounts')->where('id', $id)->where('branch_id', $tenantId)
            ->where('status', 'active')->where('deleted_at', null), $lock);
        if ($tenant === null || $user === null) {
            throw new RuntimeException('Authentication required.', 401);
        }

        // forIdentity applies the same person/role invariants used by browser and token authentication.
        $actor = (new AuthenticatedUser())->forIdentity($id, $tenantId);
        if ($actor === null || (string) ($actor['role'] ?? '') !== (string) $user['role']) {
            throw new RuntimeException('Authentication required.', 401);
        }
        return $actor;
    }

    /** @return array<string,mixed>|null */
    private function row(BaseBuilder $builder, bool $lock): ?array
    {
        return $lock && $this->db->DBDriver === 'MySQLi'
            ? $this->db->query($builder->getCompiledSelect() . ' FOR UPDATE')->getRowArray()
            : $builder->get()->getRowArray();
    }

    private static function positiveId(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : (int) $id;
    }
}
