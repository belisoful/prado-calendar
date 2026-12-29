<?php

/**
 * TCalendarImporter class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalLimits;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\ICal\TICalSplitter;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceLimits;
use Belisoful\Prado\Util\Calendar\Store\ICalendarStore;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TInvalidOperationException;
use Psr\Http\Message\StreamInterface;

/**
 * TCalendarImporter class.
 *
 * Puts the events, tasks and journal entries of a file into a stored calendar. An object with a
 * UID the calendar already has replaces the stored one, so importing a file again changes
 * nothing. Objects of the calendar that are not in the file stay.
 *
 * One bad object does not stop the others: it is refused, with the reason in the
 * {@see TCalendarImportResult}. Importing sends no mail, whoever the file lists as attendees.
 *
 * An application uses {@see TCalendarModule::import}, which also checks permissions and raises
 * events.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
class TCalendarImporter
{
	/** The objects written in one transaction, and the most text of them. */
	private const BATCH_COUNT = 100;
	private const BATCH_SIZE = 1000000;

	/**
	 * @param ICalendarStore $store where the calendar is.
	 * @param ?TICalLimits $limits the limits of the file, or null for the defaults.
	 * @param ?TRecurrenceLimits $recurrenceLimits the limits of recurrence, or null for the defaults.
	 * @param null|\Closure(TCalendarObject, ?TCalendarObject): void $saving is called before an object is written, with the one it replaces. A TInvalidOperationException refuses the object.
	 * @param null|\Closure(TCalendarObject, ?TCalendarObject): void $saved is called after an object is written for good.
	 */
	public function __construct(
		private readonly ICalendarStore $store,
		private readonly ?TICalLimits $limits = null,
		private readonly ?TRecurrenceLimits $recurrenceLimits = null,
		private readonly ?\Closure $saving = null,
		private readonly ?\Closure $saved = null
	) {
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param StreamInterface|string $source the text of the file, or a stream of it.
	 * @throws TInvalidDataValueException when the file has no calendar or is too large. Nothing is stored then.
	 * @throws TInvalidOperationException when the calendar does not exist.
	 * @return TCalendarImportResult what was done.
	 */
	public function import(int $calendarId, StreamInterface|string $source): TCalendarImportResult
	{
		if ($this->store->getCalendar($calendarId) === null) {
			throw new TInvalidOperationException('calendar_unknown', $calendarId);
		}
		$limits = $this->limits ?? new TICalLimits();
		$splitter = new TICalSplitter();
		$splitter->setLimits($limits);
		$recurrenceLimits = $this->recurrenceLimits === null ? new TRecurrenceLimits() : clone $this->recurrenceLimits;
		// Events that are slow to look at share one budget. When it is spent, their ends count as unknown.
		$steps = $recurrenceLimits->getMaxTotalSteps();
		$maxSteps = $recurrenceLimits->getMaxSteps();

		$counts = ['added' => 0, 'changed' => 0, 'unchanged' => 0, 'refused' => 0];
		$refusals = $batch = [];
		$size = 0;
		$refuse = function (string $uid, string $reason) use (&$counts, &$refusals, $limits): void {
			$counts['refused']++;
			if (count($refusals) < $limits->getMaxProblems()) {
				$refusals[] = [mb_strimwidth($uid, 0, 200, '…', 'UTF-8'), $reason];
			}
		};
		foreach ($splitter->split($source) as $calendar) {
			$uid = $this->prepare($calendar);
			try {
				$recurrenceLimits->setMaxSteps(max(1, min($maxSteps, $steps)));
				$object = TCalendarObject::fromText($calendarId, '', mb_scrub((new TICalWriter())->write($calendar), 'UTF-8'), $recurrenceLimits);
			} catch (TInvalidDataValueException $e) {
				$refuse($uid, $e->getMessage());
				continue;
			}
			$steps -= $object->getIndexSteps();
			$batch[] = $object;
			$size += strlen($object->getData());
			if (count($batch) >= self::BATCH_COUNT || $size >= self::BATCH_SIZE) {
				$this->store($calendarId, $batch, $counts, $refuse);
				$batch = [];
				$size = 0;
			}
		}
		$this->store($calendarId, $batch, $counts, $refuse);
		return new TCalendarImportResult($counts['added'], $counts['changed'], $counts['unchanged'], $counts['refused'], $refusals, $splitter->getProblems(), $splitter->getProblemCount());
	}

	/**
	 * Makes a calendar ready to be stored.
	 * @param TICalComponent $calendar the VCALENDAR with one UID, to change.
	 * @return string the UID.
	 */
	private function prepare(TICalComponent $calendar): string
	{
		// A stored calendar is not a message, and the others describe the whole file.
		$calendar->removeProperties('METHOD', 'NAME', 'DESCRIPTION', 'X-WR-CALNAME', 'X-WR-CALDESC', 'X-WR-TIMEZONE', 'REFRESH-INTERVAL', 'X-PUBLISHED-TTL');
		$uid = '';
		foreach ($calendar->getComponents() as $component) {
			if ($component->getName() === 'VTIMEZONE') {
				continue;
			}
			$uid = $component->getText('UID') ?? '';
			if ($uid === '') {
				// The same event gets the same UID when the file is imported again.
				$content = clone $component;
				$content->removeProperties('DTSTAMP');
				$uid = hash('sha256', (new TICalWriter())->write($content));
				$component->setProperty(TICalProperty::text('UID', $uid));
			}
		}
		return $uid;
	}

	/**
	 * Writes objects in one transaction.
	 * @param int $calendarId the ID of the calendar.
	 * @param TCalendarObject[] $objects the objects.
	 * @param array<string, int> $counts what was done, added to.
	 * @param \Closure(string, string): void $refuse is called with the UID of a refused object and the reason.
	 */
	private function store(int $calendarId, array $objects, array &$counts, \Closure $refuse): void
	{
		if ($objects === []) {
			return;
		}
		$written = $this->store->transact($calendarId, function () use ($calendarId, $objects, &$counts, $refuse): array {
			$written = [];
			foreach ($objects as $object) {
				$previous = $this->store->getObjectByUid($calendarId, $object->getUid());
				if ($previous?->hasSameContent($object)) {
					$counts['unchanged']++;
					continue;
				}
				$object = $previous === null ? $object : $object->withName($previous->getName());
				try {
					if ($this->saving !== null) {
						($this->saving)($object, $previous);
					}
					$written[] = [$this->store->putObject($object), $previous];
					$counts[$previous === null ? 'added' : 'changed']++;
				} catch (TInvalidOperationException $e) {
					$refuse($object->getUid(), $e->getMessage());
				}
			}
			return $written;
		});
		if ($this->saved !== null) {
			foreach ($written as [$object, $previous]) {
				($this->saved)($object, $previous);
			}
		}
	}
}
