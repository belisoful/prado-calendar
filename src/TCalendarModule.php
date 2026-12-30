<?php

/**
 * TCalendarModule class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Belisoful\Prado\Util\Calendar\Cron\TCalendarReminderTask;
use Belisoful\Prado\Util\Calendar\Cron\TCalendarReplyTask;
use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalLimits;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\Invite\IInvitationTransport;
use Belisoful\Prado\Util\Calendar\Invite\TInvitationManager;
use Belisoful\Prado\Util\Calendar\Invite\TInvitationReplyEventParameter;
use Belisoful\Prado\Util\Calendar\Invite\TInvitationResult;
use Belisoful\Prado\Util\Calendar\Invite\TItipBuilder;
use Belisoful\Prado\Util\Calendar\Invite\TItipProcessor;
use Belisoful\Prado\Util\Calendar\Invite\TItipReply;
use Belisoful\Prado\Util\Calendar\Invite\TReplyHeldEventParameter;
use Belisoful\Prado\Util\Calendar\Invite\TReplyOutcome;
use Belisoful\Prado\Util\Calendar\Recurrence\TOccurrenceList;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceLimits;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceSet;
use Belisoful\Prado\Util\Calendar\Reminder\TReminderEventParameter;
use Belisoful\Prado\Util\Calendar\Reminder\TReminderManager;
use Belisoful\Prado\Util\Calendar\Store\ICalendarStore;
use Belisoful\Prado\Util\Calendar\Store\TCalendarInfo;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Belisoful\Prado\Util\Calendar\TimeZone\TSystemTimeZone;
use Belisoful\Prado\Util\Calendar\TimeZone\TVTimeZoneBuilder;
use Prado\Exceptions\TConfigurationException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TInvalidOperationException;
use Prado\Prado;
use Prado\Security\Permissions\IPermissions;
use Prado\Security\Permissions\TPermissionEvent;
use Prado\Security\Permissions\TUserOwnerRule;
use Prado\Shell\TShellApplication;
use Prado\TComponent;
use Prado\TEventParameter;
use Prado\TPropertyValue;
use Prado\Util\Clock\TApplicationClockAwareTrait;
use Prado\Util\Cron\TCronTaskInfo;
use Prado\Util\TPluginModule;
use Prado\Web\THttpRequest;
use Prado\Xml\TXmlElement;
use Psr\Http\Message\StreamInterface;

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
 * ## Stored calendars
 * With a {@see setStoreID StoreID} it also keeps calendars:
 * ```xml
 * <module id="calendarstore" class="Belisoful\Prado\Util\Calendar\Store\TDbCalendarStore" ConnectionID="db" />
 * <module id="belisoful/prado-calendar" StoreID="calendarstore" RecurrenceLimits.MaxOccurrences="5000" />
 * ```
 * ```php
 * $calendar = new TCalendarInfo();
 * $calendar->setName('Work');
 * $calendar->setOwner($user->getName());
 * $calendar = $module->saveCalendar($calendar);
 * $module->saveEvent($calendar->getID(), $event);
 * $rows = $module->getOccurrences([$calendar->getID()], $from, $to, 'Europe/Berlin')->toRows('Europe/Berlin');
 * ```
 *
 * ## Permissions
 * | Permission | For |
 * |---|---|
 * | `calendar_read` | reading calendars and their events |
 * | `calendar_write` | saving, deleting and importing events, and sending invitations |
 * | `calendar_manage` | making, changing and deleting calendars, and their feed links |
 * | `calendar_shell` | the `calendar` command of prado-cli |
 *
 * They are checked when the application has a {@see \Prado\Security\Permissions\TPermissionsManager},
 * and the owner of a calendar, when signed in, has the first three. The command line has no
 * signed-in user, so `calendar_shell` needs a rule such as
 * `<permissionrule name="calendar_shell" action="allow" users="*" />`. **Without one, nothing is checked here**, and
 * the application decides who may do what. To share calendars, attach a behavior with
 * `dyCalendarRead` or `dyCalendarWrite`: it is given the calendar, returns true to refuse, and
 * allows by returning false without calling the rest of the chain.
 *
 * ## Events
 * OnObjectSaving can refuse an object. OnObjectSaved and OnObjectDeleted come after the change.
 * An import raises the first two for each object. Deleting a whole calendar raises none.
 *
 * ## Invitations
 * {@see TInvitationManager} describes the `<invitations>` element. Saving and importing send
 * nothing. When an event has attendees, call {@see sendInvitations} after saving it:
 * ```php
 * $event->setOrganizer('ann@example.com', 'Ann');
 * $event->addAttendee('bob@example.net');
 * $module->saveEvent($id, $event);
 * $module->sendInvitations($id, $event->getUid(), 'ann@example.com');
 * ```
 *
 * ## Reminders
 * Run {@see Cron\TCalendarReminderTask} every minute, and handle {@see onReminderDue}. The owner
 * of a calendar is reminded, unless {@see TCalendarInfo::setReminders Reminders} is off for it.
 * {@see TReminderManager} describes the `<reminders>` element.
 *
 * ## Feeds
 * This module is the {@see ICalendarSource} of the stored calendars. The `token` parameter of
 * the address has the secret of a link made with {@see createFeedToken}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 * @method bool dyCalendarRead(bool $refused, ?TCalendarInfo $calendar, array<string, mixed> $extra)
 * @method bool dyCalendarWrite(bool $refused, ?TCalendarInfo $calendar, array<string, mixed> $extra)
 * @method bool dyCalendarManage(bool $refused, ?TCalendarInfo $calendar, array<string, mixed> $extra)
 * @method bool dyRegisterShellAction(bool $refused)
 * @method void dyLogPermissionFailed(string $permission, string $action)
 */
