<?php

declare(strict_types=1);

namespace Tests\Integration\Website;

use PhpPgAdmin\Website\DropRole;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;
use Tests\Support\{NameZero, PageBody, PageRedirect, RunningServer, TestEnvironment};

#[CoversMethod(DropRole::class, 'handlePostRequest')]
final class DropRoleTest extends TestCase
{
    private const MISSING_ROLE = 'ppa_test_missing_role';

    private ?NameZero $nameZero = null;

    public function testADropRemovesTheRoleAndLeadsToTheListWithAMessage(): void
    {
        self::createTheRole();
        $_GET['rolename'] = self::role();

        $redirect = PageRedirect::afterPost(DropRole::class);

        self::assertFalse(self::exists(self::role()));
        self::assertSame(self::theList('Role dropped.'), $redirect);
    }

    public function testADropRemovesTheRoleThatThePageAskedAboutAndNotOneWithoutItsControlCharacters(): void
    {
        self::createTheRole();
        self::createTheRole(self::roleWithControlCharacters());
        $_GET['rolename'] = self::roleWithControlCharacters();
        $_POST = PageBody::postedHiddenFields(PageBody::onlyElement(PageBody::of(DropRole::class), 'form'));

        $redirect = PageRedirect::afterPost(DropRole::class);

        self::assertFalse(self::exists(self::roleWithControlCharacters()));
        self::assertTrue(self::exists(self::role()));
        self::assertSame(self::theList('Role dropped.'), $redirect);
    }

    public function testADropRemovesTheRoleZero(): void
    {
        $this->nameZero = NameZero::take();
        $this->nameZero->createRole();
        $_GET['rolename'] = NameZero::NAME;

        PageRedirect::afterPost(DropRole::class);

        self::assertFalse(self::exists(NameZero::NAME));
    }

    public function testAFailedDropLeadsToTheListWithTheErrorOfPostgreSql(): void
    {
        $_GET['rolename'] = self::MISSING_ROLE;

        self::assertSame(
            self::theList('Role drop failed. - ' . self::errorOfDropping(self::MISSING_ROLE)),
            PageRedirect::afterPost(DropRole::class),
        );
    }

    public function testWithoutARoleThePageShowsItselfAgain(): void
    {
        $_GET['rolename'] = '';

        self::assertNull(PageRedirect::afterPost(DropRole::class));
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = ['server' => RunningServer::id()];
        $_POST = [];
        RunningServer::logIn();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // The roles are left behind when the page did not drop them.
        foreach ([self::role(), self::roleWithControlCharacters()] as $role) {
            RunningServer::connection()->exec('DROP ROLE IF EXISTS "' . $role . '"');
        }

        $this->nameZero?->release();

        $_GET = [];
        $_POST = [];
        $_SESSION = [];
    }

    private static function role(): string
    {
        return TestEnvironment::perThread('ppa_test_dropped_role');
    }

    /**
     * Without them, it has the name of the other role.
     */
    private static function roleWithControlCharacters(): string
    {
        return "\x1B" . self::role() . "\x01";
    }

    private static function createTheRole(?string $role = null): void
    {
        $connection = RunningServer::connection();
        $role ??= self::role();

        // Removes what an aborted run of this thread left behind.
        $connection->exec('DROP ROLE IF EXISTS "' . $role . '"');
        $connection->exec('CREATE ROLE "' . $role . '"');
    }

    private static function exists(string $role): bool
    {
        $statement = RunningServer::connection()->prepare('SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = :role');
        $statement->execute(['role' => $role]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * The error that PostgreSQL gives for the drop, in the language of the server.
     */
    private static function errorOfDropping(string $role): string
    {
        try {
            RunningServer::connection()->exec('DROP ROLE "' . $role . '"');
        } catch (\PDOException $e) {
            return $e->getMessage();
        }

        self::fail("PostgreSQL dropped the role {$role}.");
    }

    /**
     * @return array{string, array<string, string>}
     */
    private static function theList(string $message): array
    {
        return ['roles.php', ['message' => $message, 'server' => RunningServer::id(), 'subject' => 'server']];
    }
}
