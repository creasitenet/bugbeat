<?php

declare(strict_types=1);

namespace App\Service\Issue;

final class StacktraceReader
{
    private const int MAX_VARS = 30;
    private const int MAX_VALUE_CHARS = 1000;

    /**
     * Frames of the first exception in the payload. Kept for the ingest-side
     * stack hash so existing issues do not get re-grouped by a display change.
     *
     * @return list<array{
     *     filename: ?string,
     *     function: ?string,
     *     lineno: ?int,
     *     abs_path: ?string,
     *     in_app: bool,
     *     module: ?string,
     *     colno: ?int,
     *     context: list<array{number: ?int, text: string, current: bool}>,
     *     vars: array<string, string>
     * }>
     */
    public function frames(?string $payloadJson): array
    {
        $data = $this->decode($payloadJson);

        return $this->normalizeFrames($this->locateFrames($data, false));
    }

    /**
     * Frames of the most recent exception (last in Sentry's oldest-to-newest
     * chain). This is what the issue detail page displays.
     *
     * @return list<array{
     *     filename: ?string,
     *     function: ?string,
     *     lineno: ?int,
     *     abs_path: ?string,
     *     in_app: bool,
     *     module: ?string,
     *     colno: ?int,
     *     context: list<array{number: ?int, text: string, current: bool}>,
     *     vars: array<string, string>
     * }>
     */
    public function latestFrames(?string $payloadJson): array
    {
        $data = $this->decode($payloadJson);

        return $this->normalizeFrames($this->locateFrames($data, true));
    }

    /**
     * Complete chained-exception list, oldest to newest.
     *
     * @return list<array{
     *     type: ?string,
     *     value: ?string,
     *     mechanism: ?string,
     *     handled: ?bool,
     *     stacktrace: list<array<string, mixed>>
     * }>
     */
    public function exceptions(?string $payloadJson): array
    {
        $data = $this->decode($payloadJson);
        $values = $data['exception']['values'] ?? null;
        if (!\is_array($values)) {
            return [];
        }

        $out = [];
        foreach ($values as $exception) {
            if (!\is_array($exception)) {
                continue;
            }

            $mechanism = $exception['mechanism'] ?? null;
            $frames = $exception['stacktrace']['frames'] ?? null;
            $out[] = [
                'type' => isset($exception['type']) ? (string) $exception['type'] : null,
                'value' => isset($exception['value']) ? (string) $exception['value'] : null,
                'mechanism' => \is_array($mechanism) && isset($mechanism['type']) ? (string) $mechanism['type'] : null,
                'handled' => \is_array($mechanism) && \array_key_exists('handled', $mechanism) ? (bool) $mechanism['handled'] : null,
                'stacktrace' => \is_array($frames) ? $this->normalizeFrames($frames) : [],
            ];
        }

        return $out;
    }

    /**
     * Stable fingerprint of the normalized frames, used to spot divergent
     * stacktraces for the same issue even after payloads are trimmed.
     */
    public function hash(?string $payloadJson): ?string
    {
        $frames = $this->frames($payloadJson);
        if ($frames === []) {
            return null;
        }

        $lines = [];
        foreach ($frames as $frame) {
            $file = $frame['filename'] ?? $frame['abs_path'] ?? '?';
            $lines[] = $file.':'.($frame['lineno'] ?? '?').':'.($frame['function'] ?? '?');
        }

        return hash('sha256', implode("\n", $lines));
    }

    /** @return array<string, mixed> */
    private function decode(?string $payloadJson): array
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