class TCalendarModule extends TPluginModule implements IPermissions, ICalendarSource
{
	use TApplicationClockAwareTrait;

	public const PERM_READ = 'calendar_read';
	public const PERM_WRITE = 'calendar_write';
	public const PERM_MANAGE = 'calendar_manage';
	public const PERM_SHELL = 'calendar_shell';

	/** The most text, in bytes, one query reads from the store. */
	private const MAX_QUERY_SIZE = 16000000;

	/** The seconds between two records of the use of a feed link. */
	private const LAST_USED_INTERVAL = 3600;

	private string $_storeId = '';

	private ?ICalendarStore $_store = null;

	private int $_maxObjects = 5000;

	private ?TRecurrenceLimits $_recurrenceLimits = null;

	private ?TICalLimits $_importLimits = null;

	private ?TInvitationManager $_invitations = null;

	private ?TReminderManager $_reminders = null;

	private string $_busyText = 'Busy';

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

	/**
	 * @param null|array<string, mixed>|TXmlElement $config the configuration of the module.
	 * @throws TConfigurationException when the transport of the invitations is not an {@see IInvitationTransport}.
	 * @return void
	 */
	public function init($config)
	{
		parent::init($config);
		$this->loadInvitations($config);
		$this->getReminders()->setSubProperties(($config instanceof TXmlElement ? $config->getElementByTagName('reminders')?->getAttributes()->toArray() : $config['reminders']['properties'] ?? null) ?? []);
		$this->getApplication()->attachEventHandler('onAuthenticationComplete', [$this, 'registerShellAction']);
	}

	/**
	 * Reads the `<invitations>` element. In a PHP configuration it is the key `invitations`, with
	 * `properties` and `transport`, and the transport has `class` and `properties`.
	 * @param null|array<string, mixed>|TXmlElement $config the configuration of the module.
	 * @throws TConfigurationException when the transport is not an {@see IInvitationTransport}.
	 */
	private function loadInvitations($config): void
	{
		if ($config instanceof TXmlElement) {
			$element = $config->getElementByTagName('invitations');
			$properties = $element?->getAttributes()->toArray() ?? [];
			$transport = $element?->getElementByTagName('transport')?->getAttributes()->toArray();
			$class = $transport['class'] ?? '';
			unset($transport['class']);
		} else {
			$element = $config['invitations'] ?? null;
			$properties = $element['properties'] ?? [];
			$transport = isset($element['transport']) ? $element['transport']['properties'] ?? [] : null;
			$class = $element['transport']['class'] ?? '';
		}
		$this->getInvitations()->setSubProperties($properties);
		if ($transport !== null) {
			$type = Prado::usingClass($class);
			$component = is_string($type) && is_a($type, IInvitationTransport::class, true) ? Prado::createComponent($type) : null;
			if (!($component instanceof IInvitationTransport)) {
				throw new TConfigurationException('calendar_invitation_transport_invalid', $class);
			}
			if ($component instanceof TComponent) {
				$component->setSubProperties($transport);
			}
			$this->getInvitations()->setTransport($component);
		}
	}

	/**
	 * It checks no permissions; the methods of this module do.
	 * @return TInvitationManager what sends invitations and takes the answers.
	 * @since 0.4.0
	 */
	public function getInvitations(): TInvitationManager
	{
		return $this->_invitations ??= new TInvitationManager($this);
	}

	/**
	 * @param TInvitationManager $value what sends invitations and takes the answers.
	 * @since 0.4.0
	 */
	public function setInvitations(TInvitationManager $value): void
	{
		$this->_invitations = $value;
	}

	/**
	 * It checks no permissions.
	 * @return TReminderManager what finds and handles the reminders of events.
	 * @since 0.5.0
	 */
	public function getReminders(): TReminderManager
	{
		return $this->_reminders ??= new TReminderManager($this);
	}

	/**
	 * Adds the `calendar` command in a shell application, when there is a store.
	 * @param object $sender the application.
	 * @param mixed $param the parameter of the event.
	 */
	public function registerShellAction($sender, $param): void
	{
		$application = $this->getApplication();
		if ($application instanceof TShellApplication && ($this->_storeId !== '' || $this->_store !== null) && $this->dyRegisterShellAction(false) !== true) {
			$application->addShellActionClass(['class' => TCalendarShellAction::class, 'CalendarModule' => $this]);
		}
	}

	/**
	 * This module offers its cron tasks by a global event.
	 * @return bool true.
	 * @since 0.5.0
	 */
	public function getAutoGlobalListen()
	{
		return true;
	}

