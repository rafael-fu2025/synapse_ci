<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\CurrentBranch;
use Closure;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;

/**
 * BranchModel ensures automatic, fail-closed branch data isolation.
 *
 * Automatically injects `branch_id` on insert AND applies a `<table>.branch_id = CurrentBranch::id()`
 * predicate on `find*()`, `update()`, and `delete()` unless:
 *  - the caller explicitly opted out for the next single query via `withoutBranchScope()`,
 *  - the caller already applied an explicit `scoped($branchId)` call, or
 *  - the query builder already contains a `branch_id` WHERE predicate.
 */
abstract class BranchModel extends Model
{
    protected bool $scopedByBranch = true;

    private bool $bypassBranchScopeOnce = false;
    private bool $explicitBranchScopedOnce = false;

    protected $beforeInsert = ['injectBranchId'];
    protected $beforeFind   = ['applyBranchScope'];
    protected $beforeUpdate = ['applyBranchScope'];
    protected $beforeDelete = ['applyBranchScope'];

    /**
     * Explicitly opt out of automatic branch scoping for the next single query.
     */
    public function withoutBranchScope(): static
    {
        $this->bypassBranchScopeOnce = true;

        return $this;
    }

    /**
     * Injects the active branch ID into the data array before insertion.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function injectBranchId(array $data): array
    {
        if ($this->scopedByBranch && isset($data['data']) && is_array($data['data'])) {
            if (! isset($data['data']['branch_id'])) {
                $data['data']['branch_id'] = CurrentBranch::id();
            }
        }

        return $data;
    }

    /**
     * Automatically applies the active branch predicate before find, update, and delete
     * operations when no explicit branch predicate or single-query opt-out was given.
     *
     * @param array<string, mixed> $eventData
     * @return array<string, mixed>
     */
    protected function applyBranchScope(array $eventData): array
    {
        $bypass = $this->bypassBranchScopeOnce;
        $explicit = $this->explicitBranchScopedOnce;
        $this->bypassBranchScopeOnce = false;
        $this->explicitBranchScopedOnce = false;

        if (! $this->scopedByBranch || $bypass || $explicit) {
            return $eventData;
        }

        $builder = $this->builder();
        if (! $this->builderHasBranchPredicate($builder)) {
            $builder->where($this->table . '.branch_id', CurrentBranch::id());
        }

        return $eventData;
    }

    /**
     * Scope builder queries to the active (or explicitly supplied) branch.
     *
     * @param int|null $branchId
     * @return static
     */
    public function scoped(?int $branchId = null): static
    {
        if ($this->scopedByBranch) {
            $bid = $branchId ?? CurrentBranch::id();
            $this->explicitBranchScopedOnce = true;
            $this->where($this->table . '.branch_id', $bid);
        }

        return $this;
    }

    private function builderHasBranchPredicate(BaseBuilder $builder): bool
    {
        /** @var list<array{condition?: mixed}> $wheres */
        $wheres = Closure::bind(
            static fn (BaseBuilder $b): array => $b->QBWhere,
            null,
            BaseBuilder::class
        )($builder);

        foreach ($wheres as $where) {
            $condition = $where['condition'] ?? '';
            if (is_string($condition) && preg_match('/\bbranch_id\b/i', $condition) === 1) {
                return true;
            }
        }

        return false;
    }
}
