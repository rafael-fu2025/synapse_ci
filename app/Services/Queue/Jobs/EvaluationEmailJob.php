<?php

declare(strict_types=1);

namespace App\Services\Queue\Jobs;

use App\Services\Guidance\GuidanceEvaluationDispatchService;
use App\Services\Queue\JobInterface;
use Closure;
use CodeIgniter\Database\BaseConnection;

/**
 * Dispatches post-service evaluation invitation emails asynchronously off the web request thread.
 */
final class EvaluationEmailJob implements JobInterface
{
    public const QUEUE = 'emails';

    private ?Closure $dispatchFactory;

    /**
     * @param null|callable(BaseConnection): GuidanceEvaluationDispatchService $dispatchFactory
     */
    public function __construct(?callable $dispatchFactory = null)
    {
        $this->dispatchFactory = $dispatchFactory !== null
            ? Closure::fromCallable($dispatchFactory)
            : null;
    }

    public function handle(int $tenantId, array $payload, BaseConnection $db): void
    {
        $personId = (int) ($payload['person_id'] ?? 0);
        $issued = is_array($payload['issued'] ?? null) ? $payload['issued'] : [];
        if ($personId < 1 || $issued === []) {
            return;
        }

        $service = $this->dispatchFactory !== null
            ? ($this->dispatchFactory)($db)
            : new GuidanceEvaluationDispatchService($db);

        $baseUrl = isset($payload['base_redeem_url']) && is_string($payload['base_redeem_url'])
            ? $payload['base_redeem_url']
            : null;

        $service->dispatchEmailForIssuedToken($tenantId, $personId, $issued, $baseUrl);
    }
}
