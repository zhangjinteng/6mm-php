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
$lookups = 0;
$workspace = ['merchantId'=>'6mm_wl_1','tenantId'=>123,'status'=>'active','serviceAvailable'=>true];
$lookupHttp = 200;
$http->fake(function ($request) use ($db, &$calls, &$lookups, &$workspace, &$lookupHttp) {
    if ($db->transactionLevel() !== 0) throw new RuntimeException('HTTP under transaction');
    if (!$request->hasHeader('X-Api-Key', 'private-api')) throw new RuntimeException('Wrong auth header');
    if ($request->method() === 'GET') {
        ++$lookups;
        if ($request->url() !== 'https://widget.chatvow.com/api/v1/integrations/tenants/6mm_wl_1') throw new RuntimeException('Wrong lookup URL');
        return (new Http())->response(['code'=>0,'data'=>$workspace],$lookupHttp);
    }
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
// First authorization needs provisioning permission and a configured remote API.
foreach ([[false, 'private-api'], [true, '']] as [$canProvision, $apiKey]) {
    $restricted = new BusinessConfigStore(new CustomerServiceContext($db, $http, $context->validator, null, $apiKey, 'fingerprint', 7,
        'platform', static function (): void {}, static fn()=>$canProvision, static fn()=>true));
    try { $switch($restricted, true); throw new RuntimeException('Invalid first authorization accepted'); }
    catch (\Illuminate\Validation\ValidationException $e) { $check($calls===0 && !$db->table('wl_channel_configs')->exists()); }
}
$timeoutHttp = new Http();
$timeoutHttp->fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('fixture timeout'));
$timedOutPlatform = new BusinessConfigStore(new CustomerServiceContext($db, $timeoutHttp, $context->validator, null, 'private-api', 'fingerprint', 7,
    'platform', static function (): void {}, static fn()=>true, static fn()=>true));
try { $switch($timedOutPlatform, true); throw new RuntimeException('Timed out authorization accepted'); }
catch (\Illuminate\Validation\ValidationException $e) {
    $pending = json_decode($db->table('wl_channel_configs')->value('customer_service'),true);
    $check($pending['operation']['status']==='pending' && $pending['operation']['remote_enabled'] && !$pending['operation']['enabled']);
    $check(!$platform->detail(['tenant_id'=>'1'])['platform_authorized'] && !(new CustomerService($context))->bound('1'));
}
try { $switch($platform, true); throw new RuntimeException('Retry cooldown ignored'); }
catch (\Illuminate\Validation\ValidationException $e) { $check($calls===0); }
\Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::now()->addSeconds(60));
// The remote account can be ready while the local authorization publication fails.
// Retrying must publish the confirmed result without creating the account again.
$db->statement("CREATE TRIGGER deny_grant BEFORE INSERT ON wl_site_config_themes BEGIN SELECT RAISE(ABORT,'fixture grant failure'); END");
try { $switch($platform, true); throw new RuntimeException('Grant publication failure ignored'); }
catch (\Illuminate\Database\QueryException $e) {
    $confirmedGrant = json_decode($db->table('wl_channel_configs')->value('customer_service'),true);
    $check($calls===1 && $confirmedGrant['operation']['status']==='confirmed' && $confirmedGrant['remote_status']==='active');
    $check($confirmedGrant['requested']===$pending['operation']['payload']);
    $check(!$platform->detail(['tenant_id'=>'1'])['platform_authorized']);
}
$db->statement('DROP TRIGGER deny_grant');
$result = $switch($platform, true);
\Carbon\CarbonImmutable::setTestNow();
$check($result['detail']['platform_authorized']);
$check($calls === 1 && !$store->detail(['tenant_id'=>'1'])['modules']['customer_service']);
$check((new CustomerService($context))->bound('1'));
foreach ([10,11] as $siteId) {
    $theme = json_decode($db->table('wl_site_config_themes')->where('site_id',$siteId)->orderByDesc('config_version')->value('payload'),true);
    $check($theme['config']['channels']['support'] === ['provider'=>null,'publicWidgetId'=>null]);
}
$pref = static fn () => json_decode($db->table('wl_channel_configs')->where('tenant_id',1)->value('customer_service'),true)['white_label_enabled'];
$check($pref() === false);
$audits = [];
$result = $switch($store, true);
$check($result['detail']['modules']['customer_service'] && $calls === 2);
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
catch (\Illuminate\Validation\ValidationException $e) { $check($calls === 2); }
try { $context->assertActor(8); throw new RuntimeException('Actor mismatch accepted'); }
catch (\InvalidArgumentException $e) { $check(true); }
// Closing a white label is local-only, even when the remote API is unavailable.
$offlineCalls = 0;
$offlineHttp = new Http(); $offlineHttp->fake(function () use (&$offlineCalls) { ++$offlineCalls; throw new RuntimeException('Local close made an HTTP request'); });
$offlineStore = new BusinessConfigStore(new CustomerServiceContext($db, $offlineHttp, $context->validator, null, '', 'fingerprint', 7,
    'white_label', static function (): void {}, static fn()=>true, static fn()=>true));
$beforeClose = json_decode($db->table('wl_channel_configs')->value('customer_service'),true);
$check(!$switch($offlineStore, false)['detail']['modules']['customer_service']);
$check($offlineCalls===0);
$afterClose = json_decode($db->table('wl_channel_configs')->value('customer_service'),true);
foreach (['appKey','tenant_id','merchant_id','remote_status','platform_authorized'] as $field) $check($afterClose[$field]===$beforeClose[$field]);
$check($calls===2 && $lookups===0 && !$pref());
foreach ([10,11] as $siteId) {
    $theme = json_decode($db->table('wl_site_config_themes')->where('site_id',$siteId)->orderByDesc('config_version')->value('payload'),true);
    $check($theme['config']['channels']['support'] === ['provider'=>null,'publicWidgetId'=>null]);
}
// Upgrade a historical pending white-label close without replaying remote /close.
$legacyClose = $afterClose;
$legacyClose['operation'] = ['id'=>'legacy-close', 'actor_type'=>'white_label', 'status'=>'pending',
    'enabled'=>false, 'requested_enabled'=>false, 'white_label_enabled'=>false, 'attempts'=>1, 'retry_after'=>0,
    'payload'=>['merchantId'=>'6mm_wl_1','tenantId'=>123]];
