<?php
declare(strict_types=1);

require_once getenv('SIXMM_TEST_AUTOLOAD') ?: dirname(__DIR__).'/vendor/autoload.php';
require_once __DIR__.'/fixtures/site_publication.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Translation\{ArrayLoader, Translator};
use Illuminate\Validation\{Factory as Validator, ValidationException};
use SixMm\Shared\TenantConfig\ConfigSnapshotWriter;
use SixMm\Shared\TenantCustomerService\{BusinessConfigStore, CustomerServiceContext};

$capsule = new Capsule();
$capsule->addConnection(['driver'=>'sqlite', 'database'=>':memory:']);
$db = $capsule->getConnection();
$db->statement("CREATE TABLE wl_tenants (tenant_id integer PRIMARY KEY, tenant_name text, status text DEFAULT 'enabled')");
$db->statement("CREATE TABLE wl_sites (site_id integer PRIMARY KEY, tenant_id integer, site_name text, status text DEFAULT 'enabled', entitlement_version integer, updated_at text, brand_draft text)");
$db->statement('CREATE TABLE wl_site_modules (site_id integer, module_code text, module_type text, enabled boolean, created_at text, updated_at text, PRIMARY KEY(site_id,module_code))');
$db->statement("CREATE TABLE wl_channel_configs (tenant_id integer PRIMARY KEY, customer_service text DEFAULT '{}', updated_by integer, created_at text, updated_at text)");
$other = ['siteId'=>20, 'tenantId'=>2, 'entitlementVersion'=>1, 'entitlements'=>[], 'domains'=>['other.example'], 'status'=>'enabled'];
publicationFixture($db, [$other]);
$db->table('wl_tenants')->insert([['tenant_id'=>1, 'tenant_name'=>'alpha'], ['tenant_id'=>2, 'tenant_name'=>'beta']]);
foreach ([10, 11, 20] as $site) $db->table('wl_sites')->insert([
    'site_id'=>$site, 'tenant_id'=>$site === 20 ? 2 : 1, 'site_name'=>'Site'.$site, 'entitlement_version'=>1,
]);
$db->table('wl_site_domains')->insert(['site_id'=>20, 'domain'=>'other.example', 'is_primary'=>true]);
$db->table('wl_site_config_domains')->insert(['site_id'=>20, 'domain'=>'other.example']);
$db->table('wl_site_modules')->insert(['site_id'=>10, 'module_code'=>'news', 'module_type'=>'feature', 'enabled'=>true]);
$db->table('wl_sites')->where('site_id',10)->update(['brand_draft'=>json_encode([
    'template_id'=>'6mm', 'logo_text'=>'Draft brand', 'color_primary'=>'#123456',
])]);
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    ++$checks; if (!$ok) throw new RuntimeException($message);
};
$denied = static function (callable $action) use ($check): void {
    try { $action(); } catch (ValidationException $e) { $check(true, 'rejected'); return; }
    throw new RuntimeException('Invalid operation accepted');
};
$http = new Http(); $calls = 0; $contractCalls = 0;
$http->fake(function () use (&$calls, $db, $check) {
    $check($db->transactionLevel() === 0, 'Remote call inside transaction');
    ++$calls;
    return (new Http())->response(['code'=>0, 'data'=>['created'=>true, 'tenantId'=>123, 'appKey'=>'fixture-widget']], 200);
});
$context = static fn (string $actor, bool $allowed = true) => new CustomerServiceContext(
    $db, $http, new Validator(new Translator(new ArrayLoader(), 'en')), null, 'fixture-key', 'fixture', 7,
    $actor, static function (): void {}, static fn ()=>$allowed, static fn ()=>$allowed
);
$register = static function (int $site) use (&$contractCalls): void { ++$contractCalls; };
$platform = new BusinessConfigStore($context('platform'), $register);
$whiteLabel = new BusinessConfigStore($context('white_label'));
$input = static function (BusinessConfigStore $store, array $modules) {
    $detail = $store->detail(['tenant_id'=>'1']);
    return ['tenant_id'=>'1', 'site_id'=>'10', 'expected_config_version'=>$detail['config_version'],
        'expected_entitlement_version'=>$detail['entitlement_version'], 'reason'=>'fixture publication', 'modules'=>$modules];
};
$latest = static fn (int $site=10) => $db->table('wl_site_config_snapshots')->where('site_id', $site)->orderByDesc('config_version')->first();
$check($platform->detail(['tenant_id'=>'1'])['config_version'] === '0', 'First version is zero');
$check(!$latest(), 'Detail must not initialize');
$denied(fn ()=>$whiteLabel->publish($input($whiteLabel, ['customer_service'=>true]), 7));
$denied(fn ()=>(new BusinessConfigStore($context('platform', false)))->publish($input($platform, ['contract'=>true]), 7));
$denied(fn ()=>$platform->publish(array_replace($input($platform, ['contract'=>true]), ['site_id'=>'20']), 7));
$denied(fn ()=>$platform->publish(array_replace($input($platform, ['contract'=>true]), ['expected_config_version'=>'8']), 7));
$check(!$latest() && $calls === 0 && $contractCalls === 0, 'Rejected requests have no side effects');

