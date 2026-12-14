<?php

declare(strict_types=1);

namespace SixMm\Shared\Cms;

use Illuminate\Database\Query\Builder;

trait HasCmsSourceScope
{
    private ?CmsSourceScope $cmsSourceScope = null;
    private ?object $cmsPublishingSpace = null;
    private bool $cmsEffectiveReads = false;
    private bool $cmsPlatformBrowse = false;
    private ?PlatformCategoryBrowse $platformCategoryBrowse = null;

    public function withCmsSourceScope(array $input, string $action, string $module): self
    {
        $this->cmsEffectiveReads = false;
        $this->cmsSourceScope = new CmsSourceScope($this->db(), $input, $action, $module);
        $this->cmsPlatformBrowse = $this->cmsSourceScope->browse && SiteTemplateOverrides::available($this->db());
        $this->platformCategoryBrowse = $this->cmsPlatformBrowse && in_array($module, ['news', 'academy', 'help', 'announcement'], true)
            ? new PlatformCategoryBrowse($this->db(), $this->cmsSourceScope->ids(), $module) : null;
        return $this;
    }

    /** Space ID is resolved by the host from the authenticated tenant. */
    public function withTenantSpace(int $spaceId, array $input, string $action, string $module): self
    {
        $input['space_id'] = $spaceId;
        $this->cmsPlatformBrowse = false;
        $this->platformCategoryBrowse = null;
        unset($input['cms_source_type'], $input['cms_tenant_id']);
        $this->cmsEffectiveReads = in_array($module, ['news', 'academy', 'help', 'announcement'], true)
            && in_array($action, ['categories', 'articles', 'courses', 'metadata', 'categoryDetail', 'articleDetail', 'courseDetail'], true)
            && SiteTemplateOverrides::available($this->db());
        // The view, rather than the physical row owner, validates inherited IDs for site reads.
        $this->cmsSourceScope = new CmsSourceScope($this->db(), $input, $this->cmsEffectiveReads ? 'listing' : $action, $module, [$spaceId]);
        return $this;
    }

    private function cmsReadTable(string $table): string
    {
        return 'cms.'.($this->cmsEffectiveReads ? 'effective_' : '').$table;
    }

    private function browseCategories(?object $space, string $module, bool $tree): Builder
    {
        return $this->platformCategoryBrowse
            ? $this->platformCategoryBrowse->rows($tree)->where('module', $module)->whereNull('deleted_at')
            : $this->scoped('categories', $space);
    }

    private function browseCategoryParent(): string
    {
        return $this->platformCategoryBrowse?->parentExpression() ?? 'categories.parent_id';
    }

    private function listTreeCategories(Builder $matches, ?object $space, string $module, array $params, bool $recentFirst): array
    {
        $rootPaging = ($params['category_paging'] ?? null) === 'roots';
        $rows = $rootPaging ? $this->browseCategories($space, $module, true) : clone $matches;
        $parent = $this->browseCategoryParent();
        $rows->select('categories.*')->selectRaw($parent.' as parent_id');
        if ($rootPaging) {
            // Keep counts out of the root total, root page and child queries. Load them once for the whole page.
            $page = CategoryTreePagination::paginate($matches, $rows, $params, static fn (object $row): object => $row,
                $recentFirst, $this->cmsReadTable('categories'), $parent);
        } else {
            $count = $matches->count();
            if ($recentFirst) $this->orderByRecentEdit($rows, $parent);
            $page = ['lists' => $rows->orderBy('sort_order')->orderByDesc('id')
                ->forPage((int) ($params['page_no'] ?? 1), (int) ($params['page_size'] ?? 20))->get()->all(), 'count' => $count];
        }
        $this->addCategoryCounts($page['lists'], $space, $module);
        $page['lists'] = array_map(fn (object $row): array => $this->row($row), $page['lists']);
        return $page;
    }

    /** Count scoped content once per displayed category, without a correlated scan for every row. */
    private function addCategoryCounts(array $rows, ?object $space, string $module): void
    {
        if (!$rows) return;
        $academy = $module === 'academy';
        $counts = $this->categoryCounts(array_column($rows, 'id'), $space, $academy);
        $byCategory = [];
        foreach ($counts as $count) {
            $byCategory[$count->owner_id ?? 0][$count->display_id] = (int) $count->amount;
        }
        $alias = $academy ? 'course_count' : $module.'_count';
        foreach ($rows as $row) {
            $owner = $this->platformCategoryBrowse ? 0 : $row->space_id;
            $row->{$alias} = $byCategory[$owner][$row->id] ?? 0;
        }
    }

