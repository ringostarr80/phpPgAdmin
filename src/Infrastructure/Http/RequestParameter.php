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
}
