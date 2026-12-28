<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

final class SecuritySignals
{
    public const EVENTS = [
        'auth.login_success', 'auth.login_failed', 'auth.lockout', 'auth.password_reset', 'auth.mfa_failed',
        'authorization.denied', 'session.invalidated', 'user.permission_changed', 'api.rate_limited',
        'upload.suspicious', 'response.sensitive_data',
    ];

    /** Keep the wire format closed even when an older SDK passes arbitrary context. */
    public static function event(array $input): array
    {
        if (! in_array($input['security_event'] ?? null, self::EVENTS, true)) {
            throw ValidationException::withMessages(['security_event' => 'Unknown security event.']);
        }
        $data = array_intersect_key($input, array_flip(['t', 'v', 'security_event', 'event_id', 'timestamp', 'trace_id', 'span', 'parent_span', 'service_name', 'environment', 'deploy', 'commit_sha', 'branch', 'runtime', 'runtime_version', 'subject_key', 'ip']));
        $data = array_filter($data, 'is_scalar');
        if (! is_string($data['subject_key'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $data['subject_key'])) {
            unset($data['subject_key']);
        }
        if (! filter_var($data['ip'] ?? null, FILTER_VALIDATE_IP)) {
            unset($data['ip']);
        }

        return $data;
    }

    public static function audit(array $input): array
    {
        $env = $input['environment'] ?? [];
        $flags = ['production' => ($env['app_env'] ?? '') === 'production',
            'debug' => ($env['app_debug'] ?? null) === true,
            'insecure_cookie' => ($env['session_secure'] ?? null) === false,
            'public_files' => is_array($input['public_files']['suspicious_files_found'] ?? null) && ! empty($input['public_files']['suspicious_files_found']),
            'listing' => ($input['public_files']['directory_listing_enabled'] ?? null) === true];
        $hashes = is_array($input['hashes'] ?? null) ? array_slice($input['hashes'], 0, 64, true) : [];
        $hashes = array_filter($hashes, fn ($hash) => is_string($hash) && preg_match('/\A[a-f0-9]{32,64}\z/i', $hash));
        ksort($hashes);
        if ($hashes) {
            $flags['integrity'] = hash('sha256', serialize($hashes));
        }

        return $flags;
    }
}
