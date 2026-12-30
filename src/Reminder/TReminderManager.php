<?php

/**
 * TReminderManager class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Reminder;

use Belisoful\Prado\Util\Calendar\Recurrence\TOccurrence;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceSet;
use Belisoful\Prado\Util\Calendar\Store\TCalendarInfo;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Belisoful\Prado\Util\Calendar\TCalendarModule;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TConfigurationException;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Prado;
use Prado\TComponent;
use Prado\TPropertyValue;

/**
 * TReminderManager class.
 *
 * Finds the reminders of stored events that are due, and raises
 * {@see TCalendarModule::onReminderDue} for each. {@see \Belisoful\Prado\Util\Calendar\Cron\TCalendarReminderTask}
 * calls it every minute. Its settings are the `<reminders>` element of the module:
 * ```xml
 * <module id="belisoful/prado-calendar" StoreID="calendarstore">
 *     <reminders MaxDelay="3600" />
 * </module>
 * ```
 *
 * ## Once for each occurrence
 * Each event keeps until when its reminders were handled and when the next one comes, so a run
 * reads only events with something to do. Reminders that are due go to a list, in the same
 * transaction, and one process claims each. So several runs at the same time do not remind twice.
 * When a handler throws an exception, or the process ends, the reminder comes again after five
 * minutes, until it is later than {@see setMaxDelay MaxDelay}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
class TReminderManager extends TComponent
{
	/** The seconds a process has to handle a reminder, before another may. */
	private const CLAIM_TIME = 300;

	/** The most reminders read at once. */
	private const PAGE_SIZE = 100;

	/** The seconds to wait before looking again at the events of a calendar without reminders. */
	private const DISABLED_INTERVAL = 86400;

	private int $_maxDelay = 3600;

	private int $_maxObjects = 1000;

	/**
	 * @param TCalendarModule $_module the module with the events.
	 */
	public function __construct(private readonly TCalendarModule $_module)
	{
		parent::__construct();
	}

	/**
	 * @return int the seconds a reminder can come late, such as after a time without cron. Default 3,600.
	 */
	public function getMaxDelay(): int
	{
		return $this->_maxDelay;
	}

	/**
	 * @param int|string $value the seconds a reminder can come late. Older ones are left out.
	 * @throws TConfigurationException when it is less than 60.
	 */
	public function setMaxDelay($value): void
	{
		$value = TPropertyValue::ensureInteger($value);
		if ($value < 60) {
			throw new TConfigurationException('calendar_reminder_maxdelay_invalid', $value);
		}
		$this->_maxDelay = $value;
	}

	/**
	 * @return int the events one run looks at. Default 1,000.
	 */
	public function getMaxObjects(): int
	{
		return $this->_maxObjects;
	}

	/**
	 * @param int|string $value the events one run looks at. Those with a reminder come before new ones; the others wait for the next run.
	 * @throws TConfigurationException when it is less than 1.
	 */
	public function setMaxObjects($value): void
	{
		$value = TPropertyValue::ensureInteger($value);
		if ($value < 1) {
			throw new TConfigurationException('calendar_reminder_maxobjects_invalid', $value);
		}
		$this->_maxObjects = $value;
	}

	/**
	 * Handles all reminders that are due. It checks no permissions.
	 * @return int how many were handled.
	 */
	public function run(): int
	{
		$store = $this->_module->getStore();
		$now = $this->_module->getClock()->time();
		foreach ($store->findObjectsToRemind($now, $this->_maxObjects) as [$calendarId, $uid]) {
			try {
				$this->plan($calendarId, $uid, $now);
			} catch (\Exception $e) {
				Prado::error("The reminders of an event in the calendar {$calendarId} could not be found: " . $e->getMessage(), self::class);
			}
		}
		$count = 0;
		do {
			$reminders = $store->findReminders($now, self::PAGE_SIZE);
			foreach ($reminders as $reminder) {
				if ($store->claimReminder($reminder, max($now, $this->_module->getClock()->time()) + self::CLAIM_TIME) && $this->deliver($reminder, $now)) {
					$count++;
				}
			}
		} while (count($reminders) === self::PAGE_SIZE);
		return $count;
	}

	/**
	 * Puts the reminders of an event that are due into the list.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of the event.
	 * @param int $now the time.
	 */
	private function plan(int $calendarId, string $uid, int $now): void
	{
		$store = $this->_module->getStore();
		$store->transact($calendarId, function () use ($store, $calendarId, $uid, $now): void {
			$object = $store->getObjectByUid($calendarId, $uid);
			$calendar = $store->getCalendar($calendarId);
			if ($object === null || $calendar === null || $object->getNextReminder() > $now) {
				return; // Another process was faster.
			}
			if (!$calendar->getReminders()) {
				$store->saveReminders($object->withReminders($now, $now + self::DISABLED_INTERVAL), []);
				return;
			}
			try {
				$planner = new TReminderPlanner($object, $this->createZones($calendar), $this->_module->getRecurrenceLimits());
				$plan = $planner->plan(max($object->getReminded(), $now - $this->_maxDelay), $now);
				if ($planner->getIsTruncated()) {
					Prado::warning('The calendar object ' . $object->getID() . ' has more reminders than are used.', self::class);
				}
			} catch (TException $e) {
				Prado::warning('The calendar object ' . $object->getID() . ' can have no reminders: ' . $e->getMessage(), self::class);
				$plan = ['reminders' => [], 'next' => TCalendarObject::UNBOUNDED];
			}
			$store->saveReminders($object->withReminders($now, $plan['next']), $plan['reminders']);
		});
	}

	/**
	 * Raises the events for a reminder this process has claimed.
	 * @param TReminder $reminder the reminder.
	 * @param int $now the time.
	 * @return bool whether it was handled.
	 */
	private function deliver(TReminder $reminder, int $now): bool
	{
		$store = $this->_module->getStore();
		$calendar = $store->getCalendar($reminder->getCalendarID());
		$object = $store->getObjectByUid($reminder->getCalendarID(), $reminder->getUid());
		$occurrence = $calendar === null || !$calendar->getReminders() || $object === null ? null : $this->findOccurrence($calendar, $object, $reminder->getStart());
		if ($calendar === null || $object === null || $occurrence === null || $reminder->getDue() < $now - $this->_maxDelay) {
			// The event changed or is gone, reminders were turned off, or the handlers failed all the time.
			$store->deleteReminder($reminder);
			return false;
		}
		try {
			$this->_module->onReminderDue(new TReminderEventParameter($reminder, $calendar, $object, $occurrence));
		} catch (\Exception $e) {
			Prado::error('A handler of a reminder failed: ' . $e->getMessage(), self::class);
			return false;
		}
		$store->deleteReminder($reminder);
		return true;
	}

	/**
	 * @param TCalendarInfo $calendar the calendar.
	 * @param TCalendarObject $object the event.
	 * @param int $start the instant the occurrence starts.
	 * @return ?TOccurrence the occurrence, or null when there is none any more.
	 */
	private function findOccurrence(TCalendarInfo $calendar, TCalendarObject $object, int $start): ?TOccurrence
	{
		try {
			foreach (TRecurrenceSet::fromCalendar($object->getCalendar(), $this->createZones($calendar), $this->_module->getRecurrenceLimits()) as $set) {
				$set->setCalendarID($object->getCalendarID());
				foreach (TRecurrenceSet::query([$set], $start, $start + 1, $this->_module->getRecurrenceLimits()) as $occurrence) {
					if ($occurrence->getStartTimestamp() === $start && $occurrence->getEvent()->getStatus() !== 'CANCELLED') {
						return $occurrence;
					}
				}
			}
		} catch (TInvalidDataValueException) {
			return null;
		}
		return null;
	}

	/**
	 * @param TCalendarInfo $calendar the calendar.
	 * @return TCalendarTimeZoneResolver zones with that of the calendar as the default.
	 */
	private function createZones(TCalendarInfo $calendar): TCalendarTimeZoneResolver
	{
		return new TCalendarTimeZoneResolver($calendar->getTimeZone() ?: $this->_module->getDefaultTimeZone());
	}
}
