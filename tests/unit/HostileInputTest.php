<?php

require_once(__DIR__ . '/../test_tools/TestClock.php');

/**
 * Runs the worst inputs in a process with 64 MB of memory and a time limit, because running out
 * of either ends PHP rather than raising an exception.
 */
class HostileInputTest extends PHPUnit\Framework\TestCase
{
	/** @dataProvider inputs */
	public function testStaysWithinMemoryAndTime(string $class, string $make, string $expected)
	{
		$code = 'require ' . var_export(dirname(__DIR__) . '/test_tools/phpunit_bootstrap.php', true) . ';'
			. '$text = ' . $make . ';'
			. 'try { $reader = new Belisoful\Prado\Util\Calendar\ICal\\' . $class . '();'
			. '$n = $reader instanceof Belisoful\Prado\Util\Calendar\ICal\TICalReader ? count($reader->read($text)->getComponents()) : iterator_count($reader->split($text));'
			. 'echo "read ", $n, " problems ", $reader->getProblemCount(); } catch (Prado\Exceptions\TException $e) { echo $e->getErrorCode(); }';
		$started = self::getCpuTime(1);
		exec('XDEBUG_MODE=off ' . escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off -d memory_limit=64M -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);
		$this->assertSame($expected, implode("\n", $output));
		$this->assertSame(0, $status);
		$this->assertLessThan(20, self::getCpuTime(1) - $started);
	}

	public static function inputs(): array
	{
		$wrap = fn (string $inner) => '"BEGIN:VCALENDAR\n" . ' . $inner . ' . "END:VCALENDAR\n"';
		$events = $wrap('implode("", array_map(fn ($i) => "BEGIN:VEVENT\nUID:$i\nDTSTART:20270111T090000Z\nSUMMARY:Event number $i\nEND:VEVENT\n", range(1, 45000)))');
		return [
			'too large' => ['TICalReader', $wrap('str_repeat("X:1\n", 1400000)'), 'calendar_input_too_large'],
			'one endless line' => ['TICalReader', '"BEGIN:VCALENDAR\nX:" . str_repeat("a", 5000000)', 'calendar_line_too_long'],
			'one line of folds' => ['TICalReader', $wrap('"X:" . str_repeat("\n a", 1700000) . "\n"'), 'calendar_line_too_long'],
			'garbage' => ['TICalReader', $wrap('str_repeat("x\n", 2500000)'), 'read 0 problems 2500000'],
			'small properties' => ['TICalReader', $wrap('str_repeat("BEGIN:VEVENT\n" . str_repeat("X;A=1:1\n", 499) . "END:VEVENT\n", 1200)'), 'calendar_total_properties_limit'],
			'deep' => ['TICalReader', $wrap('str_repeat("BEGIN:X\n", 600000)'), 'calendar_depth_limit'],
			'many components' => ['TICalReader', $wrap('str_repeat("BEGIN:X\nEND:X\n", 300000)'), 'calendar_components_limit'],
			'many events, split' => ['TICalSplitter', $events, 'read 45000 problems 0'],
			'small properties, split' => ['TICalSplitter', $wrap('str_repeat("BEGIN:VEVENT\nUID:1\n" . str_repeat("X:1\n", 499) . "END:VEVENT\n", 2400)'), 'calendar_total_properties_limit'],
			'a list of commas' => ['TICalReader', $wrap('"X;A=" . str_repeat(",", 1000000) . ":1\n"'), 'read 0 problems 1'],
		];
	}

	/** @dataProvider events */
	public function testRecurrenceStaysWithinMemoryAndTime(string $events, string $expected)
	{
		$code = 'require ' . var_export(dirname(__DIR__) . '/test_tools/phpunit_bootstrap.php', true) . ';'
			. '$text = "BEGIN:VCALENDAR\n" . ' . $events . ' . "END:VCALENDAR\n"; $from = gmmktime(0, 0, 0, 1, 1, 2026);'
			. 'try { $sets = Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceSet::fromCalendar((new Belisoful\Prado\Util\Calendar\ICal\TICalReader())->read($text));'
			. '$list = Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceSet::query($sets, $from, $from + 366 * 86400);'
			. 'echo count($list), $list->getIsTruncated() ? " truncated" : ""; } catch (Prado\Exceptions\TException $e) { echo $e->getErrorCode(); }';
		$started = self::getCpuTime(1);
		exec('XDEBUG_MODE=off ' . escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off -d memory_limit=64M -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);
		$this->assertSame($expected, implode("\n", $output));
		$this->assertSame(0, $status);
		$this->assertLessThan(20, self::getCpuTime(1) - $started);
	}

