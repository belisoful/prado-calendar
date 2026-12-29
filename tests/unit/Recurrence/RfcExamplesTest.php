<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceSet;

/**
 * The results RFC 5545 section 3.8.5.3 lists for its examples, with erratum 3883.
 */
class RfcExamplesTest extends PHPUnit\Framework\TestCase
{
	/** @dataProvider examples */
	public function testExample(string $start, string $rule, string $days, bool $ends = true, string $extra = '', array $times = ['0900'])
	{
		$calendar = (new TICalReader())->read("BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:1\nDTSTART;TZID=America/New_York:{$start}T090000\nRRULE:{$rule}\n{$extra}END:VEVENT\nEND:VCALENDAR");
		$expected = [];
		foreach (explode(' ', $days) as $part) {
			if (!str_contains($part, '/')) {
				$year = $part;
				continue;
			}
			[$month, $list] = explode('/', $part);
			foreach (explode(',', $list) as $range) {
				[$first, $last] = explode('-', $range) + [1 => $range];
				foreach (range((int) $first, (int) $last) as $day) {
					foreach ($times as $time) {
						$expected[] = sprintf('%s%02d%02dT%s00', $year, $month, $day, $time);
					}
				}
			}
		}
		// One more than the RFC lists, to see that a rule that ends does end.
		$found = TRecurrenceSet::fromCalendar($calendar)[0]->getNextOccurrences(0, count($expected) + ($ends ? 1 : 0));
		$this->assertFalse($found->getIsTruncated());
		$this->assertSame($expected, array_map(fn ($occurrence) => (string) $occurrence->getStart(), $found->toArray()));
	}

