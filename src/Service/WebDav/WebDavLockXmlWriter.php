<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Type\Lock\ElementLock;
use App\Type\Lock\LockScope;
use XMLWriter;

use function Safe\preg_replace;

/**
 * Writes the lock related properties `supportedlock` and `lockdiscovery` (RFC 4918, sections 15.8 and 15.10), shared by
 * PROPFIND and the answer to LOCK.
 */
class WebDavLockXmlWriter
{
    /**
     * The server offers exclusive and shared write locks.
     */
    public function writeSupportedLock(XMLWriter $writer): void
    {
        foreach (LockScope::cases() as $scope) {
            $writer->startElementNs('D', 'lockentry', null);
            $writer->startElementNs('D', 'lockscope', null);
            $writer->writeElementNs('D', $scope->value, null);
            $writer->endElement();
            $writer->startElementNs('D', 'locktype', null);
            $writer->writeElementNs('D', 'write', null);
            $writer->endElement();
            $writer->endElement();
        }
    }

    /**
     * @param list<ElementLock> $locks
     * @param list<string>      $visibleTokens tokens which may be shown: tokens are secrets, only the user of a lock and users who
     *                                         may remove every lock see them
     */
    public function writeLockDiscovery(XMLWriter $writer, array $locks, array $visibleTokens, string $href): void
    {
        $now = time();
        foreach ($locks as $lock) {
            $writer->startElementNs('D', 'activelock', null);
            $writer->startElementNs('D', 'locktype', null);
            $writer->writeElementNs('D', 'write', null);
            $writer->endElement();
            $writer->startElementNs('D', 'lockscope', null);
            $writer->writeElementNs('D', $lock->scope->value, null);
            $writer->endElement();
            $writer->writeElementNs('D', 'depth', null, $lock->infinite ? 'infinity' : '0');
            if (null !== $lock->owner) {
                $writer->writeElementNs('D', 'owner', null, $this->sanitize($lock->owner));
            }
            $writer->writeElementNs('D', 'timeout', null, 'Second-'.$lock->getRemainingSeconds($now));
            if (in_array($lock->token, $visibleTokens, true)) {
                $writer->startElementNs('D', 'locktoken', null);
                $writer->writeElementNs('D', 'href', null, $lock->token);
                $writer->endElement();
            }
            $writer->startElementNs('D', 'lockroot', null);
            $writer->writeElementNs('D', 'href', null, $this->sanitize($lock->root ?? $href));
            $writer->endElement();
            $writer->endElement();
        }
    }

    /**
     * The body of the answer to LOCK: the properties `lockdiscovery` with the lock, RFC 4918 section 9.10.2.
     */
    public function buildLockResponse(ElementLock $lock, string $href): string
    {
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->setIndent(true);
        $writer->setIndentString('  ');
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElementNs('D', 'prop', 'DAV:');
        $writer->startElementNs('D', 'lockdiscovery', null);
        $this->writeLockDiscovery($writer, [$lock], [$lock->token], $href);
        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
    }

    private function sanitize(string $text): string
    {
        /** @var string $clean */
        $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);

        return $clean;
    }
}
