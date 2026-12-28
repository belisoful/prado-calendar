<?php

/**
 * TCalendarTimeZoneResolver class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\TimeZone;

use Prado\Exceptions\TInvalidDataValueException;

/**
 * TCalendarTimeZoneResolver class.
 *
 * Finds the zone a TZID means: a name of the time zone database in any case, or a longer name
 * that ends in one, such as `/vendor.example/Europe/Berlin`. A TZID it does not know is read
 * in the default zone and is listed by {@see getUnresolved}.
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

	/** @var ?array<string, string> the names of the database by their lower-case form. */
	private static ?array $_names = null;

	private ICalendarTimeZone $_default;

	/** @var array<string, ICalendarTimeZone> */
	private array $_zones = [];

	/** @var array<string, true> */
	private array $_unresolved = [];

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
			$name = self::findName($id);
			if ($name === null) {
				$this->_unresolved[$id] = true;
			}
			$this->_zones[$id] = $name === null ? $this->_default : new TSystemTimeZone($name);
		}
		return $this->_zones[$id];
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
			self::$_names = self::ALIASES + self::$_names;
		}
		return self::$_names[strtolower($name)] ?? null;
	}
}
