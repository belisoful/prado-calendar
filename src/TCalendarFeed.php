<?php

/**
 * TCalendarFeed class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDuration;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\TimeZone\TVTimeZoneBuilder;
use Prado\Exceptions\TConfigurationException;
use Prado\Exceptions\THttpException;
use Prado\Prado;
use Prado\TApplicationComponent;
use Prado\TPropertyValue;
use Prado\Web\Services\IFeedContentProvider;

/**
 * TCalendarFeed class.
 *
 * Publishes a calendar through {@see \Prado\Web\Services\TFeedService}, for calendar programs
 * to subscribe to.
 * ```xml
 * <service id="feed" class="Prado\Web\Services\TFeedService">
 *     <feed id="events" class="Belisoful\Prado\Util\Calendar\TCalendarFeed"
 *         SourceClass="Application\Calendar\EventSource" Name="Events" RefreshInterval="PT12H" />
 * </service>
 * ```
 * The calendar comes from an {@see ICalendarSource}. The feed adds the time zones it uses, and
 * answers `304 Not Modified` to a program that already has it.
 *
 * ## What is left out
 * A feed address is easily passed on, so the feed publishes less than the source gives it:
 *
 * | Content | Published |
 * |---|---|
 * | Organizer, attendees and email reminders | With {@see setIncludeAttendees IncludeAttendees}. |
 * | Details of an event that is not public by its CLASS | With {@see setIncludePrivate IncludePrivate}; otherwise only when it is. |
 * | Details of the other events | Unless {@see setBusyOnly BusyOnly}. |
 *
 * The calendars of an {@see \Belisoful\Prado\Util\Calendar\Store\ICalendarStore} are published by the
 * calendar module: `SourceID="belisoful/prado-calendar"`. Its secret links decide which one.
 *
 * An event reduced to its times has {@see setBusyText BusyText} as its title. Tasks and
 * journals that are not public are left out whole, as they block no time.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TCalendarFeed extends TApplicationComponent implements IFeedContentProvider
{
	/** The properties that say when an event is, and nothing else about it. */
	public const TIME_PROPERTIES = [
		'UID', 'DTSTAMP', 'DTSTART', 'DTEND', 'DURATION', 'RRULE', 'RDATE', 'EXDATE', 'RECURRENCE-ID', 'SEQUENCE', 'STATUS', 'TRANSP',
	];

	private ?ICalendarSource $_source = null;

	private string $_sourceClass = '';

	private string $_sourceId = '';

	private string $_name = '';

	private ?TICalDuration $_refreshInterval = null;

	private bool $_includeAttendees = false;

	private bool $_includePrivate = false;

	private bool $_busyOnly = false;

	private string $_busyText = 'Busy';

	/**
	 * @param null|array<string, mixed>|\Prado\Xml\TXmlElement $config the configuration of the feed.
	 */
	public function init($config): void
	{
	}

	/**
	 * @return string `text/calendar`; the response adds the character set.
	 */
	public function getContentType()
	{
		return 'text/calendar';
	}

	/**
	 * @throws TConfigurationException when there is no source.
	 * @throws THttpException with status 404 when the source has no calendar for the request.
	 * @return string the calendar, or nothing when the program already has it.
	 */
	public function getFeedContent()
	{
		$request = $this->getRequest();
		$response = $this->getResponse();
		$calendar = $this->getSource()->getCalendarData($request);
		if ($calendar === null) {
			throw new THttpException(404, 'feedservice_feed_unknown', $request->getServiceParameter());
		}
		$content = (new TICalWriter())->write($this->prepare($calendar));
		$tag = $this->createTag($content);
		$response->appendHeader('ETag: ' . $tag);
		$response->appendHeader('Cache-Control: private, no-cache');
		if ($this->matchesTag($request->getHeaders(CASE_LOWER)['if-none-match'] ?? '', $tag)) {
			$response->setStatusCode(304);
			return '';
		}
		return $content;
	}

	/**
	 * Makes the calendar to publish from the one of the source, which stays as it is.
	 * @param TICalComponent $calendar the VCALENDAR of the source.
	 * @return TICalComponent the VCALENDAR to publish.
	 */
	protected function prepare(TICalComponent $calendar): TICalComponent
	{
		$calendar = clone $calendar;
		if ($calendar->getProperty('VERSION') === null) {
			$calendar->addProperty(new TICalProperty('VERSION', '2.0'));
		}
		// A source that made its own builder has the default PRODID, not that of the application.
		if (in_array($calendar->getText('PRODID'), [null, TCalendarBuilder::DEFAULT_PRODUCT_ID], true)) {
			$calendar->setProperty(TICalProperty::text('PRODID', $this->getProductID()));
		}
		if ($this->_name !== '') {
			TCalendarBuilder::nameCalendar($calendar, $this->_name);
		}
		if ($this->_refreshInterval !== null) {
			$calendar->setProperty(new TICalProperty('REFRESH-INTERVAL', (string) $this->_refreshInterval, ['VALUE' => 'DURATION']));
			$calendar->setProperty(new TICalProperty('X-PUBLISHED-TTL', (string) $this->_refreshInterval));
		}
		$this->redact($calendar);
		foreach ((new TVTimeZoneBuilder())->addTo($calendar) as $unknown) {
			Prado::warning('The calendar feed uses the time zone "' . mb_strimwidth($unknown, 0, 80, '…', 'UTF-8') . '", which it does not define.', self::class);
		}
		return $calendar;
	}

	/**
	 * Takes out what this feed does not publish.
	 * @param TICalComponent $calendar the VCALENDAR to change.
	 */
	protected function redact(TICalComponent $calendar): void
	{
		// One private occurrence tells about the others, so the whole UID counts as private.
		$private = [];
		foreach ($calendar->getComponents() as $component) {
			$class = strtoupper(trim($component->getText('CLASS') ?? ''));
			if ($class !== '' && $class !== TCalendarEvent::CLASS_PUBLIC) {
				$private[$component->getText('UID') ?? ''] = true;
			}
		}
		$components = [];
		foreach ($calendar->getComponents() as $component) {
			$name = $component->getName();
			$isTime = $name === 'VTIMEZONE' || $name === 'VFREEBUSY';
			if (!$isTime && ($this->_busyOnly || (!$this->_includePrivate && isset($private[$component->getText('UID') ?? ''])))) {
				if ($name === 'VEVENT') {
					$components[] = self::reduceEvent($component, $this->_busyText);
				}
				continue;
			}
			if (!$this->_includeAttendees && $name !== 'VTIMEZONE') {
				$component->removeProperties('ATTENDEE', 'ORGANIZER');
				$component->setComponents(array_filter(
					$component->getComponents(),
					fn (TICalComponent $child) => $child->getName() !== 'VALARM' || $child->getProperty('ATTENDEE') === null
				));
			}
			$components[] = $component;
		}
		$calendar->setComponents($components);
	}

	/**
	 * @param TICalComponent $event a VEVENT.
	 * @param string $title the title to give it.
	 * @return TICalComponent a VEVENT with only its times.
	 */
	public static function reduceEvent(TICalComponent $event, string $title): TICalComponent
	{
		$reduced = new TICalComponent('VEVENT');
		foreach ($event->getProperties() as $property) {
			if (in_array($property->getName(), self::TIME_PROPERTIES, true)) {
				$reduced->addProperty($property);
			}
		}
		return $reduced->addProperty(TICalProperty::text('SUMMARY', $title));
	}

	/**
	 * Makes a tag that stays the same while the calendar does. A DTSTAMP may be the time of
	 * the request, so it does not count, and the tag is weak.
	 * @param string $content the calendar text.
	 * @return string the entity tag.
	 */
	protected function createTag(string $content): string
	{
		return 'W/"' . substr(hash('sha256', (string) preg_replace('/^DTSTAMP[:;].*$/m', '', $content)), 0, 32) . '"';
	}

	/**
	 * @param string $header the If-None-Match header.
	 * @param string $tag the entity tag of the calendar.
	 * @return bool whether the header names the tag.
	 */
	protected function matchesTag(string $header, string $tag): bool
	{
		if (trim($header) === '*') {
			return true;
		}
		$plain = fn (string $value) => (string) preg_replace('/^W\//', '', trim($value));
		return in_array($plain($tag), array_map($plain, explode(',', $header)), true);
	}

	/**
	 * @return string the PRODID of the calendar module, or the default one when there is no module.
	 */
	protected function getProductID(): string
	{
		foreach ($this->getApplication()->getModulesByType(TCalendarModule::class) as $module) {
			if ($module instanceof TCalendarModule) {
				return $module->getProductID();
			}
		}
		return TCalendarBuilder::DEFAULT_PRODUCT_ID;
	}

	/**
	 * @throws TConfigurationException when there is no source, or it is not an {@see ICalendarSource}.
	 * @return ICalendarSource what supplies the calendar.
	 */
	public function getSource(): ICalendarSource
	{
		if ($this->_source === null) {
			if ($this->_sourceId !== '') {
				$source = $this->getApplication()->getModule($this->_sourceId);
			} elseif ($this->_sourceClass !== '') {
				$class = Prado::usingClass($this->_sourceClass);
				$source = is_string($class) && is_a($class, ICalendarSource::class, true) ? Prado::createComponent($class) : null;
			} else {
				throw new TConfigurationException('calendar_feed_source_required');
			}
			if (!($source instanceof ICalendarSource)) {
				throw new TConfigurationException('calendar_feed_source_invalid', $this->_sourceId ?: $this->_sourceClass);
			}
			$this->_source = $source;
		}
		return $this->_source;
	}

	/**
	 * @param ICalendarSource $value what supplies the calendar.
	 */
	public function setSource(ICalendarSource $value): void
	{
		$this->_source = $value;
	}

	/**
	 * @return string the class of the source.
	 */
	public function getSourceClass(): string
	{
		return $this->_sourceClass;
	}

	/**
	 * @param string $value the class of the source, an {@see ICalendarSource}.
	 */
	public function setSourceClass($value): void
	{
		$this->_sourceClass = TPropertyValue::ensureString($value);
		$this->_source = null;
	}

	/**
	 * @return string the ID of the module that is the source.
	 */
	public function getSourceID(): string
	{
		return $this->_sourceId;
	}

	/**
	 * @param string $value the ID of a module that is an {@see ICalendarSource}. It is used before a class.
	 */
	public function setSourceID($value): void
	{
		$this->_sourceId = TPropertyValue::ensureString($value);
		$this->_source = null;
	}

	/**
	 * @return string the name calendar programs show; empty for the one of the source.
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
	 * @return string how often programs should look for changes; empty when it is left to them.
	 */
	public function getRefreshInterval(): string
	{
		return (string) $this->_refreshInterval;
	}

	/**
	 * @param string $value how often programs should look for changes, such as `PT12H`. Many decide for themselves.
	 * @throws TConfigurationException when the value is not a duration above zero.
	 */
	public function setRefreshInterval($value): void
	{
		$value = TPropertyValue::ensureString($value);
		if ($value === '') {
			$this->_refreshInterval = null;
			return;
		}
		$interval = TICalDuration::fromString($value);
		if ($interval->getIsNegative() || $interval->getIsZero()) {
			throw new TConfigurationException('calendar_feed_refresh_invalid', $value);
		}
		$this->_refreshInterval = $interval;
	}

	/**
	 * @return bool whether organizers, attendees and email reminders are published. Default false.
	 */
	public function getIncludeAttendees(): bool
	{
		return $this->_includeAttendees;
	}

	/**
	 * @param bool|string $value whether organizers, attendees and email reminders are published.
	 */
	public function setIncludeAttendees($value): void
	{
		$this->_includeAttendees = TPropertyValue::ensureBoolean($value);
	}

	/**
	 * @return bool whether private and confidential items are published whole. Default false.
	 */
	public function getIncludePrivate(): bool
	{
		return $this->_includePrivate;
	}

	/**
	 * @param bool|string $value whether private and confidential items are published whole.
	 */
	public function setIncludePrivate($value): void
	{
		$this->_includePrivate = TPropertyValue::ensureBoolean($value);
	}

	/**
	 * @return bool whether only the times of events are published. Default false.
	 */
	public function getBusyOnly(): bool
	{
		return $this->_busyOnly;
	}

	/**
	 * @param bool|string $value whether only the times of events are published.
	 */
	public function setBusyOnly($value): void
	{
		$this->_busyOnly = TPropertyValue::ensureBoolean($value);
	}

	/**
	 * @return string the title of an event reduced to its times. Default `Busy`.
	 */
	public function getBusyText(): string
	{
		return $this->_busyText;
	}

	/**
	 * @param string $value the title of an event reduced to its times.
	 */
	public function setBusyText($value): void
	{
		$this->_busyText = TPropertyValue::ensureString($value);
	}
}
