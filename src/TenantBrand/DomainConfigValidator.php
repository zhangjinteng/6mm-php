<?php

declare(strict_types=1);

namespace SixMm\Shared\TenantBrand;

use Illuminate\Container\Container;
use Symfony\Component\HttpFoundation\IpUtils;

final class DomainConfigValidator
{
    private static function validDomain(string $domain): bool
    {
        return preg_match('/^(?=.{1,253}$)(?:\*\.)?(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $domain) === 1
            && !filter_var($domain, FILTER_VALIDATE_IP);
    }

    // The complete address, including the port, must fit the existing domain column.
    private static function localHost(string $address): ?string
    {
        if (!str_contains($address, ':') || strlen($address) > 253) return null;
        $app = Container::getInstance();
        if (!$app->bound('env') || BrandDomainMode::forEnvironment($app['env']) !== BrandDomainMode::Manual) return null;
        [$host, $port] = explode(':', $address, 2);
        return preg_match('/^[1-9][0-9]{0,4}$/D', $port) === 1 && (int)$port <= 65535 ? $host : null;
    }

    public static function isLocalDomainWithPort(string $address): bool
    {
        $host = self::localHost($address);
        return $host !== null && self::validDomain($host);
    }

    public static function isLocalServiceEndpoint(string $address): bool
    {
        $ip = self::localHost($address);
        return $ip !== null && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && IpUtils::checkIp($ip, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);
    }

    public static function normalize(mixed $domains, bool $allowEmpty = false): array
    {
        if (!is_array($domains) || count($domains) > 20 || !array_is_list($domains)) {
            throw new DomainConfigException('访问域名最多 20 个');
        }
        if ($domains === [] && !$allowEmpty) throw new DomainConfigException('请保留至少一个站点域名');
        $result = [];
        foreach ($domains as $row) {
            if (!is_array($row) || !is_string($row['domain'] ?? null) || !is_bool($row['is_primary'] ?? null)) {
                throw new DomainConfigException('域名及主域名标记格式不正确');
            }
            $domain = strtolower(trim($row['domain']));
            if (str_contains($domain, ':')) {
                if (self::isLocalServiceEndpoint($domain) && !$row['is_primary'] && in_array($row['domain_role'] ?? null, ['api', 'ws'], true)) {
                    unset($row['domain_role']);
                } elseif (!self::isLocalDomainWithPort($domain)) {
                    throw new DomainConfigException('仅本地环境支持域名:端口，内网 IPv4:端口仅限 API 和 WS，端口范围为 1–65535');
                }
            } else {
                if (str_ends_with($domain, '.')) $domain = substr($domain, 0, -1);
                if (!self::validDomain($domain)) {
                    throw new DomainConfigException('请输入有效域名，不包含协议或路径；国际化域名请使用 Punycode');
                }
            }
            if (array_diff(array_keys($row), ['domain', 'is_primary']) !== []) {
                throw new DomainConfigException('域名及主域名标记格式不正确');
            }
            if (isset($result[$domain])) throw new DomainConfigException('域名不能重复');
            $result[$domain] = ['domain' => $domain, 'is_primary' => $row['is_primary']];
        }
        ksort($result);
        $rows = array_values($result);
        if ($rows !== [] && count(array_filter($rows, fn ($row) => $row['is_primary'])) !== 1) {
            throw new DomainConfigException('有访问域名时，必须且只能指定一个主域名');
        }
        return $rows;
    }
}
