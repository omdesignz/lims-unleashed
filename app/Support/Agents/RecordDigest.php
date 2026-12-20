<?php

namespace App\Support\Agents;

/**
 * Leaves of a page what is worth reading: no buttons, no links to edit, no empty fields, no secrets,
 * and a length an agent can hold.
 */
class RecordDigest
{
    /** Parts of a page that only serve the screen. */
    private const SCREEN = ['links', 'abilities', 'permissions', 'can', 'fields', 'status_badge', 'badge', 'class', 'color', 'colour', 'icon', 'slideOverEdit', 'pivot', 'deleted', 'lab_id', 'created_at', 'updated_at', 'updated_by', 'workflow_revision', 'charts'];

    /** Never told to an agent, whatever page they are on. */
    private const SECRET = '/hash|token|secret|password|signature|recovery|two_factor|file_path|public_url|public_link|api_key/i';

    private const LONGEST_TEXT = 4000;

    private const LONGEST_LIST = 60;

    /** @param  array<string, mixed>  $row */
    public function row(array $row): array
    {
        $kept = [];
        foreach ($this->worth($row) as $key => $value) {
            if (is_array($value)) {
                $value = array_is_list($value) ? $this->listed($value) : $this->named($value);
            }
            if ($value !== null && $value !== []) {
                $kept[$key] = is_string($value) ? mb_strimwidth($value, 0, 400, '…') : $value;
            }
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $parts
     * @return array<string, mixed>
     */
    public function record(array $parts): array
    {
        return array_filter(array_map(fn (mixed $part): mixed => $this->deep($part, 0), $parts), fn (mixed $part): bool => $part !== null && $part !== []);
    }

    private function deep(mixed $value, int $depth): mixed
    {
        if (is_string($value)) {
            return str_starts_with($value, 'data:') ? null : mb_strimwidth($this->plain($value), 0, self::LONGEST_TEXT, '…');
        }
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            // Some lists run forwards and others backwards: both ends are kept and the gap is said.
            $left = count($value) - self::LONGEST_LIST;
            $half = intdiv(self::LONGEST_LIST, 2);
            $read = fn (array $items): array => array_values(array_filter(array_map(fn (mixed $item): mixed => $this->deep($item, $depth + 1), $items), fn (mixed $item): bool => $item !== null && $item !== []));

            return $left > 0
                ? ['first' => $read(array_slice($value, 0, $half)), 'omitted' => $left, 'last' => $read(array_slice($value, -$half))]
                : $read($value);
        }
        if ($depth > 5) {
            return $this->named($value);
        }
        if (isset($value['name'], $value['email'], $value['is_active'])) {
            // A colleague's account: who they are is enough, the rest is theirs.
            return array_intersect_key($value, ['id' => true, 'name' => true]);
        }

        return array_filter(array_map(fn (mixed $item): mixed => $this->deep($item, $depth + 1), $this->worth($value)), fn (mixed $item): bool => $item !== null && $item !== [] && $item !== '');
    }

    /** What was written in an editor, without the marks the editor puts around it. */
    private function plain(string $text): string
    {
        if (! preg_match('/<\/?(p|div|br|ul|ol|li|h[1-6]|table|tr|td|strong|em|span)\b[^>]*>/i', $text)) {
            return $text;
        }
        $lines = preg_replace('/<(br|\/p|\/div|\/li|\/h[1-6]|\/tr)\b[^>]*>/i', "\n", $text);

        return trim(preg_replace("/\s*\n\s*/", "\n", html_entity_decode(strip_tags($lines), ENT_QUOTES | ENT_HTML5)));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function worth(array $values): array
    {
        return array_filter($values, fn (mixed $value, string|int $key): bool => $value !== null && $value !== ''
            && ! in_array($key, self::SCREEN, true) && ! preg_match(self::SECRET, (string) $key)
            && ! preg_match('/^can(_|[A-Z])|_path$|capabilities$/', (string) $key) && ! (is_string($value) && str_starts_with($value, 'data:')), ARRAY_FILTER_USE_BOTH);
    }

    /** @param  list<mixed>  $items */
    private function listed(array $items): mixed
    {
        $plain = array_filter($items, is_scalar(...));
        if ($items === [] || count($plain) === count($items)) {
            return array_slice($items, 0, 20);
        }
        $names = array_values(array_filter(array_map(fn (mixed $item): mixed => is_array($item) ? $this->named($item, false) : null, $items)));

        return count($names) === count($items) && count($items) <= 10 ? $names : ['count' => count($items)];
    }

    /** @param  array<string, mixed>  $value */
    private function named(array $value, bool $otherwiseKeep = true): mixed
    {
        foreach (['label', 'name', 'reference', 'code', 'text', 'title'] as $key) {
            if (is_string($value[$key] ?? null) && $value[$key] !== '') {
                return $value[$key];
            }
        }

        return $otherwiseKeep ? array_filter($this->worth($value), is_scalar(...)) : null;
    }
}
