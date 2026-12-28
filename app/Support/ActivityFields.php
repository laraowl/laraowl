<?php

namespace App\Support;

final class ActivityFields
{
    /** Keep SDK labels readable without collecting bindings, secret cache keys or URL credentials. */
    public static function filter(array $record): array
    {
        $type = $record['t'] ?? null;
        if ($type === 'query' && is_string($record['sql'] ?? null)) {
            // Preserve identifiers and placeholders, remove quoted values and comments.
            $record['sql'] = preg_replace(
                <<<'REGEX'
~'(?:''|\\.|[^'\\])*+'|/\*.*?\*/|--[^\r\n]*|\$(\w*)\$.*?\$\1\$~s
REGEX,
                '?', $record['sql']
            ) ?? '[REDACTED]';
            if (str_contains($record['sql'], "'") || str_contains($record['sql'], '/*')) {
                $record['sql'] = '[REDACTED]';
            }
        }
        if (in_array($type, ['cache-event', 'cache'], true) && is_string($record['key'] ?? null)
            && preg_match('~(?:passw(?:or)?d|bearer|session|token|secret|api[_-]?key|authorization|cookie|signature|owl_ing_|@|[a-z0-9_-]{40,})~i', $record['key'])) {
            $record['key'] = '[REDACTED]';
        }
        if (in_array($type, ['request', 'outgoing-request'], true)) {
            foreach (['url', 'path', 'route_path'] as $field) {
                if (! is_string($record[$field] ?? null)) {
                    continue;
                }
                $value = explode('#', $record[$field], 2)[0];
                $value = preg_replace('~^(https?://|//)[^/?#]*@~i', '$1', $value) ?? '[REDACTED]';
                $value = preg_replace('~(/(?:reset-password|password/reset|invite|verify-email|token|webhook)/)(?!\{)[^/?#]+~i', '$1[REDACTED]', $value) ?? '[REDACTED]';
                $record[$field] = preg_replace('~([?&;](?:signature|code|access_token|auth|key)=)[^&;]*~i', '$1[REDACTED]', $value) ?? '[REDACTED]';
            }
            $url = $record['url'] ?? null;
            if (is_string($url) && $url !== '') {
                if ($type === 'outgoing-request' && empty($record['host']) && $host = parse_url($url, PHP_URL_HOST)) {
                    $record['host'] = $host;
                }
                if ($type === 'request' && empty($record['route_path']) && empty($record['path']) && $path = parse_url($url, PHP_URL_PATH)) {
                    $record['path'] = $path;
                }
            }
        }

        return $record;
    }
}
