<?php

/**
 * TInvitationReplyService class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\TCalendarModule;
use Prado\Exceptions\TConfigurationException;
use Prado\Exceptions\THttpException;
use Prado\Exceptions\TInvalidOperationException;
use Prado\Prado;
use Prado\TPropertyValue;
use Prado\TService;

/**
 * TInvitationReplyService class.
 *
 * The page a reply link opens. It shows the event, and buttons to accept or decline.
 * ```xml
 * <service id="invitation" class="Belisoful\Prado\Util\Calendar\Invite\TInvitationReplyService" />
 * ```
 * Its address, here `https://www.example.com/index.php?invitation=reply`, is the
 * {@see TInvitationManager::setReplyUrl ReplyUrl}. The page needs no sign-in: whoever has the
 * link can answer. Opening it changes nothing, because programs that check mail open links too;
 * only a button does.
 *
 * Override {@see renderPage} for another look. A page of the application can do the same with
 * {@see TInvitationManager::getDetails} and {@see TInvitationManager::reply}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.4.0
 */
class TInvitationReplyService extends TService
{
	private string $_calendarModuleId = '';

	/**
	 * Shows the page, and saves an answer that was posted.
	 * @throws THttpException with status 404 when there is no such link.
	 * @return void
	 */
	public function run()
	{
		$request = $this->getRequest();
		$response = $this->getResponse();
		$response->appendHeader('Cache-Control: no-store');
		// The address is a secret, so no other site may learn it.
		$response->appendHeader('Referrer-Policy: no-referrer');
		$response->appendHeader('X-Robots-Tag: noindex');
		$response->appendHeader("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
		$token = $request->itemAt('token');
		$manager = $this->getCalendarModule()->getInvitations();
		$details = is_string($token) ? $manager->getDetails($token) : null;
		if (!is_string($token) || $details === null) {
			throw new THttpException(404, 'calendar_invitation_unknown');
		}
		$message = '';
		$answer = $request->itemAt('answer');
		$sequence = $request->itemAt('sequence');
		if ($request->getRequestType() === 'POST' && in_array($answer, TInvitationManager::ANSWERS, true) && is_string($sequence) && ctype_digit($sequence)) {
			try {
				$details = $manager->reply($token, $answer, (int) $sequence);
				$message = Prado::localize('Your answer is saved.');
			} catch (TInvalidOperationException $e) {
				$details = $manager->getDetails($token) ?? new TInvitationDetails(new TICalComponent('VEVENT'), $details->getEmail(), true);
				$message = $e->getErrorCode() === 'calendar_invitation_changed'
					? Prado::localize('The event has changed. Please look at it and answer again.')
					: Prado::localize('Your answer could not be saved.');
				$response->setStatusCode(409);
			}
		}
		$response->setContentType('text/html');
		$response->setCharset('UTF-8');
		$response->write($this->renderPage($details, $message));
	}

	/**
	 * @param TInvitationDetails $details the event.
	 * @param string $message what happened to the answer, or empty.
	 * @return string the page as HTML.
	 */
	protected function renderPage(TInvitationDetails $details, string $message): string
	{
		$encode = fn (string $text) => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$culture = $this->getApplication()->getGlobalization(false)?->getCulture() ?: 'en';
		$title = $details->getIsCancelled() ? Prado::localize('Invitation') : $details->getTitle();
		$body = '<h1>' . $encode($title) . '</h1>';
		if ($message !== '') {
			$body .= '<p role="status"><strong>' . $encode($message) . '</strong></p>';
		}
		if ($details->getIsCancelled()) {
			$body .= '<p>' . $encode(Prado::localize('This event does not take place, or you are no longer invited.')) . '</p>';
		} else {
			$rows = [
				Prado::localize('When') => $details->getWhen($culture) . ($details->getIsRecurring() ? "\n" . Prado::localize('This event repeats.') : ''),
				Prado::localize('Where') => $details->getLocation(),
				Prado::localize('Organizer') => $details->getOrganizer(),
				Prado::localize('Invited') => $details->getEmail(),
				Prado::localize('Description') => $details->getDescription(),
			];
			$body .= '<dl>';
			foreach ($rows as $label => $value) {
				$body .= trim($value) === '' ? '' : '<dt>' . $encode((string) $label) . '</dt><dd>' . $encode($value) . '</dd>';
			}
			$body .= '</dl><form method="post"><input type="hidden" name="sequence" value="' . $details->getSequence() . '">';
			$labels = ['ACCEPTED' => Prado::localize('Accept'), 'TENTATIVE' => Prado::localize('Maybe'), 'DECLINED' => Prado::localize('Decline')];
			foreach ($labels as $answer => $label) {
				$isCurrent = $details->getStatus() === $answer;
				$body .= "<button name=\"answer\" value=\"{$answer}\" aria-pressed=\"" . ($isCurrent ? 'true' : 'false') . '">' . ($isCurrent ? '✓ ' : '') . $encode($label) . '</button> ';
			}
			$body .= '</form>';
		}
		return '<!DOCTYPE html><html lang="' . $encode(str_replace('_', '-', $culture)) . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $encode($title) . '</title><style>'
			. ':root{color-scheme:light dark}body{font:1rem/1.5 system-ui,sans-serif;max-width:36rem;margin:2rem auto;padding:0 1rem;overflow-wrap:anywhere}'
			. 'dt{font-weight:600}dd{margin:0 0 .75rem;white-space:pre-line}button{font:inherit;padding:.5rem 1rem;margin:.25rem 0}button[aria-pressed=true]{font-weight:700}'
			. '</style></head><body><main>' . $body . '</main></body></html>';
	}

	/**
	 * @throws TConfigurationException when there is no calendar module.
	 * @return TCalendarModule the module with the events.
	 */
	protected function getCalendarModule(): TCalendarModule
	{
		$application = $this->getApplication();
		$modules = $this->_calendarModuleId === ''
			? $application->getModulesByType(TCalendarModule::class)
			: [$application->getModule($this->_calendarModuleId)];
		foreach ($modules as $module) {
			if ($module instanceof TCalendarModule) {
				return $module;
			}
		}
		throw new TConfigurationException('calendar_invitation_module_required', $this->_calendarModuleId);
	}

	/**
	 * @return string the ID of the calendar module; empty for the only one.
	 */
	public function getCalendarModuleID(): string
	{
		return $this->_calendarModuleId;
	}

	/**
	 * @param string $value the ID of the calendar module.
	 */
	public function setCalendarModuleID($value): void
	{
		$this->_calendarModuleId = TPropertyValue::ensureString($value);
	}
}
