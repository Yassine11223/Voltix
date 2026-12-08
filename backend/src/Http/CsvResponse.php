<?php

declare(strict_types=1);

namespace Voltix\Http;

final class CsvResponse extends JsonResponse
{
    public function __construct(
        private readonly string $csv,
        array $headers = [],
        int $status = 200,
    ) {
        parent::__construct($status, [], $headers);
    }

    public static function fromRows(array $headers, array $rows, string $filename): self
    {
        $lines = [self::row($headers)];
        foreach ($rows as $row) {
            $lines[] = self::row($row);
        }

        return new self(implode("\r\n", $lines) . "\r\n", [
            'Content-Disposition' => 'attachment; filename="' . self::filename($filename) . '"',
        ]);
    }

    public function send(bool $headOnly = false): void
    {
        http_response_code($this->status);
        header_remove('X-Powered-By');
        header('Content-Type: text/csv; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        if (!$headOnly) {
            echo $this->csv;
        }
    }

    private static function row(array $values): string
    {
        return implode(',', array_map(static function (mixed $value): string {
            $text = (string) ($value ?? '');
            // Keep spreadsheet applications from interpreting exported text as formulas.
            if (preg_match('/^[\p{Z}\s\x{FEFF}]*[=+\-@]/u', $text)
                && !preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $text)) {
                $text = "'" . $text;
            }
            return '"' . str_replace('"', '""', $text) . '"';
        }, array_values($values)));
    }

    private static function filename(string $filename): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $filename) ?: 'export.csv';
        return trim($safe, '.-') ?: 'export.csv';
    }
}
