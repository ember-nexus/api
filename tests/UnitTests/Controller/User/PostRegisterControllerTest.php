<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Controller\User;

use App\Controller\User\PostRegisterController;
use App\Exception\Client400BadContentException;
use App\Exception\Client400ReservedIdentifierException;
use App\Exception\Client403ForbiddenException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Factory\Exception\Client400ReservedIdentifierExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client408RequestTimeoutExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Security\UserPasswordHasher;
use App\Service\CreateElementFromRawDataService;
use App\Service\ElementManager;
use App\Service\RequestContentService;
use App\Service\RequestUtilService;
use App\Service\UserRoleService;
use App\Type\NodeElement;
use App\Type\Response\CreatedResponse;
use App\Type\RoleAssignment;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Exception;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Types\CypherMap;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Syndesi\CypherEntityManager\Type\EntityManager;

#[Small]
#[CoversClass(PostRegisterController::class)]
#[AllowMockObjectsWithoutExpectations]
class PostRegisterControllerTest extends TestCase
{
    use ProphecyTrait;

    private function getPostRegisterController(
        ?ElementManager $elementManager = null,
        ?EntityManager $cypherEntityManager = null,
        ?UrlGeneratorInterface $router = null,
        ?UserPasswordHasher $userPasswordHasher = null,
        ?EmberNexusConfiguration $emberNexusConfiguration = null,
        ?RequestUtilService $requestUtilService = null,
        ?CreateElementFromRawDataService $createElementFromRawDataService = null,
        ?Client400ReservedIdentifierExceptionFactory $client400ReservedIdentifierExceptionFactory = null,
        ?Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory = null,
        ?Server500LogicErrorExceptionFactory $server500LogicExceptionFactory = null,
        ?Client400BadContentExceptionFactory $client400BadContentExceptionFactory = null,
        ?UserRoleService $userRoleService = null,
    ): PostRegisterController {
        return new PostRegisterController(
            $elementManager ?? $this->createMock(ElementManager::class),
            $cypherEntityManager ?? $this->createMock(EntityManager::class),
            $router ?? $this->createMock(UrlGeneratorInterface::class),
            $userPasswordHasher ?? $this->createMock(UserPasswordHasher::class),
            $emberNexusConfiguration ?? $this->createMock(EmberNexusConfiguration::class),
            $requestUtilService ?? $this->createMock(RequestUtilService::class),
            $createElementFromRawDataService ?? $this->createMock(CreateElementFromRawDataService::class),
            $userRoleService ?? $this->createMock(UserRoleService::class),
            $client400BadContentExceptionFactory ?? $this->createMock(Client400BadContentExceptionFactory::class),
            $client400ReservedIdentifierExceptionFactory ?? $this->createMock(Client400ReservedIdentifierExceptionFactory::class),
            $client403ForbiddenExceptionFactory ?? $this->createMock(Client403ForbiddenExceptionFactory::class),
            $server500LogicExceptionFactory ?? $this->createMock(Server500LogicErrorExceptionFactory::class),
        );
    }

    public function testPostRegisterWithEnabledRegister(): void
    {
        $emberNexusConfiguration = $this->createMock(EmberNexusConfiguration::class);
        $emberNexusConfiguration->method('getRegisterUniqueIdentifier')->willReturn('email');
        $emberNexusConfiguration->method('getRegisterUniqueIdentifierRegex')->willReturn(false);
        $emberNexusConfiguration->method('isRegisterEnabled')->willReturn(true);

        $null = null;
        $cypherClient = $this->createMock(ClientInterface::class);
        $cypherClient->expects($this->once())
            ->method('runStatement')
            ->willReturn(new SummarizedResult(
                $null,
                [
                    new CypherMap([
                        'count' => 0,
                    ]),
                ]
            ));
        $cypherEntityManager = $this->createMock(EntityManager::class);
        $cypherEntityManager->method('getClient')->willReturn($cypherClient);

        $userNode = new NodeElement();
        $createElementFromRawDataService = $this->createMock(CreateElementFromRawDataService::class);
        $createElementFromRawDataService
            ->expects($this->once())
            ->method('createElementFromRawData')
            ->with(
                $this->callback(fn ($arg) => $arg instanceof Uuid),
                'User',
                null,
                null,
                []
            )
            ->willReturn($userNode);

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('url');
        $postRegisterController = $this->getPostRegisterController(
            cypherEntityManager: $cypherEntityManager,
            router: $urlGenerator,
            userPasswordHasher: new UserPasswordHasher(),
            emberNexusConfiguration: $emberNexusConfiguration,
            createElementFromRawDataService: $createElementFromRawDataService
        );

        $request = $this->createMock(Request::class);
        $request->method('getContent')->willReturn('{"type": "User", "password": "1234", "uniqueUserIdentifier": "test@example.com"}');

        $response = $postRegisterController->postRegister($request);
        $this->assertInstanceOf(CreatedResponse::class, $response);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('url', $response->headers->get('Location'));
    }

