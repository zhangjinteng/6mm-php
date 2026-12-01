<?php

declare(strict_types=1);

namespace SixMm\Shared\TenantBrand;

enum BrandDomainMode: string
{
    case Manual = 'manual';
    case Managed = 'managed';

    public static function forEnvironment(string $environment): self
    {
        return $environment === 'local' ? self::Manual : self::Managed;
    }
}
