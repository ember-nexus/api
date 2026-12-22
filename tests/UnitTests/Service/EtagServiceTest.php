<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\EventSystem\Etag\Event\ChildrenCollectionEtagEvent;
use App\EventSystem\Etag\Event\ElementEtagEvent;
use App\EventSystem\Etag\Event\FileEtagEvent;
use App\EventSystem\Etag\Event\IndexCollectionEtagEvent;
use App\EventSystem\Etag\Event\MigrationCollectionEtagEvent;
use App\EventSystem\Etag\Event\ParentsCollectionEtagEvent;
use App\EventSystem\Etag\Event\RelatedCollectionEtagEvent;
use App\EventSystem\Etag\Event\SchemaCollectionEtagEvent;
use App\EventSystem\Etag\Event\SchemaRevisionsCollectionEtagEvent;
use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\CapabilityService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementTypeService;
use App\Service\EtagService;
use App\Service\ResponsePreferenceService;
use App\Service\Schema\SchemaService;
use App\Service\Worker\WorkerService;
use App\Type\AccessType;
use App\Type\ElementKind;
use App\Type\Etag;
use App\Type\EtagType;
use App\Type\Schema\SchemaDefinition;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

#[Small]
#[CoversClass(EtagService::class)]
class EtagServiceTest extends TestCase
{
    use ProphecyTrait;

    private function createAccessCheckerWithAccess(bool $hasAccess, ?AccessType $expectedAccessType = null): AccessChecker
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasAccessToElement(Argument::any(), Argument::any(), $expectedAccessType ?? Argument::any())->willReturn($hasAccess);

