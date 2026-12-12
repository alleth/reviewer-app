<?php
declare(strict_types=1);

namespace App\Error;

use Sentry\Dsn;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Integration\AbstractErrorListenerIntegration;
use Sentry\Integration\IntegrationInterface;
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
 * data is attached: no default PII, no request bodies, no query strings,
 * and only allowlisted non-sensitive request headers.
 */
final class Monitoring
{
    /**
     * Allowlisted non-sensitive request headers (lowercased names).
     * Everything else (auth, cookies, Xendit x-callback-token, CSRF,
     * proxy/client IP headers) is dropped before events leave the app.
     *
     * @var array<string, bool>
     */
    private const SAFE_HEADERS = [
        'accept' => true,
        'content-length' => true,
        'content-type' => true,
        'host' => true,
        'origin' => true,
        'referer' => true,
        'user-agent' => true,
        'x-requested-with' => true,
    ];

    /**
     * Starts Sentry when a valid DSN is configured; never throws.
     *
     * @param array<string, mixed> $overrides Options merged over the defaults (tests).
     * @return bool Whether Sentry was started.
     */
    public static function init(array $overrides = []): bool
    {
        $dsn = trim((string)env('SENTRY_DSN'));
        if ($dsn === '') {
            return false;
        }

        try {
            $parsedDsn = Dsn::createFromString($dsn);
            $options = $overrides + [
                'dsn' => $parsedDsn,
                'environment' => (string)(env('SENTRY_ENVIRONMENT') ?: env('RAILWAY_ENVIRONMENT_NAME') ?: 'production'),
                'release' => (string)(env('SENTRY_RELEASE') ?: env('RAILWAY_GIT_COMMIT_SHA') ?: '') ?: null,
                'send_default_pii' => false,
                'max_request_body_size' => 'never',
                'traces_sample_rate' => 0.0,
                'before_send' => [self::class, 'scrub'],
                // CakePHP's ErrorTrap/ExceptionTrap + SentryErrorLogger is the sole reporting
                // funnel so skipLog is always honored, fatal errors are never double-reported,
                // and Sentry does not leak global PHP error/exception handlers.
                'integrations' => static function (array $integrations): array {
                    return array_values(array_filter(
                        $integrations,
                        static function (IntegrationInterface $integration): bool {
                            return !$integration instanceof AbstractErrorListenerIntegration;
                        },
                    ));
                },
            ];
            init($options);

            return true;
        } catch (Throwable) {
            // Monitoring must never break bootstrap if SENTRY_DSN is malformed or SDK init fails.
            return false;
        }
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
     * Drops query strings, cookies, request bodies, and sensitive/PII headers
     * before an event leaves the app.
     *
     * @param \Sentry\Event $event The event.
     * @param \Sentry\EventHint|null $hint The hint.
     * @return \Sentry\Event
     */
    public static function scrub(Event $event, ?EventHint $hint = null): Event
    {
        $request = $event->getRequest();
        if (isset($request['url']) && is_string($request['url'])) {
            $request['url'] = self::stripUrlQuery($request['url']);
        }
        if (isset($request['headers']) && is_array($request['headers'])) {
            $request['headers'] = self::scrubHeaders($request['headers']);
        }
        unset($request['query_string'], $request['cookies'], $request['data']);
        $event->setRequest($request);

        return $event;
    }

    /**
     * Keeps only allowlisted non-sensitive headers and strips query strings from Referer.
     *
     * @param array<array-key, mixed> $headers Request headers attached to the event.
     * @return array<array-key, mixed>
     */
    private static function scrubHeaders(array $headers): array
    {
        $clean = [];
        foreach ($headers as $name => $value) {
            $lower = strtolower((string)$name);
            if (!isset(self::SAFE_HEADERS[$lower])) {
                continue;
            }
            if ($lower === 'referer') {
                $value = self::scrubHeaderUrlValue($value);
            }
            $clean[$name] = $value;
        }

        return $clean;
    }

    /**
     * Strips query string and fragment from a Referer header value (string or string list).
     *
     * @param mixed $value Raw header value.
     * @return mixed
     */
    private static function scrubHeaderUrlValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::stripUrlQuery($value);
        }
        if (is_array($value)) {
            return array_map(
                static fn(mixed $item): mixed => is_string($item) ? self::stripUrlQuery($item) : $item,
                $value,
            );
        }

        return $value;
    }

    /**
     * Removes any query string and fragment from a URL.
     *
     * @param string $url Raw URL.
     * @return string
     */
    private static function stripUrlQuery(string $url): string
    {
        $withoutFragment = explode('#', $url, 2)[0];

        return explode('?', $withoutFragment, 2)[0];
    }
}
