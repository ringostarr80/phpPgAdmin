<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http;

use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PHPUnit\Framework\Attributes\CoversClass;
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
