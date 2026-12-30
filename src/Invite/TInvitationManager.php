<?php

/**
 * TInvitationManager class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TCalendarModule;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TConfigurationException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TInvalidOperationException;
use Prado\Prado;
use Prado\TComponent;
use Prado\TPropertyValue;

/**
 * TInvitationManager class.
 *
 * Tells the attendees of stored events what they need to know, and takes their answers. It is
 * the `<invitations>` element of a {@see TCalendarModule}:
 * ```xml
 * <module id="belisoful/prado-calendar" StoreID="calendarstore">
 *     <invitations Organizer="calendar@example.com" ReplyUrl="https://www.example.com/index.php?invitation=reply">
 *         <transport class="Belisoful\Prado\Util\Calendar\Invite\TEmailInvitationTransport" EmailModuleID="email" />
 *     </invitations>
 * </module>
 * ```
 * It checks no permissions; {@see TCalendarModule::sendInvitations} and
 * {@see TCalendarModule::cancelInvitations} do.
 *
 * ## Sending
 * The store remembers what each attendee was told. So sending may be repeated at any time: only
 * those get a message for whom something changed, or whose last message failed. While one
 * process sends to an attendee, others leave that attendee out.
 *
 * ## Reply links
 * Each attendee has a secret link, which stays the same as long as the event exists. It is made
 * from the validation key of the {@see \Prado\Security\TSecurityManager}, so links end when that
 * key changes, and the database does not have them.
 *
 * ## Answers by mail
 * The buttons of mail programs send the answer to the organizer. With a {@see setReplyAddress ReplyAddress}
 * each attendee is given an address of their own as that of the organizer. An answer that arrives
 * there was made from their invitation, so it can be trusted without looking at who sent it.
 * {@see \Belisoful\Prado\Util\Calendar\Cron\TCalendarReplyTask} reads the mailbox.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.4.0
 */
class TInvitationManager extends TComponent
{
	/** The answers an attendee can give. */
	public const ANSWERS = ['ACCEPTED', 'TENTATIVE', 'DECLINED'];

	/** The seconds a process has to send the messages of one call, before another may send them too. */
	private const CLAIM_TIME = 900;

	private ?IInvitationTransport $_transport = null;

	private string $_organizer = '';

	private string $_replyUrl = '';

	private string $_replyAddress = '';

	private int $_maxAttendees = 200;

	private bool $_showAttendees = true;

	/**
	 * @param TCalendarModule $_module the module with the events.
	 */
	public function __construct(private readonly TCalendarModule $_module)
	{
		parent::__construct();
	}

	/**
	 * @throws TConfigurationException when there is none.
	 * @return IInvitationTransport what sends the messages.
	 */
	public function getTransport(): IInvitationTransport
	{
		return $this->_transport ?? throw new TConfigurationException('calendar_invitation_transport_required');
	}

	/**
	 * @param IInvitationTransport $value what sends the messages.
	 */
	public function setTransport(IInvitationTransport $value): void
	{
		$this->_transport = $value;
	}

	/**
	 * @return string the address an organizer must have when the application names none.
	 */
	public function getOrganizer(): string
	{
		return $this->_organizer;
	}

	/**
	 * @param string $value the address an organizer must have when the application names none.
	 */
	public function setOrganizer($value): void
	{
		$this->_organizer = TPropertyValue::ensureString($value);
	}

	/**
	 * @return string the address of the page to answer on; empty for no reply links.
	 */
	public function getReplyUrl(): string
	{
		return $this->_replyUrl;
	}

	/**
	 * Sets the page of a {@see TInvitationReplyService}, or one of the application. The secret is
	 * added as the parameter `token`. The address is not taken from the request, as a visitor can
	 * choose the host in it.
	 * @param string $value the whole address, such as `https://www.example.com/index.php?invitation=reply`.
	 * @throws TConfigurationException when it is not an address with http or https, or has a fragment.
	 */
	public function setReplyUrl($value): void
	{
		$value = TPropertyValue::ensureString($value);
		if ($value !== '' && !preg_match('~^https?://[^\s/?#"<>]+[^\s#"<>]*$~Di', $value)) {
			throw new TConfigurationException('calendar_invitation_replyurl_invalid', $value);
		}
		$this->_replyUrl = $value;
	}

