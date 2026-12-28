<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Service\IdempotencyKeyService;
use App\Service\IdempotencyResponseStore;
use App\Service\RequestContentService;
use App\Type\IdempotencyRecord;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

#[Small]
#[CoversClass(IdempotencyKeyService::class)]
class IdempotencyKeyServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string USER_ID = '02IiNr0G8viOVKjn71oeH0BK5KarxzLjlnY4f';
    private const string KEY = 'a-key-of-enough-length';

    private function createService(?RedisClient $redisClient = null, ?IdempotencyResponseStore $store = null): IdempotencyKeyService
    {
        $exceptionFactory = $this->prophesize(Client400BadContentExceptionFactory::class);
        $exceptionFactory->createFromDetail(Argument::type('string'))->will(
            fn (array $args) => new Client400BadContentException('type', detail: $args[0])
        );
        $requestContentService = $this->prophesize(RequestContentService::class);
        $requestContentService->getContent(Argument::type(Request::class))->will(
            fn (array $args) => $args[0]->getContent()
        );

        return new IdempotencyKeyService(
            $redisClient ?? $this->prophesize(RedisClient::class)->reveal(),
            new RedisKeyFactory(),
            $requestContentService->reveal(),
            $store ?? $this->prophesize(IdempotencyResponseStore::class)->reveal(),
            $this->prophesize(LoggerInterface::class)->reveal(),
            $exceptionFactory->reveal()
        );
    }

    private function createRequest(?string $header): Request
    {
        $request = Request::create('/', 'POST');
        if (null !== $header) {
            $request->headers->set('Idempotency-Key', $header);
        }

        return $request;
    }

    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function validKeyProvider(): array
    {
        return [
            'no header' => [null, null],
            'quoted' => ['"'.self::KEY.'"', self::KEY],
            'escaped characters' => ['"a \\"quoted\\" \\\\ key"', 'a "quoted" \\ key'],
            'shortest' => ['"'.str_repeat('a', 16).'"', str_repeat('a', 16)],
            'longest' => ['"'.str_repeat('a', 128).'"', str_repeat('a', 128)],
        ];
    }

    #[DataProvider('validKeyProvider')]
    public function testValidKeys(?string $header, ?string $expected): void
    {
        $this->assertSame($expected, $this->createService()->getKeyFromRequest($this->createRequest($header)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidKeyProvider(): array
    {
        return [
            'too short' => ['"'.str_repeat('a', 15).'"'],
            'too long' => ['"'.str_repeat('a', 129).'"'],
            'empty' => [''],
            'unterminated string' => ['"'.self::KEY],
            'list' => ['"'.self::KEY.'", "'.self::KEY.'"'],
            'unquoted' => [self::KEY],
            'with parameter' => ['"'.self::KEY.'";a=1'],
            'not ascii' => ['"ä-key-of-enough-length"'],
            'invalid escape' => ['"a\\key-of-enough-length"'],
        ];
    }

    #[DataProvider('invalidKeyProvider')]
    public function testInvalidKeys(string $header): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->createService()->getKeyFromRequest($this->createRequest($header));
    }

    public function testFingerprintDependsOnMethodPathBodyAndHeaders(): void
    {
        $service = $this->createService();
        $request = static fn (string $method = 'POST', string $uri = '/', string $body = 'a', array $server = []): Request => Request::create($uri, $method, server: $server, content: $body);
        $fingerprint = $service->getFingerprint($request(), true);

        $this->assertSame($fingerprint, $service->getFingerprint($request(), true));
        $this->assertSame($fingerprint, $service->getFingerprint($request(server: ['HTTP_IF_MATCH' => '"etag"']), true));
        $this->assertNotSame($fingerprint, $service->getFingerprint($request('PUT'), true));
        $this->assertNotSame($fingerprint, $service->getFingerprint($request(uri: '/other'), true));
        $this->assertNotSame($fingerprint, $service->getFingerprint($request(uri: '/?a=1'), true));
        $this->assertNotSame($fingerprint, $service->getFingerprint($request(body: 'b'), true));
        $this->assertNotSame($fingerprint, $service->getFingerprint($request(server: ['HTTP_PREFER' => 'orphans=reject']), true));
    }

    public function testFingerprintWithoutBodyUsesItsLength(): void
    {
        $service = $this->createService();
        $request = static fn (string $body): Request => Request::create('/', 'POST', server: ['CONTENT_LENGTH' => (string) strlen($body)], content: $body);

        $this->assertSame($service->getFingerprint($request('ab'), false), $service->getFingerprint($request('cd'), false));
        $this->assertNotSame($service->getFingerprint($request('ab'), false), $service->getFingerprint($request('abc'), false));
    }

    private function hashKey(): string
    {
        return hash('sha256', self::USER_ID.':'.self::KEY);
    }

    private function lockKey(): string
    {
        return 'lock:idempotency:'.$this->hashKey();
    }

    public function testReserveReturnsNullForAnUnknownKey(): void
    {
        $redisClient = $this->prophesize(RedisClient::class);
        $redisClient->__call('set', [$this->lockKey(), 'fingerprint', 'PX', Argument::any(), 'NX'])->willReturn('OK')->shouldBeCalledOnce();
        $redisClient->__call('del', [Argument::any()])->shouldNotBeCalled();
        $store = $this->prophesize(IdempotencyResponseStore::class);
        $store->find($this->hashKey())->willReturn(null)->shouldBeCalledOnce();

        $this->assertNull($this->createService($redisClient->reveal(), $store->reveal())->reserve(Uuid::fromString(self::USER_ID), self::KEY, 'fingerprint'));
    }

    public function testStoredResponseIsReturnedAndTheLockReleased(): void
    {
        $record = new IdempotencyRecord('fingerprint', 201);
        $redisClient = $this->prophesize(RedisClient::class);
        $redisClient->__call('set', [Argument::cetera()])->willReturn('OK');
        $redisClient->__call('del', [[$this->lockKey()]])->shouldBeCalledOnce();
        $store = $this->prophesize(IdempotencyResponseStore::class);
        $store->find($this->hashKey())->willReturn($record);

        $this->assertSame($record, $this->createService($redisClient->reveal(), $store->reveal())->reserve(Uuid::fromString(self::USER_ID), self::KEY, 'fingerprint'));
    }

    public function testFailedLookupReleasesTheLock(): void
    {
        $redisClient = $this->prophesize(RedisClient::class);
        $redisClient->__call('set', [Argument::cetera()])->willReturn('OK');
        $redisClient->__call('del', [[$this->lockKey()]])->shouldBeCalledOnce();
        $store = $this->prophesize(IdempotencyResponseStore::class);
        $store->find(Argument::any())->willThrow(new RuntimeException('S3 is down'));

        $this->expectException(RuntimeException::class);

        $this->createService($redisClient->reveal(), $store->reveal())->reserve(Uuid::fromString(self::USER_ID), self::KEY, 'fingerprint');
    }

    public function testRunningRequestIsReportedWithItsFingerprint(): void
    {
        $redisClient = $this->prophesize(RedisClient::class);
        $redisClient->__call('set', [Argument::cetera()])->willReturn(null);
        $redisClient->__call('get', [$this->lockKey()])->willReturn('other');
        $store = $this->prophesize(IdempotencyResponseStore::class);
        $store->find(Argument::any())->shouldNotBeCalled();

        $record = $this->createService($redisClient->reveal(), $store->reveal())->reserve(Uuid::fromString(self::USER_ID), self::KEY, 'fingerprint');

        $this->assertNotNull($record);
        $this->assertFalse($record->isCompleted());
        $this->assertSame('other', $record->getFingerprint());
    }

    public function testCompleteStoresTheResponseAndReleasesTheLock(): void
    {
        $record = new IdempotencyRecord('fingerprint', 201);
        $redisClient = $this->prophesize(RedisClient::class);
        $redisClient->__call('del', [[$this->lockKey()]])->shouldBeCalledOnce();
        $store = $this->prophesize(IdempotencyResponseStore::class);
        $store->save($this->hashKey(), $record)->shouldBeCalledOnce();

        $this->createService($redisClient->reveal(), $store->reveal())->complete(Uuid::fromString(self::USER_ID), self::KEY, $record);
    }

    public function testFailingStorageDoesNotFailTheRequest(): void
    {
        $redisClient = $this->prophesize(RedisClient::class);
        $redisClient->__call('del', [[$this->lockKey()]])->shouldBeCalledOnce();
        $store = $this->prophesize(IdempotencyResponseStore::class);
        $store->save(Argument::cetera())->willThrow(new RuntimeException('S3 is down'));

        $this->createService($redisClient->reveal(), $store->reveal())->complete(Uuid::fromString(self::USER_ID), self::KEY, new IdempotencyRecord('fingerprint', 201));
    }

    public function testReleaseDeletesTheLock(): void
    {
        $redisClient = $this->prophesize(RedisClient::class);
        $redisClient->__call('del', [[$this->lockKey()]])->shouldBeCalledOnce();

        $this->createService($redisClient->reveal())->release(Uuid::fromString(self::USER_ID), self::KEY);
    }
}
