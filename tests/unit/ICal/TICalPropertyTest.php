<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Prado\Exceptions\TInvalidDataValueException;

class TICalPropertyTest extends PHPUnit\Framework\TestCase
{
	/** @dataProvider texts */
	public function testTextRoundTrips(string $text)
	{
		$this->assertSame($text, TICalProperty::text('X', $text)->getText());
	}

	public static function texts(): array
	{
		return [[''], ['plain'], ['a;b,c\\d'], ["two\nlines"], ['\\n is not a line break'], ['\\\\'], ["tab\there"], ['日本語 🎉'], ['trailing \\']];
	}

	public function testTextLists()
	{
		$property = (new TICalProperty('CATEGORIES'))->withTexts(['a,b', 'c\\', '', 'd']);
		$this->assertSame('a\,b,c\\\\,,d', $property->getRawValue());
		$this->assertSame(['a,b', 'c\\', '', 'd'], $property->getTexts());
		$this->assertSame([], (new TICalProperty('CATEGORIES'))->getTexts());
		$this->assertCount(200001, (new TICalProperty('X', str_repeat('a,', 200000)))->getTexts());
	}

	public function testParameters()
	{
		$property = TICalProperty::parse('X;a=1;B="x:y;z","q",r;C=^n^^^\':value:1');
		$this->assertSame(['A', 'B', 'C'], $property->getParameterNames());
		$this->assertSame(['x:y;z', 'q', 'r'], $property->getParameterValues('b'));
		$this->assertSame("\n^\"", $property->getParameter('c'));
		$this->assertNull($property->getParameter('d'));
		$this->assertSame('value:1', $property->getRawValue());
		$changed = $property->withParameter('A', null)->withParameter('D', 'a,b');
		$this->assertSame('X;B="x:y;z",q,r;C=^n^^^\';D="a,b":value:1', (string) $changed);
		$this->assertSame('X;a=1;B="x:y;z","q",r;C=^n^^^\':value:1', (string) $property);
	}

	/** @dataProvider malformed */
	public function testMalformedLines(string $line)
	{
		$this->expectException(TInvalidDataValueException::class);
		TICalProperty::parse($line);
	}

	public static function malformed(): array
	{
		return array_map(fn ($line) => [$line], ['', ':', 'A', 'A;', 'A;B', 'A;B:1', 'A;B=', 'A;B=1', 'A;=1:2', 'A;B="1:2', 'A;B="1"2:3', 'A;B=1"2":3', 'A B:1', "A\n:1", "A:1\n", 'Ä:1', 'A;B C=1:1', 'A;;B=1:1']);
	}

	/** @dataProvider controls */
	public function testRawValuesRefuseControls(string $value)
	{
		$this->expectException(TInvalidDataValueException::class);
		(new TICalProperty('X'))->withRawValue($value);
	}

	public static function controls(): array
	{
		return [["a\nb"], ["a\r"], ["\0"], ["\x7F"], ["a\n"]];
	}

	/** @dataProvider names */
	public function testNamesAreChecked(string $name)
	{
		$this->expectException(TInvalidDataValueException::class);
		new TICalProperty($name);
	}

	public static function names(): array
	{
		return [[''], ['A:B'], ["A\n"], ['A;B=1'], ['Ä']];
	}

	public function testComponentNamesAreChecked()
	{
		$this->expectException(TInvalidDataValueException::class);
		new TICalComponent("VEVENT\n");
	}

	public function testDates()
	{
		$zoned = TICalDateTime::fromString('20270111T090000', 'Europe/Berlin');
		$this->assertSame('DTSTART;TZID=Europe/Berlin:20270111T090000', (string) TICalProperty::dateTimes('DTSTART', $zoned));
		$this->assertSame('EXDATE;VALUE=DATE:20270111,20270112', (string) TICalProperty::dateTimes('EXDATE', TICalDateTime::date('2027-01-11'), TICalDateTime::date('20270112')));
		$this->assertCount(2, TICalProperty::parse('EXDATE;TZID=Europe/Berlin:20270111T090000,20270118T090000')->getDateTimes());
		$this->expectException(TInvalidDataValueException::class);
		TICalProperty::dateTimes('EXDATE', $zoned, TICalDateTime::date('20270112'));
	}

	public function testPeriods()
	{
		$periods = TICalProperty::parse('FREEBUSY:20270111T090000Z/PT1H,20270112T090000Z/20270112T103000Z')->getPeriods();
		$this->assertSame('20270111T100000Z', (string) $periods[0]->getEnd());
		$this->assertSame('PT1H', (string) $periods[0]->getDuration());
		$this->assertSame('20270112T103000Z', (string) $periods[1]->getEnd());
		$this->assertSame('20270112T090000Z/20270112T103000Z', (string) $periods[1]);
	}

	public function testComponentEditing()
	{
		$component = new TICalComponent('vevent');
		$component->addProperty(TICalProperty::text('A', '1'))->addProperty(TICalProperty::text('B', '2'))->addProperty(TICalProperty::text('a', '3'));
		$component->setProperty(TICalProperty::text('A', '4'));
		$this->assertSame(['A:4', 'B:2'], array_map(strval(...), $component->getProperties()));
		$component->addComponent(new TICalComponent('VALARM'));
		$copy = clone $component;
		$copy->getComponents()[0]->addProperty(TICalProperty::text('X', '1'));
		$copy->removeProperties('b');
		$this->assertSame([], $component->getComponents()[0]->getProperties());
		$this->assertCount(2, $component->getProperties());
	}
}
