<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Lock;

use App\Service\Lock\LockTokenService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Small]
#[CoversClass(LockTokenService::class)]
class LockTokenServiceTest extends TestCase
{
    private const string TOKEN = 'opaquelocktoken:0b6a1a1e-8c0b-4f6c-9d1f-1c2a3b4c5d6e';
    private const string OTHER_TOKEN = 'opaquelocktoken:ffffffff-1111-4222-8333-444444444444';

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function ifHeaderProvider(): array
    {
        return [
            'untagged list' => ['(<'.self::TOKEN.'>)', [self::TOKEN]],
            'tagged list' => ['<http://example.com/webdav/a.txt> (<'.self::TOKEN.'>)', [self::TOKEN]],
            'with entity tag' => ['(<'.self::TOKEN.'> ["abc"])', [self::TOKEN]],
            'several lists' => ['(<'.self::TOKEN.'>) (<'.self::OTHER_TOKEN.'>)', [self::TOKEN, self::OTHER_TOKEN]],
            'duplicates' => ['(<'.self::TOKEN.'>) (<'.self::TOKEN.'>)', [self::TOKEN]],
            'other schemes are ignored' => ['(<urn:uuid:0b6a1a1e-8c0b-4f6c-9d1f-1c2a3b4c5d6e>)', []],
            'entity tags only' => ['(["abc"])', []],
            'empty' => ['', []],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('ifHeaderProvider')]
    public function testGetSubmittedTokens(string $header, array $expected): void
    {
        $request = Request::create('/webdav/a', 'PUT');
        if ('' !== $header) {
            $request->headers->set('If', $header);
        }

        $this->assertSame($expected, (new LockTokenService())->getSubmittedTokens($request));
    }

    public function testVeryLongIfHeaderIsIgnored(): void
    {
        $request = Request::create('/webdav/a', 'PUT');
        $request->headers->set('If', '(<'.self::TOKEN.'>)'.str_repeat(' ', 9000));

        $this->assertSame([], (new LockTokenService())->getSubmittedTokens($request));
    }

    public function testLockTokenHeader(): void
    {
        $service = new LockTokenService();
        $request = Request::create('/webdav/a', 'UNLOCK');
        $this->assertNull($service->getLockTokenHeader($request));

        $request->headers->set('Lock-Token', '<'.self::TOKEN.'>');
        $this->assertSame(self::TOKEN, $service->getLockTokenHeader($request));

        foreach ([self::TOKEN, '<'.self::TOKEN, '<urn:uuid:abc12345>', '<opaquelocktoken:a>', '<opaquelocktoken:abc12345> x'] as $invalid) {
            $request->headers->set('Lock-Token', $invalid);
            $this->assertNull($service->getLockTokenHeader($request), $invalid);
        }
    }

    /**
     * @return array<string, array{string|null, int}>
     */
    public static function timeoutProvider(): array
    {
        return [
            'seconds' => ['Second-120', 120],
            'list, the first one counts' => ['Second-30, Infinite', 30],
            'case insensitive' => ['second-45', 45],
            'infinite' => ['Infinite', 3600],
            'missing' => [null, 3600],
            'garbage' => ['soon', 3600],
        ];
    }

    #[DataProvider('timeoutProvider')]
    public function testRequestedTimeout(?string $header, int $expected): void
    {
        $request = Request::create('/webdav/a', 'LOCK');
        if (null !== $header) {
            $request->headers->set('Timeout', $header);
        }

        $this->assertSame($expected, (new LockTokenService())->getRequestedTimeout($request));
    }
}
