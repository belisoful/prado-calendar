<?php

/**
 * TItipProcessor class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TCalendarModule;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TInvalidOperationException;

/**
 * TItipProcessor class.
 *
 * Takes the answers that mail programs send when somebody uses their buttons on an invitation.
 * {@see \Belisoful\Prado\Util\Calendar\Cron\TCalendarReplyTask} gives it the messages of a mailbox;
 * an application that gets mail in another way calls {@see process} itself.
 *
 * The sender of an email is easy to forge. So an answer is saved only when it came to the
 * address made for one attendee, {@see TInvitationManager::setReplyAddress}, and names that
 * attendee and event. For all others {@see TCalendarModule::onReplyHeld} is raised.
 *
 * An answer to an invitation that was replaced since, or older than the last one, does not
 * count. Requests and cancellations of others are ignored. Nothing here sends mail.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
class TItipProcessor
{
	/**
	 * @param TCalendarModule $module the module with the events.
	 */
	public function __construct(private readonly TCalendarModule $module)
	{
	}

	/**
	 * Takes the answers in an email.
	 * @param string $message the message with its headers.
	 * @throws TInvalidOperationException when a handler refuses the change.
	 * @return non-empty-list<TReplyOutcome> what became of each answer, or {@see TReplyOutcome::Ignored} when there is none.
	 */
	public function process(string $message): array
	{
		$mail = (new TItipMailReader())->read($message);
		try {
			$calendar = $mail['calendar'] === null ? null : (new TICalReader())->read($mail['calendar']);
		} catch (TInvalidDataValueException) {
			$calendar = null;
		}
		$replies = $calendar === null ? [] : TItipReply::fromCalendar($calendar);
		if ($calendar === null || $replies === []) {
			return [TReplyOutcome::Ignored];
		}
		$organizers = array_map(fn (TICalComponent $event) => (new TCalendarEvent($event))->getOrganizer() ?? '', array_slice($calendar->getComponents('VEVENT'), 0, TItipReply::MAX_REPLIES));
		$invitation = $this->module->getInvitations()->findByReplyAddress($mail['recipients'] . "\n" . implode("\n", array_unique($organizers)));
		$outcomes = [];
		foreach ($replies as $reply) {
			if ($invitation === null) {
				$outcomes[] = $this->hold($reply, TReplyHeldEventParameter::REASON_UNVERIFIED);
			} elseif ($reply->getUid() !== $invitation->getUid() || $reply->getEmail() !== $invitation->getEmail()) {
				$outcomes[] = $this->hold($reply, TReplyHeldEventParameter::REASON_MISMATCH, $invitation);
			} else {
				$outcome = $this->apply($invitation, $reply);
				$outcomes[] = $outcome === TReplyOutcome::Held ? $this->hold($reply, TReplyHeldEventParameter::REASON_OCCURRENCE, $invitation) : $outcome;
			}
		}
		return $outcomes;
	}

	/**
	 * Saves an answer the organizer has confirmed. It checks no permissions;
	 * {@see TCalendarModule::applyReply} does.
	 * @param int $calendarId the ID of the calendar.
	 * @param TItipReply $reply the answer.
	 * @throws TInvalidOperationException when the attendee was not invited, or a handler refuses the change.
	 * @return TReplyOutcome what became of it.
	 */
	public function confirm(int $calendarId, TItipReply $reply): TReplyOutcome
	{
		foreach ($this->module->getStore()->getInvitations($calendarId, $reply->getUid()) as $invitation) {
			if ($invitation->getEmail() === $reply->getEmail()) {
				return $this->apply($invitation, $reply);
			}
		}
		throw new TInvalidOperationException('calendar_invitation_unknown');
	}

	/**
	 * @param TItipReply $reply the answer.
	 * @param string $reason why it is not saved.
	 * @param ?TInvitation $invitation the invitation whose address it came to.
	 * @return TReplyOutcome always {@see TReplyOutcome::Held}.
	 */
	private function hold(TItipReply $reply, string $reason, ?TInvitation $invitation = null): TReplyOutcome
	{
		$this->module->onReplyHeld(new TReplyHeldEventParameter($reply, $reason, $invitation));
		return TReplyOutcome::Held;
	}

	/**
	 * @param TInvitation $invitation the invitation of the attendee.
	 * @param TItipReply $reply the answer.
	 * @return TReplyOutcome what became of it.
	 */
	private function apply(TInvitation $invitation, TItipReply $reply): TReplyOutcome
	{
		$store = $this->module->getStore();
		if ($store->getObjectByUid($invitation->getCalendarID(), $invitation->getUid()) === null) {
			return TReplyOutcome::Outdated;
		}
		$outcome = TReplyOutcome::Outdated;
		$object = $this->module->changeObject($invitation->getCalendarID(), $invitation->getUid(), function (TICalComponent $calendar, TCalendarObject $object) use ($store, $invitation, $reply, &$outcome): bool {
			$now = $this->module->getClock()->time();
			$current = $store->getInvitation((int) $invitation->getID());
			$stamp = min($reply->getStamp() ?? $now, $now);
			if ($current === null || !$this->isCurrent($calendar, $current, $reply, $stamp, $now)) {
				return false;
			}
			$only = $reply->getRecurrenceId() === null ? null : $this->findOccurrence($object, $calendar, $reply);
			if ($reply->getRecurrenceId() !== null && $only === null) {
				$outcome = TReplyOutcome::Held;
				return false;
			}
			$isInvited = false;
			$isNew = $only === null && $current->getReplied() === null;
			foreach ($only === null ? $calendar->getComponents('VEVENT') : [$only] as $component) {
				$status = (new TCalendarEvent($component))->getAttendeeStatus($invitation->getEmail());
				$isInvited = $isInvited || $status !== null;
				$isNew = $isNew || ($status !== null && $status !== $reply->getStatus());
			}
			if (!$isInvited) {
				return false;
			}
			// A number the event has not reached would make all later answers look old.
			$sequence = min($reply->getSequence() ?? $current->getReplySequence(), max($current->getSequence(), $current->getReplySequence()));
			$store->saveInvitation($current->withReply($now, $sequence, $stamp, $only === null));
			TItipBuilder::answer($calendar, $invitation->getEmail(), $reply->getStatus(), $only);
			$outcome = $isNew ? TReplyOutcome::Applied : TReplyOutcome::Unchanged;
			return $isNew;
		});
		if ($outcome === TReplyOutcome::Applied) {
			$this->module->onInvitationReplied(new TInvitationReplyEventParameter($object, $invitation->getEmail(), $reply->getStatus(), $reply));
		}
		return $outcome;
	}

	/**
	 * RFC 5546 section 2.1.5 orders answers by SEQUENCE, then by DTSTAMP.
	 * @param TICalComponent $calendar the VCALENDAR of the event.
	 * @param TInvitation $invitation the invitation as it is stored now.
	 * @param TItipReply $reply the answer.
	 * @param int $stamp when it was written.
	 * @param int $now the time.
	 * @return bool whether the answer is to what the event says now, and not older than the last one.
	 */
	private function isCurrent(TICalComponent $calendar, TInvitation $invitation, TItipReply $reply, int $stamp, int $now): bool
	{
		$sequence = $reply->getSequence();
		if ($sequence !== null && $sequence < $invitation->getSequence()) {
			return false;
		}
		if ([$sequence ?? $invitation->getReplySequence(), $stamp] < [$invitation->getReplySequence(), $invitation->getReplyStamp()]) {
			return false;
		}
		$builder = new TItipBuilder($calendar, $this->module->getInvitations()->getShowAttendees());
		if ($builder->getInvited($invitation->getEmail()) === []) {
			return false;
		}
		// The event was moved, and the attendee has not been told yet.
		return $builder->getSequence() <= $invitation->getSequence() || $builder->build($invitation, $now)['digest'] === $invitation->getDigest();
	}

	/**
	 * @param TCalendarObject $object the event.
	 * @param TICalComponent $calendar its VCALENDAR.
	 * @param TItipReply $reply an answer for a single occurrence.
	 * @return ?TICalComponent the VEVENT of the changed occurrence, or null when the occurrence has no change of its own.
	 */
	private function findOccurrence(TCalendarObject $object, TICalComponent $calendar, TItipReply $reply): ?TICalComponent
	{
		$start = $reply->getRecurrenceId();
		if ($start === null || $reply->getIsRange()) {
			return null;
		}
		$zone = $this->module->getStore()->getCalendar($object->getCalendarID())?->getTimeZone() ?: $this->module->getDefaultTimeZone();
		$zones = (new TCalendarTimeZoneResolver($zone))->withCalendar($calendar);
		$read = fn (TICalDateTime $value) => $value->getIsDate() ? $value->getDay() * 86400 : $value->getTimestamp($zones);
		foreach ($calendar->getComponents('VEVENT') as $component) {
			try {
				$id = $component->getProperty('RECURRENCE-ID')?->getDateTime();
				if ($id !== null && $read($start->withFormOf($id, $zones)) === $read($id)) {
					return $component;
				}
			} catch (TException) {
				continue;
			}
		}
		return null;
	}
}
