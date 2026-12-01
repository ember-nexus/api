<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Factory\Type\RedisKeyFactory;
use DateTimeInterface;
use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Safe\DateTimeImmutable;
use stdClass;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function Safe\fclose;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\fopen;
use function Safe\glob;
use function Safe\mkdir;
use function Safe\preg_match;
use function Safe\rename;
use function Safe\unlink;
use function Safe\unserialize;

/**
 * Compiled cache of all stored schemas, which is needed for every write of an element.
 *
 * A Redis counter, the generation, is incremented whenever a schema changes (or is replaced as a whole, e.g. by a
 * backup load). Every instance has a file per generation, `<cache dir>/schemas/schemas-<generation>.cache`, which
 * contains all stored schemas, serialized; files of older generations are removed. The files are deliberately not PHP
 * files: every generation would stay in the opcache until it is full, and opcache restarts are not safe in FrankenPHP's
 * threaded mode (`zend_mm_heap corrupted`). If the file of the current generation is missing, the first request which needs it
 * builds it, other requests of the instance wait for it (file lock). Types which are not in the file do not have a
 * schema, there are no further lookups for them.
 *
 * Everything is read at most once per request. If the cache can't be used, e.g. because Redis or the directory are not
 * available, {@see getSchemas()} returns null and the caller reads the schemas from the database.
 */
class SchemaCacheService implements ResetInterface
{
    public const int BUILD_WAIT_IN_MILLISECONDS = 10000;
    private const int BUILD_RETRY_DELAY_IN_MICROSECONDS = 25000;
    private const string FILE_PREFIX = 'schemas-';

    private ?int $generation = null;
    private bool $generationRead = false;
    /** @var array<string, array<string, mixed>>|null */
    private ?array $schemas = null;
    private bool $unavailable = false;

    public function __construct(
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private LoggerInterface $logger,
        #[Autowire('%kernel.cache_dir%')]
        private string $cacheDirectory,
        private int $buildWaitInMilliseconds = self::BUILD_WAIT_IN_MILLISECONDS,
    ) {
    }

    public function reset(): void
    {
        $this->generation = null;
        $this->generationRead = false;
        $this->schemas = null;
        $this->unavailable = false;
    }

    /**
     * @return int|null null if Redis is not available
     */
    public function getGeneration(): ?int
    {
        if (!$this->generationRead) {
            $this->generationRead = true;
            try {
                $this->generation = $this->readGeneration();
            } catch (Throwable $throwable) {
                $this->logger->warning('Unable to read the generation of the schema cache.', ['exception' => $throwable]);
            }
        }

        return $this->generation;
    }

    /**
     * Makes every instance rebuild its file, call it after schemas were written.
     */
    public function invalidate(): void
    {
        $this->reset();
        try {
            $key = (string) $this->redisKeyFactory->getSchemaGenerationRedisKey();
            // the counter starts at a time based value, so that a counter which was lost (e.g. flushed Redis) never
            // reaches the generation of a file which is left over from before
            $this->redisClient->setnx($key, (string) $this->getInitialGeneration());
            $this->redisClient->incr($key);
        } catch (Throwable $throwable) {
            $this->logger->warning('Unable to invalidate the schema cache.', ['exception' => $throwable]);
        }
    }

    /**
     * @param callable(): array<string, array<string, mixed>> $builder reads all stored schemas, as cache arrays by name
     *
     * @return array<string, array<string, mixed>>|null the cache arrays of all stored schemas by name, null if the cache is not available
     */
    public function getSchemas(callable $builder): ?array
    {
        if (null !== $this->schemas) {
            return $this->schemas;
        }
        if ($this->unavailable) {
            return null;
        }
        try {
            $generation = $this->getGeneration();
            if (null === $generation) {
                $this->unavailable = true;

                return null;
            }

            return $this->schemas = $this->readFile($generation) ?? $this->build($generation, $builder);
        } catch (Throwable $throwable) {
            $this->unavailable = true;
            $this->logger->warning('Unable to use the compiled schema cache, reading the schemas from the database.', ['exception' => $throwable]);

            return null;
        }
    }

    /**
     * @return array{generation: int|null, builtAt: string|null} builtAt is null if there is no file for the generation yet
     */
    public function getStatus(): array
    {
        $generation = $this->getGeneration();
        $builtAt = null;
        if (null !== $generation) {
            $data = $this->includeFile($generation);
            $builtAt = null === $data ? null : $data['builtAt'];
        }

        return ['generation' => $generation, 'builtAt' => $builtAt];
    }

