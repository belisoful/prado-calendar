<?php

/**
 * TICalReader class file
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
 * TICalReader class.
 *
 * Reads iCalendar text (RFC 5545) into a tree of {@see TICalComponent}.
 * ```php
 * $reader = new TICalReader();
 * $calendar = $reader->read($text);
 * foreach ($calendar->getComponents('VEVENT') as $event) {
 *     echo $event->getText('SUMMARY');
 * }
 * foreach ($reader->getProblems() as $problem) {
 *     // $problem->getLine(), $problem->getMessage()
 * }
 * ```
 *
 * Real files often break the rules, so a malformed line is left out and reported, and a
 * component that never ends is left out without losing the others. {@see setStrict Strict}
 * refuses the file instead. The {@see TICalLimits} always refuse it.
 *
 * The reader checks the form of the text only. It does not check that an event has the
 * properties it needs or that they make sense together. Nothing in the result is safe HTML,
 * and no address in it is opened.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalReader extends TComponent
{
	use TICalProblemTrait;

	/** The components that stand directly in a calendar and nowhere else. */
	public const TOP_COMPONENTS = ['VEVENT', 'VTODO', 'VJOURNAL', 'VFREEBUSY', 'VTIMEZONE', 'VAVAILABILITY'];

	/**
	 * Reads the calendar of an input. When it has more than one, the others are left out and
	 * reported; {@see readAll} returns them all.
	 * @param StreamInterface|string $source the input. A stream is read from where it stands.
	 * @throws TInvalidDataValueException when there is no calendar, a limit is passed, or the reader is strict and there is a problem.
	 * @return TICalComponent the VCALENDAR.
	 */
	public function read(StreamInterface|string $source): TICalComponent
	{
		$calendars = $this->readAll($source);
		if (count($calendars) > 1) {
			$this->addProblem(0, fn () => new TInvalidDataValueException('calendar_input_several', count($calendars)));
		}
		return $calendars[0];
	}

	/**
	 * Reads every calendar of an input.
	 * @param StreamInterface|string $source the input. A stream is read from where it stands.
	 * @throws TInvalidDataValueException when there is no calendar, a limit is passed, or the reader is strict and there is a problem.
	 * @return non-empty-list<TICalComponent> the VCALENDAR components.
	 */
	public function readAll(StreamInterface|string $source): array
	{
		return $this->readLines((new TICalLineReader($source, $this->getLimits()))->getLines());
	}

	/**
	 * Reads every calendar of content lines that are already unfolded.
	 * @param iterable<int, string> $lines the lines, by line number.
	 * @throws TInvalidDataValueException when there is no calendar, a limit is passed, or the reader is strict and there is a problem.
	 * @return non-empty-list<TICalComponent> the VCALENDAR components.
	 */
	public function readLines(iterable $lines): array
	{
		$this->resetProblems();
		$limits = $this->getLimits();
		$maxDepth = $limits->getMaxDepth();
		$maxComponents = $limits->getMaxComponents();
		$maxProperties = $limits->getMaxProperties();
		$maxTotalProperties = $limits->getMaxTotalProperties();
		$maxParameters = $limits->getMaxParameters();

		$calendars = [];
		/** @var list<TICalComponent> $stack the components that have begun and not ended */
		$stack = [];
		$counts = [];
		$depth = $components = $total = $number = 0;
		$outside = false;

		foreach ($lines as $number => $line) {
			$line = $this->cleanLine($line, $number);
			if (preg_match('/^(BEGIN|END):[ \t]*([A-Za-z0-9-]+)[ \t]*$/Di', $line, $match)) {
				$name = strtoupper($match[2]);
				if (strcasecmp($match[1], 'BEGIN') === 0) {
					if ($name === 'VCALENDAR' || in_array($name, self::TOP_COMPONENTS, true)) {
						// One of these inside another component means that component never ended.
						$keep = $name === 'VCALENDAR' ? 0 : 1;
						while ($depth > $keep) {
							$this->closeIncomplete($stack, $calendars, $number);
							$depth--;
						}
					}
					if ($depth === 0 && $name !== 'VCALENDAR') {
						$outside = $this->reportOutside($outside, $number);
						continue;
					}
					if ($depth >= $maxDepth) {
						throw new TInvalidDataValueException('calendar_depth_limit', $number, $maxDepth);
					}
					if (++$components > $maxComponents) {
						throw new TInvalidDataValueException('calendar_components_limit', $maxComponents);
					}
					$stack[] = new TICalComponent($name);
					$counts[$depth++] = 0;
					$outside = false;
					continue;
				}
				$found = false;
				foreach ($stack as $open) {
					$found = $found || $open->getName() === $name;
				}
				if (!$found) {
					$this->addProblem($number, fn () => new TInvalidDataValueException('calendar_end_unmatched', $number, $name));
					continue;
				}
				while (($top = end($stack)) !== false && $top->getName() !== $name) {
					$this->closeIncomplete($stack, $calendars, $number);
					$depth--;
				}
				/** @var TICalComponent $component */
				$component = array_pop($stack);
				$depth--;
				$parent = end($stack);
				if ($parent === false) {
					$calendars[] = $component;
				} else {
					$parent->addComponent($component);
				}
				continue;
			}
			$current = end($stack);
			if ($current === false) {
				$outside = $this->reportOutside($outside, $number);
				continue;
			}
			$property = TICalProperty::tryParse($line, $maxParameters);
			if ($property === null) {
				$this->addProblem($number, fn () => new TInvalidDataValueException('calendar_line_malformed', mb_strimwidth(mb_scrub($line, 'UTF-8'), 0, 80, '…', 'UTF-8')));
				continue;
			}
			if (++$counts[$depth - 1] > $maxProperties) {
				throw new TInvalidDataValueException('calendar_properties_limit', $current->getName(), $number, $maxProperties);
			}
			if (++$total > $maxTotalProperties) {
				throw new TInvalidDataValueException('calendar_total_properties_limit', $maxTotalProperties);
			}
			$current->addProperty($property);
		}
		while ($depth-- > 0) {
			$this->closeIncomplete($stack, $calendars, $number);
		}
		if ($calendars === []) {
			throw new TInvalidDataValueException('calendar_input_none');
		}
		return $calendars;
	}

	/**
	 * Reports invalid UTF-8, which stays in the raw value, and removes control characters.
	 * @param string $line the unfolded line.
	 * @param int $number its line number.
	 * @return string the line to read.
	 */
	private function cleanLine(string $line, int $number): string
	{
		if (!mb_check_encoding($line, 'UTF-8')) {
			$this->addProblem($number, fn () => new TInvalidDataValueException('calendar_line_encoding', $number), TICalProblem::WARNING);
		}
		if (preg_match(TICalProperty::CONTROL_PATTERN, $line)) {
			$this->addProblem($number, fn () => new TInvalidDataValueException('calendar_line_control', $number), TICalProblem::WARNING);
			$line = (string) preg_replace(TICalProperty::CONTROL_PATTERN, '', $line);
		}
		return $line;
	}

	/**
	 * Ends the innermost component early. A calendar is kept, because what it holds is whole;
	 * any other component is left out.
	 * @param list<TICalComponent> $stack the components that have begun and not ended.
	 * @param list<TICalComponent> $calendars the finished calendars.
	 * @param int $number the line number where this was noticed.
	 */
	private function closeIncomplete(array &$stack, array &$calendars, int $number): void
	{
		$component = array_pop($stack);
		if ($component === null) {
			return;
		}
		$this->addProblem($number, fn () => new TInvalidDataValueException('calendar_component_unfinished', $component->getName(), $number));
		if ($stack === []) {
			$calendars[] = $component;
		}
	}

	/**
	 * Reports content outside a calendar, once for each run of it.
	 * @param bool $reported whether this run is already reported.
	 * @param int $number the line number.
	 * @return bool true.
	 */
	private function reportOutside(bool $reported, int $number): bool
	{
		if (!$reported) {
			$this->addProblem($number, fn () => new TInvalidDataValueException('calendar_content_outside', $number));
		}
		return true;
	}
}
