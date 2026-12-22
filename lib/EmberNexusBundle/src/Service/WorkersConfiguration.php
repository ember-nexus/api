<?php

declare(strict_types=1);

namespace EmberNexusBundle\Service;

/**
 * Settings of workers and their jobs, the configuration key `workers`.
 */
final readonly class WorkersConfiguration
{
    public const string PRIORITY_HIGH = 'high';
    public const string PRIORITY_NORMAL = 'normal';
    public const string PRIORITY_LOW = 'low';
    public const array PRIORITIES = [self::PRIORITY_HIGH, self::PRIORITY_NORMAL, self::PRIORITY_LOW];

    /**
     * @param list<int>          $backoffInSeconds          delay before attempt 2, 3, 4 and following ones
     * @param list<int>          $deadLetterReplayInSeconds delays of the automatic replays of dead letters
     * @param array<string, int> $priorityWeights           weights of `next` by priority name
     */
    public function __construct(
        public bool $matchInRequest = true,
        public int $tokenTtlInSeconds = 1800,
        public int $maxJobDurationInSeconds = 86400,
        public int $startWindowInSeconds = 1209600,
        public int $maxAttempts = 5,
        public array $backoffInSeconds = [180, 600, 3600],
        public array $deadLetterReplayInSeconds = [3600, 21600, 86400],
        public array $priorityWeights = [self::PRIORITY_HIGH => 6, self::PRIORITY_NORMAL => 3, self::PRIORITY_LOW => 1],
        public int $timeoutCheckIntervalInSeconds = 180,
        public int $enqueueAllPauseThreshold = 1000,
    ) {
    }

    /**
     * Delay before the given attempt, the last entry applies to all later attempts.
     *
     * @param int $attempt the number of the attempt which is about to start, at least 2
     */
    public function getBackoffInSecondsForAttempt(int $attempt): int
    {
        if ([] === $this->backoffInSeconds) {
            return 0;
        }
        $index = max(0, $attempt - 2);

        return $this->backoffInSeconds[min($index, count($this->backoffInSeconds) - 1)];
    }
}
