<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as Validator;
use SixMm\Shared\TenantCustomerService\{BusinessConfigStore, CustomerService, CustomerServiceContext};

$capsule = new Capsule(); $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']); $db = $capsule->getConnection();
$db->statement('CREATE TABLE wl_tenants (tenant_id integer PRIMARY KEY, tenant_name text, status text DEFAULT \'enabled\')');
$db->statement('CREATE TABLE wl_sites (site_id integer PRIMARY KEY, tenant_id integer, site_name text, status text DEFAULT \'enabled\', entitlement_version integer, updated_at text)');
$db->statement('CREATE TABLE wl_site_modules (site_id integer, module_code text, module_type text, enabled boolean, created_at text, updated_at text, PRIMARY KEY(site_id,module_code))');
$db->statement("CREATE TABLE wl_channel_configs (tenant_id integer PRIMARY KEY, customer_service text DEFAULT '{}', updated_by integer, created_at text, updated_at text)");
$db->statement('CREATE TABLE wl_config_snapshots (snapshot_version integer PRIMARY KEY, schema_version integer, payload text, payload_sha256 text, previous_snapshot_version integer, rollback_of_snapshot_version integer, published_by text, publish_reason text, published_at text)');
$sites = [];
foreach ([10, 11, 20] as $id) {
    $tenant = $id === 20 ? 2 : 1;
    $db->table('wl_sites')->insert(['site_id' => $id, 'tenant_id' => $tenant, 'site_name' => 'Site'.$id, 'entitlement_version' => 3]);
    $db->table('wl_site_modules')->insert(['site_id' => $id, 'module_code' => 'contract', 'module_type' => 'business', 'enabled' => true]);
    $sites[] = ['siteId' => $id, 'tenantId' => $tenant, 'entitlementVersion' => 3, 'entitlements' => ['contract'], 'domains' => ["site$id.example"], 'status' => 'enabled'];
}
$db->table('wl_tenants')->insert([['tenant_id' => 1, 'tenant_name' => 'alpha'], ['tenant_id' => 2, 'tenant_name' => 'beta']]);
$json = json_encode(['schemaVersion' => 4, 'snapshotVersion' => 8, 'sites' => $sites, 'extension' => (object) []]);
$db->table('wl_config_snapshots')->insert(['snapshot_version' => 8, 'schema_version' => 4, 'payload' => $json, 'payload_sha256' => hash('sha256', $json)]);
require __DIR__.'/fixtures/site_publication.php';
publicationFixture($db,$sites);
foreach ($sites as $site) $db->table('wl_site_domains')->insert(['site_id'=>$site['siteId'],'domain'=>$site['domains'][0], 'is_primary'=>true]);
$checks = 0; $check = static function (bool $ok) use (&$checks): void { ++$checks; if (!$ok) throw new RuntimeException('Customer check #'.$checks.' failed'); };
$http = new Http(); $calls = 0;
$http->fake(function ($request) use ($db, &$calls) {
    if ($db->transactionLevel() !== 0) throw new RuntimeException('HTTP under transaction');
    ++$calls;
    if (str_ends_with($request->url(), '/close')) return (new Http())->response(['code'=>0,'data'=>[
        'merchantId'=>'6mm_wl_1','tenantId'=>123,'status'=>'suspended','changed'=>false]],200);
    return (new Http())->response(['code' => 0, 'data' => ['created' => true, 'tenantId' => 123, 'appKey' => 'private-binding']], 200);
});
$audits = [];
$context = new CustomerServiceContext($db, $http, new Validator(new Translator(new ArrayLoader(), 'en')),
    null, 'private-api', 'fingerprint', 7, 'white_label',
    static function (array $change) use (&$audits): void { $audits[] = $change; }, static fn () => true, static fn () => true);
