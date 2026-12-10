<?php

declare(strict_types=1);

namespace SixMm\Shared\Cms;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

/** Read-side category IDs for platform browsing; writes still use physical IDs. */
final class PlatformCategoryBrowse
{
    public function __construct(private Connection $db, private array $spaces, private string $module) {}

    public function rows(bool $tree): Builder
    {
        $sites = $this->siteCategories();
        $visible = (clone $sites)->whereColumn('effective.space_id', 'effective.storage_space_id');
        $context = $tree
            ? (clone $visible)->select('effective.parent_id')->whereNull('parent.local_category_id')
            : (clone $sites)->where('own.state', 'reference')->select('own.template_category_id');

        return $this->db->table('cms.categories as categories')
            ->leftJoinSub($visible->select('effective.storage_id')->selectRaw(
                'coalesce(parent.local_category_id, effective.parent_id) as browse_parent_id'
            ), 'site_tree', 'site_tree.storage_id', '=', 'categories.id')
            ->where(function (Builder $query) use ($context): void {
                $query->whereNotNull('site_tree.storage_id')
                    ->orWhere(function (Builder $query) use ($context): void {
                        $query->whereIn('categories.space_id', $this->db->table('cms.spaces')
                            ->where('space_type', 'template')->where('template_key', 'default')->select('id'))
                            ->where(fn (Builder $query) => $query
                                ->whereIn('categories.space_id', $this->spaces)
                                ->orWhereIn('categories.id', $context));
                    });
            });
    }

    public function physicalIds(int|Expression $categoryId, bool $descendants): Builder
    {
        $siteIds = $this->siteCategories()->selectRaw('coalesce(own.local_category_id, effective.storage_id)')
            ->where(function (Builder $query) use ($categoryId, $descendants): void {
                $query->where('effective.storage_id', $categoryId)
                    ->orWhere('own.local_category_id', $categoryId);
                if ($descendants) {
                    $query->orWhere($this->db->raw('coalesce(parent.local_category_id, effective.parent_id)'), $categoryId);
                }
            });

        return $this->db->table('cms.categories as physical')->select('physical.id')
            ->where('physical.module', $this->module)->whereIn('physical.space_id', $this->spaces)
            ->whereNull('physical.deleted_at')
            ->where(function (Builder $query) use ($categoryId, $descendants, $siteIds): void {
                $query->whereIn('physical.id', $siteIds)
                    ->orWhere(function (Builder $query) use ($categoryId, $descendants): void {
                        $query->whereIn('physical.space_id', $this->db->table('cms.spaces')
                            ->where('space_type', 'template')->where('template_key', 'default')->select('id'))
                            ->where(function (Builder $query) use ($categoryId, $descendants): void {
                                $query->where('physical.id', $categoryId);
                                if ($descendants) $query->orWhere('physical.parent_id', $categoryId);
                            });
                    });
            });
    }

    public function parentExpression(): string
    {
        return 'CASE WHEN site_tree.storage_id IS NOT NULL THEN site_tree.browse_parent_id ELSE categories.parent_id END';
    }

    private function siteCategories(): Builder
    {
        // A local override keeps its own identity; a reference resolves to the actual template row.
        return $this->db->table('cms.effective_categories as effective')
            ->leftJoin('cms.site_template_overrides as own', fn ($join) => $join
                ->on('own.site_space_id', '=', 'effective.space_id')
                ->on('own.template_category_id', '=', 'effective.id'))
            ->leftJoin('cms.site_template_overrides as parent', fn ($join) => $join
                ->on('parent.site_space_id', '=', 'effective.space_id')
                ->on('parent.template_category_id', '=', 'effective.parent_id')
                ->where('parent.state', 'overridden'))
            ->where('effective.module', $this->module)
            ->whereIntegerInRaw('effective.space_id', $this->spaces);
    }
}
