<?php

declare(strict_types=1);

namespace Tests\Unit\WebsiteComponents;

use PhpPgAdmin\DDD\ValueObjects\Role;
use PhpPgAdmin\DDD\ValueObjects\Role\Expiry;
use PhpPgAdmin\WebsiteComponents\FormVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FormVersion::class)]
final class FormVersionTest extends TestCase
{
    public function testTheVersionIsTheSameEveryTimeTheObjectIsRead(): void
    {
        self::assertSame(
            FormVersion::of(new Role('auditor', expires: new Expiry('2031-02-03T04:05:06+00:00'))),
            FormVersion::of(new Role('auditor', expires: new Expiry('2031-02-03T04:05:06+00:00'))),
        );
    }

    public function testTheVersionDiffersWhenAnyValueOfTheObjectChanged(): void
    {
        $versions = array_map(FormVersion::of(...), [
            new Role('auditor'),
            new Role('auditor', canLogin: true),
            new Role('auditor', connectionLimit: 3),
            // The field of the form shows both expiries as 2031-02-03T04:05.
            new Role('auditor', expires: new Expiry('2031-02-03T04:05:06+00:00')),
            new Role('auditor', expires: new Expiry('2031-02-03T04:05:07+00:00')),
        ]);

        self::assertSame($versions, array_values(array_unique($versions)));
    }

    public function testTheFieldIsHiddenAndHasTheCurrentVersionBeforeAPost(): void
    {
        // A version in the URL is none that a form posted.
        $_GET = ['formVersion' => 'version of the URL'];

        $field = FormVersion::buildField(new \DOMDocument(), 'current version');

        self::assertSame('input', $field->tagName);
        self::assertSame('hidden', $field->getAttribute('type'));
        self::assertSame('formVersion', $field->getAttribute('name'));
        self::assertSame('current version', $field->getAttribute('value'));
    }

    /**
     * With the current version, posting the form once more would undo the change of somebody else.
     */
    public function testTheFieldKeepsTheVersionOfThePostedForm(): void
    {
        $_POST = ['formVersion' => 'posted version'];

        $field = FormVersion::buildField(new \DOMDocument(), 'current version');

        self::assertSame('posted version', $field->getAttribute('value'));
    }

    public function testAFormIsPostedWithItsVersionWhicheverItIs(): void
    {
        $_POST = ['formVersion' => 'posted version'];

        self::assertTrue(FormVersion::isPosted());
    }

    public function testAFormWithoutItsVersionIsNotPostedEvenWithTheVersionInTheUrl(): void
    {
        $_GET = ['formVersion' => 'version of the URL'];
        $_POST = ['name' => 'auditor'];

        self::assertFalse(FormVersion::isPosted());
    }

    public function testAFormWithTheCurrentVersionIsNotRefused(): void
    {
        $_POST = ['formVersion' => 'current version'];

        self::assertNull(FormVersion::refusal('current version'));
    }

    public function testAFormWithAnotherVersionIsRefused(): void
    {
        $_POST = ['formVersion' => 'posted version'];

        self::assertSame(
            'It was changed after this form was opened. Open the form again to see its current values.',
            FormVersion::refusal('current version'),
        );
    }

    public function testAFormWithoutItsVersionIsRefusedEvenWithTheVersionInTheUrl(): void
    {
        $_GET = ['formVersion' => 'current version'];

        self::assertSame(
            'The fields of the form did not arrive. The form may be larger than PHP accepts (post_max_size).',
            FormVersion::refusal('current version'),
        );
    }

    #[\Override]
    protected function setUp(): void
    {
        $_GET = [];
        $_POST = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
    }
}
