<?php

declare(strict_types=1);

/**
 * Prepare humus_db for live adviser black-box evaluation or automated dry-run.
 *
 * Aligned with the normalized schema (`branches`, `units`, `unit_staff`,
 * `university_users`, `user_accounts`, `clinic_medicines`, `clinic_medicine_batches`).
 */

$root = dirname(__DIR__, 2);
$env = [];
foreach (file($root . DIRECTORY_SEPARATOR . '.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = array_map('trim', explode('=', $line, 2));
    $env[$k] = trim($v, "\"'");
}

$host = $env['database.default.hostname'] ?? '127.0.0.1';
$port = $env['database.default.port'] ?? '3306';
$db   = $env['database.default.database'] ?? 'humus_db';
$user = $env['database.default.username'] ?? 'root';
$pass = $env['database.default.password'] ?? '';

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $db),
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$tenantId = (int) $pdo->query('SELECT id FROM branches WHERE is_active = 1 AND deleted_at IS NULL ORDER BY id ASC LIMIT 1')->fetchColumn();
if ($tenantId <= 0) {
    fwrite(STDERR, "No active branch found in humus_db.\n");
    exit(1);
}

$unitIds = [];
$unitStmt = $pdo->prepare('SELECT id, code FROM units WHERE branch_id = ?');
$unitStmt->execute([$tenantId]);
foreach ($unitStmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
    $unitIds[(string) $u['code']] = (int) $u['id'];
}

$now = date('Y-m-d H:i:s');
$pwHash = password_hash('password123', PASSWORD_BCRYPT);

function ensureUnitStaff(PDO $pdo, int $tenantId, array $unitIds, int $personId, string $unit, string $now): void
{
    $unitId = $unitIds[$unit] ?? null;
    $check = $pdo->prepare('SELECT id, unit FROM unit_staff WHERE branch_id = ? AND staff_kind = "staff" AND person_id = ? ORDER BY id ASC LIMIT 1');
    $check->execute([$tenantId, $personId]);
    $row = $check->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $resolvedUnit = trim((string) $row['unit']) !== '' ? (string) $row['unit'] : $unit;
        $resolvedUnitId = $unitIds[$resolvedUnit] ?? $unitId;
        $pdo->prepare('UPDATE unit_staff SET unit = ?, unit_id = ?, status = "active", is_active = 1, updated_at = ? WHERE id = ?')
            ->execute([$resolvedUnit, $resolvedUnitId, $now, $row['id']]);
    } else {
        $pdo->prepare('INSERT INTO unit_staff (branch_id, staff_kind, unit_id, person_id, unit, status, is_active, enrolled_by_user_id, created_at, updated_at) VALUES (?, "staff", ?, ?, ?, "active", 1, 1, ?, ?)')
            ->execute([$tenantId, $unitId, $personId, $unit, $now, $now]);
    }
}

function upsertEmployeeUser(
    PDO $pdo,
    int $tenantId,
    array $unitIds,
    string $username,
    string $role,
    string $first,
    string $last,
    string $misId,
    string $dept,
    string $position,
    ?string $staffUnit,
    string $pwHash,
    string $now
): int {
    $stmt = $pdo->prepare('SELECT id, person_id FROM user_accounts WHERE username = ? AND deleted_at IS NULL LIMIT 1');
    $stmt->execute([$username]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $userId = (int) $row['id'];
        $personId = (int) $row['person_id'];
        $pdo->prepare('UPDATE user_accounts SET role = ?, status = "active", password_hash = ?, updated_at = ? WHERE id = ?')
            ->execute([$role, $pwHash, $now, $userId]);
    } else {
        $email = $username . '@foundationu.local';
        $pdo->prepare('INSERT INTO university_users (branch_id, kind, mis_id, first_name, last_name, email, department, position, employment_status, is_teaching, created_at, updated_at) VALUES (?, "employee", ?, ?, ?, ?, ?, ?, "active", 0, ?, ?)')
            ->execute([$tenantId, $misId, $first, $last, $email, $dept, $position, $now, $now]);
        $personId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO user_accounts (branch_id, person_id, username, email, password_hash, role, status, auth_version, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, "active", 1, ?, ?)')
            ->execute([$tenantId, $personId, $username, $email, $pwHash, $role, $now, $now]);
        $userId = (int) $pdo->lastInsertId();
    }

    if ($staffUnit !== null) {
        ensureUnitStaff($pdo, $tenantId, $unitIds, $personId, $staffUnit, $now);
    }

    return $userId;
}

