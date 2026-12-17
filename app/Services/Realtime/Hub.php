<?php

declare(strict_types=1);

namespace App\Services\Realtime;

use Config\Realtime;
use Throwable;

/** One process owns all subscriptions. Connections expose send() and destroy(). */
final class Hub
{
    private array $clients = [];
    /** @var array<string, int> */
    private array $connectionsByIp = [];
    private readonly TicketSigner $signer;

    public function __construct(private readonly Realtime $config)
    {
        $config->assertValid();
        $this->signer = new TicketSigner($config->signingKey, $config->ticketTtl);
    }

    public function open(object $connection, ?int $now = null, ?string $remoteIp = null): void
    {
        $now ??= time();
        if (count($this->clients) >= $this->config->maxConnections) {
            $connection->destroy();
            return;
        }

        if ($remoteIp === null && method_exists($connection, 'getRemoteIp')) {
            $remoteIp = (string) $connection->getRemoteIp();
        }
        $ipKey = self::normalizeIp($remoteIp);
        if ($ipKey !== null && $this->config->maxConnectionsPerIp > 0
            && ($this->connectionsByIp[$ipKey] ?? 0) >= $this->config->maxConnectionsPerIp) {
            $connection->destroy();
            return;
        }

        if ($ipKey !== null) {
            $this->connectionsByIp[$ipKey] = ($this->connectionsByIp[$ipKey] ?? 0) + 1;
        }

        $this->clients[spl_object_id($connection)] = [
            'connection' => $connection, 'origin' => null, 'channels' => [],
            'deadline' => $now + $this->config->authTimeout, 'authenticated' => false,
            'ip' => $ipKey, 'msg_window' => $now, 'msg_count' => 0,
        ];
    }

    public function handshake(object $connection, string $origin): bool
    {
        $id = spl_object_id($connection);
        if (! isset($this->clients[$id]) || ! in_array($origin, $this->config->origins(), true)) {
            return false;
        }
        $this->clients[$id]['origin'] = $origin;

        return true;
    }

    public function message(object $connection, string $payload, ?int $now = null): void
    {
        $now ??= time();
        $id = spl_object_id($connection);
        $client = $this->clients[$id] ?? null;
        if ($client === null || $client['origin'] === null || $client['deadline'] <= $now
            || strlen($payload) > $this->config->maxPayloadBytes) {
            $this->disconnect($connection);
            return;
        }

        if ($client['msg_window'] === $now) {
            $this->clients[$id]['msg_count']++;
        } else {
            $this->clients[$id]['msg_window'] = $now;
            $this->clients[$id]['msg_count'] = 1;
        }
        if ($this->clients[$id]['msg_count'] > $this->config->maxMessagesPerSecond) {
            $this->disconnect($connection);
            return;
        }
        try {
            $message = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($message)) {
                throw new \InvalidArgumentException('Invalid message.');
            }
            if (! $client['authenticated']) {
                if (count($message) !== 2 || ($message['type'] ?? null) !== 'authenticate'
                    || ! is_string($message['ticket'] ?? null)) {
                    throw new \InvalidArgumentException('Authentication required.');
                }
                $claims = $this->signer->verify($message['ticket'], $client['origin'], $now);
                if ($claims === null) {
                    throw new \InvalidArgumentException('Invalid ticket.');
                }
                $this->clients[$id]['authenticated'] = true;
                $this->clients[$id]['channels'] = $claims['channels'];
                $this->clients[$id]['deadline'] = $claims['exp'];
                $connection->send('{"type":"ready"}');
                return;
            }
            if ($message === ['type' => 'ping']) {
                $connection->send('{"type":"pong"}');
                return;
            }
        } catch (Throwable $error) {
            // Never expose ticket contents or parsing details to the peer. SafeExceptionLogger records
            // only class/file/line, so it satisfies that constraint while keeping a rejected or
            // malformed handshake diagnosable (CWE-390, CWE-532).
            \App\Services\Logging\SafeExceptionLogger::log($error, 'realtime.hub.message', [], 'warning');
        }
        $this->disconnect($connection);
    }

    public function publish(string $channel, string $event, array $data, ?int $now = null): void
    {
        $json = EventMessage::encode($channel, $event, $data, $this->config->maxPayloadBytes);
        $this->tick($now);
        foreach ($this->clients as $client) {
            if ($client['deadline'] <= ($now ?? time())) {
                $this->disconnect($client['connection']);
                continue;
            }
            if ($client['authenticated'] && in_array($channel, $client['channels'], true)) {
                try {
                    $client['connection']->send($json);
                } catch (Throwable $error) {
                    \App\Services\Logging\SafeExceptionLogger::log($error, 'realtime.hub.send', [], 'warning');
                    $this->disconnect($client['connection']);
                }
            }
        }
    }

    public function tick(?int $now = null): void
    {
        $now ??= time();
        foreach ($this->clients as $client) {
            if ($client['deadline'] <= $now) {
                $this->disconnect($client['connection']);
            }
        }
    }

    public function forget(object $connection): void
    {
        $id = spl_object_id($connection);
        $ip = $this->clients[$id]['ip'] ?? null;
        unset($this->clients[$id]);
        if (is_string($ip) && isset($this->connectionsByIp[$ip])) {
            $this->connectionsByIp[$ip]--;
            if ($this->connectionsByIp[$ip] <= 0) {
                unset($this->connectionsByIp[$ip]);
            }
        }
    }

    private static function normalizeIp(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $packed = @inet_pton(trim($raw));
        if ($packed === false) {
            return trim($raw);
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
            $packed = substr($packed, 12);
        }

        return inet_ntop($packed) ?: trim($raw);
    }

    private function disconnect(object $connection): void
    {
        $this->forget($connection);
        // close() drains the send buffer; expired grants must discard queued data.
        $connection->destroy();
    }
}