	/**
	 * @return string the address for answers by mail with a `*` for the secret, or empty.
	 * @since 0.5.0
	 */
	public function getReplyAddress(): string
	{
		return $this->_replyAddress;
	}

	/**
	 * Sets where mail programs send answers. All addresses this can make must arrive in one mailbox.
	 * @param string $value an address with one `*` before the `@`, such as `calendar+*@example.com`; empty to have answers sent to the organizer.
	 * @throws TConfigurationException when it is not such an address, or is too long with a secret.
	 * @since 0.5.0
	 */
	public function setReplyAddress($value): void
	{
		$value = TPropertyValue::ensureString($value);
		// A secret has up to 37 characters, and a mailbox name up to 64.
		if ($value !== '' && !preg_match('/^(?=[^@]{1,28}@)[a-z0-9._+=-]*\*[a-z0-9._+=-]*@[a-z0-9.-]{1,190}$/Di', $value)) {
			throw new TConfigurationException('calendar_invitation_replyaddress_invalid', $value);
		}
		$this->_replyAddress = $value;
	}

	/**
	 * @return int the attendees an event may have to be sent. Default 200.
	 */
	public function getMaxAttendees(): int
	{
		return $this->_maxAttendees;
	}

	/**
	 * @param int|string $value the attendees an event may have to be sent.
	 * @throws TConfigurationException when it is less than 1.
	 */
	public function setMaxAttendees($value): void
	{
		$value = TPropertyValue::ensureInteger($value);
		if ($value < 1) {
			throw new TConfigurationException('calendar_invitation_maxattendees_invalid', $value);
		}
		$this->_maxAttendees = $value;
	}

	/**
	 * @return bool whether attendees see the addresses and answers of the others. Default true.
	 */
	public function getShowAttendees(): bool
	{
		return $this->_showAttendees;
	}

	/**
	 * @param bool|string $value whether attendees see the addresses and answers of the others.
	 */
	public function setShowAttendees($value): void
	{
		$this->_showAttendees = TPropertyValue::ensureBoolean($value);
	}

	/**
	 * Sends what the attendees of an event do not know yet.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of the event.
	 * @param ?string $organizer the address the organizer of the event must have, or null for {@see getOrganizer}.
	 * @throws TInvalidOperationException when there is no such event, it has another organizer, or too many attendees. Nothing is sent then.
	 * @return TInvitationResult who got a message.
	 */
	public function send(int $calendarId, string $uid, ?string $organizer = null): TInvitationResult
	{
		$transport = $this->getTransport();
		$store = $this->_module->getStore();
		$now = $this->_module->getClock()->time();
		[$object, $builder, $claims] = $store->transact($calendarId, function () use ($store, $calendarId, $uid, $organizer, $now): array {
			$object = $this->requireObject($calendarId, $uid, $organizer);
			$builder = new TItipBuilder($object->getCalendar(), $this->_showAttendees);
			$rows = [];
			foreach ($store->getInvitations($calendarId, $uid) as $row) {
				$rows[$row->getEmail()] = $row;
			}
			$emails = array_values(array_unique([...array_map(strval(...), array_keys($rows)), ...$builder->getAttendees()]));
			if (count($builder->getAttendees()) > $this->_maxAttendees) {
				throw new TInvalidOperationException('calendar_invitation_attendees_limit', $this->_maxAttendees);
			}
			$claims = [];
			foreach ($emails as $email) {
				$row = $rows[$email] ?? TInvitation::create($calendarId, $uid, $email);
				// The limit is that of an address; anything else is not one mail can go to.
				if ($row->getClaimed() > $now || strlen($email) > 254 || !preg_match('/^[^@\s:]+@[^@\s:]+$/D', $email)) {
					continue;
				}
				$plan = $builder->build($row, $now);
				if ($plan['cancel'] !== [] || $plan['request'] !== []) {
					$claims[] = $store->saveInvitation($row->withClaim($now + self::CLAIM_TIME));
				}
			}
			return [$object, $builder, $claims];
		});
		$invited = $cancelled = $failed = [];
		foreach ($claims as $row) {
			// Made again one by one, as all messages about a large event do not fit in memory.
			$plan = $builder->build($row, $now);
			$isSent = $this->deliver($transport, $object, $row, $plan);
			$store->transact($calendarId, function () use ($store, $row, $plan, $isSent, $now): void {
				// The attendee may have answered meanwhile, or the event may be gone.
				$current = $store->getInvitation((int) $row->getID());
				if ($current !== null) {
					$store->saveInvitation($isSent
						? $current->withMessage($plan['sequence'], $plan['digest'], $plan['parts'], $now, $plan['reset'] && $current->getReplied() === $row->getReplied() ? null : $current->getReplied())
						: $current->withClaim(0));
				}
			});
			if (!$isSent) {
				$failed[] = $row->getEmail();
			} elseif ($plan['request'] !== []) {
				$invited[] = $row->getEmail();
			} else {
				$cancelled[] = $row->getEmail();
			}
		}
		return new TInvitationResult($invited, $cancelled, $failed);
	}

