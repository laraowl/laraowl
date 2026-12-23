<?php

namespace App\Support;

use App\Services\TelemetryStore;
use InvalidArgumentException;
use LengthException;

final class SpanDecoder
{
    private function list(mixed $items, int $limit = 128): array
    {
        if (! is_array($items) || ! array_is_list($items)) {
            throw new InvalidArgumentException;
        }
        if (count($items) > $limit) {
            throw new LengthException;
        }

        return $items;
    }

    private function text(mixed $value, int $limit = 1024): string
    {
        if (! is_string($value) || strlen($value) > $limit || str_contains($value, "\0")) {
            throw new InvalidArgumentException;
        }

        return $value;
    }

    private function time(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || ! ctype_digit((string) $value) || (string) (int) $value !== (string) $value || (int) $value <= 0) {
            throw new InvalidArgumentException;
        }

        return (int) $value;
    }

    private function attribute(mixed $item, int $depth): mixed
    {
        if (! is_array($item) || $depth > 8) {
            throw new InvalidArgumentException;
        }
        foreach ($item as $key => $value) {
            switch ($key) {
                case 'stringValue':return $this->text($value, 4096);
                case 'intValue':if ((is_int($value) || is_string($value)) && preg_match('/^-?[0-9]{1,20}$/D', (string) $value)) {
                    return (string) $value;
                }
                    throw new InvalidArgumentException;
                case 'boolValue':if (is_bool($value)) {
                    return $value;
                }
                    throw new InvalidArgumentException;
                case 'doubleValue':if ((is_int($value) || is_float($value)) && is_finite($value)) {
                    return $value;
                }
                    throw new InvalidArgumentException;
                case 'bytesValue':return '[binary omitted]';
                case 'arrayValue':if (! is_array($value)) {
                    throw new InvalidArgumentException;
                }

                    return array_map(fn ($v) => $this->attribute($v, $depth + 1), $this->list($value['values'] ?? []));
                case 'kvlistValue':if (! is_array($value)) {
                    throw new InvalidArgumentException;
                }

                    return $this->attributes($value['values'] ?? [], $depth + 1);
            }
        }

        return null;
    }

    private function attributes(mixed $items, int $depth = 0): array
    {
        $result = [];
        foreach ($this->list($items) as $entry) {
            $name = $this->text($entry['key'] ?? null, 128);
            if ($name === '' || in_array(strtolower($name), ['tenant.id', 'tenant_id', 'project.id', 'project_id', 'baggage', 'db.statement', 'db.query.text', 'exception.stacktrace'], true)) {
                continue;
            }
            $result[$name] = $this->attribute($entry['value'] ?? [], $depth);
        }

        return $result;
    }

    private function id(mixed $value, int $length): string
    {
        if (! is_string($value) || strlen($value) !== $length) {
            throw new InvalidArgumentException;
        }

        return TelemetryStore::hex($value, $length) ?? throw new InvalidArgumentException;
    }

    private function span(array $group, array $scope, mixed $span): array
    {
        if (! is_array($span) || ! is_array($span['status'] ?? [])) {
            throw new InvalidArgumentException;
        }
        $trace = $this->id($span['traceId'] ?? null, 32);
        $id = $this->id($span['spanId'] ?? null, 16);
        $parent = $span['parentSpanId'] ?? '';
        $start = $this->time($span['startTimeUnixNano'] ?? null);
        $end = $this->time($span['endTimeUnixNano'] ?? null);
        $kind = $span['kind'] ?? 0;
        $code = $span['status']['code'] ?? 0;
        $name = $this->text($span['name'] ?? null, 512);
        if ($end < $start || trim($name) === '' || ! in_array($kind, [0, 1, 2, 3, 4, 5], true) || ! in_array($code, [0, 1, 2], true)) {
            throw new InvalidArgumentException;
        }
        $resource = $this->attributes($group['resource']['attributes'] ?? []);
        $events = $links = [];
        foreach ($this->list($span['events'] ?? []) as $event) {
            $events[] = ['name' => $this->text($event['name'] ?? null), 'time_ns' => $this->time($event['timeUnixNano'] ?? null), 'attributes' => $this->attributes($event['attributes'] ?? [])];
        }
        foreach ($this->list($span['links'] ?? []) as $link) {
            $links[] = ['trace_id' => $this->id($link['traceId'] ?? null, 32), 'span' => $this->id($link['spanId'] ?? null, 16), 'attributes' => $this->attributes($link['attributes'] ?? [])];
        }
        $out = [
            't' => 'span', 'v' => 1, 'event_id' => "otlp:$trace:$id", 'trace_id' => $trace, 'span' => $id, 'parent_span' => $parent === '' ? null : $this->id($parent, 16),
            'kind' => $kind, 'name' => $name, 'status_code' => $code, 'status_message' => $this->text($span['status']['message'] ?? ''),
            'event_ns' => $start, 'duration_ns' => $end - $start, 'resource' => $resource, 'resource_schema' => $this->text($group['schemaUrl'] ?? ''),
            'service_name' => $resource['service.name'] ?? null, 'environment' => $resource['deployment.environment.name'] ?? $resource['deployment.environment'] ?? null,
            'deploy' => $resource['service.version'] ?? null, 'scope' => ['name' => $this->text($scope['scope']['name'] ?? ''), 'version' => $this->text($scope['scope']['version'] ?? ''), 'schema' => $this->text($scope['schemaUrl'] ?? ''), 'attributes' => $this->attributes($scope['scope']['attributes'] ?? [])],
            'attributes' => $this->attributes($span['attributes'] ?? []), 'events' => $events, 'links' => $links,
        ];
        foreach (['droppedAttributesCount', 'droppedEventsCount', 'droppedLinksCount', 'flags'] as $key) {
            $n = $span[$key] ?? 0;
            if (! is_int($n) || $n < 0 || $n > 4294967295) {
                throw new InvalidArgumentException;
            }
            $out[$key] = $n;
        }

        return $out;
    }

    public function records(array $request): array
    {
        $records = [];
        $rejected = 0;
        $bytes = 0;
        $max = (int) config('laraowl.intake.max_records');
        if ($request !== [] && array_is_list($request)) {
            throw new InvalidArgumentException;
        }
        foreach ($this->list($request['resourceSpans'] ?? [], $max) as $group) {
            if (! is_array($group) || ! is_array($group['resource'] ?? [])) {
                throw new InvalidArgumentException;
            }
            foreach ($this->list($group['scopeSpans'] ?? [], $max) as $scope) {
                if (! is_array($scope) || ! is_array($scope['scope'] ?? [])) {
                    throw new InvalidArgumentException;
                }
                foreach ($this->list($scope['spans'] ?? [], $max) as $span) {
                    if (count($records) + $rejected >= $max) {
                        throw new LengthException;
                    }
                    try {
                        $record = $this->span($group, $scope, $span);
                        $bytes += strlen(json_encode($record, JSON_THROW_ON_ERROR));
                        if ($bytes > config('laraowl.intake.max_bytes')) {
                            throw new LengthException;
                        }
                        $records[] = $record;
                    } catch (InvalidArgumentException) {
                        $rejected++;
                    }
                }
            }
        }

        return [$records, $rejected];
    }
}
