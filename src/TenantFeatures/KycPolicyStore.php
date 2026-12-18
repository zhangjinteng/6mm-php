<?php

declare(strict_types=1);

namespace SixMm\Shared\TenantFeatures;

use Illuminate\Support\Str;

/** Only called for a tenant-scoped, enabled site resolved by FeatureConfigStore. */
final class KycPolicyStore
{
    public const SCENES = ['withdraw', 'transfer', 'contract_order', 'prediction', 'copy_trade'];
    public const MODES = ['OFF', 'REMIND', 'REQUIRED'];

    public function __construct(private \Closure $table) {}

    private function grant(int $site)
    {
        return ($this->table)('wl_site_modules')->where('site_id', $site)
            ->where('module_type', 'business')->where('module_code', 'kyc');
    }

    public function read(int $site, bool $lock = false): ?array
    {
        $module = $this->grant($site)->first();
        if (!$module) return null;

        $query = ($this->table)('wl_site_kyc_policies')->where('site_id', $site)->orderBy('scene');
        if ($lock) $query->lockForUpdate();
        $modes = array_fill_keys(self::SCENES, 'OFF');
        $versions = [];
        foreach ($query->get() as $row) {
            if (!isset($modes[$row->scene]) || !in_array($row->mode, self::MODES, true)) {
                throw new FeatureConfigException('KYC 场景策略异常，请联系管理员');
            }
            $modes[$row->scene] = $row->mode;
            $versions[$row->scene] = (int)$row->revision;
        }
        $channel = ($this->table)('wl_site_channels')->where('site_id', $site)->where('channel', 'didit');
        if ($lock) $channel->lockForUpdate();
        $ready = (bool)$channel->value('enabled');
        return [
            'enabled' => (bool)$module->enabled, 'scenes' => $modes, 'didit_enabled' => $ready,
            'revision' => hash('sha256', json_encode([$site, $module->created_at, $module->updated_at,
                (bool)$module->enabled, $versions, $modes], JSON_THROW_ON_ERROR)),
        ];
    }

    /** Called inside the same publication transaction as the feature flags and audit. */
    public function save(int $tenant, int $site, int $operator, array $input, string $now): ?array
    {
        $before = $this->read($site, true);
        if (!$before) throw new FeatureConfigException('当前站点未获 KYC 授权');
        if (!is_string($input['revision'] ?? null) || !hash_equals($before['revision'], $input['revision'])) {
            throw new FeatureConfigException('KYC 配置已变化，请刷新后重试');
        }
        $enabled = $input['enabled'] ?? null;
        $scenes = $input['scenes'] ?? null;
        if (!is_bool($enabled) || !is_array($scenes) || count($scenes) !== count(self::SCENES)) {
            throw new FeatureConfigException('KYC 开关或场景参数不正确');
        }
        foreach (self::SCENES as $scene) {
            if (!in_array($scenes[$scene] ?? null, self::MODES, true)) {
                throw new FeatureConfigException('KYC 场景或认证模式不正确');
            }
        }
        if ($enabled && in_array('REQUIRED', $scenes, true) && !$before['didit_enabled']) {
            throw new FeatureConfigException('请先启用本站 Didit 认证渠道，再启用强制认证');
        }
        $changed = array_diff_assoc($scenes, $before['scenes']);
        if (!$changed && $enabled === $before['enabled']) return null;
        $requestId = (string)Str::uuid();
        foreach ($changed as $scene => $mode) {
            $key = ['site_id' => $site, 'scene' => $scene];
            $policy = ($this->table)('wl_site_kyc_policies')->where($key);
            $previous = $policy->value('revision');
            $values = ['mode' => $mode, 'revision' => (int)$previous + 1];
            if ($previous === null) {
                $policy->insert($key + $values + ['updated_at' => $now]);
            } elseif ($policy->where('revision', $previous)->update($values + ['updated_at' => $now]) !== 1) {
                throw new FeatureConfigException('KYC 配置已变化，请刷新后重试');
            }
            ($this->table)('wl_site_kyc_policy_audits')->insert($key + $values + [
                'tenant_id' => $tenant, 'operator_id' => $operator, 'request_id' => $requestId, 'created_at' => $now,
            ]);
        }
        if ($enabled !== $before['enabled']) {
            if ($this->grant($site)->update(['enabled' => $enabled, 'updated_at' => $now]) !== 1) {
                throw new FeatureConfigException('KYC 授权已变化');
            }
        }
        return ['request_id' => $requestId, 'previous_enabled' => $before['enabled'], 'enabled' => $enabled,
            'before' => array_intersect_key($before['scenes'], $changed), 'scenes' => $changed];
    }
}
