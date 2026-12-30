<?php

use Belisoful\Prado\Util\Calendar\Invite\TInvitation;
use Belisoful\Prado\Util\Calendar\Reminder\TReminder;
use Belisoful\Prado\Util\Calendar\Store\ICalendarStore;
use Belisoful\Prado\Util\Calendar\Store\TCalendarInfo;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Belisoful\Prado\Util\Calendar\TCalendarFeedToken;
use Prado\Exceptions\TInvalidOperationException;

/** What every store must do. Each store has a subclass that makes it. */
abstract class CalendarStoreTestCase extends PHPUnit\Framework\TestCase
{
	protected const NOW = 1800000000;

	protected ICalendarStore $store;

	abstract protected function createStore(): ICalendarStore;

	protected function setUp(): void
	{
		$this->store = $this->createStore();
		$this->setTime(self::NOW);
	}

	protected function setTime(int $time): void
	{
		$this->store->setClock(new class ($time) implements \Prado\Util\Clock\IClock {
			public function __construct(private int $time)
			{
			}

			public function now(): \DateTimeImmutable
			{
				return new \DateTimeImmutable('@' . $this->time);
			}

			public function time(): int
			{
				return $this->time;
			}

			public function microtime(): float
			{
				return $this->time;
			}

			public function timezone(): \DateTimeZone
			{
				return new \DateTimeZone('UTC');
			}

			public function sleep(float|int $seconds): void
			{
			}
		});
	}

	protected function addCalendar(string $owner = 'ann', string $name = 'Work'): TCalendarInfo
	{
		$calendar = new TCalendarInfo();
		$calendar->setOwner($owner);
		$calendar->setName($name);
		return $this->store->saveCalendar($calendar);
	}

	protected static function text(string $uid, string $lines = "DTSTART:20270111T090000Z\r\nDTEND:20270111T100000Z\r\n", string $component = 'VEVENT'): string
	{
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:{$component}\r\nUID:{$uid}\r\n{$lines}END:{$component}\r\nEND:VCALENDAR\r\n";
	}

	protected function add(int $calendarId, string $uid, string $lines = "DTSTART:20270111T090000Z\r\nDTEND:20270111T100000Z\r\n"): TCalendarObject
	{
		return $this->store->putObject(TCalendarObject::fromText($calendarId, '', self::text($uid, $lines)));
	}

	protected function assertRefused(string $code, callable $work): void
	{
		try {
			$work();
		} catch (TInvalidOperationException $e) {
			$this->assertSame($code, $e->getErrorCode());
			return;
		}
		$this->fail("{$code} was not thrown");
	}

	protected static function names(iterable $objects): array
	{
		$uids = [];
		foreach ($objects as $object) {
			$uids[] = $object->getUid();
		}
		return $uids;
	}

	public function testCalendars()
	{
		$calendar = new TCalendarInfo();
		$calendar->setOwner('ann');
		$calendar->setName('Küche 🍳 Work\'s');
		$calendar->setDescription("Two\nlines");
		$calendar->setColor('#3366cc');
		$calendar->setTimeZone('europe/berlin');
		$saved = $this->store->saveCalendar($calendar);
		$this->assertNull($calendar->getID());
		$this->assertNotNull($saved->getID());
		$read = $this->store->getCalendar($saved->getID());
		$this->assertEquals($saved, $read);
		$this->assertSame(
			['ann', 'Küche 🍳 Work\'s', "Two\nlines", '#3366cc', 'Europe/Berlin', self::NOW, self::NOW],
			[$read->getOwner(), $read->getName(), $read->getDescription(), $read->getColor(), $read->getTimeZone(), $read->getCreated(), $read->getUpdated()]
		);

		$this->setTime(self::NOW + 5);
		$read->setName('Home');
		$changed = $this->store->saveCalendar($read);
		$this->assertSame(['Home', self::NOW, self::NOW + 5], [$changed->getName(), $changed->getCreated(), $changed->getUpdated()]);
		$this->assertGreaterThan($saved->getChangeNumber(), $changed->getChangeNumber());

		$this->addCalendar('Ann');
		$this->addCalendar('ann', 'Second');
		$this->assertSame(['Home', 'Second'], array_map(fn ($c) => $c->getName(), $this->store->getCalendars('ann')));
		$this->assertSame([], $this->store->getCalendars(''));
		$this->assertNull($this->store->getCalendar(999999));
		$this->assertRefused('calendar_unknown', fn () => $this->store->saveCalendar(new TCalendarInfo(999999)));
	}

