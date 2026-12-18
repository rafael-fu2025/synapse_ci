<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Services\CurrentBranch;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;

/** Read-only investigation queries, independent of the ledger writer and verifier. */
final class AuditExplorer
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? \Config\Database::connect();
    }

    public function page(AuditExplorerQuery $query): array
    {
        if ($query->errors !== []) {
            throw new InvalidArgumentException('Cannot query audit events with invalid filters.');
        }
        $tenantId = CurrentBranch::id();
        $builder = $this->filtered($query, $tenantId)
            ->select('ae.*, u.username AS actor_name')
            ->join('user_accounts u', 'u.id = ae.actor_user_id AND u.branch_id = ae.branch_id', 'left');
        $newer = $query->direction === 'newer';
        if ($query->cursor !== null) {
            $builder->where($newer ? 'ae.id >' : 'ae.id <', $query->cursor);
        }
        $rows = $builder->orderBy('ae.id', $newer ? 'ASC' : 'DESC')->get($query->limit + 1)->getResultArray();
        $more = count($rows) > $query->limit;
        if ($more) {
            array_pop($rows);
        }
        if ($newer) {
            $rows = array_reverse($rows);
        }
        $olderCursor = null;
        $newerCursor = null;
        if ($rows !== []) {
            $first = (string) $rows[0]['id'];
            $last = (string) $rows[count($rows) - 1]['id'];
            // Lookahead covers one direction; a bounded existence query covers the other.
            $opposite = $this->filtered($query, $tenantId)->select('ae.id')
                ->where($newer ? 'ae.id <' : 'ae.id >', $newer ? $last : $first)
                ->get(1)->getRowArray() !== null;
            $olderCursor = ($newer ? $opposite : $more) ? $last : null;
            $newerCursor = ($newer ? $more : $opposite) ? $first : null;
        }
        return ['events' => $rows, 'older_cursor' => $olderCursor, 'newer_cursor' => $newerCursor];
    }

    /**
     * Bounded list of filtered audit events for PDF export (newest first).
     *
     * @return list<array<string, mixed>>
     */
    public function exportRows(AuditExplorerQuery $query, int $maxRows = 500): array
    {
        if ($query->errors !== []) {
            throw new InvalidArgumentException('Cannot export audit events with invalid filters.');
        }
        $tenantId = CurrentBranch::id();
        $bounded = max(1, min(500, $maxRows));

        return $this->filtered($query, $tenantId)
            ->select('ae.*, u.username AS actor_name')
            ->join('user_accounts u', 'u.id = ae.actor_user_id AND u.branch_id = ae.branch_id', 'left')
            ->orderBy('ae.id', 'DESC')
            ->get($bounded)
            ->getResultArray();
    }

    /**
     * Distinct tenant-scoped dropdown options for Audit Explorer filters.
     *
     * @return array{event_types: list<string>, actions: list<string>, entity_types: list<string>, actors: list<array{id: string, label: string}>}
     */
    public function filterOptions(): array
    {
        $tenantId = CurrentBranch::id();

        $distinctColumn = function (string $column) use ($tenantId): array {
            $rows = $this->db->table('audit_logs')
                ->distinct()
                ->select($column)
                ->where('branch_id', $tenantId)
                ->where($column . ' IS NOT NULL', null, false)
                ->where($column . ' !=', '')
                ->orderBy($column, 'ASC')
                ->limit(200)
                ->get()
                ->getResultArray();

            return array_values(array_map(static fn (array $r): string => (string) $r[$column], $rows));
        };

        $actorRows = $this->db->table('audit_logs ae')
            ->distinct()
            ->select('ae.actor_user_id, u.username')
            ->join('user_accounts u', 'u.id = ae.actor_user_id AND u.branch_id = ae.branch_id', 'left')
            ->where('ae.branch_id', $tenantId)
            ->where('ae.actor_user_id IS NOT NULL', null, false)
            ->orderBy('u.username', 'ASC')
            ->orderBy('ae.actor_user_id', 'ASC')
            ->limit(200)
            ->get()
            ->getResultArray();

        $actors = [];
        foreach ($actorRows as $row) {
            $id = (string) ($row['actor_user_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $name = trim((string) ($row['username'] ?? ''));
            $actors[] = [
                'id'    => $id,
                'label' => $name !== '' ? ($name . ' (#' . $id . ')') : ('User #' . $id),
            ];
        }

        return [
            'event_types'  => $distinctColumn('event_type'),
            'actions'      => $distinctColumn('action'),
            'entity_types' => $distinctColumn('entity_type'),
            'actors'       => $actors,
        ];
    }

    private function filtered(AuditExplorerQuery $query, int $tenantId): BaseBuilder
    {
        $builder = $this->db->table('audit_logs ae')->where('ae.branch_id', $tenantId);
        $module = (string) ($query->filters['module'] ?? '');
        if ($module !== '') {
            $prefixes = match ($module) {
                'clinic'     => ['clinic.', 'encounter.', 'inventory.', 'isolation.', 'clearance.'],
                'guidance'   => ['guidance.', 'survey.', 'call_slip.', 'question_bank.', 'safety_'],
                'referrals'  => ['referral.', 'referrals.'],
                'portal'     => ['portal.', 'appointment.', 'person.', 'queue.', 'announcement.'],
                'admin'      => ['admin.', 'archive', 'retention.', 'legal_hold.', 'intern.', 'rbac.', 'mis.', 'ai.', 'carousel.', 'report.', 'reports.'],
                'auth'       => ['auth.', 'login.', 'session.', 'security.', 'access.'],
                'facilities' => ['facilities.', 'bmg.', 'bmg_'],
                default      => [],
            };
            if ($prefixes !== []) {
                $builder->groupStart();
                foreach ($prefixes as $idx => $prefix) {
                    if ($idx === 0) {
                        $builder->like('ae.event_type', $prefix, 'after');
                    } else {
                        $builder->orLike('ae.event_type', $prefix, 'after');
                    }
                }
                if ($module === 'clinic') {
                    $builder->orWhereIn('ae.entity_type', ['clinic_encounters', 'clinic_medicines', 'clinic_medicine_batches', 'clinic_stock_ledger', 'clinic_lab_results', 'clinic_cases', 'clinic_health_clearances', 'clinic_isolation_cases']);
                } elseif ($module === 'guidance') {
                    $builder->orWhereIn('ae.entity_type', ['counselling_cases', 'counselling_sessions', 'guidance_followups', 'guidance_call_slips', 'guidance_intake_referrals', 'guidance_safety_assessments', 'surveys', 'survey_responses', 'guidance_form_instances', 'guidance_service_evaluations']);
                } elseif ($module === 'referrals') {
                    $builder->orWhere('ae.entity_type', 'referrals');
                } elseif ($module === 'facilities') {
                    $builder->orWhereIn('ae.entity_type', ['bmg_units', 'bmg_unit', 'bmg_device', 'bmg_device_records', 'bmg_rotation_schedules', 'bmg_rotation_command', 'bmg_batch']);
                }
                $builder->groupEnd();
            }
        }
        foreach (['event_type', 'action', 'entity_type', 'entity_id', 'actor_user_id'] as $key) {
            if (($query->filters[$key] ?? '') !== '') {
                $builder->where('ae.' . $key, $query->filters[$key]);
            }
        }
        if (($query->filters['from'] ?? '') !== '') {
            $builder->where('ae.occurred_at >=', $query->filters['from'] . ' 00:00:00');
        }
        if (($query->filters['to'] ?? '') !== '') {
            // The existing ledger stores DATETIME values with second precision, in server time.
            $builder->where('ae.occurred_at <=', $query->filters['to'] . ' 23:59:59');
        }
        return $builder;
    }
}
