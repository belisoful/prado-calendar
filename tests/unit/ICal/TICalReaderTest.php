<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalLimits;
use Belisoful\Prado\Util\Calendar\ICal\TICalProblem;
use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\TStream;

class TICalReaderTest extends PHPUnit\Framework\TestCase
{
	private TICalReader $reader;

	protected function setUp(): void
	{
		$this->reader = new TICalReader();
	}

	private static function calendar(string ...$lines): string
	{
		return implode("\r\n", ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:test', ...$lines, 'END:VCALENDAR', '']);
	}

	private function codes(): array
	{
		return array_map(fn (TICalProblem $problem) => $problem->getCode(), $this->reader->getProblems());
	}

	private function assertRefused(string $code, string $text, ?TICalLimits $limits = null): void
	{
		if ($limits) {
			$this->reader->setLimits($limits);
		}
		try {
			$this->reader->read($text);
		} catch (TException $e) {
			$this->assertSame($code, $e->getErrorCode());
			return;
		}
		$this->fail("expected {$code}");
	}

	public function testReadsComponentsAndProperties()
	{
		$calendar = $this->reader->read(self::calendar('BEGIN:VEVENT', 'uid:1', 'SUMMARY;LANGUAGE=en:Hi\, all\nBye', 'BEGIN:VALARM', 'ACTION:DISPLAY', 'END:VALARM', 'END:VEVENT'));
		$this->assertSame('VCALENDAR', $calendar->getName());
		$event = $calendar->getComponents('vevent')[0];
		$this->assertSame('1', $event->getText('UID'));
		$this->assertSame("Hi, all\nBye", $event->getText('SUMMARY'));
		$this->assertSame('en', $event->getProperty('SUMMARY')->getParameter('language'));
		$this->assertSame('DISPLAY', $event->getComponents()[0]->getText('ACTION'));
		$this->assertSame([], $this->reader->getProblems());
	}

	/** @dataProvider lineEndings */
	public function testAcceptsAnyLineEndingAndAByteOrderMark(string $ending)
	{
		$text = "\xEF\xBB\xBF" . str_replace("\r\n", $ending, self::calendar('BEGIN:VEVENT', 'SUMMARY:one ', ' two', 'END:VEVENT'));
		$this->assertSame('one two', $this->reader->read($text)->getComponents()[0]->getText('SUMMARY'));
		$this->assertSame(0, $this->reader->getProblemCount());
	}

	public static function lineEndings(): array
	{
		return [["\r\n"], ["\n"], ["\r\r\n"], ["\n\n"]];
	}

	public function testUnfoldsInsideACharacterAndWithTabs()
	{
		$text = self::calendar('BEGIN:VEVENT', "SUMMARY:caf\xC3\r\n \xA9\r\n\t!", 'END:VEVENT');
		$this->assertSame('café!', $this->reader->read($text)->getComponents()[0]->getText('SUMMARY'));
		$this->assertSame([], $this->codes());
	}

	public function testReadsAStreamAcrossChunkBoundaries()
	{
		$text = self::calendar('BEGIN:VEVENT', 'DESCRIPTION:' . str_repeat('abc', 50000), 'END:VEVENT', 'BEGIN:VEVENT', 'UID:2', 'END:VEVENT');
		$calendar = $this->reader->read(TStream::fromString($text));
		$this->assertSame(150000, strlen($calendar->getComponents()[0]->getText('DESCRIPTION')));
		$this->assertSame('2', $calendar->getComponents()[1]->getText('UID'));
	}

	public function testAMalformedLineIsReportedAndTheEventKept()
	{
		$event = $this->reader->read(self::calendar('BEGIN:VEVENT', 'UID:1', 'no colon here', 'X;A="open:1', 'SUMMARY:ok', 'END:VEVENT'))->getComponents()[0];
		$this->assertSame('ok', $event->getText('SUMMARY'));
		$this->assertSame(['calendar_line_malformed', 'calendar_line_malformed'], $this->codes());
		$this->assertSame(6, $this->reader->getProblems()[0]->getLine());
		$this->assertStringContainsString('no colon here', $this->reader->getProblems()[0]->getMessage());
	}

	public function testStrictRefusesTheFirstProblem()
	{
		$this->reader->setStrict('true');
		$this->assertRefused('calendar_line_malformed', self::calendar('nonsense'));
	}

	public function testAnUnfinishedEventIsLeftOutAndTheOthersKept()
	{
		$calendar = $this->reader->read(self::calendar('BEGIN:VEVENT', 'UID:1', 'BEGIN:VEVENT', 'UID:2', 'END:VEVENT', 'BEGIN:VEVENT', 'BEGIN:VALARM', 'UID:3', 'END:VEVENT'));
		$this->assertSame(['2', null], array_map(fn ($event) => $event->getText('UID'), $calendar->getComponents()));
		$this->assertSame([], $calendar->getComponents()[1]->getComponents());
		$this->assertSame(['calendar_component_unfinished', 'calendar_component_unfinished'], $this->codes());
	}

	public function testATruncatedFileKeepsItsWholeEvents()
	{
		$calendar = $this->reader->read("BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:1\nEND:VEVENT\nBEGIN:VEVENT\nUID:2");
		$this->assertCount(1, $calendar->getComponents());
		$this->assertSame(2, $this->reader->getProblemCount());
	}

	public function testAnEndWithoutABeginIsReported()
	{
		$this->assertCount(1, $this->reader->read(self::calendar('END:VTODO', 'BEGIN:VEVENT', 'END:VEVENT'))->getComponents());
		$this->assertSame(['calendar_end_unmatched'], $this->codes());
	}

	public function testBadEncodingAndControlsAreReported()
	{
		$event = $this->reader->read(self::calendar('BEGIN:VEVENT', "SUMMARY:a\xFFb", "LOCATION:a\x00\x0Bb", 'END:VEVENT'))->getComponents()[0];
		$this->assertSame("a\xFFb", $event->getProperty('SUMMARY')->getRawValue());
		$this->assertSame('a?b', $event->getText('SUMMARY'));
		$this->assertSame('ab', $event->getText('LOCATION'));
		$this->assertSame(['calendar_line_encoding', 'calendar_line_control'], $this->codes());
		$this->assertSame(TICalProblem::WARNING, $this->reader->getProblems()[0]->getSeverity());
	}

	public function testSeveralCalendars()
	{
		$text = self::calendar('X-N:1') . self::calendar('X-N:2');
		$this->assertCount(2, $this->reader->readAll($text));
		$this->assertSame('1', $this->reader->read($text)->getText('X-N'));
		$this->assertSame(['calendar_input_several'], $this->codes());
	}

	/** @dataProvider notCalendars */
	public function testInputWithoutACalendarIsRefused(string $text)
	{
		$this->assertRefused('calendar_input_none', $text);
	}

	public static function notCalendars(): array
	{
		return [[''], ["\n\n"], [' '], ['<html><body>Not found</body></html>'], ["BEGIN:VEVENT\nUID:1\nEND:VEVENT"], [str_repeat("\0", 100)]];
	}

	public function testProblemsStartAfreshForEachInput()
	{
		$this->reader->read(self::calendar('nonsense'));
		$this->reader->read(self::calendar());
		$this->assertSame([], $this->reader->getProblems());
	}

	/** @dataProvider limits */
	public function testLimitsRefuseTheInput(string $limit, int $value, string $code, string $text)
	{
		$limits = new TICalLimits();
		$limits->{$limit} = $value;
		$this->assertRefused($code, $text, $limits);
	}

	public static function limits(): array
	{
		$events = array_merge(...array_fill(0, 5, ['BEGIN:VEVENT', 'UID:1', 'END:VEVENT']));
		return [
			'size' => ['MaxInputSize', 50, 'calendar_input_too_large', self::calendar()],
			'line' => ['MaxLineLength', 100, 'calendar_line_too_long', self::calendar('X-A:' . str_repeat('a', 100))],
			'folded line' => ['MaxLineLength', 100, 'calendar_line_too_long', self::calendar('X-A:', ...array_fill(0, 30, ' aaaa'))],
			'depth' => ['MaxDepth', 3, 'calendar_depth_limit', self::calendar('BEGIN:X-A', 'BEGIN:X-B', 'BEGIN:X-C')],
			'components' => ['MaxComponents', 5, 'calendar_components_limit', self::calendar(...$events)],
			'properties' => ['MaxProperties', 5, 'calendar_properties_limit', self::calendar(...array_fill(0, 5, 'X-A:1'))],
			'all properties' => ['MaxTotalProperties', 6, 'calendar_total_properties_limit', self::calendar(...$events)],
		];
	}

	public function testAStreamIsCountedWhileItIsRead()
	{
		$limits = new TICalLimits();
		$limits->setMaxInputSize(100000);
		$this->reader->setLimits($limits);
		$this->expectException(TInvalidDataValueException::class);
		$this->expectExceptionMessage('100');
		$this->reader->read(TStream::fromString(str_repeat("X:1\n", 50000)));
	}

	public function testTooManyParametersMakeALineMalformed()
	{
		$this->reader->read(self::calendar('X-A' . str_repeat(';B=1', 51) . ':1', 'X-B' . str_repeat(';B=1', 50) . ':1', 'X-C;B=' . str_repeat('1,', 1000) . '1:1'));
		$this->assertSame(['calendar_line_malformed', 'calendar_line_malformed'], $this->codes());
	}

	public function testOnlySoManyProblemsAreKept()
	{
		$this->reader->read(self::calendar(...array_fill(0, 3000, 'nonsense')));
		$this->assertCount(1000, $this->reader->getProblems());
		$this->assertSame(3000, $this->reader->getProblemCount());
	}

	public function testALimitMustBePositive()
	{
		$this->expectException(TInvalidDataValueException::class);
		(new TICalLimits())->setMaxDepth(0);
	}

	public function testDamagedInputNeverGivesAPhpError()
	{
		$text = (string) file_get_contents(__DIR__ . '/../../fixtures/roundtrip.ics');
		$errors = [];
		set_error_handler(function (int $level, string $message) use (&$errors): bool {
			$errors[] = $message;
			return true;
		});
		try {
			mt_srand(5545);
			$writer = new TICalWriter();
			for ($round = 0; $round < 1500; $round++) {
				$damaged = $text;
				for ($i = mt_rand(1, 8); $i > 0; $i--) {
					$position = mt_rand(0, strlen($damaged) - 1);
					$damaged = match (mt_rand(0, 3)) {
						0 => substr_replace($damaged, chr(mt_rand(0, 255)), $position, 1),
						1 => substr_replace($damaged, '', $position, mt_rand(1, 60)),
						2 => substr_replace($damaged, [':', ';', '"', "\r\n", ',', '=', '\\'][mt_rand(0, 6)], $position, 0),
						default => substr($damaged, 0, $position) . substr($damaged, mt_rand(0, strlen($damaged) - 1)),
					} . ' ';
				}
				try {
					$calendar = $this->reader->read($damaged);
				} catch (TInvalidDataValueException $e) {
					continue;
				}
				foreach ($calendar->getComponents('VEVENT') as $event) {
					foreach ($event->getProperties() as $property) {
						$property->getText();
						$property->getTexts();
						foreach (['getDateTimes', 'getDuration', 'getPeriods', 'getRecurrenceRule'] as $method) {
							try {
								$property->$method();
							} catch (TInvalidDataValueException $e) {
							}
						}
					}
				}
				// What was read can be written, and reads back the same.
				$written = $writer->write($calendar);
				$this->assertSame($written, $writer->write($this->reader->read($written)));
			}
		} finally {
			restore_error_handler();
		}
		$this->assertSame([], array_unique($errors));
	}
}
