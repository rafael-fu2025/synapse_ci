<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Libraries\TablePage;
use InvalidArgumentException;

/** HTTP-facing use cases; no endpoint is contacted from this service. */
final class InsightApplication
{
    private readonly Profile $profile;
    private readonly InsightStore $store;
    private readonly ClinicSnapshotBuilder $collector;
    private readonly DeploymentControl $control;
    private readonly DepartmentSnapshotBuilder $departmentCollector;

    public function __construct(?Profile $profile = null, ?InsightStore $store = null, ?ClinicSnapshotBuilder $collector = null, ?DeploymentControl $control = null,
        private readonly string $unit = 'clinic', ?DepartmentSnapshotBuilder $departmentCollector = null)
    {
        $this->profile = $profile ?? Profile::fromConfig();
        $this->store = $store ?? new InsightStore();
        $this->collector = $collector ?? new ClinicSnapshotBuilder(threshold: $this->profile->config->minimumContributors);
        $this->control = $control ?? new DeploymentControl();
        $this->departmentCollector = $departmentCollector ?? new DepartmentSnapshotBuilder(threshold: $this->profile->config->minimumContributors);
        if (AnalysisCatalog::forUnit($this->unit) === []) { throw new AiFailure('invalid_request', 422); }
    }

    /** Only web read cursors and a fixed review-status scope; workstation scope remains path-owned. */
    public static function panelQuery(array $query): array
    {
        if (array_diff(array_keys($query), ['insights_page', 'insights_per_page', 'jobs_page', 'jobs_per_page', 'insights_status']) !== []) {
            throw new AiFailure('invalid_request', 422);
        }
        $status = array_key_exists('insights_status', $query) ? $query['insights_status'] : 'all';
        if (!is_string($status) || !in_array($status, ['all', 'draft', 'reviewed', 'rejected'], true)) {
            throw new AiFailure('invalid_request', 422);
        }
        try {
            $insights = TablePage::forList($query, 'insights_page', 'insights_per_page', 20);
            $jobs = TablePage::forList($query, 'jobs_page', 'jobs_per_page', 20);
        } catch (InvalidArgumentException) {
            throw new AiFailure('invalid_request', 422);
        }
        return ['insights_page' => $insights->page, 'insights_per_page' => $insights->perPage,
            'jobs_page' => $jobs->page, 'jobs_per_page' => $jobs->perPage, 'insights_status' => $status];
    }

