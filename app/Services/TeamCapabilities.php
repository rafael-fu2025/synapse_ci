<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Role-derived capability ladder for the Team Workspace.
 *
 * Team authorization is deliberately role-derived rather than permission-derived:
 * there are no `teams.*` permissions in the RBAC model, and
 * tests/feature/BackendRoleAuthorizationTest.php asserts Teams keeps working when
 * every role_permissions row is stripped. Tiers therefore come from the role name
 * alone, and both the web and bearer API surfaces inherit them through the
 * services that call this class.
 *
 * Assignment never travels upward: an actor may only assign to a member at their
 * own tier or below. Trainees may only create self-tasks.
 */
final class TeamCapabilities
{
    public const TIER_MANAGER = 'manager';
    public const TIER_LEAD = 'lead';
    public const TIER_MEMBER = 'member';
    public const TIER_TRAINEE = 'trainee';

    /** @var array<string, array<string, string>> unit => role => tier */
    private const TIERS = [
        'clinic' => [
            'superadmin'        => self::TIER_MANAGER,
            'clinic_admin'      => self::TIER_MANAGER,
            'clinic_physician'  => self::TIER_LEAD,
            'clinic_staff'      => self::TIER_MEMBER,
            'clinic_intern'     => self::TIER_TRAINEE,
        ],
        'guidance' => [
            'superadmin'           => self::TIER_MANAGER,
            'guidance_admin'       => self::TIER_MANAGER,
            'guidance_supervisor'  => self::TIER_MANAGER,
            'counsellor'           => self::TIER_MEMBER,
            'guidance_intern'      => self::TIER_TRAINEE,
        ],
        'facilities' => [
            'superadmin'      => self::TIER_MANAGER,
            'bmg_admin'       => self::TIER_MANAGER,
            'facilities_op'   => self::TIER_MEMBER,
            'bmg_intern'      => self::TIER_TRAINEE,
        ],
    ];

    /** @var array<string, int> */
    private const RANK = [
        self::TIER_TRAINEE => 0,
        self::TIER_MEMBER  => 1,
        self::TIER_LEAD    => 2,
        self::TIER_MANAGER => 3,
    ];

    /**
     * Fields any worker may change on a task they can edit: progress only.
     * @var list<string>
     */
    public const WORK_FIELDS = ['status', 'checklist'];

    /**
     * Fields that describe the work itself. Editable by anyone who can work the task,
     * so a trainee can still write up a task they created.
     * @var list<string>
     */
    public const CONTENT_FIELDS = ['title', 'description'];

    /**
     * Fields that carry authority over someone else's time: who does it, how urgent,
     * and when it is due. Manager, or a creator at member tier or above — never the
     * assignee alone, and never a trainee even on their own task.
     * @var list<string>
     */
    public const AUTHORITY_FIELDS = ['priority', 'due_date', 'assignee_user_id'];

    /** Highest priority a tier may set on a task it creates. */
    private const MAX_PRIORITY = [
        self::TIER_TRAINEE => 'normal',
        self::TIER_MEMBER  => 'high',
        self::TIER_LEAD    => 'high',
        self::TIER_MANAGER => 'high',
    ];

    private const PRIORITY_RANK = ['low' => 0, 'normal' => 1, 'high' => 2];

    public static function tier(string $unit, string $role): string
    {
        $tiers = self::TIERS[$unit] ?? null;
        if ($tiers === null) {
            throw new RuntimeException('Invalid team department.', 422);
        }
        // Unknown-but-member roles cannot occur: TeamAccess::rolesFor() gates membership
        // to the same role list. Fall back to the lowest tier rather than granting authority.
        return $tiers[$role] ?? self::TIER_TRAINEE;
    }

    public static function rank(string $tier): int
    {
        return self::RANK[$tier] ?? 0;
    }

    public static function isManager(string $unit, string $role): bool
    {
        return self::tier($unit, $role) === self::TIER_MANAGER;
    }

    /** Everyone in the unit may create a task; trainees are limited to self-tasks by canAssignTo(). */
    public static function canCreateTask(string $unit, string $role): bool
    {
        self::tier($unit, $role);
        return true;
    }

