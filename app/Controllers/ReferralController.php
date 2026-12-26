<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\PersonModel;
use App\Models\ReferralModel;
use App\Services\Access\InternRecordGuard;
use App\Services\AuthenticatedUser;
use App\Services\Database\SchemaCapabilities;
use App\Services\PortalContext;
use App\Services\Referrals\ReferralService;
use RuntimeException;
use Throwable;

final class ReferralController extends BaseController
{
    private ReferralService $referralService;
    private ReferralModel $referralModel;

    public function __construct()
    {
        $this->referralService = new ReferralService();
        $this->referralModel = new ReferralModel();
    }

    private function actor(string $permission): array
    {
        $this->response->setHeader('Cache-Control', 'no-store, private');
        $actor = (new AuthenticatedUser())->current();
        if ($actor === null) { throw new RuntimeException('Referral access forbidden.', 403); }
        return $this->referralService->authorize($actor, $permission);
    }

    private function context(array $actor, ?string $unit): string
    {
        if ($unit === null && in_array(PortalContext::current(), ['clinic', 'guidance'], true)) {
            $unit = PortalContext::current();
        }
        return $this->referralService->context($actor, $unit);
    }

    /** Old bookmarks remain safe, but ordinary workflow uses explicit workstation routes. */
    private function legacy(array $actor, string $suffix = '')
    {
        $requested = $this->request->getGet('target');
        if ($requested !== null && !is_string($requested)) { throw new RuntimeException('Invalid referral workstation.', 422); }
        if ($requested === null && ReferralService::ownModule($actor) === null && PortalContext::current() === 'main') {
            return view('referrals/workstation', ['title' => 'Choose Referral Workstation', 'suffix' => $suffix]);
        }
        $unit = $this->context($actor, $requested);
        return redirect()->to(site_url('/' . $unit . '/referrals' . $suffix))->setHeader('Cache-Control', 'private, no-store');
    }

    public function index(?string $unit = null)
    {
        try {
            $actor = $this->actor('referrals.read');
            if ($unit === null) { return $this->legacy($actor); }
            $unit = $this->context($actor, $unit);
            $tab = $this->request->getGet('tab') ?? 'incoming';
            if (!is_string($tab)) { throw new RuntimeException('Invalid referral tab.', 422); }
            $data = $this->referralService->listing($unit, $tab, $this->request->getGet(), $actor);
            $canProcessIntake = false;
            $pendingIntakeCount = 0;
            if ($unit === 'guidance') {
                $canProcessIntake = in_array('guidance.intake.process', $actor['permissions'] ?? [], true);
                if ($canProcessIntake && SchemaCapabilities::tableExists($this->referralModel->db, 'referrals')) {
                    $intakeCountBuilder = $this->referralModel->db->table('referrals')
                        ->where('branch_id', (int) $actor['branch_id'])
                        ->where('referral_scope', 'guidance_intake')
                        ->whereIn('status', ['submitted', 'received', 'triaged']);
                    InternRecordGuard::excludeSelf($intakeCountBuilder, $actor, 'patient_person_id');
                    $pendingIntakeCount = (int) $intakeCountBuilder->countAllResults();
                }
            }
            $data += ['unit' => $unit, 'tab' => $tab, 'actor' => $actor,
                'canProcessIntake' => $canProcessIntake,
                'pendingIntakeCount' => $pendingIntakeCount,
                'baseUrl' => site_url('/' . $unit . '/referrals'),
                'title' => ucfirst($unit) . ' Referrals', 'pageTitle' => ucfirst($unit) . ' Referrals',
                'formModalPage' => false, 'breadcrumbs' => [
                    ['label' => ucfirst($unit), 'url' => site_url('/' . $unit . '/queue')],
                    ['label' => 'Referrals', 'url' => ''],
                ]];
            if ($this->request->getGet('fragment') === '1') {
                return $this->response->setContentType('text/html')->setBody(view('referrals/_results', $data));
            }
            return view('referrals/index', $data);
        } catch (Throwable $e) { return $this->failure($e); }
    }

