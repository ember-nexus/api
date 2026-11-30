<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * Thrown by the handler of a queue message if the problem is not the message's fault but a missing resource which
 * affects every message (e.g. unreachable storage): the message is put back unchanged, without counting the attempt as
 * a failed try, and the consumer stops, so that the next run of the job continues after some time.
 */
class QueueConsumerStopException extends RuntimeException
{
}
