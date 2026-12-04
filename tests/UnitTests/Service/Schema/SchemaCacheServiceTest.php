<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Factory\Type\RedisKeyFactory;
use App\Service\Schema\SchemaCacheService;
use DateTimeImmutable;
use DateTimeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\NullLogger;
use RuntimeException;

#[Small]
#[CoversClass(SchemaCacheService::class)]
class SchemaCacheServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string KEY = 'schema-generation';

    /** @var ObjectProphecy<RedisClient> */
    private ObjectProphecy $redis;
    /** @var array<string, string> */
    private array $redisData = [];
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/ember-nexus-schema-cache-service-test-'.bin2hex(random_bytes(6));
        $this->redisData = [];
        $this->redis = $this->prophesize(RedisClient::class);
        $test = $this;
        $this->redis->get(Argument::type('string'))->will(fn (array $args) => $test->redisData[$args[0]] ?? null);
        $this->redis->setnx(Argument::type('string'), Argument::type('string'))->will(function (array $args) use ($test) {
            if (isset($test->redisData[$args[0]])) {
                return 0;
            }
            $test->redisData[$args[0]] = $args[1];

            return 1;
        });
        $this->redis->incr(Argument::type('string'))->will(fn (array $args) => (int) ($test->redisData[$args[0]] = (string) ((int) $test->redisData[$args[0]] + 1)));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/schemas/*') ?: [] as $file) {
            unlink($file);
        }
        is_dir($this->directory.'/schemas') && rmdir($this->directory.'/schemas');
        is_dir($this->directory) && rmdir($this->directory);
    }

    private function createService(int $buildWaitInMilliseconds = 0): SchemaCacheService
    {
        return new SchemaCacheService($this->redis->reveal(), new RedisKeyFactory(), new NullLogger(), $this->directory, $buildWaitInMilliseconds);
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_map('basename', glob($this->directory.'/schemas/schemas-*.cache') ?: []);
    }

    public function testTheGenerationStartsAtATimeBasedValue(): void
    {
        $generation = $this->createService()->getGeneration();

        $this->assertGreaterThan(1_700_000_000_000, $generation);
        $this->assertSame((string) $generation, $this->redisData[self::KEY]);
    }

    public function testTheGenerationIsReadOncePerRequest(): void
    {
        $this->redisData[self::KEY] = '5';
        $service = $this->createService();

        $this->assertSame(5, $service->getGeneration());
        $this->redisData[self::KEY] = '6';
        $this->assertSame(5, $service->getGeneration());
        $service->reset();
        $this->assertSame(6, $service->getGeneration());
    }

    public function testInvalidatingIncrementsTheGeneration(): void
    {
        $this->redisData[self::KEY] = '5';
        $service = $this->createService();
        $this->assertSame(5, $service->getGeneration());

        $service->invalidate();

        $this->assertSame(6, $service->getGeneration());
    }

    public function testInvalidatingWithoutACounterDoesNotRestartAtOne(): void
    {
        $this->createService()->invalidate();

        $this->assertGreaterThan(1_700_000_000_000, (int) $this->redisData[self::KEY]);
    }

    public function testTheFileIsBuiltOnceAndReadByOthers(): void
    {
        $this->redisData[self::KEY] = '5';
        $builds = 0;
        $builder = function () use (&$builds): array {
            ++$builds;

            return ['Book' => ['name' => 'Book']];
        };

        $this->assertSame(['Book' => ['name' => 'Book']], $this->createService()->getSchemas($builder));
        $this->assertSame(['Book' => ['name' => 'Book']], $this->createService()->getSchemas($builder));

        $this->assertSame(1, $builds);
        $this->assertSame(['schemas-5.cache'], $this->files());
    }

    public function testSchemasAreReadOncePerRequest(): void
    {
        $this->redisData[self::KEY] = '5';
        $service = $this->createService();
        $service->getSchemas(static fn (): array => ['A' => []]);

        $this->assertSame(['A' => []], $service->getSchemas(static fn (): array => throw new RuntimeException('not expected')));
    }

    public function testAnEmptyFileMeansThatThereAreNoSchemas(): void
    {
        $this->redisData[self::KEY] = '5';
        $service = $this->createService();

        $this->assertSame([], $service->getSchemas(static fn (): array => []));
        $this->assertSame([], $this->createService()->getSchemas(static fn (): array => throw new RuntimeException('not expected')));
    }

    public function testANewGenerationBuildsANewFileAndRemovesOlderOnes(): void
    {
        $this->redisData[self::KEY] = '5';
        $this->createService()->getSchemas(static fn (): array => ['Book' => ['v' => 1]]);
        $service = $this->createService();
        $service->invalidate();

        $this->assertSame(['Book' => ['v' => 2]], $service->getSchemas(static fn (): array => ['Book' => ['v' => 2]]));

        $this->assertSame(['schemas-6.cache'], $this->files());
    }

    public function testNewerFilesAreNotRemovedByAnOlderGeneration(): void
    {
        $this->redisData[self::KEY] = '7';
        $this->createService()->getSchemas(static fn (): array => []);
        $this->redisData[self::KEY] = '5';
        $this->createService()->getSchemas(static fn (): array => []);

        $this->assertSame(['schemas-5.cache', 'schemas-7.cache'], $this->files());
    }

    public function testInvalidFilesAreBuiltAgain(): void
    {
        $this->redisData[self::KEY] = '5';
        mkdir($this->directory.'/schemas', 0775, true);
        file_put_contents($this->directory.'/schemas/schemas-5.cache', serialize(['generation' => 4, 'builtAt' => 'x', 'schemas' => []]));

        $this->assertSame(['A' => []], $this->createService()->getSchemas(static fn (): array => ['A' => []]));
    }

    public function testAHeldBuildLockMakesTheCacheUnavailable(): void
    {
        $this->redisData[self::KEY] = '5';
        mkdir($this->directory.'/schemas', 0775, true);
        $other = fopen($this->directory.'/schemas/build.lock', 'c');
        $this->assertNotFalse($other);
        flock($other, LOCK_EX);
        $service = $this->createService(50);

        try {
            $this->assertNull($service->getSchemas(static fn (): array => ['A' => []]));
            $this->assertNull($service->getSchemas(static fn (): array => ['A' => []]), 'not tried again in the same request');
            $this->assertSame([], $this->files());
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
    }

    public function testBuildWhichWasDoneWhileWaitingForTheLockIsUsed(): void
    {
        $this->redisData[self::KEY] = '5';
        $this->createService()->getSchemas(static fn (): array => ['A' => []]);
        // the second process found no file, took the lock and finds the file of the first one
        $this->assertSame(['A' => []], $this->createService()->getSchemas(static fn (): array => throw new RuntimeException('not expected')));
    }

    public function testFailingBuildersMakeTheCacheUnavailable(): void
    {
        $this->redisData[self::KEY] = '5';

        $this->assertNull($this->createService()->getSchemas(static fn (): array => throw new RuntimeException('database is down')));
        $this->assertSame([], $this->files());
    }

    public function testWithoutRedisTheCacheIsUnavailable(): void
    {
        $redis = $this->prophesize(RedisClient::class);
        $redis->get(Argument::any())->willThrow(new RuntimeException('Redis is down'));
        $service = new SchemaCacheService($redis->reveal(), new RedisKeyFactory(), new NullLogger(), $this->directory);

        $this->assertNull($service->getGeneration());
        $this->assertNull($service->getSchemas(static fn (): array => ['A' => []]));
        $this->assertSame(['generation' => null, 'builtAt' => null], $service->getStatus());
    }

    public function testStatusReportsGenerationAndBuildTime(): void
    {
        $this->redisData[self::KEY] = '5';
        $service = $this->createService();
        $this->assertSame(['generation' => 5, 'builtAt' => null], $service->getStatus());

        $service->getSchemas(static fn (): array => []);

        $status = $service->getStatus();
        $this->assertSame(5, $status['generation']);
        $this->assertNotNull($status['builtAt']);
        $this->assertNotFalse(DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $status['builtAt']));
    }

    public function testPurgeRemovesAllFiles(): void
    {
        $this->redisData[self::KEY] = '5';
        $this->createService()->getSchemas(static fn (): array => []);

        $this->createService()->purge();

        $this->assertSame([], $this->files());
    }
}
