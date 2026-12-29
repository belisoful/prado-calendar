<?php

use Belisoful\Prado\Util\Calendar\Invite\TEmailInvitationTransport;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Prado\Email\TEmailModule;

require_once(__DIR__ . '/InvitationTestCase.php');
if (!class_exists(TEmailModule::class)) {
	require_once(__DIR__ . '/../../test_tools/prado-email.php');
}

/** With the stand-in for prado-email. */
class TEmailInvitationTransportTest extends InvitationTestCase
{
	private TEmailModule $email;
	private TEmailInvitationTransport $sender;

	protected function setUp(): void
	{
		parent::setUp();
		$this->email = new TEmailModule();
		$this->sender = new TEmailInvitationTransport();
		$this->sender->setEmailModule($this->email);
		$this->manager->setTransport($this->sender);
	}

	public function testAnInvitation()
	{
		$event = $this->createEvent('FREQ=WEEKLY', self::BOB);
		$event->setSummary('<b>{{email:tracking-id}}</b>');
		$event->setLocation('Büro');
		$this->module->saveEvent($this->id, $event);
		$this->assertSame([self::BOB], $this->module->sendInvitations($this->id, 'uid')->getInvited());
		$values = $this->email->sent[0]->values;
		$this->assertSame([self::BOB, self::ANN, 'shop@example.com'], [$values['to'], $values['replyTo'], $values['from']->getAddress()]);
		foreach (['subject', 'text', 'html'] as $name) {
			$this->assertStringNotContainsString('tracking-id', $values[$name], 'texts of the event are only values');
		}
		$this->assertSame(['Invitation', '<b>{{email:tracking-id}}</b>'], [$values['data']['HEADING'], $values['data']['TITLE']]);
		$this->assertContains('Büro', $values['data']);
		$this->assertContains('This event repeats.', $values['data']);
		$this->assertStringContainsString('token=', $values['data']['URL']);
		[$text, $type, $parameters] = $values['alternative'];
		$this->assertSame(['text/calendar', ['method' => 'REQUEST', 'charset' => 'UTF-8', 'component' => 'VEVENT']], [$type, $parameters]);
		$this->assertStringContainsString('SENT-BY="mailto:shop@example.com"', str_replace("\r\n ", '', $text));
		$this->assertSame([$text, 'invite.ics', 'application/ics'], $values['file']);
		preg_match_all('/\{\{(\w+)\}\}/', $values['text'] . $values['html'], $keys);
		$this->assertSame([], array_diff($keys[1], array_keys($values['data'])));
	}

	public function testUpdatesAndCancellations()
	{
		$this->sender->setFrom('Ann <ann@example.com>');
		$this->module->saveEvent($this->id, $this->createEvent('', self::BOB));
		$this->module->sendInvitations($this->id, 'uid');
		$this->assertStringNotContainsString('SENT-BY', $this->email->sent[0]->values['alternative'][0]);
		$this->change(fn (TCalendarEvent $event) => $event->setLocation('Room 4'));
		$this->module->sendInvitations($this->id, 'uid');
		$this->module->cancelInvitations($this->id, 'uid');
		$this->assertSame(['Invitation', 'Updated invitation', 'Cancelled'], array_map(fn ($email) => $email->values['data']['HEADING'], $this->email->sent));
		$this->assertSame(['CANCEL', 'cancel.ics'], [$this->email->sent[2]->values['alternative'][2]['method'], $this->email->sent[2]->values['file'][1]]);
		$this->assertStringNotContainsString('{{URL}}', $this->email->sent[2]->values['html']);
	}

	public function testStatus()
	{
		$this->module->saveEvent($this->id, $this->createEvent('', self::BOB));
		foreach (['Failed', 'Suppressed', 'Cancelled'] as $status) {
			$this->email->status = $status;
			$this->assertSame([self::BOB], $this->module->sendInvitations($this->id, 'uid')->getFailed());
		}
		$this->email->status = 'Queued';
		$this->assertSame([self::BOB], $this->module->sendInvitations($this->id, 'uid')->getInvited());
	}

	public function testWithoutAModule()
	{
		$this->assertRefused('calendar_invitation_email_module', fn () => (new TEmailInvitationTransport())->getEmailModule());
	}
}
