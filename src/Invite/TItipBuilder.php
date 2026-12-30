<?php

/**
 * TItipBuilder class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Prado\Exceptions\TException;

/**
 * TItipBuilder class.
 *
 * Works out what an attendee has to be told about an event, by comparing the event with what
 * the attendee was told before (RFC 5546). The rules:
 *
 * - An attendee of the whole event gets all of it. An occurrence that is cancelled, or that the
 *   attendee is not invited to, is an EXDATE in that message, so one message is enough.
 * - An attendee of single occurrences gets those.
 * - What the attendee was invited to before and is not now is cancelled.
 * - Alarms are those of the organizer and stay out.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.4.0
 */
class TItipBuilder
{
	/** The properties whose change makes a message about an event out of date, without STATUS. */
	private const TIMES = ['DTSTART', 'DTEND', 'DURATION', 'RRULE', 'RDATE'];

	/** What does not make a new message necessary. */
	private const UNIMPORTANT = ['DTSTAMP', 'LAST-MODIFIED', 'CREATED', 'SEQUENCE', 'ATTENDEE'];

	/** @var array<string, TICalComponent> the VEVENTs by {@see getPart}. */
	private array $_events = [];

	/**
	 * @param TICalComponent $calendar the VCALENDAR with one event and its changed occurrences.
	 * @param bool $showAttendees whether attendees see the others.
	 */
	public function __construct(TICalComponent $calendar, private readonly bool $showAttendees = true)
	{
		foreach ($calendar->getComponents('VEVENT') as $event) {
			$this->_events[self::getPart($event)] ??= $event;
		}
	}

	/**
	 * @param TICalComponent $event a VEVENT.
	 * @return string an empty text for a whole event, or the RECURRENCE-ID line of a changed occurrence.
	 */
	private static function getPart(TICalComponent $event): string
	{
		return (string) $event->getProperty('RECURRENCE-ID');
	}

	/**
	 * @return string[] the addresses of all attendees in lower case, without the organizers.
	 */
	public function getAttendees(): array
	{
		$emails = $organizers = [];
		foreach ($this->_events as $component) {
			$event = new TCalendarEvent($component);
			array_push($emails, ...$event->getAttendees());
			$organizers[] = $event->getOrganizer() ?? '';
		}
		$lower = fn (string $email) => mb_strtolower($email, 'UTF-8');
		return array_values(array_unique(array_diff(array_map($lower, $emails), array_map($lower, $organizers))));
	}

	/**
	 * @param string $email the address of an attendee.
	 * @return array<string, TICalComponent> copies of the VEVENTs the attendee is invited to: the whole event at the empty key, or single occurrences.
	 */
	public function getInvited(string $email): array
	{
		$isInvited = fn (TICalComponent $component) => ($event = new TCalendarEvent($component))->getStatus() !== TCalendarEvent::STATUS_CANCELLED
			&& $event->getAttendeeStatus($email) !== null;
		$main = $this->_events[''] ?? null;
		if ($main !== null && (new TCalendarEvent($main))->getStatus() === TCalendarEvent::STATUS_CANCELLED) {
			return [];
		}
		$invited = array_filter($this->_events, $isInvited);
		if (isset($invited[''])) {
			$invited[''] = clone $invited[''];
			foreach (array_diff_key($this->_events, $invited) as $component) {
				$this->exclude($invited[''], $component);
			}
		}
		return array_map(fn (TICalComponent $component) => clone $component, $invited);
	}

	/**
	 * @param TICalComponent $main the whole event, to be changed.
	 * @param TICalComponent $occurrence the occurrence to leave out of it.
	 */
	private function exclude(TICalComponent $main, TICalComponent $occurrence): void
	{
		$id = $occurrence->getProperty('RECURRENCE-ID');
		$start = $main->getProperty('DTSTART');
		if ($id === null || $start === null || $id->getParameter('RANGE') !== null) {
			return;
		}
		try {
			$main->addProperty(TICalProperty::dateTimes('EXDATE', $id->getDateTime()->withFormOf($start->getDateTime())));
		} catch (TException) {
			return; // An occurrence that cannot be read does not take place either.
		}
	}

