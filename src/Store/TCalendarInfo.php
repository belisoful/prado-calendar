<?php

/**
 * TCalendarInfo class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Store;

use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\TComponent;
use Prado\TPropertyValue;

/**
 * TCalendarInfo class.
 *
 * A calendar in an {@see ICalendarStore}: its name, its owner, and how to show it.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
class TCalendarInfo extends TComponent
{
	private string $_name = '';

	private string $_owner = '';

	private string $_description = '';

	private string $_color = '';

	private string $_timeZone = '';

	private bool $_reminders = true;

	/**
	 * An application gives no arguments. They are for a store, which knows them.
	 * @param ?int $id the ID, or null for a new calendar.
	 * @param int $changeNumber the number every change raises.
	 * @param int $created when it was made.
	 * @param int $updated when it last changed.
	 */
	public function __construct(
		private readonly ?int $id = null,
		private readonly int $changeNumber = 0,
		private readonly int $created = 0,
		private readonly int $updated = 0
	) {
		parent::__construct();
	}

	/**
	 * @return ?int the ID, or null when it is not stored.
	 */
	public function getID(): ?int
	{
		return $this->id;
	}

	/**
	 * @return int a number that every change of the calendar or its objects raises.
	 */
	public function getChangeNumber(): int
	{
		return $this->changeNumber;
	}

	/**
	 * @return int when it was made.
	 */
	public function getCreated(): int
	{
		return $this->created;
	}

	/**
	 * @return int when it or one of its objects last changed.
	 */
	public function getUpdated(): int
	{
		return $this->updated;
	}

	/**
	 * @return string the name.
	 */
	public function getName(): string
	{
		return $this->_name;
	}

	/**
	 * @param string $value the name, of at most 190 characters.
	 * @throws TInvalidDataValueException when it is not such text.
	 */
	public function setName($value): void
	{
		$this->_name = $this->ensureText('Name', $value, 190);
	}

	/**
	 * @return string the name of the user it belongs to; empty when it belongs to the application.
	 */
	public function getOwner(): string
	{
		return $this->_owner;
	}

	/**
	 * @param string $value the name of the user it belongs to, exactly as the user manager writes it.
	 * @throws TInvalidDataValueException when it is not text of at most 190 characters.
	 */
	public function setOwner($value): void
	{
		$this->_owner = $this->ensureText('Owner', $value, 190);
	}

	/**
	 * @return string the description.
	 */
	public function getDescription(): string
	{
		return $this->_description;
	}

	/**
	 * @param string $value the description.
	 * @throws TInvalidDataValueException when it is not text of at most 10,000 characters.
	 */
	public function setDescription($value): void
	{
		$this->_description = $this->ensureText('Description', $value, 10000);
	}

	/**
	 * @return string the color, or empty.
	 */
	public function getColor(): string
	{
		return $this->_color;
	}

	/**
	 * @param string $value the name of a CSS color, or one such as `#3366cc`.
	 * @throws TInvalidDataValueException when it is neither.
	 */
	public function setColor($value): void
	{
		$value = TPropertyValue::ensureString($value);
		if (!preg_match('/^(?:|#[0-9a-f]{3,8}|[a-z]{1,30})$/Di', $value)) {
			throw new TInvalidDataValueException('calendar_info_color_invalid', mb_strimwidth($value, 0, 80, '…', 'UTF-8'));
		}
		$this->_color = $value;
	}

	/**
	 * @return string the zone of its whole days and of times without a zone; empty for that of the module.
	 */
	public function getTimeZone(): string
	{
		return $this->_timeZone;
	}

	/**
	 * @param string $value the name of a zone, such as `Europe/Berlin`, or empty.
	 * @throws TInvalidDataValueException when there is no such zone.
	 */
	public function setTimeZone($value): void
	{
		$value = TPropertyValue::ensureString($value);
		$name = $value === '' ? '' : TCalendarTimeZoneResolver::findSystemName($value);
		if ($name === null) {
			throw new TInvalidDataValueException('calendar_timezone_unknown', $value);
		}
		$this->_timeZone = $name;
	}

	/**
	 * @return bool whether the owner is reminded of its events. Default true.
	 * @since 0.5.0
	 */
	public function getReminders(): bool
	{
		return $this->_reminders;
	}

	/**
	 * @param bool|string $value whether the owner is reminded of its events.
	 * @since 0.5.0
	 */
	public function setReminders($value): void
	{
		$this->_reminders = TPropertyValue::ensureBoolean($value);
	}

	/**
	 * @param string $name the property.
	 * @param mixed $value the value.
	 * @param int $length the most characters.
	 * @throws TInvalidDataValueException when a database would not keep the text as it is.
	 * @return string the text.
	 */
	private function ensureText(string $name, mixed $value, int $length): string
	{
		$value = trim(TPropertyValue::ensureString($value));
		if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || mb_strlen($value, 'UTF-8') > $length) {
			throw new TInvalidDataValueException('calendar_info_text_invalid', $name, $length);
		}
		return $value;
	}
}