	public function testObjects()
	{
		$id = $this->addCalendar()->getID();
		$data = self::text('a@example.com', "DTSTAMP:20270101T000000Z\r\nSEQUENCE:3\r\nDTSTART:20270111T090000Z\r\nDTEND:20270111T100000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\nSUMMARY:Caf\u{e9} 🎉 'q' \\\\ \"d\"\r\nX-OWN;X-P=1:kept  \r\n");
		$object = $this->store->putObject(TCalendarObject::fromText($id, 'Own Name.ics', $data));
		foreach ([$object, $this->store->getObject($id, 'Own Name.ics'), $this->store->getObjectByUid($id, 'a@example.com')] as $read) {
			$this->assertSame($data, $read->getData());
			$this->assertSame(hash('sha256', $data), $read->getETag());
			$this->assertSame(
				[$id, 'Own Name.ics', 'a@example.com', 'VEVENT', gmmktime(9, 0, 0, 1, 11, 2027), gmmktime(10, 0, 0, 1, 13, 2027), true, "Caf\u{e9} 🎉 'q' \\ \"d\"", 3, gmmktime(0, 0, 0, 1, 1, 2027), self::NOW, self::NOW],
				[$read->getCalendarID(), $read->getName(), $read->getUid(), $read->getComponentName(), $read->getFirstStart(), $read->getLastEnd(), $read->getIsRecurring(), $read->getSummary(), $read->getSequence(), $read->getDtStamp(), $read->getCreated(), $read->getUpdated()]
			);
			$this->assertSame($object->getID(), $read->getID());
		}
		$this->assertNull($this->store->getObject($id, 'own name.ics'), 'names differ by case');
		$this->assertNull($this->store->getObject($id + 1000, 'Own Name.ics'));
		$this->assertNull($this->store->getObjectByUid($id, 'A@example.com'));
	}

	public function testReplacingRaisesTheChangeNumberOnlyForAChange()
	{
		$id = $this->addCalendar()->getID();
		$first = $this->add($id, 'a');
		$number = $this->store->getCalendar($id)->getChangeNumber();
		$this->setTime(self::NOW + 9);
		$this->assertSame($first->getUpdated(), $this->add($id, 'a')->getUpdated());
		$this->assertSame($number, $this->store->getCalendar($id)->getChangeNumber());
		$second = $this->add($id, 'a', "DTSTART;VALUE=DATE:20270301\r\n");
		$this->assertSame([$first->getID(), self::NOW, self::NOW + 9], [$second->getID(), $second->getCreated(), $second->getUpdated()]);
		$this->assertSame($number + 1, $this->store->getCalendar($id)->getChangeNumber());
		$this->assertSame(self::NOW + 9, $this->store->getCalendar($id)->getUpdated());
		$this->assertCount(1, self::names($this->store->getObjects($id)));
		$this->assertTrue($this->store->deleteObject($id, $first->getName()));
		$this->assertFalse($this->store->deleteObject($id, $first->getName()));
		$this->assertSame($number + 2, $this->store->getCalendar($id)->getChangeNumber());
		$this->assertNull($this->store->getObjectByUid($id, 'a'));
	}

