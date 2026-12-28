<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\ICalendarSource;
use Belisoful\Prado\Util\Calendar\TCalendarFeed;
use Prado\Exceptions\TException;
use Prado\Exceptions\THttpException;
use Prado\Web\THttpRequest;
use Prado\Web\THttpResponse;

class FeedTestSource implements ICalendarSource
{
	public function __construct(public ?string $text = null)
	{
	}

	public function getCalendarData(THttpRequest $request): ?TICalComponent
	{
		return $this->text === null ? null : (new TICalReader())->read($this->text);
	}
}

/** The feed with the request, the response and the application of a test. */
class FeedTestFeed extends TCalendarFeed
{
	public array $requestHeaders = [];
	public array $headers = [];
	public int $status = 200;

	public function getRequest()
	{
		return new class ($this) extends THttpRequest {
			public function __construct(private FeedTestFeed $feed)
			{
			}

			public function getHeaders($case = null)
			{
				return array_change_key_case($this->feed->requestHeaders, $case ?? CASE_LOWER);
			}

			public function getServiceParameter()
			{
				return 'events';
			}
		};
	}

	public function getResponse()
	{
		return new class ($this) extends THttpResponse {
			public function __construct(private FeedTestFeed $feed)
			{
			}

			public function appendHeader($header, bool $replace = true, int $response_code = 0): void
			{
				$this->feed->headers[] = $header;
			}

			public function setStatusCode($status, $reason = null)
			{
				$this->feed->status = $status;
			}
		};
	}

	protected function getProductID(): string
	{
		return 'module-id';
	}
}

class TCalendarFeedTest extends PHPUnit\Framework\TestCase
{
	private const TEXT = <<<'ICS'
		BEGIN:VCALENDAR
		BEGIN:VEVENT
		UID:public
		DTSTAMP:20270101T000000Z
		DTSTART;TZID=Europe/Berlin:20270111T090000
		SUMMARY:Open day
		ORGANIZER:mailto:organizer@example.com
		ATTENDEE:mailto:guest@example.com
		BEGIN:VALARM
		ACTION:EMAIL
		ATTENDEE:mailto:alarm@example.com
		END:VALARM
		BEGIN:VALARM
		ACTION:DISPLAY
		END:VALARM
		END:VEVENT
		BEGIN:VEVENT
		UID:secret
		DTSTAMP:20270101T000000Z
		DTSTART:20270112T090000Z
		RRULE:FREQ=WEEKLY
		SUMMARY:Surgery master
		LOCATION:Clinic
		X-NOTE:Surgery
		END:VEVENT
		BEGIN:VEVENT
		UID:secret
		CLASS:private
		RECURRENCE-ID:20270119T090000Z
		DTSTART:20270119T100000Z
		SUMMARY:Surgery override
		BEGIN:VALARM
		DESCRIPTION:Surgery alarm
		END:VALARM
		END:VEVENT
		BEGIN:VTODO
		UID:todo
		CLASS:X-UNKNOWN
		SUMMARY:Surgery task
		END:VTODO
		END:VCALENDAR
		ICS;

	private function feed(?string $text = self::TEXT, array $properties = []): FeedTestFeed
	{
		$feed = new FeedTestFeed();
		$feed->setSource(new FeedTestSource($text));
		$feed->setSubProperties($properties);
		$feed->init(null);
		return $feed;
	}

	public function testPublishesWithWhatTheCalendarLacks()
	{
		$feed = $this->feed(properties: ['Name' => 'Events', 'RefreshInterval' => 'PT12H']);
		$content = $feed->getFeedContent();
		$reader = new TICalReader();
		$reader->setStrict(true);
		$calendar = $reader->read($content);
		$this->assertSame('text/calendar', $feed->getContentType());
		$this->assertSame(['2.0', 'module-id', 'Events', 'Events', 'PT12H', 'PT12H'], array_map($calendar->getText(...), ['VERSION', 'PRODID', 'NAME', 'X-WR-CALNAME', 'REFRESH-INTERVAL', 'X-PUBLISHED-TTL']));
		$this->assertSame('DURATION', $calendar->getProperty('REFRESH-INTERVAL')->getParameter('VALUE'));
		$this->assertSame('VTIMEZONE', $calendar->getComponents()[0]->getName());
		$this->assertContains('Cache-Control: private, no-cache', $feed->headers);
	}

