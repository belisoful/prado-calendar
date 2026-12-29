<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\Invite\TEmailInvitationTransport;
use Belisoful\Prado\Util\Calendar\Invite\TInvitationManager;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TCalendarModule;
use Prado\Xml\TXmlDocument;

require_once(__DIR__ . '/InvitationTestCase.php');

class TInvitationManagerTest extends InvitationTestCase
{
	/** @return TICalComponent[] the events of a message. */
	private function events(int $message = 0): array
	{
		return $this->transport->messages[$message]->getCalendar()->getComponents('VEVENT');
	}

	public function testARequest()
	{
		$event = $this->createEvent();
		$event->addReminder('PT15M');
		$this->module->saveEvent($this->id, $event);
		$this->assertSame([], $this->transport->messages, 'saving sends nothing');
		$result = $this->module->sendInvitations($this->id, 'uid');
		$this->assertSame([self::BOB, self::EVE], $result->getInvited());
		$this->assertSame([[], []], [$result->getCancelled(), $result->getFailed()]);
		$this->assertSame(['REQUEST ' . self::BOB, 'REQUEST ' . self::EVE], $this->sent());
		$message = $this->transport->messages[0];
		$text = (new TICalWriter())->write($message->getCalendar());
		$this->assertStringContainsString("METHOD:REQUEST\r\n", $text);
		$this->assertStringContainsString("ORGANIZER;CN=Ann:mailto:ann@example.com\r\n", $text);
		$this->assertStringContainsString("ATTENDEE;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:bob@example.net\r\n", $text);
		$this->assertStringContainsString("ATTENDEE:mailto:eve@example.net\r\n", $text);
		$this->assertStringContainsString("BEGIN:VTIMEZONE\r\n", $text);
		$this->assertStringContainsString("SEQUENCE:0\r\n", $text);
		$this->assertStringNotContainsString('VALARM', $text);
		$this->assertSame('https://example.com/index.php?invitation=reply&token=' . $this->token(self::BOB), $message->getReplyUrl());
		$this->assertNotSame($this->token(self::BOB), $this->token(self::EVE));
		$this->assertFalse($message->getIsUpdate());
	}

	public function testSendingAgainSendsOnlyWhatIsNew()
	{
		$this->module->saveEvent($this->id, $this->createEvent());
		$this->assertCount(2, $this->send());
		$this->assertSame([], $this->send());
		$this->change(fn (TCalendarEvent $event) => $event->addAttendee('New@example.net'));
		$this->assertSame(['REQUEST new@example.net'], $this->send());
		$this->change(fn (TCalendarEvent $event) => $event->setLocation('Room 4'));
		$this->assertCount(3, $this->send());
		$this->assertTrue($this->transport->messages[0]->getIsUpdate());
		$this->assertSame('0', $this->events()[0]->getText('SEQUENCE'), 'a place does not raise it');
	}

	public function testOthersAreHidden()
	{
		$this->manager->setShowAttendees('false');
		$this->module->saveEvent($this->id, $this->createEvent());
		$this->send();
		foreach ([self::BOB, self::EVE] as $i => $email) {
			$this->assertSame([$email], (new TCalendarEvent($this->events($i)[0]))->getAttendees());
		}
	}

	public function testAnAttendeeWhoIsTakenOffTheList()
	{
		$this->module->saveEvent($this->id, $this->createEvent());
		$this->send();
		$this->change(fn (TCalendarEvent $event) => $event->getComponent()->setProperty($event->getComponent()->getProperties('ATTENDEE')[1]));
		$this->assertSame([self::EVE], $this->load()->getAttendees());
		$this->assertSame(['CANCEL ' . self::BOB], $this->send());
		$text = (new TICalWriter())->write($this->transport->messages[0]->getCalendar());
		$this->assertStringContainsString("METHOD:CANCEL\r\n", $text);
		$this->assertStringContainsString("SEQUENCE:1\r\n", $text);
		$this->assertStringContainsString('bob@example.net', $text);
		$this->assertStringNotContainsString('eve@', $text);
		$this->assertStringNotContainsString("\nSTATUS:", $text, 'the event takes place without him');
		$this->assertSame('', $this->transport->messages[0]->getReplyUrl());
		$this->assertSame([], $this->send());
		$this->assertTrue($this->manager->getDetails($this->token(self::BOB))->getIsCancelled());
		$this->change(fn (TCalendarEvent $event) => $event->addAttendee(self::BOB));
		$this->assertSame(['REQUEST ' . self::BOB], $this->send());
		$this->assertSame('1', $this->events()[0]->getText('SEQUENCE'));
	}