// Local publication rolls back together; the confirmed remote binding remains
// durable so a retry never provisions the account twice.
$db->statement("CREATE TRIGGER deny_theme BEFORE INSERT ON wl_site_config_themes BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
try { $platform->publish($input($platform, ['customer_service'=>true]), 7); throw new RuntimeException('Expected failure'); }
catch (\Illuminate\Database\QueryException $e) {}
$config = json_decode($db->table('wl_channel_configs')->value('customer_service'),true);
$check(!$latest() && !($config['platform_authorized'] ?? false) && $config['operation']['status']==='confirmed', 'Grant and snapshot rolled back, confirmed remote result retained');
$check(!$db->table('wl_site_auth_policies')->exists() && !$db->table('wl_site_email_templates')->exists(), 'Initialization rolled back');
$check($db->table('wl_site_config_publications')->count() === 1 && $calls === 1 && $config['status']==='bound', 'No publication after failure, remote account bound once');
$db->statement('DROP TRIGGER deny_theme');

$grant = $input($platform, ['customer_service'=>true]);
$platform->publish($grant, 7);
$check($platform->detail(['tenant_id'=>'1'])['platform_authorized'], 'Platform grant saved without domain');
$check(!$whiteLabel->detail(['tenant_id'=>'1'])['modules']['customer_service'] && $calls === 1, 'Grant keeps initial white-label preference off and reuses confirmed account');
foreach ([10, 11] as $site) {
    $row = $latest($site); $payload = json_decode($row->payload, true);
    $check($payload['domains'] === [], 'Empty domains must be a JSON array');
    $check(hash('sha256', $row->payload) === $row->payload_sha256, 'Valid checksum');
    $check($row->previous_config_version === null && $payload['entitlementVersion'] === 1, 'First publication metadata');
    $theme = json_decode($db->table('wl_site_config_themes')->where('site_id', $site)->orderByDesc('config_version')->value('payload'), true);
    $check($theme['bindings'] === [], 'No theme domain bindings');
    if ($site === 10) {
        $check($theme['config']['templateId'] === '6mm' && $theme['config']['brand']['logoText'] === 'Draft brand'
            && $theme['config']['appearance']['colorPrimary'] === '#123456', 'First publication preserves existing brand draft');
    }
}
$check($db->table('wl_site_config_domains')->count() === 1, 'No fabricated domain routes');
$check($latest(20)->payload === json_encode($other), 'Other tenant untouched');
$denied(fn ()=>$platform->publish($grant, 7));

$contract = $input($platform, ['contract'=>true, 'seconds'=>true]);
$platform->publish($contract, 7);
$payload = json_decode($latest()->payload, true);
$check($contractCalls === 1 && $payload['domains'] === [], 'Contract registration preserved');
$check($payload['entitlements'] === ['contract', 'news', 'seconds'] && $payload['entitlementVersion'] === 2, 'Modules and version published');
$version = $latest()->config_version;
$check(!$platform->publish($input($platform, ['contract'=>true]), 7)['changed'], 'No-op does not publish');
$check($version === $latest()->config_version, 'No-op retains version');
$whiteLabel->publish($input($whiteLabel, ['customer_service'=>true]), 7);
$check($calls === 2 && $whiteLabel->detail(['tenant_id'=>'1'])['modules']['customer_service'], 'White-label activation works without domains');
$check(json_decode($latest(11)->payload, true)['entitlements'] === ['customer_service'], 'Secondary site synchronized');

$writer = new ConfigSnapshotWriter($db->table(...), static function (string $message): never {
    throw ValidationException::withMessages(['config'=>$message]);
});
$before = $latest();
$db->transaction(function () use ($db, $writer, $before): void {
    $writer->lock();
    $db->table('wl_site_domains')->insert(['site_id'=>10, 'domain'=>'alpha.example', 'is_primary'=>true]);
    $writer->append(1, 10, $before->config_version, 7, 'platform-admin:7', 'bind domain', bindingBrand: []);
});
$after = json_decode($latest()->payload, true); $expected = json_decode($before->payload, true); $expected['domains'] = ['alpha.example'];
$check($after === $expected, 'Binding later preserves published settings');
$check($db->table('wl_site_config_domains')->where('domain', 'alpha.example')->value('site_id') === 10, 'Binding adds route');
$theme = json_decode($db->table('wl_site_config_themes')->where('site_id',10)->orderByDesc('config_version')->value('payload'), true);
$check($theme['config']['brand']['logoText'] === 'Draft brand', 'Binding does not discard brand');
$db->table('wl_site_domains')->where('site_id', 10)->delete();
$denied(fn ()=>$platform->publish($input($platform, ['seconds'=>false]), 7));
$check(json_decode($latest()->payload, true) === $after, 'Ordinary save cannot silently unbind last domain');
$check((bool)$db->table('wl_site_modules')->where('site_id',10)->where('module_code','seconds')->value('enabled'), 'Failed save rolls back module');
echo "Business without domains: {$checks} checks passed\n";
