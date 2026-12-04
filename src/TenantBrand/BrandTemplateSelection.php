<?php

declare(strict_types=1);

namespace SixMm\Shared\TenantBrand;

/** Controls template changes in the admin brand editor, not the published site template. */
final class BrandTemplateSelection
{
    public const ENV = 'WL_BRAND_SELECTABLE_TEMPLATES';

    /** @param list<string> $ids */
    private function __construct(public readonly array $ids) {}

    public static function fromConfig(mixed $configured = 'all', ?callable $warn = null): self
    {
        $supported = array_keys(SiteBrandAssets::TEMPLATE_COLORS);
        $value = is_string($configured) ? trim($configured) : '';
        if ($value === 'all') return new self($supported);
        if ($value === 'none') return new self([]);

        $requested = array_map('trim', explode(',', $value));
        if (array_diff($requested, $supported) !== []) {
            if ($warn !== null) $warn(self::ENV.' is invalid; website template switching is disabled.');
            return new self([]);
        }
        return new self(array_values(array_intersect($supported, $requested)));
    }

    public function assertChangeAllowed(?string $current, ?string $next): void
    {
        $current ??= SiteBrandAssets::DEFAULT_TEMPLATE_ID;
        $next ??= SiteBrandAssets::DEFAULT_TEMPLATE_ID;
        if ($next !== $current && !in_array($next, $this->ids, true)) {
            throw new DomainConfigException('此站点模板当前不可选');
        }
    }
}
