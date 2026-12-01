<?php

declare(strict_types=1);

namespace App\Factory\Exception;

use App\Exception\Client423LockedException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class Client423LockedExceptionFactory
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function createFromDetail(string $detail): Client423LockedException
    {
        return new Client423LockedException(
            $this->urlGenerator->generate(
                'exception-detail',
                [
                    'code' => '423',
                    'name' => 'locked',
                ],
                UrlGeneratorInterface::ABSOLUTE_URL
            ),
            detail: $detail
        );
    }

    public function createFromLockedType(string $type): Client423LockedException
    {
        return $this->createFromDetail(sprintf(
            "Elements of the type '%s' can't be changed right now, the databases are being prepared for its schema. Try again later.",
            $type
        ));
    }
}
