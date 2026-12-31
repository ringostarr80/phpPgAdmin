<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http;

use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestParameter::class)]
final class RequestParameterTest extends TestCase
{
    public function testGetStringReturnsTheValueOfTheQuery(): void
    {
        $_GET['server'] = '127.0.0.1:5432:allow';

        self::assertSame('127.0.0.1:5432:allow', RequestParameter::getString('server'));
    }

    public function testGetStringReturnsTheValueOfThePostedForm(): void
    {
        $_POST['server'] = '127.0.0.1:5432:allow';

        self::assertSame('127.0.0.1:5432:allow', RequestParameter::getString('server'));
    }

    public function testGetStringPrefersThePostedFormToTheQuery(): void
    {
        $_POST['server'] = 'form';
        $_GET['server'] = 'query';

        self::assertSame('form', RequestParameter::getString('server'));
    }

    public function testGetStringSkipsAnArray(): void
    {
        $_POST['server'] = ['form'];
        $_GET['server'] = 'query';

        self::assertSame('query', RequestParameter::getString('server'));
    }

    public function testGetStringWithoutTheParameterReturnsTheDefault(): void
    {
        self::assertNull(RequestParameter::getString('server'));
        self::assertSame('default', RequestParameter::getString('server', 'default'));
    }

    public function testGetDecodedStringDecodesTheValueOnce(): void
    {
        $_POST['owner'] = '%1Bdata+owner%0A100%2525';

        self::assertSame("\x1Bdata+owner\n100%25", RequestParameter::getDecodedString('owner'));
    }

    public function testGetDecodedStringWithoutTheParameterInThePostedFormReturnsNull(): void
    {
        $_GET['owner'] = 'query';

        self::assertNull(RequestParameter::getDecodedString('owner'));
    }

    public function testGetDecodedStringsDecodesEachValueOnceAndSkipsAnArray(): void
    {
        $_POST['members'] = ['%1Bfirst+member%0A100%2525', ['skipped'], 'second'];

        self::assertSame(["\x1Bfirst+member\n100%25", 'second'], RequestParameter::getDecodedStrings('members'));
    }

    public function testGetDecodedStringsWithoutTheParameterInThePostedFormReturnsNone(): void
    {
        $_GET['members'] = ['query'];

        self::assertSame([], RequestParameter::getDecodedStrings('members'));
    }

    public function testGetPostedArrayReturnsTheValueOfThePostedForm(): void
    {
        $_POST['ids'] = ['1', '2'];
        $_GET['ids'] = ['query'];

        self::assertSame(['1', '2'], RequestParameter::getPostedArray('ids'));
    }

    public function testGetPostedArrayIgnoresTheQuery(): void
    {
        $_GET['ids'] = ['query'];

        self::assertNull(RequestParameter::getPostedArray('ids'));
    }

    public function testGetPostedArraySkipsAString(): void
    {
        $_POST['ids'] = 'form';

        self::assertNull(RequestParameter::getPostedArray('ids'));
    }

    public function testGetPostedStringReturnsTheValueOfThePostedForm(): void
    {
        $_POST['name'] = 'form';
        $_GET['name'] = 'query';

        self::assertSame('form', RequestParameter::getPostedString('name'));
    }

    public function testGetPostedStringIgnoresTheQuery(): void
    {
        $_GET['name'] = 'query';

        self::assertNull(RequestParameter::getPostedString('name'));
    }

    public function testGetPostedStringSkipsAnArray(): void
    {
        $_POST['name'] = ['form'];

        self::assertNull(RequestParameter::getPostedString('name'));
    }

    /**
     * Depending on the version of libxml2, the page has the value without its control characters. Browsers leave line
     * breaks out of a text field and post them as CRLF from a hidden one.
     */
    #[TestWith(["\x01\x08na\nme\x1F", 'name'])]
    #[TestWith(["\x01\x08na\nme\x1F", "na\r\nme"])]
    #[TestWith(["\x01\x08na\nme\x1F", "\x01\x08na\r\nme\x1F"])]
    #[TestWith(["na\tme", "na\tme"])]
    public function testGetEditedStringReturnsTheShownValueWhenTheFieldWasNotEdited(string $shown, string $posted): void
    {
        $_POST['name'] = $posted;

        self::assertSame($shown, RequestParameter::getEditedString('name', $shown));
    }

    /**
     * An attribute keeps a tab, so a value without it was edited.
     */
    #[TestWith(["\x1Bname", 'other name'])]
    #[TestWith(["\x1Bname", ''])]
    #[TestWith(["na\tme", 'name'])]
    public function testGetEditedStringReturnsWhatWasEntered(string $shown, string $posted): void
    {
        $_POST['name'] = $posted;

        self::assertSame($posted, RequestParameter::getEditedString('name', $shown));
    }

    public function testGetEditedStringWithoutTheParameterInThePostedFormReturnsNull(): void
    {
        $_GET['name'] = 'query';

        self::assertNull(RequestParameter::getEditedString('name', 'shown'));
    }

    public function testGetTextReturnsTheLineBreaksOfATextareaAsLineFeeds(): void
    {
        $_POST['comment'] = "first\r\n\r\nthird\nfourth";

        self::assertSame("first\n\nthird\nfourth", RequestParameter::getText('comment'));
    }

    public function testGetTextWithoutTheParameterInThePostedFormReturnsNull(): void
    {
        $_GET['comment'] = 'query';

        self::assertNull(RequestParameter::getText('comment'));
    }

    public function testGetArrayReturnsTheValueOfTheQuery(): void
    {
        $_GET['ids'] = ['1', '2'];

        self::assertSame(['1', '2'], RequestParameter::getArray('ids'));
    }

    public function testGetArrayReturnsTheValueOfThePostedForm(): void
    {
        $_POST['ids'] = ['1', '2'];

        self::assertSame(['1', '2'], RequestParameter::getArray('ids'));
    }

    public function testGetArrayPrefersThePostedFormToTheQuery(): void
    {
        $_POST['ids'] = ['form'];
        $_GET['ids'] = ['query'];

        self::assertSame(['form'], RequestParameter::getArray('ids'));
    }

    public function testGetArraySkipsAString(): void
    {
        $_POST['ids'] = 'form';
        $_GET['ids'] = ['query'];

        self::assertSame(['query'], RequestParameter::getArray('ids'));
    }

    public function testGetArrayWithoutTheParameterReturnsTheDefault(): void
    {
        self::assertNull(RequestParameter::getArray('ids'));
        self::assertSame(['default'], RequestParameter::getArray('ids', ['default']));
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
