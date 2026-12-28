<?php

namespace App\Support;

use stdClass;

final class TelemetryPrivacy
{
    private const MASK = '[REDACTED]';

    /** @var array<string,true> */
    private array $keys = [];

    /** @param iterable<mixed> $additional */
    public function __construct(iterable $additional = [])
    {
        foreach ($additional as $key) {
            if (is_string($key) && trim($key) !== '') {
                $this->keys[$this->canonical($key)] = true;
            }
        }
    }

    private function canonical(string $key): string
    {
        return strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key));
    }

    private function sensitive(string $key): bool
    {
        return isset($this->keys[$key]) || in_array($key, ['pan', 'card'], true) || (bool) preg_match('/(?:password|passwordconfirmation|passwd|passphrase|authorization|cookie|cookies|token|apikey|secret|privatekey|phpauthpw|sessionid|webhookurl|cardnumber|creditcard|cardpan|cvv2?|cvc2?|otp|otpcode|otpvalue|verificationcode|onetimecode|onetimepassword|securitycode|recoverycode|passcode|mfacode|twofactorcode|pin|pincode)$/D', $key);
    }

    /**
     * @param  array<array-key,mixed>  $data
     * @return array<array-key,mixed>
     */
    public function clean(array $data, int $depth = 0, bool $properties = false): array
    {
        if ($depth === 1 && ($data['diagnostics_version'] ?? null) === 1 && ($data['t'] ?? null) === 'exception') {
            $data['stack'] = DiagnosticFrames::filter($data);
            unset($data['trace']);
        }

        foreach ($data as $key => $value) {
            $field = is_string($key) ? $this->canonical($key) : '';
            $custom = $properties || $field === 'properties';
            if ($depth > 48 || $this->sensitive($field)
                || ($custom && is_scalar($value) && preg_match('/(?<![a-z0-9])(?:[0-9][ -]?){12,18}[0-9](?![a-z0-9])/i', (string) $value))) {
                $data[$key] = self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = $this->clean($value, $depth + 1, $custom);
            } elseif ($value instanceof stdClass) {
                $data[$key] = (object) $this->clean((array) $value, $depth + 1, $custom);
            } elseif (is_string($value)) {
                $data[$key] = $this->text($field, $value, $depth);
            }
        }

        // Unversioned legacy records keep their original query labels for existing rollups.
        if ($depth === 1 && isset($data['t']) && ($data['t'] !== 'query' || isset($data['v']))) {
            return ActivityFields::filter($data);
        }

        return $data;
    }

    private function text(string $field, string $value, int $depth): string
    {
        // Native sensors encode these structures inside the outer JSON record.
        if (in_array($field, ['headers', 'payload', 'context', 'extra', 'trace', 'body', 'attributes', 'properties'], true)
            && preg_match('/^\s*[\[{]/', $value)) {
            $decoded = json_decode($value, false, 48);
            if (! is_array($decoded) && ! $decoded instanceof stdClass) {
                return self::MASK;
            }

            $clean = $this->clean((array) $decoded, $depth + 1, $field === 'properties');

            return (string) json_encode($decoded instanceof stdClass ? (object) $clean : $clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }

        if (str_contains($value, '://')) {
            $value = preg_replace('~(https?://)[^/?#\s@]+@~i', '$1', $value) ?? self::MASK;
        }
        if (str_contains($value, '=')) {
            $value = preg_replace_callback('~([?&;])([^&;=#\s]+)=([^&;#\s]*)~', function (array $parts): string {
                $key = $this->canonical(urldecode($parts[2]));

                return $this->sensitive($key) || in_array($key, ['code', 'auth', 'key', 'signature', 'xamzsignature', 'xgoogsignature', 'sig'], true) ? $parts[1].$parts[2].'='.self::MASK : $parts[0];
            }, $value) ?? self::MASK;
        }

        return preg_replace([
            '/\bBearer\s+[^\s,;]+/i',
            '/\bowl_ing_[A-Za-z0-9]{48}\b/',
            '/\b((?:password|passwd|secret|api[_-]?key|(?:access[_-]?|refresh[_-]?)?token)\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;&]+)/i',
        ], ['Bearer '.self::MASK, self::MASK, '$1'.self::MASK], $value) ?? self::MASK;
    }
}
