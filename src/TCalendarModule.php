<?php

/**
 * TCalendarModule class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Belisoful\Prado\Util\Calendar\TimeZone\TSystemTimeZone;
use Prado\Exceptions\TConfigurationException;
use Prado\TPropertyValue;
use Prado\Util\TPluginModule;

/**
 * TCalendarModule class.
 *
 * The module of the package, named by `extra.prado.bootstrap`. It holds the settings an
 * application's calendars share:
 * ```xml
 * <modules>
 *     <module id="belisoful/prado-calendar" ProductID="-//Example//Events//EN" DefaultTimeZone="Europe/Berlin" />
 * </modules>
 * ```
 * The classes that read and write calendars work without it.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TCalendarModule extends TPluginModule
{
	private string $_productId = TCalendarBuilder::DEFAULT_PRODUCT_ID;

	private ?string $_defaultTimeZone = null;

	/**
	 * @return string the PRODID of the calendars this application makes.
	 */
	public function getProductID(): string
	{
		return $this->_productId;
	}

	/**
	 * @param string $value the PRODID, such as `-//Example//Events//EN`.
	 * @throws TConfigurationException when the value is empty.
	 */
	public function setProductID($value): void
	{
		$value = TPropertyValue::ensureString($value);
		if (trim($value) === '') {
			throw new TConfigurationException('calendar_module_productid_required');
		}
		$this->_productId = $value;
	}

	/**
	 * @return string the zone of dates and floating times. Default is the zone of PHP.
	 */
	public function getDefaultTimeZone(): string
	{
		return $this->_defaultTimeZone ?? TCalendarTimeZoneResolver::findSystemName(date_default_timezone_get()) ?? 'UTC';
	}

	/**
	 * @param string $value the name of a zone, such as `Europe/Berlin`.
	 * @throws TConfigurationException when there is no such zone.
	 */
	public function setDefaultTimeZone($value): void
	{
		$value = TPropertyValue::ensureString($value);
		$name = TCalendarTimeZoneResolver::findSystemName($value);
		if ($name === null) {
			throw new TConfigurationException('calendar_module_timezone_unknown', $value);
		}
		$this->_defaultTimeZone = $name;
	}

	/**
	 * @return TCalendarBuilder a new builder with the PRODID of this module.
	 */
	public function createBuilder(): TCalendarBuilder
	{
		$builder = new TCalendarBuilder();
		$builder->setProductID($this->_productId);
		return $builder;
	}

	/**
	 * @return TCalendarTimeZoneResolver a new resolver with the default zone of this module.
	 */
	public function createTimeZoneResolver(): TCalendarTimeZoneResolver
	{
		return new TCalendarTimeZoneResolver(new TSystemTimeZone($this->getDefaultTimeZone()));
	}
}
