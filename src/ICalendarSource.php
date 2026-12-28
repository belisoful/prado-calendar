<?php

/**
 * ICalendarSource class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Prado\Web\THttpRequest;

/**
 * ICalendarSource interface.
 *
 * Supplies the calendar a {@see TCalendarFeed} publishes. The source decides who may read it:
 * a feed program sends no session, so a private calendar needs a secret in its address that
 * the source checks.
 * ```php
 * class EventSource implements ICalendarSource
 * {
 *     public function getCalendarData(THttpRequest $request): ?TICalComponent
 *     {
 *         $builder = new TCalendarBuilder();
 *         foreach (EventRecord::finder()->findAll() as $record) {
 *             $event = new TCalendarEvent();
 *             $event->setUid("event-{$record->id}@example.com");
 *             $event->setSummary($record->title);
 *             $event->setStart(new DateTimeImmutable($record->starts, new DateTimeZone('Europe/Berlin')));
 *             $event->setDuration('PT1H');
 *             $builder->addEvent($event);
 *         }
 *         return $builder->build();
 *     }
 * }
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
interface ICalendarSource
{
	/**
	 * @param THttpRequest $request the request for the feed.
	 * @return ?TICalComponent the VCALENDAR, or null to answer that there is none (404).
	 */
	public function getCalendarData(THttpRequest $request): ?TICalComponent;
}
