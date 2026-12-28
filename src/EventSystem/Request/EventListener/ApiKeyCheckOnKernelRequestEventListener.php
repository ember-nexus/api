<?php

declare(strict_types=1);

namespace App\EventSystem\Request\EventListener;

use App\Exception\InvalidJwtException;
use App\Factory\Exception\Client401UnauthorizedExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Security\AuthorizationHeaderParser;
use App\Security\AuthProvider;
use App\Security\TokenGenerator;
use App\Service\ElementManager;
use App\Service\Jwt\JwtService;
use App\Type\RedisPrefixType;
use App\Type\TokenStateType;
use App\Type\UserIdAndTokenIdObject;
use App\Type\Uuid;
use App\Type\Worker\JobScope;
use JsonException;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Types\DateTime as LaudisDateTime;
use Laudis\Neo4j\Types\DateTimeZoneId;
use Predis\Client as RedisClient;
use Safe\DateTime;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

class ApiKeyCheckOnKernelRequestEventListener
{
    public function __construct(
        private TokenGenerator $tokenGenerator,
        private AuthorizationHeaderParser $authorizationHeaderParser,
        private CypherEntityManager $cypherEntityManager,
        private RedisClient $redisClient,
        private AuthProvider $authProvider,
        private ElementManager $elementManager,
        private JwtService $jwtService,
        private Client401UnauthorizedExceptionFactory $client401UnauthorizedExceptionFactory,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    #[AsEventListener]
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        // `OPTIONS` never looks at the token: clients ask before they authenticate, or with another authentication scheme
        if ($event->getRequest()->isMethod(Request::METHOD_OPTIONS)) {
            return;
        }

        if (!$event->getRequest()->headers->has('Authorization')) {
            return;
        }

        $bearer = $this->authorizationHeaderParser->extractBearerCredentials($event->getRequest()->headers->get('Authorization') ?? '');
        if (null !== $bearer && JwtService::looksLikeJwt($bearer)) {
            $this->authenticateWithJwt($event->getRequest(), $bearer);

            return;
        }

        $token = $this->extractTokenFromRequest($event->getRequest());

        $userIdAndTokenIdObject = $this->getUserIdAndTokenIdFromTokenObjectFromRedis($token);

        if (!$userIdAndTokenIdObject) {
            $userIdAndTokenIdObject = $this->getUserIdAndTokenIdObjectFromTokenFromCypher($token);
        }

        $this->authProvider->setUserAndToken(
            $userIdAndTokenIdObject->getUserId(),
            $userIdAndTokenIdObject->getTokenId(),
            $this->tokenGenerator->hashToken($token),
            false,
            $userIdAndTokenIdObject->getTokenCapabilities()
        );
    }

    /**
     * Authenticates a request with the JWT of a job: the worker user acts, with the scope of the job and without
     * capabilities. Job endpoints check the state of the job themselves (409), all other endpoints need a job which
     * is in progress in the attempt of the token.
     */
    private function authenticateWithJwt(Request $request, string $jwt): void
    {
        try {
            ['header' => $header, 'claims' => $claims] = $this->jwtService->verify($jwt);
            // the key which signed this token is added by the API, so a forger can not leave it out
            $kids = $this->jwtService->getOriginKids($claims);
            if (is_string($header['kid'] ?? null)) {
                $kids = array_values(array_unique([...$kids, $header['kid']]));
            }
        } catch (InvalidJwtException) {
            throw $this->client401UnauthorizedExceptionFactory->createFromTemplate();
        }
        $scope = $this->buildJobScope($claims, $kids);
        if (null === $scope) {
            throw $this->client401UnauthorizedExceptionFactory->createFromTemplate();
        }
        if (!$this->isWorkerActiveForUser($scope) || !$this->isScopeOfJob($scope, !str_starts_with($request->getPathInfo(), '/job/'))) {
            throw $this->client401UnauthorizedExceptionFactory->createFromTemplate();
        }
        $this->authProvider->setUserAndToken($scope->userId)->setJobScope($scope);
    }