	public function testConditions()
	{
		$id = $this->addCalendar()->getID();
		$make = fn (string $uid, string $name, string $day) => TCalendarObject::fromText($id, $name, self::text($uid, "DTSTART;VALUE=DATE:{$day}\r\n"));
		$one = $this->store->putObject($make('a', 'a.ics', '20270101'), ICalendarStore::IF_NONE);
		$this->assertRefused('calendar_object_changed', fn () => $this->store->putObject($make('a', 'a.ics', '20270102'), ICalendarStore::IF_NONE));
		$two = $this->store->putObject($make('a', 'a.ics', '20270102'), $one->getETag());
		$this->assertRefused('calendar_object_changed', fn () => $this->store->putObject($make('a', 'a.ics', '20270103'), $one->getETag()));
		$this->assertRefused('calendar_object_changed', fn () => $this->store->putObject($make('b', 'b.ics', '20270103'), $one->getETag()));
		$this->assertRefused('calendar_object_changed', fn () => $this->store->deleteObject($id, 'a.ics', $one->getETag()));
		$this->assertRefused('calendar_object_changed', fn () => $this->store->deleteObject($id, 'none.ics', $one->getETag()));
		$this->assertRefused('calendar_object_uid_conflict', fn () => $this->store->putObject($make('a', 'other.ics', '20270103')));
		$this->store->putObject($make('b', 'b.ics', '20270103'));
		$this->assertRefused('calendar_object_uid_conflict', fn () => $this->store->putObject($make('b', 'a.ics', '20270103')));
		$this->assertRefused('calendar_unknown', fn () => $this->store->putObject(TCalendarObject::fromText(999999, '', self::text('a'))));
		$this->assertRefused('calendar_unknown', fn () => $this->store->deleteObject(999999, 'a.ics'));
		$this->assertSame($two->getData(), $this->store->getObject($id, 'a.ics')->getData());
		// A name can get another UID.
		$this->store->putObject($make('c', 'a.ics', '20270103'));
		$this->assertNull($this->store->getObjectByUid($id, 'a'));
		$this->assertSame('a.ics', $this->store->getObjectByUid($id, 'c')->getName());
	}

	public function testFindObjects()
	{
		$id = $this->addCalendar()->getID();
		$other = $this->addCalendar('bob')->getID();
		$this->add($id, 'before', "DTSTART:20270101T090000Z\r\nDTEND:20270101T100000Z\r\n");
		$this->add($id, 'inside');
		$this->add($id, 'forever', "DTSTART:20200101T090000Z\r\nRRULE:FREQ=YEARLY\r\n");
		$this->add($id, 'over', "DTSTART:20270101T090000Z\r\nDTEND:20270301T100000Z\r\n");
		$this->add($id, 'ended', "DTSTART:20200101T090000Z\r\nRRULE:FREQ=DAILY;COUNT=9\r\n");
		$this->add($id, 'after', "DTSTART:20270201T090000Z\r\n");
		$this->add($id, 'ancient', "DTSTART:19010101T090000Z\r\nDTEND:19010102T090000Z\r\n");
		$this->store->putObject(TCalendarObject::fromText($id, '', self::text('task', '', 'VTODO')));
		$this->add($other, 'inside');
		$from = gmmktime(0, 0, 0, 1, 10, 2027);
		$to = $from + 86400 * 5;
		$this->assertSame(['inside', 'forever', 'over'], self::names($this->store->findObjects([$id], $from, $to, 100)));
		$this->assertSame(['inside', 'forever'], self::names($this->store->findObjects([$id], $from, $to, 2)));
		$this->assertCount(4, self::names($this->store->findObjects([$id, $other, $id], $from, $to, 100)));
		$this->assertSame([], self::names($this->store->findObjects([], $from, $to, 100)));
		$this->assertSame(['ancient'], self::names($this->store->findObjects([$id], -2177452800, -2177452800 + 86400, 100)));
		// Whole days and floating times start up to 14 hours earlier or 12 later elsewhere.
		$this->add($id, 'edge', "DTSTART;VALUE=DATE:20270115\r\n");
		$this->assertContains('edge', self::names($this->store->findObjects([$id], $from, $to - 3600 * 14, 100)));
	}

