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
     * What PDO could take for a placeholder, and before that, what can have such characters in it: comments, which can
     * be nested, strings and quoted identifiers. Words are there as they can have dollars that start no string. The
     * possessive quantifiers keep each of them whole.
     */
    private const TOKEN = '~'
        . '(?<comment>--[^\r\n]*+|(?<block>/\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?&block))*+\*/))'
        . '|[eE]\'[^\'\\\\]*+(?:(?:\\\\.|\'\')[^\'\\\\]*+)*+\''
        . '|[uU]&(?:\'[^\']*+(?:\'\'[^\']*+)*+\'|"[^"]*+(?:""[^"]*+)*+")'
        . '|(?<quoted>\'[^\']*+(?:\'\'[^\']*+)*+\'|"[^"]*+(?:""[^"]*+)*+")'
        . '|(?<delimiter>\$(?:[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*+)?\$)(?<text>.*?)\k<delimiter>'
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
            ?? throw new \UnexpectedValueException('Cannot read the SQL: ' . preg_last_error_msg() . '.');
    }

    /**
     * @param array<string|null> $token
     */
    private static function escapeToken(array $token): string
    {
        // The spaces keep a string apart from the one before it, as two quotes in a row would join them.
        return match (true) {
            isset($token['comment']) => ' ',
            isset($token['text']) => ' ' . self::escapeQuoted("'" . str_replace("'", "''", $token['text']) . "'"),
            isset($token['quoted']) => self::escapeQuoted($token['quoted']),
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
}