    /**
     * Disabling or deleting a worker, changing its user or deleting that user revokes its job tokens at once.
     */
    private function isWorkerActiveForUser(JobScope $scope): bool
    {
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (worker:Worker {id: $worker})-[:RUNS_AS]->(:User {id: $user}) WHERE coalesce(worker.enabled, true) RETURN worker.id',
            ['worker' => $scope->workerId, 'user' => $scope->userId->toString()]
        ));

        return 0 !== count($result);
    }

    /**
     * The claims have to be the ones of the job which was handed out. Job endpoints check the state of the job
     * themselves; for all other endpoints it has to be in progress.
     */
    private function isScopeOfJob(JobScope $scope, bool $mustBeInProgress): bool
    {
        /** @var array<string, string> $job */
        $job = $this->redisClient->hgetall(RedisPrefixType::WORKERS_JOB->value.$scope->jobId);
        if ([] === $job) {
            return !$mustBeInProgress;
        }
        if (($job['worker'] ?? null) !== $scope->workerId || ($job['user'] ?? null) !== $scope->userId->toString() || [$job['element'] ?? null] !== $scope->elementIds) {
            return false;
        }

        // a job which is not in progress anymore, e.g. because it failed or timed out, does not work anymore
        return !$mustBeInProgress || ('started' === ($job['state'] ?? null) && (string) $scope->attempt === ($job['attempt'] ?? null));
    }

    /**
     * @param array<string, mixed> $claims
     * @param list<string>         $kids
     */
    private function buildJobScope(array $claims, array $kids): ?JobScope
    {
        $sub = $claims['sub'] ?? null;
        $worker = $claims['worker'] ?? null;
        $job = $claims['job'] ?? null;
        $attempt = $claims['attempt'] ?? null;
        /** @psalm-suppress MixedAssignment */
        $scope = $claims['scope'] ?? null;
        $elements = is_array($scope) ? ($scope['elements'] ?? null) : null;
        if (!is_string($sub) || !Uuid::isValid($sub) || !is_string($worker) || !is_string($job) || !is_int($attempt) || !is_array($elements)) {
            return null;
        }
        $elementIds = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($elements as $elementId) {
            if (!is_string($elementId) || !Uuid::isValid($elementId)) {
                return null;
            }
            $elementIds[] = $elementId;
        }

        return new JobScope($job, $worker, $attempt, Uuid::fromString($sub), $elementIds, $kids);
    }

    private function getUserIdAndTokenIdObjectFromTokenFromCypher(string $token): UserIdAndTokenIdObject
    {
        $hashedToken = $this->tokenGenerator->hashToken($token);
        $res = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create(
                'MATCH (user:User)-[:OWNS]->(token:Token {hash: $hash, state: $state}) WHERE token.expirationDate IS NULL OR token.expirationDate > datetime() RETURN user.id, token.id, token.expirationDate',
                [
                    'hash' => $hashedToken,
                    'state' => TokenStateType::ACTIVE->value,
                ]
            )
        );

        if (0 === count($res)) {
            throw $this->client401UnauthorizedExceptionFactory->createFromTemplate();
        }

        if (count($res) > 1) {
            throw $this->client401UnauthorizedExceptionFactory->createFromTemplate();
        }

        $rawUserId = $res->first()->get('user.id');
        if (!is_string($rawUserId)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property user.id as string, not %s.', get_debug_type($rawUserId))); // @codeCoverageIgnore
        }
        $userId = Uuid::fromString($rawUserId);
        $rawTokenId = $res->first()->get('token.id');
        if (!is_string($rawTokenId)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property token.id as string, not %s.', get_debug_type($rawTokenId))); // @codeCoverageIgnore
        }
        $tokenId = Uuid::fromString($rawTokenId);

        $tokenLifetimeInRedis = 60 * 30; // 30 minutes

        $rawTokenExpiration = $res->first()->get('token.expirationDate');
        if (null !== $rawTokenExpiration) {
            if (!($rawTokenExpiration instanceof LaudisDateTime) && !($rawTokenExpiration instanceof DateTimeZoneId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property token.expirationDate as LaudisDateTime|DateTimeZoneId, not %s.', get_debug_type($rawTokenExpiration))); // @codeCoverageIgnore
            }
            $secondsUntilTokenExpires = $rawTokenExpiration->toDateTime()->getTimestamp() - (new DateTime())->getTimestamp();
            if ($secondsUntilTokenExpires <= 0) {
                // clock difference between Neo4j and PHP: the database just accepted the token, do not cache it
                $secondsUntilTokenExpires = 1;
            }
            $tokenLifetimeInRedis = min($tokenLifetimeInRedis, $secondsUntilTokenExpires);
        }

        $tokenCapabilities = $this->getTokenCapabilitiesFromElement($tokenId);

        $redisKey = $this->authProvider->getRedisTokenKeyFromHashedToken($hashedToken);
        $this->redisClient->hset($redisKey, 'token', $tokenId->toString());
        $this->redisClient->hset($redisKey, 'user', $userId->toString());
        $this->redisClient->hset($redisKey, 'capabilities', json_encode($tokenCapabilities, JSON_THROW_ON_ERROR));
        $this->redisClient->expire($redisKey, $tokenLifetimeInRedis);

        return new UserIdAndTokenIdObject(
            $userId,
            $tokenId,
            $tokenCapabilities
        );
    }

    /**
     * Capabilities are lists, which are not stored in the graph database but in the document database, therefore they
     * are read from the element. Tokens which were created before capabilities existed have none.
     *
     * @return list<string>
     */
    private function getTokenCapabilitiesFromElement(Uuid $tokenId): array
    {
        $tokenNode = $this->elementManager->getNode($tokenId);
        if (null === $tokenNode || 'Token' !== $tokenNode->getLabel() || !$tokenNode->hasProperty('capabilities')) {
            return [];
        }
        $rawCapabilities = $tokenNode->getProperty('capabilities');
        if (!is_array($rawCapabilities)) {
            return [];
        }

        return array_values(array_filter($rawCapabilities, is_string(...)));
    }

    private function getUserIdAndTokenIdFromTokenObjectFromRedis(string $rawToken): ?UserIdAndTokenIdObject
    {
        /** @var array<string, string> $data */
        $data = $this->redisClient->hgetall($this->authProvider->getRedisTokenKeyFromRawToken($rawToken));

        if (0 === count($data)) {
            return null;
        }

        if (!array_key_exists('token', $data)) {
            // redis data is corrupted -> recreate redis dataset indirectly
            return null;
        }
        if (!array_key_exists('user', $data)) {
            // redis data is corrupted -> recreate redis dataset indirectly
            return null;
        }
        if (!array_key_exists('capabilities', $data)) {
            // cached before capabilities existed -> recreate redis dataset indirectly
            return null;
        }
        try {
            $capabilities = json_decode($data['capabilities'], true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($capabilities)) {
            return null;
        }

        return new UserIdAndTokenIdObject(
            Uuid::fromString($data['user']),
            Uuid::fromString($data['token']),
            array_values(array_filter($capabilities, is_string(...)))
        );
    }

    private function extractTokenFromRequest(Request $request): string
    {
        $token = $this->authorizationHeaderParser->extractToken($request->headers->get('Authorization') ?? '');
        if (null === $token) {
            throw $this->client401UnauthorizedExceptionFactory->createFromTemplate();
        }

        return $token;
    }
}