	public function testManyObjects()
	{
		$id = $this->addCalendar()->getID();
		$this->store->transact($id, function () use ($id) {
			for ($i = 0; $i < 120; $i++) {
				$this->add($id, "e{$i}");
			}
		});
		$expected = array_map(fn (int $i) => "e{$i}", range(0, 119));
		$this->assertSame($expected, self::names($this->store->getObjects($id)));
		$this->assertSame(array_slice($expected, 0, 101), self::names($this->store->findObjects([$id], 1799625600, 1800000000, 101)));
	}

	public function testAFailedTransactionChangesNothing()
	{
		$id = $this->addCalendar()->getID();
		$this->add($id, 'a');
		$number = $this->store->getCalendar($id)->getChangeNumber();
		try {
			$this->store->transact($id, function () use ($id) {
				$this->add($id, 'b');
				$this->store->deleteObject($id, TCalendarObject::createName('a'));
				throw new RuntimeException('stop');
			});
			$this->fail();
		} catch (RuntimeException) {
		}
		$this->assertSame(['a'], self::names($this->store->getObjects($id)));
		$this->assertSame($number, $this->store->getCalendar($id)->getChangeNumber());
		$this->assertRefused('calendar_unknown', fn () => $this->store->transact(999999, fn () => 1));
		$this->assertSame(7, $this->store->transact($id, fn () => 7));
	}

	public function testDeleteCalendar()
	{
		$id = $this->addCalendar()->getID();
		$other = $this->addCalendar()->getID();
		$this->add($id, 'a');
		$this->add($other, 'a');
		$token = TCalendarFeedToken::create($id, 'full', '', 1);
		$this->store->saveFeedToken($token);
		$this->assertTrue($this->store->deleteCalendar($id));
		$this->assertFalse($this->store->deleteCalendar($id));
		$this->assertNull($this->store->getCalendar($id));
		$this->assertSame([], self::names($this->store->getObjects($id)));
		$this->assertNull($this->store->getFeedToken($token->getHash()));
		$this->assertSame(['a'], self::names($this->store->getObjects($other)));
	}

	public function testReindex()
	{
		$id = $this->addCalendar()->getID();
		$right = $this->add($id, 'right');
		// As an older time zone database would have left it.
		$stale = new TCalendarObject($id, 'stale.ics', 'stale', 'VEVENT', self::text('stale'), 5, 6);
		$this->store->putObject($stale);
		$this->store->putObject(new TCalendarObject($id, 'broken.ics', 'broken', 'VEVENT', 'nothing', 5, 6));
		$number = $this->store->getCalendar($id)->getChangeNumber();
		$this->assertSame(1, $this->store->reindex($id));
		$this->assertSame(0, $this->store->reindex());
		$read = $this->store->getObject($id, 'stale.ics');
		$this->assertSame([$right->getFirstStart(), $right->getLastEnd()], [$read->getFirstStart(), $read->getLastEnd()]);
		$this->assertSame($number, $this->store->getCalendar($id)->getChangeNumber());
	}

	public function testFeedTokens()
	{
		$id = $this->addCalendar()->getID();
		$token = TCalendarFeedToken::create($id, TCalendarFeedToken::DETAIL_BUSY, 'Phone 📱', 100);
		$saved = $this->store->saveFeedToken($token);
		$this->assertNull($saved->getSecret());
		$read = $this->store->getFeedToken(TCalendarFeedToken::hash($token->getSecret()));
		$this->assertEquals($saved, $read);
		$this->assertSame([$id, 'busy', 'Phone 📱', 100, null, null], [$read->getCalendarID(), $read->getDetail(), $read->getLabel(), $read->getCreated(), $read->getLastUsed(), $read->getRevoked()]);
		$this->store->saveFeedToken($read->with($read->getID(), 200, 300));
		$this->store->saveFeedToken(TCalendarFeedToken::create($id, 'full', '', 101));
		$tokens = $this->store->getFeedTokens($id);
		$this->assertCount(2, $tokens);
		$this->assertSame([200, 300], [$tokens[0]->getLastUsed(), $tokens[0]->getRevoked()]);
		$this->assertNull($this->store->getFeedToken($token->getSecret()));
		$this->assertSame([], $this->store->getFeedTokens($id + 1000));
	}

