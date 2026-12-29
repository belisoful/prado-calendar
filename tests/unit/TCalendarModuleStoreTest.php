<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\Store\ICalendarStore;
use Belisoful\Prado\Util\Calendar\Store\TCalendarInfo;
use Belisoful\Prado\Util\Calendar\Store\TMemoryCalendarStore;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TCalendarFeedToken;
use Belisoful\Prado\Util\Calendar\TCalendarImporter;
use Belisoful\Prado\Util\Calendar\TCalendarModule;
use Belisoful\Prado\Util\Calendar\TCalendarShellAction;
use Prado\Exceptions\TConfigurationException;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TInvalidOperationException;
use Prado\Util\TBehavior;
use Prado\Util\TCallChain;
use Prado\Web\THttpRequest;

/** Allows what a test says, and keeps what was asked. */
class StoreTestPermissions extends TBehavior
{
	public array $allowed = [];
	public array $asked = [];

	private function check(string $permission, ?TCalendarInfo $calendar, array $extra): bool
	{
		$this->asked[] = [$permission, $calendar?->getID(), $extra['extra']['username']];
		return !in_array($permission . ':' . $extra['extra']['username'], $this->allowed, true);
	}

	public function dyCalendarRead($refused, $calendar, $extra, TCallChain $chain)
	{
		return $this->check('read', $calendar, $extra);
	}

	public function dyCalendarWrite($refused, $calendar, $extra, TCallChain $chain)
	{
		return $this->check('write', $calendar, $extra);
	}

	public function dyCalendarManage($refused, $calendar, $extra, TCallChain $chain)
	{
		return $this->check('manage', $calendar, $extra);
	}
}

class StoreTestRequest extends THttpRequest
{
	public function __construct(private mixed $token)
	{
	}

	public function itemAt($key): mixed
	{
		return $key === 'token' ? $this->token : null;
	}
}

class TCalendarModuleStoreTest extends PHPUnit\Framework\TestCase
{
	private TCalendarModule $module;
	private TMemoryCalendarStore $store;
	private int $id;

	/** @var string[] */
	private array $events = [];

	protected function setUp(): void
	{
		$this->store = new TMemoryCalendarStore();
		$this->module = new TCalendarModule();
		$this->module->setStore($this->store);
		$this->module->setDefaultTimeZone('Europe/Berlin');
		$this->id = $this->addCalendar('ann', 'Work');
		foreach (['onObjectSaving', 'onObjectSaved', 'onObjectDeleted'] as $name) {
			$this->module->attachEventHandler($name, function ($sender, $param) use ($name) {
				$this->events[] = substr($name, 8) . ':' . $param->getObject()->getUid() . ($param->getPrevious() === null ? '' : ':again');
			});
		}
	}

	private function addCalendar(string $owner, string $name, string $zone = ''): int
	{
		$calendar = new TCalendarInfo();
		$calendar->setOwner($owner);
		$calendar->setName($name);
		$calendar->setTimeZone($zone);
		return $this->module->saveCalendar($calendar)->getID();
	}

	private static function event(string $uid = 'a', string $start = '20270111T090000', ?string $rule = null): TCalendarEvent
	{
		$event = new TCalendarEvent();
		$event->setUid($uid);
		$event->setSummary('Review');
		$event->setStart(new DateTimeImmutable($start, new DateTimeZone('Europe/Berlin')));
		$event->setDuration('PT1H');
		$event->setRecurrenceRule($rule);
		return $event;
	}

	private static function file(string ...$events): string
	{
		return "BEGIN:VCALENDAR\nVERSION:2.0\nMETHOD:PUBLISH\nX-WR-CALNAME:Theirs\n" . implode('', array_map(fn ($event) => "BEGIN:VEVENT\n{$event}\nEND:VEVENT\n", $events)) . "END:VCALENDAR\n";
	}

	private static function zone(string $id, string $offset): string
	{
		return "BEGIN:VTIMEZONE\nTZID:{$id}\nBEGIN:STANDARD\nDTSTART:19700101T000000\nTZOFFSETFROM:{$offset}\nTZOFFSETTO:{$offset}\nEND:STANDARD\nEND:VTIMEZONE\n";
	}

