<?php

/**
 * TCalendarTask class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Cron;

use Belisoful\Prado\Util\Calendar\TCalendarModule;
use Prado\Exceptions\TConfigurationException;
use Prado\Shell\TShellWriter;
use Prado\Util\Cron\TCronModule;
use Prado\Util\Cron\TCronTask;

/**
 * TCalendarTask class.
 *
 * What the cron tasks of this package share. They work on the {@see TCalendarModule} with the
 * ModuleId of the task, or else on the first one of the application.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
abstract class TCalendarTask extends TCronTask
{
	private ?TCalendarModule $_calendarModule = null;

	/**
	 * @throws TConfigurationException when there is no such module.
	 * @return TCalendarModule the module with the calendars.
	 */
	public function getCalendarModule(): TCalendarModule
	{
		if ($this->_calendarModule === null) {
			$application = $this->getApplication();
			$id = (string) $this->getModuleId();
			foreach ($id !== '' ? [$id] : array_keys($application->getModulesByType(TCalendarModule::class)) as $moduleId) {
				$module = $application->getModule((string) $moduleId);
				if ($module instanceof TCalendarModule) {
					return $this->_calendarModule = $module;
				}
			}
			throw new TConfigurationException('calendar_task_module_required', $id);
		}
		return $this->_calendarModule;
	}

	/**
	 * @param TCalendarModule $value the module with the calendars.
	 */
	public function setCalendarModule(TCalendarModule $value): void
	{
		$this->_calendarModule = $value;
	}

	/**
	 * Writes a line when cron runs in the shell.
	 * @param mixed $cronModule the cron module that runs the task.
	 * @param string $line the line.
	 */
	protected function writeLine($cronModule, string $line): void
	{
		if ($cronModule instanceof TCronModule && $cronModule->asa(TCronModule::SHELL_LOG_BEHAVIOR) !== null) {
			$cronModule->getOutputWriter()->writeLine($line, TShellWriter::GREEN);
		}
	}
}
