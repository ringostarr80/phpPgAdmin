<?php

declare(strict_types=1);

namespace PhpPgAdmin\Database;

/**
 * PDO looks for placeholders (? and :name) in every statement that it prepares, and rewrites what it finds, also when
 * the statement has no values. In SQL that a user wrote, these are operators like ? of jsonb and slices like a[1:n].
 */
final class Placeholders
{
    /**
     * A string, or a part of one that goes on in another line, without the letters before it. In the other one,
     * backslashes are escape characters.
     */
    private const STRING = '\'[^\']*+(?:\'\'[^\']*+)*+\'';
    private const ESCAPE_STRING = '\'[^\'\\\\]*+(?:(?:\\\\.|\'\')[^\'\\\\]*+)*+\'';

    /**
     * What is between two parts of a string: white space and comments, with a line break. Only the first part has the
     * letters that tell how PostgreSQL reads all of them.
     */
    private const CONTINUATION = '(?:[ \t\f\x0B]|--[^\r\n]*+)*+[\r\n](?:[ \t\r\n\f\x0B]|--[^\r\n]*+[\r\n])*+';

    /**
     * What PDO could take for a placeholder, and before that, what can have such characters in it: comments, which can
     * be nested, strings and quoted identifiers. Words are there as they can have dollars that start no string. The
     * possessive quantifiers keep each of them whole.
     */
    private const TOKEN = '~'
        . '(?<comment>--[^\r\n]*+|(?<block>/\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?&block))*+\*/))'
        . '|(?<continued>[eE]' . self::ESCAPE_STRING . '(?:' . self::CONTINUATION . self::ESCAPE_STRING . ')++)'
        . '|[eE]' . self::ESCAPE_STRING
        . '|(?<unicode>[uU]&' . self::STRING . '(?:' . self::CONTINUATION . self::STRING . ')*+)'
        . '|(?<string>' . self::STRING . '(?:' . self::CONTINUATION . self::STRING . ')*+)'
        . '|[uU]&"[^"]*+(?:""[^"]*+)*+"'
        . '|(?<identifier>"[^"]*+(?:""[^"]*+)*+")'
        . '|(?<delimiter>\$(?:[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*+)?\$)(?<text>.*?)\k<delimiter>'
        . '|(?<national>[nN](?=\'))'
        . '|(?<uescape>(?i:uescape)\s*+)\'\\\\\''
        . '|[a-zA-Z_\x80-\xff][a-zA-Z0-9_$\x80-\xff]*+'
        . '|::++'
        . '|:(?=[a-zA-Z0-9_])'
        . '|\?'
        . '~s';

    /**
     * The SQL with the same meaning for PostgreSQL, in which PDO finds no placeholder. The comments are gone.
     *
     * Before PHP 8.4, PDO does not know dollar quotes, and takes a backslash for an escape character in all strings and
     * quoted identifiers, so the ones that it would misread are written in another way.
     *
     * @throws \UnexpectedValueException When PHP gives up on the SQL, as it is too long or too deeply nested.
     */
    public static function escape(string $sql): string
    {
        return preg_replace_callback(self::TOKEN, self::escapeToken(...), $sql, flags: PREG_UNMATCHED_AS_NULL)
            ?? throw self::unreadable();
    }

    /**
     * @param array<string|null> $token
     */
    private static function escapeToken(array $token): string
    {
        // The spaces keep a string apart from the one before it, as two quotes in a row would join them.
        return match (true) {
            isset($token['comment']) => ' ',
            // PDO takes the parts after the first for strings without the E, but reads two quotes as one in any string.
            // The pairs of backslashes stay, as the second one of them escapes no quote.
            isset($token['continued']) => strtr(
                self::withoutComments($token['continued'], self::ESCAPE_STRING),
                ['\\\\' => '\\\\', "\\'" => "''"],
            ),
            isset($token['unicode']) => self::withoutComments($token['unicode'], self::STRING),
            isset($token['text']) => ' ' . self::escapeQuoted("'" . str_replace("'", "''", $token['text']) . "'"),
            isset($token['string']) => self::escapeQuoted(self::withoutComments($token['string'], self::STRING)),
            isset($token['identifier']) => self::escapeQuoted($token['identifier']),
            // N'…' is short for NCHAR '…', which can have Unicode escapes.
            isset($token['national']) => 'NCHAR ',
            // UESCAPE takes no string with Unicode escapes.
            isset($token['uescape']) => "{$token['uescape']} E'\\\\'",
            $token[0] === '?' => '??',
            $token[0] === ':' => ': ',
            default => $token[0] ?? '',
        };
    }

    /**
     * Writes a string or a quoted identifier that has a backslash before a quote with Unicode escapes, in which two
     * backslashes stand for one. PostgreSQL refuses such a string where backslashes are escape characters in all of
     * them (standard_conforming_strings), instead of taking it for another one.
     */
    private static function escapeQuoted(string $quoted): string
    {
        $quote = $quoted[0];

        return str_contains($quoted, "\\{$quote}")
            ? ' U&' . str_replace('\\', '\\\\', $quoted)
            : $quoted;
    }

    private static function unreadable(): \UnexpectedValueException
    {
        return new \UnexpectedValueException('Cannot read the SQL: ' . preg_last_error_msg() . '.');
    }

    /**
     * The string without the comments between its parts, in which PDO could find a quote.
     *
     * @param string $part The pattern of its parts.
     */
    private static function withoutComments(string $string, string $part): string
    {
        return preg_replace("~({$part})|--[^\\r\\n]*+~s", '$1', $string)
            ?? throw self::unreadable();
    }
}
