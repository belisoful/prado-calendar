<?php

use Belisoful\Prado\Util\Calendar\Cron\TCalendarReminderTask;
use Belisoful\Prado\Util\Calendar\Reminder\TReminderEventParameter;
use Belisoful\Prado\Util\Calendar\Store\TCalendarInfo;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Belisoful\Prado\Util\Calendar\Store\TMemoryCalendarStore;
use Belisoful\Prado\Util\Calendar\TCalendarModule;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../../test_tools/TestClock.php');

class TReminderManagerTest extends PHPUnit\Framework\TestCase
{
	private TCalendarModule $module;
	private TMemoryCalendarStore $store;
	private TestClock $clock;
	private int $id;
	/** @var TReminderEventParameter[] */
	private array $params = [];

	protected function setUp(): void
	{
		$this->module = new TCalendarModule();
		$this->module->setStore($this->store = new TMemoryCalendarStore());
		$this->module->setDefaultTimeZone('Europe/Berlin');
		$this->clock = new TestClock(self::at('2027-01-01 00:00'));
		$this->module->setClock($this->clock);
		$this->store->setClock($this->clock);
		$calendar = new TCalendarInfo();
		$calendar->setOwner('ann');
		$this->id = $this->module->saveCalendar($calendar)->getID();
		$this->module->attachEventHandler('onReminderDue', function ($sender, TReminderEventParameter $param): void {
			$this->params[] = $param;
		});
	}

	private static function at(string $time): int
	{
		return (new DateTimeImmutable($time, new DateTimeZone('Europe/Berlin')))->getTimestamp();
	}

	private static function local(int $time, string $format = 'm-d H:i'): string
	{
		return (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone('Europe/Berlin'))->format($format);
	}

	private static function alarm(string $trigger = 'TRIGGER:-PT15M', string $more = "ACTION:DISPLAY\n"): string
	{
		return "BEGIN:VALARM\n{$trigger}\n{$more}END:VALARM\n";
	}

	private function save(string $lines, string $uid = 'a', string $rest = ''): void
	{
		$this->module->import($this->id, "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:{$uid}\n{$lines}END:VEVENT\n{$rest}END:VCALENDAR\n");
	}

	/** @return string[] when reminders came, and the start of their occurrences, such as `01-11 08:45 for 01-11 09:00`. */
	private function runUntil(string $end, int $step = 60): array
	{
		$found = [];
		for ($last = self::at($end); $this->clock->time <= $last; $this->clock->time += $step) {
			$this->params = [];
			$this->module->getReminders()->run();
			foreach ($this->params as $param) {
				$found[] = self::local($this->clock->time) . ' for ' . self::local($param->getOccurrence()->getStartTimestamp());
			}
		}
		return $found;
	}

	public function testOneReminder()
	{
		$this->save("SUMMARY:Review\nLOCATION:Room 1\nDTSTART;TZID=Europe/Berlin:20270111T090000\nDURATION:PT1H\n" . self::alarm('TRIGGER:-PT15M', "ACTION:DISPLAY\nDESCRIPTION: Soon \n"));
		$sent = null;
		$this->module->attachEventHandler('fxNotify', function ($sender, $param) use (&$sent): void {
			$sent = $param->getParameter();
		});
		$this->clock->time = self::at('2027-01-11 08:44');
		$this->assertSame(0, $this->module->getReminders()->run());
		$this->assertSame(self::at('2027-01-11 08:45'), $this->store->getObjectByUid($this->id, 'a')->getNextReminder());
		$this->clock->time += 90;
		$this->assertSame(1, $this->module->getReminders()->run());
		$param = $this->params[0];
		$this->assertSame(['Soon', self::at('2027-01-11 08:45'), ['ann'], $this->id, 'a', $this->id], [$param->getMessage(), $param->getDue(), $param->getRecipients(), $param->getCalendar()->getID(), $param->getObject()->getUid(), $param->getOccurrence()->getCalendarID()]);
		$this->assertSame([
			'type' => 'calendar.reminder', 'recipients' => ['ann'],
			'data' => [
				'title' => 'Review', 'message' => 'Soon', 'location' => 'Room 1', 'start' => self::at('2027-01-11 09:00'), 'end' => self::at('2027-01-11 10:00'),
				'allDay' => false, 'timeZone' => 'Europe/Berlin', 'calendar' => $this->id, 'uid' => 'a',
			],
			'options' => ['DedupeKey' => $param->getDedupeKey()],
		], $sent);
		$this->assertSame(0, $this->module->getReminders()->run());
		$this->clock->time += 3 * 86400;
		$this->assertSame(0, $this->module->getReminders()->run());
		$this->assertSame(TCalendarObject::UNBOUNDED, $this->store->getObjectByUid($this->id, 'a')->getNextReminder());
	}

