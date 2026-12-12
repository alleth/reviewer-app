<?php
declare(strict_types=1);

namespace App\Test\TestCase\Error;

use App\Error\Monitoring;
use App\Error\SentryErrorLogger;
use App\Test\TestSuite\ApiTestTrait;
use Cake\Core\Configure;
use Cake\Error\ExceptionTrap;
use Cake\Http\Exception\NotFoundException;
use Cake\TestSuite\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\Integration\ErrorListenerIntegration;
use Sentry\Integration\ExceptionListenerIntegration;
use Sentry\Integration\FatalErrorListenerIntegration;
use Sentry\Integration\RequestIntegration;
use Sentry\SentrySdk;

/**
 * App\Error\Monitoring and SentryErrorLogger (ACTION_PLAN B5).
 */
class MonitoringTest extends TestCase
{
    use ApiTestTrait;

    protected function tearDown(): void
    {
        SentrySdk::init();
        $this->restoreEnv();
        parent::tearDown();
    }

    public function testIsOffWithoutADsn(): void
    {
        $this->setEnv('SENTRY_DSN', '');

        $this->assertFalse(Monitoring::init());
        $this->assertFalse(Monitoring::active());
        // Logging an exception with Sentry off is just the normal log line.
        (new SentryErrorLogger())->logException(new RuntimeException('nothing to report'));
    }

    public function testInitFailsClosedOnWhitespaceAndMalformedDsn(): void
    {
        $this->setEnv('SENTRY_DSN', "   \t\n  ");
        $this->assertFalse(Monitoring::init());
        $this->assertFalse(Monitoring::active());

        $this->setEnv('SENTRY_DSN', 'not-a-valid-dsn');
        $this->assertFalse(Monitoring::init());
        $this->assertFalse(Monitoring::active());

        $this->setEnv('SENTRY_DSN', 'https://public@example.invalid/1');
        $this->assertFalse(Monitoring::init([
            'integrations' => static function (): array {
                throw new RuntimeException('sdk init boom');
            },
        ]));
        $this->assertFalse(Monitoring::active());
    }

    public function testInitTrimsValidDsnAndDisablesGlobalErrorListeners(): void
    {
        $this->setEnv('SENTRY_DSN', "  https://public@example.invalid/1 \n");
        $this->assertTrue(Monitoring::init());
        $this->assertTrue(Monitoring::active());

        $hub = SentrySdk::getCurrentHub();
        $this->assertNull($hub->getIntegration(ErrorListenerIntegration::class));
        $this->assertNull($hub->getIntegration(ExceptionListenerIntegration::class));
        $this->assertNull($hub->getIntegration(FatalErrorListenerIntegration::class));
        $this->assertInstanceOf(RequestIntegration::class, $hub->getIntegration(RequestIntegration::class));
    }

    public function testReportsALoggedExceptionWithoutQueryStrings(): void
    {
        $this->setEnv('SENTRY_DSN', 'https://public@example.invalid/1');
        /** @var list<\Sentry\Event> $sent */
        $sent = [];
        $this->assertTrue(Monitoring::init(['before_send' => function (Event $event) use (&$sent) {
            $sent[] = Monitoring::scrub($event);

            return null;
        }]));
        $this->assertTrue(Monitoring::active());

        (new SentryErrorLogger())->logException(new RuntimeException('boom'));

        $this->assertCount(1, $sent);
        $this->assertSame('boom', $sent[0]->getExceptions()[0]->getValue());
    }

    public function testExceptionTrapSkipLogPrevents404sFromReachingSentry(): void
    {
        $this->setEnv('SENTRY_DSN', 'https://public@example.invalid/1');
        /** @var list<\Sentry\Event> $sent */
        $sent = [];
        $this->assertTrue(Monitoring::init(['before_send' => function (Event $event) use (&$sent) {
            $sent[] = Monitoring::scrub($event);

            return null;
        }]));

        (new ExceptionTrap(Configure::read('Error')))->logException(new NotFoundException('missing'));

        $this->assertSame([], $sent);
    }

    public function testScrubDropsQueryStringAndCookies(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://careerpass.org/api/x?token=secret#frag',
            'query_string' => 'token=secret',
            'cookies' => ['sid' => 'abc'],
            'data' => ['password' => 'p'],
        ]);

        $request = Monitoring::scrub($event)->getRequest();

        $this->assertSame('https://careerpass.org/api/x', $request['url']);
        $this->assertArrayNotHasKey('query_string', $request);
        $this->assertArrayNotHasKey('cookies', $request);
        $this->assertArrayNotHasKey('data', $request);

        $queryOnlyEvent = Event::createEvent();
        $queryOnlyEvent->setRequest(['url' => '?token=secret']);
        $this->assertSame('', Monitoring::scrub($queryOnlyEvent)->getRequest()['url']);
    }

    public function testScrubSanitizesSensitiveHeadersAndRefererQueryStrings(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'headers' => [
                'Host' => ['careerpass.org'],
                'User-Agent' => ['CareerPassTest/1.0'],
                'Content-Type' => ['application/json'],
                'Accept' => ['application/json'],
                'X-Requested-With' => ['XMLHttpRequest'],
                'Origin' => ['https://careerpass.org'],
                'Referer' => ['https://careerpass.org/verify?token=secret&code=123#hash'],
                'referer' => 'https://careerpass.org/reset?token=secret',
                'X-Callback-Token' => ['live-xendit-webhook-token'],
                'x-callback-token' => 'lowercase-xendit-token',
                'Authorization' => ['Bearer secret-jwt'],
                'Proxy-Authorization' => ['Basic secret-proxy'],
                'Cookie' => ['CAKEPHP=session-id'],
                'Set-Cookie' => ['CAKEPHP=session-id'],
                'X-Api-Key' => ['secret-api-key'],
                'X-CSRF-Token' => ['secret-csrf'],
                'X-XSRF-Token' => ['secret-xsrf'],
                'CF-Connecting-IP' => ['203.0.113.10'],
                'True-Client-IP' => ['203.0.113.11'],
                'X-Forwarded-For' => ['203.0.113.12, 10.0.0.1'],
                'X-Real-IP' => ['203.0.113.13'],
                'Forwarded' => ['for=203.0.113.14'],
                'X-Custom-Secret' => ['must-not-leak'],
            ],
        ]);

        $headers = Monitoring::scrub($event)->getRequest()['headers'];

        $this->assertSame([
            'Host' => ['careerpass.org'],
            'User-Agent' => ['CareerPassTest/1.0'],
            'Content-Type' => ['application/json'],
            'Accept' => ['application/json'],
            'X-Requested-With' => ['XMLHttpRequest'],
            'Origin' => ['https://careerpass.org'],
            'Referer' => ['https://careerpass.org/verify'],
            'referer' => 'https://careerpass.org/reset',
        ], $headers);
    }
}