    public function testPostRegisterWithEnabledRegisterAndData(): void
    {
        $emberNexusConfiguration = $this->createMock(EmberNexusConfiguration::class);
        $emberNexusConfiguration->method('getRegisterUniqueIdentifier')->willReturn('email');
        $emberNexusConfiguration->method('getRegisterUniqueIdentifierRegex')->willReturn(false);
        $emberNexusConfiguration->method('isRegisterEnabled')->willReturn(true);

        $requestUtilService = new RequestUtilService(
            new RequestContentService(new Client408RequestTimeoutExceptionFactory($this->createStub(UrlGeneratorInterface::class))),
            $this->createMock(Client400BadContentExceptionFactory::class),
            $this->createMock(Client400MissingPropertyExceptionFactory::class),
        );

        $null = null;
        $cypherClient = $this->createMock(ClientInterface::class);
        $cypherClient->expects($this->once())
            ->method('runStatement')
            ->willReturn(new SummarizedResult(
                $null,
                [
                    new CypherMap([
                        'count' => 0,
                    ]),
                ]
            ));
        $cypherEntityManager = $this->createMock(EntityManager::class);
        $cypherEntityManager->method('getClient')->willReturn($cypherClient);

        $userNode = new NodeElement();
        $createElementFromRawDataService = $this->createMock(CreateElementFromRawDataService::class);
        $createElementFromRawDataService
            ->expects($this->once())
            ->method('createElementFromRawData')
            ->with(
                $this->callback(fn ($arg) => $arg instanceof Uuid),
                'User',
                null,
                null,
                [
                    'a' => 'b',
                ]
            )
            ->willReturn($userNode);

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('url');
        $postRegisterController = $this->getPostRegisterController(
            cypherEntityManager: $cypherEntityManager,
            router: $urlGenerator,
            userPasswordHasher: new UserPasswordHasher(),
            emberNexusConfiguration: $emberNexusConfiguration,
            requestUtilService: $requestUtilService,
            createElementFromRawDataService: $createElementFromRawDataService
        );

        $request = $this->createMock(Request::class);
        $request->method('getContent')->willReturn('{"type": "User", "password": "1234", "uniqueUserIdentifier": "test@example.com", "data": {"a": "b"}}');

        $response = $postRegisterController->postRegister($request);
        $this->assertInstanceOf(CreatedResponse::class, $response);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('url', $response->headers->get('Location'));
    }

    public function testPostRegisterAssignsTheDefaultRoles(): void
    {
        $emberNexusConfiguration = $this->createMock(EmberNexusConfiguration::class);
        $emberNexusConfiguration->method('getRegisterUniqueIdentifier')->willReturn('email');
        $emberNexusConfiguration->method('getRegisterUniqueIdentifierRegex')->willReturn(false);
        $emberNexusConfiguration->method('isRegisterEnabled')->willReturn(true);
        $emberNexusConfiguration->method('getRegisterDefaultRoles')->willReturn(['member']);

        $null = null;
        $cypherClient = $this->createMock(ClientInterface::class);
        $cypherClient->method('runStatement')->willReturn(new SummarizedResult($null, [new CypherMap(['count' => 0])]));
        $cypherEntityManager = $this->createMock(EntityManager::class);
        $cypherEntityManager->method('getClient')->willReturn($cypherClient);

        $userNode = new NodeElement();
        $createElementFromRawDataService = $this->createMock(CreateElementFromRawDataService::class);
        $createElementFromRawDataService->method('createElementFromRawData')->willReturn($userNode);

        $assignments = [['role' => 'member', 'issuer' => 'register', 'assigned' => '2026-12-04T00:00:00+00:00']];
        $userRoleService = $this->createMock(UserRoleService::class);
        $userRoleService->expects($this->once())
            ->method('createInitialAssignments')
            ->with(['member'], RoleAssignment::ISSUER_REGISTER)
            ->willReturn($assignments);

        $postRegisterController = $this->getPostRegisterController(
            cypherEntityManager: $cypherEntityManager,
            userPasswordHasher: new UserPasswordHasher(),
            emberNexusConfiguration: $emberNexusConfiguration,
            createElementFromRawDataService: $createElementFromRawDataService,
            userRoleService: $userRoleService,
        );

        $request = $this->createMock(Request::class);
        $request->method('getContent')->willReturn('{"type": "User", "password": "1234", "uniqueUserIdentifier": "test@example.com"}');

        $postRegisterController->postRegister($request);
        $this->assertSame($assignments, $userNode->getProperty(UserRoleService::PROPERTY_NAME));
    }

