<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Services\Crypto\EncryptionService;
use App\Services\CurrentBranch;
use App\Services\UniversityEmail;
use Closure;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Config\Email as EmailConfig;
use Config\Services;
use DomainException;
use Throwable;

/**
 * Automates post-service evaluation invitation delivery for completed Guidance visits/sessions:
 * 1. Issues a one-time unlinked evaluation token in the background.
 * 2. Exposes direct 1-click portal redemption links for the student's completed visits.
 * 3. Sends a straightforward evaluation invitation email via Gmail SMTP when configured.
 *
 * Evaluation responses stored in `guidance_service_evaluations` remain strictly unlinkable.
 */
final class GuidanceEvaluationDispatchService
{
    private BaseConnection $db;
    private GuidanceServiceEvaluationService $evaluationService;
    private EncryptionService $encryptionService;
    private ?Closure $mailer;

    public function __construct(
        ?BaseConnection $db = null,
        ?GuidanceServiceEvaluationService $evaluationService = null,
        ?EncryptionService $encryptionService = null,
        ?callable $mailer = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->encryptionService = $encryptionService ?? new EncryptionService();
        $this->evaluationService = $evaluationService ?? new GuidanceServiceEvaluationService(
            encryptionService: $this->encryptionService,
            db: $this->db
        );
        $this->mailer = $mailer !== null ? Closure::fromCallable($mailer) : null;
    }

    /**
     * Triggered automatically when a Guidance queue ticket (and any linked appointment) completes.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>|null
     */
    public function onGuidanceTicketCompleted(array $entry, int $actorUserId): ?array
    {
        if (($entry['unit'] ?? '') !== 'guidance') {
            return null;
        }
        $personId = (int) ($entry['person_id'] ?? 0);
        if ($personId <= 0 || $actorUserId <= 0) {
            return null;
        }

        $tenantId = (int) ($entry['branch_id'] ?? CurrentBranch::id());
        $appointmentId = ! empty($entry['appointment_id']) ? (int) $entry['appointment_id'] : null;
        $queueEntryId = ! empty($entry['id']) ? (int) $entry['id'] : null;

        // If a counseling session is linked to this queue ticket, let session closure dispatch the counseling evaluation.
        if ($queueEntryId !== null && $queueEntryId > 0 && \App\Services\Database\SchemaCapabilities::tableExists($this->db, 'patient_charts')) {
            $linkedSession = $this->db->table('patient_charts')
                ->select('id')
                ->where('branch_id', $tenantId)
                ->where('queue_entry_id', $queueEntryId)
                ->where('deleted_at', null)
                ->limit(1)
                ->get()
                ->getRowArray();
            if ($linkedSession !== null) {
                return null;
            }
        }

        return $this->dispatchForCompletedService(
            personId: $personId,
            providerUserId: $actorUserId,
            evaluationType: GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            context: [
                'branch_id'      => $tenantId,
                'appointment_id' => $appointmentId,
                'queue_entry_id' => $appointmentId === null ? $queueEntryId : null,
            ],
            tenantId: $tenantId
        );
    }

    /**
     * Triggered automatically when a Guidance session is marked completed.
     * Selects Psychosocial Support Evaluation (PEF-008) for Counselor Associates or when explicitly
     * chosen by a licensed counselor/supervisor; otherwise defaults to Counseling Service Evaluation (CEF-009).
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed> $case
     * @return array<string, mixed>|null
     */
    public function onGuidanceSessionCompleted(
        array $session,
        array $case,
        int $actorUserId,
        ?string $evaluationType = null
    ): ?array {
        $personId = (int) ($case['person_id'] ?? 0);
        if ($personId <= 0) {
            return null;
        }
        $providerUserId = (int) ($session['counsellor_user_id'] ?? $actorUserId);
        if ($providerUserId <= 0) {
            return null;
        }

        $tenantId = (int) ($session['branch_id'] ?? $case['branch_id'] ?? CurrentBranch::id());
        $sessionId = (int) ($session['id'] ?? 0);
        $appointmentId = ! empty($session['appointment_id']) ? (int) $session['appointment_id'] : null;

        $isAssociate = false;
        try {
            $dir = (new GuidancePractitionerService(db: $this->db))->getPractitionerDirectory($tenantId);
            $isAssociate = (bool) ($dir[$providerUserId]['is_associate'] ?? false);
        } catch (\Throwable $e) {
            \App\Services\Logging\SafeExceptionLogger::log($e, 'guidance.evaluation.practitioner_tier', [
                'provider_user_id' => $providerUserId,
            ], 'warning');
            $isAssociate = false;
        }

        if ($isAssociate) {
            $resolvedType = GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL;
        } elseif (in_array($evaluationType, [
            GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
            GuidanceServiceEvaluationService::TYPE_COUNSELING,
        ], true)) {
            $resolvedType = $evaluationType;
        } else {
            $resolvedType = GuidanceServiceEvaluationService::TYPE_COUNSELING;
        }

        return $this->dispatchForCompletedService(
            personId: $personId,
            providerUserId: $providerUserId,
            evaluationType: $resolvedType,
            context: [
                'branch_id'      => $tenantId,
                'session_id'     => $sessionId > 0 ? $sessionId : null,
                'appointment_id' => $appointmentId,
            ],
            tenantId: $tenantId
        );
    }

