<?php

/**
 * TEmailInvitationTransport class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Prado\Email\TEmailMessage;
use Prado\Email\TEmailModule;
use Prado\Exceptions\TConfigurationException;
use Prado\Prado;
use Prado\TApplicationComponent;
use Prado\TPropertyValue;

/**
 * TEmailInvitationTransport class.
 *
 * Sends invitations as emails with a {@see TEmailModule} of the package
 * `pradosoft/prado-email`, which must be a version with `TEmailMessage::addAlternative()`. The
 * message has the format of iMIP (RFC 6047), without S/MIME.
 *
 * The email comes from {@see setFrom From}, or the From of the email module, as mail servers
 * refuse an email in the name of a domain that did not send it. Its Reply-To is the organizer,
 * and there the answers go that somebody gives with the buttons of a mail program. Only
 * answers by the reply link reach the calendar.
 *
 * Override {@see createEmail} to send other texts.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.4.0
 */
class TEmailInvitationTransport extends TApplicationComponent implements IInvitationTransport
{
	private string $_emailModuleId = '';

	private string $_from = '';

	private ?TEmailModule $_emailModule = null;

	/**
	 * @param TItipMessage $message a message for one recipient.
	 * @throws TConfigurationException when there is no email module.
	 * @return bool whether it was sent, or queued.
	 */
	public function send(TItipMessage $message): bool
	{
		$email = $this->createEmail($message);
		$status = $this->getEmailModule()->sendEmail($email);
		if (in_array($status, ['Sent', 'Queued'], true)) {
			return true;
		}
		Prado::warning("An email with an invitation ended with the status {$status}.", self::class);
		return false;
	}

	/**
	 * @param TItipMessage $message a message for one recipient.
	 * @return TEmailMessage the email.
	 */
	protected function createEmail(TItipMessage $message): TEmailMessage
	{
		$details = $message->getDetails();
		$isCancel = $message->getMethod() === TItipMessage::METHOD_CANCEL;
		$module = $this->getEmailModule();
		$email = new TEmailMessage();
		$from = $this->_from !== '' ? $this->_from : $module->getFrom();
		$email->setFrom($from);
		$email->setTo($message->getRecipient());
		$organizer = $message->getOrganizer() !== '' ? $message->getOrganizer() : $this->readOrganizer($message->getCalendar());
		if ($organizer !== '') {
			$email->setReplyTo($organizer);
		}
		$heading = match (true) {
			$isCancel => Prado::localize('Cancelled'),
			$message->getIsUpdate() => Prado::localize('Updated invitation'),
			default => Prado::localize('Invitation'),
		};
		// As values, texts of the event are encoded, and placeholders in them are not replaced.
		$email->setSubject('{{HEADING}}: {{TITLE}}');
		$data = ['HEADING' => $heading, 'TITLE' => $details->getTitle(), 'URL' => $message->getReplyUrl()];
		$text = $html = '';
		$note = $isCancel ? Prado::localize('This event does not take place, or you are no longer invited.') : null;
		$rows = [
			[null, $note],
			[Prado::localize('When'), $details->getWhen($this->getCulture())],
			[null, !$isCancel && $details->getIsRecurring() ? Prado::localize('This event repeats.') : null],
			[Prado::localize('Where'), $details->getLocation()],
			[Prado::localize('Organizer'), $details->getOrganizer()],
			[null, $isCancel ? null : $details->getDescription()],
		];
		foreach ($rows as $i => [$label, $value]) {
			if ($value === null || trim($value) === '') {
				continue;
			}
			$data["LABEL{$i}"] = $label ?? '';
			$data["VALUE{$i}"] = $value;
			$text .= ($label === null ? '' : "{{LABEL{$i}}}: ") . "{{VALUE{$i}}}\n";
			$html .= '<p style="white-space:pre-line">' . ($label === null ? '' : "<b>{{LABEL{$i}}}:</b> ") . "{{VALUE{$i}}}</p>";
		}
		if ($message->getReplyUrl() !== '') {
			$data['ANSWER'] = Prado::localize('Answer the invitation');
			$text .= "\n{{ANSWER}}: {{URL}}\n";
			$html .= '<p><a href="{{URL}}">{{ANSWER}}</a></p>';
		}
		$email->setText("{{HEADING}}: {{TITLE}}\n\n" . $text);
		$email->setHtml('<h2>{{HEADING}}: {{TITLE}}</h2>' . $html);
		$email->setData($data);
		$calendar = (new TICalWriter())->write($this->nameSender($message->getCalendar(), (string) $email->getFrom()?->getAddress()));
		$email->addAlternative($calendar, 'text/calendar', ['method' => $message->getMethod(), 'charset' => 'UTF-8', 'component' => 'VEVENT']);
		// Some programs show only a file.
		$email->attachData($calendar, $isCancel ? 'cancel.ics' : 'invite.ics', 'application/ics');
		return $email;
	}

