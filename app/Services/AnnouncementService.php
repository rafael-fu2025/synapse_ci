<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\LikePattern;
use App\Services\Audit\AuditService;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

final class AnnouncementService
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = Database::connect();
    }

    /** Never accept actor, tenant, role or department authority from a form. */
    public function manager(string $unit): array
    {
        if (!in_array($unit, ['clinic', 'guidance'], true)) {
            throw new RuntimeException('Invalid announcement department.', 422);
        }
        $actor = EngagementAccess::actor($unit . '.announcements.manage', $unit);
        $roles = $unit === 'clinic' ? ['superadmin', 'clinic_admin'] : ['superadmin', 'guidance_admin', 'guidance_supervisor'];
        if (!in_array($actor['role'], $roles, true)) {
            throw new RuntimeException('Department administrator access is required.', 403);
        }
        return $actor;
    }

    public function listing(string $unit, mixed $page = 1, array $query = []): array
    {
        $actor = $this->manager($unit);
        $rawQ = is_string($query['q'] ?? null) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $query['q']) ?? '') : '';
        $status = is_string($query['status'] ?? null) ? trim($query['status']) : 'all';
        $audience = is_string($query['audience'] ?? null) ? trim($query['audience']) : '';
        $pinned = is_string($query['pinned'] ?? null) ? trim($query['pinned']) : '';
        $filters = [
            'q'        => mb_substr($rawQ, 0, 120),
            'status'   => in_array($status, ['all', 'draft', 'published', 'archived'], true) ? $status : 'all',
            'audience' => in_array($audience, ['', 'all', 'students', 'employees'], true) ? $audience : '',
            'pinned'   => $pinned === '1' ? '1' : '',
        ];

        $base = $this->db->table('announcements')
            ->select('id,unit,title,body,audience,target_year_levels,target_student_categories,status,is_pinned_advisory,starts_at,ends_at,published_at,version')
            ->where('branch_id', $actor['branch_id'])
            ->where('unit', $unit);
        $totalUnfiltered = (clone $base)->countAllResults();

        if ($filters['q'] !== '') {
            LikePattern::applyGroup($base, ['title', 'body'], $filters['q']);
        }
        if ($filters['audience'] !== '') {
            $base->where('audience', $filters['audience']);
        }
        if ($filters['pinned'] === '1') {
            $base->where('is_pinned_advisory', 1);
        }

        $counts = ['all' => 0, 'draft' => 0, 'published' => 0, 'archived' => 0];
        $statusRows = (clone $base)->select('status, COUNT(*) AS cnt', false)->groupBy('status')->get()->getResultArray();
        foreach ($statusRows as $sr) {
            $st = (string) ($sr['status'] ?? '');
            $cnt = (int) ($sr['cnt'] ?? 0);
            $counts['all'] += $cnt;
            if (isset($counts[$st])) {
                $counts[$st] = $cnt;
            }
        }

        if ($filters['status'] !== 'all') {
            $base->where('status', $filters['status']);
        }

        $result = $this->paginate($base, $page);
        $result['pagination']['filtered'] = $result['pagination']['total'];
        $result['pagination']['total'] = $totalUnfiltered;
        $result['filters'] = $filters;
        $result['counts'] = $counts;
        return $result;
    }

    /**
     * Active unread pinned advisories for the portal top banner.
     *
     * Queries each department independently up to $perUnitLimit so one department
     * can never starve the other, while preserving the flat ordered list shape
     * (Clinic newest-first, then Guidance newest-first).
     */
    public function pinnedAdvisories(int $perUnitLimit = 5): array
    {
        $actor = EngagementAccess::actor();
        if (!\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'is_pinned_advisory', 'announcements')) {
            return [];
        }
        $cap = max(1, min($perUnitLimit, 10));
        $combined = [];
        foreach (['clinic', 'guidance'] as $unit) {
            $builder = $this->visible($actor)
                ->select('a.id, a.unit, a.title, a.body, a.published_at, r.read_at')
                ->where('a.unit', $unit)
                ->where('a.is_pinned_advisory', 1);
            $this->withRead($builder, $actor);
            // Once a student or employee marks the announcement as read, never show its pinned advisory banner again.
            $builder->where('r.read_at IS NULL', null, false);
            $rows = $builder
                ->orderBy('a.published_at', 'DESC')
                ->orderBy('a.id', 'DESC')
                ->limit($cap)
                ->get()
                ->getResultArray();
            foreach ($rows as $row) {
                $combined[] = $row;
            }
        }

        return $combined;
    }

    public function reads(int $id, string $unit, mixed $page = 1): array
    {
        $actor = $this->manager($unit);
        $row = $this->record($id, $actor, $unit);
        $result = $this->paginate($this->db->table('announcements_reads r')
            ->join('university_users p', 'p.branch_id = r.branch_id AND p.id = r.person_id')
            ->where('r.branch_id', $actor['branch_id'])->where('r.announcement_id', $id)
            ->select('r.id,r.read_at,p.first_name,p.last_name'), $page, 'r');
        return ['announcement' => $row, 'reads' => $result['announcements'], 'pagination' => $result['pagination']];
    }

    public function draft(int $id, string $unit): array
    {
        $actor = $this->manager($unit);
        $row = $this->record($id, $actor, $unit);
        $this->requireDraft($row);
        return $row;
    }

    public function create(string $unit, array $input): array
    {
        return $this->transaction(function () use ($unit, $input): array {
            $actor = $this->manager($unit);
            $data = $this->validate($input);
            $now = gmdate('Y-m-d H:i:s');
            $this->must($this->db->table('announcements')->insert($data + [
                'branch_id' => $actor['branch_id'], 'unit' => $unit, 'status' => 'draft',
                'created_by' => $actor['id'], 'created_at' => $now, 'updated_at' => $now, 'version' => 1,
            ]));
            $announcementId = (int) $this->db->insertID();
            EngagementAudience::syncTargets($this->db, 'announcements', (int) $actor['branch_id'], $announcementId, $data);
            $row = $this->record($announcementId, $actor, $unit);
            $this->audit('created', $row, $actor);
            return $row;
        });
    }

    public function update(int $id, string $unit, array $input): array
    {
        return $this->transaction(function () use ($id, $unit, $input): array {
            $actor = $this->manager($unit);
            $row = $this->record($id, $actor, $unit, true);
            $this->requireDraft($row);
            $this->version($row, $input['version'] ?? null);
            $data = $this->validate($input);
            $this->must($this->db->table('announcements')->where('branch_id', $actor['branch_id'])->where('id', $id)
                ->update($data + ['version' => (int) $row['version'] + 1, 'updated_at' => gmdate('Y-m-d H:i:s')]));
            EngagementAudience::syncTargets($this->db, 'announcements', (int) $actor['branch_id'], $id, $data);
            $row = $this->record($id, $actor, $unit);
            $this->audit('updated', $row, $actor);
            return $row;
        });
    }

    public function publish(int $id, string $unit, mixed $version): array
    {
        return $this->transition($id, $unit, $version, 'published');
    }

    public function archive(int $id, string $unit, mixed $version): array
    {
        return $this->transition($id, $unit, $version, 'archived');
    }

    public function restore(int $id, string $unit, mixed $version, string $reason = 'Restored from announcement archive'): array
    {
        return $this->transaction(function () use ($id, $unit, $version, $reason): array {
            $actor = $this->manager($unit);
            $row = $this->record($id, $actor, $unit, true);
            $this->version($row, $version);
            if ($row['status'] !== 'archived') {
                throw new RuntimeException('Announcement is not archived.', 409);
            }
            $now = gmdate('Y-m-d H:i:s');
            $this->must($this->db->table('announcements')->where('branch_id', $actor['branch_id'])->where('id', $id)->update([
                'status'       => 'draft',
                'published_at' => null,
                'updated_at'   => $now,
                'version'      => (int) $row['version'] + 1,
            ]));
            $row = $this->record($id, $actor, $unit);
            (new \App\Services\Archive\ArchiveService($this->db, new AuditService(db: $this->db)))
                ->recordExternalRestore((int) $actor['branch_id'], 'announcement', $id, $row, (int) $actor['id'], $reason);
            $this->audit('restored', $row, $actor);
            return $row;
        });
    }

    private function transition(int $id, string $unit, mixed $version, string $status): array
    {
        return $this->transaction(function (array &$notifications) use ($id, $unit, $version, $status): array {
            $actor = $this->manager($unit);
            $row = $this->record($id, $actor, $unit, true);
            $this->version($row, $version);
            if ($status === 'published') {
                $this->requireDraft($row);
                $this->validate($row, true);
                if ($row['ends_at'] !== null && $row['ends_at'] <= gmdate('Y-m-d H:i:s')) {
                    throw new RuntimeException('An expired announcement cannot be published.', 422);
                }
            } elseif (!in_array($row['status'], ['draft', 'published'], true)) {
                throw new RuntimeException('Announcement is already archived.', 409);
            }
            if ($status === 'archived') {
                (new \App\Services\Archive\ArchiveService($this->db, new AuditService(db: $this->db)))
                    ->recordExternalArchive((int) $actor['branch_id'], 'announcement', $id, $row, (int) $actor['id'], 'Archived from announcements workspace');
            }
            $now = gmdate('Y-m-d H:i:s');
            $changes = ['status' => $status, 'updated_at' => $now, 'version' => (int) $row['version'] + 1];
            if ($status === 'published') { $changes['published_at'] = $now; }
            $this->must($this->db->table('announcements')->where('branch_id', $actor['branch_id'])->where('id', $id)->update($changes));
            $row = $this->record($id, $actor, $unit);
            if ($status === 'published') {
                $notifications[(int) $actor['branch_id']] = EngagementNotifications::publish('announcement', $id, $actor);
            }
            $this->audit($status, $row, $actor);
            return $row;
        });
    }

    public function portalListing(mixed $page = 1, array $query = []): array
    {
        $actor = EngagementAccess::actor();
        $filters = PortalContent::filters(['page' => $page] + $query, ['all', 'unread', 'read'], ['clinic', 'guidance']);
        $builder = $this->visible($actor)->select('a.id,a.unit,a.title,a.audience,a.published_at,a.ends_at,r.read_at')
            ->select('SUBSTR(a.body, 1, 800) AS excerpt', false);
        $this->withRead($builder, $actor);
        if ($filters['unit'] !== 'all') $builder->where('a.unit', $filters['unit']);
        if ($filters['q'] !== '') LikePattern::applyGroup($builder, ['a.title', 'a.body'], $filters['q']);
        $counts = ['all' => (clone $builder)->countAllResults(),
            'unread' => (clone $builder)->where('r.read_at', null)->countAllResults(),
            'read' => (clone $builder)->where('r.read_at IS NOT NULL', null, false)->countAllResults()];
        if ($filters['status'] === 'unread') $builder->where('r.read_at', null);
        if ($filters['status'] === 'read') $builder->where('r.read_at IS NOT NULL', null, false);
        $result = PortalContent::page($builder, $filters, 'a.id');
        foreach ($result['items'] as &$item) {
            if (isset($item['excerpt']) && is_string($item['excerpt'])) {
                $item['excerpt'] = \App\Services\Security\AnnouncementHtmlSanitizer::toPlainText($item['excerpt']);
            }
        }
        unset($item);
        return ['announcements' => $result['items'], 'pagination' => $result['pagination'], 'filters' => $filters, 'counts' => $counts];
    }

    public function show(int $id): array
    {
        $actor = EngagementAccess::actor();
        return $this->portalRecord($id, $actor);
    }

    /** Read means read, not acknowledgement or proof of comprehension. */
    public function read(int $id): array
    {
        return $this->transaction(function () use ($id): array {
            $actor = EngagementAccess::actor();
            if (empty($actor['person_id'])) { throw new RuntimeException('A person profile is required to mark a notice read.', 403); }
            $this->record($id, $actor, null, true);
            $row = $this->portalRecord($id, $actor);
            if ($row['read_at'] === null) {
                $this->must($this->db->table('announcements_reads')->insert([
                    'branch_id' => $actor['branch_id'], 'announcement_id' => $id,
                    'person_id' => $actor['person_id'], 'read_at' => gmdate('Y-m-d H:i:s'),
                ]));
                $this->audit('read', $row, $actor);
            }
            return $this->portalRecord($id, $actor);
        });
    }

    private function visible(array $actor): BaseBuilder
    {
        $now = gmdate('Y-m-d H:i:s');
        $builder = $this->db->table('announcements a')->where('a.branch_id', $actor['branch_id'])
            ->whereIn('a.unit', ['clinic', 'guidance'])->where('a.status', 'published')->where('a.published_at IS NOT NULL', null, false)
            ->groupStart()->where('a.starts_at', null)->orWhere('a.starts_at <=', $now)->groupEnd()
            ->groupStart()->where('a.ends_at', null)->orWhere('a.ends_at >', $now)->groupEnd();
        return EngagementAudience::apply($builder, $actor, 'a');
    }

    private function withRead(BaseBuilder $builder, array $actor): void
    {
        $person = (int) ($actor['person_id'] ?? 0);
        $builder->join('announcements_reads r', 'r.branch_id = a.branch_id AND r.announcement_id = a.id AND r.person_id = ' . $person, 'left');
    }

    private function portalRecord(int $id, array $actor): array
    {
        $builder = $this->visible($actor)->select('a.*,r.read_at')->where('a.id', $id);
        $this->withRead($builder, $actor);
        $row = $builder->get()->getRowArray();
        if ($row === null) { throw new RuntimeException('Announcement not found.', 404); }
        return $row;
    }

    private function record(int $id, array $actor, ?string $unit = null, bool $lock = false): array
    {
        $builder = $this->db->table('announcements')->where('branch_id', $actor['branch_id'])->where('id', $id);
        if ($unit !== null) { $builder->where('unit', $unit); }
        $row = $lock ? $this->db->query($builder->getCompiledSelect() . ' FOR UPDATE')->getRowArray() : $builder->get()->getRowArray();
        if ($row === null) { throw new RuntimeException('Announcement not found.', 404); }
        return $row;
    }

    private function paginate(BaseBuilder $builder, mixed $page, string $alias = ''): array
    {
        if ((!is_string($page) && !is_int($page)) || filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) === false) {
            throw new RuntimeException('Invalid page.', 422);
        }
        $total = (clone $builder)->countAllResults();
        $pages = max(1, (int) ceil($total / 25));
        $page = min((int) $page, $pages);
        $prefix = $alias === '' ? '' : $alias . '.';
        return ['announcements' => $builder->orderBy($prefix . 'id', 'DESC')->limit(25, ($page - 1) * 25)->get()->getResultArray(),
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total, 'per_page' => 25]];
    }

    /** Form values are Manila wall times; publication revalidates already-stored UTC. */
    private function validate(array $input, bool $stored = false): array
    {
        $data = [];
        foreach (['title' => 160, 'body' => 10000] as $field => $limit) {
            $value = $input[$field] ?? null;
            if (!is_string($value) || trim($value) === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen(trim($value)) > $limit
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
                throw new RuntimeException(ucfirst($field) . ' must be plain text, between 1 and ' . $limit . ' characters.', 422);
            }
            $data[$field] = trim($value);
        }
        $data['audience'] = EngagementAudience::validate($input['audience'] ?? null);
        $data['is_pinned_advisory'] = !empty($input['is_pinned_advisory']) && (string) $input['is_pinned_advisory'] !== '0' ? 1 : 0;
        if ($stored) {
            // Only stored rows contain JSON; form submissions must supply arrays.
            foreach (['target_year_levels', 'target_student_categories'] as $field) {
                $value = $input[$field] ?? null;
                if ($value === null) { unset($input[$field]); continue; }
                if (!is_string($value)) { throw new RuntimeException('Invalid stored student targeting.', 422); }
                try { $decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR); }
                catch (\JsonException $e) { throw new RuntimeException('Invalid stored student targeting.', 422, $e); }
                if (!is_array($decoded)) { throw new RuntimeException('Invalid stored student targeting.', 422); }
                $input[$field] = $decoded;
            }
        }
        $data += EngagementAudience::targeting($input, $data['audience']);
        foreach (['starts_at', 'ends_at'] as $field) {
            $value = $input[$field] ?? null;
            if ($value === '' || $value === null) { $data[$field] = null; continue; }
            if (!is_string($value)) { throw new RuntimeException('Invalid announcement date.', 422); }
            $format = $stored ? 'Y-m-d H:i:s' : 'Y-m-d\TH:i';
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone($stored ? 'UTC' : 'Asia/Manila'));
            if ($date === false || $date->format($format) !== $value || (!$stored && (int) $date->format('Y') < 1970)) {
                throw new RuntimeException('Use a valid announcement date and time (Asia/Manila).', 422);
            }
            $data[$field] = $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        if ($data['starts_at'] !== null && $data['ends_at'] !== null && $data['ends_at'] <= $data['starts_at']) {
            throw new RuntimeException('Expiry must be after the start time.', 422);
        }
        return $data;
    }

    private function version(array $row, mixed $version): void
    {
        if ((!is_string($version) && !is_int($version)) || !ctype_digit((string) $version) || (string) $row['version'] !== (string) $version) {
            throw new RuntimeException('Announcement changed. Reload before trying again.', 409);
        }
    }

    private function requireDraft(array $row): void
    {
        if ($row['status'] !== 'draft') { throw new RuntimeException('Only drafts can be edited or published. Published announcements are immutable.', 409); }
    }

    private function audit(string $action, array $row, array $actor): void
    {
        (new AuditService())->log('announcement.' . $action, 'announcement', (string) $row['id'], $action,
            ['unit' => $row['unit'], 'status' => $row['status'], 'version' => (int) $row['version']], (int) $actor['id'], $actor['role']);
    }

    private function must(bool $success): void
    {
        if (!$success) { throw new RuntimeException('Announcement could not be saved.', 503); }
    }

    private function transaction(callable $operation, ?NotificationInvalidation $invalidation = null): array
    {
        // Refuse caller-owned transactions: never commit (or roll back) another workflow.
        if ($this->db->transDepth !== 0) { throw new RuntimeException('Announcement operations require an independent transaction.', 409); }
        $actor = EngagementAccess::actor();
        $this->db->resetTransStatus();
        if (!$this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') || !$this->db->transBegin()) {
            throw new RuntimeException('Announcement transaction could not begin.', 503);
        }
        $notifications = [];
        try {
            // Lock before business inserts/FK checks, not by upgrading their shared tenant locks.
            (new AuditService(null, $this->db))->lockTenant((int) $actor['branch_id']);
            $result = $operation($notifications);
            if (!$this->db->transStatus() || !$this->db->transCommit()) { throw new RuntimeException('Announcement transaction failed.', 503); }
        } catch (Throwable $e) {
            try { $this->db->transRollback(); }
            finally { $this->db->resetTransStatus(); }
            throw $e;
        }
        // IDs are local to this successful outer commit, never retained for a later operation.
        try {
            if ($notifications !== []) {
                $invalidation ??= new NotificationInvalidation($this->db);
                $push = new \App\Services\Push\PushPublisher($this->db);
                foreach ($notifications as $tenant => $ids) {
                    $invalidation->publishCommitted((int) $tenant, $ids);
                    $push->publishCommitted((int) $tenant, $ids);
                }
            }
        } catch (Throwable $error) {
            // Optional realtime setup cannot fail or roll back a committed write.
            \App\Services\Logging\SafeExceptionLogger::log($error, 'announcement.post_commit_notifications', [
                'tenant_count' => count($notifications),
            ], 'warning');
        }
        return $result;
    }
}
