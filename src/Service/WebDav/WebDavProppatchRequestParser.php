<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Controller\WebDav\ProppatchWebDavController;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\WebDav\WebDavPropertyName;
use App\Type\WebDav\WebDavPropertyUpdate;
use App\Type\WebDav\WebDavProppatchRequest;
use DOMElement;

/**
 * Parses the body of a PROPPATCH request, RFC 4918 section 9.2: a `DAV:propertyupdate` with `set` and `remove`
 * instructions, each holding a `DAV:prop`. The values of properties which are set are not read, the server does not
 * store any. The body is untrusted XML, see WebDavXmlBodyReader for how it is handled.
 */
class WebDavProppatchRequestParser
{
    public function __construct(
        private WebDavXmlBodyReader $webDavXmlBodyReader,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @throws Client400BadContentException
     */
    public function parse(string $body): WebDavProppatchRequest
    {
        if ('' === trim($body)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('A PROPPATCH request needs a body.');
        }
        /** @var non-empty-string $body */
        $root = $this->webDavXmlBodyReader->loadRootElement($body, ProppatchWebDavController::METHOD);
        if (!$this->webDavXmlBodyReader->isDav($root, 'propertyupdate')) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The root element of a PROPPATCH request must be 'DAV:propertyupdate'.");
        }

        $updates = [];
        foreach ($root->childNodes as $instruction) {
            if (!$instruction instanceof DOMElement) {
                continue;
            }
            $isSet = $this->webDavXmlBodyReader->isDav($instruction, 'set');
            if (!$isSet && !$this->webDavXmlBodyReader->isDav($instruction, 'remove')) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Unexpected element '%s' in a PROPPATCH request.", $instruction->nodeName));
            }
            foreach ($this->parseInstruction($instruction, count($updates)) as $property) {
                $updates[] = new WebDavPropertyUpdate($property, $isSet);
            }
        }
        if ([] === $updates) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("A PROPPATCH request needs at least one property in 'set' or 'remove'.");
        }

        return new WebDavProppatchRequest($updates);
    }

    /**
     * @return list<WebDavPropertyName>
     */
    private function parseInstruction(DOMElement $instruction, int $alreadyListed): array
    {
        $properties = [];
        foreach ($instruction->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if (!$this->webDavXmlBodyReader->isDav($child, 'prop')) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Unexpected element '%s' in a PROPPATCH request, expected 'DAV:prop'.", $child->nodeName));
            }
            $properties = [...$properties, ...$this->webDavXmlBodyReader->parsePropertyList($child, ProppatchWebDavController::METHOD, $alreadyListed + count($properties))];
        }

        return $properties;
    }
}
