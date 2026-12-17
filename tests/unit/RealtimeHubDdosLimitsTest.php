<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Realtime\Hub;
use App\Services\Realtime\TicketSigner;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Realtime;
use InvalidArgumentException;

final class RealtimeHubDdosLimitsTest extends CIUnitTestCase
{
    private function makeConfig(): Realtime
    {
        $config = new Realtime();
        $config->enabled = true;
        $config->signingKey = str_repeat('a', 64);
        $config->publishKey = str_repeat('b', 64);
        $config->allowedOrigins = 'http://localhost:8080';
        $config->maxConnections = 10;
        $config->maxConnectionsPerIp = 2;
        $config->maxMessagesPerSecond = 3;

        return $config;
    }

    private function fakeConnection(string $ip): object
    {
        return new class ($ip) {
            public bool $destroyed = false;
            /** @var list<string> */
            public array $sent = [];

            public function __construct(private string $ip)
            {
            }

            public function getRemoteIp(): string
            {
                return $this->ip;
            }

            public function send(string $payload): void
            {
                $this->sent[] = $payload;
            }

            public function destroy(): void
            {
                $this->destroyed = true;
            }
        };
    }

    public function testPerIpConnectionCapBlocksAbuserWithoutBlockingOtherIps(): void
    {
        $hub = new Hub($this->makeConfig());

        $c1 = $this->fakeConnection('203.0.113.5');
        $c2 = $this->fakeConnection('::ffff:203.0.113.5'); // Same IPv4 via IPv6 mapping
        $c3 = $this->fakeConnection('203.0.113.5');
        $other = $this->fakeConnection('198.51.100.8');

        $hub->open($c1, 1000);
        $hub->open($c2, 1000);
        $hub->open($c3, 1000);
        $hub->open($other, 1000);

        $this->assertFalse($c1->destroyed);
        $this->assertFalse($c2->destroyed);
        $this->assertTrue($c3->destroyed, 'Third connection from same IP must be rejected.');
        $this->assertFalse($other->destroyed, 'Connection from another IP must still be admitted.');

        // Closing one connection frees a slot for that IP.
        $hub->forget($c1);
        $c4 = $this->fakeConnection('203.0.113.5');
        $hub->open($c4, 1001);
        $this->assertFalse($c4->destroyed);
    }

    public function testMessageRateLimitDisconnectsFloodingClient(): void
    {
        $config = $this->makeConfig();
        $hub = new Hub($config);
        $conn = $this->fakeConnection('203.0.113.9');

        $hub->open($conn, 1000);
        $this->assertTrue($hub->handshake($conn, 'http://localhost:8080'));

        $signer = new TicketSigner($config->signingKey, $config->ticketTtl);
        $ticket = $signer->issue(['private.tenant.1.user.42'], 'http://localhost:8080', 1000);

        // Message 1 in second 1000: authenticate
        $hub->message($conn, json_encode(['type' => 'authenticate', 'ticket' => $ticket], JSON_THROW_ON_ERROR), 1000);
        // Messages 2 and 3 in second 1000: pings within maxMessagesPerSecond=3
        $hub->message($conn, '{"type":"ping"}', 1000);
        $hub->message($conn, '{"type":"ping"}', 1000);
        $this->assertFalse($conn->destroyed);
        $this->assertCount(3, $conn->sent);

        // Next second resets window
        $hub->message($conn, '{"type":"ping"}', 1001);
        $hub->message($conn, '{"type":"ping"}', 1001);
        $hub->message($conn, '{"type":"ping"}', 1001);
        $this->assertFalse($conn->destroyed);

        // 4th message in same second 1001 exceeds limit -> disconnected
        $hub->message($conn, '{"type":"ping"}', 1001);
        $this->assertTrue($conn->destroyed);
    }

    public function testConfigValidationRejectsOutOfRangeDdosLimits(): void
    {
        $config = $this->makeConfig();
        $config->maxMessagesPerSecond = 0;

        $this->expectException(InvalidArgumentException::class);
        $config->assertValid();
    }
}