    /**
     * Removes all compiled files, used when everything was deleted.
     */
    public function purge(): void
    {
        foreach ($this->listFiles() as $file) {
            $this->deleteFile($file);
        }
    }

    private function readGeneration(): ?int
    {
        $key = (string) $this->redisKeyFactory->getSchemaGenerationRedisKey();
        $value = $this->redisClient->get($key);
        if (null === $value) {
            $this->redisClient->setnx($key, (string) $this->getInitialGeneration());
            $value = $this->redisClient->get($key);
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    private function getInitialGeneration(): int
    {
        return time() * 1000;
    }

    private function getDirectory(): string
    {
        return rtrim($this->cacheDirectory, '/').'/schemas';
    }

    private function getFile(int $generation): string
    {
        return sprintf('%s/%s%d.cache', $this->getDirectory(), self::FILE_PREFIX, $generation);
    }

    /**
     * @return list<string>
     */
    private function listFiles(): array
    {
        /** @var list<string> $files */
        $files = glob($this->getDirectory().'/'.self::FILE_PREFIX.'*.cache');

        return $files;
    }

    /**
     * @return array<string, array<string, mixed>>|null
     */
    private function readFile(int $generation): ?array
    {
        return $this->includeFile($generation)['schemas'] ?? null;
    }

    /**
     * @return array{generation: int, builtAt: string, schemas: array<string, array<string, mixed>>}|null null if the file does not exist or is invalid
     */
    private function includeFile(int $generation): ?array
    {
        $file = $this->getFile($generation);
        if (!is_file($file)) {
            return null;
        }
        try {
            $data = unserialize(file_get_contents($file), ['allowed_classes' => [stdClass::class]]);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($data) || ($data['generation'] ?? null) !== $generation || !is_string($data['builtAt'] ?? null) || !is_array($data['schemas'] ?? null)) {
            return null;
        }

        /** @var array{generation: int, builtAt: string, schemas: array<string, array<string, mixed>>} $data */
        return $data;
    }

    /**
     * @param callable(): array<string, array<string, mixed>> $builder
     *
     * @return array<string, array<string, mixed>>
     */
    private function build(int $generation, callable $builder): array
    {
        $directory = $this->getDirectory();
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        $lock = fopen($directory.'/build.lock', 'c');
        try {
            $waitedInMicroseconds = 0;
            while (!flock($lock, LOCK_EX | LOCK_NB)) { // @phpstan-ignore theCodingMachineSafe.function
                if ($waitedInMicroseconds >= $this->buildWaitInMilliseconds * 1000) {
                    throw new RuntimeException('Another process builds the schema cache for too long.');
                }
                usleep(self::BUILD_RETRY_DELAY_IN_MICROSECONDS);
                $waitedInMicroseconds += self::BUILD_RETRY_DELAY_IN_MICROSECONDS;
            }
            // the process which held the lock has built the file in the meantime
            $schemas = $this->readFile($generation);
            if (null === $schemas) {
                $schemas = $builder();
                $this->writeFile($generation, $schemas);
                $this->removeOutdatedFiles($generation);
            }

            return $schemas;
        } finally {
            flock($lock, LOCK_UN); // @phpstan-ignore theCodingMachineSafe.function
            fclose($lock);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $schemas
     */
    private function writeFile(int $generation, array $schemas): void
    {
        $file = $this->getFile($generation);
        $temporary = sprintf('%s.%s.tmp', $file, bin2hex(random_bytes(8)));
        $content = serialize([
            'generation' => $generation,
            'builtAt' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            'schemas' => $schemas,
        ]);
        try {
            file_put_contents($temporary, $content);
            rename($temporary, $file);
        } catch (Throwable $throwable) {
            $this->deleteFile($temporary);

            throw new RuntimeException(sprintf("Unable to write '%s'.", $file), 0, $throwable);
        }
    }

    private function removeOutdatedFiles(int $currentGeneration): void
    {
        foreach ($this->listFiles() as $file) {
            if (1 === preg_match('/schemas-(\d+)\.cache$/', $file, $matches) && (int) ($matches[1] ?? 0) < $currentGeneration) {
                $this->deleteFile($file);
            }
        }
    }

    private function deleteFile(string $file): void
    {
        if (is_file($file)) {
            unlink($file);
        }
    }
}
