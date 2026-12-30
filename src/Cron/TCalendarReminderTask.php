<?php

/**
 * TCalendarReminderTask class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Cron;

/**
 * TCalendarReminderTask class.
 *
 * Handles the reminders of stored events that are due, as
 * {@see \Belisoful\Prado\Util\Calendar\Reminder\TReminderManager} describes. A reminder comes as
 * late as cron runs, so run it every minute:
 * ```xml
 * <module id="cron" class="Prado\Util\Cron\TCronModule">
 *     <job Name="reminders" Schedule="* * * * *" Task="Belisoful\Prado\Util\Calendar\Cron\TCalendarReminderTask" />
 * </module>
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
class TCalendarReminderTask extends TCalendarTask
{
	/**
	 * @param \Prado\Util\Cron\TCronModule $cronModule the cron module that runs the task.
	 * @return void
	 */
	public function execute($cronModule)
	{
		$count = $this->getCalendarModule()->getReminders()->run();
		$this->writeLine($cronModule, "Handled {$count} reminders");
	}
}
