<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyReset\EventListener;

use App\Contract\NodeElementInterface;
use App\EventSystem\ElementPropertyReset\Event\ElementPropertyResetEvent;
use App\Service\Embedding\EmbeddingSourceService;
use App\Service\Schema\SchemaService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Vectors which embeddings calculate can not be written by requests, so PUT keeps them; whether they are still up to
 * date is decided afterwards, see
 * {@see \App\EventSystem\ElementPropertyChange\EventListener\EmbeddingElementPropertyChangeEventListener}.
 */
class EmbeddingElementPropertyResetEventListener
{
    public function __construct(
        #[Autowire(lazy: true)]
        private SchemaService $schemaService,
        private EmbeddingSourceService $embeddingSourceService,
    ) {
    }

    #[AsEventListener]
    public function onElementPropertyResetEvent(ElementPropertyResetEvent $event): void
    {
        $element = $event->getElement();
        $type = $element instanceof NodeElementInterface ? $element->getLabel() : $element->getType();
        if (null === $type) {
            return;
        }
        $schema = $this->schemaService->getEffective($type);
        if (null === $schema) {
            return;
        }
        foreach (array_keys($this->embeddingSourceService->getEmbeddings($schema)) as $name) {
            $event->addPropertyNameToBeKept($name);
        }
    }
}