	public static function events(): array
	{
		$event = fn (string $lines, string $count = '1') => 'implode("", array_map(fn ($i) => "BEGIN:VEVENT\nUID:$i\nDTSTART;TZID=America/New_York:19700105T090000\n' . $lines . '\nEND:VEVENT\n", range(1, ' . $count . ')))';
		$change = '(function () { $text = ""; for ($i = 0; $i < 1900; $i++) { $id = gmdate("Ymd", $i * 86400 * 12); $text .= "BEGIN:VEVENT\nUID:1\nRECURRENCE-ID;RANGE=THISANDFUTURE:{$id}T140000Z\nDTSTART:{$id}T150000Z\nDURATION:P999999D\nEND:VEVENT\n"; } return $text; })()';
		return [
			'every second' => [$event('RRULE:FREQ=SECONDLY'), '5000 truncated'],
			'many, every second' => [$event('RRULE:FREQ=SECONDLY', '10000'), '20000 truncated'],
			'many long counts' => [$event('RRULE:FREQ=DAILY;COUNT=100000', '10000'), '20000 truncated'],
			'a second that never comes' => [$event('RRULE:FREQ=SECONDLY;INTERVAL=2;BYSECOND=59', '10000'), '0 truncated'],
			'a day that never comes' => [$event('RRULE:FREQ=MONTHLY;BYMONTH=2;BYMONTHDAY=30', '10000'), '0'],
			'every second of the day' => [$event('RRULE:FREQ=YEARLY;BYDAY=MO,TU,WE,TH,FR,SA,SU;BYHOUR=' . implode(',', range(0, 23)) . ';BYMINUTE=' . implode(',', range(0, 59)) . ';BYSECOND=' . implode(',', range(0, 59)) . ';BYSETPOS=' . implode(',', range(1, 366))), '732'],
			'a length of centuries' => [$event('DURATION:P999999D\nRRULE:FREQ=HOURLY'), '5000 truncated'],
			'many changes to later occurrences' => [$event('RRULE:FREQ=DAILY') . ' . ' . $change, '5000 truncated'],
			'a list of dates' => [$event('RDATE:" . str_repeat("20260105T090000Z,", 50000) . "20260105T090000Z'), 'calendar_recurrence_dates_limit'],
		];
	}

	/** @dataProvider imports */
	public function testImportStaysWithinMemoryAndTime(string $events, string $expected)
	{
		$code = 'require ' . var_export(dirname(__DIR__) . '/test_tools/phpunit_bootstrap.php', true) . ';'
			. '$text = "BEGIN:VCALENDAR\n" . ' . $events . ' . "END:VCALENDAR\n"; $file = tempnam(sys_get_temp_dir(), "cal");'
			. '$store = new class () extends Belisoful\Prado\Util\Calendar\Store\TDbCalendarStore { public $file; protected function getCustomDbConnection(): ?Prado\Data\TDbConnection { return new Prado\Data\TDbConnection("sqlite:" . $this->file); } };'
			. '$store->file = $file; $module = new Belisoful\Prado\Util\Calendar\TCalendarModule(); $module->setStore($store);'
			. '$id = $module->saveCalendar(new Belisoful\Prado\Util\Calendar\Store\TCalendarInfo())->getID();'
			. 'try { $result = $module->import($id, $text); echo $result->getAdded(), " added ", $result->getRefused(), " refused"; } catch (Prado\Exceptions\TException $e) { echo $e->getErrorCode(); }'
			. '$store->deactivateDbConnection(true); unlink($file);';
		$started = self::getCpuTime(1);
		exec('XDEBUG_MODE=off ' . escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off -d memory_limit=64M -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);
		$this->assertSame($expected, implode("\n", $output));
		$this->assertSame(0, $status);
		$this->assertLessThan(40, self::getCpuTime(1) - $started);
	}

