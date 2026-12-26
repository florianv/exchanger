<?php

declare(strict_types=1);

/*
 * This file is part of Exchanger.
 *
 * (c) Florian Voutzinos <florian@voutzinos.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Exchanger\Tests;

use Exchanger\StringUtil;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class StringUtilTest extends TestCase
{
    #[Test]
    public function it_converts_an_xml_string_to_element(): void
    {
        $element = StringUtil::xmlToElement('<root>hello</root>');

        $this->assertInstanceOf(\SimpleXMLElement::class, $element);
        $this->assertEquals('hello', (string) $element);
    }

    #[Test]
    public function it_throws_an_exception_when_converting_invalid_xml(): void
    {
        $this->expectException(\RuntimeException::class);
        StringUtil::xmlToElement('/');
    }

    #[Test]
    public function it_converts_a_json_string_to_array(): void
    {
        $json = StringUtil::jsonToArray('{"license": "MIT"}');
        $this->assertEquals('MIT', $json['license']);
    }

    #[Test]
    public function it_throws_an_exception_when_converting_invalid_json(): void
    {
        $this->expectException(\RuntimeException::class);
        StringUtil::jsonToArray('/');
    }

    #[Test]
    #[TestWith(['null', 'null'])]
    #[TestWith(['false', 'bool'])]
    #[TestWith(['"error"', 'string'])]
    public function it_throws_an_exception_when_the_json_is_not_an_array_or_an_object(string $json, string $type): void
    {
        $this->expectExceptionObject(new \RuntimeException('Unable to parse JSON data: expected an array or an object, got ' . $type));
        StringUtil::jsonToArray($json);
    }
}
