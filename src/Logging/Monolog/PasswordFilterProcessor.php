<?php

namespace App\Logging\Monolog;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Keeps credentials out of the logs, whatever the PHP configuration is.
 *
 * Stack traces are the main risk: unless zend.exception_ignore_args is on, every frame carries
 * its arguments, and the frames of the HTTP kernel carry the whole Request, Authorization header
 * and PHP_AUTH_PW included. Arguments are therefore dropped from every frame, not only from the
 * frames of functions known to take a password.
 */
final class PasswordFilterProcessor implements ProcessorInterface
{
    private const REDACTED = '****';
    private const SENSITIVE_KEYS = [
        'pass',
        'password',
        'authorization',
        'http_authorization',
        'redirect_http_authorization',
        'proxy-authorization',
        'php_auth_pw',
        'php-auth-pw',
        'php_auth_digest',
        'php-auth-digest',
        'x-davis-api-token',
        'cookie',
        'http_cookie',
    ];

    public static function redactContextRecursive(array $context): array
    {
        // A stack frame: its arguments can hold anything, including the request and its credentials
        $isStackFrame = array_key_exists('function', $context);

        foreach ($context as $key => $item) {
            if (in_array(strtolower((string) $key), self::SENSITIVE_KEYS, true) || ('args' === $key && $isStackFrame)) {
                $context[$key] = self::REDACTED;
            } elseif (is_array($item)) {
                $context[$key] = self::redactContextRecursive($item);
            }
        }

        return $context;
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            context: self::redactContextRecursive($record->context),
            extra: self::redactContextRecursive($record->extra),
        );
    }
}
