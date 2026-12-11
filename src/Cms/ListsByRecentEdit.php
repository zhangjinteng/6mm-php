<?php

declare(strict_types=1);

namespace SixMm\Shared\Cms;

use Illuminate\Database\Query\Builder;

trait ListsByRecentEdit
{
    private bool $recentEditOrder = false;

    public function listingByRecentEdit(string $kind, array $input): array
    {
        $service = clone $this;
        $service->recentEditOrder = true;
        return $service->listing($kind, $input);
    }

    private function orderByRecentEdit(Builder $query, ?string $parent = null): void
    {
        if ($parent === null) {
            $query->orderByDesc('updated_at');
            return;
        }

        // A child's edit moves its root group; siblings use their own edit times.
        $query->orderByRaw("CASE WHEN ({$parent}) IS NULL
            THEN MAX(categories.updated_at) OVER (PARTITION BY COALESCE(({$parent}), categories.id))
            ELSE categories.updated_at END DESC");
    }
}
