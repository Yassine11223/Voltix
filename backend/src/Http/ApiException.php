<?php

declare(strict_types=1);

namespace Voltix\Http;

use RuntimeException;

final class ApiException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function unauthorized(): self
    {
        return new self(401, 'UNAUTHENTICATED', 'Sign in to continue.');
    }

    public static function forbidden(): self
    {
        return new self(403, 'FORBIDDEN', 'You do not have permission for this action.');
    }

    public static function validation(array $fields): self
    {
        return new self(422, 'VALIDATION_ERROR', 'Check the submitted fields.', $fields);
    }

    public static function unavailable(): self
    {
        return new self(503, 'SERVICE_UNAVAILABLE', 'Service is temporarily unavailable.');
    }

    public function response(): JsonResponse
    {
        return JsonResponse::error($this->errorCode, $this->getMessage(), $this->status, $this->headers, $this->fields);
    }
}
