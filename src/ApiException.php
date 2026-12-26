<?php
declare(strict_types=1);

/** Expected, user-facing error that maps directly to an HTTP status code. */
final class ApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
