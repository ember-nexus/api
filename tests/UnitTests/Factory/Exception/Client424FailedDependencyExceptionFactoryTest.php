<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Factory\Exception;

use App\Factory\Exception\Client424FailedDependencyExceptionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(Client424FailedDependencyExceptionFactory::class)]
class Client424FailedDependencyExceptionFactoryTest extends TestCase
{
    use ProphecyTrait;

    private function buildFactory(): Client424FailedDependencyExceptionFactory
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(
            Argument::is('exception-detail'),
            Argument::is([
                'code' => '424',
                'name' => 'failed-dependency',
            ]),
            Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
        )->willReturn('https://mock.dev/123');

        return new Client424FailedDependencyExceptionFactory($urlGenerator->reveal());
    }

    public function testCreateFromDetail(): void
    {
        $exception = $this->buildFactory()->createFromDetail('Some detail.');

        $this->assertSame(424, $exception->getStatus());
        $this->assertSame('Failed Dependency', $exception->getTitle());
        $this->assertSame('https://mock.dev/123', $exception->getType());
        $this->assertSame('Some detail.', $exception->getDetail());
        $this->assertNull($exception->getInstance());
        $this->assertSame('', $exception->getMessage());
    }
}
