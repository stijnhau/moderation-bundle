<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Query;

/**
 * One page of a listing. The requested page is clamped to 1..totalPages,
 * so `page` is the page actually shown.
 *
 * @template T
 */
final readonly class Page
{
    /**
     * @param list<T> $items
     */
    public function __construct(
        public array $items,
        public int $page,
        public int $totalPages,
        public int $totalItems,
    ) {
    }

    public static function clamp(int $requested, int $totalItems, int $perPage): int
    {
        return max(1, min(self::lastPage($totalItems, $perPage), $requested));
    }

    public static function lastPage(int $totalItems, int $perPage): int
    {
        return max(1, (int) ceil($totalItems / $perPage));
    }
}
