<?php
declare(strict_types=1);

namespace App\Test\TestCase\Error;

use App\Error\Monitoring;
use App\Error\SentryErrorLogger;
use App\Test\TestSuite\ApiTestTrait;
use Cake\TestSuite\TestCase;
use RuntimeException;
use Sentry\Event;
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

    public function testScrubDropsQueryStringAndCookies(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://careerpass.org/api/x?token=secret',
            'query_string' => 'token=secret',
            'cookies' => ['sid' => 'abc'],
            'data' => ['password' => 'p'],
        ]);

        $request = Monitoring::scrub($event)->getRequest();

        $this->assertSame('https://careerpass.org/api/x', $request['url']);
        $this->assertArrayNotHasKey('query_string', $request);
        $this->assertArrayNotHasKey('cookies', $request);
        $this->assertArrayNotHasKey('data', $request);
    }
}
