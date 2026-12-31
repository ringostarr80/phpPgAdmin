<?php

declare(strict_types=1);

namespace PhpPgAdmin\Infrastructure\Http;

/**
 * The parameters of the request, from the posted form before the query, as PHP fills $_REQUEST by default.
 *
 * Reads $_GET and $_POST rather than filter_input(), which only knows the request PHP started with and ignores what
 * tests write into them.
 */
final class RequestParameter
{
    /**
     * @param ?array<mixed> $default
     * @return ?array<mixed>
     */
    public static function getArray(string $name, ?array $default = null): ?array
    {
        $value = $_POST[$name] ?? null;

        if (!is_array($value)) {
            $value = $_GET[$name] ?? null;
        }

        if (!is_array($value)) {
            $value = $default;
        }

        return $value;
    }

    /**
     * Like getPostedString(), for a select whose values are encoded with rawurlencode(), so that an attribute cannot
     * lose characters of them.
     */
    public static function getDecodedString(string $name): ?string
    {
        $value = self::getPostedString($name);

        return is_null($value)
            ? null
            : rawurldecode($value);
    }

    /**
     * Like getDecodedString(), for a select in which several values can be chosen.
     *
     * @return list<string> Empty when none is chosen, as browsers then leave out the parameter.
     */
    public static function getDecodedStrings(string $name): array
    {
        $values = array_filter(self::getPostedArray($name) ?? [], is_string(...));

        return array_map(rawurldecode(...), array_values($values));
    }

    /**
     * Like getPostedString(), for an input, which has its value in an attribute. Depending on the version of libxml2,
     * DOMDocument leaves the control characters out of an attribute, and browsers change its line breaks. A value that
     * differs from the shown one only in these was not edited, so it is the shown one.
     *
     * @param string $shownValue The value that the page gave the field.
     */
    public static function getEditedString(string $name, string $shownValue): ?string
    {
        $value = self::getPostedString($name);

        if (is_null($value)) {
            return null;
        }

        return self::withoutControlCharacters($value) === self::withoutControlCharacters($shownValue)
            ? $shownValue
            : $value;
    }

    /**
     * Like getPostedString(), for a field that posts several values. Browsers leave it out when none is chosen, so a
     * value in the query would count as a chosen one.
     *
     * @return ?array<mixed>
     */
    public static function getPostedArray(string $name): ?array
    {
        $value = $_POST[$name] ?? null;

        return is_array($value)
            ? $value
            : null;
    }

    /**
     * What was entered in a field of the posted form. Unlike getString(), it does not look in the query, so a link
     * cannot fill in the field.
     */
    public static function getPostedString(string $name): ?string
    {
        $value = $_POST[$name] ?? null;

        return is_string($value)
            ? $value
            : null;
    }

    public static function getString(string $name, ?string $default = null): ?string
    {
        $value = $_POST[$name] ?? null;

        if (!is_string($value)) {
            $value = $_GET[$name] ?? null;
        }

        if (!is_string($value)) {
            $value = $default;
        }

        return $value;
    }

    /**
     * The text of a textarea of the posted form with its line breaks as LF, which browsers post as CRLF. PostgreSQL
     * would store the carriage returns with the text.
     */
    public static function getText(string $name): ?string
    {
        $value = self::getPostedString($name);

        return is_null($value)
            ? null
            : str_replace("\r\n", "\n", $value);
    }

    /**
     * The text without its control characters but the tabs, which an attribute keeps.
     */
    private static function withoutControlCharacters(string $text): string
    {
        return preg_replace('/[\x01-\x08\x0A-\x1F]/', '', $text) ?? $text;
    }
}