	public function testInvitations()
	{
		$id = $this->addCalendar()->getID();
		$other = $this->addCalendar()->getID();
		$this->add($id, 'a');
		$this->add($id, 'b');
		$new = TInvitation::create($id, 'a', 'Bób@Example.com');
		$bob = $this->store->transact($id, fn () => $this->store->saveInvitation($new));
		$this->assertSame('bób@example.com', $bob->getEmail());
		$this->assertEquals($bob, $this->store->getInvitation($bob->getID()));
		$part = 'RECURRENCE-ID;TZID="a:b/ü":20270111T090000';
		$bob = $this->store->saveInvitation($bob->withClaim(5)->withMessage(3, str_repeat('f', 64), ['', $part], self::NOW, null)->withReply(self::NOW + 1, 2, self::NOW - 5));
		$found = $this->store->getInvitation($bob->getID());
		$this->assertEquals($bob, $found);
		$this->assertSame([3, ['', $part], self::NOW, self::NOW + 1, 0], [$found->getSequence(), $found->getParts(), $found->getSent(), $found->getReplied(), $found->getClaimed()]);
		$this->assertSame([2, self::NOW - 5], [$found->getReplySequence(), $found->getReplyStamp()]);
		$eve = $this->store->saveInvitation(TInvitation::create($id, 'a', 'eve@example.com'));
		$kept = $this->store->saveInvitation(TInvitation::create($id, 'b', 'bob@example.com'));
		$this->store->saveInvitation(TInvitation::create($other, 'a', 'bob@example.com'));
		$this->assertEquals([$bob, $eve], $this->store->getInvitations($id, 'a'));
		$this->assertNull($this->store->getInvitation(2147483647));
		$this->store->deleteObject($id, TCalendarObject::createName('a'));
		$this->assertSame([], $this->store->getInvitations($id, 'a'));
		$this->assertEquals([$kept], $this->store->getInvitations($id, 'b'));
		$this->assertCount(1, $this->store->getInvitations($other, 'a'));
		$this->store->deleteCalendar($id);
		$this->assertNull($this->store->getInvitation($kept->getID()));
	}

	public function testInvitationsAreUndoneWithTheRest()
	{
		$id = $this->addCalendar()->getID();
		try {
			$this->store->transact($id, function () use ($id) {
				$this->store->saveInvitation(TInvitation::create($id, 'a', 'bob@example.com'));
				throw new RuntimeException('stop');
			});
		} catch (RuntimeException) {
		}
		$this->assertSame([], $this->store->getInvitations($id, 'a'));
	}

	private const ALARM = "DTSTART:20270115T080000Z\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-PT15M\r\nEND:VALARM\r\n";