$store = new BusinessConfigStore($context);
$contract = $db->table('wl_site_modules')->where('site_id', 10)->where('module_code', 'contract');
$contract->update(['enabled' => false]); // Snapshot still grants contract.
$check(!$store->detail(['tenant_id' => '1'])['modules']['contract']);
$check($store->listing([])['lists'][0]['enabled_count'] === 0);
$check($store->detail(['tenant_id' => '2'])['modules']['contract']);
try { $store->toggleCustomer(['tenant_id' => '1', 'site_id' => '10', 'expected_entitlement_version' => '3', 'expected_config_version' => '8', 'enabled' => true], 7); throw new RuntimeException('Mismatched snapshot accepted'); }
catch (\Illuminate\Validation\ValidationException $e) { $check($calls === 0); }
$contract->update(['enabled' => true]);
$check(!$store->detail(['tenant_id' => '1'])['modules']['customer_service']);
$switch = static function (BusinessConfigStore $actor, bool $enabled): array {
    $detail = $actor->detail(['tenant_id'=>'1']);
    return $actor->toggleCustomer(['tenant_id'=>'1','site_id'=>'10','expected_entitlement_version'=>$detail['entitlement_version'],
        'expected_config_version'=>$detail['config_version'],'enabled'=>$enabled], 7);
};
try { $switch($store, true); throw new RuntimeException('White label granted itself access'); }
catch (\Illuminate\Validation\ValidationException $e) { $check($calls === 0 && !$db->table('wl_channel_configs')->exists()); }
$platform = new BusinessConfigStore(new CustomerServiceContext($db, $http, $context->validator, null, 'private-api', 'fingerprint', 7,
    'platform', static function (array $change) use (&$audits): void { $audits[] = $change; }, static fn()=>true, static fn()=>true));
$result = $switch($platform, true);
$check($result['detail']['platform_authorized']);
$check($calls === 0 && !$store->detail(['tenant_id'=>'1'])['modules']['customer_service']);
$pref = static fn () => json_decode($db->table('wl_channel_configs')->where('tenant_id',1)->value('customer_service'),true)['white_label_enabled'];
$check($pref() === false);
$audits = [];
$result = $switch($store, true);
$check($result['detail']['modules']['customer_service'] && $calls === 1);
$check($db->table('wl_site_modules')->where('module_code', 'customer_service')->count() === 2);
$check(!$db->table('wl_site_modules')->where('site_id', 20)->where('module_code', 'customer_service')->exists());
$check($db->table('wl_channel_configs')->value('updated_by') === 7 && $pref() === true);
$check($db->table('wl_site_config_publications')->orderByDesc('publication_version')->value('published_by') === 'white-label-admin:7');
$check((new CustomerService($context))->bound('1'));
$stored = json_decode($db->table('wl_channel_configs')->value('customer_service'), true);
$check($stored['provider'] === '6mm' && $stored['appKey'] === 'private-binding' && !array_key_exists('app_key_encrypted', $stored));
$check($context->ready());
$check(count($audits) === 3 && !str_contains(json_encode($audits), 'private-'));
$public = CustomerService::publicConfig(json_decode($db->table('wl_channel_configs')->value('customer_service'), true), '1', true, true);
$check(!str_contains(json_encode($public), 'private-') && !array_key_exists('app_key_encrypted', $public));
$check($public['provider'] === '6mm' && $public['app_key_configured'] && !array_key_exists('appKey', $public));
$legacyCrypto = new Encrypter(str_repeat('L', 32), 'AES-256-CBC');
$legacy = ['provider'=>'sixmm','status'=>'bound','tenant_id'=>'123','merchant_id'=>'6mm_wl_1',
    'app_key_encrypted'=>$legacyCrypto->encryptString('private-legacy')];
$legacyContext = new CustomerServiceContext($db, $http, new Validator(new Translator(new ArrayLoader(), 'en')),
    $legacyCrypto, 'private-api', 'fingerprint', 7, 'white_label', static function (): void {}, static fn()=>true, static fn()=>true);
