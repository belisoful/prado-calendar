<?php

/**
 * TCalendarBuilder class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\TimeZone\TVTimeZoneBuilder;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\TComponent;
use Prado\TPropertyValue;

/**
 * TCalendarBuilder class.
 *
 * Puts events together into a VCALENDAR, with the time zones they use.
 * ```php
 * $builder = new TCalendarBuilder();
 * $builder->setName('Opening hours');
 * $builder->addEvent($event);
 * $text = (new TICalWriter())->write($builder->build());
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TCalendarBuilder extends TComponent
{
	/** The PRODID of a calendar whose application names none. */
	public const DEFAULT_PRODUCT_ID = '-//belisoful//prado-calendar//EN';

	private string $_productId = self::DEFAULT_PRODUCT_ID;

	private string $_name = '';

	private string $_description = '';

	/** @var array<TCalendarEvent|TICalComponent> */
	private array $_items = [];

	/**
	 * @return string the PRODID, which names the program that made the calendar.
	 */
	public function getProductID(): string
	{
		return $this->_productId;
	}

	/**
	 * @param string $value the PRODID, such as `-//Example//Events//EN`.
	 * @throws TInvalidDataValueException when the value is empty.
	 */
	public function setProductID($value): void
	{
		$value = TPropertyValue::ensureString($value);
		if (trim($value) === '') {
			throw new TInvalidDataValueException('calendar_productid_required');
		}
		$this->_productId = $value;
	}

	/**
	 * @return string the name calendar programs show; empty for none.
	 */
	public function getName(): string
	{
		return $this->_name;
	}

	/**
	 * @param string $value the name calendar programs show.
	 */
	public function setName($value): void
	{
		$this->_name = TPropertyValue::ensureString($value);
	}

	/**
	 * @return string the description of the calendar; empty for none.
	 */
	public function getDescription(): string
	{
		return $this->_description;
	}

	/**
	 * @param string $value the description of the calendar.
	 */
	public function setDescription($value): void
	{
		$this->_description = TPropertyValue::ensureString($value);
	}

	/**
	 * @param TCalendarEvent $event an event. It is read when the calendar is built.
	 * @return static this builder.
	 */
	public function addEvent(TCalendarEvent $event): static
	{
		$this->_items[] = $event;
		return $this;
	}

	/**
	 * @param TICalComponent $component a component to add as it is, such as a VTODO.
	 * @return static this builder.
	 */
	public function addComponent(TICalComponent $component): static
	{
		$this->_items[] = $component;
		return $this;
	}

	/**
	 * @throws TInvalidDataValueException when an event is incomplete, or uses a time zone nobody knows.
	 * @return TICalComponent the VCALENDAR.
	 */
	public function build(): TICalComponent
	{
		$calendar = new TICalComponent('VCALENDAR');
		$calendar->addProperty(new TICalProperty('VERSION', '2.0'));
		$calendar->addProperty(TICalProperty::text('PRODID', $this->_productId));
		$calendar->addProperty(new TICalProperty('CALSCALE', 'GREGORIAN'));
		if ($this->_name !== '') {
			self::nameCalendar($calendar, $this->_name);
		}
		if ($this->_description !== '') {
			$calendar->addProperty(TICalProperty::text('DESCRIPTION', $this->_description));
			$calendar->addProperty(TICalProperty::text('X-WR-CALDESC', $this->_description));
		}
		foreach ($this->_items as $item) {
			foreach ($item instanceof TCalendarEvent ? $item->toComponents() : [$item] as $component) {
				$calendar->addComponent($component);
			}
		}
		$unknown = (new TVTimeZoneBuilder())->addTo($calendar);
		if ($unknown !== []) {
			throw new TInvalidDataValueException('calendar_timezone_undefined', mb_strimwidth(implode(', ', $unknown), 0, 200, '…', 'UTF-8'));
		}
		return $calendar;
	}

	/**
	 * Names a calendar, by RFC 7986 and by the older property most programs read.
	 * @param TICalComponent $calendar the VCALENDAR to change.
	 * @param string $name the name.
	 */
	public static function nameCalendar(TICalComponent $calendar, string $name): void
	{
		$calendar->setProperty(TICalProperty::text('NAME', $name));
		$calendar->setProperty(TICalProperty::text('X-WR-CALNAME', $name));
	}
}