    public function create(?string $unit = null)
    {
        try {
            $actor = $this->actor('referrals.create');
            if ($unit === null) { return $this->legacy($actor, '/create'); }
            $unit = $this->context($actor, $unit);
            $target = $unit === 'clinic' ? 'guidance' : 'clinic';
            $patient = null;
            $encounterId = $this->request->getGet('source_encounter_id');
            $personId = $this->request->getGet('person_id');
            if ($encounterId !== null) {
                $this->referralService->authorize($actor, 'clinic.encounters.read', 'clinic');
                $encounterId = ReferralService::positiveId($encounterId);
                $encounter = \Config\Database::connect()->table('patient_charts')->where('branch_id', $actor['branch_id'])
                    ->where('id', $encounterId)->where('deleted_at', null)->get()->getRowArray();
                if (!$encounter) { throw new RuntimeException('Source visit not found.', 404); }
                if ($personId !== null && ReferralService::positiveId($personId) !== (int) $encounter['person_id']) {
                    throw new RuntimeException('Source visit does not belong to this person.', 422);
                }
                $personId = $encounter['person_id'];
            }
            if ($personId !== null) {
                $patient = (new PersonModel())->allowCallbacks(false)->scoped()->select('id,first_name,last_name,mis_id,kind')->find(ReferralService::positiveId($personId));
                if (!$patient) { throw new RuntimeException('Person not found.', 404); }
                $patient['photo_url'] = (new \App\Services\ProfilePhotoService())->personPhotoUrl((int) $actor['branch_id'], (int) $patient['id']);
            }
            return view('referrals/create', [
                'title' => 'Refer to ' . ucfirst($target), 'pageTitle' => 'Refer to ' . ucfirst($target),
                'unit' => $unit, 'targetModule' => $target, 'reasonOptions' => $this->referralService->reasonOptions($target),
                'requestKey' => bin2hex(random_bytes(32)), 'patient' => $patient, 'sourceEncounterId' => $encounterId,
                'formAction' => site_url('/' . $unit . '/referrals/store'),
                'cancelUrl' => site_url('/' . $unit . '/referrals?tab=sent'), 'formModalPage' => true,
            ]);
        } catch (Throwable $e) { return $this->failure($e); }
    }

    public function store(?string $unit = null)
    {
        try {
            $actor = $this->actor('referrals.create');
            $unit = $this->context($actor, $unit);
            $key = $this->text('request_key');
            if (!preg_match('/^[a-fA-F0-9]{64}$/D', $key)) { throw new RuntimeException('Reload the referral form before submitting.', 422); }
            $data = ['workstation' => $unit, 'request_key' => $key,
                'patient_person_id' => $this->request->getPost('patient_person_id'),
                'source_encounter_id' => $this->request->getPost('source_encounter_id'), 'issuer_user_id' => $actor['id'],
                'priority' => $this->text('priority'), 'reason_code' => $this->text('reason_code'),
                'reason_description' => $this->text('reason_description')];
            foreach (['source_module', 'target_module'] as $field) {
                if ($this->request->getPost($field) !== null) { $data[$field] = $this->request->getPost($field); }
            }
            $referral = $this->referralService->createReferral($data, $actor);
            $redirect = '/' . $unit . '/referrals?tab=sent';
            return $this->success('Referral ' . $referral['referral_code'] . ' sent successfully.', $redirect,
                $this->navigationRefresh($unit, $redirect));
        } catch (Throwable $e) { return $this->failure($e); }
    }

    private function actionContext(int $id, array $actor, ?string $unit): string
    {
        $unit = $this->context($actor, $unit);
        $ref = $this->referralModel->scoped()->find($id);
        if (!$ref) { throw new RuntimeException('Referral not found.', 404); }
        if ($ref['target_module'] !== $unit) { throw new RuntimeException('Only the receiving workstation can perform this action.', 403); }
        return $unit;
    }

    public function acknowledge(int $id, ?string $unit = null)
    {
        return $this->transition($id, $unit, 'acknowledge', 'referrals.acknowledge', 'Referral acknowledged.');
    }

    public function review(int $id, ?string $unit = null)
    {
        return $this->transition($id, $unit, 'review', 'referrals.review', 'Referral is under review.');
    }

    public function close(int $id, ?string $unit = null)
    {
        $decline = $this->request->getPost('action') === 'decline';
        return $this->transition(
            $id,
            $unit,
            $decline ? 'decline' : 'close',
            'referrals.close',
            $decline ? 'Referral declined.' : 'Referral closed.'
        );
    }

    private function transition(int $id, ?string $unit, string $action, string $permission, string $message)
    {
        try {
            $actor = $this->actor($permission);
            $unit = $this->actionContext($id, $actor, $unit);
            if ($action === 'close') { $this->referralService->close($id, $actor); }
            elseif ($action === 'decline') { $this->referralService->close($id, $actor, true); }
            else { $this->referralService->$action($id, (int) $actor['id'], $actor); }
            $redirect = '/' . $unit . '/referrals?tab=' . (in_array($action, ['close', 'decline'], true) ? 'history' : 'incoming');
            return $this->success($message, $redirect, $this->folderRefresh($unit));
        } catch (Throwable $e) { return $this->failure($e); }
    }

