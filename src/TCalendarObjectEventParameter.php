<?php

/**
 * TCalendarObjectEventParameter class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Prado\TEventParameter;
use Prado\TPropertyValue;

/**
 * TCalendarObjectEventParameter class.
 *
 * The parameter of the events {@see TCalendarModule} raises when an object is saved or deleted.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
class TCalendarObjectEventParameter extends TEventParameter
{
	private bool $_isValid = true;

	private string $_reason = '';

	/**
	 * @param TCalendarObject $object the object that is saved or deleted.
	 * @param ?TCalendarObject $previous the object it replaces, or null.
	 */
	public function __construct(private readonly TCalendarObject $object, private readonly ?TCalendarObject $previous = null)
	{
		parent::__construct();
	}

	/**
	 * @return TCalendarObject the object that is saved or deleted.
	 */
	public function getObject(): TCalendarObject
	{
		return $this->object;
	}

	/**
	 * @return ?TCalendarObject the object it replaces, or null when it is new or deleted.
	 */
	public function getPrevious(): ?TCalendarObject
	{
		return $this->previous;
	}

	/**
	 * @return bool whether the object may be saved. Default true.
	 */
	public function getIsValid(): bool
	{
		return $this->_isValid;
	}

	/**
	 * @param bool|string $value whether the object may be saved. Only OnObjectSaving looks at it.
	 */
	public function setIsValid($value): void
	{
		$this->_isValid = TPropertyValue::ensureBoolean($value);
	}

	/**
	 * @return string why the object may not be saved.
	 */
	public function getReason(): string
	{
		return $this->_reason;
	}

	/**
	 * @param string $value why the object may not be saved, for the user.
	 */
	public function setReason($value): void
	{
		$this->_reason = TPropertyValue::ensureString($value);
	}
}
