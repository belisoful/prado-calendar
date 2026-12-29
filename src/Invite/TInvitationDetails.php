<?php

/**
 * TInvitationDetails class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Prado;

/**
 * TInvitationDetails class.
 *
 * What an email or a page tells an attendee about an event. All texts are plain text that
 * somebody typed: encode them for HTML.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.4.0
 */
class TInvitationDetails
{
	private readonly TCalendarEvent $_event;

	/**
	 * @param TICalComponent $component the VEVENT.
	 * @param string $email the address of the attendee.
	 * @param bool $isCancelled whether the attendee is no longer invited.
	 * @param ?TCalendarTimeZoneResolver $zones the zones. Times in UTC are told in the default zone.
	 */
	public function __construct(
		TICalComponent $component,
		private readonly string $email,
		private readonly bool $isCancelled = false,
		private readonly ?TCalendarTimeZoneResolver $zones = null
	) {
		$this->_event = new TCalendarEvent($component);
	}

	/**
	 * @return string the address of the attendee.
	 */
	public function getEmail(): string
	{
		return $this->email;
	}

	/**
	 * @return bool whether the event does not take place, or the attendee is no longer invited. Do not show the rest then.
	 */
	public function getIsCancelled(): bool
	{
		return $this->isCancelled;
	}

	/**
	 * @return string the title.
	 */
	public function getTitle(): string
	{
		return $this->_event->getSummary() ?? Prado::localize('Untitled event');
	}

	/**
	 * @return string the place, or empty.
	 */
	public function getLocation(): string
	{
		return $this->_event->getLocation() ?? '';
	}

	/**
	 * @return string the description, or empty.
	 */
	public function getDescription(): string
	{
		return $this->_event->getDescription() ?? '';
	}

	/**
	 * @return string the name of the organizer with the address, or the address alone.
	 */
	public function getOrganizer(): string
	{
		$email = $this->_event->getOrganizer() ?? '';
		$name = trim($this->_event->getComponent()->getProperty('ORGANIZER')?->getParameter('CN') ?? '');
		return $name === '' || $name === $email ? $email : "{$name} ({$email})";
	}

	/**
	 * @return string the answer of the attendee: NEEDS-ACTION, ACCEPTED, TENTATIVE, DECLINED, or another value of the event.
	 */
	public function getStatus(): string
	{
		return $this->_event->getAttendeeStatus($this->email) ?? 'NEEDS-ACTION';
	}

	/**
	 * @return int the revision of the event. An answer with it counts only for that revision.
	 */
	public function getSequence(): int
	{
		return $this->_event->getSequence();
	}

	/**
	 * @return bool whether the event repeats.
	 */
	public function getIsRecurring(): bool
	{
		$component = $this->_event->getComponent();
		return $component->getProperty('RRULE') !== null || $component->getProperty('RDATE') !== null;
	}

	/**
	 * Tells when the event takes place, for one that repeats the first time, in the zone of the event.
	 * @param string $culture the culture, such as `de_DE`.
	 * @return string the time, or empty when it cannot be read.
	 */
	public function getWhen(string $culture = 'en'): string
	{
		try {
			$start = $this->_event->getStart();
			$end = $this->_event->getEnd($this->zones);
			if ($start === null || $end === null) {
				return '';
			}
			if ($start->getIsDate()) {
				$last = $end->getIsDate() && $end->getDay() > $start->getDay() ? $end->shift(-1) : $start;
				$first = $this->format($start, false, $culture);
				return $last->getDay() === $start->getDay() ? $first : $first . ' – ' . $this->format($last, false, $culture);
			}
			[$from, $zone] = $this->localize($start);
			[$to, $endZone] = $this->localize($end);
		} catch (TInvalidDataValueException) {
			return '';
		}
		$text = $this->format($from, true, $culture);
		if ($zone !== $endZone) {
			return "{$text} ({$zone}) – " . $this->format($to, true, $culture) . " ({$endZone})";
		}
		if ([$to->getDay(), $to->getSecondOfDay()] !== [$from->getDay(), $from->getSecondOfDay()]) {
			$text .= ' – ' . $this->format($to, $to->getDay() !== $from->getDay() ? true : null, $culture);
		}
		return $zone === '' ? $text : "{$text} ({$zone})";
	}

	/**
	 * @param TICalDateTime $value a time.
	 * @return array{0: TICalDateTime, 1: string} the time as clocks show it, and the name of the zone.
	 */
	private function localize(TICalDateTime $value): array
	{
		if ($value->getIsUtc()) {
			$value = TICalDateTime::fromDateTime($value->toDateTime()->setTimezone(new \DateTimeZone(
				TCalendarTimeZoneResolver::findSystemName($this->zones?->getDefaultZone()->getId() ?? 'UTC') ?? 'UTC'
			)));
		}
		$id = $value->getIsUtc() ? 'UTC' : $value->getTimeZoneId() ?? '';
		return [$value, TCalendarTimeZoneResolver::findName($id) ?? $id];
	}

	/**
	 * Writes the date and time as they are, without regard to any zone.
	 * @param TICalDateTime $value the value.
	 * @param ?bool $withTime true for date and time, false for the date, null for the time.
	 * @param string $culture the culture.
	 * @return string the text.
	 */
	private function format(TICalDateTime $value, ?bool $withTime, string $culture): string
	{
		$date = $withTime === null ? \IntlDateFormatter::NONE : \IntlDateFormatter::FULL;
		$time = $withTime === false ? \IntlDateFormatter::NONE : \IntlDateFormatter::SHORT;
		$formatter = new \IntlDateFormatter($culture, $date, $time, 'UTC', \IntlDateFormatter::GREGORIAN);
		return (string) $formatter->format($value->getDay() * 86400 + $value->getSecondOfDay());
	}
}
