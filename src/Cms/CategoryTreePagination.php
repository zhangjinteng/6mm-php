<?php

declare(strict_types=1);

namespace SixMm\Shared\Cms;

use Illuminate\Database\Query\Builder;

/** Page root categories without splitting their children across pages. */
final class CategoryTreePagination
{
    public static function paginate(Builder $matches, Builder $rows, array $params, callable $serialize, bool $recentFirst = false, string $categoryTable = 'cms.categories'): array
    {
        $rootIds = (clone $matches)->reorder()->selectRaw('COALESCE(parent_id, id)');
        $roots = (clone $rows)->whereNull('parent_id')->whereIn('id', $rootIds);
        $count = (clone $roots)->count();
        if ($recentFirst) {
            $roots->orderByRaw('(SELECT MAX(member.updated_at) FROM '.$categoryTable.' member
                WHERE member.space_id = categories.space_id AND member.module = categories.module
                  AND member.deleted_at IS NULL AND (member.id = categories.id OR member.parent_id = categories.id)) DESC');
        }
        $page = $roots->orderBy('sort_order')->orderByDesc('id')
            ->forPage((int) ($params['page_no'] ?? 1), (int) ($params['page_size'] ?? 20))->get();
        if ($page->isEmpty()) return ['lists' => [], 'count' => $count];

        // Both queries retain the same tenant/source scope and exclude deleted categories.
        $children = (clone $rows)->whereIn('parent_id', $page->pluck('id')->all())
            ->orderBy('sort_order')->orderByDesc('id')->get()->groupBy('parent_id');
        $result = [];
        foreach ($page as $root) {
            $result[] = $serialize($root);
            foreach ($children->get($root->id, []) as $child) $result[] = $serialize($child);
        }
        return ['lists' => $result, 'count' => $count];
    }
}
