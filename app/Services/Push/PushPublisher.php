<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Services\NotificationService;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Config\Push;
use Throwable;

/**
 * Publishes a committed notification to the recipient's devices.
 *
 * The contract mirrors NotificationInvalidation exactly: hints are published only
 * after the owning transaction commits, every recipient is authorized against the
 * live inbox authority, one request is budget-bounded, and no transport failure
 * can ever fail the business write that produced the notification.
 */
final class PushPublisher
{
    private const BUDGET_SECONDS = 1.0;
    private const MAX_ATTEMPTS = 8;
    private const PUBLISH_TIMEOUT = 0.25;

    /** Only notices that have a mobile surface are delivered as a push. */
    private const MESSAGES = [
        'appointment_confirmed' => [
            'title' => 'Appointment confirmed',
            'body' => 'Your appointment has been confirmed. Open the app to see the details.',
        ],
        'announcement_published' => [
            'title' => 'New announcement',
            'body' => 'A campus announcement is available in your portal.',
        ],
        'survey_published' => [
            'title' => 'New survey',
            'body' => 'An identified Guidance survey is available in your portal.',
        ],
        'team_task_assigned' => ['title' => 'Team task update', 'body' => 'A team task needs your attention. Open Team Workspace for details.'],
        'team_task_unassigned' => ['title' => 'Team task update', 'body' => 'A team task assignment changed. Open Team Workspace for details.'],
        'team_task_updated' => ['title' => 'Team task update', 'body' => 'A team task changed. Open Team Workspace for details.'],
        'team_task_status' => ['title' => 'Team task update', 'body' => 'A team task status changed. Open Team Workspace for details.'],
        'team_task_commented' => ['title' => 'Team task update', 'body' => 'A team task has a new comment. Open Team Workspace for details.'],
        'team_task_triage' => ['title' => 'Team task needs an owner', 'body' => 'An unassigned team task needs an owner. Open Team Workspace for details.'],
        'team_event_added' => ['title' => 'Team calendar update', 'body' => 'A team calendar event changed. Open Team Workspace for details.'],
        'team_event_removed' => ['title' => 'Team calendar update', 'body' => 'A team calendar event changed. Open Team Workspace for details.'],
        'team_event_updated' => ['title' => 'Team calendar update', 'body' => 'A team calendar event changed. Open Team Workspace for details.'],
        'team_event_cancelled' => ['title' => 'Team calendar update', 'body' => 'A team calendar event changed. Open Team Workspace for details.'],
        'team_chat_mentioned' => ['title' => 'Team chat mention', 'body' => 'You were mentioned in Team Workspace chat. Open the app for details.'],
    ];

    private readonly \Closure $recipients;
    private readonly \Closure $permitted;
    private readonly \Closure $send;
    private readonly \Closure $sendTeam;
    private readonly \Closure $teamCapable;
    private readonly bool $enabled;
    private readonly \Closure $clock;
    private ?float $deadline = null;
    private int $attempts = 0;
    private bool $transportFailed = false;
    /** @var list<int> Notification ids the attempt budget never reached. */
    private array $skipped = [];

    public function __construct(
        private readonly ?BaseConnection $db = null,
        ?callable $recipients = null,
        ?callable $permitted = null,
        ?callable $send = null,
        ?bool $enabled = null,
        ?callable $clock = null,
        ?callable $teamCapable = null,
        ?callable $sendTeam = null,
    ) {
        $this->enabled = $enabled ?? config(Push::class)->isConfigured();
        $this->recipients = \Closure::fromCallable($recipients ?? function (int $tenant, array $ids): array {
            $db = $this->db ?? Database::connect();
            $present = \App\Services\Database\SchemaCapabilities::fieldNames($db, 'notifications');
            $optional = array_values(array_intersect([
                'appointment_id', 'announcement_id', 'survey_id',
                'team_unit', 'team_event_id', 'team_task_id', 'chat_unit', 'chat_message_id',
            ], $present));
            $select = ['n.id', 'n.branch_id', 'COALESCE(n.recipient_user_id,u.id) AS recipient_user_id', 'n.type'];
            foreach ($optional as $field) {
                $select[] = 'n.' . $field;
            }
            return $db->table('notifications n')->distinct()->select(implode(',', $select), false)
                ->join('user_accounts u', 'u.branch_id=n.branch_id AND u.person_id=n.recipient_person_id AND u.status=\'active\' AND u.deleted_at IS NULL', 'left')
                ->where('n.branch_id', $tenant)->whereIn('n.id', $ids)->get()->getResultArray();
        });
        $this->permitted = \Closure::fromCallable($permitted ?? [new NotificationService(), 'canReceiveInvalidation']);
        $transport = new PushTransport();
        $this->send = \Closure::fromCallable($send ?? [$transport, 'send']);
        $this->sendTeam = \Closure::fromCallable($sendTeam ?? ($send !== null ? $send : [$transport, 'sendTeam']));
        // Older schemas have no capability columns, so PushTokenService fails closed.
        $this->teamCapable = \Closure::fromCallable($teamCapable ?? [$transport, 'teamCapable']);
        $this->clock = \Closure::fromCallable($clock ?? static fn (): float => hrtime(true) / 1e9);
    }