    /**
     * Assignment direction: an actor may target their own tier or below, never above.
     * A trainee may only target themselves — their work comes from assignment, so they
     * cannot create work for anyone else, peer or not. An unassigned task is always
     * allowed; it is a triage item, not an instruction to anyone.
     */
    public static function canAssignTo(
        string $unit,
        string $actorRole,
        int $actorId,
        ?int $targetId,
        ?string $targetRole
    ): bool {
        if ($targetId === null) {
            return true;
        }
        if ($targetId === $actorId) {
            return true;
        }
        if ($targetRole === null) {
            return false;
        }
        $actorTier = self::tier($unit, $actorRole);
        if ($actorTier === self::TIER_TRAINEE) {
            return false;
        }
        return self::rank($actorTier) >= self::rank(self::tier($unit, $targetRole));
    }

    /**
     * Field-level authority.
     *
     * Progress and content fields follow the existing canEdit rule (manager, creator or
     * assignee). Authority fields are manager, or a creator at member tier or above — so
     * an assignee can no longer downgrade a superior's priority, move the deadline or
     * hand the task off, and a trainee cannot schedule their own work.
     */
    public static function canEditField(
        string $unit,
        string $actorRole,
        string $field,
        bool $isCreator,
        bool $isAssignee
    ): bool {
        $manager = self::isManager($unit, $actorRole);
        if (in_array($field, self::WORK_FIELDS, true) || in_array($field, self::CONTENT_FIELDS, true)) {
            return $manager || $isCreator || $isAssignee;
        }
        if (in_array($field, self::AUTHORITY_FIELDS, true)) {
            return $manager || ($isCreator && self::rank(self::tier($unit, $actorRole)) >= self::RANK[self::TIER_MEMBER]);
        }
        return false;
    }

    /** @param list<string> $fields */
    public static function canEditFields(
        string $unit,
        string $actorRole,
        array $fields,
        bool $isCreator,
        bool $isAssignee
    ): bool {
        foreach ($fields as $field) {
            if (!self::canEditField($unit, $actorRole, $field, $isCreator, $isAssignee)) {
                return false;
            }
        }
        return true;
    }

    /**
     * True when the actor may change the authority fields as well as work the task.
     * Drives whether the edit form exposes priority, due date and assignee.
     */
    public static function canEditAuthority(string $unit, string $actorRole, bool $isCreator): bool
    {
        if (self::isManager($unit, $actorRole)) {
            return true;
        }
        return $isCreator && self::rank(self::tier($unit, $actorRole)) >= self::RANK[self::TIER_MEMBER];
    }

    /** Trainees and members may not schedule department-wide events. */
    public static function canCreateEvent(string $unit, string $role): bool
    {
        return self::rank(self::tier($unit, $role)) >= self::RANK[self::TIER_MEMBER];
    }

    /** Same direction rule as task assignment, applied to event participants. */
    public static function canInvite(
        string $unit,
        string $actorRole,
        int $actorId,
        int $targetId,
        string $targetRole
    ): bool {
        return self::canAssignTo($unit, $actorRole, $actorId, $targetId, $targetRole);
    }

    /** Only managers may post an announcement to the department channel. */
    public static function canAnnounce(string $unit, string $role): bool
    {
        return self::isManager($unit, $role);
    }

    /** @return list<string> priorities the tier may set, lowest first */
    public static function allowedPriorities(string $unit, string $role): array
    {
        $max = self::MAX_PRIORITY[self::tier($unit, $role)] ?? 'normal';
        $limit = self::PRIORITY_RANK[$max];
        return array_values(array_filter(
            array_keys(self::PRIORITY_RANK),
            static fn (string $priority): bool => self::PRIORITY_RANK[$priority] <= $limit
        ));
    }

    public static function assertPriorityAllowed(string $unit, string $role, string $priority): void
    {
        if (!in_array($priority, self::allowedPriorities($unit, $role), true)) {
            throw new RuntimeException('Your workstation role cannot set that priority.', 403);
        }
    }
}
