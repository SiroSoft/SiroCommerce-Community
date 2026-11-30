<?php

declare(strict_types=1);

namespace App\Extensions\Siro\GdprRequests;

/**
 * Thrown when a second open request of the same type already exists for
 * the requester (SPEC §3.1 dedupe). The controller maps it to 422 with
 * the existing request id in the message.
 */
final class DuplicateRequestException extends \InvalidArgumentException
{
}
