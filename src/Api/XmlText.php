<?php

declare(strict_types=1);

namespace PhpPgAdmin\Api;

final class XmlText
{
    private const FLAGS = ENT_NOQUOTES | ENT_XML1;

    /**
     * Replaces what XML allows in no form, not even escaped, by U+FFFD: most control characters, U+FFFE, U+FFFF and
     * bytes that are not UTF-8. PostgreSQL has them in names and comments, and a browser refuses a document with them.
     */
    public static function replaceForbidden(string $text): string
    {
        // Only the encoding replaces characters. The decoding restores the ones that it escaped.
        return htmlspecialchars_decode(
            htmlspecialchars($text, self::FLAGS | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8'),
            self::FLAGS,
        );
    }
}
