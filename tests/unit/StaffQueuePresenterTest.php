<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Api\StaffQueuePresenter;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class StaffQueuePresenterTest extends TestCase
{
    private function ticket(int $id, string $priority, ?string $created): array
    {
        return [
            'id' => (string) $id, 'ticket_code' => 'C-' . $id,
            'status' => 'waiting', 'priority' => $priority, 'created_at' => $created,
            'called_at' => '2026-11-05 08:01:00', 'started_at' => '2026-11-05 08:02:00',
            'skip_until' => '2026-11-05 08:15:00', 'person_id' => 91,
            'first_name' => 'Private', 'last_name' => 'Person', 'kind' => 'student',
            'mis_id' => 'secret', 'completed_at' => '2026-11-05 08:03:00',
        ];
    }

    public function testWhitelistTimezonesAndExactMetricsExcludeHeldAndInvalidAges(): void
    {
        $board = [
            'waiting' => [
                $this->ticket(1, 'routine', '2026-11-04 23:59:00'),
                $this->ticket(2, 'urgent', '2026-11-05 00:00:00'),
                $this->ticket(3, 'emergency', '2026-11-05 00:01:00'), // future
                $this->ticket(4, 'routine', '2026-02-30 12:00:00'),
                $this->ticket(5, 'routine', null),
                $this->ticket(6, 'routine', 'tomorrow'),
            ],
            'called' => [$this->ticket(7, 'urgent', '2026-11-04 23:00:00')],
            'in_consultation' => [$this->ticket(8, 'emergency', '2026-11-04 23:00:00')],
            'skipped' => [$this->ticket(9, 'emergency', '2026-11-04 23:00:00')],
            'done' => [$this->ticket(10, 'routine', '2026-11-04 23:00:00')],
            'no_show' => [$this->ticket(11, 'routine', '2026-11-04 23:00:00')],
            'counts' => ['total' => 11, 'skipped' => 1],
        ];
        $result = (new StaffQueuePresenter())->present('clinic', $board, new DateTimeImmutable('2026-11-05T08:00:00+08:00'));
        self::assertSame($board['counts'], $result['counts']);
        self::assertSame(['waiting', 'called', 'in_consultation', 'skipped'], array_keys($result['tickets']));
        self::assertSame([
            'active' => 8,
            'priority_mix' => ['routine' => 4, 'urgent' => 2, 'emergency' => 2],
            'waiting_age' => ['sample_count' => 2, 'total_seconds' => 60, 'oldest_seconds' => 60, 'average_seconds' => 30],
        ], $result['metrics']);
        $ticket = $result['tickets']['waiting'][0];
        self::assertSame(['id', 'ticket_code', 'status', 'priority', 'created_at', 'called_at', 'started_at', 'skip_until'], array_keys($ticket));
        self::assertSame(1, $ticket['id']);
        self::assertSame('2026-11-04T23:59:00+00:00', $ticket['created_at']);
        self::assertSame('2026-11-05T08:01:00+08:00', $ticket['called_at']);
        self::assertSame('2026-11-05T08:02:00+08:00', $ticket['started_at']);
        self::assertSame('2026-11-05T08:15:00+08:00', $ticket['skip_until']);
        self::assertNull($result['tickets']['waiting'][3]['created_at']);
        self::assertNull($result['tickets']['waiting'][5]['created_at']);
    }

    public function testEmptyAndHeldOnlyBoardsHaveUnknownNotZeroWait(): void
    {
        foreach ([[], [$this->ticket(1, 'urgent', '2026-11-04 23:59:00')]] as $held) {
            $result = (new StaffQueuePresenter())->present('guidance', ['skipped' => $held, 'counts' => []], new DateTimeImmutable('2026-11-05T08:00:00+08:00'));
            self::assertSame([
                'active' => 0,
                'priority_mix' => ['routine' => 0, 'urgent' => 0, 'emergency' => 0],
                'waiting_age' => ['sample_count' => 0, 'total_seconds' => 0, 'oldest_seconds' => null, 'average_seconds' => null],
            ], $result['metrics']);
        }
    }
}
