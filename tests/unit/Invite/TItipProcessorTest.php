<?php

use Belisoful\Prado\Util\Calendar\Cron\TCalendarReplyTask;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\Invite\TItipMailReader;
use Belisoful\Prado\Util\Calendar\Invite\TItipMessage;
use Belisoful\Prado\Util\Calendar\Invite\TItipProcessor;
use Belisoful\Prado\Util\Calendar\Invite\TReplyHeldEventParameter;
use Belisoful\Prado\Util\Calendar\Invite\TReplyOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use Prado\Email\Mailbox\IEmailMailbox;

require_once(__DIR__ . '/InvitationTestCase.php');
require_once(__DIR__ . '/../../test_tools/TestClock.php');
if (!interface_exists(IEmailMailbox::class)) {
	require_once(__DIR__ . '/../../test_tools/prado-email.php');
}

/** A mailbox in memory. */
class ReplyTestMailbox extends Prado\TComponent implements IEmailMailbox
{
	/** @var array<int, string> */
	public static array $messages = [];
	/** @var string[] */
	public static array $log = [];

	public function setDsn($value): void
	{
		self::$log[] = "dsn {$value}";
	}

	public function setMaxMessageSize($value): void
	{
		self::$log[] = "size {$value}";
	}

	public function open(): void
	{
		self::$log[] = 'open';
	}

	public function getUnseenMessageIds(): array
	{
		return array_map(strval(...), array_keys(self::$messages));
	}

	public function fetchMessage(string $id): string
	{
		self::$log[] = "fetch {$id}";
		return self::$messages[$id] ?: throw new RuntimeException('no');
	}

	public function markSeen(string $id): void
	{
		self::$log[] = "seen {$id}";
	}

	public function close(): void
	{
		self::$log[] = 'close';
	}
}

