<?php

declare(strict_types=1);

// Independent test-only worker process for EvaluationAtomicConcurrencyTest.
// Refuses to connect to anything except the parent's verified disposable MySQL schema.
require dirname(__DIR__, 2) . '/vendor/codeigniter4/framework/system/Test/bootstrap.php';

$job = json_decode((string) fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
$config = $job['database'] ?? [];
if (($config['DBDriver'] ?? null) !== 'MySQLi'
    || !preg_match('/^humus_fresh_[0-9a-f]{16}$/D', (string) ($config['database'] ?? ''))
    || ($config['hostname'] ?? null) !== '127.0.0.1' || !empty($config['pConnect'])
    || !empty($config['DSN']) || !empty($config['failover'])) {
    throw new RuntimeException('Evaluation race worker requires the verified disposable MySQL schema.');
}

config('Database')->tests = $config;
config('Database')->default = $config;
config('Database')->defaultGroup = 'tests';
$db = \Config\Database::connect($config, false);
$actual = $db->query('SELECT DATABASE() AS name')->getRowArray()['name'] ?? null;
if ($actual !== $config['database']) {
    throw new RuntimeException('Evaluation race worker database identity mismatch.');
}
$db->query('SET SESSION innodb_lock_wait_timeout=5');
\App\Services\CurrentTenant::set((int) ($job['tenant_id'] ?? 1));

// Pre-warm service, encryption key, and schema queries BEFORE hitting the GO barrier so all
// workers race tightly on the redemption transaction itself.
$service = new \App\Services\Guidance\GuidanceServiceEvaluationService(db: $db);

echo "READY\n";
flush();
fgets(STDIN);

try {
    $saved = $service->submitEvaluation(
        (string) $job['raw_token'],
        (array) $job['payload'],
        (int) ($job['tenant_id'] ?? 1),
        (array) $job['actor']
    );
    echo json_encode([
        'status'        => 'redeemed',
        'evaluation_id' => (int) ($saved['evaluation_id'] ?? $saved['id'] ?? 0),
    ], JSON_THROW_ON_ERROR) . "\n";
} catch (\DomainException $e) {
    echo json_encode([
        'status' => $e->getCode() === 409 ? 'conflict_409' : 'domain_other',
        'code'   => (int) $e->getCode(),
    ], JSON_THROW_ON_ERROR) . "\n";
} catch (\Throwable $error) {
    fwrite(STDERR, get_class($error) . ' (' . $error->getCode() . '): ' . $error->getMessage() . "\n");
    echo json_encode(['status' => 'error'], JSON_THROW_ON_ERROR) . "\n";
}