	public function testTheProductIdOfTheModuleReplacesOnlyTheDefaultOne()
	{
		$default = str_replace('BEGIN:VCALENDAR', "BEGIN:VCALENDAR\nPRODID:-//belisoful//prado-calendar//EN", self::TEXT);
		$this->assertStringContainsString("\r\nPRODID:module-id\r\n", $this->feed($default)->getFeedContent());
		$own = str_replace('BEGIN:VCALENDAR', "BEGIN:VCALENDAR\nPRODID:own", self::TEXT);
		$this->assertStringContainsString("\r\nPRODID:own\r\n", $this->feed($own)->getFeedContent());
	}

	public function testPrivateItemsAndPeopleAreLeftOut()
	{
		$content = $this->feed()->getFeedContent();
		foreach (['Surgery', 'Clinic', '@example.com', 'todo'] as $hidden) {
			$this->assertStringNotContainsString($hidden, $content);
		}
		$this->assertStringContainsString('SUMMARY:Open day', $content);
		$this->assertStringContainsString('ACTION:DISPLAY', $content);
		$this->assertSame(2, substr_count($content, 'SUMMARY:Busy'));
		$this->assertStringContainsString('RRULE:FREQ=WEEKLY', $content);
		$this->assertStringContainsString('RECURRENCE-ID:20270119T090000Z', $content);
	}

	public function testTheyArePublishedWhenAsked()
	{
		$content = $this->feed(properties: ['IncludePrivate' => 'true', 'IncludeAttendees' => 'true'])->getFeedContent();
		foreach (['Surgery task', 'Clinic', 'guest@example.com', 'organizer@example.com', 'alarm@example.com'] as $shown) {
			$this->assertStringContainsString($shown, $content);
		}
	}

	public function testBusyOnly()
	{
		$content = $this->feed(properties: ['BusyOnly' => 'true', 'BusyText' => 'Belegt', 'IncludePrivate' => 'true', 'IncludeAttendees' => 'true'])->getFeedContent();
		$this->assertSame(3, substr_count($content, 'SUMMARY:Belegt'));
		foreach (['Surgery', 'Open day', '@example.com', 'VALARM', 'VTODO'] as $hidden) {
			$this->assertStringNotContainsString($hidden, $content);
		}
		$this->assertStringContainsString('BEGIN:VTIMEZONE', $content);
	}

	public function testAProgramThatHasTheCalendarIsToldSo()
	{
		$first = $this->feed();
		$first->getFeedContent();
		$tag = substr(preg_grep('/^ETag/', $first->headers)[0], 6);
		foreach ([$tag, '"x", ' . $tag, substr($tag, 2), '*'] as $header) {
			$feed = $this->feed(str_replace('DTSTAMP:20270101', 'DTSTAMP:20270202', self::TEXT));
			$feed->requestHeaders = ['If-None-Match' => $header];
			$this->assertSame('', $feed->getFeedContent(), $header);
			$this->assertSame(304, $feed->status);
			$this->assertContains('ETag: ' . $tag, $feed->headers);
		}
		$feed = $this->feed(str_replace('Open day', 'Open days', self::TEXT));
		$feed->requestHeaders = ['If-None-Match' => $tag];
		$this->assertNotSame('', $feed->getFeedContent());
		$this->assertSame(200, $feed->status);
	}

	public function testNoCalendarIsNotFound()
	{
		try {
			$this->feed(null)->getFeedContent();
			$this->fail('expected a 404');
		} catch (THttpException $e) {
			$this->assertSame(404, $e->getStatusCode());
		}
	}

	/** @dataProvider badConfigurations */
	public function testBadConfigurations(string $code, array $properties)
	{
		$feed = new FeedTestFeed();
		try {
			$feed->setSubProperties($properties);
			$feed->getFeedContent();
		} catch (TException $e) {
			$this->assertSame($code, $e->getErrorCode());
			return;
		}
		$this->fail("expected {$code}");
	}

	public static function badConfigurations(): array
	{
		return [
			['calendar_feed_source_required', []],
			['calendar_feed_source_invalid', ['SourceClass' => 'Prado\TComponent']],
			['calendar_feed_source_invalid', ['SourceClass' => 'No\Such\Thing']],
			['calendar_feed_refresh_invalid', ['RefreshInterval' => '-PT1H']],
			['calendar_feed_refresh_invalid', ['RefreshInterval' => 'PT0S']],
			['calendar_duration_invalid', ['RefreshInterval' => '12 hours']],
		];
	}
}
