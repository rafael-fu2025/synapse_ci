<?php

declare(strict_types=1);

namespace App\Services\Queue\Jobs;

use App\Services\Push\PushPublisher;
use App\Services\Queue\JobInterface;
use Closure;
use CodeIgniter\Database\BaseConnection;

/**
 * Delivers mobile push notifications asynchronously in bounded chunks (`CHUNK_SIZE = 8`),
 * removing the 8-recipient loss ceiling on large tenant announcements without lengthening
 * synchronous web writes (Phase 2 / PERF-01).
 */
final class PushFanoutJob implements JobInterface
{
    public const QUEUE = 'notifications';
    public const CHUNK_SIZE = 8;

    private ?Closure $publisherFactory;

    /**
     * @param null|callable(BaseConnection): PushPublisher $publisherFactory
     */
    public function __construct(?callable $publisherFactory = null)
    {
        $this->publisherFactory = $publisherFactory !== null
            ? Closure::fromCallable($publisherFactory)
            : null;
    }

    public function handle(int $tenantId, array $payload, BaseConnection $db): void
    {
        $rawIds = $payload['notification_ids'] ?? [];
        if (! is_array($rawIds) || $rawIds === []) {
            return;
        }

        $ids = array_values(array_unique(array_filter(
            array_map('intval', $rawIds),
            static fn (int $id): bool => $id > 0
        )));

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            $publisher = $this->publisherFactory !== null
                ? ($this->publisherFactory)($db)
                : new PushPublisher(db: $db);
            $publisher->publishCommitted($tenantId, $chunk);
        }
    }
}
