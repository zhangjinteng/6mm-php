<?php

declare(strict_types=1);

namespace SixMm\Shared\TenantCustomerService;

use Illuminate\Database\Query\Builder;
use SixMm\Shared\TenantConfig\ConfigSnapshotWriter;

final class BusinessConfigStore
{
    public function __construct(private CustomerServiceContext $host, private ?\Closure $initializeContract = null,
        private ?\Closure $prepareEmail = null) {}

    // KYC is never seeded. Row presence grants access, enabled is the site's choice.
    private const MODULES = ['contract', 'seconds', CustomerService::MODULE];

    private function table(string $name): Builder
    {
        return $this->host->table($name);
    }

    private function businessModules(): Builder
    {
        return $this->table('wl_site_modules')->where('module_type', 'business');
    }

    private function reject(string $message): never
    {
        $this->host->reject('config', $message);
    }

    private function writer(): ConfigSnapshotWriter
    {
        return new ConfigSnapshotWriter($this->table(...), $this->reject(...));
    }

    public function initializeSiteIfMissing(string $tenantId, string $siteId, int $operatorId, ?string $publishReason = null): array
    {
        $writer = $this->writer();
        $writer->lock();
        $first = $this->table('wl_sites')->where('tenant_id', $tenantId)->orderBy('site_id')->value('site_id');
        if ($siteId !== (string)$first) $this->reject('仅支持当前白标的首个站点');
        if ($writer->latest((int)$tenantId, (int)$siteId)[0]) return ['initialized' => false];
        $this->host->assertActor($operatorId);
        $this->host->assertCanPublish();
        foreach (self::MODULES as $code) {
            if (!$this->businessModules()->where('site_id', $siteId)->where('module_code', $code)->exists()) {
                $this->table('wl_site_modules')->insert(['site_id' => $siteId, 'module_code' => $code,
                    'module_type' => 'business', 'enabled' => false, 'created_at' => \Carbon\CarbonImmutable::now(), 'updated_at' => \Carbon\CarbonImmutable::now()]);
            }
        }
        return ['initialized' => true] + $writer->append((int)$tenantId, (int)$siteId, 0, $operatorId,
            $this->host->actorReference(), $publishReason ?? '首次初始化站点 '.$siteId,
            $this->prepareEmail ? ($this->prepareEmail)((int)$tenantId, (int)$siteId) : null);
    }

