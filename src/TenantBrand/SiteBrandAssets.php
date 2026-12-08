<?php

declare(strict_types=1);

namespace SixMm\Shared\TenantBrand;

use Illuminate\Database\ConnectionInterface;
use SixMm\Shared\Media\MediaRegistry;

/** Site-wide identity, mirrored on every access domain (including newly added domains). */
final class SiteBrandAssets
{
    public const FIELDS = ['template_id', 'logo_url', 'logo_dark_url', 'favicon_url', 'color_primary', 'logo_text'];
    public const DEFAULT_TEMPLATE_ID = 'template-1';
    public const TEMPLATE_COLORS = ['template-1' => '#FFB13F', 'template-2' => '#B7F214', '6mm' => '#0ACCAA'];

    public static function appearance(?string $template, ?string $color): array
    {
        return ['schemaVersion' => 1, 'colorPrimary' => $color ?? self::TEMPLATE_COLORS[$template] ?? self::TEMPLATE_COLORS[self::DEFAULT_TEMPLATE_ID]];
    }

    public function __construct(private ConnectionInterface $db, private ?string $schema = null) {}

    private function siteTable(string $siteId, string $table)
    {
        $prefix = $this->schema ?? ($this->db->getDriverName() === 'pgsql' ? 'control_plane' : '');
        return $this->db->table(($prefix ? $prefix.'.' : '').$table)->where('site_id', $siteId);
    }

    public function read(string $siteId, bool $preferPublished = false): array
    {
        $source = fn() => $this->siteTable($siteId, 'wl_site_domains')->orderByDesc('is_primary')->orderBy('domain')->first();
        $row = $preferPublished ? null : $source();
        if ($row === null) {
            $draft = $this->siteTable($siteId, 'wl_sites')->first()->brand_draft ?? null;
            if (!$preferPublished && $draft !== null) {
                $values = json_decode($draft, true, 512, JSON_THROW_ON_ERROR);
                return array_replace(array_fill_keys(self::FIELDS, null), array_intersect_key($values, array_flip(self::FIELDS)));
            }
            $snapshot = $this->siteTable($siteId, 'wl_site_config_themes')->orderByDesc('config_version')->first();
            $row = $snapshot ? self::themeBrand(self::decodeTheme($snapshot, $siteId)) : ($preferPublished ? $source() : null);
        }
        return array_combine(self::FIELDS, array_map(static fn ($key) => $row->{$key} ?? null, self::FIELDS));
    }

    public static function revision(array $values): string
    {
        return hash('sha256', json_encode(array_intersect_key($values, array_flip(self::FIELDS)), JSON_THROW_ON_ERROR));
    }

    public static function decodeTheme(object $row, string $siteId): object
    {
        $theme = json_decode($row->payload, false, 512, JSON_THROW_ON_ERROR);
        if ((int)$row->schema_version !== 1 || !hash_equals($row->payload_sha256, hash('sha256', $row->payload))
            || ($theme->siteId ?? null) !== $siteId) throw new DomainConfigException('站点主题快照校验失败');
        return $theme;
    }

    public static function themeBrand(object $theme): object
    {
        $config = $theme->config;
        $default = self::appearance($config->templateId ?? null, null)['colorPrimary'];
        $color = $config->appearance->colorPrimary ?? null;
        return (object)['template_id'=>$config->templateId ?? null, 'logo_url'=>$config->brand->logoUrl ?? null,
            'logo_dark_url'=>$config->brand->logoDarkUrl ?? null,
            'favicon_url'=>$config->brand->faviconUrl ?? null, 'logo_text'=>$config->brand->logoText ?? null,
            'color_primary'=>$color === $default ? null : $color];
    }