    /** @param array<string, mixed> $data */
    private function locateFrames(array $data, bool $fromLast): array
    {
        $values = $data['exception']['values'] ?? null;
        if (\is_array($values) && $values !== []) {
            $values = array_values(array_filter($values, 'is_array'));
            if ($fromLast) {
                $values = array_reverse($values);
            }
            foreach ($values as $exception) {
                if (isset($exception['stacktrace']['frames']) && \is_array($exception['stacktrace']['frames'])) {
                    return $exception['stacktrace']['frames'];
                }
            }
        }

        $threads = $data['threads']['values'] ?? null;
        if (\is_array($threads) && $threads !== []) {
            $first = $threads[0];
            if (\is_array($first) && isset($first['stacktrace']['frames']) && \is_array($first['stacktrace']['frames'])) {
                return $first['stacktrace']['frames'];
            }
        }

        return [];
    }

    /**
     * @param array<array-key, mixed> $rawFrames
     *
     * @return list<array{
     *     filename: ?string,
     *     function: ?string,
     *     lineno: ?int,
     *     abs_path: ?string,
     *     in_app: bool,
     *     module: ?string,
     *     colno: ?int,
     *     context: list<array{number: ?int, text: string, current: bool}>,
     *     vars: array<string, string>
     * }>
     */
    private function normalizeFrames(array $rawFrames): array
    {
        $out = [];
        foreach ($rawFrames as $frame) {
            if (!\is_array($frame)) {
                continue;
            }
            $out[] = [
                'filename' => isset($frame['filename']) ? (string) $frame['filename'] : null,
                'function' => isset($frame['function']) ? (string) $frame['function'] : (isset($frame['module']) ? (string) $frame['module'] : null),
                'lineno' => isset($frame['lineno']) && is_numeric($frame['lineno']) ? (int) $frame['lineno'] : null,
                'abs_path' => isset($frame['abs_path']) ? (string) $frame['abs_path'] : null,
                'in_app' => (bool) ($frame['in_app'] ?? false),
                'module' => isset($frame['module']) ? (string) $frame['module'] : null,
                'colno' => isset($frame['colno']) && is_numeric($frame['colno']) ? (int) $frame['colno'] : null,
                'context' => $this->contextLines($frame),
                'vars' => $this->variables($frame['vars'] ?? null),
            ];
        }

        return array_reverse($out);
    }

    /**
     * @param array<string, mixed> $frame
     *
     * @return list<array{number: ?int, text: string, current: bool}>
     */
    private function contextLines(array $frame): array
    {
        $pre = self::stringList($frame['pre_context'] ?? null);
        $post = self::stringList($frame['post_context'] ?? null);
        $current = \is_string($frame['context_line'] ?? null) ? $frame['context_line'] : null;
        if ($pre === [] && $post === [] && $current === null) {
            return [];
        }

        $lineno = isset($frame['lineno']) && is_numeric($frame['lineno']) ? (int) $frame['lineno'] : null;
        $lines = [];
        if ($lineno !== null) {
            $start = $lineno - \count($pre);
            foreach ($pre as $index => $text) {
                $lines[] = ['number' => $start + $index, 'text' => $text, 'current' => false];
            }
        }

        $lines[] = ['number' => $lineno, 'text' => $current ?? '', 'current' => true];

        if ($lineno !== null) {
            foreach ($post as $index => $text) {
                $lines[] = ['number' => $lineno + 1 + $index, 'text' => $text, 'current' => false];
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function stringList(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $value) {
            if (\is_string($value)) {
                $out[] = $value;
            }
        }

        return $out;
    }

    /** @return array<string, string> */
    private function variables(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $name => $value) {
            if (!\is_string($name)) {
                continue;
            }
            $out[$name] = $this->stringify($value);
            if (\count($out) >= self::MAX_VARS) {
                break;
            }
        }

        return $out;
    }

    private function stringify(mixed $value): string
    {
        if (\is_string($value)) {
            return $this->truncate($value);
        }
        if ($value === null) {
            return 'null';
        }
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_numeric($value)) {
            return (string) $value;
        }

        $json = json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return $json === false ? '—' : $this->truncate($json);
    }

    private function truncate(string $value): string
    {
        return mb_strlen($value) <= self::MAX_VALUE_CHARS
            ? $value
            : mb_substr($value, 0, self::MAX_VALUE_CHARS).'…';
    }
}
