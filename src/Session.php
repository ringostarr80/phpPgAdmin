<?php

declare(strict_types=1);

namespace PhpPgAdmin;

final class Session
{
    public const NAME = 'PPA_ID';

    private const BROWSER_RELOAD_REQUESTED = 'browserReloadRequested';

    /** The key under which the legacy pages store the query executed last. */
    private const LAST_SQL_QUERY = 'sqlquery';

    private const MESSAGE = 'message';

    /**
     * Whether an earlier request asked for a reload of the browser tree (see requestBrowserReload()). Answers true
     * only once, so only the next page reloads it.
     */
    public static function consumeBrowserReloadRequest(): bool
    {
        $isRequested = ($_SESSION[self::BROWSER_RELOAD_REQUESTED] ?? null) === true;
        unset($_SESSION[self::BROWSER_RELOAD_REQUESTED]);

        return $isRequested;
    }

    /**
     * What an earlier request has to say (see storeMessage()). Gives it only once, so only the next page shows it.
     * Empty without one.
     */
    public static function consumeMessage(): string
    {
        $message = $_SESSION[self::MESSAGE] ?? null;
        unset($_SESSION[self::MESSAGE]);

        return is_string($message)
            ? $message
            : '';
    }

    /**
     * Has the next page reload the browser tree, after a change to what it shows (e.g. a login). Unlike the legacy
     * $_reload_browser, it outlasts a redirect.
     */
    public static function requestBrowserReload(): void
    {
        $_SESSION[self::BROWSER_RELOAD_REQUESTED] = true;
    }

    /**
     * The query executed last, as sql.php (also one from the history) and display.php store it. Empty without one.
     */
    public static function lastSqlQuery(): string
    {
        $query = $_SESSION[self::LAST_SQL_QUERY] ?? null;

        return is_string($query)
            ? $query
            : '';
    }

    /**
     * Keeps a message for the page that a redirect leads to. Unlike in the URL of the redirect, which web servers
     * refuse if it gets too long, it can have any length.
     */
    public static function storeMessage(string $message): void
    {
        $_SESSION[self::MESSAGE] = $message;
    }

    public static function destroy(): void
    {
        if (!ini_get('session.auto_start')) {
            session_name(self::NAME);
            session_start();
        }

        unset($_SESSION);
        session_destroy();
    }

    public static function start(): void
    {
        if (Config::extraSessionSecurity()) {
            if (ini_get('session.auto_start')) {
                $setting = strtolower(ini_get('session.cookie_samesite') ?: '');

                if (session_name() !== self::NAME && $setting !== 'lax' && $setting !== 'strict') {
                    session_destroy();
                    session_name(self::NAME);
                    ini_set('session.cookie_samesite', 'Strict');

                    if (!session_start()) {
                        throw new \RuntimeException('Session could not be started');
                    }
                }
            } elseif (session_status() !== PHP_SESSION_ACTIVE) {
                session_name(self::NAME);
                ini_set('session.cookie_samesite', 'Strict');

                if (!session_start()) {
                    throw new \RuntimeException('Session could not be started');
                }
            }
        } elseif (!ini_get('session.auto_start')) {
            session_name(self::NAME);

            if (!session_start()) {
                throw new \RuntimeException('Session could not be started');
            }
        }
    }
}
