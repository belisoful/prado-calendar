<?php

/**
 * TFreeBusyCalculator class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalPeriod;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\Recurrence\TOccurrence;
use Belisoful\Prado\Util\Calendar\Recurrence\TOccurrenceList;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TFreeBusyCalculator class.
 *
 * Works out when somebody is busy, and reads and writes it as a VFREEBUSY.
 * ```php
 * $calculator = new TFreeBusyCalculator();
 * $periods = $calculator->calculate(TRecurrenceSet::query($sets, $from, $to), $from, $to);
 * ```
 *
 * It follows the table of RFC 4791 section 7.10: transparent and cancelled events take no time,
 * tentative ones are {@see TFreeBusyType::Tentative}, and all others are {@see TFreeBusyType::Busy}.
 * Periods of one kind that overlap or touch become one. Periods of different kinds can overlap.
 *
 * When the list is truncated, all the time from there to the end counts as busy, so that
 * nobody is reported free without being so.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 */
class TFreeBusyCalculator
{
	/** The periods read from one VFREEBUSY. */
	public const MAX_PERIODS = 20000;

	/**
	 * @param TOccurrenceList $occurrences the occurrences in the window.
	 * @param int $from the first instant of the window.
	 * @param int $to the instant after the window.
	 * @return TFreeBusyPeriod[] the busy time in the window, in order.
	 */
	public function calculate(TOccurrenceList $occurrences, int $from, int $to): array
	{
		$periods = [];
		foreach ($occurrences as $occurrence) {
			$type = $this->getType($occurrence);
			if ($type !== null) {
				$periods[] = new TFreeBusyPeriod($occurrence->getStartTimestamp(), $occurrence->getEndTimestamp(), $type);
			}
		}
		foreach ($occurrences->getTruncations() as [, $time]) {
			$periods[] = new TFreeBusyPeriod($time, $to);
		}
		return $this->merge($periods, $from, $to);
	}

	/**
	 * Joins the periods of each kind, for example those of several people or calendars.
	 * @param TFreeBusyPeriod[] $periods the periods, in any order.
	 * @param int $from the first instant of the window.
	 * @param int $to the instant after the window.
	 * @return TFreeBusyPeriod[] the periods in the window, in order.
	 */
	public function merge(array $periods, int $from, int $to): array
	{
		usort($periods, fn (TFreeBusyPeriod $a, TFreeBusyPeriod $b) => $a->getStart() <=> $b->getStart());
		$merged = $open = [];
		foreach ($periods as $period) {
			$type = $period->getType();
			$start = max($from, $period->getStart());
			$end = min($to, $period->getEnd());
			if ($start >= $end) {
				continue;
			}
			$index = $open[$type->value] ?? null;
			if ($index !== null && $merged[$index]->getEnd() >= $start) {
				$merged[$index] = new TFreeBusyPeriod($merged[$index]->getStart(), max($merged[$index]->getEnd(), $end), $type);
			} else {
				$open[$type->value] = count($merged);
				$merged[] = new TFreeBusyPeriod($start, $end, $type);
			}
		}
		return $merged;
	}

	/**
	 * Writes busy time.
	 * @param TFreeBusyPeriod[] $periods the periods, in order.
	 * @param int $from the first instant of the window they were worked out for.
	 * @param int $to the instant after the window.
	 * @return TICalComponent the VFREEBUSY. It needs an ORGANIZER or an ATTENDEE when it is sent to somebody.
	 */
	public function createComponent(array $periods, int $from, int $to): TICalComponent
	{
		$component = new TICalComponent('VFREEBUSY');
		$component->addProperty(TICalProperty::text('UID', (new TCalendarEvent())->getUid()));
		foreach (['DTSTAMP' => time(), 'DTSTART' => $from, 'DTEND' => $to] as $name => $time) {
			$component->addProperty(TICalProperty::dateTimes($name, TICalDateTime::fromTimestamp($time)));
		}
		foreach (TFreeBusyType::cases() as $type) {
			$values = [];
			foreach ($periods as $period) {
				if ($period->getType() === $type) {
					$values[] = (string) new TICalPeriod(TICalDateTime::fromTimestamp($period->getStart()), TICalDateTime::fromTimestamp($period->getEnd()));
				}
			}
			if ($values !== []) {
				$component->addProperty(new TICalProperty('FREEBUSY', implode(',', $values), ['FBTYPE' => $type->value]));
			}
		}
		return $component;
	}

	/**
	 * Reads busy time. A kind it does not know counts as busy, as RFC 5545 section 3.2.9 says.
	 * @param TICalComponent $component the VFREEBUSY.
	 * @throws TInvalidDataValueException when a period cannot be read or there are too many: leaving one out would report somebody free who is not.
	 * @return TFreeBusyPeriod[] the periods, in order.
	 */
	public function readComponent(TICalComponent $component): array
	{
		$periods = [];
		$count = 0;
		foreach ($component->getProperties('FREEBUSY') as $property) {
			$type = strtoupper($property->getParameter('FBTYPE') ?? 'BUSY');
			if ($type === 'FREE') {
				continue;
			}
			$count += substr_count($property->getRawValue(), ',') + 1;
			if ($count > self::MAX_PERIODS) {
				throw new TInvalidDataValueException('calendar_freebusy_limit', self::MAX_PERIODS);
			}
			foreach ($property->getPeriods() as $period) {
				$periods[] = new TFreeBusyPeriod($period->getStart()->getTimestamp(), $period->getEnd()->getTimestamp(), TFreeBusyType::tryFrom($type) ?? TFreeBusyType::Busy);
			}
		}
		return $this->merge($periods, PHP_INT_MIN, PHP_INT_MAX);
	}

	/**
	 * @param TOccurrence $occurrence an occurrence.
	 * @return ?TFreeBusyType the kind of busy time it makes, or null for none.
	 */
	private function getType(TOccurrence $occurrence): ?TFreeBusyType
	{
		$component = $occurrence->getComponent();
		if (strtoupper($component->getText('TRANSP') ?? '') === 'TRANSPARENT') {
			return null;
		}
		return match (strtoupper($component->getText('STATUS') ?? '')) {
			TCalendarEvent::STATUS_CANCELLED => null,
			TCalendarEvent::STATUS_TENTATIVE => TFreeBusyType::Tentative,
			default => TFreeBusyType::Busy,
		};
	}
}
