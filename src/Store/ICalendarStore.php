<?php

/**
 * ICalendarStore interface file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Store;

use Belisoful\Prado\Util\Calendar\Invite\TInvitation;
use Belisoful\Prado\Util\Calendar\Reminder\TReminder;
use Belisoful\Prado\Util\Calendar\TCalendarFeedToken;
use Prado\Exceptions\TInvalidOperationException;

/**
 * ICalendarStore interface.
 *
 * Keeps calendars, and in each the objects with their iCalendar text. An object is one event
 * with its changed occurrences, or one task or journal entry.
 *
 * A store checks no permissions and raises no events. {@see \Belisoful\Prado\Util\Calendar\TCalendarModule}
 * does both, so an application goes through the module.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
interface ICalendarStore
{
	/** The value for `$ifMatch` that lets a write only add an object, never replace one. */
	public const IF_NONE = '';

	/**
	 * @param int $id the ID of a calendar.
	 * @return ?TCalendarInfo the calendar, or null when there is none.
	 */
	public function getCalendar(int $id): ?TCalendarInfo;

	/**
	 * @param string $owner the name of a user, or empty for the calendars without an owner.
	 * @return TCalendarInfo[] the calendars of the user, in the order they were made.
	 */
	public function getCalendars(string $owner): array;

	/**
	 * Adds a calendar when it has no ID, and otherwise changes it.
	 * @param TCalendarInfo $calendar the calendar.
	 * @throws TInvalidOperationException when it has an ID that does not exist.
	 * @return TCalendarInfo the calendar as it is stored.
	 */
	public function saveCalendar(TCalendarInfo $calendar): TCalendarInfo;

	/**
	 * Deletes a calendar with its objects and feed links.
	 * @param int $id the ID of the calendar.
	 * @return bool whether there was one.
	 */
	public function deleteCalendar(int $id): bool;

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $name the resource name.
	 * @return ?TCalendarObject the object, or null when there is none.
	 */
	public function getObject(int $calendarId, string $name): ?TCalendarObject;

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID.
	 * @return ?TCalendarObject the object, or null when there is none.
	 */
	public function getObjectByUid(int $calendarId, string $uid): ?TCalendarObject;

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @return iterable<TCalendarObject> all objects of the calendar.
	 */
	public function getObjects(int $calendarId): iterable;

	/**
	 * Finds the events that may take place in a window of time. Some of them do not: only
	 * expanding an event tells. The window is widened by the most two time zones can differ.
	 * @param int[] $calendarIds the IDs of the calendars.
	 * @param int $from the first instant.
	 * @param int $to the instant after the window.
	 * @param int $limit the most objects to give.
	 * @return iterable<TCalendarObject> the events.
	 */
	public function findObjects(array $calendarIds, int $from, int $to, int $limit): iterable;

	/**
	 * Adds an object, or replaces the one with its name.
	 * @param TCalendarObject $object the object.
	 * @param ?string $ifMatch the ETag the stored object must have, {@see IF_NONE} when there must be none, or null to write in any case.
	 * @throws TInvalidOperationException when the calendar does not exist, `$ifMatch` does not hold, or the UID belongs to an object with another name.
	 * @return TCalendarObject the object as it is stored.
	 */
	public function putObject(TCalendarObject $object, ?string $ifMatch = null): TCalendarObject;

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $name the resource name.
	 * @param ?string $ifMatch the ETag the object must have, or null to delete it in any case.
	 * @throws TInvalidOperationException when the calendar does not exist, or the object has another ETag.
	 * @return bool whether there was one.
	 */
	public function deleteObject(int $calendarId, string $name, ?string $ifMatch = null): bool;

	/**
	 * Does work on a calendar that others cannot change meanwhile. When the work throws, its
	 * changes are undone.
	 * @template T
	 * @param int $calendarId the ID of the calendar.
	 * @param \Closure(): T $work the work.
	 * @throws TInvalidOperationException when the calendar does not exist.
	 * @return T what the work returns.
	 */
	public function transact(int $calendarId, \Closure $work): mixed;

	/**
	 * Works out again when objects take place. The time zone database changes, and with it the
	 * times of events.
	 * @param ?int $calendarId the ID of the calendar, or null for all.
	 * @return int how many objects changed.
	 */
	public function reindex(?int $calendarId = null): int;

	/**
	 * Adds a feed link when it has no ID, and otherwise changes when it was last used and revoked.
	 * @param TCalendarFeedToken $token the link.
	 * @return TCalendarFeedToken the link as it is stored, without its secret.
	 */
	public function saveFeedToken(TCalendarFeedToken $token): TCalendarFeedToken;

	/**
	 * @param string $hash the hash of the secret.
	 * @return ?TCalendarFeedToken the link, or null when there is none. It can be revoked.
	 */
	public function getFeedToken(string $hash): ?TCalendarFeedToken;

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @return TCalendarFeedToken[] the links to the calendar, with the revoked ones.
	 */
	public function getFeedTokens(int $calendarId): array;

	/**
	 * Adds an invitation when it has no ID, and otherwise changes it. Call it in {@see transact}.
	 * @param TInvitation $invitation the invitation.
	 * @return TInvitation the invitation as it is stored.
	 * @since 0.4.0
	 */
	public function saveInvitation(TInvitation $invitation): TInvitation;

	/**
	 * @param int $id the ID of an invitation.
	 * @return ?TInvitation the invitation, or null when there is none.
	 * @since 0.4.0
	 */
	public function getInvitation(int $id): ?TInvitation;

	/**
	 * An event that is deleted takes its invitations with it.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of an event.
	 * @return TInvitation[] its invitations in the order they were made.
	 * @since 0.4.0
	 */
	public function getInvitations(int $calendarId, string $uid): array;

	/**
	 * Finds the events whose reminders have to be looked at. A new or changed event with alarms is
	 * one of them, and so is each when its {@see TCalendarObject::getNextReminder} comes.
	 * @param int $now the time.
	 * @param int $limit the most events to give.
	 * @return list<array{0: int, 1: string}> the ID of the calendar and the UID of each, the latest due first.
	 * @since 0.5.0
	 */
	public function findObjectsToRemind(int $now, int $limit): array;

	/**
	 * Keeps the reminders of an event that are due, and when to look at it again. A reminder that
	 * is there already is not added again. Call it in {@see transact}.
	 * @param TCalendarObject $object the stored event, from {@see TCalendarObject::withReminders}.
	 * @param TReminder[] $reminders the reminders.
	 * @since 0.5.0
	 */
	public function saveReminders(TCalendarObject $object, array $reminders): void;

	/**
	 * @param int $now the time.
	 * @param int $limit the most reminders to give.
	 * @return TReminder[] the reminders nobody has claimed until later than now, the first due first.
	 * @since 0.5.0
	 */
	public function findReminders(int $now, int $limit): array;

	/**
	 * Lets one process handle a reminder.
	 * @param TReminder $reminder the reminder as it was read.
	 * @param int $until until when no other process may have it.
	 * @return bool whether no other process was faster.
	 * @since 0.5.0
	 */
	public function claimReminder(TReminder $reminder, int $until): bool;

	/**
	 * @param TReminder $reminder a reminder that needs no more work.
	 * @since 0.5.0
	 */
	public function deleteReminder(TReminder $reminder): void;
}
