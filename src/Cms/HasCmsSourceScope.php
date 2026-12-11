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

    private function browseCategoryCount(string $module): Builder
    {
        $ids = $this->platformCategoryBrowse->physicalIds($this->db()->raw('categories.id'), $module !== 'academy');
        $contents = $this->scoped('contents', $this->space())->selectRaw('count(*)');
        if ($module !== 'academy') return $contents->whereIn('contents.category_id', $ids);

        // Both the legacy course category and topic links use these same inherited IDs.
        // Materialize them once for this category, outside the scan of individual courses.
        $db = $this->db();
        $count = $this->filterCourseCategories($contents, $db->table('category_ids')->select('id'));
        return $db->query()->selectRaw(
            '(WITH category_ids AS MATERIALIZED ('.$ids->toSql().') '.$count->toSql().')',
            array_merge($ids->getBindings(), $count->getBindings())
        );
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
