<?php

declare(strict_types=1);

namespace App\Services\Email;

use App\Services\Database\SchemaCapabilities;
use App\Services\Logging\SafeExceptionLogger;
use App\Services\PortalContext;
use App\Services\Queue\BackgroundJobQueue;
use App\Services\Queue\Jobs\TransactionalEmailJob;
use App\Services\UniversityEmail;
use Closure;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Config\Email as EmailConfig;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Shared RA 10173-safe transactional email layer for SYNAPSE operational workflows.
 *
 * Privacy contract (RA 10173):
 * - Neutral link-back notices ONLY.
 * - Never accept, persist, or render PHI, diagnoses, vitals, isolation status,
 *   medicines/prescriptions, counseling notes, case narratives, free-text reasons,
 *   or safety/crisis assessments in email subjects, bodies, or queue payloads.
 * - Always dispatch asynchronously via `BackgroundJobQueue` after DB commits.
 */
final class TransactionalEmailService
{
    // Phase 1 — Appointments & Guidance Call Slips
    public const EVENT_APPOINTMENT_CONFIRMED         = 'appointment_confirmed';
    public const EVENT_APPOINTMENT_CANCELLED_PATIENT = 'appointment_cancelled_patient';
    public const EVENT_APPOINTMENT_REMINDER          = 'appointment_reminder';
    public const EVENT_APPOINTMENT_REQUESTED_STAFF   = 'appointment_requested_staff';
    public const EVENT_APPOINTMENT_CANCELLED_STAFF   = 'appointment_cancelled_staff';
    public const EVENT_GUIDANCE_CALL_SLIP_ISSUED     = 'guidance_call_slip_issued';

    // Phase 2 — Referrals, Guidance Coordination, Intern Placements, Inventory & BMG Faults
    public const EVENT_REFERRAL_RECEIVED             = 'referral_received';
    public const EVENT_REFERRAL_ACKNOWLEDGED         = 'referral_acknowledged';
    public const EVENT_REFERRAL_REVIEWED             = 'referral_reviewed';
    public const EVENT_REFERRAL_HANDOFF              = 'referral_handoff';
    public const EVENT_REFERRAL_CLOSED               = 'referral_closed';
    public const EVENT_REFERRAL_DECLINED             = 'referral_declined';
    public const EVENT_REFERRAL_OVERDUE              = 'referral_overdue';
    public const EVENT_GUIDANCE_INTAKE_SUBMITTED     = 'guidance_intake_referral_submitted';
    public const EVENT_GUIDANCE_INTAKE_RECEIVED      = 'guidance_intake_received';
    public const EVENT_GUIDANCE_INTAKE_ACCEPTED      = 'guidance_intake_accepted';
    public const EVENT_GUIDANCE_INTAKE_CASE_LINKED   = 'guidance_intake_case_linked';
    public const EVENT_GUIDANCE_INTAKE_DECLINED      = 'guidance_intake_declined';
    public const EVENT_GUIDANCE_INTAKE_CLOSED        = 'guidance_intake_closed';
    public const EVENT_GUIDANCE_INTAKE_OVERDUE       = 'guidance_intake_overdue';
    public const EVENT_GUIDANCE_SAFETY_ESCALATION    = 'guidance_safety_escalation';
    public const EVENT_GUIDANCE_SAFETY_ESCALATION_OVERDUE = 'guidance_safety_escalation_overdue';
    public const EVENT_GUIDANCE_FOLLOWUP_DUE         = 'guidance_followup_due';
    public const EVENT_GUIDANCE_FOLLOWUP_OVERDUE     = 'guidance_followup_overdue';
    public const EVENT_GUIDANCE_COSIGN_REQUESTED     = 'guidance_clinical_cosign_requested';
    public const EVENT_INTERN_PLACEMENT_ACTIVATED    = 'intern_placement_activated';
    public const EVENT_INTERN_PLACEMENT_REVOKED      = 'intern_placement_revoked';
    public const EVENT_INVENTORY_LOW_STOCK           = 'inventory_low_stock';
    public const EVENT_INVENTORY_NEAR_EXPIRY         = 'inventory_near_expiry';
    public const EVENT_INVENTORY_EXPIRED             = 'inventory_expired';
    public const EVENT_BMG_COMMAND_FAILED            = 'bmg_command_failed';
    public const EVENT_BMG_COMMAND_REJECTED          = 'bmg_command_rejected';
    public const EVENT_BMG_COMMAND_EXPIRED           = 'bmg_command_expired';
    public const EVENT_BMG_RUN_FAILED                = 'bmg_run_failed';
    public const EVENT_BMG_RUN_INTERRUPTED           = 'bmg_run_interrupted';
    public const EVENT_BMG_DEVICE_OFFLINE            = 'bmg_device_offline';
    public const EVENT_BMG_RTC_INVALID               = 'bmg_rtc_invalid';

    /** @var list<string> */
    private const SUPPORTED_EVENTS = [
        self::EVENT_APPOINTMENT_CONFIRMED,
        self::EVENT_APPOINTMENT_CANCELLED_PATIENT,
        self::EVENT_APPOINTMENT_REMINDER,
        self::EVENT_APPOINTMENT_REQUESTED_STAFF,
        self::EVENT_APPOINTMENT_CANCELLED_STAFF,
        self::EVENT_GUIDANCE_CALL_SLIP_ISSUED,
        self::EVENT_REFERRAL_RECEIVED,
        self::EVENT_REFERRAL_ACKNOWLEDGED,
        self::EVENT_REFERRAL_REVIEWED,
        self::EVENT_REFERRAL_HANDOFF,
        self::EVENT_REFERRAL_CLOSED,
        self::EVENT_REFERRAL_DECLINED,
        self::EVENT_REFERRAL_OVERDUE,
        self::EVENT_GUIDANCE_INTAKE_SUBMITTED,
        self::EVENT_GUIDANCE_INTAKE_RECEIVED,
        self::EVENT_GUIDANCE_INTAKE_ACCEPTED,
        self::EVENT_GUIDANCE_INTAKE_CASE_LINKED,
        self::EVENT_GUIDANCE_INTAKE_DECLINED,
        self::EVENT_GUIDANCE_INTAKE_CLOSED,
        self::EVENT_GUIDANCE_INTAKE_OVERDUE,
        self::EVENT_GUIDANCE_SAFETY_ESCALATION,
        self::EVENT_GUIDANCE_SAFETY_ESCALATION_OVERDUE,
        self::EVENT_GUIDANCE_FOLLOWUP_DUE,
        self::EVENT_GUIDANCE_FOLLOWUP_OVERDUE,
        self::EVENT_GUIDANCE_COSIGN_REQUESTED,
        self::EVENT_INTERN_PLACEMENT_ACTIVATED,
        self::EVENT_INTERN_PLACEMENT_REVOKED,
        self::EVENT_INVENTORY_LOW_STOCK,
        self::EVENT_INVENTORY_NEAR_EXPIRY,
        self::EVENT_INVENTORY_EXPIRED,
        self::EVENT_BMG_COMMAND_FAILED,
        self::EVENT_BMG_COMMAND_REJECTED,
        self::EVENT_BMG_COMMAND_EXPIRED,
        self::EVENT_BMG_RUN_FAILED,
        self::EVENT_BMG_RUN_INTERRUPTED,
        self::EVENT_BMG_DEVICE_OFFLINE,
        self::EVENT_BMG_RTC_INVALID,
    ];