	public static function examples(): array
	{
		$thirds = ['0900', '0920', '0940', '1000', '1020', '1040', '1100', '1120', '1140', '1200', '1220', '1240', '1300', '1320', '1340', '1400', '1420', '1440', '1500', '1520', '1540', '1600', '1620', '1640'];
		$september = '19970902';
		$january = '1998 1/1-31 1999 1/1-31 2000 1/1-31';
		$fortnight = '1997 9/1,3,5,15,17,19,29 10/1,3,13,15,17,27,29,31 11/10,12,14,24,26,28 12/8,10,12,22';
		return [
			[$september, 'FREQ=DAILY;COUNT=10', '1997 9/2-11'],
			[$september, 'FREQ=DAILY;UNTIL=19971224T000000Z', '1997 9/2-30 10/1-31 11/1-30 12/1-23'],
			[$september, 'FREQ=DAILY;INTERVAL=2', '1997 9/2,4,6,8,10,12,14,16,18,20,22,24,26,28,30 10/2,4,6,8,10,12,14,16,18,20,22,24,26,28,30 11/1,3,5,7', false],
			[$september, 'FREQ=DAILY;INTERVAL=10;COUNT=5', '1997 9/2,12,22 10/2,12'],
			['19980101', 'FREQ=YEARLY;UNTIL=20000131T140000Z;BYMONTH=1;BYDAY=SU,MO,TU,WE,TH,FR,SA', $january],
			['19980101', 'FREQ=DAILY;UNTIL=20000131T140000Z;BYMONTH=1', $january],
			[$september, 'FREQ=WEEKLY;COUNT=10', '1997 9/2,9,16,23,30 10/7,14,21,28 11/4'],
			[$september, 'FREQ=WEEKLY;UNTIL=19971224T000000Z', '1997 9/2,9,16,23,30 10/7,14,21,28 11/4,11,18,25 12/2,9,16,23'],
			[$september, 'FREQ=WEEKLY;INTERVAL=2;WKST=SU', '1997 9/2,16,30 10/14,28 11/11,25 12/9,23 1998 1/6,20 2/3,17', false],
			[$september, 'FREQ=WEEKLY;UNTIL=19971007T000000Z;WKST=SU;BYDAY=TU,TH', '1997 9/2,4,9,11,16,18,23,25,30 10/2'],
			[$september, 'FREQ=WEEKLY;COUNT=10;WKST=SU;BYDAY=TU,TH', '1997 9/2,4,9,11,16,18,23,25,30 10/2'],
			['19970901', 'FREQ=WEEKLY;INTERVAL=2;UNTIL=19971224T000000Z;WKST=SU;BYDAY=MO,WE,FR', $fortnight],
			[$september, 'FREQ=WEEKLY;INTERVAL=2;COUNT=8;WKST=SU;BYDAY=TU,TH', '1997 9/2,4,16,18,30 10/2,14,16'],
			['19970905', 'FREQ=MONTHLY;COUNT=10;BYDAY=1FR', '1997 9/5 10/3 11/7 12/5 1998 1/2 2/6 3/6 4/3 5/1 6/5'],
			['19970905', 'FREQ=MONTHLY;UNTIL=19971224T000000Z;BYDAY=1FR', '1997 9/5 10/3 11/7 12/5'],
			['19970907', 'FREQ=MONTHLY;INTERVAL=2;COUNT=10;BYDAY=1SU,-1SU', '1997 9/7,28 11/2,30 1998 1/4,25 3/1,29 5/3,31'],
			['19970922', 'FREQ=MONTHLY;COUNT=6;BYDAY=-2MO', '1997 9/22 10/20 11/17 12/22 1998 1/19 2/16'],
			['19970928', 'FREQ=MONTHLY;BYMONTHDAY=-3', '1997 9/28 10/29 11/28 12/29 1998 1/29 2/26', false],
			[$september, 'FREQ=MONTHLY;COUNT=10;BYMONTHDAY=2,15', '1997 9/2,15 10/2,15 11/2,15 12/2,15 1998 1/2,15'],
			['19970930', 'FREQ=MONTHLY;COUNT=10;BYMONTHDAY=1,-1', '1997 9/30 10/1,31 11/1,30 12/1,31 1998 1/1,31 2/1'],
			['19970910', 'FREQ=MONTHLY;INTERVAL=18;COUNT=10;BYMONTHDAY=10,11,12,13,14,15', '1997 9/10-15 1999 3/10-13'],
			[$september, 'FREQ=MONTHLY;INTERVAL=2;BYDAY=TU', '1997 9/2,9,16,23,30 11/4,11,18,25 1998 1/6,13,20,27 3/3,10,17,24,31', false],
			['19970610', 'FREQ=YEARLY;COUNT=10;BYMONTH=6,7', '1997 6/10 7/10 1998 6/10 7/10 1999 6/10 7/10 2000 6/10 7/10 2001 6/10 7/10'],
			['19970310', 'FREQ=YEARLY;INTERVAL=2;COUNT=10;BYMONTH=1,2,3', '1997 3/10 1999 1/10 2/10 3/10 2001 1/10 2/10 3/10 2003 1/10 2/10 3/10'],
			['19970101', 'FREQ=YEARLY;INTERVAL=3;COUNT=10;BYYEARDAY=1,100,200', '1997 1/1 4/10 7/19 2000 1/1 4/9 7/18 2003 1/1 4/10 7/19 2006 1/1'],
			['19970519', 'FREQ=YEARLY;BYDAY=20MO', '1997 5/19 1998 5/18 1999 5/17', false],
			['19970512', 'FREQ=YEARLY;BYWEEKNO=20;BYDAY=MO', '1997 5/12 1998 5/11 1999 5/17', false],
			['19970313', 'FREQ=YEARLY;BYMONTH=3;BYDAY=TH', '1997 3/13,20,27 1998 3/5,12,19,26 1999 3/4,11,18,25', false],
			['19970605', 'FREQ=YEARLY;BYDAY=TH;BYMONTH=6,7,8', '1997 6/5,12,19,26 7/3,10,17,24,31 8/7,14,21,28 1998 6/4,11,18,25 7/2,9,16,23,30 8/6,13,20,27', false],
			[$september, 'FREQ=MONTHLY;BYDAY=FR;BYMONTHDAY=13', '1998 2/13 3/13 11/13 1999 8/13 2000 10/13', false, "EXDATE;TZID=America/New_York:19970902T090000\n"],
			['19970913', 'FREQ=MONTHLY;BYDAY=SA;BYMONTHDAY=7,8,9,10,11,12,13', '1997 9/13 10/11 11/8 12/13 1998 1/10 2/7 3/7 4/11 5/9 6/13', false],
			['19961105', 'FREQ=YEARLY;INTERVAL=4;BYMONTH=11;BYDAY=TU;BYMONTHDAY=2,3,4,5,6,7,8', '1996 11/5 2000 11/7 2004 11/2', false],
			['19970904', 'FREQ=MONTHLY;COUNT=3;BYDAY=TU,WE,TH;BYSETPOS=3', '1997 9/4 10/7 11/6'],
			['19970929', 'FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-2', '1997 9/29 10/30 11/27 12/30 1998 1/29 2/26 3/30', false],
			[$september, 'FREQ=HOURLY;INTERVAL=3;UNTIL=19970902T210000Z', '1997 9/2', true, '', ['0900', '1200', '1500']],
			[$september, 'FREQ=MINUTELY;INTERVAL=15;COUNT=6', '1997 9/2', true, '', ['0900', '0915', '0930', '0945', '1000', '1015']],
			[$september, 'FREQ=MINUTELY;INTERVAL=90;COUNT=4', '1997 9/2', true, '', ['0900', '1030', '1200', '1330']],
			[$september, 'FREQ=DAILY;BYHOUR=9,10,11,12,13,14,15,16;BYMINUTE=0,20,40', '1997 9/2,3', false, '', $thirds],
			[$september, 'FREQ=MINUTELY;INTERVAL=20;BYHOUR=9,10,11,12,13,14,15,16', '1997 9/2,3', false, '', $thirds],
			['19970805', 'FREQ=WEEKLY;INTERVAL=2;COUNT=4;BYDAY=TU,SU;WKST=MO', '1997 8/5,10,19,24'],
			['19970805', 'FREQ=WEEKLY;INTERVAL=2;COUNT=4;BYDAY=TU,SU;WKST=SU', '1997 8/5,17,19,31'],
			['20070115', 'FREQ=MONTHLY;BYMONTHDAY=15,30;COUNT=5', '2007 1/15,30 2/15 3/15,30'],
		];
	}
}