        return $accessChecker->reveal();
    }

    private function createGuard(AccessChecker $accessChecker): ElementAccessGuardService
    {
        $forbiddenFactory = $this->prophesize(Client403ForbiddenExceptionFactory::class);
        $forbiddenFactory->createFromTemplate()->willReturn(new Client403ForbiddenException('type'));

        return new ElementAccessGuardService($accessChecker, $forbiddenFactory->reveal(), $this->createNotFoundFactory());
    }

    private function createNotFoundFactory(): Client404NotFoundExceptionFactory
    {
        $factory = $this->prophesize(Client404NotFoundExceptionFactory::class);
        $factory->createFromTemplate()->willReturn(new Client404NotFoundException('type'));

        return $factory->reveal();
    }

    private function createAuthProviderWithUser(): AuthProvider
    {
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::fromString('02IiNr0G8viOVKjTVopQ38JnV8PxJrftZpRV7'));

        return $authProvider->reveal();
    }

    public function testMissingAccessThrowsNotFoundAndDoesNotCalculateEtag(): void
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $eventDispatcher->dispatch(Argument::any())->shouldNotBeCalled();

        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($this->createAccessCheckerWithAccess(false)),
            $this->prophesize(SchemaService::class)->reveal(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->prophesize(CapabilityService::class)->reveal(),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $this->expectException(Client404NotFoundException::class);
        $etagService->setCurrentRequestEtagFromRequestAndEtagType(
            new Request(attributes: ['id' => '02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP']),
            EtagType::ELEMENT
        );
    }

    public function testRequiredAccessTypeDependsOnMethodAndEtagType(): void
    {
        $cases = [
            ['GET', EtagType::ELEMENT, AccessType::READ],
            ['HEAD', EtagType::FILE, AccessType::READ],
            ['PATCH', EtagType::ELEMENT, AccessType::UPDATE],
            ['DELETE', EtagType::ELEMENT, AccessType::DELETE],
            ['DELETE', EtagType::FILE, AccessType::UPDATE],
            ['POST', EtagType::FILE, AccessType::UPDATE],
        ];
        foreach ($cases as [$method, $etagType, $accessType]) {
            $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
            $eventDispatcher->dispatch(Argument::any())->will(fn ($args) => $args[0]);

            $accessChecker = $this->prophesize(AccessChecker::class);
            $accessChecker->hasAccessToElement(Argument::any(), Argument::any(), $accessType)->willReturn(true)->shouldBeCalledOnce();

            $etagService = new EtagService(
                $eventDispatcher->reveal(),
                $this->createAuthProviderWithUser(),
                $this->createGuard($accessChecker->reveal()),
                $this->prophesize(SchemaService::class)->reveal(),
                new ResponsePreferenceService(),
                $this->prophesize(ElementTypeService::class)->reveal(),
                $this->prophesize(CapabilityService::class)->reveal(),
                $this->prophesize(WorkerService::class)->reveal(),
                $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
                $this->prophesize(\App\Service\ElementManager::class)->reveal(),
                $this->createNotFoundFactory()
            );
            $etagService->setCurrentRequestEtagFromRequestAndEtagType(
                new Request(attributes: ['id' => '02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP'], server: ['REQUEST_METHOD' => $method]),
                $etagType
            );
        }
        $this->addToAssertionCount(1);
    }

    public function testSetCurrentRequestEtagFromRequestAndEtagTypeWithEtagTypeElement(): void
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $self = $this;
        $eventDispatcher->dispatch(Argument::type(ElementEtagEvent::class))->will(function ($args) use ($self) {
            $event = $args[0];
            /**
             * @var ElementEtagEvent $event
             */
            $self->assertSame('02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP', $event->getElementId()->toString());
            $self->assertInstanceOf(ElementEtagEvent::class, $event);
            $event->setEtag(new Etag('someEtag'));
        })->shouldBeCalledTimes(1);

        $request = new Request(attributes: ['id' => '02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP']);

        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($this->createAccessCheckerWithAccess(true)),
            $this->prophesize(SchemaService::class)->reveal(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->prophesize(CapabilityService::class)->reveal(),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $returnedEtag = $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::ELEMENT);
        $this->assertSame('someEtag', $returnedEtag->getCurrentRequestEtag()->getEtag());
    }

    public function testSetCurrentRequestEtagFromSchemaRouteUsesTheEtagOfTheSchemaNodeWithoutAccessCheck(): void
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $self = $this;
        $eventDispatcher->dispatch(Argument::type(ElementEtagEvent::class))->will(function ($args) use ($self) {
            $event = $args[0];
            /**
             * @var ElementEtagEvent $event
             */
            $self->assertSame('02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP', $event->getElementId()->toString());
            $event->setEtag(new Etag('schemaEtag'));
        })->shouldBeCalledTimes(1);

        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getStored('Plant')->willReturn($this->createSchema())->shouldBeCalledOnce();
        $schemaService->getIdOrFail(Argument::cetera())->shouldNotBeCalled();

        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasAccessToElement(Argument::cetera())->shouldNotBeCalled();

        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($accessChecker->reveal()),
            $schemaService->reveal(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->prophesize(CapabilityService::class)->reveal(),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $etagService->setCurrentRequestEtagFromRequestAndEtagType(new Request(attributes: ['type' => 'Plant']), EtagType::SCHEMA);
        $this->assertSame('schemaEtag', $etagService->getCurrentRequestEtag()->getEtag());
    }

    public function testSetCurrentRequestEtagFromRequestAndEtagTypeWithEtagTypeChildrenCollection(): void
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $self = $this;
        $eventDispatcher->dispatch(Argument::type(ChildrenCollectionEtagEvent::class))->will(function ($args) use ($self) {
            $event = $args[0];
            /**
             * @var ChildrenCollectionEtagEvent $event
             */
            $self->assertSame('02IiNr0G8viOVKjuArSoLxWuKY6LksuKcCKEP', $event->getParentId()->toString());
            $self->assertInstanceOf(ChildrenCollectionEtagEvent::class, $event);
            $event->setEtag(new Etag('someEtag'));
        })->shouldBeCalledTimes(1);

        $request = new Request(attributes: ['id' => '02IiNr0G8viOVKjuArSoLxWuKY6LksuKcCKEP']);

        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($this->createAccessCheckerWithAccess(true)),
            $this->prophesize(SchemaService::class)->reveal(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->prophesize(CapabilityService::class)->reveal(),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $returnedEtag = $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::CHILDREN_COLLECTION);
        $this->assertSame('someEtag', $returnedEtag->getCurrentRequestEtag()->getEtag());
    }

    public function testSetCurrentRequestEtagFromRequestAndEtagTypeWithEtagTypeParentsCollection(): void
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $self = $this;
        $eventDispatcher->dispatch(Argument::type(ParentsCollectionEtagEvent::class))->will(function ($args) use ($self) {
            $event = $args[0];
            /**
             * @var ParentsCollectionEtagEvent $event
             */
            $self->assertSame('02IiNr0G8viOVKkA06oibQxRGVLfCEG5Ff1H2', $event->getChildId()->toString());
            $self->assertInstanceOf(ParentsCollectionEtagEvent::class, $event);
            $event->setEtag(new Etag('someEtag'));
        })->shouldBeCalledTimes(1);

        $request = new Request(attributes: ['id' => '02IiNr0G8viOVKkA06oibQxRGVLfCEG5Ff1H2']);

        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($this->createAccessCheckerWithAccess(true)),
            $this->prophesize(SchemaService::class)->reveal(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->prophesize(CapabilityService::class)->reveal(),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $returnedEtag = $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::PARENTS_COLLECTION);
        $this->assertSame('someEtag', $returnedEtag->getCurrentRequestEtag()->getEtag());
    }

    public function testSetCurrentRequestEtagFromRequestAndEtagTypeWithEtagTypeRelatedCollection(): void
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $self = $this;
        $eventDispatcher->dispatch(Argument::type(RelatedCollectionEtagEvent::class))->will(function ($args) use ($self) {
            $event = $args[0];
            /**
             * @var RelatedCollectionEtagEvent $event
             */
            $self->assertSame('02IiNr0G8viOVKkhuD9OTeR2AF6U5cDbkxoaB', $event->getCenterId()->toString());
            $self->assertInstanceOf(RelatedCollectionEtagEvent::class, $event);
            $event->setEtag(new Etag('someEtag'));
        })->shouldBeCalledTimes(1);

        $request = new Request(attributes: ['id' => '02IiNr0G8viOVKkhuD9OTeR2AF6U5cDbkxoaB']);

        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($this->createAccessCheckerWithAccess(true)),
            $this->prophesize(SchemaService::class)->reveal(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->prophesize(CapabilityService::class)->reveal(),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $returnedEtag = $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::RELATED_COLLECTION);
        $this->assertSame('someEtag', $returnedEtag->getCurrentRequestEtag()->getEtag());
    }

    public function testSetCurrentRequestEtagFromRequestAndEtagTypeWithEtagTypeFile(): void
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $self = $this;
        $eventDispatcher->dispatch(Argument::type(FileEtagEvent::class))->will(function ($args) use ($self) {
            $event = $args[0];
            /**
             * @var FileEtagEvent $event
             */
            $self->assertSame('02IiNr0G8viOVKl9gw3VOEjF028rKn5PwGfdw', $event->getElementId()->toString());
            $self->assertInstanceOf(FileEtagEvent::class, $event);
            $event->setEtag(new Etag('someEtag'));
        })->shouldBeCalledTimes(1);

        $request = new Request(attributes: ['id' => '02IiNr0G8viOVKl9gw3VOEjF028rKn5PwGfdw']);

        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($this->createAccessCheckerWithAccess(true)),
            $this->prophesize(SchemaService::class)->reveal(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->prophesize(CapabilityService::class)->reveal(),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $returnedEtag = $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::FILE);
        $this->assertSame('someEtag', $returnedEtag->getCurrentRequestEtag()->getEtag());
    }

    public function testSetCurrentRequestEtagFromRequestAndEtagTypeWithEtagTypeIndexCollection(): void
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $self = $this;
        $eventDispatcher->dispatch(Argument::type(IndexCollectionEtagEvent::class))->will(function ($args) use ($self) {
            $event = $args[0];
            /**
             * @var IndexCollectionEtagEvent $event
             */
            $self->assertSame('02IiNr0G8viOVKjqWP6FkrAQPIIA3k8D7AmRg', $event->getUserId()->toString());
            $self->assertInstanceOf(IndexCollectionEtagEvent::class, $event);
            $event->setEtag(new Etag('someEtag'));
        })->shouldBeCalledTimes(1);
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->shouldBeCalledOnce()->willReturn(Uuid::fromString('02IiNr0G8viOVKjqWP6FkrAQPIIA3k8D7AmRg'));

        $request = new Request(attributes: ['id' => '02IiNr0G8viOVKjqWP6FkrAQPIIA3k8D7AmRg']);

        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $authProvider->reveal(),
            $this->createGuard($this->createAccessCheckerWithAccess(true)),
            $this->prophesize(SchemaService::class)->reveal(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->prophesize(CapabilityService::class)->reveal(),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $returnedEtag = $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::INDEX_COLLECTION);
        $this->assertSame('someEtag', $returnedEtag->getCurrentRequestEtag()->getEtag());
    }

    public function testSetCurrentRequestEtagFromRequestAndEtagTypeWithEtagTypeElementAndRequestWithoutAttribute(): void
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);

        $request = new Request();

        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($this->createAccessCheckerWithAccess(true)),
            $this->prophesize(SchemaService::class)->reveal(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->prophesize(CapabilityService::class)->reveal(),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $this->expectExceptionMessage('Route should have attribute id.');

        $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::ELEMENT);
    }

    public function testRepresentationsInOtherFormatsHaveTheirOwnEtag(): void
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $eventDispatcher->dispatch(Argument::type(ElementEtagEvent::class))->will(function (array $arguments) {
            /** @var ElementEtagEvent $event */
            $event = $arguments[0];
            $event->setEtag(new Etag('abcdefg'));

            return $event;
        });
        foreach (['' => 'abcdefg', 'geometry=geojson' => 'abcdefg', 'geometry=wkt' => 'abcdefg-wkt', 'geometry=gml' => 'abcdefg'] as $prefer => $expected) {
            $request = new Request(attributes: ['id' => '02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP']);
            if ('' !== $prefer) {
                $request->headers->set('Prefer', $prefer);
            }
            $responsePreferenceService = new ResponsePreferenceService();
            $responsePreferenceService->applyFromRequest($request);
            $etagService = new EtagService(
                $eventDispatcher->reveal(),
                $this->createAuthProviderWithUser(),
                $this->createGuard($this->createAccessCheckerWithAccess(true)),
                $this->prophesize(SchemaService::class)->reveal(),
                $responsePreferenceService,
                $this->prophesize(ElementTypeService::class)->reveal(),
                $this->prophesize(CapabilityService::class)->reveal(),
                $this->prophesize(WorkerService::class)->reveal(),
                $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
                $this->prophesize(\App\Service\ElementManager::class)->reveal(),
                $this->createNotFoundFactory()
            );

            $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::ELEMENT);

            $this->assertSame($expected, $etagService->getCurrentRequestEtag()?->getEtag(), $prefer);
        }
    }

    private function createServiceWithEtag(Etag $etag, SchemaService $schemaService, CapabilityService $capabilityService, ?ElementTypeService $elementTypeService = null, ?Request $request = null): EtagService
    {
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $eventDispatcher->dispatch(Argument::any())->will(function (array $arguments) use ($etag) {
            $event = $arguments[0];
            $event->setEtag($etag);

            return $event;
        });
        $responsePreferenceService = new ResponsePreferenceService();
        if (null !== $request) {
            $responsePreferenceService->applyFromRequest($request);
        }

        return new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($this->createAccessCheckerWithAccess(true)),
            $schemaService,
            $responsePreferenceService,
            $elementTypeService ?? $this->prophesize(ElementTypeService::class)->reveal(),
            $capabilityService,
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );
    }

    private function createCapabilityService(bool $mayManageSchemas): CapabilityService
    {
        $capabilityService = $this->prophesize(CapabilityService::class);
        $capabilityService->hasEffectiveCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)->willReturn($mayManageSchemas);

        return $capabilityService->reveal();
    }

    private function createSchemaService(): SchemaService
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getIdOrFail(Argument::cetera())->willReturn(Uuid::fromString('02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP'));
        $schemaService->getStored(Argument::any())->willReturn($this->createSchema());

        return $schemaService->reveal();
    }

    private function createSchema(): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, 'Plant', id: Uuid::fromString('02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP'));
    }

    public function testReducedViewOfSchemasHasItsOwnEtagAndVariesByToken(): void
    {
        $cases = [
            // manage capability, Prefer header, expected ETag
            [true, '', 'abc'],
            [false, '', 'abc-min'],
            [false, 'geometry=wkt', 'abc-min-wkt'],
            [true, 'geometry=wkt', 'abc-wkt'],
        ];
        foreach ($cases as [$mayManage, $prefer, $expected]) {
            $request = new Request(attributes: ['type' => 'Plant', '_route' => 'get-schema']);
            if ('' !== $prefer) {
                $request->headers->set('Prefer', $prefer);
            }
            $etagService = $this->createServiceWithEtag(new Etag('abc'), $this->createSchemaService(), $this->createCapabilityService($mayManage), null, $request);

            $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::SCHEMA);

            $this->assertSame($expected, $etagService->getCurrentRequestEtag()?->getEtag());
            $this->assertTrue($etagService->doesViewDependOnToken());
        }
    }

    public function testCollectionsOfSchemaRelatedNodesGetTheReducedViewVariant(): void
    {
        $cases = [
            [EtagType::SCHEMA_COLLECTION, SchemaCollectionEtagEvent::class, 'get-schema-collection'],
            [EtagType::SCHEMA_REVISIONS_COLLECTION, SchemaRevisionsCollectionEtagEvent::class, 'get-schema-revisions'],
            [EtagType::MIGRATION_COLLECTION, MigrationCollectionEtagEvent::class, 'get-migration-collection'],
        ];
        foreach ($cases as [$etagType, $eventClass, $route]) {
            $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
            $eventDispatcher->dispatch(Argument::type($eventClass))->will(function (array $arguments) {
                $arguments[0]->setEtag(new Etag('abc'));

                return $arguments[0];
            })->shouldBeCalledOnce();
            $etagService = new EtagService(
                $eventDispatcher->reveal(),
                $this->createAuthProviderWithUser(),
                $this->createGuard($this->createAccessCheckerWithAccess(true)),
                $this->createSchemaService(),
                new ResponsePreferenceService(),
                $this->prophesize(ElementTypeService::class)->reveal(),
                $this->createCapabilityService(false),
                $this->prophesize(WorkerService::class)->reveal(),
                $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
                $this->prophesize(\App\Service\ElementManager::class)->reveal(),
                $this->createNotFoundFactory()
            );

            $etagService->setCurrentRequestEtagFromRequestAndEtagType(new Request(attributes: ['type' => 'Plant', '_route' => $route]), $etagType);

            $this->assertSame('abc-min', $etagService->getCurrentRequestEtag()?->getEtag(), $route);
        }
    }

    public function testElementsWhichAreNotSchemaRelatedHaveNoReducedViewVariant(): void
    {
        $elementTypeService = $this->prophesize(ElementTypeService::class);
        $elementTypeService->resolveNodeLabel(Argument::any())->willReturn('Book');
        $request = new Request(attributes: ['id' => '02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP', '_route' => 'get-element']);
        $etagService = $this->createServiceWithEtag(new Etag('abc'), $this->createSchemaService(), $this->createCapabilityService(false), $elementTypeService->reveal());

        $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::ELEMENT);

        $this->assertSame('abc', $etagService->getCurrentRequestEtag()?->getEtag());
        $this->assertFalse($etagService->doesViewDependOnToken());
    }

    public function testSchemaNodesReadWithTheGenericElementEndpointGetTheReducedViewVariant(): void
    {
        $elementTypeService = $this->prophesize(ElementTypeService::class);
        $elementTypeService->resolveNodeLabel(Argument::any())->willReturn('Schema');
        $request = new Request(attributes: ['id' => '02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP', '_route' => 'get-element']);
        $etagService = $this->createServiceWithEtag(new Etag('abc'), $this->createSchemaService(), $this->createCapabilityService(false), $elementTypeService->reveal());

        $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::ELEMENT);

        $this->assertSame('abc-min', $etagService->getCurrentRequestEtag()?->getEtag());
        $this->assertTrue($etagService->doesViewDependOnToken());
    }

    public function testPutOfASchemaWhichDoesNotExistYetHasNoCurrentEtag(): void
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getStored('Plant')->willReturn(null);
        $schemaService->getIdOrFail(Argument::cetera())->shouldNotBeCalled();
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $eventDispatcher->dispatch(Argument::any())->shouldNotBeCalled();
        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($this->createAccessCheckerWithAccess(true)),
            $schemaService->reveal(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->createCapabilityService(true),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $etagService->setCurrentRequestEtagFromRequestAndEtagType(
            new Request(attributes: ['type' => 'Plant', '_route' => 'put-schema'], server: ['REQUEST_METHOD' => 'PUT']),
            EtagType::SCHEMA
        );

        $this->assertNull($etagService->getCurrentRequestEtag());
    }

    public function testRefreshCalculatesTheEtagOfTheCurrentRequestAgain(): void
    {
        $calls = 0;
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $eventDispatcher->dispatch(Argument::type(ElementEtagEvent::class))->will(function (array $arguments) use (&$calls) {
            $arguments[0]->setEtag(new Etag('etag'.++$calls));

            return $arguments[0];
        });
        $etagService = new EtagService(
            $eventDispatcher->reveal(),
            $this->createAuthProviderWithUser(),
            $this->createGuard($this->createAccessCheckerWithAccess(true)),
            $this->createSchemaService(),
            new ResponsePreferenceService(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->createCapabilityService(true),
            $this->prophesize(WorkerService::class)->reveal(),
            $this->prophesize(\App\Service\Rendition\RenditionService::class)->reveal(),
            $this->prophesize(\App\Service\ElementManager::class)->reveal(),
            $this->createNotFoundFactory()
        );

        $etagService->refreshCurrentRequestEtag();
        $this->assertNull($etagService->getCurrentRequestEtag(), 'nothing to refresh before the first calculation');

        $etagService->setCurrentRequestEtagFromRequestAndEtagType(new Request(attributes: ['type' => 'Plant', '_route' => 'patch-schema']), EtagType::SCHEMA);
        $this->assertSame('etag1', $etagService->getCurrentRequestEtag()?->getEtag());
        $etagService->refreshCurrentRequestEtag();
        $this->assertSame('etag2', $etagService->getCurrentRequestEtag()?->getEtag());
    }

    public function testCollectionsOfSchemaRelatedNodesDoNotSupportNonSafeMethodsWithAnId(): void
    {
        $etagService = $this->createServiceWithEtag(new Etag('abc'), $this->createSchemaService(), $this->createCapabilityService(true));

        $this->expectException(Exception::class);
        $etagService->setCurrentRequestEtagFromRequestAndEtagType(new Request(attributes: ['id' => '02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP'], server: ['REQUEST_METHOD' => 'POST']), EtagType::CHILDREN_COLLECTION);
    }

    public function testMigrationEtagsAreOnlyCalculatedForMigrations(): void
    {
        $elementTypeService = $this->prophesize(ElementTypeService::class);
        $elementTypeService->resolveNodeLabel(Argument::any())->willReturn('Migration', 'Book', null);
        $request = new Request(attributes: ['id' => '02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP', '_route' => 'get-migration']);
        $etagService = $this->createServiceWithEtag(new Etag('abc'), $this->createSchemaService(), $this->createCapabilityService(true), $elementTypeService->reveal());

        $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::MIGRATION);
        $this->assertSame('abc', $etagService->getCurrentRequestEtag()?->getEtag());

        // other elements and missing ids are not found, like the controller answers, instead of a 304 or 412
        foreach (['other element', 'missing element'] as $case) {
            try {
                $etagService->setCurrentRequestEtagFromRequestAndEtagType($request, EtagType::MIGRATION);
                $this->fail($case);
            } catch (Client404NotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
