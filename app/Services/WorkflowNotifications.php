<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Email\TransactionalEmailService;
use App\Services\Logging\SafeExceptionLogger;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Config\WorkflowAlerts;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Identifier-only transactional outbox. Dispatch separately; never fan out during care/device writes. */
final class WorkflowNotifications
{
    /** kind => [subject table, audience, title, generic message]; cancellation suffixes name recipients, not actors. */
    private const EVENTS = [
        'appointment_requested_staff' => ['appointments', 'schedulers', 'Appointment request', 'An appointment request needs scheduling review.'],
        'appointment_cancelled_patient' => ['appointments', 'patient', 'Appointment cancelled', 'An appointment was cancelled. Open your appointments for details.'],
        'appointment_cancelled_staff' => ['appointments', 'schedulers', 'Appointment cancelled', 'An appointment was cancelled. Review the department schedule.'],
        'appointment_reminder' => ['appointments', 'patient', 'Upcoming appointment', 'An appointment is approaching. Open your appointments for details.'],
        'referral_acknowledged' => ['referrals', 'issuer', 'Referral acknowledged', 'The receiving department acknowledged a referral you sent.'],
        'referral_reviewed' => ['referrals', 'issuer', 'Referral under review', 'The receiving department started reviewing a referral you sent.'],
        'referral_handoff' => ['referrals', 'issuer', 'Referral handoff completed', 'Receiving care was linked to a referral you sent.'],
        'referral_closed' => ['referrals', 'issuer', 'Referral closed', 'The receiving department closed a referral you sent.'],
        'referral_declined' => ['referrals', 'issuer', 'Referral declined', 'The receiving department declined a referral you sent. Open Referrals to review.'],
        'referral_overdue' => ['referrals', 'referral_receivers', 'Referral awaiting acknowledgment', 'An incoming referral has exceeded its acknowledgment window. Open Incoming Referrals.'],
        'guidance_intake_submitted' => ['guidance_intake_referrals', 'guidance_intake_staff', 'New Guidance intake referral', 'A new referral has been submitted to the Guidance intake queue. Open Intake & Safety Triage to review.'],
        'guidance_intake_crisis_submitted' => ['guidance_intake_referrals', 'guidance_supervisors', 'Crisis Guidance intake referral', 'A referral marked Crisis has been submitted to Guidance Intake and requires urgent supervisor review.'],
        'guidance_intake_received' => ['guidance_intake_referrals', 'intake_referrer', 'Guidance referral received', 'The Guidance Office has received a student referral you submitted. Open Student Referral to check status.'],
        'guidance_intake_accepted' => ['guidance_intake_referrals', 'intake_referrer', 'Guidance referral accepted', 'The Guidance Office has accepted a student referral you submitted. Open Student Referral to check status.'],
        'guidance_intake_case_linked' => ['guidance_intake_referrals', 'intake_referrer', 'Guidance referral linked to case', 'The Guidance Office has linked a student referral you submitted to a counseling case.'],
        'guidance_intake_declined' => ['guidance_intake_referrals', 'intake_referrer', 'Guidance referral declined', 'The Guidance Office declined a student referral you submitted. Open Student Referral for status.'],
        'guidance_intake_closed' => ['guidance_intake_referrals', 'intake_referrer', 'Guidance referral closed', 'The Guidance Office has closed a student referral you submitted.'],
        'guidance_intake_overdue' => ['guidance_intake_referrals', 'guidance_intake_staff', 'Intake referral awaiting triage', 'A submitted Guidance intake referral is awaiting review. Open Guidance Intake.'],
        'guidance_safety_escalation' => ['guidance_safety_escalations', 'guidance_supervisors', 'Crisis safety escalation logged', 'A practitioner logged a crisis safety escalation requiring supervisor review and acknowledgment.'],
        'guidance_safety_escalation_overdue' => ['guidance_safety_escalations', 'guidance_supervisors', 'Safety escalation unacknowledged', 'A logged crisis safety escalation has not yet been acknowledged. Review immediately in Guidance Intake.'],
        'guidance_call_slip_issued' => ['guidance_call_slips', 'patient', 'Guidance Call Slip', 'An official Guidance Call Slip and appointment schedule have been issued for you. Open Call Slips or My Appointments to view details.'],
        'queue_ticket_skipped' => ['queue_entries', 'patient', 'Queue ticket on hold', 'Your waiting ticket was placed on hold. Speak to reception before the recall window expires to rejoin the line.'],
        'queue_ticket_no_show' => ['queue_entries', 'patient', 'Queue ticket marked no-show', 'Your waiting ticket was marked no-show. Please check in at reception if you still need to be seen.'],
        'guidance_followup_due' => ['guidance_followups', 'counsellor', 'Follow-up due', 'An internal follow-up assigned to your case is due. Open Guidance cases.'],
        'guidance_followup_overdue' => ['guidance_followups', 'counsellor', 'Follow-up overdue', 'An internal follow-up remains pending. Review your Guidance cases.'],
        'guidance_case_transfer_requested' => ['guidance_case_transfers', 'transfer_recipient', 'Incoming case transfer or consultation', 'A counselor sent you a case transfer or consultation offer. Open Guidance Cases to accept or decline.'],
        'guidance_case_transfer_responded' => ['guidance_case_transfers', 'transfer_requester', 'Case transfer offer updated', 'The receiving counselor responded to your case transfer or consultation request. Open Guidance Cases to review.'],
        'clinic_encounter_review_requested' => ['patient_charts', 'clinic_sealers', 'Clinical draft ready to seal', 'A student nurse saved a clinical draft awaiting attending review and seal.'],
        'clinic_isolation_threshold' => ['clinic_cases', 'clinic_isolation_leads', 'Communicable threshold advisory', 'An anonymized communicable disease threshold was reached. Open Isolation & Outbreaks to review.'],
        'clinic_isolation_cleared' => ['clinic_cases', 'patient', 'Clinic clearance status updated', 'Your University Clinic return-to-campus clearance status has been updated. Open My Health Portal for details.'],
        'inventory_low_stock' => ['clinic_medicines', 'inventory', 'Medicine stock low', 'An active medicine needs stock review. Open medicine inventory.'],
        'inventory_near_expiry' => ['clinic_medicine_batches', 'inventory', 'Medicine stock nearing expiry', 'Stock is approaching its expiration date. Open medicine inventory.'],
        'inventory_expired' => ['clinic_medicine_batches', 'inventory', 'Expired medicine stock', 'Expired stock remains on hand. Review it in medicine inventory.'],
        'bmg_command_completed' => ['bmg_rotation_commands', 'requester', 'BMG command reported complete', 'A controller reported a command complete. This is not independent verification of physical operation.'],
        'bmg_command_failed' => ['bmg_rotation_commands', 'requester', 'BMG command failed', 'A controller reported a command failure. Review Facilities operations.'],
        'bmg_command_rejected' => ['bmg_rotation_commands', 'requester', 'BMG command rejected', 'A controller rejected a command. Review Facilities operations.'],
        'bmg_command_cancelled' => ['bmg_rotation_commands', 'requester', 'BMG command cancelled', 'A pending command was cancelled. Review Facilities operations.'],
        'bmg_command_expired' => ['bmg_rotation_commands', 'requester', 'BMG command expired', 'A command deadline elapsed without an accepted completion. Review Facilities operations.'],
        'bmg_run_failed' => ['bmg_rotation_runs', 'facilities', 'BMG rotation failure reported', 'A controller reported a failed rotation. Review Facilities operations.'],
        'bmg_run_interrupted' => ['bmg_rotation_runs', 'facilities', 'BMG rotation interruption reported', 'A controller reported an interrupted rotation. Review Facilities operations.'],
        'bmg_device_offline' => ['bmg_devices', 'facilities', 'BMG contact overdue', 'An active controller has not contacted the server within the configured interval.'],
        'bmg_device_recovered' => ['bmg_devices', 'facilities', 'BMG contact restored', 'Controller contact resumed after an overdue-contact alert. This does not verify motor operation.'],
        'bmg_rtc_invalid' => ['bmg_devices', 'facilities', 'BMG clock fault reported', 'A controller explicitly reported an invalid clock. Review Facilities operations.'],
        'bmg_rtc_recovered' => ['bmg_devices', 'facilities', 'BMG clock recovery reported', 'A controller explicitly reported clock recovery after a clock fault.'],
    ];

