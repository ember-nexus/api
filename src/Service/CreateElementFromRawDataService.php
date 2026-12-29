<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\RawValueToNormalizedValue\Event\RawValueToNormalizedValueEvent;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400IncompleteMutualDependencyExceptionFactory;
use App\Factory\Exception\Client400ReservedIdentifierExceptionFactory;
use App\Factory\Exception\Client400ReservedTypeExceptionFactory;
use App\Helper\NullPropertyHelper;
use App\Helper\Regex;
use App\Helper\SchemaTypeNameHelper;
use App\Service\Schema\SchemaService;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\RelationElement;
use App\Type\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function Safe\preg_match;

class CreateElementFromRawDataService
{
    public const array RESERVED_TYPES = ['User', 'Token', 'Upload', 'Schema', 'SchemaRevision', 'Migration', 'HAS_REVISION', 'HAS_MIGRATION', 'Worker', 'RUNS_AS', 'default'];

    public function __construct(
        private ElementManager $elementManager,
        private EventDispatcherInterface $eventDispatcher,
        private SchemaService $schemaService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client400IncompleteMutualDependencyExceptionFactory $client400IncompleteMutualDependencyExceptionFactory,
        private Client400ReservedIdentifierExceptionFactory $client400ReservedIdentifierExceptionFactory,
        private Client400ReservedTypeExceptionFactory $client400ReservedTypeExceptionFactory,
    ) {
    }

    /**
     * @psalm-suppress MixedAssignment
     *
     * @SuppressWarnings("PHPMD.NPathComplexity")
     *
     * @param array<string, mixed> $rawData
     */
    public function createElementFromRawData(
        Uuid $elementId,
        string $type,
        ?Uuid $startNodeId = null,
        ?Uuid $endNodeId = null,
        array $rawData = [],
        bool $skipReservedTypeCheck = false,
    ): NodeElementInterface|RelationElementInterface {
        if (null !== $startNodeId && null === $endNodeId) {
            throw $this->client400IncompleteMutualDependencyExceptionFactory->createFromTemplate(['start', 'end'], ['start'], ['end']);
        }
        if (null === $startNodeId && null !== $endNodeId) {
            throw $this->client400IncompleteMutualDependencyExceptionFactory->createFromTemplate(['start', 'end'], ['end'], ['start']);
        }
        if ($this->elementManager->elementExists($elementId)) {
            throw $this->client400ReservedIdentifierExceptionFactory->createFromTemplate($elementId->toString());
        }

        /**
         * @var array<string, mixed> $normalizedData
         */
        $normalizedData = [];
        foreach ($rawData as $rawPropertyName => $rawPropertyValue) {
            $rawValueToNormalizedValueEvent = new RawValueToNormalizedValueEvent($rawPropertyValue);
            $this->eventDispatcher->dispatch($rawValueToNormalizedValueEvent);
            $normalizedData[$rawPropertyName] = NullPropertyHelper::strip($rawValueToNormalizedValueEvent->getNormalizedValue());
        }

        if (1 !== preg_match(Regex::TYPE, $type)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('type', 'string of 1 to 128 characters, starting with a letter, followed by letters, digits or underscores', $type);
        }

        if (in_array($type, self::RESERVED_TYPES, true) && !$skipReservedTypeCheck) {
            throw $this->client400ReservedTypeExceptionFactory->createFromTemplate($type);
        }

        // types which exist already are not renamed, new types have to follow the naming rules
        $kind = null !== $startNodeId ? ElementKind::RELATION : ElementKind::NODE;
        if (!SchemaTypeNameHelper::isValid($kind, $type) && !$this->schemaService->isKnownType($kind, $type)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('type', ElementKind::NODE === $kind ? 'a new node label in UpperCamelCase, e.g. SavedSearch' : 'a new relation type in SCREAMING_SNAKE_CASE, e.g. HAS_FILE', $type);
        }

        $elementPropertyChangeEvent = new ElementPropertyChangeEvent($type, null, $normalizedData, elementId: $elementId);
        $this->eventDispatcher->dispatch($elementPropertyChangeEvent);
        $verifiedData = $elementPropertyChangeEvent->getChangedProperties();

        // start and end node ids are either both set or both null, see checks above
        if (null !== $startNodeId) {
            $element = new RelationElement();
            $element->setStart($startNodeId);
            $element->setEnd($endNodeId);
            $element->setType($type);
        } else {
            $element = new NodeElement();
            $element->setLabel($type);
        }
        $element->addProperties($verifiedData);
        $element->setId($elementId);

        return $element;
    }
}