	public function testAHandlerChoosesRecipients()
	{
		$this->save("DTSTART:20270111T080000Z\n" . self::alarm());
		$sent = [];
		$this->module->attachEventHandler('fxNotify', function ($sender, $param) use (&$sent): void {
			$sent[] = $param->getParameter();
		});
		$recipients = ['bob', 'eve', 'bob'];
		$this->module->attachEventHandler('onReminderDue', function ($sender, $param) use (&$recipients): void {
			$param->setRecipients($recipients);
			$param->setUrl('/event/1');
		});
		$this->clock->time = self::at('2027-01-11 08:45');
		$this->assertSame(1, $this->module->getReminders()->run());
		$this->assertSame(['bob', 'eve'], $sent[0]['recipients']);
		$this->assertSame('/event/1', $sent[0]['options']['Url']);
		$recipients = [];
		$this->save("DTSTART:20270111T090000Z\n" . self::alarm());
		$this->clock->time = self::at('2027-01-11 09:45');
		$this->assertSame(1, $this->module->getReminders()->run());
		$this->assertCount(1, $sent);
	}

	public static function events(): array
	{
		$start = "DTSTART;TZID=Europe/Berlin:20270111T090000\nDURATION:PT1H\n";
		return [
			'every day, once each' => [$start . "RRULE:FREQ=DAILY;COUNT=3\n" . self::alarm(), ['01-11 08:45 for 01-11 09:00', '01-12 08:45 for 01-12 09:00', '01-13 08:45 for 01-13 09:00']],
			'without an excluded day' => [$start . "RRULE:FREQ=DAILY;COUNT=3\nEXDATE;TZID=Europe/Berlin:20270112T090000\n" . self::alarm(), ['01-11 08:45 for 01-11 09:00', '01-13 08:45 for 01-13 09:00']],
			'two alarms' => [$start . self::alarm() . self::alarm('TRIGGER:-P1D'), ['01-10 09:00 for 01-11 09:00', '01-11 08:45 for 01-11 09:00']],
			'two alarms at one time' => [$start . self::alarm() . self::alarm('TRIGGER:-PT900S', "ACTION:AUDIO\n"), ['01-11 08:45 for 01-11 09:00']],
			'at the start' => [$start . self::alarm('TRIGGER:PT0S'), ['01-11 09:00 for 01-11 09:00']],
			'after the end' => [$start . self::alarm('TRIGGER;RELATED=END:PT5M'), ['01-11 10:05 for 01-11 09:00']],
			'before the end' => [$start . self::alarm('TRIGGER;RELATED=END:-PT5M'), ['01-11 09:55 for 01-11 09:00']],
			'again and again' => [$start . self::alarm('TRIGGER:-PT15M', "ACTION:DISPLAY\nREPEAT:2\nDURATION:PT5M\n"), ['01-11 08:45 for 01-11 09:00', '01-11 08:50 for 01-11 09:00', '01-11 08:55 for 01-11 09:00']],
			'repeated without a pause' => [$start . self::alarm('TRIGGER:-PT15M', "ACTION:DISPLAY\nREPEAT:2\n"), ['01-11 08:45 for 01-11 09:00']],
			'at an instant' => [$start . self::alarm('TRIGGER;VALUE=DATE-TIME:20270109T070000Z'), ['01-09 08:00 for 01-11 09:00']],
			'at an instant of a series, once' => [$start . "RRULE:FREQ=DAILY;COUNT=3\n" . self::alarm('TRIGGER;VALUE=DATE-TIME:20270111T120000Z'), ['01-11 13:00 for 01-12 09:00']],
			'at an instant after it is over' => [$start . self::alarm('TRIGGER;VALUE=DATE-TIME:20270112T070000Z'), ['01-12 08:00 for 01-11 09:00']],
			'a whole day' => ["DTSTART;VALUE=DATE:20270111\n" . self::alarm('TRIGGER:-PT6H'), ['01-10 18:00 for 01-11 00:00']],
			'a time without a zone' => ["DTSTART:20270111T090000\n" . self::alarm(), ['01-11 08:45 for 01-11 09:00']],
			'by mail or a program' => [$start . self::alarm('TRIGGER:-PT15M', "ACTION:EMAIL\nATTENDEE:mailto:x@example.com\n") . self::alarm('TRIGGER:-PT15M', "ACTION:PROCEDURE\n") . self::alarm('TRIGGER:-PT15M', "ACTION:NONE\n") . self::alarm('TRIGGER:-PT15M', ''), []],
			'at a place' => [$start . self::alarm('TRIGGER:-PT15M', "ACTION:DISPLAY\nPROXIMITY:ARRIVE\n"), []],
			'acknowledged' => [$start . "RRULE:FREQ=DAILY;COUNT=2\n" . self::alarm('TRIGGER:-PT15M', "ACTION:DISPLAY\nACKNOWLEDGED:20270111T074500Z\n"), ['01-12 08:45 for 01-12 09:00']],
			'cancelled' => [$start . "STATUS:CANCELLED\n" . self::alarm(), []],
			'broken alarms' => [$start . self::alarm('TRIGGER:soon') . self::alarm('X-NO:1') . self::alarm('TRIGGER;VALUE=DATE-TIME:never') . self::alarm(), ['01-11 08:45 for 01-11 09:00']],
			'too far away' => [$start . self::alarm('TRIGGER:-P99999D') . self::alarm('TRIGGER:-PT9999999999S') . self::alarm(), ['01-11 08:45 for 01-11 09:00']],
			'without an alarm' => [$start, []],
		];
	}

