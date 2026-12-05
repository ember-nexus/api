<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * Returned as the failure of a single message by the handler of {@see \App\Service\QueueService::consumeQueueInBatches()}
 * if the message could not be worked on for now, without being at fault (e.g. a rate limited or slow external API):
 * the message is put back unchanged at the end of the run, without counting the attempt as a failed try, and the
 * consumption continues with the next messages.
 */
class QueueMessageDeferredException extends RuntimeException
{
}
