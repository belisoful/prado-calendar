<?php

/**
 * TICalSplitter class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\TComponent;
use Psr\Http\Message\StreamInterface;

/**
 * TICalSplitter class.
 *
 * Reads a large calendar one UID at a time. Each result is a VCALENDAR with the components of
 * one UID, the properties of the original calendar, and the time zones those components name.
 * ```php
 * $splitter = new TICalSplitter();
 * foreach ($splitter->split($stream) as $calendar) {
 *     // the event, and the changed occurrences of it
 * }
 * ```
 *
 * The input is held as text and only one group is held as components, so the memory needed
 * stays near the size of the file. A component without a UID becomes a group of its own.
 *
 * The {@see TICalLimits} apply to the whole input, except
 * {@see TICalLimits::getMaxTotalProperties MaxTotalProperties}, which applies to each group.
 * Problems are complete when the last group has been read.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalSplitter extends TComponent
{
	use TICalProblemTrait;

	private const EMPTY_GROUP = ['text' => '', 'uid' => null, 'ids' => []];

	/**
	 * @param StreamInterface|string $source the input. A stream is read from where it stands.
	 * @throws TInvalidDataValueException when there is no calendar, a limit is passed, or the splitter is strict and there is a problem.
	 * @return \Generator<int, TICalComponent> one VCALENDAR for each UID, in the order they first appear.
	 */
	public function split(StreamInterface|string $source): \Generator
	{
		$this->resetProblems();
		[$head, $zones, $groups] = $this->group($source);
		$reader = new TICalReader();
		$reader->setLimits($this->getLimits());
		$reader->setStrict($this->getStrict());
		foreach (array_keys($groups) as $key) {
			[$text, $ids] = $groups[$key];
			unset($groups[$key]);
			$parts = ["0 BEGIN:VCALENDAR\n" . $head, ...array_values(array_intersect_key($zones, $ids)), $text, "0 END:VCALENDAR\n"];
			unset($text); // A group can be as large as the input, so it is not copied.
			$calendars = $reader->readLines($this->unpack($parts));
			foreach ($reader->getProblems() as $problem) {
				if (count($this->_problems) < $this->getLimits()->getMaxProblems()) {
					$this->_problems[] = $problem;
				}
			}
			$this->_problemCount += $reader->getProblemCount();
			$names = array_map(fn (TICalComponent $component) => $component->getName(), $calendars[0]->getComponents());
			if (array_diff($names, ['VTIMEZONE']) !== []) {
				yield $calendars[0];
			}
		}
	}

	/**
	 * Groups the lines by UID, as text with each line number in front of its line.
	 * @param StreamInterface|string $source the input.
	 * @throws TInvalidDataValueException when there is no calendar or a limit is passed.
	 * @return array{0: string, 1: array<string, string>, 2: array<string, array{0: string, 1: array<string, true>}>}
	 *   the calendar's own lines, the zones by TZID, and the groups with the TZIDs each names.
	 */
	private function group(StreamInterface|string $source): array
	{
		$head = $name = '';
		$zones = $groups = [];
		$open = self::EMPTY_GROUP;
		$depth = $components = 0;
		$inside = $seen = false;
		$maxComponents = $this->getLimits()->getMaxComponents();
		foreach ((new TICalLineReader($source, $this->getLimits()))->getLines() as $number => $line) {
			$isBegin = strncasecmp($line, 'BEGIN:', 6) === 0;
			$isEnd = !$isBegin && strncasecmp($line, 'END:', 4) === 0;
			$component = $isBegin || $isEnd ? strtoupper(trim(substr($line, $isBegin ? 6 : 4))) : '';
			if ($component === 'VCALENDAR') {
				$this->finish($open, $name, $zones, $groups);
				$open = self::EMPTY_GROUP;
				$depth = 0;
				$inside = $isBegin;
				$seen = $seen || $isBegin;
				$head = $isBegin ? '' : $head;
				continue;
			}
			if (!$inside) {
				continue;
			}
			if ($isBegin) {
				if (++$components > $maxComponents) {
					throw new TInvalidDataValueException('calendar_components_limit', $maxComponents);
				}
				if ($depth > 0 && in_array($component, TICalReader::TOP_COMPONENTS, true)) {
					$this->finish($open, $name, $zones, $groups);
					$open = self::EMPTY_GROUP;
					$depth = 0;
				}
				if ($depth++ === 0) {
					$name = $component;
				}
			} elseif ($depth === 0) {
				$head .= $number . ' ' . $line . "\n";
				continue;
			} elseif ($depth === 1 && $open['uid'] === null && preg_match('/^UID(?:;[^:]*)?:(.*)$/Dis', $line, $match)) {
				$open['uid'] = $match[1];
			} elseif ($name === 'VTIMEZONE' && $open['ids'] === [] && preg_match('/^TZID(?:;[^:]*)?:(.*)$/Dis', $line, $match)) {
				$open['ids'][$match[1]] = true;
			}
			if ($name !== 'VTIMEZONE' && preg_match('/^[^:]*?;TZID=(?:"([^"]*)"|([^";:]*))/i', $line, $match)) {
				$open['ids'][$match[2] ?? $match[1]] = true;
			}
			$open['text'] .= $number . ' ' . $line . "\n";
			if ($isEnd && ($component === $name || --$depth === 0)) {
				$this->finish($open, $name, $zones, $groups);
				$open = self::EMPTY_GROUP;
				$depth = 0;
			}
		}
		$this->finish($open, $name, $zones, $groups);
		if (!$seen) {
			throw new TInvalidDataValueException('calendar_input_none');
		}
		return [$head, $zones, $groups];
	}

	/**
	 * Files a finished component under its UID, or under its TZID when it is a time zone.
	 * @param array{text: string, uid: ?string, ids: array<string, true>} $open the lines of the component, its UID, and the TZIDs it names.
	 * @param string $name the name of the component.
	 * @param array<string, string> $zones the zones by TZID, added to.
	 * @param array<string, array{0: string, 1: array<string, true>}> $groups the groups, added to.
	 */
	private function finish(array $open, string $name, array &$zones, array &$groups): void
	{
		if ($open['text'] === '') {
			return;
		}
		if ($name === 'VTIMEZONE') {
			$zones[(string) array_key_first($open['ids'])] ??= $open['text'];
			return;
		}
		$key = $open['uid'] === null ? 'n' . count($groups) : 'u' . $open['uid'];
		$groups[$key] ??= ['', []];
		$groups[$key][0] .= $open['text'];
		$groups[$key][1] += $open['ids'];
	}

	/**
	 * @param string[] $parts lines with their numbers in front.
	 * @return \Generator<int, string> the lines by number.
	 */
	private function unpack(array $parts): \Generator
	{
		foreach ($parts as $text) {
			$position = 0;
			while (($end = strpos($text, "\n", $position)) !== false) {
				$space = (int) strpos($text, ' ', $position);
				yield (int) substr($text, $position, $space - $position) => substr($text, $space + 1, $end - $space - 1);
				$position = $end + 1;
			}
		}
	}
}
