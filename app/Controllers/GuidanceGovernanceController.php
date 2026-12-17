<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\TablePage;
use App\Services\AuthenticatedUser;
use App\Services\Guidance\GuidanceAccessPolicy;
use App\Services\Guidance\GuidancePractitionerService;
use Closure;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class GuidanceGovernanceController extends BaseController
{
    private GuidancePractitionerService $practitionerService;
    private GuidanceAccessPolicy $accessPolicy;
    private BaseConnection $db;
    private ?Closure $actorResolver = null;

    public function __construct(
        ?GuidancePractitionerService $practitionerService = null,
        ?GuidanceAccessPolicy $accessPolicy = null,
        ?BaseConnection $db = null,
        ?callable $actorResolver = null
    ) {
        $this->db                  = $db ?? Database::connect();
        $this->practitionerService = $practitionerService ?? new GuidancePractitionerService(db: $this->db);
        $this->accessPolicy        = $accessPolicy ?? new GuidanceAccessPolicy(db: $this->db);
        $this->actorResolver       = $actorResolver !== null ? Closure::fromCallable($actorResolver) : null;
    }

    /**
     * GET guidance/governance/practitioners
     * Lists practitioner credential profiles and active supervision assignments.
     */
    public function practitioners()
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');

        try {
            $actor    = $this->freshActor('guidance.cases.read');
            $role     = (string) ($actor['role'] ?? '');
            $perms    = is_array($actor['permissions'] ?? null) ? $actor['permissions'] : [];
            $canReadPractitioners = in_array($role, ['superadmin', 'guidance_admin', 'guidance_supervisor'], true)
                || in_array('guidance.disclosures.govern', $perms, true)
                || in_array('guidance.cases.reassign', $perms, true);
            if (!$canReadPractitioners) {
                throw new DomainException('Practitioner credential management is restricted to guidance administrators and supervisors.', 403);
            }
            $tenantId = (int) $actor['branch_id'];
            $query = $this->request->getGet();
            $profilesPage = TablePage::forList($query, 'profiles_page');
            $supervisionPage = TablePage::forList($query, 'supervision_page');

            $profilesBuilder = $this->db->table('unit_staff gp')
                ->select('gp.*, u.username, u.email, u.role as user_role, u.status as user_status, p.first_name, p.last_name, p.mis_id')
                ->join('user_accounts u', 'u.id = gp.user_id AND u.branch_id = gp.branch_id')
                ->join('university_users p', 'p.id = u.person_id AND p.branch_id = u.branch_id AND p.deleted_at IS NULL', 'left')
                ->where('gp.branch_id', $tenantId)
                ->where('gp.staff_kind', 'practitioner')
                ->where('u.deleted_at', null);
            $profilesTotal = (clone $profilesBuilder)->countAllResults();
            $profilesPagination = $profilesPage->metadata($profilesTotal, $profilesTotal);
            $profiles = $profilesBuilder
                ->orderBy('gp.is_active', 'DESC')
                ->orderBy('gp.credential_tier', 'ASC')
                ->orderBy('u.username', 'ASC')
                ->orderBy('gp.id', 'ASC')
                ->limit($profilesPagination['per_page'], ($profilesPagination['page'] - 1) * $profilesPagination['per_page'])
                ->get()
                ->getResultArray();

            $scopesByProfile = [];
            if ($profiles !== [] && \App\Services\Database\SchemaCapabilities::tableExists($this->db, 'guidance_practitioner_scopes')) {
                $profileIds = array_map(static fn (array $r): int => (int) $r['id'], $profiles);
                foreach ($this->db->table('guidance_practitioner_scopes')
                    ->select('profile_id, scope_code')
                    ->where('branch_id', $tenantId)
                    ->whereIn('profile_id', $profileIds)
                    ->orderBy('scope_code', 'ASC')
                    ->get()->getResultArray() as $sRow) {
                    $scopesByProfile[(int) $sRow['profile_id']][] = (string) $sRow['scope_code'];
                }
            }
            foreach ($profiles as &$profile) {
                $pid = (int) $profile['id'];
                $profile['service_scope'] = $scopesByProfile[$pid]
                    ?? (json_decode((string) ($profile['service_scope_json'] ?? '[]'), true) ?: []);
            }
            unset($profile);

            $supervisionBuilder = $this->db->table('guidance_case_assignments sa')
                ->select('sa.*, sa.counsellor_user_id AS associate_user_id, au.username as associate_username, ap.first_name as associate_first_name, ap.last_name as associate_last_name, su.username as supervisor_username, sp.first_name as supervisor_first_name, sp.last_name as supervisor_last_name')
                ->join('user_accounts au', 'au.id = sa.counsellor_user_id AND au.branch_id = sa.branch_id')
                ->join('university_users ap', 'ap.id = au.person_id AND ap.branch_id = au.branch_id AND ap.deleted_at IS NULL', 'left')
                ->join('user_accounts su', 'su.id = sa.supervisor_user_id AND su.branch_id = sa.branch_id')
                ->join('university_users sp', 'sp.id = su.person_id AND sp.branch_id = su.branch_id AND sp.deleted_at IS NULL', 'left')
                ->where('sa.branch_id', $tenantId)
                ->where('sa.assignment_scope', 'supervision')
                ->where('sa.status', 'active');
            $supervisionTotal = (clone $supervisionBuilder)->countAllResults();
            $supervisionPagination = $supervisionPage->metadata($supervisionTotal, $supervisionTotal);
            $supervisions = $supervisionBuilder
                ->orderBy('sa.starts_at', 'DESC')
                ->orderBy('sa.id', 'DESC')
                ->limit($supervisionPagination['per_page'], ($supervisionPagination['page'] - 1) * $supervisionPagination['per_page'])
                ->get()
                ->getResultArray();

            $guidanceUsers = $this->db->table('user_accounts u')
                ->select('u.id, u.username, u.role, u.email, p.first_name, p.last_name, p.mis_id')
                ->join('university_users p', 'p.id = u.person_id AND p.branch_id = u.branch_id AND p.deleted_at IS NULL', 'left')
                ->where('u.branch_id', $tenantId)
                ->where('u.status', 'active')
                ->where('u.deleted_at', null)
                ->whereIn('u.role', ['counsellor', 'guidance_supervisor', 'guidance_admin'])
                ->orderBy('p.last_name', 'ASC')
                ->orderBy('u.username', 'ASC')
                ->get()
                ->getResultArray();

            $permissions = $actor['permissions'] ?? [];
            $isSuper     = ($actor['role'] ?? '') === 'superadmin';

            return view('guidance/governance/practitioners', [
                'title'                  => 'Practitioner Credentials & Supervision',
                'pageTitle'              => 'Guidance Practitioner Credentials & Supervision',
                'profiles'               => $profiles,
                'supervisions'           => $supervisions,
                'profilesPagination'     => $profilesPagination,
                'supervisionPagination'  => $supervisionPagination,
                'guidanceUsers'          => $guidanceUsers,
                'tiers'                  => GuidancePractitionerService::TIERS,
                'availableScopes'        => [
                    'intake'                    => 'Intake & Referral Processing',
                    'counseling'                => 'Counseling Sessions & Notes',
                    'psychosocial'              => 'Psychosocial Support Interviews',
                    'safety_triage'             => 'Clinical Safety Triage & Escalation',
                    'assessment_administration' => 'Assessment Administration',
                    'assessment_interpretation' => 'Assessment Interpretation',
                    'call_slips'                => 'Call Slips & Appointments',
                ],
                'canManagePractitioners' => $isSuper || in_array('guidance.disclosures.govern', $permissions, true),
                'canReassign'            => $isSuper || in_array('guidance.cases.reassign', $permissions, true),
                'actor'                  => $actor,
                'breadcrumbs'            => [
                    ['label' => 'Guidance', 'url' => site_url('/guidance')],
                    ['label' => 'Practitioners & Supervision', 'url' => ''],
                ],
            ]);
        } catch (Throwable $error) {
            return $this->renderReadFailure($error, 'practitioners');
        }
    }

    /**
     * POST guidance/governance/practitioners/register
     * Registers or updates a practitioner credential profile and capability scope.
     */
    public function registerPractitioner()
    {
        return $this->mutate(function (array $actor): array {
            $userId = (int) $this->request->getPost('user_id');
            if ($userId <= 0) {
                throw new InvalidArgumentException('Select a valid guidance staff account.', 422);
            }

            $tier = trim((string) $this->request->getPost('credential_tier'));
            if (!in_array($tier, GuidancePractitionerService::TIERS, true)) {
                throw new InvalidArgumentException('Select a valid practitioner credential tier.', 422);
            }

            $licenseRaw    = trim((string) ($this->request->getPost('license_number') ?? ''));
            $licenseNumber = $licenseRaw !== '' ? mb_substr($licenseRaw, 0, 64) : null;

            $expiryRaw = trim((string) ($this->request->getPost('credential_expiry') ?? ''));
            if ($expiryRaw !== '' && strtotime($expiryRaw) === false) {
                throw new InvalidArgumentException('Enter a valid credential expiry date.', 422);
            }
            $expiry = $expiryRaw !== '' ? $expiryRaw : null;

            $rawScope = $this->request->getPost('service_scope');
            if (is_string($rawScope)) {
                $scopes = array_filter(array_map('trim', explode(',', $rawScope)));
            } elseif (is_array($rawScope)) {
                $scopes = array_filter(array_map(static fn ($item): string => is_string($item) ? trim($item) : '', $rawScope));
            } else {
                $scopes = [];
            }

            $this->practitionerService->registerProfile(
                $userId,
                $tier,
                $licenseNumber,
                $expiry,
                array_values($scopes),
                $actor
            );

            return [
                '/guidance/governance/practitioners',
                'Practitioner credential profile saved.',
                $this->practitionersRefresh(['ledgers', 'practitioner-form']),
            ];
        }, '/guidance/governance/practitioners', 'guidance.disclosures.govern');
    }

    /**
     * POST guidance/governance/practitioners/supervision
     * Assigns an active supervisor to a counselor associate.
     */
    public function assignSupervisor()
    {
        return $this->mutate(function (array $actor): array {
            $associateUserId  = (int) $this->request->getPost('associate_user_id');
            $supervisorUserId = (int) $this->request->getPost('supervisor_user_id');
            if ($associateUserId <= 0 || $supervisorUserId <= 0) {
                throw new InvalidArgumentException('Select both an associate and a supervisor.', 422);
            }

            $coSignRaw      = $this->request->getPost('co_sign_required');
            $coSignRequired = $coSignRaw === null ? true : in_array((string) $coSignRaw, ['1', 'true', 'on', 'yes'], true);

            $this->practitionerService->assignSupervisor(
                $associateUserId,
                $supervisorUserId,
                $coSignRequired,
                $actor
            );

            return [
                '/guidance/governance/practitioners',
                'Supervision assignment updated.',
                $this->practitionersRefresh(['ledgers', 'supervision-form']),
            ];
        }, '/guidance/governance/practitioners', 'guidance.cases.reassign');
    }

    private function freshActor(?string $permission = null): array
    {
        if ($this->actorResolver !== null) {
            $actor = ($this->actorResolver)($permission);
            if (!is_array($actor)) {
                throw new RuntimeException(AuthenticatedUser::AUTHENTICATION_MESSAGE, 401);
            }
            return $actor;
        }

        try {
            return $this->accessPolicy->current($permission);
        } catch (RuntimeException $error) {
            if ((int) $error->getCode() === 401 || str_contains(strtolower($error->getMessage()), 'sign in')) {
                throw new RuntimeException(AuthenticatedUser::AUTHENTICATION_MESSAGE, 401, $error);
            }
            throw $error;
        }
    }

    private function wantsJson(): bool
    {
        return $this->request->isAJAX()
            || strtolower($this->request->getHeaderLine('HX-Request')) === 'true'
            || str_contains(strtolower($this->request->getHeaderLine('Accept')), 'application/json')
            || $this->request->is('json');
    }

    private function safeFailure(Throwable $error, string $operation, int $recordId = 0): array
    {
        $status = (int) $error->getCode();
        if (!in_array($status, [401, 403, 404, 409, 422], true)) {
            $status = 500;
            log_message('error', 'Guidance governance error: operation={operation} record_id={record_id} exception={exception_class} code={error_code}', [
                'operation'       => $operation,
                'record_id'       => $recordId,
                'exception_class' => get_class($error),
                'error_code'      => $error->getCode(),
            ]);
        }

        if ($status === 422 && ($error instanceof InvalidArgumentException || $error instanceof DomainException)) {
            $msg = trim($error->getMessage());
            return [422, $msg !== '' ? $msg : 'Please check the required fields and try again.'];
        }

        return [$status, match ($status) {
            401 => AuthenticatedUser::AUTHENTICATION_MESSAGE,
            403 => 'You are not authorized to perform this action.',
            404 => 'The requested governance record was not found.',
            409 => 'The record could not be updated. Refresh and try again.',
            422 => 'Please check the required fields and try again.',
            default => 'Unable to complete the governance request. Please try again later.',
        }];
    }

    private function renderReadFailure(Throwable $error, string $operation)
    {
        [$status, $message] = $this->safeFailure($error, $operation);
        if ($status === 401 && !$this->wantsJson()) {
            return AuthenticatedUser::denied($this->request, false, $message, '/auth/login');
        }
        if ($this->wantsJson()) {
            return $this->response->setStatusCode($status)
                ->setHeader('Cache-Control', 'private, no-store')
                ->setJSON(['success' => false, 'message' => $message]);
        }

        return $this->response->setStatusCode($status)
            ->setHeader('Cache-Control', 'private, no-store')
            ->setContentType('text/html')
            ->setBody('<div class="alert alert-danger m-3">' . esc($message) . '</div>');
    }

    private function mutate(callable $operation, string $fallback, string $permission)
    {
        try {
            [$url, $message, $refresh] = array_pad($operation($this->freshActor($permission)), 3, null);
        } catch (Throwable $error) {
            [$status, $message] = $this->safeFailure($error, 'mutation');
            if ($this->wantsJson()) {
                return $this->response->setStatusCode($status)
                    ->setHeader('Cache-Control', 'no-store')
                    ->setJSON([
                        'success' => false,
                        'message' => $message,
                        'csrf'    => ['name' => csrf_token(), 'hash' => csrf_hash()],
                    ]);
            }
            if ($status === 401) {
                return AuthenticatedUser::denied($this->request, false, $message, '/auth/login');
            }
            return ($status === 422 ? redirect()->back() : redirect()->to($fallback))->with('error', $message);
        }

        $url = site_url($url);
        if ($this->wantsJson()) {
            if ($this->request->getHeaderLine('X-Synapse-Feedback') !== 'toast') {
                session()->setFlashdata('success', $message);
            }
            $payload = [
                'success'  => true,
                'message'  => $message,
                'redirect' => $url,
                'csrf'     => ['name' => csrf_token(), 'hash' => csrf_hash()],
            ];
            if ($refresh !== null) {
                $payload['refresh'] = $refresh;
            }
            return $this->response->setStatusCode(200)
                ->setHeader('Cache-Control', 'no-store')
                ->setJSON($payload);
        }

        return redirect()->to($url)->with('success', $message);
    }

    /** @param list<string> $regions */
    private function practitionersRefresh(array $regions = ['ledgers', 'practitioner-form', 'supervision-form']): ?array
    {
        $target = site_url('/guidance/governance/practitioners');

        return $this->refreshRegionsOrNavigate('guidance.governance.practitioners', $regions, $target, $target);
    }
}
