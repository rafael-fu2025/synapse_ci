<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\TeamCapabilities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Covers the role-derived tier ladder that replaced the flat "any member can do
 * anything" model. Authorization is intentionally role-derived rather than
 * permission-derived so that tests/feature/BackendRoleAuthorizationTest.php can keep
 * asserting Teams works with every role_permissions row stripped.
 */
final class TeamCapabilitiesTest extends TestCase
{
    public static function tiers(): iterable
    {
        yield 'clinic admin is manager' => ['clinic', 'clinic_admin', TeamCapabilities::TIER_MANAGER];
        yield 'clinic physician is lead' => ['clinic', 'clinic_physician', TeamCapabilities::TIER_LEAD];
        yield 'clinic staff is member' => ['clinic', 'clinic_staff', TeamCapabilities::TIER_MEMBER];
        yield 'clinic intern is trainee' => ['clinic', 'clinic_intern', TeamCapabilities::TIER_TRAINEE];
        yield 'guidance supervisor stays manager' => ['guidance', 'guidance_supervisor', TeamCapabilities::TIER_MANAGER];
        yield 'counsellor is member' => ['guidance', 'counsellor', TeamCapabilities::TIER_MEMBER];
        yield 'guidance intern is trainee' => ['guidance', 'guidance_intern', TeamCapabilities::TIER_TRAINEE];
        yield 'bmg admin is manager' => ['facilities', 'bmg_admin', TeamCapabilities::TIER_MANAGER];
        yield 'facilities op is member' => ['facilities', 'facilities_op', TeamCapabilities::TIER_MEMBER];
        yield 'bmg intern is trainee' => ['facilities', 'bmg_intern', TeamCapabilities::TIER_TRAINEE];
        yield 'superadmin is manager everywhere' => ['guidance', 'superadmin', TeamCapabilities::TIER_MANAGER];
    }

    #[DataProvider('tiers')]
    public function testTierMapping(string $unit, string $role, string $expected): void
    {
        $this->assertSame($expected, TeamCapabilities::tier($unit, $role));
    }

