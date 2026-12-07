<?php

declare(strict_types=1);

namespace Voltix\Http;

final class JsonResponse
{
    private function __construct(
        public readonly int $status,
        public readonly array $payload,
        public readonly array $headers = [],
    ) {
    }

    public static function success(array $data, int $status = 200, array $headers = []): self
    {
        return new self($status, ['success' => true, 'data' => $data], $headers);
    }

    public static function error(string $code, string $message, int $status, array $headers = [], array $fields = []): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($fields !== []) {
            $error['fields'] = $fields;
        }
        return new self($status, ['success' => false, 'error' => $error], $headers);
    }

    public function send(bool $headOnly = false): void
    {
        $body = json_encode($this->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        http_response_code($this->status);
        header_remove('X-Powered-By');
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        if (!$headOnly) {
            echo $body;
        }
    }
}
