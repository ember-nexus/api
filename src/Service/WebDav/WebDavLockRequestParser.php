<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Controller\WebDav\LockWebDavController;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Lock\ElementLockService;
use App\Type\Lock\LockScope;
use App\Type\WebDav\WebDavLockRequest;
use DOMElement;
use DOMNode;

use function Safe\preg_replace;

/**
 * Parses the body of a LOCK request, RFC 4918 section 9.10: a `DAV:lockinfo` with `lockscope`, `locktype` and an
 * optional `owner`. Only write locks exist. The body is untrusted XML, see WebDavXmlBodyReader.
 */
class WebDavLockRequestParser
{
    public function __construct(
        private WebDavXmlBodyReader $webDavXmlBodyReader,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @param non-empty-string $body
     *
     * @throws Client400BadContentException
     */
    public function parse(string $body): WebDavLockRequest
    {
        $root = $this->webDavXmlBodyReader->loadRootElement($body, LockWebDavController::METHOD);
        if (!$this->webDavXmlBodyReader->isDav($root, 'lockinfo')) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The root element of a LOCK request must be 'DAV:lockinfo'.");
        }
        $scope = null;
        $hasWriteType = false;
        $owner = null;
        foreach ($root->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($this->webDavXmlBodyReader->isDav($child, 'lockscope') && null === $scope) {
                $scope = $this->parseScope($child);
            } elseif ($this->webDavXmlBodyReader->isDav($child, 'locktype') && !$hasWriteType) {
                $hasWriteType = $this->hasDavChild($child, 'write');
                if (!$hasWriteType) {
                    throw $this->client400BadContentExceptionFactory->createFromDetail("The lock type of a LOCK request must be 'DAV:write'.");
                }
            } elseif ($this->webDavXmlBodyReader->isDav($child, 'owner') && null === $owner) {
                /** @psalm-suppress RedundantCastGivenDocblockType */
                $owner = trim((string) preg_replace('/\s+/u', ' ', $child->textContent));
                $owner = '' === $owner ? null : mb_substr($owner, 0, ElementLockService::MAX_OWNER_LENGTH);
            } else {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Unexpected element '%s' in a LOCK request.", $child->nodeName));
            }
        }
        if (null === $scope || !$hasWriteType) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("A LOCK request needs the elements 'DAV:lockscope' and 'DAV:locktype'.");
        }

        return new WebDavLockRequest($scope, $owner);
    }

    private function parseScope(DOMElement $element): LockScope
    {
        foreach (LockScope::cases() as $scope) {
            if ($this->hasDavChild($element, $scope->value)) {
                return $scope;
            }
        }

        throw $this->client400BadContentExceptionFactory->createFromDetail("The lock scope of a LOCK request must be 'DAV:exclusive' or 'DAV:shared'.");
    }

    private function hasDavChild(DOMElement $element, string $name): bool
    {
        /** @var DOMElement|DOMNode $child */
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $this->webDavXmlBodyReader->isDav($child, $name)) {
                return true;
            }
        }

        return false;
    }
}
