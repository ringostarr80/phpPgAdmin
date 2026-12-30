<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The cache of PHP_CodeSniffer, which does not notice every change in the packages that contain the rules.
 */
final class PhpcsCache
{
    /**
     * The same file as in phpcs.xml.
     */
    private const FILE = '.phpcs.cache';

    /**
     * Composer calls it after it has written the autoloader. As a callback it runs in the process of Composer, so it
     * needs no proc_open(), and an installation without the development packages skips it.
     */
    public static function delete(): void
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . self::FILE;

        if (file_exists($path)) {
            unlink($path);
        }
    }
}
