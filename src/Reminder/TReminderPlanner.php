<?php

/**
 * TReminderPlanner class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Reminder;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDuration;
use Belisoful\Prado\Util\Calendar\Recurrence\TOccurrence;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceLimits;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceSet;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TReminderPlanner class.
 *
 * Finds when the alarms of an event go off. It is a part of {@see TReminderManager}.
 *
 * - Alarms with the action DISPLAY or AUDIO count. The others would send email or start programs,
 *   and somebody else may have written them.
 * - A trigger can be a time before or after the start or the end, or an instant. Days are days on
 *   the calendar, so a reminder a day before 9:00 is at 9:00 also when clocks change between.
 * - An alarm with an instant goes off once, also when the event repeats.
 * - Cancelled occurrences, alarms at a place, and alarms already acknowledged give none.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
class TReminderPlanner
{
	/** The most alarms of one VEVENT, with their repetitions. */
	public const MAX_ALARMS = 20;

	/** The most days an alarm can be from its occurrence. */
	public const MAX_DAYS = 400;

	/** The most reminders of one event at once. The latest are kept. */
	public const MAX_REMINDERS = 20;

	/** The seconds to look ahead, after which an event that repeats is looked at again. */
	private const HORIZON = 86400;

	private readonly TCalendarTimeZoneResolver $_zones;

	/** @var TRecurrenceSet[] */
	private readonly array $_sets;

	/** @var \SplObjectStorage<TICalComponent, list<array{at: ?int, end: bool, days: int, seconds: int, message: string, seen: int}>> the alarms read so far. */
	private \SplObjectStorage $_alarms;

	private bool $_isTruncated = false;

	/**
	 * @param TCalendarObject $object the stored event.
	 * @param TCalendarTimeZoneResolver $zones the zones, with that of the calendar as the default.
	 * @param TRecurrenceLimits $limits the limits of recurrence.
	 * @throws TInvalidDataValueException when the event has more dates or changed occurrences than the limits allow.
	 */
	public function __construct(private readonly TCalendarObject $object, TCalendarTimeZoneResolver $zones, TRecurrenceLimits $limits)
	{
		$calendar = $object->getCalendar();
		$this->_zones = $zones->withCalendar($calendar);
		$this->_sets = TRecurrenceSet::fromCalendar($calendar, $zones, $limits);
		$this->_alarms = new \SplObjectStorage();
	}

	/**
	 * @param int $after the instant until which reminders were handled.
	 * @param int $now the time.
	 * @return array{reminders: TReminder[], next: int} the reminders after `$after` that are due by now, and when to ask again. An occurrence that is over gives none, unless they are for after its end.
	 */
	public function plan(int $after, int $now): array
	{
		$until = $now + self::HORIZON;
		$next = $this->findNextStart($until);
		$reminders = [];
		$add = function (TOccurrence $occurrence, int $due, string $message) use ($after, $now, &$next, &$reminders): void {
			if ($due > $now) {
				$next = min($next, $due);
			} elseif ($due > $after && ($due >= $occurrence->getEndTimestamp() || $occurrence->getEndTimestamp() > $now)) {
				$reminder = new TReminder($this->object->getCalendarID(), $this->object->getUid(), $occurrence->getStartTimestamp(), $due, $message);
				$reminders[$reminder->getKey()] ??= $reminder;
			}
		};
		foreach ($this->_sets as $set) {
			$offsets = [];
			foreach ([$set->getEvent(), ...$set->getEvent()->getOverrides()] as $event) {
				foreach ($this->getAlarms($event->getComponent()) as $alarm) {
					if ($alarm['at'] === null) {
						$offsets[$alarm['days'] * 86400 + $alarm['seconds']] = true;
					} elseif ($alarm['at'] > $now) {
						$next = min($next, $alarm['at']);
					} elseif ($alarm['at'] > $after && ($occurrence = $this->findOccurrence($set, $event, $alarm['at'])) !== null) {
						$add($occurrence, $alarm['at'], $alarm['message']);
					}
				}
			}
			foreach ($this->createWindows(array_keys($offsets), $after, $until) as [$from, $to]) {
				$list = $set->getOccurrences($from, $to);
				if ($list->getIsTruncated()) {
					$this->_isTruncated = true;
					$next = min($next, $now + 3600);
				}
				foreach ($list as $occurrence) {
					foreach ($this->getAlarms($occurrence->getComponent()) as $alarm) {
						if ($alarm['at'] === null && ($due = $this->findDue($occurrence, $alarm)) > $alarm['seen']) {
							$add($occurrence, $due, $alarm['message']);
						}
					}
				}
			}
		}
		if (count($reminders) > self::MAX_REMINDERS) {
			$this->_isTruncated = true;
			usort($reminders, fn (TReminder $a, TReminder $b) => $b->getDue() <=> $a->getDue());
			$reminders = array_slice($reminders, 0, self::MAX_REMINDERS);
		}
		return ['reminders' => array_values($reminders), 'next' => $next];
	}

	/**
	 * @return bool whether a limit left reminders out.
	 */
	public function getIsTruncated(): bool
	{
		return $this->_isTruncated;
	}

	/**
	 * @param int $until the instant up to which reminders are searched.
	 * @return int when reminders of later occurrences can begin, or {@see TCalendarObject::UNBOUNDED} when there are none.
	 */
	private function findNextStart(int $until): int
	{
		$least = $most = null;
		foreach ($this->_sets as $set) {
			foreach ([$set->getEvent(), ...$set->getEvent()->getOverrides()] as $event) {
				foreach ($this->getAlarms($event->getComponent()) as $alarm) {
					if ($alarm['at'] === null) {
						$offset = $alarm['days'] * 86400 + $alarm['seconds'];
						$least = min($least ?? $offset, $offset);
						$most = max($most ?? $offset, $offset);
					}
				}
			}
		}
		// The range of an object is in UTC; two days more cover every zone.
		if ($least === null || $this->object->getLastEnd() + $most + 172800 < $until) {
			return TCalendarObject::UNBOUNDED;
		}
		return max($until, $this->object->getFirstStart() + $least - 172800);
	}

	/**
	 * @param int[] $offsets the seconds from an occurrence to its alarms.
	 * @param int $after the instant after which alarms are searched.
	 * @param int $until the last instant.
	 * @return list<array{0: int, 1: int}> the windows with the occurrences of these alarms, which do not overlap.
	 */
	private function createWindows(array $offsets, int $after, int $until): array
	{
		rsort($offsets);
		$windows = [];
		foreach ($offsets as $offset) {
			// A day on the calendar can be longer or shorter than 24 hours, by a day at most.
			$from = $after - $offset - 86401;
			$to = $until - $offset + 86401;
			$last = count($windows) - 1;
			if ($last >= 0 && $from <= $windows[$last][1]) {
				$windows[$last][1] = $to;
			} else {
				$windows[] = [$from, $to];
			}
		}
		return $windows;
	}

	/**
	 * @param TOccurrence $occurrence an occurrence.
	 * @param array{at: ?int, end: bool, days: int, seconds: int, message: string, seen: int} $alarm one of its alarms.
	 * @return int when the alarm goes off.
	 */
	private function findDue(TOccurrence $occurrence, array $alarm): int
	{
		$base = $alarm['end'] ? $occurrence->getEndTimestamp() : $occurrence->getStartTimestamp();
		if ($alarm['days'] !== 0) {
			$base = ($alarm['end'] ? $occurrence->getEnd() : $occurrence->getStart())->shift($alarm['days'])->getTimestamp($this->_zones);
		}
		return $base + $alarm['seconds'];
	}

	/**
	 * Finds what an alarm with an instant is about.
	 * @param TRecurrenceSet $set the event.
	 * @param TCalendarEvent $event the event, or the changed occurrence that has the alarm.
	 * @param int $at the instant.
	 * @return ?TOccurrence the changed occurrence, or the next one of the event, or else its first; null when there is none.
	 */
	private function findOccurrence(TRecurrenceSet $set, TCalendarEvent $event, int $at): ?TOccurrence
	{
		$component = $event->getComponent();
		if ($component->getProperty('RECURRENCE-ID') === null && ($next = $set->getNextOccurrences($at - 1)->toArray()) !== []) {
			return $next[0];
		}
		try {
			$start = $event->getStart()?->getTimestamp($this->_zones) ?? $at;
			foreach ($set->getOccurrences($start, $start + 1) as $occurrence) {
				if ($occurrence->getStartTimestamp() === $start && $occurrence->getComponent() === $component) {
					return $occurrence;
				}
			}
		} catch (TInvalidDataValueException) {
			return null; // It starts in a year nobody can search.
		}
		return null;
	}

	/**
	 * @param TICalComponent $event a VEVENT.
	 * @return list<array{at: ?int, end: bool, days: int, seconds: int, message: string, seen: int}> its alarms: `at` an instant, or `days` and `seconds` from the start or the end. Those up to `seen` were acknowledged.
	 */
	private function getAlarms(TICalComponent $event): array
	{
		if (!isset($this->_alarms[$event])) {
			$alarms = [];
			if ((new TCalendarEvent($event))->getStatus() !== TCalendarEvent::STATUS_CANCELLED) {
				foreach ($event->getComponents('VALARM') as $component) {
					try {
						array_push($alarms, ...$this->readAlarm($component));
					} catch (TException) {
						continue; // Such an alarm never goes off.
					}
					if (count($alarms) >= self::MAX_ALARMS) {
						$this->_isTruncated = $this->_isTruncated || count($alarms) > self::MAX_ALARMS;
						$alarms = array_slice($alarms, 0, self::MAX_ALARMS);
						break;
					}
				}
			}
			$this->_alarms[$event] = $alarms;
		}
		return $this->_alarms[$event];
	}

	/**
	 * @param TICalComponent $component a VALARM.
	 * @throws TException when its trigger cannot be read.
	 * @return list<array{at: ?int, end: bool, days: int, seconds: int, message: string, seen: int}> the alarm and its repetitions.
	 */
	private function readAlarm(TICalComponent $component): array
	{
		$trigger = $component->getProperty('TRIGGER');
		if ($trigger === null || !in_array(strtoupper($component->getText('ACTION') ?? ''), ['DISPLAY', 'AUDIO'], true) || $component->getProperty('PROXIMITY') !== null) {
			return [];
		}
		$seen = $component->getProperty('ACKNOWLEDGED')?->getDateTime()->getTimestamp($this->_zones) ?? PHP_INT_MIN;
		$alarm = [
			'at' => null, 'end' => strtoupper($trigger->getParameter('RELATED') ?? '') === 'END', 'days' => 0, 'seconds' => 0,
			'message' => mb_substr(trim($component->getText('DESCRIPTION') ?? ''), 0, 255, 'UTF-8'), 'seen' => $seen,
		];
		if (strtoupper($trigger->getParameter('VALUE') ?? '') === 'DATE-TIME') {
			$alarm['at'] = $trigger->getDateTime()->getTimestamp($this->_zones);
		} else {
			[$alarm['days'], $alarm['seconds']] = self::readDuration($trigger->getDuration());
		}
		$pause = $component->getProperty('DURATION')?->getDuration();
		$repeat = $pause === null || $pause->getIsZero() ? 0 : min(max((int) ($component->getText('REPEAT') ?? ''), 0), self::MAX_ALARMS);
		[$days, $seconds] = $pause === null ? [0, 0] : self::readDuration($pause);
		$alarms = [];
		for ($i = 0; $i <= $repeat; $i++) {
			$next = $alarm;
			if ($alarm['at'] !== null) {
				$next['at'] = $alarm['at'] + $i * ($days * 86400 + $seconds);
			} else {
				$next['days'] += $i * $days;
				$next['seconds'] += $i * $seconds;
			}
			$isFar = abs($next['days'] * 86400 + $next['seconds']) > self::MAX_DAYS * 86400 || abs($next['days']) > self::MAX_DAYS;
			if (!$isFar && ($next['at'] === null || $next['at'] > $seen)) {
				$alarms[] = $next;
			}
		}
		return $alarms;
	}

	/**
	 * @param TICalDuration $duration a length of time.
	 * @return array{0: int, 1: int} its days and seconds, below zero for a time before.
	 */
	private static function readDuration(TICalDuration $duration): array
	{
		$sign = $duration->getIsNegative() ? -1 : 1;
		return [$sign * $duration->getDays(), $sign * $duration->getSeconds()];
	}
}