	private function assertRefused(string $code, callable $work): void
	{
		try {
			$work();
		} catch (TException $e) {
			$this->assertSame($code, $e->getErrorCode());
			return;
		}
		$this->fail("{$code} was not thrown");
	}

	private static function day(string $day): int
	{
		return (new DateTimeImmutable($day, new DateTimeZone('Europe/Berlin')))->getTimestamp();
	}

	private function starts(string $from, string $to, array $ids = [], ?string $zone = null): array
	{
		$rows = $this->module->getOccurrences($ids ?: [$this->id], self::day($from), self::day($to), $zone)->toRows('Europe/Berlin');
		return array_map(fn (array $row) => $row['start']->format('Y-m-d H:i'), $rows);
	}

	public function testSaveAndFind()
	{
		$saved = $this->module->saveEvent($this->id, self::event('a', '20260105T090000', 'FREQ=WEEKLY'));
		$other = $this->addCalendar('bob', 'Home');
		$this->module->saveEvent($other, self::event('a', '20270112T120000'));
		$this->assertSame(['2027-01-11 09:00', '2027-01-18 09:00'], $this->starts('2027-01-10', '2027-01-20'));
		$rows = $this->module->getOccurrences([$this->id, $other], self::day('2027-01-10'), self::day('2027-01-14'))->toRows('Europe/Berlin');
		$this->assertSame([$this->id, $other], array_column($rows, 'calendar_id'));
		$this->assertSame(["{$this->id}/a/20270111T090000", "{$other}/a"], array_column($rows, 'id'));
		$busy = $this->module->getFreeBusy([$this->id, $other], self::day('2027-01-10'), self::day('2027-01-14'));
		$this->assertCount(2, $busy);
		$this->assertSame(['Saving:a', 'Saved:a', 'Saving:a', 'Saved:a'], $this->events);
		$this->assertStringContainsString('BEGIN:VTIMEZONE', $saved->getData());
	}

	public function testChangeAnEvent()
	{
		$this->module->saveEvent($this->id, self::event(rule: 'FREQ=DAILY;COUNT=3'));
		$object = $this->module->getObject($this->id, 'a');
		$event = $object->getEvent();
		$this->events = [];
		$this->assertSame($object->getETag(), $this->module->saveEvent($this->id, $event, $object->getETag())->getETag(), 'nothing changed');
		$this->assertSame([], $this->events);

		$event->createOverride(new DateTimeImmutable('2027-01-12 09:00', new DateTimeZone('Europe/Berlin')))->setStart(new DateTimeImmutable('2027-01-12 15:00', new DateTimeZone('Europe/Berlin')));
		$event->getComponent()->setProperty(new TICalProperty('DTSTAMP', '20200101T000000Z'));
		$changed = $this->module->saveEvent($this->id, $event, $object->getETag());
		$this->assertSame(['Saving:a:again', 'Saved:a:again'], $this->events);
		$this->assertGreaterThan(1700000000, $changed->getDtStamp());
		$this->assertSame(['2027-01-11 09:00', '2027-01-12 15:00', '2027-01-13 09:00'], $this->starts('2027-01-01', '2027-02-01'));
		$this->assertRefused('calendar_object_changed', fn () => $this->module->saveEvent($this->id, self::event(start: '20270113T090000'), $object->getETag()));
		$this->assertRefused('calendar_object_changed', fn () => $this->module->saveEvent($this->id, self::event(start: '20270113T090000'), ICalendarStore::IF_NONE));

		$this->assertRefused('calendar_object_changed', fn () => $this->module->deleteObject($this->id, 'a', 'x'));
		$this->events = [];
		$this->assertTrue($this->module->deleteObject($this->id, 'a'));
		$this->assertFalse($this->module->deleteObject($this->id, 'a'));
		$this->assertSame(['Deleted:a'], $this->events);
		$this->assertNull($this->module->getObject($this->id, 'a'));
	}