class TItipProcessorTest extends InvitationTestCase
{
	private TestClock $clock;
	/** @var TReplyHeldEventParameter[] */
	private array $held = [];
	/** @var string[] */
	private array $replied = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->module->setClock($this->clock = new TestClock(1798761600)); // 2027-01-01
		$this->manager->setReplyAddress('calendar+*@example.com');
		$this->module->attachEventHandler('onReplyHeld', function ($sender, $param) {
			$this->held[] = $param;
		});
		$this->module->attachEventHandler('onInvitationReplied', function ($sender, $param) {
			$this->replied[] = $param->getEmail() . ' ' . $param->getStatus() . ' ' . $param->getReply()?->getComment();
		});
	}

	private function address(string $email = self::BOB): string
	{
		foreach ($this->store->getInvitations($this->id, 'uid') as $invitation) {
			if ($invitation->getEmail() === $email) {
				return $this->manager->createReplyAddress($invitation);
			}
		}
		$this->fail('not invited');
	}

	/** @param array<string, ?string> $values the lines that differ, by their name. */
	private function reply(string $status, array $values = [], ?string $to = null): string
	{
		$to ??= $this->address();
		$lines = array_filter($values + [
			'UID' => 'UID:uid', 'DTSTAMP' => 'DTSTAMP:' . gmdate('Ymd\THis\Z', $this->clock->time), 'SEQUENCE' => 'SEQUENCE:0',
			'ORGANIZER' => "ORGANIZER;CN=Ann:mailto:{$to}", 'ATTENDEE' => 'ATTENDEE;PARTSTAT=' . $status . ':mailto:Bob@Example.net',
		]);
		return "From: Bob <bob@example.net>\r\nTo: Ann <{$to}>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"b\"\r\n\r\n"
			. "--b\r\nContent-Type: text/plain\r\n\r\nBob answers\r\n--b\r\nContent-Type: text/calendar; method=REPLY; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
			. chunk_split(base64_encode("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:" . ($values['METHOD'] ?? 'REPLY') . "\r\nBEGIN:VEVENT\r\n" . implode("\r\n", array_diff_key($lines, ['METHOD' => 1])) . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")) . "\r\n--b--\r\n";
	}

	private function process(string $message): string
	{
		return implode(' ', array_map(fn (TReplyOutcome $outcome) => $outcome->value, (new TItipProcessor($this->module))->process($message)));
	}

	private function answer(string $email = self::BOB): ?string
	{
		return $this->load()->getAttendeeStatus($email);
	}

	private function invite(string $rule = ''): void
	{
		$this->module->saveEvent($this->id, $this->createEvent($rule));
		$this->send();
	}

	public function testTheAddressInAnInvitation()
	{
		$this->invite();
		[$bob, $eve] = $this->transport->messages;
		$organizer = $bob->getCalendar()->getComponents('VEVENT')[0]->getProperty('ORGANIZER');
		$this->assertSame('mailto:' . $this->address(), $organizer->getRawValue());
		$this->assertSame('Ann', $organizer->getParameter('CN'));
		$this->assertMatchesRegularExpression('/^calendar\+\d+-[a-z2-7]{26}@example\.com$/D', $this->address());
		$this->assertNotSame($this->address(), $this->address(self::EVE));
		$this->assertStringNotContainsString($this->address(), (new TICalWriter())->write($eve->getCalendar()));
		$this->assertSame([self::ANN, 'Ann (' . self::ANN . ')'], [$bob->getOrganizer(), $bob->getDetails()->getOrganizer()]);
		$this->assertSame(self::ANN, $this->load()->getOrganizer());
		$this->assertSame([], $this->send(), 'nothing changed');
		// The cancellation must have the same organizer, or programs do not accept it.
		$this->module->cancelInvitations($this->id, 'uid');
		$cancel = end($this->transport->messages);
		$this->assertSame(TItipMessage::METHOD_CANCEL, $cancel->getMethod());
		$this->assertSame('mailto:' . $this->address(self::EVE), $cancel->getCalendar()->getComponents('VEVENT')[0]->getProperty('ORGANIZER')->getRawValue());
	}

	public function testWithoutAName()
	{
		$event = $this->createEvent();
		$event->setOrganizer(self::ANN);
		$this->module->saveEvent($this->id, $event);
		$this->send();
		$this->assertSame(self::ANN, $this->transport->messages[0]->getCalendar()->getComponents('VEVENT')[0]->getProperty('ORGANIZER')->getParameter('CN'));
	}

	public function testAnswers()
	{
		$this->invite();
		$this->assertSame('applied', $this->process($this->reply('ACCEPTED', ['COMMENT' => 'COMMENT:See you\, Ann'])));
		$this->assertSame(['ACCEPTED', 'NEEDS-ACTION'], [$this->answer(), $this->answer(self::EVE)]);
		$this->assertSame('unchanged', $this->process($this->reply('ACCEPTED')));
		$this->clock->time += 60;
		$this->assertSame('applied', $this->process($this->reply('tentative')));
		$this->assertSame('TENTATIVE', $this->answer());
		$this->assertSame(['bob@example.net ACCEPTED See you, Ann', 'bob@example.net TENTATIVE '], $this->replied);
		$this->assertSame([], $this->held);
		$this->assertSame([], $this->send(), 'an answer sends nothing');
	}

	public function testTheAddressCanBeInEitherPlace()
	{
		$this->invite();
		$address = $this->address();
		$this->assertSame('applied', $this->process(str_replace("To: Ann <{$address}>", 'To: list@example.com', $this->reply('ACCEPTED'))), 'only the organizer');
		$this->clock->time++;
		$this->assertSame('applied', $this->process($this->reply('DECLINED', ['ORGANIZER' => null])), 'only the header');
		$this->clock->time++;
		$this->assertSame('applied', $this->process(str_replace("To: Ann <{$address}>", "To: x@y.org\r\nDelivered-To:\r\n " . strtoupper($address), $this->reply('ACCEPTED', ['ORGANIZER' => null]))));
	}

	public static function untrusted(): array
	{
		return [
			'the plain address' => ['calendar@example.com'],
			'the address of the organizer' => [self::ANN],
			'a wrong secret' => ['calendar+1-' . str_repeat('a', 26) . '@example.com'],
			'no such invitation' => ['calendar+99999-' . str_repeat('a', 26) . '@example.com'],
			'a number that is too large' => ['calendar+9999999999-' . str_repeat('a', 26) . '@example.com'],
		];
	}

	#[DataProvider('untrusted')]
	public function testWithoutTheSecret(string $to)
	{
		$this->invite();
		$this->assertSame('held', $this->process($this->reply('ACCEPTED', [], $to)));
		$this->assertSame('NEEDS-ACTION', $this->answer());
		$this->assertSame(['unverified', null, self::BOB, 'ACCEPTED'], [$this->held[0]->getReason(), $this->held[0]->getInvitation(), $this->held[0]->getReply()->getEmail(), $this->held[0]->getReply()->getStatus()]);
		$this->assertSame([], $this->replied);
		$this->assertSame(TReplyOutcome::Applied, $this->module->applyReply($this->id, $this->held[0]->getReply()));
		$this->assertSame('ACCEPTED', $this->answer());
	}

	public function testAnotherPersonOrEvent()
	{
		$this->invite();
		$this->assertSame('held', $this->process($this->reply('ACCEPTED', ['ATTENDEE' => 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:' . self::EVE])));
		$this->assertSame('held', $this->process($this->reply('ACCEPTED', ['UID' => 'UID:other'])));
		$this->assertSame(['mismatch', 'mismatch'], array_map(fn ($param) => $param->getReason(), $this->held));
		$this->assertSame(self::BOB, $this->held[0]->getInvitation()->getEmail());
		$this->assertSame(['NEEDS-ACTION', 'NEEDS-ACTION'], [$this->answer(), $this->answer(self::EVE)]);
		$this->assertRefused('calendar_invitation_unknown', fn () => $this->module->applyReply($this->id, $this->held[1]->getReply()));
		$this->assertRefused('calendar_unknown', fn () => $this->module->applyReply(999, $this->held[0]->getReply()));
		// An address of another installation, or of before the key changed.
		$message = $this->reply('ACCEPTED');
		$this->manager->key = 'new';
		$this->assertSame('held', $this->process($message));
	}

	public function testOldAnswers()
	{
		$this->invite();
		$old = $this->reply('DECLINED');
		$this->clock->time += 60;
		$this->assertSame('applied', $this->process($this->reply('ACCEPTED')));
		$this->assertSame('outdated', $this->process($old), 'arrived late');
		$token = $this->token(self::BOB);
		$this->clock->time += 60;
		$mail = $this->reply('DECLINED');
		$this->clock->time += 60;
		$this->manager->reply($token, 'TENTATIVE');
		$this->assertSame('outdated', $this->process($mail), 'the page was later');
		$this->assertSame('TENTATIVE', $this->answer());
		$this->clock->time += 60;
		$this->assertSame('applied', $this->process($this->reply('DECLINED')));

		$this->change(fn ($event) => $event->setStart(self::at('2027-01-12 09:00')));
		$this->clock->time += 60;
		$this->assertSame('outdated', $this->process($this->reply('ACCEPTED')), 'not told of the new time yet');
		$this->assertSame(['REQUEST ' . self::BOB, 'REQUEST ' . self::EVE], $this->send());
		$this->assertSame('outdated', $this->process($this->reply('ACCEPTED')), 'to the old time');
		$this->assertSame('NEEDS-ACTION', $this->answer());
		$this->assertSame('applied', $this->process($this->reply('ACCEPTED', ['SEQUENCE' => 'SEQUENCE:1'])));
	}

	public function testAChangeThatIsNoNewsDoesNotMatter()
	{
		$this->invite();
		$message = $this->reply('ACCEPTED');
		$this->change(fn ($event) => $event->getComponent()->setProperty(new Belisoful\Prado\Util\Calendar\ICal\TICalProperty('ATTENDEE', 'mailto:' . self::BOB)));
		$this->assertSame(1, $this->load()->getSequence());
		$this->assertSame('applied', $this->process($message));
	}

	public function testStrangeNumbers()
	{
		$this->invite();
		$this->assertSame('applied', $this->process($this->reply('ACCEPTED', ['SEQUENCE' => 'SEQUENCE:999999999', 'DTSTAMP' => 'DTSTAMP:20990101T000000Z'])));
		$this->clock->time++;
		$this->assertSame('applied', $this->process($this->reply('DECLINED')), 'it does not block later ones');
		$this->clock->time++;
		$this->assertSame('applied', $this->process($this->reply('ACCEPTED', ['SEQUENCE' => null, 'DTSTAMP' => null])));
		$this->assertSame('applied', $this->process($this->reply('DECLINED', ['SEQUENCE' => 'SEQUENCE:-1', 'DTSTAMP' => 'DTSTAMP:never'])));
	}

	public function testNoLongerInvited()
	{
		$this->invite();
		$message = $this->reply('ACCEPTED');
		$this->module->cancelInvitations($this->id, 'uid');
		$this->assertSame('outdated', $this->process($message));
		$this->module->deleteObject($this->id, 'uid');
		$this->assertSame('held', $this->process($message), 'the invitation is gone too');
	}

	public function testOccurrences()
	{
		$this->module->saveEvent($this->id, $this->createEvent('FREQ=DAILY;COUNT=5'));
		$this->change(function ($event) {
			$override = $event->createOverride(self::at('2027-01-12 09:00'));
			$override->setStart(self::at('2027-01-12 11:00'));
		});
		$this->send();
		$id = fn (string $line) => ['RECURRENCE-ID' => $line, 'SEQUENCE' => 'SEQUENCE:9'];
		$this->assertSame('applied', $this->process($this->reply('DECLINED', $id('RECURRENCE-ID:20270112T080000Z'))));
		$statuses = fn () => array_map(fn ($event) => $event->getAttendeeStatus(self::BOB), [$this->load(), ...$this->load()->getOverrides()]);
		$this->assertSame(['NEEDS-ACTION', 'DECLINED'], $statuses());
		$this->assertSame([], $this->send(), 'an answer for one occurrence sends nothing');
		$this->assertSame('unchanged', $this->process($this->reply('DECLINED', $id('RECURRENCE-ID;TZID=Europe/Berlin:20270112T090000'))));
		$this->assertSame('held', $this->process($this->reply('DECLINED', $id('RECURRENCE-ID:20270113T080000Z'))));
		$this->assertSame('held', $this->process($this->reply('DECLINED', $id('RECURRENCE-ID;RANGE=THISANDFUTURE:20270112T080000Z'))));
		$this->assertSame(['occurrence', 'occurrence'], array_map(fn ($param) => $param->getReason(), $this->held));
		$this->assertSame('20270113T080000Z', (string) $this->held[0]->getReply()->getRecurrenceId());
		$this->assertTrue($this->held[1]->getReply()->getIsRange());
		$this->assertSame(TReplyOutcome::Held, $this->module->applyReply($this->id, $this->held[0]->getReply()));
		$this->assertSame('ignored', $this->process($this->reply('DECLINED', $id('RECURRENCE-ID:never'))));
		$this->assertSame('applied', $this->process($this->reply('ACCEPTED', ['SEQUENCE' => 'SEQUENCE:9'])));
		$this->assertSame(['ACCEPTED', 'ACCEPTED'], $statuses());
	}

	public function testNoAnswers()
	{
		$this->invite();
		foreach (['NEEDS-ACTION', 'DELEGATED', 'X'] as $status) {
			$this->assertSame('ignored', $this->process($this->reply($status)));
		}
		foreach (['REQUEST', 'CANCEL', 'COUNTER', ''] as $method) {
			$this->assertSame('ignored', $this->process($this->reply('ACCEPTED', ['METHOD' => $method])));
		}
		$this->assertSame('ignored', $this->process($this->reply('ACCEPTED', ['ATTENDEE' => null])));
		$this->assertSame('ignored', $this->process($this->reply('ACCEPTED', ['X' => 'ATTENDEE;PARTSTAT=DECLINED:mailto:' . self::EVE])));
		foreach (['', 'x', "Subject: Hi\r\n\r\nHello", "Content-Type: text/calendar\r\n\r\nBEGIN:VCALENDAR\r\n", "Content-Type: text/calendar\r\n\r\nno calendar"] as $message) {
			$this->assertSame('ignored', $this->process($message));
		}
		$this->assertSame([[], [], 'NEEDS-ACTION'], [$this->held, $this->replied, $this->answer()]);
	}

	public function testWithoutAReplyAddress()
	{
		$this->manager->setReplyAddress('');
		$this->invite();
		$this->assertSame('mailto:' . self::ANN, $this->transport->messages[0]->getCalendar()->getComponents('VEVENT')[0]->getProperty('ORGANIZER')->getRawValue());
		$this->assertSame('held', $this->process($this->reply('ACCEPTED', [], self::ANN)));
	}

	public function testReplyAddresses()
	{
		$this->invite();
		foreach (['*@reply.example.com', 'a.b*@example.com', str_repeat('a', 26) . '+*@example.com', 'x-*-y@example.com'] as $address) {
			$this->manager->setReplyAddress($address);
			$made = $this->address();
			$this->assertLessThanOrEqual(64, strpos($made, '@'));
			$this->assertSame(self::BOB, $this->manager->findByReplyAddress("Ann <{$made}>, x@example.com")?->getEmail(), $address);
			$this->assertNull($this->manager->findByReplyAddress("x{$made}"));
		}
		foreach (['calendar@example.com', '*', 'a**@example.com', 'a*@b@c.org', str_repeat('a', 28) . '*@example.com', "a*@example.com\n", 'a*@exa mple.com', '<a*@example.com>'] as $address) {
			$this->assertRefused('calendar_invitation_replyaddress_invalid', fn () => $this->manager->setReplyAddress($address));
		}
	}

	public static function mails(): array
	{
		$part = "Content-Type: text/calendar\n\nCAL";
		return [
			'the message itself' => [$part, 'CAL'],
			'a file' => ["Content-Type: application/ics; name=a.ics\nContent-Transfer-Encoding: BASE64\n\nQ0F\n M\n", 'CAL'],
			'a part before a file' => ["Content-Type: multipart/mixed; boundary=b\n\n--b\nContent-Type: application/ics\n\nFILE\n--b\n{$part}\n--b--", 'CAL'],
			'quoted-printable' => ["Content-Type: TEXT/Calendar;\n charset=\"utf-8\"\nContent-Transfer-Encoding: quoted-printable\n\nC=\nA=4C=C3=A9", 'CALé'],
			'another character set' => ["Content-Type: text/calendar; charset=ISO-8859-1\n\nCAL\xE9", 'CALé'],
			'an unknown character set' => ["Content-Type: text/calendar; charset=x-no\n\nCAL\xE9", 'CAL?'],
			'nested, with a boundary that begins like the outer one' => ["Content-Type: multipart/mixed; boundary=\"b\"\n\nIntro\n--b\nContent-Type: multipart/alternative; boundary=\"b1\"\n\n--b1\nContent-Type: text/plain\n\nHi\n--b1\n{$part}\n--b1--\n\n--b\nContent-Type: text/plain\n\nBye\n--b--\n", 'CAL'],
			'cut off' => ["Content-Type: multipart/mixed; boundary=b\n\n--b\n{$part}", 'CAL'],
			'a part without headers' => ["Content-Type: multipart/mixed; boundary=b\n\n--b\n\nHi\n--b  \n{$part}\n--b--", 'CAL'],
			'after the end' => ["Content-Type: multipart/mixed; boundary=b\n\n--b--\n--b\n{$part}\n--b--", null],
			'no boundary' => ["Content-Type: multipart/mixed\n\n--b\n{$part}\n--b--", null],
			'only text' => ["Content-Type: text/plain\n\nCAL", null],
		];
	}

	#[DataProvider('mails')]
	public function testMails(string $message, ?string $expected)
	{
		$this->assertSame($expected, (new TItipMailReader())->read($message)['calendar']);
		$this->assertSame($expected, (new TItipMailReader())->read(str_replace("\n", "\r\n", $message))['calendar']);
	}

	public function testTask()
	{
		$this->invite();
		ReplyTestMailbox::$log = [];
		ReplyTestMailbox::$messages = [5 => $this->reply('ACCEPTED'), 6 => '', 7 => 'Subject: x', 8 => $this->reply('DECLINED', ['ATTENDEE' => 'ATTENDEE;PARTSTAT=DECLINED:mailto:' . self::EVE], $this->address(self::EVE)), 9 => 'x'];
		$task = new TCalendarReplyTask();
		$task->setCalendarModule($this->module);
		$task->setMailboxClass(ReplyTestMailbox::class);
		$task->setDsn('imaps://x');
		$task->setLimit('4');
		$task->execute(null);
		$this->assertSame(['ACCEPTED', 'DECLINED'], [$this->answer(), $this->answer(self::EVE)]);
		$this->assertSame(['dsn imaps://x', 'size 5000000', 'open', 'seen 5', 'fetch 5', 'seen 6', 'fetch 6', 'seen 7', 'fetch 7', 'seen 8', 'fetch 8', 'close'], ReplyTestMailbox::$log);
		$this->assertSame([4, 'imaps://x', ReplyTestMailbox::class], [$task->getLimit(), $task->getDsn(), $task->getMailboxClass()]);
		foreach (['NoSuchClass', stdClass::class] as $class) {
			$task->setMailboxClass($class);
			$this->assertRefused('calendar_task_mailbox_invalid', fn () => $task->execute(null));
		}
	}
}
