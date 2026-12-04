<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointWithoutAuthentication;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400ReservedIdentifierExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Security\UserPasswordHasher;
use App\Service\CreateElementFromRawDataService;
use App\Service\ElementManager;
use App\Service\RequestUtilService;
use App\Service\UserRoleService;
use App\Type\Response\CreatedResponse;
use App\Type\RoleAssignment;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Laudis\Neo4j\Databags\Statement;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

class PostRegisterController extends AbstractController
{
    public function __construct(
        private ElementManager $elementManager,
        private CypherEntityManager $cypherEntityManager,
        private UrlGeneratorInterface $router,
        private UserPasswordHasher $userPasswordHasher,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private RequestUtilService $requestUtilService,
        private CreateElementFromRawDataService $createElementFromRawDataService,
        private UserRoleService $userRoleService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client400ReservedIdentifierExceptionFactory $client400ReservedIdentifierExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(exposedHeaders: ['Location'])]
    #[Route(
        '/register',
        name: 'post-register',
        methods: ['POST']
    )]
    #[EndpointWithoutAuthentication]
    public function postRegister(Request $request): CreatedResponse
    {
        if (!$this->emberNexusConfiguration->isRegisterEnabled()) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate();
        }

        $body = $this->requestUtilService->getJsonBodyFromRequest($request);
        $rawData = $this->requestUtilService->getDataFromBody($body);

        $this->requestUtilService->validateTypeFromBody('User', $body);
        $userId = Uuid::generate();
        $password = $this->requestUtilService->getStringFromBody('password', $body);
        $uniqueUserIdentifier = $this->requestUtilService->getUniqueUserIdentifierFromBodyAndData($body);
        $this->checkUniqueUserIdentifierAgainstRegex($uniqueUserIdentifier);
        $this->checkForDuplicateUniqueUserIdentifier($uniqueUserIdentifier);

        $uniqueIdentifier = $this->emberNexusConfiguration->getRegisterUniqueIdentifier();

        $userNode = $this->createElementFromRawDataService->createElementFromRawData(
            $userId,
            'User',
            rawData: $rawData,
            skipReservedTypeCheck: true
        );
        $userNode->addProperty($uniqueIdentifier, $uniqueUserIdentifier);
        // the registering caller is anonymous, so the new user is its own creator
        $userNode->addProperty('createdBy', $userId->toString());
        $userNode->addProperty('updatedBy', $userId->toString());
        $userNode->addProperty('_passwordHash', $this->userPasswordHasher->hashPassword($password));
        // assigned once on creation; later changes of the configuration do not affect existing users
        $defaultRoleAssignments = $this->userRoleService->createInitialAssignments(
            $this->emberNexusConfiguration->getRegisterDefaultRoles(),
            RoleAssignment::ISSUER_REGISTER
        );
        if (count($defaultRoleAssignments) > 0) {
            $userNode->addProperty(UserRoleService::PROPERTY_NAME, $defaultRoleAssignments);
        }
        $this->elementManager->create($userNode);
        $this->elementManager->flush();

        return $this->createCreatedResponse($userId);
    }

    /**
     * The configured regex is already validated as a compilable pattern when the configuration is built (see
     * {@see EmberNexusConfiguration::setRegisterUniqueIdentifierRegex()}), so preg_match can not fail here.
     *
     * @throws \App\Exception\Client400BadContentException
     */
    private function checkUniqueUserIdentifierAgainstRegex(string $uniqueUserIdentifier): void
    {
        $uniqueIdentifierRegex = $this->emberNexusConfiguration->getRegisterUniqueIdentifierRegex();
        if (false === $uniqueIdentifierRegex) {
            return;
        }
        if (!\Safe\preg_match($uniqueIdentifierRegex, $uniqueUserIdentifier)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('uniqueUserIdentifier', sprintf("to match the configured pattern '%s'", $uniqueIdentifierRegex), $uniqueUserIdentifier);
        }
    }

    /**
     * @throws \App\Exception\Client400ReservedIdentifierException
     */
    private function checkForDuplicateUniqueUserIdentifier(string $uniqueUserIdentifier): void
    {
        $uniqueIdentifier = $this->emberNexusConfiguration->getRegisterUniqueIdentifier();
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf(
                'MATCH (u:User {%s: $uniqueUserIdentifier}) RETURN count(u) AS count',
                $uniqueIdentifier
            ),
            [
                'uniqueUserIdentifier' => $uniqueUserIdentifier,
            ]
        ));
        $rawCount = $res->first()->get('count');
        if (!is_int($rawCount)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property count as int, not %s.', get_debug_type($rawCount))); // @codeCoverageIgnore
        }
        if ($rawCount > 0) {
            throw $this->client400ReservedIdentifierExceptionFactory->createFromTemplate($uniqueUserIdentifier);
        }
    }

    private function createCreatedResponse(Uuid $userId): CreatedResponse
    {
        return new CreatedResponse(
            $this->router->generate(
                'get-element',
                [
                    'id' => $userId,
                ]
            )
        );
    }
}