    private BaseConnection $db;
    private WorkflowAlerts $config;
    public function __construct(?BaseConnection $db = null, ?WorkflowAlerts $config = null, private ?DateTimeImmutable $now = null)
    {
        $this->db = $db ?? Database::connect();
        $this->config = $config ?? config(WorkflowAlerts::class);
    }

    public static function available(?BaseConnection $db = null): bool
    {
        $db ??= Database::connect();
        return \App\Services\Database\SchemaCapabilities::tableExists($db, 'workflow_events') && \App\Services\Database\SchemaCapabilities::fieldExists($db, 'workflow_event_id', 'notifications');
    }

    public static function kinds(): array { return array_keys(self::EVENTS); }

    public static function record(BaseConnection $db, string $kind, string $unit, int $subjectId, string $occurrence, ?int $actorId = null): void
    {
        if (!isset(self::EVENTS[$kind]) || !in_array($unit, ['clinic', 'guidance', 'facilities'], true)
            || $subjectId < 1 || !preg_match('/\A[A-Za-z0-9_.:-]{1,96}\z/D', $occurrence) || ($actorId !== null && $actorId < 1)) {
            throw new InvalidArgumentException('Invalid workflow event.', 422);
        }
        if ($db->transDepth < 1 || !$db->transStatus()) throw new RuntimeException('Workflow events require the owning transaction.', 503);
        $table = self::EVENTS[$kind][0];
        $physicalTable = match ($table) {
            'guidance_intake_referrals'   => 'referrals',
            'guidance_safety_escalations' => 'guidance_safety_assessments',
            'guidance_followups'          => 'patient_charts',
            'guidance_case_transfers'     => 'guidance_case_assignments',
            'bmg_rotation_commands', 'bmg_rotation_runs' => 'bmg_device_records',
            default => $table,
        };
        if (!\App\Services\Database\SchemaCapabilities::tableExists($db, $table)
            && \App\Services\Database\SchemaCapabilities::tableExists($db, $physicalTable)) {
            $queryTable = $physicalTable;
        } else {
            $queryTable = $table;
        }
        $source = $db->table($queryTable)->where('id', $subjectId)->get()->getRowArray();
        $tenant = (int) ($source['branch_id'] ?? 0);
        $sourceUnit = match ($table) {
            'appointments' => $source['unit'] ?? null,
            'referrals' => ($kind === 'referral_overdue' || ($source['source_module'] ?? null) === 'employee')
                ? ($source['target_module'] ?? null)
                : ($source['source_module'] ?? null),
            'guidance_followups', 'guidance_intake_referrals', 'guidance_safety_escalations', 'guidance_call_slips', 'guidance_case_transfers' => 'guidance',
            'queue_entries' => $source['unit'] ?? null,
            'clinic_medicines', 'clinic_medicine_batches', 'patient_charts', 'clinic_cases' => 'clinic',
            default => 'facilities',
        };
        if ($tenant < 1 || $sourceUnit !== $unit || ($actorId !== null
            && $db->table('user_accounts')->where('branch_id', $tenant)->where('id', $actorId)->countAllResults() !== 1)) {
            throw new RuntimeException('Workflow source not found in the expected scope.', 503);
        }
        // Device APIs derive tenant from their persisted source, not an unrelated human session.
        // A command deadline has one identity whether discovered by polling or the scheduled scanner.
        if ($kind === 'bmg_command_expired') $occurrence = 'terminal';
        $key = hash('sha256', implode('|', [$kind, $unit, $subjectId, $occurrence]));
        $identity = ['branch_id' => $tenant, 'event_key' => $key];
        if ($db->table('workflow_events')->where($identity)->countAllResults() > 0) return;
        $stamp = gmdate('Y-m-d H:i:s');
        if (!$db->table('workflow_events')->insert($identity + [
            'unit' => $unit, 'event_kind' => $kind, 'subject_kind' => $table, 'subject_id' => $subjectId,
            'actor_user_id' => $actorId, 'occurrence_key' => $occurrence, 'occurred_at' => $stamp,
            'created_at' => $stamp, 'available_at' => $stamp, 'attempts' => 0, 'processed_at' => null, 'last_error' => null,
        ])) throw new RuntimeException('Unable to record workflow event.', 503);
    }