	public function testCancelling()
	{
		$this->module->saveEvent($this->id, $this->createEvent('FREQ=WEEKLY'));
		$this->send();
		$this->transport->messages = [];
		$this->transport->refused = [self::EVE];
		$result = $this->module->cancelInvitations($this->id, 'uid');
		$this->assertSame([[], [self::BOB], [self::EVE]], [$result->getInvited(), $result->getCancelled(), $result->getFailed()]);
		$this->assertSame('CANCELLED', $this->events()[0]->getText('STATUS'));
		$this->assertSame('1', $this->events()[0]->getText('SEQUENCE'));
		$this->assertSame('CANCELLED', $this->load()->getStatus());
		$this->transport->refused = [];
		$this->transport->messages = [];
		$this->assertSame([self::EVE], $this->module->cancelInvitations($this->id, 'uid')->getCancelled(), 'only the one that failed');
		$this->assertSame('1', $this->events()[0]->getText('SEQUENCE'));
		$this->change(fn (TCalendarEvent $event) => $event->setStatus('CONFIRMED'));
		$this->assertCount(2, $this->send());
		$this->assertSame('2', $this->events()[0]->getText('SEQUENCE'));
	}

	public function testNobodyHearsOfAnEventThatWasCancelledBeforeItWasSent()
	{
		$this->module->saveEvent($this->id, $this->createEvent());
		$this->assertSame([], $this->module->cancelInvitations($this->id, 'uid')->getCancelled());
		$this->assertSame([], $this->store->getInvitations($this->id, 'uid'));
	}

	public function testAFailureIsTriedAgain()
	{
		$this->module->saveEvent($this->id, $this->createEvent());
		$this->transport->refused = [self::BOB];
		$this->transport->onSend = fn ($message) => $message->getRecipient() === self::EVE ? throw new RuntimeException('no route') : null;
		$this->assertSame([self::BOB, self::EVE], $this->module->sendInvitations($this->id, 'uid')->getFailed());
		$this->transport->refused = [];
		$this->transport->onSend = null;
		$this->assertCount(2, $this->send());
		$this->assertFalse($this->transport->messages[0]->getIsUpdate());
	}

	public function testTwoProcessesDoNotSendTheSame()
	{
		$this->module->saveEvent($this->id, $this->createEvent());
		$inner = [];
		$this->transport->onSend = function () use (&$inner) {
			$this->transport->onSend = null;
			$inner = $this->module->sendInvitations($this->id, 'uid')->getInvited();
		};
		$this->assertCount(2, $this->send());
		$this->assertSame([], $inner);
	}

	public function testOccurrences()
	{
		$event = $this->createEvent('FREQ=WEEKLY', self::BOB);
		$event->createOverride(self::at('2027-01-18 09:00'))->addAttendee(self::EVE);
		$event->createOverride(self::at('2027-01-25 09:00'))->setStatus('CANCELLED');
		$event->createOverride(self::at('2027-02-01 09:00'))->getComponent()->removeProperties('ATTENDEE');
		$this->module->saveEvent($this->id, $event);
		$this->assertCount(2, $this->send());
		$bob = $this->events(0);
		$this->assertCount(2, $bob, 'the whole event and the occurrence that differs');
		$this->assertSame(['20270125T090000', '20270201T090000'], array_map(fn ($property) => $property->getRawValue(), $bob[0]->getProperties('EXDATE')));
		$this->assertCount(1, $this->events(1));
		$this->assertSame('20270118T090000', $this->events(1)[0]->getText('RECURRENCE-ID'));

		$this->change(function (TCalendarEvent $event) {
			$event->getOverrides()[0]->getComponent()->removeProperties('ATTENDEE');
			$event->getOverrides()[2]->addAttendee(self::EVE);
		});
		$this->assertSame(['REQUEST ' . self::BOB, 'CANCEL ' . self::EVE, 'REQUEST ' . self::EVE], $this->send());
		$this->assertSame('20270118T090000', $this->events(1)[0]->getText('RECURRENCE-ID'));
		$this->assertSame('20270201T090000', $this->events(2)[0]->getText('RECURRENCE-ID'));
		$this->assertSame([], $this->send());

		// An occurrence that is no longer stored is cancelled by what was remembered.
		$this->change(fn (TCalendarEvent $event) => (fn () => $this->_overrides = [])->call($event));
		$this->assertContains('CANCEL ' . self::EVE, $this->send());
		$cancel = $this->events(1)[0];
		$this->assertSame('RECURRENCE-ID;TZID=Europe/Berlin:20270201T090000', (string) $cancel->getProperty('RECURRENCE-ID'));
		$this->assertSame('DTSTART;TZID=Europe/Berlin:20270201T090000', (string) $cancel->getProperty('DTSTART'));
	}

