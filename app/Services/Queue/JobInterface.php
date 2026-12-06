<?php

declare(strict_types=1);

namespace App\Services\Queue;

use CodeIgniter\Database\BaseConnection;

/**
 * Contract for asynchronous background jobs processed by `BackgroundJobQueue` / `php spark queue:work`.
 */
interface JobInterface
{
    /**
     * Execute the job inside the claimed tenant context.
     *
     * @param array<string, mixed> $payload
     */
    public function handle(int $tenantId, array $payload, BaseConnection $db): void;
}
