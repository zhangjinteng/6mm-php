<?php

declare(strict_types=1);

namespace SixMm\Shared\Cms;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HelpService
{
    use HasCmsSourceScope, HasCategoryImage;
    use ListsByRecentEdit;

    public static function identityRules(bool $edit): array
    {
        return [
            'id' => $edit ? 'required|integer|min:1' : 'prohibited',
            'row_version' => $edit ? 'required|integer|min:1' : 'prohibited',
            'space_id' => 'prohibited', 'module' => 'prohibited',
        ];
    }

    public static function categoryRules(bool $edit): array
    {
        return self::identityRules($edit) + [
            'name' => 'required|string|max:120', 'parent_id' => 'nullable|integer|min:1',
            'show_on_vip_page' => 'sometimes|boolean',
            'image_media_id' => 'sometimes|nullable|integer|min:1',
            'icon_key' => ['nullable', 'string', 'max:128', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_:-]*$/D'],
            'sort_order' => 'required|integer|between:0,2147483647', 'is_enabled' => 'required|boolean',
        ];
    }

    public static function articleRules(bool $edit): array
    {
        return self::identityRules($edit) + [
            'title' => 'required|string|max:255', 'category_id' => 'nullable|integer|min:1',
            'summary' => 'nullable|string|max:10000', 'body_html' => 'nullable|string|max:1000000',
            'seo_description' => 'nullable|string|max:2000', 'cover_url' => 'nullable|string|max:2048',
            'content_source' => 'nullable|string|max:160', 'author_name' => 'nullable|string|max:120',
            'sort_order' => 'required|integer|between:0,2147483647', 'is_enabled' => 'required|boolean',
            'publish_status' => 'required|in:draft,scheduled,published',
            'search_keywords' => 'nullable|string|max:2000',
            'helpful_enabled' => 'sometimes|boolean',
            'related_content_ids' => 'sometimes|array|max:20',
            'related_content_ids.*' => 'required|integer|min:1|distinct',
            'scheduled_at' => ['nullable', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D'],
        ];
    }

    private function db(): Connection
    {
        return DB::connection('pgsql');
    }

    private function space(): ?object
    {
        if ($this->cmsPublishingSpace !== null) return $this->cmsPublishingSpace;
        if ($this->cmsSourceScope?->selected !== null) return $this->cmsSourceScope->selected;
        return $this->db()->table('cms.spaces')->where('space_type', 'template')
            ->where('template_key', 'default')->first();
    }

    private function scoped(string $table, ?object $space): Builder
    {
        $query = $this->cmsEntityQuery($table)->where('module', 'help')->whereNull('deleted_at');
        return $this->cmsSourceScope?->browse
            ? $this->cmsSourceScope->apply($query)
            : $query->where('space_id', $space->id ?? -1);
    }

    private function fail(string $message): void
    {
        throw ValidationException::withMessages(['help' => $message]);
    }

    private function audit(array $actor, bool $create = false): array
    {
        $data = ['updated_at' => now(), 'updated_by_type' => $actor['type'] ?? 'platform',
            'updated_by_id' => $actor['id'], 'updated_by_name' => $actor['name']];
        return $create ? $data + ['created_at' => now(), 'created_by_type' => $actor['type'] ?? 'platform',
            'created_by_id' => $actor['id']] : $data;
    }

    private function mutate(array $actor, callable $callback): array
    {
        return $this->db()->transaction(function () use ($actor, $callback): array {
            // Same lock as Academy: protects creation of the shared default template.
            // Lock ordering is always advisory lock -> space -> category/content.
            $this->db()->select('SELECT pg_advisory_xact_lock(60428, 1)');
            $space = $this->space();
            if (!$space) {
                $id = $this->db()->table('cms.spaces')->insertGetId([
                    'space_type' => 'template', 'template_key' => 'default', 'name' => '平台默认内容模板',
                ] + $this->audit($actor, true));
                $space = $this->db()->table('cms.spaces')->where('id', $id)->first();
            }
            $space = $this->db()->table('cms.spaces')->where('id', $space->id)->lockForUpdate()->first();
            if (!$space->is_enabled) {
                $this->fail('内容模板空间已停用');
            }
            $result = $callback($space);
            $this->db()->table('cms.spaces')->where('id', $space->id)->update([
                'revision' => $space->revision + 1,
            ] + $this->audit($actor));
            return $result;
        });
    }

    private function row(object $row): array
    {
        $data = (array) $row;
        foreach (['id', 'space_id', 'parent_id', 'category_id', 'row_version'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = (string) $data[$key];
            }
        }
        foreach (['created_at', 'updated_at', 'scheduled_at', 'published_at', 'deleted_at'] as $key) {
            if (!empty($data[$key])) {
                $data[$key] = CarbonImmutable::parse($data[$key])->utc()->toISOString();
            }
        }
        return $this->cmsSourceRow($data);
    }

    public function metadata(): array
    {
        $space = $this->space();
        $categories = $this->browseCategoryMetadata($space, 'help')
            ->addSelect(['id', 'name', 'is_enabled', 'sort_order'])
            ->orderBy('sort_order')->orderBy('id')->get()->keyBy('id');
        return [
            'source_locale' => $space->source_locale ?? 'zh-CN',
            'cms_source_options' => $this->cmsSourceOptions(),
            'statistics_scope' => 'template',
            'category_image_presets' => $this->categoryImagePresets(HelpCategoryImages::PRESETS),
            'categories' => $categories->map(function (object $category) use ($categories): array {
                $parent = $category->parent_id ? $categories->get($category->parent_id) : null;
                return $this->row($category) + [
                    'effective_enabled' => $category->is_enabled && (!$category->parent_id || ($parent && $parent->is_enabled)),
                ];
            })->values()->all(),
        ];
    }

    public function listing(string $kind, array $input): array
    {
        $table = $this->table($kind);
        $p = Validator::make($input, [
            'page_no' => 'sometimes|integer|between:1,1000000', 'page_size' => 'sometimes|integer|between:1,100',
            'category_paging' => 'sometimes|in:roots',
            'code' => 'nullable|string|max:64', 'keyword' => 'nullable|string|max:255',
            'is_enabled' => 'nullable|boolean', 'category_id' => 'nullable|integer|min:1',
            'parent_id' => 'nullable|integer|min:1', 'publish_status' => 'nullable|in:draft,scheduled,published',
            'published_from' => 'nullable|date', 'published_to' => 'nullable|date|after_or_equal:published_from',
        ])->validate();
        $space = $this->space();
        $query = $kind === 'categories' ? $this->browseCategories($space, 'help', true) : $this->scoped($table, $space);
        $parentExpression = $this->browseCategoryParent();
        foreach (['code' => 'code', 'keyword' => $kind === 'articles' ? 'title' : 'name'] as $inputKey => $column) {
            if (!empty($p[$inputKey])) {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($p[$inputKey]));
                $query->where($column, 'ilike', '%'.$term.'%');
            }
        }
        if (isset($p['is_enabled'])) {
            $query->where('is_enabled', (bool) $p['is_enabled']);
        }
        if ($kind === 'articles') {
            if (!empty($p['category_id'])) {
                $category = $this->listingCategory($space, 'help', (int) $p['category_id']);
                if (!empty($p['parent_id']) && (int) $category->parent_id !== (int) $p['parent_id']) {
                    $this->fail('一级与二级分类不匹配');
                }
                $query->whereIn('category_id', $this->categoryIds($space, $category));
            } elseif (!empty($p['parent_id'])) {
                $parent = $this->listingCategory($space, 'help', (int) $p['parent_id']);
                if ($parent->parent_id !== null) {
                    $this->fail('一级分类必须选择根分类');
                }
                $query->whereIn('category_id', $this->categoryIds($space, $parent));
            }
            if (!empty($p['publish_status'])) {
                $query->where('publish_status', $p['publish_status']);
            }
            if (!empty($p['published_from'])) {
                $query->whereRaw('coalesce(published_at, scheduled_at) >= ?', [$p['published_from']]);
            }
            if (!empty($p['published_to'])) {
                $query->whereRaw('coalesce(published_at, scheduled_at) <= ?', [$p['published_to']]);
            }
        } elseif (!empty($p['parent_id'])) {
            $query->where($this->db()->raw($parentExpression), $p['parent_id']);
        }
        $rootPaging = $kind === 'categories' && ($p['category_paging'] ?? null) === 'roots';
        $matches = clone $query;
        $count = $rootPaging ? 0 : (clone $query)->count();
        if ($rootPaging) $query = $this->browseCategories($space, 'help', true);
        // A single correlated count, not one additional query per category.
        if ($kind === 'categories') {
            $query->select('categories.*')->selectRaw($parentExpression.' as parent_id');
            if ($this->platformCategoryBrowse) {
                $query->selectSub($this->browseCategoryCount('help'), 'help_count');
            } else {
                $query->selectRaw("(SELECT count(*) FROM {$this->cmsReadTable('contents')} c
                WHERE c.space_id = categories.space_id AND c.module = 'help' AND c.deleted_at IS NULL
                AND (c.category_id = categories.id OR c.category_id IN
                    (SELECT child.id FROM {$this->cmsReadTable('categories')} child WHERE child.space_id = categories.space_id
                     AND child.module = 'help' AND child.parent_id = categories.id AND child.deleted_at IS NULL))) AS help_count");
            }
        } else {
            // A template has no player traffic. A site article with no interactions has zero counts.
            $siteSpaces = $this->db()->table('cms.spaces')->where('space_type', 'site')->select('id as site_space_id');
            $query->leftJoinSub($siteSpaces, 'site', 'site.site_space_id', '=', 'contents.space_id');
            $interactionId = $this->cmsEffectiveReads ? 'contents.interaction_id' : 'contents.id';
            $query->select(['id', 'space_id', 'code', 'category_id', 'title', 'sort_order', 'publish_status',
                'is_enabled', 'published_at', 'scheduled_at', 'created_by_type', 'created_by_id', 'updated_by_name', 'updated_at', 'row_version'])
                ->selectRaw("CASE WHEN site.site_space_id IS NOT NULL THEN
                    (SELECT COALESCE(SUM(s.view_count), 0) FROM cms.content_daily_stats s
                     WHERE s.space_id = site.site_space_id AND s.content_id = {$interactionId})
                    END AS view_count")
                ->selectRaw("CASE WHEN site.site_space_id IS NOT NULL THEN
                    (SELECT COUNT(*) FROM cms.content_votes v WHERE v.space_id = site.site_space_id
                     AND v.content_id = {$interactionId} AND v.module = contents.module)
                    END AS vote_count")
                ->selectRaw("(SELECT ROUND(100 * AVG(v.is_helpful::int), 1) FROM cms.content_votes v
                    WHERE v.space_id = site.site_space_id AND v.content_id = {$interactionId}
                      AND v.module = contents.module) AS helpful_rate");
        }
        if ($rootPaging) return CategoryTreePagination::paginate($matches, $query, $p, fn (object $row): array => $this->row($row),
            $this->recentEditOrder, $this->cmsReadTable('categories'), $parentExpression);
        if ($this->recentEditOrder) $this->orderByRecentEdit($query, $kind === 'categories' ? $parentExpression : null);
        return [
            'lists' => $query->orderBy('sort_order')->orderByDesc('id')
                ->forPage((int) ($p['page_no'] ?? 1), (int) ($p['page_size'] ?? 20))
                ->get()->map(fn (object $row): array => $this->row($row))->all(),
            'count' => $count,
        ];
    }

    private function table(string $kind): string
    {
        if (!in_array($kind, ['categories', 'articles'], true)) {
            $this->fail('不支持的文章数据类型');
        }
        return $kind === 'categories' ? 'categories' : 'contents';
    }

    private function category(?object $space, int $id): object
    {
        $category = $this->scoped('categories', $space)->where('id', $id)->first();
        if (!$category) {
            $this->fail('分类不存在或不属于当前文章模板');
        }
        return $category;
    }

    private function categoryIds(?object $space, object $category): array|Builder
    {
        if ($this->platformCategoryBrowse) {
            return $this->platformCategoryBrowse->physicalIds((int) $category->id, $category->parent_id === null);
        }
        $ids = [$category->id];
        if ($category->parent_id === null) {
            $ids = array_merge($ids, $this->scoped('categories', $space)->where('parent_id', $category->id)->pluck('id')->all());
        }
        return $ids;
    }

    public function detail(string $kind, int $id): array
    {
        $row = $this->scoped($this->table($kind), $this->space())->where('id', $id)->first();
        if (!$row) {
            $this->fail('记录不存在或不在当前文章模板范围内');
        }
        $result = $this->row($row);
        if ($kind === 'categories') {
            return $this->categoryImage($result, (int) ($row->storage_id ?? $id), 'cms.help', $result['template_inherited'] ?? false);
        }
        if ($kind === 'articles') {
            $result['related_articles'] = $this->db()->table($this->cmsReadTable('content_links').' as l')
                ->join($this->cmsReadTable('contents').' as c', 'c.id', '=', 'l.related_content_id')
                ->where('l.space_id', $row->space_id)->where('l.module', 'help')->where('l.content_id', $row->id)
                ->where('c.space_id', $row->space_id)->where('c.module', 'help')->whereNull('c.deleted_at')
                ->orderBy('l.sort_order')->orderBy('c.id')->get(['c.id', 'c.code', 'c.title'])
                ->map(fn (object $article): array => $this->row($article))->all();
            $result['related_content_ids'] = array_column($result['related_articles'], 'id');
        }
        return $result;
    }

    private function editRow(string $table, object $space, array $p): ?object
    {
        if (empty($p['id'])) {
            return null;
        }
        $row = $this->scoped($table, $space)->where('id', $p['id'])->lockForUpdate()->first();
        if (!$row) {
            $this->fail('记录不存在或不在当前文章模板范围内');
        }
        if ((string) $row->row_version !== (string) $p['row_version']) {
            $this->fail('资料已被其他人修改，请重新打开后编辑');
        }
        return $row;
    }

    public function saveCategory(array $input, array $actor, bool $edit): array
    {
        $p = Validator::make($input, self::categoryRules($edit))->validate();
        if (trim($p['name']) === '') {
            $this->fail('分类名称不能为空');
        }
        return $this->mutate($actor, function (object $space) use ($p, $actor): array {
            $old = $this->editRow('categories', $space, $p);
            $parentId = $p['parent_id'] ?? null;
            if ($parentId !== null) {
                if (!empty($p['show_on_vip_page'])) {
                    $this->fail('只有一级帮助分类可展示在 VIP 页');
                }
                $parent = $this->category($space, (int) $parentId);
                if ($parent->parent_id !== null || ($old && (int) $old->id === (int) $parentId)) {
                    $this->fail('最多支持二级分类，父分类必须是其他一级分类');
                }
                if ($old && $this->scoped('categories', $space)->where('parent_id', $old->id)->exists()) {
                    $this->fail('带子分类的分类不能调整为二级分类');
                }
            }
            $data = ['name' => trim($p['name']), 'parent_id' => $parentId,
                'show_on_vip_page' => $parentId === null && (bool) ($p['show_on_vip_page'] ?? $old->show_on_vip_page ?? false),
                'icon_key' => array_key_exists('icon_key', $p) ? $p['icon_key'] : ($old->icon_key ?? null),
                'sort_order' => $p['sort_order'], 'is_enabled' => (bool) $p['is_enabled']];
            if ($old) {
                $this->scoped('categories', $space)->where('id', $old->id)
                    ->update($data + ['row_version' => $old->row_version + 1] + $this->audit($actor));
                if ($old->name !== $data['name']) {
                    $this->db()->table('cms.category_translations')->where('space_id', $space->id)->where('category_id', $old->id)
                        ->update(['status' => 'stale', 'row_version' => $this->db()->raw('row_version + 1')] + $this->audit($actor));
                }
                $id = $old->id;
            } else {
                $id = $this->db()->table('cms.categories')->insertGetId($data + [
                    'space_id' => $space->id, 'module' => 'help', 'code' => 'CAT'.strtoupper(Str::random(20)),
                ] + $this->audit($actor, true));
            }
            if (array_key_exists('image_media_id', $p)) {
                $this->syncCategoryImage($space, (int) $id, $p['image_media_id'] === null ? [] : [$p['image_media_id']], 'cms.help');
            }
            return $this->detail('categories', (int) $id);
        });
    }

    public function saveArticle(array $input, array $actor, bool $edit, bool $canPublish): array
    {
        $p = Validator::make($input, self::articleRules($edit))->validate();
        if (trim($p['title']) === '') {
            $this->fail('文章标题不能为空');
        }
        if (!empty($p['cover_url']) && !AcademyService::safeUrl($p['cover_url'])) {
            $this->fail('封面地址必须为 HTTP(S) 或站内绝对路径');
        }
        // Reuse the installed, server-side CMS HTML allowlist; never trust editor HTML.
        $p['body_html'] = (new AcademyService())->sanitize((string) ($p['body_html'] ?? ''));
        $p['search_keywords'] = trim(preg_replace('/[\s,，;；、]+/u', ' ', (string) ($p['search_keywords'] ?? '')));
        return $this->mutate($actor, function (object $space) use ($p, $actor, $canPublish): array {
            $old = $this->editRow('contents', $space, $p);
            $this->checkPublishPermission($canPublish, $p['publish_status'], $old);
            $data = array_intersect_key($p, array_flip(['title', 'category_id', 'summary', 'body_html',
                'seo_description', 'cover_url', 'content_source', 'author_name', 'sort_order', 'is_enabled', 'publish_status',
                'search_keywords', 'helpful_enabled']));
            $data['helpful_enabled'] = (bool) ($p['helpful_enabled'] ?? $old->helpful_enabled ?? true);
            $data['title'] = trim($data['title']);
            foreach (['category_id', 'summary', 'seo_description', 'cover_url', 'content_source', 'author_name'] as $field) {
                $data[$field] = $data[$field] ?? null;
            }
            $data['is_enabled'] = (bool) $data['is_enabled'];
            $data['scheduled_at'] = null;
            $data['published_at'] = null;
            if ($data['publish_status'] === 'scheduled') {
                if (empty($p['scheduled_at']) || !CarbonImmutable::parse($p['scheduled_at'])->isFuture()) {
                    $this->fail('计划发布时间必须晚于当前时间');
                }
                $data['scheduled_at'] = CarbonImmutable::parse($p['scheduled_at'])->utc();
            } elseif ($data['publish_status'] === 'published') {
                $data['published_at'] = $old && $old->publish_status === 'published' ? $old->published_at : now();
            }
            $this->validateArticle($space, $data);
            if ($old) {
                $this->scoped('contents', $space)->where('id', $old->id)
                    ->update($data + ['row_version' => $old->row_version + 1] + $this->audit($actor));
                foreach (['title', 'summary', 'body_html', 'seo_description', 'search_keywords'] as $field) {
                    if (($old->{$field} ?? '') !== ($data[$field] ?? '')) {
                        $this->db()->table('cms.content_translations')->where('space_id', $space->id)
                            ->where('content_id', $old->id)->where('field_name', $field)
                            ->update(['status' => 'stale', 'row_version' => $this->db()->raw('row_version + 1')] + $this->audit($actor));
                    }
                }
                $id = $old->id;
            } else {
                $id = $this->db()->table('cms.contents')->insertGetId($data + [
                    'space_id' => $space->id, 'module' => 'help', 'code' => 'HELP'.strtoupper(Str::random(20)),
                ] + $this->audit($actor, true));
            }
            if (array_key_exists('related_content_ids', $p)) {
                $ids = array_map('intval', $p['related_content_ids']);
                if (in_array((int) $id, $ids, true)) {
                    $this->fail('相关文章不能关联自身');
                }
                if ($this->scoped('contents', $space)->whereIn('id', $ids)->count() !== count($ids)) {
                    $this->fail('相关文章不存在或不属于当前帮助中心模板');
                }
                $this->db()->table('cms.content_links')->where('space_id', $space->id)
                    ->where('module', 'help')->where('content_id', $id)->delete();
                foreach ($ids as $position => $relatedId) {
                    $this->db()->table('cms.content_links')->insert([
                        'space_id' => $space->id, 'module' => 'help', 'content_id' => $id,
                        'related_content_id' => $relatedId, 'sort_order' => $position,
                    ] + $this->audit($actor, true));
                }
            }
            $saved = $this->detail('articles', (int) $id);
            ContentMediaReferences::sync($saved, 'help');
            return $saved;
        });
    }

    private function checkPublishPermission(bool $allowed, string $status, ?object $old): void
    {
        if (!$allowed && ($status !== 'draft' || ($old && $old->publish_status !== 'draft'))) {
            $this->fail('没有文章发布权限，不能修改或删除已发布及定时发布的文章');
        }
    }

    private function validateArticle(object $space, array $data): void
    {
        $publishing = $data['publish_status'] !== 'draft';
        if (empty($data['category_id'])) {
            if ($publishing) {
                $this->fail('发布文章必须选择分类');
            }
        } else {
            $category = $this->category($space, (int) $data['category_id']);
            $parent = $category->parent_id ? $this->category($space, (int) $category->parent_id) : null;
            if (!$parent || $parent->parent_id !== null) {
                $this->fail('文章只能选择二级分类');
            }
            if ($publishing && (!$category->is_enabled || !$parent->is_enabled)) {
                $this->fail('发布文章的分类及父分类必须已启用');
            }
        }
        $text = trim(html_entity_decode(strip_tags($data['body_html']), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\xc2\xa0");
        if ($publishing && $text === '') {
            $this->fail('发布文章需要填写正文');
        }
    }

    public function delete(string $kind, array $input, array $actor, bool $canPublish): array
    {
        $p = Validator::make($input, self::identityRules(true))->validate();
        $table = $this->table($kind);
        return $this->mutate($actor, function (object $space) use ($table, $p, $actor, $canPublish): array {
            $old = $this->editRow($table, $space, $p);
            if ($table === 'categories') {
                if ($this->scoped('categories', $space)->where('parent_id', $old->id)->exists()
                    || $this->scoped('contents', $space)->where('category_id', $old->id)->exists()) {
                    $this->fail('分类下仍有子分类或文章，请先调整或删除关联记录');
                }
                $this->syncCategoryImage($space, (int) $old->id, [], 'cms.help');
            } else {
                $this->checkPublishPermission($canPublish, $old->publish_status, $old);
                ContentMediaReferences::sync(['body_html' => '', 'cover_url' => null] + $this->cmsSourceRow((array) $old), 'help');
            }
            $this->scoped($table, $space)->where('id', $old->id)->update([
                'deleted_at' => now(), 'is_enabled' => false, 'row_version' => $old->row_version + 1,
            ] + $this->audit($actor));
            return ['id' => (string) $old->id];
        });
    }

    public function publishDue(): array
    {
        if ($this->cmsSourceScope === null && $this->cmsPublishingSpace === null) {
            $totals = ['published' => 0, 'skipped' => 0];
            $spaces = $this->db()->table('cms.spaces')->where('is_enabled', true)->where(function (Builder $q): void {
                $q->where('space_type', 'site')->orWhere(function (Builder $q): void { $q->where('space_type', 'template')->where('template_key', 'default'); });
            })->get();
            foreach ($spaces as $publishingSpace) {
                $publisher = new self();
                $publisher->cmsPublishingSpace = $publishingSpace;
                $counts = $publisher->publishDue();
                foreach ($totals as $key => $value) $totals[$key] += $counts[$key];
            }
            return $totals;
        }
        $space = $this->space();
        $counts = ['published' => 0, 'skipped' => 0];
        if (!$space || !$space->is_enabled) {
            return $counts;
        }
        $actor = ['id' => null, 'name' => '文章定时发布', 'type' => 'system'];
        $rows = $this->scheduledSiteContents($space)->where('publish_status', 'scheduled')
            ->where('scheduled_at', '<=', now())->select('id')->lazyById(100);
        foreach ($rows as $entry) {
            try {
                $result = $this->mutate($actor, function (object $lockedSpace) use ($entry, $actor): array {
                    $row = $this->scheduledSiteContents($lockedSpace)->where('id', $entry->id)
                        ->where('publish_status', 'scheduled')->where('scheduled_at', '<=', now())->lockForUpdate()->first();
                    if (!$row) {
                        return ['published' => false];
                    }
                    $this->validateArticle($lockedSpace, (array) $row);
                    $this->scoped('contents', $lockedSpace)->where('id', $row->id)->where('row_version', $row->row_version)
                        ->update(['publish_status' => 'published', 'published_at' => now(),
                            'row_version' => $row->row_version + 1] + $this->audit($actor));
                    return ['published' => true];
                });
                $counts[$result['published'] ? 'published' : 'skipped']++;
            } catch (ValidationException $e) {
                $counts['skipped']++;
            }
        }
        return $counts;
    }
}
