<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

class DoorSearch
{
    /**
     * Extract search term variants for door/room numbers ("no_pintu" / "room_number").
     *
     * @return array{like: string[], exact: string[]}
     */
    public static function terms(string $search): array
    {
        $raw = trim((string) (preg_replace('/\s+/', ' ', $search) ?? ''));
        if ($raw === '') {
            return ['like' => [], 'exact' => []];
        }

        $like = [$raw];
        $exact = [];

        $hasDoorPrefix = false;
        $core = preg_replace(
            '/^(?:(?:nomor|no\.?)\s*(?:pintu|kamar|unit)|pintu|kamar|kmr|unit|nomor|no\.?)\s*[:#-]?\s*/iu',
            '',
            $raw,
            -1,
            $count
        );
        $core = trim((string) $core);

        if ($count > 0 && $core !== '') {
            $hasDoorPrefix = true;
            $like[] = $core;
        } else {
            $core = $raw;
        }

        if (mb_strlen($core) <= 12 && preg_match('/^([a-zA-Z]{0,4})[-_\s]?0*(\d{1,4})([a-zA-Z]?)$/', $core, $m)) {
            $prefix = $m[1];
            $rawDigits = preg_replace('/^([a-zA-Z]{0,4})[-_\s]?/', '', $core) ?? '';
            $rawDigitsOnly = preg_replace('/[a-zA-Z]/', '', $rawDigits) ?? '';
            $num = ltrim($m[2], '0');
            if ($num === '') {
                $num = '0';
            }
            $suffix = $m[3];
            $padded2 = str_pad($num, 2, '0', STR_PAD_LEFT);
            $padded3 = str_pad($num, 3, '0', STR_PAD_LEFT);
            $hasLeadingZeros = strlen($rawDigitsOnly) > strlen($num);

            if ($prefix !== '') {
                if ($hasLeadingZeros) {
                    // User searched padded form (e.g. P01): keep P01/P001 substring matching without letting P1 match P10.
                    $like[] = $prefix . $padded2 . $suffix;
                    $like[] = $prefix . $padded3 . $suffix;
                    $like[] = $prefix . '-' . $padded2 . $suffix;
                    $like[] = $prefix . ' ' . $padded2 . $suffix;
                    $exact[] = $prefix . $num . $suffix;
                    $exact[] = $prefix . '-' . $num . $suffix;
                    $exact[] = $prefix . ' ' . $num . $suffix;
                } else {
                    $like[] = $prefix . $num . $suffix;
                    $like[] = $prefix . $padded2 . $suffix;
                    $like[] = $prefix . $padded3 . $suffix;
                    $like[] = $prefix . '-' . $num . $suffix;
                    $like[] = $prefix . '-' . $padded2 . $suffix;
                    $like[] = $prefix . ' ' . $num . $suffix;
                    $like[] = $prefix . ' ' . $padded2 . $suffix;
                }
            } else {
                if ($hasLeadingZeros) {
                    $like[] = $padded2 . $suffix;
                    $like[] = 'P' . $padded2 . $suffix;
                    $like[] = 'P-' . $padded2 . $suffix;
                    $exact[] = $num . $suffix;
                } else {
                    $like[] = $num . $suffix;
                    if (strlen($num) === 1) {
                        $like[] = $padded2 . $suffix;
                    }
                    if ($hasDoorPrefix) {
                        $like[] = 'P' . $padded2 . $suffix;
                        $like[] = 'P-' . $padded2 . $suffix;
                        $exact[] = 'P' . $num . $suffix;
                    }
                }
            }
        }

        return [
            'like' => self::dedupe($like),
            'exact' => self::dedupe($exact),
        ];
    }

    /**
     * Apply flexible door/room search constraint inside a Room query builder.
     */
    public static function applyRoomConstraint(
        Builder $query,
        string $search,
        bool $includeProperty = false,
        bool $includeOwner = false,
        bool $includeDescription = false
    ): Builder {
        $terms = self::terms($search);
        if (empty($terms['like']) && empty($terms['exact'])) {
            return $query;
        }

        $query->where(function (Builder $q) use ($terms, $search, $includeProperty, $includeOwner, $includeDescription) {
            foreach ($terms['like'] as $term) {
                $pattern = '%' . mb_strtolower($term) . '%';
                $q->orWhereRaw('LOWER(room_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$pattern]);
            }

            foreach ($terms['exact'] as $term) {
                $lower = mb_strtolower($term);
                $kamarLower = 'kamar ' . $lower;
                $q->orWhereRaw('LOWER(room_number) = ?', [$lower])
                    ->orWhereRaw('LOWER(name) = ?', [$lower])
                    ->orWhereRaw('LOWER(name) = ?', [$kamarLower]);
            }

            if ($includeDescription) {
                $rawPattern = '%' . mb_strtolower(trim($search)) . '%';
                $q->orWhereRaw('LOWER(COALESCE(description, "")) LIKE ?', [$rawPattern]);
            }

            if ($includeProperty) {
                $rawPattern = '%' . mb_strtolower(trim($search)) . '%';
                $q->orWhereHas('property', function (Builder $pq) use ($rawPattern) {
                    $pq->whereRaw('LOWER(name) LIKE ?', [$rawPattern])
                        ->orWhereRaw('LOWER(COALESCE(city, "")) LIKE ?', [$rawPattern]);
                });
            }

            if ($includeOwner) {
                $rawPattern = '%' . mb_strtolower(trim($search)) . '%';
                $q->orWhereHas('owner', function (Builder $oq) use ($rawPattern) {
                    $oq->whereRaw('LOWER(name) LIKE ?', [$rawPattern]);
                });
            }
        });

        return $query;
    }

    /**
     * Apply door/unit constraint on a plain string column (e.g. public_complaints.room_number).
     */
    public static function applyColumnConstraint(Builder $query, string $column, string $search): Builder
    {
        $terms = self::terms($search);
        if (empty($terms['like']) && empty($terms['exact'])) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($terms, $column) {
            foreach ($terms['like'] as $term) {
                $q->orWhereRaw("LOWER(COALESCE({$column}, '')) LIKE ?", ['%' . mb_strtolower($term) . '%']);
            }
            foreach ($terms['exact'] as $term) {
                $q->orWhereRaw("LOWER(COALESCE({$column}, '')) = ?", [mb_strtolower($term)]);
            }
        });
    }

    /**
     * Check if any candidate text matches the door/room search expression in memory.
     */
    public static function matches(string $haystack, string $search): bool
    {
        $normalizedHaystack = trim(mb_strtolower($haystack));
        if ($normalizedHaystack === '') {
            return false;
        }

        $terms = self::terms($search);
        foreach ($terms['like'] as $term) {
            if (str_contains($normalizedHaystack, mb_strtolower($term))) {
                return true;
            }
        }

        if (!empty($terms['exact'])) {
            $tokens = preg_split('/[\s,|\/]+/', $normalizedHaystack) ?: [];
            foreach ($terms['exact'] as $term) {
                $lower = mb_strtolower($term);
                if ($normalizedHaystack === $lower || in_array($lower, $tokens, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param string[] $values
     * @return string[]
     */
    private static function dedupe(array $values): array
    {
        $unique = [];
        $seen = [];

        foreach ($values as $value) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                continue;
            }
            $key = mb_strtolower($trimmed);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $unique[] = $trimmed;
            }
        }

        return $unique;
    }
}
