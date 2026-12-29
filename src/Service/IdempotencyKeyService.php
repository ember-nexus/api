<?php

declare(strict_types=1);

namespace App\Service;

use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Type\IdempotencyRecord;
use App\Type\Uuid;
use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

use function Safe\json_encode;
use function Safe\preg_match;

/**
 * Handles the request header `Idempotency-Key` (draft-ietf-httpapi-idempotency-key-header): parses it, fingerprints
 * requests and lets only one request per key run at a time, see {@see IdempotencyResponseStore} for the responses. Keys
 * are scoped to the user, and expire on their own.
 */
class IdempotencyKeyService
{
    public const string HEADER_NAME = 'Idempotency-Key';
    public const int MIN_KEY_LENGTH = 16;
    public const int MAX_KEY_LENGTH = 128;

    /**
     * How long a key stays reserved by a request which never finished, e.g. because the process died, or whose response
     * could not be stored. Longer than the longest request, which is an upload, see {@see UploadLockService}.
     */
    public const int PROCESSING_TTL_IN_MILLISECONDS = UploadLockService::TTL_IN_MILLISECONDS;

    private const int TOKEN_LENGTH = 32;

    /**
     * Request headers which change what a request does, and are therefore part of its fingerprint. Preconditions like
     * `If-Match` are not part of it: they decide whether a request is executed, not what it does.
     *
     * @var list<string>
     */
    private const array FINGERPRINTED_HEADERS = [
        'Content-Type',
        'Content-Disposition',
        'Content-Digest',
        'Repr-Digest',
        'Upload-Complete',
        'Upload-Length',
        'Prefer',
    ];

    public function __construct(
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private RequestContentService $requestContentService,
        private IdempotencyResponseStore $idempotencyResponseStore,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * The key of the request, null if it has none. It is a string of a structured header field (RFC 9651), so it has to
     * be sent in double quotes.
     */
    public function getKeyFromRequest(Request $request): ?string
    {
        $values = $request->headers->all(self::HEADER_NAME);
        if ([] === $values) {
            return null;
        }
        if (1 !== count($values)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("Header 'Idempotency-Key' must only be sent once.");
        }
        $value = trim((string) $values[0], " \t");
        if (1 !== preg_match('/^"(?:[\x20\x21\x23-\x5B\x5D-\x7E]|\\\\["\\\\])*"$/', $value)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("Header 'Idempotency-Key' must be a single string of printable ASCII characters in double quotes.");
        }
        $key = strtr(substr($value, 1, -1), ['\\"' => '"', '\\\\' => '\\']);
        if (strlen($key) < self::MIN_KEY_LENGTH || strlen($key) > self::MAX_KEY_LENGTH) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Header 'Idempotency-Key' must contain a key of %d to %d characters, got %d.", self::MIN_KEY_LENGTH, self::MAX_KEY_LENGTH, strlen($key)));
        }

        return $key;
    }

    /**
     * Identifies what a request asks for, so that a key which is reused for another request is detected.
     */
    public function getFingerprint(Request $request, bool $includeBody): string
    {
        $headers = [];
        foreach (self::FINGERPRINTED_HEADERS as $name) {
            $headers[$name] = $request->headers->all($name);
        }
        $body = null;
        if ($includeBody) {
            $body = hash('sha256', $this->requestContentService->getContent($request));
        } else {
            // the only thing which is known about the content without reading it
            $headers['Content-Length'] = $request->headers->all('Content-Length');
        }

        return hash('sha256', json_encode([
            $request->getMethod(),
            $request->getPathInfo(),
            $request->getQueryString(),
            array_map(static fn (array $values): string => implode(',', array_map(strval(...), $values)), $headers),
            $body,
        ], JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Reserves the key for a request.
     *
     * @return IdempotencyRecord|string the token of the reservation if the key is reserved now, to be passed to
     *                                  complete() or release(); otherwise the stored response, or a record without
     *                                  status if a request with the key is still running
     */
    public function reserve(Uuid $userId, string $key, string $fingerprint): IdempotencyRecord|string
    {
        $hashedKey = $this->hashKey($userId, $key);
        $lockKey = (string) $this->redisKeyFactory->getIdempotencyLockRedisKey($hashedKey);
        $token = bin2hex(random_bytes(intdiv(self::TOKEN_LENGTH, 2)));
        if (null === $this->redisClient->set($lockKey, $token.$fingerprint, 'PX', self::PROCESSING_TTL_IN_MILLISECONDS, 'NX')) {
            // if the lock was released in between, the client repeats the request after the 409
            $value = $this->redisClient->get($lockKey);

            return new IdempotencyRecord(null === $value ? $fingerprint : substr($value, self::TOKEN_LENGTH));
        }
        // looked up while the lock is held, a running request releases it only after its response is stored
        try {
            $record = $this->idempotencyResponseStore->find($hashedKey);
        } catch (Throwable $exception) {
            $this->releaseLock($hashedKey, $token);
            throw $exception;
        }
        if (null === $record) {
            return $token;
        }
        $this->releaseLock($hashedKey, $token);

        return $record;
    }

    /**
     * Stores the response of the request which reserved the key.
     */
    public function complete(Uuid $userId, string $key, string $token, IdempotencyRecord $record): void
    {
        $hashedKey = $this->hashKey($userId, $key);
        try {
            $this->idempotencyResponseStore->save($hashedKey, $record);
        } catch (Throwable $exception) {
            // the request was executed, its client has to learn that. The lock stays, as a repetition would run the
            // request again: until it expires, it is answered with 409
            $this->logger->warning('Unable to store the response of a request with an idempotency key.', ['exception' => $exception]);

            return;
        }
        $this->releaseLock($hashedKey, $token);
    }

    /**
     * Frees a reserved key, so that the request can be sent again.
     */
    public function release(Uuid $userId, string $key, string $token): void
    {
        $this->releaseLock($this->hashKey($userId, $key), $token);
    }

    private function releaseLock(string $hashedKey, string $token): void
    {
        // a request which outlived its lock must not remove the one of its successor. Not atomic, like
        // UploadLockService::release(): the lock would have to expire between the two commands
        $lockKey = (string) $this->redisKeyFactory->getIdempotencyLockRedisKey($hashedKey);
        if (str_starts_with((string) $this->redisClient->get($lockKey), $token)) {
            $this->redisClient->del([$lockKey]);
        }
    }

    // scoped to the user, so that users can neither collide with nor read the keys of each other
    private function hashKey(Uuid $userId, string $key): string
    {
        return hash('sha256', $userId->toString().':'.$key);
    }
}