	public static function imports(): array
	{
		$event = fn (string $lines, int $count) => 'implode("", array_map(fn ($i) => "BEGIN:VEVENT\nUID:$i\nDTSTART:20200101T090000Z\n' . $lines . '\nEND:VEVENT\n", range(1, ' . $count . ')))';
		return [
			'many events' => [$event('SUMMARY:x', 20000), '20000 added 0 refused'],
			'many rules that take long to follow' => [$event('RRULE:FREQ=SECONDLY;COUNT=99999', 10000), '10000 added 0 refused'],
			'large events' => [$event('X-A:" . str_repeat("a", 900000) . "', 5), '5 added 0 refused'],
			'an event that is too large' => ['"BEGIN:VEVENT\nUID:1\n" . str_repeat("X-A:" . str_repeat("a", 90000) . "\n", 40) . "END:VEVENT\n"', '0 added 1 refused'],
			'events of nothing' => ['str_repeat("BEGIN:VEVENT\nEND:VEVENT\n", 40000)', '1 added 0 refused'],
			'too large' => [$event('X-A:" . str_repeat("a", 900000) . "', 7), 'calendar_input_too_large'],
		];
	}

	public function testInvitationsOfALargeEvent()
	{
		$occurrences = implode('', array_map(fn (int $i) => "BEGIN:VEVENT\nUID:u\nORGANIZER:mailto:a@x.org\nDTSTART:" . ($date = gmdate('Ymd', 1600000000 + $i * 86400)) . "T090000Z\nRECURRENCE-ID:{$date}T090000Z\nEND:VEVENT\n", range(1, 1500)));
		$attendees = implode('', array_map(fn (int $i) => "ATTENDEE:mailto:u{$i}@x.org\n", range(1, 450)));
		$module = new Belisoful\Prado\Util\Calendar\TCalendarModule();
		$module->setStore(new Belisoful\Prado\Util\Calendar\Store\TMemoryCalendarStore());
		$transport = new class () implements Belisoful\Prado\Util\Calendar\Invite\IInvitationTransport {
			public int $count = 0;

			public function send(Belisoful\Prado\Util\Calendar\Invite\TItipMessage $message): bool
			{
				$this->count++;
				return true;
			}
		};
		$module->getInvitations()->setTransport($transport);
		$id = $module->saveCalendar(new Belisoful\Prado\Util\Calendar\Store\TCalendarInfo())->getID();
		$text = fn (string $attendees) => "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:u\nORGANIZER:mailto:a@x.org\nDTSTART:20200101T090000Z\nRRULE:FREQ=DAILY\n{$attendees}END:VEVENT\n{$occurrences}END:VCALENDAR\n";
		$module->import($id, $text($attendees));
		$started = self::getCpuTime(0);
		try {
			$module->sendInvitations($id, 'u', 'a@x.org');
			$this->fail('too many attendees');
		} catch (Prado\Exceptions\TInvalidOperationException $e) {
			$this->assertSame('calendar_invitation_attendees_limit', $e->getErrorCode());
		}
		$this->assertSame(0, $transport->count);
		$module->import($id, $text(substr($attendees, 0, (int) strpos($attendees, 'ATTENDEE:mailto:u201@'))));
		$this->assertCount(200, $module->sendInvitations($id, 'u', 'a@x.org')->getInvited());
		$this->assertLessThan(30 * self::getSlowness(), self::getCpuTime(0) - $started);
	}

	public static function mails(): array
	{
		$head = "Content-Type: multipart/mixed; boundary=b\n\n";
		$nested = '';
		for ($i = 0; $i < 3000; $i++) {
			$nested .= "--b{$i}\nContent-Type: multipart/mixed; boundary=\"b" . ($i + 1) . "\"\n\n";
		}
		return [
			'many parts' => [fn () => $head . str_repeat("--b\n\nx\n", 500000)],
			'many boundaries that only begin alike' => [fn () => $head . str_repeat("--bx\n", 900000)],
			'one long line of boundaries' => [fn () => $head . str_repeat('--b', 1500000)],
			'deep nesting' => [fn () => "Content-Type: multipart/mixed; boundary=b0\n\n" . $nested],
			'many headers' => [fn () => str_repeat("To: calendar+1-aaaaaaaaaaaaaaaaaaaaaaaaaa@x.org\n", 100000) . "Content-Type: text/calendar\n\nx"],
			'one folded header' => [fn () => 'To: ' . str_repeat("a\n ", 1500000)],
			'a header of spaces' => [fn () => 'Content-Type: multipart/mixed;' . str_repeat(' ', 90000) . "\n\nx"],
			'too large' => [fn () => str_repeat('x', 6000000)],
			'many answers' => [fn () => "Content-Type: text/calendar\n\nBEGIN:VCALENDAR\nMETHOD:REPLY\n" . str_repeat("BEGIN:VEVENT\nUID:u\nATTENDEE;PARTSTAT=ACCEPTED:mailto:x@x.org\nEND:VEVENT\n", 40000) . "END:VCALENDAR\n"],
		];
	}

