<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Factory\Exception;

use App\Factory\Exception\Client415UnsupportedMediaTypeExceptionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(Client415UnsupportedMediaTypeExceptionFactory::class)]
class Client415UnsupportedMediaTypeExceptionFactoryTest extends TestCase
{
    use ProphecyTrait;

    public function testCreateFromDetail(): void
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator
            ->generate(
                Argument::is('exception-detail'),
                Argument::is([
                    'code' => '415',
                    'name' => 'unsupported-media-type',
                ]),
                Argument::is(UrlGeneratorInterface::ABSOLUTE_URL)
            )
            ->shouldBeCalledOnce()
            ->willReturn('https://mock.dev/415');
        $factory = new Client415UnsupportedMediaTypeExceptionFactory($urlGenerator->reveal());

        $exception = $factory->createFromDetail('some exception detail');

        $this->assertSame(415, $exception->getStatus());
        $this->assertSame('Unsupported Media Type', $exception->getTitle());
        $this->assertSame('https://mock.dev/415', $exception->getType());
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
            ->willReturn('https://mock.dev/415');
        $factory = new Client415UnsupportedMediaTypeExceptionFactory($urlGenerator->reveal());

        $exception = $factory->createFromDetail('some detail', ['foo' => 'bar']);

        $this->assertSame(['foo' => 'bar'], $exception->getAdditionalProperties());
    }
}