    private function categoryCounts(array $categoryIds, ?object $space, bool $academy): iterable
    {
        $db = $this->db();
        $items = $this->scoped('contents', $space)->select('space_id', 'id', 'category_id');
        if ($academy) {
            // A course can have both a legacy category and additional topics, including the same one.
            $links = $db->table($this->cmsReadTable('content_categories'))
                ->whereIntegerInRaw('space_id', $this->cmsSourceScope?->ids() ?? [$space->id ?? -1])
                ->select('space_id', 'content_id', 'category_id');
            if ($this->cmsEffectiveReads) {
                $categories = $this->scoped('categories', $space)->select('space_id', 'id')
                    ->whereIntegerInRaw('id', $categoryIds);
                return $this->tenantAcademyCounts($items, $links, $categories);
            }
            $linked = $db->query()->fromSub(clone $items, 'course')
                ->joinSub($links, 'topic', fn ($join) => $join->on('topic.space_id', '=', 'course.space_id')
                    ->on('topic.content_id', '=', 'course.id'))
                ->select('course.space_id', 'course.id', 'topic.category_id');
            $items->unionAll($linked);
        }

        if ($this->platformCategoryBrowse) {
            $mapping = $this->platformCategoryBrowse->categoryMappings(!$academy);
        } else {
            $parent = $academy ? '' : ', (categories.parent_id)';
            $mapping = $this->scoped('categories', $space)
                ->crossJoin($db->raw("lateral (values (categories.id){$parent}) shown(display_id)"))
                ->whereNotNull('shown.display_id')
                ->select('categories.space_id as owner_id', 'categories.id as physical_id', 'shown.display_id');
        }

        $counts = $db->query()->fromSub($items, 'item')
            ->joinSub($mapping, 'mapped', function ($join): void {
                $join->on('mapped.physical_id', '=', 'item.category_id');
                // A platform-scoped course can point directly to a template category.
                // Effective IDs on a tenant, however, are unique only within its space.
                if (!$this->platformCategoryBrowse) $join->on('mapped.owner_id', '=', 'item.space_id');
            })
            ->whereIntegerInRaw('mapped.display_id', $categoryIds)
            ->select('mapped.display_id')->groupBy('mapped.display_id')
            ->selectRaw('count(distinct (item.space_id, item.id)) as amount');
        // Platform rows aggregate physical IDs across the allowed spaces. Site rows stay in one space.
        if (!$this->platformCategoryBrowse) {
            $counts->addSelect('mapped.owner_id')->groupBy('mapped.owner_id');
        }
        return $counts->get();
    }

    private function tenantAcademyCounts(Builder $courses, Builder $links, Builder $categories): array
    {
        // Expand each effective view once, after applying the authenticated space and page filters.
        // Keep the effective IDs: an inherited course and a local topic can have different storage owners.
        return $this->db()->select(<<<SQL
            WITH courses AS MATERIALIZED ({$courses->toSql()}),
                 links AS MATERIALIZED ({$links->toSql()}),
                 topics AS MATERIALIZED ({$categories->toSql()}),
                 edges AS (
                     SELECT space_id, id, category_id FROM courses
                     UNION ALL
                     SELECT c.space_id, c.id, l.category_id
                     FROM courses c JOIN links l ON l.space_id = c.space_id AND l.content_id = c.id
                 )
            SELECT t.space_id AS owner_id, t.id AS display_id, count(DISTINCT (e.space_id, e.id)) AS amount
            FROM topics t JOIN edges e ON e.space_id = t.space_id AND e.category_id = t.id
            GROUP BY t.space_id, t.id
            SQL, [...$courses->getBindings(), ...$links->getBindings(), ...$categories->getBindings()]);
    }

    private function browseCategoryMetadata(?object $space, string $module): Builder
    {
        if ($this->platformCategoryBrowse && $this->cmsSourceScope?->selected !== null) {
            // The platform editor requests physical IDs for the selected storage space.
            return $this->scoped('categories', $space)->selectRaw('categories.parent_id as parent_id');
        }
        return $this->browseCategories($space, $module, false)->selectRaw($this->browseCategoryParent().' as parent_id');
    }

    private function listingCategory(?object $space, string $module, int $id): object
    {
        if (!$this->platformCategoryBrowse) return $this->category($space, $id);
        $category = $this->browseCategories($space, $module, false)->where('categories.id', $id)
            ->select('categories.*')->selectRaw($this->browseCategoryParent().' as parent_id')->first();
        if (!$category) $this->fail('分类不存在或不属于当前内容范围');
        return $category;
    }

    private function cmsEntityQuery(string $table): Builder
    {
        $query = $this->db()->table($this->cmsReadTable($table).' as '.$table);
        if ($this->cmsPlatformBrowse) {
            $column = $table === 'categories' ? 'local_category_id' : 'local_content_id';
            $query->whereNotExists(fn (Builder $q) => $q->from('cms.site_template_overrides')
                ->whereColumn($column, $table.'.id')->whereColumn('site_space_id', $table.'.space_id')
                ->whereIn('state', ['reference', 'hidden']));
        }
        return $query;
    }

    private function scheduledSiteContents(?object $space): Builder
    {
        $query = $this->scoped('contents', $space);
        if (($space->space_type ?? null) === 'site' && SiteTemplateOverrides::available($this->db())) {
            $query->whereIn('id', $this->db()->table('cms.effective_contents')->where([
                'space_id'=>$space->id, 'storage_space_id'=>$space->id,
            ])->select('storage_id'));
        }
        return $query;
    }

    private function cmsSourceRow(array $row): array
    {
        if (isset($row['storage_space_id'])) {
            $row['template_inherited'] = (int) $row['storage_space_id'] !== (int) $row['space_id'];
            unset($row['storage_space_id'], $row['storage_id'], $row['interaction_id']);
        }
        return $this->cmsSourceScope?->metadata($row) ?? $row;
    }

    private function cmsSourceOptions(): array
    {
        return $this->cmsSourceScope?->options() ?? [];
    }
}