	public function testAHandlerRefuses()
	{
		$this->module->attachEventHandler('onObjectSaving', function ($sender, $param) {
			if ($param->getObject()->getUid() === 'bad') {
				$param->setIsValid(false);
				$param->setReason('Not today.');
			}
		});
		try {
			$this->module->saveEvent($this->id, self::event('bad'));
			$this->fail();
		} catch (TInvalidOperationException $e) {
			$this->assertStringContainsString('Not today.', $e->getMessage());
		}
		$this->events = [];
		$result = $this->module->import($this->id, self::file("UID:good\nDTSTART:20270111T090000Z", "UID:bad\nDTSTART:20270111T090000Z"));
		$this->assertSame([1, 1], [$result->getAdded(), $result->getRefused()]);
		$this->assertSame('bad', $result->getRefusals()[0][0]);
		$this->assertStringContainsString('Not today.', $result->getRefusals()[0][1]);
		$this->assertSame(['Saving:good', 'Saving:bad', 'Saved:good'], $this->events);
	}

	public function testImport()
	{
		$file = self::file(
			"UID:one\nDTSTAMP:20270101T000000Z\nDTSTART:20270111T090000Z\nSUMMARY:One",
			"DTSTART:20270112T090000Z\nSUMMARY:No UID",
			"UID:broken\nDTSTART:20270111T090000Z" . str_repeat("\nRDATE:" . implode(',', array_fill(0, 100, '20270111T090000Z')), 101)
		);
		$result = $this->module->import($this->id, $file);
		$this->assertSame([2, 0, 0, 1], [$result->getAdded(), $result->getChanged(), $result->getUnchanged(), $result->getRefused()]);
		$this->assertSame([], $result->getProblems());
		$this->assertSame(0, $result->getProblemCount());
		$data = $this->module->getObject($this->id, 'one')->getData();
		$this->assertStringNotContainsString('METHOD', $data);
		$this->assertStringNotContainsString('Theirs', $data);

		$again = $this->module->import($this->id, str_replace(['DTSTAMP:2027', 'SUMMARY:No UID'], ['DTSTAMP:2028', "DTSTAMP:20280101T000000Z\nSUMMARY:No UID"], $file));
		$this->assertSame([0, 0], [$again->getAdded(), $again->getChanged()], 'only the DTSTAMP differs');
		$third = $this->module->import($this->id, str_replace('SUMMARY:One', 'SUMMARY:Two', $file));
		$this->assertSame([0, 1, 1], [$third->getAdded(), $third->getChanged(), $third->getUnchanged()]);
		$this->assertRefused('calendar_input_none', fn () => $this->module->import($this->id, 'hello'));
		$this->assertRefused('calendar_unknown', fn () => (new TCalendarImporter($this->store))->import(999, $file));
	}

	public function testImportKeepsBadTextReadable()
	{
		$result = $this->module->import($this->id, self::file("UID:x\nDTSTART:20270111T090000Z\nSUMMARY:Caf\xe9"));
		$this->assertSame(1, $result->getAdded());
		$this->assertSame(1, $result->getProblemCount());
		$this->assertTrue(mb_check_encoding($this->module->getObject($this->id, 'x')->getData(), 'UTF-8'));
	}

	public function testAnImportInManyTransactions()
	{
		$events = array_map(fn (int $i) => "UID:e{$i}\nDTSTART:20270111T090000Z", range(1, 250));
		$this->assertSame(250, $this->module->import($this->id, self::file(...$events))->getAdded());
		$this->assertSame(250, $this->module->import($this->id, self::file(...$events))->getUnchanged());
		$this->assertCount(500, $this->events);
	}

	public function testAnImportedZoneSurvivesAChange()
	{
		$file = str_replace("BEGIN:VEVENT", self::zone('Home', '+0500') . 'BEGIN:VEVENT', self::file("UID:z\nDTSTART;TZID=Home:20270111T090000"));
		$this->module->import($this->id, $file);
		$event = $this->module->getObject($this->id, 'z')->getEvent();
		$event->setSummary('Changed');
		$this->module->saveEvent($this->id, $event);
		$this->assertSame(['2027-01-11 05:00'], $this->starts('2027-01-11', '2027-01-12'));
	}

