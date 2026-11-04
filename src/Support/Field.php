<?php

declare(strict_types=1);

namespace Beziworld\Gls\Support;

/**
 * Typed readers for loosely typed arrays decoded from SOAP responses.
 *
 * Empty strings are treated as missing values, because ADE returns empty
 * elements for optional fields that are not set.
 */
final class Field
{
    /**
     * @param array<array-key, mixed> $data
     */
    public static function string(array $data, string $key): ?string
    {
        $raw = $data[$key] ?? null;

        if (! is_scalar($raw)) {
            return null;
        }

        $text = trim((string) $raw);

        return $text !== '' ? $text : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function int(array $data, string $key): ?int
    {
        $raw = $data[$key] ?? null;

        return is_numeric($raw) ? (int) $raw : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function float(array $data, string $key): ?float
    {
        $raw = $data[$key] ?? null;

        if (is_string($raw)) {
            $raw = str_replace(',', '.', trim($raw));
        }

        return is_numeric($raw) ? (float) $raw : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function bool(array $data, string $key): bool
    {
        $raw = $data[$key] ?? null;

        return $raw === true || (is_scalar($raw) && in_array(strtolower(trim((string) $raw)), ['true', '1'], true));
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function array(array $data, string $key): array
    {
        $raw = $data[$key] ?? null;

        return is_array($raw) ? $raw : [];
    }
}
