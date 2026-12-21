<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Tests\TestCase;
use Cosray\Util\Number;
use Exception;

final class NumberTest extends TestCase
{
	public function testParseDecimalEuropean(): void
	{
		$this->assertSame('1234.56', Number::parseDecimal('1.234,56'));
		$this->assertSame('1234.56', Number::parseDecimal('1234,56'));
		$this->assertSame('1234567.89', Number::parseDecimal('1.234.567,89'));
	}

	public function testParseDecimalAmerican(): void
	{
		$this->assertSame('1234.56', Number::parseDecimal('1,234.56'));
		$this->assertSame('1234.56', Number::parseDecimal('1234.56'));
		$this->assertSame('1234567.89', Number::parseDecimal('1,234,567.89'));
	}

	public function testParseDecimalSimple(): void
	{
		$this->assertSame('123', Number::parseDecimal('123'));
		$this->assertSame('123.45', Number::parseDecimal('123.45'));
		$this->assertSame('0.5', Number::parseDecimal('0,5'));
	}

	public function testParseDecimalWithSpaces(): void
	{
		$this->assertSame('1234.56', Number::parseDecimal('1 234,56'));
		$this->assertSame('1234.56', Number::parseDecimal(' 1234.56 '));
		$this->assertSame('1234567.89', Number::parseDecimal('1 234 567.89'));
	}

	public function testParseDecimalInvalid(): void
	{
		$this->throws(Exception::class, 'This is not a valid number');
		Number::parseDecimal('abc');
	}

	public function testParseDecimalInvalidWithSymbols(): void
	{
		$this->throws(Exception::class, 'This is not a valid number');
		Number::parseDecimal('123-456');
	}

	public function testBytesUseTheLargestFittingUnit(): void
	{
		$this->assertSame('0 B', Number::bytes(0, 'en'));
		$this->assertSame('1,023 B', Number::bytes(1023, 'en'));
		$this->assertSame('1.0 KB', Number::bytes(1024, 'en'));
		$this->assertSame('822.3 KB', Number::bytes(842_000, 'en'));
		$this->assertSame('1.5 GB', Number::bytes(1_610_612_736, 'en'));
	}

	public function testBytesFollowTheLocale(): void
	{
		$this->assertSame('1,5 KB', Number::bytes(1536, 'de'));
	}

	public function testBytesTreatNegativeCountsAsEmpty(): void
	{
		$this->assertSame('0 B', Number::bytes(-1, 'en'));
	}
}
