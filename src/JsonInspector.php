<?php
declare(strict_types=1);

namespace GX\JsonTools;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;

final class JsonInspector
{
    public const MAX_BYTES = 2_000_000;
    public const MAX_DEPTH = 64;
    public const MAX_CHANGES = 10_000;
    private const LEGACY_MAX_DEPTH = 128;

    /**
     * Decode JSON without losing the difference between [] and {}.
     * Reject unknown/oversized local files before parsing.
     */
    public static function read(string $filename): mixed
    {
        return self::decode(self::readBounded($filename));
    }

    /** Read a regular local file with a cap independent of filesystem metadata. */
    public static function readBounded(string $filename): string
    {
        clearstatcache(true, $filename);
        if (!is_file($filename) || !is_readable($filename)) {
            throw new RuntimeException('Arquivo JSON não encontrado ou inacessível.');
        }
        $size = @filesize($filename);
        if ($size === false || $size > self::MAX_BYTES) {
            throw new RuntimeException('Documento excede 2 MB.');
        }
        // Cap the read itself, not just filesize(): the file can grow after stat().
        $data = @file_get_contents($filename, false, null, 0, self::MAX_BYTES + 1);
        if ($data === false) {
            throw new RuntimeException('Falha ao ler arquivo.');
        }
        if (strlen($data) > self::MAX_BYTES) {
            throw new RuntimeException('Documento excede 2 MB.');
        }
        return $data;
    }

    public static function decode(string $data): mixed
    {
        return self::decodeWithDepth($data, self::MAX_DEPTH);
    }

    /** Preserve the original command's document depth without duplicating parsing. */
    public static function readLegacy(string $filename): mixed
    {
        return self::decodeWithDepth(self::readBounded($filename), self::LEGACY_MAX_DEPTH);
    }

    private static function decodeWithDepth(string $data, int $depth): mixed
    {
        if (strlen($data) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Documento excede 2 MB.');
        }
        try {
            if (str_starts_with($data, "\xEF\xBB\xBF")) {
                $data = substr($data, 3);
            }
            $document = json_decode(
                $data,
                false,
                $depth,
                JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING
            );
        } catch (JsonException $error) {
            throw new InvalidArgumentException(
                'JSON inválido: ' . $error->getMessage(), 0, $error
            );
        }
        self::assertUniqueObjectKeys($data);
        self::assertFiniteNumbers($document);
        return $document;
    }

    /**
     * Native decoding has already validated the syntax and depth. Scan only
     * strings and container delimiters, retaining names for the current object;
     * json_decode otherwise silently replaces duplicated members.
     */
    private static function assertUniqueObjectKeys(string $data): void
    {
        $length = strlen($data);
        $scopes = [];
        for ($i = 0; $i < $length; $i++) {
            $i += strcspn($data, '"{}[]', $i);
            if ($i >= $length) {
                break;
            }
            switch ($data[$i]) {
                case '{':
                    $scopes[] = [];
                    break;
                case '[':
                    $scopes[] = null;
                    break;
                case '}':
                case ']':
                    array_pop($scopes);
                    break;
                case '"':
                    $start = $i++;
                    // Syntax validity guarantees a closing quote. A backslash
                    // consumes the next byte, so escaped quotes cannot end a string.
                    while (true) {
                        $i += strcspn($data, '"\\', $i);
                        if ($data[$i] === '"') {
                            break;
                        }
                        $i += 2;
                    }
                    $next = $i + 1;
                    if ($next < $length) {
                        $next += strspn($data, " \t\r\n", $next);
                    }
                    if ($next >= $length || $data[$next] !== ':') {
                        break; // A value string rather than an object member name.
                    }
                    // Compare decoded names, including escaped Unicode and slashes.
                    // Prefix to avoid PHP array-key conversion of numeric strings.
                    $name = ':' . json_decode(substr($data, $start, $i - $start + 1), true, 2, JSON_THROW_ON_ERROR);
                    $scope = count($scopes) - 1;
                    if (isset($scopes[$scope][$name])) {
                        throw new InvalidArgumentException('Chave JSON duplicada em um objeto.');
                    }
                    $scopes[$scope][$name] = true;
                    break;
            }
        }
    }

