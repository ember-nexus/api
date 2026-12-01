<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Factory\Exception;

use App\Factory\Exception\Client423LockedExceptionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(Client423LockedExceptionFactory::class)]
class Client423LockedExceptionFactoryTest extends TestCase
{
    use ProphecyTrait;

    private function buildFactory(): Client423LockedExceptionFactory
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(
            Argument::is('exception-detail'),
            Argument::is([
                'code' => '423',
                'name' => 'locked',
            ]),
            Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
        )->willReturn('https://mock.dev/123');

        return new Client423LockedExceptionFactory($urlGenerator->reveal());
    }

    public function testCreateFromDetail(): void
    {
        $exception = $this->buildFactory()->createFromDetail('Some detail.');

        $this->assertSame(423, $exception->getStatus());
        $this->assertSame('Locked', $exception->getTitle());
        $this->assertSame('https://mock.dev/123', $exception->getType());
        $this->assertSame('Some detail.', $exception->getDetail());
        $this->assertNull($exception->getInstance());
        $this->assertSame('', $exception->getMessage());
    }

    public function testCreateFromLockedType(): void
    {
        $exception = $this->buildFactory()->createFromLockedType('Place');

        $this->assertSame(423, $exception->getStatus());
        $this->assertSame("Elements of the type 'Place' can't be changed right now, the databases are being prepared for its schema. Try again later.", $exception->getDetail());
    }
}
