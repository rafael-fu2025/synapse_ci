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

final class ClinicBmiPersistenceTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        CurrentBranch::reset();
        parent::tearDown();
    }

    private function fixture(string $driver = 'MySQLi'): object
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
                    'bp_systolic' => 126,
                    'bp_diastolic' => 80,
                    'pulse_bpm' => 76,
                    'temp_c' => 36.7,
                    'spo2_pct' => 92,
                    'weight_kg' => 65.0,
                    'height_cm' => 176.0,
                    'bmi' => null,
                ],
            ],
        ];

        $db = $this->createMock(BaseConnection::class);
        $db->method('__get')->willReturnCallback(static fn ($name) => match ($name) {
            'transDepth' => $state->depth,
            'DBDriver' => $driver,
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

        $builder = $this->createMock(BaseBuilder::class);
        foreach (['where', 'whereIn', 'limit', 'select', 'join', 'orderBy'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->method('getCompiledQBWhere')->willReturn(['fixture constraint']);
        $pending = (object) ['data' => []];
        $builder->method('set')->willReturnCallback(static function ($data, $value = null) use ($pending, $builder) {
            $pending->data = array_replace($pending->data, is_array($data) ? $data : [$data => $value]);
            return $builder;
        });
        $write = static function ($data = null) use ($state, $pending): bool {
            $merged = array_replace($pending->data, $data ?? []);
            $pending->data = [];
            $state->rows['patient_charts'] = array_replace($state->rows['patient_charts'], $merged);
            return true;
        };
        $builder->method('update')->willReturnCallback($write);
        $builder->method('insert')->willReturnCallback($write);

        $result = $this->createMock(BaseResult::class);
        $result->method('getFirstRow')->willReturnCallback(static fn () => $state->rows['patient_charts']);
        $result->method('getRowArray')->willReturnCallback(static fn () => $state->rows['patient_charts']);
        $result->method('getResult')->willReturn([]);
        $builder->method('get')->willReturn($result);

        $db->method('table')->willReturn($builder);
        $state->service = new EncounterService(db: $db);

        return $state;
    }

    public function testRecordVitalsPersistsBmiOnMySqli(): void
    {
        $state = $this->fixture('MySQLi');
        $vitals = $state->service->recordVitals(42, [
            'bp_systolic' => 126,
            'bp_diastolic' => 80,
            'pulse_bpm' => 76,
            'temp_c' => 36.7,
            'spo2_pct' => 92,
            'weight_kg' => 65.0,
            'height_cm' => 176.0,
        ], 19);

        $this->assertSame(20.98, $state->rows['patient_charts']['bmi']);
        $this->assertSame(20.98, $vitals['bmi']);
    }

    public function testSaveDraftUpdatesAndClearsBmiOnMySqli(): void
    {
        $state = $this->fixture('MySQLi');
        $state->service->saveDraft(42, ['weight_kg' => '70'], 19);
        $this->assertSame(22.6, $state->rows['patient_charts']['bmi']);

        $state->service->saveDraft(42, ['height_cm' => ''], 19);
        $this->assertNull($state->rows['patient_charts']['height_cm']);
        $this->assertNull($state->rows['patient_charts']['bmi']);
    }

    public function testComputeBmiAndCategoryHelpers(): void
    {
        $this->assertSame(20.98, ClinicVitalsModel::computeBmi('65.00', '176.00'));
        $this->assertNull(ClinicVitalsModel::computeBmi(null, '176.00'));
        $this->assertNull(ClinicVitalsModel::computeBmi('65.00', '0'));
        $this->assertNull(ClinicVitalsModel::computeBmi('500', '10'));
        $this->assertSame('Underweight', ClinicVitalsModel::bmiCategory(18.49));
        $this->assertSame('Normal', ClinicVitalsModel::bmiCategory(18.5));
        $this->assertSame('Normal', ClinicVitalsModel::bmiCategory(24.99));
        $this->assertSame('Overweight', ClinicVitalsModel::bmiCategory(25.0));
        $this->assertSame('Obese', ClinicVitalsModel::bmiCategory(30.0));
        $this->assertNull(ClinicVitalsModel::bmiCategory(null));
    }
}
