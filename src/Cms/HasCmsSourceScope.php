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

    public function withCmsSourceScope(array $input, string $action, string $module): self
    {
        $this->cmsEffectiveReads = false;
        $this->cmsSourceScope = new CmsSourceScope($this->db(), $input, $action, $module);
        $this->cmsPlatformBrowse = $this->cmsSourceScope->browse && SiteTemplateOverrides::available($this->db());
        return $this;
    }

    /** Space ID is resolved by the host from the authenticated tenant. */
    public function withTenantSpace(int $spaceId, array $input, string $action, string $module): self
    {
        $input['space_id'] = $spaceId;
        $this->cmsPlatformBrowse = false;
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
