<?php

/**
 * TCalendarReplyTask class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Cron;

use Belisoful\Prado\Util\Calendar\Invite\TItipMailReader;
use Belisoful\Prado\Util\Calendar\Invite\TItipProcessor;
use Belisoful\Prado\Util\Calendar\Invite\TReplyOutcome;
use Prado\Email\Mailbox\IEmailMailbox;
use Prado\Email\Mailbox\TImapMailbox;
use Prado\Exceptions\TConfigurationException;
use Prado\Prado;
use Prado\TPropertyValue;

/**
 * TCalendarReplyTask class.
 *
 * Reads the answers to invitations from a mailbox, with the package `pradosoft/prado-email`:
 * ```xml
 * <job Name="calendarreplies" Schedule="*&#47;5 * * * *" Task="Belisoful\Prado\Util\Calendar\Cron\TCalendarReplyTask"
 *     Dsn="imaps://calendar%40example.com:password@imap.example.com/INBOX" />
 * ```
 * {@see TItipProcessor} describes which answers are saved. Give invitations a mailbox of their
 * own, as each message is marked as seen. That happens before it is read, so that a message
 * nobody can read does not stop the others. When one fails, the log has its ID; mark it as
 * unseen to have it read again.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
class TCalendarReplyTask extends TCalendarTask
{
	private string $_dsn = '';

	private string $_mailboxClass = TImapMailbox::class;

	private int $_limit = 100;

	/**
	 * @param \Prado\Util\Cron\TCronModule $cronModule the cron module that runs the task.
	 * @return void
	 */
	public function execute($cronModule)
	{
		$processor = new TItipProcessor($this->getCalendarModule());
		$counts = [];
		$failed = 0;
		$mailbox = $this->createMailbox();
		try {
			$mailbox->open();
			foreach (array_slice($mailbox->getUnseenMessageIds(), 0, $this->_limit) as $id) {
				try {
					$mailbox->markSeen($id);
					foreach ($processor->process($mailbox->fetchMessage($id)) as $outcome) {
						$counts[$outcome->value] = ($counts[$outcome->value] ?? 0) + 1;
					}
				} catch (\Exception $e) {
					$failed++;
					Prado::warning("The message {$id} with an answer to an invitation is skipped: " . $e->getMessage(), self::class);
				}
			}
		} finally {
			$mailbox->close();
		}
		$texts = array_map(fn (TReplyOutcome $outcome) => ($counts[$outcome->value] ?? 0) . ' ' . $outcome->value, TReplyOutcome::cases());
		$this->writeLine($cronModule, 'Answers to invitations: ' . implode(', ', $texts) . ", {$failed} failed");
	}

	/**
	 * @throws TConfigurationException when the class is not an {@see IEmailMailbox}.
	 * @return IEmailMailbox the mailbox.
	 */
	protected function createMailbox(): IEmailMailbox
	{
		$class = Prado::usingClass($this->_mailboxClass);
		$mailbox = is_string($class) && is_a($class, IEmailMailbox::class, true) ? Prado::createComponent($class) : null;
		if (!($mailbox instanceof IEmailMailbox)) {
			throw new TConfigurationException('calendar_task_mailbox_invalid', $this->_mailboxClass);
		}
		if (method_exists($mailbox, 'setDsn')) {
			$mailbox->setDsn($this->_dsn);
		}
		if (method_exists($mailbox, 'setMaxMessageSize')) {
			$mailbox->setMaxMessageSize(TItipMailReader::MAX_SIZE);
		}
		return $mailbox;
	}

	/**
	 * @return string the address of the mailbox, with its user and password.
	 */
	public function getDsn(): string
	{
		return $this->_dsn;
	}

	/**
	 * @param string $value the address of the mailbox, as {@see TImapMailbox} reads it.
	 */
	public function setDsn(#[\SensitiveParameter] $value): void
	{
		$this->_dsn = TPropertyValue::ensureString($value);
	}

	/**
	 * @return string the class of the mailbox. Default is {@see TImapMailbox}.
	 */
	public function getMailboxClass(): string
	{
		return $this->_mailboxClass;
	}

	/**
	 * @param string $value the class of the mailbox, an {@see IEmailMailbox}.
	 */
	public function setMailboxClass($value): void
	{
		$this->_mailboxClass = TPropertyValue::ensureString($value);
	}

	/**
	 * @return int the most messages of one run. Default 100.
	 */
	public function getLimit(): int
	{
		return $this->_limit;
	}

	/**
	 * @param int|string $value the most messages of one run; the others wait for the next.
	 */
	public function setLimit($value): void
	{
		$this->_limit = max(1, TPropertyValue::ensureInteger($value));
	}
}