    /**
     * Publish the notifications created by a transaction that has just committed.
     *
     * @param list<int> $notificationIds
     */
    public function publishCommitted(int $tenant, array $notificationIds): void
    {
        if (!$this->enabled || $tenant < 1 || $this->transportFailed) {
            return;
        }
        try {
            $ids = array_values(array_unique(array_filter($notificationIds, static fn ($id) => is_int($id) && $id > 0)));
            $db = $this->db ?? Database::connect();
            // Nested commits are not durable. A parent must call again after its outer commit.
            if ($ids === [] || $db->transDepth !== 0 || !$db->transStatus()) {
                return;
            }
            $this->deadline ??= ($this->clock)() + self::BUDGET_SECONDS;

            $audience = ($this->recipients)($tenant, $ids);
            $audience = is_array($audience) ? $audience : iterator_to_array($audience);

            if (!$this->hasBudget()) {
                $this->recordSkipped($audience, 0);
                return;
            }
            foreach ($audience as $index => $recipient) {
                if (!$this->hasBudget()) {
                    $this->recordSkipped($audience, $index);
                    return;
                }
                $user = (int) ($recipient['recipient_user_id'] ?? 0);
                if ($user < 1 || (int) ($recipient['branch_id'] ?? 0) !== $tenant) {
                    continue;
                }
                $message = $this->message($recipient);
                if ($message === null) {
                    // No mobile surface for this notice kind.
                    continue;
                }
                try {
                    $permitted = ($this->permitted)($tenant, $user, [$recipient['id']]);
                } catch (Throwable $error) {
                    // Silently dropping a recipient because authorization threw is indistinguishable
                    // from an unauthorized recipient, so the failure must be recorded (CWE-390).
                    \App\Services\Logging\SafeExceptionLogger::log($error, 'push.publisher.authorization', [
                        'branch_id'    => $tenant,
                        'recipient_id' => $recipient['id'] ?? 0,
                    ], 'warning');
                    continue;
                }
                if (!$permitted) {
                    continue;
                }
                $team = $this->teamType((string) ($recipient['type'] ?? ''));
                if ($team) {
                    try {
                        if (!(bool) ($this->teamCapable)($tenant, $user)) {
                            continue;
                        }
                    } catch (Throwable $error) {
                        \App\Services\Logging\SafeExceptionLogger::log($error, 'push.publisher.team_capability', [
                            'branch_id'    => $tenant,
                            'recipient_id' => $recipient['id'] ?? 0,
                        ], 'warning');
                        continue;
                    }
                }
                if (!$this->hasBudget()) {
                    $this->recordSkipped($audience, $index);
                    return;
                }
                ++$this->attempts;
                try {
                    $sender = $team ? $this->sendTeam : $this->send;
                    if ($sender($tenant, $user, $message) !== false) {
                        continue;
                    }
                } catch (Throwable $error) {
                    // A transport outage is request-wide, not a reason to retry every recipient.
                    \App\Services\Logging\SafeExceptionLogger::log($error, 'push.publisher.transport', [
                        'branch_id'    => $tenant,
                        'recipient_id' => $recipient['id'] ?? 0,
                    ], 'warning');
                }
                $this->transportFailed = true;
                return;
            }
        } catch (Throwable $error) {
            // The durable inbox row remains available through reconciliation polling.
            \App\Services\Logging\SafeExceptionLogger::log($error, 'push.publisher.audience', [
                'branch_id' => $tenant,
            ], 'warning');
        }
    }

