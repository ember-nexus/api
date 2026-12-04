<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Exception\Client403ForbiddenException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Security\AccessChecker;
use App\Service\AccessGrantingRelationGuardService;
use App\Service\ElementTypeService;
use App\Service\ManagedNodeAccessService;
use App\Type\AccessType;
use App\Type\RelationElement;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(AccessGrantingRelationGuardService::class)]
class AccessGrantingRelationGuardServiceTest extends TestCase
{
    use ProphecyTrait;

    private function createService(?AccessChecker $accessChecker = null, ?ElementTypeService $elementTypeService = null, bool $holdsCapabilityOverEndNode = false): AccessGrantingRelationGuardService
    {
        $managedNodeAccessService = $this->prophesize(ManagedNodeAccessService::class);
        $managedNodeAccessService->holdsCapabilityOverNode(Argument::any())->willReturn($holdsCapabilityOverEndNode);

        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new AccessGrantingRelationGuardService(
            $accessChecker ?? $this->prophesize(AccessChecker::class)->reveal(),
            $elementTypeService ?? $this->prophesize(ElementTypeService::class)->reveal(),
            $managedNodeAccessService->reveal(),
            new Client403ForbiddenExceptionFactory($urlGenerator->reveal()),
        );
    }

    /**
     * @return iterable<string, array{string, list<AccessType>}>
     */
    public static function requiredAccess(): iterable
    {
        yield 'ordinary relation' => ['HAS_TAG', []];
        yield 'unknown access name' => ['HAS_FOO_ACCESS', []];
        yield 'read' => ['HAS_READ_ACCESS', [AccessType::READ]];
        yield 'update' => ['HAS_UPDATE_ACCESS', [AccessType::UPDATE]];
        yield 'delete' => ['HAS_DELETE_ACCESS', [AccessType::DELETE]];
        yield 'create' => ['HAS_CREATE_ACCESS', [AccessType::CREATE]];
        yield 'search' => ['HAS_SEARCH_ACCESS', [AccessType::SEARCH]];
        yield 'govern' => ['HAS_GOVERN_ACCESS', [AccessType::GOVERN]];
        yield 'execute' => ['HAS_EXECUTE_ACCESS', [AccessType::EXECUTE]];
        yield 'owns' => ['OWNS', AccessType::cases()];
        yield 'group' => ['IS_IN_GROUP', AccessType::cases()];
    }

    /**
     * @param list<AccessType> $expected
     */
    #[DataProvider('requiredAccess')]
    public function testRequiredAccessTypes(string $relationType, array $expected): void
    {
        $this->assertSame($expected, $this->createService()->getRequiredAccessTypes($relationType));
    }

    public function testOrdinaryRelationNeedsNoCheck(): void
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasUnconditionalAccessToNode(Argument::cetera())->shouldNotBeCalled();
        $accessChecker->hasAccessToElement(Argument::cetera())->shouldNotBeCalled();