    public function panel(array $actor, array $query = []): array
    {
        $this->authorize($actor, 'ai.insights.read');
        $query = self::panelQuery($query);
        $insightsPage = TablePage::forList($query, 'insights_page', 'insights_per_page', 20);
        $jobsPage = TablePage::forList($query, 'jobs_page', 'jobs_per_page', 20);
        $data = ['unit' => $this->unit, 'analyses' => AnalysisCatalog::forUnit($this->unit),
            'basePath' => match ($this->unit) {
                'guidance' => 'guidance/insights', 'bmg' => 'facilities/insights', default => 'clinic/insights',
            },
            'profile' => $this->profile->publicStatus(), 'ready' => false, 'reason' => null,
            'jobs' => [], 'insights' => [], 'recoverableSnapshots' => [], 'canGenerate' => false, 'canReview' => false, 'canApprove' => false,
            'insightPagination' => $insightsPage->metadata(0, 0), 'jobPagination' => $jobsPage->metadata(0, 0),
            'insightCounts' => ['total' => 0, 'draft' => 0, 'accepted' => 0, 'approved' => 0, 'reviewed' => 0, 'rejected' => 0],
            'jobCounts' => ['total' => 0, 'active' => 0, 'pending' => 0, 'older_active' => 0, 'history' => 0],
            'panelQuery' => $query];
        foreach (['canGenerate' => 'ai.insights.generate', 'canReview' => 'ai.insights.review', 'canApprove' => 'ai.insights.approve'] as $key => $permission) {
            try { $this->authorize($actor, $permission); $data[$key] = true; }
            catch (AiFailure $error) {
                /* A hidden action is not an authorization substitute. Denial is the expected outcome
                   here, so this stays at debug; the class is logged so a real fault stays visible. */
                \App\Services\Logging\SafeExceptionLogger::log($error, 'ai.insight.authorize_probe', [
                    'permission' => $permission,
                ], 'debug');
            }
        }
        try {
            $this->assertAnalyticsAllowed((int) $actor['branch_id']);
            if (!$this->store->ready()) { throw new AiFailure('store_unavailable'); }
            $revision = $this->profile->revision();
            $jobs = $this->store->listJobsPage((int) $actor['branch_id'], $this->unit, $jobsPage, profileRevision: $revision);
            $data['jobs'] = $jobs['rows'];
            $data['jobPagination'] = $jobs['pagination'];
            $data['jobCounts'] = $jobs['counts'];
            $data['panelQuery']['jobs_page'] = $jobs['pagination']['page'];
            if ($data['canGenerate'] && $this->store->supportsRecovery()) {
                $data['recoverableSnapshots'] = $this->store->listRecoverableSnapshots((int) $actor['branch_id'], $this->unit);
            }
            $insights = $this->store->listInsightsPage((int) $actor['branch_id'], $this->unit, $insightsPage, status: $query['insights_status']);
            $data['insights'] = $insights['rows'];
            $data['insightPagination'] = $insights['pagination'];
            $data['insightCounts'] = $insights['counts'];
            $data['panelQuery']['insights_page'] = $insights['pagination']['page'];
            foreach ($data['insights'] as &$row) {
                $row['current_policy'] = ($row['draft']['provenance']['profile_revision'] ?? null) === $revision
                    && PipelineProvenance::matches($row['draft']['provenance']['pipeline_digest'] ?? null);
            }
            unset($row);
            $data['ready'] = true;
            try {
                $this->profile->assertDispatchAllowed((int) $actor['branch_id'], $this->unit);
                (new InsightGenerator($this->profile))->assertProfile($this->profile);
                $this->control->assertAllowed($this->profile, (int) $actor['branch_id'], $this->unit);
            } catch (AiFailure $error) { $data['reason'] = $error->reason; }
        } catch (AiFailure $error) { $data['ready'] = false; $data['reason'] = $error->reason; }
        return $data;
    }

    /** A local, explicit baseline action; never runs during dashboard reads or polling. */
    public function prepare(array $actor, ?string $analysis = null): array
    {
        return $this->prepareSnapshot($actor, $analysis)['payload'];
    }

    private function prepareSnapshot(array $actor, ?string $analysis): array
    {
        $this->authorize($actor, 'ai.insights.generate');
        $analysis = $this->analysis($analysis);
        $this->assertAnalyticsAllowed((int) $actor['branch_id']);
        if (!$this->store->ready() || ($analysis !== 'clinic.activity' && !$this->store->supportsAnalysisScope())) {
            throw new AiFailure('store_unavailable');
        }
        $payload = $analysis === 'clinic.activity' ? $this->collector->build((int) $actor['branch_id'])
            : $this->departmentCollector->build((int) $actor['branch_id'], $analysis);
        return $this->store->saveSnapshot((int) $actor['branch_id'], $this->unit, $payload);
    }

    public function generate(array $actor, ?string $analysis = null): array
    {
        $this->authorize($actor, 'ai.insights.generate');
        $analysis = $this->analysis($analysis);
        $this->profile->assertDispatchAllowed((int) $actor['branch_id'], $this->unit);
        (new InsightGenerator($this->profile))->assertProfile($this->profile);
        $this->control->assertAllowed($this->profile, (int) $actor['branch_id'], $this->unit);
        $snapshot = $this->prepareSnapshot($actor, $analysis);
        return $this->store->enqueue((int) $actor['branch_id'], $this->unit, $snapshot['id'], (int) $actor['id'],
            $this->profile->revision(), $this->profile->config->model, $this->profile->config->dailyRequestLimit);
    }