	/**
	 * Offers the cron tasks of stored calendars, for an application that keeps its tasks in a database.
	 * @param object $sender the cron module.
	 * @param mixed $param the parameter of the event.
	 * @return TCronTaskInfo[] the tasks.
	 * @since 0.5.0
	 */
	public function fxGetCronTaskInfos($sender, $param): array
	{
		if ($this->_storeId === '' && $this->_store === null) {
			return [];
		}
		return [
			new TCronTaskInfo('calendarreminders', TCalendarReminderTask::class, $this->getID(), Prado::localize('Calendar Reminder Task'), Prado::localize('Handles the reminders of events that are due.')),
			new TCronTaskInfo('calendarreplies', TCalendarReplyTask::class, $this->getID(), Prado::localize('Calendar Reply Task'), Prado::localize('Reads the answers to invitations from a mailbox.')),
		];
	}

	/**
	 * @param \Prado\Security\Permissions\TPermissionsManager $manager the permissions manager.
	 * @return TPermissionEvent[] the permissions of this module.
	 */
	public function getPermissions($manager)
	{
		// All visitors who are not signed in have the same name, so they own nothing.
		$owner = [new TUserOwnerRule('allow', '@')];
		return [
			new TPermissionEvent(self::PERM_READ, 'Read calendars.', 'dyCalendarRead', $owner),
			new TPermissionEvent(self::PERM_WRITE, 'Change the events of calendars.', 'dyCalendarWrite', $owner),
			new TPermissionEvent(self::PERM_MANAGE, 'Make, change and delete calendars.', 'dyCalendarManage', $owner),
			new TPermissionEvent(self::PERM_SHELL, 'Use the calendar shell command.', 'dyRegisterShellAction'),
		];
	}

	/**
	 * @return string the ID of the module that stores calendars.
	 */
	public function getStoreID(): string
	{
		return $this->_storeId;
	}

	/**
	 * @param string $value the ID of a module that is an {@see ICalendarStore}.
	 */
	public function setStoreID($value): void
	{
		$this->_storeId = TPropertyValue::ensureString($value);
		$this->_store = null;
	}

	/**
	 * The store checks no permissions and raises no events; the methods of this module do.
	 * @throws TConfigurationException when there is no store.
	 * @return ICalendarStore the store.
	 */
	public function getStore(): ICalendarStore
	{
		if ($this->_store === null) {
			if ($this->_storeId === '') {
				throw new TConfigurationException('calendar_module_store_required');
			}
			$store = $this->getApplication()->getModule($this->_storeId);
			if (!($store instanceof ICalendarStore)) {
				throw new TConfigurationException('calendar_module_store_invalid', $this->_storeId);
			}
			$this->_store = $store;
		}
		return $this->_store;
	}

	/**
	 * @param ICalendarStore $value the store.
	 */
	public function setStore(ICalendarStore $value): void
	{
		$this->_store = $value;
	}

	/**
	 * @return int the events one query looks at. Default 5,000.
	 */
	public function getMaxObjects(): int
	{
		return $this->_maxObjects;
	}

	/**
	 * @param int|string $value the events one query looks at.
	 * @throws TConfigurationException when it is less than 1.
	 */
	public function setMaxObjects($value): void
	{
		$value = TPropertyValue::ensureInteger($value);
		if ($value < 1) {
			throw new TConfigurationException('calendar_module_maxobjects_invalid', $value);
		}
		$this->_maxObjects = $value;
	}

	/**
	 * @return TRecurrenceLimits the limits of queries. Set them as `RecurrenceLimits.MaxOccurrences`.
	 */
	public function getRecurrenceLimits(): TRecurrenceLimits
	{
		return $this->_recurrenceLimits ??= new TRecurrenceLimits();
	}

	/**
	 * @return TICalLimits the limits of imported files. Set them as `ImportLimits.MaxInputSize`.
	 */
	public function getImportLimits(): TICalLimits
	{
		return $this->_importLimits ??= new TICalLimits();
	}

	/**
	 * @return string the title events have in a feed that shows only when they are. Default `Busy`.
	 */
	public function getBusyText(): string
	{
		return $this->_busyText;
	}

	/**
	 * @param string $value the title events have in a feed that shows only when they are.
	 */
	public function setBusyText($value): void
	{
		$this->_busyText = TPropertyValue::ensureString($value);
	}

	/**
	 * @param int $id the ID of a calendar.
	 * @throws TInvalidOperationException when the user may not read it.
	 * @return ?TCalendarInfo the calendar, or null when there is none.
	 */
	public function getCalendar(int $id): ?TCalendarInfo
	{
		$calendar = $this->getStore()->getCalendar($id);
		if ($calendar !== null) {
			$this->checkPermission(self::PERM_READ, $calendar, $calendar->getOwner());
		}
		return $calendar;
	}

	/**
	 * @param string $owner the name of a user, or empty for the calendars without an owner.
	 * @throws TInvalidOperationException when the user may not read them.
	 * @return TCalendarInfo[] the calendars of the user.
	 */
	public function getCalendars(string $owner): array
	{
		$this->checkPermission(self::PERM_READ, null, $owner);
		return $this->getStore()->getCalendars($owner);
	}

