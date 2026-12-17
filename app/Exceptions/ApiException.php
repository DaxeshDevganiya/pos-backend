<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** A domain error rendered as {error:{code,message,details}} with the given HTTP status. */
class ApiException extends HttpException
{
    /** @param array<string, mixed>|null $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        int $status = 400,
        public readonly ?array $details = null,
    ) {
        parent::__construct($status, $message);
    }
}
