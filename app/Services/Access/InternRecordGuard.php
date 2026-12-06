<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Services\StudentInternService;
use CodeIgniter\Database\BaseBuilder;
use DomainException;

/**
 * Single authoritative rule for "a student intern must never act on their own subject record
 * from a staff workstation".
 *
 * Why this exists: the rule was previously re-implemented inline in four places
 * (WebAccessFilter, GuidanceAccessPolicy::assertCanReadCase, GuidanceIntakeService::assertNotInternSelfPerson,
 * GuidanceSafetyService::getSafetyHistory) and had already drifted — the three domain copies only
 * matched `guidance_intern`, while the HTTP boundary covered every intern role, and
 * GuidanceSafetyService::getSafetyAssessment() had no check at all.
 *
 * Division of responsibility:
 * - WebAccessFilter remains the fail-fast HTTP boundary guard for single-record URLs.
 * - This guard is invoked only at the narrow domain choke points the route filter cannot cover:
 *   collection/listing queries (a route filter cannot filter rows out of a list) and shared or
 *   decrypting domain entry points reachable from non-web callers (`api/v1/*`, internal services).
 *
 * Actors resolved through `GuidanceAccessPolicy::resolve()` / `GuidanceIntakeService::resolveGuidanceActor()`
 * must retain `person_id` for this guard to work; callers that narrow their own actor payload are
 * responsible for preserving it.
 */
final class InternRecordGuard
{
    /** @var list<string> Every role that must never act on its own subject record. */
    public const INTERN_ROLES = StudentInternService::INTERN_ROLES;

    /**
     * The intern's own person id when the actor is an intern with a linked person; null otherwise.
     *
     * Returns null for non-intern roles, for intern roles without a linked person, and for
     * null/CLI actors — in those cases the HTTP boundary remains the enforcing control.
     *
     * @param array<string, mixed>|null $actor
     */
    public static function selfPersonId(?array $actor): ?int
    {
        if ($actor === null) {
            return null;
        }

        $role = (string) ($actor['role'] ?? '');
        if (! in_array($role, self::INTERN_ROLES, true)) {
            return null;
        }

        $personId = (int) ($actor['person_id'] ?? 0);

        return $personId > 0 ? $personId : null;
    }

    /**
     * @param array<string, mixed>|null $actor
     * @throws DomainException 403 when the actor is an intern acting on their own subject record.
     */
    public static function assertNotSelf(?array $actor, ?int $subjectPersonId, string $message): void
    {
        $selfId = self::selfPersonId($actor);
        if ($selfId === null || $subjectPersonId === null || $subjectPersonId <= 0) {
            return;
        }

        if ($subjectPersonId === $selfId) {
            throw new DomainException($message, 403);
        }
    }

    /**
     * Exclude the intern's own subject rows from a listing query.
     *
     * Callers must apply this before counting totals so pagination cannot reveal that a hidden row
     * exists.
     *
     * @param array<string, mixed>|null $actor
     * @return bool True when a predicate was applied.
     */
    public static function excludeSelf(BaseBuilder $builder, ?array $actor, string $column): bool
    {
        $selfId = self::selfPersonId($actor);
        if ($selfId === null) {
            return false;
        }

        $builder->where($column . ' !=', $selfId);

        return true;
    }
}