    public function testUnknownUnitIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(422);
        TeamCapabilities::tier('pharmacy', 'clinic_admin');
    }

    public function testUnknownRoleFallsBackToLowestTier(): void
    {
        // TeamAccess::rolesFor() gates membership to the known role list, so this is a
        // defence in depth: an unexpected role must never inherit authority.
        $this->assertSame(TeamCapabilities::TIER_TRAINEE, TeamCapabilities::tier('clinic', 'clinic_contractor'));
    }

    public function testRankIsOrdered(): void
    {
        $this->assertGreaterThan(TeamCapabilities::rank(TeamCapabilities::TIER_LEAD), TeamCapabilities::rank(TeamCapabilities::TIER_MANAGER));
        $this->assertGreaterThan(TeamCapabilities::rank(TeamCapabilities::TIER_MEMBER), TeamCapabilities::rank(TeamCapabilities::TIER_LEAD));
        $this->assertGreaterThan(TeamCapabilities::rank(TeamCapabilities::TIER_TRAINEE), TeamCapabilities::rank(TeamCapabilities::TIER_MEMBER));
    }

    public static function assignments(): iterable
    {
        // [unit, actorRole, actorId, targetId, targetRole, expected]
        yield 'manager may assign to anyone' => ['clinic', 'clinic_admin', 1, 2, 'clinic_admin', true];
        yield 'lead may assign to member' => ['clinic', 'clinic_physician', 1, 2, 'clinic_staff', true];
        yield 'lead may assign to trainee' => ['clinic', 'clinic_physician', 1, 2, 'clinic_intern', true];
        yield 'lead may assign to peer lead' => ['clinic', 'clinic_physician', 1, 2, 'clinic_physician', true];
        yield 'lead may not assign upward' => ['clinic', 'clinic_physician', 1, 2, 'clinic_admin', false];
        yield 'member may assign to peer' => ['clinic', 'clinic_staff', 1, 2, 'clinic_staff', true];
        yield 'member may assign to trainee' => ['clinic', 'clinic_staff', 1, 2, 'clinic_intern', true];
        yield 'member may not assign to lead' => ['clinic', 'clinic_staff', 1, 2, 'clinic_physician', false];
        yield 'member may not assign to manager' => ['clinic', 'clinic_staff', 1, 2, 'clinic_admin', false];
        yield 'trainee may not assign to peer' => ['clinic', 'clinic_intern', 1, 2, 'clinic_intern', false];
        yield 'trainee may not assign upward' => ['clinic', 'clinic_intern', 1, 2, 'clinic_admin', false];
        yield 'anyone may self-assign' => ['clinic', 'clinic_intern', 7, 7, 'clinic_intern', true];
        yield 'unassigned is always allowed' => ['clinic', 'clinic_intern', 1, null, null, true];
        yield 'unknown target role is refused' => ['clinic', 'clinic_admin', 1, 2, null, false];
    }

    #[DataProvider('assignments')]
    public function testAssignmentDirection(
        string $unit,
        string $actorRole,
        int $actorId,
        ?int $targetId,
        ?string $targetRole,
        bool $expected
    ): void {
        $this->assertSame($expected, TeamCapabilities::canAssignTo($unit, $actorRole, $actorId, $targetId, $targetRole));
    }

    public function testInternCannotCreateATaskForASupervisor(): void
    {
        // The case the tier model exists to prevent.
        $this->assertFalse(TeamCapabilities::canAssignTo('clinic', 'clinic_intern', 5, 9, 'clinic_admin'));
        $this->assertFalse(TeamCapabilities::canAssignTo('guidance', 'guidance_intern', 5, 9, 'guidance_supervisor'));
        $this->assertFalse(TeamCapabilities::canAssignTo('facilities', 'bmg_intern', 5, 9, 'bmg_admin'));
    }

    public function testAssigneeCannotRewriteAuthorityFields(): void
    {
        foreach (TeamCapabilities::AUTHORITY_FIELDS as $field) {
            $this->assertFalse(
                TeamCapabilities::canEditField('clinic', 'clinic_intern', $field, false, true),
                "assignee must not edit {$field}"
            );
            $this->assertFalse(
                TeamCapabilities::canEditField('clinic', 'clinic_staff', $field, false, true),
                "member assignee must not edit {$field}"
            );
            $this->assertTrue(
                TeamCapabilities::canEditField('clinic', 'clinic_admin', $field, false, false),
                "manager must be able to edit {$field}"
            );
        }
    }

    public function testAssigneeCanAlwaysWorkTheTask(): void
    {
        foreach (array_merge(TeamCapabilities::WORK_FIELDS, TeamCapabilities::CONTENT_FIELDS) as $field) {
            $this->assertTrue(
                TeamCapabilities::canEditField('clinic', 'clinic_intern', $field, false, true),
                "assignee must be able to edit {$field}"
            );
        }
    }

    public function testCreatorAtMemberTierMaySetAuthorityFields(): void
    {
        $this->assertTrue(TeamCapabilities::canEditField('clinic', 'clinic_staff', 'priority', true, false));
        $this->assertTrue(TeamCapabilities::canEditField('clinic', 'clinic_physician', 'due_date', true, false));
    }

    public function testTraineeCreatorCannotScheduleOwnWork(): void
    {
        // A trainee's self-task is their own work, not a request for someone else's time.
        foreach (TeamCapabilities::AUTHORITY_FIELDS as $field) {
            $this->assertFalse(
                TeamCapabilities::canEditField('clinic', 'clinic_intern', $field, true, true),
                "trainee creator must not edit {$field}"
            );
        }
        // ...but they can still write it up.
        $this->assertTrue(TeamCapabilities::canEditField('clinic', 'clinic_intern', 'title', true, true));
        $this->assertTrue(TeamCapabilities::canEditField('clinic', 'clinic_intern', 'description', true, true));
    }

    public function testUnknownFieldIsNeverEditable(): void
    {
        $this->assertFalse(TeamCapabilities::canEditField('clinic', 'clinic_admin', 'branch_id', true, true));
    }

    public function testCanEditFieldsRequiresEveryField(): void
    {
        $this->assertTrue(TeamCapabilities::canEditFields('clinic', 'clinic_admin', ['status', 'priority'], false, false));
        $this->assertFalse(TeamCapabilities::canEditFields('clinic', 'clinic_staff', ['status', 'priority'], false, true));
        $this->assertTrue(TeamCapabilities::canEditFields('clinic', 'clinic_staff', ['status', 'checklist'], false, true));
    }

    public function testTraineeCannotCreateEvents(): void
    {
        $this->assertFalse(TeamCapabilities::canCreateEvent('clinic', 'clinic_intern'));
        $this->assertFalse(TeamCapabilities::canCreateEvent('guidance', 'guidance_intern'));
        $this->assertFalse(TeamCapabilities::canCreateEvent('facilities', 'bmg_intern'));
        $this->assertTrue(TeamCapabilities::canCreateEvent('clinic', 'clinic_staff'));
        $this->assertTrue(TeamCapabilities::canCreateEvent('clinic', 'clinic_admin'));
    }

    public function testInviteFollowsAssignmentDirection(): void
    {
        $this->assertFalse(TeamCapabilities::canInvite('clinic', 'clinic_intern', 1, 2, 'clinic_admin'));
        $this->assertFalse(TeamCapabilities::canInvite('clinic', 'clinic_staff', 1, 2, 'clinic_physician'));
        $this->assertTrue(TeamCapabilities::canInvite('clinic', 'clinic_staff', 1, 2, 'clinic_staff'));
        $this->assertTrue(TeamCapabilities::canInvite('clinic', 'clinic_admin', 1, 2, 'clinic_admin'));
    }

    public function testOnlyManagersMayAnnounce(): void
    {
        $this->assertTrue(TeamCapabilities::canAnnounce('clinic', 'clinic_admin'));
        $this->assertTrue(TeamCapabilities::canAnnounce('guidance', 'guidance_supervisor'));
        $this->assertFalse(TeamCapabilities::canAnnounce('clinic', 'clinic_physician'));
        $this->assertFalse(TeamCapabilities::canAnnounce('clinic', 'clinic_staff'));
        $this->assertFalse(TeamCapabilities::canAnnounce('clinic', 'clinic_intern'));
    }

    public function testTraineePriorityIsCappedAtNormal(): void
    {
        $this->assertSame(['low', 'normal'], TeamCapabilities::allowedPriorities('clinic', 'clinic_intern'));
        $this->assertSame(['low', 'normal', 'high'], TeamCapabilities::allowedPriorities('clinic', 'clinic_staff'));
        $this->assertSame(['low', 'normal', 'high'], TeamCapabilities::allowedPriorities('clinic', 'clinic_admin'));
    }

    public function testAssertPriorityAllowedRejectsHighForTrainee(): void
    {
        TeamCapabilities::assertPriorityAllowed('clinic', 'clinic_intern', 'normal');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(403);
        TeamCapabilities::assertPriorityAllowed('clinic', 'clinic_intern', 'high');
    }

    public function testManagesRoleMatchesManagerTier(): void
    {
        $this->assertTrue(TeamCapabilities::isManager('clinic', 'clinic_admin'));
        $this->assertTrue(TeamCapabilities::isManager('guidance', 'guidance_supervisor'));
        $this->assertTrue(TeamCapabilities::isManager('facilities', 'bmg_admin'));
        $this->assertFalse(TeamCapabilities::isManager('clinic', 'clinic_physician'));
        $this->assertFalse(TeamCapabilities::isManager('clinic', 'clinic_staff'));
        $this->assertFalse(TeamCapabilities::isManager('clinic', 'clinic_intern'));
    }
}