	/**
	 * Adds a calendar when it has no ID, and otherwise changes it.
	 * @param TCalendarInfo $calendar the calendar.
	 * @throws TInvalidOperationException when the user may not, or it has an ID that does not exist.
	 * @return TCalendarInfo the calendar as it is stored.
	 */
	public function saveCalendar(TCalendarInfo $calendar): TCalendarInfo
	{
		if ($calendar->getID() !== null) {
			$this->requireCalendar($calendar->getID(), self::PERM_MANAGE);
		}
		// Also for the new owner, so that nobody gives calendars to others.
		$this->checkPermission(self::PERM_MANAGE, $calendar, $calendar->getOwner());
		return $this->getStore()->saveCalendar($calendar);
	}

	/**
	 * Deletes a calendar with its objects and feed links.
	 * @param int $id the ID of the calendar.
	 * @throws TInvalidOperationException when the user may not, or there is no such calendar.
	 */
	public function deleteCalendar(int $id): void
	{
		$this->requireCalendar($id, self::PERM_MANAGE);
		$this->getStore()->deleteCalendar($id);
	}

	/**
	 * Finds the occurrences of the events of calendars in a window of time.
	 * @param int[] $calendarIds the IDs of the calendars.
	 * @param int $from the first instant.
	 * @param int $to the instant after the window.
	 * @param ?string $timeZone the zone of whole days and of times without a zone, usually that of the person who looks; null for that of each calendar.
	 * @throws TInvalidDataValueException when the window is empty or too long, or there is no such zone.
	 * @throws TInvalidOperationException when the user may not read a calendar, or there is none with an ID.
	 * @return TOccurrenceList the occurrences. It is truncated when a limit was reached.
	 */
	public function getOccurrences(array $calendarIds, int $from, int $to, ?string $timeZone = null): TOccurrenceList
	{
		$resolvers = [];
		foreach ($calendarIds as $id) {
			$calendar = $this->requireCalendar($id, self::PERM_READ);
			$resolvers[$id] = new TCalendarTimeZoneResolver($timeZone ?? ($calendar->getTimeZone() ?: $this->getDefaultTimeZone()));
		}
		$limits = $this->getRecurrenceLimits();
		$incomplete = false;
		$list = TRecurrenceSet::query($this->createSets($resolvers, $from, $to, $limits, $incomplete), $from, $to, $limits);
		if ($incomplete) {
			$list = new TOccurrenceList($list->toArray(), [...$list->getTruncations(), ['', $from]]);
		}
		if ($list->getIsTruncated()) {
			Prado::warning('A query of the calendars ' . implode(', ', array_keys($resolvers)) . ' reached a limit. ' . count($list->getTruncations()) . ' events are incomplete.', self::class);
		}
		return $list;
	}