        $this->createService($accessChecker->reveal())->assertMayCreate(Uuid::generate(), 'HAS_TAG', Uuid::generate());
        $this->addToAssertionCount(1);
    }

    public function testUserWithOnlyReadAccessCanNotGrantOwnership(): void
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasUnconditionalAccessToNode(Argument::cetera())->will(
            static fn (array $args): bool => AccessType::READ === $args[2]
        );

        $this->expectException(Client403ForbiddenException::class);
        $this->createService($accessChecker->reveal())->assertMayCreate(Uuid::generate(), 'OWNS', Uuid::generate());
    }

    public function testUserWithGovernAccessAndTheAccessCanGrantIt(): void
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasUnconditionalAccessToNode(Argument::cetera())->will(
            static fn (array $args): bool => AccessType::UPDATE === $args[2] || AccessType::GOVERN === $args[2]
        );

        $this->createService($accessChecker->reveal())->assertMayCreate(Uuid::generate(), 'HAS_UPDATE_ACCESS', Uuid::generate());
        $this->addToAssertionCount(1);
    }

    public function testUserWithTheAccessButWithoutGovernAccessCanNotGrantIt(): void
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasUnconditionalAccessToNode(Argument::cetera())->will(
            static fn (array $args): bool => AccessType::GOVERN !== $args[2]
        );

        $this->expectException(Client403ForbiddenException::class);
        $this->createService($accessChecker->reveal())->assertMayCreate(Uuid::generate(), 'HAS_UPDATE_ACCESS', Uuid::generate());
    }

    public function testUserWithGovernAccessButWithoutTheAccessCanNotGrantIt(): void
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasUnconditionalAccessToNode(Argument::cetera())->will(
            static fn (array $args): bool => AccessType::GOVERN === $args[2]
        );

        $this->expectException(Client403ForbiddenException::class);
        $this->createService($accessChecker->reveal())->assertMayCreate(Uuid::generate(), 'HAS_UPDATE_ACCESS', Uuid::generate());
    }

    public function testGovernAccessIsCheckedOnlyOnceWhenGrantingGovernAccess(): void
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasUnconditionalAccessToNode(Argument::cetera())->willReturn(true)->shouldBeCalledTimes(1);

        $this->createService($accessChecker->reveal())->assertMayCreate(Uuid::generate(), 'HAS_GOVERN_ACCESS', Uuid::generate());
        $this->addToAssertionCount(1);
    }

    public function testOwnershipNeedsEveryAccessIncludingGovern(): void
    {
        $checked = [];
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasUnconditionalAccessToNode(Argument::cetera())->will(
            static function (array $args) use (&$checked): bool {
                $checked[] = $args[2];

                return true;
            }
        );

        $this->createService($accessChecker->reveal())->assertMayCreate(Uuid::generate(), 'OWNS', Uuid::generate());

        $this->assertEqualsCanonicalizing(AccessType::cases(), $checked);
        $this->assertCount(count(AccessType::cases()), $checked, 'no access type is checked twice');
    }

    public function testModifyingAGrantNeedsGovernAccessAndTheAccess(): void
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasUnconditionalAccessToNode(Argument::cetera())->will(
            static fn (array $args): bool => AccessType::GOVERN !== $args[2]
        );
        $relation = (new RelationElement())->setId(Uuid::generate())->setType('HAS_READ_ACCESS')->setStart(Uuid::generate())->setEnd(Uuid::generate());

        $this->expectException(Client403ForbiddenException::class);
        $this->createService($accessChecker->reveal())->assertMayModify(Uuid::generate(), $relation);
    }

    public function testHolderOfTheCapabilityOverAManagedNodeNeedsNoAccessToIt(): void
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasUnconditionalAccessToNode(Argument::cetera())->shouldNotBeCalled();

        $this->createService($accessChecker->reveal(), null, true)->assertMayCreate(Uuid::generate(), 'HAS_READ_ACCESS', Uuid::generate());
        $this->addToAssertionCount(1);
    }

    public function testModifyingAPointerRelationNeedsNoCheck(): void
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasUnconditionalAccessToNode(Argument::cetera())->shouldNotBeCalled();
        $relation = (new RelationElement())->setId(Uuid::generate())->setType('HAS_TAG')->setStart(Uuid::generate())->setEnd(Uuid::generate());

        $this->createService($accessChecker->reveal())->assertMayModify(Uuid::generate(), $relation);
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string, AccessType}>
     */
    public static function requiredAccessOnStartNode(): iterable
    {
        yield 'pointer relation' => ['HAS_TAG', AccessType::CREATE];
        yield 'state' => ['HAS_STATE', AccessType::CREATE];
        yield 'unknown access name' => ['HAS_FOO_ACCESS', AccessType::CREATE];
        yield 'owns puts the target inside of the start' => ['OWNS', AccessType::CREATE];
        yield 'membership only reads the user' => ['IS_IN_GROUP', AccessType::READ];
        yield 'read' => ['HAS_READ_ACCESS', AccessType::READ];
        yield 'update' => ['HAS_UPDATE_ACCESS', AccessType::READ];
        yield 'search' => ['HAS_SEARCH_ACCESS', AccessType::READ];
        yield 'govern' => ['HAS_GOVERN_ACCESS', AccessType::READ];
    }

    #[DataProvider('requiredAccessOnStartNode')]
    public function testRequiredAccessOnTheStartNode(string $relationType, AccessType $expected): void
    {
        $this->assertSame($expected, $this->createService()->getRequiredAccessTypeOnStartNode($relationType));
    }
}