$converted = $legacyContext->normalizeBinding($legacy);
$check($converted['provider'] === '6mm' && $converted['appKey'] === 'private-legacy' && !isset($converted['app_key_encrypted']));
$check(CustomerService::publicConfig($legacy,'1')['provider'] === '6mm');
$check(!str_contains(json_encode(CustomerService::publicConfig($converted,'1')), 'private-legacy'));
$db->table('wl_channel_configs')->where('tenant_id',1)->update(['customer_service'=>json_encode($legacy)]);
$check((new CustomerService($legacyContext))->bound('1'));
$check(json_decode($db->table('wl_channel_configs')->where('tenant_id',1)->value('customer_service'),true)['provider']==='sixmm');
$db->table('wl_channel_configs')->where('tenant_id',1)->update(['customer_service'=>json_encode($stored)]);
try { $context->normalizeBinding($legacy); throw new RuntimeException('Undecryptable legacy accepted'); }
catch (\Illuminate\Validation\ValidationException $e) { $check(true); }
foreach ([null, '', [], str_repeat('x',4097)] as $bad) {
    try { $context->normalizeBinding(['provider'=>'6mm','appKey'=>$bad]); throw new RuntimeException('Invalid key accepted'); }
    catch (\Illuminate\Validation\ValidationException $e) { $check(true); }
}
$mixed = $context->normalizeBinding($legacy + ['appKey'=>'private-preferred']);
$check($mixed['appKey'] === 'private-preferred' && !isset($mixed['app_key_encrypted']));
try { $store->toggleCustomer(['tenant_id' => '1', 'site_id' => '10', 'expected_entitlement_version' => '3', 'expected_config_version' => '8', 'enabled' => true], 7); throw new RuntimeException('Stale write accepted'); }
catch (\Illuminate\Validation\ValidationException $e) { $check($calls === 1); }
try { $context->assertActor(8); throw new RuntimeException('Actor mismatch accepted'); }
catch (\InvalidArgumentException $e) { $check(true); }
$check(!$switch($store, false)['detail']['modules']['customer_service']);
$check($platform->detail(['tenant_id'=>'1'])['modules']['customer_service'] && $platform->listing([])['lists'][0]['modules']['customer_service']);
$check(!$switch($platform, false)['detail']['platform_authorized'] && $pref() === false);
$check($switch($platform, true)['detail']['platform_authorized'] && $pref() === false);
$check(!$store->detail(['tenant_id'=>'1'])['modules']['customer_service'] && $calls === 2);
$check($switch($store, true)['detail']['platform_authorized']);
// A legacy active tenant has no remembered choice until the next click.
$legacyActive = json_decode($db->table('wl_channel_configs')->where('tenant_id',1)->value('customer_service'),true);
unset($legacyActive['white_label_enabled']);
$db->table('wl_channel_configs')->where('tenant_id',1)->update(['customer_service'=>json_encode($legacyActive)]);
$check(!$switch($platform, false)['detail']['platform_authorized']);
$check($pref() === true);
foreach ([10,11] as $id) {
    $payload = $db->table('wl_site_config_snapshots')->where('site_id',$id)->orderByDesc('config_version')->value('payload');
    $check(json_decode($payload,true)['entitlements'] === ['contract']);
}
try { $switch($store, true); throw new RuntimeException('Revoked tenant reopened service'); }
catch (\Illuminate\Validation\ValidationException $e) { $check($calls === 4); }
$check($switch($platform,true)['detail']['platform_authorized'] && $calls === 5);
foreach ([10,11] as $id) {
    $theme = json_decode($db->table('wl_site_config_themes')->where('site_id',$id)->orderByDesc('config_version')->value('payload'),true);
    $check($theme['config']['channels']['support'] === ['provider'=>'6mm','publicWidgetId'=>'private-binding']);
}
$switch($platform,false);
$db->table('wl_sites')->insert(['site_id'=>12,'tenant_id'=>1]);
try { $switch($platform, true); throw new RuntimeException('Unpublished secondary accepted'); }
catch (\Illuminate\Validation\ValidationException $e) { $check($calls === 6 && !$platform->detail(['tenant_id'=>'1'])['platform_authorized']); }
echo "Tenant customer service: {$checks} checks passed\n";
