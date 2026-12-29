<?php

use Belisoful\Prado\Util\Calendar\Invite\TInvitationReplyService;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TCalendarModule;
use Prado\Web\THttpRequest;
use Prado\Web\THttpResponse;

require_once(__DIR__ . '/InvitationTestCase.php');

class ReplyTestResponse extends THttpResponse
{
	public array $headers = [];
	public int $status = 200;
	public string $body = '';

	public function __construct()
	{
	}

	public function appendHeader($header, bool $replace = true, int $response_code = 0): void
	{
		$this->headers[] = $header;
	}

	public function setStatusCode($status, $reason = null)
	{
		$this->status = $status;
	}

	public function setContentType($type)
	{
	}

	public function setCharset($charset)
	{
	}

	public function write($text): void
	{
		$this->body .= $text;
	}
}

class ReplyTestService extends TInvitationReplyService
{
	public array $parameters = [];
	public string $method = 'GET';
	public ReplyTestResponse $response;
	public TCalendarModule $module;

	public function getRequest()
	{
		return new class ($this) extends THttpRequest {
			public function __construct(private ReplyTestService $service)
			{
			}

			public function itemAt($key): mixed
			{
				return $this->service->parameters[$key] ?? null;
			}

			public function getRequestType()
			{
				return $this->service->method;
			}
		};
	}

	public function getResponse()
	{
		return $this->response;
	}

	public function getApplication()
	{
		return new class () extends Prado\TApplication {
			public function __construct()
			{
			}

			public function getGlobalization($createIfNotExists = true)
			{
				return null;
			}
		};
	}

	protected function getCalendarModule(): TCalendarModule
	{
		return $this->module;
	}
}

class TInvitationReplyServiceTest extends InvitationTestCase
{
	private function open(array $parameters, string $method = 'GET'): ReplyTestResponse
	{
		$service = new ReplyTestService();
		$service->module = $this->module;
		$service->parameters = $parameters;
		$service->method = $method;
		$service->response = new ReplyTestResponse();
		$service->run();
		return $service->response;
	}

	protected function setUp(): void
	{
		parent::setUp();
		$event = $this->createEvent('FREQ=WEEKLY');
		$event->setSummary('<script>alert(1)</script>');
		$event->setDescription("a & b\nc");
		$this->module->saveEvent($this->id, $event);
		$this->send();
	}

	public function testThePage()
	{
		$response = $this->open(['token' => $this->token(self::BOB), 'answer' => 'ACCEPTED', 'sequence' => '0']);
		$this->assertSame('NEEDS-ACTION', $this->load()->getAttendeeStatus(self::BOB), 'opening a link changes nothing');
		$this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $response->body);
		$this->assertStringNotContainsString('<script', $response->body);
		$this->assertStringContainsString('a &amp; b', $response->body);
		$this->assertStringContainsString('This event repeats.', $response->body);
		$this->assertSame(3, substr_count($response->body, 'aria-pressed="false"'));
		$this->assertContains('Referrer-Policy: no-referrer', $response->headers);
		$this->assertContains('Cache-Control: no-store', $response->headers);
	}

	public function testAnAnswer()
	{
		$token = $this->token(self::BOB);
		$response = $this->open(['token' => $token, 'answer' => 'ACCEPTED', 'sequence' => '0'], 'POST');
		$this->assertSame('ACCEPTED', $this->load()->getAttendeeStatus(self::BOB));
		$this->assertStringContainsString('Your answer is saved.', $response->body);
		$this->assertStringContainsString('value="ACCEPTED" aria-pressed="true"', $response->body);
		foreach ([['answer' => 'x'], ['answer' => ['DECLINED']], ['sequence' => ['0']], ['sequence' => '']] as $wrong) {
			$response = $this->open($wrong + ['token' => $token, 'answer' => 'DECLINED', 'sequence' => '0'], 'POST');
			$this->assertStringNotContainsString('saved', $response->body);
		}
		$this->assertSame('ACCEPTED', $this->load()->getAttendeeStatus(self::BOB));
	}

	public function testAnAnswerToAnOldPage()
	{
		$this->change(fn (TCalendarEvent $event) => $event->setStart(self::at('2027-01-12 09:00')));
		$response = $this->open(['token' => $this->token(self::BOB), 'answer' => 'ACCEPTED', 'sequence' => '0'], 'POST');
		$this->assertSame(409, $response->status);
		$this->assertStringContainsString('The event has changed.', $response->body);
		$this->assertStringContainsString('name="sequence" value="1"', $response->body);
		$this->assertSame('NEEDS-ACTION', $this->load()->getAttendeeStatus(self::BOB));
	}

	public function testACancelledEventShowsNothing()
	{
		$this->module->cancelInvitations($this->id, 'uid');
		foreach (['GET', 'POST'] as $method) {
			$response = $this->open(['token' => $this->token(self::BOB), 'answer' => 'ACCEPTED', 'sequence' => '1'], $method);
			$this->assertStringContainsString('no longer invited', $response->body);
			$this->assertStringNotContainsString('alert', $response->body);
			$this->assertStringNotContainsString('<form', $response->body);
		}
		$this->assertSame(409, $response->status);
	}

	public function testWrongLinks()
	{
		foreach ([[], ['token' => 'x'], ['token' => ['x']]] as $parameters) {
			$this->assertRefused('calendar_invitation_unknown', fn () => $this->open($parameters));
		}
	}
}
