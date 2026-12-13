<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Clinic\InventoryService;
use App\Services\CurrentBranch;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseResult;
use CodeIgniter\Test\CIUnitTestCase;

/** Query count and summary mapping without a database connection or migrations. */
final class InventorySummaryTest extends CIUnitTestCase
{
    private function service(array $medicines, array $totals): InventoryService
    {
        $db = $this->createMock(BaseConnection::class);
        $catalog = $this->createMock(BaseBuilder::class);
        $batches = $this->createMock(BaseBuilder::class);
        $catalogRows = $this->createMock(BaseResult::class);
        $batchRows = $this->createMock(BaseResult::class);
        $catalogRows->method('getResultArray')->willReturn($medicines);
        $batchRows->method('getResultArray')->willReturn($totals);
        $catalog->expects($this->once())->method('where')->with('branch_id', CurrentBranch::id())->willReturnSelf();
        $catalog->method('orderBy')->willReturnSelf();
        $catalog->expects($this->once())->method('get')->willReturn($catalogRows);
        $batches->method('select')->willReturnSelf();
        $batches->expects($medicines === [] ? $this->never() : $this->once())->method('where')->with('branch_id', CurrentBranch::id())->willReturnSelf();
        $batches->method('groupBy')->willReturnSelf();
        $batches->expects($medicines === [] ? $this->never() : $this->once())->method('get')->willReturn($batchRows);
        $db->method('escape')->willReturnCallback(static fn ($value) => "'" . $value . "'");
        $db->expects($this->exactly($medicines === [] ? 1 : 2))->method('table')->willReturnCallback(static fn ($table) => match ($table) {
            'clinic_medicines' => $catalog,
            'clinic_medicine_batches' => $batches,
        });
        return new InventoryService($db);
    }

    private function medicines(): array
    {
        return [
            ['id'=>'1', 'name'=>'Active', 'is_active'=>'1', 'minimum_stock_level'=>'5', 'total_stock'=>'999'],
            ['id'=>'2', 'name'=>'Archived', 'is_active'=>'0', 'minimum_stock_level'=>'5', 'total_stock'=>'999'],
            ['id'=>'3', 'name'=>'No batches', 'is_active'=>'1', 'minimum_stock_level'=>'0', 'total_stock'=>'0'],
        ];
    }

    private function totals(): array
    {
        $nearDate = date('Y-m-d', strtotime('+20 days'));
        $expiredDate = date('Y-m-d', strtotime('-10 days'));
        return [
            ['medicine_id'=>'1', 'total_stock'=>'21', 'usable_stock'=>'10', 'near_expiry_stock'=>'10', 'expired_stock'=>'11', 'quarantined_stock'=>'7', 'next_expiration_date'=>$nearDate, 'earliest_expired_date'=>$expiredDate],
            ['medicine_id'=>'2', 'total_stock'=>'21', 'usable_stock'=>'10', 'near_expiry_stock'=>'10', 'expired_stock'=>'11', 'quarantined_stock'=>'7', 'next_expiration_date'=>$nearDate, 'earliest_expired_date'=>$expiredDate],
        ];
    }

    public function testListUsesTwoQueriesAndPreservesPhysicalOverlapForArchivedMedicines(): void
    {
        $rows = $this->service($this->medicines(), $this->totals())->listMedicines();
        $this->assertCount(3, $rows);
        $this->assertSame(21, $rows[0]['total_stock']);
        $this->assertSame(10, $rows[0]['usable_stock']);
        $this->assertSame(10, $rows[0]['near_expiry_stock']);
        $this->assertSame(date('Y-m-d', strtotime('+20 days')), $rows[0]['next_expiration_date']);
        $this->assertSame(date('Y-m-d', strtotime('-10 days')), $rows[0]['earliest_expired_date']);
        $this->assertFalse($rows[0]['low_stock']);
        $this->assertSame(21, $rows[1]['total_stock']);
        $this->assertSame(11, $rows[1]['expired_stock']);
        $this->assertSame(7, $rows[1]['quarantined_stock']);
        $this->assertSame(0, $rows[1]['usable_stock']);
        $this->assertSame(0, $rows[1]['near_expiry_stock']);
        $this->assertNull($rows[1]['next_expiration_date']);
        $this->assertSame(date('Y-m-d', strtotime('-10 days')), $rows[1]['earliest_expired_date']);
        $this->assertTrue($rows[1]['low_stock']);
        foreach (['total_stock','usable_stock','near_expiry_stock','expired_stock','quarantined_stock'] as $field) {
            $this->assertSame(0, $rows[2][$field]);
        }
        $this->assertNull($rows[2]['next_expiration_date']);
        $this->assertNull($rows[2]['earliest_expired_date']);
        $this->assertTrue($rows[2]['low_stock']);
    }

    public function testLowStockFilterUsesDispensableStockAfterArchiving(): void
    {
        $rows = $this->service($this->medicines(), $this->totals())->listMedicines('', 'low_stock');
        $this->assertSame(['2','3'], array_column($rows, 'id'));
    }

