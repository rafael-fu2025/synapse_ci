<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\ClinicVitalsModel;
use App\Services\Clinic\EncounterService;
use App\Services\CurrentBranch;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseResult;
use CodeIgniter\Test\CIUnitTestCase;

final class ClinicEncounterVitalsAndHealthSyncTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        CurrentBranch::reset();
        parent::tearDown();
    }

    private function serviceFixture(): object
    {
        CurrentBranch::set(7);
        $state = (object) [
            'depth' => 0,
            'rows' => [
                'patient_charts' => [
                    'id' => 42,
                    'branch_id' => 7,
                    'person_id' => 88,
                    'status' => 'in_progress',
                    'weight_kg' => 65.0,
                    'height_cm' => 176.0,
                    'bmi' => 20.98,
                ],
                'university_users' => [
                    'id' => 88,
                    'branch_id' => 7,
                    'blood_type' => null,
                    'allergies' => null,
                ],
            ],
        ];

        $db = $this->createMock(BaseConnection::class);
        $db->method('__get')->willReturnCallback(static fn ($name) => match ($name) {
            'transDepth' => $state->depth,
            'DBDriver' => 'MySQLi',
            'dateFormat' => ['datetime' => 'Y-m-d H:i:s', 'date' => 'Y-m-d'],
            default => null,
        });
        $db->method('prefixTable')->willReturnArgument(0);
        $db->method('protectIdentifiers')->willReturnArgument(0);
        $db->method('transBegin')->willReturnCallback(static function () use ($state): bool {
            ++$state->depth;
            return true;
        });
        $db->method('transStatus')->willReturn(true);
        $db->method('transCommit')->willReturnCallback(static function () use ($state): bool {
            --$state->depth;
            return true;
        });
        $db->method('transRollback')->willReturnCallback(static function () use ($state): bool {
            $state->depth = 0;
            return true;
        });
        $db->method('resetTransStatus')->willReturnSelf();
        $db->method('error')->willReturn(['code' => 0]);

        $lock = $this->createMock(BaseResult::class);
        $lock->method('getRowArray')->willReturnCallback(static fn () => $state->rows['patient_charts']);
        $db->method('query')->willReturnCallback(static fn ($sql) => str_starts_with($sql, 'SET TRANSACTION') ? true : $lock);

        $builders = [];
        foreach (array_keys($state->rows) as $table) {
            $builder = $this->createMock(BaseBuilder::class);
            foreach (['where', 'whereIn', 'limit', 'select', 'join', 'orderBy', 'groupStart', 'groupEnd', 'orWhere'] as $method) {
                $builder->method($method)->willReturnSelf();
            }
            $builder->method('getCompiledQBWhere')->willReturn(['fixture constraint']);
            $pending = (object) ['data' => []];
            $builder->method('set')->willReturnCallback(static function ($data, $value = null) use ($pending, $builder) {
                $pending->data = array_replace($pending->data, is_array($data) ? $data : [$data => $value]);
                return $builder;
            });
            $write = static function ($data = null) use ($state, $table, $pending): bool {
                $merged = array_replace($pending->data, $data ?? []);
                $pending->data = [];
                $state->rows[$table] = array_replace($state->rows[$table], $merged);
                return true;
            };
            $builder->method('update')->willReturnCallback($write);
            $builder->method('insert')->willReturnCallback($write);

            $result = $this->createMock(BaseResult::class);
            $result->method('getFirstRow')->willReturnCallback(static fn () => $state->rows[$table]);
            $result->method('getRowArray')->willReturnCallback(static fn () => $state->rows[$table]);
            $result->method('getResult')->willReturn([]);
            $builder->method('get')->willReturn($result);
            $builders[$table] = $builder;
        }

        $db->method('table')->willReturnCallback(static fn ($table) => $builders[$table]);
        $state->service = new EncounterService(db: $db);

        return $state;
    }

    public function testSaveDraftPersistsClearsAndValidatesBaselineHealthFields(): void
    {
        $state = $this->serviceFixture();
        $state->service->saveDraft(42, ['blood_type' => 'o+', 'allergies' => 'Penicillin'], 19);
        $this->assertSame('O+', $state->rows['university_users']['blood_type']);
        $this->assertSame('Penicillin', $state->rows['university_users']['allergies']);

        $state->service->saveDraft(42, ['blood_type' => '', 'allergies' => ''], 19);
        $this->assertNull($state->rows['university_users']['blood_type']);
        $this->assertNull($state->rows['university_users']['allergies']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(422);
        $state->service->saveDraft(42, ['blood_type' => 'Z+'], 19);
    }

    public function testFindLatestForPersonExcludingReturnsPriorVitalsWithBmiOrNull(): void
    {
        CurrentBranch::set(7);
        $priorRow = [
            'id' => 30197,
            'branch_id' => 7,
            'person_id' => 2643,
            'bp_systolic' => '126',
            'bp_diastolic' => '80',
            'pulse_bpm' => '76',
            'temp_c' => '36.70',
            'spo2_pct' => '92',
            'weight_kg' => '65.00',
            'height_cm' => '176.00',
            'bmi' => null,
            'vitals_recorded_by_user_id' => 4,
            'vitals_recorded_at' => '2026-12-21 03:55:00',
            'visited_at' => '2026-12-21 03:53:10',
            'started_at' => '2026-12-21 03:53:10',
        ];

        $modelWithRow = $this->makeVitalsModelMock($priorRow);
        $found = $modelWithRow->findLatestForPersonExcluding(2643, 30198);
        $this->assertNotNull($found);
        $this->assertSame(30197, $found['encounter_id']);
        $this->assertSame('20.98', $found['bmi']);
        $this->assertSame('2026-12-21 03:55:00', $found['recorded_at']);

        $modelEmpty = $this->makeVitalsModelMock(null);
        $this->assertNull($modelEmpty->findLatestForPersonExcluding(2628, 30195));
    }

    private function makeVitalsModelMock(?array $row): ClinicVitalsModel
    {
        $db = $this->createMock(BaseConnection::class);
        $db->method('__get')->willReturnCallback(static fn ($name) => match ($name) {
            'DBDriver' => 'MySQLi',
            default => null,
        });
        $db->method('prefixTable')->willReturnArgument(0);
        $db->method('protectIdentifiers')->willReturnArgument(0);
        $db->method('error')->willReturn(['code' => 0]);

        $builder = $this->createMock(BaseBuilder::class);
        foreach (['where', 'whereIn', 'limit', 'select', 'join', 'orderBy', 'groupStart', 'groupEnd', 'orWhere'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $result = $this->createMock(BaseResult::class);
        $result->method('getFirstRow')->willReturn($row);
        $result->method('getRowArray')->willReturn($row);
        $builder->method('get')->willReturn($result);

        $db->method('table')->willReturn($builder);

        return new ClinicVitalsModel($db);
    }
}
