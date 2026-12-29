<?php

/**
 * TCalendarShellAction class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Prado\Shell\TShellAction;

/**
 * TCalendarShellAction class.
 *
 * Looks after the stored calendars from the command line:
 * ```sh
 * vendor/bin/prado-cli calendar/reindex       # all calendars
 * vendor/bin/prado-cli calendar/reindex 12    # one calendar
 * ```
 * Run it after an update of the time zone database. Events are found by when they start and end,
 * and that can change with the zones.
 *
 * {@see TCalendarModule} adds this action in a shell application.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
class TCalendarShellAction extends TShellAction
{
	/** @var string the name of the command. */
	protected $action = 'calendar';

	/** @var string[] what it can do. */
	protected $methods = ['reindex'];

	/** @var array<?string> the parameters each needs. */
	protected $parameters = [null];

	/** @var array<null|string[]> the parameters each can take. */
	protected $optional = [['calendar-id']];

	/** @var string[] the description of the command and of each. */
	protected $description = [
		'Looks after stored calendars.',
		'Works out again when events take place, after an update of the time zone database.',
	];

	private ?TCalendarModule $_module = null;

	/**
	 * @return ?TCalendarModule the module whose store is used.
	 */
	public function getCalendarModule(): ?TCalendarModule
	{
		return $this->_module;
	}

	/**
	 * @param TCalendarModule $value the module whose store is used.
	 */
	public function setCalendarModule(TCalendarModule $value): void
	{
		$this->_module = $value;
	}

	/**
	 * @param array<int, string> $args the action, and the ID of a calendar.
	 * @return bool whether the action ran.
	 */
	public function actionReindex($args): bool
	{
		$id = $args[1] ?? null;
		if ($id !== null && !ctype_digit($id)) {
			$this->getWriter()->writeError("'{$id}' is not the ID of a calendar.");
			return true;
		}
		$changed = $this->_module?->getStore()->reindex($id === null ? null : (int) $id) ?? 0;
		$this->getWriter()->writeLine("{$changed} objects changed, with time zone database " . timezone_version_get() . '.');
		return true;
	}
}
