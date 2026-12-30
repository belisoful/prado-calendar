<?php

/**
 * TDbCalendarStore class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Store;

use Belisoful\Prado\Util\Calendar\Invite\TInvitation;
use Belisoful\Prado\Util\Calendar\Reminder\TReminder;
use Belisoful\Prado\Util\Calendar\TCalendarFeedToken;
use Prado\Data\TDbCommand;
use Prado\Data\TDbConnection;
use Prado\Data\TDbDriver;
use Prado\Data\TDbDriverCapabilities;
use Prado\Exceptions\TConfigurationException;
use Prado\Exceptions\TDbException;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TInvalidOperationException;
use Prado\Prado;
use Prado\TPropertyValue;
use Prado\Util\Clock\TApplicationClockAwareTrait;
use Prado\Util\TDbModule;

/**
 * TDbCalendarStore class.
 *
 * Keeps calendars in SQLite, MySQL or PostgreSQL. The connection is that of the
 * {@see setConnectionID ConnectionID} module, or an SQLite database `calendar.db` in the runtime
 * path.
 * ```xml
 * <module id="calendarstore" class="Belisoful\Prado\Util\Calendar\Store\TDbCalendarStore"
 *     ConnectionID="db" TablePrefix="app_" />
 * <module id="belisoful/prado-calendar" StoreID="calendarstore" />
 * ```
 *
 * | Table | Rows |
 * |---|---|
 * | `calendar` | the calendars |
 * | `calendar_object` | the objects, with their iCalendar text |
 * | `calendar_feed_token` | the feed links |
 * | `calendar_invitation` | what the attendees of events were told |
 * | `calendar_reminder` | the reminders that are due and not yet handled |
 *
 * The tables are made when they are missing, unless {@see setAutoCreateTables AutoCreateTables} is false.
 *
 * Every write first locks the row of its calendar, so writes to one calendar follow one
 * another. In a transaction of the application, that lock and the changes last until its end.
 *
 * A MySQL connection needs the character set utf8mb4, or some text cannot be stored.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
class TDbCalendarStore extends TDbModule implements ICalendarStore
{
	use TApplicationClockAwareTrait;
	use TCalendarStoreTrait;

	/** The objects read at once. */
	private const PAGE_SIZE = 50;

	private const TABLES = [
		'calendar' => [
			'columns' => [
				'owner' => 'VARCHAR(190) NOT NULL', 'name' => 'VARCHAR(190) NOT NULL', 'description' => 'TEXT NOT NULL', 'color' => 'VARCHAR(32) NOT NULL',
				'timezone' => 'VARCHAR(64) NOT NULL', 'reminders' => 'SMALLINT NOT NULL', 'change_number' => 'BIGINT NOT NULL', 'created' => 'BIGINT NOT NULL', 'updated' => 'BIGINT NOT NULL',
			],
			'unique' => [],
			'indexes' => ['owner' => 'owner'],
		],
		'calendar_object' => [
			'columns' => [
				'calendar_id' => 'INTEGER NOT NULL', 'name' => 'VARCHAR(190) NOT NULL', 'name_key' => 'CHAR(64) NOT NULL', 'uid' => 'TEXT NOT NULL', 'uid_key' => 'CHAR(64) NOT NULL',
				'component' => 'VARCHAR(16) NOT NULL', 'data' => 'TEXT NOT NULL', 'etag' => 'CHAR(64) NOT NULL', 'first_start' => 'BIGINT NOT NULL',
				'last_end' => 'BIGINT NOT NULL', 'is_recurring' => 'SMALLINT NOT NULL', 'summary' => 'VARCHAR(255) NOT NULL', 'sequence' => 'INTEGER NOT NULL',
				'dtstamp' => 'BIGINT NOT NULL', 'created' => 'BIGINT NOT NULL', 'updated' => 'BIGINT NOT NULL', 'reminded' => 'BIGINT NOT NULL', 'next_reminder' => 'BIGINT NOT NULL',
			],
			'unique' => ['name_key', 'uid_key'],
			'indexes' => ['range' => 'calendar_id, first_start, last_end', 'reminder' => 'next_reminder'],
		],
		'calendar_feed_token' => [
			'columns' => [
				'calendar_id' => 'INTEGER NOT NULL', 'token_hash' => 'CHAR(64) NOT NULL', 'detail' => 'VARCHAR(16) NOT NULL', 'label' => 'VARCHAR(190) NOT NULL',
				'created' => 'BIGINT NOT NULL', 'last_used' => 'BIGINT', 'revoked' => 'BIGINT',
			],
			'unique' => ['token_hash'],
			'indexes' => ['calendar' => 'calendar_id'],
		],
		'calendar_invitation' => [
			'columns' => [
				'calendar_id' => 'INTEGER NOT NULL', 'uid' => 'TEXT NOT NULL', 'uid_key' => 'CHAR(64) NOT NULL', 'email' => 'VARCHAR(254) NOT NULL', 'email_key' => 'CHAR(64) NOT NULL',
				'salt' => 'CHAR(32) NOT NULL', 'sequence' => 'INTEGER NOT NULL', 'digest' => 'VARCHAR(64) NOT NULL', 'parts' => 'TEXT NOT NULL',
				'sent' => 'BIGINT', 'replied' => 'BIGINT', 'claimed' => 'BIGINT NOT NULL', 'reply_sequence' => 'INTEGER NOT NULL', 'reply_stamp' => 'BIGINT NOT NULL',
			],
			'unique' => ['email_key'],
			'indexes' => ['calendar' => 'calendar_id', 'uid' => 'uid_key'],
		],
		'calendar_reminder' => [
			'columns' => [
				'calendar_id' => 'INTEGER NOT NULL', 'uid' => 'TEXT NOT NULL', 'uid_key' => 'CHAR(64) NOT NULL', 'reminder_key' => 'CHAR(64) NOT NULL',
				'starts' => 'BIGINT NOT NULL', 'due' => 'BIGINT NOT NULL', 'message' => 'VARCHAR(255) NOT NULL', 'claimed' => 'BIGINT NOT NULL',
			],
			'unique' => ['reminder_key'],
			'indexes' => ['calendar' => 'calendar_id', 'uid' => 'uid_key', 'due' => 'due'],
		],
	];

	private string $_tablePrefix = '';

	private bool $_autoCreateTables = true;

	private bool $_tablesEnsured = false;

	/** @var array<int, bool> the calendars this store has locked, and whether their content changed. */
	private array $_locked = [];

	/**
	 * @return string what the names of the tables begin with. Default is empty.
	 */
	public function getTablePrefix(): string
	{
		return $this->_tablePrefix;
	}

	/**
	 * @param string $value what the names of the tables begin with: at most 30 letters, digits and underscores.
	 * @throws TInvalidDataValueException when it has anything else.
	 */
	public function setTablePrefix($value): void
	{
		$value = TPropertyValue::ensureString($value);
		if (!preg_match('/^(?:[A-Za-z_][A-Za-z0-9_]{0,29})?$/D', $value)) {
			throw new TInvalidDataValueException('calendar_store_prefix_invalid', $value);
		}
		$this->_tablePrefix = $value;
		$this->_tablesEnsured = false;
	}

	/**
	 * @return bool whether missing tables are made. Default true.
	 */
	public function getAutoCreateTables(): bool
	{
		return $this->_autoCreateTables;
	}

	/**
	 * @param bool|string $value whether missing tables are made.
	 */
	public function setAutoCreateTables($value): void
	{
		$this->_autoCreateTables = TPropertyValue::ensureBoolean($value);
	}

	/**
	 * @return string the file of the database when there is no ConnectionID.
	 */
	protected function getSqliteDatabaseName(): ?string
	{
		return 'calendar.db';
	}

	/**
	 * @param int $id the ID of a calendar.
	 * @return ?TCalendarInfo the calendar, or null when there is none.
	 */
	public function getCalendar(int $id): ?TCalendarInfo
	{
		$rows = $this->select('calendar', 'id = :id', [':id' => $id]);
		return $rows === [] ? null : $this->createCalendar($rows[0]);
	}

	/**
	 * @param string $owner the name of a user, or empty for the calendars without an owner.
	 * @return TCalendarInfo[] the calendars of the user, in the order they were made.
	 */
	public function getCalendars(string $owner): array
	{
		return array_map($this->createCalendar(...), $this->select('calendar', 'owner = :owner', [':owner' => $owner]));
	}

	/**
	 * Adds a calendar when it has no ID, and otherwise changes it.
	 * @param TCalendarInfo $calendar the calendar.
	 * @throws TInvalidOperationException when it has an ID that does not exist.
	 * @return TCalendarInfo the calendar as it is stored.
	 */
	public function saveCalendar(TCalendarInfo $calendar): TCalendarInfo
	{
		$now = $this->getClock()->time();
		$values = [
			'owner' => $calendar->getOwner(), 'name' => $calendar->getName(), 'description' => $calendar->getDescription(),
			'color' => $calendar->getColor(), 'timezone' => $calendar->getTimeZone(), 'reminders' => (int) $calendar->getReminders(), 'updated' => $now,
		];
		$id = $calendar->getID();
		if ($id === null) {
			$id = $this->insert('calendar', $values + ['change_number' => 1, 'created' => $now]);
		} else {
			$this->transact($id, function () use ($id, $values, $calendar): void {
				$previous = $this->getCalendar($id);
				if ($previous?->getReminders() !== $calendar->getReminders() || $previous->getTimeZone() !== $calendar->getTimeZone()) {
					$this->execute('UPDATE ' . $this->getTableName('calendar_object') . ' SET next_reminder = 0 WHERE calendar_id = :id AND next_reminder < :never', [':id' => $id, ':never' => TCalendarObject::UNBOUNDED]);
				}
				$this->update('calendar', $id, $values);
				$this->_locked[$id] = true;
			});
		}
		return $this->getCalendar($id) ?? throw new TInvalidOperationException('calendar_unknown', $id);
	}

	/**
	 * Deletes a calendar with its objects and feed links.
	 * @param int $id the ID of the calendar.
	 * @return bool whether there was one.
	 */
	public function deleteCalendar(int $id): bool
	{
		if ($this->getCalendar($id) === null) {
			return false;
		}
		return $this->transact($id, function () use ($id): bool {
			$this->execute('DELETE FROM ' . $this->getTableName('calendar_object') . ' WHERE calendar_id = :id', [':id' => $id]);
			$this->execute('DELETE FROM ' . $this->getTableName('calendar_feed_token') . ' WHERE calendar_id = :id', [':id' => $id]);
			$this->execute('DELETE FROM ' . $this->getTableName('calendar_invitation') . ' WHERE calendar_id = :id', [':id' => $id]);
			$this->execute('DELETE FROM ' . $this->getTableName('calendar_reminder') . ' WHERE calendar_id = :id', [':id' => $id]);
			return $this->execute('DELETE FROM ' . $this->getTableName('calendar') . ' WHERE id = :id', [':id' => $id]) > 0;
		});
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $name the resource name.
	 * @return ?TCalendarObject the object, or null when there is none.
	 */
	public function getObject(int $calendarId, string $name): ?TCalendarObject
	{
		$rows = $this->select('calendar_object', 'name_key = :key', [':key' => $this->createKey($calendarId, $name)]);
		return $rows === [] ? null : $this->createObject($rows[0]);
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID.
	 * @return ?TCalendarObject the object, or null when there is none.
	 */
	public function getObjectByUid(int $calendarId, string $uid): ?TCalendarObject
	{
		$rows = $this->select('calendar_object', 'uid_key = :key', [':key' => $this->createKey($calendarId, $uid)]);
		return $rows === [] ? null : $this->createObject($rows[0]);
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @return iterable<TCalendarObject> all objects of the calendar.
	 */
	public function getObjects(int $calendarId): iterable
	{
		return $this->readObjects('calendar_id = :calendar', [':calendar' => $calendarId]);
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
		if ($calendarIds === []) {
			return [];
		}
		$ids = implode(', ', array_map(intval(...), array_unique($calendarIds)));
		return $this->readObjects(
			"calendar_id IN ({$ids}) AND component = :component AND first_start <= :last AND last_end >= :first",
			[':component' => 'VEVENT', ':last' => $to + 172800, ':first' => $from - 172800],
			$limit
		);
	}

	/**
	 * Does work on a calendar that others cannot change meanwhile. When the work throws, its
	 * changes are undone, unless the application has a transaction of its own; it then decides.
	 * @template T
	 * @param int $calendarId the ID of the calendar.
	 * @param \Closure(): T $work the work.
	 * @throws TInvalidOperationException when the calendar does not exist.
	 * @return T what the work returns.
	 */
	public function transact(int $calendarId, \Closure $work): mixed
	{
		if (isset($this->_locked[$calendarId])) {
			return $work();
		}
		$this->ensureTables();
		$connection = $this->getConnection();
		$transaction = $this->getInTransaction() ? null : $connection->beginTransaction();
		try {
			// A write that changes nothing still takes the lock, also in SQLite.
			$this->execute('UPDATE ' . $this->getTableName('calendar') . ' SET change_number = change_number WHERE id = :id', [':id' => $calendarId]);
			if ($this->select('calendar', 'id = :id', [':id' => $calendarId]) === []) {
				throw new TInvalidOperationException('calendar_unknown', $calendarId);
			}
			$this->_locked[$calendarId] = false;
			$result = $work();
			if ($this->_locked[$calendarId]) {
				$this->raiseChangeNumber($calendarId);
			}
			$transaction?->commit();
			return $result;
		} catch (\Throwable $e) {
			if ($transaction?->getActive()) {
				$transaction->rollback();
			}
			throw $e;
		} finally {
			unset($this->_locked[$calendarId]);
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
		$objects = $calendarId === null ? $this->readObjects('1 = 1', []) : $this->getObjects($calendarId);
		foreach ($objects as $object) {
			try {
				$new = TCalendarObject::fromText($object->getCalendarID(), $object->getName(), $object->getData());
			} catch (TException $e) {
				Prado::warning('The calendar object ' . $object->getID() . ' cannot be read: ' . $e->getMessage(), self::class);
				continue;
			}
			if ([$new->getFirstStart(), $new->getLastEnd()] !== [$object->getFirstStart(), $object->getLastEnd()]) {
				// The ETag keeps a change made meanwhile.
				$changed += $this->execute(
					'UPDATE ' . $this->getTableName('calendar_object') . ' SET first_start = :first, last_end = :last WHERE id = :id AND etag = :etag',
					[':first' => $new->getFirstStart(), ':last' => $new->getLastEnd(), ':id' => $object->getID(), ':etag' => $object->getETag()]
				);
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
		$values = ['last_used' => $token->getLastUsed(), 'revoked' => $token->getRevoked()];
		$id = $token->getID();
		if ($id === null) {
			$id = $this->insert('calendar_feed_token', $values + [
				'calendar_id' => $token->getCalendarID(), 'token_hash' => $token->getHash(), 'detail' => $token->getDetail(),
				'label' => $token->getLabel(), 'created' => $token->getCreated(),
			]);
		} else {
			$this->update('calendar_feed_token', $id, $values);
		}
		return $token->with($id, $token->getLastUsed(), $token->getRevoked());
	}

	/**
	 * @param string $hash the hash of the secret.
	 * @return ?TCalendarFeedToken the link, or null when there is none. It can be revoked.
	 */
	public function getFeedToken(string $hash): ?TCalendarFeedToken
	{
		$rows = $this->select('calendar_feed_token', 'token_hash = :hash', [':hash' => $hash]);
		return $rows === [] ? null : $this->createToken($rows[0]);
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @return TCalendarFeedToken[] the links to the calendar, with the revoked ones.
	 */
	public function getFeedTokens(int $calendarId): array
	{
		return array_map($this->createToken(...), $this->select('calendar_feed_token', 'calendar_id = :calendar', [':calendar' => $calendarId]));
	}

	/**
	 * Adds an invitation when it has no ID, and otherwise changes it. Call it in {@see transact}.
	 * @param TInvitation $invitation the invitation.
	 * @return TInvitation the invitation as it is stored.
	 * @since 0.4.0
	 */
	public function saveInvitation(TInvitation $invitation): TInvitation
	{
		$values = [
			'sequence' => $invitation->getSequence(), 'digest' => $invitation->getDigest(), 'parts' => (string) json_encode($invitation->getParts(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
			'sent' => $invitation->getSent(), 'replied' => $invitation->getReplied(), 'claimed' => $invitation->getClaimed(),
			'reply_sequence' => $invitation->getReplySequence(), 'reply_stamp' => $invitation->getReplyStamp(),
		];
		$id = $invitation->getID();
		if ($id === null) {
			$key = $this->createKey($invitation->getCalendarID(), $invitation->getUid());
			$id = $this->insert('calendar_invitation', $values + [
				'calendar_id' => $invitation->getCalendarID(), 'uid' => $invitation->getUid(), 'uid_key' => $key,
				'email' => $invitation->getEmail(), 'email_key' => hash('sha256', $key . $invitation->getEmail()), 'salt' => $invitation->getSalt(),
			]);
		} else {
			$this->update('calendar_invitation', $id, $values);
		}
		return $invitation->withID($id);
	}

	/**
	 * @param int $id the ID of an invitation.
	 * @return ?TInvitation the invitation, or null when there is none.
	 * @since 0.4.0
	 */
	public function getInvitation(int $id): ?TInvitation
	{
		$rows = $this->select('calendar_invitation', 'id = :id', [':id' => $id]);
		return $rows === [] ? null : $this->createInvitation($rows[0]);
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
		return array_map($this->createInvitation(...), $this->select('calendar_invitation', 'uid_key = :key', [':key' => $this->createKey($calendarId, $uid)]));
	}

	/**
	 * @param int $now the time.
	 * @param int $limit the most events to give.
	 * @return list<array{0: int, 1: string}> the ID of the calendar and the UID of each event whose reminders have to be looked at.
	 * @since 0.5.0
	 */
	public function findObjectsToRemind(int $now, int $limit): array
	{
		$this->ensureTables();
		$sql = 'SELECT calendar_id, uid FROM ' . $this->getTableName('calendar_object') . ' WHERE next_reminder <= :now ORDER BY next_reminder DESC, id LIMIT ' . $limit;
		return array_values(array_map(function (array $row): array {
			$row = array_change_key_case($row);
			return [(int) $row['calendar_id'], (string) $row['uid']];
		}, $this->createCommand($sql, [':now' => $now])->query()->readAll()));
	}

	/**
	 * @param TCalendarObject $object the stored event with the times to keep.
	 * @param TReminder[] $reminders the reminders that are due.
	 * @since 0.5.0
	 */
	public function saveReminders(TCalendarObject $object, array $reminders): void
	{
		$this->update('calendar_object', (int) $object->getID(), ['reminded' => $object->getReminded(), 'next_reminder' => $object->getNextReminder()]);
		foreach ($reminders as $reminder) {
			if ($this->select('calendar_reminder', 'reminder_key = :key', [':key' => $reminder->getKey()]) === []) {
				$this->insert('calendar_reminder', [
					'calendar_id' => $reminder->getCalendarID(), 'uid' => $reminder->getUid(), 'uid_key' => $this->createKey($reminder->getCalendarID(), $reminder->getUid()),
					'reminder_key' => $reminder->getKey(), 'starts' => $reminder->getStart(), 'due' => $reminder->getDue(), 'message' => $reminder->getMessage(), 'claimed' => 0,
				]);
			}
		}
	}

	/**
	 * @param int $now the time.
	 * @param int $limit the most reminders to give.
	 * @return TReminder[] the reminders nobody has claimed until later than now, the first due first.
	 * @since 0.5.0
	 */
	public function findReminders(int $now, int $limit): array
	{
		return array_map(fn (array $row) => new TReminder(
			(int) $row['calendar_id'],
			(string) $row['uid'],
			(int) $row['starts'],
			(int) $row['due'],
			(string) $row['message'],
			(int) $row['id'],
			(int) $row['claimed']
		), $this->select('calendar_reminder', 'claimed <= :now', [':now' => $now], $limit, 'due, id'));
	}

	/**
	 * @param TReminder $reminder the reminder as it was read.
	 * @param int $until until when no other process may have it.
	 * @return bool whether no other process was faster.
	 * @since 0.5.0
	 */
	public function claimReminder(TReminder $reminder, int $until): bool
	{
		return $this->execute(
			'UPDATE ' . $this->getTableName('calendar_reminder') . ' SET claimed = :until WHERE id = :id AND claimed = :claimed',
			[':until' => $until, ':id' => $reminder->getID(), ':claimed' => $reminder->getClaimed()]
		) > 0;
	}

	/**
	 * @param TReminder $reminder a reminder that needs no more work.
	 * @since 0.5.0
	 */
	public function deleteReminder(TReminder $reminder): void
	{
		$this->execute('DELETE FROM ' . $this->getTableName('calendar_reminder') . ' WHERE id = :id', [':id' => $reminder->getID()]);
	}

	/**
	 * @param TCalendarObject $object the object.
	 * @param ?TCalendarObject $existing the object it replaces, or null.
	 * @return TCalendarObject the object as it is stored.
	 */
	protected function writeObject(TCalendarObject $object, ?TCalendarObject $existing): TCalendarObject
	{
		$now = $this->getClock()->time();
		$values = [
			'uid' => $object->getUid(), 'uid_key' => $this->createKey($object->getCalendarID(), $object->getUid()), 'component' => $object->getComponentName(),
			'data' => $object->getData(), 'etag' => $object->getETag(), 'first_start' => $object->getFirstStart(), 'last_end' => $object->getLastEnd(),
			'is_recurring' => (int) $object->getIsRecurring(), 'summary' => $object->getSummary(), 'sequence' => $object->getSequence(),
			'dtstamp' => $object->getDtStamp(), 'updated' => $now, 'next_reminder' => $object->getHasAlarms() ? 0 : TCalendarObject::UNBOUNDED,
		];
		$id = $existing?->getID();
		if ($id === null) {
			$id = $this->insert('calendar_object', $values + [
				'calendar_id' => $object->getCalendarID(), 'name' => $object->getName(),
				'name_key' => $this->createKey($object->getCalendarID(), $object->getName()), 'created' => $now, 'reminded' => $now,
			]);
		} else {
			$this->update('calendar_object', $id, $values);
		}
		$this->_locked[$object->getCalendarID()] = true;
		return $object->withStorage($id, $existing?->getCreated() ?? $now, $now)->withReminders($existing?->getReminded() ?? $now, $values['next_reminder']);
	}

	/**
	 * @param TCalendarObject $object the object.
	 */
	protected function removeObject(TCalendarObject $object): void
	{
		$this->execute('DELETE FROM ' . $this->getTableName('calendar_object') . ' WHERE id = :id', [':id' => $object->getID()]);
		foreach (['calendar_invitation', 'calendar_reminder'] as $table) {
			$this->execute('DELETE FROM ' . $this->getTableName($table) . ' WHERE uid_key = :key', [':key' => $this->createKey($object->getCalendarID(), $object->getUid())]);
		}
		$this->_locked[$object->getCalendarID()] = true;
	}

	/**
	 * Makes the key an object is found by. With one column for calendar and value, a database
	 * without fresh statistics cannot choose an index that reads the whole calendar instead.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $value the name or the UID.
	 * @return string the key.
	 */
	private function createKey(int $calendarId, string $value): string
	{
		return hash('sha256', $calendarId . '/' . $value);
	}

	/**
	 * @param int $id the ID of the calendar.
	 */
	private function raiseChangeNumber(int $id): void
	{
		$now = $this->getClock()->time();
		$this->execute('UPDATE ' . $this->getTableName('calendar') . ' SET change_number = change_number + 1, updated = :now WHERE id = :id', [':now' => $now, ':id' => $id]);
	}

	/**
	 * @param array<string, mixed> $row a row.
	 * @return TCalendarInfo its calendar.
	 */
	private function createCalendar(array $row): TCalendarInfo
	{
		$calendar = new TCalendarInfo((int) $row['id'], (int) $row['change_number'], (int) $row['created'], (int) $row['updated']);
		$calendar->setOwner($row['owner']);
		$calendar->setName($row['name']);
		$calendar->setDescription($row['description']);
		$calendar->setColor($row['color']);
		$calendar->setTimeZone($row['timezone']);
		$calendar->setReminders((bool) $row['reminders']);
		return $calendar;
	}

	/**
	 * @param array<string, mixed> $row a row.
	 * @return TCalendarObject its object.
	 */
	private function createObject(array $row): TCalendarObject
	{
		return new TCalendarObject(
			(int) $row['calendar_id'],
			(string) $row['name'],
			(string) $row['uid'],
			(string) $row['component'],
			(string) $row['data'],
			(int) $row['first_start'],
			(int) $row['last_end'],
			(bool) $row['is_recurring'],
			(string) $row['summary'],
			(int) $row['sequence'],
			(int) $row['dtstamp'],
			(int) $row['id'],
			(int) $row['created'],
			(int) $row['updated'],
			(int) $row['reminded'],
			(int) $row['next_reminder']
		);
	}

	/**
	 * @param array<string, mixed> $row a row.
	 * @return TCalendarFeedToken its link.
	 */
	private function createToken(array $row): TCalendarFeedToken
	{
		$time = fn (mixed $value) => $value === null || $value === '' ? null : (int) $value;
		return new TCalendarFeedToken(
			(int) $row['calendar_id'],
			(string) $row['token_hash'],
			(string) $row['detail'],
			(string) $row['label'],
			(int) $row['created'],
			$time($row['last_used']),
			$time($row['revoked']),
			(int) $row['id']
		);
	}

	/**
	 * @param array<string, mixed> $row a row.
	 * @return TInvitation its invitation.
	 */
	private function createInvitation(array $row): TInvitation
	{
		$time = fn (mixed $value) => $value === null || $value === '' ? null : (int) $value;
		$parts = json_decode((string) $row['parts'], true);
		return new TInvitation(
			(int) $row['calendar_id'],
			(string) $row['uid'],
			(string) $row['email'],
			(string) $row['salt'],
			(int) $row['sequence'],
			(string) $row['digest'],
			is_array($parts) ? array_values(array_map(strval(...), $parts)) : [],
			$time($row['sent']),
			$time($row['replied']),
			(int) $row['claimed'],
			(int) $row['id'],
			(int) $row['reply_sequence'],
			(int) $row['reply_stamp']
		);
	}

	/**
	 * Reads objects a page at a time, so that not all of their text is in memory at once.
	 * @param string $condition the SQL condition.
	 * @param array<string, int|string> $parameters its parameters.
	 * @param int $limit the most objects to read.
	 * @return \Generator<int, TCalendarObject> the objects in the order they were made.
	 */
	private function readObjects(string $condition, array $parameters, int $limit = PHP_INT_MAX): \Generator
	{
		$last = 0;
		while ($limit > 0) {
			$size = min($limit, self::PAGE_SIZE);
			$rows = $this->select('calendar_object', "id > :after AND {$condition}", [':after' => $last] + $parameters, $size);
			foreach ($rows as $row) {
				$last = (int) $row['id'];
				yield $this->createObject($row);
			}
			if (count($rows) < $size) {
				return;
			}
			$limit -= $size;
		}
	}

	/**
	 * @param string $table the table.
	 * @param string $condition the SQL condition.
	 * @param array<string, mixed> $parameters its parameters.
	 * @param ?int $limit the most rows, or null for all.
	 * @param string $order the columns to sort by.
	 * @return list<array<string, mixed>> the rows.
	 */
	private function select(string $table, string $condition, array $parameters, ?int $limit = null, string $order = 'id'): array
	{
		$this->ensureTables();
		$sql = 'SELECT * FROM ' . $this->getTableName($table) . ' WHERE ' . $condition . ' ORDER BY ' . $order . ($limit === null ? '' : ' LIMIT ' . $limit);
		$rows = $this->createCommand($sql, $parameters)->query()->readAll();
		return array_values(array_map(fn (array $row) => array_change_key_case($row), $rows));
	}

	/**
	 * @param string $table the table.
	 * @param array<string, mixed> $values the values by column.
	 * @return int the ID of the new row.
	 */
	private function insert(string $table, array $values): int
	{
		$this->ensureTables();
		$names = array_keys($values);
		$sql = 'INSERT INTO ' . $this->getTableName($table) . ' (' . implode(', ', $names) . ') VALUES (:' . implode(', :', $names) . ')';
		$this->execute($sql, array_combine(array_map(fn (string $name) => ':' . $name, $names), $values));
		return (int) $this->getConnection()->getLastInsertID();
	}

	/**
	 * @param string $table the table.
	 * @param int $id the ID of the row.
	 * @param array<string, mixed> $values the values by column.
	 */
	private function update(string $table, int $id, array $values): void
	{
		$this->ensureTables();
		$names = array_keys($values);
		$sql = 'UPDATE ' . $this->getTableName($table) . ' SET ' . implode(', ', array_map(fn (string $name) => "{$name} = :{$name}", $names)) . ' WHERE id = :id';
		$this->execute($sql, array_combine(array_map(fn (string $name) => ':' . $name, $names), $values) + [':id' => $id]);
	}

	/**
	 * @param string $sql the statement.
	 * @param array<string, mixed> $parameters its parameters.
	 * @return int how many rows it changed.
	 */
	private function execute(string $sql, array $parameters = []): int
	{
		return $this->createCommand($sql, $parameters)->execute();
	}

	/**
	 * @param string $sql the statement.
	 * @param array<string, mixed> $parameters its parameters.
	 * @return TDbCommand the command.
	 */
	private function createCommand(string $sql, array $parameters): TDbCommand
	{
		$command = $this->getConnection()->createCommand($sql);
		foreach ($parameters as $name => $value) {
			$command->bindValue($name, $value, $command->getColumnTypeFromValue($value));
		}
		return $command;
	}

	/**
	 * @throws TConfigurationException when the connection is to none of the databases this class knows.
	 * @return TDbConnection the connection.
	 */
	private function getConnection(): TDbConnection
	{
		$connection = $this->getDbConnection();
		if (!($connection instanceof TDbConnection) || !in_array($this->getDriver($connection), [TDbDriver::DRIVER_SQLITE, TDbDriver::DRIVER_MYSQL, TDbDriver::DRIVER_PGSQL], true)) {
			throw new TConfigurationException('calendar_store_driver_unsupported', $connection instanceof TDbConnection ? $connection->getDriverName() : $connection::class);
		}
		return $connection;
	}

	/**
	 * @param TDbConnection $connection the connection.
	 * @return string the name of its driver.
	 */
	private function getDriver(TDbConnection $connection): string
	{
		return TDbDriverCapabilities::normalizeDriver((string) $connection->getDriverName());
	}

	/**
	 * @return bool whether a transaction is open, by the framework or by PDO.
	 */
	private function getInTransaction(): bool
	{
		$connection = $this->getConnection();
		return $connection->getCurrentTransaction() !== null || $connection->getPdoInstance()->inTransaction();
	}

	/**
	 * @param string $name the name of a table.
	 * @return string its name with the prefix.
	 */
	private function getTableName(string $name): string
	{
		return $this->_tablePrefix . $name;
	}

	/**
	 * Makes the tables that are missing.
	 * @throws TConfigurationException when tables are missing and {@see getAutoCreateTables AutoCreateTables} is false.
	 * @throws TInvalidOperationException when tables are missing during a transaction in MySQL, which would end it.
	 */
	protected function ensureTables(): void
	{
		if ($this->_tablesEnsured) {
			return;
		}
		$missing = $this->findMissingTables();
		if ($missing !== []) {
			if (!$this->_autoCreateTables) {
				throw new TConfigurationException('calendar_store_tables_missing', implode(', ', $missing));
			}
			if ($this->getInTransaction() && $this->getDriver($this->getConnection()) === TDbDriver::DRIVER_MYSQL) {
				throw new TInvalidOperationException('calendar_store_tables_transaction', implode(', ', $missing));
			}
			try {
				foreach (array_keys(self::TABLES) as $table) {
					$this->createTable($table);
				}
			} catch (TDbException $e) {
				// Another process may have made them at the same time.
				if ($this->getInTransaction() || $this->findMissingTables() !== []) {
					throw $e;
				}
			}
		}
		$this->_tablesEnsured = true;
	}

	/**
	 * @return string[] the names of the tables that do not exist.
	 */
	private function findMissingTables(): array
	{
		$sql = (string) TDbDriverCapabilities::getListTablesSql($this->getDriver($this->getConnection()));
		$existing = array_map(fn (mixed $name) => strtolower((string) $name), $this->createCommand($sql, [])->queryColumn());
		$names = array_map($this->getTableName(...), array_keys(self::TABLES));
		return array_values(array_filter($names, fn (string $name) => !in_array(strtolower($name), $existing, true)));
	}

	/**
	 * @param string $table the name of a table.
	 */
	private function createTable(string $table): void
	{
		$driver = $this->getDriver($this->getConnection());
		$isMysql = $driver === TDbDriver::DRIVER_MYSQL;
		$name = $this->getTableName($table);
		$lines = ['id ' . match ($driver) {
			TDbDriver::DRIVER_MYSQL => 'INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY',
			TDbDriver::DRIVER_PGSQL => 'SERIAL PRIMARY KEY',
			default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
		}];
		foreach (self::TABLES[$table]['columns'] as $column => $type) {
			$lines[] = $column . ' ' . ($isMysql && $column === 'data' ? 'MEDIUMTEXT NOT NULL' : $type);
		}
		foreach (self::TABLES[$table]['unique'] as $columns) {
			$lines[] = "UNIQUE ({$columns})";
		}
		if ($isMysql) {
			foreach (self::TABLES[$table]['indexes'] as $suffix => $columns) {
				$lines[] = "INDEX {$name}_{$suffix} ({$columns})";
			}
		}
		$this->execute("CREATE TABLE IF NOT EXISTS {$name} (" . implode(', ', $lines) . ')' . ($isMysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : ''));
		if (!$isMysql) {
			foreach (self::TABLES[$table]['indexes'] as $suffix => $columns) {
				$this->execute("CREATE INDEX IF NOT EXISTS {$name}_{$suffix} ON {$name} ({$columns})");
			}
		}
	}
}
