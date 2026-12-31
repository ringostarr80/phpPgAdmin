<?php

declare(strict_types=1);

namespace Tests\Unit\Application\DTO;

use PhpPgAdmin\Application\DTO\Tablespace as DTOTablespace;
use PhpPgAdmin\DDD\ValueObjects\Tablespace;
use PhpPgAdmin\DDD\ValueObjects\Tablespace\{Location, Name, Owner};
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversMethod(DTOTablespace::class, 'createFromDbArray')]
#[CoversMethod(DTOTablespace::class, 'createFromFormRequest')]
final class TablespaceTest extends TestCase
{
    private const VALID_DB_ARRAY = [
        'spccomment' => 'Old data',
        'spclocation' => '/srv/archive',
        'spcname' => 'archive',
        'spcowner' => 'postgres',
    ];

    public function testCreateFromDbArray(): void
    {
        $tablespace = DTOTablespace::createFromDbArray(self::VALID_DB_ARRAY);

        self::assertSame('archive', (string)$tablespace->Name);
        self::assertSame('postgres', (string)$tablespace->Owner);
        self::assertSame('/srv/archive', (string)$tablespace->Location);
        self::assertSame('Old data', (string)$tablespace->Comment);
    }

    public function testCreateFromDbArrayWithoutACommentGivesAnEmptyComment(): void
    {
        // The query gives NULL for a tablespace that has no comment in pg_shdescription.
        $tablespace = DTOTablespace::createFromDbArray(['spccomment' => null] + self::VALID_DB_ARRAY);

        self::assertSame('', (string)$tablespace->Comment);
    }

    public function testCreateFromDbArrayWithoutALocationGivesAnEmptyLocation(): void
    {
        // pg_tablespace_location() gives an empty location for the tablespaces in the data directory.
        $tablespace = DTOTablespace::createFromDbArray(
            ['spclocation' => '', 'spcname' => 'pg_default'] + self::VALID_DB_ARRAY,
        );

        self::assertSame('pg_default', (string)$tablespace->Name);
        self::assertSame('', (string)$tablespace->Location);
    }

    public function testCreateFromFormRequestTakesTheLineBreaksOfTheCommentAsLineFeeds(): void
    {
        $_POST = [
            // Browsers post every line break of a textarea as CRLF.
            Tablespace::FORM_ID_COMMENT => "Line 1\r\nLine 2",
            Tablespace::FORM_ID_LOCATION => '/srv/archive',
            Tablespace::FORM_ID_NAME => 'archive',
            Tablespace::FORM_ID_OWNER => 'R%26D',
        ];

        $tablespace = DTOTablespace::createFromFormRequest();

        self::assertSame('archive', (string)$tablespace->Name);
        self::assertSame('R&D', (string)$tablespace->Owner);
        self::assertSame('/srv/archive', (string)$tablespace->Location);
        self::assertSame("Line 1\nLine 2", (string)$tablespace->Comment);
    }

    public function testCreateFromFormRequestTakesNothingFromTheQuery(): void
    {
        $_GET = self::fieldsInTheUrl();
        // A tablespace needs a name.
        $_POST = [Tablespace::FORM_ID_NAME => 'archive'];

        self::assertEquals(
            new Tablespace(name: new Name('archive'), owner: new Owner(''), location: new Location('')),
            DTOTablespace::createFromFormRequest(),
        );
    }

    #[TestWith([null])]
    #[TestWith(['archive'])]
    public function testCreateFromFormRequestTakesNoNameFromTheQuery(?string $shownName): void
    {
        $_GET = self::fieldsInTheUrl();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Tablespace name cannot be empty!');

        DTOTablespace::createFromFormRequest(shownName: $shownName);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidDbArrays')]
    public function testCreateFromDbArrayRejectsInvalidData(array $data, string $expectedMessage): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        DTOTablespace::createFromDbArray($data);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidDbArrays(): iterable
    {
        foreach (['spclocation', 'spcname', 'spcowner'] as $field) {
            $data = self::VALID_DB_ARRAY;
            unset($data[$field]);

            yield "missing {$field}" => [$data, "Missing field '{$field}'"];
        }

        foreach (array_keys(self::VALID_DB_ARRAY) as $field) {
            yield "{$field} not a string" => [
                [$field => 1] + self::VALID_DB_ARRAY,
                "Type of field '{$field}' is not string.",
            ];
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
    }

    /**
     * The fields of the form, as a link can have them in its URL.
     *
     * @return array<string, string>
     */
    private static function fieldsInTheUrl(): array
    {
        return [
            Tablespace::FORM_ID_COMMENT => 'From the URL',
            Tablespace::FORM_ID_LOCATION => '/srv/from_the_url',
            Tablespace::FORM_ID_NAME => 'from_the_url',
            Tablespace::FORM_ID_OWNER => 'from_the_url',
        ];
    }
}
