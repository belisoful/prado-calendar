<?php

/**
 * TCalendarEvent class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalDuration;
use Belisoful\Prado\Util\Calendar\ICal\TICalPeriod;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceRule;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\TComponent;
use Prado\TPropertyValue;

/**
 * TCalendarEvent class.
 *
 * An event, with the changed occurrences of a repeating one.
 * ```php
 * $event = new TCalendarEvent();
 * $event->setUid('review-42@example.com');
 * $event->setSummary('Weekly review');
 * $event->setStart(new DateTimeImmutable('2027-01-11 09:00', new DateTimeZone('Europe/Berlin')));
 * $event->setDuration('PT1H');
 * $event->setRecurrenceRule('FREQ=WEEKLY;BYDAY=MO');
 *
 * $moved = $event->createOverride(new DateTimeImmutable('2027-02-01 09:00', new DateTimeZone('Europe/Berlin')));
 * $moved->setLocation('Room 4');
 * ```
 *
 * ## The UID
 * Calendar programs recognize an event by its UID. An event that is published again needs the
 * UID it had before, or each refresh adds a copy of it. Store the UID, or derive it from a key
 * of the record. An event without one gets a random UUID, which suits an event sent once.
 *
 * ## Times
 * Give a repeating event a start in a named zone, not in UTC or with an offset, so that it
 * stays at the same local time all year. {@see setDays} makes an all-day event.
 *
 * What the event does not know stays in {@see getComponent Component} and is written back.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TCalendarEvent extends TComponent
{
	public const STATUS_TENTATIVE = 'TENTATIVE';
	public const STATUS_CONFIRMED = 'CONFIRMED';
	public const STATUS_CANCELLED = 'CANCELLED';

	public const CLASS_PUBLIC = 'PUBLIC';
	public const CLASS_PRIVATE = 'PRIVATE';
	public const CLASS_CONFIDENTIAL = 'CONFIDENTIAL';

	private TICalComponent $_component;

	/** @var TCalendarEvent[] */
	private array $_overrides = [];

	/**
	 * @param ?TICalComponent $component the VEVENT to work on, or null for a new one.
	 * @throws TInvalidDataValueException when the component is not a VEVENT.
	 */
	public function __construct(?TICalComponent $component = null)
	{
		$component ??= new TICalComponent('VEVENT');
		if ($component->getName() !== 'VEVENT') {
			throw new TInvalidDataValueException('calendar_event_component_invalid', $component->getName());
		}
		$this->_component = $component;
		parent::__construct();
	}

	/**
	 * Copies the VEVENT and the overrides too.
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_component = clone $this->_component;
		$this->_overrides = array_map(fn (self $event) => clone $event, $this->_overrides);
	}

	/**
	 * Reads the events of a calendar. The changed occurrences of an event are its overrides;
	 * those whose event is not in the calendar are events of their own.
	 * @param TICalComponent $calendar the VCALENDAR.
	 * @return TCalendarEvent[] the events in order.
	 */
	public static function fromCalendar(TICalComponent $calendar): array
	{
		$events = $masters = $overrides = [];
		foreach ($calendar->getComponents('VEVENT') as $component) {
			$event = new self($component);
			$uid = $component->getText('UID');
			if ($uid !== null && $component->getProperty('RECURRENCE-ID') !== null) {
				$overrides[] = [$uid, $event];
			} else {
				$events[] = $event;
				if ($uid !== null) {
					$masters[$uid] ??= $event;
				}
			}
		}
		foreach ($overrides as [$uid, $event]) {
			if (isset($masters[$uid])) {
				$masters[$uid]->_overrides[] = $event;
			} else {
				$events[] = $event;
			}
		}
		return $events;
	}

	/**
	 * @return TICalComponent the VEVENT this event works on, for properties without a method here.
	 */
	public function getComponent(): TICalComponent
	{
		return $this->_component;
	}

	/**
	 * @return string the UID. An event without one gets a random UUID and keeps it.
	 */
	public function getUid(): string
	{
		$uid = $this->_component->getText('UID') ?? '';
		if ($uid === '') {
			$bytes = random_bytes(16);
			$bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
			$bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);
			$uid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
			$this->setUid($uid);
		}
		return $uid;
	}

	/**
	 * @param string $value the UID: unique in the world, and the same each time the event is published.
	 * @throws TInvalidDataValueException when the value is empty.
	 */
	public function setUid($value): void
	{
		$value = TPropertyValue::ensureString($value);
		if (trim($value) === '') {
			throw new TInvalidDataValueException('calendar_event_uid_required');
		}
		$this->_component->setProperty(TICalProperty::text('UID', $value));
	}

	/**
	 * @return ?string the title.
	 */
	public function getSummary(): ?string
	{
		return $this->_component->getText('SUMMARY');
	}

	/**
	 * @param ?string $value the title, plain text.
	 */
	public function setSummary($value): void
	{
		$this->setText('SUMMARY', $value);
	}

	/**
	 * @return ?string the description, plain text. Encode it for display when it comes from a file.
	 */
	public function getDescription(): ?string
	{
		return $this->_component->getText('DESCRIPTION');
	}

	/**
	 * @param ?string $value the description, plain text.
	 */
	public function setDescription($value): void
	{
		$this->setText('DESCRIPTION', $value);
	}

	/**
	 * @return ?string the place.
	 */
	public function getLocation(): ?string
	{
		return $this->_component->getText('LOCATION');
	}

	/**
	 * @param ?string $value the place, plain text.
	 */
	public function setLocation($value): void
	{
		$this->setText('LOCATION', $value);
	}

	/**
	 * @return ?string the address of a page about the event. One from a file can have any scheme, `javascript` included.
	 */
	public function getUrl(): ?string
	{
		return $this->_component->getProperty('URL')?->getRawValue();
	}

	/**
	 * @param ?string $value the address of a page about the event.
	 * @throws TInvalidDataValueException when the value is not an absolute address.
	 */
	public function setUrl($value): void
	{
		$value = TPropertyValue::ensureString($value);
		if ($value === '') {
			$this->_component->removeProperties('URL');
			return;
		}
		if (!preg_match('/^[a-z][a-z0-9+.-]*:[^\s\x00-\x1F\x7F]+$/Di', $value)) {
			throw new TInvalidDataValueException('calendar_event_url_invalid', mb_strimwidth(mb_scrub($value, 'UTF-8'), 0, 80, '…', 'UTF-8'));
		}
		$this->_component->setProperty(new TICalProperty('URL', $value));
	}

	/**
	 * @return string[] the categories.
	 */
	public function getCategories(): array
	{
		return array_merge(...array_map(fn (TICalProperty $property) => $property->getTexts(), $this->_component->getProperties('CATEGORIES')));
	}

	/**
	 * @param string[] $value the categories.
	 */
	public function setCategories(array $value): void
	{
		$this->_component->removeProperties('CATEGORIES');
		if ($value !== []) {
			$this->_component->addProperty((new TICalProperty('CATEGORIES'))->withTexts($value));
		}
	}

	/**
	 * @return ?string {@see STATUS_TENTATIVE}, {@see STATUS_CONFIRMED}, {@see STATUS_CANCELLED}, or null.
	 */
	public function getStatus(): ?string
	{
		$value = $this->_component->getText('STATUS');
		return $value === null ? null : strtoupper($value);
	}

	/**
	 * @param ?string $value one of the `STATUS` constants, or null.
	 */
	public function setStatus($value): void
	{
		$this->setChoice('STATUS', $value, [self::STATUS_TENTATIVE, self::STATUS_CONFIRMED, self::STATUS_CANCELLED]);
	}

	/**
	 * @return string who may see the event: {@see CLASS_PUBLIC}, {@see CLASS_PRIVATE}, {@see CLASS_CONFIDENTIAL}, or a value of the file.
	 */
	public function getClassification(): string
	{
		return strtoupper($this->_component->getText('CLASS') ?? self::CLASS_PUBLIC);
	}

	/**
	 * @param ?string $value one of the `CLASS` constants, or null for public.
	 */
	public function setClassification($value): void
	{
		$this->setChoice('CLASS', $value, [self::CLASS_PUBLIC, self::CLASS_PRIVATE, self::CLASS_CONFIDENTIAL]);
	}

	/**
	 * @return bool whether the event leaves its time free. Default false: the time is busy.
	 */
	public function getTransparent(): bool
	{
		return strtoupper($this->_component->getText('TRANSP') ?? '') === 'TRANSPARENT';
	}

	/**
	 * @param bool|string $value whether the event leaves its time free.
	 */
	public function setTransparent($value): void
	{
		$this->_component->setProperty(new TICalProperty('TRANSP', TPropertyValue::ensureBoolean($value) ? 'TRANSPARENT' : 'OPAQUE'));
	}

	/**
	 * @return int the revision number, which grows when the time or place changes. Default 0.
	 */
	public function getSequence(): int
	{
		return max(0, (int) $this->_component->getText('SEQUENCE'));
	}

	/**
	 * @param int|string $value the revision number.
	 */
	public function setSequence($value): void
	{
		$this->_component->setProperty(new TICalProperty('SEQUENCE', (string) max(0, TPropertyValue::ensureInteger($value))));
	}

	/**
	 * @throws TInvalidDataValueException when the file has an invalid value.
	 * @return ?TICalDateTime when the record of the event was made.
	 */
	public function getCreated(): ?TICalDateTime
	{
		return $this->_component->getProperty('CREATED')?->getDateTime();
	}

	/**
	 * @param ?\DateTimeInterface $value when the record of the event was made.
	 */
	public function setCreated(?\DateTimeInterface $value): void
	{
		$this->setInstant('CREATED', $value);
	}

	/**
	 * @throws TInvalidDataValueException when the file has an invalid value.
	 * @return ?TICalDateTime when the event last changed.
	 */
	public function getLastModified(): ?TICalDateTime
	{
		return $this->_component->getProperty('LAST-MODIFIED')?->getDateTime();
	}

	/**
	 * @param ?\DateTimeInterface $value when the event last changed. It is also the DTSTAMP of a published event.
	 */
	public function setLastModified(?\DateTimeInterface $value): void
	{
		$this->setInstant('LAST-MODIFIED', $value);
	}

	/**
	 * @throws TInvalidDataValueException when the file has an invalid value.
	 * @return ?TICalDateTime the start.
	 */
	public function getStart(): ?TICalDateTime
	{
		return $this->_component->getProperty('DTSTART')?->getDateTime();
	}

	/**
	 * @param \DateTimeInterface|string|TICalDateTime $value the start: a time, or the text of a day such as `2027-01-11`.
	 */
	public function setStart(\DateTimeInterface|string|TICalDateTime $value): void
	{
		$this->_component->setProperty(TICalProperty::dateTimes('DTSTART', TICalDateTime::ensure($value)));
	}

	/**
	 * Finds the end from DTEND or DURATION. Without either, a whole day lasts one day and a
	 * time lasts no time.
	 * @param ?TCalendarTimeZoneResolver $zones the zones, or null for the system zones with UTC as the default.
	 * @throws TInvalidDataValueException when the file has an invalid value.
	 * @return ?TICalDateTime the end, which is not part of the event: a one day event ends on the next day.
	 */
	public function getEnd(?TCalendarTimeZoneResolver $zones = null): ?TICalDateTime
	{
		$end = $this->_component->getProperty('DTEND');
		if ($end !== null) {
			return $end->getDateTime();
		}
		$start = $this->getStart();
		if ($start === null) {
			return null;
		}
		$duration = $this->getDuration() ?? new TICalDuration($start->getIsDate() ? 1 : 0);
		return TICalPeriod::addDuration($start, $duration, $zones);
	}

	/**
	 * Sets the end, in place of a duration.
	 * @param \DateTimeInterface|string|TICalDateTime $value the first moment after the event. For an all-day event this is the day after the last; {@see setDays} takes the last day itself.
	 */
	public function setEnd(\DateTimeInterface|string|TICalDateTime $value): void
	{
		$this->_component->removeProperties('DURATION');
		$this->_component->setProperty(TICalProperty::dateTimes('DTEND', TICalDateTime::ensure($value)));
	}

	/**
	 * @throws TInvalidDataValueException when the file has an invalid value.
	 * @return ?TICalDuration the duration, or null when the event has an end instead, or neither.
	 */
	public function getDuration(): ?TICalDuration
	{
		return $this->_component->getProperty('DURATION')?->getDuration();
	}

	/**
	 * Sets the length, in place of an end.
	 * @param string|TICalDuration $value the length, such as `PT1H30M`.
	 */
	public function setDuration(string|TICalDuration $value): void
	{
		$this->_component->removeProperties('DTEND');
		$this->_component->setProperty(new TICalProperty('DURATION', (string) TICalDuration::ensure($value)));
	}

	/**
	 * Makes the event last whole days.
	 * @param \DateTimeInterface|string $first the first day, such as `2027-01-11`.
	 * @param null|\DateTimeInterface|string $last the last day, or null for the first.
	 */
	public function setDays(\DateTimeInterface|string $first, null|\DateTimeInterface|string $last = null): void
	{
		$this->setStart(TICalDateTime::date($first));
		$this->setEnd(TICalDateTime::date($last ?? $first)->shift(1));
	}

	/**
	 * @return bool whether the event lasts whole days.
	 */
	public function getAllDay(): bool
	{
		return $this->getStart()?->getIsDate() ?? false;
	}

	/**
	 * @throws TInvalidDataValueException when the file has an invalid value.
	 * @return ?TRecurrenceRule the rule by which the event repeats, or null.
	 */
	public function getRecurrenceRule(): ?TRecurrenceRule
	{
		return $this->_component->getProperty('RRULE')?->getRecurrenceRule();
	}

	/**
	 * @param null|string|TRecurrenceRule $value the rule by which the event repeats, or null.
	 * @throws TInvalidDataValueException when the rule is invalid.
	 */
	public function setRecurrenceRule(null|string|TRecurrenceRule $value): void
	{
		if ($value === null || $value === '') {
			$this->_component->removeProperties('RRULE');
		} else {
			$this->_component->setProperty(new TICalProperty('RRULE', (string) TRecurrenceRule::ensure($value)));
		}
	}

	/**
	 * Leaves out one occurrence.
	 * @param \DateTimeInterface|string|TICalDateTime $value the start of the occurrence. The text of a day means that day at the event's time.
	 */
	public function addExceptionDate(\DateTimeInterface|string|TICalDateTime $value): void
	{
		$this->_component->addProperty(TICalProperty::dateTimes('EXDATE', TICalDateTime::ensure($value)));
	}

	/**
	 * Adds an occurrence the rule does not make.
	 * @param \DateTimeInterface|string|TICalDateTime $value the start of the occurrence. The text of a day means that day at the event's time.
	 */
	public function addRecurrenceDate(\DateTimeInterface|string|TICalDateTime $value): void
	{
		$this->_component->addProperty(TICalProperty::dateTimes('RDATE', TICalDateTime::ensure($value)));
	}

	/**
	 * @throws TInvalidDataValueException when the file has an invalid value.
	 * @return ?TICalDateTime for a changed occurrence, the start it had by the rule; otherwise null.
	 */
	public function getRecurrenceId(): ?TICalDateTime
	{
		return $this->_component->getProperty('RECURRENCE-ID')?->getDateTime();
	}

	/**
	 * Makes a changed occurrence: a copy of this event at one of its starts, to be changed by
	 * the caller. It belongs to this event and is published with it.
	 * @param \DateTimeInterface|string|TICalDateTime $start the start of the occurrence by the rule. The text of a day means that day at the event's time.
	 * @throws TInvalidDataValueException when this event has no start.
	 * @return self the changed occurrence.
	 */
	public function createOverride(\DateTimeInterface|string|TICalDateTime $start): self
	{
		$first = $this->requireStart();
		$start = TICalDateTime::ensure($start)->withFormOf($first);
		$override = new self(clone $this->_component);
		$override->_component->removeProperties('RRULE', 'RDATE', 'EXDATE', 'RECURRENCE-ID');
		$override->_component->addProperty(TICalProperty::dateTimes('RECURRENCE-ID', $start));
		$override->setStart($start);
		if ($this->_component->getProperty('DTEND') !== null && ($end = $this->getEnd()) !== null) {
			$length = $end->getTimestamp() - $first->getTimestamp();
			$override->setEnd($start->getIsDate() || $start->getTimeZoneId() === null
				? $start->shift($start->getIsDate() ? intdiv($length, 86400) : 0, $length)->withFormOf($end)
				: TICalDateTime::fromTimestamp($start->getTimestamp() + $length)->withFormOf($end));
		}
		$override->setUid($this->getUid());
		$this->_overrides[] = $override;
		return $override;
	}

	/**
	 * @return TCalendarEvent[] the changed occurrences.
	 */
	public function getOverrides(): array
	{
		return $this->_overrides;
	}

	/**
	 * @return ?string the email address of the organizer, or null.
	 */
	public function getOrganizer(): ?string
	{
		$property = $this->_component->getProperty('ORGANIZER');
		return $property === null ? null : self::readAddress($property);
	}

	/**
	 * @param ?string $email the email address of the organizer, or null.
	 * @param ?string $name the name to show.
	 * @throws TInvalidDataValueException when the address is invalid.
	 */
	public function setOrganizer(?string $email, ?string $name = null): void
	{
		if ($email === null || $email === '') {
			$this->_component->removeProperties('ORGANIZER');
		} else {
			$this->_component->setProperty($this->createAddress('ORGANIZER', $email, $name));
		}
	}

	/**
	 * @return string[] the email addresses of the attendees.
	 */
	public function getAttendees(): array
	{
		return array_map(self::readAddress(...), $this->_component->getProperties('ATTENDEE'));
	}

	/**
	 * @param string $email the email address of an attendee, in any case.
	 * @return ?string the answer: NEEDS-ACTION, ACCEPTED, TENTATIVE, DECLINED or another value of the file; null when the event does not list the attendee.
	 * @since 0.4.0
	 */
	public function getAttendeeStatus(string $email): ?string
	{
		$email = mb_strtolower($email, 'UTF-8');
		foreach ($this->_component->getProperties('ATTENDEE') as $property) {
			if (mb_strtolower(self::readAddress($property), 'UTF-8') === $email) {
				return strtoupper($property->getParameter('PARTSTAT') ?? 'NEEDS-ACTION');
			}
		}
		return null;
	}

	/**
	 * Lists an attendee. This invites nobody: it only writes who takes part. A feed leaves
	 * attendees out unless told otherwise.
	 * @param string $email the email address.
	 * @param ?string $name the name to show.
	 * @throws TInvalidDataValueException when the address is invalid.
	 */
	public function addAttendee(string $email, ?string $name = null): void
	{
		$this->_component->addProperty($this->createAddress('ATTENDEE', $email, $name));
	}

	/**
	 * Adds a reminder that shows a message. Many calendar programs ignore the reminders of a
	 * calendar somebody subscribes to.
	 * @param string|TICalDuration $before how long before the start, such as `PT15M`.
	 * @param ?string $text the message, or null for the title.
	 */
	public function addReminder(string|TICalDuration $before, ?string $text = null): void
	{
		$alarm = new TICalComponent('VALARM');
		$alarm->addProperty(new TICalProperty('ACTION', 'DISPLAY'));
		$alarm->addProperty(new TICalProperty('TRIGGER', (string) TICalDuration::ensure($before)->negate()));
		$alarm->addProperty(TICalProperty::text('DESCRIPTION', $text ?? $this->getSummary() ?? ''));
		$this->_component->addComponent($alarm);
	}

	/**
	 * Makes the VEVENT components to publish: this event, then its changed occurrences. They
	 * are copies with a UID, a DTSTAMP, and with UNTIL, EXDATE and RDATE in the form of the
	 * start. The DTSTAMP is the time of the last change, or now when that is not known.
	 * @throws TInvalidDataValueException when the event has no start, or ends before it.
	 * @return non-empty-list<TICalComponent> the VEVENT components.
	 */
	public function toComponents(): array
	{
		$start = $this->requireStart();
		$component = clone $this->_component;
		$component->setProperty(TICalProperty::text('UID', $this->getUid()));
		if ($component->getProperty('DTSTAMP') === null) {
			$stamp = $this->getLastModified() ?? TICalDateTime::fromTimestamp(time());
			$component->addProperty(TICalProperty::dateTimes('DTSTAMP', TICalDateTime::fromTimestamp($stamp->getTimestamp())));
		}
		$this->checkLength($start);
		$rule = $this->getRecurrenceRule();
		if ($rule?->getUntil() !== null) {
			$component->setProperty(new TICalProperty('RRULE', (string) $rule->withUntilFor($start)));
		}
		foreach (['RDATE', 'EXDATE'] as $name) {
			$properties = $component->getProperties($name);
			$component->removeProperties($name);
			foreach ($properties as $property) {
				if (strtoupper($property->getParameter('VALUE') ?? '') === 'PERIOD') {
					$component->addProperty($property);
					continue;
				}
				foreach ($property->getDateTimes() as $value) {
					$component->addProperty(TICalProperty::dateTimes($name, $value->withFormOf($start)));
				}
			}
		}
		$components = [$component];
		foreach ($this->_overrides as $override) {
			$override->setUid($this->getUid());
			array_push($components, ...$override->toComponents());
		}
		return $components;
	}

	/**
	 * @throws TInvalidDataValueException when there is no start.
	 * @return TICalDateTime the start.
	 */
	private function requireStart(): TICalDateTime
	{
		$start = $this->getStart();
		if ($start === null) {
			throw new TInvalidDataValueException('calendar_event_start_required', $this->getSummary() ?? '');
		}
		return $start;
	}

	/**
	 * @param TICalDateTime $start the start.
	 * @throws TInvalidDataValueException when the event ends before it starts, or only one end is a whole day.
	 */
	private function checkLength(TICalDateTime $start): void
	{
		$duration = $this->getDuration();
		$end = $this->_component->getProperty('DTEND')?->getDateTime();
		if (($end !== null && $end->getIsDate() !== $start->getIsDate()) || ($duration !== null && $start->getIsDate() && $duration->getSeconds() !== 0)) {
			throw new TInvalidDataValueException('calendar_event_end_form', $this->getSummary() ?? '');
		}
		$early = $end !== null && ($start->getIsDate() ? $end->getDay() <= $start->getDay() : $end->getTimestamp() < $start->getTimestamp());
		if ($early || ($duration !== null && $duration->getIsNegative() && !$duration->getIsZero())) {
			throw new TInvalidDataValueException('calendar_event_end_early', $this->getSummary() ?? '');
		}
	}

	/**
	 * @param string $name the property name.
	 * @param mixed $value the plain text; null or the empty text removes the property.
	 */
	private function setText(string $name, mixed $value): void
	{
		$value = TPropertyValue::ensureString($value);
		if ($value === '') {
			$this->_component->removeProperties($name);
		} else {
			$this->_component->setProperty(TICalProperty::text($name, $value));
		}
	}

	/**
	 * @param string $name the property name.
	 * @param mixed $value the value; null or the empty text removes the property.
	 * @param string[] $choices the values allowed.
	 * @throws TInvalidDataValueException when the value is not allowed.
	 */
	private function setChoice(string $name, mixed $value, array $choices): void
	{
		$value = strtoupper(TPropertyValue::ensureString($value));
		if ($value !== '' && !in_array($value, $choices, true)) {
			throw new TInvalidDataValueException('calendar_event_choice_invalid', $name, mb_strimwidth(mb_scrub($value, 'UTF-8'), 0, 40, '…', 'UTF-8'), implode(', ', $choices));
		}
		$this->setText($name, $value);
	}

	/**
	 * @param string $name the property name.
	 * @param ?\DateTimeInterface $value the instant, or null to remove the property.
	 */
	private function setInstant(string $name, ?\DateTimeInterface $value): void
	{
		if ($value === null) {
			$this->_component->removeProperties($name);
		} else {
			$this->_component->setProperty(TICalProperty::dateTimes($name, TICalDateTime::fromTimestamp($value->getTimestamp())));
		}
	}

	/**
	 * @param string $property the property name.
	 * @param string $email the email address.
	 * @param ?string $name the name to show.
	 * @throws TInvalidDataValueException when the address is invalid.
	 * @return TICalProperty the property.
	 */
	private function createAddress(string $property, string $email, ?string $name): TICalProperty
	{
		if (!mb_check_encoding($email, 'UTF-8') || !preg_match('/^[^\s\x00-\x1F\x7F<>"(),:;@\[\\\\\]]+@[^\s\x00-\x1F\x7F<>"(),;@\\\\\/?#%]+$/D', $email)) {
			throw new TInvalidDataValueException('calendar_event_email_invalid', mb_strimwidth(mb_scrub($email, 'UTF-8'), 0, 80, '…', 'UTF-8'));
		}
		$address = 'mailto:' . strtr($email, ['%' => '%25', '?' => '%3F', '&' => '%26', '#' => '%23']);
		return new TICalProperty($property, $address, $name === null || $name === '' ? [] : ['CN' => $name]);
	}

	/**
	 * @param TICalProperty $property an ORGANIZER or ATTENDEE.
	 * @return string the email address, or the value when it is not a `mailto` address.
	 * @since 0.4.0
	 */
	public static function readAddress(TICalProperty $property): string
	{
		$value = $property->getRawValue();
		return strncasecmp($value, 'mailto:', 7) === 0 ? mb_scrub(rawurldecode(substr($value, 7)), 'UTF-8') : mb_scrub($value, 'UTF-8');
	}
}
