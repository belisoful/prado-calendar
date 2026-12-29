<?php

/**
 * TOccurrenceList class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Recurrence;

use Belisoful\Prado\Util\Calendar\TimeZone\TSystemTimeZone;

/**
 * TOccurrenceList class.
 *
 * Occurrences in the order they start.
 *
 * **A list can be incomplete.** An event that repeats too often reaches a limit, and its later
 * occurrences are missing. {@see getIsTruncated} then is true, and {@see getTruncations} has the
 * events.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 * @implements \IteratorAggregate<int, TOccurrence>
 */
class TOccurrenceList implements \Countable, \IteratorAggregate
{
	/** @var TOccurrence[] */
	private array $_occurrences;

	/**
	 * @param TOccurrence[] $occurrences the occurrences, in any order.
	 * @param array<array{0: string, 1: int}> $truncations the UID of each incomplete event, and the instant from which occurrences are missing.
	 */
	public function __construct(array $occurrences = [], private readonly array $truncations = [])
	{
		usort($occurrences, fn (TOccurrence $a, TOccurrence $b) => [$a->getStartTimestamp(), !$a->getAllDay(), -$a->getEndTimestamp()] <=> [$b->getStartTimestamp(), !$b->getAllDay(), -$b->getEndTimestamp()]);
		$this->_occurrences = $occurrences;
	}

	/**
	 * @return int the number of occurrences.
	 */
	public function count(): int
	{
		return count($this->_occurrences);
	}

	/**
	 * @return \ArrayIterator<int, TOccurrence> the occurrences.
	 */
	public function getIterator(): \ArrayIterator
	{
		return new \ArrayIterator($this->toArray());
	}

	/**
	 * @return list<TOccurrence> the occurrences.
	 */
	public function toArray(): array
	{
		return array_values($this->_occurrences);
	}

	/**
	 * @return bool whether occurrences are missing because a limit was reached.
	 */
	public function getIsTruncated(): bool
	{
		return $this->truncations !== [];
	}

	/**
	 * @return array<array{0: string, 1: int}> the UID of each incomplete event, and the instant from which occurrences are missing.
	 */
	public function getTruncations(): array
	{
		return $this->truncations;
	}

	/**
	 * Makes one row for each occurrence, for a control that shows a calendar or a list.
	 *
	 * | Key | Value |
	 * |---|---|
	 * | `id` | text that is different for each occurrence and stays the same |
	 * | `uid` | the UID of the event |
	 * | `calendar_id` | the ID of the stored calendar it is in, or null |
	 * | `title`, `location` | plain text, or null |
	 * | `start`, `end` | `DateTimeImmutable` in the zone asked for; the end is not part of it, so whole days end at midnight after the last |
	 * | `all_day` | whether it lasts whole days |
	 * | `status` | TENTATIVE, CONFIRMED or CANCELLED, or null |
	 * | `color` | the name of a CSS color, or null |
	 * | `url` | an http or https address, or null |
	 *
	 * The text comes from the calendar, so encode it for display.
	 * @param string $timeZone the zone to show times in.
	 * @throws \Prado\Exceptions\TInvalidDataValueException when there is no such zone.
	 * @return list<array{id: string, uid: string, calendar_id: ?int, title: ?string, location: ?string, start: \DateTimeImmutable, end: \DateTimeImmutable, all_day: bool, status: ?string, color: ?string, url: ?string}> the rows.
	 */
	public function toRows(string $timeZone): array
	{
		$zone = (new TSystemTimeZone($timeZone))->getDateTimeZone();
		$rows = [];
		foreach ($this->toArray() as $occurrence) {
			$component = $occurrence->getComponent();
			$recurrenceId = $occurrence->getRecurrenceId();
			if ($occurrence->getAllDay()) {
				$start = new \DateTimeImmutable($occurrence->getStart() . 'T000000', $zone);
				$end = new \DateTimeImmutable($occurrence->getEnd() . 'T000000', $zone);
			} else {
				$start = (new \DateTimeImmutable('@' . $occurrence->getStartTimestamp()))->setTimezone($zone);
				$end = (new \DateTimeImmutable('@' . $occurrence->getEndTimestamp()))->setTimezone($zone);
			}
			$status = $component->getText('STATUS');
			$color = $component->getText('COLOR') ?? '';
			$url = $component->getProperty('URL')?->getRawValue() ?? '';
			$calendarId = $occurrence->getCalendarID();
			$rows[] = [
				'id' => ($calendarId === null ? '' : $calendarId . '/') . $occurrence->getUid() . ($recurrenceId === null ? '' : '/' . $recurrenceId),
				'uid' => $occurrence->getUid(),
				'calendar_id' => $calendarId,
				'title' => $component->getText('SUMMARY'),
				'location' => $component->getText('LOCATION'),
				'start' => $start,
				'end' => $end,
				'all_day' => $occurrence->getAllDay(),
				'status' => $status === null ? null : strtoupper($status),
				'color' => preg_match('/^[a-z]{1,30}$/Di', $color) ? strtolower($color) : null,
				'url' => preg_match('~^https?://[^\s"\'<>]+$~Di', $url) ? $url : null,
			];
		}
		return $rows;
	}
}