    public function handoff(int $id, ?string $unit = null)
    {
        try {
            $actor = $this->actor('referrals.review');
            $unit = $this->actionContext($id, $actor, $unit);
            $data = $this->referralService->handoffOptions($id, $actor);
            return view('referrals/handoff', $data + [
                'unit' => $unit, 'title' => $unit === 'clinic' ? 'Start or Link Clinic Visit' : 'Open or Link Guidance Case',
                'formAction' => site_url('/' . $unit . '/referrals/' . $id . '/handoff'),
                'cancelUrl' => site_url('/' . $unit . '/referrals?tab=incoming'), 'formModalPage' => true,
            ]);
        } catch (Throwable $e) { return $this->failure($e); }
    }

    public function handoffStore(int $id, ?string $unit = null)
    {
        try {
            $actor = $this->actor('referrals.review');
            $this->actionContext($id, $actor, $unit);
            $result = $this->referralService->handoff($id, [
                'mode'            => $this->text('mode'),
                'target_id'       => $this->request->getPost('target_id'),
                'title'           => $this->text('title'),
                'category'        => $this->text('category'),
                'schedule_date'   => $this->text('schedule_date'),
                'schedule_time'   => $this->text('schedule_time'),
                'schedule_reason' => $this->text('schedule_reason'),
            ], $actor);
            $msg = is_string($result['message'] ?? null) && $result['message'] !== ''
                ? $result['message']
                : ($result['created'] ? 'Referral handoff created.' : 'Referral linked to the existing record.');
            return $this->success($msg, $result['target_url'], $this->navigationRefresh($unit, $result['target_url']));
        } catch (Throwable $e) { return $this->failure($e); }
    }

    /** Compatibility for old POST-only conversion callers; no default title/category. */
    public function convertToCase(int $id, ?string $unit = null)
    {
        try {
            $actor = $this->actor('referrals.review');
            $unit = $this->actionContext($id, $actor, $unit);
            $result = $this->referralService->convertToCase($id, (int) $actor['id'], $this->text('title'), $this->text('category'), $actor);
            $redirect = '/guidance/cases/' . $result['case']['case']['id'];
            return $this->success('Guidance case linked.', $redirect, $this->navigationRefresh($unit, $redirect));
        } catch (Throwable $e) { return $this->failure($e); }
    }

    private function folderRefresh(string $unit): ?array
    {
        return $this->refreshRegionsOrNavigate(
            'referrals.' . $unit,
            ['referrals.folders', 'referrals.results'],
            site_url('/' . $unit . '/referrals')
        );
    }

    private function navigationRefresh(string $unit, string $destination): ?array
    {
        $owner = 'referrals.' . $unit;
        if (!config(\Config\RefreshRegions::class)->enables($owner)) { return null; }

        return $this->refreshNavigation(site_url($destination));
    }

    private function text(string $field): string
    {
        $value = $this->request->getPost($field);
        if ($value !== null && !is_string($value)) { throw new RuntimeException('Invalid ' . $field . '.', 422); }
        return $value ?? '';
    }

    private function failure(Throwable $e)
    {
        $expected = $e instanceof RuntimeException || $e instanceof \InvalidArgumentException;
        $status = $expected && in_array($e->getCode(), [401, 403, 404, 422, 409], true) ? $e->getCode() : 503;
        if ($status === 503) {
            // SQL messages, traces and request data can contain private clinical content.
            log_message('error', 'Referral operation failed: {type} (code {code}) at {file}:{line}', [
                'type' => get_class($e), 'code' => $e->getCode(), 'file' => $e->getFile(), 'line' => $e->getLine(),
            ]);
        }
        $message = $status === 503 ? 'Referral operation could not be completed. Please retry or contact support.' : $e->getMessage();
        $this->response->setStatusCode($status)->setHeader('Cache-Control', 'no-store, private');
        if ($this->request->isAJAX() || str_contains(strtolower($this->request->getHeaderLine('Accept')), 'json')) {
            return $this->response->setJSON(\App\Services\Http\ProblemDetailsResponder::payload(
                $status,
                \App\Services\Http\ProblemDetailsResponder::codeFor($status),
                \App\Services\Http\ProblemDetailsResponder::titleFor($status),
                $message,
                null,
                ['csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]]
            ));
        }
        if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
            return \App\Services\ErrorPageRenderer::htmlResponse($this->response, $status, $message);
        }
        return $this->response->setContentType('text/plain')->setBody($message);
    }

    private function success(string $message, string $redirect, ?array $refresh = null)
    {
        if ($this->request->getHeaderLine('X-Synapse-Feedback') !== 'toast') {
            session()->setFlashdata('success', $message);
        }
        if ($this->request->isAJAX() || str_contains(strtolower($this->request->getHeaderLine('Accept')), 'json')) {
            $payload = ['success' => true, 'message' => $message, 'redirect' => site_url($redirect),
                'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]];
            if ($refresh !== null) { $payload['refresh'] = $refresh; }
            return $this->response->setJSON($payload);
        }
        return redirect()->to(site_url($redirect))->setHeader('Cache-Control', 'no-store, private');
    }
}
