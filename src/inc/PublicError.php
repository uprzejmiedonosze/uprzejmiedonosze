<?php

// Co z wyjątku może zobaczyć użytkownik (issue #153). Wspólne dla JsonErrorRenderer i HtmlErrorRenderer.

use Slim\Exception\HttpException;

/** The exception behind a pass-through HttpException (same message, thrown only to set the status). */
function originalException(\Throwable $e): \Throwable {
    $previous = $e->getPrevious();
    return ($e instanceof HttpException && $previous && $previous->getMessage() === $e->getMessage())
        ? $previous
        : $e;
}

/**
 * Whether the message may be shown. On prod it may not when the exception has no HTTP code of its own
 * (PHP, database and library errors, file paths) or comes from an HTTP or mail client (service URLs,
 * server responses; SMTP codes look like HTTP ones).
 */
function isPublicException(\Throwable $e): bool {
    if (!isProd()) return true;

    $original = originalException($e);
    if ($original instanceof \GuzzleHttp\Exception\GuzzleException) return false;
    if ($original instanceof \Symfony\Component\Mailer\Exception\TransportExceptionInterface) return false;

    $code = $original->getCode();
    if (is_int($code) && $code >= 100 && $code <= 599) return true;

    // a handler turned it into a deliberate 4xx
    return $e instanceof HttpException && $e->getCode() < 500;
}

/** Logs the exception and sends it to Sentry, once per exception; returns the Sentry event ID (prod only). */
function reportError(\Throwable $e): ?string {
    static $reported = null;
    $reported ??= new \WeakMap();

    $original = originalException($e);
    if (!isset($reported[$original])) {
        // the user is already in every log line (Logger: logUserId)
        log_error($original->getMessage() . ", " . trimAbsolutePaths($original->getFile())
            . ':' . $original->getLine(), $original);
        $eventId = isProd() ? \Sentry\captureException($original) : null;
        $reported[$original] = [$eventId ? (string) $eventId : null];
    }
    return $reported[$original][0];
}

function publicErrorMessage(\Throwable $e): string {
    if (isPublicException($e)) return $e->getMessage();

    $eventId = reportError($e);
    return 'Wystąpił błąd po naszej stronie.' . ($eventId ? " Identyfikator zdarzenia: $eventId" : '');
}
