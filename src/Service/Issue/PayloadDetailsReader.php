<?php

declare(strict_types=1);

namespace App\Service\Issue;

/**
 * Normalizes the optional Sentry event sections that are useful for debugging
 * but are not stored as dedicated columns: breadcrumbs, request and user.
 */
final class PayloadDetailsReader
{
    private const int MAX_BREADCRUMBS = 100;
    private const int MAX_VALUE_CHARS = 4000;

    /**
     * @return array{
     *     breadcrumbs: list<array{
     *         timestamp: ?string,
     *         type: ?string,
     *         category: ?string,
     *         level: ?string,
     *         message: ?string,
     *         data: ?string
     *     }>,
     *     request: array{
     *         method: ?string,
     *         url: ?string,
     *         query_string: ?string,
     *         headers: array<string, string>,
     *         body: ?string
     *     },
     *     user: array<string, string>
     * }
     */
    public function read(?string $payloadJson): array
    {
        $data = self::decode($payloadJson);

        return [
            'breadcrumbs' => self::breadcrumbs($data),
            'request' => self::request($data),
            'user' => self::user($data),
        ];
    }

    /** @param array<string, mixed> $data */
    private static function breadcrumbs(array $data): array
    {
        $raw = $data['breadcrumbs'] ?? [];
        if (\is_array($raw) && isset($raw['values']) && \is_array($raw['values'])) {
            $raw = $raw['values'];
        }
        if (!\is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $crumb) {
            if (!\is_array($crumb)) {
                continue;
            }
            $out[] = [
                'timestamp' => self::isoTimestamp($crumb['timestamp'] ?? null),
                'type' => self::string($crumb['type'] ?? null),
                'category' => self::string($crumb['category'] ?? null),
                'level' => self::string($crumb['level'] ?? null),
                'message' => self::string($crumb['message'] ?? null),
                'data' => self::stringOrJson($crumb['data'] ?? null),
            ];
        }

        return \array_slice($out, -self::MAX_BREADCRUMBS);
    }

    /** @param array<string, mixed> $data */
    private static function request(array $data): array
    {
        $request = $data['request'] ?? [];
        if (!\is_array($request)) {
            $request = [];
        }

        return [
            'method' => self::string($request['method'] ?? null),
            'url' => self::string($request['url'] ?? null),
            'query_string' => self::stringOrJson($request['query_string'] ?? null),
            'headers' => self::headers($request['headers'] ?? null),
            'body' => self::stringOrJson($request['data'] ?? null),
        ];
    }

    /** @return array<string, string> */
    private static function headers(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $name => $value) {
            if (\is_int($name) && \is_array($value) && 2 === \count($value) && \array_key_exists(0, $value) && \is_string($value[0])) {
                $out[$value[0]] = self::stringOrJson($value[1]) ?? '';
                continue;
            }
            if (!\is_string($name)) {
                continue;
            }
            $out[$name] = self::stringOrJson($value) ?? '';
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    private static function user(array $data): array
    {
        $user = $data['user'] ?? [];
        if (!\is_array($user)) {
            return [];
        }

        $out = [];
        foreach (['id', 'username', 'email', 'ip_address', 'segment'] as $field) {
            $value = self::string($user[$field] ?? null);
            if ($value !== null) {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function decode(?string $payloadJson): array
    {
        if ($payloadJson === null || $payloadJson === '') {
            return [];
        }

        try {
            $data = json_decode($payloadJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($data) ? $data : [];
    }

    private static function string(mixed $value): ?string
    {
        if (\is_string($value)) {
            $value = trim($value);

            return $value === '' ? null : self::truncate($value);
        }
        if (is_numeric($value)) {
            return (string) $value;
        }

        return null;
    }

    private static function stringOrJson(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (\is_string($value)) {
            return self::truncate(trim($value)) ?: null;
        }
        if (!\is_array($value)) {
            return is_scalar($value) ? self::truncate((string) $value) : null;
        }

        $json = json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return $json === false ? null : self::truncate($json);
    }

    private static function isoTimestamp(mixed $raw): ?string
    {
        if (\is_int($raw) || \is_float($raw)) {
            return (new \DateTimeImmutable('@'.(int) $raw))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format(\DateTimeInterface::ATOM);
        }
        if (!\is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($raw))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format(\DateTimeInterface::ATOM);
        } catch (\Exception) {
            return null;
        }
    }

    private static function truncate(string $value): string
    {
        return mb_strlen($value) <= self::MAX_VALUE_CHARS
            ? $value
            : mb_substr($value, 0, self::MAX_VALUE_CHARS).'…';
    }
}