	#[DataProvider('events')]
	public function testEvents(string $lines, array $expected)
	{
		$this->save($lines);
		$this->clock->time = self::at('2027-01-08 23:00');
		$this->assertSame($expected, $this->runUntil('2027-01-14 00:00', 300));
	}

	public function testClocksChange()
	{
		$this->save("DTSTART;TZID=Europe/Berlin:20270328T090000\n" . self::alarm('TRIGGER:-P1D') . self::alarm('TRIGGER:-PT24H'));
		$this->clock->time = self::at('2027-03-26 12:00');
		$this->assertSame(['03-27 08:00 for 03-28 09:00', '03-27 09:00 for 03-28 09:00'], $this->runUntil('2027-03-29 00:00', 900));
	}

	public function testChangedOccurrences()
	{
		$change = fn (string $id, string $lines) => "BEGIN:VEVENT\nUID:a\nRECURRENCE-ID:{$id}T080000Z\n{$lines}END:VEVENT\n";
		$this->save(
			"DTSTART:20270111T080000Z\nRRULE:FREQ=DAILY;COUNT=6\n" . self::alarm(),
			'a',
			$change('20270112', "DTSTART:20270112T100000Z\n" . self::alarm()) . $change('20270113', "DTSTART:20270113T080000Z\n")
			. $change('20270114', "DTSTART:20270114T080000Z\n" . self::alarm('TRIGGER:-PT30M')) . $change('20270115', "DTSTART:20270115T080000Z\nSTATUS:CANCELLED\n" . self::alarm())
			. $change('20270116', "DTSTART:20270116T080000Z\n" . self::alarm('TRIGGER;VALUE=DATE-TIME:20270116T060000Z'))
		);
		$this->assertSame(
			['01-11 08:45 for 01-11 09:00', '01-12 10:45 for 01-12 11:00', '01-14 08:30 for 01-14 09:00', '01-16 07:00 for 01-16 09:00'],
			$this->runUntil('2027-01-18 00:00', 900)
		);
	}

	public function testAFarEventIsLeftAloneUntilItComesNear()
	{
		$this->save("DTSTART:20280111T080000Z\n" . self::alarm());
		$this->module->getReminders()->run();
		$next = $this->store->getObjectByUid($this->id, 'a')->getNextReminder();
		$this->assertGreaterThan(self::at('2028-01-08 00:00'), $next);
		$this->assertLessThan(self::at('2028-01-11 08:45'), $next);
		$this->clock->time = $next;
		$this->assertSame(['01-11 08:45 for 01-11 09:00'], $this->runUntil('2028-01-12 00:00', 900));
	}

	public function testChangesDoNotRepeatAReminder()
	{
		$lines = "DTSTART:20270111T080000Z\nDURATION:PT1H\n" . self::alarm();
		$this->save($lines);
		$this->assertSame(['01-11 08:45 for 01-11 09:00'], $this->runUntil('2027-01-11 08:50', 300));
		$this->save("SUMMARY:New\n" . $lines);
		$this->assertSame([], $this->runUntil('2027-01-11 08:59'));
		$this->save("DTSTART:20270111T100000Z\nDURATION:PT1H\n" . self::alarm());
		$this->assertSame(['01-11 10:45 for 01-11 11:00'], $this->runUntil('2027-01-11 12:00'));
	}

