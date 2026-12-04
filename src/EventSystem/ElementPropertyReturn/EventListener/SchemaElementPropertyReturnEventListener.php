<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyReturn\EventListener;

use App\Contract\NodeElementInterface;
use App\EventSystem\ElementPropertyReturn\Event\ElementPropertyReturnEvent;
use App\Service\CapabilityService;
use App\Service\Schema\BuiltInSchemaProvider;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The internal properties (`_` prefix) of schema related nodes, e.g. the full definitions inside of a `SchemaRevision`,
 * are only part of the response if.
 *
 * - the request is a direct read of the element, i.e. not a search, and
 * - the token of the request has the capability `schema.manage`.
 *
 * Everybody else sees the normal view.
 */
class SchemaElementPropertyReturnEventListener
{
    /**
     * Routes which return elements as the result of a direct request.
     */
    public const array FULL_VIEW_ROUTES = [
        'get-element',
        'get-schema-collection',
        'get-schema',
        'put-schema',
        'patch-schema',
        'delete-schema',
        'get-schema-revisions',
        'get-migration',
        'get-migration-collection',
    ];

    public function __construct(
        private RequestStack $requestStack,
        private CapabilityService $capabilityService,
    ) {
    }

    #[AsEventListener]
    public function onElementPropertyReturnEvent(ElementPropertyReturnEvent $event): void
    {
        $element = $event->getElement();
        if (!($element instanceof NodeElementInterface)) {
            return;
        }
        if (!in_array($element->getLabel(), BuiltInSchemaProvider::MANAGED_LABELS, true)) {
            return;
        }
        if ($this->isFullViewAllowed()) {
            return;
        }
        foreach (array_keys($element->getProperties()) as $propertyName) {
            if (str_starts_with($propertyName, '_')) {
                $event->addBlockedProperty($propertyName);
            }
        }
    }

    private function isFullViewAllowed(): bool
    {
        $route = $this->requestStack->getCurrentRequest()?->attributes->get('_route');
        if (!is_string($route) || !in_array($route, self::FULL_VIEW_ROUTES, true)) {
            return false;
        }

        return $this->capabilityService->hasEffectiveCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE);
    }
}