    /**
     * The push payload for one notification, or null when the notice has no
     * mobile surface.
     *
     * @return array{title: string, body: string, data: array<string, string>}|null
     */
    private function message(array $recipient): ?array
    {
        $type = (string) ($recipient['type'] ?? '');
        $template = self::MESSAGES[$type] ?? null;
        if ($template === null) {
            return null;
        }
        $id = $this->targetId($type, $recipient);
        if ($id === null) {
            return null;
        }
        $data = ['type' => $type, 'id' => (string) $id];
        if ($this->teamType($type)) {
            $unit = $type === 'team_chat_mentioned' ? ($recipient['chat_unit'] ?? null) : ($recipient['team_unit'] ?? null);
            if (!in_array($unit, ['clinic', 'guidance', 'facilities'], true)) {
                return null;
            }
            $data['type'] = match (true) {
                str_starts_with($type, 'team_task_') => 'team_task',
                str_starts_with($type, 'team_event_') => 'team_event',
                default => 'team_chat_message',
            };
            $data['unit'] = $unit;
        }
        return $template + ['data' => $data];
    }

    private function targetId(string $type, array $recipient): ?int
    {
        $column = match (true) {
            $type === 'appointment_confirmed' => 'appointment_id',
            $type === 'announcement_published' => 'announcement_id',
            $type === 'survey_published' => 'survey_id',
            str_starts_with($type, 'team_task_') => 'team_task_id',
            str_starts_with($type, 'team_event_') => 'team_event_id',
            $type === 'team_chat_mentioned' => 'chat_message_id',
            default => null,
        };
        if ($column === null || !array_key_exists($column, $recipient)) {
            return null;
        }
        $id = filter_var($recipient[$column], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    private function teamType(string $type): bool
    {
        return str_starts_with($type, 'team_task_') || str_starts_with($type, 'team_event_')
            || $type === 'team_chat_mentioned';
    }

    private function hasBudget(): bool
    {
        return $this->attempts < self::MAX_ATTEMPTS
            && ($this->clock)() + self::PUBLISH_TIMEOUT <= $this->deadline;
    }

    /**
     * Records the recipients the attempt budget never reached.
     *
     * The shared attempt budget is deliberate (see testAttemptBudgetIsSharedAcrossBatches): it bounds the
     * latency a business write can inherit. What was missing is that the resulting loss was silent — a
     * campus-wide announcement could drop every recipient past the budget with no trace. This makes the
     * loss observable and hands the ids to a caller (or the Phase 2 queue) that can retry them.
     *
     * @param array<int, array<string, mixed>> $audience
     */
    private function recordSkipped(array $audience, int $fromIndex): void
    {
        foreach (array_slice($audience, $fromIndex, null, true) as $recipient) {
            $id = (int) ($recipient['id'] ?? 0);
            if ($id > 0) {
                $this->skipped[] = $id;
            }
        }

        if ($this->skipped !== []) {
            log_message(
                'warning',
                'Push attempt budget exhausted after {attempts} attempt(s); {skipped} notification(s) were not delivered.',
                ['attempts' => $this->attempts, 'skipped' => count($this->skipped)]
            );
        }
    }

    /**
     * Notification ids the attempt budget never reached, for retry or queueing.
     *
     * @return list<int>
     */
    public function skippedNotificationIds(): array
    {
        return array_values(array_unique($this->skipped));
    }

    /**
     * Enqueues any notification IDs skipped due to the synchronous 8-attempt cap into the
     * persistent background job queue so a worker can deliver the full audience in chunks.
     */
    public function drainSkippedToQueue(\App\Services\Queue\BackgroundJobQueue $queue, int $tenantId): ?int
    {
        $skipped = $this->skippedNotificationIds();
        if ($skipped === [] || $tenantId < 1 || ! $queue->isReady()) {
            return null;
        }

        $jobId = $queue->enqueue(
            $tenantId,
            \App\Services\Queue\Jobs\PushFanoutJob::class,
            ['notification_ids' => $skipped],
            \App\Services\Queue\Jobs\PushFanoutJob::QUEUE
        );
        $this->skipped = [];

        return $jobId;
    }
}