    public function testExpiryStatusFiltersWorkOnListMedicines(): void
    {
        $expiring = $this->service($this->medicines(), $this->totals())->listMedicines('', 'expiring_soon');
        $this->assertSame(['1'], array_column($expiring, 'id'));
        $expired = $this->service($this->medicines(), $this->totals())->listMedicines('', 'expired');
        $this->assertSame(['1', '2'], array_column($expired, 'id'));
    }

    public function testEmptyCatalogDoesNotQueryBatches(): void
    {
        $this->assertSame([], $this->service([], [])->listMedicines());
    }

    public function testCountLowStockRunsOneScalarSqlAggregateMatchingLowStockFilter(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('SQLite3 extension is required.');
        }

        $db = \Config\Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => 'inv_cnt_',
            'DBDebug'  => true,
        ], false);

        try {
            $db->query('CREATE TABLE inv_cnt_clinic_medicines (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                branch_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                generic_name TEXT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                minimum_stock_level INTEGER NOT NULL DEFAULT 5
            )');
            $db->query('CREATE TABLE inv_cnt_clinic_medicine_batches (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                branch_id INTEGER NOT NULL,
                medicine_id INTEGER NOT NULL,
                batch_number TEXT NOT NULL,
                expiration_date TEXT NOT NULL,
                initial_quantity INTEGER NOT NULL DEFAULT 0,
                remaining_quantity INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT \'active\'
            )');

            // Tenant 1:
            // 1) Active with 10 usable -> NOT low stock (> min 5)
            // 2) Active with 5 usable -> low stock (<= min 5)
            // 3) Active with only expired/quarantined batches -> low stock (0 usable <= min 5)
            // 4) Archived with 20 active batch -> low stock (inactive usable_stock = 0 <= min 5)
            // Tenant 2:
            // 5) Foreign tenant medicine with 0 stock -> must NOT be counted
            $db->table('clinic_medicines')->insertBatch([
                ['id' => 1, 'branch_id' => 1, 'name' => 'Healthy Med', 'is_active' => 1, 'minimum_stock_level' => 5],
                ['id' => 2, 'branch_id' => 1, 'name' => 'Borderline Med', 'is_active' => 1, 'minimum_stock_level' => 5],
                ['id' => 3, 'branch_id' => 1, 'name' => 'Expired Only Med', 'is_active' => 1, 'minimum_stock_level' => 5],
                ['id' => 4, 'branch_id' => 1, 'name' => 'Archived Med', 'is_active' => 0, 'minimum_stock_level' => 5],
                ['id' => 5, 'branch_id' => 2, 'name' => 'Foreign Med', 'is_active' => 1, 'minimum_stock_level' => 5],
            ]);
            $future = date('Y-m-d', strtotime('+60 days'));
            $past   = date('Y-m-d', strtotime('-5 days'));
            $db->table('clinic_medicine_batches')->insertBatch([
                ['branch_id' => 1, 'medicine_id' => 1, 'batch_number' => 'B1', 'expiration_date' => $future, 'remaining_quantity' => 10, 'status' => 'active'],
                ['branch_id' => 1, 'medicine_id' => 2, 'batch_number' => 'B2', 'expiration_date' => $future, 'remaining_quantity' => 5, 'status' => 'active'],
                ['branch_id' => 1, 'medicine_id' => 3, 'batch_number' => 'B3E', 'expiration_date' => $past, 'remaining_quantity' => 50, 'status' => 'active'],
                ['branch_id' => 1, 'medicine_id' => 3, 'batch_number' => 'B3Q', 'expiration_date' => $future, 'remaining_quantity' => 50, 'status' => 'quarantined'],
                ['branch_id' => 1, 'medicine_id' => 4, 'batch_number' => 'B4', 'expiration_date' => $future, 'remaining_quantity' => 20, 'status' => 'active'],
                ['branch_id' => 2, 'medicine_id' => 5, 'batch_number' => 'B5', 'expiration_date' => $future, 'remaining_quantity' => 0, 'status' => 'active'],
            ]);

            CurrentBranch::set(1);
            $service = new InventoryService($db);

            $queries = [];
            $listener = static function ($query) use (&$queries): void {
                $queries[] = $query->getQuery();
            };
            \CodeIgniter\Events\Events::on('DBQuery', $listener);
            try {
                $count = $service->countLowStock();
            } finally {
                \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
            }

            $expected = count($service->listMedicines('', 'low_stock'));
            $this->assertSame(3, $expected);
            $this->assertSame($expected, $count, 'countLowStock() must match listMedicines("", "low_stock") exactly.');
            $this->assertCount(1, $queries, 'countLowStock() must execute in 1 scalar SQL query.');
            $this->assertStringStartsWith('SELECT COUNT(*)', $queries[0]);
        } finally {
            CurrentBranch::reset();
            $db->close();
        }
    }
}
