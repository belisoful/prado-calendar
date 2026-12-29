<?php

use Prado\Data\TDbConnection;

require_once(__DIR__ . '/DbCalendarStoreTestCase.php');

class MysqlCalendarStoreTest extends DbCalendarStoreTestCase
{
	protected function createConnection(): TDbConnection
	{
		return self::connect('MYSQL');
	}

	public function testTablesAreNotMadeDuringATransaction()
	{
		$transaction = $this->store->getDbConnection()->beginTransaction();
		$this->assertRefused('calendar_store_tables_transaction', fn () => $this->store->getCalendar(1));
		$transaction->rollback();
		$this->assertNull($this->store->getCalendar(1));
	}
}
