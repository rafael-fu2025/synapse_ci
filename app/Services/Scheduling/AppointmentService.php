<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Models\AppointmentModel;
use App\Models\AvailabilityExceptionModel;
use App\Models\DepartmentStaffModel;
use App\Models\PersonModel;
use App\Models\ProviderAvailabilityModel;
use App\Models\UserModel;
use App\Services\CurrentBranch;
use App\Services\Email\TransactionalEmailService;
use App\Services\NotificationInvalidation;
use App\Services\PortalContext;
use App\Services\WorkflowNotifications;

final class AppointmentService
{
    /** @var array<int, true> People whose appointment list changed inside the open transaction. */
    private array $changedPeople = [];
    /** A workflow outbox event was recorded in the open transaction and should be delivered right after commit. */
    private bool $workflowRecorded = false;
    /**
     * Post-commit transactional emails queued during the active outer transaction.
     *
     * @var list<array{branch_id: int, event_kind: string, subject_id: int, recipient_user_id: ?int, recipient_person_id: ?int, meta: array<string, mixed>, dedupe_suffix: ?string}>
     */
    private array $pendingEmails = [];
    private ?PersonalQueueInvalidation $personalInvalidation = null;
    private AppointmentModel $appointmentModel;
    private ProviderAvailabilityModel $availabilityModel;
    private AvailabilityExceptionModel $exceptionModel;

    public function __construct(
        ?AppointmentModel $appointmentModel = null,
        ?ProviderAvailabilityModel $availabilityModel = null,
        ?AvailabilityExceptionModel $exceptionModel = null
    ) {
        $this->appointmentModel = $appointmentModel ?? new AppointmentModel();
        $this->availabilityModel = $availabilityModel ?? new ProviderAvailabilityModel();
        $this->exceptionModel = $exceptionModel ?? new AvailabilityExceptionModel();
    }

    public function assertUnit(string $unit): void
    {
        if (!in_array($unit, ['clinic', 'guidance'], true)) {
            throw new \InvalidArgumentException('Invalid appointment department.');
        }
    }

    public function assertStaff(string $unit, array $actor): void
    {
        $this->assertUnit($unit);
        if (empty($actor['id']) || !PortalContext::isRolePermitted((string) ($actor['role'] ?? ''), $unit)
            || (isset($actor['branch_id']) && (int) $actor['branch_id'] !== CurrentBranch::id())) {
            throw new \DomainException('Department staff access is required.', 403);
        }
        $user = $this->actor($actor);
        if (!PortalContext::isRolePermitted((string) $user['role'], $unit)) {
            throw new \DomainException('Department staff access is required.', 403);
        }
    }

    /** Personal authority uses current role grants, including only the actual employee portal baseline. */
    public function assertPersonalPermission(array $actor, string $permission): array
    {
        $tenant = CurrentBranch::id();
        $user = (new \App\Services\AuthenticatedUser())->forIdentity((int) ($actor['id'] ?? 0), $tenant);
        if ($user === null || (int) ($actor['branch_id'] ?? 0) !== $tenant
            || empty($user['person_id']) || (int) ($actor['person_id'] ?? 0) !== $user['person_id']) {
            throw new \DomainException('Your account must have a valid linked person in this tenant.', 403);
        }
        // No role bypass and no actor/session permissions: forIdentity queries actual current grants.
        if (!in_array($permission, $user['permissions'], true)) {
            throw new \DomainException('Permission required: ' . $permission, 403);
        }
        return $user;
    }

    public function person(int $personId): array
    {
        $person = (new PersonModel())->scoped()->find($personId);
        if ($person === null) {
            throw new \InvalidArgumentException('A valid person in this tenant is required.');
        }
        return $person;
    }

    public function appointment(string $unit, int $id): array
    {
        $this->assertUnit($unit);
        $db = \Config\Database::connect();
        $query = $this->appointmentModel->scoped()
            ->select('appointments.*, p.first_name, p.last_name, p.mis_id, p.kind')
            ->select("COALESCE(NULLIF(TRIM(CONCAT_WS(' ', provider.first_name, provider.last_name)), ''), u.username) AS provider_name", false)
            ->join('unit_staff staff', 'staff.id = appointments.staff_assignment_id AND staff.branch_id = appointments.branch_id AND staff.unit = appointments.unit', 'left')
            ->join('university_users provider', 'provider.id = staff.person_id AND provider.branch_id = staff.branch_id', 'left')
            ->join('university_users p', 'p.id = appointments.person_id AND p.branch_id = appointments.branch_id')
            ->join('user_accounts u', 'u.id = appointments.provider_user_id AND u.branch_id = appointments.branch_id', 'left');

        if (
            \App\Services\Database\SchemaCapabilities::fieldExists($db, 'booked_by_user_id', 'appointments')
            && \App\Services\Database\SchemaCapabilities::fieldExists($db, 'person_id', 'user_accounts')
        ) {
            $query->select('booker.person_id AS booked_by_person_id, booker.role AS booked_by_role')
                ->join('user_accounts booker', 'booker.id = appointments.booked_by_user_id AND booker.branch_id = appointments.branch_id', 'left');
        }

        $appointment = $query->where('appointments.unit', $unit)->find($id);
        if ($appointment === null) {
            throw new \InvalidArgumentException('Appointment not found.', 404);
        }
        return $appointment;
    }

