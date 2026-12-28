<?php

namespace App\Support;

use App\Services\SecuritySignals;
use Illuminate\Validation\ValidationException;

final class NativeBatch
{
    /** @return list<array<string, mixed>> */
    public static function records(array $input): array
    {
        $data = array_key_exists('records', $input) ? $input['records'] : $input;
        if (! is_array($data) || $data === []) {
            throw ValidationException::withMessages(['records' => 'Expected a record or a non-empty list of records.']);
        }

        $records = array_is_list($data) ? $data : [$data];
        foreach ($records as $index => $record) {
            $type = $record['t'] ?? null;
            if (! is_string($type) || trim($type) === '' || $type === '0' || mb_strlen($type) > 32) {
                throw ValidationException::withMessages(["records.$index.t" => 'Expected a record type of up to 32 characters.']);
            }
            if (isset($record['event_id']) && (! is_string($record['event_id']) || ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $record['event_id']))) {
                throw ValidationException::withMessages(["records.$index.event_id" => 'Invalid event identity.']);
            }
            $versions = $type === 'exception' ? [1, 2, 3, '1', '2', '3'] : [1, '1'];
            if (array_key_exists('v', $record) && ! in_array($record['v'], $versions, true)) {
                throw ValidationException::withMessages(["records.$index.v" => 'Unsupported record version.']);
            }
            if ($type === 'exception') {
                if (! is_string($record['class'] ?? null) || ! array_key_exists('message', $record) || ! is_string($record['message'] ?? '')) {
                    throw ValidationException::withMessages(["records.$index" => 'Expected an exception class and message.']);
                }
                // Laravel may convert a legitimate empty exception message to null.
                $records[$index]['message'] ??= '';
            }
            if ($type === 'security-event') {
                $records[$index] = SecuritySignals::event($record);
            }
            if ($type === 'heartbeat') {
                self::heartbeat($record, "records.$index");
            }
        }

        return $records;
    }

    /**
     * Core::record wraps properties. Preserve the original record for readers
     * and only normalize the fields used by the heartbeat projection.
     *
     * @return array{slug: string, name: ?string, interval: ?int}
     */
    public static function heartbeat(array $record, string $path = 'heartbeat'): array
    {
        $payload = $record['payload'] ?? [];
        if (! is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            throw ValidationException::withMessages(["$path.payload" => 'Expected heartbeat properties.']);
        }
        $properties = $record + $payload;
        $slug = $properties['slug'] ?? 'default';
        $name = $properties['name'] ?? null;
        $interval = $properties['interval'] ?? null;

        foreach (['slug' => $slug, 'name' => $name] as $field => $value) {
            if ($value !== null && (! is_string($value) || trim($value) === '' || mb_strlen($value) > 255)) {
                throw ValidationException::withMessages(["$path.$field" => 'Expected a non-empty string of up to 255 characters.']);
            }
        }
        if ($interval !== null && ((! is_int($interval) && ! is_string($interval)) ||
            filter_var($interval, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) === false)) {
            throw ValidationException::withMessages(["$path.interval" => 'Expected a positive interval in minutes.']);
        }

        return ['slug' => $slug, 'name' => $name, 'interval' => $interval === null ? null : (int) $interval];
    }
}
