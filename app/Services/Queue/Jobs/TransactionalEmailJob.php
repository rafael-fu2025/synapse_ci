<?php

declare(strict_types=1);

namespace App\Services\Queue\Jobs;

use App\Services\Email\TransactionalEmailService;
use App\Services\Queue\JobInterface;
use Closure;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/**
 * Asynchronous background job that delivers RA 10173-safe transactional email notices
 * via `TransactionalEmailService` off the web/API request path.
 */
final class TransactionalEmailJob implements JobInterface
{
    public const QUEUE = 'emails';

    private ?Closure $serviceFactory;

    /**
     * @param null|callable(BaseConnection): TransactionalEmailService $serviceFactory
     */
    public function __construct(?callable $serviceFactory = null)
    {
        $this->serviceFactory = $serviceFactory !== null
            ? Closure::fromCallable($serviceFactory)
            : null;
    }

    public function handle(int $tenantId, array $payload, BaseConnection $db): void
    {
        $eventKind = is_string($payload['event_kind'] ?? null) ? trim($payload['event_kind']) : '';
        if ($eventKind === '' || ! TransactionalEmailService::isSupportedEvent($eventKind)) {
            return;
        }

        $service = $this->serviceFactory !== null
            ? ($this->serviceFactory)($db)
            : new TransactionalEmailService($db);

        $result = $service->send($tenantId, $payload);
        if (($result['sent'] ?? false) === true) {
            return;
        }

        $reason = (string) ($result['reason'] ?? 'unknown_failure');
        if (in_array($reason, TransactionalEmailService::NON_RETRYABLE_REASONS, true)) {
            // Permanent non-error skip (unconfigured SMTP, disabled flag, missing email, unsupported kind).
            return;
        }

        // Transient SMTP/transport error: throw so BackgroundJobQueue retries with backoff and DLQ on exhaustion.
        throw new RuntimeException('Transactional email delivery failed (' . $reason . ').');
    }
}
