<?php

namespace App\Support;

final class ExceptionIdentity
{
    public static function keys(array $data): array
    {
        $text = static fn ($value) => is_scalar($value) ? substr(trim((string) $value), 0, 1024) : '';
        $stack = ExceptionTrace::normalize($data)['stack'];
        $frames = $library = [];
        foreach (array_merge([$data], array_slice($stack, 0, 32)) as $frame) {
            $file = str_replace('\\', '/', $text($frame['file'] ?? null));
            $file = preg_replace('~:\d+(?::\d+)?$~', '', $file);
            $method = $text($frame['function'] ?? null);
            if ($file === '' && $method === '') {
                continue;
            }
            $relative = preg_replace('~^.*?/(app|src|routes|resources|vendor)/~', '$1/', $file);
            $relative = preg_replace('~/releases/[^/]+/~', '/releases/*/', $relative);
            // Closure names may embed an absolute path and a line number.
            $method = preg_replace('~\{closure(?::[^}]*)?\}~i', '{closure}', $method);
            $site = $relative.($method !== '' ? ':'.$text($frame['class'] ?? '').'@'.$method : '');
            if (str_starts_with($relative, 'vendor/') || str_contains('/'.$file, '/node_modules/')) {
                $library[] = $site;
            } elseif (end($frames) !== $site) {
                $frames[] = $site;
            }
            if (count($frames) >= 3) {
                break;
            }
        }
        $frames = $frames ?: array_slice($library, 0, 3);
        $scope = [$text($data['environment'] ?? ''), $text($data['service_name'] ?? '')];
        $alias = $text($data['_group'] ?? '');
        // The SDK's hexadecimal _group contains the release path and line. Keep named aliases only.
        $named = ! $frames && $alias !== '' && ! preg_match('~^[a-f0-9]{32,64}$~iD', $alias);
        $message = preg_replace('~\b(?:[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}|[a-f0-9]{16,}|\d+)\b~i', '#', $text($data['message'] ?? ''));
        $digest = static fn ($v) => hash('sha256', json_encode($v, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));

        return [$digest([$scope, $text($data['class'] ?? ''), $text($data['code'] ?? ''), $frames, $named ? $alias : $message]),
            $frames ? $digest([$scope, $frames[0]]) : null];
    }
}
