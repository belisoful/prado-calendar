<?php

use Belisoful\Prado\Util\Calendar\Store\ICalendarStore;
use Belisoful\Prado\Util\Calendar\Store\TMemoryCalendarStore;

require_once(__DIR__ . '/CalendarStoreTestCase.php');

class TMemoryCalendarStoreTest extends CalendarStoreTestCase
{
	protected function createStore(): ICalendarStore
	{
		return new TMemoryCalendarStore();
	}
}