    /**
     * Issue a one-time evaluation token (idempotent) and send the Gmail SMTP invitation if configured.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function dispatchForCompletedService(
        int $personId,
        int $providerUserId,
        string $evaluationType = GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
        array $context = [],
        ?int $tenantId = null
    ): array {
        $tid = $tenantId ?? (isset($context['branch_id']) ? (int) $context['branch_id'] : null) ?? CurrentBranch::id();

        if (! \App\Services\Database\SchemaCapabilities::tableExists($this->db, 'guidance_service_evaluations')) {
            return ['issued' => false, 'email_sent' => false, 'reason' => 'table_missing'];
        }

        try {
            $issued = $this->evaluationService->issueEvaluationToken(
                personId: $personId,
                evaluationType: $evaluationType,
                providerUserId: $providerUserId,
                context: $context + ['branch_id' => $tid],
                tenantId: $tid
            );
        } catch (DomainException $e) {
            if ($e->getCode() === 409) {
                return ['issued' => false, 'duplicate' => true, 'email_sent' => false, 'reason' => 'already_issued'];
            }
            throw $e;
        }

        $rawToken = (string) ($issued['token'] ?? '');
        $tokenId = (int) ($issued['token_id'] ?? 0);
        // CWE-598 / PRV-01: keep raw bearer tokens out of HTTP GET paths and query strings by using
        // a URL fragment (#token=...), which browsers never send over the wire in HTTP requests.
        $redeemUrl = site_url('/portal/evaluations/redeem') . '#token=' . rawurlencode($rawToken);

        $emailResult = $this->dispatchEmailForIssuedToken($tid, $personId, $issued, site_url('/portal/evaluations/redeem'));

        return [
            'issued'         => true,
            'token_id'       => $tokenId,
            'redeem_url'     => $redeemUrl,
            'email_sent'     => (bool) ($emailResult['sent'] ?? false),
            'email_reason'   => (string) ($emailResult['reason'] ?? ''),
            'recipient'      => $emailResult['recipient'] ?? null,
        ];
    }

    /**
     * Send the invitation email for an already-issued token and stamp email_sent_at when delivered.
     *
     * @param array<string, mixed> $issued
     * @return array{sent: bool, reason: string, recipient: string|null, redeem_url: string}
     */
    public function dispatchEmailForIssuedToken(
        int $tenantId,
        int $personId,
        array $issued,
        ?string $baseRedeemUrl = null
    ): array {
        $rawToken = (string) ($issued['raw_token'] ?? $issued['token'] ?? '');
        $tokenId = (int) ($issued['token_id'] ?? $issued['id'] ?? 0);
        $base = rtrim($baseRedeemUrl ?? site_url('/portal/evaluations/redeem'), '/');
        $redeemUrl = $base . '#token=' . rawurlencode($rawToken);

        $emailResult = $this->sendEvaluationEmail(
            tenantId: $tenantId,
            personId: $personId,
            evaluationType: (string) ($issued['evaluation_type'] ?? GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL),
            formCode: (string) ($issued['form_code'] ?? GuidanceServiceEvaluationService::FORM_CODE_PSYCHOSOCIAL),
            redeemUrl: $redeemUrl,
            expiresAt: $issued['expires_at'] ?? null
        );

        if (($emailResult['sent'] ?? false) === true && $tokenId > 0 && \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'email_sent_at', 'guidance_service_evaluations')) {
            $this->db->table('guidance_service_evaluations')
                ->where('branch_id', $tenantId)
                ->where('record_kind', 'token')
                ->where('id', $tokenId)
                ->update(['email_sent_at' => date('Y-m-d H:i:s')]);
        }

