<?php

/**
 * TICalProperty class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceRule;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TICalProperty class.
 *
 * An immutable content line: a name, parameters, and a value. The value is kept as it was
 * received and decoded only when asked for, so a property nobody changed is written back
 * exactly as it came.
 *
 * The `with` methods return a changed copy. {@see withText} and {@see withTexts} escape;
 * {@see withRawValue} takes a value already in iCalendar form and refuses control characters,
 * so no value can start a content line of its own.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalProperty implements \Stringable
{
	/** The values all parameters of one property hold together. */
	public const MAX_PARAMETER_VALUES = 1000;

	/** The characters no content line contains: controls other than the tab. */
	public const CONTROL_PATTERN = '/[\x00-\x08\x0A-\x1F\x7F]/';

	private const NAME_PATTERN = '/^[A-Za-z0-9-]+$/D';

	private string $_name;

	private string $_value;

	/**
	 * @var ?array<string, string[]> the parameter values, still encoded, by upper-case name; null
	 *   until they are asked for, which saves most of the memory of a large file.
	 */
	private ?array $_parameters = [];

	/** @var ?string the name and parameters as received; null when they were made or changed here. */
	private ?string $_head = null;

	/**
	 * @param string $name the property name.
	 * @param string $value the value in iCalendar form.
	 * @param array<string, string|string[]> $parameters the decoded parameter values by name.
	 * @throws TInvalidDataValueException when a name is invalid or the value has a control character.
	 */
	public function __construct(string $name, string $value = '', array $parameters = [])
	{
		$this->_name = self::ensureName($name);
		$this->_value = self::ensureRaw($value);
		foreach ($parameters as $parameter => $values) {
			$this->_parameters[self::ensureName($parameter)] = array_map(self::encodeParameter(...), array_values((array) $values));
		}
	}

	/**
	 * Makes a property from plain text.
	 * @param string $name the property name.
	 * @param string $text the text; it is escaped.
	 * @return self the property.
	 */
	public static function text(string $name, string $text): self
	{
		return new self($name, self::escape($text));
	}

	/**
	 * Makes a property from dates or times. They must share one form and one zone, because a
	 * property has one VALUE and one TZID.
	 * @param string $name the property name.
	 * @param TICalDateTime ...$values the values, at least one.
	 * @throws TInvalidDataValueException when there is no value or the forms differ.
	 * @return self the property.
	 */
	public static function dateTimes(string $name, TICalDateTime ...$values): self
	{
		$first = reset($values);
		if ($first === false) {
			throw new TInvalidDataValueException('calendar_property_datetimes_required', $name);
		}
		foreach ($values as $value) {
			if ($value->getIsDate() !== $first->getIsDate() || $value->getIsUtc() !== $first->getIsUtc() || $value->getTimeZoneId() !== $first->getTimeZoneId()) {
				throw new TInvalidDataValueException('calendar_property_datetimes_mixed', $name);
			}
		}
		$parameters = $first->getIsDate() ? ['VALUE' => 'DATE'] : ($first->getTimeZoneId() !== null ? ['TZID' => $first->getTimeZoneId()] : []);
		return new self($name, implode(',', $values), $parameters);
	}

	/**
	 * Reads one unfolded content line.
	 * @param string $line the line, without its line ending.
	 * @param int $maxParameters the parameters to accept.
	 * @throws TInvalidDataValueException when the line is malformed.
	 * @return self the property.
	 */
	public static function parse(string $line, int $maxParameters = 50): self
	{
		return self::tryParse($line, $maxParameters)
			?? throw new TInvalidDataValueException('calendar_line_malformed', mb_strimwidth(mb_scrub($line, 'UTF-8'), 0, 80, '…', 'UTF-8'));
	}

	/**
	 * Reads one unfolded content line, without the cost of an exception when it is malformed.
	 * @param string $line the line, without its line ending.
	 * @param int $maxParameters the parameters to accept.
	 * @return ?self the property, or null when the line is malformed.
	 */
	public static function tryParse(string $line, int $maxParameters = 50): ?self
	{
		$position = strcspn($line, ':;');
		if ($position === strlen($line) || !preg_match(self::NAME_PATTERN, $name = substr($line, 0, $position)) || preg_match(self::CONTROL_PATTERN, $line)) {
			return null;
		}
		$start = $position;
		$parameters = self::scanParameters($line, $position, $maxParameters);
		if ($parameters === null) {
			return null;
		}
		$property = new self($name);
		$property->_value = substr($line, $position + 1);
		if ($position !== $start || $name !== $property->_name) {
			$property->_head = substr($line, 0, $position);
			$property->_parameters = $parameters === [] ? [] : null;
		}
		return $property;
	}

	/**
	 * Reads the parameters of a content line.
	 * @param string $line the line.
	 * @param int $position where the name ends; afterwards, where the colon is.
	 * @param int $maxParameters the parameters to accept.
	 * @return ?array<string, string[]> the values, still encoded, by upper-case name; null when the line is malformed.
	 */
	private static function scanParameters(string $line, int &$position, int $maxParameters): ?array
	{
		$length = strlen($line);
		$parameters = [];
		$count = $valueCount = 0;
		while ($line[$position] === ';') {
			$equals = ++$position + strcspn($line, '=;:,"', $position);
			$parameter = substr($line, $position, $equals - $position);
			if ($equals >= $length || $line[$equals] !== '=' || !preg_match(self::NAME_PATTERN, $parameter) || ++$count > $maxParameters) {
				return null;
			}
			$parameter = strtoupper($parameter);
			$position = $equals;
			do {
				$position++;
				if ($position < $length && $line[$position] === '"') {
					$end = strpos($line, '"', $position + 1);
					if ($end === false) {
						return null;
					}
					$parameters[$parameter][] = substr($line, $position + 1, $end - $position - 1);
					$position = $end + 1;
				} else {
					$end = $position + strcspn($line, '",;:', $position);
					$parameters[$parameter][] = substr($line, $position, $end - $position);
					$position = $end;
				}
				if ($position >= $length || $line[$position] === '"' || ++$valueCount > self::MAX_PARAMETER_VALUES) {
					return null;
				}
			} while ($line[$position] === ',');
			if ($line[$position] !== ';' && $line[$position] !== ':') {
				return null;
			}
		}
		return $parameters;
	}

	/**
	 * @return array<string, string[]> the parameter values, still encoded, by upper-case name.
	 */
	private function getEncodedParameters(): array
	{
		if ($this->_parameters === null) {
			$position = strlen($this->_name);
			$this->_parameters = self::scanParameters($this->_head . ':', $position, PHP_INT_MAX) ?? [];
		}
		return $this->_parameters;
	}

	/**
	 * @return string the property name in upper case.
	 */
	public function getName(): string
	{
		return $this->_name;
	}

	/**
	 * @return string the value as received, unfolded and not decoded.
	 */
	public function getRawValue(): string
	{
		return $this->_value;
	}

	/**
	 * @return string the value as plain text. Invalid UTF-8 is replaced. It is not safe HTML.
	 */
	public function getText(): string
	{
		return self::unescape($this->_value);
	}

	/**
	 * @return string[] the texts of a comma separated value, such as that of CATEGORIES.
	 */
	public function getTexts(): array
	{
		if ($this->_value === '') {
			return [];
		}
		preg_match_all('/(?:^|,)((?:[^,\\\\]++|\\\\.|\\\\$)*+)/s', $this->_value, $matches);
		return array_map(self::unescape(...), $matches[1]);
	}

	/**
	 * @throws TInvalidDataValueException when a value is not a date or time.
	 * @return TICalDateTime[] the dates or times of the value.
	 */
	public function getDateTimes(): array
	{
		$zone = $this->getParameter('TZID');
		return array_map(fn (string $value) => TICalDateTime::fromString($value, $zone), explode(',', $this->_value));
	}

	/**
	 * @throws TInvalidDataValueException when the value is not one date or time.
	 * @return TICalDateTime the date or time of the value.
	 */
	public function getDateTime(): TICalDateTime
	{
		return TICalDateTime::fromString($this->_value, $this->getParameter('TZID'));
	}

	/**
	 * @throws TInvalidDataValueException when a value is not a period.
	 * @return TICalPeriod[] the periods of the value.
	 */
	public function getPeriods(): array
	{
		$zone = $this->getParameter('TZID');
		return array_map(fn (string $value) => TICalPeriod::fromString($value, $zone), explode(',', $this->_value));
	}

	/**
	 * @throws TInvalidDataValueException when the value is not a duration.
	 * @return TICalDuration the duration of the value.
	 */
	public function getDuration(): TICalDuration
	{
		return TICalDuration::fromString($this->_value);
	}

	/**
	 * @throws TInvalidDataValueException when the value is not a recurrence rule.
	 * @return TRecurrenceRule the recurrence rule of the value.
	 */
	public function getRecurrenceRule(): TRecurrenceRule
	{
		return TRecurrenceRule::fromString($this->_value);
	}

	/**
	 * @return string[] the upper-case names of the parameters.
	 */
	public function getParameterNames(): array
	{
		return array_map(strval(...), array_keys($this->getEncodedParameters()));
	}

	/**
	 * @param string $name the parameter name.
	 * @return ?string the decoded value, several joined with a comma; null when there is none.
	 */
	public function getParameter(string $name): ?string
	{
		$values = $this->getEncodedParameters()[strtoupper($name)] ?? null;
		return $values === null ? null : self::decodeParameter(implode(',', $values));
	}

	/**
	 * @param string $name the parameter name.
	 * @return string[] the decoded values.
	 */
	public function getParameterValues(string $name): array
	{
		return array_map(self::decodeParameter(...), $this->getEncodedParameters()[strtoupper($name)] ?? []);
	}

	/**
	 * @param string $name the parameter name.
	 * @param null|string|string[] $value the plain value or values; null removes the parameter.
	 * @throws TInvalidDataValueException when the name is invalid.
	 * @return static the changed copy.
	 */
	public function withParameter(string $name, null|array|string $value): static
	{
		$name = self::ensureName($name);
		$copy = clone $this;
		$copy->_parameters = $this->getEncodedParameters();
		if ($value === null || $value === []) {
			unset($copy->_parameters[$name]);
		} else {
			$copy->_parameters[$name] = array_map(self::encodeParameter(...), array_values((array) $value));
		}
		$copy->_head = null;
		return $copy;
	}

	/**
	 * @param string $text plain text; it is escaped.
	 * @return static the changed copy.
	 */
	public function withText(string $text): static
	{
		return $this->withRawValue(self::escape($text));
	}

	/**
	 * @param string[] $texts plain texts; each is escaped and they are joined with commas.
	 * @return static the changed copy.
	 */
	public function withTexts(array $texts): static
	{
		return $this->withRawValue(implode(',', array_map(self::escape(...), $texts)));
	}

	/**
	 * @param string $value a value already in iCalendar form.
	 * @throws TInvalidDataValueException when the value has a control character.
	 * @return static the changed copy.
	 */
	public function withRawValue(string $value): static
	{
		$copy = clone $this;
		$copy->_value = self::ensureRaw($value);
		return $copy;
	}

	/**
	 * @return string the unfolded content line, without a line ending.
	 */
	public function __toString(): string
	{
		if ($this->_head !== null) {
			return $this->_head . ':' . $this->_value;
		}
		$head = $this->_name;
		foreach ($this->getEncodedParameters() as $name => $values) {
			$quoted = array_map(fn (string $value) => strpbrk($value, ':;,') === false ? $value : '"' . $value . '"', $values);
			$head .= ';' . $name . '=' . implode(',', $quoted);
		}
		return $head . ':' . $this->_value;
	}

	/**
	 * @param string $text plain text. Line breaks become `\n`; other control characters and
	 *   invalid UTF-8 have no iCalendar form and are removed or replaced.
	 * @return string the escaped text.
	 */
	public static function escape(string $text): string
	{
		$text = strtr(mb_scrub($text, 'UTF-8'), ["\r\n" => '\n', "\n" => '\n', "\r" => '\n', '\\' => '\\\\', ';' => '\;', ',' => '\,']);
		return (string) preg_replace(self::CONTROL_PATTERN, '', $text);
	}

	/**
	 * @param string $value escaped text.
	 * @return string the plain text. A backslash before any other character stays.
	 */
	public static function unescape(string $value): string
	{
		return strtr(mb_scrub($value, 'UTF-8'), ['\\\\' => '\\', '\n' => "\n", '\N' => "\n", '\;' => ';', '\,' => ',']);
	}

	/**
	 * Encodes a parameter value by RFC 6868.
	 * @param string $value the plain value.
	 * @return string the encoded value.
	 */
	private static function encodeParameter(string $value): string
	{
		$value = strtr(mb_scrub($value, 'UTF-8'), ['^' => '^^', '"' => "^'", "\r\n" => '^n', "\n" => '^n', "\r" => '^n']);
		return (string) preg_replace(self::CONTROL_PATTERN, '', $value);
	}

	/**
	 * Decodes a parameter value by RFC 6868.
	 * @param string $value the encoded value.
	 * @return string the plain value.
	 */
	private static function decodeParameter(string $value): string
	{
		return strtr(mb_scrub($value, 'UTF-8'), ['^^' => '^', '^n' => "\n", "^'" => '"']);
	}

	/**
	 * @param int|string $name a property or parameter name; PHP turns an array key of digits into an integer.
	 * @throws TInvalidDataValueException when the name is invalid.
	 * @return string the name in upper case.
	 */
	private static function ensureName(int|string $name): string
	{
		$name = (string) $name;
		if (!preg_match(self::NAME_PATTERN, $name)) {
			throw new TInvalidDataValueException('calendar_name_invalid', mb_strimwidth(mb_scrub($name, 'UTF-8'), 0, 80, '…', 'UTF-8'));
		}
		return strtoupper($name);
	}

	/**
	 * @param string $value a value in iCalendar form.
	 * @throws TInvalidDataValueException when the value has a control character.
	 * @return string the value.
	 */
	private static function ensureRaw(string $value): string
	{
		if (preg_match(self::CONTROL_PATTERN, $value)) {
			throw new TInvalidDataValueException('calendar_value_control');
		}
		return $value;
	}
}
