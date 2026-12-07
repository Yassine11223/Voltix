<?php

declare(strict_types=1);

namespace Voltix\Http;

use JsonException;

final class Request
{
    public readonly string $method;
    public readonly string $path;
    public readonly array $query;
    private array $headers = [];
    private const MAX_BODY = 1048576;

    public function __construct(string $method, string $target, array $headers = [], private readonly string $body = '')
    {
        if (!str_starts_with($target, '/') || str_starts_with($target, '//')
            || preg_match('/[\x00-\x20\x7f#]/', $target) || str_contains($target, '\\')) {
            throw new ApiException(400, 'BAD_REQUEST', 'Invalid request target.');
        }
        $parts = parse_url($target);
        if ($parts === false) {
            throw new ApiException(400, 'BAD_REQUEST', 'Invalid request target.');
        }
        $this->method = strtoupper($method);
        $this->path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $query);
        $this->query = $query;
        foreach ($headers as $key => $value) {
            if (is_string($value)) {
                $this->headers[strtolower((string) $key)] = $value;
            }
        }
    }

    public static function fromGlobals(): self
    {
        // Read a bounded amount before JSON decoding, including chunked requests.
        $body = file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if ($body === false) {
            throw new ApiException(400, 'BAD_REQUEST', 'The request body could not be read.');
        }
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (str_starts_with($name, 'HTTP_')) {
                $headers[str_replace('_', '-', substr($name, 5))] = $value;
            }
        }
        $headers['Content-Type'] = $_SERVER['CONTENT_TYPE'] ?? '';
        return new self($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/', $headers, $body);
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function hasHeader(string $name): bool
    {
        return array_key_exists(strtolower($name), $this->headers);
    }

    public function isWrite(): bool
    {
        return !in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /** API write payloads are JSON objects, never form fields or a caller's identity. */
    public function json(?string $objectList = null): array
    {
        if (strlen($this->body) > self::MAX_BODY) {
            throw new ApiException(413, 'PAYLOAD_TOO_LARGE', 'The request body is too large.');
        }
        if (strtolower(trim(explode(';', $this->header('Content-Type'), 2)[0])) !== 'application/json') {
            throw new ApiException(415, 'UNSUPPORTED_MEDIA_TYPE', 'Use Content-Type: application/json.');
        }
        try {
            $value = json_decode($this->body, $objectList === null, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiException(400, 'INVALID_JSON', 'The request body must contain valid JSON.');
        }
        if (!str_starts_with(ltrim($this->body), '{')) {
            throw new ApiException(400, 'INVALID_JSON', 'The request body must be a JSON object.');
        }
        if ($objectList !== null && isset($value->$objectList)) {
            // Associative decoding alone also accepts {"0":{...}} as a line array.
            if (!is_array($value->$objectList)) {
                throw ApiException::validation([$objectList => 'Use a JSON array of objects.']);
            }
            foreach ($value->$objectList as $index => $line) {
                if (!$line instanceof \stdClass) {
                    throw ApiException::validation([$objectList => 'Each item must be a JSON object.']);
                }
                $value->{$objectList}[$index] = (array) $line;
            }
        }
        return (array) $value;
    }

    public function requireEmptyBody(): void
    {
        if (trim($this->body) !== '') {
            throw new ApiException(400, 'UNEXPECTED_BODY', 'This endpoint does not accept a request body.');
        }
    }
}
