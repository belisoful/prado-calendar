<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;

class TICalWriterTest extends PHPUnit\Framework\TestCase
{
	private static function unfold(string $text): string
	{
		return str_replace(["\r\n ", "\r\n\t"], '', $text);
	}

	public function testRoundTripIsIdenticalAfterUnfolding()
	{
		$text = (string) file_get_contents(__DIR__ . '/../../fixtures/roundtrip.ics');
		$reader = new TICalReader();
		$written = (new TICalWriter())->write($reader->read($text));
		$this->assertSame([], $reader->getProblems());
		$this->assertSame($text, self::unfold($written));
	}

	public function testChangingOnePropertyLeavesTheRest()
	{
		$text = (string) file_get_contents(__DIR__ . '/../../fixtures/roundtrip.ics');
		$calendar = (new TICalReader())->read($text);
		$event = $calendar->getComponents('VEVENT')[0];
		$event->setProperty($event->getProperty('SUMMARY')->withText('Changed'));
		$before = explode("\r\n", $text);
		$after = explode("\r\n", self::unfold((new TICalWriter())->write($calendar)));
		$this->assertCount(count($before), $after);
		$this->assertSame(['SUMMARY:Changed'], array_values(array_diff($after, $before)));
	}

	/** @dataProvider lines */
	public function testFolding(string $line)
	{
		$text = (new TICalWriter())->fold($line);
		$this->assertStringEndsWith("\r\n", $text);
		$parts = explode("\r\n", substr($text, 0, -2));
		foreach ($parts as $part) {
			$this->assertLessThanOrEqual(75, strlen($part));
			if (mb_check_encoding($line, 'UTF-8')) {
				$this->assertTrue(mb_check_encoding($part, 'UTF-8'), 'no character is split');
			}
		}
		$this->assertSame($line, self::unfold(substr($text, 0, -2)));
	}

	public static function lines(): array
	{
		return [
			'empty' => [''],
			'exact' => [str_repeat('a', 75)],
			'one more' => [str_repeat('a', 76)],
			'two folds' => [str_repeat('a', 75 + 74 + 1)],
			'two bytes' => ['a' . str_repeat('é', 200)],
			'three bytes' => [str_repeat('語', 200)],
			'four bytes' => ['ab' . str_repeat('🎉', 200)],
			'not characters' => [str_repeat("\x80", 300)],
		];
	}

	public function testATextCannotStartALine()
	{
		$component = new TICalComponent('VEVENT');
		$component->addProperty(TICalProperty::text('SUMMARY', "a\r\nATTACH:http://evil\nEND:VEVENT\rX:1"));
		$component->addProperty(new TICalProperty('X-A', '', ['CN' => "a\r\nX:1\"\x00"]));
		$text = (new TICalWriter())->write($component);
		$this->assertSame("BEGIN:VEVENT\r\nSUMMARY:a\\nATTACH:http://evil\\nEND:VEVENT\\nX:1\r\nX-A;CN=\"a^nX:1^'\":\r\nEND:VEVENT\r\n", $text);
	}
}