	public function testFromTheWholeEventToOneOccurrence()
	{
		$event = $this->createEvent('FREQ=WEEKLY', self::BOB);
		$event->createOverride(self::at('2027-01-18 09:00'));
		$this->module->saveEvent($this->id, $event);
		$this->send();
		$this->change(fn (TCalendarEvent $event) => $event->getComponent()->removeProperties('ATTENDEE'));
		$this->assertSame(['CANCEL ' . self::BOB, 'REQUEST ' . self::BOB], $this->send());
		$this->assertNull($this->events(0)[0]->getProperty('RECURRENCE-ID'));
		$this->assertSame('1', $this->events(1)[0]->getText('SEQUENCE'));
	}

	public function testAnswers()
	{
		$replies = [];
		$this->module->attachEventHandler('onInvitationReplied', function ($sender, $param) use (&$replies) {
			$replies[] = $param->getEmail() . ' ' . $param->getStatus() . ' ' . $param->getObject()->getEvent()->getAttendeeStatus($param->getEmail());
		});
		$this->module->saveEvent($this->id, $this->createEvent());
		$this->send();
		$token = $this->token(self::BOB);
		$details = $this->manager->getDetails($token);
		$this->assertSame(['Review', 'NEEDS-ACTION', self::BOB, 'Ann (ann@example.com)', 0], [$details->getTitle(), $details->getStatus(), $details->getEmail(), $details->getOrganizer(), $details->getSequence()]);
		$this->assertSame('ACCEPTED', $this->manager->reply($token, 'ACCEPTED', 0)->getStatus());
		$this->manager->reply($token, 'ACCEPTED');
		$this->manager->reply($token, 'DECLINED');
		$this->assertSame(['bob@example.net ACCEPTED ACCEPTED', 'bob@example.net DECLINED DECLINED'], $replies);
		$this->assertSame(['DECLINED', 'NEEDS-ACTION', null], array_map($this->load()->getAttendeeStatus(...), ['BOB@example.net', self::EVE, 'x@example.net']));
		$this->assertSame([], $this->send(), 'an answer is told to nobody');
	}

	public function testAnswersAreKeptUntilTheTimeChanges()
	{
		$this->module->saveEvent($this->id, $this->createEvent());
		$this->send();
		$token = $this->token(self::BOB);
		$this->manager->reply($token, 'ACCEPTED');
		$event = $this->createEvent();
		$event->setSummary('Review 2');
		$this->module->saveEvent($this->id, $event);
		$this->assertSame('ACCEPTED', $this->load()->getAttendeeStatus(self::BOB), 'although the application did not know it');
		$this->send();

		$this->change(fn (TCalendarEvent $event) => $event->setStart(self::at('2027-01-12 09:00')));
		$this->assertSame('NEEDS-ACTION', $this->load()->getAttendeeStatus(self::BOB));
		$this->assertSame(1, $this->load()->getSequence());
		$this->assertRefused('calendar_invitation_changed', fn () => $this->manager->reply($token, 'ACCEPTED', 0));
		$this->change(fn (TCalendarEvent $event) => $event->setStart(self::at('2027-01-11 09:00')));
		$this->assertSame(['REQUEST ' . self::BOB], $this->send(), 'he has to answer again; Eve knows this time');
		$this->assertSame('2', $this->events()[0]->getText('SEQUENCE'));
		$this->assertSame([], $this->send());
		$this->assertSame($token, $this->token(self::BOB), 'the first email still works');
	}

	public function testAnAnswerDuringSendingCounts()
	{
		$this->module->saveEvent($this->id, $this->createEvent('', self::BOB));
		$this->send();
		$this->change(fn (TCalendarEvent $event) => $event->setLocation('Room 4'));
		$this->transport->onSend = fn () => $this->manager->reply($this->token(self::BOB), 'ACCEPTED');
		$this->send();
		$this->assertNotNull($this->store->getInvitations($this->id, 'uid')[0]->getReplied());
		$this->assertSame('ACCEPTED', $this->load()->getAttendeeStatus(self::BOB));
	}

