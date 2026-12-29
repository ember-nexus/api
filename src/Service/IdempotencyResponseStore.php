<?php

declare(strict_types=1);

namespace App\Service;

use App\Factory\Type\RedisKeyFactory;
use App\Service\Mphf\SystemBucketService;
use App\Type\IdempotencyRecord;
use JsonException;
use Predis\Client as RedisClient;

use function json_decode;
use function Safe\base64_decode;
use function Safe\json_encode;

/**
 * Stores the responses of requests with an `Idempotency-Key` in the system bucket, and remembers in Redis which keys
 * have one, so that a new key needs no request to S3.
 *
 * Time is divided into epochs as long as the configured lifetime, which every instance computes from its own clock:
 *
 * - `idempotency/<epoch>/<first two characters of the hash>/<hash>.json` holds a response.
 * - `idempotency-filter:<epoch>` is a Bloom filter (Redis 8) of the hashes of this epoch, it expires on its own. A
 *   Bloom filter has false positives but no false negatives, so only a "maybe" is checked in S3.
 *
 * A response is found in the epoch in which it was stored and in the following one, so it is kept for at least the
 * lifetime and at most twice as long. Objects of older epochs are deleted by `cron:delete-idempotency-responses`.
 */
class IdempotencyResponseStore
{
    public const string BUCKET_PREFIX = 'idempotency/';

    // the filter grows if an epoch has more keys; this capacity needs about 180 KB
    private const int FILTER_CAPACITY = 100000;
    private const float FILTER_ERROR_RATE = 0.001;

    private const string LOOKUP_SCRIPT = <<<'LUA'
        local found = {}
        for i = 1, #KEYS do found[i] = redis.call('BF.EXISTS', KEYS[i], ARGV[1]) end
        return found
        LUA;

    // BF.RESERVE and BF.ADD instead of BF.INSERT, which Dragonfly does not have
    private const string ADD_SCRIPT = <<<'LUA'
        if redis.call('EXISTS', KEYS[1]) == 0 then redis.call('BF.RESERVE', KEYS[1], ARGV[3], ARGV[2]) end
        redis.call('BF.ADD', KEYS[1], ARGV[1])
        redis.call('EXPIREAT', KEYS[1], ARGV[4])
        return 1
        LUA;

    public function __construct(
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private SystemBucketService $systemBucketService,
        private int $idempotencyKeyTtl,
    ) {
    }

    public function find(string $hashedKey): ?IdempotencyRecord
    {
        $currentEpoch = $this->getCurrentEpoch();
        // the next one as well: the clock of another instance can be slightly ahead
        $epochs = [$currentEpoch, $currentEpoch - 1, $currentEpoch + 1];
        /** @var list<int> $found */
        $found = $this->redisClient->eval(
            self::LOOKUP_SCRIPT,
            count($epochs),
            ...array_map(fn (int $epoch): string => (string) $this->redisKeyFactory->getIdempotencyFilterRedisKey($epoch), $epochs),
            ...[$hashedKey]
        );
        foreach ($epochs as $index => $epoch) {
            if (1 !== ($found[$index] ?? 0)) {
                continue;
            }
            $record = $this->decode($this->systemBucketService->get($this->getObjectKey($epoch, $hashedKey)));
            if (null !== $record) {
                return $record;
            }
        }

        return null;
    }

    public function save(string $hashedKey, IdempotencyRecord $record): void
    {
        $epoch = $this->getCurrentEpoch();
        // the object first: the filter must never name a response which is not there yet
        $this->systemBucketService->put($this->getObjectKey($epoch, $hashedKey), json_encode([
            'fingerprint' => $record->getFingerprint(),
            'status' => $record->getStatus(),
            'headers' => $record->getHeaders(),
            'body' => base64_encode($record->getBody()),
        ]));
        $this->redisClient->eval(
            self::ADD_SCRIPT,
            1,
            (string) $this->redisKeyFactory->getIdempotencyFilterRedisKey($epoch),
            $hashedKey,
            (string) self::FILTER_CAPACITY,
            (string) self::FILTER_ERROR_RATE,
            (string) (($epoch + 2) * $this->getLifetime()),
        );
    }

    /**
     * Deletes the objects of epochs which are not read anymore.
     *
     * @param int|null $deadline unix timestamp after which no further objects are deleted
     *
     * @return int number of deleted objects
     */
    public function deleteExpired(?int $deadline = null): int
    {
        $currentEpoch = $this->getCurrentEpoch();
        $readableFolders = array_map(
            static fn (int $epoch): string => sprintf('%s%d/', self::BUCKET_PREFIX, $epoch),
            [$currentEpoch - 1, $currentEpoch, $currentEpoch + 1]
        );
        $deleted = 0;
        foreach ($this->systemBucketService->listFolders(self::BUCKET_PREFIX) as $folder) {
            // everything else, so that folders of a previously configured lifetime are deleted as well
            if (!in_array($folder, $readableFolders, true)) {
                $deleted += $this->systemBucketService->deleteByPrefix($folder, $deadline);
            }
        }

        return $deleted;
    }

    public function getCurrentEpoch(): int
    {
        return intdiv(time(), $this->getLifetime());
    }

    private function getLifetime(): int
    {
        return max(1, $this->idempotencyKeyTtl);
    }

    private function getObjectKey(int $epoch, string $hashedKey): string
    {
        return sprintf('%s%d/%s/%s.json', self::BUCKET_PREFIX, $epoch, substr($hashedKey, 0, 2), $hashedKey);
    }

    private function decode(?string $value): ?IdempotencyRecord
    {
        if (null === $value) {
            return null;
        }
        try {
            /** @var array{fingerprint: string, status: int, headers: array<string, list<string>>, body: string} $data */
            $data = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return new IdempotencyRecord($data['fingerprint'], $data['status'], $data['headers'], base64_decode($data['body'], true));
    }
}
