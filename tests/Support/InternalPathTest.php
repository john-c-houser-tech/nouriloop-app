<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\InternalPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InternalPathTest extends TestCase
{
    #[DataProvider('internal')]
    public function testAPathOnThisSiteIsSafe(string $path): void
    {
        self::assertTrue(InternalPath::isSafe($path));
    }

    /** @return iterable<string, array{string}> */
    public static function internal(): iterable
    {
        yield 'home' => ['/'];
        yield 'a page' => ['/goals/12'];
        yield 'with a query' => ['/trends?days=90'];
        yield 'an address inside the query' => ['/help?from=https://example.com//x'];
    }

    #[DataProvider('elsewhere')]
    public function testAnythingElseIsNot(?string $path): void
    {
        self::assertFalse(InternalPath::isSafe($path));
    }

    /** @return iterable<string, array{?string}> */
    public static function elsewhere(): iterable
    {
        yield 'none' => [null];
        yield 'empty' => [''];
        yield 'only a query' => ['?days=90'];
        yield 'relative' => ['goals/12'];
        yield 'another site' => ['https://example.com/'];
        yield 'two slashes' => ['//example.com/x'];
        yield 'a slash and a backslash' => ['/\\example.com/x'];
        yield 'a tab between slashes' => ["/\t/example.com/x"];
        yield 'a newline between slashes' => ["/\n/example.com/x"];
        yield 'a carriage return between slashes' => ["/\r/example.com/x"];
        yield 'a newline at the end' => ["/goals\n"];
        yield 'a null byte' => ["/goals\0"];
        yield 'a delete character' => ["/goals\x7F"];
    }
}
