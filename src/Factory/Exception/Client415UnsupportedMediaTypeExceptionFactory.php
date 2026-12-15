<?php

declare(strict_types=1);

namespace App\Factory\Exception;

use App\Exception\Client415UnsupportedMediaTypeException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class Client415UnsupportedMediaTypeExceptionFactory
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @param array<string, mixed> $additionalProperties
     */
    public function createFromDetail(string $detail, array $additionalProperties = []): Client415UnsupportedMediaTypeException
    {
        return new Client415UnsupportedMediaTypeException(
            $this->urlGenerator->generate(
                'exception-detail',
                [
                    'code' => '415',
                    'name' => 'unsupported-media-type',
                ],
                UrlGeneratorInterface::ABSOLUTE_URL
            ),
            detail: $detail,
            additionalProperties: $additionalProperties
        );
    }
}