    public function testPostRegisterWithoutDefaultRolesDoesNotAddRoleProperty(): void
    {
        $emberNexusConfiguration = $this->createMock(EmberNexusConfiguration::class);
        $emberNexusConfiguration->method('getRegisterUniqueIdentifier')->willReturn('email');
        $emberNexusConfiguration->method('getRegisterUniqueIdentifierRegex')->willReturn(false);
        $emberNexusConfiguration->method('isRegisterEnabled')->willReturn(true);
        $emberNexusConfiguration->method('getRegisterDefaultRoles')->willReturn([]);

        $null = null;
        $cypherClient = $this->createMock(ClientInterface::class);
        $cypherClient->method('runStatement')->willReturn(new SummarizedResult($null, [new CypherMap(['count' => 0])]));
        $cypherEntityManager = $this->createMock(EntityManager::class);
        $cypherEntityManager->method('getClient')->willReturn($cypherClient);

        $userNode = new NodeElement();
        $createElementFromRawDataService = $this->createMock(CreateElementFromRawDataService::class);
        $createElementFromRawDataService->method('createElementFromRawData')->willReturn($userNode);

        $userRoleService = $this->createMock(UserRoleService::class);
        $userRoleService->method('createInitialAssignments')->willReturn([]);

        $postRegisterController = $this->getPostRegisterController(
            cypherEntityManager: $cypherEntityManager,
            userPasswordHasher: new UserPasswordHasher(),
            emberNexusConfiguration: $emberNexusConfiguration,
            createElementFromRawDataService: $createElementFromRawDataService,
            userRoleService: $userRoleService,
        );

        $request = $this->createMock(Request::class);
        $request->method('getContent')->willReturn('{"type": "User", "password": "1234", "uniqueUserIdentifier": "test@example.com"}');

        $postRegisterController->postRegister($request);
        $this->assertFalse($userNode->hasProperty(UserRoleService::PROPERTY_NAME));
    }

    public function testPostRegisterWithDisabledRegister(): void
    {
        $emberNexusConfiguration = $this->createMock(EmberNexusConfiguration::class);
        $emberNexusConfiguration->method('isRegisterEnabled')->willReturn(false);
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('url');
        $client403ForbiddenExceptionFactory = new Client403ForbiddenExceptionFactory($urlGenerator);

        $postRegisterController = $this->getPostRegisterController(
            emberNexusConfiguration: $emberNexusConfiguration,
            client403ForbiddenExceptionFactory: $client403ForbiddenExceptionFactory
        );

        $request = $this->createMock(Request::class);

        try {
            $postRegisterController->postRegister($request);
        } catch (Exception $e) {
            $this->assertInstanceOf(Client403ForbiddenException::class, $e);
            /**
             * @var Client403ForbiddenException $e
             */
            $this->assertSame('Requested endpoint, element or action is forbidden.', $e->getDetail());
        }
    }

    public function testCheckForDuplicateUniqueUserIdentifierWithDuplicate(): void
    {
        $emberNexusConfiguration = $this->createMock(EmberNexusConfiguration::class);
        $emberNexusConfiguration->method('getRegisterUniqueIdentifier')->willReturn('email');

        $expectedCypherQuery = 'MATCH (u:User {email: $uniqueUserIdentifier}) RETURN count(u) AS count';

        $null = null;
        $cypherClient = $this->createMock(ClientInterface::class);
        $cypherClient->expects($this->once())
            ->method('runStatement')
            ->with(
                $this->callback(function (Statement $statement) use ($expectedCypherQuery) {
                    return $statement->getText() === $expectedCypherQuery;
                })
            )
            ->willReturn(new SummarizedResult(
                $null,
                [
                    new CypherMap([
                        'count' => 1,
                    ]),
                ]
            ));
        $cypherEntityManager = $this->createMock(EntityManager::class);
        $cypherEntityManager->method('getClient')->willReturn($cypherClient);
        $postRegisterController = $this->getPostRegisterController(
            cypherEntityManager: $cypherEntityManager,
            emberNexusConfiguration: $emberNexusConfiguration
        );
        $method = new ReflectionMethod(PostRegisterController::class, 'checkForDuplicateUniqueUserIdentifier');

        $userId = Uuid::generate();
        try {
            $method->invokeArgs($postRegisterController, [$userId]);
        } catch (Exception $e) {
            $this->assertInstanceOf(Client400ReservedIdentifierException::class, $e);
        }
    }