    private static function assertFiniteNumbers(mixed $value): void
    {
        if (is_float($value) && !is_finite($value)) {
            throw new InvalidArgumentException('Número JSON fora do intervalo finito do PHP.');
        }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value as $child) {
                self::assertFiniteNumbers($child);
            }
        }
    }

    public static function pointer(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }

    public static function unescapePointer(string $segment): string
    {
        // Do not accept malformed JSON Pointer escapes.
        if (preg_match('/~(?![01])/', $segment) === 1) {
            throw new InvalidArgumentException('Escape JSON Pointer inválido.');
        }
        return str_replace(['~1', '~0'], ['/', '~'], $segment);
    }

    /** @return list<string> */
    public static function segments(string $pointer): array
    {
        if ($pointer === '') {
            return [];
        }
        if (!str_starts_with($pointer, '/')) {
            throw new InvalidArgumentException('JSON Pointer deve começar com /');
        }
        if (strlen($pointer) > 4096) {
            throw new InvalidArgumentException('JSON Pointer excede 4096 caracteres.');
        }
        $parts = explode('/', substr($pointer, 1));
        if (count($parts) > 64) {
            throw new InvalidArgumentException('JSON Pointer excede 64 segmentos.');
        }
        return array_map([self::class, 'unescapePointer'], $parts);
    }

    public static function at(mixed $document, string $pointer): mixed
    {
        [, $value] = self::lookup($document, self::segments($pointer), $pointer, true);
        return $value;
    }

    /**
     * @param list<string> $segments
     * @return array{bool, mixed}
     */
    private static function lookup(
        mixed $document, array $segments, string $pointer, bool $required
    ): array {
        foreach ($segments as $segment) {
            if ($document instanceof stdClass) {
                if (!property_exists($document, $segment)) {
                    if (!$required) {
                        return [false, null];
                    }
                    throw new InvalidArgumentException('Caminho não encontrado: ' . $pointer);
                }
                $document = $document->{$segment};
            } elseif (is_array($document)) {
                if (!preg_match('/^(0|[1-9][0-9]*)$/D', $segment)) {
                    throw new InvalidArgumentException('Índice de array inválido.');
                }
                $max = (string) PHP_INT_MAX;
                if (strlen($segment) > strlen($max) ||
                    (strlen($segment) === strlen($max) && strcmp($segment, $max) > 0) ||
                    !array_key_exists((int) $segment, $document)) {
                    if (!$required) {
                        return [false, null];
                    }
                    throw new InvalidArgumentException('Índice ausente: ' . $pointer);
                }
                $document = $document[(int) $segment];
            } else {
                if (!$required) {
                    return [false, null];
                }
                throw new InvalidArgumentException('O caminho atravessa um valor escalar.');
            }
        }
        return [true, $document];
    }

    /**
     * Diagnostic diff, intentionally NOT an RFC 6902 JSON Patch.
     *
     * @param 'atomic'|'index' $arrayMode
     * @return list<array<string, mixed>>
     */
    public static function compare(
        mixed $before,
        mixed $after,
        string $arrayMode = 'atomic'
    ): array {
        self::validateArrayMode($arrayMode);
        $changes = [];
        self::walk($before, $after, '', $arrayMode, 0, $changes);
        return $changes;
    }

    /**
     * Compare values at one pointer, keeping absolute paths in the report.
     * @return list<array<string,mixed>>
     */
    public static function compareAt(
        mixed $before, mixed $after, string $pointer, string $arrayMode = 'atomic'
    ): array {
        self::validateArrayMode($arrayMode);
        $segments = self::segments($pointer);
        [$leftFound, $left] = self::lookup($before, $segments, $pointer, false);
        [$rightFound, $right] = self::lookup($after, $segments, $pointer, false);
        if (!$leftFound && !$rightFound) {
            throw new InvalidArgumentException('Caminho ausente nos dois documentos.');
        }
        $changes = [];
        if (!$leftFound || !$rightFound) {
            self::emit($changes, $leftFound ? 'remove' : 'add', $pointer, $left, $right);
        } else {
            self::walk($left, $right, $pointer, $arrayMode, count($segments), $changes);
        }
        return $changes;
    }

    private static function validateArrayMode(string $arrayMode): void
    {
        if (!in_array($arrayMode, ['atomic', 'index'], true)) {
            throw new InvalidArgumentException('Modo de comparação inválido.');
        }
    }

    /** @param list<array<string, mixed>> $changes */
    private static function emit(
        array &$changes, string $operation, string $path,
        mixed $oldValue, mixed $newValue
    ): void {
        if (count($changes) >= self::MAX_CHANGES) {
            throw new RuntimeException('Limite de 10.000 diferenças excedido.');
        }
        $entry = ['op' => $operation, 'path' => $path];
        if ($operation !== 'add') {
            $entry['old'] = $oldValue;
        }
        if ($operation !== 'remove') {
            $entry['value'] = $newValue;
        }
        $changes[] = $entry;
    }

    /** @param list<array<string, mixed>> $changes */
    private static function walk(
        mixed $a, mixed $b, string $path,
        string $arrayMode, int $depth, array &$changes
    ): void {
        if ($depth > self::MAX_DEPTH) {
            throw new RuntimeException('Profundidade máxima excedida.');
        }

        if ($a instanceof stdClass && $b instanceof stdClass) {
            $left = get_object_vars($a);
            $right = get_object_vars($b);
            $keys = array_unique(array_merge(array_keys($left), array_keys($right)));
            sort($keys, SORT_STRING);
            foreach ($keys as $key) {
                $segment = $path . '/' . self::pointer((string) $key);
                if (!array_key_exists($key, $left)) {
                    self::emit($changes, 'add', $segment, null, $right[$key]);
                } elseif (!array_key_exists($key, $right)) {
                    self::emit($changes, 'remove', $segment, $left[$key], null);
                } else {
                    self::walk($left[$key], $right[$key], $segment,
                        $arrayMode, $depth + 1, $changes);
                }
            }
            return;
        }

        if (is_array($a) && is_array($b) && $arrayMode === 'index') {
            $limit = max(count($a), count($b));
            for ($i = 0; $i < $limit; $i++) {
                $segment = $path . '/' . $i;
                if (!array_key_exists($i, $a)) {
                    self::emit($changes, 'add', $segment, null, $b[$i]);
                } elseif (!array_key_exists($i, $b)) {
                    self::emit($changes, 'remove', $segment, $a[$i], null);
                } else {
                    self::walk($a[$i], $b[$i], $segment,
                        $arrayMode, $depth + 1, $changes);
                }
            }
            return;
        }

        if (self::equal($a, $b)) {
            return;
        }
        self::emit($changes, 'replace', $path, $a, $b);
    }

    /** Legacy arrays use the same structural equality with their original depth limit. */
    public static function legacyArraysEqual(array $a, array $b): bool
    {
        return self::equal($a, $b, maxDepth: self::LEGACY_MAX_DEPTH);
    }

    /**
     * Compare JSON values structurally: object key order is irrelevant, while
     * array positions and scalar types remain significant.
     */
    private static function equal(
        mixed $a, mixed $b, int $depth = 0, int $maxDepth = self::MAX_DEPTH
    ): bool {
        if ($depth > $maxDepth) {
            throw new RuntimeException('Profundidade máxima excedida.');
        }
        if (get_debug_type($a) !== get_debug_type($b)) {
            return false;
        }
        if ($a instanceof stdClass) {
            $left = get_object_vars($a);
            $right = get_object_vars($b);
            if (count($left) !== count($right)) {
                return false;
            }
            foreach ($left as $key => $value) {
                if (!array_key_exists($key, $right) ||
                    !self::equal($value, $right[$key], $depth + 1, $maxDepth)) {
                    return false;
                }
            }
            return true;
        }
        if (is_array($a)) {
            if (count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $index => $value) {
                if (!array_key_exists($index, $b) ||
                    !self::equal($value, $b[$index], $depth + 1, $maxDepth)) {
                    return false;
                }
            }
            return true;
        }
        return $a === $b;
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION |
            JSON_THROW_ON_ERROR);
    }

    /**
     * Prefix filtering respects JSON Pointer segment boundaries:
     * /customer/1 matches /customer, but /customers does not.
     * @param list<array<string,mixed>> $changes
     * @return list<array<string,mixed>>
     */
    public static function filter(array $changes, string $prefix): array
    {
        self::segments($prefix);
        if ($prefix === '') {
            return $changes;
        }
        return array_values(array_filter(
            $changes,
            static fn (array $item): bool =>
                $item['path'] === $prefix ||
                str_starts_with((string) $item['path'], $prefix . '/')
        ));
    }

    /**
     * Remove diagnostic entries at ignored JSON Pointer paths and descendants.
     * This filters the finished diff; it does not prevent values from being
     * compared in memory and cannot hide a change emitted at an ancestor path.
     *
     * @param list<array<string,mixed>> $changes
     * @param list<string> $ignored
     * @return list<array<string,mixed>>
     */
    public static function exclude(array $changes, array $ignored): array
    {
        if (!array_is_list($ignored) || count($ignored) > 100) {
            throw new InvalidArgumentException('Informe até 100 caminhos ignorados.');
        }
        foreach ($ignored as $pointer) {
            if (!is_string($pointer)) {
                throw new InvalidArgumentException('Caminho ignorado deve ser texto.');
            }
            self::segments($pointer);
        }
        return array_values(array_filter($changes, static function (array $entry) use ($ignored): bool {
            $path = (string) $entry['path'];
            foreach ($ignored as $pointer) {
                if ($pointer === '' || $path === $pointer ||
                    str_starts_with($path, $pointer . '/')) {
                    return false;
                }
            }
            return true;
        }));
    }

    /** @param list<array<string,mixed>> $changes */
    public static function summary(array $changes): array
    {
        $summary = [
            'total' => count($changes),
            'add' => 0,
            'remove' => 0,
            'replace' => 0,
            'paths' => [],
        ];
        foreach ($changes as $entry) {
            $op = $entry['op'];
            if (!isset($summary[$op])) {
                throw new InvalidArgumentException('Operação desconhecida.');
            }
            $summary[$op]++;
            $summary['paths'][] = $entry['path'];
        }
        return $summary;
    }

    /** @param list<array<string,mixed>> $changes */
    public static function asText(array $changes): string
    {
        if ($changes === []) {
            return "Nenhuma diferença encontrada.\n";
        }
        $lines = [];
        foreach ($changes as $entry) {
            $path = $entry['path'] === '' ? '<root>' : $entry['path'];
            // Avoid newlines, tabs and ANSI escape characters in terminal reports.
            $path = preg_replace_callback('/[\\x00-\\x1F\\x7F]/',
                static fn (array $match): string => sprintf('\x%02X', ord($match[0])),
                $path);
            $lines[] = strtoupper($entry['op']) . ' ' . $path;
            if (array_key_exists('old', $entry)) {
                $lines[] = '  antes: ' . self::encode($entry['old']);
            }
            if (array_key_exists('value', $entry)) {
                $lines[] = '  depois: ' . self::encode($entry['value']);
            }
        }
        return implode("\n", $lines) . "\n";
    }

    /** @param list<array<string,mixed>> $changes */
    public static function asCsv(array $changes, bool $pathsOnly = false): string
    {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('Falha ao preparar CSV.');
        }
        try {
            fputcsv($stream, $pathsOnly ? ['operacao', 'caminho'] : ['operacao', 'caminho', 'antes', 'depois'], ',', '"', '');
            foreach ($changes as $entry) {
                $values = [
                    (string) $entry['op'],
                    (string) $entry['path'],
                ];
                if (!$pathsOnly) {
                    $values[] = array_key_exists('old', $entry) ? self::encode($entry['old']) : '';
                    $values[] = array_key_exists('value', $entry) ? self::encode($entry['value']) : '';
                }
                // Neutralize spreadsheet formulas even when preceded by whitespace.
                $safe = array_map(
                    static fn (string $cell): string =>
                        preg_match('/^[\x00-\x20\x7F]*[=+\-@]/', $cell) === 1 ? "'" . $cell : $cell,
                    $values
                );
                fputcsv($stream, $safe, ',', '"', '');
            }
            rewind($stream);
            $csv = stream_get_contents($stream);
            if ($csv === false) {
                throw new RuntimeException('Falha ao ler CSV.');
            }
            return $csv;
        } finally {
            fclose($stream);
        }
    }
}
