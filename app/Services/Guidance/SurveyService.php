<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Libraries\LikePattern;
use App\Services\Audit\AuditService;
use App\Services\EngagementAccess;
use App\Services\EngagementAudience;
use App\Services\EngagementNotifications;
use App\Services\NotificationInvalidation;
use App\Services\PortalContent;
use App\Services\Push\PushPublisher;
use App\Services\Reporting\ExportAccess;
use App\Services\Reporting\ExportCsv;
use App\Services\Reporting\ExportRange;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\HTTP\Files\UploadedFile;
use Config\Database;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

final class SurveyService
{
    private function staff(string $permission = 'guidance.surveys.manage'): array
    {
        $actor = EngagementAccess::actor($permission, 'guidance');
        if (!in_array($actor['role'], ['superadmin', 'guidance_admin', 'guidance_supervisor'], true)) {
            throw new RuntimeException('Guidance survey administrator access required.', 403);
        }
        return $actor;
    }

    public function listing(array $query = []): array
    {
        $actor = $this->staff();
        $db = Database::connect();
        $hasDeletedAt = \App\Services\Database\SchemaCapabilities::fieldExists($db, 'deleted_at', 'surveys');
        $hasExternalUrl = \App\Services\Database\SchemaCapabilities::fieldExists($db, 'external_url', 'surveys');

        $rawQ = is_string($query['q'] ?? null) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $query['q']) ?? '') : '';
        $status = is_string($query['status'] ?? null) ? strtolower(trim($query['status'])) : '';
        if ($status === '' && (($query['view'] ?? '') === 'archived' || ($query['archived'] ?? '') === '1')) {
            $status = 'archived';
        }
        $audience = is_string($query['audience'] ?? null) ? strtolower(trim($query['audience'])) : '';
        $format = is_string($query['format'] ?? null) ? strtolower(trim($query['format'])) : '';

        $filters = [
            'q'        => mb_substr($rawQ, 0, 120),
            'status'   => in_array($status, ['all', 'draft', 'published', 'closed', 'archived'], true) ? $status : 'all',
            'audience' => in_array($audience, ['', 'all', 'students', 'employees'], true) ? $audience : '',
            'format'   => in_array($format, ['', 'in_app', 'external'], true) ? $format : '',
        ];

        $applyCommon = static function (BaseBuilder $builder) use ($filters, $hasExternalUrl): void {
            if ($filters['q'] !== '') {
                \App\Libraries\LikePattern::applyGroup($builder, ['s.title', 's.description'], $filters['q']);
            }
            if ($filters['audience'] !== '') {
                $builder->where('s.audience', $filters['audience']);
            }
            if ($hasExternalUrl && $filters['format'] === 'external') {
                $builder->where("TRIM(COALESCE(s.external_url, '')) <> ''", null, false);
            } elseif ($hasExternalUrl && $filters['format'] === 'in_app') {
                $builder->where("TRIM(COALESCE(s.external_url, '')) = ''", null, false);
            }
        };

        $unfilteredActive = $db->table('surveys s')->where('s.branch_id', $actor['branch_id']);
        if ($hasDeletedAt) {
            $unfilteredActive->where('s.deleted_at', null);
        }
        $totalUnfiltered = (clone $unfilteredActive)->countAllResults();

        $activeBase = $db->table('surveys s')->where('s.branch_id', $actor['branch_id']);
        if ($hasDeletedAt) {
            $activeBase->where('s.deleted_at', null);
        }
        $applyCommon($activeBase);

        $counts = ['all' => 0, 'draft' => 0, 'published' => 0, 'closed' => 0, 'archived' => 0];
        $statusRows = (clone $activeBase)->select('s.status, COUNT(*) AS cnt', false)->groupBy('s.status')->get()->getResultArray();
        foreach ($statusRows as $sr) {
            $st = (string) ($sr['status'] ?? '');
            $cnt = (int) ($sr['cnt'] ?? 0);
            $counts['all'] += $cnt;
            if (isset($counts[$st])) {
                $counts[$st] = $cnt;
            }
        }

        if ($hasDeletedAt) {
            $archivedBase = $db->table('surveys s')
                ->where('s.branch_id', $actor['branch_id'])
                ->where('s.deleted_at !=', null);
            $applyCommon($archivedBase);
            $counts['archived'] = (clone $archivedBase)->countAllResults();
        } else {
            $archivedBase = $db->table('surveys s')
                ->where('s.branch_id', $actor['branch_id'])
                ->where('1 = 0', null, false);
        }

        if ($filters['status'] === 'archived') {
            $targetBuilder = $archivedBase;
        } else {
            $targetBuilder = $activeBase;
            if ($filters['status'] !== 'all') {
                $targetBuilder->where('s.status', $filters['status']);
            }
        }

        $result = $this->page($targetBuilder->select('s.*'), $query, 's.id');
        $result['pagination']['total'] = $filters['status'] === 'archived'
            ? $counts['archived']
            : $totalUnfiltered;
        $result['filters'] = $filters;
        $result['counts'] = $counts;

        return $result;
    }

    public function get(int $id): array
    {
        $actor = $this->staff();
        return $this->hydrate($this->record($id, $actor));
    }

    public function create(array $input): array
    {
        $actor = $this->staff();
        return $this->transaction(function () use ($actor, $input): array {
            $fields = $this->validate($input);
            $db = Database::connect();
            $this->must($db->table('surveys')->insert($fields + [
                'branch_id' => $actor['branch_id'], 'status' => 'draft', 'created_by' => $actor['id'],
                'created_at' => $this->now(), 'updated_at' => $this->now(),
            ]));
            $id = (int) $db->insertID();
            \App\Services\EngagementAudience::syncTargets($db, 'surveys', (int) $actor['branch_id'], $id, $fields);
            $this->audit('created', $id, $actor);
            return $this->hydrate($this->record($id, $actor));
        });
    }

    public function update(int $id, array $input): array
    {
        $actor = $this->staff();
        $version = $input['version'] ?? null;
        unset($input['version']);
        return $this->transaction(function () use ($id, $actor, $input, $version): array {
            $row = $this->record($id, $actor, true);
            if ($row['status'] !== 'draft') {
                throw new RuntimeException('Published surveys are immutable. Create a new survey for corrections.', 409);
            }
            if ((!is_string($version) && !is_int($version)) || !preg_match('/\A[1-9][0-9]*\z/D', (string) $version)
                || (string) $row['version'] !== (string) $version) {
                throw new RuntimeException('Survey draft changed. Reload before saving your changes.', 409);
            }
            $fields = $this->validate($input, json_decode($row['questions_json'], true, 512, JSON_THROW_ON_ERROR));
            $this->must(Database::connect()->table('surveys')->where('branch_id', $actor['branch_id'])
                ->where('id', $id)->where('version', $row['version'])
                ->update($fields + ['version' => (int) $row['version'] + 1, 'updated_at' => $this->now()]));
            \App\Services\EngagementAudience::syncTargets(Database::connect(), 'surveys', (int) $actor['branch_id'], $id, $fields);
            $this->audit('updated', $id, $actor);
            return $this->hydrate($this->record($id, $actor));
        });
    }

    public function publish(int $id, mixed $version = null): void
    {
        $actor = $this->staff();
        $this->transaction(function (array &$notifications) use ($id, $actor, $version): void {
            $row = $this->record($id, $actor, true);
            $this->transitionVersion($row, $version);
            if ($row['status'] === 'published') { return; }
            if ($row['status'] !== 'draft') { throw new RuntimeException('This survey cannot be published.', 409); }
            if (!empty($row['external_url'])) {
                $this->normalizeExternalUrl($row['external_url'], true);
            } else {
                $this->questions(json_decode($row['questions_json'], true, 512, JSON_THROW_ON_ERROR));
            }
            $target = [];
            foreach (['target_year_levels', 'target_student_categories'] as $field) {
                $value = $row[$field] ?? null;
                if ($value === null) { continue; }
                if (!is_string($value)) { throw new RuntimeException('Invalid stored student targeting.', 422); }
                try { $decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR); }
                catch (\JsonException $e) { throw new RuntimeException('Invalid stored student targeting.', 422, $e); }
                if (!is_array($decoded)) { throw new RuntimeException('Invalid stored student targeting.', 422); }
                $target[$field] = $decoded;
            }
            EngagementAudience::targeting($target, EngagementAudience::validate($row['audience']));
            $this->activeKey();
            if ($row['ends_at'] !== null && $row['ends_at'] <= $this->now()) {
                throw new RuntimeException('The survey closing time must be in the future.', 422);
            }
            $db = Database::connect();
            $this->must($db->table('surveys')->where('branch_id', $actor['branch_id'])->where('id', $id)
                ->where('version', $version)
                ->update(['status' => 'published', 'version' => (int) $row['version'] + 1,
                    'published_at' => $this->now(), 'updated_at' => $this->now()]));
            if ($db->affectedRows() !== 1) {
                throw new RuntimeException('Survey changed. Reload before changing its state.', 409);
            }
            $notifications[(int) $actor['branch_id']] = EngagementNotifications::publish('survey', $id, $actor);
            $this->audit('published', $id, $actor);
        });
    }

    public function close(int $id, mixed $version = null): void
    {
        $actor = $this->staff();
        $this->transaction(function () use ($id, $actor, $version): void {
            $row = $this->record($id, $actor, true);
            $this->transitionVersion($row, $version);
            if ($row['status'] === 'closed') { return; }
            if ($row['status'] !== 'published') { throw new RuntimeException('Only published surveys can be closed.', 409); }
            $db = Database::connect();
            $this->must($db->table('surveys')->where('branch_id', $actor['branch_id'])->where('id', $id)
                ->where('version', $version)
                ->update(['status' => 'closed', 'version' => (int) $row['version'] + 1,
                    'closed_at' => $this->now(), 'updated_at' => $this->now()]));
            if ($db->affectedRows() !== 1) {
                throw new RuntimeException('Survey changed. Reload before changing its state.', 409);
            }
            $this->audit('closed', $id, $actor);
        });
    }

    public function available(array $query = [], ?int $sliceOffset = null, ?int $sliceLimit = null): array
    {
        $actor = EngagementAccess::actor();
        $filters = PortalContent::filters($query, ['all', 'available', 'submitted', 'closed']);
        $counts = array_fill_keys(['all', 'available', 'submitted', 'closed'], 0);
        $now = $this->now();
        if (empty($actor['person_id'])) {
            return ['items' => [], 'filters' => $filters, 'counts' => $counts, 'hasProfile' => false, 'nowUtc' => $now,
                'pagination' => ['page' => 1, 'per_page' => $filters['per_page'], 'total' => 0, 'filtered' => 0, 'pages' => 1]];
        }
        $db = Database::connect();
        $builder = EngagementAudience::apply($db->table('surveys s')
            ->where('s.branch_id', $actor['branch_id'])->whereIn('s.status', ['published', 'closed'])
            ->where('s.published_at IS NOT NULL', null, false), $actor, 's');
        if (\App\Services\Database\SchemaCapabilities::fieldExists($db, 'deleted_at', 'surveys')) {
            $builder->where('s.deleted_at', null);
        }
        // Closed history still obeys today's profile targeting; drafts and future starts stay private.
        $builder->groupStart()->where('s.starts_at', null)->orWhere('s.starts_at <=', $now)->groupEnd();
        if ($filters['q'] !== '') LikePattern::applyGroup($builder, ['s.title', 's.description'], $filters['q']);
        $table = $db->protectIdentifiers($db->prefixTable('survey_responses'));
        $person = (int) $actor['person_id'];
        $submitted = "EXISTS(SELECT 1 FROM {$table} r WHERE r.branch_id=s.branch_id AND r.survey_id=s.id AND r.person_id={$person})";
        $open = "(s.status='published' AND (s.ends_at IS NULL OR s.ends_at > " . $db->escape($now) . '))';
        $conditions = ['available' => $open . ' AND NOT ' . $submitted, 'submitted' => $submitted, 'closed' => 'NOT ' . $open];
        $counts['all'] = (clone $builder)->countAllResults();
        foreach ($conditions as $state => $condition) $counts[$state] = (clone $builder)->where($condition, null, false)->countAllResults();
        if ($filters['status'] !== 'all') $builder->where($conditions[$filters['status']], null, false);
        $externalSelect = self::hasExternalUrlColumn($db) ? ',s.external_url' : ',NULL AS external_url';
        $requireEvidenceSelect = self::hasRequireEvidenceColumn($db) ? ',s.require_evidence' : ',0 AS require_evidence';
        $builder->select('s.id,s.title,s.description,s.starts_at,s.ends_at,s.published_at,s.status' . $externalSelect . $requireEvidenceSelect)
            ->select($submitted . ' AS submitted', false)->select('CASE WHEN ' . $open . ' THEN 0 ELSE 1 END AS closed', false);
        if ($sliceOffset !== null && $sliceLimit !== null) {
            $filtered = (clone $builder)->countAllResults();
            $items = $sliceLimit <= 0
                ? []
                : $builder->orderBy('s.id', 'DESC')->limit($sliceLimit, max(0, $sliceOffset))->get()->getResultArray();
            $pagination = [
                'page'     => 1,
                'per_page' => $filters['per_page'],
                'total'    => $filtered,
                'filtered' => $filtered,
                'pages'    => max(1, (int) ceil($filtered / $filters['per_page'])),
            ];
            return ['items' => $items, 'pagination' => $pagination, 'filters' => $filters,
                'counts' => $counts, 'hasProfile' => true, 'nowUtc' => $now];
        }
        return PortalContent::page($builder, $filters, 's.id') + ['counts' => $counts, 'hasProfile' => true, 'nowUtc' => $now];
    }

    public function form(int $id): array
    {
        $actor = EngagementAccess::actor();
        $this->person($actor);
        $row = $this->record($id, $actor);
        $this->eligible($row, $actor);
        $row = $this->hydrate($row);
        $db = Database::connect();
        $hasAttachmentCols = self::hasAttachmentColumns($db);
        $select = 'id, branch_id, survey_id, person_id, submitted_at, payload_cipher, payload_nonce, payload_tag, payload_key_version'
            . ($hasAttachmentCols ? ', attachment_disk_path, attachment_original_name, attachment_mime, attachment_size_bytes' : '');
        $responseRow = $db->table('survey_responses')->where([
            'branch_id' => $actor['branch_id'], 'survey_id' => $id, 'person_id' => $actor['person_id'],
        ])->select($select)
          ->get()->getRowArray();
        $row['submitted'] = $responseRow !== null;
        $row['submitted_at'] = $responseRow['submitted_at'] ?? null;
        $row['submitted_answers'] = null;
        $row['submitted_attachment'] = $responseRow !== null ? $this->attachmentMeta($responseRow) : null;
        if ($responseRow !== null) {
            try {
                $decoded = $this->decryptResponse($responseRow);
                if (is_array($decoded) && array_is_list($decoded)) {
                    $row['submitted_answers'] = $decoded;
                }
            } catch (Throwable $error) {
                // The row already carries a null placeholder, so the assignment below is a no-op;
                // without this log an undecryptable response is indistinguishable from an
                // unsubmitted one (CWE-390).
                \App\Services\Logging\SafeExceptionLogger::log($error, 'survey.response.decrypt_answers', [
                    'response_id' => $responseRow['id'] ?? null,
                ], 'warning');
                $row['submitted_answers'] = null;
            }
        }
        unset($row['questions_json']);
        return $row;
    }

    /** The survey row serializes publish/close/submit and duplicate requests. */
    public function submit(
        int $id,
        mixed $answers,
        mixed $otherAnswers = [],
        ?UploadedFile $evidenceFile = null,
        ?SurveyEvidenceAttachmentService $attachmentService = null
    ): int {
        $actor = EngagementAccess::actor();
        $this->person($actor);
        $attachmentStorage = $attachmentService ?? new SurveyEvidenceAttachmentService();
        $storedAttachment = null;
        try {
            return $this->transaction(function () use ($id, $answers, $otherAnswers, $evidenceFile, $attachmentStorage, &$storedAttachment, $actor): int {
                $row = $this->record($id, $actor, true);
                $this->eligible($row, $actor);
                $db = Database::connect();
                $scope = ['branch_id' => $actor['branch_id'], 'survey_id' => $id, 'person_id' => $actor['person_id']];
                if ($db->table('survey_responses')->where($scope)->countAllResults() > 0) {
                    throw new RuntimeException('You have already submitted this survey.', 409);
                }
                $hasUpload = $evidenceFile !== null && $evidenceFile->getError() !== UPLOAD_ERR_NO_FILE;
                if (!empty($row['external_url'])) {
                    if (!is_array($answers) || $answers !== [] || !is_array($otherAnswers) || $otherAnswers !== []) {
                        throw new RuntimeException('External link surveys do not accept in-app question answers.', 422);
                    }
                    if (!empty($row['require_evidence']) && !$hasUpload) {
                        throw new RuntimeException('Completion evidence (screenshot or PDF) is required before submitting this survey.', 422);
                    }
                    $normalized = ['_external_link_completed' => true, 'external_url' => (string) $row['external_url']];
                    if ($hasUpload) {
                        if (!self::hasAttachmentColumns($db)) {
                            throw new RuntimeException('Evidence attachment storage is not installed yet. Run migrations first.', 503);
                        }
                        $storedAttachment = $attachmentStorage->storeUploadedFile(
                            $evidenceFile,
                            (int) $actor['branch_id'],
                            $id,
                            (int) $actor['person_id']
                        );
                    }
                } else {
                    if ($hasUpload) {
                        throw new RuntimeException('Evidence file attachments are only supported for external-link surveys.', 422);
                    }
                    $questions = json_decode($row['questions_json'], true, 512, JSON_THROW_ON_ERROR);
                    $normalized = $this->answers($questions, $answers, $otherAnswers);
                }
                [$version, $key] = $this->activeKey();
                $nonce = random_bytes(12);
                $tag = '';
                $cipher = openssl_encrypt(json_encode($normalized, JSON_THROW_ON_ERROR), 'aes-256-gcm', $key,
                    OPENSSL_RAW_DATA, $nonce, $tag, $this->aad($scope), 16);
                if ($cipher === false) { throw new RuntimeException('Survey encryption unavailable.', 503); }
                $insertRow = $scope + [
                    'submitted_by' => $actor['id'], 'payload_cipher' => $cipher, 'payload_nonce' => $nonce,
                    'payload_tag' => $tag, 'payload_key_version' => $version, 'submitted_at' => $this->now(),
                ];
                if ($storedAttachment !== null) {
                    $insertRow += $storedAttachment;
                }
                $this->must($db->table('survey_responses')->insert($insertRow));
                $responseId = (int) $db->insertID();
                $this->audit('submitted', $id, $actor, $responseId);
                return $responseId;
            });
        } catch (Throwable $e) {
            if ($storedAttachment !== null) {
                $attachmentStorage->deleteRelativePath($storedAttachment['attachment_disk_path'] ?? null);
            }
            throw $e;
        }
    }

    public function responses(int $id, array $query = []): array
    {
        $actor = $this->staff('guidance.responses.read');
        $survey = $this->hydrate($this->record($id, $actor));
        $db = Database::connect();
        $hasInterviewCols = self::hasInterviewColumns($db);
        $hasAttachmentCols = self::hasAttachmentColumns($db);

        $rawQ = is_string($query['q'] ?? null) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $query['q']) ?? '') : '';
        $interview = is_string($query['interview'] ?? null) ? strtolower(trim($query['interview'])) : 'all';
        $evidence = is_string($query['evidence'] ?? null) ? strtolower(trim($query['evidence'])) : '';
        $filters = [
            'q'         => mb_substr($rawQ, 0, 120),
            'interview' => in_array($interview, ['all', 'pending', 'interviewed'], true) ? $interview : 'all',
            'evidence'  => $evidence === 'attached' ? 'attached' : '',
        ];

        $select = 'r.id,r.submitted_at,p.first_name,p.last_name,p.mis_id'
            . ($hasInterviewCols ? ',r.interviewed_by_user_id,r.interviewed_at' : '')
            . ($hasAttachmentCols ? ',r.attachment_disk_path,r.attachment_original_name,r.attachment_mime,r.attachment_size_bytes' : '');

        $unfilteredTotal = (int) $db->table('survey_responses r')
            ->where('r.branch_id', $actor['branch_id'])
            ->where('r.survey_id', $id)
            ->countAllResults();

        $builder = $db->table('survey_responses r')
            ->join('university_users p', 'p.branch_id=r.branch_id AND p.id=r.person_id')
            ->where('r.branch_id', $actor['branch_id'])->where('r.survey_id', $id)
            ->select($select);

        if ($filters['q'] !== '') {
            \App\Libraries\LikePattern::applyGroup($builder, ['p.first_name', 'p.last_name', 'p.mis_id'], $filters['q']);
        }
        if ($hasAttachmentCols && $filters['evidence'] === 'attached') {
            $builder->where("TRIM(COALESCE(r.attachment_disk_path, '')) <> ''", null, false);
        }

        $counts = ['all' => (clone $builder)->countAllResults(), 'pending' => 0, 'interviewed' => 0];
        if ($hasInterviewCols) {
            $counts['interviewed'] = (clone $builder)->where('r.interviewed_by_user_id IS NOT NULL', null, false)->countAllResults();
            $counts['pending'] = max(0, $counts['all'] - $counts['interviewed']);
            if ($filters['interview'] === 'interviewed') {
                $builder->where('r.interviewed_by_user_id IS NOT NULL', null, false);
            } elseif ($filters['interview'] === 'pending') {
                $builder->where('r.interviewed_by_user_id IS NULL', null, false);
            }
        }

        $result = $this->page($builder, $query, 'r.id');
        $result['pagination']['total'] = $unfilteredTotal;
        $result['filters'] = $filters;
        $result['counts'] = $counts;
        if (!empty($result['items'])) {
            $directory = $hasInterviewCols
                ? (new GuidancePractitionerService(db: $db))->getPractitionerDirectory((int) $actor['branch_id'])
                : [];
            foreach ($result['items'] as &$item) {
                if ($hasInterviewCols) {
                    $iid = (int) ($item['interviewed_by_user_id'] ?? 0);
                    $info = $iid > 0 ? ($directory[$iid] ?? null) : null;
                    $item['interviewer_name'] = $info['name'] ?? ($iid > 0 ? 'Staff #' . $iid : null);
                    $item['interviewer_tier'] = $info['tier_label'] ?? null;
                }
                $item['attachment'] = $this->attachmentMeta($item);
                unset($item['attachment_disk_path']);
            }
            unset($item);
        }
        $this->audit('responses_listed', $id, $actor);
        $analytics = $this->aggregateAnalytics($id, $actor, $survey);
        try { ExportAccess::assertAllowed($actor, true); $canExport = true; }
                catch (RuntimeException $e) { $canExport = false; }
                return $result + ['survey' => $survey, 'analytics' => $analytics, 'canExportResponses' => $canExport];
    }

    private function aggregateAnalytics(int $id, array $actor, array $survey): array
    {
        $db = Database::connect();
        $responses = $db->table('survey_responses')
            ->where('branch_id', $actor['branch_id'])
            ->where('survey_id', $id)
            ->select('id, person_id, branch_id, survey_id, payload_cipher, payload_nonce, payload_tag, payload_key_version, submitted_at')
            ->get()->getResultArray();

        $totalSubmissions = count($responses);
        $questions = $survey['questions'] ?? [];

        $questionStats = [];
        $otherBuckets = [];
        foreach ($questions as $idx => $q) {
            $questionStats[$idx] = [
                'type'            => $q['type'],
                'label'           => $q['label'],
                'options'         => $q['options'] ?? [],
                'allow_other'     => !empty($q['allow_other']),
                'scale_min_label' => $q['scale_min_label'] ?? '',
                'scale_max_label' => $q['scale_max_label'] ?? '',
                'counts'          => [],
                'total_answers'   => 0,
                'avg_rating'      => null,
                'text_samples'    => [],
                'other_samples'   => [],
            ];
            $otherBuckets[$idx] = null;
            if (in_array($q['type'], ['single', 'multiple'], true)) {
                $otherOptIdx = SurveyQuestion::otherOptionIndex($q);
                if ($otherOptIdx !== null) {
                    $otherBuckets[$idx] = $q['options'][$otherOptIdx];
                } elseif (!empty($q['allow_other'])) {
                    $otherBuckets[$idx] = 'Other (please specify)';
                    $questionStats[$idx]['options'][] = $otherBuckets[$idx];
                }
                foreach ($questionStats[$idx]['options'] as $opt) {
                    $questionStats[$idx]['counts'][$opt] = 0;
                }
            } elseif ($q['type'] === 'rating') {
                for ($r = 1; $r <= 5; $r++) {
                    $questionStats[$idx]['counts'][$r] = 0;
                }
            }
        }

        $dailyTrend = [];
        $overallRatingSum = 0;
        $overallRatingCount = 0;

        foreach ($responses as $row) {
            $day = 'Recent';
            try {
                $day = (new \DateTimeImmutable($row['submitted_at'], new \DateTimeZone('UTC')))
                    ->setTimezone(new \DateTimeZone('Asia/Manila'))->format('M j');
                $dailyTrend[$day] = ($dailyTrend[$day] ?? 0) + 1;
            } catch (\Throwable $e) {
                // Ignore date parsing fallback, but record it: an unparseable submitted_at is a
                // data-integrity fault, not a normal state (CWE-390).
                \App\Services\Logging\SafeExceptionLogger::log($e, 'survey.analytics.date_parse', [
                    'submitted_at' => $row['submitted_at'] ?? null,
                ], 'warning');
            }

            try {
                $plaintext = openssl_decrypt(
                    $row['payload_cipher'],
                    'aes-256-gcm',
                    $this->key((int) $row['payload_key_version']),
                    OPENSSL_RAW_DATA,
                    $row['payload_nonce'],
                    $row['payload_tag'],
                    $this->aad($row)
                );
                if ($plaintext === false) { continue; }
                $answers = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                continue;
            }

            if (!is_array($answers)) { continue; }

            foreach ($answers as $idx => $ans) {
                if (!isset($questionStats[$idx])) { continue; }
                $type = $questionStats[$idx]['type'];
                $val = $ans['value'] ?? null;
                if ($val === null || $val === '') { continue; }

                $questionStats[$idx]['total_answers']++;

                if ($type === 'single') {
                    if (isset($questionStats[$idx]['counts'][$val])) {
                        $questionStats[$idx]['counts'][$val]++;
                    } elseif ($otherBuckets[$idx] !== null && preg_match('/\AOther:\s*(.+)\z/su', (string) $val, $otherMatch)) {
                        $questionStats[$idx]['counts'][$otherBuckets[$idx]]++;
                        if (count($questionStats[$idx]['other_samples']) < 25) {
                            $questionStats[$idx]['other_samples'][] = [
                                'text' => trim($otherMatch[1]),
                                'date' => $day,
                            ];
                        }
                    }
                } elseif ($type === 'multiple' && is_array($val)) {
                    foreach ($val as $choice) {
                        if (isset($questionStats[$idx]['counts'][$choice])) {
                            $questionStats[$idx]['counts'][$choice]++;
                        } elseif ($otherBuckets[$idx] !== null && preg_match('/\AOther:\s*(.+)\z/su', (string) $choice, $otherMatch)) {
                            $questionStats[$idx]['counts'][$otherBuckets[$idx]]++;
                            if (count($questionStats[$idx]['other_samples']) < 25) {
                                $questionStats[$idx]['other_samples'][] = [
                                    'text' => trim($otherMatch[1]),
                                    'date' => $day,
                                ];
                            }
                        }
                    }
                } elseif ($type === 'rating') {
                    $num = (int) $val;
                    if ($num >= 1 && $num <= 5) {
                        $questionStats[$idx]['counts'][$num]++;
                        $overallRatingSum += $num;
                        $overallRatingCount++;
                    }
                } elseif ($type === 'text') {
                    if (count($questionStats[$idx]['text_samples']) < 25) {
                        $questionStats[$idx]['text_samples'][] = [
                            'text' => (string) $val,
                            'date' => $day,
                        ];
                    }
                }
            }
        }

        foreach ($questionStats as $idx => &$stat) {
            if ($stat['type'] === 'rating' && $stat['total_answers'] > 0) {
                $sum = 0;
                foreach ($stat['counts'] as $r => $cnt) {
                    $sum += ($r * $cnt);
                }
                $stat['avg_rating'] = round($sum / $stat['total_answers'], 1);
            }
        }
        unset($stat);

        return [
            'total_submissions'  => $totalSubmissions,
            'overall_avg_rating' => $overallRatingCount > 0 ? round($overallRatingSum / $overallRatingCount, 1) : null,
            'questions'          => $questionStats,
            'daily_trend'        => $dailyTrend,
        ];
    }

    public function responseDetail(int $id, int $responseId): array
    {
        $actor = $this->staff('guidance.responses.read');
        $survey = $this->record($id, $actor);
        $db = Database::connect();
        $row = $db->table('survey_responses r')
            ->join('university_users p', 'p.branch_id=r.branch_id AND p.id=r.person_id')
            ->where('r.branch_id', $actor['branch_id'])->where('r.survey_id', $id)->where('r.id', $responseId)
            ->select('r.*,p.first_name,p.last_name')->get()->getRowArray();
        if ($row === null) { throw new RuntimeException('Response not found.', 404); }
        $answers = $this->decryptResponse($row);
        $staffRemarks = $this->decryptStaffRemarks($row);
        $interviewerId = (int) ($row['interviewed_by_user_id'] ?? 0);
        $interviewerName = null;
        $interviewerTier = null;
        if ($interviewerId > 0) {
            $directory = (new GuidancePractitionerService(db: $db))->getPractitionerDirectory((int) $actor['branch_id']);
            $info = $directory[$interviewerId] ?? null;
            $interviewerName = $info['name'] ?? ('Staff #' . $interviewerId);
            $interviewerTier = $info['tier_label'] ?? null;
        }
        $this->audit('response_read', $id, $actor, $responseId);
        return [
            'survey' => $survey,
            'response' => array_intersect_key($row, array_flip(['id', 'person_id', 'first_name', 'last_name', 'submitted_at', 'interviewed_by_user_id', 'interviewed_at'])) + [
                'interviewer_name' => $interviewerName,
                'interviewer_tier' => $interviewerTier,
                'staff_remarks'    => $staffRemarks,
                'attachment'       => $this->attachmentMeta($row),
            ],
            'answers' => $answers,
        ];
    }

    /**
     * Resolve the signed-in respondent's own uploaded evidence attachment for a survey.
     *
     * @return array{full_path: string, mime: string, name: string, size_bytes: int}
     */
    public function portalAttachment(int $surveyId, ?SurveyEvidenceAttachmentService $attachmentService = null): array
    {
        $actor = EngagementAccess::actor();
        $this->person($actor);
        $survey = $this->record($surveyId, $actor);
        $this->eligible($survey, $actor);
        $db = Database::connect();
        if (!self::hasAttachmentColumns($db)) {
            throw new RuntimeException('Evidence attachment not found.', 404);
        }
        $row = $db->table('survey_responses')
            ->select('id, attachment_disk_path, attachment_original_name, attachment_mime, attachment_size_bytes')
            ->where([
                'branch_id' => $actor['branch_id'],
                'survey_id' => $surveyId,
                'person_id' => $actor['person_id'],
            ])
            ->get()
            ->getRowArray();
        if ($row === null || empty($row['attachment_disk_path'])) {
            throw new RuntimeException('Evidence attachment not found.', 404);
        }

        return $this->resolveAttachmentPayload($row, $attachmentService ?? new SurveyEvidenceAttachmentService());
    }

    /**
     * Resolve a respondent's evidence attachment for authorized Guidance staff and audit the read.
     *
     * @return array{full_path: string, mime: string, name: string, size_bytes: int}
     */
    public function staffAttachment(
        int $surveyId,
        int $responseId,
        ?SurveyEvidenceAttachmentService $attachmentService = null
    ): array {
        $actor = $this->staff('guidance.responses.read');
        $this->record($surveyId, $actor);
        $db = Database::connect();
        if (!self::hasAttachmentColumns($db)) {
            throw new RuntimeException('Evidence attachment not found.', 404);
        }
        $row = $db->table('survey_responses')
            ->select('id, attachment_disk_path, attachment_original_name, attachment_mime, attachment_size_bytes')
            ->where('branch_id', $actor['branch_id'])
            ->where('survey_id', $surveyId)
            ->where('id', $responseId)
            ->get()
            ->getRowArray();
        if ($row === null || empty($row['attachment_disk_path'])) {
            throw new RuntimeException('Evidence attachment not found.', 404);
        }
        $payload = $this->resolveAttachmentPayload($row, $attachmentService ?? new SurveyEvidenceAttachmentService());
        $this->audit('response_attachment_read', $surveyId, $actor, $responseId);

        return $payload;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{name: string, mime: string, size_bytes: int, is_image: bool}|null
     */
    private function attachmentMeta(array $row): ?array
    {
        $diskPath = trim((string) ($row['attachment_disk_path'] ?? ''));
        if ($diskPath === '') {
            return null;
        }
        $mime = strtolower(trim((string) ($row['attachment_mime'] ?? 'application/octet-stream')));
        $name = trim((string) ($row['attachment_original_name'] ?? 'survey_evidence'));

        return [
            'name'       => $name !== '' ? $name : 'survey_evidence',
            'mime'       => $mime !== '' ? $mime : 'application/octet-stream',
            'size_bytes' => max(0, (int) ($row['attachment_size_bytes'] ?? 0)),
            'is_image'   => SurveyEvidenceAttachmentService::isImageMime($mime),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{full_path: string, mime: string, name: string, size_bytes: int}
     */
    private function resolveAttachmentPayload(array $row, SurveyEvidenceAttachmentService $attachmentService): array
    {
        $fullPath = $attachmentService->resolvePath((string) ($row['attachment_disk_path'] ?? ''));
        if ($fullPath === null) {
            throw new RuntimeException('Evidence attachment file is unavailable.', 404);
        }
        $mime = strtolower(trim((string) ($row['attachment_mime'] ?? 'application/octet-stream')));
        if (!isset(SurveyEvidenceAttachmentService::ALLOWED_MIMES[$mime])) {
            $mime = 'application/octet-stream';
        }
        $name = str_replace(['"', "\r", "\n"], ['', '', ''], trim((string) ($row['attachment_original_name'] ?? 'survey_evidence')));
        if ($name === '') {
            $name = 'survey_evidence';
        }

        return [
            'full_path'  => $fullPath,
            'mime'       => $mime,
            'name'       => $name,
            'size_bytes' => max(0, (int) ($row['attachment_size_bytes'] ?? 0)),
        ];
    }

    public static function hasAttachmentColumns(?\CodeIgniter\Database\BaseConnection $db = null): bool
    {
        $db ??= Database::connect();
        if ($db->DBDriver === 'MySQLi') {
            return $db->query(
                'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
                [$db->prefixTable('survey_responses'), 'attachment_disk_path']
            )->getRowArray() !== null;
        }

        return \App\Services\Database\SchemaCapabilities::fieldExists($db, 'attachment_disk_path', 'survey_responses');
    }

    public static function hasInterviewColumns(\CodeIgniter\Database\BaseConnection $db): bool
    {
        if ($db->DBDriver === 'MySQLi') {
            return $db->query(
                'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
                [$db->prefixTable('survey_responses'), 'interviewed_by_user_id']
            )->getRowArray() !== null;
        }

        return \App\Services\Database\SchemaCapabilities::fieldExists($db, 'interviewed_by_user_id', 'survey_responses');
    }

    public static function hasExternalUrlColumn(?\CodeIgniter\Database\BaseConnection $db = null): bool
    {
        $db ??= Database::connect();
        if ($db->DBDriver === 'MySQLi') {
            return $db->query(
                'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
                [$db->prefixTable('surveys'), 'external_url']
            )->getRowArray() !== null;
        }

        return \App\Services\Database\SchemaCapabilities::fieldExists($db, 'external_url', 'surveys');
    }

    public static function hasRequireEvidenceColumn(?\CodeIgniter\Database\BaseConnection $db = null): bool
    {
        $db ??= Database::connect();
        return \App\Services\Database\SchemaCapabilities::fieldExists($db, 'require_evidence', 'surveys');
    }

    /**
     * Records staff-only "Interviewed by / date" attribution and encrypted staff remarks on an identified response.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function recordInterview(int $id, int $responseId, array $input): array
    {
        $actor = $this->staff('guidance.responses.read');
        $db = Database::connect();
        if (!self::hasInterviewColumns($db)) {
            throw new RuntimeException('Survey interview fields are not installed. Run migrations first.', 503);
        }

        $remarks = null;
        if (array_key_exists('staff_remarks', $input) && $input['staff_remarks'] !== null && trim((string) $input['staff_remarks']) !== '') {
            $remarks = $this->text($input['staff_remarks'], 2000);
        }

        $interviewDateRaw = trim((string) ($input['interview_date'] ?? ''));
        if ($interviewDateRaw === '') {
            $interviewedAtUtc = $this->now();
        } else {
            if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $interviewDateRaw)) {
                $interviewDateRaw .= 'T09:00';
            }
            $interviewedAtUtc = $this->date($interviewDateRaw) ?? $this->now();
        }

        return $this->transaction(function () use ($id, $responseId, $actor, $db, $remarks, $interviewedAtUtc): array {
            $this->record($id, $actor);
            $row = $db->table('survey_responses')
                ->where('branch_id', $actor['branch_id'])
                ->where('survey_id', $id)
                ->where('id', $responseId)
                ->get()
                ->getRowArray();
            if ($row === null) {
                throw new RuntimeException('Response not found.', 404);
            }

            $update = [
                'interviewed_by_user_id'    => (int) $actor['id'],
                'interviewed_at'            => $interviewedAtUtc,
                'staff_remarks_cipher'      => null,
                'staff_remarks_nonce'       => null,
                'staff_remarks_tag'         => null,
                'staff_remarks_key_version' => null,
            ];

            if ($remarks !== null) {
                [$version, $key] = $this->activeKey();
                $nonce = random_bytes(12);
                $tag = '';
                $cipher = openssl_encrypt(
                    $remarks,
                    'aes-256-gcm',
                    $key,
                    OPENSSL_RAW_DATA,
                    $nonce,
                    $tag,
                    $this->staffRemarksAad($row),
                    16
                );
                if ($cipher === false || $tag === '') {
                    throw new RuntimeException('Unable to encrypt staff interview remarks.', 503);
                }
                $update['staff_remarks_cipher']      = $cipher;
                $update['staff_remarks_nonce']       = $nonce;
                $update['staff_remarks_tag']         = $tag;
                $update['staff_remarks_key_version'] = $version;
            }

            $this->must($db->table('survey_responses')
                ->where('branch_id', $actor['branch_id'])
                ->where('survey_id', $id)
                ->where('id', $responseId)
                ->update($update));

            $this->audit('survey_interview_recorded', $id, $actor, $responseId);

            return [
                'response_id'    => $responseId,
                'interviewed_at' => $interviewedAtUtc,
            ];
        });
    }

    /** Explicit survey response CSV download (de-identified or identified), never part of operational reports. */
    public function exportResponses(int $id, array $input): array
    {
        $actor = ExportAccess::actor(true);
        $rawMode = is_string($input['export_mode'] ?? null) ? strtolower(trim($input['export_mode'])) : 'identified';
        if (!in_array($rawMode, ['deidentified', 'identified'], true)) {
            throw new RuntimeException('Choose either de-identified or identified CSV export mode.', 422);
        }
        $identified = $rawMode === 'identified';
        if ($identified && ($input['confirm_identified'] ?? null) !== '1') {
            throw new RuntimeException('Confirm that this download contains identified survey answers.', 422);
        }
        $range = ExportRange::fromInput($input, null);
        $survey = $this->hydrate($this->record($id, $actor));
        [$from, $until] = $range->bounds();

        $chunkSize = 500;
        $hasExplicitPart = array_key_exists('part', $input) && $input['part'] !== '' && $input['part'] !== null;
        $part = $hasExplicitPart ? $this->integer($input['part'], 1, 10000) : 1;

        $baseQuery = Database::connect()->table('survey_responses r')
            ->join('university_users p', 'p.branch_id=r.branch_id AND p.id=r.person_id')
            ->where('r.branch_id', $actor['branch_id'])->where('r.survey_id', $id)
            ->where('r.submitted_at >=', $from)->where('r.submitted_at <', $until);

        $matchingTotal = (int) (clone $baseQuery)->countAllResults();
        $totalParts = max(1, (int) ceil($matchingTotal / $chunkSize));
        if ($part > $totalParts) {
            throw new RuntimeException("Export batch {$part} exceeds the {$totalParts} available batch(es) for this date range.", 422);
        }

        $offset = ($part - 1) * $chunkSize;
        $fetchBuilder = (clone $baseQuery)
            ->select('r.id,r.branch_id,r.survey_id,r.person_id,r.submitted_at,r.payload_cipher,r.payload_nonce,r.payload_tag,r.payload_key_version,p.first_name,p.last_name')
            ->orderBy('r.id', 'ASC');
        if ($offset > 0) {
            $fetchBuilder->offset($offset);
        }
        $rows = $fetchBuilder->limit(501)->get()->getResultArray();
        if ($hasExplicitPart && count($rows) > $chunkSize) {
            $rows = array_slice($rows, 0, $chunkSize);
        }

        $csv = $this->responseCsv($survey, $rows, $totalParts, $identified, $offset);
        $this->audit('responses_exported', $id, $actor, null,
            $range->metadata() + ['row_count' => count($rows), 'matching_total' => $matchingTotal, 'part' => $part, 'total_parts' => $totalParts, 'format' => 'csv', 'identified' => $identified]);
        $modeSlug = $identified ? 'identified' : 'deidentified';
        $partSuffix = $totalParts > 1 ? "_part{$part}of{$totalParts}" : '';
        return ['csv' => $csv, 'filename' => 'survey_' . $id . '_' . $modeSlug . '_' . $range->start->format('Y-m-d') . '_' . $range->end->format('Y-m-d') . $partSuffix . '.csv'];
    }

    private function decryptResponse(array $row): array
    {
        $plaintext = openssl_decrypt($row['payload_cipher'], 'aes-256-gcm', $this->key((int) $row['payload_key_version']),
            OPENSSL_RAW_DATA, $row['payload_nonce'], $row['payload_tag'], $this->aad($row));
        if ($plaintext === false) { throw new RuntimeException('Survey response could not be authenticated.', 503); }
        $answers = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($answers)) { throw new RuntimeException('Invalid survey response.', 503); }
        return $answers;
    }

    private function responseCsv(array $survey, array $rows, int $totalParts = 1, bool $identified = true, int $offset = 0): string
    {
        if (count($rows) > 500) {
            throw new RuntimeException("Export exceeds 500 responses ({$totalParts} batches needed). Choose an export batch or narrow the date range; no rows were exported.", 422);
        }
        // Published survey copies are immutable; do not consult live/archived question-bank revisions.
        $questions = $survey['questions'];
        $externalUrl = $survey['external_url'] ?? null;
        if (!empty($externalUrl) && $questions === []) {
            $header = $identified
                ? ['response_id', 'first_name', 'last_name', 'submitted_at_manila', 'delivery_mode', 'external_url', 'completion_status']
                : ['entry_number', 'submitted_at_manila', 'delivery_mode', 'external_url', 'completion_status'];
            $csvRows = (function () use ($header, $rows, $externalUrl, $identified, $offset): iterable {
                yield $header;
                foreach ($rows as $idx => $row) {
                    $this->decryptResponse($row);
                    $manilaAt = (new DateTimeImmutable($row['submitted_at'], new DateTimeZone('UTC')))
                        ->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d H:i:s');
                    yield $identified
                        ? [$row['id'], $row['first_name'], $row['last_name'], $manilaAt, 'External Link', (string) $externalUrl, 'Completed via external form']
                        : [$offset + $idx + 1, $manilaAt, 'External Link', (string) $externalUrl, 'Completed via external form'];
                }
            })();
            return ExportCsv::encode($csvRows);
        }
        $header = $identified
            ? ['response_id', 'first_name', 'last_name', 'submitted_at_manila']
            : ['entry_number', 'submitted_at_manila'];
        foreach ($questions as $index => $question) { $header[] = 'Q' . ($index + 1) . ': ' . $question['label']; }
        $csvRows = (function () use ($header, $rows, $questions, $identified, $offset): iterable {
            yield $header;
            foreach ($rows as $idx => $row) {
                $answers = $this->decryptResponse($row);
                if (!array_is_list($answers) || count($answers) !== count($questions)) {
                    throw new RuntimeException('Survey response does not match its retained instrument.', 503);
                }
                $manilaAt = (new DateTimeImmutable($row['submitted_at'], new DateTimeZone('UTC')))
                    ->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d H:i:s');
                $cells = $identified
                    ? [$row['id'], $row['first_name'], $row['last_name'], $manilaAt]
                    : [$offset + $idx + 1, $manilaAt];
                foreach ($questions as $index => $question) {
                    if (!is_array($answers[$index]) || !array_key_exists('value', $answers[$index])) {
                        throw new RuntimeException('Invalid retained survey answer.', 503);
                    }
                    $value = $answers[$index]['value'];
                    $cells[] = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : $value;
                }
                yield $cells;
            }
        })();
        return ExportCsv::encode($csvRows);
    }

    private function record(int $id, array $actor, bool $lock = false): array
    {
        $db = Database::connect();
        $table = $db->protectIdentifiers($db->prefixTable('surveys'));
        $deletedClause = \App\Services\Database\SchemaCapabilities::fieldExists($db, 'deleted_at', 'surveys') ? ' AND deleted_at IS NULL' : '';
        $row = $db->query("SELECT * FROM {$table} WHERE branch_id=? AND id=?{$deletedClause}" . ($lock && $db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : ''),
            [$actor['branch_id'], $id])->getRowArray();
        if ($row === null) { throw new RuntimeException('Survey not found.', 404); }
        return $row;
    }

    private function hydrate(array $row): array
    {
        $row['questions'] = json_decode($row['questions_json'], true, 512, JSON_THROW_ON_ERROR);
        $row['external_url'] = $row['external_url'] ?? null;
        $row['require_evidence'] = !empty($row['require_evidence']);
        return $row;
    }

    private function eligible(array $row, array $actor): void
    {
        $now = $this->now();
        if ($row['status'] !== 'published' || !EngagementAudience::eligible($actor, $row['audience'], $row)
            || ($row['starts_at'] !== null && $row['starts_at'] > $now)
            || ($row['ends_at'] !== null && $row['ends_at'] <= $now)) {
            throw new RuntimeException('Survey not available.', 404);
        }
    }

    private function person(array $actor): void
    {
        if (empty($actor['person_id'])) { throw new RuntimeException('An identified person profile is required.', 403); }
    }

    private function validate(array $input, array $existing = []): array
    {
        $this->shape($input, ['title', 'description', 'audience', 'target_year_levels', 'target_student_categories', 'starts_at', 'ends_at', 'survey_mode', 'external_url', 'require_evidence', 'questions']);
        $audience = EngagementAudience::validate($input['audience'] ?? null);
        $target = EngagementAudience::targeting($input, $audience);
        $start = $this->date($input['starts_at'] ?? null);
        $end = $this->date($input['ends_at'] ?? null);
        if ($start !== null && $end !== null && $end <= $start) {
            throw new RuntimeException('End time must be after start time.', 422);
        }
        $rawMode = $input['survey_mode'] ?? null;
        if ($rawMode !== null && !in_array($rawMode, ['internal', 'external'], true)) {
            throw new RuntimeException('Invalid survey delivery mode.', 422);
        }
        $hasExternalCol = self::hasExternalUrlColumn();
        $hasRequireEvidenceCol = self::hasRequireEvidenceColumn();
        $rawUrl = $input['external_url'] ?? null;
        $isExternal = $rawMode === 'external'
            || ($rawMode === null && is_string($rawUrl) && trim($rawUrl) !== '');

        $fields = [
            'title' => $this->text($input['title'] ?? null, 200),
            'description' => $this->text($input['description'] ?? '', 2000, true),
            'audience' => $audience,
            'starts_at' => $start,
            'ends_at' => $end,
        ];

        if ($isExternal) {
            if (!$hasExternalCol) {
                throw new RuntimeException('External survey links are not installed. Run migrations first.', 503);
            }
            $fields['external_url'] = $this->normalizeExternalUrl($rawUrl, true);
            $fields['questions_json'] = json_encode([], JSON_THROW_ON_ERROR);
            if ($hasRequireEvidenceCol) {
                $fields['require_evidence'] = in_array($input['require_evidence'] ?? null, ['1', 1, true, 'true', 'on'], true) ? 1 : 0;
            }
        } else {
            $questions = $this->questions($input['questions'] ?? null);
            if (array_filter($questions, static fn (array $question): bool => isset($question['bank_id'])) !== []) {
                $questions = (new QuestionBankService())->verifyCopies($questions, $existing);
            }
            $fields['questions_json'] = json_encode($questions, JSON_THROW_ON_ERROR);
            if ($hasExternalCol) {
                $fields['external_url'] = null;
            }
            if ($hasRequireEvidenceCol) {
                $fields['require_evidence'] = 0;
            }
        }

        return $fields + $target;
    }

    private function normalizeExternalUrl(mixed $value, bool $required = false): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($required) {
                throw new RuntimeException('Enter a valid Google Form or external survey URL starting with https:// or http://.', 422);
            }
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new RuntimeException('Expected valid external survey URL.', 422);
        }
        $url = trim($value);
        if (mb_strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new RuntimeException('Enter a valid Google Form or external survey URL starting with https:// or http://.', 422);
        }
        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])
            || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Enter a valid Google Form or external survey URL starting with https:// or http://.', 422);
        }
        return $url;
    }

    private function questions(mixed $questions): array
    {
        if (!is_array($questions) || !array_is_list($questions) || count($questions) < 1 || count($questions) > 20) {
            throw new RuntimeException('Provide between 1 and 20 questions.', 422);
        }
        return array_map(static fn ($question): array => SurveyQuestion::normalize($question), $questions);
    }

    /** Answers are a keyed map of zero-based question index to scalar/list value. */
    private function answers(array $questions, mixed $answers, mixed $otherAnswers = []): array
    {
        if (!is_array($answers) || !is_array($otherAnswers) || count($answers) > count($questions) || count($otherAnswers) > count($questions)) {
            throw new RuntimeException('Invalid answers.', 422);
        }
        foreach (array_keys($answers) as $index) {
            if (!is_int($index) || !array_key_exists($index, $questions)) { throw new RuntimeException('Unknown question in answers.', 422); }
        }
        foreach (array_keys($otherAnswers) as $index) {
            if (!is_int($index) || !array_key_exists($index, $questions)) { throw new RuntimeException('Unknown question in answers.', 422); }
        }
        $out = [];
        foreach ($questions as $index => $question) {
            $value = $answers[$index] ?? null;
            $otherText = $otherAnswers[$index] ?? null;
            if ($value === null || $value === '' || $value === []) {
                if ($question['required']) { throw new RuntimeException('Please answer all required questions.', 422); }
                $out[] = ['question' => $question['label'], 'type' => $question['type'], 'value' => null];
                continue;
            }
            if ($question['type'] === 'text') { $value = $this->text($value, 2000); }
            elseif ($question['type'] === 'rating') { $value = $this->integer($value, 1, 5); }
            elseif ($question['type'] === 'single') {
                $value = $this->resolveChoiceAnswer($question, $value, $otherText);
            } else {
                if (!is_array($value) || !array_is_list($value) || count($value) > 11) { throw new RuntimeException('Invalid multiple choice answer.', 422); }
                $tokens = array_map(static fn ($v) => is_string($v) || is_int($v) ? (string) $v : '', $value);
                if (in_array('', $tokens, true) || count(array_unique($tokens)) !== count($tokens)) {
                    throw new RuntimeException('Duplicate choices are not allowed.', 422);
                }
                $value = array_map(fn ($v) => $this->resolveChoiceAnswer($question, $v, $otherText), $value);
            }
            $out[] = ['question' => $question['label'], 'type' => $question['type'], 'value' => $value];
        }
        return $out;
    }

    private function resolveChoiceAnswer(array $question, mixed $rawChoice, mixed $rawOtherText): string
    {
        $allowExplicitOther = !empty($question['allow_other']);
        $otherOptionIndex = SurveyQuestion::otherOptionIndex($question);

        if ($rawChoice === '__other__') {
            if (!$allowExplicitOther) {
                throw new RuntimeException('Invalid choice answer.', 422);
            }
            return 'Other: ' . $this->requireOtherText($rawOtherText);
        }

        $choiceIndex = $this->integer($rawChoice, 0, count($question['options']) - 1);
        if ($otherOptionIndex !== null && $choiceIndex === $otherOptionIndex) {
            return 'Other: ' . $this->requireOtherText($rawOtherText);
        }

        return $question['options'][$choiceIndex];
    }

    private function requireOtherText(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || trim($value) === '') {
            throw new RuntimeException('Please specify your "Other" answer.', 422);
        }
        return $this->text($value, 500);
    }

    private function integer(mixed $value, int $min, int $max): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A(?:0|[1-9][0-9]*)\z/D', (string) $value)
            || filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < $min || (int) $value > $max) {
            throw new RuntimeException('Invalid numeric answer or page.', 422);
        }
        return (int) $value;
    }

    private function text(mixed $value, int $max, bool $empty = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) { throw new RuntimeException('Expected valid text.', 422); }
        $value = trim($value);
        if ((!$empty && $value === '') || mb_strlen($value) > $max) { throw new RuntimeException('Text is empty or too long.', 422); }
        return $value;
    }

    private function shape(array $input, array $keys): void
    {
        if (array_diff(array_keys($input), $keys) !== []) { throw new RuntimeException('Unexpected survey fields.', 422); }
    }

    /** Form times are explicit Manila wall times, stored as UTC instants. */
    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') { return null; }
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/D', $value)) {
            throw new RuntimeException('Use a valid date and time (Asia/Manila).', 422);
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone('Asia/Manila'));
        if ($date === false || $date->format('Y-m-d\TH:i') !== $value || (int) $date->format('Y') < 1970) {
            throw new RuntimeException('Invalid survey date.', 422);
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function page(BaseBuilder $builder, array $query, string $order): array
    {
        $page = $this->integer($query['page'] ?? 1, 1, 1000000);
        $perPage = $this->integer($query['per_page'] ?? 25, 1, 100);
        if (!in_array($perPage, [25, 50, 100], true)) { throw new RuntimeException('Invalid page size.', 422); }
        $total = (clone $builder)->countAllResults();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        return ['items' => $builder->orderBy($order, 'DESC')->limit($perPage, ($page - 1) * $perPage)->get()->getResultArray(),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'filtered' => $total, 'pages' => $pages]];
    }

    /** SURVEY_KEY is 64 hex characters. Rotation uses SURVEY_KEY_VERSION=N and SURVEY_KEY_VN; retain old keys. */
    private function activeKey(): array
    {
        try { $version = $this->integer(env('SURVEY_KEY_VERSION', '1'), 1, 65535); }
        catch (RuntimeException $e) { throw new RuntimeException('Survey key version is not configured correctly.', 503); }
        return [$version, $this->key($version)];
    }

    private function key(int $version): string
    {
        $hex = env($version === 1 ? 'SURVEY_KEY' : 'SURVEY_KEY_V' . $version);
        if (!is_string($hex) || !preg_match('/\A[a-fA-F0-9]{64}\z/D', $hex)) {
            throw new RuntimeException('Survey encryption is not configured. Contact the administrator.', 503);
        }
        return hex2bin($hex);
    }

    private function aad(array $row): string
    {
        return 'humus:survey:v1:' . (int) $row['branch_id'] . ':' . (int) $row['survey_id'] . ':' . (int) $row['person_id'];
    }

    private function staffRemarksAad(array $row): string
    {
        return $this->aad($row) . ':staff_remarks:' . (int) $row['id'];
    }

    private function decryptStaffRemarks(array $row): ?string
    {
        if (empty($row['staff_remarks_cipher']) || empty($row['staff_remarks_nonce']) || empty($row['staff_remarks_tag']) || empty($row['staff_remarks_key_version'])) {
            return null;
        }
        $plaintext = openssl_decrypt(
            $row['staff_remarks_cipher'],
            'aes-256-gcm',
            $this->key((int) $row['staff_remarks_key_version']),
            OPENSSL_RAW_DATA,
            $row['staff_remarks_nonce'],
            $row['staff_remarks_tag'],
            $this->staffRemarksAad($row)
        );
        if ($plaintext === false) {
            throw new RuntimeException('Staff interview remarks could not be authenticated.', 503);
        }
        return $plaintext;
    }

    private function audit(string $action, int $id, array $actor, ?int $response = null, array $metadata = []): void
    {
        (new AuditService())->log('guidance.survey.' . $action, 'surveys', (string) $id, $action,
            $response === null ? $metadata : ['response_id' => $response], (int) $actor['id'], $actor['role']);
    }

    private function transaction(callable $callback, ?NotificationInvalidation $invalidation = null, ?PushPublisher $push = null): mixed
    {
        $db = Database::connect();
        if ($db->transDepth !== 0) { throw new RuntimeException('Survey operations require an independent transaction.', 409); }
        $actor = EngagementAccess::actor();
        $db->resetTransStatus();
        if (($db->DBDriver === 'MySQLi' && !$db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')) || !$db->transBegin()) {
            throw new RuntimeException('Survey transaction could not begin.', 503);
        }
        $notifications = [];
        try {
            // Keep the tenant-first lock order shared by all audit writers, including BMG.
            (new AuditService(null, $db))->lockTenant((int) $actor['branch_id']);
            $result = $callback($notifications);
            if (!$db->transStatus() || !$db->transCommit()) { throw new RuntimeException('Unable to save survey.', 503); }
        } catch (Throwable $e) {
            try { $db->transRollback(); }
            finally { $db->resetTransStatus(); }
            throw $e;
        }
        // IDs are local to this successful outer commit, never retained for a later operation.
        try {
            if ($notifications !== []) {
                $invalidation ??= new NotificationInvalidation($db);
                foreach ($notifications as $tenant => $ids) $invalidation->publishCommitted((int) $tenant, $ids);
            }
        } catch (Throwable $error) {
            // Optional realtime setup cannot fail or roll back a committed write.
            \App\Services\Logging\SafeExceptionLogger::log($error, 'survey.submit.realtime_invalidation', [
                'tenant_count' => count($notifications),
            ], 'warning');
        }
        // Push is independently best effort, even if realtime setup or publication failed.
        try {
            if ($notifications !== []) {
                $push ??= new PushPublisher($db);
                foreach ($notifications as $tenant => $ids) $push->publishCommitted((int) $tenant, $ids);
            }
        } catch (Throwable $error) {
            // A missed push cannot fail or roll back the committed survey and inbox rows.
            \App\Services\Logging\SafeExceptionLogger::log($error, 'survey.submit.push', [
                'tenant_count' => count($notifications),
            ], 'warning');
        }
        return $result;
    }

    /** Check under the record lock, even for no-ops: old approval cannot approve a newer revision. */
    private function transitionVersion(array $row, mixed $version): void
    {
        if ((!is_string($version) && !is_int($version)) || !preg_match('/\A[1-9][0-9]*\z/D', (string) $version)
            || (string) $row['version'] !== (string) $version) {
            throw new RuntimeException('Survey changed. Reload before changing its state.', 409);
        }
    }

    private function must(bool $success): void
    {
        if (!$success) { throw new RuntimeException('Unable to save survey.', 503); }
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
