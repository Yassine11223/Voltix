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

    public static function success(array $data, int $status = 200): self
    {
        return new self($status, ['success' => true, 'data' => $data]);
    }

    public static function error(string $code, string $message, int $status, array $headers = []): self
    {
        return new self($status, ['success' => false, 'error' => ['code' => $code, 'message' => $message]], $headers);
    }

    public function send(bool $headOnly = false): void
    {
        $body = json_encode($this->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        http_response_code($this->status);
        header_remove('X-Powered-By');
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        if (!$headOnly) {
            echo $body;
        }
    }
}
