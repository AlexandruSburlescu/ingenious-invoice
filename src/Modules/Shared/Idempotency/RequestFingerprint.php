<?php

declare(strict_types=1);

namespace Modules\Shared\Idempotency;

use Illuminate\Http\Request;
use JsonException;

/**
 * Identifies "the same request" for idempotency: method, path and body.
 * JSON bodies are canonicalised, so key order and whitespace don't count as a change,
 * and an empty body, {} and [] all mean "no input".
 */
final class RequestFingerprint
{
    public static function scope(Request $request): string
    {
        return $request->method().' '.strtolower($request->path());
    }

    public static function hash(Request $request): string
    {
        return hash('sha256', self::scope($request)."\n".self::canonicalBody($request->getContent()));
    }

    private static function canonicalBody(string $body): string
    {
        if (trim($body) === '') {
            return '';
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $body; // not JSON: compare byte for byte
        }

        // "", {} and [] all mean "no input".
        if ($decoded === []) {
            return '';
        }

        return json_encode(self::sortKeys($decoded), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
