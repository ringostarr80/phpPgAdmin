<?php

declare(strict_types=1);

namespace PhpPgAdmin\WebsiteComponents;

use PhpPgAdmin\WebsiteComponents\SyntaxHighlighter\Syntax;

/**
 * Marks the comments, the literals and the keywords in the code of a function with the classes comment, literal and
 * keyword, which the themes style. Takes the place of the legacy libraries/highlight.php.
 */
final class SyntaxHighlighter
{
    /**
     * A pre with the code. The code of a programming language whose syntax it does not know is shown as it is.
     *
     * @param string $language A programming language of PostgreSQL, such as plpgsql.
     */
    public static function buildCode(\DOMDocument $dom, string $code, string $language): \DOMElement
    {
        $syntax = Syntax::ofProgrammingLanguage($language);
        $pieces = is_null($syntax)
            ? [[null, $code]]
            : self::split($code, $syntax);

        $pre = $dom->createElement('pre');

        foreach ($pieces as [$class, $text]) {
            if (is_null($class)) {
                $pre->appendChild($dom->createTextNode($text));

                continue;
            }

            $span = $dom->createElement('span');
            $span->setAttribute('class', $class);
            $span->appendChild($dom->createTextNode($text));
            $pre->appendChild($span);
        }

        return $pre;
    }

    /**
     * @return list<array{?string, string}> The pieces of the code with their classes, null for the text in between.
     */
    private static function split(string $code, Syntax $syntax): array
    {
        // For code beyond the limits of PCRE, it fails and leaves the matches before, the rest is shown as it is.
        preg_match_all(
            $syntax->pattern(),
            $code,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );

        $keywords = array_flip($syntax->keywords());
        $pieces = [];
        // Where the text starts that no class marks.
        $position = 0;

        foreach ($matches as $match) {
            [$text, $offset] = $match[0];
            // A group that did not match is empty, or missing after the one that did. None matches an empty text.
            $class = match (true) {
                ($match['comment'][0] ?? '') !== '' => 'comment',
                ($match['literal'][0] ?? '') !== '' => 'literal',
                isset($keywords[$syntax->ignoresCase() ? strtolower($text) : $text]) => 'keyword',
                default => null,
            };

            // A word that is no keyword stays in the text.
            if (is_null($class)) {
                continue;
            }

            if ($offset > $position) {
                $pieces[] = [null, substr($code, $position, $offset - $position)];
            }

            $pieces[] = [$class, $text];
            $position = $offset + strlen($text);
        }

        if ($position < strlen($code)) {
            $pieces[] = [null, substr($code, $position)];
        }

        return $pieces;
    }
}