	/**
	 * @param TInvitation $invitation what the attendee was told.
	 * @param int $now the time.
	 * @return array{cancel: TICalComponent[], request: TICalComponent[], sequence: int, digest: string, parts: string[], reset: bool} the VEVENTs of each message, and what to remember when they were sent. `reset` tells that an earlier answer no longer counts.
	 */
	public function build(TInvitation $invitation, int $now): array
	{
		$email = $invitation->getEmail();
		$invited = $this->getInvited($email);
		$parts = isset($invited['']) ? [''] : array_map(strval(...), array_keys($invited));
		$dropped = $parts === [''] ? [] : array_diff($invitation->getParts(), $parts);
		$sequence = $this->getSequence();
		if ($dropped !== []) {
			$sequence = max($sequence, $invitation->getSequence() + 1);
		}
		$sequence = max($sequence, $invitation->getSequence());
		$digest = $invited === [] ? '' : $this->createDigest($invited);
		$needsAnswer = array_filter($invited, fn (TICalComponent $component) => (new TCalendarEvent($component))->getAttendeeStatus($email) === 'NEEDS-ACTION') !== [];
		$reset = $invitation->getReplied() !== null && $needsAnswer;
		$request = $dropped === [] && !$reset && $digest === $invitation->getDigest() ? [] : $invited;
		$stamp = TICalDateTime::fromTimestamp($now);
		return [
			'cancel' => array_values(array_map(fn (string $part) => $this->createCancel($part, $email, $sequence, $stamp), $dropped)),
			'request' => array_values(array_map(fn (TICalComponent $component) => $this->finish($component, $email, $sequence, $stamp), $request)),
			'sequence' => $sequence, 'digest' => $digest, 'parts' => $parts, 'reset' => $reset,
		];
	}

	/**
	 * @return int the highest SEQUENCE of the event.
	 */
	public function getSequence(): int
	{
		return max(0, 0, ...array_values(array_map(fn (TICalComponent $component) => (new TCalendarEvent($component))->getSequence(), $this->_events)));
	}

	/**
	 * @param non-empty-array<string, TICalComponent> $components the VEVENTs.
	 * @return string a hash of what they say, but for what need not be told again.
	 */
	private function createDigest(array $components): string
	{
		$writer = new TICalWriter();
		$texts = array_map(fn (TICalComponent $component) => $writer->write((clone $component)->setComponents([])->removeProperties(...self::UNIMPORTANT)), $components);
		return hash('sha256', implode('', $texts));
	}

	/**
	 * @param TICalComponent $component a copy of a VEVENT.
	 * @param string $email the address of the recipient.
	 * @param int $sequence the least SEQUENCE.
	 * @param TICalDateTime $stamp the time of the message.
	 * @return TICalComponent the VEVENT for the recipient.
	 */
	private function finish(TICalComponent $component, string $email, int $sequence, TICalDateTime $stamp): TICalComponent
	{
		$attendees = $component->getProperties('ATTENDEE');
		$component->setComponents([])->removeProperties('ATTENDEE', 'REQUEST-STATUS');
		foreach ($attendees as $attendee) {
			$isRecipient = self::isAddress($attendee, $email);
			if ($isRecipient) {
				$status = $attendee->getParameter('PARTSTAT') ?? 'NEEDS-ACTION';
				$attendee = $attendee->withParameter('PARTSTAT', $status)->withParameter('RSVP', 'TRUE');
			}
			if ($isRecipient || $this->showAttendees) {
				$component->addProperty($attendee);
			}
		}
		$component->setProperty(new TICalProperty('SEQUENCE', (string) $sequence));
		return $component->setProperty(TICalProperty::dateTimes('DTSTAMP', $stamp));
	}

