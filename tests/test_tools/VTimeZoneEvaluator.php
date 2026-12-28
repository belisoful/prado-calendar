<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;

/**
 * Works out the offset a VTIMEZONE gives at an instant, the way a subscriber would.
 *
 * It shares no code with the builder it checks: it reads the text of the properties, and finds
 * the days of a rule by looking at every day of the month.
 */
class VTimeZoneEvaluator
{
	/** @var array<array{0: int, 1: int}> the instants of change and the offset after each, in order */
	private array $_onsets = [];

	public function __construct(TICalComponent $zone, int $lastYear)
	{
		foreach ($zone->getComponents() as $observance) {
			$from = $this->offset($observance->getProperty('TZOFFSETFROM')->getRawValue());
			$to = $this->offset($observance->getProperty('TZOFFSETTO')->getRawValue());
			$start = $observance->getProperty('DTSTART')->getRawValue();
			$locals = [$start];
			foreach ($observance->getProperties('RDATE') as $date) {
				$locals[] = $date->getRawValue();
			}
			if ($rule = $observance->getProperty('RRULE')) {
				parse_str(strtr($rule->getRawValue(), ';', '&'), $parts);
				for ($year = (int) substr($start, 0, 4); $year <= $lastYear; $year++) {
					foreach ($this->days($year, $parts) as $day) {
						$locals[] = sprintf('%04d%02d%02d', $year, $parts['BYMONTH'], $day) . substr($start, 8);
					}
				}
			}
			foreach (array_unique($locals) as $local) {
				if ($local >= $start) {
					$this->_onsets[] = [(new DateTimeImmutable($local . 'Z'))->getTimestamp() - $from, $to];
				}
			}
		}
		sort($this->_onsets);
	}

	public function getOffset(int $timestamp): ?int
	{
		$offset = null;
		foreach ($this->_onsets as [$onset, $to]) {
			if ($onset > $timestamp) {
				break;
			}
			$offset = $to;
		}
		return $offset;
	}

	private function days(int $year, array $parts): array
	{
		$days = [];
		$count = (int) gmdate('t', gmmktime(0, 0, 0, (int) $parts['BYMONTH'], 1, $year));
		for ($day = 1; $day <= $count; $day++) {
			$weekday = strtoupper(substr(gmdate('D', gmmktime(0, 0, 0, (int) $parts['BYMONTH'], $day, $year)), 0, 2));
			if (isset($parts['BYMONTHDAY']) && !in_array((string) $day, explode(',', $parts['BYMONTHDAY']), true)) {
				continue;
			}
			if (isset($parts['BYDAY'])) {
				preg_match('/^(-?\d*)(..)$/', $parts['BYDAY'], $match);
				$fits = $match[1] === '' || ((int) $match[1] > 0 ? (int) ceil($day / 7) === (int) $match[1] : $day > $count + 7 * (int) $match[1] && $day <= $count + 7 * ((int) $match[1] + 1));
				if ($match[2] !== $weekday || !$fits) {
					continue;
				}
			}
			$days[] = $day;
		}
		return $days;
	}

	private function offset(string $value): int
	{
		$seconds = (int) substr($value, 1, 2) * 3600 + (int) substr($value, 3, 2) * 60 + (int) substr($value, 5, 2);
		return $value[0] === '-' ? -$seconds : $seconds;
	}
}
