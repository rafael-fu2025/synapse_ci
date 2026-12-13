<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\TeamCalendarController;
use App\Controllers\TeamsController;
use App\Services\AuthenticatedUser;
use App\Services\CurrentBranch;
use App\Services\TeamAccess;
use App\Services\TeamTaskService;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\Services;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RuntimeException;

/**
 * Regression suite for all code-review fixes on feat/teams-workstation-gap-remediation:
 * - TeamsController DateTimeZone imports and in-place canEdit / canEditAuthority mutation
 * - Archive authorization guards on export, column, listing, and calendar archive/restore
 * - Status filtering on boardColumns & exportRows, portable priority sorting, creator filter validation
 * - Trainee event-create gating in TeamCalendarController & calendar view
 * - Form rendering for trainee high-priority tasks, active higher-tier assignees, and duplicate clamping
 * - Board JS focus restoration, touch-tap guard, and Show-more touch-action handling
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TeamsWorkstationReviewFixesTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AuthenticatedUser::clear();
        CurrentBranch::reset();
        config('TeamWorkspace')->enabled = true;
        config('Database')->tests = [
            'DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => 'rev_',
            'DBDebug' => true, 'foreignKeys' => true, 'busyTimeout' => 1000,
        ];
        $this->db = Database::connect();
        $this->createSchema();
        $this->seedData();
    }

    protected function tearDown(): void
    {
        AuthenticatedUser::clear();
        CurrentBranch::reset();
        $this->db->close();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        $this->db->query('CREATE TABLE rev_branches (id INTEGER PRIMARY KEY, slug TEXT, name TEXT, is_active INTEGER, deleted_at TEXT)');
        $this->db->query('CREATE TABLE rev_university_users (id INTEGER PRIMARY KEY, branch_id INTEGER, kind TEXT, first_name TEXT, last_name TEXT, mis_id TEXT, email TEXT, deleted_at TEXT, program TEXT, year_level INTEGER, section TEXT, department TEXT, enrollment_type TEXT, is_graduating INTEGER, position TEXT, employment_status TEXT, is_teaching INTEGER, blood_type TEXT, allergies TEXT, chronic_conditions TEXT, medical_history_notes TEXT, surgical_history TEXT, immunization_notes TEXT, family_history TEXT, emergency_contact_name TEXT, emergency_contact_phone TEXT, emergency_contact_relationship TEXT)');
        $this->db->query('CREATE TABLE rev_employee_profiles (person_id INTEGER, branch_id INTEGER, is_teaching INTEGER)');
        $this->db->query('CREATE TABLE rev_user_accounts (id INTEGER PRIMARY KEY, branch_id INTEGER, person_id INTEGER, username TEXT, email TEXT, role TEXT, status TEXT, auth_version INTEGER DEFAULT 1, deleted_at TEXT)');
        $this->db->query('CREATE TABLE rev_permissions (id INTEGER PRIMARY KEY, code TEXT)');
        $this->db->query('CREATE TABLE rev_role_permissions (role TEXT, permission_id INTEGER)');
        $this->db->query('CREATE TABLE rev_team_tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, unit TEXT, title TEXT, description TEXT, status TEXT, priority TEXT, assignee_user_id INTEGER, due_date TEXT, checklist TEXT, created_by_user_id INTEGER, version INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        $this->db->query('CREATE TABLE rev_team_task_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, unit TEXT, task_id INTEGER, actor_user_id INTEGER, body TEXT, created_at TEXT)');
        $this->db->query('CREATE TABLE rev_team_task_activity (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, unit TEXT, task_id INTEGER, actor_user_id INTEGER, event TEXT, old_status TEXT, new_status TEXT, created_at TEXT)');
        $this->db->query('CREATE TABLE rev_team_events (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, unit TEXT, title TEXT, description TEXT, starts_at TEXT, ends_at TEXT, location TEXT, status TEXT, created_by_user_id INTEGER, version INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        $this->db->query('CREATE TABLE rev_team_event_participants (branch_id INTEGER, unit TEXT, event_id INTEGER, user_id INTEGER)');
        $this->db->query('CREATE TABLE rev_team_chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, branch_id INTEGER, unit TEXT, sender_user_id INTEGER, body TEXT, created_at TEXT)');
        $this->db->query('CREATE TABLE rev_team_chat_reads (branch_id INTEGER, unit TEXT, user_id INTEGER, last_read_message_id INTEGER, updated_at TEXT)');
    }

    private function seedData(): void
    {
        $now = '2026-12-08 01:00:00';
        $this->db->table('branches')->insert(['id' => 1, 'slug' => 'fu', 'name' => 'FU', 'is_active' => 1]);
        $this->db->table('university_users')->insertBatch([
            ['id' => 1, 'branch_id' => 1, 'kind' => 'employee', 'first_name' => 'Clinic', 'last_name' => 'Manager'],
            ['id' => 2, 'branch_id' => 1, 'kind' => 'employee', 'first_name' => 'Clinic', 'last_name' => 'Staff'],
            ['id' => 3, 'branch_id' => 1, 'kind' => 'student', 'first_name' => 'Clinic', 'last_name' => 'Intern'],
        ]);
        $this->db->table('user_accounts')->insertBatch([
            ['id' => 1, 'branch_id' => 1, 'person_id' => 1, 'username' => 'cadmin', 'role' => 'clinic_admin', 'status' => 'active'],
            ['id' => 2, 'branch_id' => 1, 'person_id' => 2, 'username' => 'cstaff', 'role' => 'clinic_staff', 'status' => 'active'],
            ['id' => 3, 'branch_id' => 1, 'person_id' => 3, 'username' => 'cintern', 'role' => 'clinic_intern', 'status' => 'active'],
        ]);
        $this->db->table('permissions')->insertBatch([
            ['id' => 1, 'code' => 'archive.read'],
            ['id' => 2, 'code' => 'archive.manage'],
        ]);
        $this->db->table('role_permissions')->insertBatch([
            ['role' => 'clinic_admin', 'permission_id' => 1],
            ['role' => 'clinic_admin', 'permission_id' => 2],
        ]);
        $this->db->table('team_tasks')->insertBatch([
            [
                'id' => 10, 'branch_id' => 1, 'unit' => 'clinic',
                'title' => 'High priority intern assignment', 'description' => 'Assigned by manager',
                'status' => 'todo', 'priority' => 'high', 'assignee_user_id' => 3,
                'due_date' => '2026-12-10', 'checklist' => '[]', 'created_by_user_id' => 1,
                'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
            ],
            [
                'id' => 11, 'branch_id' => 1, 'unit' => 'clinic',
                'title' => 'Blocked low priority task', 'description' => 'Waiting on stock',
                'status' => 'blocked', 'priority' => 'low', 'assignee_user_id' => 1,
                'due_date' => null, 'checklist' => '[]', 'created_by_user_id' => 2,
                'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
            ],
            [
                'id' => 12, 'branch_id' => 1, 'unit' => 'clinic',
                'title' => 'Secret archived clinic task', 'description' => 'Soft deleted',
                'status' => 'done', 'priority' => 'normal', 'assignee_user_id' => 1,
                'due_date' => null, 'checklist' => '[]', 'created_by_user_id' => 1,
                'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $now,
            ],
        ]);
        $this->db->table('team_events')->insert([
            'id' => 20, 'branch_id' => 1, 'unit' => 'clinic',
            'title' => 'Weekly clinic huddle', 'description' => 'Ops sync',
            'starts_at' => '2026-12-09 01:00:00', 'ends_at' => '2026-12-09 02:00:00',
            'location' => 'Room 1', 'status' => 'scheduled', 'created_by_user_id' => 1,
            'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
        ]);
    }

    private function signIn(int $userId): array
    {
        AuthenticatedUser::clear();
        CurrentBranch::set(1);
        $identity = (new AuthenticatedUser())->forIdentity($userId, 1);
        self::assertNotNull($identity);
        $now = time();
        session()->set([
            'branch_id' => 1,
            'user'      => $identity,
            '_auth'     => [
                'started_at'   => $now,
                'last_seen_at' => $now,
                'version'      => (int) ($identity['auth_version'] ?? 1),
                'session_id'   => session_id(),
            ],
        ]);
        return $identity;
    }

    private function runController(string $controllerClass, string $method, array $args, array $get = [], array $post = [], string $httpMethod = 'GET'): Response
    {
        $config = new App();
        $uri = new SiteURI($config, 'clinic/teams');
        $request = new IncomingRequest($config, $uri, null, new UserAgent());
        $request->setMethod($httpMethod);
        $request->setGlobal('get', $get);
        $request->setGlobal('post', $post);
        $response = new Response($config);

        $controller = new $controllerClass();
        $controller->initController($request, $response, Services::logger());
        $result = $controller->{$method}(...$args);
        if ($result instanceof Response) {
            return $result;
        }
        $response->setBody((string) $result);
        return $response;
    }

    public function testBoardAndListRendersPreserveCanEditAndExposeCreatorAndExportHooks(): void
    {
        $this->signIn(1);

        $board = $this->runController(TeamsController::class, 'index', ['clinic'], ['view' => 'board']);
        self::assertSame(200, $board->getStatusCode());
        $boardHtml = (string) $board->getBody();
        self::assertStringContainsString('draggable="true"', $boardHtml, 'Board cards must retain canEdit on initial render.');
        self::assertStringContainsString('data-task-drag-handle', $boardHtml);
        self::assertStringContainsString('Edit / move', $boardHtml);
        self::assertStringContainsString('name="creator"', $boardHtml);
        self::assertStringContainsString('data-filter-context-link="teams-tasks-clinic"', $boardHtml);

        $list = $this->runController(TeamsController::class, 'index', ['clinic'], ['view' => 'list']);
        self::assertSame(200, $list->getStatusCode());
        $listHtml = (string) $list->getBody();
        self::assertStringContainsString('/clinic/teams/10/edit', $listHtml, 'List rows must retain canEdit on initial render.');
    }

    public function testArchivedFilterRequiresArchivePermissionAcrossExportColumnAndService(): void
    {
        $staff = $this->signIn(2);
        $service = new TeamTaskService(new TeamAccess(static fn (): array => $staff, $this->db), $this->db);

        try {
            $service->exportRows('clinic', ['archived' => '1']);
            self::fail('Staff without archive.read must not export archived tasks.');
        } catch (RuntimeException $e) {
            self::assertSame(403, $e->getCode());
        }

        try {
            $service->boardColumnPage('clinic', 'done', 0, ['archived' => '1']);
            self::fail('Staff without archive.read must not fetch archived board columns.');
        } catch (RuntimeException $e) {
            self::assertSame(403, $e->getCode());
        }

        $exportDenied = $this->runController(TeamsController::class, 'export', ['clinic'], ['archived' => '1']);
        self::assertSame(403, $exportDenied->getStatusCode());

        $columnDenied = $this->runController(TeamsController::class, 'column', ['clinic'], ['status' => 'done', 'archived' => '1']);
        self::assertSame(403, $columnDenied->getStatusCode());

        // Manager with archive.read can export archived tasks cleanly with header on row 1
        $this->signIn(1);
        $exportAllowed = $this->runController(TeamsController::class, 'export', ['clinic'], ['archived' => '1']);
        self::assertSame(200, $exportAllowed->getStatusCode());
        self::assertStringStartsWith('ID,Title,Description,Status', (string) $exportAllowed->getBody());
        self::assertStringContainsString('Secret archived clinic task', (string) $exportAllowed->getBody());
    }

    public function testStatusFilterAppliesToBoardAndExportAndPrioritySortIsPortable(): void
    {
        $admin = $this->signIn(1);
        $service = new TeamTaskService(new TeamAccess(static fn (): array => $admin, $this->db), $this->db);

        $board = $service->boardColumns('clinic', ['status' => 'blocked']);
        self::assertSame(1, $board['total']);
        self::assertCount(1, $board['columns']['blocked']['tasks']);
        self::assertCount(0, $board['columns']['todo']['tasks']);

        $export = $service->exportRows('clinic', ['status' => 'blocked']);
        self::assertSame(1, $export['total']);
        self::assertSame(11, $export['rows'][0]['id']);

        $sorted = $service->exportRows('clinic', ['sort' => 'priority']);
        self::assertSame(['high', 'low'], array_column($sorted['rows'], 'priority'));

        try {
            $service->boardColumns('clinic', ['creator' => 'everyone']);
            self::fail('Invalid creator filter must fail with 422.');
        } catch (RuntimeException $e) {
            self::assertSame(422, $e->getCode());
        }
    }

    public function testCalendarBlocksTraineeEventCreationAndEnforcesArchiveScope(): void
    {
        $this->signIn(3); // clinic_intern
        $createRes = $this->runController(TeamCalendarController::class, 'create', ['clinic']);
        self::assertSame(403, $createRes->getStatusCode());

        $calRes = $this->runController(TeamCalendarController::class, 'index', ['clinic']);
        self::assertSame(200, $calRes->getStatusCode());
        self::assertStringNotContainsString('/events/create', (string) $calRes->getBody());

        // Regular staff without archive.manage cannot archive calendar events
        $this->signIn(2);
        $archiveRes = $this->runController(TeamCalendarController::class, 'archive', ['clinic', 20], [], [], 'POST');
        self::assertSame(403, $archiveRes->getStatusCode());
    }

    public function testTaskFormShowsTruePriorityForTraineeLabelsActiveSuperiorAndClampsDuplicate(): void
    {
        // Trainee editing a high-priority task must see "High" selected in the disabled dropdown, not "Low"
        $this->signIn(3);
        $editIntern = $this->runController(TeamsController::class, 'edit', ['clinic', 10]);
        self::assertSame(200, $editIntern->getStatusCode());
        $internHtml = (string) $editIntern->getBody();
        self::assertMatchesRegularExpression('/<option value="high"\s+selected>High<\/option>/', $internHtml);

        // Trainee duplicating a high-priority task gets priority clamped to normal
        $dupIntern = $this->runController(TeamsController::class, 'create', ['clinic'], ['duplicate' => '10']);
        self::assertSame(200, $dupIntern->getStatusCode());
        $dupHtml = (string) $dupIntern->getBody();
        self::assertMatchesRegularExpression('/<option value="normal"\s+selected>Normal<\/option>/', $dupHtml);
        self::assertStringNotContainsString('<option value="high"', $dupHtml);

        // Staff creator editing task #11 assigned to active manager must not see "Former member"
        $this->signIn(2);
        $editStaff = $this->runController(TeamsController::class, 'edit', ['clinic', 11]);
        self::assertSame(200, $editStaff->getStatusCode());
        $staffHtml = (string) $editStaff->getBody();
        self::assertStringContainsString('Clinic Manager (current assignee)', $staffHtml);
        self::assertStringNotContainsString('Former member', $staffHtml);
    }

    public function testTeamBoardJsQueriesLiveBoardForFocusGuardsTapAndBindsShowMoreHandles(): void
    {
        $js = (string) file_get_contents(ROOTPATH . 'public/assets/js/team-board.js');
        self::assertStringContainsString("board.isConnected ? board : document.querySelector('[data-team-board]')", $js);
        self::assertStringContainsString('if (card && moved) void move(card, column);', $js);
        self::assertStringContainsString('bindTouchHandles(body);', $js);
    }
}