    /** Finite current-tenant batch. Row locks and delivery keys serialize concurrent workers. */
    public function dispatch(int $limit = 100): array
    {
        if ($limit < 1 || $limit > $this->config->maximumDispatchLimit || $this->config->maxAttempts < 1) throw new InvalidArgumentException('Invalid dispatch configuration.');
        if ($this->db->transDepth !== 0) throw new RuntimeException('Workflow dispatch requires independent transactions.');
        $result = ['processed' => 0, 'failed' => 0];
        if (!$this->config->enabled) return $result;
        if (!self::available($this->db)) throw new RuntimeException('Workflow notification migration is required.', 503);
        $tenant = CurrentBranch::id();
        if ($this->db->table('branches')->where('id', $tenant)->where('is_active', 1)->where('deleted_at', null)->countAllResults() !== 1) return $result;
        $stamp = $this->clock()->format('Y-m-d H:i:s');
        $pending = $this->db->table('workflow_events')->select('id')->where('branch_id', $tenant)->where('processed_at', null)
            ->where('available_at <=', $stamp)->where('attempts <', $this->config->maxAttempts)->orderBy('id')->limit($limit)->get()->getResultArray();
        foreach ($pending as $candidate) {
            $event = null;
            $ids = [];
            /** @var list<array{user_id: ?int, person_id: ?int}> $emailTargets */
            $emailTargets = [];
            $this->db->resetTransStatus();
            if (!$this->db->transBegin()) throw new RuntimeException('Unable to begin notification delivery.');
            try {
                $event = $this->db->query('SELECT * FROM ' . $this->table('workflow_events') . ' WHERE branch_id=? AND id=?'
                    . ($this->db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : ''), [$tenant, $candidate['id']])->getRowArray();
                if ($event === null || $event['processed_at'] !== null || $event['available_at'] > $stamp || (int) $event['attempts'] >= $this->config->maxAttempts) {
                    $this->must($this->db->transCommit());
                    continue;
                }
                $definition = self::EVENTS[$event['event_kind']] ?? null;
                if ($definition === null || $definition[0] !== $event['subject_kind']) throw new RuntimeException('Unsupported workflow event.');
                if ($definition[1] === 'patient') {
                    $person = $this->personalRecipient($event);
                    if ($person !== null) {
                        $delivered = $this->deliver($event, ['recipient_person_id' => $person, 'recipient_user_id' => null]);
                        if ($delivered !== []) {
                            $ids = $delivered;
                            $emailTargets[] = ['user_id' => null, 'person_id' => $person];
                        }
                    }
                } else {
                    $users = $this->candidates($event, $definition[1]);
                    foreach ($users as $user) {
                        $scope = ['branch_id' => $tenant, 'recipient_user_id' => (int) $user['id'],
                            'recipient_person_id' => $user['person_id'] === null ? null : (int) $user['person_id']];
                        if ($this->eligibleEvents($scope)->where('we.id', $event['id'])->countAllResults() > 0) {
                            $delivered = $this->deliver($event, ['recipient_user_id' => (int) $user['id'], 'recipient_person_id' => null]);
                            if ($delivered !== []) {
                                $ids = [...$ids, ...$delivered];
                                $emailTargets[] = ['user_id' => (int) $user['id'], 'person_id' => null];
                            }
                        }
                    }
                }
                $this->must($this->db->table('workflow_events')->where('branch_id', $tenant)->where('id', $event['id'])
                    ->update(['attempts' => (int) $event['attempts'] + 1, 'processed_at' => $stamp, 'last_error' => null]));
                if (!$this->db->transStatus()) throw new RuntimeException('Notification delivery transaction failed.');
                $this->must($this->db->transCommit());
                $result['processed']++;
            } catch (Throwable $e) {
                SafeExceptionLogger::log($e, 'workflow.notifications.deliver', [
                    'event_id' => $event !== null ? (int) ($event['id'] ?? 0) : 0,
                ], 'error');
                $this->db->transRollback();
                $this->db->resetTransStatus();
                $result['failed']++;
                $ids = [];
                $emailTargets = [];
                if ($event !== null) {
                    $attempt = (int) $event['attempts'] + 1;
                    $this->db->table('workflow_events')->where('branch_id', $tenant)->where('id', $event['id'])
                        ->where('processed_at', null)->where('attempts', $event['attempts'])->update([
                            'attempts' => $attempt, 'last_error' => 'DELIVERY_FAILED',
                            'available_at' => $this->clock()->modify('+' . min(60, 2 ** min(6, $attempt)) . ' minutes')->format('Y-m-d H:i:s'),
                        ]);
                }
            }
            if ($ids !== []) (new NotificationInvalidation($this->db))->publishCommitted($tenant, $ids);
            if ($event !== null && $emailTargets !== [] && TransactionalEmailService::isWorkflowEmailEvent((string) $event['event_kind'])) {
                $this->enqueueWorkflowEmails($tenant, $event, $emailTargets);
            }
        }
        return $result;
    }