    /**
     * WorkflowNotifications outbox kinds eligible for transactional email.
     * Deliberately excludes non-fault BMG recovery/completion notices and never covers broadcasts/queue positions.
     *
     * @var list<string>
     */
    private const WORKFLOW_EMAIL_EVENTS = [
        self::EVENT_APPOINTMENT_REQUESTED_STAFF,
        self::EVENT_APPOINTMENT_CANCELLED_PATIENT,
        self::EVENT_APPOINTMENT_CANCELLED_STAFF,
        self::EVENT_APPOINTMENT_REMINDER,
        self::EVENT_REFERRAL_ACKNOWLEDGED,
        self::EVENT_REFERRAL_REVIEWED,
        self::EVENT_REFERRAL_HANDOFF,
        self::EVENT_REFERRAL_CLOSED,
        self::EVENT_REFERRAL_DECLINED,
        self::EVENT_REFERRAL_OVERDUE,
        self::EVENT_GUIDANCE_INTAKE_RECEIVED,
        self::EVENT_GUIDANCE_INTAKE_ACCEPTED,
        self::EVENT_GUIDANCE_INTAKE_CASE_LINKED,
        self::EVENT_GUIDANCE_INTAKE_DECLINED,
        self::EVENT_GUIDANCE_INTAKE_CLOSED,
        self::EVENT_GUIDANCE_INTAKE_OVERDUE,
        self::EVENT_GUIDANCE_SAFETY_ESCALATION,
        self::EVENT_GUIDANCE_SAFETY_ESCALATION_OVERDUE,
        self::EVENT_GUIDANCE_FOLLOWUP_DUE,
        self::EVENT_GUIDANCE_FOLLOWUP_OVERDUE,
        self::EVENT_INVENTORY_LOW_STOCK,
        self::EVENT_INVENTORY_NEAR_EXPIRY,
        self::EVENT_INVENTORY_EXPIRED,
        self::EVENT_BMG_COMMAND_FAILED,
        self::EVENT_BMG_COMMAND_REJECTED,
        self::EVENT_BMG_COMMAND_EXPIRED,
        self::EVENT_BMG_RUN_FAILED,
        self::EVENT_BMG_RUN_INTERRUPTED,
        self::EVENT_BMG_DEVICE_OFFLINE,
        self::EVENT_BMG_RTC_INVALID,
    ];

    /** @var array<string, string> */
    private const UNIT_LABELS = [
        'clinic'     => 'Health Clinic',
        'guidance'   => 'Guidance Office',
        'facilities' => 'Facilities & BMG',
        'bmg'        => 'Facilities & BMG',
    ];

    /** Permanent/non-error skip reasons that must NOT trigger queue retries or DLQ. */
    public const NON_RETRYABLE_REASONS = [
        'smtp_not_configured',
        'notifications_disabled',
        'missing_recipient_email',
        'unsupported_event',
    ];

    private BaseConnection $db;
    private ?Closure $mailer;
    private ?EmailConfig $emailConfig;
    private ?bool $notificationsEnabled;

    /**
     * @param null|callable(array<string, mixed>): bool $mailer Optional test double for deterministic delivery without live SMTP
     */
    public function __construct(
        ?BaseConnection $db = null,
        ?callable $mailer = null,
        ?EmailConfig $emailConfig = null,
        ?bool $notificationsEnabled = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->mailer = $mailer !== null ? Closure::fromCallable($mailer) : null;
        $this->emailConfig = $emailConfig;
        $this->notificationsEnabled = $notificationsEnabled;
    }

    /**
     * @return list<string>
     */
    public static function supportedEvents(): array
    {
        return self::SUPPORTED_EVENTS;
    }

    public static function isSupportedEvent(string $eventKind): bool
    {
        return in_array($eventKind, self::SUPPORTED_EVENTS, true);
    }

    public static function isWorkflowEmailEvent(string $eventKind): bool
    {
        return in_array($eventKind, self::WORKFLOW_EMAIL_EVENTS, true);
    }

    /**
     * Feature flag check (`email.notifications.enabled`).
     * Defaults to `true` when unset so transactional email works automatically once SMTP credentials are configured.
     */
    public static function isNotificationsEnabled(): bool
    {
        $raw = env('email.notifications.enabled');
        if ($raw === null || $raw === '') {
            $raw = env('EMAIL_NOTIFICATIONS_ENABLED');
        }
        if ($raw === null || $raw === '') {
            return true;
        }
        if (is_bool($raw)) {
            return $raw;
        }
        $normalized = strtolower(trim((string) $raw));
        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return true;
    }

    public function isSmtpConfigured(?EmailConfig $config = null): bool
    {
        $cfg = $config ?? $this->emailConfig ?? config(EmailConfig::class);
        $host = trim((string) ($cfg->SMTPHost ?? ''));
        $user = trim((string) ($cfg->SMTPUser ?? ''));
        $pass = trim((string) ($cfg->SMTPPass ?? ''));

        return $host !== '' && $user !== '' && $pass !== '';
    }

    /**
     * Strip every non-allowlisted key and validate values strictly against non-PHI formats.
     *
     * @param array<string, mixed> $meta
     * @return array{unit?: string, scheduled_at?: string, reference_code?: string, recipient_role?: string}
     */
    public static function sanitizeMeta(array $meta): array
    {
        $clean = [];

        if (isset($meta['unit']) && is_string($meta['unit'])) {
            $unit = strtolower(trim($meta['unit']));
            if (array_key_exists($unit, self::UNIT_LABELS)) {
                $clean['unit'] = $unit === 'bmg' ? 'facilities' : $unit;
            }
        }

        if (isset($meta['scheduled_at']) && is_string($meta['scheduled_at'])) {
            $ts = trim($meta['scheduled_at']);
            if (preg_match('/\A\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?\z/', $ts) === 1) {
                $clean['scheduled_at'] = str_replace('T', ' ', $ts);
            }
        }

        if (isset($meta['reference_code']) && is_string($meta['reference_code'])) {
            $code = strtoupper(trim($meta['reference_code']));
            if (preg_match('/\A[A-Z0-9][A-Z0-9_-]{1,39}\z/', $code) === 1) {
                $clean['reference_code'] = $code;
            }
        }

        if (isset($meta['recipient_role']) && is_string($meta['recipient_role'])) {
            $role = strtolower(trim($meta['recipient_role']));
            if (in_array($role, ['intern', 'supervisor'], true)) {
                $clean['recipient_role'] = $role;
            }
        }

        return $clean;
    }

