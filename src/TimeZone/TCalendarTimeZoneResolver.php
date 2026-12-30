<?php

/**
 * TCalendarTimeZoneResolver class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\TimeZone;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\TPropertyValue;

/**
 * TCalendarTimeZoneResolver class.
 *
 * Finds the zone a TZID means. It is, in this order:
 *
 * 1. a name of the time zone database in any case,
 * 2. a longer name that ends in one, such as `/vendor.example/Europe/Berlin`,
 * 3. a VTIMEZONE of the calendar given to {@see withCalendar},
 * 4. a Windows name, such as `W. Europe Standard Time`.
 *
 * The database comes before the VTIMEZONE because exported copies of a zone are often out of
 * date. {@see setPreferEmbedded PreferEmbedded} turns that around. Any other TZID is read in the
 * default zone and is listed by {@see getUnresolved}.
 *
 * Some Linux distributions leave old names such as `US/Eastern` out of their database. They then
 * mean the zone that ICU says they are another name of.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TCalendarTimeZoneResolver
{
	/**
	 * Names PHP reads as an abbreviation with one fixed offset, and the zones the database links
	 * them to. Without this, `CET` would have no summer time.
	 */
	private const ALIASES = [
		'cet' => 'Europe/Brussels',
		'eet' => 'Europe/Athens',
		'est' => 'America/Panama',
		'hst' => 'Pacific/Honolulu',
		'met' => 'Europe/Brussels',
		'mst' => 'America/Phoenix',
		'wet' => 'Europe/Lisbon',
	];

	/** Names of three letters that ICU gives a zone, as the database does. Its others are abbreviations, which name no place. */
	private const SHORT_NAMES = ['PRC', 'ROC', 'ROK', 'UCT'];

	/** @var ?array<string, string> the names of the database by their lower-case form. */
	private static ?array $_names = null;

	private ICalendarTimeZone $_default;

	/** @var array<string, ICalendarTimeZone> */
	private array $_zones = [];

	/** @var array<string, true> */
	private array $_unresolved = [];

	/** @var array<string, TICalComponent> the VTIMEZONE components by TZID. */
	private array $_components = [];

	/** @var array<string, ?TEmbeddedTimeZone> the zones made from them; null for one that is unusable. */
	private array $_embedded = [];

	private bool $_preferEmbedded = false;

	/**
	 * @param ICalendarTimeZone|string $default the zone of dates, floating times and unknown TZIDs.
	 * @throws TInvalidDataValueException when the database has no such zone.
	 */
	public function __construct(ICalendarTimeZone|string $default = 'UTC')
	{
		$this->_default = is_string($default) ? new TSystemTimeZone($default) : $default;
	}

	/**
	 * @return ICalendarTimeZone the zone of dates, floating times and unknown TZIDs.
	 */
	public function getDefaultZone(): ICalendarTimeZone
	{
		return $this->_default;
	}

	/**
	 * @param string $id a TZID.
	 * @return ICalendarTimeZone its zone, or the default zone when it is unknown.
	 */
	public function resolve(string $id): ICalendarTimeZone
	{
		if (!isset($this->_zones[$id])) {
			$zone = $this->_preferEmbedded ? $this->getEmbeddedZone($id) : null;
			if ($zone === null && ($name = self::findName($id)) !== null) {
				$zone = new TSystemTimeZone($name);
			}
			$zone ??= $this->getEmbeddedZone($id);
			if ($zone === null && ($name = self::findWindowsName($id)) !== null) {
				$zone = new TSystemTimeZone($name);
			}
			if ($zone === null) {
				$this->_unresolved[$id] = true;
			}
			$this->_zones[$id] = $zone ?? $this->_default;
		}
		return $this->_zones[$id];
	}

	/**
	 * Makes a resolver that also knows the VTIMEZONE components of a calendar. Two calendars
	 * can give one TZID different meanings, so each needs its own resolver.
	 * @param TICalComponent $calendar the VCALENDAR.
	 * @return static the resolver, with the default zone and settings of this one.
	 */
	public function withCalendar(TICalComponent $calendar): static
	{
		$copy = clone $this;
		$copy->_zones = $copy->_unresolved = $copy->_components = $copy->_embedded = [];
		foreach ($calendar->getComponents('VTIMEZONE') as $component) {
			$copy->_components[$component->getText('TZID') ?? ''] ??= $component;
		}
		return $copy;
	}

	/**
	 * @param string $id a TZID.
	 * @return ?TEmbeddedTimeZone the zone the calendar defines for it, or null when it defines none or its definition is unusable.
	 */
	public function getEmbeddedZone(string $id): ?TEmbeddedTimeZone
	{
		if (!isset($this->_components[$id])) {
			return null;
		}
		if (!array_key_exists($id, $this->_embedded)) {
			try {
				$this->_embedded[$id] = new TEmbeddedTimeZone($this->_components[$id]);
			} catch (TInvalidDataValueException) {
				$this->_embedded[$id] = null;
			}
		}
		return $this->_embedded[$id];
	}

	/**
	 * @return bool whether a VTIMEZONE of the calendar comes before the time zone database. Default false.
	 */
	public function getPreferEmbedded(): bool
	{
		return $this->_preferEmbedded;
	}

	/**
	 * @param bool|string $value whether a VTIMEZONE of the calendar comes before the time zone database.
	 */
	public function setPreferEmbedded($value): void
	{
		$this->_preferEmbedded = TPropertyValue::ensureBoolean($value);
		$this->_zones = $this->_unresolved = [];
	}

	/**
	 * @return string[] the TZIDs that were read in the default zone because they are unknown.
	 */
	public function getUnresolved(): array
	{
		return array_map(strval(...), array_keys($this->_unresolved));
	}

	/**
	 * @param string $id a TZID.
	 * @return ?string the name of the database zone it means, or null.
	 */
	public static function findName(string $id): ?string
	{
		$name = self::findSystemName($id);
		if ($name !== null || !str_starts_with($id, '/')) {
			return $name;
		}
		$parts = array_slice(explode('/', $id), -3);
		for ($i = 0; $i < count($parts); $i++) {
			if (($name = self::findSystemName(implode('/', array_slice($parts, $i)))) !== null) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * @param string $id a TZID.
	 * @return ?string the name of the database zone a Windows zone name stands for, or null.
	 */
	public static function findWindowsName(string $id): ?string
	{
		if (!preg_match('/^[\x20-\x7E]{1,80}$/D', $id)) {
			return null;
		}
		return self::findSystemName((string) \IntlTimeZone::getIDForWindowsID($id));
	}

	/**
	 * PHP's own constructor also takes offsets and abbreviations, which name no place, so the
	 * list of the database decides.
	 * @param string $name a zone name in any case.
	 * @return ?string the name as the database writes it, that of the zone it links to for a name such as `CET`, or null when it has no such zone.
	 */
	public static function findSystemName(string $name): ?string
	{
		if (self::$_names === null) {
			self::$_names = [];
			foreach (\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC) as $identifier) {
				self::$_names[strtolower($identifier)] = $identifier;
			}
			unset(self::$_names['factory']);
			self::$_names = self::ALIASES + self::$_names + self::findOldNames(self::$_names);
		}
		return self::$_names[strtolower($name)] ?? null;
	}

	/**
	 * @param array<string, string> $names the names of the database by their lower-case form.
	 * @return array<string, string> the zones of the database by the lower-case form of the names it lacks.
	 */
	private static function findOldNames(array $names): array
	{
		$old = [];
		foreach ($names as $name) {
			for ($i = (int) \IntlTimeZone::countEquivalentIDs($name) - 1; $i >= 0; $i--) {
				$other = (string) \IntlTimeZone::getEquivalentID($name, $i);
				$key = strtolower($other);
				if (!isset($names[$key]) && !isset($old[$key]) && (strlen($other) !== 3 || in_array($other, self::SHORT_NAMES, true))) {
					$old[$key] = $names[strtolower((string) \IntlTimeZone::getCanonicalID($other))] ?? $name;
				}
			}
		}
		return $old;
	}
}
