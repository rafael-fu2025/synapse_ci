<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\PersonModel;
use App\Services\CurrentBranch;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Real model queries against a private directory, never the application database. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PersonSearchTest extends CIUnitTestCase
{
    public function testModelSearchPreservesLiteralMatchingScopeAndSoftDeletes(): void
    {
        config('Database')->defaultGroup = 'tests';
        config('Database')->tests = ['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true];
        $db = Database::connect();
        self::assertSame(':memory:', $db->database);
        $db->query('CREATE TABLE university_users (id INTEGER PRIMARY KEY, branch_id INTEGER, kind TEXT, mis_id TEXT, first_name TEXT, middle_name TEXT, last_name TEXT, email TEXT, deleted_at TEXT)');
        $db->table('university_users')->insertBatch([
            ['id' => 1, 'branch_id' => 1, 'kind' => 'student', 'mis_id' => 'S001', 'first_name' => 'Rafael', 'last_name' => 'Student', 'deleted_at' => null],
            ['id' => 2, 'branch_id' => 1, 'kind' => 'employee', 'mis_id' => 'E001', 'first_name' => 'Rafael', 'last_name' => 'Employee', 'deleted_at' => null],
            ['id' => 3, 'branch_id' => 2, 'kind' => 'student', 'mis_id' => 'S002', 'first_name' => 'Rafael', 'last_name' => 'Foreign', 'deleted_at' => null],
            ['id' => 4, 'branch_id' => 1, 'kind' => 'student', 'mis_id' => 'S003', 'first_name' => 'Rafael', 'last_name' => 'Deleted', 'deleted_at' => '2026-01-01 00:00:00'],
            ['id' => 5, 'branch_id' => 1, 'kind' => 'employee', 'mis_id' => 'ID%_!', 'first_name' => 'Literal', 'last_name' => 'Record', 'deleted_at' => null],
        ]);
        CurrentBranch::set(1);
        try {
            self::assertSame([2, 1], array_map('intval', array_column((new PersonModel())->search(' Rafael '), 'id')));
            self::assertCount(1, (new PersonModel())->search('Rafael', 1));
            self::assertSame([], (new PersonModel())->search('   '));
            foreach (['ID%_!', '%_', '_!', 'E001'] as $term) {
                $expected = $term === 'E001' ? 2 : 5;
                self::assertSame([$expected], array_map('intval', array_column((new PersonModel())->search($term), 'id')));
            }
            $model = (new PersonModel())->allowCallbacks(false)->scoped(1)->select('id, mis_id, kind, first_name, middle_name, last_name');
            \App\Libraries\LikePattern::applyGroup($model->builder(), ['first_name', 'last_name', 'mis_id'], 'Rafael');
            $rows = $model->findAll(10);
            self::assertCount(2, $rows);
            self::assertSame(['id', 'mis_id', 'kind', 'first_name', 'middle_name', 'last_name'], array_keys($rows[0]));
        } finally {
            $db->close();
        }
    }
}