	/**
	 * @param string $part what is cancelled.
	 * @param string $email the address of the recipient.
	 * @param int $sequence the SEQUENCE.
	 * @param TICalDateTime $stamp the time of the message.
	 * @return TICalComponent the VEVENT that cancels it.
	 */
	private function createCancel(string $part, string $email, int $sequence, TICalDateTime $stamp): TICalComponent
	{
		$source = $this->_events[$part] ?? $this->_events[''] ?? array_values($this->_events)[0];
		$cancel = new TICalComponent('VEVENT');
		foreach (['UID', 'ORGANIZER', 'SUMMARY'] as $name) {
			if (($property = $source->getProperty($name)) !== null) {
				$cancel->addProperty($property);
			}
		}
		$isSame = self::getPart($source) === $part;
		foreach ($isSame ? ['DTSTART', 'DTEND', 'DURATION', 'LOCATION'] : [] as $name) {
			if (($property = $source->getProperty($name)) !== null) {
				$cancel->addProperty($property);
			}
		}
		$id = $part === '' ? null : TICalProperty::tryParse($part);
		if ($id !== null) {
			$cancel->addProperty($id);
			if (!$isSame) {
				$cancel->addProperty(new TICalProperty('DTSTART', $id->getRawValue(), array_filter(['TZID' => $id->getParameter('TZID'), 'VALUE' => $id->getParameter('VALUE')])));
			}
		}
		$attendee = array_values(array_filter($source->getProperties('ATTENDEE'), fn (TICalProperty $property) => self::isAddress($property, $email)))[0] ?? null;
		if ($attendee === null) {
			$event = new TCalendarEvent($cancel);
			$event->addAttendee($email);
		} else {
			$cancel->addProperty($attendee);
		}
		$isCancelled = fn (?TICalComponent $event) => $event !== null && (new TCalendarEvent($event))->getStatus() === TCalendarEvent::STATUS_CANCELLED;
		if ($isCancelled($this->_events[''] ?? null) || $isCancelled($this->_events[$part] ?? null)) {
			// RFC 5546 section 3.2.5 leaves it out for one who is no longer invited.
			$cancel->addProperty(new TICalProperty('STATUS', TCalendarEvent::STATUS_CANCELLED));
		}
		$cancel->addProperty(new TICalProperty('SEQUENCE', (string) $sequence));
		return $cancel->addProperty(TICalProperty::dateTimes('DTSTAMP', $stamp));
	}

	/**
	 * Prepares the change of an event that has an organizer. An answer the new event does not
	 * have is taken from the old one. SEQUENCE grows when the times or the status change, or
	 * somebody is no longer invited. When the times change, all have to answer again.
	 * @param TICalComponent[] $components the new VEVENTs, which are changed.
	 * @param TICalComponent[] $old the stored ones.
	 */
	public static function revise(array $components, array $old): void
	{
		$previous = [];
		foreach ($old as $component) {
			$previous[self::getPart($component)] = $component;
		}
		if ($previous === [] || array_filter($components, fn (TICalComponent $component) => $component->getProperty('ORGANIZER') !== null) === []) {
			return;
		}
		$changed = array_diff(array_keys($previous), array_map(self::getPart(...), $components)) !== [];
		foreach ($components as $component) {
			$before = $previous[self::getPart($component)] ?? null;
			$source = $before ?? $previous[''] ?? null;
			$isMoved = $before === null ? self::isMoved($component, $source) : self::describe($component, self::TIMES) !== self::describe($before, self::TIMES);
			$status = fn (?TICalComponent $event) => $event === null ? null : (new TCalendarEvent($event))->getStatus() ?? TCalendarEvent::STATUS_CONFIRMED;
			$changed = $changed || $isMoved || $before === null || $status($component) !== $status($before) || self::describe($component, ['EXDATE']) !== self::describe($before, ['EXDATE']);
			$changed = self::reviseAttendees($component, $source, $isMoved) || $changed;
		}
		$sequence = fn (array $events) => max(0, 0, ...array_values(array_map(fn (TICalComponent $event) => (new TCalendarEvent($event))->getSequence(), $events)));
		$last = $sequence($previous);
		$next = max($sequence($components), $last + ($changed ? 1 : 0));
		if ($next > 0) {
			foreach ($components as $component) {
				$component->setProperty(new TICalProperty('SEQUENCE', (string) $next));
			}
		}
	}