	public function testExport()
	{
		$this->module->saveEvent($this->id, self::event('a'));
		$this->module->saveEvent($this->id, self::event('b'));
		foreach (['c' => '+0500', 'd' => '+0600', 'e' => '+0500'] as $uid => $offset) {
			$this->module->import($this->id, str_replace('BEGIN:VEVENT', self::zone('Home', $offset) . 'BEGIN:VEVENT', self::file("UID:{$uid}\nDTSTART;TZID=Home:20270111T090000\nBEGIN:VALARM\nTRIGGER:-PT5M\nEND:VALARM")));
		}
		$calendar = $this->module->export($this->id);
		$this->assertSame('Work', $calendar->getText('NAME'));
		$zones = array_map(fn ($zone) => $zone->getText('TZID'), $calendar->getComponents('VTIMEZONE'));
		sort($zones);
		$this->assertSame(['Europe/Berlin', 'Home', 'Home-2'], $zones);
		$used = [];
		foreach ($calendar->getComponents('VEVENT') as $event) {
			$used[$event->getText('UID')] = $event->getProperty('DTSTART')->getParameter('TZID') . count($event->getComponents());
		}
		$this->assertSame(['a' => 'Europe/Berlin0', 'b' => 'Europe/Berlin0', 'c' => 'Home1', 'd' => 'Home-21', 'e' => 'Home1'], $used);

		// What was exported means the same elsewhere.
		$copy = $this->addCalendar('ann', 'Copy');
		$this->assertSame(5, $this->module->import($copy, (new TICalWriter())->write($calendar))->getAdded());
		$this->assertSame($this->starts('2027-01-01', '2027-02-01'), $this->starts('2027-01-01', '2027-02-01', [$copy]));
	}

	public function testZonesOfWholeDays()
	{
		$tokyo = $this->addCalendar('ann', 'Trip', 'Asia/Tokyo');
		$event = new TCalendarEvent();
		$event->setDays('2027-01-11');
		$this->module->saveEvent($tokyo, $event);
		$start = fn (?string $zone) => $this->module->getOccurrences([$tokyo], self::day('2027-01-01'), self::day('2027-02-01'), $zone)->toArray()[0]->getStartTimestamp();
		$this->assertSame(gmmktime(15, 0, 0, 1, 10, 2027), $start(null));
		$this->assertSame(gmmktime(23, 0, 0, 1, 10, 2027), $start('Europe/Berlin'));
		$this->assertSame(gmmktime(10, 0, 0, 1, 11, 2027), $start('Pacific/Honolulu'));
	}

	public function testLimitsAreReported()
	{
		foreach (['a', 'b', 'c'] as $uid) {
			$this->module->saveEvent($this->id, self::event($uid));
		}
		$window = [[$this->id], self::day('2027-01-11'), self::day('2027-01-12')];
		$this->assertFalse($this->module->getOccurrences(...$window)->getIsTruncated());
		$this->module->setMaxObjects('2');
		$list = $this->module->getOccurrences(...$window);
		$this->assertCount(2, $list);
		$this->assertTrue($list->getIsTruncated());
		$busy = $this->module->getFreeBusy(...$window);
		$this->assertSame([$window[1], $window[2]], [$busy[0]->getStart(), $busy[count($busy) - 1]->getEnd()], 'nobody is reported free without being so');
		$this->module->setMaxObjects(3);
		$this->module->setSubProperty('RecurrenceLimits.MaxTotalOccurrences', '1');
		$this->assertTrue($this->module->getOccurrences(...$window)->getIsTruncated());
		$this->module->setSubProperty('ImportLimits.MaxInputSize', '10');
		$this->assertRefused('calendar_input_too_large', fn () => $this->module->import($this->id, self::file('UID:x')));
		$this->assertRefused('calendar_module_maxobjects_invalid', fn () => $this->module->setMaxObjects(0));
	}

