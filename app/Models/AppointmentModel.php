<?php

declare(strict_types=1);

namespace App\Models;

final class AppointmentModel extends BranchModel
{
    protected $table = 'appointments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'unit',
        'person_id',
        'provider_user_id',
        'staff_assignment_id',
        'starts_at',
        'ends_at',
        'local_date',
        'status',
        'type',
        'reason',
        'cancellation_reason',
        'booked_by_user_id',
        'confirmed_by_user_id',
        'confirmed_at',
        'assigned_by_user_id',
        'assigned_at',
        'evaluation_completed',
        'version',
        'episode_id',
        'appointment_number',
        'purpose',
        'purpose_other',
        'form_instance_id',
        'queue_ticket_id',
        'notes_cipher',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    private function withProviderName(): self
    {
        $query = $this->scoped()
            ->select('appointments.*, p.first_name, p.last_name, p.mis_id, p.kind')
            ->select("COALESCE(NULLIF(TRIM(CONCAT_WS(' ', provider.first_name, provider.last_name)), ''), u.username) AS provider_name", false)
            ->join('university_users p', 'p.id = appointments.person_id AND p.branch_id = appointments.branch_id')
            ->join('user_accounts u', 'u.id = appointments.provider_user_id AND u.branch_id = appointments.branch_id', 'left')
            ->join('unit_staff staff', 'staff.id = appointments.staff_assignment_id AND staff.branch_id = appointments.branch_id AND staff.unit = appointments.unit', 'left')
            ->join('university_users provider', 'provider.id = staff.person_id AND provider.branch_id = staff.branch_id', 'left');

        if (
            \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'booked_by_user_id', 'appointments')
            && \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'person_id', 'user_accounts')
        ) {
            $query->select('booker.person_id AS booked_by_person_id, booker.role AS booked_by_role')
                ->join('user_accounts booker', 'booker.id = appointments.booked_by_user_id AND booker.branch_id = appointments.branch_id', 'left');
        }

        return $query;
    }

    /** @return array<int, array<string, mixed>> */
    public function getForDay(string $unit, string $localDate): array
    {
        return $this->withProviderName()
            ->where('appointments.unit', $unit)
            ->where('appointments.local_date', $localDate)
            ->orderBy('appointments.starts_at', 'ASC')
            ->findAll();
    }

    /** Pending requests are intentionally independent of the calendar's date filter. */
    public function getPendingRequests(string $unit): array
    {
        return $this->withProviderName()
            ->where('appointments.unit', $unit)
            ->where('appointments.status', 'requested')
            ->orderBy('appointments.created_at', 'ASC')
            ->orderBy('appointments.id', 'ASC')
            ->findAll();
    }

    /** Staff calendar pagination excludes requests before both counting and limiting. */
    public function getScheduledPage(string $unit, string $localDate, \App\Libraries\TablePage $page): array
    {
        $query = fn () => $this->withProviderName()
            ->where('appointments.unit', $unit)
            ->where('appointments.local_date', $localDate)
            ->where('appointments.status !=', 'requested');
        $count = $query()->countAllResults();
        $pagination = $page->metadata($count, $count);
        $statusRank = "CASE appointments.status "
            . "WHEN 'confirmed' THEN 0 WHEN 'scheduled' THEN 0 "
            . "WHEN 'checked_in' THEN 1 WHEN 'in_progress' THEN 1 "
            . "WHEN 'completed' THEN 2 "
            . "ELSE 3 END";
        $appointments = $query()
            ->orderBy($statusRank, 'ASC', false)
            ->orderBy('appointments.starts_at', 'ASC')
            ->orderBy('appointments.id', 'ASC')
            ->findAll($page->perPage, ($pagination['page'] - 1) * $page->perPage);
        return compact('appointments', 'pagination');
    }

    /** @return array<string, int> Positive counts with the same patient/deletion scope as staff lists. */
    public function getConfirmedCalendarCounts(string $unit, string $from, string $to): array
    {
        $rows = $this->scoped()
            ->select('appointments.local_date')
            ->selectCount('appointments.id', 'appointment_count')
            ->join('university_users p', 'p.id = appointments.person_id AND p.branch_id = appointments.branch_id')
            ->where('appointments.unit', $unit)
            ->where('appointments.local_date >=', $from)
            ->where('appointments.local_date <=', $to)
            ->whereIn('appointments.status', ['confirmed', 'scheduled'])
            ->groupBy('appointments.local_date')
            ->orderBy('appointments.local_date', 'ASC')
            ->findAll();
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['local_date']] = (int) $row['appointment_count'];
        }
        return $counts;
    }

    /** Pending requests remain independent of the selected calendar date. */
    public function getPendingRequestsPage(string $unit, \App\Libraries\TablePage $page): array
    {
        $query = fn () => $this->withProviderName()
            ->where('appointments.unit', $unit)->where('appointments.status', 'requested');
        $count = $query()->countAllResults();
        $pagination = $page->metadata($count, $count);
        $requests = $query()->orderBy('appointments.created_at', 'ASC')
            ->orderBy('appointments.id', 'ASC')
            ->findAll($page->perPage, ($pagination['page'] - 1) * $page->perPage);
        return compact('requests', 'pagination');
    }

    /** Check an assignment's person across all units, including unmigrated legacy bookings. */
    /**
     * Load all blocking appointment intervals overlapping [$rangeStart, $rangeEnd) for the person
     * behind $assignmentId so slot availability checks execute in one query instead of N+1.
     *
     * @return list<array{starts_at: string, ends_at: string}>
     */
    public function blockingIntervalsForRange(int $assignmentId, string $rangeStart, string $rangeEnd): array
    {
        $rows = $this->conflictScopeBuilder($assignmentId, $rangeStart, $rangeEnd)
            ->select('appointments.starts_at, appointments.ends_at')
            ->get()
            ->getResultArray();

        return array_values(array_map(static fn (array $row): array => [
            'starts_at' => (string) $row['starts_at'],
            'ends_at'   => (string) $row['ends_at'],
        ], $rows));
    }

    public function hasConflict(int $assignmentId, string $startsAt, string $endsAt, ?int $ignoreAppointmentId = null): bool
    {
        $builder = $this->conflictScopeBuilder($assignmentId, $startsAt, $endsAt);

        if ($ignoreAppointmentId !== null) {
            $builder->where('appointments.id !=', $ignoreAppointmentId);
        }

        return $builder->countAllResults() > 0;
    }

    private function conflictScopeBuilder(int $assignmentId, string $startsAt, string $endsAt): self
    {
        return $this->scoped()
            ->join('unit_staff target_staff', 'target_staff.branch_id = appointments.branch_id AND target_staff.id = ' . $assignmentId)
            ->join('unit_staff booked_staff', 'booked_staff.id = appointments.staff_assignment_id AND booked_staff.branch_id = appointments.branch_id', 'left')
            ->join('user_accounts legacy_provider', 'legacy_provider.id = appointments.provider_user_id AND legacy_provider.branch_id = appointments.branch_id', 'left')
            ->groupStart()
                ->where('booked_staff.person_id = target_staff.person_id', null, false)
                ->orGroupStart()
                    ->where('appointments.staff_assignment_id', null)
                    ->where('legacy_provider.person_id = target_staff.person_id', null, false)
                ->groupEnd()
            ->groupEnd()
            ->whereIn('appointments.status', ['scheduled', 'confirmed', 'checked_in'])
            ->where('appointments.starts_at <', $endsAt)
            ->where('appointments.ends_at >', $startsAt);
    }
}
