<?php

use Belisoful\Prado\Util\Calendar\Store\ICalendarStore;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Belisoful\Prado\Util\Calendar\Store\TDbCalendarStore;
use Prado\Data\TDbConnection;
use Prado\Exceptions\TConfigurationException;

require_once(__DIR__ . '/CalendarStoreTestCase.php');

class DbTestCalendarStore extends TDbCalendarStore
{
	public ?TDbConnection $connection = null;

	protected function getCustomDbConnection(): ?TDbConnection
	{
		return $this->connection;
	}
}

/**
 * The tests of a store in a database. MySQL and PostgreSQL run when their variables name a
 * database for tests, such as CALENDAR_PGSQL_DSN="pgsql:host=127.0.0.1;dbname=calendar_test"
 * with CALENDAR_PGSQL_USER and CALENDAR_PGSQL_PASSWORD. Only tables with the prefix of the
 * test are made there, and they are dropped again.
 */
abstract class DbCalendarStoreTestCase extends CalendarStoreTestCase
{
	protected string $prefix = '';

	abstract protected function createConnection(): TDbConnection;

	protected static function connect(string $name): TDbConnection
	{
		$dsn = getenv("CALENDAR_{$name}_DSN");
		if ($dsn === false || $dsn === '') {
			self::markTestSkipped("CALENDAR_{$name}_DSN is not set.");
		}
		return new TDbConnection($dsn, getenv("CALENDAR_{$name}_USER") ?: '', getenv("CALENDAR_{$name}_PASSWORD") ?: '');
	}

	protected function createStore(): ICalendarStore
	{
		$this->prefix = 'Cal_' . bin2hex(random_bytes(4)) . '_';
		return $this->openStore();
	}

	protected function openStore(): DbTestCalendarStore
	{
		$store = new DbTestCalendarStore();
		$store->connection = $this->createConnection();
		$store->setTablePrefix($this->prefix);
		return $store;
	}

	protected function tearDown(): void
	{
		if (isset($this->store) && $this->prefix !== '') {
			$connection = $this->store->getDbConnection();
			while ($connection->getCurrentTransaction() !== null) {
				$connection->rollback();
			}
			foreach (['calendar', 'calendar_object', 'calendar_feed_token', 'calendar_invitation', 'calendar_reminder'] as $table) {
				$connection->createCommand("DROP TABLE IF EXISTS {$this->prefix}{$table}")->execute();
			}
		}
	}

	public function testAnotherConnectionSeesWhatWasStored()
	{
		$id = $this->addCalendar()->getID();
		$this->add($id, 'a');
		$store = $this->openStore();
		$store->setAutoCreateTables(false);
		$this->assertSame(['a'], self::names($store->getObjects($id)));
		$this->assertSame('Work', $store->getCalendar($id)->getName());
	}

	public function testMissingTables()
	{
		$this->store->setAutoCreateTables(false);
		$this->expectException(TConfigurationException::class);
		$this->expectExceptionMessage($this->prefix . 'calendar_object');
		$this->store->getCalendar(1);
	}

	public function testATransactionOfTheApplicationDecides()
	{
		$id = $this->addCalendar()->getID();
		$connection = $this->store->getDbConnection();
		$transaction = $connection->beginTransaction();
		$this->add($id, 'a');
		$this->assertRefused('calendar_object_changed', fn () => $this->store->deleteObject($id, TCalendarObject::createName('a'), 'x'));
		$this->assertTrue($transaction->getActive());
		$this->assertSame(['a'], self::names($this->store->getObjects($id)));
		$transaction->rollback();
		$this->assertSame([], self::names($this->store->getObjects($id)));
		$this->add($id, 'b');
		$this->assertSame(['b'], self::names($this->store->getObjects($id)));
	}

	/** Several processes write to one calendar at the same time. */
	public function testConcurrentWrites()
	{
		$id = $this->addCalendar()->getID();
		$counter = $this->add($id, 'counter', "DTSTART:20270111T090000Z\r\nSEQUENCE:0\r\n");
		$number = $this->store->getCalendar($id)->getChangeNumber();
		$processes = [];
		for ($i = 0; $i < 4; $i++) {
			$connection = $this->store->getDbConnection();
			$environment = getenv() + [];
			$environment['STORE_ARGS'] = json_encode([$connection->getConnectionString(), $connection->getUsername(), $connection->getPassword(), $this->prefix, $id, $i]);
			$environment['XDEBUG_MODE'] = 'off';
			$process = proc_open([PHP_BINARY, __DIR__ . '/store-writer.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment);
			$processes[] = [$process, $pipes[1]];
		}
		foreach ($processes as [$process, $pipe]) {
			$this->assertSame('done', stream_get_contents($pipe));
			$this->assertSame(0, proc_close($process));
		}
		$this->assertSame(40, $this->store->getObject($id, $counter->getName())->getSequence(), 'no update was lost');
		$this->assertCount(41, self::names($this->store->getObjects($id)));
		$this->assertSame($number + 80, $this->store->getCalendar($id)->getChangeNumber());
	}

	/** Several cron workers run at the same time, and each reminder comes once. */
	public function testConcurrentReminders()
	{
		$this->setTime(self::NOW - 7200);
		$id = $this->addCalendar()->getID();
		for ($i = 0; $i < 30; $i++) {
			$this->add($id, "e{$i}", 'DTSTART:' . gmdate('Ymd\THis\Z', self::NOW + 600) . "\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-PT15M\r\nEND:VALARM\r\n");
		}
		$connection = $this->store->getDbConnection();
		$environment = getenv() + [];
		$environment['STORE_ARGS'] = json_encode([$connection->getConnectionString(), $connection->getUsername(), $connection->getPassword(), $this->prefix, self::NOW]);
		$environment['XDEBUG_MODE'] = 'off';
		$processes = $uids = [];
		for ($i = 0; $i < 4; $i++) {
			$processes[] = [proc_open([PHP_BINARY, __DIR__ . '/reminder-worker.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment), $pipes[1]];
		}
		foreach ($processes as [$process, $pipe]) {
			$output = explode("\n", trim(stream_get_contents($pipe)));
			$this->assertSame('done', array_pop($output), implode("\n", $output));
			$this->assertSame(0, proc_close($process));
			array_push($uids, ...$output);
		}
		sort($uids);
		$expected = array_map(fn (int $i) => "e{$i}", range(0, 29));
		sort($expected);
		$this->assertSame($expected, $uids);
		$this->assertSame([], $this->store->findReminders(self::NOW + 99999, 100));
	}
}
