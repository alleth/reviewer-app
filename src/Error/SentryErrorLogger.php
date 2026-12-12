<?php
declare(strict_types=1);

namespace App\Error;

use Cake\Error\ErrorLogger;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Cake's own exception log line, plus a Sentry report when Sentry is on.
 * ExceptionTrap applies `skipLog` before calling this, so skipped 404s are
 * neither logged nor reported.
 */
class SentryErrorLogger extends ErrorLogger
{
    /**
     * @inheritDoc
     */
    public function logException(
        Throwable $exception,
        ?ServerRequestInterface $request = null,
        bool $includeTrace = false,
    ): void {
        parent::logException($exception, $request, $includeTrace);
        Monitoring::capture($exception);
    }
}
