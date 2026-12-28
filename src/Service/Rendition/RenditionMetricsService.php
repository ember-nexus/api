<?php

declare(strict_types=1);

namespace App\Service\Rendition;

use App\Type\RedisPrefixType;
use Predis\Client as RedisClient;

/**
 * The counter `ember_nexus_rendition_requests_total{rendition, outcome}`, kept in Redis like the counters of workers.
 */
class RenditionMetricsService
{
    public const string SERVED = 'served';
    public const string NOT_FOUND = 'not_found';
    public const string ENQUEUED = 'enqueued';
    public const array OUTCOMES = [self::SERVED, self::NOT_FOUND, self::ENQUEUED];

    public function __construct(
        private RedisClient $redisClient,
    ) {
    }

    public function record(string $rendition, string $outcome): void
    {
        $this->redisClient->hincrby(RedisPrefixType::RENDITION_METRICS_REQUESTS->value, $rendition.'|'.$outcome, 1);
    }

    /**
     * @return array<string, array<string, int>> counts by rendition name and outcome
     */
    public function get(): array
    {
        $counters = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($this->redisClient->hgetall(RedisPrefixType::RENDITION_METRICS_REQUESTS->value) as $field => $count) {
            [$rendition, $outcome] = array_pad(explode('|', (string) $field, 2), 2, '');
            $counters[$rendition][$outcome] = is_numeric($count) ? (int) $count : 0;
        }

        return $counters;
    }
}