	#[PHPUnit\Framework\Attributes\DataProvider('mails')]
	public function testMails(Closure $make)
	{
		$module = new Belisoful\Prado\Util\Calendar\TCalendarModule();
		$module->setStore(new Belisoful\Prado\Util\Calendar\Store\TMemoryCalendarStore());
		$module->getInvitations()->setReplyAddress('calendar+*@x.org');
		$held = 0;
		$module->attachEventHandler('onReplyHeld', function () use (&$held) {
			$held++;
		});
		$started = self::getCpuTime(0);
		(new Belisoful\Prado\Util\Calendar\Invite\TItipProcessor($module))->process($make());
		$this->assertLessThanOrEqual(50, $held);
		$this->assertLessThan(10 * self::getSlowness(), self::getCpuTime(0) - $started);
	}

	public static function alarms(): array
	{
		$alarm = fn (string $trigger, string $more = '') => "BEGIN:VALARM\nACTION:DISPLAY\nTRIGGER:{$trigger}\n{$more}END:VALARM\n";
		$occurrences = implode('', array_map(fn (int $i) => "BEGIN:VEVENT\nUID:u\nDTSTART:" . ($date = gmdate('Ymd', 1700000000 + $i * 86400)) . "T100000Z\nRECURRENCE-ID:{$date}T090000Z\n" . $alarm("-P{$i}D") . $alarm("-PT{$i}H") . "END:VEVENT\n", range(1, 1900)));
		return [
			'an event every second' => ["RRULE:FREQ=SECONDLY\n" . $alarm('PT0S'), ''],
			'many alarms' => [implode('', array_map(fn (int $i) => $alarm("-PT{$i}M"), range(1, 8000))), ''],
			'an alarm that repeats without end' => ["RRULE:FREQ=MINUTELY\n" . $alarm('-PT1M', "REPEAT:999999999\nDURATION:PT1S\n"), ''],
			'alarms of many changed occurrences' => ["RRULE:FREQ=DAILY\n" . $alarm('-PT5M'), $occurrences],
		];
	}

	#[PHPUnit\Framework\Attributes\DataProvider('alarms')]
	public function testAlarms(string $lines, string $occurrences)
	{
		$module = new Belisoful\Prado\Util\Calendar\TCalendarModule();
		$module->setStore($store = new Belisoful\Prado\Util\Calendar\Store\TMemoryCalendarStore());
		$module->setClock($clock = new TestClock(1735722000));
		$store->setClock($clock);
		$id = $module->saveCalendar(new Belisoful\Prado\Util\Calendar\Store\TCalendarInfo())->getID();
		$this->assertSame(1, $module->import($id, "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:u\nDTSTART:20240101T090000Z\n{$lines}END:VEVENT\n{$occurrences}END:VCALENDAR\n")->getAdded());
		$started = self::getCpuTime(0);
		for ($i = 0; $i < 3; $i++) {
			$clock->time += 60;
			$this->assertLessThanOrEqual(20, $module->getReminders()->run());
		}
		$this->assertLessThan(20 * self::getSlowness(), self::getCpuTime(0) - $started);
	}

	/** The seconds of processor time, which do not depend on what else the computer does: of this process with 0, of those it ran with 1. */
	private static function getCpuTime(int $mode): float
	{
		$usage = getrusage($mode);
		return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000000;
	}

	/** How much more time this process may take: measuring coverage makes PHP several times slower. */
	private static function getSlowness(): int
	{
		return function_exists('xdebug_info') && in_array('coverage', xdebug_info('mode'), true) ? 5 : 1;
	}
}