    public function listing(array $input): array
    {
        $query = $this->table('wl_tenants');
        $keyword = trim($input['keyword'] ?? '');
        if ($keyword !== '') {
            $query->where(function (Builder $q) use ($keyword): void {
                $q->whereRaw("tenant_name LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword).'%']);
                if (ctype_digit($keyword) && strlen($keyword) < 19) $q->orWhere('tenant_id', $keyword);
            });
        }
        $count = (clone $query)->count();
        $tenants = $query->orderBy('tenant_id')->forPage($input['page_no'] ?? 1, $input['page_size'] ?? 20)->get();
        $sites = $this->table('wl_sites')->whereIn('tenant_id', $tenants->pluck('tenant_id'))->orderBy('site_id')->get()->groupBy('tenant_id');
        $firstSites = $sites->map(fn ($items) => $items->first());
        $modules = $this->businessModules()->whereIn('site_id', $firstSites->pluck('site_id'))->get()->groupBy('site_id');
        $customers = $this->table('wl_channel_configs')->whereIn('tenant_id', $tenants->pluck('tenant_id'))->pluck('customer_service', 'tenant_id');
        return ['count' => $count, 'lists' => $tenants->map(function ($tenant) use ($firstSites, $modules, $customers): array {
            $site = $firstSites->get($tenant->tenant_id);
            $flags = array_fill_keys(self::MODULES, false);
            if ($this->host->actorType === 'platform') $flags['kyc'] = false;
            $updated = $site?->updated_at;
            foreach ($modules->get($site?->site_id, collect()) as $module) {
                if (array_key_exists($module->module_code, $flags)) {
                    $flags[$module->module_code] = $module->module_code === 'kyc' || (bool) $module->enabled;
                    if ($module->updated_at && (!$updated || strtotime($module->updated_at) > strtotime($updated))) $updated = $module->updated_at;
                }
            }
            $customer = json_decode($customers->get($tenant->tenant_id, '{}'), true, 512, JSON_THROW_ON_ERROR);
            if ($this->host->actorType === 'platform' && array_key_exists('platform_authorized', $customer)) {
                $flags[CustomerService::MODULE] = $customer['platform_authorized'] === true;
            }
            return ['tenant_id' => (string) $tenant->tenant_id, 'tenant_name' => $tenant->tenant_name,
                'site_id' => $site ? (string) $site->site_id : null, 'modules' => $flags,
                'customer_operation' => CustomerLifecycleService::publicOperation($customer),
                'enabled_count' => count(array_filter($flags)), 'updated_at' => $updated];
        })->all()];
    }

    private function tenantSite(string $tenantId): array
    {
        $tenant = $this->table('wl_tenants')->where('tenant_id', $tenantId)->first();
        $site = $this->table('wl_sites')->where('tenant_id', $tenantId)->orderBy('site_id')->first();
        if (!$tenant || !$site) $this->reject('白标不存在或尚未配置站点');
        return [$tenant, $site];
    }

    private function context(string $tenantId): array
    {
        [$tenant, $site] = $this->tenantSite($tenantId);
        [$version, $target] = $this->siteContext($tenantId, $site);
        return [$tenant, $site, $version, $target];
    }

    private function siteContext(string $tenantId, object $site): array
    {
        [$version, $target] = $this->writer()->latest((int)$tenantId, (int)$site->site_id);
        $enabled = $this->businessModules()->where('site_id', $site->site_id)->where('enabled', true)->distinct()->pluck('module_code')->all();
        // An unpublished site has no concurrency history. Stage its current source
        // flags without writing a snapshot during customer-service preflight.
        if (!$target) {
            if (!in_array($site->status ?? null, ['enabled', 'disabled'], true)
                || !trim($site->site_name ?? '') || (int) $site->entitlement_version < 1) {
                $this->reject('站点状态、名称或授权版本无效');
            }
            return [0, (object) [
                'entitlements' => $enabled, 'entitlementVersion' => (int) $site->entitlement_version,
            ]];
        }
        // Feature switches have a separate editor. Only enforce source/snapshot
        // agreement for business authorizations here; append publishes the complete set.
        $features = $this->table('wl_site_modules')->where('site_id', $site->site_id)->where('module_type', 'feature')->pluck('module_code')->all();
        $published = array_values(array_diff($target->entitlements, $features));
        sort($enabled);
        sort($published);
        if ($enabled !== $published || (string) $target->entitlementVersion !== (string) $site->entitlement_version) {
            $this->reject('模块表与已发布快照不一致，请先核对配置');
        }
        return [$version, $target];
    }

    public function detail(array $input): array
    {
        [$tenant, $site] = $this->tenantSite((string) $input['tenant_id']);
        $enabled = $this->businessModules()->where('site_id', $site->site_id)
            ->whereIn('module_code', self::MODULES)->where('enabled', true)->pluck('module_code')->all();
        // The snapshot supplies only the concurrency token, never the displayed flags.
        $version = (int) $this->table('wl_site_config_snapshots')->where('site_id', $site->site_id)->max('config_version');
        $json = $this->table('wl_channel_configs')->where('tenant_id', $tenant->tenant_id)->value('customer_service');
        $config = $json ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : [];
        $flags = array_replace(array_fill_keys(self::MODULES, false), array_fill_keys($enabled, true));
        if ($this->host->actorType === 'platform') {
            $flags['kyc'] = $this->businessModules()->where('site_id', $site->site_id)->where('module_code', 'kyc')->exists();
        }
        if ($this->host->actorType === 'platform' && array_key_exists('platform_authorized', $config)) {
            $flags[CustomerService::MODULE] = $config['platform_authorized'] === true;
        }
        return ['tenant_id' => (string) $tenant->tenant_id, 'tenant_name' => $tenant->tenant_name,
            'site_id' => (string) $site->site_id, 'site_name' => $site->site_name,
            'entitlement_version' => (string) $site->entitlement_version,
            'snapshot_version' => (string)$version, 'config_version' => (string)$version,
            'platform_authorized' => ($config['platform_authorized'] ?? false) === true,
            'customer_operation' => CustomerLifecycleService::publicOperation($config),
            'modules' => $flags];
    }

    public function publish(array $input, int $operatorId): array
    {
        $this->host->assertActor($operatorId);
        $this->host->assertCanPublish();
        if (array_key_exists('kyc', $input['modules']) && ($this->host->actorType !== 'platform'
            || !is_bool($input['modules']['kyc']) || array_key_exists(CustomerService::MODULE, $input['modules']))) {
            $this->reject('KYC 授权仅允许总后台操作，请与客服开户分开提交');
        }
        if (array_key_exists(CustomerService::MODULE, $input['modules']) && !($input['require_existing_customer_binding'] ?? false)) {
            if (!is_bool($input['modules'][CustomerService::MODULE])) $this->reject('客服模块参数无效');
            return (new CustomerLifecycleService($this->host))->transition($input, $operatorId, function () use ($input): bool {
                $this->writer()->lock();
                [, $site, $version, $target] = $this->context((string) $input['tenant_id']);
                $this->assertVersion($site, $version, $input);
                $this->secondarySites((string)$input['tenant_id'], $site);
                $this->assertCustomerClassification((string)$site->site_id);
                return in_array(CustomerService::MODULE, $target->entitlements, true);
            }, function (string $operationId, bool $effective) use ($input, $operatorId): array {
                $input['modules'][CustomerService::MODULE] = $effective;
                return $this->publishLocal($input, $operatorId, $operationId);
            });
        }
        return $this->publishLocal($input, $operatorId);
    }

    /** Validate every affected site before HTTP and again before committing publication. */
    private function secondarySites(string $tenantId, object $primary, bool $customer = true): array
    {
        $targets = [];
        foreach ($this->table('wl_sites')->where('tenant_id', $tenantId)->where('site_id', '<>', $primary->site_id)->orderBy('site_id')->get() as $site) {
            if ($customer) $this->assertCustomerClassification((string)$site->site_id);
            [$version] = $this->siteContext($tenantId, $site);
            $targets[$site->site_id] = $version;
        }
        return $targets;
    }

    private function publishLocal(array $input, int $operatorId, ?string $operationId = null): array
    {
        return $this->host->db->transaction(function () use ($input, $operatorId, $operationId): array {
            $this->writer()->lock();
            [, $site, $version, $target] = $this->context((string) $input['tenant_id']);
            $this->assertVersion($site, $version, $input);
            if (!$operationId && array_key_exists(CustomerService::MODULE, $input['modules'])) {
                $op = (new CustomerLifecycleService($this->host))->operation((string) $input['tenant_id']);
                if ($op && $op['status'] !== 'failed') $this->reject('客服操作待核验，不能使用迁移覆盖');
            }
            if (array_key_exists(CustomerService::MODULE, $input['modules'])) $this->assertCustomerClassification((string) $site->site_id);
            if (($input['modules'][CustomerService::MODULE] ?? false) === true && !(new CustomerService($this->host))->bound((string) $input['tenant_id'])) $this->reject('客服账号尚未绑定，不能开启业务');
            $kyc = $input['modules']['kyc'] ?? null;
            unset($input['modules']['kyc']);
            $secondary = ($kyc !== null || array_key_exists(CustomerService::MODULE, $input['modules']))
                ? $this->secondarySites((string)$input['tenant_id'], $site, customer: $kyc === null) : [];
            foreach ($input['modules'] as $code => $enabled) {
                if (!in_array($code, self::MODULES, true) || !is_bool($enabled)) $this->reject('模块参数无效');
            }
            if (($input['modules']['contract'] ?? false) === true && !in_array('contract', $target->entitlements, true)) {
                if ($this->initializeContract === null) $this->reject('合约经营范围登记服务未配置');
                try { ($this->initializeContract)((int) $site->site_id); }
                catch (\Throwable $e) { $this->reject($e->getMessage()); }
            }
            foreach ($input['modules'] as $code => $enabled) {
                if (!in_array($code, self::MODULES, true) || !is_bool($enabled)) $this->reject('模块参数无效');
                if (in_array($code, $target->entitlements, true) === $enabled) continue;
                $this->writeModule((int)$site->site_id, $code, $enabled);
            }
            $grantChanged = $operationId && (new CustomerLifecycleService($this->host))->complete((string) $input['tenant_id'], $operationId, $operatorId,
                in_array(CustomerService::MODULE, $target->entitlements, true));
            $authorizationChanged = $kyc !== null && $this->setKycAuthorization((int)$site->site_id, $kyc);
            $result = $this->writer()->append((int)$input['tenant_id'], (int)$site->site_id, $version, $operatorId,
                $this->host->actorReference(), $input['reason'], authorizationChanged: $authorizationChanged);
            foreach ($secondary as $siteId => $siteVersion) {
                if ($kyc === null) {
                    $this->writeModule((int)$siteId, CustomerService::MODULE, $input['modules'][CustomerService::MODULE]);
                } elseif (!$this->setKycAuthorization((int)$siteId, $kyc)) {
                    continue;
                }
                $other = $this->writer()->append((int)$input['tenant_id'], (int)$siteId, $siteVersion, $operatorId,
                    $this->host->actorReference(), $input['reason'], authorizationChanged: $kyc !== null);
                $result['changed'] = $result['changed'] || $other['changed'];
                $result['publication_version'] = $other['publication_version'];
            }
            $result['changed'] = $result['changed'] || $grantChanged;
            return $result + ['entitlement_version'=>(string)$this->table('wl_sites')->where('site_id',$site->site_id)->value('entitlement_version')];
        }, 3);
    }

    private function setKycAuthorization(int $siteId, bool $grant): bool
    {
        $query = $this->table('wl_site_modules')->where('site_id', $siteId)->where('module_code', 'kyc');
        $row = $query->first();
        if ($row && $row->module_type !== 'business') $this->reject('KYC 模块分类异常');
        if ($grant === (bool)$row) return false;
        if ($grant) {
            $now = \Carbon\CarbonImmutable::now()->format('Y-m-d H:i:s.uP');
            $query->insert(['site_id' => $siteId, 'module_code' => 'kyc', 'module_type' => 'business',
                'enabled' => false, 'created_at' => $now, 'updated_at' => $now]);
        } else {
            $query->delete();
        }
        return true;
    }

    private function writeModule(int $siteId, string $code, bool $enabled): void
    {
        $row = $this->businessModules()->where('site_id', $siteId)->where('module_code', $code);
        $old = $row->first(['enabled']);
        if ((bool)($old->enabled ?? false) === $enabled) return;
        $now = \Carbon\CarbonImmutable::now();
        if ($old) $row->update(['enabled' => $enabled, 'updated_at' => $now]);
        else $this->table('wl_site_modules')->insert(['site_id' => $siteId, 'module_code' => $code,
            'module_type' => 'business', 'enabled' => $enabled, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function assertVersion(object $site, int $version, array $input): void
    {
        if ((string)$version !== (string)($input['expected_config_version'] ?? '')) $this->reject('站点配置已变化，请重新打开配置');
        if ((string) $site->site_id !== (string) $input['site_id']) $this->reject('默认站点已变化，请重新打开配置');
        if ((string) $site->entitlement_version !== (string) $input['expected_entitlement_version']) $this->reject('配置已被其他操作员修改，请重新打开配置');
    }

    private function assertCustomerClassification(string $siteId): void
    {
        if ($this->table('wl_site_modules')->where('site_id', $siteId)->where('module_code', CustomerService::MODULE)
            ->where('module_type', '<>', 'business')->exists()) $this->reject('客服模块分类异常，不能覆盖非业务模块');
    }

    public function toggleCustomer(array $input, int $operatorId): array
    {
        $input['modules'] = [CustomerService::MODULE => $input['enabled']];
        $input['reason'] = $this->host->actorType === 'platform'
            ? ($input['enabled'] ? '授权6MM客服，恢复白标选择' : '撤销6MM客服授权')
            : ($input['enabled'] ? '开启6MM客服（未开户时自动开通）' : '关闭6MM客服');
        $result = $this->publish($input, $operatorId);
        return $result + ['detail' => $this->detail(['tenant_id' => $input['tenant_id']])];
    }
}

