<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Services\Guidance\GuidanceMobileContractService;
use App\Services\Guidance\GuidanceServiceEvaluationService;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;

/**
 * Mobile API V1 Guidance Student Self-Service & Boundary Controller.
 *
 * Strictly exposes student-safe mobile contracts and blocks workstation-only
 * clinical authoring, co-signing, safety triage, and case transfer actions with 403.
 */
final class GuidanceMobileController extends ApiV1Controller
{
    private GuidanceMobileContractService $mobileContractService;
    private GuidanceServiceEvaluationService $evaluationService;

    public function __construct(
        ?GuidanceMobileContractService $mobileContractService = null,
        ?GuidanceServiceEvaluationService $evaluationService = null
    ) {
        $this->mobileContractService = $mobileContractService ?? new GuidanceMobileContractService();
        $this->evaluationService = $evaluationService ?? new GuidanceServiceEvaluationService();
    }

    /**
     * GET api/v1/guidance/dashboard
     */
    public function dashboard(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            $this->mobileContractService->assertMobileActionPermitted('view_appointments');
            $identity = $this->requireStudentIdentity();

            $payload = $this->mobileContractService->getStudentDashboardPayload(
                (int) $identity['person_id'],
                (int) $identity['branch_id'],
                $identity
            );

            return $this->ok(['data' => $payload]);
        });
    }

    /**
     * POST api/v1/guidance/call-slips/(:num)/acknowledge
     */
    public function acknowledgeCallSlip(int $callSlipId): ResponseInterface
    {
        return $this->run(function () use ($callSlipId): ResponseInterface {
            $this->mobileContractService->assertMobileActionPermitted('acknowledge_call_slip');
            $identity = $this->requireStudentIdentity();

            $acknowledged = $this->mobileContractService->acknowledgeCallSlipFromMobile(
                $callSlipId,
                (int) $identity['person_id'],
                (int) $identity['branch_id'],
                $identity
            );

            return $this->ok(['data' => $acknowledged]);
        });
    }

    /**
     * POST api/v1/guidance/evaluations/submit
     */
    public function submitEvaluation(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            $identity = $this->requireStudentIdentity();
            $payload = $this->jsonBody();
            $this->assertNoBlockedActionInPayload($payload);
            $this->mobileContractService->assertMobileActionPermitted('submit_service_evaluation');

            $rawToken = trim((string) ($payload['raw_token'] ?? $payload['token'] ?? ''));
            if ($rawToken === '') {
                return $this->fail(422, 'validation_failed', 'Evaluation redemption token is required.', [
                    'token' => ['Provide a valid evaluation redemption token.'],
                ]);
            }

            $record = $this->evaluationService->submitEvaluation(
                $rawToken,
                $payload,
                (int) $identity['branch_id'],
                $identity
            );

            return $this->ok([
                'data' => [
                    'evaluation_id'   => (int) ($record['evaluation_id'] ?? $record['id'] ?? 0),
                    'evaluation_type' => (string) ($record['evaluation_type'] ?? ''),
                    'form_code'       => (string) ($record['form_code'] ?? ''),
                    'submitted_date'  => (string) ($record['submitted_date'] ?? ''),
                ],
            ], 201);
        });
    }

    /**
     * Explicit boundary guard for any workstation-only action paths routed to mobile.
     * Rejects clinical_author, clinical_cosign, safety_triage, case_transfer with 403.
     */
    public function rejectWorkstationAction(string $action = 'clinical_author'): ResponseInterface
    {
        return $this->run(function () use ($action): ResponseInterface {
            $this->identity();
            $requested = trim($action);
            $body = (string) $this->request->getBody();
            if ($body !== '') {
                $decoded = json_decode($body, true);
                if (is_array($decoded) && !empty($decoded['action']) && is_string($decoded['action'])) {
                    $requested = trim($decoded['action']);
                }
            }
            $this->mobileContractService->assertMobileActionPermitted($requested);
            return $this->fail(403, 'forbidden', 'Clinical authoring and safety triage workflows are restricted to the web workstation.');
        });
    }

    /** @return array<string, mixed> */
    private function requireStudentIdentity(): array
    {
        $identity = $this->identity();
        $personId = (int) ($identity['person_id'] ?? 0);
        $branchId = (int) ($identity['branch_id'] ?? 0);
        if ($personId <= 0 || $branchId <= 0 || (string) ($identity['role'] ?? '') !== 'student') {
            throw new DomainException('An active student account is required for guidance mobile self-service.', 403);
        }
        $person = \Config\Database::connect()->table('university_users')
            ->select('id, kind')
            ->where('branch_id', $branchId)
            ->where('id', $personId)
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();
        if ($person === null || ($person['kind'] ?? '') !== 'student') {
            throw new DomainException('An active student profile is required for guidance mobile self-service.', 403);
        }
        return $identity;
    }

    /** @param array<string, mixed> $payload */
    private function assertNoBlockedActionInPayload(array $payload): void
    {
        if (isset($payload['action']) && is_string($payload['action']) && trim($payload['action']) !== '') {
            $this->mobileContractService->assertMobileActionPermitted($payload['action']);
        }
    }
}
