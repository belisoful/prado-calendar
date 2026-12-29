<?php

/**
 * TCalendarStoreTrait trait file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Store;

use Prado\Exceptions\TInvalidOperationException;

/**
 * TCalendarStoreTrait trait.
 *
 * The rules for writing objects, which are the same in every {@see ICalendarStore}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
trait TCalendarStoreTrait
{
	/**
	 * Writes an object that was checked, and raises the change number of its calendar.
	 * @param TCalendarObject $object the object.
	 * @param ?TCalendarObject $existing the object it replaces, or null.
	 * @return TCalendarObject the object as it is stored.
	 */
	abstract protected function writeObject(TCalendarObject $object, ?TCalendarObject $existing): TCalendarObject;

	/**
	 * Deletes an object, and raises the change number of its calendar.
	 * @param TCalendarObject $object the object.
	 */
	abstract protected function removeObject(TCalendarObject $object): void;

	/**
	 * Adds an object, or replaces the one with its name.
	 * @param TCalendarObject $object the object.
	 * @param ?string $ifMatch the ETag the stored object must have, {@see ICalendarStore::IF_NONE} when there must be none, or null to write in any case.
	 * @throws TInvalidOperationException when the calendar does not exist, `$ifMatch` does not hold, or the UID belongs to an object with another name.
	 * @return TCalendarObject the object as it is stored.
	 */
	public function putObject(TCalendarObject $object, ?string $ifMatch = null): TCalendarObject
	{
		return $this->transact($object->getCalendarID(), function () use ($object, $ifMatch): TCalendarObject {
			$existing = $this->getObject($object->getCalendarID(), $object->getName());
			$this->checkMatch($existing, $object->getName(), $ifMatch);
			if ($existing?->getUid() !== $object->getUid() && $this->getObjectByUid($object->getCalendarID(), $object->getUid()) !== null) {
				throw new TInvalidOperationException('calendar_object_uid_conflict', $object->getName());
			}
			return $existing?->getData() === $object->getData() ? $existing : $this->writeObject($object, $existing);
		});
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $name the resource name.
	 * @param ?string $ifMatch the ETag the object must have, or null to delete it in any case.
	 * @throws TInvalidOperationException when the calendar does not exist, or the object has another ETag.
	 * @return bool whether there was one.
	 */
	public function deleteObject(int $calendarId, string $name, ?string $ifMatch = null): bool
	{
		return $this->transact($calendarId, function () use ($calendarId, $name, $ifMatch): bool {
			$existing = $this->getObject($calendarId, $name);
			$this->checkMatch($existing, $name, $ifMatch);
			if ($existing === null) {
				return false;
			}
			$this->removeObject($existing);
			return true;
		});
	}

	/**
	 * @param ?TCalendarObject $existing the stored object.
	 * @param string $name its name.
	 * @param ?string $ifMatch the condition.
	 * @throws TInvalidOperationException when the condition does not hold.
	 */
	private function checkMatch(?TCalendarObject $existing, string $name, ?string $ifMatch): void
	{
		if ($ifMatch !== null && $ifMatch !== ($existing?->getETag() ?? ICalendarStore::IF_NONE)) {
			throw new TInvalidOperationException('calendar_object_changed', $name);
		}
	}
}