	public function testANewEventGivesNoOldReminder()
	{
		$this->clock->time = self::at('2027-01-11 08:50');
		$this->save("DTSTART:20270111T080000Z\nDURATION:PT1H\n" . self::alarm() . self::alarm('TRIGGER:-PT5M'));
		$this->assertSame(['01-11 08:55 for 01-11 09:00'], $this->runUntil('2027-01-11 12:00'));
	}

	public function testCronWasDown()
	{
		$this->save("DTSTART:20270111T080000Z\nDURATION:PT1H\nRRULE:FREQ=DAILY\n" . self::alarm());
		$this->module->getReminders()->run();
		$this->clock->time = self::at('2027-01-14 09:20');
		$this->assertSame(['01-14 09:20 for 01-14 09:00'], $this->runUntil('2027-01-14 09:20'), 'only the last, a little late');
		$this->clock->time = self::at('2027-01-15 09:46');
		$this->assertSame([], $this->runUntil('2027-01-15 10:30'), 'later than MaxDelay');
		$this->module->getReminders()->setMaxDelay('7200');
		$this->clock->time = self::at('2027-01-16 10:10');
		$this->assertSame([], $this->runUntil('2027-01-16 10:15'), 'over');
	}

	public function testAFailedHandlerIsAskedAgain()
	{
		$this->save("DTSTART:20270111T080000Z\nDURATION:PT5H\n" . self::alarm());
		$this->save("DTSTART:20270111T080000Z\n" . self::alarm(), 'b');
		$tries = [];
		$failures = 2;
		$this->module->attachEventHandler('onReminderDue', function ($sender, $param) use (&$tries, &$failures) {
			if ($param->getObject()->getUid() === 'a') {
				$tries[] = [self::local($this->clock->time), $param->getDedupeKey()];
				if (count($tries) <= $failures) {
					throw new RuntimeException('no');
				}
			}
		});
		$found = $this->runUntil('2027-01-11 12:00');
		$this->assertSame(['01-11 08:45', '01-11 08:50', '01-11 08:55'], array_column($tries, 0));
		$this->assertCount(1, array_unique(array_column($tries, 1)));
		$this->assertCount(4, $found);
		$tries = [];
		$failures = 999;
		$this->save("DTSTART:20270111T140000Z\n" . self::alarm());
		$this->runUntil('2027-01-11 23:00');
		$this->assertSame('01-11 15:45', end($tries)[0]);
		$this->assertSame([], $this->store->findReminders(PHP_INT_MAX, 9));
	}

	public function testAnEventThatChangesBeforeTheReminderIsHandled()
	{
		$this->save("DTSTART:20270111T080000Z\n" . self::alarm());
		$this->module->attachEventHandler('onReminderDue', function () {
			throw new RuntimeException('no');
		});
		$this->clock->time = self::at('2027-01-11 08:45');
		$this->assertSame(0, $this->module->getReminders()->run());
		$this->assertCount(1, $this->store->findReminders(PHP_INT_MAX, 9));
		$this->save("DTSTART:20270112T080000Z\n" . self::alarm());
		$this->clock->time += 300;
		$this->params = [];
		$this->module->getReminders()->run();
		$this->assertSame([], $this->params);
		$this->assertSame([], $this->store->findReminders(PHP_INT_MAX, 9));
	}

	public function testRemindersAreTurnedOffBeforeTheNextTry()
	{
		$this->save("DTSTART:20270111T080000Z\nDURATION:PT1H\n" . self::alarm());
		$this->module->attachEventHandler('onReminderDue', function () {
			throw new RuntimeException('no');
		});
		$this->clock->time = self::at('2027-01-11 08:45');
		$this->module->getReminders()->run();
		$info = $this->module->getCalendar($this->id);
		$info->setReminders(false);
		$this->module->saveCalendar($info);
		$this->clock->time += 300;
		$this->module->getReminders()->run();
		$this->assertCount(1, $this->params);
		$this->assertSame([], $this->store->findReminders(PHP_INT_MAX, 9));
	}