	public function testReminderTimes()
	{
		$never = TCalendarObject::UNBOUNDED;
		$id = $this->addCalendar()->getID();
		$plain = $this->add($id, 'plain');
		$this->assertSame([self::NOW, $never], [$plain->getReminded(), $plain->getNextReminder()]);
		$first = $this->add($id, 'a', self::ALARM);
		$this->assertSame([self::NOW, 0], [$first->getReminded(), $first->getNextReminder()]);
		$read = $this->store->getObjectByUid($id, 'a');
		$this->assertSame([self::NOW, 0], [$read->getReminded(), $read->getNextReminder()]);
		$this->add($id, 'b', self::ALARM);
		$this->assertSame([[$id, 'a'], [$id, 'b']], $this->store->findObjectsToRemind(self::NOW, 9));
		$this->assertSame([[$id, 'a']], $this->store->findObjectsToRemind(self::NOW, 1));
		$this->store->transact($id, fn () => $this->store->saveReminders($first->withReminders(self::NOW + 1, self::NOW + 60), []));
		$this->assertSame([[$id, 'b']], $this->store->findObjectsToRemind(self::NOW + 59, 9));
		// Those with a time come before new ones.
		$this->assertSame([[$id, 'a'], [$id, 'b']], $this->store->findObjectsToRemind(self::NOW + 60, 9));
		$this->setTime(self::NOW + 9);
		$changed = $this->add($id, 'a', "SUMMARY:x\r\n" . self::ALARM);
		$this->assertSame([self::NOW + 1, 0], [$changed->getReminded(), $changed->getNextReminder()]);
		$read = $this->store->getObjectByUid($id, 'a');
		$this->assertSame([self::NOW + 1, 0], [$read->getReminded(), $read->getNextReminder()]);

		$this->store->saveReminders($read->withReminders(self::NOW, self::NOW + 5000), []);
		$info = $this->store->getCalendar($id);
		$this->assertTrue($info->getReminders());
		$info->setName('Other');
		$info = $this->store->saveCalendar($info);
		$this->assertSame(self::NOW + 5000, $this->store->getObjectByUid($id, 'a')->getNextReminder());
		$info->setReminders(false);
		$info = $this->store->saveCalendar($info);
		$this->assertFalse($this->store->getCalendar($id)->getReminders());
		$this->assertSame(0, $this->store->getObjectByUid($id, 'a')->getNextReminder());
		$this->assertSame($never, $this->store->getObjectByUid($id, 'plain')->getNextReminder());
		$this->store->saveReminders($read->withReminders(self::NOW, self::NOW + 5000), []);
		$info->setTimeZone('Asia/Tokyo');
		$this->store->saveCalendar($info);
		$this->assertSame(0, $this->store->getObjectByUid($id, 'a')->getNextReminder());
	}

	public function testReminders()
	{
		$id = $this->addCalendar()->getID();
		$other = $this->addCalendar()->getID();
		$object = $this->add($id, 'a', self::ALARM);
		$b = $this->add($id, 'b', self::ALARM);
		$far = $this->add($other, 'a', self::ALARM);
		$late = new TReminder($id, 'a', 100, 90, 'Tée 🍵');
		$early = new TReminder($id, 'a', 200, 80);
		$this->store->saveReminders($object, [$late, $early]);
		$this->store->saveReminders($object, [new TReminder($id, 'a', 100, 90, 'again')]);
		$this->store->saveReminders($b, [new TReminder($id, 'b', 100, 90)]);
		$this->store->saveReminders($far, [new TReminder($other, 'a', 100, 90)]);
		$found = $this->store->findReminders(self::NOW, 9);
		$this->assertCount(4, $found);
		$this->assertSame([80, 90], [$found[0]->getDue(), $found[1]->getDue()]);
		$this->assertSame([$id, 'a', 100, 90, 'Tée 🍵', 0], [$found[1]->getCalendarID(), $found[1]->getUid(), $found[1]->getStart(), $found[1]->getDue(), $found[1]->getMessage(), $found[1]->getClaimed()]);
		$this->assertCount(1, $this->store->findReminders(self::NOW, 1));
		$this->assertTrue($this->store->claimReminder($found[0], self::NOW + 300));
		$this->assertFalse($this->store->claimReminder($found[0], self::NOW + 300));
		$this->assertCount(3, $this->store->findReminders(self::NOW + 299, 9));
		$again = $this->store->findReminders(self::NOW + 300, 9)[0];
		$this->assertSame($found[0]->getID(), $again->getID());
		$this->assertTrue($this->store->claimReminder($again, self::NOW + 900));
		$this->store->deleteReminder($again);
		$this->assertFalse($this->store->claimReminder($again, self::NOW + 901));
		$this->assertCount(3, $this->store->findReminders(self::NOW + 9999, 9));
		$this->store->deleteObject($id, $object->getName());
		$this->assertSame(['b', 'a'], array_map(fn (TReminder $reminder) => $reminder->getUid(), $this->store->findReminders(self::NOW, 9)));
		$this->store->deleteCalendar($other);
		$this->assertCount(1, $this->store->findReminders(self::NOW, 9));
	}
}