    public function review(array $actor, int $id, int $version, string $decision): void
    {
        $permission = $decision === 'approve' ? 'ai.insights.approve' : 'ai.insights.review';
        $this->authorize($actor, $permission);
        $this->assertAnalyticsAllowed((int) $actor['branch_id']);
        $row = $this->store->getInsight((int) $actor['branch_id'], $this->unit, $id);
        if ($decision !== 'reject') {
            if (($row['draft']['provenance']['profile_revision'] ?? null) !== $this->profile->revision()) {
                throw new AiFailure('endpoint_changed', 409);
            }
            if (!PipelineProvenance::matches($row['draft']['provenance']['pipeline_digest'] ?? null)) {
                throw new AiFailure('pipeline_changed', 409);
            }
        }
        if ($decision === 'approve' && ($row['draft']['programs'] ?? []) === []) {
            throw new AiFailure('invalid_review_transition', 409);
        }
        $this->store->review((int) $actor['branch_id'], $this->unit, $id, (int) $actor['id'], $version, $decision);
    }

    /** Explicit recovery renews only identical current-window evidence, never changed releases. */
    public function recover(array $actor, ?string $analysis = null): array
    {
        $this->authorize($actor, 'ai.insights.generate');
        $analysis = $this->analysis($analysis);
        $this->assertAnalyticsAllowed((int) $actor['branch_id']);
        $payload = $analysis === 'clinic.activity' ? $this->collector->build((int) $actor['branch_id'])
            : $this->departmentCollector->build((int) $actor['branch_id'], $analysis);
        return $this->store->recoverSnapshot((int) $actor['branch_id'], $this->unit, $payload, (int) $actor['id'])['payload'];
    }

    public function retry(array $actor, int $id): array
    {
        $this->authorize($actor, 'ai.insights.generate');
        $this->assertAnalyticsAllowed((int) $actor['branch_id']);
        $this->profile->assertDispatchAllowed((int) $actor['branch_id'], $this->unit);
        (new InsightGenerator($this->profile))->assertProfile($this->profile);
        $this->control->assertAllowed($this->profile, (int) $actor['branch_id'], $this->unit);
        return $this->store->retry((int) $actor['branch_id'], $this->unit, $id, (int) $actor['id'],
            $this->profile->revision(), $this->profile->config->model, $this->profile->config->dailyRequestLimit);
    }

    public function cancel(array $actor, int $id): void
    {
        $this->authorize($actor, 'ai.insights.generate');
        $this->assertAnalyticsAllowed((int) $actor['branch_id']);
        $this->store->cancel((int) $actor['branch_id'], $this->unit, $id);
    }

    private function analysis(?string $analysis): string
    {
        $analysis ??= AnalysisCatalog::forUnit($this->unit)[0]['code'];
        if (AnalysisCatalog::get($analysis)['unit'] !== $this->unit) { throw new AiFailure('invalid_request', 422); }
        return $analysis;
    }

    private function authorize(array $actor, string $permission): void
    {
        AiAccess::assertActor($actor, (int) ($actor['branch_id'] ?? 0), $permission, $this->unit);
        $source = AnalysisCatalog::forUnit($this->unit)[0]['permission'];
        if ($permission === 'ai.insights.generate' && !in_array($source, $actor['permissions'] ?? [], true)) {
            throw new AiFailure('access_denied', 403);
        }
    }

    private function assertAnalyticsAllowed(int $tenantId): void
    {
        $this->profile->assertUnchanged();
        $c = $this->profile->config;
        if (!$c->governanceApproved) { throw new AiFailure('governance_required'); }
        if (!in_array($this->unit, $this->profile->approvedUnits(), true)) { throw new AiFailure('unit_not_approved'); }
        if (!in_array((string) $tenantId, Profile::csv($c->approvedTenants), true)) { throw new AiFailure('tenant_not_approved'); }
        if (!hash_equals($this->profile->revision(), $c->approvedRevision)) { throw new AiFailure('revision_not_approved'); }
    }
}
