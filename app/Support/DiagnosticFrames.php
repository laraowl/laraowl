<?php

namespace App\Support;

/** Bound and redact SDK-supplied source before queueing. Never read files on the server. */
final class DiagnosticFrames
{
    private const SENSITIVE = '~pass(?:word|wd|phrase)|secret|token|authorization|bearer\b|api[ _-]?key|cookie|session|credential|private[ _-]?key|client[ _-]?key|signature|api[ _-]?secret|access[ _-]?key|auth[ _-]?key|payment|credit|card|cvv|pin\b|otp\b|email|phone|address|ssn\b|database_url|dsn\b|jwt\b|-----BEGIN|[a-z]+://[^/\s]+@|[\w.+-]+@[\w.-]+\.\w+|\b\d{12,}\b|\b(?=[A-Za-z0-9+_-]*\d)[A-Za-z0-9+_-]{32,}\b~i';

    private static function clean(string $s, int $limit = 240): string
    {
        if (preg_match(self::SENSITIVE, $s) !== 0 || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $s)) {
            return '[redacted]';
        }

        return mb_strcut($s, 0, $limit);
    }

    private static function path(mixed $file): ?string
    {
        if (! is_string($file) || strlen($file) > 1024 || str_contains($file, '..')) {
            return null;
        }
        $file = str_replace('\\', '/', $file);
        if (preg_match('~^(?:/|[a-z]:/)~i', $file)) {
            $file = preg_match('~/(app|src|resources|public|vendor|routes|storage/framework/views|internal|cmd)/.+$~', $file, $m)
                ? substr($m[0], 1) : basename($file);
        }

        return preg_match('~\A[\w./@+-]{1,240}\.(?:php|go|rs)\z~i', $file) && self::clean($file) !== '[redacted]' ? $file : null;
    }

    public static function filter(array $input): array
    {
        $raw = $input['stack'] ?? $input['trace'] ?? [];
        if (is_string($raw)) {
            $raw = json_decode($raw, true, 12);
        }
        $frames = [];
        $budget = 20000;
        foreach (array_slice(is_array($raw) ? $raw : [], 0, 64) as $frame) {
            if (! is_array($frame)) {
                continue;
            }
            $path = $frame['file'] ?? '';
            $line = $frame['line'] ?? null;
            if (is_string($path) && preg_match('/^(.+):(\d+)$/D', $path, $match)) {
                [$path, $line] = [$match[1], (int) $match[2]];
            }
            $path = self::path($path);
            $line = is_int($line) && $line > 0 && $line <= 10000000 ? $line : null;
            $symbol = $frame['source'] ?? $frame['function'] ?? '';
            $symbol = is_string($symbol) ? explode('(', $symbol, 2)[0] : '';
            if (! preg_match('~\A[\w\\\\./:$@<>{},#& +\-]{1,200}\z~', $symbol) || self::clean($symbol) === '[redacted]') {
                $symbol = '';
            }
            if (! $symbol && ! $path) {
                continue;
            }
            $vendor = ($frame['vendor'] ?? false) === true || str_starts_with((string) $path, 'vendor/')
                || preg_match('~^(?:<)?(?:std::|core::|tokio::|laravel::|anyhow::|alloc::|runtime\.|testing\.|laravel_\w+::)~', $symbol);
            $item = ['file' => $path ?? '', 'line' => $line, 'source' => $symbol, 'vendor' => (bool) $vendor];
            $code = $frame['code'] ?? $frame['preview'] ?? null;
            if (! $vendor && $line && $path && is_array($code) && $budget > 0) {
                for ($i = max(1, $line - 5); $i <= $line + 5; $i++) {
                    // Laravel converts blank strings to null during JSON processing.
                    $value = array_key_exists($i, $code) ? ($code[$i] ?? '') : null;
                    if (! is_string($value)) {
                        continue;
                    }
                    $value = self::clean($value);
                    $budget -= strlen($value) + 12;
                    if ($budget >= 0) {
                        $item['code'][$i] = $value;
                    }
                }
            }
            $frames[] = $item;
        }

        return $frames;
    }
}
