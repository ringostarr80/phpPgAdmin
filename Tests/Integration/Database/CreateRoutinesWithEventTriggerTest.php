<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Implementation, Options, Signature};
use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;
use Tests\Support\{EventTriggerDatabase, RunningServer};

/**
 * Apart from CreateRoutinesTest, as each test needs a database of its own.
 */
#[CoversClass(PhpPgAdminConnection::class)]
final class CreateRoutinesWithEventTriggerTest extends TestCase
{
    private const SCHEMA = 'public';

    private ?EventTriggerDatabase $database = null;

    public function testCreateFunctionCommentsTheNewFunctionThatAnEventTriggerAlters(): void
    {
        // A block with a handler is a subtransaction, so it leaves another transaction ID in the row of the function.
        $connection = $this->connect(
            "BEGIN
                EXECUTE 'ALTER ROUTINE ' || command.object_identity || ' COST 7';
            EXCEPTION WHEN division_by_zero THEN
                NULL;
            END;",
        );

        self::createFunction($connection, 'Totals integers');

        self::assertSame(
            [['total (integer)', 7.0, 'Totals integers']],
            array_map(
                static fn (Routine $routine): array => [
                    (string)$routine->Signature,
                    $routine->Attributes->ExecutionCost,
                    $routine->Comment,
                ],
                $connection->getRoutines(self::SCHEMA),
            ),
        );
    }

    #[TestWith([EventTriggerDatabase::RENAME_THE_FUNCTION])]
    #[TestWith([
        "IF command.object_identity LIKE '%(integer)' THEN
            CREATE FUNCTION public.total(a text) RETURNS text LANGUAGE sql AS 'SELECT a';
        END IF;",
    ])]
    public function testCreateFunctionFailsIfItCannotTellWhichFunctionGetsTheComment(string $action): void
    {
        $connection = $this->connect($action);

        try {
            self::createFunction($connection, 'Never set');
            self::fail('Expected no function, as its comment would get lost.');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('"total"', $e->getMessage());
        }

        self::assertFalse($connection->inTransaction());
        self::assertSame([], $connection->getRoutines(self::SCHEMA));
    }

    public function testCreateFunctionWithoutACommentTakesWhatTheEventTriggerMakesOfTheFunction(): void
    {
        $connection = $this->connect(EventTriggerDatabase::RENAME_THE_FUNCTION);

        self::createFunction($connection, comment: '');

        self::assertSame(
            ['renamed (integer)'],
            array_map(
                static fn (Routine $routine): string => (string)$routine->Signature,
                $connection->getRoutines(self::SCHEMA),
            ),
        );
    }

    #[\Override]
    protected function setUp(): void
    {
        RunningServer::logIn();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->database?->drop();
        $_SESSION = [];
    }

    private function connect(string $action): PhpPgAdminConnection
    {
        $this->database = EventTriggerDatabase::create($action);

        return RunningServer::connection(EventTriggerDatabase::name());
    }

    private static function createFunction(PhpPgAdminConnection $connection, string $comment): void
    {
        $connection->createFunction(
            signature: new Signature(self::SCHEMA, 'total', arguments: 'a integer DEFAULT 1'),
            returns: 'integer',
            implementation: new Implementation('sql', 'SELECT a'),
            options: new Options(),
            comment: $comment,
        );
    }
}
