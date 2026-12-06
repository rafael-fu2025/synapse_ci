<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Queue\BackgroundJobQueue;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Processes persistent MariaDB background jobs (`background_jobs`) and moves exhausted failures
 * into `background_jobs_failed` (DLQ).
 */
final class QueueWork extends BaseCommand
{
    protected $group       = 'Queue';
    protected $name        = 'queue:work';
    protected $description = 'Process queued background jobs (push fanout, evaluation & transactional emails, default).';
    protected $usage       = 'queue:work [queues] [--once] [--max-jobs=N] [--sleep=S] [--stop-when-empty=0|1]';
    protected $arguments   = [
        'queues' => 'Comma-separated queue names in priority order (default: notifications,emails,default).',
    ];
    protected $options     = [
        '--once'            => 'Process at most a single job and exit.',
        '--max-jobs'        => 'Maximum number of jobs to process before exiting (0 = unlimited).',
        '--sleep'           => 'Seconds to sleep when idle in daemon mode (default: 1).',
        '--stop-when-empty' => 'Exit when queues drain (1 = yes [default], 0 = daemon loop).',
    ];

    public function run(array $params): int
    {
        $rawQueues = (string) ($params[0] ?? 'notifications,emails,default');
        $queues = array_values(array_filter(array_map('trim', explode(',', $rawQueues))));
        if ($queues === []) {
            $queues = ['notifications', 'emails', 'default'];
        }

        $once = CLI::getOption('once') !== null;
        $maxJobs = $once ? 1 : max(0, (int) (CLI::getOption('max-jobs') ?? 0));
        $sleep = max(1, (int) (CLI::getOption('sleep') ?? 1));
        $stopOpt = CLI::getOption('stop-when-empty');
        $stopWhenEmpty = $once || $stopOpt === null || ! in_array(strtolower((string) $stopOpt), ['0', 'false', 'no'], true);

        $worker = new BackgroundJobQueue();
        if (! $worker->isReady()) {
            CLI::error('Background job queue tables are not migrated. Run `php spark migrate --all` first.');

            return EXIT_ERROR;
        }

        $stats = $worker->work($queues, $maxJobs, $stopWhenEmpty, $sleep);
        CLI::write(sprintf(
            'queue:work finished — processed=%d completed=%d requeued=%d dlq=%d',
            $stats['processed'],
            $stats['completed'],
            $stats['requeued'],
            $stats['dlq']
        ), 'green');

        return EXIT_SUCCESS;
    }
}
