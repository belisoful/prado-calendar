<?php

/**
 * TRecurrenceRule class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Recurrence;

use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TRecurrenceRule class.
 *
 * An immutable RFC 5545 recurrence rule. A rule that exists is valid: reading one or changing
 * one raises an exception when the RFC does not allow the result.
 * ```php
 * $rule = TRecurrenceRule::fromString('FREQ=MONTHLY;BYDAY=-1FR;COUNT=12');
 * $rule = TRecurrenceRule::create(TRecurrenceFrequency::Weekly)->withByDay('MO', 'WE')->withInterval(2);
 * ```
 *
 * {@see MAX_COUNT} and {@see MAX_INTERVAL} are limits of this package, not of the RFC.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TRecurrenceRule implements \Stringable
{
	/** The largest COUNT accepted. */
	public const MAX_COUNT = 100000;

	/** The largest INTERVAL accepted. */
	public const MAX_INTERVAL = 100000;

	/** The days of the week, in ISO 8601 order. */
	public const WEEKDAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

	/** The lowest and highest value of each list part, and whether it may count from the end. */
	private const RANGES = [
		'BYSECOND' => [0, 60, false],
		'BYMINUTE' => [0, 59, false],
		'BYHOUR' => [0, 23, false],
		'BYMONTHDAY' => [1, 31, true],
		'BYYEARDAY' => [1, 366, true],
		'BYWEEKNO' => [1, 53, true],
		'BYMONTH' => [1, 12, false],
		'BYSETPOS' => [1, 366, true],
	];

	private int $_interval = 1;

	private ?int $_count = null;

	private ?TICalDateTime $_until = null;

	/** @var array<string, int[]> the numeric list parts by name. */
	private array $_lists = [];

	/** @var string[] the BYDAY values, such as `MO` and `-1FR`. */
	private array $_byDay = [];

	private string $_weekStart = 'MO';

	/**
	 * @param TRecurrenceFrequency $frequency how often the rule repeats.
	 */
	private function __construct(private TRecurrenceFrequency $frequency)
	{
	}

	/**
	 * @param TRecurrenceFrequency $frequency how often the rule repeats.
	 * @return self a rule that repeats without end.
	 */
	public static function create(TRecurrenceFrequency $frequency): self
	{
		return new self($frequency);
	}

	/**
	 * Reads the value of an RRULE.
	 * @param string $value the rule, such as `FREQ=WEEKLY;BYDAY=MO`.
	 * @throws TInvalidDataValueException when the RFC does not allow the rule, or it uses an extension such as RSCALE.
	 * @return self the rule.
	 */
	public static function fromString(string $value): self
	{
		$parts = [];
		// A trailing semicolon is a common mistake that changes nothing.
		foreach (explode(';', rtrim(strtoupper(trim($value)), ';'), 32) as $part) {
			[$name, $content] = explode('=', $part, 2) + [1 => ''];
			if (isset($parts[$name])) {
				throw new TInvalidDataValueException('calendar_rrule_part_repeated', $name);
			}
			if ($content === '') {
				throw self::invalid($name, $content);
			}
			$parts[$name] = $content;
		}
		$frequency = TRecurrenceFrequency::tryFrom($parts['FREQ'] ?? '');
		if ($frequency === null) {
			throw self::invalid('FREQ', $parts['FREQ'] ?? '');
		}
		unset($parts['FREQ']);
		$rule = new self($frequency);
		foreach ($parts as $name => $content) {
			$name = (string) $name;
			if (isset(self::RANGES[$name])) {
				$rule->_lists[$name] = self::ensureList($name, explode(',', $content));
			} elseif ($name === 'BYDAY') {
				$rule->_byDay = self::ensureDays(explode(',', $content));
			} elseif ($name === 'INTERVAL') {
				$rule->_interval = self::ensureNumber($name, $content, 1, self::MAX_INTERVAL);
			} elseif ($name === 'COUNT') {
				$rule->_count = self::ensureNumber($name, $content, 1, self::MAX_COUNT);
			} elseif ($name === 'UNTIL') {
				$rule->_until = TICalDateTime::fromString($content);
			} elseif ($name === 'WKST') {
				$rule->_weekStart = self::ensureWeekday($name, $content);
			} else {
				throw new TInvalidDataValueException('calendar_rrule_part_unknown', self::shorten($name));
			}
		}
		$rule->validate();
		return $rule;
	}

	/**
	 * @param self|string $value a rule, or its text.
	 * @return self the rule.
	 */
	public static function ensure(self|string $value): self
	{
		return is_string($value) ? self::fromString($value) : $value;
	}

	/**
	 * @return TRecurrenceFrequency how often the rule repeats.
	 */
	public function getFrequency(): TRecurrenceFrequency
	{
		return $this->frequency;
	}

	/**
	 * @return int the step between repeats; 2 with a weekly rule is every other week.
	 */
	public function getInterval(): int
	{
		return $this->_interval;
	}

	/**
	 * @return ?int how many occurrences there are, or null.
	 */
	public function getCount(): ?int
	{
		return $this->_count;
	}

	/**
	 * @return ?TICalDateTime the last moment an occurrence may start, or null.
	 */
	public function getUntil(): ?TICalDateTime
	{
		return $this->_until;
	}

	/**
	 * @return bool whether the rule ends.
	 */
	public function getIsBounded(): bool
	{
		return $this->_count !== null || $this->_until !== null;
	}

	/**
	 * @return string[] the days, such as `MO`, and `-1FR` for the last Friday.
	 */
	public function getByDay(): array
	{
		return $this->_byDay;
	}

	/**
	 * @param string $name a numeric list part: BYSECOND, BYMINUTE, BYHOUR, BYMONTHDAY, BYYEARDAY, BYWEEKNO, BYMONTH or BYSETPOS.
	 * @throws TInvalidDataValueException when there is no such part.
	 * @return int[] the values of the part.
	 */
	public function getList(string $name): array
	{
		$name = strtoupper($name);
		if (!isset(self::RANGES[$name])) {
			throw new TInvalidDataValueException('calendar_rrule_list_unknown', self::shorten($name));
		}
		return $this->_lists[$name] ?? [];
	}

	/**
	 * @return string the first day of the week, such as `MO`.
	 */
	public function getWeekStart(): string
	{
		return $this->_weekStart;
	}

	/**
	 * @param int $value the step between repeats.
	 * @return self the changed copy.
	 */
	public function withInterval(int $value): self
	{
		$copy = clone $this;
		$copy->_interval = self::ensureNumber('INTERVAL', $value, 1, self::MAX_INTERVAL);
		return $copy;
	}

	/**
	 * Ends the rule after a number of occurrences. This replaces an UNTIL.
	 * @param ?int $value how many occurrences there are, or null for no such end.
	 * @return self the changed copy.
	 */
	public function withCount(?int $value): self
	{
		$copy = clone $this;
		$copy->_count = $value === null ? null : self::ensureNumber('COUNT', $value, 1, self::MAX_COUNT);
		$copy->_until = $value === null ? $copy->_until : null;
		return $copy;
	}

	/**
	 * Ends the rule at a moment, which may itself be an occurrence. This replaces a COUNT.
	 * @param null|\DateTimeInterface|string|TICalDateTime $value the last moment, the text of a last day, or null for no such end.
	 * @return self the changed copy.
	 */
	public function withUntil(null|\DateTimeInterface|string|TICalDateTime $value): self
	{
		$copy = clone $this;
		$until = $value === null ? null : TICalDateTime::ensure($value);
		// A rule has no TZID, so a zoned time can only be written as its instant.
		$copy->_until = $until?->getTimeZoneId() !== null ? TICalDateTime::fromTimestamp($until->getTimestamp()) : $until;
		$copy->_count = $value === null ? $copy->_count : null;
		return $copy;
	}

	/**
	 * @param string ...$days the days, such as `MO`, and `-1FR` for the last Friday; none removes the part.
	 * @return self the changed copy.
	 */
	public function withByDay(string ...$days): self
	{
		$copy = clone $this;
		$copy->_byDay = self::ensureDays(array_map(strtoupper(...), array_values($days)));
		$copy->validate();
		return $copy;
	}

	/**
	 * @param string $name a numeric list part, as {@see getList} takes.
	 * @param int ...$values the values; none removes the part.
	 * @return self the changed copy.
	 */
	public function withList(string $name, int ...$values): self
	{
		$this->getList($name);
		$name = strtoupper($name);
		$copy = clone $this;
		$copy->_lists[$name] = self::ensureList($name, array_values($values));
		if ($copy->_lists[$name] === []) {
			unset($copy->_lists[$name]);
		}
		$copy->validate();
		return $copy;
	}

	/**
	 * @param string $value the first day of the week, such as `SU`.
	 * @return self the changed copy.
	 */
	public function withWeekStart(string $value): self
	{
		$copy = clone $this;
		$copy->_weekStart = self::ensureWeekday('WKST', strtoupper($value));
		return $copy;
	}

	/**
	 * Gives UNTIL the form RFC 5545 section 3.3.10 requires beside a DTSTART: a date beside a
	 * date, a floating time beside a floating time, and otherwise a UTC time. An UNTIL that is a
	 * day includes the whole of that day where the event is.
	 * @param TICalDateTime $start the DTSTART.
	 * @param ?TCalendarTimeZoneResolver $zones the zones, or null for the system zones with UTC as the default.
	 * @return self the rule, or a changed copy.
	 */
	public function withUntilFor(TICalDateTime $start, ?TCalendarTimeZoneResolver $zones = null): self
	{
		if ($this->_until === null) {
			return $this;
		}
		$until = $this->_until;
		if ($start->getIsDate()) {
			// The day a UTC time falls on is only known in UTC, as an all-day event has no zone.
			$until = $until->withFormOf($start, $zones);
		} else {
			if ($until->getIsDate()) {
				$until = TICalDateTime::fromString($until . 'T235959')->withFormOf($start, $zones);
			} else {
				$until = $until->withFormOf($start, $zones);
			}
			if ($until->getTimeZoneId() !== null) {
				$until = TICalDateTime::fromTimestamp($until->getTimestamp($zones));
			}
		}
		$copy = clone $this;
		$copy->_until = $until;
		return $copy;
	}

	/**
	 * @return string the RFC 5545 form.
	 */
	public function __toString(): string
	{
		$parts = ['FREQ=' . $this->frequency->value];
		if ($this->_until !== null) {
			$parts[] = 'UNTIL=' . $this->_until;
		}
		if ($this->_count !== null) {
			$parts[] = 'COUNT=' . $this->_count;
		}
		if ($this->_interval !== 1) {
			$parts[] = 'INTERVAL=' . $this->_interval;
		}
		foreach (['BYSECOND', 'BYMINUTE', 'BYHOUR', 'BYDAY', 'BYMONTHDAY', 'BYYEARDAY', 'BYWEEKNO', 'BYMONTH', 'BYSETPOS'] as $name) {
			$values = $name === 'BYDAY' ? $this->_byDay : $this->_lists[$name] ?? [];
			if ($values !== []) {
				$parts[] = $name . '=' . implode(',', $values);
			}
		}
		if ($this->_weekStart !== 'MO') {
			$parts[] = 'WKST=' . $this->_weekStart;
		}
		return implode(';', $parts);
	}

	/**
	 * Checks the parts against each other, as RFC 5545 section 3.3.10 lists.
	 * @throws TInvalidDataValueException when two parts do not go together.
	 */
	private function validate(): void
	{
		$frequency = $this->frequency;
		$refuse = function (string $name, string $with): void {
			throw new TInvalidDataValueException('calendar_rrule_combination', $name, $with);
		};
		if ($this->_count !== null && $this->_until !== null) {
			$refuse('COUNT', 'UNTIL');
		}
		if (preg_grep('/\d/', $this->_byDay)) {
			if ($frequency !== TRecurrenceFrequency::Monthly && $frequency !== TRecurrenceFrequency::Yearly) {
				$refuse('BYDAY', 'FREQ=' . $frequency->value);
			}
			if (isset($this->_lists['BYWEEKNO'])) {
				$refuse('BYDAY', 'BYWEEKNO');
			}
		}
		if (isset($this->_lists['BYMONTHDAY']) && $frequency === TRecurrenceFrequency::Weekly) {
			$refuse('BYMONTHDAY', 'FREQ=WEEKLY');
		}
		if (isset($this->_lists['BYYEARDAY']) && in_array($frequency, [TRecurrenceFrequency::Daily, TRecurrenceFrequency::Weekly, TRecurrenceFrequency::Monthly], true)) {
			$refuse('BYYEARDAY', 'FREQ=' . $frequency->value);
		}
		if (isset($this->_lists['BYWEEKNO']) && $frequency !== TRecurrenceFrequency::Yearly) {
			$refuse('BYWEEKNO', 'FREQ=' . $frequency->value);
		}
		if (isset($this->_lists['BYSETPOS']) && count($this->_lists) === 1 && $this->_byDay === []) {
			throw new TInvalidDataValueException('calendar_rrule_setpos_alone');
		}
	}

	/**
	 * @param string $name the part name.
	 * @param int|string $value the value.
	 * @param int $minimum the lowest value.
	 * @param int $maximum the highest value.
	 * @throws TInvalidDataValueException when the value is not an integer in the range.
	 * @return int the value.
	 */
	private static function ensureNumber(string $name, int|string $value, int $minimum, int $maximum): int
	{
		if (!preg_match('/^[+-]?\d{1,9}$/D', (string) $value) || (int) $value < $minimum || (int) $value > $maximum) {
			throw self::invalid($name, (string) $value);
		}
		return (int) $value;
	}

	/**
	 * @param string $name the part name.
	 * @param array<int|string> $values the values.
	 * @throws TInvalidDataValueException when a value is not an integer in the range of the part.
	 * @return int[] the values, each once.
	 */
	private static function ensureList(string $name, array $values): array
	{
		[$minimum, $maximum, $signed] = self::RANGES[$name];
		$list = [];
		foreach ($values as $value) {
			$number = self::ensureNumber($name, $value, $signed ? -$maximum : $minimum, $maximum);
			if ($number === 0 && $minimum > 0) {
				throw self::invalid($name, (string) $value);
			}
			$list[$number] = $number;
		}
		return array_values($list);
	}

	/**
	 * @param string[] $values the days in upper case.
	 * @throws TInvalidDataValueException when a value is not a day.
	 * @return string[] the days, each once.
	 */
	private static function ensureDays(array $values): array
	{
		$days = [];
		foreach ($values as $value) {
			if (!preg_match('/^(?:([+-]?)(\d{1,2}))?(MO|TU|WE|TH|FR|SA|SU)$/D', $value, $match)
				|| ($match[2] !== '' && ((int) $match[2] < 1 || (int) $match[2] > 53))) {
				throw self::invalid('BYDAY', $value);
			}
			$day = ($match[2] === '' ? '' : ($match[1] === '-' ? '-' : '') . (int) $match[2]) . $match[3];
			$days[$day] = $day;
		}
		return array_values($days);
	}

	/**
	 * @param string $name the part name.
	 * @param string $value the day in upper case.
	 * @throws TInvalidDataValueException when the value is not a day of the week.
	 * @return string the day.
	 */
	private static function ensureWeekday(string $name, string $value): string
	{
		if (!in_array($value, self::WEEKDAYS, true)) {
			throw self::invalid($name, $value);
		}
		return $value;
	}

	/**
	 * @param string $name the part name.
	 * @param string $value the refused value.
	 * @return TInvalidDataValueException the exception to throw.
	 */
	private static function invalid(string $name, string $value): TInvalidDataValueException
	{
		return new TInvalidDataValueException('calendar_rrule_part_invalid', self::shorten($name), self::shorten($value));
	}

	/**
	 * @param string $value text from the rule.
	 * @return string the text, short enough for a message.
	 */
	private static function shorten(string $value): string
	{
		return mb_strimwidth(mb_scrub($value, 'UTF-8'), 0, 40, '…', 'UTF-8');
	}
}