    /**
     * Build a deterministic, <= 128-character idempotency key preserving event kind, subject, and recipient identity.
     */
    public static function buildIdempotencyKey(
        string $eventKind,
        int $subjectId,
        ?int $recipientUserId = null,
        ?int $recipientPersonId = null,
        ?string $dedupeSuffix = null
    ): string {
        $recipientToken = ($recipientUserId !== null && $recipientUserId > 0)
            ? (string) $recipientUserId
            : 'p' . max(0, (int) $recipientPersonId);

        $base = 'email:' . $eventKind . ':' . $subjectId . ':' . $recipientToken;
        $suffix = $dedupeSuffix !== null ? preg_replace('/[^A-Za-z0-9_.:-]/', '_', trim($dedupeSuffix)) : '';
        if ($suffix !== null && $suffix !== '') {
            $candidate = $base . ':' . $suffix;
        } else {
            $candidate = $base;
        }

        if (strlen($candidate) <= 128) {
            return $candidate;
        }

        $hash = substr(hash('sha256', $candidate), 0, 20);

        return substr($base, 0, 107) . ':' . $hash;
    }

    /**
     * Enqueue a transactional email onto `BackgroundJobQueue` (fail-safe; call ONLY after DB commit).
     *
     * @param array<string, mixed> $meta Strictly sanitized to allowlisted non-PHI fields before persistence
     */
    public static function enqueue(
        BaseConnection $db,
        int $tenantId,
        string $eventKind,
        int $subjectId,
        ?int $recipientUserId = null,
        ?int $recipientPersonId = null,
        array $meta = [],
        ?string $dedupeSuffix = null,
        ?BackgroundJobQueue $queue = null
    ): ?int {
        if ($tenantId < 1 || $subjectId < 1 || ! self::isSupportedEvent($eventKind)) {
            return null;
        }

        $hasUser = $recipientUserId !== null && $recipientUserId > 0;
        $hasPerson = $recipientPersonId !== null && $recipientPersonId > 0;
        if (! $hasUser && ! $hasPerson) {
            return null;
        }

        if (! self::isNotificationsEnabled()) {
            return null;
        }

        try {
            $jobQueue = $queue ?? new BackgroundJobQueue($db);
            if (! $jobQueue->isReady()) {
                return null;
            }

            $payload = [
                'event_kind' => $eventKind,
                'subject_id' => $subjectId,
                'meta'       => self::sanitizeMeta($meta),
            ];
            if ($hasUser) {
                $payload['recipient_user_id'] = $recipientUserId;
            }
            if ($hasPerson) {
                $payload['recipient_person_id'] = $recipientPersonId;
            }

            $idempotencyKey = self::buildIdempotencyKey(
                $eventKind,
                $subjectId,
                $hasUser ? $recipientUserId : null,
                $hasPerson ? $recipientPersonId : null,
                $dedupeSuffix
            );

            return $jobQueue->enqueue(
                tenantId: $tenantId,
                jobClass: TransactionalEmailJob::class,
                payload: $payload,
                queue: TransactionalEmailJob::QUEUE,
                idempotencyKey: $idempotencyKey,
                maxAttempts: 3,
                delaySeconds: 0
            );
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'email.transactional.enqueue', [
                'branch_id'  => $tenantId,
                'event_kind' => $eventKind,
                'subject_id' => $subjectId,
            ], 'warning');

            return null;
        }
    }

    /**
     * Resolve recipient email, render RA 10173-safe HTML + plain-text content, and dispatch via SMTP or injected mailer.
     *
     * @param array<string, mixed> $payload
     * @return array{sent: bool, reason: string, recipient: string|null}
     */
    public function send(int $tenantId, array $payload): array
    {
        $eventKind = is_string($payload['event_kind'] ?? null) ? trim($payload['event_kind']) : '';
        if ($tenantId < 1 || ! self::isSupportedEvent($eventKind)) {
            return ['sent' => false, 'reason' => 'unsupported_event', 'recipient' => null];
        }

        $enabled = $this->notificationsEnabled ?? self::isNotificationsEnabled();
        if (! $enabled) {
            return ['sent' => false, 'reason' => 'notifications_disabled', 'recipient' => null];
        }

        if ($this->mailer === null && ! $this->isSmtpConfigured()) {
            return ['sent' => false, 'reason' => 'smtp_not_configured', 'recipient' => null];
        }

        $recipient = $this->resolveRecipient($tenantId, $payload);
        if ($recipient === null) {
            return ['sent' => false, 'reason' => 'missing_recipient_email', 'recipient' => null];
        }

        $rawMeta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
        $meta = self::sanitizeMeta($rawMeta);
        $message = $this->buildMessage($eventKind, $recipient['name'], $meta);

        if ($this->mailer !== null) {
            try {
                $ok = (bool) ($this->mailer)([
                    'to'         => $recipient['email'],
                    'name'       => $recipient['name'],
                    'event_kind' => $eventKind,
                    'subject'    => $message['subject'],
                    'html'       => $message['html'],
                    'text'       => $message['text'],
                    'url'        => $message['url'],
                ]);

                return [
                    'sent'      => $ok,
                    'reason'    => $ok ? 'sent' : 'mailer_failed',
                    'recipient' => $recipient['email'],
                ];
            } catch (Throwable $e) {
                SafeExceptionLogger::log($e, 'email.transactional.mailer_exception', [
                    'branch_id'  => $tenantId,
                    'event_kind' => $eventKind,
                ], 'warning');

                return ['sent' => false, 'reason' => 'mailer_failed', 'recipient' => $recipient['email']];
            }
        }

        $config = $this->emailConfig ?? config(EmailConfig::class);
        $smtpUser = trim((string) ($config->SMTPUser ?? ''));

        try {
            $email = Services::email($config, false);
            $email->clear(true);
            $email->setProtocol('smtp');
            $fromEmail = trim((string) ($config->fromEmail ?: $smtpUser));
            $fromName = trim((string) ($config->fromName ?: 'Foundation University SYNAPSE'));
            $email->setFrom($fromEmail, $fromName);
            $email->setTo($recipient['email']);
            $email->setSubject($message['subject']);
            $email->setMailType('html');
            $email->setMessage($message['html']);
            $email->setAltMessage($message['text']);

            if (! $email->send(false)) {
                SafeExceptionLogger::log(
                    new \RuntimeException('SMTP send returned false.'),
                    'email.transactional.smtp_failed',
                    [
                        'branch_id'  => $tenantId,
                        'event_kind' => $eventKind,
                    ],
                    'warning'
                );

                return ['sent' => false, 'reason' => 'smtp_send_failed', 'recipient' => $recipient['email']];
            }

            return ['sent' => true, 'reason' => 'sent', 'recipient' => $recipient['email']];
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'email.transactional.smtp_exception', [
                'branch_id'  => $tenantId,
                'event_kind' => $eventKind,
            ], 'warning');

            return ['sent' => false, 'reason' => 'smtp_exception', 'recipient' => $recipient['email']];
        }
    }

    /**
     * Resolve a tenant-scoped recipient from `university_users` / `user_accounts` with `UniversityEmail::derive()` fallback.
     *
     * @param array<string, mixed> $payload
     * @return array{email: string, name: string}|null
     */
    public function resolveRecipient(int $tenantId, array $payload): ?array
    {
        $userId = isset($payload['recipient_user_id']) ? (int) $payload['recipient_user_id'] : 0;
        $personId = isset($payload['recipient_person_id']) ? (int) $payload['recipient_person_id'] : 0;

        if ($userId > 0) {
            $resolved = $this->resolveUserRecipient($tenantId, $userId);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        if ($personId > 0) {
            return $this->resolvePersonRecipient($tenantId, $personId);
        }

        return null;
    }

    /**
     * @return array{email: string, name: string}|null
     */
    public function resolvePersonRecipient(int $tenantId, int $personId): ?array
    {
        if ($tenantId < 1 || $personId < 1 || ! SchemaCapabilities::tableExists($this->db, 'university_users')) {
            return null;
        }

        $builder = $this->db->table('university_users')
            ->select('first_name, last_name, email')
            ->where('branch_id', $tenantId)
            ->where('id', $personId);

        if (SchemaCapabilities::fieldExists($this->db, 'deleted_at', 'university_users')) {
            $builder->where('deleted_at', null);
        }

        $person = $builder->get()->getRowArray();
        if (! is_array($person)) {
            return null;
        }

        return $this->formatRecipientRecord(
            (string) ($person['first_name'] ?? ''),
            (string) ($person['last_name'] ?? ''),
            (string) ($person['email'] ?? ''),
            null,
            'SYNAPSE Member'
        );
    }

    /**
     * @return array{email: string, name: string}|null
     */
    public function resolveUserRecipient(int $tenantId, int $userId): ?array
    {
        if ($tenantId < 1 || $userId < 1 || ! SchemaCapabilities::tableExists($this->db, 'user_accounts')) {
            return null;
        }

        $hasUserEmail = SchemaCapabilities::fieldExists($this->db, 'email', 'user_accounts');
        $select = $hasUserEmail ? 'id, person_id, status, email' : 'id, person_id, status';

        $builder = $this->db->table('user_accounts')
            ->select($select)
            ->where('branch_id', $tenantId)
            ->where('id', $userId)
            ->where('status', 'active');

        if (SchemaCapabilities::fieldExists($this->db, 'deleted_at', 'user_accounts')) {
            $builder->where('deleted_at', null);
        }

        $user = $builder->get()->getRowArray();
        if (! is_array($user)) {
            return null;
        }

        $userEmail = $hasUserEmail ? trim((string) ($user['email'] ?? '')) : '';
        $personId = ! empty($user['person_id']) ? (int) $user['person_id'] : 0;

        if ($personId > 0 && SchemaCapabilities::tableExists($this->db, 'university_users')) {
            $personBuilder = $this->db->table('university_users')
                ->select('first_name, last_name, email')
                ->where('branch_id', $tenantId)
                ->where('id', $personId);

            if (SchemaCapabilities::fieldExists($this->db, 'deleted_at', 'university_users')) {
                $personBuilder->where('deleted_at', null);
            }

            $person = $personBuilder->get()->getRowArray();
            if (is_array($person)) {
                return $this->formatRecipientRecord(
                    (string) ($person['first_name'] ?? ''),
                    (string) ($person['last_name'] ?? ''),
                    (string) ($person['email'] ?? ''),
                    $userEmail !== '' ? $userEmail : null,
                    'Team Member'
                );
            }
        }

        if ($userEmail !== '' && filter_var($userEmail, FILTER_VALIDATE_EMAIL) !== false) {
            return [
                'email' => $userEmail,
                'name'  => 'Team Member',
            ];
        }

        return null;
    }

    /**
     * Build neutral subject, HTML, plain text, and action URL for a supported event kind.
     *
     * @param array{unit?: string, scheduled_at?: string, reference_code?: string, recipient_role?: string} $meta
     * @return array{subject: string, headline: string, summary: string, cta_label: string, url: string, html: string, text: string}
     */
    public function buildMessage(string $eventKind, string $recipientName, array $meta = []): array
    {
        $cleanMeta = self::sanitizeMeta($meta);
        $unit = $cleanMeta['unit'] ?? null;
        $unitLabel = $unit !== null ? (self::UNIT_LABELS[$unit] ?? 'SYNAPSE') : null;
        $scheduledDisplay = $this->formatScheduledDisplay($cleanMeta['scheduled_at'] ?? null);
        $refCode = $cleanMeta['reference_code'] ?? null;
        $recipientRole = $cleanMeta['recipient_role'] ?? null;

        $spec = $this->resolveTemplateSpec($eventKind, $unit, $unitLabel, $scheduledDisplay, $refCode, $recipientRole);
        $actionUrl = $this->resolveActionUrl($spec['portal'], $spec['path']);

        $html = $this->renderHtml(
            $recipientName,
            $spec['headline'],
            $spec['summary'],
            $spec['cta_label'],
            $actionUrl,
            $spec['reference_note']
        );
        $text = $this->renderText(
            $recipientName,
            $spec['headline'],
            $spec['summary'],
            $spec['cta_label'],
            $actionUrl,
            $spec['reference_note']
        );

        return [
            'subject'   => $spec['subject'],
            'headline'  => $spec['headline'],
            'summary'   => $spec['summary'],
            'cta_label' => $spec['cta_label'],
            'url'       => $actionUrl,
            'html'      => $html,
            'text'      => $text,
        ];
    }

    public function renderHtml(
        string $recipientName,
        string $headline,
        string $summary,
        string $ctaLabel,
        string $actionUrl,
        ?string $referenceNote = null
    ): string {
        $safeName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
        $safeHeadline = htmlspecialchars($headline, ENT_QUOTES, 'UTF-8');
        $safeSummary = htmlspecialchars($summary, ENT_QUOTES, 'UTF-8');
        $safeCta = htmlspecialchars($ctaLabel, ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($actionUrl, ENT_QUOTES, 'UTF-8');
        $refBlock = '';
        if ($referenceNote !== null && trim($referenceNote) !== '') {
            $safeRef = htmlspecialchars($referenceNote, ENT_QUOTES, 'UTF-8');
            $refBlock = "<p style=\"margin:0 0 14px;font-size:13px;color:#374151;background:#f9fafb;border:1px solid #e5e7eb;border-radius:6px;padding:10px 12px;\">{$safeRef}</p>\n      ";
        }

        return <<<HTML
<!doctype html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f4f5f7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;overflow:hidden;">
    <div style="background:#800000;color:#ffffff;padding:20px 24px;">
      <div style="font-size:13px;letter-spacing:0.06em;text-transform:uppercase;opacity:0.88;">Foundation University · SYNAPSE</div>
      <h1 style="margin:6px 0 0;font-size:20px;font-weight:700;">{$safeHeadline}</h1>
    </div>
    <div style="padding:24px;line-height:1.6;font-size:15px;">
      <p style="margin:0 0 14px;">Hi {$safeName},</p>
      <p style="margin:0 0 16px;">{$safeSummary}</p>
      {$refBlock}<p style="margin:20px 0;">
        <a href="{$safeUrl}" style="display:inline-block;background:#800000;color:#ffffff;text-decoration:none;font-weight:600;padding:12px 22px;border-radius:8px;">{$safeCta}</a>
      </p>
      <p style="margin:0 0 12px;font-size:13px;color:#4b5563;">
        <strong>Privacy notice (RA 10173):</strong> To protect your privacy under the Data Privacy Act of 2012, clinical, counseling, and case details are never included in email notifications. Sign in to SYNAPSE to view complete information.
      </p>
      <p style="margin:0;font-size:12px;color:#6b7280;">
        If the button does not open, copy and paste this link into your browser:<br>
        <a href="{$safeUrl}" style="color:#800000;">{$safeUrl}</a>
      </p>
    </div>
  </div>
</body>
</html>
HTML;
    }

    public function renderText(
        string $recipientName,
        string $headline,
        string $summary,
        string $ctaLabel,
        string $actionUrl,
        ?string $referenceNote = null
    ): string {
        $text = "Foundation University · SYNAPSE\n"
            . "{$headline}\n\n"
            . "Hi {$recipientName},\n\n"
            . "{$summary}\n\n";

        if ($referenceNote !== null && trim($referenceNote) !== '') {
            $text .= "{$referenceNote}\n\n";
        }

        $text .= "{$ctaLabel}: {$actionUrl}\n\n"
            . "Privacy notice (RA 10173): To protect your privacy under the Data Privacy Act of 2012, "
            . "clinical, counseling, and case details are never included in email notifications. "
            . "Sign in to SYNAPSE to view complete information.\n";

        return $text;
    }

    /**
     * @return array{email: string, name: string}|null
     */
    private function formatRecipientRecord(
        string $firstName,
        string $lastName,
        string $primaryEmail,
        ?string $secondaryEmail,
        string $fallbackName
    ): ?array {
        $first = trim($firstName);
        $last = trim($lastName);

        $email = trim($primaryEmail);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $email = $secondaryEmail !== null ? trim($secondaryEmail) : '';
        }
        if (($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) && $first !== '' && $last !== '') {
            $email = (string) (UniversityEmail::derive($first, $last) ?? '');
        }
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $fullName = trim($first . ' ' . $last);

        return [
            'email' => $email,
            'name'  => $fullName !== '' ? $fullName : $fallbackName,
        ];
    }

    private function formatScheduledDisplay(?string $scheduledAt): ?string
    {
        if ($scheduledAt === null || trim($scheduledAt) === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($scheduledAt, new DateTimeZone('Asia/Manila'));

            return $dt->format('D, M j, Y \a\t g:i A');
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'email.transactional.date_format', [], 'debug');

            return null;
        }
    }

    /**
     * @return array{subject: string, headline: string, summary: string, cta_label: string, portal: string, path: string, reference_note: string|null}
     */
    private function resolveTemplateSpec(
        string $eventKind,
        ?string $unit,
        ?string $unitLabel,
        ?string $scheduledDisplay,
        ?string $refCode,
        ?string $recipientRole
    ): array {
        $unitPhrase = $unitLabel ?? 'campus';
        $unitPrefix = $unitLabel !== null ? $unitLabel . ' ' : '';
        $unitPortal = match ($unit) {
            'clinic'     => PortalContext::PORTAL_CLINIC,
            'guidance'   => PortalContext::PORTAL_GUIDANCE,
            'facilities' => PortalContext::PORTAL_BMG,
            default      => PortalContext::PORTAL_MAIN,
        };
        $unitPathPrefix = $unit === 'guidance' ? 'guidance' : 'clinic';

        return match ($eventKind) {
            // Phase 1 — Appointments
            self::EVENT_APPOINTMENT_CONFIRMED => [
                'subject'        => "SYNAPSE — {$unitPrefix}Appointment Confirmed",
                'headline'       => 'Appointment Confirmed',
                'summary'        => $scheduledDisplay !== null
                    ? "Your {$unitPhrase} appointment has been confirmed for {$scheduledDisplay}. Sign in to your SYNAPSE portal to view your schedule."
                    : "Your {$unitPhrase} appointment has been confirmed. Sign in to your SYNAPSE portal to view your schedule.",
                'cta_label'      => 'View My Appointments',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => 'portal/appointments',
                'reference_note' => $scheduledDisplay !== null
                    ? ($unitLabel !== null ? "Unit: {$unitLabel} · Schedule: {$scheduledDisplay}" : "Schedule: {$scheduledDisplay}")
                    : ($unitLabel !== null ? "Unit: {$unitLabel}" : null),
            ],
            self::EVENT_APPOINTMENT_CANCELLED_PATIENT => [
                'subject'        => "SYNAPSE — {$unitPrefix}Appointment Cancelled",
                'headline'       => 'Appointment Cancelled',
                'summary'        => "Your {$unitPhrase} appointment has been cancelled. Sign in to your SYNAPSE portal to review your appointments or submit a new request.",
                'cta_label'      => 'View My Appointments',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => 'portal/appointments',
                'reference_note' => $unitLabel !== null ? "Unit: {$unitLabel}" : null,
            ],
            self::EVENT_APPOINTMENT_REMINDER => [
                'subject'        => "SYNAPSE — Upcoming {$unitPrefix}Appointment Reminder",
                'headline'       => 'Upcoming Appointment Reminder',
                'summary'        => $scheduledDisplay !== null
                    ? "This is a reminder for your upcoming {$unitPhrase} appointment on {$scheduledDisplay}. Sign in to your SYNAPSE portal for schedule details."
                    : "This is a reminder that you have an upcoming {$unitPhrase} appointment. Sign in to your SYNAPSE portal for schedule details.",
                'cta_label'      => 'View My Appointments',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => 'portal/appointments',
                'reference_note' => $scheduledDisplay !== null
                    ? ($unitLabel !== null ? "Unit: {$unitLabel} · Schedule: {$scheduledDisplay}" : "Schedule: {$scheduledDisplay}")
                    : ($unitLabel !== null ? "Unit: {$unitLabel}" : null),
            ],
            self::EVENT_APPOINTMENT_REQUESTED_STAFF => [
                'subject'        => "SYNAPSE — New {$unitPrefix}Appointment Request",
                'headline'       => 'Appointment Request Pending Review',
                'summary'        => "A new {$unitPhrase} appointment request is awaiting scheduling review. Sign in to SYNAPSE to inspect the request and assign an available slot.",
                'cta_label'      => 'Review Appointments',
                'portal'         => $unit === 'guidance' ? PortalContext::PORTAL_GUIDANCE : PortalContext::PORTAL_CLINIC,
                'path'           => "{$unitPathPrefix}/appointments",
                'reference_note' => $unitLabel !== null ? "Unit: {$unitLabel}" : null,
            ],
            self::EVENT_APPOINTMENT_CANCELLED_STAFF => [
                'subject'        => "SYNAPSE — {$unitPrefix}Appointment Cancelled",
                'headline'       => 'Department Appointment Cancelled',
                'summary'        => "A {$unitPhrase} appointment has been cancelled. Sign in to SYNAPSE to review your updated department schedule.",
                'cta_label'      => 'Open Department Schedule',
                'portal'         => $unit === 'guidance' ? PortalContext::PORTAL_GUIDANCE : PortalContext::PORTAL_CLINIC,
                'path'           => "{$unitPathPrefix}/appointments",
                'reference_note' => $unitLabel !== null ? "Unit: {$unitLabel}" : null,
            ],

            // Phase 1 — Guidance Call Slips
            self::EVENT_GUIDANCE_CALL_SLIP_ISSUED => [
                'subject'        => 'SYNAPSE — Official Guidance Call Slip Issued',
                'headline'       => 'Official Guidance Call Slip Issued',
                'summary'        => 'An official Guidance Call Slip and matching confirmed appointment have been scheduled for you. Please sign in to your SYNAPSE portal to view the date, time, and details.',
                'cta_label'      => 'View Call Slips',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => 'portal/call-slips',
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],

            // Phase 2 — Cross-Department & Faculty Referrals
            self::EVENT_REFERRAL_RECEIVED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — New Incoming Referral ({$refCode})"
                    : 'SYNAPSE — New Incoming Referral',
                'headline'       => 'Incoming Referral Pending Review',
                'summary'        => "A new referral has been routed to your {$unitPhrase} incoming queue. Sign in to SYNAPSE to review and acknowledge it.",
                'cta_label'      => 'Open Incoming Referrals',
                'portal'         => $unit === 'guidance' ? PortalContext::PORTAL_GUIDANCE : PortalContext::PORTAL_CLINIC,
                'path'           => "{$unitPathPrefix}/referrals?tab=incoming",
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_REFERRAL_ACKNOWLEDGED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Referral Acknowledged ({$refCode})"
                    : 'SYNAPSE — Referral Acknowledged',
                'headline'       => 'Referral Acknowledged',
                'summary'        => 'The receiving department has acknowledged a referral you sent. Sign in to SYNAPSE to check its status.',
                'cta_label'      => 'View Sent Referrals',
                'portal'         => $unit === 'guidance' ? PortalContext::PORTAL_GUIDANCE : PortalContext::PORTAL_CLINIC,
                'path'           => "{$unitPathPrefix}/referrals?tab=sent",
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_REFERRAL_REVIEWED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Referral Under Review ({$refCode})"
                    : 'SYNAPSE — Referral Under Review',
                'headline'       => 'Referral Under Review',
                'summary'        => 'The receiving department has started reviewing a referral you sent. Sign in to SYNAPSE to view its current status.',
                'cta_label'      => 'View Sent Referrals',
                'portal'         => $unit === 'guidance' ? PortalContext::PORTAL_GUIDANCE : PortalContext::PORTAL_CLINIC,
                'path'           => "{$unitPathPrefix}/referrals?tab=sent",
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_REFERRAL_HANDOFF => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Referral Handoff Completed ({$refCode})"
                    : 'SYNAPSE — Referral Handoff Completed',
                'headline'       => 'Referral Handoff Completed',
                'summary'        => 'Receiving care has been linked to a referral you sent. Sign in to SYNAPSE to view the updated referral status.',
                'cta_label'      => 'View Sent Referrals',
                'portal'         => $unit === 'guidance' ? PortalContext::PORTAL_GUIDANCE : PortalContext::PORTAL_CLINIC,
                'path'           => "{$unitPathPrefix}/referrals?tab=sent",
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_REFERRAL_CLOSED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Referral Closed ({$refCode})"
                    : 'SYNAPSE — Referral Closed',
                'headline'       => 'Referral Closed',
                'summary'        => 'The receiving department has closed a referral you sent. Sign in to SYNAPSE to review your referral history.',
                'cta_label'      => 'View Referral History',
                'portal'         => $unit === 'guidance' ? PortalContext::PORTAL_GUIDANCE : PortalContext::PORTAL_CLINIC,
                'path'           => "{$unitPathPrefix}/referrals?tab=history",
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_REFERRAL_DECLINED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Referral Declined ({$refCode})"
                    : 'SYNAPSE — Referral Declined',
                'headline'       => 'Referral Declined',
                'summary'        => 'The receiving department declined a referral you sent. Sign in to SYNAPSE to review your referral history and coordinate follow-up if needed.',
                'cta_label'      => 'View Referral History',
                'portal'         => $unit === 'guidance' ? PortalContext::PORTAL_GUIDANCE : PortalContext::PORTAL_CLINIC,
                'path'           => "{$unitPathPrefix}/referrals?tab=history",
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_REFERRAL_OVERDUE => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Referral Awaiting Acknowledgment ({$refCode})"
                    : 'SYNAPSE — Referral Awaiting Acknowledgment',
                'headline'       => 'Incoming Referral Awaiting Acknowledgment',
                'summary'        => "An incoming referral in your {$unitPhrase} queue has exceeded its acknowledgment window. Sign in to SYNAPSE to review and acknowledge it.",
                'cta_label'      => 'Open Incoming Referrals',
                'portal'         => $unit === 'guidance' ? PortalContext::PORTAL_GUIDANCE : PortalContext::PORTAL_CLINIC,
                'path'           => "{$unitPathPrefix}/referrals?tab=incoming",
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_GUIDANCE_INTAKE_SUBMITTED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — New Guidance Intake Referral ({$refCode})"
                    : 'SYNAPSE — New Guidance Intake Referral',
                'headline'       => 'New Guidance Intake Referral',
                'summary'        => 'A new referral has been submitted to the Guidance intake queue. Sign in to SYNAPSE to review and process it.',
                'cta_label'      => 'Open Guidance Intake',
                'portal'         => PortalContext::PORTAL_GUIDANCE,
                'path'           => 'guidance/intake',
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_GUIDANCE_INTAKE_RECEIVED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Guidance Referral Received ({$refCode})"
                    : 'SYNAPSE — Guidance Referral Received',
                'headline'       => 'Guidance Referral Received',
                'summary'        => 'The Guidance Office has received a student referral you submitted. Sign in to SYNAPSE to check its status.',
                'cta_label'      => 'View My Referrals',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => 'portal/referrals/create',
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_GUIDANCE_INTAKE_ACCEPTED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Guidance Referral Accepted ({$refCode})"
                    : 'SYNAPSE — Guidance Referral Accepted',
                'headline'       => 'Guidance Referral Accepted',
                'summary'        => 'The Guidance Office has accepted a student referral you submitted. Sign in to SYNAPSE to view its current status.',
                'cta_label'      => 'View My Referrals',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => 'portal/referrals/create',
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_GUIDANCE_INTAKE_CASE_LINKED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Guidance Referral Linked to Case ({$refCode})"
                    : 'SYNAPSE — Guidance Referral Linked to Case',
                'headline'       => 'Guidance Referral Linked to Case',
                'summary'        => 'The Guidance Office has linked a student referral you submitted to a counseling case. Sign in to SYNAPSE to track status.',
                'cta_label'      => 'View My Referrals',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => 'portal/referrals/create',
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_GUIDANCE_INTAKE_DECLINED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Guidance Referral Declined ({$refCode})"
                    : 'SYNAPSE — Guidance Referral Declined',
                'headline'       => 'Guidance Referral Declined',
                'summary'        => 'The Guidance Office declined a student referral you submitted. Sign in to SYNAPSE to review your submitted referrals.',
                'cta_label'      => 'View My Referrals',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => 'portal/referrals/create',
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_GUIDANCE_INTAKE_CLOSED => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Guidance Referral Closed ({$refCode})"
                    : 'SYNAPSE — Guidance Referral Closed',
                'headline'       => 'Guidance Referral Closed',
                'summary'        => 'The Guidance Office has closed a student referral you submitted. Sign in to SYNAPSE to view your referral history.',
                'cta_label'      => 'View My Referrals',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => 'portal/referrals/create',
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_GUIDANCE_INTAKE_OVERDUE => [
                'subject'        => $refCode !== null
                    ? "SYNAPSE — Guidance Intake Referral Overdue ({$refCode})"
                    : 'SYNAPSE — Guidance Intake Referral Overdue',
                'headline'       => 'Guidance Intake Referral Awaiting Triage',
                'summary'        => 'A submitted Guidance intake referral has exceeded its review window. Sign in to SYNAPSE to triage it.',
                'cta_label'      => 'Open Guidance Intake',
                'portal'         => PortalContext::PORTAL_GUIDANCE,
                'path'           => 'guidance/intake',
                'reference_note' => $refCode !== null ? "Reference: {$refCode}" : null,
            ],
            self::EVENT_GUIDANCE_SAFETY_ESCALATION => [
                'subject'        => 'SYNAPSE — Crisis Safety Escalation Logged',
                'headline'       => 'Crisis Safety Escalation Requires Supervisor Review',
                'summary'        => 'A Guidance practitioner logged a crisis safety escalation requiring internal supervisor review and acknowledgment. Sign in to SYNAPSE immediately.',
                'cta_label'      => 'Open Guidance Intake',
                'portal'         => PortalContext::PORTAL_GUIDANCE,
                'path'           => 'guidance/intake',
                'reference_note' => null,
            ],
            self::EVENT_GUIDANCE_SAFETY_ESCALATION_OVERDUE => [
                'subject'        => 'SYNAPSE — Unacknowledged Crisis Safety Escalation',
                'headline'       => 'Crisis Safety Escalation Still Unacknowledged',
                'summary'        => 'A logged crisis safety escalation has not yet been acknowledged in SYNAPSE. Sign in immediately to review and confirm response.',
                'cta_label'      => 'Open Guidance Intake',
                'portal'         => PortalContext::PORTAL_GUIDANCE,
                'path'           => 'guidance/intake',
                'reference_note' => null,
            ],

            // Phase 2 — Guidance Counselor Follow-Ups & Intern Co-Sign
            self::EVENT_GUIDANCE_FOLLOWUP_DUE => [
                'subject'        => 'SYNAPSE — Guidance Follow-Up Due Today',
                'headline'       => 'Assigned Follow-Up Due',
                'summary'        => 'An internal follow-up assigned to one of your active Guidance cases is due today. Sign in to SYNAPSE to review your cases.',
                'cta_label'      => 'Open Guidance Cases',
                'portal'         => PortalContext::PORTAL_GUIDANCE,
                'path'           => 'guidance/cases',
                'reference_note' => null,
            ],
            self::EVENT_GUIDANCE_FOLLOWUP_OVERDUE => [
                'subject'        => 'SYNAPSE — Guidance Follow-Up Overdue',
                'headline'       => 'Assigned Follow-Up Overdue',
                'summary'        => 'An internal follow-up assigned to one of your active Guidance cases remains pending past its due date. Sign in to SYNAPSE to review your cases.',
                'cta_label'      => 'Open Guidance Cases',
                'portal'         => PortalContext::PORTAL_GUIDANCE,
                'path'           => 'guidance/cases',
                'reference_note' => null,
            ],
            self::EVENT_GUIDANCE_COSIGN_REQUESTED => [
                'subject'        => 'SYNAPSE — Clinical Form Awaiting Supervisor Co-Signature',
                'headline'       => 'Clinical Form Pending Co-Signature',
                'summary'        => 'A Guidance clinical form has been submitted for your supervisor review and co-signature. Sign in to SYNAPSE to open your co-sign queue.',
                'cta_label'      => 'Open Co-Sign Queue',
                'portal'         => PortalContext::PORTAL_GUIDANCE,
                'path'           => 'guidance/clinical/cosign-queue',
                'reference_note' => $refCode !== null ? "Form Reference: {$refCode}" : null,
            ],
            self::EVENT_INTERN_PLACEMENT_ACTIVATED => [
                'subject'        => "SYNAPSE — {$unitPrefix}Intern Placement Activated",
                'headline'       => 'Student Intern Placement Activated',
                'summary'        => $recipientRole === 'supervisor'
                    ? "A student intern placement assigned under your supervision in {$unitPhrase} is now active. Sign in to SYNAPSE to review placement details."
                    : "Your student intern placement with {$unitPhrase} is now active. Sign in to SYNAPSE to access your assigned workspace.",
                'cta_label'      => $recipientRole === 'supervisor' ? 'Manage Intern Placements' : 'Open SYNAPSE Portal',
                'portal'         => $recipientRole === 'supervisor' ? PortalContext::PORTAL_MAIN : $unitPortal,
                'path'           => $recipientRole === 'supervisor' ? 'admin/interns' : 'portal',
                'reference_note' => $unitLabel !== null ? "Unit: {$unitLabel}" : null,
            ],
            self::EVENT_INTERN_PLACEMENT_REVOKED => [
                'subject'        => "SYNAPSE — {$unitPrefix}Intern Placement Revoked",
                'headline'       => 'Student Intern Placement Revoked',
                'summary'        => $recipientRole === 'supervisor'
                    ? "A student intern placement assigned under your supervision in {$unitPhrase} has been revoked. Sign in to SYNAPSE to review placement records."
                    : "Your student intern placement with {$unitPhrase} has been revoked and your workspace access has been updated. Sign in to SYNAPSE for details.",
                'cta_label'      => $recipientRole === 'supervisor' ? 'Manage Intern Placements' : 'Open SYNAPSE Portal',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => $recipientRole === 'supervisor' ? 'admin/interns' : 'portal',
                'reference_note' => $unitLabel !== null ? "Unit: {$unitLabel}" : null,
            ],

            // Phase 2 — Clinic Inventory Alerts
            self::EVENT_INVENTORY_LOW_STOCK => [
                'subject'        => 'SYNAPSE — Clinic Medicine Stock Low',
                'headline'       => 'Medicine Stock Low',
                'summary'        => 'An active Clinic medicine item has reached or fallen below its minimum stock level. Sign in to SYNAPSE to review medicine inventory.',
                'cta_label'      => 'Open Medicine Inventory',
                'portal'         => PortalContext::PORTAL_CLINIC,
                'path'           => 'clinic/inventory',
                'reference_note' => null,
            ],
            self::EVENT_INVENTORY_NEAR_EXPIRY => [
                'subject'        => 'SYNAPSE — Clinic Medicine Stock Nearing Expiry',
                'headline'       => 'Medicine Stock Nearing Expiry',
                'summary'        => 'An active Clinic medicine batch is approaching its expiration date. Sign in to SYNAPSE to review medicine inventory.',
                'cta_label'      => 'Open Medicine Inventory',
                'portal'         => PortalContext::PORTAL_CLINIC,
                'path'           => 'clinic/inventory',
                'reference_note' => null,
            ],
            self::EVENT_INVENTORY_EXPIRED => [
                'subject'        => 'SYNAPSE — Expired Clinic Medicine Stock Alert',
                'headline'       => 'Expired Medicine Stock On Hand',
                'summary'        => 'Expired medicine stock remains on hand in Clinic inventory. Sign in to SYNAPSE to review affected batches.',
                'cta_label'      => 'Open Medicine Inventory',
                'portal'         => PortalContext::PORTAL_CLINIC,
                'path'           => 'clinic/inventory',
                'reference_note' => null,
            ],

            // Phase 2 — BMG Facilities Faults
            self::EVENT_BMG_COMMAND_FAILED => [
                'subject'        => 'SYNAPSE — BMG Controller Command Failed',
                'headline'       => 'BMG Command Failure Reported',
                'summary'        => 'A BMG controller reported a command failure. Sign in to SYNAPSE to review Facilities operations.',
                'cta_label'      => 'Open Facilities Operations',
                'portal'         => PortalContext::PORTAL_BMG,
                'path'           => 'facilities',
                'reference_note' => null,
            ],
            self::EVENT_BMG_COMMAND_REJECTED => [
                'subject'        => 'SYNAPSE — BMG Controller Command Rejected',
                'headline'       => 'BMG Command Rejected',
                'summary'        => 'A BMG controller rejected a dispatched command. Sign in to SYNAPSE to review Facilities operations.',
                'cta_label'      => 'Open Facilities Operations',
                'portal'         => PortalContext::PORTAL_BMG,
                'path'           => 'facilities',
                'reference_note' => null,
            ],
            self::EVENT_BMG_COMMAND_EXPIRED => [
                'subject'        => 'SYNAPSE — BMG Controller Command Expired',
                'headline'       => 'BMG Command Deadline Elapsed',
                'summary'        => 'A BMG command deadline elapsed without an accepted completion from the controller. Sign in to SYNAPSE to review Facilities operations.',
                'cta_label'      => 'Open Facilities Operations',
                'portal'         => PortalContext::PORTAL_BMG,
                'path'           => 'facilities',
                'reference_note' => null,
            ],
            self::EVENT_BMG_RUN_FAILED => [
                'subject'        => 'SYNAPSE — BMG Rotation Failure Reported',
                'headline'       => 'BMG Rotation Failure Reported',
                'summary'        => 'A BMG controller reported a failed rotation run. Sign in to SYNAPSE to review Facilities operations.',
                'cta_label'      => 'Open Facilities Operations',
                'portal'         => PortalContext::PORTAL_BMG,
                'path'           => 'facilities',
                'reference_note' => null,
            ],
            self::EVENT_BMG_RUN_INTERRUPTED => [
                'subject'        => 'SYNAPSE — BMG Rotation Interruption Reported',
                'headline'       => 'BMG Rotation Interruption Reported',
                'summary'        => 'A BMG controller reported an interrupted rotation run. Sign in to SYNAPSE to review Facilities operations.',
                'cta_label'      => 'Open Facilities Operations',
                'portal'         => PortalContext::PORTAL_BMG,
                'path'           => 'facilities',
                'reference_note' => null,
            ],
            self::EVENT_BMG_DEVICE_OFFLINE => [
                'subject'        => 'SYNAPSE — BMG Controller Contact Overdue',
                'headline'       => 'BMG Controller Offline Alert',
                'summary'        => 'An active BMG controller has not contacted the server within the configured interval. Sign in to SYNAPSE to review Facilities operations.',
                'cta_label'      => 'Open Facilities Operations',
                'portal'         => PortalContext::PORTAL_BMG,
                'path'           => 'facilities',
                'reference_note' => null,
            ],
            self::EVENT_BMG_RTC_INVALID => [
                'subject'        => 'SYNAPSE — BMG Controller Clock Fault Reported',
                'headline'       => 'BMG Clock Fault Reported',
                'summary'        => 'A BMG controller explicitly reported an invalid clock. Sign in to SYNAPSE to review Facilities operations.',
                'cta_label'      => 'Open Facilities Operations',
                'portal'         => PortalContext::PORTAL_BMG,
                'path'           => 'facilities',
                'reference_note' => null,
            ],

            default => [
                'subject'        => 'SYNAPSE — New Operational Notification',
                'headline'       => 'SYNAPSE Notification',
                'summary'        => 'You have a new update waiting in SYNAPSE. Sign in to view details.',
                'cta_label'      => 'Open SYNAPSE',
                'portal'         => PortalContext::PORTAL_MAIN,
                'path'           => 'portal',
                'reference_note' => null,
            ],
        };
    }

    private function resolveActionUrl(string $portal, string $path): string
    {
        try {
            return PortalContext::urlFor($portal, $path);
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'email.transactional.url_fallback', [
                'portal' => $portal,
            ], 'debug');

            return site_url(ltrim($path, '/'));
        }
    }
}