$db->table('wl_channel_configs')->where('tenant_id',1)->update(['customer_service'=>json_encode($legacyClose)]);
$switch($offlineStore, false);
$check($offlineCalls===0);
$check((new CustomerService($context))->bound('1') && $calls===2 && $lookups===0);
$check($platform->detail(['tenant_id'=>'1'])['modules']['customer_service'] && $platform->listing([])['lists'][0]['modules']['customer_service']);
$check(!$switch($platform, false)['detail']['platform_authorized'] && $pref() === false);
$suspended = json_decode($db->table('wl_channel_configs')->value('customer_service'),true);
$check($calls===3 && $lookups===1 && $suspended['remote_status']==='suspended' && $suspended['appKey']==='private-binding');
$check($switch($platform, true)['detail']['platform_authorized'] && $pref() === false);
$check(!$store->detail(['tenant_id'=>'1'])['modules']['customer_service'] && $calls === 4 && $lookups === 1);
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
catch (\Illuminate\Validation\ValidationException $e) { $check($calls === 6); }
$check($switch($platform,true)['detail']['platform_authorized'] && $calls === 7);
foreach ([10,11] as $id) {
    $theme = json_decode($db->table('wl_site_config_themes')->where('site_id',$id)->orderByDesc('config_version')->value('payload'),true);
    $check($theme['config']['channels']['support'] === ['provider'=>'6mm','publicWidgetId'=>'private-binding']);
}
$binding = static fn () => json_decode($db->table('wl_channel_configs')->where('tenant_id',1)->value('customer_service'), true);
$deleted = ['merchantId'=>'6mm_wl_1','tenantId'=>123,'status'=>'deleted','serviceAvailable'=>false,'deletedAt'=>'2026-11-25T14:10:27Z'];
foreach ([[200,['tenantId'=>456]], [200,['merchantId'=>'other']], [200,['status'=>'not_found','tenantId'=>null]],
    [404,[]], [200,['status'=>'deleting']], [200,['serviceAvailable'=>true]]] as [$lookupHttp,$override]) {
    $workspace = array_replace($deleted,$override);
    try { $switch($platform,false); throw new RuntimeException('Unverified deletion accepted'); }
    catch (\Illuminate\Validation\ValidationException $e) {
        $check($calls === 7 && $binding()['tenant_id']==='123' && $pref() && $store->detail(['tenant_id'=>'1'])['modules']['customer_service']);
    }
    // Independent fixtures: discard only the preceding simulated operation.
    $record=$binding(); unset($record['operation']);
    $db->table('wl_channel_configs')->where('tenant_id',1)->update(['customer_service'=>json_encode($record)]);
}
$workspace=$deleted; $lookupHttp=200;
$db->statement("CREATE TRIGGER deny_theme BEFORE INSERT ON wl_site_config_themes BEGIN SELECT RAISE(ABORT,'fixture publication failure'); END");
try { $switch($platform,false); throw new RuntimeException('Publication failure ignored'); }
catch (\Illuminate\Database\QueryException $e) {
    $check($binding()['operation']['status']==='confirmed' && $binding()['appKey']==='private-binding' && $binding()['platform_authorized']);
}
$db->statement('DROP TRIGGER deny_theme');
$confirmed=$binding(); $lookupsBeforeRetry=$lookups;
$db->table('wl_channel_configs')->where('tenant_id',1)->update(['customer_service'=>json_encode(array_replace($confirmed,['tenant_id'=>'456','appKey'=>'replacement']))]);
try { $switch($platform,false); throw new RuntimeException('Cleared a replacement workspace'); }
catch (\Illuminate\Validation\ValidationException $e) { $check($binding()['appKey']==='replacement' && $binding()['tenant_id']==='456'); }
$db->table('wl_channel_configs')->where('tenant_id',1)->update(['customer_service'=>json_encode($confirmed)]);
$switch($platform,false);
$check($lookups===$lookupsBeforeRetry);
$check($calls===7 && !$binding()['platform_authorized'] && $pref() && !isset($binding()['tenant_id']) && !isset($binding()['appKey']));
$check($binding()['merchant_id']==='6mm_wl_1' && $binding()['remote_status']==='deleted');
foreach ([10,11] as $id) {
    $theme=json_decode($db->table('wl_site_config_themes')->where('site_id',$id)->orderByDesc('config_version')->value('payload'),true);
    $check($theme['config']['channels']['support'] === ['provider'=>null,'publicWidgetId'=>null]);
}
$switch($platform,true);
$check($calls===8 && $binding()['status']==='bound');
$switch($store,false);
$check($calls===8 && $binding()['platform_authorized'] && !$pref() && $binding()['appKey']==='private-binding' && $binding()['tenant_id']==='123');
$switch($platform,false);
$db->table('wl_sites')->insert(['site_id'=>12,'tenant_id'=>1]);
try { $switch($platform, true); throw new RuntimeException('Unpublished secondary accepted'); }
catch (\Illuminate\Validation\ValidationException $e) { $check($calls === 8 && !$platform->detail(['tenant_id'=>'1'])['platform_authorized']); }
echo "Tenant customer service: {$checks} checks passed\n";