function upsertInternUser(
    PDO $pdo,
    int $tenantId,
    array $unitIds,
    string $username,
    string $unit,
    string $internRole,
    string $first,
    string $last,
    string $misId,
    int $supervisorUserId,
    string $pwHash,
    string $now
): int {
    $stmt = $pdo->prepare('SELECT id, person_id FROM user_accounts WHERE username = ? AND deleted_at IS NULL LIMIT 1');
    $stmt->execute([$username]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $userId = (int) $row['id'];
        $personId = (int) $row['person_id'];
        $pdo->prepare('UPDATE user_accounts SET role = ?, status = "active", password_hash = ?, updated_at = ? WHERE id = ?')
            ->execute([$internRole, $pwHash, $now, $userId]);
    } else {
        $email = $username . '@foundationu.local';
        $pdo->prepare('INSERT INTO university_users (branch_id, kind, mis_id, first_name, last_name, email, program, year_level, created_at, updated_at) VALUES (?, "student", ?, ?, ?, ?, "BSIT", 4, ?, ?)')
            ->execute([$tenantId, $misId, $first, $last, $email, $now, $now]);
        $personId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO user_accounts (branch_id, person_id, username, email, password_hash, role, status, auth_version, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, "active", 1, ?, ?)')
            ->execute([$tenantId, $personId, $username, $email, $pwHash, $internRole, $now, $now]);
        $userId = (int) $pdo->lastInsertId();
    }

    // Active shift spanning [now - 1 day, now + 30 days] in UTC for evaluation reliability.
    $unitId = $unitIds[$unit] ?? null;
    $pdo->prepare('DELETE FROM unit_staff WHERE staff_kind = "intern" AND user_id = ?')->execute([$userId]);
    $starts = gmdate('Y-m-d H:i:s', time() - 86400);
    $ends   = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
    $defaultCaps = match ($unit) {
        'clinic'   => json_encode(['clinic_patients_read', 'clinic_encounters_draft', 'clinic_inventory_read', 'clinic_isolation_read', 'clinic_teams'], JSON_UNESCAPED_SLASHES),
        'guidance' => json_encode(['guidance_teams'], JSON_UNESCAPED_SLASHES),
        default    => '[]',
    };
    $hasCapsCol = (bool) $pdo->query("SHOW COLUMNS FROM unit_staff LIKE 'granted_capabilities'")->fetch();
    if ($hasCapsCol) {
        $pdo->prepare('INSERT INTO unit_staff (branch_id, staff_kind, unit_id, user_id, person_id, unit, intern_role, supervisor_user_id, status, is_active, starts_at, ends_at, academic_term, assignment_reason, granted_capabilities, activated_at, created_by_user_id, updated_by_user_id, version, created_at, updated_at) VALUES (?, "intern", ?, ?, ?, ?, ?, ?, "active", 1, ?, ?, "2026-2027 1st Sem", "Pre-defense evaluation placement", ?, ?, 1, 1, 1, ?, ?)')
            ->execute([$tenantId, $unitId, $userId, $personId, $unit, $internRole, $supervisorUserId, $starts, $ends, $defaultCaps, $starts, $now, $now]);
    } else {
        $pdo->prepare('INSERT INTO unit_staff (branch_id, staff_kind, unit_id, user_id, person_id, unit, intern_role, supervisor_user_id, status, is_active, starts_at, ends_at, academic_term, assignment_reason, activated_at, created_by_user_id, updated_by_user_id, version, created_at, updated_at) VALUES (?, "intern", ?, ?, ?, ?, ?, ?, "active", 1, ?, ?, "2026-2027 1st Sem", "Pre-defense evaluation placement", ?, 1, 1, 1, ?, ?)')
            ->execute([$tenantId, $unitId, $userId, $personId, $unit, $internRole, $supervisorUserId, $starts, $ends, $starts, $now, $now]);
    }

    return $userId;
}

// Clear login rate-limit buckets before evaluation starts.
$pdo->exec('DELETE FROM login_attempt_buckets');

// Index existing users by username.
$usersByName = [];
foreach ($pdo->query('SELECT id, person_id, username FROM user_accounts WHERE deleted_at IS NULL') as $u) {
    $usersByName[$u['username']] = $u;
}

$clinicAdminId        = (int) ($usersByName['test.clinic.admin']['id'] ?? 3);
$guidanceSupervisorId = (int) ($usersByName['test.guidance.supervisor']['id'] ?? 7);
$bmgAdminId           = (int) ($usersByName['test.bmg.admin']['id'] ?? 10);

