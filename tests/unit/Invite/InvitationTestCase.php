<?php

use Belisoful\Prado\Util\Calendar\Invite\IInvitationTransport;
use Belisoful\Prado\Util\Calendar\Invite\TInvitationManager;
use Belisoful\Prado\Util\Calendar\Invite\TItipMessage;
use Belisoful\Prado\Util\Calendar\Store\TCalendarInfo;
use Belisoful\Prado\Util\Calendar\Store\TMemoryCalendarStore;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TCalendarModule;

/** Keeps the messages, and fails for the addresses a test names. */
class InvitationTestTransport implements IInvitationTransport
{
	/** @var TItipMessage[] */
	public array $messages = [];
	/** @var string[] */
	public array $refused = [];
	public ?Closure $onSend = null;

	public function send(TItipMessage $message): bool
	{
		$this->onSend?->__invoke($message);
		if (in_array($message->getRecipient(), $this->refused, true)) {
			return false;
		}
		$this->messages[] = $message;
		return true;
	}
}

class InvitationTestManager extends TInvitationManager
{
	public string $key = 'key';

	protected function getSecretKey(): string
	{
		return $this->key;
	}
}

/** A calendar with an event of Ann, to which she invites Bob and Eve. */
abstract class InvitationTestCase extends PHPUnit\Framework\TestCase
{
	protected const ANN = 'ann@example.com';
	protected const BOB = 'bob@example.net';
	protected const EVE = 'eve@example.net';

	protected TCalendarModule $module;
	protected TMemoryCalendarStore $store;
	protected InvitationTestManager $manager;
	protected InvitationTestTransport $transport;
	protected int $id;

	protected function setUp(): void
	{
		$this->module = new TCalendarModule();
		$this->module->setStore($this->store = new TMemoryCalendarStore());
		$this->module->setDefaultTimeZone('Europe/Berlin');
		$this->module->setInvitations($this->manager = new InvitationTestManager($this->module));
		$this->manager->setTransport($this->transport = new InvitationTestTransport());
		$this->manager->setOrganizer(self::ANN);
		$this->manager->setReplyUrl('https://example.com/index.php?invitation=reply');
		$this->id = $this->module->saveCalendar(new TCalendarInfo())->getID();
	}

	protected static function at(string $time): DateTimeImmutable
	{
		return new DateTimeImmutable($time, new DateTimeZone('Europe/Berlin'));
	}

	protected function createEvent(string $rule = '', string ...$attendees): TCalendarEvent
	{
		$event = new TCalendarEvent();
		$event->setUid('uid');
		$event->setSummary('Review');
		$event->setStart(self::at('2027-01-11 09:00'));
		$event->setDuration('PT1H');
		$event->setRecurrenceRule($rule);
		$event->setOrganizer(self::ANN, 'Ann');
		foreach ($attendees ?: [self::BOB, self::EVE] as $email) {
			$event->addAttendee($email);
		}
		return $event;
	}

	protected function load(): TCalendarEvent
	{
		return $this->module->getObject($this->id, 'uid')->getEvent();
	}

	/** Changes the stored event. */
	protected function change(Closure $change): void
	{
		$event = $this->load();
		$change($event);
		$this->module->saveEvent($this->id, $event);
	}

	/** @return string[] such as `REQUEST bob@example.net`, for each message sent. */
	protected function send(): array
	{
		$this->transport->messages = [];
		$this->module->sendInvitations($this->id, 'uid');
		return $this->sent();
	}

	protected function sent(): array
	{
		return array_map(fn (TItipMessage $message) => $message->getMethod() . ' ' . $message->getRecipient(), $this->transport->messages);
	}

	protected function token(string $email): string
	{
		foreach ($this->store->getInvitations($this->id, 'uid') as $invitation) {
			if ($invitation->getEmail() === $email) {
				return $this->manager->createToken($invitation);
			}
		}
		$this->fail('not invited');
	}

	protected function assertRefused(string $code, Closure $call): void
	{
		try {
			$call();
		} catch (Prado\Exceptions\TException $e) {
			$this->assertSame($code, $e->getErrorCode());
			return;
		}
		$this->fail("{$code} was expected");
	}
}
