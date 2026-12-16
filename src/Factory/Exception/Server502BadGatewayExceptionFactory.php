<?php

declare(strict_types=1);

namespace App\Factory\Exception;

use App\Exception\Server502BadGatewayException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class Server502BadGatewayExceptionFactory
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @param array<string, mixed> $additionalProperties
     */
    public function createFromDetail(string $detail, array $additionalProperties = []): Server502BadGatewayException
    {
        return new Server502BadGatewayException(
            $this->urlGenerator->generate(
                'exception-detail',
                [
                    'code' => '502',
                    'name' => 'bad-gateway',
                ],
                UrlGeneratorInterface::ABSOLUTE_URL
            ),
            detail: $detail,
            additionalProperties: $additionalProperties
        );
    }
}
