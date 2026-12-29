<?php

declare(strict_types=1);

namespace App\Factory\Exception;

use App\Exception\Client424FailedDependencyException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class Client424FailedDependencyExceptionFactory
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function createFromDetail(string $detail): Client424FailedDependencyException
    {
        return new Client424FailedDependencyException(
            $this->urlGenerator->generate(
                'exception-detail',
                [
                    'code' => '424',
                    'name' => 'failed-dependency',
                ],
                UrlGeneratorInterface::ABSOLUTE_URL
            ),
            detail: $detail
        );
    }
}
