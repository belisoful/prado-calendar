<?php

/**
 * One of the processes of testConcurrentWrites. It adds ten events, and raises the SEQUENCE of
 * a shared one ten times, trying again when another process was first.
 */

use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Prado\Data\TDbConnection;
use Prado\Exceptions\TInvalidOperationException;

require_once(__DIR__ . '/../../test_tools/phpunit_bootstrap.php');
require_once(__DIR__ . '/DbCalendarStoreTestCase.php');

[$dsn, $user, $password, $prefix, $id, $writer] = json_decode((string) getenv('STORE_ARGS'), true);
$store = new DbTestCalendarStore();
$store->connection = new TDbConnection($dsn, $user, $password);
$store->setTablePrefix($prefix);
$text = fn (string $uid, int $sequence) => "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTART:20270111T090000Z\r\nSEQUENCE:{$sequence}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
for ($i = 0; $i < 10; $i++) {
	$store->putObject(TCalendarObject::fromText($id, '', $text("w{$writer}-{$i}", 0)));
	for ($done = false; !$done;) {
		$counter = $store->getObjectByUid($id, 'counter');
		try {
			$store->putObject(TCalendarObject::fromText($id, $counter->getName(), $text('counter', $counter->getSequence() + 1)), $counter->getETag());
			$done = true;
		} catch (TInvalidOperationException $e) {
			if ($e->getErrorCode() !== 'calendar_object_changed') {
				throw $e;
			}
		}
	}
}
echo 'done';
