<?php

declare(strict_types=1);

namespace App\Type\WebDav;

/**
 * How an element looks like in the WebDAV tree. The classification is global and ignores permissions.
 */
enum WebDavNodeKind: string
{
    case FOLDER = 'folder';
    case FILE = 'file';
    case IMPLICIT_FOLDER = 'implicit-folder';
    case IMPLICIT_FILE = 'implicit-file';
    case INVISIBLE = 'invisible';

    public function isCollection(): bool
    {
        return self::FOLDER === $this || self::IMPLICIT_FOLDER === $this;
    }

    public function isVisible(): bool
    {
        return self::INVISIBLE !== $this;
    }
}
