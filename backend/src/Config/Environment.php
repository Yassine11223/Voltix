<?php

declare(strict_types=1);

namespace Voltix\Config;

use RuntimeException;

final class Environment
{
    public static function rootPath(): string
    {
        return dirname(__DIR__, 3) . '/.env';
    }

    public static function loadRoot(): array
    {
        return self::load(self::rootPath());
    }

    /** Load a small literal KEY=value format; existing process variables take precedence. */
    public static function load(string $path): array
    {
        // A deployment may provide the complete environment without a local file.
        if (!file_exists($path)) {
            return [];
        }

        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Local environment configuration is unreadable.');
        }

        $contents = file_get_contents($path);
        if ($contents === false || str_contains($contents, "\0")) {
            throw new RuntimeException('Local environment configuration is invalid.');
        }

        // Editors on Windows may prepend a UTF-8 BOM.
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        $values = [];

        foreach (preg_split('/\r\n|\n|\r/', $contents) as $offset => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (!preg_match('/^([A-Z_][A-Z0-9_]*)\s*=\s*(.*)$/D', $line, $match)) {
                throw new RuntimeException('Invalid environment syntax at line ' . ($offset + 1) . '.');
            }

            $name = $match[1];
            $value = trim($match[2]);
            if (array_key_exists($name, $values)) {
                throw new RuntimeException('Duplicate environment key at line ' . ($offset + 1) . '.');
            }

            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                if (strlen($value) < 2 || substr($value, -1) !== $value[0]) {
                    throw new RuntimeException('Unclosed environment quote at line ' . ($offset + 1) . '.');
                }
                $value = substr($value, 1, -1);
            }

            // Do not interpolate variables, process escapes, evaluate PHP, or execute shell text.
            $values[$name] = $value;
        }

        // Parse completely before publishing anything: malformed files cannot partly load.
        $report = [];
        foreach ($values as $name => $value) {
            $existing = getenv($name);
            $report[$name] = [
                'source' => $existing === false ? 'root_file' : 'process',
                'matches_file' => $existing === false || $existing === $value,
            ];
            if ($existing === false) {
                if (!putenv($name . '=' . $value)) {
                    throw new RuntimeException('Environment configuration could not be loaded.');
                }
                $_ENV[$name] = $value;
            }
        }

        // Metadata only: callers can identify overrides without disclosing values.
        return $report;
    }

    public static function required(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '' || str_contains($value, "\0")) {
            throw new RuntimeException('Required database configuration is missing or invalid.');
        }

        return $value;
    }
}
