<?php

/**
 * What TEmailInvitationTransport uses of pradosoft/prado-email, which this package does not
 * require. PHPStan reads the types here, and the unit tests load it when the package is absent.
 */

namespace Prado\Email;

class TEmailAddress
{
	public function __construct(private string $address)
	{
	}

	public function getAddress(): string
	{
		return preg_match('/<(.+)>/', $this->address, $match) ? $match[1] : $this->address;
	}
}

class TEmailMessage
{
	/** @var array<string, mixed> */
	public array $values = [];

	/** @param null|string|TEmailAddress $value */
	public function setFrom($value): void
	{
		$this->values['from'] = is_string($value) ? new TEmailAddress($value) : $value;
	}

	public function getFrom(): ?TEmailAddress
	{
		return $this->values['from'];
	}

	/** @param string $value */
	public function setTo($value): void
	{
		$this->values['to'] = $value;
	}

	/** @param string $value */
	public function setReplyTo($value): void
	{
		$this->values['replyTo'] = $value;
	}

	/** @param string $value */
	public function setSubject($value): void
	{
		$this->values['subject'] = $value;
	}

	/** @param string $value */
	public function setText($value): void
	{
		$this->values['text'] = $value;
	}

	/** @param string $value */
	public function setHtml($value): void
	{
		$this->values['html'] = $value;
	}

	/** @param array<string, string> $value */
	public function setData($value): void
	{
		$this->values['data'] = $value;
	}

	/** @param array<string, string> $parameters */
	public function addAlternative(string $content, string $type, array $parameters = []): void
	{
		$this->values['alternative'] = [$content, $type, $parameters];
	}

	public function attachData(string $data, string $name, ?string $mimeType = null): void
	{
		$this->values['file'] = [$data, $name, $mimeType];
	}
}

class TEmailModule extends \Prado\TModule
{
	/** @var TEmailMessage[] */
	public array $sent = [];

	public string $status = 'Sent';

	public function getFrom(): ?TEmailAddress
	{
		return new TEmailAddress('Shop <shop@example.com>');
	}

	public function sendEmail(TEmailMessage $email): string
	{
		$this->sent[] = $email;
		return $this->status;
	}
}

namespace Prado\Email\Mailbox;

interface IEmailMailbox
{
	public function open(): void;

	/** @return string[] */
	public function getUnseenMessageIds(): array;

	public function fetchMessage(string $id): string;

	public function markSeen(string $id): void;

	public function close(): void;
}

abstract class TImapMailbox extends \Prado\TComponent implements IEmailMailbox
{
	/** @param string $value */
	abstract public function setDsn($value): void;

	/** @param int $value */
	abstract public function setMaxMessageSize($value): void;
}