	/**
	 * Cancels an event and tells the attendees. The event stays in the calendar as cancelled.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of the event.
	 * @param ?string $organizer the address the organizer of the event must have, or null for {@see getOrganizer}.
	 * @throws TInvalidOperationException when there is no such event, or it has another organizer.
	 * @return TInvitationResult who got a message.
	 */
	public function cancel(int $calendarId, string $uid, ?string $organizer = null): TInvitationResult
	{
		$this->getTransport();
		$this->requireObject($calendarId, $uid, $organizer);
		$this->_module->changeObject($calendarId, $uid, function (TICalComponent $calendar): bool {
			$sequence = (new TItipBuilder($calendar))->getSequence() + 1;
			$isChanged = false;
			foreach ($calendar->getComponents('VEVENT') as $component) {
				$event = new TCalendarEvent($component);
				$isChanged = $isChanged || $event->getStatus() !== TCalendarEvent::STATUS_CANCELLED;
				$event->setStatus(TCalendarEvent::STATUS_CANCELLED);
				$event->setSequence($sequence);
			}
			return $isChanged;
		});
		return $this->send($calendarId, $uid, $organizer);
	}

	/**
	 * Finds the event of a reply link.
	 * @param string $token the secret of the link.
	 * @return ?TInvitationDetails the event as the attendee may see it, or null when there is no such link.
	 * @phpstan-impure
	 */
	public function getDetails(#[\SensitiveParameter] string $token): ?TInvitationDetails
	{
		$row = $this->findInvitation($token);
		$object = $row === null ? null : $this->_module->getStore()->getObjectByUid($row->getCalendarID(), $row->getUid());
		return $row === null || $object === null ? null : $this->createDetails($object, $row);
	}

	/**
	 * Saves the answer of the attendee of a reply link. The link is the permission.
	 * @param string $token the secret of the link.
	 * @param string $status ACCEPTED, TENTATIVE or DECLINED.
	 * @param ?int $sequence the revision the attendee saw, from {@see TInvitationDetails::getSequence}, or null when that does not matter.
	 * @throws TInvalidDataValueException when it is another status.
	 * @throws TInvalidOperationException when there is no such link, the attendee is no longer invited, the event changed since, or a handler refuses the change.
	 * @return TInvitationDetails the event with the answer.
	 */
	public function reply(#[\SensitiveParameter] string $token, string $status, ?int $sequence = null): TInvitationDetails
	{
		if (!in_array($status, self::ANSWERS, true)) {
			throw new TInvalidDataValueException('calendar_invitation_answer_invalid', implode(', ', self::ANSWERS));
		}
		$row = $this->findInvitation($token) ?? throw new TInvalidOperationException('calendar_invitation_unknown');
		$store = $this->_module->getStore();
		$isNew = false;
		$object = $this->_module->changeObject($row->getCalendarID(), $row->getUid(), function (TICalComponent $calendar, TCalendarObject $object) use ($store, $row, $status, $sequence, &$isNew): bool {
			$details = $this->createDetails($object, $row);
			if ($details->getIsCancelled()) {
				throw new TInvalidOperationException('calendar_invitation_cancelled');
			}
			if ($sequence !== null && $sequence !== $details->getSequence()) {
				throw new TInvalidOperationException('calendar_invitation_changed');
			}
			$current = $store->getInvitation((int) $row->getID()) ?? $row;
			$isNew = $current->getReplied() === null || $details->getStatus() !== $status;
			$store->saveInvitation($current->withReply($this->_module->getClock()->time()));
			TItipBuilder::answer($calendar, $row->getEmail(), $status);
			return $isNew;
		});
		if ($isNew) {
			$this->_module->onInvitationReplied(new TInvitationReplyEventParameter($object, $row->getEmail(), $status));
		}
		return $this->createDetails($object, $row);
	}

	/**
	 * @param TInvitation $invitation a stored invitation.
	 * @return string the secret of its link.
	 */
	public function createToken(TInvitation $invitation): string
	{
		$hash = hash_hmac('sha256', 'prado-calendar/invitation/' . $invitation->getID() . '/' . $invitation->getSalt(), $this->getSecretKey(), true);
		return $invitation->getID() . '-' . rtrim(strtr(base64_encode($hash), '+/', '-_'), '=');
	}

	/**
	 * @param TInvitation $invitation a stored invitation.
	 * @return string the address its attendee answers to by mail, or empty when there is no {@see getReplyAddress}.
	 * @since 0.5.0
	 */
	public function createReplyAddress(TInvitation $invitation): string
	{
		if ($this->_replyAddress === '') {
			return '';
		}
		// Not the secret of the link, as others see this one when they get a copy of the invitation.
		$hash = hash_hmac('sha256', 'prado-calendar/reply-address/' . $invitation->getID() . '/' . $invitation->getSalt(), $this->getSecretKey(), true);
		$secret = '';
		for ($i = 0; $i < 26; $i++) {
			$secret .= 'abcdefghijklmnopqrstuvwxyz234567'[ord($hash[$i]) & 31]; // Case may be lost on the way.
		}
		return str_replace('*', $invitation->getID() . '-' . $secret, $this->_replyAddress);
	}

	/**
	 * @param string $text the text of address headers.
	 * @return ?TInvitation the invitation with a reply address in the text, or null when there is none.
	 * @since 0.5.0
	 */
	public function findByReplyAddress(string $text): ?TInvitation
	{
		if ($this->_replyAddress === '') {
			return null;
		}
		$pattern = str_replace('\*', '(?<id>[1-9]\d{0,9})-[a-z2-7]{26}', preg_quote($this->_replyAddress, '/'));
		preg_match_all("/(?<![a-z0-9._+=-]){$pattern}(?![a-z0-9-])/i", substr($text, 0, 100000), $matches, PREG_SET_ORDER);
		foreach (array_slice($matches, 0, 10) as $match) {
			$row = (int) $match['id'] > 2147483647 ? null : $this->_module->getStore()->getInvitation((int) $match['id']);
			if ($row !== null && hash_equals(strtolower($this->createReplyAddress($row)), strtolower($match[0]))) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * @return string the key the links are made with.
	 */
	protected function getSecretKey(): string
	{
		return $this->_module->getApplication()->getSecurityManager()->getValidationKey();
	}

	/**
	 * @param string $token the secret of a link.
	 * @return ?TInvitation its invitation, or null when the secret is wrong.
	 */
	private function findInvitation(#[\SensitiveParameter] string $token): ?TInvitation
	{
		if (!preg_match('/^([1-9]\d{0,9})-[A-Za-z0-9_-]{43}$/D', $token, $match) || (int) $match[1] > 2147483647) {
			return null;
		}
		$row = $this->_module->getStore()->getInvitation((int) $match[1]);
		return $row !== null && hash_equals($this->createToken($row), $token) ? $row : null;
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of the event.
	 * @param ?string $organizer the address its organizer must have.
	 * @throws TInvalidOperationException when there is no such event, or it has another organizer.
	 * @return TCalendarObject the event.
	 */
	private function requireObject(int $calendarId, string $uid, ?string $organizer): TCalendarObject
	{
		$object = $this->_module->getStore()->getObjectByUid($calendarId, $uid);
		if ($object === null || $object->getComponentName() !== 'VEVENT') {
			throw new TInvalidOperationException('calendar_invitation_event_unknown', mb_strimwidth(mb_scrub($uid, 'UTF-8'), 0, 80, '…', 'UTF-8'));
		}
		$organizer ??= $this->_organizer;
		foreach ($object->getCalendar()->getComponents('VEVENT') as $component) {
			// An imported event of somebody else must not be sent in their name.
			$actual = (new TCalendarEvent($component))->getOrganizer() ?? '';
			if ($organizer === '' || mb_strtolower($actual, 'UTF-8') !== mb_strtolower($organizer, 'UTF-8')) {
				throw new TInvalidOperationException('calendar_invitation_organizer_mismatch', $organizer, mb_strimwidth($actual, 0, 80, '…', 'UTF-8'));
			}
		}
		return $object;
	}

	/**
	 * @param TCalendarObject $object the event.
	 * @return TCalendarTimeZoneResolver the zones of the event.
	 */
	private function createZones(TCalendarObject $object): TCalendarTimeZoneResolver
	{
		$zone = $this->_module->getStore()->getCalendar($object->getCalendarID())?->getTimeZone() ?: $this->_module->getDefaultTimeZone();
		return (new TCalendarTimeZoneResolver($zone))->withCalendar($object->getCalendar());
	}

	/**
	 * @param TCalendarObject $object the event.
	 * @param TInvitation $row the invitation.
	 * @return TInvitationDetails the event as the attendee may see it.
	 */
	private function createDetails(TCalendarObject $object, TInvitation $row): TInvitationDetails
	{
		$builder = new TItipBuilder($object->getCalendar());
		$component = array_values($builder->getInvited($row->getEmail()))[0] ?? null;
		if ($component === null) {
			// One who is not invited learns nothing about the event.
			return new TInvitationDetails(new TICalComponent('VEVENT'), $row->getEmail(), true);
		}
		$component->setProperty(new TICalProperty('SEQUENCE', (string) $builder->getSequence()));
		return new TInvitationDetails($component, $row->getEmail(), false, $this->createZones($object));
	}

	/**
	 * @param TCalendarObject $object the event.
	 * @param TInvitation $row the invitation.
	 * @param array{cancel: TICalComponent[], request: TICalComponent[], ...} $plan what {@see TItipBuilder::build} made.
	 * @throws TInvalidDataValueException when the event uses a time zone nobody knows.
	 * @return \Generator<int, TItipMessage> the messages in the order to send them.
	 */
	private function createMessages(TCalendarObject $object, TInvitation $row, array $plan): \Generator
	{
		foreach ([TItipMessage::METHOD_CANCEL => $plan['cancel'], TItipMessage::METHOD_REQUEST => $plan['request']] as $method => $components) {
			if ($components === []) {
				continue;
			}
			$builder = $this->_module->createBuilder();
			foreach ($object->getCalendar()->getComponents('VTIMEZONE') as $zone) {
				if (TCalendarTimeZoneResolver::findName($zone->getText('TZID') ?? '') === null) {
					$builder->addComponent($zone);
				}
			}
			$details = new TInvitationDetails(clone $components[0], $row->getEmail(), $method !== TItipMessage::METHOD_REQUEST, $this->createZones($object));
			$organizer = (new TCalendarEvent($components[0]))->getOrganizer() ?? '';
			$address = $this->createReplyAddress($row);
			foreach ($components as $component) {
				$property = $component->getProperty('ORGANIZER');
				if ($address !== '' && $property !== null) {
					$property = $property->withRawValue('mailto:' . $address);
					$component->setProperty($property->getParameter('CN') === null ? $property->withParameter('CN', $organizer) : $property);
				}
				$builder->addComponent($component);
			}
			$calendar = $builder->build()->addProperty(new TICalProperty('METHOD', $method));
			$isRequest = $method === TItipMessage::METHOD_REQUEST;
			$url = $isRequest && $this->_replyUrl !== '' ? $this->_replyUrl . (str_contains($this->_replyUrl, '?') ? '&' : '?') . 'token=' . $this->createToken($row) : '';
			yield new TItipMessage($method, $row->getEmail(), $calendar, $details, $row->getParts() !== [], $url, $organizer);
		}
	}

	/**
	 * @param IInvitationTransport $transport what sends the messages.
	 * @param TCalendarObject $object the event.
	 * @param TInvitation $row the invitation.
	 * @param array{cancel: TICalComponent[], request: TICalComponent[], ...} $plan what {@see TItipBuilder::build} made.
	 * @return bool whether all messages to the attendee were sent.
	 */
	private function deliver(IInvitationTransport $transport, TCalendarObject $object, TInvitation $row, array $plan): bool
	{
		try {
			foreach ($this->createMessages($object, $row, $plan) as $message) {
				if (!$transport->send($message)) {
					return false;
				}
			}
			return true;
		} catch (\Exception $e) {
			Prado::error('An invitation could not be sent: ' . $e->getMessage(), self::class);
			return false;
		}
	}
}