	public function testAnAnswerForASeriesCountsForItsOccurrences()
	{
		$event = $this->createEvent('FREQ=WEEKLY', self::BOB);
		$event->createOverride(self::at('2027-01-18 09:00'))->setLocation('Room 4');
		$this->module->saveEvent($this->id, $event);
		$this->send();
		$this->manager->reply($this->token(self::BOB), 'TENTATIVE');
		$this->assertSame('TENTATIVE', $this->load()->getOverrides()[0]->getAttendeeStatus(self::BOB));
		$this->change(fn (TCalendarEvent $event) => $event->createOverride(self::at('2027-01-25 09:00'))->setStart(self::at('2027-01-25 15:00')));
		$event = $this->load();
		$this->assertSame(['TENTATIVE', 'TENTATIVE', 'NEEDS-ACTION'], array_map(fn ($event) => $event->getAttendeeStatus(self::BOB), [$event, ...$event->getOverrides()]));
	}

	public function testRefusedAnswers()
	{
		$this->module->saveEvent($this->id, $this->createEvent());
		$this->send();
		$token = $this->token(self::BOB);
		$this->assertRefused('calendar_invitation_answer_invalid', fn () => $this->manager->reply($token, 'accepted'));
		foreach (['', '1', $token . 'x', '99999999999-' . substr($token, -43), '9999999999-' . substr($token, -43), ((int) $token + 1) . strstr($token, '-'), "{$token}\n"] as $wrong) {
			$this->assertNull($this->manager->getDetails($wrong));
			$this->assertRefused('calendar_invitation_unknown', fn () => $this->manager->reply($wrong, 'ACCEPTED'));
		}
		$this->module->onObjectSaving[] = fn ($sender, $param) => $param->setIsValid(false);
		$this->assertRefused('calendar_object_refused', fn () => $this->manager->reply($token, 'ACCEPTED'));
		$this->assertNull($this->store->getInvitations($this->id, 'uid')[0]->getReplied());
		$this->manager->key = 'another';
		$this->assertNull($this->manager->getDetails($token));
		$this->manager->key = 'key';
		$this->module->onObjectSaving->clear();
		$this->module->cancelInvitations($this->id, 'uid');
		$this->assertRefused('calendar_invitation_cancelled', fn () => $this->manager->reply($token, 'ACCEPTED'));
		$this->module->deleteObject($this->id, 'uid');
		$this->assertNull($this->manager->getDetails($token));
	}

	public function testWhoMaySend()
	{
		$this->module->saveEvent($this->id, $this->createEvent());
		$this->assertRefused('calendar_invitation_organizer_mismatch', fn () => $this->module->sendInvitations($this->id, 'uid', self::BOB));
		$this->assertRefused('calendar_invitation_organizer_mismatch', fn () => $this->module->cancelInvitations($this->id, 'uid', self::BOB));
		$this->assertNull($this->load()->getStatus());
		$this->manager->setOrganizer('');
		$this->assertRefused('calendar_invitation_organizer_mismatch', fn () => $this->module->sendInvitations($this->id, 'uid'));
		$this->assertCount(2, $this->module->sendInvitations($this->id, 'uid', 'Ann@Example.com')->getInvited());
		$this->assertRefused('calendar_invitation_event_unknown', fn () => $this->module->sendInvitations($this->id, 'other', self::ANN));
		$this->assertRefused('calendar_unknown', fn () => $this->module->sendInvitations(99, 'uid', self::ANN));
		$this->manager->setMaxAttendees(1);
		$this->assertRefused('calendar_invitation_attendees_limit', fn () => $this->module->sendInvitations($this->id, 'uid', self::ANN));
		$this->assertRefused('calendar_invitation_transport_required', fn () => (new TInvitationManager($this->module))->send($this->id, 'uid', self::ANN));
	}

