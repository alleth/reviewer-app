<?php
declare(strict_types=1);

namespace App\Error;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\SentrySdk;
use Throwable;

use function Sentry\captureException;
use function Sentry\init;

/**
 * Error monitoring (ACTION_PLAN B5). Sentry is off unless SENTRY_DSN is set,
 * so local work, tests and staging without a DSN send nothing.
 *
 * Only exceptions that Cake would log are reported (see SentryErrorLogger):
 * the `skipLog` list in config/app.php (404s, scanner noise) is applied
 * before the logger runs, so those never reach Sentry either. No personal
 * data is attached: no default PII, no request bodies, no query strings.
 */
final class Monitoring
{
    /**
     * Starts Sentry when a DSN is configured.
     *
     * @param array<string, mixed> $overrides Options merged over the defaults (tests).
     * @return bool Whether Sentry was started.
     */
    public static function init(array $overrides = []): bool
    {
        $dsn = (string)env('SENTRY_DSN');
        if ($dsn === '') {
            return false;
        }

        $options = $overrides + [
            'dsn' => $dsn,
            'environment' => (string)(env('SENTRY_ENVIRONMENT') ?: env('RAILWAY_ENVIRONMENT_NAME') ?: 'production'),
            'release' => (string)(env('SENTRY_RELEASE') ?: env('RAILWAY_GIT_COMMIT_SHA') ?: '') ?: null,
            'send_default_pii' => false,
            'max_request_body_size' => 'never',
            'traces_sample_rate' => 0.0,
            'before_send' => [self::class, 'scrub'],
        ];
        init($options);

        return true;
    }

    /**
     * Whether Sentry is running.
     *
     * @return bool
     */
    public static function active(): bool
    {
        return SentrySdk::getCurrentHub()->getClient() !== null;
    }

    /**
     * Reports an exception when Sentry is running; never throws.
     *
     * @param \Throwable $exception The exception.
     * @return void
     */
    public static function capture(Throwable $exception): void
    {
        if (!self::active()) {
            return;
        }
        try {
            captureException($exception);
        } catch (Throwable) {
            // Monitoring must never break the request it is reporting on.
        }
    }

    /**
     * Drops the query string from the request URL: guest-style identifiers
     * and tokens can travel there.
     *
     * @param \Sentry\Event $event The event.
     * @param \Sentry\EventHint|null $hint The hint.
     * @return \Sentry\Event
     */
    public static function scrub(Event $event, ?EventHint $hint = null): Event
    {
        $request = $event->getRequest();
        if (isset($request['url']) && is_string($request['url'])) {
            $request['url'] = strtok($request['url'], '?') ?: $request['url'];
        }
        unset($request['query_string'], $request['cookies'], $request['data']);
        $event->setRequest($request);

        return $event;
    }
}