// 1. Ensure active unit_staff (staff) rows for team workspace collaboration.
foreach ([
    [$usersByName['test.clinic.staff']['person_id'] ?? null, 'clinic'],
    [$usersByName['test.clinic.staff2']['person_id'] ?? null, 'clinic'],
    [$usersByName['test.clinic.admin']['person_id'] ?? null, 'clinic'],
    [$usersByName['test.counsellor']['person_id'] ?? null, 'guidance'],
    [$usersByName['test.counsellor2']['person_id'] ?? null, 'guidance'],
    [$usersByName['test.guidance.supervisor']['person_id'] ?? null, 'guidance'],
    [$usersByName['test.guidance.admin']['person_id'] ?? null, 'guidance'],
    [$usersByName['test.facilities.op']['person_id'] ?? null, 'bmg'],
    [$usersByName['test.bmg.admin']['person_id'] ?? null, 'bmg'],
] as [$pid, $unit]) {
    if ($pid) {
        ensureUnitStaff($pdo, $tenantId, $unitIds, (int) $pid, $unit, $now);
    }
}

// 2. Ensure the 4 demo accounts not in default seed exist with password `password123`.
$physicianId      = upsertEmployeeUser($pdo, $tenantId, $unitIds, 'test.clinic.physician', 'clinic_physician', 'Dr. Jose', 'Santos', 'HUMUS-TEST-CLINIC-PHYSICIAN', 'Health Services', 'University Physician', 'clinic', $pwHash, $now);
$clinicInternId   = upsertInternUser($pdo, $tenantId, $unitIds, 'test.clinic.intern', 'clinic', 'clinic_intern', 'Clara', 'Intern', 'HUMUS-TEST-CLINIC-INTERN', $clinicAdminId, $pwHash, $now);
$guidanceInternId = upsertInternUser($pdo, $tenantId, $unitIds, 'test.guidance.intern', 'guidance', 'guidance_intern', 'Gina', 'Intern', 'HUMUS-TEST-GUIDANCE-INTERN', $guidanceSupervisorId, $pwHash, $now);
$bmgInternId      = upsertInternUser($pdo, $tenantId, $unitIds, 'test.bmg.intern', 'bmg', 'bmg_intern', 'Ben', 'Intern', 'HUMUS-TEST-BMG-INTERN', $bmgAdminId, $pwHash, $now);

// 3. Ensure at least one active medicine + positive stock batch exists for Clinic tests.
$medCount = (int) $pdo->query('SELECT COUNT(*) FROM clinic_medicines WHERE is_active = 1')->fetchColumn();
if ($medCount === 0) {
    $pdo->prepare('INSERT INTO clinic_medicines (branch_id, name, generic_name, category, dosage_form, strength, unit_of_measure, minimum_stock_level, total_stock, is_active, version, created_at, updated_at) VALUES (?, "Paracetamol 500mg", "Paracetamol", "Analgesic", "Tablet", "500mg", "tablet", 20, 100, 1, 1, ?, ?)')
        ->execute([$tenantId, $now, $now]);
    $medId = (int) $pdo->lastInsertId();
    $exp = date('Y-m-d', strtotime('+365 days'));
    $pdo->prepare('INSERT INTO clinic_medicine_batches (branch_id, medicine_id, batch_number, expiration_date, initial_quantity, remaining_quantity, status, created_at, updated_at) VALUES (?, ?, "LOT-DEFENSE-01", ?, 100, 100, "active", ?, ?)')
        ->execute([$tenantId, $medId, $exp, $now, $now]);
    $batchId = (int) $pdo->lastInsertId();
    $seedKey = 'defense-seed-batch-' . $batchId;
    $seedHash = hash('sha256', json_encode([
        'type' => 'receipt',
        'branch_id' => $tenantId,
        'medicine_id' => $medId,
        'batch_id' => $batchId,
        'delta' => 100,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    $pdo->prepare('INSERT INTO clinic_stock_ledger (branch_id, entry_kind, medicine_id, actor_id, idempotency_key, payload_hash, type, reason, created_at) VALUES (?, "operation", ?, ?, ?, ?, "receipt", "receipt", ?)')
        ->execute([$tenantId, $medId, $clinicAdminId, $seedKey, $seedHash, $now]);
    $opId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO clinic_stock_ledger (branch_id, entry_kind, medicine_id, batch_id, operation_id, actor_id, type, reason, delta, created_at) VALUES (?, "movement", ?, ?, ?, ?, "receipt", "receipt", 100, ?)')
        ->execute([$tenantId, $medId, $batchId, $opId, $clinicAdminId, $now]);
} else {
    $medId = (int) $pdo->query('SELECT id FROM clinic_medicines WHERE is_active = 1 ORDER BY id ASC LIMIT 1')->fetchColumn();
}

echo json_encode([
    'branch_id' => $tenantId,
    'medicine_id' => $medId,
    'demo_accounts_ready' => [
        'test.clinic.physician' => $physicianId,
        'test.clinic.intern'    => $clinicInternId,
        'test.guidance.intern'  => $guidanceInternId,
        'test.bmg.intern'       => $bmgInternId,
    ],
    'login_attempt_buckets_cleared' => true,
], JSON_PRETTY_PRINT) . "\n";
