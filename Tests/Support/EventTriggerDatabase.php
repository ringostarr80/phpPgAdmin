<?php

declare(strict_types=1);

namespace Tests\Support;

use PhpPgAdmin\Database\PhpPgAdminConnection;

/**
 * A database with an event trigger, which runs after each function that is created in it. In the database that all
 * tests use, it would also run for the tests of the other threads. Each thread has its own.
 */
final readonly class EventTriggerDatabase
{
    /**
     * An action after which no function has the name that it was created with.
     */
    public const RENAME_THE_FUNCTION = "EXECUTE 'ALTER ROUTINE ' || command.object_identity || ' RENAME TO renamed';";

    /**
     * @param PhpPgAdminConnection $administrator The connection that created it, which drops it again.
     */
    private function __construct(private PhpPgAdminConnection $administrator)
    {
    }

    /**
     * Creates it as the user of the tests, who must be logged in to the running server.
     *
     * @param string $action What the event trigger does, in PL/pgSQL, with the "command" that created the function: a
     *                       row of pg_event_trigger_ddl_commands().
     */
    public static function create(string $action): self
    {
        $database = new self(RunningServer::connection());

        // Removes what an aborted run of this thread left behind.
        $database->drop();
        $database->administrator->exec('CREATE DATABASE "' . self::name() . '" TEMPLATE template0');

        $connection = RunningServer::connection(self::name());
        $code = $connection->quote(
            "DECLARE
                command record;
            BEGIN
                FOR command IN SELECT * FROM pg_event_trigger_ddl_commands() LOOP
                    {$action}
                END LOOP;
            END",
        );
        // In a schema of its own, so the schema "public" has only the functions of the test.
        $connection->exec(
            "CREATE SCHEMA event_triggers;
            CREATE FUNCTION event_triggers.after_create() RETURNS event_trigger LANGUAGE plpgsql AS {$code};
            CREATE EVENT TRIGGER after_create ON ddl_command_end WHEN TAG IN ('CREATE FUNCTION')
                EXECUTE FUNCTION event_triggers.after_create()",
        );

        return $database;
    }

    public function drop(): void
    {
        $this->administrator->exec('DROP DATABASE IF EXISTS "' . self::name() . '"');
    }

    public static function name(): string
    {
        return TestEnvironment::perThread('ppa_test_event_trigger');
    }
}
