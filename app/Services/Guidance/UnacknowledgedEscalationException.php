<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use DomainException;

/**
 * Thrown when closing an intake referral or counseling case while a crisis safety escalation
 * has not yet been acknowledged by a supervisor.
 */
final class UnacknowledgedEscalationException extends DomainException
{
}
