<?php

/**
 * TMemoryCalendarStore class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Store;

use Belisoful\Prado\Util\Calendar\Invite\TInvitation;
use Belisoful\Prado\Util\Calendar\TCalendarFeedToken;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidOperationException;
use Prado\TModule;
use Prado\Util\Clock\TApplicationClockAwareTrait;

/**
 * TMemoryCalendarStore class.
 *
 * Keeps calendars until the request ends. It is for tests, and for calendars an application
 * reads from somewhere else and wants to search.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
class TMemoryCalendarStore extends TModule implements ICalendarStore
{
	use TApplicationClockAwareTrait;
	use TCalendarStoreTrait;

	/** @var array<int, TCalendarInfo> */
	private array $_calendars = [];

	/** @var array<int, array<string, TCalendarObject>> the objects by calendar and name. */
	private array $_objects = [];

	/** @var array<int, array<string, string>> the names by calendar and UID. */
	private array $_names = [];

	/** @var array<int, TCalendarFeedToken> */
	private array $_tokens = [];

	/** @var array<int, TInvitation> */
	private array $_invitations = [];

	private int $_lastId = 0;

	/**
	 * @param int $id the ID of a calendar.
	 * @return ?TCalendarInfo the calendar, or null when there is none.
	 */
	public function getCalendar(int $id): ?TCalendarInfo
	{
		return isset($this->_calendars[$id]) ? clone $this->_calendars[$id] : null;
	}

	/**
	 * @param string $owner the name of a user, or empty for the calendars without an owner.
	 * @return TCalendarInfo[] the calendars of the user, in the order they were made.
	 */
	public function getCalendars(string $owner): array
	{
		$calendars = array_filter($this->_calendars, fn (TCalendarInfo $calendar) => $calendar->getOwner() === $owner);
		return array_values(array_map(fn (TCalendarInfo $calendar) => clone $calendar, $calendars));
	}

	/**
	 * Adds a calendar when it has no ID, and otherwise changes it.
	 * @param TCalendarInfo $calendar the calendar.
	 * @throws TInvalidOperationException when it has an ID that does not exist.
	 * @return TCalendarInfo the calendar as it is stored.
	 */
	public function saveCalendar(TCalendarInfo $calendar): TCalendarInfo
	{
		$id = $calendar->getID();
		if ($id !== null && !isset($this->_calendars[$id])) {
			throw new TInvalidOperationException('calendar_unknown', $id);
		}
		$now = $this->getClock()->time();
		$id ??= ++$this->_lastId;
		$existing = $this->_calendars[$id] ?? null;
		$this->_calendars[$id] = $this->copyCalendar($calendar, new TCalendarInfo($id, ($existing?->getChangeNumber() ?? 0) + 1, $existing?->getCreated() ?? $now, $now));
		return clone $this->_calendars[$id];
	}

	/**
	 * Deletes a calendar with its objects and feed links.
	 * @param int $id the ID of the calendar.
	 * @return bool whether there was one.
	 */
	public function deleteCalendar(int $id): bool
	{
		$exists = isset($this->_calendars[$id]);
		unset($this->_calendars[$id], $this->_objects[$id], $this->_names[$id]);
		$this->_tokens = array_filter($this->_tokens, fn (TCalendarFeedToken $token) => $token->getCalendarID() !== $id);
		$this->_invitations = array_filter($this->_invitations, fn (TInvitation $invitation) => $invitation->getCalendarID() !== $id);
		return $exists;
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $name the resource name.
	 * @return ?TCalendarObject the object, or null when there is none.
	 */
	public function getObject(int $calendarId, string $name): ?TCalendarObject
	{
		return $this->_objects[$calendarId][$name] ?? null;
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID.
	 * @return ?TCalendarObject the object, or null when there is none.
	 */
	public function getObjectByUid(int $calendarId, string $uid): ?TCalendarObject
	{
		$name = $this->_names[$calendarId][$uid] ?? null;
		return $name === null ? null : $this->getObject($calendarId, $name);
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @return iterable<TCalendarObject> all objects of the calendar.
	 */
	public function getObjects(int $calendarId): iterable
	{
		return array_values($this->_objects[$calendarId] ?? []);
	}

	/**
	 * Finds the events that may take place in a window of time.
	 * @param int[] $calendarIds the IDs of the calendars.
	 * @param int $from the first instant.
	 * @param int $to the instant after the window.
	 * @param int $limit the most objects to give.
	 * @return iterable<TCalendarObject> the events.
	 */
	public function findObjects(array $calendarIds, int $from, int $to, int $limit): iterable
	{
		foreach (array_unique($calendarIds) as $calendarId) {
			foreach ($this->getObjects($calendarId) as $object) {
				if ($object->getComponentName() !== 'VEVENT' || $object->getFirstStart() > $to + 172800 || $object->getLastEnd() < $from - 172800) {
					continue;
				}
				if (--$limit < 0) {
					return;
				}
				yield $object;
			}
		}
	}

	/**
	 * Does work on a calendar. When the work throws, its changes are undone.
	 * @template T
	 * @param int $calendarId the ID of the calendar.
	 * @param \Closure(): T $work the work.
	 * @throws TInvalidOperationException when the calendar does not exist.
	 * @return T what the work returns.
	 */
	public function transact(int $calendarId, \Closure $work): mixed
	{
		if (!isset($this->_calendars[$calendarId])) {
			throw new TInvalidOperationException('calendar_unknown', $calendarId);
		}
		$backup = [$this->_calendars, $this->_objects, $this->_names, $this->_tokens, $this->_invitations];
		try {
			return $work();
		} catch (\Throwable $e) {
			[$this->_calendars, $this->_objects, $this->_names, $this->_tokens, $this->_invitations] = $backup;
			throw $e;
		}
	}

	/**
	 * Works out again when objects take place.
	 * @param ?int $calendarId the ID of the calendar, or null for all.
	 * @return int how many objects changed.
	 */
	public function reindex(?int $calendarId = null): int
	{
		$changed = 0;
		foreach ($calendarId === null ? array_keys($this->_objects) : [$calendarId] as $id) {
			foreach ($this->_objects[$id] ?? [] as $name => $object) {
				try {
					$new = TCalendarObject::fromText($id, $object->getName(), $object->getData());
				} catch (TException) {
					continue;
				}
				if ([$new->getFirstStart(), $new->getLastEnd()] !== [$object->getFirstStart(), $object->getLastEnd()]) {
					$this->_objects[$id][$name] = $new->withStorage((int) $object->getID(), $object->getCreated(), $object->getUpdated());
					$changed++;
				}
			}
		}
		return $changed;
	}

	/**
	 * Adds a feed link when it has no ID, and otherwise changes when it was last used and revoked.
	 * @param TCalendarFeedToken $token the link.
	 * @return TCalendarFeedToken the link as it is stored, without its secret.
	 */
	public function saveFeedToken(TCalendarFeedToken $token): TCalendarFeedToken
	{
		$id = $token->getID() ?? ++$this->_lastId;
		return $this->_tokens[$id] = $token->with($id, $token->getLastUsed(), $token->getRevoked());
	}

	/**
	 * @param string $hash the hash of the secret.
	 * @return ?TCalendarFeedToken the link, or null when there is none. It can be revoked.
	 */
	public function getFeedToken(string $hash): ?TCalendarFeedToken
	{
		foreach ($this->_tokens as $token) {
			if (hash_equals($token->getHash(), $hash)) {
				return $token;
			}
		}
		return null;
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @return TCalendarFeedToken[] the links to the calendar, with the revoked ones.
	 */
	public function getFeedTokens(int $calendarId): array
	{
		return array_values(array_filter($this->_tokens, fn (TCalendarFeedToken $token) => $token->getCalendarID() === $calendarId));
	}

	/**
	 * Adds an invitation when it has no ID, and otherwise changes it. Call it in {@see transact}.
	 * @param TInvitation $invitation the invitation.
	 * @return TInvitation the invitation as it is stored.
	 * @since 0.4.0
	 */
	public function saveInvitation(TInvitation $invitation): TInvitation
	{
		$invitation = $invitation->withID($invitation->getID() ?? ++$this->_lastId);
		return $this->_invitations[(int) $invitation->getID()] = $invitation;
	}

	/**
	 * @param int $id the ID of an invitation.
	 * @return ?TInvitation the invitation, or null when there is none.
	 * @since 0.4.0
	 */
	public function getInvitation(int $id): ?TInvitation
	{
		return $this->_invitations[$id] ?? null;
	}

	/**
	 * An event that is deleted takes its invitations with it.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of an event.
	 * @return TInvitation[] its invitations in the order they were made.
	 * @since 0.4.0
	 */
	public function getInvitations(int $calendarId, string $uid): array
	{
		return array_values(array_filter($this->_invitations, fn (TInvitation $invitation) => $invitation->getCalendarID() === $calendarId && $invitation->getUid() === $uid));
	}

	/**
	 * @param TCalendarObject $object the object.
	 * @param ?TCalendarObject $existing the object it replaces, or null.
	 * @return TCalendarObject the object as it is stored.
	 */
	protected function writeObject(TCalendarObject $object, ?TCalendarObject $existing): TCalendarObject
	{
		$now = $this->getClock()->time();
		$id = $object->getCalendarID();
		$object = $object->withStorage($existing?->getID() ?? ++$this->_lastId, $existing?->getCreated() ?? $now, $now);
		if ($existing !== null) {
			unset($this->_names[$id][$existing->getUid()]);
		}
		$this->_objects[$id][$object->getName()] = $object;
		$this->_names[$id][$object->getUid()] = $object->getName();
		$this->raiseChangeNumber($id, $now);
		return $object;
	}

	/**
	 * @param TCalendarObject $object the object.
	 */
	protected function removeObject(TCalendarObject $object): void
	{
		$id = $object->getCalendarID();
		unset($this->_objects[$id][$object->getName()], $this->_names[$id][$object->getUid()]);
		$this->_invitations = array_diff_key($this->_invitations, array_flip(array_map(fn (TInvitation $invitation) => (int) $invitation->getID(), $this->getInvitations($id, $object->getUid()))));
		$this->raiseChangeNumber($id, $this->getClock()->time());
	}

	/**
	 * @param int $id the ID of the calendar.
	 * @param int $now the time.
	 */
	private function raiseChangeNumber(int $id, int $now): void
	{
		$calendar = $this->_calendars[$id];
		$this->_calendars[$id] = $this->copyCalendar($calendar, new TCalendarInfo($id, $calendar->getChangeNumber() + 1, $calendar->getCreated(), $now));
	}

	/**
	 * @param TCalendarInfo $from a calendar.
	 * @param TCalendarInfo $to the calendar that gets its properties.
	 * @return TCalendarInfo that calendar.
	 */
	private function copyCalendar(TCalendarInfo $from, TCalendarInfo $to): TCalendarInfo
	{
		$to->setName($from->getName());
		$to->setOwner($from->getOwner());
		$to->setDescription($from->getDescription());
		$to->setColor($from->getColor());
		$to->setTimeZone($from->getTimeZone());
		return $to;
	}
}
