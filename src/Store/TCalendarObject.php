<?php

/**
 * TCalendarObject class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Store;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceLimits;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceSet;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TCalendarObject class.
 *
 * What a calendar store keeps for one UID: the iCalendar text, unchanged, and what is needed to
 * find it. It cannot be changed; make another with {@see fromText}.
 *
 * An event is found by the time from its first start to its last end. An event that repeats
 * forever, or whose end takes too long to find, has {@see UNBOUNDED} as its end. A task or a
 * journal entry has the widest range.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
class TCalendarObject
{
	/** The components an object can have. */
	public const COMPONENTS = ['VEVENT', 'VTODO', 'VJOURNAL'];

	/** The longest text, in bytes. */
	public const MAX_SIZE = 1000000;

	/** The longest UID, in bytes. */
	public const MAX_UID_SIZE = 2000;

	/** The first instant that is counted. */
	public const EARLIEST = -62135596800;

	/** The end of an object that has none. */
	public const UNBOUNDED = 253402300799;

	/** The work spent on finding the last end. */
	public const MAX_INDEX_STEPS = 10000;

	private ?TICalComponent $_calendar = null;

	/** @var int the work that finding the range took. */
	private int $_steps = 0;

	/**
	 * This is for a store that reads what it kept. Everything else uses {@see fromText}.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $name the resource name.
	 * @param string $uid the UID.
	 * @param string $componentName VEVENT, VTODO or VJOURNAL.
	 * @param string $data the iCalendar text.
	 * @param int $firstStart the first instant.
	 * @param int $lastEnd the last instant.
	 * @param bool $isRecurring whether it takes place more than once.
	 * @param string $summary the title, shortened.
	 * @param int $sequence the SEQUENCE.
	 * @param int $dtStamp the DTSTAMP, or 0.
	 * @param ?int $id the ID, or null when it is not stored.
	 * @param int $created when it was stored.
	 * @param int $updated when it last changed.
	 * @param int $reminded until when its reminders were handled.
	 * @param int $nextReminder when to look for its reminders again; 0 for as soon as possible, {@see UNBOUNDED} for never.
	 */
	public function __construct(
		private readonly int $calendarId,
		private readonly string $name,
		private readonly string $uid,
		private readonly string $componentName,
		private readonly string $data,
		private readonly int $firstStart = self::EARLIEST,
		private readonly int $lastEnd = self::UNBOUNDED,
		private readonly bool $isRecurring = false,
		private readonly string $summary = '',
		private readonly int $sequence = 0,
		private readonly int $dtStamp = 0,
		private readonly ?int $id = null,
		private readonly int $created = 0,
		private readonly int $updated = 0,
		private readonly int $reminded = 0,
		private readonly int $nextReminder = 0
	) {
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $name the resource name: 1 to 190 characters, without a slash, or empty to make one from the UID.
	 * @param string $data the text of one VCALENDAR with one UID.
	 * @param ?TRecurrenceLimits $limits the limits of recurrence, or null for the defaults.
	 * @throws TInvalidDataValueException when the text is not such a calendar, or is too large.
	 * @return self the object.
	 */
	public static function fromText(int $calendarId, string $name, string $data, ?TRecurrenceLimits $limits = null): self
	{
		if (strlen($data) > self::MAX_SIZE) {
			throw new TInvalidDataValueException('calendar_object_too_large', self::MAX_SIZE);
		}
		// Databases refuse such text, or change it.
		if (!mb_check_encoding($data, 'UTF-8') || str_contains($data, "\0")) {
			throw new TInvalidDataValueException('calendar_object_encoding');
		}
		$calendar = (new TICalReader())->read($data);
		$uid = $component = null;
		$main = null;
		foreach ($calendar->getComponents() as $child) {
			if ($child->getName() === 'VTIMEZONE') {
				continue;
			}
			if (!in_array($child->getName(), self::COMPONENTS, true)) {
				throw new TInvalidDataValueException('calendar_object_component_invalid', $child->getName());
			}
			$childUid = $child->getText('UID') ?? '';
			if ($childUid === '' || strlen($childUid) > self::MAX_UID_SIZE) {
				throw new TInvalidDataValueException('calendar_object_uid_invalid', self::MAX_UID_SIZE);
			}
			if ($main !== null && ($uid !== $childUid || $component !== $child->getName())) {
				throw new TInvalidDataValueException('calendar_object_several');
			}
			[$uid, $component] = [$childUid, $child->getName()];
			if ($main === null || $child->getProperty('RECURRENCE-ID') === null) {
				$main = $child;
			}
		}
		if ($main === null) {
			throw new TInvalidDataValueException('calendar_object_empty');
		}
		$name = $name === '' ? self::createName($uid) : $name;
		if (!preg_match('~^(?!\s)[^/\x00-\x1F\x7F]{1,190}(?<!\s)$~Du', $name)) {
			throw new TInvalidDataValueException('calendar_object_name_invalid');
		}
		$steps = 0;
		[$start, $end] = $component === 'VEVENT' ? self::findRange($calendar, $limits, $steps) : [self::EARLIEST, self::UNBOUNDED];
		$object = new self(
			$calendarId,
			$name,
			$uid,
			$component,
			$data,
			$start,
			$end,
			array_filter($calendar->getComponents($component), fn (TICalComponent $child) => $child->getProperty('RRULE') !== null || $child->getProperty('RDATE') !== null) !== [],
			mb_substr(str_replace("\0", '', $main->getText('SUMMARY') ?? ''), 0, 255, 'UTF-8'),
			min(max((int) ($main->getProperty('SEQUENCE')?->getRawValue() ?? 0), 0), 2147483647),
			self::readStamp($main)
		);
		$object->_calendar = $calendar;
		$object->_steps = $steps;
		return $object;
	}

	/**
	 * @param string $uid a UID.
	 * @return string the resource name of an object that was given none. It does not tell the UID.
	 */
	public static function createName(string $uid): string
	{
		return substr(hash('sha256', $uid), 0, 40) . '.ics';
	}

	/**
	 * Finds the time all events of a calendar cover.
	 * @param TICalComponent $calendar the VCALENDAR.
	 * @param ?TRecurrenceLimits $limits the limits, or null for the defaults.
	 * @param int $steps the work done, added to.
	 * @throws TInvalidDataValueException when an event has more dates or changed occurrences than the limits allow.
	 * @return array{0: int, 1: int} the first and the last instant. When they are not known, they are too wide.
	 */
	private static function findRange(TICalComponent $calendar, ?TRecurrenceLimits $limits, int &$steps): array
	{
		$limits = $limits === null ? new TRecurrenceLimits() : clone $limits;
		$limits->setMaxSteps(min($limits->getMaxSteps(), self::MAX_INDEX_STEPS));
		$start = self::UNBOUNDED;
		$end = self::EARLIEST;
		foreach (TRecurrenceSet::fromCalendar($calendar, null, $limits) as $set) {
			$range = $set->getRange();
			$steps += $set->getSteps();
			$start = min($start, $range[0] ?? self::EARLIEST);
			$end = max($end, $range[1] ?? self::UNBOUNDED);
		}
		return [$start, min($end, self::UNBOUNDED)];
	}

	/**
	 * @param TICalComponent $component a component.
	 * @return int its DTSTAMP, or 0 when it has none that can be read.
	 */
	private static function readStamp(TICalComponent $component): int
	{
		try {
			return $component->getProperty('DTSTAMP')?->getDateTime()->getTimestamp() ?? 0;
		} catch (TException) {
			return 0;
		}
	}

	/**
	 * @param int $id the ID.
	 * @param int $created when it was stored.
	 * @param int $updated when it last changed.
	 * @return self this object as it is stored.
	 */
	public function withStorage(int $id, int $created, int $updated): self
	{
		return $this->copy(['id' => $id, 'created' => $created, 'updated' => $updated]);
	}

	/**
	 * @param string $name the resource name of a stored object.
	 * @return self an object with that name, to replace it.
	 */
	public function withName(string $name): self
	{
		return $this->copy(['name' => $name, 'id' => null, 'created' => 0, 'updated' => 0]);
	}

	/**
	 * @param int $reminded until when its reminders were handled.
	 * @param int $next when to look for them again.
	 * @return self a copy with these times.
	 * @since 0.5.0
	 */
	public function withReminders(int $reminded, int $next): self
	{
		return $this->copy(['reminded' => $reminded, 'nextReminder' => $next]);
	}

	/**
	 * @return bool whether it is an event with alarms.
	 * @since 0.5.0
	 */
	public function getHasAlarms(): bool
	{
		return $this->componentName === 'VEVENT' && stripos($this->data, 'BEGIN:VALARM') !== false;
	}

	/**
	 * @param array<string, null|int|string> $values the arguments of the constructor to change.
	 * @return self a copy with these values.
	 */
	private function copy(array $values): self
	{
		$properties = get_object_vars($this);
		unset($properties['_calendar'], $properties['_steps']);
		$object = new self(...$values + $properties);
		$object->_calendar = $this->_calendar;
		return $object;
	}

	/**
	 * @return ?int the ID, or null when it is not stored.
	 */
	public function getID(): ?int
	{
		return $this->id;
	}

	/**
	 * @return int the ID of the calendar.
	 */
	public function getCalendarID(): int
	{
		return $this->calendarId;
	}

	/**
	 * @return string the resource name, which tells the objects of a calendar apart.
	 */
	public function getName(): string
	{
		return $this->name;
	}

	/**
	 * @return string the UID.
	 */
	public function getUid(): string
	{
		return $this->uid;
	}

	/**
	 * @return string VEVENT, VTODO or VJOURNAL.
	 */
	public function getComponentName(): string
	{
		return $this->componentName;
	}

	/**
	 * @return string the iCalendar text.
	 */
	public function getData(): string
	{
		return $this->data;
	}

	/**
	 * @return string a tag that differs when the text does, without the quotes HTTP puts around it.
	 */
	public function getETag(): string
	{
		return hash('sha256', $this->data);
	}

	/**
	 * @return int the first instant it covers.
	 */
	public function getFirstStart(): int
	{
		return $this->firstStart;
	}

	/**
	 * @return int the last instant it covers, or {@see UNBOUNDED}.
	 */
	public function getLastEnd(): int
	{
		return $this->lastEnd;
	}

	/**
	 * @return bool whether it takes place more than once.
	 */
	public function getIsRecurring(): bool
	{
		return $this->isRecurring;
	}

	/**
	 * @return string the title, of at most 255 characters.
	 */
	public function getSummary(): string
	{
		return $this->summary;
	}

	/**
	 * @return int the SEQUENCE.
	 */
	public function getSequence(): int
	{
		return $this->sequence;
	}

	/**
	 * @return int the DTSTAMP, or 0 when it has none.
	 */
	public function getDtStamp(): int
	{
		return $this->dtStamp;
	}

	/**
	 * @return int when it was stored.
	 */
	public function getCreated(): int
	{
		return $this->created;
	}

	/**
	 * @return int when it last changed.
	 */
	public function getUpdated(): int
	{
		return $this->updated;
	}

	/**
	 * @return int until when its reminders were handled.
	 * @since 0.5.0
	 */
	public function getReminded(): int
	{
		return $this->reminded;
	}

	/**
	 * @return int when to look for its reminders again; 0 for as soon as possible, {@see UNBOUNDED} for never.
	 * @since 0.5.0
	 */
	public function getNextReminder(): int
	{
		return $this->nextReminder;
	}

	/**
	 * @return int the work that finding the range took; 0 for an object read from a store.
	 */
	public function getIndexSteps(): int
	{
		return $this->_steps;
	}

	/**
	 * @return TICalComponent the VCALENDAR. It is a copy, so changing it changes nothing here.
	 */
	public function getCalendar(): TICalComponent
	{
		$this->_calendar ??= (new TICalReader())->read($this->data);
		return clone $this->_calendar;
	}

	/**
	 * @return ?TCalendarEvent the event with its changed occurrences, or null when it is not an event.
	 */
	public function getEvent(): ?TCalendarEvent
	{
		return TCalendarEvent::fromCalendar($this->getCalendar())[0] ?? null;
	}

	/**
	 * Compares the content of two objects. Programs write a new DTSTAMP each time they export,
	 * so that does not count.
	 * @param self $other another object.
	 * @return bool whether they say the same.
	 */
	public function hasSameContent(self $other): bool
	{
		$plain = fn (string $data) => preg_replace('/^(?:DTSTAMP|PRODID)[:;].*(?:\R[ \t].*)*\R/mi', '', $data);
		return $this->data === $other->data || $plain($this->data) === $plain($other->data);
	}
}