	/**
	 * Finds when the calendars are busy.
	 * @param int[] $calendarIds the IDs of the calendars.
	 * @param int $from the first instant.
	 * @param int $to the instant after the window.
	 * @param ?string $timeZone the zone of whole days and of times without a zone, or null for that of each calendar.
	 * @return TFreeBusyPeriod[] the busy time in order.
	 */
	public function getFreeBusy(array $calendarIds, int $from, int $to, ?string $timeZone = null): array
	{
		return (new TFreeBusyCalculator())->calculate($this->getOccurrences($calendarIds, $from, $to, $timeZone), $from, $to);
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of the event.
	 * @throws TInvalidOperationException when the user may not read the calendar, or there is none.
	 * @return ?TCalendarObject what is stored, or null. {@see TCalendarObject::getEvent} has the event, and {@see TCalendarObject::getETag} what {@see saveEvent} takes.
	 */
	public function getObject(int $calendarId, string $uid): ?TCalendarObject
	{
		$this->requireCalendar($calendarId, self::PERM_READ);
		return $this->getStore()->getObjectByUid($calendarId, $uid);
	}

	/**
	 * Adds an event, or replaces the one with its UID. When it changed, its DTSTAMP and
	 * LAST-MODIFIED become the time of the change.
	 *
	 * When the event has an organizer, its SEQUENCE grows as RFC 5546 asks. Answers of attendees
	 * the event does not have are kept, and when the times change, all have to answer again. This
	 * sends nothing; {@see sendInvitations} does.
	 * @param int $calendarId the ID of the calendar.
	 * @param TCalendarEvent $event the event with its changed occurrences.
	 * @param ?string $ifMatch the ETag the stored event must have, {@see ICalendarStore::IF_NONE} when there must be none, or null to save in any case.
	 * @throws TInvalidDataValueException when the event is incomplete.
	 * @throws TInvalidOperationException when the user may not write to the calendar, a handler refuses the event, or `$ifMatch` does not hold.
	 * @return TCalendarObject what is stored.
	 */
	public function saveEvent(int $calendarId, TCalendarEvent $event, ?string $ifMatch = null): TCalendarObject
	{
		$this->requireCalendar($calendarId, self::PERM_WRITE);
		$store = $this->getStore();
		$components = $event->toComponents();
		$previous = null;
		$saved = $store->transact($calendarId, function () use ($store, $calendarId, $event, $components, $ifMatch, &$previous): TCalendarObject {
			$previous = $store->getObjectByUid($calendarId, $event->getUid());
			$old = $previous?->getCalendar()->getComponents() ?? [];
			TItipBuilder::revise($components, array_filter($old, fn (TICalComponent $component) => $component->getName() === 'VEVENT'));
			$now = TICalProperty::dateTimes('DTSTAMP', TICalDateTime::fromTimestamp($this->getClock()->time()));
			$writer = new TICalWriter();
			$plain = fn (array $list) => array_map(fn (TICalComponent $component) => $writer->write((clone $component)->removeProperties('DTSTAMP', 'LAST-MODIFIED')), array_values($list));
			if ($previous !== null && $plain($components) === $plain(array_filter($old, fn (TICalComponent $component) => $component->getName() !== 'VTIMEZONE'))) {
				return $store->putObject($previous, $ifMatch);
			}
			$builder = $this->createBuilder();
			// An imported event can use a zone only its own file defines.
			foreach ($old as $component) {
				if ($component->getName() === 'VTIMEZONE' && TCalendarTimeZoneResolver::findName($component->getText('TZID') ?? '') === null) {
					$builder->addComponent($component);
				}
			}
			foreach ($components as $component) {
				$component->setProperty($now);
				$component->setProperty(new TICalProperty('LAST-MODIFIED', $now->getRawValue()));
				$builder->addComponent($component);
			}
			$object = TCalendarObject::fromText($calendarId, $previous?->getName() ?? '', $writer->write($builder->build()), $this->getRecurrenceLimits());
			$this->raiseSaving($object, $previous);
			return $store->putObject($object, $ifMatch);
		});
		if ($previous?->getETag() !== $saved->getETag()) {
			$this->onObjectSaved(new TCalendarObjectEventParameter($saved, $previous));
		}
		return $saved;
	}

	/**
	 * Changes the stored text of an object while others cannot. This is for the package itself:
	 * it checks no permissions.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID.
	 * @param \Closure(TICalComponent, TCalendarObject): bool $change changes the VCALENDAR, and tells whether to save it.
	 * @throws TInvalidOperationException when there is no such object, or a handler refuses the change.
	 * @return TCalendarObject what is stored.
	 * @internal
	 * @since 0.4.0
	 */
	public function changeObject(int $calendarId, string $uid, \Closure $change): TCalendarObject
	{
		$store = $this->getStore();
		$previous = null;
		$saved = $store->transact($calendarId, function () use ($store, $calendarId, $uid, $change, &$previous): TCalendarObject {
			$previous = $store->getObjectByUid($calendarId, $uid) ?? throw new TInvalidOperationException('calendar_object_unknown', $calendarId);
			$calendar = $previous->getCalendar();
			if (!$change($calendar, $previous)) {
				return $previous;
			}
			$object = TCalendarObject::fromText($calendarId, $previous->getName(), (new TICalWriter())->write($calendar), $this->getRecurrenceLimits());
			$this->raiseSaving($object, $previous);
			return $store->putObject($object);
		});
		if ($previous?->getETag() !== $saved->getETag()) {
			$this->onObjectSaved(new TCalendarObjectEventParameter($saved, $previous));
		}
		return $saved;
	}

	/**
	 * Sends invitations, updates and cancellations to the attendees of an event who need one, as
	 * {@see TInvitationManager} describes. Calling it again sends only what is new or failed.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of the event.
	 * @param ?string $organizer the address of the user for whom it is sent, which must be the organizer of the event; null for the `Organizer` of the invitations.
	 * @throws TInvalidOperationException when the user may not write to the calendar, or the event cannot be sent.
	 * @return TInvitationResult who got a message.
	 * @since 0.4.0
	 */
	public function sendInvitations(int $calendarId, string $uid, ?string $organizer = null): TInvitationResult
	{
		$this->requireCalendar($calendarId, self::PERM_WRITE);
		return $this->getInvitations()->send($calendarId, $uid, $organizer);
	}

	/**
	 * Marks an event as cancelled and tells the attendees. Do this before {@see deleteObject},
	 * which tells nobody.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of the event.
	 * @param ?string $organizer the address of the user for whom it is sent, as in {@see sendInvitations}.
	 * @throws TInvalidOperationException when the user may not write to the calendar, or the event cannot be sent.
	 * @return TInvitationResult who got a message.
	 * @since 0.4.0
	 */
	public function cancelInvitations(int $calendarId, string $uid, ?string $organizer = null): TInvitationResult
	{
		$this->requireCalendar($calendarId, self::PERM_WRITE);
		return $this->getInvitations()->cancel($calendarId, $uid, $organizer);
	}

	/**
	 * Saves an answer that came by mail and that {@see onReplyHeld} was raised for, after the
	 * organizer has confirmed it.
	 * @param int $calendarId the ID of the calendar.
	 * @param TItipReply $reply the answer.
	 * @throws TInvalidOperationException when the user may not write to the calendar, or the sender was not invited.
	 * @return TReplyOutcome what became of it. An answer for a single occurrence that has no change of its own is still held.
	 * @since 0.5.0
	 */
	public function applyReply(int $calendarId, TItipReply $reply): TReplyOutcome
	{
		$this->requireCalendar($calendarId, self::PERM_WRITE);
		return (new TItipProcessor($this))->confirm($calendarId, $reply);
	}

	/**
	 * Deletes an event, task or journal entry.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID.
	 * @param ?string $ifMatch the ETag the stored object must have, or null to delete it in any case.
	 * @throws TInvalidOperationException when the user may not write to the calendar, or `$ifMatch` does not hold.
	 * @return bool whether there was one.
	 */
	public function deleteObject(int $calendarId, string $uid, ?string $ifMatch = null): bool
	{
		$this->requireCalendar($calendarId, self::PERM_WRITE);
		$store = $this->getStore();
		$object = $store->getObjectByUid($calendarId, $uid);
		if ($object === null || !$store->deleteObject($calendarId, $object->getName(), $ifMatch)) {
			return false;
		}
		$this->onObjectDeleted(new TCalendarObjectEventParameter($object));
		return true;
	}

	/**
	 * Puts the content of a file into a calendar, as {@see TCalendarImporter} describes.
	 * @param int $calendarId the ID of the calendar.
	 * @param StreamInterface|string $source the text of the file, or a stream of it.
	 * @throws TInvalidDataValueException when the file has no calendar or is too large. Nothing is stored then.
	 * @throws TInvalidOperationException when the user may not write to the calendar, or there is none.
	 * @return TCalendarImportResult what was done.
	 */
	public function import(int $calendarId, StreamInterface|string $source): TCalendarImportResult
	{
		$this->requireCalendar($calendarId, self::PERM_WRITE);
		$importer = new TCalendarImporter(
			$this->getStore(),
			$this->getImportLimits(),
			$this->getRecurrenceLimits(),
			$this->raiseSaving(...),
			fn (TCalendarObject $object, ?TCalendarObject $previous) => $this->onObjectSaved(new TCalendarObjectEventParameter($object, $previous))
		);
		return $importer->import($calendarId, $source);
	}

	/**
	 * Makes one calendar of everything stored in one, to download it.
	 * @param int $calendarId the ID of the calendar.
	 * @throws TInvalidOperationException when the user may not read it, or there is none.
	 * @return TICalComponent the VCALENDAR.
	 */
	public function export(int $calendarId): TICalComponent
	{
		return $this->createCalendar($this->requireCalendar($calendarId, self::PERM_READ));
	}

	/**
	 * Makes a secret link to the feed of a calendar. The secret is only in the object this
	 * returns, so show the address right away:
	 * ```php
	 * $token = $module->createFeedToken($id, TCalendarFeedToken::DETAIL_BUSY, 'Colleagues');
	 * $path = $this->getRequest()->constructUrl('feed', 'calendar', ['token' => $token->getSecret()], false);
	 * ```
	 * @param int $calendarId the ID of the calendar.
	 * @param string $detail {@see TCalendarFeedToken::DETAIL_FULL} or {@see TCalendarFeedToken::DETAIL_BUSY}.
	 * @param string $label what the owner calls the link.
	 * @throws TInvalidOperationException when the user may not manage the calendar, or there is none.
	 * @return TCalendarFeedToken the link with its secret.
	 */
	public function createFeedToken(int $calendarId, string $detail = TCalendarFeedToken::DETAIL_FULL, string $label = ''): TCalendarFeedToken
	{
		$this->requireCalendar($calendarId, self::PERM_MANAGE);
		$token = TCalendarFeedToken::create($calendarId, $detail, $label, $this->getClock()->time());
		return $token->with($this->getStore()->saveFeedToken($token)->getID(), null, null, true);
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @throws TInvalidOperationException when the user may not manage the calendar, or there is none.
	 * @return TCalendarFeedToken[] its links, with the revoked ones, without their secrets.
	 */
	public function getFeedTokens(int $calendarId): array
	{
		$this->requireCalendar($calendarId, self::PERM_MANAGE);
		return $this->getStore()->getFeedTokens($calendarId);
	}

	/**
	 * Makes a feed link stop working.
	 * @param int $calendarId the ID of the calendar.
	 * @param int $tokenId the ID of the link.
	 * @throws TInvalidOperationException when the user may not manage the calendar, or there is none.
	 * @return bool whether the calendar has such a link that worked.
	 */
	public function revokeFeedToken(int $calendarId, int $tokenId): bool
	{
		foreach ($this->getFeedTokens($calendarId) as $token) {
			if ($token->getID() === $tokenId && $token->getRevoked() === null) {
				$this->getStore()->saveFeedToken($token->with($tokenId, $token->getLastUsed(), $this->getClock()->time()));
				return true;
			}
		}
		return false;
	}

	/**
	 * Supplies the calendar of a feed link. The link itself is the permission, as a calendar
	 * program sends no user.
	 * @param THttpRequest $request the request, with the secret as its `token` parameter.
	 * @return ?TICalComponent the VCALENDAR, or null when there is no such link or it was revoked.
	 */
	public function getCalendarData(THttpRequest $request): ?TICalComponent
	{
		$secret = $request->itemAt('token');
		if (!is_string($secret) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $secret)) {
			return null;
		}
		$store = $this->getStore();
		$token = $store->getFeedToken(TCalendarFeedToken::hash($secret));
		$calendar = $token === null || $token->getRevoked() !== null ? null : $store->getCalendar($token->getCalendarID());
		if ($token === null || $calendar === null) {
			return null;
		}
		$now = $this->getClock()->time();
		if ($now - ($token->getLastUsed() ?? 0) >= self::LAST_USED_INTERVAL) {
			$store->saveFeedToken($token->with($token->getID(), $now, null));
		}
		return $this->createCalendar($calendar, $token->getDetail() !== TCalendarFeedToken::DETAIL_FULL);
	}

	/**
	 * Raised before an object is saved. A handler refuses it by setting IsValid of the
	 * parameter to false, with a Reason. It runs while the calendar is locked, so keep it short.
	 * @param TCalendarObjectEventParameter $param the object.
	 */
	public function onObjectSaving(TCalendarObjectEventParameter $param): void
	{
		$this->raiseEvent('onObjectSaving', $this, $param);
	}

	/**
	 * Raised after an object is saved, when that changed it.
	 * @param TCalendarObjectEventParameter $param the object.
	 */
	public function onObjectSaved(TCalendarObjectEventParameter $param): void
	{
		$this->raiseEvent('onObjectSaved', $this, $param);
	}

	/**
	 * Raised after an object is deleted.
	 * @param TCalendarObjectEventParameter $param the object.
	 */
	public function onObjectDeleted(TCalendarObjectEventParameter $param): void
	{
		$this->raiseEvent('onObjectDeleted', $this, $param);
	}

	/**
	 * Raised after an attendee gave a new answer.
	 * @param TInvitationReplyEventParameter $param the event and the answer.
	 * @since 0.4.0
	 */
	public function onInvitationReplied(TInvitationReplyEventParameter $param): void
	{
		$this->raiseEvent('onInvitationReplied', $this, $param);
	}

	/**
	 * Raised for an answer that came by mail and was not saved, as anybody could have written it,
	 * or it is for a single occurrence. Tell the organizer, and save it with {@see applyReply}.
	 * @param TReplyHeldEventParameter $param the answer and why it was held.
	 * @since 0.5.0
	 */
	public function onReplyHeld(TReplyHeldEventParameter $param): void
	{
		$this->raiseEvent('onReplyHeld', $this, $param);
	}

	/**
	 * Raised when a reminder of an occurrence is due, in a cron task without a user. Afterwards
	 * the global event `fxNotify` is raised for the recipients, for a package that delivers
	 * notifications. Its parameter is a {@see TEventParameter} of an array with:
	 *
	 * | Key | Value |
	 * |---|---|
	 * | `type` | `calendar.reminder` |
	 * | `recipients` | the names of the users |
	 * | `data` | `title`, `message`, `location`, `start` and `end` as instants, `allDay`, `timeZone`, `calendar` and `uid` |
	 * | `options` | `DedupeKey`, and `Url` when a handler set one |
	 * @param TReminderEventParameter $param the reminder. A handler can change the recipients.
	 * @since 0.5.0
	 */
	public function onReminderDue(TReminderEventParameter $param): void
	{
		$this->raiseEvent('onReminderDue', $this, $param);
		if ($param->getRecipients() === []) {
			return;
		}
		$occurrence = $param->getOccurrence();
		$event = $occurrence->getEvent();
		$this->raiseEvent('fxNotify', $this, new TEventParameter([
			'type' => 'calendar.reminder',
			'recipients' => $param->getRecipients(),
			'data' => [
				'title' => $event->getSummary() ?? '', 'message' => $param->getMessage(), 'location' => $event->getLocation() ?? '',
				'start' => $occurrence->getStartTimestamp(), 'end' => $occurrence->getEndTimestamp(), 'allDay' => $occurrence->getAllDay(),
				'timeZone' => $param->getCalendar()->getTimeZone() ?: $this->getDefaultTimeZone(),
				'calendar' => $param->getObject()->getCalendarID(), 'uid' => $param->getObject()->getUid(),
			],
			'options' => ['DedupeKey' => $param->getDedupeKey()] + ($param->getUrl() === '' ? [] : ['Url' => $param->getUrl()]),
		]));
	}

	/**
	 * @param TCalendarObject $object the object.
	 * @param ?TCalendarObject $previous the object it replaces.
	 * @throws TInvalidOperationException when a handler refuses it.
	 */
	private function raiseSaving(TCalendarObject $object, ?TCalendarObject $previous): void
	{
		$param = new TCalendarObjectEventParameter($object, $previous);
		$this->onObjectSaving($param);
		if (!$param->getIsValid()) {
			throw new TInvalidOperationException('calendar_object_refused', $param->getReason());
		}
	}

	/**
	 * @param int $id the ID of a calendar.
	 * @param string $permission what the user needs.
	 * @throws TInvalidOperationException when there is no such calendar, or the user does not have the permission.
	 * @return TCalendarInfo the calendar.
	 */
	private function requireCalendar(int $id, string $permission): TCalendarInfo
	{
		$calendar = $this->getStore()->getCalendar($id);
		if ($calendar === null) {
			throw new TInvalidOperationException('calendar_unknown', $id);
		}
		$this->checkPermission($permission, $calendar, $calendar->getOwner());
		return $calendar;
	}

	/**
	 * @param string $permission what the user needs.
	 * @param ?TCalendarInfo $calendar the calendar, or null for all of the owner.
	 * @param string $owner the owner.
	 * @throws TInvalidOperationException when the user does not have the permission.
	 */
	private function checkPermission(string $permission, ?TCalendarInfo $calendar, string $owner): void
	{
		$extra = ['extra' => ['username' => $owner]];
		$refused = match ($permission) {
			self::PERM_READ => $this->dyCalendarRead(false, $calendar, $extra),
			self::PERM_WRITE => $this->dyCalendarWrite(false, $calendar, $extra),
			default => $this->dyCalendarManage(false, $calendar, $extra),
		};
		if ($refused === true) {
			$action = 'using ' . ($calendar?->getID() === null ? 'calendars' : 'the calendar ' . $calendar->getID());
			$this->dyLogPermissionFailed($permission, $action);
			throw new TInvalidOperationException('calendar_permission_denied', $permission);
		}
	}

	/**
	 * Reads the events that may be in a window.
	 * @param array<int, TCalendarTimeZoneResolver> $resolvers the zones by the ID of the calendar.
	 * @param int $from the first instant.
	 * @param int $to the instant after the window.
	 * @param TRecurrenceLimits $limits the limits.
	 * @param bool $incomplete is set to true when there are more events than may be read.
	 * @return \Generator<int, TRecurrenceSet> the events.
	 */
	private function createSets(array $resolvers, int $from, int $to, TRecurrenceLimits $limits, bool &$incomplete): \Generator
	{
		$count = $size = 0;
		foreach ($this->getStore()->findObjects(array_keys($resolvers), $from, $to, $this->_maxObjects + 1) as $object) {
			$size += strlen($object->getData());
			if (++$count > $this->_maxObjects || $size > self::MAX_QUERY_SIZE) {
				$incomplete = true;
				return;
			}
			try {
				$sets = TRecurrenceSet::fromCalendar($object->getCalendar(), $resolvers[$object->getCalendarID()], $limits);
			} catch (TInvalidDataValueException $e) {
				// It was stored with higher limits.
				Prado::warning('The calendar object ' . $object->getID() . ' cannot be used: ' . $e->getMessage(), self::class);
				$incomplete = true;
				continue;
			}
			foreach ($sets as $set) {
				$set->setCalendarID($object->getCalendarID());
				yield $set;
			}
		}
	}

	/**
	 * Makes one calendar of all objects of a stored calendar.
	 * @param TCalendarInfo $info the calendar.
	 * @param bool $busyOnly whether only the times of events are shown.
	 * @return TICalComponent the VCALENDAR.
	 */
	private function createCalendar(TCalendarInfo $info, bool $busyOnly = false): TICalComponent
	{
		$builder = $this->createBuilder();
		if (!$busyOnly) {
			$builder->setName($info->getName());
			$builder->setDescription($info->getDescription());
		}
		$calendar = $builder->build();
		$zones = [];
		foreach ($this->getStore()->getObjects((int) $info->getID()) as $object) {
			if ($busyOnly && $object->getComponentName() !== 'VEVENT') {
				continue;
			}
			$source = $object->getCalendar();
			$renames = [];
			foreach ($source->getComponents('VTIMEZONE') as $zone) {
				$id = $zone->getText('TZID') ?? '';
				if (TCalendarTimeZoneResolver::findName($id) !== null) {
					continue; // Zones of the database are added below.
				}
				// Two files can mean different zones by one name.
				for ($name = $id, $i = 2; isset($zones[$name]) && !$this->isSameZone($zones[$name], $zone); $i++) {
					$name = $id . '-' . $i;
				}
				if (!isset($zones[$name])) {
					$zones[$name] = $zone->setProperty(TICalProperty::text('TZID', $name));
					$calendar->addComponent($zones[$name]);
				}
				if ($name !== $id) {
					$renames[$id] = $name;
				}
			}
			foreach ($source->getComponents() as $component) {
				if ($component->getName() !== 'VTIMEZONE') {
					$component = $renames === [] ? $component : $this->renameZones($component, $renames);
					$calendar->addComponent($busyOnly ? TCalendarFeed::reduceEvent($component, $this->_busyText) : $component);
				}
			}
		}
		$unknown = (new TVTimeZoneBuilder())->addTo($calendar);
		if ($unknown !== []) {
			Prado::warning('The calendar ' . $info->getID() . ' uses ' . count($unknown) . ' time zones that nobody defines.', self::class);
		}
		return $calendar;
	}

	/**
	 * @param TICalComponent $a a VTIMEZONE.
	 * @param TICalComponent $b another.
	 * @return bool whether they are the same but for their names.
	 */
	private function isSameZone(TICalComponent $a, TICalComponent $b): bool
	{
		$writer = new TICalWriter();
		return $writer->write((clone $a)->removeProperties('TZID')) === $writer->write((clone $b)->removeProperties('TZID'));
	}

	/**
	 * @param TICalComponent $component a component.
	 * @param array<string, string> $names the new TZIDs by the old ones.
	 * @return TICalComponent a copy that uses the new ones.
	 */
	private function renameZones(TICalComponent $component, array $names): TICalComponent
	{
		$copy = new TICalComponent($component->getName());
		foreach ($component->getProperties() as $property) {
			$name = $names[$property->getParameter('TZID') ?? ''] ?? null;
			$copy->addProperty($name === null ? $property : $property->withParameter('TZID', $name));
		}
		return $copy->setComponents(array_map(fn (TICalComponent $child) => $this->renameZones($child, $names), $component->getComponents()));
	}
}