    public static function rules(): array
    {
        return ['expected_brand_revision' => 'sometimes|required|string|size:64|regex:/^[a-f0-9]+$/D',
            'template_id' => 'sometimes|nullable|string|in:'.implode(',', array_keys(self::TEMPLATE_COLORS)),
            'logo_text' => 'sometimes|nullable|string|max:64',
            'color_primary' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url', 'regex:~^https://[^/@?#\\s]+(?:[/?#][^\\s]*)?$~iD'],
            'logo_dark_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url', 'regex:~^https://[^/@?#\\s]+(?:[/?#][^\\s]*)?$~iD'],
            'favicon_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url', 'regex:~^https://[^/@?#\\s]+(?:[/?#][^\\s]*)?$~iD']];
    }

    public static function desired(array $input, array $before, ?BrandTemplateSelection $templateSelection = null): array
    {
        $changes = array_intersect_key($input, array_flip(self::FIELDS));
        if ($changes === []) return $before; // Old domain-only clients must preserve branding.
        if (!is_string($input['expected_brand_revision'] ?? null)
            || !hash_equals(self::revision($before), $input['expected_brand_revision'])) {
            throw new DomainConfigException('主题或标识已变化，请重新加载后保存');
        }
        $values = array_replace($before, $changes);
        if (isset($values['logo_text'])) {
            if (!is_string($values['logo_text']) || mb_strlen($values['logo_text']) > 64) {
                throw new DomainConfigException('Logo 文字不能超过 64 个字符');
            }
            $text = trim($values['logo_text']);
            $values['logo_text'] = $text === '' ? null : $text;
        }
        if (isset($values['color_primary'])) {
            if (!is_string($values['color_primary']) || !preg_match('/^#[0-9a-fA-F]{6}$/D', $values['color_primary'])) {
                throw new DomainConfigException('主题色必须为 #RRGGBB 格式');
            }
            $values['color_primary'] = strtoupper($values['color_primary']);
        }
        if ($values['template_id'] !== null && !in_array($values['template_id'], array_keys(self::TEMPLATE_COLORS), true)) {
            throw new DomainConfigException('不支持的站点模板');
        }
        $templateSelection?->assertChangeAllowed($before['template_id'], $values['template_id']);
        foreach (['logo_url', 'logo_dark_url', 'favicon_url'] as $key) {
            $url = $values[$key];
            if ($url !== null && (!is_string($url) || strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)
                || !preg_match('~^https://[^/@?#\s]+(?:[/?#][^\s]*)?$~iD', $url))) {
                throw new DomainConfigException('图片地址必须为有效的 HTTPS 地址');
            }
        }
        return $values;
    }

    public function writeDraft(string $siteId, int $tenantId, array $values, array $before): void
    {
        if (!$this->db->transactionLevel()) throw new \LogicException('Draft requires a transaction');
        $this->siteTable($siteId, 'wl_sites')->where('tenant_id', $tenantId)->update([
            'brand_draft'=>json_encode($values, JSON_THROW_ON_ERROR), 'updated_at'=>\Carbon\CarbonImmutable::now(),
        ]);
        $this->media($siteId, $tenantId, $values, $before, 'draft');
    }

    /** Must be called inside the host's domain transaction, after its authorization and revision checks. */
    public function write(string $siteId, int $tenantId, array $values, array $before): void
    {
        if (!$this->db->transactionLevel()) throw new \LogicException('Brand changes require a transaction');
        // A pre-migration domain-only client can keep editing domains when it has no branding yet.
        $domains = $this->siteTable($siteId, 'wl_site_domains');
        if (array_filter($values, static fn ($v) => $v !== null) || $values !== $before) {
            $domains->update($values);
        }
        $site = $this->siteTable($siteId, 'wl_sites')->where('tenant_id', $tenantId);
        $promote = ($site->first()->brand_draft ?? null) !== null;
        if ($promote) $site->update(['brand_draft'=>null]);
        $this->media($siteId, $tenantId, $values, $promote ? [] : $before, 'published');
    }

    private function media(string $siteId, int $tenantId, array $values, array $before, string $state): void
    {
        if ($this->db->getDriverName() !== 'pgsql') return;
        $media = new MediaRegistry();
        foreach (['logo_url', 'logo_dark_url', 'favicon_url'] as $field) {
            if (array_key_exists($field, $before) && $values[$field] === $before[$field]) continue;
            $media->checkMediaReferences('platform_admin', 'white_label', $tenantId, 'brand', 'site', $siteId,
                $field, $state, $media->idsForUrl($values[$field], $field));
        }
    }
}