    public function testCheckForDuplicateUniqueUserIdentifierWithNoDuplicate(): void
    {
        $emberNexusConfiguration = $this->createMock(EmberNexusConfiguration::class);
        $emberNexusConfiguration->method('getRegisterUniqueIdentifier')->willReturn('email');

        $expectedCypherQuery = 'MATCH (u:User {email: $uniqueUserIdentifier}) RETURN count(u) AS count';

        $null = null;
        $cypherClient = $this->createMock(ClientInterface::class);
        $cypherClient->expects($this->once())
            ->method('runStatement')
            ->with(
                $this->callback(function (Statement $statement) use ($expectedCypherQuery) {
                    return $statement->getText() === $expectedCypherQuery;
                })
            )
            ->willReturn(new SummarizedResult(
                $null,
                [
                    new CypherMap([
                        'count' => 0,
                    ]),
                ]
            ));
        $cypherEntityManager = $this->createMock(EntityManager::class);
        $cypherEntityManager->method('getClient')->willReturn($cypherClient);
        $postRegisterController = $this->getPostRegisterController(
            cypherEntityManager: $cypherEntityManager,
            emberNexusConfiguration: $emberNexusConfiguration
        );
        $method = new ReflectionMethod(PostRegisterController::class, 'checkForDuplicateUniqueUserIdentifier');

        $userId = Uuid::generate();
        $method->invokeArgs($postRegisterController, [$userId]);
    }

    public function testCheckUniqueUserIdentifierAgainstRegexWithDisabledRegex(): void
    {
        $emberNexusConfiguration = $this->createMock(EmberNexusConfiguration::class);
        $emberNexusConfiguration->method('getRegisterUniqueIdentifierRegex')->willReturn(false);
        $postRegisterController = $this->getPostRegisterController(
            emberNexusConfiguration: $emberNexusConfiguration
        );
        $method = new ReflectionMethod(PostRegisterController::class, 'checkUniqueUserIdentifierAgainstRegex');

        $method->invokeArgs($postRegisterController, ['anything goes']);
        $this->assertTrue(true);
    }

    public function testCheckUniqueUserIdentifierAgainstRegexWithMatchingValue(): void
    {
        $emberNexusConfiguration = $this->createMock(EmberNexusConfiguration::class);
        $emberNexusConfiguration->method('getRegisterUniqueIdentifierRegex')->willReturn('/^[0-9]+$/');
        $postRegisterController = $this->getPostRegisterController(
            emberNexusConfiguration: $emberNexusConfiguration
        );
        $method = new ReflectionMethod(PostRegisterController::class, 'checkUniqueUserIdentifierAgainstRegex');

        $method->invokeArgs($postRegisterController, ['1234']);
        $this->assertTrue(true);
    }

    public function testCheckUniqueUserIdentifierAgainstRegexWithNonMatchingValue(): void
    {
        $emberNexusConfiguration = $this->createMock(EmberNexusConfiguration::class);
        $emberNexusConfiguration->method('getRegisterUniqueIdentifierRegex')->willReturn('/^[0-9]+$/');

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('url');
        $client400BadContentExceptionFactory = new Client400BadContentExceptionFactory($urlGenerator);

        $postRegisterController = $this->getPostRegisterController(
            emberNexusConfiguration: $emberNexusConfiguration,
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory
        );
        $method = new ReflectionMethod(PostRegisterController::class, 'checkUniqueUserIdentifierAgainstRegex');

        try {
            $method->invokeArgs($postRegisterController, ['not-numeric']);
            $this->fail('Expected exception Client400BadContentException was not thrown.');
        } catch (Exception $e) {
            $this->assertInstanceOf(Client400BadContentException::class, $e);
        }
    }

    public function testCreateCreatedResponse(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('url');
        $postRegisterController = $this->getPostRegisterController(
            router: $urlGenerator
        );
        $method = new ReflectionMethod(PostRegisterController::class, 'createCreatedResponse');

        $userId = Uuid::generate();
        $response = $method->invokeArgs($postRegisterController, [$userId]);
        $this->assertInstanceOf(CreatedResponse::class, $response);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('url', $response->headers->get('Location'));
    }
}