	public function testAddressesMailCannotUseAreLeftOut()
	{
		$this->module->import($this->id, "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:uid\r\nDTSTART:20270111T090000Z\r\nORGANIZER:MAILTO:Ann@example.com\r\n"
			. "ATTENDEE:mailto:ann@example.com\r\nATTENDEE:urn:uuid:1\r\nATTENDEE:mailto:a%0D%0ABcc:x@example.net\r\nATTENDEE:mailto:\r\nATTENDEE:mailto:x@y@z\r\n"
			. 'ATTENDEE:mailto:' . str_repeat('a', 250) . "@example.net\r\nATTENDEE:mailto:bob@example.net\r\nATTENDEE:mailto:BOB@example.net\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$this->assertSame([], $this->transport->messages, 'importing sends nothing');
		$this->assertSame(['REQUEST ' . self::BOB], $this->send());
	}

	public function testEventsWithoutAnOrganizerKeepTheirSequence()
	{
		$event = $this->createEvent();
		$event->setOrganizer(null);
		$this->module->saveEvent($this->id, $event);
		$this->change(fn (TCalendarEvent $event) => $event->setStart(self::at('2027-01-12 09:00')));
		$this->assertSame(0, $this->load()->getSequence());
	}

	public function testWhen()
	{
		$when = function (Closure $change, string $culture = 'en_GB'): string {
			$event = $this->createEvent('', self::BOB);
			$change($event);
			$this->module->saveEvent($this->id, $event);
			$this->module->sendInvitations($this->id, 'uid');
			return str_replace("\u{202f}", ' ', $this->manager->getDetails($this->token(self::BOB))->getWhen($culture));
		};
		$this->assertMatchesRegularExpression('/^Monday,? 11 January 2027(,| at) 09:00 – 10:00 \(Europe\/Berlin\)$/', $when(fn () => null));
		$this->assertStringStartsWith('Montag, 11. Januar 2027', $when(fn () => null, 'de_DE'));
		$this->assertMatchesRegularExpression('/ 09:00 \(Europe\/Berlin\)$/', $when(fn ($event) => $event->setDuration('PT0S')));
		$this->assertMatchesRegularExpression('/^Monday.* 09:00 – Tuesday.* 09:00 \(Europe\/Berlin\)$/', $when(fn ($event) => $event->setDuration('PT24H')));
		$this->assertMatchesRegularExpression('/^Monday,? 11 January 2027$/', $when(fn ($event) => $event->setDays('2027-01-11')));
		$this->assertMatchesRegularExpression('/^Monday,? 11 January 2027 – Wednesday,? 13 January 2027$/', $when(fn ($event) => $event->setDays('2027-01-11', '2027-01-13')));
		$utc = fn ($event) => [$event->setStart(new DateTimeImmutable('2027-01-11 09:00Z')), $event->setDuration('PT1H')];
		$this->assertMatchesRegularExpression('/ 10:00 – 11:00 \(Europe\/Berlin\)$/', $when($utc));
		$this->assertMatchesRegularExpression('/ 09:00 \(Europe\/Berlin\) – .* 09:30 \(Europe\/London\)$/', $when(fn ($event) => $event->setEnd(new DateTimeImmutable('2027-01-11 09:30', new DateTimeZone('Europe/London')))));
	}

	public function testSettings()
	{
		foreach (['javascript:x', '/index.php', 'https://example.com/#a', "https://example.com/\nX: y", 'https://exa mple.com/'] as $url) {
			$this->assertRefused('calendar_invitation_replyurl_invalid', fn () => $this->manager->setReplyUrl($url));
		}
		$this->assertRefused('calendar_invitation_maxattendees_invalid', fn () => $this->manager->setMaxAttendees(0));
		$this->manager->setReplyUrl('https://example.com/reply');
		$this->module->saveEvent($this->id, $this->createEvent());
		$this->send();
		$this->assertStringStartsWith('https://example.com/reply?token=', $this->transport->messages[0]->getReplyUrl());
		$this->manager->setReplyUrl('');
		$this->assertSame('', $this->manager->getReplyUrl());
	}

	public function testConfiguration()
	{
		$load = fn ($config) => (function () use ($config) {
			$this->loadInvitations($config);
			return $this->getInvitations();
		})->call(new TCalendarModule());
		$xml = new TXmlDocument();
		$xml->loadFromString('<module><invitations Organizer="a@b.c" MaxAttendees="7"><transport class="' . TEmailInvitationTransport::class . '" EmailModuleID="mail" /></invitations></module>');
		$properties = ['class' => TEmailInvitationTransport::class, 'properties' => ['EmailModuleID' => 'mail']];
		foreach ([$xml, ['invitations' => ['properties' => ['Organizer' => 'a@b.c', 'MaxAttendees' => 7], 'transport' => $properties]]] as $config) {
			$manager = $load($config);
			$this->assertSame(['a@b.c', 7, 'mail', true], [$manager->getOrganizer(), $manager->getMaxAttendees(), $manager->getTransport()->getEmailModuleID(), $manager->getShowAttendees()]);
		}
		$this->assertSame('', $load(null)->getOrganizer());
		foreach (['', stdClass::class, 'NoSuchClass'] as $class) {
			$this->assertRefused('calendar_invitation_transport_invalid', fn () => $load(['invitations' => ['transport' => ['class' => $class]]]));
		}
	}
}
