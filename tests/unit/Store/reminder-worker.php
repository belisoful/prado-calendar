<?php

/** One of the cron workers of testConcurrentReminders. It writes the UID of each event it is told of. */

use Belisoful\Prado\Util\Calendar\Reminder\TReminderEventParameter;
use Belisoful\Prado\Util\Calendar\TCalendarModule;
use Prado\Data\TDbConnection;

require_once(__DIR__ . '/../../test_tools/phpunit_bootstrap.php');
require_once(__DIR__ . '/DbCalendarStoreTestCase.php');
require_once(__DIR__ . '/../../test_tools/TestClock.php');

[$dsn, $user, $password, $prefix, $now] = json_decode((string) getenv('STORE_ARGS'), true);
$store = new DbTestCalendarStore();
$store->connection = new TDbConnection($dsn, $user, $password);
$store->setTablePrefix($prefix);
$module = new TCalendarModule();
$module->setStore($store);
$module->setClock(new TestClock($now));
$module->attachEventHandler('onReminderDue', function ($sender, TReminderEventParameter $param): void {
	echo $param->getObject()->getUid(), "\n";
	usleep(2000);
});
for ($i = 0; $i < 3; $i++) {
	$module->getReminders()->run();
}
echo 'done';
