<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\CurrentTenant;
use Closure;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;

/**
 * TenantModel ensures automatic, fail-closed multi-tenant data isolation.
 *
 * Automatically injects `tenant_id` on insert AND applies a `<table>.tenant_id = CurrentTenant::id()`
 * predicate on `find*()`, `update()`, and `delete()` unless:
 *  - the caller explicitly opted out for the next single query via `withoutTenantScope()`,
 *  - the caller already applied an explicit `scoped($tenantId)` call, or
 *  - the query builder already contains a `tenant_id` WHERE predicate.
 */
abstract class TenantModel extends Model
{
    protected bool $scopedByTenant = true;

    private bool $bypassTenantScopeOnce = false;
    private bool $explicitTenantScopedOnce = false;

    protected $beforeInsert = ['injectTenantId'];
    protected $beforeFind   = ['applyTenantScope'];
    protected $beforeUpdate = ['applyTenantScope'];
    protected $beforeDelete = ['applyTenantScope'];

    /**
     * Explicitly opt out of automatic tenant scoping for the next single query.
     * The bypass flag is consumed immediately on the next operation so a model
     * instance can never stay silently unscoped across calls.
     */
    public function withoutTenantScope(): static
    {
        $this->bypassTenantScopeOnce = true;

        return $this;
    }

    /**
     * Injects the active tenant ID into the data array before insertion.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function injectTenantId(array $data): array
    {
        if ($this->scopedByTenant && isset($data['data']) && is_array($data['data'])) {
            if (! isset($data['data']['tenant_id'])) {
                $data['data']['tenant_id'] = CurrentTenant::id();
            }
        }

        return $data;
    }

    /**
     * Automatically applies the active tenant predicate before find, update, and delete
     * operations when no explicit tenant predicate or single-query opt-out was given.
     *
     * @param array<string, mixed> $eventData
     * @return array<string, mixed>
     */
    protected function applyTenantScope(array $eventData): array
    {
        $bypass = $this->bypassTenantScopeOnce;
        $explicit = $this->explicitTenantScopedOnce;
        $this->bypassTenantScopeOnce = false;
        $this->explicitTenantScopedOnce = false;

        if (! $this->scopedByTenant || $bypass || $explicit) {
            return $eventData;
        }

        $builder = $this->builder();
        if (! $this->builderHasTenantPredicate($builder)) {
            $builder->where($this->table . '.tenant_id', CurrentTenant::id());
        }

        return $eventData;
    }

    /**
     * Scope builder queries to the active (or explicitly supplied) tenant.
     *
     * @param int|null $tenantId
     * @return static
     */
    public function scoped(?int $tenantId = null): static
    {
        if ($this->scopedByTenant) {
            $tid = $tenantId ?? CurrentTenant::id();
            $this->explicitTenantScopedOnce = true;
            $this->where($this->table . '.tenant_id', $tid);
        }

        return $this;
    }

    private function builderHasTenantPredicate(BaseBuilder $builder): bool
    {
        /** @var list<array{condition?: mixed}> $wheres */
        $wheres = Closure::bind(
            static fn (BaseBuilder $b): array => $b->QBWhere,
            null,
            BaseBuilder::class
        )($builder);

        foreach ($wheres as $where) {
            $condition = $where['condition'] ?? '';
            if (is_string($condition) && preg_match('/\btenant_id\b/i', $condition) === 1) {
                return true;
            }
        }

        return false;
    }
}