    /** Best-effort post-commit dispatch so bells and emails fire immediately without waiting for cron. */
    public static function dispatchBestEffort(int $limit = 20, ?BaseConnection $db = null): void
    {
        $conn = $db ?? Database::connect();
        if ($conn->transDepth !== 0 || !self::available($conn)) {
            return;
        }
        try {
            (new self($conn))->dispatch($limit);
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'workflow.notifications.dispatch_best_effort', [], 'warning');
        }
    }

    /** Best-effort post-commit inventory alert scan + dispatch so low-stock/expiry bells fire without cron. */
    public static function scanAndDispatchInventoryBestEffort(?BaseConnection $db = null, int $limit = 20): void
    {
        $conn = $db ?? Database::connect();
        if ($conn->transDepth !== 0 || !self::available($conn)) {
            return;
        }
        try {
            (new WorkflowNotificationScanner($conn))->scan();
            (new self($conn))->dispatch($limit);
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'workflow.notifications.inventory_best_effort', [], 'warning');
        }
    }

    private function candidates(array $event, string $audience): array
    {
        $query = $this->db->table('user_accounts')->select('id,person_id')->where('branch_id', $event['branch_id'])
            ->where('status', 'active')->where('deleted_at', null);
        if (!in_array($audience, ['intake_referrer', 'issuer'], true)) {
            $roles = match ($audience) {
                'guidance_supervisors' => ['guidance_supervisor', 'guidance_admin'],
                'referral_receivers' => $event['unit'] === 'clinic'
                    ? ['clinic_admin', 'clinic_staff', 'clinic_physician']
                    : ['guidance_admin', 'guidance_supervisor', 'counsellor'],
                'guidance_intake_staff' => ['guidance_admin', 'guidance_supervisor', 'counsellor'],
                'clinic_sealers' => ['clinic_admin', 'clinic_physician', 'clinic_staff'],
                'clinic_isolation_leads' => ['clinic_admin', 'clinic_physician'],
                default => PortalContext::allowedRoles($event['unit'] === 'facilities' ? 'bmg' : $event['unit']),
            };
            $query->whereIn('role', $roles);
        }
        if (in_array($audience, ['issuer', 'intake_referrer', 'counsellor', 'requester', 'transfer_recipient', 'transfer_requester'], true)) {
            $kindTable = (string) $event['subject_kind'];
            $physicalTable = match ($kindTable) {
                'guidance_intake_referrals'   => 'referrals',
                'guidance_safety_escalations' => 'guidance_safety_assessments',
                'guidance_followups'          => 'patient_charts',
                'guidance_case_transfers'     => 'guidance_case_assignments',
                'bmg_rotation_commands', 'bmg_rotation_runs' => 'bmg_device_records',
                default => $kindTable,
            };
            $queryTable = (!\App\Services\Database\SchemaCapabilities::tableExists($this->db, $kindTable)
                && \App\Services\Database\SchemaCapabilities::tableExists($this->db, $physicalTable))
                ? $physicalTable : $kindTable;
            $source = $this->db->table($queryTable)->where('branch_id', $event['branch_id'])->where('id', $event['subject_id'])->get()->getRowArray();
            if ($audience === 'intake_referrer' && !empty($source['clinic_referral_id'])) {
                return [];
            }
            $owner = match ($audience) {
                'issuer', 'intake_referrer' => $source['issuer_user_id'] ?? null,
                'requester' => $source['created_by_user_id'] ?? null,
                'transfer_recipient' => $source['to_counsellor_user_id'] ?? $source['counsellor_user_id'] ?? null,
                'transfer_requester' => $source['from_counsellor_user_id'] ?? null,
                default => $source === null ? null : $this->db->table('counselling_cases')->where('branch_id', $event['branch_id'])
                    ->where('id', $source['case_id'])->get()->getRow('counsellor_user_id'),
            };
            if ($owner === null) return [];
            $query->where('id', $owner);
        }
        if ($event['actor_user_id'] !== null) $query->where('id !=', $event['actor_user_id']);
        return $query->orderBy('id')->get()->getResultArray();
    }

    private function deliver(array $event, array $recipient): array
    {
        $key = ['branch_id' => $event['branch_id'], 'type' => 'workflow_alert', 'workflow_event_id' => $event['id']] + $recipient;
        if ($this->db->table('notifications')->where($key)->countAllResults() > 0) return [];
        $this->must($this->db->table('notifications')->insert($key + ['created_at' => $this->clock()->format('Y-m-d H:i:s'), 'read_at' => null]));
        return [(int) $this->db->insertID()];
    }

    private function personalRecipient(array $event): ?int
    {
        if ($event['subject_kind'] === 'guidance_call_slips') {
            if (!\App\Services\Database\SchemaCapabilities::tableExists($this->db, 'guidance_call_slips')) return null;
            $source = $this->db->table('guidance_call_slips')->where('branch_id', $event['branch_id'])->where('id', $event['subject_id'])
                ->where('deleted_at', null)->get()->getRowArray();
            if ($source === null || !in_array((string) ($source['attendance_status'] ?? ''), ['pending', 'acknowledged'], true)) return null;
            $id = (int) $source['person_id'];
            if ($this->db->table('university_users')->where('branch_id', $event['branch_id'])->where('id', $id)->where('deleted_at', null)->countAllResults() !== 1) return null;
            return $id;
        }
        if ($event['subject_kind'] === 'queue_entries') {
            if (!\App\Services\Database\SchemaCapabilities::tableExists($this->db, 'queue_entries')) return null;
            $source = $this->db->table('queue_entries')->where('branch_id', $event['branch_id'])->where('id', $event['subject_id'])
                ->where('unit', $event['unit'])->get()->getRowArray();
            $expectedStatus = $event['event_kind'] === 'queue_ticket_skipped' ? 'skipped' : 'no_show';
            if ($source === null || ($source['status'] ?? null) !== $expectedStatus) return null;
            $id = (int) $source['person_id'];
            if ($this->db->table('university_users')->where('branch_id', $event['branch_id'])->where('id', $id)->where('deleted_at', null)->countAllResults() !== 1) return null;
            return $id;
        }
        if ($event['subject_kind'] === 'clinic_cases') {
            if (!\App\Services\Database\SchemaCapabilities::tableExists($this->db, 'clinic_cases')) return null;
            $sourceBuilder = $this->db->table('clinic_cases')->where('branch_id', $event['branch_id'])
                ->where('id', $event['subject_id'])->where('deleted_at', null);
            if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'case_type', 'clinic_cases')) {
                $sourceBuilder->where('case_type', 'isolation');
            }
            $source = $sourceBuilder->get()->getRowArray();
            if ($source === null || ($source['clearance_status'] ?? null) !== 'cleared') return null;
            $id = (int) $source['person_id'];
            if ($this->db->table('university_users')->where('branch_id', $event['branch_id'])->where('id', $id)->where('deleted_at', null)->countAllResults() !== 1) return null;
            if ($event['actor_user_id'] !== null && $this->db->table('user_accounts')->where('branch_id', $event['branch_id'])
                ->where('id', $event['actor_user_id'])->where('person_id', $id)->countAllResults() > 0) return null;
            return $id;
        }
        $source = $this->db->table('appointments')->where('branch_id', $event['branch_id'])->where('id', $event['subject_id'])
            ->where('unit', $event['unit'])->where('deleted_at', null)->get()->getRowArray();
        if ($source === null || !$this->appointmentCurrent($event['event_kind'], $source)) return null;
        if ($event['event_kind'] === 'appointment_reminder' && $event['occurrence_key'] !== 'v' . $source['version'] . '_' . str_replace(' ', 'T', $source['starts_at'])) return null;
        $id = (int) $source['person_id'];
        if ($this->db->table('university_users')->where('branch_id', $event['branch_id'])->where('id', $id)->where('deleted_at', null)->countAllResults() !== 1) return null;
        if ($event['actor_user_id'] !== null && $this->db->table('user_accounts')->where('branch_id', $event['branch_id'])
            ->where('id', $event['actor_user_id'])->where('person_id', $id)->countAllResults() > 0) return null;
        return $id;
    }

    private function appointmentCurrent(string $kind, array $source): bool
    {
        return match ($kind) {
            'appointment_requested_staff' => $source['status'] === 'requested',
            'appointment_cancelled_staff', 'appointment_cancelled_patient' => $source['status'] === 'cancelled',
            'appointment_reminder' => in_array($source['status'], ['confirmed', 'scheduled'], true)
                && $source['starts_at'] >= $this->localNow() && $source['starts_at'] <= $this->clock()->setTimezone(new DateTimeZone('Asia/Manila'))
                    ->modify('+' . $this->config->appointmentLeadHours . ' hours')->format('Y-m-d H:i:s'),
            default => false,
        };
    }

    /** One source/authority predicate reused for delivery, inbox, counts, reads and realtime. */
    public function eligibleEvents(array $scope, ?string $notificationTable = null): BaseBuilder
    {
        $query = $this->db->table('workflow_events we')->select('we.id')->where('we.branch_id', $scope['branch_id']);
        if ($notificationTable !== null) $query->where("we.id={$notificationTable}.workflow_event_id AND we.branch_id={$notificationTable}.branch_id", null, false);
        $actor = (new AuthenticatedUser())->forIdentity((int) $scope['recipient_user_id'], (int) $scope['branch_id']);
        if ($actor === null) return $query->where('1=0', null, false);
        $user = (int) $actor['id'];
        $person = (int) ($actor['person_id'] ?? 0);
        $grant = static fn (string $permission): bool => in_array($permission, $actor['permissions'], true);
        $member = static fn (string $unit): bool => in_array($actor['role'], PortalContext::allowedRoles($unit === 'facilities' ? 'bmg' : $unit), true);
        $query->groupStart()->where('1=0', null, false);
        foreach (self::EVENTS as $kind => [$table, $audience]) {
            $physicalTable = match ($table) {
                'guidance_intake_referrals'   => 'referrals',
                'guidance_safety_escalations' => 'guidance_safety_assessments',
                'guidance_followups'          => 'patient_charts',
                'guidance_case_transfers'     => 'guidance_case_assignments',
                'bmg_rotation_commands', 'bmg_rotation_runs' => 'bmg_device_records',
                default                       => $table,
            };
            if (!\App\Services\Database\SchemaCapabilities::tableExists($this->db, $physicalTable)) {
                continue;
            }
            $source = $this->db->table($physicalTable . ' ws')->select('1', false)
                ->where('ws.branch_id=we.branch_id AND ws.id=we.subject_id', null, false);
            $allowed = false;
            $unit = match ($audience) {
                'counsellor', 'guidance_intake_staff', 'guidance_supervisors', 'intake_referrer', 'transfer_recipient', 'transfer_requester' => 'guidance',
                'inventory', 'clinic_sealers', 'clinic_isolation_leads' => 'clinic',
                'facilities', 'requester' => 'facilities',
                default => null,
            };
            if ($unit !== null) $source->where('we.unit', $unit);
            if ($table === 'appointments') {
                $source->where('ws.unit=we.unit', null, false)->where('ws.deleted_at', null)
                    ->join('university_users workflow_patient', 'workflow_patient.branch_id=ws.branch_id AND workflow_patient.id=ws.person_id AND workflow_patient.deleted_at IS NULL');
                if ($audience === 'patient') {
                    $allowed = $person > 0 && $grant('portal.appointments.read');
                    $source->where('ws.person_id', $person);
                    if ($notificationTable !== null) $source->where("{$notificationTable}.recipient_person_id", $person)->where("{$notificationTable}.recipient_user_id", null);
                } else {
                    $allowed = true;
                    $source->groupStart()->where('1=0', null, false);
                    foreach (['clinic', 'guidance'] as $department) {
                        if ($member($department) && $grant($department === 'clinic' ? 'clinic.appointments.read' : 'guidance.schedule.read')
                            && $grant($department === 'clinic' ? 'clinic.appointments.write' : 'guidance.schedule.manage')) {
                            $source->orWhere('we.unit', $department);
                        }
                    }
                    $source->groupEnd();
                }
                if ($kind === 'appointment_requested_staff') $source->where('ws.status', 'requested');
                elseif ($kind === 'appointment_reminder') {
                    $occurrence = $this->db->DBDriver === 'SQLite3'
                        ? "'v' || ws.version || '_' || REPLACE(ws.starts_at,' ','T')"
                        : "CONCAT('v',ws.version,'_',REPLACE(ws.starts_at,' ','T'))";
                    $source->whereIn('ws.status', ['confirmed', 'scheduled'])
                        ->where('ws.starts_at >=', $this->localNow())->where('ws.starts_at <=', $this->clock()->setTimezone(new DateTimeZone('Asia/Manila'))->modify('+' . $this->config->appointmentLeadHours . ' hours')->format('Y-m-d H:i:s'))
                        ->where('we.occurrence_key=' . $occurrence, null, false);
                }
                else $source->where('ws.status', 'cancelled');
            } elseif ($table === 'guidance_call_slips') {
                $allowed = $person > 0 && $grant('portal.appointments.read');
                $source->where('we.unit', 'guidance')->where('ws.deleted_at', null)
                    ->where('ws.person_id', $person)
                    ->whereIn('ws.attendance_status', ['pending', 'acknowledged'])
                    ->join('university_users workflow_patient', 'workflow_patient.branch_id=ws.branch_id AND workflow_patient.id=ws.person_id AND workflow_patient.deleted_at IS NULL');
                if ($notificationTable !== null) $source->where("{$notificationTable}.recipient_person_id", $person)->where("{$notificationTable}.recipient_user_id", null);
            } elseif ($table === 'queue_entries') {
                $allowed = $person > 0 && $grant('portal.records.read');
                $source->where('ws.unit=we.unit', null, false)->where('ws.person_id', $person)
                    ->where('ws.status', $kind === 'queue_ticket_skipped' ? 'skipped' : 'no_show')
                    ->join('university_users workflow_patient', 'workflow_patient.branch_id=ws.branch_id AND workflow_patient.id=ws.person_id AND workflow_patient.deleted_at IS NULL');
                if ($notificationTable !== null) $source->where("{$notificationTable}.recipient_person_id", $person)->where("{$notificationTable}.recipient_user_id", null);
            } elseif ($table === 'referrals') {
                $source->join('university_users workflow_patient', 'workflow_patient.branch_id=ws.branch_id AND workflow_patient.id=ws.patient_person_id AND workflow_patient.deleted_at IS NULL');
                if ($audience === 'referral_receivers') {
                    $allowed = $grant('referrals.read') && $grant('referrals.acknowledge');
                    $source->where('ws.target_module=we.unit', null, false)->where('ws.status', 'submitted')
                        ->groupStart()->where('1=0', null, false);
                    foreach (['clinic', 'guidance'] as $department) if ($member($department)) $source->orWhere('we.unit', $department);
                    $source->groupEnd();
                } else {
                    $isStaffIssuer = $grant('referrals.read');
                    $allowed = true;
                    $source->where('ws.issuer_user_id', $user)->groupStart();
                    $source->groupStart()
                        ->where('ws.source_module', 'employee')
                        ->where('ws.target_module=we.unit', null, false)
                        ->groupEnd();
                    if ($isStaffIssuer) {
                        $source->orGroupStart()
                            ->where('ws.source_module=we.unit', null, false)
                            ->groupStart()->where('1=0', null, false);
                        foreach (['clinic', 'guidance'] as $department) if ($member($department)) $source->orWhere('we.unit', $department);
                        $source->groupEnd()->groupEnd();
                    }
                    $source->groupEnd();
                    if ($kind === 'referral_closed') $source->where('ws.status', 'closed');
                    elseif ($kind === 'referral_declined') $source->where('ws.status', 'declined');
                    else $source->whereNotIn('ws.status', ['closed', 'declined', 'withdrawn']);
                }
            } elseif ($table === 'guidance_intake_referrals') {
                $source->join('university_users workflow_patient', 'workflow_patient.branch_id=ws.branch_id AND workflow_patient.id=ws.patient_person_id AND workflow_patient.deleted_at IS NULL')
                    ->where('ws.referral_scope', 'guidance_intake');
                if ($audience === 'guidance_intake_staff') {
                    $allowed = $member('guidance') && $grant('guidance.intake.process');
                    if ($kind === 'guidance_intake_overdue') {
                        $source->where('ws.status', 'submitted');
                    } else {
                        $source->whereNotIn('ws.status', ['draft', 'withdrawn']);
                    }
                } elseif ($audience === 'guidance_supervisors') {
                    $allowed = in_array($actor['role'], ['guidance_supervisor', 'guidance_admin'], true)
                        && $grant('guidance.intake.process');
                    $source->where('ws.priority', 'crisis')->whereNotIn('ws.status', ['draft', 'withdrawn']);
                } else {
                    $allowed = true;
                    $source->where('ws.issuer_user_id', $user)->where('ws.clinic_referral_id', null);
                    if ($kind === 'guidance_intake_declined') {
                        $source->where('ws.status', 'declined');
                    } elseif ($kind === 'guidance_intake_closed') {
                        $source->where('ws.status', 'closed');
                    } else {
                        $source->whereNotIn('ws.status', ['draft', 'withdrawn']);
                    }
                }
            } elseif ($table === 'guidance_safety_escalations') {
                $allowed = in_array($actor['role'], ['guidance_supervisor', 'guidance_admin'], true)
                    && $grant('guidance.safety.triage');
                if ($kind === 'guidance_safety_escalation_overdue') {
                    $source->where('ws.escalated_at IS NOT NULL', null, false)->where('ws.escalation_acknowledged_at', null);
                }
            } elseif ($audience === 'transfer_recipient' || $audience === 'transfer_requester') {
                $allowed = $member('guidance') && $grant('guidance.cases.read');
                $source->join('counselling_cases workflow_case', 'workflow_case.branch_id=ws.branch_id AND workflow_case.id=ws.case_id')
                    ->where('workflow_case.deleted_at', null);
                if ($audience === 'transfer_recipient') {
                    $recipientCol = $physicalTable === 'guidance_case_assignments' ? 'ws.counsellor_user_id' : 'ws.to_counsellor_user_id';
                    $source->where($recipientCol, $user)->where('ws.status', 'pending');
                } else {
                    $source->where('ws.from_counsellor_user_id', $user)->whereIn('ws.status', ['accepted', 'declined']);
                }
            } elseif ($audience === 'counsellor') {
                $allowed = $member('guidance') && $grant('guidance.cases.read');
                $source->join('counselling_cases workflow_case', 'workflow_case.branch_id=ws.branch_id AND workflow_case.id=ws.case_id')
                    ->join('university_users workflow_patient', 'workflow_patient.branch_id=workflow_case.branch_id AND workflow_patient.id=workflow_case.person_id AND workflow_patient.deleted_at IS NULL')
                    ->where('workflow_case.counsellor_user_id', $user)->where('workflow_case.deleted_at', null)->where('workflow_case.status !=', 'closed')
                    ->where('ws.status', 'pending');
                $kind === 'guidance_followup_due' ? $source->where('ws.due_date', substr($this->localNow(), 0, 10)) : $source->where('ws.due_date <', substr($this->localNow(), 0, 10));
            } elseif ($table === 'clinic_cases') {
                if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'case_type', 'clinic_cases')) {
                    $source->where('ws.case_type', 'isolation');
                }
                $source->where('ws.deleted_at', null);
                if ($audience === 'patient') {
                    $allowed = $person > 0 && $grant('portal.records.read');
                    $source->where('we.unit', 'clinic')
                        ->where('ws.person_id', $person)
                        ->where('ws.clearance_status', 'cleared')
                        ->join('university_users workflow_patient', 'workflow_patient.branch_id=ws.branch_id AND workflow_patient.id=ws.person_id AND workflow_patient.deleted_at IS NULL');
                    if ($notificationTable !== null) $source->where("{$notificationTable}.recipient_person_id", $person)->where("{$notificationTable}.recipient_user_id", null);
                } else {
                    $allowed = $member('clinic')
                        && in_array($actor['role'], ['clinic_admin', 'clinic_physician'], true)
                        && $grant('clinic.isolation.read');
                }
            } elseif ($audience === 'clinic_sealers') {
                $allowed = $member('clinic') && $grant('clinic.encounters.read') && $grant('clinic.encounters.seal');
                $source->where('ws.deleted_at', null)->where('ws.status', 'in_progress');
                if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'review_requested_at', 'patient_charts')) {
                    $source->where('ws.review_requested_at IS NOT NULL', null, false);
                }
            } elseif ($audience === 'inventory') {
                $allowed = $member('clinic') && $grant('clinic.inventory.read') && $grant('clinic.inventory.write');
                if ($table === 'clinic_medicines') {
                    $source->where('ws.is_active', 1);
                    $stock = $this->db->table('clinic_medicine_batches workflow_batch')->select('COALESCE(SUM(workflow_batch.remaining_quantity),0)', false)
                        ->where('workflow_batch.branch_id=ws.branch_id AND workflow_batch.medicine_id=ws.id', null, false)
                        ->where('workflow_batch.status', 'active')->where('workflow_batch.expiration_date >=', substr($this->localNow(), 0, 10));
                    $source->where('(' . $stock->getCompiledSelect() . ') <= ws.minimum_stock_level', null, false);
                    $this->activeEpisode($source, $kind, true);
                } else {
                    $source->join('clinic_medicines workflow_medicine', 'workflow_medicine.branch_id=ws.branch_id AND workflow_medicine.id=ws.medicine_id')
                        ->where('workflow_medicine.is_active', 1)->where('ws.status', 'active')->where('ws.remaining_quantity >', 0);
                    if ($kind === 'inventory_expired') $source->where('ws.expiration_date <', substr($this->localNow(), 0, 10));
                    else $source->where('ws.expiration_date >=', substr($this->localNow(), 0, 10))
                        ->where('ws.expiration_date <=', $this->clock()->setTimezone(new DateTimeZone('Asia/Manila'))->modify('+' . $this->config->nearExpiryDays . ' days')->format('Y-m-d'));
                }
            } else {
                $allowed = $member('facilities') && $grant('facilities.read') && $grant('facilities.manage');
                $source->join('bmg_units workflow_unit', 'workflow_unit.branch_id=ws.branch_id AND workflow_unit.id=ws.unit_id')
                    ->where('workflow_unit.deleted_at', null);
                if ($audience === 'requester') {
                    $source->where('ws.created_by_user_id', $user);
                    if ($kind === 'bmg_command_expired') $source->groupStart()->where('ws.status', 'expired')
                        ->orGroupStart()->where('ws.status', 'pending')->where('ws.expires_at <', $this->localNow())->groupEnd()->groupEnd();
                    elseif ($kind === 'bmg_command_cancelled') $source->where('ws.status', 'cancelled');
                    else $source->where('ws.status', 'acknowledged')->where('ws.ack_status', substr($kind, strlen('bmg_command_')));
                } elseif ($table === 'bmg_rotation_runs') {
                    $source->where('ws.motor_state', $kind === 'bmg_run_failed' ? 'failed' : 'interrupted');
                } else {
                    $source->where('workflow_unit.status', 'active')->where('ws.status', 'active')->where('ws.revoked_at', null)->where('ws.rotation_bound_at !=', null);
                    $this->activeEpisode($source, str_starts_with($kind, 'bmg_device_') ? 'bmg_device_offline' : 'bmg_rtc_invalid',
                        in_array($kind, ['bmg_device_offline', 'bmg_rtc_invalid'], true), true);
                }
            }
            if (!$allowed) continue;
            if ($audience !== 'patient') {
                $source->groupStart()->where('we.actor_user_id', null)->orWhere('we.actor_user_id !=', $user)->groupEnd();
                if ($notificationTable !== null) $source->where("{$notificationTable}.recipient_user_id", $user)->where("{$notificationTable}.recipient_person_id", null);
            }
            $query->orGroupStart()->where('we.event_kind', $kind)->where('we.subject_kind', $table)
                ->where('EXISTS (' . $source->getCompiledSelect() . ')', null, false)->groupEnd();
        }
        return $query->groupEnd();
    }

    private function activeEpisode(BaseBuilder $source, string $opening, bool $active, bool $currentBinding = false): void
    {
        $number = $this->db->DBDriver === 'SQLite3' ? "'episode_' || episode_number" : "CONCAT('episode_',episode_number)";
        $state = $this->db->table('workflow_alert_states')->select('1', false)->where('branch_id=we.branch_id AND subject_id=we.subject_id', null, false)
            ->where('event_kind', $opening)->where('active', $active ? 1 : 0)->where('we.occurrence_key=' . $number, null, false);
        if ($currentBinding) {
            // Domain binding times are Manila wall time; episode times are UTC.
            $binding = $this->db->DBDriver === 'SQLite3' ? "datetime(ws.rotation_bound_at,'-8 hours')" : 'DATE_SUB(ws.rotation_bound_at, INTERVAL 8 HOUR)';
            $state->where('started_at >= ' . $binding, null, false);
        }
        $source->where('EXISTS (' . $state->getCompiledSelect() . ')', null, false);
    }

    public static function presentation(string $kind, string $unit, array $destinations): array
    {
        $definition = self::EVENTS[$kind] ?? null;
        if ($definition === null || !in_array($unit, ['clinic', 'guidance', 'facilities'], true)) throw new RuntimeException('Unknown workflow notification.');
        $destination = match ($definition[1]) {
            'patient' => match ($kind) {
                'guidance_call_slip_issued' => 'callSlips',
                'queue_ticket_skipped', 'queue_ticket_no_show', 'clinic_isolation_cleared' => 'portalQueue',
                default => 'portal',
            },
            'schedulers' => $unit . 'Appointments',
            'issuer' => $unit . (in_array($kind, ['referral_closed', 'referral_declined'], true) ? 'ReferralHistory' : 'ReferralSent'),
            'referral_receivers' => $unit . 'Referrals',
            'guidance_intake_staff', 'guidance_supervisors' => 'guidanceIntake',
            'intake_referrer' => 'portalReferrals',
            'counsellor', 'transfer_recipient', 'transfer_requester' => 'guidanceCases',
            'clinic_sealers' => 'clinicAwaitingSeal',
            'clinic_isolation_leads' => 'clinicIsolation',
            'inventory' => 'clinicInventory',
            default => 'facilitiesOperations',
        };
        return ['title' => $definition[2], 'message' => $definition[3], 'url' => $destinations[$destination]];
    }

    /**
     * Post-commit async enqueue of RA 10173-safe transactional emails for committed workflow events.
     *
     * @param array<string, mixed> $event
     * @param list<array{user_id: ?int, person_id: ?int}> $emailTargets
     */
    private function enqueueWorkflowEmails(int $tenant, array $event, array $emailTargets): void
    {
        $kind = (string) $event['event_kind'];
        $subjectId = (int) $event['subject_id'];
        $occurrenceKey = (string) ($event['occurrence_key'] ?? '');
        $meta = ['unit' => (string) ($event['unit'] ?? '')];

        try {
            if ($kind === TransactionalEmailService::EVENT_APPOINTMENT_REMINDER && $event['subject_kind'] === 'appointments') {
                $appt = $this->db->table('appointments')
                    ->select('starts_at')
                    ->where('branch_id', $tenant)
                    ->where('id', $subjectId)
                    ->get()
                    ->getRowArray();
                if (is_array($appt) && !empty($appt['starts_at'])) {
                    $meta['scheduled_at'] = (string) $appt['starts_at'];
                }
            } elseif ($event['subject_kind'] === 'referrals' && \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'referral_code', 'referrals')) {
                $ref = $this->db->table('referrals')
                    ->select('referral_code')
                    ->where('branch_id', $tenant)
                    ->where('id', $subjectId)
                    ->get()
                    ->getRowArray();
                if (is_array($ref) && !empty($ref['referral_code'])) {
                    $meta['reference_code'] = (string) $ref['referral_code'];
                }
            } elseif ($event['subject_kind'] === 'guidance_intake_referrals' && \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'referral_code', 'referrals')) {
                $ref = $this->db->table('referrals')
                    ->select('referral_code')
                    ->where('branch_id', $tenant)
                    ->where('id', $subjectId)
                    ->get()
                    ->getRowArray();
                if (is_array($ref) && !empty($ref['referral_code'])) {
                    $meta['reference_code'] = (string) $ref['referral_code'];
                }
            }
        } catch (Throwable $e) {
            SafeExceptionLogger::log($e, 'workflow.notifications.email_meta', [
                'branch_id'  => $tenant,
                'event_kind' => $kind,
                'subject_id' => $subjectId,
            ], 'warning');
        }

        foreach ($emailTargets as $target) {
            TransactionalEmailService::enqueue(
                db: $this->db,
                tenantId: $tenant,
                eventKind: $kind,
                subjectId: $subjectId,
                recipientUserId: $target['user_id'],
                recipientPersonId: $target['person_id'],
                meta: $meta,
                dedupeSuffix: $occurrenceKey !== '' ? $occurrenceKey : null
            );
        }
    }

    private function clock(): DateTimeImmutable { return ($this->now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC')); }
    private function localNow(): string { return $this->clock()->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d H:i:s'); }
    private function table(string $name): string { return $this->db->protectIdentifiers($this->db->prefixTable($name)); }
    private function must(bool $result): void { if (!$result) throw new RuntimeException('Workflow notification write failed.'); }
}