	/**
	 * Tells in the calendar who sends for the organizer.
	 * @param TICalComponent $calendar the VCALENDAR.
	 * @param string $sender the address the email comes from.
	 * @return TICalComponent a copy with SENT-BY, when that is not the organizer.
	 */
	private function nameSender(TICalComponent $calendar, string $sender): TICalComponent
	{
		$calendar = clone $calendar;
		foreach ($calendar->getComponents('VEVENT') as $event) {
			$organizer = $event->getProperty('ORGANIZER');
			if ($organizer !== null && $sender !== '' && strcasecmp(TCalendarEvent::readAddress($organizer), $sender) !== 0) {
				$event->setProperty($organizer->withParameter('SENT-BY', 'mailto:' . $sender));
			}
		}
		return $calendar;
	}

	/**
	 * @param TICalComponent $calendar the VCALENDAR.
	 * @return string the address of the organizer, or empty.
	 */
	private function readOrganizer(TICalComponent $calendar): string
	{
		$organizer = ($calendar->getComponents('VEVENT')[0] ?? null)?->getProperty('ORGANIZER');
		return $organizer === null ? '' : TCalendarEvent::readAddress($organizer);
	}

	/**
	 * @return string the culture of dates.
	 */
	protected function getCulture(): string
	{
		return Prado::getApplication()?->getGlobalization(false)?->getCulture() ?: 'en';
	}

	/**
	 * @throws TConfigurationException when the EmailModuleID is not that of a TEmailModule.
	 * @return TEmailModule the module that sends.
	 */
	public function getEmailModule(): TEmailModule
	{
		if ($this->_emailModule === null) {
			$module = $this->_emailModuleId === '' ? null : $this->getApplication()->getModule($this->_emailModuleId);
			if (!($module instanceof TEmailModule)) {
				throw new TConfigurationException('calendar_invitation_email_module', $this->_emailModuleId);
			}
			$this->_emailModule = $module;
		}
		return $this->_emailModule;
	}

	/**
	 * @param TEmailModule $value the module that sends.
	 */
	public function setEmailModule(TEmailModule $value): void
	{
		$this->_emailModule = $value;
	}

	/**
	 * @return string the ID of the email module.
	 */
	public function getEmailModuleID(): string
	{
		return $this->_emailModuleId;
	}

	/**
	 * @param string $value the ID of the email module.
	 */
	public function setEmailModuleID($value): void
	{
		$this->_emailModuleId = TPropertyValue::ensureString($value);
		$this->_emailModule = null;
	}

	/**
	 * @return string who invitations come from; empty for the From of the email module.
	 */
	public function getFrom(): string
	{
		return $this->_from;
	}

	/**
	 * @param string $value who invitations come from, such as `Calendar <calendar@example.com>`.
	 */
	public function setFrom($value): void
	{
		$this->_from = TPropertyValue::ensureString($value);
	}
}