	public function testPermissions()
	{
		$this->module->saveEvent($this->id, self::event());
		$token = $this->module->createFeedToken($this->id);
		$permissions = new StoreTestPermissions();
		$this->module->attachBehavior('permissions', $permissions);
		$id = $this->id;
		$calls = [
			'read' => [
				fn () => $this->module->getCalendar($id),
				fn () => $this->module->getCalendars('ann'),
				fn () => $this->module->getObject($id, 'a'),
				fn () => $this->module->getOccurrences([$id], 0, 86400),
				fn () => $this->module->getOccurrences([$id], 0, 86400, 'UTC'),
				fn () => $this->module->getFreeBusy([$id], 0, 86400),
				fn () => $this->module->export($id),
			],
			'write' => [
				fn () => $this->module->saveEvent($id, self::event()),
				fn () => $this->module->import($id, self::file('UID:x')),
				fn () => $this->module->deleteObject($id, 'a'),
			],
			'manage' => [
				fn () => $this->module->createFeedToken($id),
				fn () => $this->module->getFeedTokens($id),
				fn () => $this->module->revokeFeedToken($id, $token->getID()),
				fn () => $this->module->saveCalendar($this->store->getCalendar($id)),
				fn () => $this->module->deleteCalendar($id),
			],
		];
		foreach ($calls as $permission => $list) {
			// All permissions but the one needed, and the one needed for another owner.
			$permissions->allowed = array_diff(['read:ann', 'write:ann', 'manage:ann', $permission . ':bob'], [$permission . ':ann']);
			foreach ($list as $call) {
				$this->assertRefused('calendar_permission_denied', $call);
			}
		}
		$this->assertNotNull($this->module->getCalendarData(new StoreTestRequest($token->getSecret())), 'a link needs no user');

		// Nobody gives a calendar to someone else, or takes one.
		$permissions->allowed = ['manage:ann'];
		$given = $this->store->getCalendar($id);
		$given->setOwner('bob');
		$this->assertRefused('calendar_permission_denied', fn () => $this->module->saveCalendar($given));
		$permissions->allowed = ['manage:bob'];
		$this->assertRefused('calendar_permission_denied', fn () => $this->module->saveCalendar($given));

		foreach ($calls as $permission => $list) {
			$permissions->allowed = [$permission . ':ann'];
			foreach ($list as $call) {
				$call();
			}
		}
		$this->assertNull($this->store->getCalendar($id));
	}

	public function testOwnersMustBeSignedIn()
	{
		$user = fn (string $name, bool $guest) => new class ($name, $guest) extends \Prado\Security\TUser {
			public function __construct(private string $name, private bool $guest)
			{
			}

			public function getName()
			{
				return $this->name;
			}

			public function getIsGuest()
			{
				return $this->guest;
			}

			public function getRoles()
			{
				return [];
			}

			public function isInRole($role)
			{
				return false;
			}
		};
		$rules = [];
		foreach ($this->module->getPermissions(null) as $permission) {
			$rules[$permission->getName()] = $permission->getRules();
		}
		$this->assertSame(['calendar_read', 'calendar_write', 'calendar_manage', 'calendar_shell'], array_keys($rules));
		$this->assertSame([], $rules['calendar_shell']);
		foreach (['calendar_read', 'calendar_write', 'calendar_manage'] as $name) {
			$allowed = fn (string $user_, bool $guest, string $owner) => $rules[$name][0]->isUserAllowed($user($user_, $guest), 'get', '', ['username' => $owner]);
			$this->assertSame(1, $allowed('ann', false, 'ann'));
			$this->assertSame(0, $allowed('bob', false, 'ann'));
			$this->assertSame(0, $allowed('Guest', true, 'Guest'), 'all visitors share this name');
		}
	}

