<?php

namespace App\Support;

use InvalidArgumentException;

// Bounded OTLP trace wire subset. Unknown fields are skipped using their wire types.
final class OtlpProto
{
    private const FIELDS = [
        'export' => [1 => 'resourceSpans:*resourceGroup'],
        'resourceGroup' => [1 => 'resource:resource', 2 => 'scopeSpans:*scopeGroup', 3 => 'schemaUrl:string'],
        'resource' => [1 => 'attributes:*pair', 2 => 'droppedAttributesCount:uint'],
        'scopeGroup' => [1 => 'scope:scope', 2 => 'spans:*span', 3 => 'schemaUrl:string'],
        'scope' => [1 => 'name:string', 2 => 'version:string', 3 => 'attributes:*pair', 4 => 'droppedAttributesCount:uint'],
        'span' => [1 => 'traceId:hex', 2 => 'spanId:hex', 3 => 'traceState:string', 4 => 'parentSpanId:hex', 5 => 'name:string', 6 => 'kind:uint',
            7 => 'startTimeUnixNano:nano', 8 => 'endTimeUnixNano:nano', 9 => 'attributes:*pair', 10 => 'droppedAttributesCount:uint',
            11 => 'events:*event', 12 => 'droppedEventsCount:uint', 13 => 'links:*link', 14 => 'droppedLinksCount:uint', 15 => 'status:status', 16 => 'flags:flags', 17 => 'type:string'],
        'event' => [1 => 'timeUnixNano:nano', 2 => 'name:string', 3 => 'attributes:*pair', 4 => 'droppedAttributesCount:uint'],
        'link' => [1 => 'traceId:hex', 2 => 'spanId:hex', 3 => 'traceState:string', 4 => 'attributes:*pair', 5 => 'droppedAttributesCount:uint', 6 => 'flags:flags'],
        'status' => [2 => 'message:string', 3 => 'code:uint'],
        'pair' => [1 => 'key:string', 2 => 'value:any'],
        'any' => [1 => 'stringValue:string', 2 => 'boolValue:bool', 3 => 'intValue:int', 4 => 'doubleValue:double', 5 => 'arrayValue:values', 6 => 'kvlistValue:pairs', 7 => 'bytesValue:bytes'],
        'values' => [1 => 'values:*any'], 'pairs' => [1 => 'values:*pair'],
    ];

    private int $budget = 100000;

    private function number(string $raw, int &$pos): int
    {
        $n = 0;
        for ($i = 0; $i < 10; $i++) {
            if (! isset($raw[$pos])) {
                throw new InvalidArgumentException;
            }
            $byte = ord($raw[$pos++]);
            if ($i === 9 && $byte > 1) {
                throw new InvalidArgumentException;
            }
            $n |= ($byte & 127) << ($i * 7);
            if ($byte < 128) {
                return $n;
            }
        }
        throw new InvalidArgumentException;
    }

    public function decode(string $raw, string $schema = 'export', int $depth = 0): array
    {
        if ($depth > 24) {
            throw new InvalidArgumentException;
        }
        $out = [];
        $size = strlen($raw);
        $pos = 0;
        while ($pos < $size) {
            $tag = $this->number($raw, $pos);
            if (--$this->budget < 0 || $tag < 8 || $tag > 4294967295) {
                throw new InvalidArgumentException;
            }
            $wire = $tag & 7;
            $field = self::FIELDS[$schema][$tag >> 3] ?? null;
            if ($wire === 0) {
                $value = $this->number($raw, $pos);
            } else {
                $length = match ($wire) {
                    1 => 8,2 => $this->number($raw, $pos),5 => 4,default => throw new InvalidArgumentException
                };
                if ($length < 0 || $length > $size - $pos) {
                    throw new InvalidArgumentException;
                }
                $value = substr($raw, $pos, $length);
                $pos += $length;
            }
            if (! $field) {
                continue;
            }
            [$key,$type] = explode(':', $field);
            $many = $type[0] === '*';
            $type = ltrim($type, '*');
            $expected = match ($type) {
                'int','uint','bool' => 0,'nano','double' => 1,'flags' => 5,default => 2
            };
            if ($wire !== $expected) {
                throw new InvalidArgumentException;
            }
            $decoded = match ($type) {
                'string' => mb_check_encoding($value, 'UTF-8') ? $value : throw new InvalidArgumentException,
                'int' => (string) $value,'uint' => $value,'bool' => (bool) $value,
                'hex' => bin2hex($value),'bytes' => base64_encode($value),
                'flags' => unpack('V', $value)[1],'nano' => (string) unpack('P', $value)[1],
                'double' => unpack('e', $value)[1],
                default => $this->decode($value, $type, $depth + 1),
            };
            if ($many) {
                $out[$key][] = $decoded;
            } else {
                $out[$key] = $decoded;
            }
        }

        return $out;
    }

    private static function encode(int $value): string
    {
        $result = '';
        do {
            $part = $value & 127;
            $value >>= 7;
            $result .= chr($part | ($value ? 128 : 0));
        } while ($value);

        return $result;
    }

    public static function reply(int $count, string $message, bool $error): string
    {
        if (! $error && ! $count) {
            return '';
        }
        $body = "\x08".self::encode($count)."\x12".self::encode(strlen($message)).$message;

        return $error ? $body : "\x0a".self::encode(strlen($body)).$body;
    }
}
