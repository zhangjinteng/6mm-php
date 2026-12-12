<?php

declare(strict_types=1);

namespace SixMm\Shared\Cms;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** A request-scoped writer. The host must resolve and authorize the site before creating it. */
final class SiteTemplateOverrides
{
    private const TABLES = ['category'=>'categories', 'content'=>'contents'];

    public function __construct(private Connection $db, private int $site, private string $module, private array $actor) {}

    /** Compatibility while the shared database schema is being rolled out. */
    public static function available(Connection $db): bool
    {
        return $db->getDriverName() === 'pgsql'
            && $db->selectOne("SELECT to_regclass('cms.effective_contents') IS NOT NULL AS available")->available;
    }

    public function change(string $action, array $input, bool $canPublish, callable $write): array
    {
        return $this->transaction(function () use ($action, $input, $canPublish, $write): array {
            $kind = str_contains($action, 'Category') ? 'category' : 'content';
            $physical = $input;
            $logicalId = null;
            $firstOverride = false;
            if (!str_starts_with($action, 'create')) {
                $p = Validator::make($input, ['id'=>'required|integer|min:1', 'row_version'=>'required|integer|min:1'])->validate();
                $row = $this->visible($kind, (int) $p['id']);
                if ((string) $row->row_version !== (string) $p['row_version']) {
                    $this->fail('资料已被其他人修改，请重新打开后编辑');
                }
                $logicalId = (int) $row->id;
                $shared = (int) $row->storage_space_id !== $this->site || $logicalId !== (int) $row->storage_id;
                if ($shared && str_starts_with($action, 'delete')) {
                    if ($kind === 'content' && !$canPublish && $row->publish_status !== 'draft') {
                        $this->fail('没有发布权限，不能删除已发布及定时发布的内容');
                    }
                    $this->hide($kind, $row);
                    return ['id'=>(string) $logicalId];
                }
                if ($kind === 'category' && !empty($input['parent_id'])
                    && $this->db->table('cms.effective_categories')->where(['space_id'=>$this->site, 'parent_id'=>$logicalId])->exists()) {
                    $this->fail('带子分类的分类不能调整为二级分类');
                }
                $firstOverride = (int) $row->storage_space_id !== $this->site;
            }
            $apply = function (?int $localId) use ($input, $physical, $logicalId, $write): array {
                if ($localId !== null) $physical['id'] = $localId;
                foreach (['parent_id'=>'category', 'category_id'=>'category'] as $field => $type) {
                    if (isset($input[$field])) $physical[$field] = $this->reference($type, $input[$field]);
                }
                foreach (['category_ids'=>'category', 'related_content_ids'=>'content'] as $field => $type) {
                    if (isset($input[$field]) && is_array($input[$field])) {
                        $physical[$field] = array_map(fn ($id) => $this->reference($type, $id), $input[$field]);
                    }
                }
                $result = $write($physical);
                if ($logicalId !== null) $result['id'] = (string) $logicalId;
                return $result;
            };
            if ($firstOverride) return $this->overrideIfChanged($kind, $logicalId, $apply);
            return $apply($logicalId === null ? null : (int) $row->storage_id);
        });
    }

    public function saveTranslation(string $kind, int $id, callable $write): array
    {
        return $this->transaction(fn (): array => $this->overrideIfChanged($kind, $id, $write));
    }

    public function translate(string $kind, int $id, string $requestKey, callable $queue): array
    {
        return $this->transaction(function () use ($kind, $id, $requestKey, $queue): array {
            $exists = $this->db->table('cms.translation_jobs')->where(['space_id'=>$this->site, 'request_key'=>$requestKey])->exists();
            return $queue($exists ? $id : $this->materialize($kind, $id, true));
        });
    }

    public function interactionReference(int $id): int
    {
        return $this->transaction(fn (): array => [$this->materialize('content', $id, false)])[0];
    }

