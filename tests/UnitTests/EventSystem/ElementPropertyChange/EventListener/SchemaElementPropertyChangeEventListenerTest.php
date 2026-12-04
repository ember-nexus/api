<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\SchemaElementPropertyChangeEventListener;
use App\Exception\Client403ForbiddenException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(SchemaElementPropertyChangeEventListener::class)]
class SchemaElementPropertyChangeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function createListener(): SchemaElementPropertyChangeEventListener
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new SchemaElementPropertyChangeEventListener(new Client403ForbiddenExceptionFactory($urlGenerator->reveal()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function managedLabels(): iterable
    {
        yield 'schema' => ['Schema'];
        yield 'revision' => ['SchemaRevision'];
        yield 'migration' => ['Migration'];
        yield 'revision relation' => ['HAS_REVISION'];
        yield 'migration relation' => ['HAS_MIGRATION'];
    }

    #[DataProvider('managedLabels')]
    public function testManagedNodesCanNotBeChanged(string $label): void
    {
        $this->expectException(Client403ForbiddenException::class);
        $this->createListener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent($label, null, ['name' => 'x']));
    }

    public function testOtherTypesAreNotTouched(): void
    {
        $this->createListener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Data', null, ['name' => 'x']));
        $this->createListener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('HAS_TAG', null, []));
        $this->addToAssertionCount(1);
    }
}
