<?php

declare(strict_types=1);

namespace App\Models;

final class GuidanceSafetyEscalationModel extends BranchModel
{
    protected $table = 'guidance_safety_assessments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'branch_id',
        'escalated_by_user_id',
        'escalation_channel',
        'escalation_recipient',
        'escalation_summary_notes',
        'escalation_acknowledged_at',
        'escalation_acknowledged_by',
        'escalated_at',
        'escalations_json',
        // Legacy aliases remapped in beforeUpdate
        'recipient_agency_or_person',
        'summary_notes',
        'acknowledged_at',
        'acknowledged_by',
        'occurred_at',
    ];

    protected $useTimestamps = false;

    public const ENCRYPTED_COLUMNS = ['escalation_summary_notes'];

    protected $beforeUpdate = ['applyBranchScope', 'mapEscalationUpdateFields', 'encryptFields'];
    protected $afterFind    = ['hydrateEscalationAliases', 'decryptFields'];

    protected function encryptFields(array $eventData): array
    {
        if (! isset($eventData['data']) || ! is_array($eventData['data']) || empty($eventData['data']['escalation_summary_notes'])) {
            return $eventData;
        }
        $data = $eventData['data'];
        $tenantId = isset($data['branch_id']) ? (int) $data['branch_id'] : \App\Services\CurrentBranch::id();
        $personId = null;
        if (! empty($eventData['id'])) {
            $rowId = is_array($eventData['id']) ? (int) ($eventData['id'][0] ?? 0) : (int) $eventData['id'];
            if ($rowId > 0) {
                $existing = $this->db->table($this->table)->select('person_id')
                    ->where('branch_id', $tenantId)->where('id', $rowId)->get()->getRowArray();
                $personId = isset($existing['person_id']) && (int) $existing['person_id'] > 0 ? (int) $existing['person_id'] : null;
            }
        }
        $data['branch_id'] = $tenantId;
        if ($personId !== null) {
            $data['person_id'] = $personId;
        }
        $encrypted = \App\Services\Crypto\EncryptionService::encryptRowFields(
            $data,
            'guidance_safety_assessments',
            self::ENCRYPTED_COLUMNS,
            'person_id',
            $tenantId
        );
        $eventData['data']['escalation_summary_notes'] = $encrypted['escalation_summary_notes'];

        return $eventData;
    }

    protected function decryptFields(array $eventData): array
    {
        if (empty($eventData['data']) || ! is_array($eventData['data'])) {
            return $eventData;
        }
        if (! empty($eventData['singleton'])) {
            $eventData['data'] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                $eventData['data'],
                'guidance_safety_assessments',
                self::ENCRYPTED_COLUMNS,
                'person_id'
            );
        } else {
            foreach ($eventData['data'] as $idx => $row) {
                if (is_array($row)) {
                    $eventData['data'][$idx] = \App\Services\Crypto\EncryptionService::decryptRowFields(
                        $row,
                        'guidance_safety_assessments',
                        self::ENCRYPTED_COLUMNS,
                        'person_id'
                    );
                }
            }
        }

        return $eventData;
    }

    /**
     * Persist an escalation onto its parent guidance_safety_assessments row (and append to escalations_json).
     *
     * @param array<string, mixed>|object|null $row
     * @return bool|int|string
     */
    public function insert($row = null, bool $returnID = true)
    {
        if (! is_array($row)) {
            return parent::insert($row, $returnID);
        }

        $assessmentId = (int) ($row['safety_assessment_id'] ?? 0);
        if ($assessmentId <= 0) {
            return false;
        }

        $branchId = (int) ($row['branch_id'] ?? \App\Services\CurrentBranch::id());
        $existing = $this->db->table($this->table)
            ->select('id, person_id, escalations_json')
            ->where('id', $assessmentId)
            ->where('branch_id', $branchId)
            ->get()->getRowArray();

        $personId = isset($existing['person_id']) && (int) $existing['person_id'] > 0 ? (int) $existing['person_id'] : null;
        $rawNotes = $row['summary_notes'] ?? $row['escalation_summary_notes'] ?? null;
        if (is_string($rawNotes) && $rawNotes !== '') {
            $rawNotes = (new \App\Services\Crypto\EncryptionService())->encryptNullableField(
                $rawNotes,
                $branchId,
                'guidance_safety_assessments',
                'escalation_summary_notes',
                $personId
            );
        }

        $entries = [];
        if (is_array($existing) && ! empty($existing['escalations_json'])) {
            $decoded = json_decode((string) $existing['escalations_json'], true);
            if (is_array($decoded)) {
                $entries = $decoded;
            }
        }

        $occurredAt = $row['occurred_at'] ?? $row['escalated_at'] ?? date('Y-m-d H:i:s');
        $entry = [
            'id'                         => $assessmentId,
            'safety_assessment_id'       => $assessmentId,
            'escalated_by_user_id'       => isset($row['escalated_by_user_id']) ? (int) $row['escalated_by_user_id'] : null,
            'escalation_channel'         => $row['escalation_channel'] ?? null,
            'recipient_agency_or_person' => $row['recipient_agency_or_person'] ?? $row['escalation_recipient'] ?? null,
            'summary_notes'              => $rawNotes,
            'acknowledged_at'            => $row['acknowledged_at'] ?? $row['escalation_acknowledged_at'] ?? null,
            'acknowledged_by'            => $row['acknowledged_by'] ?? $row['escalation_acknowledged_by'] ?? null,
            'occurred_at'                => $occurredAt,
        ];
        $entries[] = $entry;

        $ok = $this->db->table($this->table)
            ->where('id', $assessmentId)
            ->where('branch_id', $branchId)
            ->update([
                'escalated_by_user_id'       => $entry['escalated_by_user_id'],
                'escalation_channel'         => $entry['escalation_channel'],
                'escalation_recipient'       => $entry['recipient_agency_or_person'],
                'escalation_summary_notes'   => $entry['summary_notes'],
                'escalation_acknowledged_at' => $entry['acknowledged_at'],
                'escalation_acknowledged_by' => $entry['acknowledged_by'],
                'escalated_at'               => $occurredAt,
                'escalations_json'           => json_encode($entries, JSON_UNESCAPED_SLASHES),
            ]);

        if (! $ok) {
            return false;
        }

        return $returnID ? $assessmentId : true;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function mapEscalationUpdateFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $map = [
            'recipient_agency_or_person' => 'escalation_recipient',
            'summary_notes'              => 'escalation_summary_notes',
            'acknowledged_at'            => 'escalation_acknowledged_at',
            'acknowledged_by'            => 'escalation_acknowledged_by',
            'occurred_at'                => 'escalated_at',
        ];
        foreach ($map as $legacy => $canonical) {
            if (array_key_exists($legacy, $data['data'])) {
                $data['data'][$canonical] ??= $data['data'][$legacy];
                unset($data['data'][$legacy]);
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateEscalationAliases(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        $hydrate = static function (array $row): array {
            $row['safety_assessment_id'] ??= $row['id'] ?? null;
            $row['recipient_agency_or_person'] ??= $row['escalation_recipient'] ?? null;
            $row['summary_notes'] ??= $row['escalation_summary_notes'] ?? null;
            $row['acknowledged_at'] ??= $row['escalation_acknowledged_at'] ?? null;
            $row['acknowledged_by'] ??= $row['escalation_acknowledged_by'] ?? null;
            $row['occurred_at'] ??= $row['escalated_at'] ?? null;

            return $row;
        };
        if ($data['singleton'] ?? false) {
            $data['data'] = $hydrate($data['data']);
        } else {
            foreach ($data['data'] as $idx => $row) {
                if (is_array($row)) {
                    $data['data'][$idx] = $hydrate($row);
                }
            }
        }

        return $data;
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (\App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'escalated_at', $this->table)) {
            $this->where($this->table . '.escalated_at IS NOT NULL', null, false);
        }

        return $this;
    }

    /**
     * Get escalations by safety assessment id.
     *
     * @param int $safetyAssessmentId
     * @param int|null $tenantId
     * @return array<int, array<string, mixed>>
     */
    public function getByAssessmentId(int $safetyAssessmentId, ?int $tenantId = null): array
    {
        return $this->scoped($tenantId)
            ->where('id', $safetyAssessmentId)
            ->orderBy('escalated_at', 'ASC')
            ->findAll();
    }
}
