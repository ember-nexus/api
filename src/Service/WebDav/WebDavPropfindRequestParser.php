<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Controller\WebDav\PropfindWebDavController;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\WebDav\WebDavPropfindMode;
use App\Type\WebDav\WebDavPropfindRequest;
use DOMElement;

/**
 * Parses the body of a PROPFIND request. The body is untrusted XML, see WebDavXmlBodyReader for how it is handled.
 */
class WebDavPropfindRequestParser
{
    public function __construct(
        private WebDavXmlBodyReader $webDavXmlBodyReader,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @throws Client400BadContentException
     */
    public function parse(string $body): WebDavPropfindRequest
    {
        // a client which does not send a body asks for all properties
        if ('' === trim($body)) {
            return new WebDavPropfindRequest(WebDavPropfindMode::ALL_PROPERTIES);
        }
        /** @var non-empty-string $body */
        $root = $this->webDavXmlBodyReader->loadRootElement($body, PropfindWebDavController::METHOD);
        if (!$this->webDavXmlBodyReader->isDav($root, 'propfind')) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The root element of a PROPFIND request must be 'DAV:propfind'.");
        }

        return $this->parseRoot($root);
    }

    private function parseRoot(DOMElement $root): WebDavPropfindRequest
    {
        $mode = null;
        $properties = [];
        foreach ($root->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($this->webDavXmlBodyReader->isDav($child, 'allprop') && null === $mode) {
                $mode = WebDavPropfindMode::ALL_PROPERTIES;
            } elseif ($this->webDavXmlBodyReader->isDav($child, 'propname') && null === $mode) {
                $mode = WebDavPropfindMode::PROPERTY_NAMES;
            } elseif ($this->webDavXmlBodyReader->isDav($child, 'prop') && null === $mode) {
                $mode = WebDavPropfindMode::SELECTED_PROPERTIES;
                $properties = $this->webDavXmlBodyReader->parsePropertyList($child, PropfindWebDavController::METHOD);
            } elseif ($this->webDavXmlBodyReader->isDav($child, 'include') && WebDavPropfindMode::ALL_PROPERTIES === $mode) {
                $properties = $this->webDavXmlBodyReader->parsePropertyList($child, PropfindWebDavController::METHOD);
            } else {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Unexpected element '%s' in a PROPFIND request.", $child->nodeName));
            }
        }
        if (null === $mode) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("A PROPFIND request needs one of 'allprop', 'propname' or 'prop'.");
        }

        return new WebDavPropfindRequest($mode, $properties);
    }
}
