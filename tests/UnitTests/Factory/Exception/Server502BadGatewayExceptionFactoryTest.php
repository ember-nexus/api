<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Factory\Exception;

use App\Factory\Exception\Server502BadGatewayExceptionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(Server502BadGatewayExceptionFactory::class)]
class Server502BadGatewayExceptionFactoryTest extends TestCase
{
    use ProphecyTrait;

    public function testCreateFromDetail(): void
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(
                Argument::is('exception-detail'),
                Argument::is([
                    'code' => '502',
                    'name' => 'bad-gateway',
                ]),
                Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
            )
            ->shouldBeCalledOnce()
            ->willReturn('https://mock.dev/502');
        $factory = new Server502BadGatewayExceptionFactory($urlGenerator->reveal());

        $exception = $factory->createFromDetail('some exception detail');

        $this->assertSame(502, $exception->getStatus());
        $this->assertSame('Bad Gateway', $exception->getTitle());
        $this->assertSame('https://mock.dev/502', $exception->getType());
        $this->assertSame('some exception detail', $exception->getDetail());
        $this->assertNull($exception->getInstance());
        $this->assertSame('', $exception->getMessage());
        $this->assertNull($exception->getPrevious());
        $this->assertSame([], $exception->getAdditionalProperties());
        $this->assertSame([], $exception->getHeaders());
    }

    public function testCreateFromDetailWithAdditionalProperties(): void
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(Argument::cetera())
            ->willReturn('https://mock.dev/502');
        $factory = new Server502BadGatewayExceptionFactory($urlGenerator->reveal());

        $exception = $factory->createFromDetail('some detail', ['foo' => 'bar']);

        $this->assertSame(['foo' => 'bar'], $exception->getAdditionalProperties());
    }
}
