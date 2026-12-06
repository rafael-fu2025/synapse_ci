<?php

declare(strict_types=1);

// Helper used strictly by tests/_support/run-eval-race-test.py for a disposable MySQL schema.
$payload = json_decode((string) file_get_contents('php://stdin'), true, 512, JSON_THROW_ON_ERROR);
$action = (string) ($payload['action'] ?? '');
$schema = (string) ($payload['schema'] ?? '');

if (!preg_match('/^humus_fresh_[0-9a-f]{16}$/D', $schema)) {
    fwrite(STDERR, "Invalid disposable schema name.\n");
    exit(2);
}

$port = (int) (getenv('FRESH_DATABASE_PORT') ?: 3306);
$mysqli = mysqli_init();
$mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
$mysqli->real_connect('127.0.0.1', 'root', '', '', $port);

if ($action === 'create') {
    $mysqli->query("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $mysqli->close();
    exit(0);
}

if ($action === 'drop') {
    $mysqli->query("DROP DATABASE IF EXISTS `{$schema}`");
    $mysqli->close();
    exit(0);
}

if ($action === 'count') {
    $mysqli->select_db($schema);
    $res = $mysqli->query('SELECT COUNT(*) FROM guidance_service_evaluations');
    $row = $res->fetch_row();
    echo (int) ($row[0] ?? -1) . "\n";
    $mysqli->close();
    exit(0);
}

if ($action === 'seed') {
    $mysqli->close();
    require dirname(__DIR__, 2) . '/tests/_support/fresh-database-bootstrap.php';
    $migrate = \Config\Services::migrations();
    $migrate->setNamespace('App')->latest();
    (new \App\Database\Seeds\PermissionsAndRolesSeeder(new \Config\Database()))->run();
    $db = \Config\Database::connect();
    \App\Services\CurrentTenant::set(1);

    $persons = new \App\Models\PersonModel($db);
    $users = new \App\Models\UserModel($db);

    $spid = (int) $persons->insert([
        'tenant_id' => 1, 'kind' => 'student', 'mis_id' => 'race-s1', 'first_name' => 'Race', 'last_name' => 'Stu',
    ]);
    $suid = (int) $users->insert([
        'tenant_id' => 1, 'person_id' => $spid, 'username' => 'race-s1', 'role' => 'student', 'status' => 'active',
    ]);
    $ppid = (int) $persons->insert([
        'tenant_id' => 1, 'kind' => 'employee', 'mis_id' => 'race-p1', 'first_name' => 'Race', 'last_name' => 'Pro',
    ]);
    $puid = (int) $users->insert([
        'tenant_id' => 1, 'person_id' => $ppid, 'username' => 'race-p1', 'role' => 'counsellor', 'status' => 'active',
    ]);

    $svc = new \App\Services\Guidance\GuidanceServiceEvaluationService(db: $db);
    $issued = $svc->issueEvaluationToken(
        $spid,
        \App\Services\Guidance\GuidanceServiceEvaluationService::TYPE_PSYCHOSOCIAL,
        $puid,
        [],
        1
    );

    echo json_encode([
        'database'  => config('Database')->tests,
        'tenant_id' => 1,
        'raw_token' => $issued['token'],
        'payload'   => [
            'visit_type'               => 'walk_in',
            'rating_clarity'           => 5,
            'rating_helpfulness'       => 5,
            'rating_welcoming'         => 5,
            'rating_empathy'           => 5,
            'rating_environment'       => 5,
            'future_visit_willingness' => true,
            'qualitative_comments'     => 'Race barrier test',
        ],
        'actor' => ['id' => $suid, 'tenant_id' => 1],
    ], JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}

fwrite(STDERR, "Unknown action.\n");
exit(2);
