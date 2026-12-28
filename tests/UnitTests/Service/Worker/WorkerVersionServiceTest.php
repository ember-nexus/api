<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Worker;

use App\Service\Worker\WorkerVersionService;
use App\Type\RedisPrefixType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(WorkerVersionService::class)]
class WorkerVersionServiceTest extends TestCase
{
    use ProphecyTrait;

    public function testAMissingCounterStartsAtTheCurrentTime(): void
    {
        $key = RedisPrefixType::WORKERS_RULES_VERSION->value;
        $before = (int) (microtime(true) * 1000);
        $seed = null;
        $redis = $this->prophesize(RedisClient::class);
        $redis->get($key)->will(function () use (&$seed): ?string {
            return $seed;
        });
        $redis->setnx($key, Argument::type('string'))->will(function (array $arguments) use (&$seed): int {
            $seed ??= $arguments[1];

            return 1;
        });

        $version = (new WorkerVersionService($redis->reveal()))->getVersion();

        self::assertGreaterThanOrEqual($before, $version);
    }
}
