<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database\SchemaCapabilities;

/**
 * Facade over guidance appointments consolidated onto `appointments` (`unit = 'guidance'`).
 */
final class GuidanceAppointmentModel extends BranchModel
{
    protected $table = 'appointments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;

    protected $allowedFields = [
        'branch_id',
        'unit',
        'unit_id',
        'episode_id',
        'person_id',
        'provider_user_id',
        'counselor_user_id',
        'staff_assignment_id',
        'appointment_number',
        'starts_at',
        'ends_at',
        'local_date',
        'scheduled_date',
        'scheduled_time',
        'purpose',
        'purpose_other',
        'status',
        'type',
        'reason',
        'form_instance_id',
        'queue_ticket_id',
        'notes_cipher',
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    protected $afterFind = ['hydrateAppointmentAliases'];

    /** @return string */
    public static function mapPurposeToEnum(?string $purpose): string
    {
        return match ($purpose) {
            'routine_interview', 'counseling', 'follow_up', 'intake', 'inquiry', 'others' => $purpose,
            'personal_social', 'academic', 'career',
            'personal_counseling', 'career_counseling', 'academic_counseling' => 'counseling',
            'consultation', 'testing_interpretation' => 'inquiry',
            default => 'others',
        };
    }

    public function scoped(?int $branchId = null): static
    {
        parent::scoped($branchId);
        if (SchemaCapabilities::fieldExists($this->db, 'unit', $this->table)) {
            $this->where($this->table . '.unit', 'guidance');
        }

        return $this;
    }

    public function where($key, $value = null, ?bool $escape = null)
    {
        $mapKey = function (string $col): string {
            return match ($col) {
                'counselor_user_id' => 'provider_user_id',
                $this->table . '.counselor_user_id' => $this->table . '.provider_user_id',
                'scheduled_date' => 'local_date',
                $this->table . '.scheduled_date' => $this->table . '.local_date',
                default => $col,
            };
        };
        if (is_string($key)) {
            $key = $mapKey($key);
        } elseif (is_array($key)) {
            $mapped = [];
            foreach ($key as $k => $v) {
                $mapped[is_string($k) ? $mapKey($k) : $k] = $v;
            }
            $key = $mapped;
        }

        return parent::where($key, $value, $escape);
    }

    public function insert($row = null, bool $returnID = true)
    {
        if (is_array($row)) {
            $row = $this->mapWriteFields($row, true);
        }

        return parent::insert($row, $returnID);
    }

    public function update($id = null, $row = null): bool
    {
        if (is_array($row)) {
            $row = $this->mapWriteFields($row, false);
        }

        return parent::update($id, $row);
    }

    /**
     * Find appointment by unique appointment number.
     *
     * @param string $appointmentNumber
     * @param int|null $tenantId
     * @return array<string, mixed>|null
     */
    public function findByAppointmentNumber(string $appointmentNumber, ?int $tenantId = null): ?array
    {
        return $this->scoped($tenantId)
            ->where('appointment_number', $appointmentNumber)
            ->first();
    }

    /**
     * Get appointments for an episode.
     *
     * @param int $episodeId
     * @param int|null $tenantId
     * @return array<int, array<string, mixed>>
     */
    public function getByEpisodeId(int $episodeId, ?int $tenantId = null): array
    {
        return $this->scoped($tenantId)
            ->where('episode_id', $episodeId)
            ->orderBy('local_date', 'DESC')
            ->orderBy('starts_at', 'DESC')
            ->findAll();
    }

    /**
     * Get appointments for a student/person.
     *
     * @param int $personId
     * @param int|null $tenantId
     * @return array<int, array<string, mixed>>
     */
    public function getByPersonId(int $personId, ?int $tenantId = null): array
    {
        return $this->scoped($tenantId)
            ->where('person_id', $personId)
            ->orderBy('local_date', 'DESC')
            ->orderBy('starts_at', 'DESC')
            ->findAll();
    }

    /**
     * Get appointments for a counselor.
     *
     * @param int $counselorUserId
     * @param string|null $date
     * @param int|null $tenantId
     * @return array<int, array<string, mixed>>
     */
    public function getByCounselor(int $counselorUserId, ?string $date = null, ?int $tenantId = null): array
    {
        $builder = $this->scoped($tenantId)
            ->where('provider_user_id', $counselorUserId);

        if ($date !== null) {
            $builder->where('local_date', $date);
        }

        return $builder->orderBy('local_date', 'ASC')
            ->orderBy('starts_at', 'ASC')
            ->findAll();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function mapWriteFields(array $row, bool $isInsert): array
    {
        if ($isInsert) {
            $row['unit'] ??= 'guidance';
            $row['type'] ??= 'routine';
        }

        if (array_key_exists('counselor_user_id', $row)) {
            $row['provider_user_id'] ??= $row['counselor_user_id'];
            unset($row['counselor_user_id']);
        }

        $date = isset($row['scheduled_date']) ? trim((string) $row['scheduled_date']) : null;
        $time = isset($row['scheduled_time']) ? trim((string) $row['scheduled_time']) : null;
        if ($date !== null && $date !== '') {
            $row['local_date'] ??= $date;
        }
        unset($row['scheduled_date'], $row['scheduled_time']);

        if ($date !== null && $date !== '' && ! isset($row['starts_at'])) {
            $padded = $time !== null && $time !== '' ? $time : '09:00:00';
            if (strlen($padded) <= 5) {
                $padded .= ':00';
            }
            $startsAt = $date . ' ' . $padded;
            $row['starts_at'] = $startsAt;
            if (! isset($row['ends_at'])) {
                $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $startsAt) ?: new \DateTimeImmutable($startsAt);
                $row['ends_at'] = $dt->modify('+30 minutes')->format('Y-m-d H:i:s');
            }
        }

        if (array_key_exists('purpose', $row) && $row['purpose'] !== null && $row['purpose'] !== '') {
            $row['purpose'] = self::mapPurposeToEnum((string) $row['purpose']);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hydrateAppointmentAliases(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }

        $hydrate = static function (array $row): array {
            if (! array_key_exists('counselor_user_id', $row) && array_key_exists('provider_user_id', $row)) {
                $row['counselor_user_id'] = $row['provider_user_id'];
            }
            if (! array_key_exists('scheduled_date', $row) && array_key_exists('local_date', $row)) {
                $row['scheduled_date'] = $row['local_date'];
            }
            if (! array_key_exists('scheduled_time', $row) && isset($row['starts_at']) && is_string($row['starts_at']) && strlen($row['starts_at']) >= 19) {
                $row['scheduled_time'] = substr($row['starts_at'], 11, 8);
            }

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
}
