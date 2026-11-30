<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\EntityManager\EventListener;

use App\EventSystem\EntityManager\Event\ElementsCreatedEvent;
use App\EventSystem\EntityManager\EventListener\SchemaForCreatedTypesEventListener;
use App\Exception\Client409ConflictException;
use App\Service\Schema\SchemaService;
use App\Type\ElementKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

#[Small]
#[CoversClass(SchemaForCreatedTypesEventListener::class)]
#[CoversClass(ElementsCreatedEvent::class)]
class SchemaForCreatedTypesEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testEveryCreatedTypeIsEnsured(): void
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->ensureSchemaForType(ElementKind::NODE, 'Data')->shouldBeCalledOnce();
        $schemaService->ensureSchemaForType(ElementKind::RELATION, 'RELATED')->shouldBeCalledOnce();

        $event = new ElementsCreatedEvent(['Data' => ElementKind::NODE, 'RELATED' => ElementKind::RELATION]);
        (new SchemaForCreatedTypesEventListener($schemaService->reveal(), $this->prophesize(LoggerInterface::class)->reveal()))->onElementsCreatedEvent($event);

        $this->assertSame(['Data' => ElementKind::NODE, 'RELATED' => ElementKind::RELATION], $event->getCreatedTypes());
    }

    public function testFailuresDoNotFailTheWrite(): void
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->ensureSchemaForType(ElementKind::NODE, 'Data')->willThrow(new Client409ConflictException('https://example.com/error'));
        $schemaService->ensureSchemaForType(ElementKind::NODE, 'Other')->shouldBeCalledOnce();
        $logger = $this->prophesize(LoggerInterface::class);
        $logger->warning(Argument::type('string'), Argument::type('array'))->shouldBeCalledOnce();

        (new SchemaForCreatedTypesEventListener($schemaService->reveal(), $logger->reveal()))
            ->onElementsCreatedEvent(new ElementsCreatedEvent(['Data' => ElementKind::NODE, 'Other' => ElementKind::NODE]));
        $this->addToAssertionCount(1);
    }
}
