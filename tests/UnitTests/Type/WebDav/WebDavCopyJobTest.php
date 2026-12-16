<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type\WebDav;

use App\Type\Uuid;
use App\Type\WebDav\WebDavCopyItem;
use App\Type\WebDav\WebDavCopyJob;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WebDavCopyJob::class)]
#[CoversClass(WebDavCopyItem::class)]
class WebDavCopyJobTest extends TestCase
{
    public function testJobSurvivesTheQueue(): void
    {
        $items = [
            new WebDavCopyItem(Uuid::generate(), Uuid::generate(), false, true),
            new WebDavCopyItem(Uuid::generate(), Uuid::generate(), true, false, [[0, 1]]),
        ];
        $job = new WebDavCopyJob(Uuid::generate(), Uuid::generate(), 'name', null, $items);

        $pending = new WebDavCopyJob($job->userId, $job->parentId, 'name', Uuid::generate(), $items, true, [WebDavCopyJob::hashLockToken('token')]);

        foreach ([$job, $pending] as $expected) {
            /** @var array<string, mixed> $message */
            $message = \Safe\json_decode(\Safe\json_encode($expected->toMessage()), true);
            $this->assertEquals($expected, WebDavCopyJob::fromMessage($message));
        }
    }

    public function testIncompleteMessageIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WebDavCopyJob::fromMessage(['userId' => Uuid::generate()->toString()]);
    }
}