	public function testACalendarWithoutReminders()
	{
		$this->save("DTSTART:20270111T080000Z\nRRULE:FREQ=DAILY;COUNT=5\n" . self::alarm());
		$info = $this->module->getCalendar($this->id);
		$info->setReminders('false');
		$info = $this->module->saveCalendar($info);
		$this->assertSame([], $this->runUntil('2027-01-12 12:00', 900));
		$info->setReminders(true);
		$this->module->saveCalendar($info);
		$this->assertSame(['01-13 08:45 for 01-13 09:00'], $this->runUntil('2027-01-13 12:00', 900));
	}

	public function testTheZoneOfTheCalendar()
	{
		$info = $this->module->getCalendar($this->id);
		$info->setTimeZone('Asia/Tokyo');
		$this->module->saveCalendar($info);
		$this->save("DTSTART;VALUE=DATE:20270111\n" . self::alarm('TRIGGER:PT9H'));
		$this->assertSame(['01-11 01:00 for 01-10 16:00'], $this->runUntil('2027-01-12 00:00', 900));
	}

	public function testManyAtOnceAreLimited()
	{
		$this->save("DTSTART:20270101T000000Z\nDURATION:PT1M\nRRULE:FREQ=MINUTELY\n" . self::alarm('TRIGGER:PT0S'));
		$this->module->getReminders()->run();
		$this->params = [];
		$this->clock->time += 2 * 3600;
		$this->assertSame(1, $this->module->getReminders()->run(), 'the others are over');
		$this->save("DTSTART:20270101T000000Z\nDURATION:PT5H\nRRULE:FREQ=MINUTELY\n" . self::alarm('TRIGGER:PT0S'), 'b');
		$this->clock->time += 3600;
		$this->params = [];
		$this->module->getReminders()->run();
		$b = array_filter($this->params, fn ($param) => $param->getObject()->getUid() === 'b');
		$this->assertCount(20, $b);
		$this->assertSame($this->clock->time, max(array_map(fn ($param) => $param->getDue(), $b)));
	}

	public function testManyEvents()
	{
		$this->module->getReminders()->setMaxObjects('100');
		$events = implode('', array_map(fn (int $i) => "BEGIN:VEVENT\nUID:e{$i}\nDTSTART:20270111T080000Z\n" . self::alarm() . "END:VEVENT\n", range(1, 250)));
		$this->module->import($this->id, "BEGIN:VCALENDAR\n{$events}END:VCALENDAR\n");
		$this->module->getReminders()->run();
		$this->assertCount(150, $this->store->findObjectsToRemind($this->clock->time, 999));
		$this->module->getReminders()->run();
		$this->module->getReminders()->run();
		$this->module->getReminders()->setMaxObjects(1000);
		$this->clock->time = self::at('2027-01-11 08:45');
		$this->assertSame(250, $this->module->getReminders()->run());
	}

	public function testAnEventNobodyCanRead()
	{
		$this->store->putObject(new TCalendarObject($this->id, 'x.ics', 'x', 'VEVENT', 'BEGIN:VALARM'));
		$this->save("DTSTART:20270111T080000Z\n" . self::alarm());
		$this->assertSame(['01-11 08:45 for 01-11 09:00'], $this->runUntil('2027-01-11 09:00', 900));
		$this->assertSame(TCalendarObject::UNBOUNDED, $this->store->getObjectByUid($this->id, 'x')->getNextReminder());
	}

	public function testSettings()
	{
		$this->module->getReminders()->setSubProperties(['MaxDelay' => '60', 'MaxObjects' => '5']);
		$this->assertSame([60, 5], [$this->module->getReminders()->getMaxDelay(), $this->module->getReminders()->getMaxObjects()]);
		foreach (['setMaxDelay' => 59, 'setMaxObjects' => 0] as $method => $value) {
			try {
				$this->module->getReminders()->$method($value);
				$this->fail();
			} catch (Prado\Exceptions\TConfigurationException $e) {
				$this->assertStringContainsString("{$value}", $e->getMessage());
			}
		}
	}

	public function testTask()
	{
		$this->save("DTSTART:20270111T080000Z\n" . self::alarm());
		$this->clock->time = self::at('2027-01-11 08:45');
		$task = new TCalendarReminderTask();
		$task->setCalendarModule($this->module);
		$task->execute(null);
		$this->assertCount(1, $this->params);
		$infos = $this->module->fxGetCronTaskInfos(null, null);
		$this->assertSame([TCalendarReminderTask::class, Belisoful\Prado\Util\Calendar\Cron\TCalendarReplyTask::class], array_map(fn ($info) => $info->getTask(), $infos));
		$this->assertSame([], (new TCalendarModule())->fxGetCronTaskInfos(null, null));
	}
}