        return $emailResult + ['redeem_url' => $redeemUrl];
    }

    /**
     * Return pending 1-click evaluation invitations and evaluated appointment/session IDs for a signed-in person.
     *
     * @return array{
     *     pending: list<array<string, mixed>>,
     *     by_appointment: array<int, array<string, mixed>>,
     *     by_session: array<int, array<string, mixed>>,
     *     evaluated_appointments: array<int, true>,
     *     evaluated_sessions: array<int, true>
     * }
     */
    public function portalSummaryForPerson(int $personId, ?int $tenantId = null): array
    {
        $empty = [
            'pending'                => [],
            'by_appointment'         => [],
            'by_session'             => [],
            'evaluated_appointments' => [],
            'evaluated_sessions'     => [],
        ];
        if ($personId <= 0 || ! \App\Services\Database\SchemaCapabilities::tableExists($this->db, 'guidance_service_evaluations')) {
            return $empty;
        }
        if (! \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'person_id', 'guidance_service_evaluations')
            || ! \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'encrypted_token', 'guidance_service_evaluations')) {
            return $empty;
        }

        $tid = $tenantId ?? CurrentBranch::id();
        $now = date('Y-m-d H:i:s');

        $rows = $this->db->table('guidance_service_evaluations')
            ->select('id, appointment_id, episode_id, session_id, evaluation_type, encrypted_token, token_status AS status, issued_at, expires_at')
            ->where('branch_id', $tid)
            ->where('record_kind', 'token')
            ->where('person_id', $personId)
            ->whereIn('token_status', ['issued', 'redeemed'])
            ->orderBy('issued_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(25)
            ->get()
            ->getResultArray();

        $pending = [];
        $byAppointment = [];
        $bySession = [];
        $evaluatedAppointments = [];
        $evaluatedSessions = [];

        // PRV-01: prefer the appointment-side completion flag when migrated so redeemed tokens hold no person_id.
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'evaluation_completed', 'appointments')) {
            $evalApptRows = $this->db->table('appointments')
                ->select('id')
                ->where('branch_id', $tid)
                ->where('person_id', $personId)
                ->where('evaluation_completed', 1)
                ->where('deleted_at', null)
                ->orderBy('id', 'DESC')
                ->limit(50)
                ->get()
                ->getResultArray();
            foreach ($evalApptRows as $apptRow) {
                $apptId = (int) ($apptRow['id'] ?? 0);
                if ($apptId > 0) {
                    $evaluatedAppointments[$apptId] = true;
                }
            }
        }

        // PRV-01 fallback: for redeemed tokens whose person_id was purged, match via non-reversible eligibility HMAC.
        $purgedRedeemedRows = $this->db->table('guidance_service_evaluations')
            ->select('appointment_id, session_id, evaluation_type, eligibility_hmac')
            ->where('branch_id', $tid)
            ->where('record_kind', 'token')
            ->where('token_status', 'redeemed')
            ->where('person_id', null)
            ->groupStart()
                ->where('appointment_id !=', null)
                ->orWhere('session_id !=', null)
            ->groupEnd()
            ->orderBy('id', 'DESC')
            ->limit(50)
            ->get()
            ->getResultArray();
        foreach ($purgedRedeemedRows as $redeemedRow) {
            $apptId = ! empty($redeemedRow['appointment_id']) ? (int) $redeemedRow['appointment_id'] : null;
            $sessId = ! empty($redeemedRow['session_id']) ? (int) $redeemedRow['session_id'] : null;
            if (($apptId === null || isset($evaluatedAppointments[$apptId]))
                && ($sessId === null || isset($evaluatedSessions[$sessId]))) {
                continue;
            }
            $hmac = (string) ($redeemedRow['eligibility_hmac'] ?? '');
            $evalType = (string) ($redeemedRow['evaluation_type'] ?? GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL);
            if ($hmac !== '' && $this->evaluationService->verifyEligibilityHmac($hmac, $tid, $personId, $evalType, null, $sessId, $apptId)) {
                if ($apptId !== null) {
                    $evaluatedAppointments[$apptId] = true;
                }
                if ($sessId !== null) {
                    $evaluatedSessions[$sessId] = true;
                }
            }
        }

        foreach ($rows as $row) {
            $appointmentId = ! empty($row['appointment_id']) ? (int) $row['appointment_id'] : 0;
            $sessionId = ! empty($row['session_id']) ? (int) $row['session_id'] : 0;
            if (($row['status'] ?? '') === 'redeemed') {
                if ($appointmentId > 0) {
                    $evaluatedAppointments[$appointmentId] = true;
                }
                if ($sessionId > 0) {
                    $evaluatedSessions[$sessionId] = true;
                }
                continue;
            }

            if (! empty($row['expires_at']) && (string) $row['expires_at'] < $now) {
                continue;
            }

            $cipher = (string) ($row['encrypted_token'] ?? '');
            if ($cipher === '') {
                continue;
            }

            $rawToken = $this->decryptToken($cipher);
            if ($rawToken === null || $rawToken === '') {
                continue;
            }

            $evalType = (string) ($row['evaluation_type'] ?? GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL);
            $isPsychosocial = $evalType === GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL;
            $item = [
                'token_id'        => (int) $row['id'],
                'appointment_id'  => $appointmentId > 0 ? $appointmentId : null,
                'session_id'      => $sessionId > 0 ? $sessionId : null,
                'evaluation_type' => $evalType,
                'form_code'       => GuidanceServiceEvaluationService::FORM_CODES[$evalType]
                    ?? GuidanceServiceEvaluationService::FORM_CODE_PSYCHOSOCIAL,
                'title'           => $isPsychosocial
                    ? 'Psychosocial Support Evaluation'
                    : 'Counseling Service Evaluation',
                'issued_at'       => (string) ($row['issued_at'] ?? ''),
                'expires_at'      => (string) ($row['expires_at'] ?? ''),
                'redeem_url'      => site_url('/portal/evaluations/redeem') . '#token=' . rawurlencode($rawToken),
            ];

            $pending[] = $item;
            if ($appointmentId > 0 && ! isset($byAppointment[$appointmentId])) {
                $byAppointment[$appointmentId] = $item;
            }
            if ($sessionId > 0 && ! isset($bySession[$sessionId])) {
                $bySession[$sessionId] = $item;
            }
        }

        return [
            'pending'                => $pending,
            'by_appointment'         => $byAppointment,
            'by_session'             => $bySession,
            'evaluated_appointments' => $evaluatedAppointments,
            'evaluated_sessions'     => $evaluatedSessions,
        ];
    }

    /**
     * Send the evaluation invitation email via Gmail SMTP (or injected test mailer).
     *
     * @return array{sent: bool, reason: string, recipient: string|null}
     */
    private function sendEvaluationEmail(
        int $tenantId,
        int $personId,
        string $evaluationType,
        string $formCode,
        string $redeemUrl,
        ?string $expiresAt
    ): array {
        $recipient = $this->resolveRecipient($tenantId, $personId);
        if ($recipient === null) {
            return ['sent' => false, 'reason' => 'missing_recipient_email', 'recipient' => null];
        }

        $isPsychosocial = $evaluationType === GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL;
        $formTitle = $isPsychosocial
            ? 'Psychosocial Support Evaluation Form'
            : 'Counseling Evaluation Form';
        $subject = "Foundation University Guidance — Please evaluate your recent session ({$formTitle})";
        $expiryNote = ! empty($expiresAt) ? date('M j, Y', strtotime($expiresAt)) : '14 days';

        $htmlBody = $this->renderEmailHtml($recipient['name'], $formTitle, $formCode, $redeemUrl, $expiryNote);
        $textBody = $this->renderEmailText($recipient['name'], $formTitle, $redeemUrl, $expiryNote);

        if ($this->mailer !== null) {
            $ok = (bool) ($this->mailer)([
                'to'       => $recipient['email'],
                'name'     => $recipient['name'],
                'subject'  => $subject,
                'html'     => $htmlBody,
                'text'     => $textBody,
                'url'      => $redeemUrl,
                'formCode' => $formCode,
            ]);
            return [
                'sent'      => $ok,
                'reason'    => $ok ? 'sent' : 'mailer_failed',
                'recipient' => $recipient['email'],
            ];
        }

        $config = config(EmailConfig::class);
        $smtpUser = trim((string) ($config->SMTPUser ?? ''));
        $smtpPass = trim((string) ($config->SMTPPass ?? ''));
        $smtpHost = trim((string) ($config->SMTPHost ?? ''));
        if ($smtpHost === '' || $smtpUser === '' || $smtpPass === '') {
            return ['sent' => false, 'reason' => 'smtp_not_configured', 'recipient' => $recipient['email']];
        }

        try {
            $email = Services::email($config, false);
            $email->clear(true);
            $email->setProtocol('smtp');
            $fromEmail = trim((string) ($config->fromEmail ?: $smtpUser));
            $fromName = trim((string) ($config->fromName ?: 'SYNAPSE Guidance Services'));
            $email->setFrom($fromEmail, $fromName);
            $email->setTo($recipient['email']);
            $email->setSubject($subject);
            $email->setMailType('html');
            $email->setMessage($htmlBody);
            $email->setAltMessage($textBody);

            if (! $email->send(false)) {
                log_message('warning', 'Guidance evaluation email failed: {debug}', [
                    'debug' => strip_tags((string) $email->printDebugger(['headers'])),
                ]);
                return ['sent' => false, 'reason' => 'smtp_send_failed', 'recipient' => $recipient['email']];
            }

            return ['sent' => true, 'reason' => 'sent', 'recipient' => $recipient['email']];
        } catch (Throwable $e) {
            log_message('warning', 'Guidance evaluation email exception: {msg}', ['msg' => $e->getMessage()]);
            return ['sent' => false, 'reason' => 'smtp_exception', 'recipient' => $recipient['email']];
        }
    }

    /**
     * @return array{email: string, name: string}|null
     */
    private function resolveRecipient(int $tenantId, int $personId): ?array
    {
        if (! \App\Services\Database\SchemaCapabilities::tableExists($this->db, 'university_users')) {
            return null;
        }
        $person = $this->db->table('university_users')
            ->select('first_name, last_name, email')
            ->where('branch_id', $tenantId)
            ->where('id', $personId)
            ->get()
            ->getRowArray();
        if (! is_array($person)) {
            return null;
        }

        $first = trim((string) ($person['first_name'] ?? ''));
        $last = trim((string) ($person['last_name'] ?? ''));
        $email = trim((string) ($person['email'] ?? ''));
        if ($email === '' && $first !== '' && $last !== '') {
            $email = (string) (UniversityEmail::derive($first, $last) ?? '');
        }
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $name = trim($first . ' ' . $last);
        return [
            'email' => $email,
            'name'  => $name !== '' ? $name : 'Student',
        ];
    }

    private function decryptToken(string $cipher): ?string
    {
        return $this->evaluationService->decryptComment($cipher);
    }

    private function renderEmailHtml(
        string $recipientName,
        string $formTitle,
        string $formCode,
        string $redeemUrl,
        string $expiryNote
    ): string {
        $safeName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
        $safeTitle = htmlspecialchars($formTitle, ENT_QUOTES, 'UTF-8');
        $safeCode = htmlspecialchars($formCode, ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($redeemUrl, ENT_QUOTES, 'UTF-8');
        $safeExpiry = htmlspecialchars($expiryNote, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!doctype html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f4f5f7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;overflow:hidden;">
    <div style="background:#800000;color:#ffffff;padding:20px 24px;">
      <div style="font-size:13px;letter-spacing:0.06em;text-transform:uppercase;opacity:0.85;">Foundation University · SYNAPSE</div>
      <h1 style="margin:6px 0 0;font-size:20px;font-weight:700;">{$safeTitle}</h1>
    </div>
    <div style="padding:24px;line-height:1.6;font-size:15px;">
      <p style="margin:0 0 14px;">Hi {$safeName},</p>
      <p style="margin:0 0 14px;">Thank you for visiting the Guidance Office. Your recent session has been marked completed, and we would appreciate a quick 1-minute evaluation of your experience.</p>
      <p style="margin:20px 0;">
        <a href="{$safeUrl}" style="display:inline-block;background:#800000;color:#ffffff;text-decoration:none;font-weight:600;padding:12px 22px;border-radius:8px;">Take Evaluation Survey</a>
      </p>
      <p style="margin:0 0 12px;font-size:13px;color:#4b5563;">
        <strong>Privacy notice (RA 10173):</strong> Your responses are pseudonymous and cryptographically unlinked from your student identity. No personal identifiers are stored with your rating.
      </p>
      <p style="margin:0;font-size:12px;color:#6b7280;">
        Form Code: {$safeCode} · Valid until {$safeExpiry}.<br>
        If the button does not open, copy and paste this link: <a href="{$safeUrl}" style="color:#800000;">{$safeUrl}</a>
      </p>
    </div>
  </div>
</body>
</html>
HTML;
    }

    private function renderEmailText(
        string $recipientName,
        string $formTitle,
        string $redeemUrl,
        string $expiryNote
    ): string {
        return "Hi {$recipientName},\n\n"
            . "Thank you for visiting the Foundation University Guidance Office. Your recent session has been marked completed.\n\n"
            . "Please complete the {$formTitle} using your direct one-time link:\n"
            . "{$redeemUrl}\n\n"
            . "Your response is pseudonymous and cryptographically unlinked from your student identity (RA 10173).\n"
            . "This link is valid until {$expiryNote}.\n";
    }
}
