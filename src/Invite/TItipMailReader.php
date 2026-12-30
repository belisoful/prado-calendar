<?php

/**
 * TItipMailReader class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

/**
 * TItipMailReader class.
 *
 * Finds the calendar in an email, as RFC 6047 puts it there: a `text/calendar` part, or a file.
 * Anybody can send the message, so it reads at most {@see MAX_SIZE} bytes, {@see MAX_PARTS}
 * parts and {@see MAX_DEPTH} levels.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
class TItipMailReader
{
	/** The largest message, in bytes. */
	public const MAX_SIZE = 5000000;

	/** The most parts. */
	public const MAX_PARTS = 50;

	/** The deepest level of parts in parts. */
	public const MAX_DEPTH = 5;

	/** The most bytes of the headers of the message, or of a part. */
	private const MAX_HEADER_SIZE = 100000;

	/** The headers that can name the mailbox a message was for. */
	private const RECIPIENT_HEADERS = ['to', 'cc', 'delivered-to', 'x-original-to', 'envelope-to', 'x-envelope-to', 'x-rcpt-to'];

	private int $_parts = 0;

	/** @var array<string, string> the first content of each type. */
	private array $_found = [];

	/**
	 * @param string $message the message with its headers, as it is in the mailbox.
	 * @return array{calendar: ?string, recipients: string} the text of the calendar, or null when there is none, and the headers with recipients.
	 */
	public function read(string $message): array
	{
		$this->_parts = 0;
		$this->_found = [];
		if (strlen($message) > self::MAX_SIZE) {
			return ['calendar' => null, 'recipients' => ''];
		}
		$message = ltrim(str_replace(["\r\n", "\r"], "\n", $message), "\n");
		[$headers, $body] = self::split($message);
		$this->readPart($headers, $body, 0);
		$recipients = array_merge(...array_map(fn (string $name) => $headers[$name] ?? [], self::RECIPIENT_HEADERS));
		return ['calendar' => $this->_found['text/calendar'] ?? $this->_found['application/ics'] ?? null, 'recipients' => implode("\n", $recipients)];
	}

	/**
	 * @param array<string, string[]> $headers the headers of the part.
	 * @param string $body its body.
	 * @param int $depth how many parts it is in.
	 */
	private function readPart(array $headers, string $body, int $depth): void
	{
		$header = $headers['content-type'][0] ?? 'text/plain';
		$type = strtolower(trim(explode(';', $header, 2)[0]));
		$boundary = self::getParameter($header, 'boundary');
		if (str_starts_with($type, 'multipart/')) {
			if ($boundary !== '' && $depth < self::MAX_DEPTH) {
				$this->readParts($body, "\n--" . $boundary, $depth + 1);
			}
			return;
		}
		if (!in_array($type, ['text/calendar', 'application/ics'], true) || isset($this->_found[$type])) {
			return;
		}
		$content = match (strtolower(trim($headers['content-transfer-encoding'][0] ?? ''))) {
			'base64' => (string) base64_decode($body),
			'quoted-printable' => quoted_printable_decode($body),
			default => $body,
		};
		$charset = strtoupper(self::getParameter($header, 'charset'));
		if ($charset !== '' && $charset !== 'UTF-8' && $charset !== 'US-ASCII' && !mb_check_encoding($content, 'UTF-8')) {
			try {
				$content = (string) mb_convert_encoding($content, 'UTF-8', $charset);
			} catch (\ValueError) {
				$content = mb_scrub($content, 'UTF-8'); // PHP does not know the character set.
			}
		}
		$this->_found[$type] = $content;
	}

	/**
	 * @param string $body the body of a multipart.
	 * @param string $delimiter a line break, two hyphens and the boundary.
	 * @param int $depth how many parts its parts are in.
	 */
	private function readParts(string $body, string $delimiter, int $depth): void
	{
		$body = "\n" . $body;
		$start = null;
		$position = 0;
		while (($position = strpos($body, $delimiter, $position)) !== false) {
			$lineEnd = strpos($body, "\n", $position + 1);
			$lineEnd = $lineEnd === false ? strlen($body) : $lineEnd;
			$rest = rtrim(substr($body, $position + strlen($delimiter), min(100, $lineEnd - $position - strlen($delimiter))));
			if ($rest !== '' && $rest !== '--') {
				$position = $lineEnd; // The boundary of another multipart begins with this one.
				continue;
			}
			if ($start !== null) {
				$this->readPart(...[...self::split(substr($body, $start, $position - $start)), $depth]);
			}
			if ($rest === '--' || ++$this->_parts > self::MAX_PARTS) {
				return;
			}
			$start = $lineEnd + 1;
			$position = $lineEnd;
		}
		if ($start !== null) {
			// The end is missing, such as when the message was cut.
			$this->readPart(...[...self::split((string) substr($body, $start)), $depth]);
		}
	}

	/**
	 * @param string $text a message or a part.
	 * @return array{0: array<string, string[]>, 1: string} its headers by their name in lower case, and its body.
	 */
	private static function split(string $text): array
	{
		if (str_starts_with($text, "\n")) {
			return [[], substr($text, 1)];
		}
		$end = strpos($text, "\n\n");
		$end = $end === false ? strlen($text) : $end;
		$headers = [];
		$lines = (string) preg_replace('/\n[ \t]+/', ' ', substr($text, 0, min($end, self::MAX_HEADER_SIZE)));
		foreach (explode("\n", $lines) as $line) {
			[$name, $value] = explode(':', $line, 2) + [1 => ''];
			$headers[strtolower(trim($name))][] = trim($value);
		}
		return [$headers, (string) substr($text, $end + 2)];
	}

	/**
	 * @param string $header the value of a header.
	 * @param string $name the name of a parameter.
	 * @return string its value, or empty.
	 */
	private static function getParameter(string $header, string $name): string
	{
		return preg_match('/;\s*' . $name . '\s*=\s*(?:"([^"]*)"|([^\s;"]+))/i', $header, $match) ? $match[1] . ($match[2] ?? '') : '';
	}
}