    private function overrideIfChanged(string $kind, int $id, callable $write): array
    {
        $original = $this->visible($kind, $id);
        if ((int) $original->storage_space_id === $this->site) return $write((int) $original->storage_id);
        $this->db->beginTransaction(); // Savepoint: a no-op must not stop future inheritance.
        try {
            $local = $this->materialize($kind, $id, true);
            $table = $this->db->table('cms.'.self::TABLES[$kind])->where(['id'=>$local, 'space_id'=>$this->site]);
            $before = (clone $table)->value('origin_hash');
            $result = $write($local);
            if ($before === (clone $table)->value('origin_hash')) {
                $this->db->rollBack();
                if (isset($result['row_version'])) $result['row_version'] = (string) $original->row_version;
            } else {
                $this->db->commit();
            }
            $result['id'] = (string) $id;
            return $result;
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function transaction(callable $operation): array
    {
        return $this->db->transaction(function () use ($operation): array {
            // CMS writers always acquire the advisory lock before any space or entity row.
            $this->db->select('SELECT pg_advisory_xact_lock(60428, 1)');
            $this->db->table('cms.spaces')->where(['space_type'=>'template', 'template_key'=>'default'])->lockForUpdate()->first();
            $space = $this->db->table('cms.spaces')->where('id', $this->site)->where('space_type', 'site')->lockForUpdate()->first();
            if (!$space || !$space->is_enabled) $this->fail('内容空间不可修改');
            return $operation();
        });
    }

    private function visible(string $kind, int $id): object
    {
        $row = $this->db->table('cms.effective_'.self::TABLES[$kind])->where([
            'space_id'=>$this->site, 'module'=>$this->module, 'id'=>$id,
        ])->first();
        if (!$row) $this->fail('记录不存在或不属于当前站点');
        return $row;
    }

    private function reference(string $kind, mixed $id): int
    {
        $value = Validator::make(['id'=>$id], ['id'=>'required|integer|min:1'])->validate();
        return $this->materialize($kind, (int) $value['id'], false);
    }

    private function mapping(string $kind, int $id): Builder
    {
        return $this->db->table('cms.site_template_overrides')->where([
            'site_space_id'=>$this->site, 'template_'.$kind.'_id'=>$id,
        ]);
    }

    private function hide(string $kind, object $row): void
    {
        $mapping = $this->mapping($kind, (int) $row->id);
        if ($mapping->exists()) {
            $mapping->update(['state'=>'hidden', 'updated_at'=>now()]);
        } else {
            $this->db->table('cms.site_template_overrides')->insert([
                'site_space_id'=>$this->site, 'template_space_id'=>$row->storage_space_id,
                'module'=>$this->module, 'template_'.$kind.'_id'=>$row->id,
                'state'=>'hidden', 'base_origin_hash'=>$row->origin_hash,
            ]);
        }
        $this->db->table('cms.spaces')->where('id', $this->site)->increment('revision', 1, (new TranslationService($this->db))->audit($this->actor));
    }

    private function materialize(string $kind, int $id, bool $override): int
    {
        $row = $this->visible($kind, $id);
        if ((int) $row->storage_space_id === $this->site) return (int) $row->storage_id;
        $map = $this->mapping($kind, $id);
        $mapped = $map->first();
        $localKey = 'local_'.$kind.'_id';

        $table = 'cms.'.self::TABLES[$kind];
        $original = $this->db->table($table)->where(['space_id'=>$row->storage_space_id, 'id'=>$row->storage_id])->sole();
        $copy = (array) $original;
        unset($copy['id'], $copy['origin_hash']);
        $copy['space_id'] = $this->site;
        $copy['origin_id'] = $id;
        $copy['origin_version'] = $original->row_version;
        if (!$override) {
            // Relations need a local FK target, not another copy to display.
            if ($kind === 'category') {
                $copy['name'] = 'CMS template '.$id;
                $copy['icon_key'] = null;
            } else {
                // A reference has no body and must never be published or scheduled on its own.
                // The effective view still reads the template's publication state and translations.
                $copy = array_replace($copy, array_fill_keys([
                    'summary', 'seo_description', 'cover_url', 'content_source', 'author_name', 'search_keywords',
                    'scheduled_at', 'published_at',
                ], null), [
                    'title'=>'CMS template '.$id, 'body_html'=>'', 'publish_status'=>'draft', 'is_enabled'=>false,
                ]);
            }
        }
        foreach (['parent_id', 'category_id'] as $field) {
            if ($kind === 'content' && $field === 'category_id' && $this->module === 'academy') {
                // The course's visible topics are resolved through content_categories.
                $copy[$field] = null;
            }
            if (isset($copy[$field])) $copy[$field] = $this->materialize('category', (int) $copy[$field], false);
        }
        if ($mapped) {
            $local = (int) $mapped->{$localKey};
            $this->db->table($table)->where(['space_id'=>$this->site, 'id'=>$local])->update($copy);
        } else {
            $local = (int) $this->db->table($table)->insertGetId($copy);
            $this->db->table('cms.site_template_overrides')->insert([
                'site_space_id'=>$this->site, 'template_space_id'=>$original->space_id,
                'module'=>$this->module, 'template_'.$kind.'_id'=>$id,
                $localKey=>$local, 'state'=>'reference', 'base_origin_hash'=>$original->origin_hash,
            ]);
        }
        if (!$override) return $local;

        $spec = TranslationCatalog::spec($this->module, $kind);
        $fk = $spec['fk'];
        $this->copyRows($spec['translations'], ['space_id'=>$original->space_id, $fk=>$original->id], ['space_id'=>$this->site, $fk=>$local]);
        if ($kind === 'content') {
            foreach (['content_categories'=>['category','category_id'], 'content_links'=>['content','related_content_id']] as $links => [$type, $key]) {
                foreach ($this->db->table('cms.'.$links)->where(['space_id'=>$original->space_id, 'content_id'=>$id])->get() as $link) {
                    $related = $this->db->table('cms.effective_'.self::TABLES[$type])->where([
                        'space_id'=>$this->site, 'module'=>$this->module, 'id'=>$link->{$key},
                    ])->exists();
                    if (!$related) continue;
                    $this->db->table('cms.'.$links)->insert(array_replace((array) $link, [
                        'space_id'=>$this->site, 'content_id'=>$local, $key=>$this->materialize($type, (int) $link->{$key}, false),
                    ]));
                }
            }
        }
        $owner = $this->db->table('cms.spaces as s')->join('control_plane.wl_sites as w', 'w.site_id', '=', 's.home_site_id')
            ->where('s.id', $this->site)->value('w.tenant_id');
        if ($owner) $this->copyRows('media_references', [
            'app_key'=>'platform_admin', 'owner_type'=>'platform', 'owner_id'=>0,
            'module_key'=>'cms.'.$this->module,
            'entity_type'=>$kind === 'category' ? 'category' : ($this->module === 'academy' ? 'course' : $this->module),
            'entity_id'=>(string) $id, 'released_at'=>null,
        ], ['owner_type'=>'white_label', 'owner_id'=>$owner, 'entity_id'=>(string) $local], ['id']);
        $map->update(['state'=>'overridden', 'base_origin_hash'=>$original->origin_hash, 'updated_at'=>now()]);
        return $local;
    }

    private function copyRows(string $table, array $where, array $changes, array $without = []): void
    {
        $rows = $this->db->table('cms.'.$table)->where($where)->get()->map(
            static fn ($row): array => array_replace(array_diff_key((array) $row, array_flip($without)), $changes)
        )->all();
        if ($rows) $this->db->table('cms.'.$table)->insert($rows);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['cms'=>$message]);
    }
}