    public function validateDate(string $date): void
    {
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date)) {
            throw new \InvalidArgumentException('Use a valid appointment date (YYYY-MM-DD).');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, SchedulingClock::timezone());
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException('Use a valid appointment date (YYYY-MM-DD).');
        }
    }

    /**
     * Treat existing and new appointment strings as Manila wall-clock values;
     * store Y-m-d H:i:s without conversion, and use its date as local_date.
     * Request intervals are 30-minute preferences, not reserved provider capacity.
     */
    public function requestAppointment(string $unit, array $data, array $actor, bool $personal = false): array
    {
        $this->assertUnit($unit);
        $user = $personal ? $this->assertPersonalPermission($actor, 'portal.appointments.create') : $this->actor($actor);
        if (!$personal) {
            $this->assertStaff($unit, $user);
        }
        $personId = $personal ? (int) $user['person_id'] : (int) ($data['person_id'] ?? 0);
        if ($personal && ($personId <= 0 || $personId !== (int) ($user['person_id'] ?? 0))) {
            throw new \DomainException('Your account must have a valid linked person.', 403);
        }
        $this->person($personId);
        $date = (string) ($data['date'] ?? '');
        $this->validateDate($date);
        $time = (string) ($data['preferred_time'] ?? '');
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
            throw new \InvalidArgumentException('Use a valid preferred time (HH:mm).');
        }
        $types = $unit === 'clinic' ? ['routine', 'follow_up', 'referral_based'] : ['initial', 'follow_up', 'referral_based'];
        $type = (string) ($data['type'] ?? '');
        if (!in_array($type, $types, true)) {
            throw new \InvalidArgumentException('Choose a valid consultation type for this department.');
        }
        $reason = trim((string) ($data['reason'] ?? ''));
        if (mb_strlen($reason) > 255) {
            throw new \InvalidArgumentException('Reason must be at most 255 characters.');
        }
        $start = new \DateTimeImmutable($date . ' ' . $time . ':00', SchedulingClock::timezone());
        $this->assertNotPast($start->format('Y-m-d H:i:s'));
        return $this->transaction(function () use ($unit, $actor, $personal, $personId, $start, $date, $type, $reason): array {
            $user = $personal ? $this->assertPersonalPermission($actor, 'portal.appointments.create') : $this->actor($actor);
            if (!$personal) {
                $this->assertStaff($unit, $user);
            } elseif ((int) ($user['person_id'] ?? 0) !== $personId) {
                throw new \DomainException('Your account must have a valid linked person.', 403);
            }
            $this->person($personId);
            $startStr = $start->format('Y-m-d H:i:s');
            $endStr = $start->modify('+30 minutes')->format('Y-m-d H:i:s');
            $dup = $this->appointmentModel->scoped()
                ->where('unit', $unit)
                ->where('person_id', $personId)
                ->where('deleted_at', null)
                ->whereIn('status', ['requested', 'scheduled', 'confirmed'])
                ->where('starts_at', $startStr)
                ->first();
            if ($dup !== null) {
                throw new \RuntimeException('You already have an active appointment request for that date and time.', 409);
            }
            $id = $this->appointmentModel->insert([
                'branch_id' => CurrentBranch::id(), 'unit' => $unit, 'person_id' => $personId,
                'staff_assignment_id' => null, 'provider_user_id' => null, 'starts_at' => $startStr,
                'ends_at' => $endStr, 'local_date' => $date,
                'status' => 'requested', 'type' => $type, 'reason' => $reason !== '' ? $reason : null,
                'booked_by_user_id' => (int) $user['id'], 'version' => 1,
            ]);
            if ($id === false) {
                throw new \RuntimeException('Unable to save appointment request.');
            }
            WorkflowNotifications::record(\Config\Database::connect(), 'appointment_requested_staff', $unit, (int) $id, '1', (int) $user['id']);
            $this->workflowRecorded = true;
            $this->changedPeople[$personId] = true;
            return $this->appointment($unit, (int) $id);
        });
    }

    /** Scheduling identity is independent of login accounts and authorization roles. */
    public function providers(string $unit): array
    {
        $this->assertUnit($unit);
        $providers = [];
        foreach ($this->roster($unit) as $row) {
            if ($row['eligible']) {
                $providers[] = ['id' => $row['staff_assignment_id'], 'name' => $row['name'], 'position' => $row['position']];
            }
        }
        return $providers;
    }

    public function assertAvailabilityManager(string $unit, array $actor): void
    {
        $this->assertStaff($unit, $actor);
        $user = $this->actor($actor);
        $roles = $unit === 'clinic' ? ['clinic_admin'] : ['guidance_admin', 'guidance_supervisor'];
        if (!in_array($user['role'], $roles, true)) {
            throw new \DomainException('Department administrator access is required to manage availability.', 403);
        }
    }

    /** Local employee roster only; department and job title never grant an account role. */
    public function departmentStaff(string $unit, array $actor): array
    {
        $this->assertAvailabilityManager($unit, $actor);
        return $this->roster($unit);
    }

    private function roster(string $unit): array
    {
        $department = $unit === 'clinic' ? 'health services' : 'guidance';
        $rows = (new PersonModel())->scoped()
            ->select('university_users.id AS person_id, university_users.first_name, university_users.last_name, ep.department, ep.position, ep.employment_status, staff.id AS staff_assignment_id, staff.status AS assignment_status')
            ->join('university_users ep', 'ep.id = university_users.id AND ep.branch_id = university_users.branch_id')
            ->join('unit_staff staff', 'staff.person_id = university_users.id AND staff.branch_id = university_users.branch_id AND staff.unit = ' . \Config\Database::connect()->escape($unit), 'left')
            ->where('university_users.kind', 'employee')
            ->orderBy('university_users.last_name')->orderBy('university_users.first_name')->orderBy('university_users.id')
            ->findAll();
        $eligibleIds = [];
        $departmentRows = [];
        foreach ($rows as $row) {
            if (strtolower(trim((string) $row['department'])) !== $department) {
                continue;
            }
            $departmentRows[] = $row;
            $activeEmployee = strtolower(trim((string) $row['employment_status'])) === 'active';
            if ($activeEmployee && $row['staff_assignment_id'] !== null && $row['assignment_status'] === 'active') {
                $eligibleIds[] = (int) $row['staff_assignment_id'];
            }
        }
        $configuredIds = [];
        if ($eligibleIds !== []) {
            $configuredRows = $this->availabilityModel->scoped()
                ->select('staff_assignment_id')
                ->where('unit', $unit)
                ->whereIn('staff_assignment_id', array_values(array_unique($eligibleIds)))
                ->groupBy('staff_assignment_id')
                ->get()->getResultArray();
            foreach ($configuredRows as $configuredRow) {
                $configuredIds[(int) $configuredRow['staff_assignment_id']] = true;
            }
        }
        $staff = [];
        foreach ($departmentRows as $row) {
            $activeEmployee = strtolower(trim((string) $row['employment_status'])) === 'active';
            $eligible = $activeEmployee && $row['staff_assignment_id'] !== null && $row['assignment_status'] === 'active';
            $configured = $eligible && isset($configuredIds[(int) $row['staff_assignment_id']]);
            $status = !$activeEmployee ? 'Inactive employee'
                : ($row['staff_assignment_id'] === null ? 'Not enrolled for scheduling'
                    : (!$eligible ? 'Inactive assignment' : ($configured ? 'Schedule configured' : 'Ready to schedule')));
            $staff[] = [
                'person_id' => (int) $row['person_id'],
                'name' => trim($row['first_name'] . ' ' . $row['last_name']),
                'department' => $row['department'], 'position' => $row['position'],
                'staff_assignment_id' => $row['staff_assignment_id'] === null ? null : (int) $row['staff_assignment_id'],
                'eligible' => $eligible, 'can_enroll' => $activeEmployee && $row['staff_assignment_id'] === null, 'status' => $status,
            ];
        }
        return $staff;
    }

    /** @return array{created: int, skipped: int} */
    public function enrollDepartmentStaff(string $unit, array $personIds, array $actor): array
    {
        $this->assertAvailabilityManager($unit, $actor);
        $ids = $this->selectedIds($personIds);
        $user = $this->actor($actor);
        return $this->transaction(function () use ($unit, $ids, $user): array {
            foreach ($ids as $id) {
                $this->lockedPerson($id);
            }
            $roster = array_column($this->roster($unit), null, 'person_id');
            foreach ($ids as $id) {
                if (!isset($roster[$id]) || $roster[$id]['status'] === 'Inactive employee') {
                    throw new \InvalidArgumentException('Every selected person must be an active employee in this department and tenant.');
                }
            }
            $counts = ['created' => 0, 'skipped' => 0];
            foreach ($ids as $id) {
                if ($roster[$id]['staff_assignment_id'] !== null) {
                    ++$counts['skipped'];
                    continue;
                }
                if ((new DepartmentStaffModel())->insert(['branch_id' => CurrentBranch::id(), 'person_id' => $id,
                    'unit' => $unit, 'status' => 'active', 'enrolled_by_user_id' => (int) $user['id']]) === false) {
                    throw new \RuntimeException('Unable to enroll department staff.');
                }
                ++$counts['created'];
            }
            return $counts;
        });
    }

    private function selectedIds(mixed $values): array
    {
        if (!is_array($values) || $values === []) {
            throw new \InvalidArgumentException('Select at least one staff member.');
        }
        $ids = [];
        foreach ($values as $value) {
            if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string) $value)
                || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new \InvalidArgumentException('Select valid staff IDs.');
            }
            $ids[(int) $value] = (int) $value;
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /** Counts are assignment/weekday pairs, not windows or ineligible roster members. */
    public function applyDepartmentTemplate(string $unit, array $data, array $actor): array
    {
        $this->assertAvailabilityManager($unit, $actor);
        $providerIds = $this->selectedIds($data['staff_assignment_ids'] ?? null);
        $weekdays = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        if (!isset($data['days']) || !is_array($data['days']) || $data['days'] === []) {
            throw new \InvalidArgumentException('Choose at least one weekday.');
        }
        $days = [];
        foreach ($data['days'] as $value) {
            $day = is_string($value) ? array_search(strtolower(trim($value)), $weekdays, true) : false;
            if ($day === false) {
                throw new \InvalidArgumentException('Choose valid weekday names.');
            }
            $days[$day] = $day;
        }
        sort($days);
        $duration = filter_var($data['slot_duration_minutes'] ?? null, FILTER_VALIDATE_INT);
        if (!in_array($duration, [15, 30, 45, 60], true)) {
            throw new \InvalidArgumentException('Choose a valid slot duration.');
        }
        $start = $data['start_time'] ?? null;
        $end = $data['end_time'] ?? null;
        foreach ([$start, $end] as $time) {
            if (!is_string($time) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
                throw new \InvalidArgumentException('Use valid availability times (HH:mm).');
            }
        }
        $minutes = static fn (string $time): int => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
        if ($end <= $start || $minutes($end) - $minutes($start) < $duration) {
            throw new \InvalidArgumentException('Availability must end after its start and contain at least one slot.');
        }
        return $this->transaction(function () use ($unit, $providerIds, $days, $duration, $start, $end): array {
            $this->lockedAssignments($unit, $providerIds);
            $counts = ['created' => 0, 'skipped' => 0];
            foreach ($providerIds as $providerId) {
                foreach ($days as $day) {
                    if ($this->availabilityModel->scoped()->where('unit', $unit)->where('staff_assignment_id', $providerId)
                        ->where('day_of_week', $day)->countAllResults() > 0) {
                        ++$counts['skipped'];
                        continue;
                    }
                    $id = $this->availabilityModel->insert(['branch_id' => CurrentBranch::id(), 'unit' => $unit,
                        'staff_assignment_id' => $providerId, 'provider_user_id' => null, 'day_of_week' => $day, 'start_time' => $start . ':00',
                        'end_time' => $end . ':00', 'slot_duration_minutes' => $duration, 'is_active' => 1]);
                    if ($id === false) {
                        throw new \RuntimeException('Unable to save department availability.');
                    }
                    ++$counts['created'];
                }
            }
            return $counts;
        });
    }

    public function getAvailability(string $unit, array $actor): array
    {
        $this->assertAvailabilityManager($unit, $actor);
        return $this->availabilityModel->scoped()
            ->select('provider_availability.*')
            ->select('staff.person_id AS provider_person_id')
            ->select("COALESCE(NULLIF(TRIM(CONCAT_WS(' ', provider.first_name, provider.last_name)), ''), u.username) AS provider_name", false)
            ->join('user_accounts u', 'u.id = provider_availability.provider_user_id AND u.branch_id = provider_availability.branch_id', 'left')
            ->join('unit_staff staff', 'staff.id = provider_availability.staff_assignment_id AND staff.branch_id = provider_availability.branch_id AND staff.unit = provider_availability.unit', 'left')
            ->join('university_users provider', 'provider.id = staff.person_id AND provider.branch_id = staff.branch_id', 'left')
            ->where('provider_availability.unit', $unit)
            ->orderBy('provider_availability.staff_assignment_id', 'ASC')
            ->orderBy('provider_availability.day_of_week', 'ASC')
            ->orderBy('provider_availability.start_time', 'ASC')->findAll();
    }

    /** V1 manages one weekday window; refuse to collapse existing multi-window schedules. */
    public function saveAvailability(string $unit, array $data, array $actor): array
    {
        $this->assertAvailabilityManager($unit, $actor);
        $providerId = filter_var($data['staff_assignment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $day = filter_var($data['day_of_week'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 6]]);
        $duration = filter_var($data['slot_duration_minutes'] ?? null, FILTER_VALIDATE_INT);
        $active = filter_var($data['is_active'] ?? null, FILTER_VALIDATE_INT);
        if ($providerId === false || $day === false || !in_array($duration, [15, 30, 45, 60], true) || !in_array($active, [0, 1], true)) {
            throw new \InvalidArgumentException('Choose a valid provider, weekday, slot duration, and active flag.');
        }
        $start = (string) ($data['start_time'] ?? '');
        $end = (string) ($data['end_time'] ?? '');
        foreach ([$start, $end] as $time) {
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
                throw new \InvalidArgumentException('Use valid availability times (HH:mm).');
            }
        }
        $minutes = static fn (string $time): int => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
        if ($end <= $start || $minutes($end) - $minutes($start) < $duration) {
            throw new \InvalidArgumentException('Availability must end after its start and contain at least one slot.');
        }
        return $this->allocate($unit, $providerId, function (array $provider) use ($unit, $day, $duration, $active, $start, $end): array {
            $rows = $this->availabilityModel->scoped()->where('unit', $unit)
                ->where('staff_assignment_id', $provider['id'])->where('day_of_week', $day)->findAll();
            if (count($rows) > 1) {
                throw new \RuntimeException('This weekday has multiple existing windows. They were preserved; resolve them before using the single-window editor.', 409);
            }
            $payload = ['start_time' => $start . ':00', 'end_time' => $end . ':00',
                'slot_duration_minutes' => $duration, 'is_active' => $active];
            if ($rows === []) {
                $id = $this->availabilityModel->insert($payload + ['branch_id' => CurrentBranch::id(),
                    'unit' => $unit, 'staff_assignment_id' => (int) $provider['id'], 'provider_user_id' => null, 'day_of_week' => $day]);
                if ($id === false) {
                    throw new \RuntimeException('Unable to save provider availability.');
                }
            } else {
                $id = (int) $rows[0]['id'];
                if (!$this->availabilityModel->scoped()->where('unit', $unit)->where('staff_assignment_id', $provider['id'])->update($id, $payload)) {
                    throw new \RuntimeException('Unable to save provider availability.');
                }
            }
            return $this->availabilityModel->scoped()->where('unit', $unit)->find($id);
        });
    }

    /** Remove one recurring weekday availability window with snapshot token verification; existing bookings stay intact. */
    public function removeAvailability(string $unit, array $data, array $actor): array
    {
        $this->assertAvailabilityManager($unit, $actor);
        $this->assertSchedulingPermission($unit, $actor);
        $providerId = $this->selectedIds([$data['staff_assignment_id'] ?? null])[0];
        $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new \InvalidArgumentException('Choose a valid availability window.');
        }

        return $this->allocate($unit, $providerId, function (array $provider) use ($unit, $actor, $id, $data): array {
            $this->assertAvailabilityManager($unit, $actor);
            $this->assertSchedulingPermission($unit, $actor);
            $row = $this->availabilityModel->scoped()
                ->where('unit', $unit)
                ->where('staff_assignment_id', $provider['id'])
                ->find($id);
            if ($row === null || !hash_equals(ProviderAvailabilityModel::snapshotToken($row), (string) ($data['token'] ?? ''))) {
                throw new \RuntimeException('Availability window changed. Reload before removing.', 409);
            }
            if (!$this->availabilityModel->scoped()->where('unit', $unit)->where('staff_assignment_id', $provider['id'])->delete($id)) {
                throw new \RuntimeException('Unable to remove provider availability.');
            }
            return [
                'id'                  => $id,
                'staff_assignment_id' => (int) $provider['id'],
                'day_of_week'         => (int) $row['day_of_week'],
            ];
        });
    }

    public function getAvailableSlots(string $unit, int $staffAssignmentId, string $date): array
    {
        $this->assertUnit($unit);
        $this->validateDate($date);
        $this->staffAssignment($unit, $staffAssignmentId);
        $candidates = [];
        $minStart = null;
        $maxEnd = null;
        foreach ($this->windows($unit, $staffAssignmentId, $date) as $window) {
            foreach ($this->slotIntervals($date, $window) as [$current, $next]) {
                $startsAt = $current->format('Y-m-d H:i:s');
                $endsAt = $next->format('Y-m-d H:i:s');
                $candidates[$startsAt] = [
                    'slot_time' => $current->format('H:i'),
                    'starts_at' => $startsAt,
                    'ends_at'   => $endsAt,
                    'current'   => $current,
                ];
                if ($minStart === null || $startsAt < $minStart) {
                    $minStart = $startsAt;
                }
                if ($maxEnd === null || $endsAt > $maxEnd) {
                    $maxEnd = $endsAt;
                }
            }
        }
        if ($candidates === []) {
            return [];
        }
        $now = SchedulingClock::now();
        $blocking = $this->appointmentModel->blockingIntervalsForRange($staffAssignmentId, $minStart, $maxEnd);
        ksort($candidates);
        $slots = [];
        foreach ($candidates as $slot) {
            $available = $slot['current'] >= $now;
            if ($available) {
                foreach ($blocking as $busy) {
                    if ($busy['starts_at'] < $slot['ends_at'] && $busy['ends_at'] > $slot['starts_at']) {
                        $available = false;
                        break;
                    }
                }
            }
            $slots[] = [
                'slot_time' => $slot['slot_time'],
                'starts_at' => $slot['starts_at'],
                'ends_at'   => $slot['ends_at'],
                'available' => $available,
            ];
        }
        return $slots;
    }

    /** Shared grid for slot display and locked confirmation, including legacy minimum durations. */
    private function slotIntervals(string $date, array $window): \Generator
    {
        $current = new \DateTimeImmutable($date . ' ' . $window['start_time'], SchedulingClock::timezone());
        $end = new \DateTimeImmutable($date . ' ' . $window['end_time'], SchedulingClock::timezone());
        $step = max(10, (int) ($window['slot_duration_minutes'] ?? 30));
        while (($next = $current->modify('+' . $step . ' minutes')) <= $end) {
            yield [$current, $next];
            $current = $next;
        }
    }

    public function confirmAppointment(string $unit, int $id, array $data, array $actor): array
    {
        $this->assertStaff($unit, $actor);
        $user = $this->actor($actor);
        $this->assertStaff($unit, $user);
        [$start, $end] = $this->interval((string) ($data['starts_at'] ?? ''), (string) ($data['ends_at'] ?? ''));
        $providerId = $this->selectedIds([$data['staff_assignment_id'] ?? null])[0];
        $version = filter_var($data['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($version === false) {
            throw new \InvalidArgumentException('An appointment version is required.');
        }
        return $this->allocate($unit, $providerId, function (array $provider, array &$notifications) use ($unit, $id, $start, $end, $version, $user): array {
            $appt = $this->lockedAppointment($unit, $id);
            if ($appt['status'] !== 'requested' || (int) $appt['version'] !== $version) {
                throw new \RuntimeException('Appointment changed. Reload before confirming.', 409);
            }
            $this->assertNotPast($start);
            $this->person((int) $appt['person_id']);
            $this->assertCurrentSlot($unit, (int) $provider['id'], $start, $end);
            $this->assertNoConflict((int) $provider['id'], $start, $end, $id);
            $now = SchedulingClock::timestamp();
            $this->save($unit, $id, [
                'staff_assignment_id' => (int) $provider['id'], 'starts_at' => $start, 'ends_at' => $end,
                'local_date' => substr($start, 0, 10), 'status' => 'confirmed',
                'confirmed_by_user_id' => (int) $user['id'], 'confirmed_at' => $now,
                'assigned_by_user_id' => (int) $user['id'], 'assigned_at' => $now, 'version' => $version + 1,
            ]);
            $this->changedPeople[(int) $appt['person_id']] = true;
            $confirmed = $this->appointment($unit, $id);
            $notifications[(int) $confirmed['branch_id']] = (new \App\Services\NotificationService())->notifyConfirmation($confirmed);
            $this->pendingEmails[] = [
                'branch_id'           => (int) $confirmed['branch_id'],
                'event_kind'          => TransactionalEmailService::EVENT_APPOINTMENT_CONFIRMED,
                'subject_id'          => (int) $confirmed['id'],
                'recipient_user_id'   => null,
                'recipient_person_id' => (int) $confirmed['person_id'],
                'meta'                => [
                    'unit'         => (string) $confirmed['unit'],
                    'scheduled_at' => (string) ($confirmed['starts_at'] ?? ''),
                ],
                'dedupe_suffix'       => 'v' . (int) ($confirmed['version'] ?? 1),
            ];
            return $confirmed;
        });
    }

    /** Trusted service API; allocation uses the same assignment, grid, and person mutex as confirmation. */
    public function bookAppointment(array $data): array
    {
        $unit = (string) $data['unit'];
        $this->assertUnit($unit);
        $this->person((int) $data['person_id']);
        if (isset($data['booked_by_user_id'])) {
            $this->actor(['id' => $data['booked_by_user_id']]);
        }
        [$start, $end] = $this->interval($data['starts_at'], $data['ends_at']);
        $assignmentId = $this->selectedIds([$data['staff_assignment_id'] ?? null])[0];
        return $this->allocate($unit, $assignmentId, function (array $provider) use ($data, $unit, $start, $end): array {
            $this->assertNotPast($start);
            $this->assertCurrentSlot($unit, (int) $provider['id'], $start, $end);
            $this->assertNoConflict((int) $provider['id'], $start, $end);
            $id = $this->appointmentModel->insert([
                'branch_id' => CurrentBranch::id(), 'unit' => $unit, 'person_id' => (int) $data['person_id'],
                'staff_assignment_id' => (int) $provider['id'], 'provider_user_id' => null, 'starts_at' => $start, 'ends_at' => $end,
                'local_date' => substr($start, 0, 10), 'status' => 'scheduled', 'type' => $data['type'] ?? 'routine',
                'reason' => $data['reason'] ?? null, 'booked_by_user_id' => $data['booked_by_user_id'] ?? null,
            ]);
            if ($id === false) {
                throw new \RuntimeException('Unable to book appointment.');
            }
            $this->changedPeople[(int) $data['person_id']] = true;
            return $this->appointment($unit, (int) $id);
        });
    }

    /**
     * Returns true when an appointment was scheduled by a Guidance or Clinic office
     * (Call Slip, referral handoff, or staff follow-up) rather than self-booked by the student/employee.
     *
     * @param array<string, mixed> $appt
     */
    public static function isOfficeScheduled(array $appt, int $viewerUserId): bool
    {
        $bookedBy = (int) ($appt['booked_by_user_id'] ?? 0);
        if ($bookedBy > 0 && $viewerUserId > 0 && $bookedBy !== $viewerUserId) {
            return true;
        }
        $reason = trim((string) ($appt['reason'] ?? ''));

        return str_starts_with($reason, 'Guidance Call Slip ')
            || str_starts_with($reason, 'Clinic Referral ');
    }

    /**
     * Classifies how an appointment was created from existing columns so staff calendars
     * can display its origin without requiring a separate schema column.
     *
     * @param array<string, mixed> $appt
     * @return array{key: string, label: string, tone: string, detail: ?string}
     */
    public static function describeOrigin(array $appt): array
    {
        $unit = strtolower(trim((string) ($appt['unit'] ?? '')));
        $reason = trim((string) ($appt['reason'] ?? ''));
        $bookedBy = (int) ($appt['booked_by_user_id'] ?? 0);
        $confirmedBy = (int) ($appt['confirmed_by_user_id'] ?? 0);
        $providerUserId = (int) ($appt['provider_user_id'] ?? 0);
        $personId = (int) ($appt['person_id'] ?? 0);
        $bookedByPersonId = (int) ($appt['booked_by_person_id'] ?? 0);

        if (str_starts_with($reason, 'Guidance Call Slip ')) {
            $detail = null;
            if (preg_match('/\b(CS-\d{8}-\d+)\b/', $reason, $m) === 1) {
                $detail = $m[1];
            } else {
                $suffix = trim(substr($reason, strlen('Guidance Call Slip ')));
                $detail = $suffix !== '' ? mb_substr($suffix, 0, 48) : null;
            }

            return [
                'key'    => 'call_slip',
                'label'  => 'Call Slip',
                'tone'   => 'brand',
                'detail' => $detail,
            ];
        }

        if (str_starts_with($reason, 'Clinic Referral ')) {
            $detail = null;
            if (preg_match('/\b(REF-[A-Z0-9-]+)\b/i', $reason, $m) === 1) {
                $detail = strtoupper($m[1]);
            }

            return [
                'key'    => 'referral',
                'label'  => 'Referral Handoff',
                'tone'   => 'brand',
                'detail' => $detail,
            ];
        }

        $isDirectOfficeConfirm = $providerUserId > 0
            && $bookedBy > 0
            && $confirmedBy > 0
            && $bookedBy === $confirmedBy
            && ($personId <= 0 || $bookedByPersonId !== $personId);

        if ($isDirectOfficeConfirm && $unit === 'guidance') {
            $detail = ($reason !== '' && strcasecmp($reason, 'Follow-up counseling session') !== 0)
                ? mb_substr($reason, 0, 48)
                : null;

            return [
                'key'    => 'session_followup',
                'label'  => 'Session Follow-up',
                'tone'   => 'sky',
                'detail' => $detail,
            ];
        }

        if ($isDirectOfficeConfirm && $unit === 'clinic') {
            return [
                'key'    => 'referral',
                'label'  => 'Referral Handoff',
                'tone'   => 'brand',
                'detail' => $reason !== '' ? mb_substr($reason, 0, 48) : null,
            ];
        }

        if ($bookedBy > 0 && $personId > 0 && $bookedByPersonId > 0 && $bookedByPersonId === $personId) {
            return [
                'key'    => 'self_booked',
                'label'  => 'Self-booked',
                'tone'   => 'neutral',
                'detail' => null,
            ];
        }

        if ($bookedBy > 0) {
            return [
                'key'    => 'staff_requested',
                'label'  => 'Staff-requested',
                'tone'   => 'amber',
                'detail' => null,
            ];
        }

        return [
            'key'    => 'unknown',
            'label'  => '',
            'tone'   => 'neutral',
            'detail' => null,
        ];
    }

    /**
     * Resolves an active scheduling assignment (`unit_staff` with `staff_kind = 'staff'`)
     * for a provider user account. Optionally auto-enrolls an active department employee
     * if they do not yet have a scheduling row, while never reactivating an inactive row.
     */
    public static function resolveStaffAssignmentId(
        string $unit,
        int $providerUserId,
        ?int $tenantId = null,
        bool $autoEnroll = true,
        ?int $enrolledByUserId = null
    ): ?int {
        if (!in_array($unit, ['clinic', 'guidance'], true) || $providerUserId <= 0) {
            return null;
        }

        $db = \Config\Database::connect();
        $branchId = $tenantId ?? CurrentBranch::id();

        if (
            !\App\Services\Database\SchemaCapabilities::tableExists($db, 'unit_staff')
            || !\App\Services\Database\SchemaCapabilities::tableExists($db, 'user_accounts')
        ) {
            return null;
        }

        $user = $db->table('user_accounts')
            ->select('id, person_id, status')
            ->where('branch_id', $branchId)
            ->where('id', $providerUserId)
            ->where('deleted_at', null)
            ->get(1)
            ->getRowArray();

        if ($user === null || strtolower((string) ($user['status'] ?? '')) !== 'active') {
            return null;
        }

        $personId = (int) ($user['person_id'] ?? 0);
        if ($personId <= 0) {
            return null;
        }

        $hasStaffKind = \App\Services\Database\SchemaCapabilities::fieldExists($db, 'staff_kind', 'unit_staff');
        $builder = $db->table('unit_staff')
            ->select('id, status')
            ->where('branch_id', $branchId)
            ->where('unit', $unit)
            ->where('person_id', $personId);
        if ($hasStaffKind) {
            $builder->where('staff_kind', 'staff');
        }
        $existing = $builder->orderBy('id', 'ASC')->get(1)->getRowArray();

        if ($existing !== null) {
            return strtolower((string) ($existing['status'] ?? '')) === 'active'
                ? (int) $existing['id']
                : null;
        }

        if (!$autoEnroll) {
            return null;
        }

        $expectedDept = $unit === 'clinic' ? 'health services' : 'guidance';
        $person = $db->table('university_users')
            ->select('id, kind, department, employment_status')
            ->where('branch_id', $branchId)
            ->where('id', $personId)
            ->where('deleted_at', null)
            ->get(1)
            ->getRowArray();

        if (
            $person === null
            || strtolower((string) ($person['kind'] ?? '')) !== 'employee'
            || strtolower(trim((string) ($person['employment_status'] ?? ''))) !== 'active'
            || strtolower(trim((string) ($person['department'] ?? ''))) !== $expectedDept
        ) {
            return null;
        }

        $nowUtc = gmdate('Y-m-d H:i:s');

        try {
            $db->table('unit_staff')->insert(
                [
                    'branch_id'           => $branchId,
                    'person_id'           => $personId,
                    'unit'                => $unit,
                    'status'              => 'active',
                    'enrolled_by_user_id' => $enrolledByUserId ?? $providerUserId,
                    'created_at'          => $nowUtc,
                    'updated_at'          => $nowUtc,
                ] + ($hasStaffKind ? ['staff_kind' => 'staff'] : [])
            );
            $insertedId = (int) $db->insertID();
            if ($insertedId > 0) {
                return $insertedId;
            }
        } catch (\Throwable $error) {
            // Re-read below in case of concurrent enrollment on the same person/unit.
            \App\Services\Logging\SafeExceptionLogger::log($error, 'appointment.staff_assignment.auto_enroll', [
                'branch_id' => $branchId,
                'unit'      => $unit,
            ], 'warning');
        }

        $retryBuilder = $db->table('unit_staff')
            ->select('id, status')
            ->where('branch_id', $branchId)
            ->where('unit', $unit)
            ->where('person_id', $personId);
        if ($hasStaffKind) {
            $retryBuilder->where('staff_kind', 'staff');
        }
        $retry = $retryBuilder->orderBy('id', 'ASC')->get(1)->getRowArray();

        return ($retry !== null && strtolower((string) ($retry['status'] ?? '')) === 'active')
            ? (int) $retry['id']
            : null;
    }

    /** Optional context is only omitted by trusted legacy callers, never HTTP handlers. */
    public function cancelAppointment(int $appointmentId, string $reason, ?string $unit = null, ?array $actor = null, bool $personal = false): bool
    {
        if (!mb_check_encoding($reason, 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}]/u', $reason)) {
            throw new \InvalidArgumentException('Cancellation reason must be valid UTF-8 without control characters.');
        }
        $reason = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $reason);
        if ($reason === '' || mb_strlen($reason, 'UTF-8') > 255) {
            throw new \InvalidArgumentException('Cancellation reason must be between 1 and 255 characters.');
        }
        $user = $personal ? $this->assertPersonalPermission($actor ?? [], 'portal.appointments.create')
            : ($actor !== null ? $this->actor($actor) : null);
        if ($actor !== null && !$personal) {
            $this->assertStaff((string) $unit, $user);
        }
        if ($unit === null) {
            $appt = $this->appointmentModel->scoped()->find($appointmentId);
            if ($appt === null) {
                throw new \InvalidArgumentException('Appointment not found.', 404);
            }
            $unit = $appt['unit'];
        }
        return $this->transaction(function () use ($appointmentId, $reason, $unit, $user, $personal, $actor): bool {
            $appt = $this->lockedAppointment($unit, $appointmentId);
            if ($personal) {
                $user = $this->assertPersonalPermission($actor ?? [], 'portal.appointments.create');
            } elseif ($actor !== null) {
                $user = $this->actor($actor);
                $this->assertStaff($unit, $user);
            }
            if ($personal && ($user === null || empty($user['person_id']) || (int) $appt['person_id'] !== (int) $user['person_id'])) {
                throw new \DomainException('You may only cancel your own appointments.', 403);
            }
            if ($personal && self::isOfficeScheduled($appt, (int) ($user['id'] ?? 0))) {
                throw new \DomainException('Appointments scheduled by Guidance or Clinic cannot be cancelled from the portal. Please contact the office directly if you need to reschedule.', 403);
            }
            if (!in_array($appt['status'], ['requested', 'scheduled', 'confirmed'], true)) {
                throw new \RuntimeException('This appointment can no longer be cancelled.', 409);
            }
            $this->person((int) $appt['person_id']);
            $version = (int) $appt['version'] + 1;
            $this->save($unit, $appointmentId, ['status' => 'cancelled', 'cancellation_reason' => $reason, 'version' => $version]);
            \App\Services\Guidance\GuidanceCallSlipService::syncFromAppointment(\Config\Database::connect(), $appt, 'cancelled');
            $this->changedPeople[(int) $appt['person_id']] = true;
            WorkflowNotifications::record(\Config\Database::connect(),
                $personal ? 'appointment_cancelled_staff' : 'appointment_cancelled_patient',
                $unit, $appointmentId, (string) $version, $user !== null ? (int) $user['id'] : null);
            $this->workflowRecorded = true;
            return true;
        });
    }

    /** Refresh grants from storage, never trust permissions carried in a submitted/session actor. */
    public function assertSchedulingPermission(string $unit, array $actor, bool $queue = false, bool $write = true): void
    {
        $this->assertStaff($unit, $actor);
        $user = (new \App\Services\AuthenticatedUser())->forIdentity((int) ($actor['id'] ?? 0), CurrentBranch::id());
        $permission = $queue ? $unit . '.queue.manage' : ($unit === 'clinic'
                    ? 'clinic.appointments.' . ($write ? 'write' : 'read')
                    : 'guidance.schedule.' . ($write ? 'manage' : 'read'));
        if ($user === null || !in_array($permission, $user['permissions'], true)) {
            throw new \DomainException('Permission required: ' . $permission, 403);
        }
    }

    public function markNoShow(string $unit, int $id, int $version, array $actor): array
    {
        return (new QueueService())->markAppointmentNoShow($unit, $id, $version, $actor);
    }

    public function getAvailabilityExceptions(string $unit, array $actor): array
    {
        $this->assertAvailabilityManager($unit, $actor);
        $this->assertSchedulingPermission($unit, $actor);
        return $this->exceptionModel->forUnit($unit);
    }

    /** Explicit create/update/delete with a snapshot token; appointment reservations are untouched. */
    public function saveAvailabilityException(string $unit, array $data, array $actor, bool $remove = false): array
    {
        $this->assertAvailabilityManager($unit, $actor);
        $this->assertSchedulingPermission($unit, $actor);
        $providerId = $this->selectedIds([$data['staff_assignment_id'] ?? null])[0];
        $date = (string) ($data['exception_date'] ?? '');
        $this->validateDate($date);
        if ($date < SchedulingClock::today()) {
            throw new \InvalidArgumentException('Availability exceptions may only change today or future Manila dates.');
        }
        $payload = $remove ? [] : $this->exceptionPayload($data);
        $id = filter_var($data['id'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($id === false || ($remove && $id < 1)) {
            throw new \InvalidArgumentException('Choose a valid exception.');
        }
        return $this->allocate($unit, $providerId, function (array $provider) use ($unit, $actor, $date, $payload, $data, $id, $remove): array {
            $this->assertAvailabilityManager($unit, $actor);
            $this->assertSchedulingPermission($unit, $actor);
            if (!$remove && $payload['is_unavailable'] === 0 && $this->availabilityModel->scoped()
                ->where('unit', $unit)->where('staff_assignment_id', $provider['id'])->where('is_active', 1)->countAllResults() === 0) {
                throw new \InvalidArgumentException('Configure an active recurring schedule before adding custom hours.');
            }
            $row = $this->exceptionModel->findException((int) $provider['id'], $date);
            if (($id === 0 && $row !== null) || ($id > 0 && ($row === null || (int) $row['id'] !== $id
                || !hash_equals(AvailabilityExceptionModel::snapshotToken($row), (string) ($data['token'] ?? ''))))) {
                throw new \RuntimeException('Availability exception changed. Reload before saving.', 409);
            }
            if ($remove) {
                if (!$this->exceptionModel->scoped()->where('staff_assignment_id', $provider['id'])->delete($id)) {
                    throw new \RuntimeException('Unable to remove availability exception.');
                }
                return ['id' => $id];
            }
            if ($id === 0) {
                $savedId = $this->exceptionModel->insert($payload + ['branch_id' => CurrentBranch::id(),
                    'staff_assignment_id' => (int) $provider['id'], 'provider_user_id' => null, 'exception_date' => $date]);
                if ($savedId === false) {
                    throw new \RuntimeException('Unable to create availability exception.');
                }
            } elseif (!$this->exceptionModel->scoped()->where('staff_assignment_id', $provider['id'])->update($id, $payload)) {
                throw new \RuntimeException('Unable to save availability exception.');
            }
            return $this->exceptionModel->findException((int) $provider['id'], $date);
        });
    }

    private function exceptionPayload(array $data): array
    {
        $type = (string) ($data['exception_type'] ?? '');
        $reason = trim((string) ($data['reason'] ?? ''));
        if (!in_array($type, ['leave', 'closed_day', 'custom_hours'], true) || $reason === '' || mb_strlen($reason) > 255) {
            throw new \InvalidArgumentException('Choose leave, closed day or custom hours and provide a reason of at most 255 characters.');
        }
        $start = null;
        $end = null;
        if ($type === 'custom_hours') {
            $start = (string) ($data['custom_start_time'] ?? '');
            $end = (string) ($data['custom_end_time'] ?? '');
            foreach ([$start, $end] as $time) {
                if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
                    throw new \InvalidArgumentException('Use valid custom hours (HH:mm).');
                }
            }
            $minutes = static fn (string $time): int => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
            if ($minutes($end) - $minutes($start) < 30) {
                throw new \InvalidArgumentException('Custom hours must contain at least one 30-minute slot on the same day.');
            }
            $start .= ':00';
            $end .= ':00';
        }
        // Both leave and closed-day are full-day unavailability in the existing schema.
        return ['is_unavailable' => $type === 'custom_hours' ? 0 : 1,
            'custom_start_time' => $start, 'custom_end_time' => $end, 'reason' => $reason];
    }

    private function actor(array $actor): array
    {
        $user = (new UserModel())->scoped()->where('status', 'active')->find((int) ($actor['id'] ?? 0));
        if ($user === null) {
            throw new \DomainException('A valid active account in this tenant is required.', 403);
        }
        return $user;
    }

    /** Resolve a schedulable employee without consulting a login account. */
    public function staffAssignment(string $unit, int $id): array
    {
        $this->assertUnit($unit);
        $assignment = (new DepartmentStaffModel())->scoped()->where('unit', $unit)->where('status', 'active')->find($id);
        if ($assignment !== null) {
            $employee = (new PersonModel())->scoped()
                ->select('university_users.id, ep.department, ep.employment_status')
                ->join('university_users ep', 'ep.id = university_users.id AND ep.branch_id = university_users.branch_id')
                ->where('university_users.kind', 'employee')->find((int) $assignment['person_id']);
            if ($employee !== null && strtolower(trim((string) $employee['employment_status'])) === 'active'
                && strtolower(trim((string) $employee['department'])) === ($unit === 'clinic' ? 'health services' : 'guidance')) {
                return $assignment;
            }
        }
        throw new \InvalidArgumentException('An active enrolled employee in this department and tenant is required.');
    }

    private function assertCurrentSlot(string $unit, int $id, string $start, string $end): void
    {
        $date = substr($start, 0, 10);
        foreach ($this->windows($unit, $id, $date) as $window) {
            foreach ($this->slotIntervals($date, $window) as [$slotStart, $slotEnd]) {
                if ($start === $slotStart->format('Y-m-d H:i:s') && $end === $slotEnd->format('Y-m-d H:i:s')) {
                    return;
                }
            }
        }
        throw new \InvalidArgumentException('The selected interval is not a current provider slot. Reload availability and choose a slot.');
    }

    private function windows(string $unit, int $providerId, string $date): array
    {
        $templates = array_values(array_filter($this->availabilityModel->getActiveForProvider($providerId, (int) (new \DateTimeImmutable($date, SchedulingClock::timezone()))->format('w')),
            static fn (array $row): bool => $row['unit'] === $unit));
        $exception = $this->exceptionModel->findException($providerId, $date);
        if ($exception !== null && !empty($exception['is_unavailable'])) {
            return [];
        }
        if ($exception !== null && !empty($exception['custom_start_time']) && !empty($exception['custom_end_time'])) {
            // A provider/date exception must not grant membership in a different department.
            $configured = $this->availabilityModel->scoped()->where('staff_assignment_id', $providerId)
                ->where('unit', $unit)->where('is_active', 1)->countAllResults() > 0;
            return $configured ? [['start_time' => $exception['custom_start_time'], 'end_time' => $exception['custom_end_time'], 'slot_duration_minutes' => 30]] : [];
        }
        return $templates;
    }

    private function assertNotPast(string $start): void
    {
        // Persisted appointment strings are Manila wall-clock values, not UTC instants.
        if (new \DateTimeImmutable($start, SchedulingClock::timezone()) < SchedulingClock::now()) {
            throw new \InvalidArgumentException('Appointment time must not be in the past.');
        }
    }

    private function interval(string $start, string $end): array
    {
        $values = [];
        foreach ([$start, $end] as $value) {
            $value = str_replace('T', ' ', $value);
            if (strlen($value) === 16) {
                $value .= ':00';
            }
            if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value)) {
                throw new \InvalidArgumentException('Use valid appointment start and end timestamps.');
            }
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, SchedulingClock::timezone());
            if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $value) {
                throw new \InvalidArgumentException('Use valid appointment start and end timestamps.');
            }
            $values[] = $value;
        }
        if ($values[1] <= $values[0]) {
            throw new \InvalidArgumentException('Appointment end must be after its start.');
        }
        return $values;
    }

    private function assertNoConflict(int $providerId, string $start, string $end, ?int $ignore = null): void
    {
        if ($this->appointmentModel->hasConflict($providerId, $start, $end, $ignore)) {
            throw new \RuntimeException('The selected time slot is already booked.', 409);
        }
    }

    private function save(string $unit, int $id, array $data): void
    {
        if (!$this->appointmentModel->scoped()->where('unit', $unit)->update($id, $data)) {
            throw new \RuntimeException('Unable to update appointment.');
        }
    }

    private function lockedAppointment(string $unit, int $id): array
    {
        $this->assertUnit($unit);
        $db = \Config\Database::connect();
        $table = $db->prefixTable('appointments');
        $appt = $db->query("SELECT * FROM {$table} WHERE id = ? AND branch_id = ? AND unit = ? AND deleted_at IS NULL FOR UPDATE", [$id, CurrentBranch::id(), $unit])->getRowArray();
        if ($appt === null) {
            throw new \InvalidArgumentException('Appointment not found.', 404);
        }
        return $appt;
    }

    private function allocate(string $unit, int $assignmentId, callable $operation): array
    {
        return $this->transaction(function (array &$notifications) use ($unit, $assignmentId, $operation): array {
            return $operation($this->lockedAssignments($unit, [$assignmentId])[0], $notifications);
        });
    }

    private function lockedPerson(int $id): void
    {
        $db = \Config\Database::connect();
        $table = $db->prefixTable('university_users');
        if ($db->query("SELECT id FROM {$table} WHERE id = ? AND branch_id = ? AND deleted_at IS NULL FOR UPDATE",
            [$id, CurrentBranch::id()])->getRowArray() === null) {
            throw new \InvalidArgumentException('A valid person in this tenant is required.');
        }
    }

    private function lockedAssignments(string $unit, array $ids): array
    {
        $this->assertUnit($unit);
        $rows = (new DepartmentStaffModel())->scoped()->where('unit', $unit)->whereIn('id', $ids)
            ->orderBy('person_id')->orderBy('id')->findAll();
        if (count($rows) !== count($ids)) {
            throw new \InvalidArgumentException('Choose valid department staff assignments.');
        }
        // Acquire every person mutex before any assignment lock. Assignment IDs alone do not
        // serialize allocations across units, and interleaving both lock kinds can deadlock batches.
        foreach (array_unique(array_column($rows, 'person_id')) as $personId) {
            $this->lockedPerson((int) $personId);
        }
        $db = \Config\Database::connect();
        $table = $db->prefixTable('unit_staff');
        foreach ($rows as $row) {
            $locked = $db->query("SELECT * FROM {$table} WHERE id = ? AND branch_id = ? FOR UPDATE",
                [$row['id'], CurrentBranch::id()])->getRowArray();
            if ($locked === null || (int) $locked['person_id'] !== (int) $row['person_id']) {
                throw new \RuntimeException('Staff assignment changed. Reload before scheduling.', 409);
            }
            $this->staffAssignment($unit, (int) $row['id']);
        }
        return $rows;
    }

    /**
     * Deliver the outbox right after commit so the bell does not wait for the once-a-minute scheduled task.
     * Best effort and idempotent (row locks + processed_at); the scheduler remains the retry/reminder safety net.
     */
    private function dispatchRecordedWorkflowEvents(): void
    {
        if (!$this->workflowRecorded) {
            return;
        }
        $this->workflowRecorded = false;
        try {
            (new WorkflowNotifications())->dispatch(20);
        } catch (\Throwable $error) {
            // The scheduled dispatcher will pick the event up; the committed write must still succeed.
            \App\Services\Logging\SafeExceptionLogger::log($error, 'appointment.workflow.dispatch', [], 'warning');
        }
    }

    /** Payload-free hint so each person's open portal refreshes its own appointment list; best effort, after commit. */
    private function publishChangedPeople(int $tenant): void
    {
        $people = array_keys($this->changedPeople);
        $this->changedPeople = [];
        try {
            foreach ($people as $person) {
                $this->personalInvalidation ??= new PersonalQueueInvalidation();
                $this->personalInvalidation->publish($tenant, (int) $person, PersonalQueueInvalidation::APPOINTMENTS_EVENT);
            }
        } catch (\Throwable $error) {
            // Periodic reconciliation covers a missed hint; the committed write must still succeed.
            \App\Services\Logging\SafeExceptionLogger::log($error, 'appointment.invalidation.personal', [
                'branch_id'    => $tenant,
                'person_count' => count($people),
            ], 'warning');
        }
    }

    /** Best-effort enqueue of post-commit transactional emails onto BackgroundJobQueue. */
    private function enqueuePendingEmails(\CodeIgniter\Database\BaseConnection $db): void
    {
        $emails = $this->pendingEmails;
        $this->pendingEmails = [];
        foreach ($emails as $email) {
            TransactionalEmailService::enqueue(
                db: $db,
                tenantId: $email['branch_id'],
                eventKind: $email['event_kind'],
                subjectId: $email['subject_id'],
                recipientUserId: $email['recipient_user_id'],
                recipientPersonId: $email['recipient_person_id'],
                meta: $email['meta'],
                dedupeSuffix: $email['dedupe_suffix']
            );
        }
    }

    private function transaction(callable $operation, ?NotificationInvalidation $invalidation = null): mixed
    {
        $db = \Config\Database::connect();
        if ($db->transDepth !== 0) {
            throw new \RuntimeException('Appointment changes require an independent transaction.');
        }
        // Fresh overlap reads after waiting for the provider mutex, including under MySQL's default RR.
        $db->resetTransStatus();
        $this->changedPeople = [];
        $this->workflowRecorded = false;
        $this->pendingEmails = [];
        if ($db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || !$db->transBegin()) {
            throw new \RuntimeException('Unable to begin appointment changes.');
        }
        $notifications = [];
        try {
            $result = $operation($notifications);
            if (!$db->transStatus() || !$db->transCommit()) {
                throw new \RuntimeException('Unable to save appointment changes.');
            }
        } catch (\Throwable $e) {
            $this->changedPeople = [];
            $this->workflowRecorded = false;
            $this->pendingEmails = [];
            $db->transRollback();
            $db->resetTransStatus();
            throw $e;
        }
        $this->publishChangedPeople(CurrentBranch::id());
        $this->dispatchRecordedWorkflowEvents();
        $this->enqueuePendingEmails($db);
        // IDs are local to this successful outer commit, never retained for a later operation.
        try {
            if ($notifications !== []) {
                $invalidation ??= new NotificationInvalidation($db);
                $push = new \App\Services\Push\PushPublisher($db);
                foreach ($notifications as $tenant => $ids) {
                    $invalidation->publishCommitted((int) $tenant, $ids);
                    $push->publishCommitted((int) $tenant, $ids);
                }
            }
        } catch (\Throwable $error) {
            // Optional realtime setup cannot fail or roll back a committed write.
            \App\Services\Logging\SafeExceptionLogger::log($error, 'appointment.transaction.post_commit_notifications', [
                'tenant_count' => count($notifications),
            ], 'warning');
        }
        return $result;
    }
}