	/**
	 * @param TICalComponent $component the new VEVENT, which is changed.
	 * @param ?TICalComponent $source the stored one its answers come from.
	 * @param bool $isMoved whether the answers no longer count.
	 * @return bool whether somebody is no longer invited.
	 */
	private static function reviseAttendees(TICalComponent $component, ?TICalComponent $source, bool $isMoved): bool
	{
		$answers = [];
		foreach ($source?->getProperties('ATTENDEE') ?? [] as $attendee) {
			$answers[self::getKey($attendee)] = $attendee->getParameter('PARTSTAT');
		}
		$organizer = $component->getProperty('ORGANIZER');
		$attendees = $component->getProperties('ATTENDEE');
		$component->removeProperties('ATTENDEE');
		foreach ($attendees as $attendee) {
			$key = self::getKey($attendee);
			$status = strtoupper($attendee->getParameter('PARTSTAT') ?? 'NEEDS-ACTION');
			if (array_key_exists($key, $answers) && ($organizer === null || $key !== self::getKey($organizer))) {
				if ($isMoved && $status !== 'NEEDS-ACTION') {
					$attendee = $attendee->withParameter('PARTSTAT', 'NEEDS-ACTION');
				} elseif (!$isMoved && $status === 'NEEDS-ACTION' && $answers[$key] !== null) {
					$attendee = $attendee->withParameter('PARTSTAT', $answers[$key]);
				}
			}
			unset($answers[$key]);
			$component->addProperty($attendee);
		}
		return $answers !== [];
	}

	/**
	 * @param TICalComponent $occurrence a changed occurrence that is new.
	 * @param ?TICalComponent $main the whole event.
	 * @return bool whether it takes place at another time than by the rule.
	 */
	private static function isMoved(TICalComponent $occurrence, ?TICalComponent $main): bool
	{
		$length = function (TICalComponent $component): int {
			$event = new TCalendarEvent($component);
			return (int) $event->getEnd()?->getTimestamp() - (int) $event->getStart()?->getTimestamp();
		};
		$event = new TCalendarEvent($occurrence);
		try {
			return $main === null || $event->getStart()?->getTimestamp() !== $event->getRecurrenceId()?->getTimestamp() || $length($occurrence) !== $length($main);
		} catch (TException) {
			return true;
		}
	}

	/**
	 * @param TICalComponent $component a VEVENT.
	 * @param string[] $names the names of properties.
	 * @return string[] these properties in a fixed order.
	 */
	private static function describe(TICalComponent $component, array $names): array
	{
		$lines = array_merge(...array_map(fn (string $name) => array_map(strval(...), $component->getProperties($name)), $names));
		sort($lines);
		return $lines;
	}

	/**
	 * Writes an answer into an event.
	 * @param TICalComponent $calendar the VCALENDAR, which is changed.
	 * @param string $email the address of the attendee.
	 * @param string $status the answer.
	 * @param ?TICalComponent $only the VEVENT of the calendar it is for, or null for all.
	 */
	public static function answer(TICalComponent $calendar, string $email, string $status, ?TICalComponent $only = null): void
	{
		foreach ($only === null ? $calendar->getComponents('VEVENT') : [$only] as $event) {
			$attendees = $event->getProperties('ATTENDEE');
			$event->removeProperties('ATTENDEE');
			foreach ($attendees as $attendee) {
				$event->addProperty(self::isAddress($attendee, $email) ? $attendee->withParameter('PARTSTAT', $status)->withParameter('RSVP', null) : $attendee);
			}
		}
	}

	/**
	 * @param TICalProperty $property an ATTENDEE.
	 * @param string $email an address in lower case.
	 * @return bool whether the property has the address.
	 */
	private static function isAddress(TICalProperty $property, string $email): bool
	{
		return self::getKey($property) === $email;
	}

	/**
	 * @param TICalProperty $property an ATTENDEE or ORGANIZER.
	 * @return string its address in lower case.
	 */
	private static function getKey(TICalProperty $property): string
	{
		return mb_strtolower(TCalendarEvent::readAddress($property), 'UTF-8');
	}
}
