<?php

/**
 * TCalendarFeedToken class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Prado\Exceptions\TInvalidDataValueException;

/**
 * TCalendarFeedToken class.
 *
 * A secret link to the feed of one calendar. Whoever has the link can read the calendar, until
 * it is revoked. Only a hash of the secret is stored, so {@see getSecret} works just once: on the
 * object {@see TCalendarModule::createFeedToken} returns.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
class TCalendarFeedToken
{
	/** The link shows the events. */
	public const DETAIL_FULL = 'full';

	/** The link shows only when there are events. */
	public const DETAIL_BUSY = 'busy';

	/**
	 * This is for a store. Everything else uses {@see create}.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $hash the hash of the secret.
	 * @param string $detail `full` or `busy`.
	 * @param string $label what the owner calls the link.
	 * @param int $created when it was made.
	 * @param ?int $lastUsed when it was last used, or null.
	 * @param ?int $revoked when it was revoked, or null.
	 * @param ?int $id the ID, or null when it is not stored.
	 * @param ?string $secret the secret, when it is known.
	 */
	public function __construct(
		private readonly int $calendarId,
		private readonly string $hash,
		private readonly string $detail,
		private readonly string $label = '',
		private readonly int $created = 0,
		private readonly ?int $lastUsed = null,
		private readonly ?int $revoked = null,
		private readonly ?int $id = null,
		#[\SensitiveParameter]
		private readonly ?string $secret = null
	) {
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $detail {@see DETAIL_FULL} or {@see DETAIL_BUSY}.
	 * @param string $label what the owner calls the link, such as `Phone`.
	 * @param int $now the time.
	 * @throws TInvalidDataValueException when the detail is neither, or the label is not text of at most 190 characters.
	 * @return self a link with a new secret.
	 */
	public static function create(int $calendarId, string $detail, string $label, int $now): self
	{
		if ($detail !== self::DETAIL_FULL && $detail !== self::DETAIL_BUSY) {
			throw new TInvalidDataValueException('calendar_token_detail_invalid', $detail);
		}
		if (!mb_check_encoding($label, 'UTF-8') || str_contains($label, "\0") || mb_strlen($label, 'UTF-8') > 190) {
			throw new TInvalidDataValueException('calendar_token_label_invalid');
		}
		$secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		return new self($calendarId, self::hash($secret), $detail, $label, $now, null, null, null, $secret);
	}

	/**
	 * @param string $secret a secret.
	 * @return string its hash. The secret is random and long, so a fast hash is enough.
	 */
	public static function hash(#[\SensitiveParameter] string $secret): string
	{
		return hash('sha256', $secret);
	}

	/**
	 * @return ?int the ID, or null when it is not stored.
	 */
	public function getID(): ?int
	{
		return $this->id;
	}

	/**
	 * @return int the ID of the calendar.
	 */
	public function getCalendarID(): int
	{
		return $this->calendarId;
	}

	/**
	 * @return string the hash of the secret.
	 */
	public function getHash(): string
	{
		return $this->hash;
	}

	/**
	 * @return ?string the secret for the address, or null for a link that was read from a store.
	 */
	public function getSecret(): ?string
	{
		return $this->secret;
	}

	/**
	 * @return string {@see DETAIL_FULL} or {@see DETAIL_BUSY}.
	 */
	public function getDetail(): string
	{
		return $this->detail;
	}

	/**
	 * @return string what the owner calls the link.
	 */
	public function getLabel(): string
	{
		return $this->label;
	}

	/**
	 * @return int when it was made.
	 */
	public function getCreated(): int
	{
		return $this->created;
	}

	/**
	 * @return ?int about when it was last used, to the hour, or null.
	 */
	public function getLastUsed(): ?int
	{
		return $this->lastUsed;
	}

	/**
	 * @return ?int when it was revoked, or null while it works.
	 */
	public function getRevoked(): ?int
	{
		return $this->revoked;
	}

	/**
	 * @param ?int $id the ID.
	 * @param ?int $lastUsed when it was last used.
	 * @param ?int $revoked when it was revoked.
	 * @param bool $keepSecret whether the copy has the secret too.
	 * @return self a copy with these values.
	 */
	public function with(?int $id, ?int $lastUsed, ?int $revoked, bool $keepSecret = false): self
	{
		return new self($this->calendarId, $this->hash, $this->detail, $this->label, $this->created, $lastUsed, $revoked, $id, $keepSecret ? $this->secret : null);
	}
}