	public function testFeedLinks()
	{
		$event = self::event();
		$event->setDescription('Secret plans');
		$this->module->saveEvent($this->id, $event);
		$this->store->putObject(\Belisoful\Prado\Util\Calendar\Store\TCalendarObject::fromText($this->id, '', "BEGIN:VCALENDAR\r\nBEGIN:VTODO\r\nUID:t\r\nSUMMARY:Secret task\r\nEND:VTODO\r\nEND:VCALENDAR\r\n"));
		$full = $this->module->createFeedToken($this->id, TCalendarFeedToken::DETAIL_FULL, 'Phone');
		$busy = $this->module->createFeedToken($this->id, TCalendarFeedToken::DETAIL_BUSY);
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $full->getSecret());
		$this->assertNotSame($full->getSecret(), $busy->getSecret());
		$read = fn (mixed $secret) => $this->module->getCalendarData(new StoreTestRequest($secret));
		$this->module->setBusyText('Belegt');

		$text = (new TICalWriter())->write($read($full->getSecret()));
		$this->assertStringContainsString('Secret plans', $text);
		$this->assertStringContainsString('Secret task', $text);
		$text = (new TICalWriter())->write($read($busy->getSecret()));
		foreach (['Secret', 'Work', 'Review', 'VTODO'] as $hidden) {
			$this->assertStringNotContainsString($hidden, $text);
		}
		$this->assertStringContainsString('SUMMARY:Belegt', $text);
		$this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20270111T090000', $text);

		$tokens = $this->module->getFeedTokens($this->id);
		$this->assertSame('Phone', $tokens[0]->getLabel());
		$this->assertNull($tokens[0]->getSecret());
		$this->assertNotNull($tokens[0]->getLastUsed());
		foreach ([null, '', ['x'], 'x', $full->getHash(), str_repeat('A', 43), $full->getSecret() . "\n"] as $wrong) {
			$this->assertNull($read($wrong));
		}
		$other = $this->addCalendar('bob', 'Other');
		$this->assertFalse($this->module->revokeFeedToken($other, $full->getID()));
		$this->assertTrue($this->module->revokeFeedToken($this->id, $full->getID()));
		$this->assertFalse($this->module->revokeFeedToken($this->id, $full->getID()));
		$this->assertNull($read($full->getSecret()));
		$this->assertNotNull($read($busy->getSecret()));
		$this->module->deleteCalendar($this->id);
		$this->assertNull($read($busy->getSecret()));
		$this->assertRefused('calendar_token_detail_invalid', fn () => $this->module->createFeedToken($other, 'some'));
		$this->assertRefused('calendar_token_label_invalid', fn () => $this->module->createFeedToken($other, 'full', "\xff"));
	}

	public function testUnknownCalendarsAndStores()
	{
		$this->assertNull($this->module->getCalendar(999));
		$this->assertRefused('calendar_unknown', fn () => $this->module->getOccurrences([999], 0, 1));
		$this->assertRefused('calendar_unknown', fn () => $this->module->deleteCalendar(999));
		$this->assertRefused('calendar_module_store_required', fn () => (new TCalendarModule())->getStore());
		$this->assertRefused('calendar_timezone_unknown', fn () => $this->module->getOccurrences([$this->id], 0, 1, 'Mars/Olympus'));
	}

	public function testShellAction()
	{
		$writer = new class () extends \Prado\Shell\TShellWriter {
			public string $text = '';

			public function __construct()
			{
			}

			public function writeLine($str = '', $attr = null)
			{
				$this->text .= $str . "\n";
			}

			public function writeError($text)
			{
				$this->text .= 'error: ' . $text . "\n";
			}
		};
		$action = new TCalendarShellAction();
		$action->setCalendarModule($this->module);
		$action->setWriter($writer);
		$this->assertTrue($action->actionReindex(['calendar/reindex']));
		$this->assertTrue($action->actionReindex(['calendar/reindex', (string) $this->id]));
		$this->assertTrue($action->actionReindex(['calendar/reindex', 'x']));
		$this->assertStringContainsString('0 objects changed', $writer->text);
		$this->assertStringContainsString(timezone_version_get(), $writer->text);
		$this->assertStringContainsString("error: 'x'", $writer->text);
	}
}
