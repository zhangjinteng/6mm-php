<?php
declare(strict_types=1);

use Illuminate\Database\SQLiteConnection;
use SixMm\Shared\TenantBrand\{BindingDns,DomainBindings,DomainConfigException,DomainDns,DomainLambdaRuntime};
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';
function check(bool $ok,string $why): void { if (!$ok) throw new RuntimeException($why); }
function denied(callable $f): void { try {$f();} catch(DomainConfigException){return;} throw new RuntimeException('Expected rejection'); }
$db=new SQLiteConnection(new PDO('sqlite::memory:'),':memory:','',['driver'=>'sqlite']);
foreach ([
    'create table wl_tenants(tenant_id integer primary key,domain_binding_limit integer default 3 not null)',
    'insert into wl_tenants(tenant_id,domain_binding_limit) values (1,5),(2,3)',
    'create table wl_sites(site_id integer,tenant_id integer,status text)',
    'create table wl_site_domains(site_id integer,domain text unique,is_primary integer)',
    'create table wl_site_config_snapshots(site_id integer, config_version integer)',
    'create table wl_domain_bindings(binding_id text primary key,tenant_id integer,site_id integer,domain text,dns_zone text,
        ownership_token text,cloudfront_tenant_id text,status text,actor_type text,operator_id integer,attempts integer default 0,
        next_check_at text,lease_id text,last_error text,upstream_details text,created_at text,updated_at text,
        domain_role text not null default "website")',
    "create unique index live_domain on wl_domain_bindings(domain) where status <> 'deleted'",
    "insert into wl_sites values(10,1,'enabled'),(20,2,'enabled')",
    "insert into wl_site_domains values(10,'old.example.com',1),(20,'elsewhere.example',1)",
    'insert into wl_site_config_snapshots values(10,8),(20,3)',
] as $sql) $db->statement($sql);
$dns=new class implements BindingDns {
    public bool $ready=false;
    public ?string $missing = null;
    public array $checked = [];
    public function zone(string $d):string {
        foreach (['delegated.example.com','quota.example.com','second.example.com','legacy.example.com','batch.example.com',
            'published.example.com','conflict.example.com','cancel.example.com'] as $zone) {
            if ($d === $zone || str_ends_with($d,'.'.$zone)) return $zone;
        }
        return 'example.com';
    }
    public function records(object $b):array {return (new DomainDns(['cname_target'=>'target.example.net']))->records($b);}
    public function verify(object $b,bool $ownershipOnly=false):void {
        if ($ownershipOnly) return;
        $this->checked[] = $b->domain;
        if (!$this->ready || $b->domain === $this->missing) throw new DomainConfigException('missing routing record',DomainDns::ROUTING_PENDING);
    }
};
$p=new DomainBindings($db,$dns,'platform',''); $w=new DomainBindings($db,$dns,'white_label','');
$domain='shop.example.com'; $rows=$db->table('wl_domain_bindings');
$pub=function($b,$add) use($p,$db) {
    $input=$p->publishInput($b,$add);
    $db->table('wl_site_domains')->where('site_id',$b->site_id)->delete();
    foreach ($input['domains'] as $row) $db->table('wl_site_domains')->insert($row+['site_id'=>$b->site_id]);
};
$never=fn()=>throw new RuntimeException('unexpected invocation');
check($p->listing(1,10)===[],'no legacy markers');
denied(fn()=>$w->listing(1,20)); denied(fn()=>$p->prepare(1,10,9,'elsewhere.example'));
foreach (['platform','white_label'] as $actor) {
    check(!(new DomainBindings($db,$dns,$actor,''))->allowsRootDomains(),'apex is off by default');
    denied(fn()=>(new DomainBindings($db,$dns,$actor,''))->prepare(1,10,9,'example.com'));
    check($rows->count()===0,'disabled apex must not reserve the website or companions');
    $enabled = new DomainBindings($db,$dns,$actor,'',true);
    check($enabled->allowsRootDomains(),'configured apex support is reported');
    $db->beginTransaction();
    try {
        $enabled->prepare(1,10,9,'example.com');
        check($db->table('wl_domain_bindings')->where('domain','example.com')->value('domain_role') === 'website',
            'enabled apex can be reserved as a website');
        check($rows->count()===3,'apex and its two companions use existing quota logic');
    } finally { $db->rollBack(); }
}
foreach (['api','ws'] as $role) $rows->insert(['binding_id'=>'old-'.$role,'tenant_id'=>1,'site_id'=>10,
    'domain'=>$role.'.example.com','dns_zone'=>'example.com','domain_role'=>$role,'status'=>'active']);
$w->prepare(1,10,9,'Shop.Example.com.'); $p->prepare(1,10,9,$domain);
$website=fn()=>$db->table('wl_domain_bindings')->where('domain',$domain)->where('domain_role','website');
$id=$website()->value('binding_id'); check($website()->count()===1,'dedup across apps'); denied(fn()=>$p->prepare(2,20,8,$domain));
$p->verifyOwnership(1,10,$domain);
check($w->listing(1,10)[0]['ownershipVerified'] && $website()->value('status')==='waiting_for_dns','TXT verification resumes across hosts without scheduling Lambda');
$p->verify(1,10,9,$domain);
check($p->listing(1,10)[0]['dnsAutoChecking'] && $p->sweep($never,$never,$never)===0,'no AWS before routing proof');
denied(fn()=>$db->transaction(fn()=>$p->guardSave(['tenant_id'=>1,'site_id'=>10,'domains'=>[['domain'=>$domain,'is_primary'=>true]]])));
$dns->ready=true; $w->verify(1,10,9,$domain);
$w->sweep(fn()=>throw new RuntimeException('timeout'),$pub,static fn()=>null);
$due=fn()=>$db->table('wl_domain_bindings')->where('binding_id',$id)->update(['next_check_at'=>'2000-01-01']);
$binding=fn()=>$db->table('wl_domain_bindings')->where('binding_id',$id);
check($w->listing(1,10)[0]['canRetryEarly'] && !$w->listing(1,10)[0]['retryable'],'backoff permits manual retry without stopping polling');
$pending=$binding()->value('next_check_at');
$w->retry(2,20,$domain);
check($binding()->value('next_check_at')===$pending,'other tenants cannot expedite this binding');
$binding()->update(['lease_id'=>'worker']);
$w->retry(1,10,$domain);
check($binding()->value('next_check_at')===$pending && !$w->listing(1,10)[0]['canRetryEarly'],'do not disturb claimed work');
$binding()->update(['lease_id'=>null,'attempts'=>9]);
$w->retry(1,10,$domain);
$queued=$binding()->first();
check((int)$queued->attempts===9 && strtotime($queued->next_check_at)<=time() && !$w->listing(1,10)[0]['canRetryEarly'],'manual retry advances time only');
$w->retry(1,10,$domain);
check($binding()->value('next_check_at')===$queued->next_check_at,'repeat click leaves queued work alone');
$w->sweep(fn()=>throw new RuntimeException('timeout'),$pub,static fn()=>null);
check((int)$binding()->value('attempts')===10 && $binding()->value('next_check_at')===null && $w->listing(1,10)[0]['retryable'],'tenth failure still pauses');
$w->retry(1,10,$domain);
check((int)$binding()->value('attempts')===0,'explicit restart after exhaustion resets attempts');
$w->sweep(function($action,$b)use($id){check($action==='createDomain' && $b->binding_id===$id,'replay same id');
    return ['tenantId'=>'aws-7','status'=>'deploying'];},$pub,$never);
check(!$db->table('wl_site_domains')->where('domain',$domain)->exists(),'not published while deploying');
$due(); $w->sweep(function($action,$b){check($action==='getDomainStatus' && $b->cloudfront_tenant_id==='aws-7','poll AWS tenant');
    return ['tenantId'=>'aws-7','status'=>'active'];},$pub,$never);
check($db->table('wl_site_domains')->where('site_id',10)->where('is_primary',1)->value('domain')==='old.example.com','primary unchanged');
check($db->table('wl_site_domains')->where('domain',$domain)->exists(),'published when active');
check($w->quota(1,10)===['used'=>4,'limit'=>5],'published website counts once, and API and WS each occupy a slot');
$db->statement("insert into wl_sites values(11,1,'enabled')");
$db->statement("insert into wl_site_domains values(11,'another.example',1)");
denied(fn()=>$p->prepare(1,10,9,'overflow.example.com'));
$p->prepare(1,10,9,$domain); // existing reservation is still idempotent
denied(fn()=>$w->setLimit(1,10,10,$never));
$audit=[];
$p->setLimit(1,10,2,function($old,$new)use(&$audit){$audit[]=[$old,$new];});
check($audit===[[5,2]],'platform change audited');
try { $p->setLimit(1,10,8,$never); throw new LogicException('expected audit failure'); }
catch(RuntimeException $e) { check($e->getMessage()==='unexpected invocation','audit failure propagated'); }
check($w->quota(1,10)===['used'=>5,'limit'=>2],'lowering preserves existing domains');
$p->remove(1,10,8,$domain,$pub);
check($p->quota(1,10)['used']===5,'deleting still reserves capacity');
denied(fn()=>$w->prepare(2,20,9,$domain));
$p->sweep(fn()=>['tenantId'=>'aws-7','status'=>'deleting','retryAfterSeconds'=>30],$pub,$never);
$due();$p->sweep(fn()=>['tenantId'=>'aws-7','status'=>'deleted'],$pub,$never);
check($p->quota(1,10)['used']===4,'confirmed deletion releases capacity');
$p->setLimit(1,10,5,static fn()=>null);
denied(fn()=>$w->prepare(2,20,9,$domain)); // companions remain reserved by the original tenant
$race='race.example.com';
$w->prepare(1,10,9,$race); $w->verify(1,10,9,$race);
$w->sweep(fn()=>['tenantId'=>'aws-race','status'=>'deploying'],$pub,$never);
$db->table('wl_domain_bindings')->where('domain',$race)->update(['next_check_at'=>'2000-01-01']);
$w->sweep(function()use($p,$pub,$race){
    $p->remove(1,10,8,$race,$pub);
    return ['tenantId'=>'aws-race','status'=>'active'];
},$pub,$never);
check($db->table('wl_domain_bindings')->where('domain',$race)->value('status')==='deleting','late poll cannot undo deletion');
check(!$db->table('wl_site_domains')->where('domain',$race)->exists(),'late poll cannot publish');
$db->statement("insert into wl_tenants(tenant_id,domain_binding_limit) values (3,5),(4,10)");
$db->statement("insert into wl_sites values(30,3,'enabled'),(40,4,'enabled')");
$p->prepare(3,30,8,'one.quota.example.com');
check($db->table('wl_domain_bindings')->where('tenant_id',3)->count()===3,'a website and two automatic services consume three attempts');
try { $w->prepare(3,30,9,'new.delegated.example.com'); throw new LogicException('expected five-attempt budget rejection'); }
catch (DomainConfigException $e) { check(str_contains($e->getMessage(),'剩余 2 个'),'a fresh group cannot use the two remaining slots'); }
check($db->table('wl_domain_bindings')->where('tenant_id',3)->count()===3,'a group that does not fit leaves no partial rows');
$p->remove(3,30,8,'one.quota.example.com',$never);
denied(fn()=>$w->prepare(3,30,9,'one.quota.example.com')); // canceled website and service attempts still count
$p->setLimit(3,30,3,static fn()=>null);
$latest = intdiv(time(),60)*60 - 600;
foreach (['website','api','ws'] as $i=>$role) {
    $db->table('wl_domain_bindings')->where('tenant_id',3)->where('domain_role',$role)
        ->update(['created_at'=>gmdate('Y-m-d H:i:s',$latest - (2-$i)*600).'+00:00']);
}
try { $w->prepare(3,30,9,'one.quota.example.com'); throw new LogicException('expected rolling limit rejection'); }
catch (DomainConfigException $e) {
    $retryAt = date('n月j日H:i',$latest + 86400);
    check($e->getMessage()==="您已达新绑定上限（3次/24小时），请于{$retryAt}后重试",'wait for all three slots without rounding an exact minute up');
}
$p->setLimit(3,30,5,static fn()=>null);
$db->table('wl_domain_bindings')->where('tenant_id',3)->where('status','deleted')
    ->update(['created_at'=>gmdate('Y-m-d H:i:s',time()-86401).'+00:00']);
$w->prepare(3,30,9,'one.quota.example.com');
$p->prepare(3,30,8,'two.quota.example.com');
$w->prepare(3,30,9,'three.quota.example.com');
$w->prepare(3,30,9,'two.quota.example.com'); // idempotent even at the rolling limit
check($p->quota(3,30)===['used'=>5,'limit'=>5],'reused services occupy one slot each, regardless of website count');
denied(fn()=>$p->prepare(3,30,8,'four.quota.example.com'));
check(!$db->table('wl_domain_bindings')->where('domain','four.quota.example.com')->exists(),'cross-app sixth attempt creates no row');
$p->setLimit(3,30,6,static fn()=>null);
$w->prepare(3,30,9,'four.quota.example.com');
check($w->quota(3,30)===['used'=>6,'limit'=>6],'raising the allocation immediately permits a sixth binding via Agent');
$p->remove(3,30,8,'four.quota.example.com',$never);
$p->remove(3,30,8,'one.quota.example.com',$never);
check($p->quota(3,30)['used']===4,'canceled records release slots without resetting the rolling history');
$p->setLimit(3,30,5,static fn()=>null);
$timezone = date_default_timezone_get();
date_default_timezone_set('Asia/Shanghai');
try {
    $base = intdiv(time(), 60) * 60 - 3600;
    $history = $db->table('wl_domain_bindings')->where('tenant_id',3)->where('created_at','>',gmdate('Y-m-d H:i:s',time()-86400).'+00:00');
    foreach ($history->orderBy('binding_id')->pluck('binding_id') as $i=>$id) {
        $db->table('wl_domain_bindings')->where('binding_id',$id)
            ->update(['created_at'=>gmdate('Y-m-d H:i:s',$base + $i * 600 + 15).'+00:00']);
    }
    // Six attempts and a lowered limit of five: wait for the second oldest to expire.
    $retryAt = date('n月j日H:i',$base + 600 + 86400 + 60);
    foreach ([[$p,'该白标'],[$w,'您']] as [$store,$subject]) {
        try { $store->prepare(3,30,9,'five.quota.example.com'); throw new LogicException('expected the lowered allocation to apply'); }
        catch (DomainConfigException $e) { check($e->getMessage()==="{$subject}已达新绑定上限（5次/24小时），请于{$retryAt}后重试",'localized retry time: '.$e->getMessage()); }
    }
} finally {
    date_default_timezone_set($timezone);
}
$w->prepare(4,40,9,'other.second.example.com'); // separate tenant, same operator
$cfg=['cname_target'=>'target.example.net','apex_ready'=>true,'apex_ipv4'=>['1.1.1.1','8.8.8.8','9.9.9.9']];
$b=(object)['domain'=>'brand.co.uk','dns_zone'=>'brand.co.uk','ownership_token'=>'abc'];
check((new DomainDns([]))->records($b)===[],'apex pending');
check((new DomainDns($cfg))->records($b)[1]['name']==='@','apex A records');
$b->domain='shop.brand.co.uk'; check((new DomainDns($cfg))->records($b)[1]['name']==='shop','zone-relative CNAME');
check((new DomainDns($cfg))->records($b)[0]===['type'=>'TXT','name'=>'_6mm-verify.shop','values'=>['abc']],'pending legacy hostname proof unchanged');
$proofFor=fn(int $tenant,string $host)=>$db->table('wl_domain_bindings')->where('tenant_id',$tenant)->where('domain',$host)->first();
$one=$proofFor(3,'one.quota.example.com'); $two=$proofFor(3,'two.quota.example.com');
$proof=(new DomainDns($cfg))->records($two);
check($proof[0]['name']==='_6mm-verify' && $proof[0]['ownershipZone']==='quota.example.com' && $proof[1]['name']==='two','TXT at zone, CNAME at new hostname');
check($one->ownership_token===$two->ownership_token && $proofFor(3,'three.quota.example.com')->ownership_token===$two->ownership_token,'same tenant and zone reuse TXT across actors, even after deletion');
check($proofFor(4,'other.second.example.com')->ownership_token!==$two->ownership_token,'separate tenants cannot share proof');
$p->prepare(4,40,8,'host.delegated.example.com');
$delegated=$proofFor(4,'host.delegated.example.com');
check($delegated->ownership_token!==$proofFor(4,'other.second.example.com')->ownership_token && (new DomainDns($cfg))->records($delegated)[0]['ownershipZone']==='delegated.example.com','delegated zone needs its own proof');
$w->verify(3,30,8,'three.quota.example.com');
$dns->ready=false;
denied(fn()=>$p->verify(3,30,8,'two.quota.example.com'));
check($proofFor(3,'two.quota.example.com')->status==='waiting_for_dns','reuse never bypasses live DNS checks');
$db->statement("insert into wl_tenants(tenant_id,domain_binding_limit) values (5,4)");
$db->statement("insert into wl_sites values(50,5,'enabled')");
$legacyToken=bin2hex(random_bytes(24));
$db->table('wl_domain_bindings')->insert(['binding_id'=>'old-apex','tenant_id'=>5,'site_id'=>50,'domain'=>'legacy.example.com',
    'dns_zone'=>'legacy.example.com','ownership_token'=>$legacyToken,'status'=>'active']);
$p->prepare(5,50,9,'after-apex.legacy.example.com');
check((new DomainDns($cfg))->records($proofFor(5,'after-apex.legacy.example.com'))[0]['values']===[$legacyToken],'old apex TXT remains usable at its original name');
denied(fn()=>DomainDns::normalize('*.example.com')); check(DomainDns::normalize('bücher.example')==='xn--bcher-kva.example','IDNA');

$db->table('wl_domain_bindings')->update(['next_check_at'=>null]);
$db->statement('insert into wl_tenants(tenant_id) values (6),(7),(8)');
$db->statement("insert into wl_sites values(60,6,'enabled'),(70,7,'enabled'),(80,8,'enabled')");
$p->setLimit(6,60,5,static fn()=>null);
$domain = 'a.batch.example.com';
$dns->ready = true;
$p->prepare(6,60,11,$domain);
$w->prepare(6,60,12,$domain);
$group = fn()=>$db->table('wl_domain_bindings')->where('tenant_id',6)->where('dns_zone','batch.example.com');
check($group()->count()===3 && $p->quota(6,60)['used']===3,'group is reserved once across both hosts, with three quota slots');
$instructions = $w->listing(6,60)[0]['dnsRecords'];
check(array_column($instructions,'name')===['_6mm-verify','a','api','ws'],'one TXT and three routing instructions');
check(count(array_unique(array_column(array_slice($instructions,1),'values'),SORT_REGULAR))===1,'three CNAME targets match');
try { $w->prepare(7,70,12,'other.batch.example.com'); throw new LogicException('expected conflict'); }
catch(DomainConfigException $e) { check($e->getMessage()==='域名无法重复绑定','foreign service hostname conflicts'); }
check(!$db->table('wl_domain_bindings')->where('tenant_id',7)->exists(),'conflict reserves no website');

$dns->missing = $domain;
$p->verifyOwnership(6,60,$domain);
$p->verify(6,60,11,$domain);
check(array_column($w->listing(6,60)[0]['dnsRecords'],'verified')===[false,true,true],'missing website does not hide verified API/WS');
$job = fn()=>$group()->where('domain',$domain);
check($group()->whereNotNull('next_check_at')->count()===1 && $p->sweep($never,$never,$never,$never)===0,'only website schedules DNS');
foreach ([0=>30,300=>60,900=>120,1800=>300,3600=>0] as $elapsed=>$delay) {
    $job()->update(['next_check_at'=>'2000-01-01','upstream_details'=>json_encode(['ownershipVerified'=>true,'dnsStartedAt'=>time()-$elapsed])]);
    $w->sweepDns($never);
    check($job()->value('next_check_at')==='2000-01-01','other actor cannot claim DNS');
    check($p->sweep($never,$never,$never,$never)===0,'due DNS cannot reach Lambda');
    $p->sweepDns($never);
    $next=$job()->value('next_check_at');
    check($delay ? abs(strtotime($next)-time()-$delay)<=1 : !$next && $w->listing(6,60)[0]['dnsCheckExpired'],'DNS interval '.$elapsed);
}
$dns->missing = 'ws.batch.example.com';
$w->verify(6,60,12,$domain);
check(array_column($p->listing(6,60)[0]['dnsRecords'],'verified')===[true,true,false] && $job()->value('next_check_at'),'manual check restarts after expiry');
$db->beginTransaction();
try {
    $job()->update(['next_check_at'=>'2000-01-01']);
    $w->remove(6,60,12,$domain,$never);
    $dns->checked=[];
    $w->sweepDns($never);
    check(!$dns->checked && !$group()->whereNotNull('next_check_at')->exists(),'cancel stops scheduled DNS');
} finally { $db->rollBack(); }
$dns->missing = null;
$dns->checked = [];
$job()->update(['next_check_at'=>'2000-01-01']);
$w->sweepDns($never);
check($dns->checked===[$domain,'api.batch.example.com','ws.batch.example.com'],'all necessary hosts checked before queueing');
check($group()->where('actor_type','white_label')->where('status','creating')->count()===3,'three jobs released together');

$events = new ArrayObject();
$runtime = new DomainLambdaRuntime([],fn()=>new class($events) extends Process {
    public function __construct(private ArrayObject $events) { parent::__construct([PHP_BINARY,'-v']); }
    private function data(): array { return json_decode($this->getInput(),true,512,JSON_THROW_ON_ERROR); }
    public function start(?callable $callback=null,array $env=[]):void { $this->events[]='start:'.$this->data()['binding']['domain']; }
    public function wait(?callable $callback=null):int { $this->events[]='wait:'.$this->data()['binding']['domain']; return 0; }
    public function isSuccessful():bool { return !str_starts_with($this->data()['binding']['domain'],'ws.'); }
    public function getErrorOutput():string { return '{"reason":"mock outage"}'; }
    public function getOutput():string {
        $data=$this->data();
        check($data['action']==='createDomain','only create goes to the parallel runner');
        return json_encode(['status'=>'active','tenantId'=>'mock-'.$data['binding']['binding_id']],JSON_THROW_ON_ERROR);
    }
});
$logged = new ArrayObject();
check($w->sweep($never,$pub,static function($id) use($logged){$logged[]=$id;},$runtime->createBatch(...))===3,'all three are dispatched by the same worker');
$events = $events->getArrayCopy();
check(array_map(fn($e)=>explode(':',$e)[0],$events)===['start','start','start','wait','wait','wait'],'all mock processes start before waiting');
check($group()->where('domain',$domain)->value('status')==='publishing'
    && !$db->table('wl_site_domains')->where('domain',$domain)->exists(),'website does not publish before WS is ready');
check($group()->where('domain_role','api')->value('status')==='active' && count($logged)===1,'only failed companion is retried');
$ws = $group()->where('domain_role','ws')->first();
$w->retry(6,60,$domain);
$w->sweep(function($action,$row)use($ws) {
    check($action==='createDomain' && $row->binding_id===$ws->binding_id,'retry only WS with original binding id');
    return ['status'=>'active','tenantId'=>'mock-recovered'];
},$pub,$never);
$group()->where('domain',$domain)->update(['next_check_at'=>'2000-01-01']);
$w->sweep($never,$pub,$never);
$publishedHosts=fn()=>$db->table('wl_site_domains')->where('site_id',60)->orderBy('domain')->pluck('domain')->all();
$firstGroup=[$domain,'api.batch.example.com','ws.batch.example.com'];
sort($firstGroup);
check($publishedHosts()===$firstGroup,'publish website and gateway aliases together');
$editor=['tenant_id'=>6,'site_id'=>60,'domains'=>[['domain'=>$domain,'is_primary'=>true]]];
$guarded=$db->transaction(fn()=>$p->guardSave($editor));
check(count($guarded['domains'])===3,'saving website settings retains services');
$detail=$w->websiteDetail(['tenant_id'=>6,'sites'=>[$guarded]]);
check($detail['sites'][0]['domains']===$editor['domains'],'only website is selectable');
$guarded['domains'][0]['is_primary']=false;
$guarded['domains'][1]['is_primary']=true;
denied(fn()=>$db->transaction(fn()=>$w->guardSave($guarded)));
$services = fn()=>array_values(array_filter($p->listing(6,60),fn($row)=>isset($row['role'])));
check(array_column($services(),'role')===['api','ws'],'active service domains are independent list rows in both apps');
check(array_column(array_filter($w->listing(6,60),fn($row)=>isset($row['role'])),'role')===['api','ws'],'Agent sees the same service rows');
$api = $group()->where('domain_role','api')->first();
foreach ([$p,$w] as $store) foreach ([$api,$ws] as $service) foreach ([false,true] as $confirmLast) {
    try {
        $store->remove(6,60,11,$service->domain,$never,$confirmLast);
        throw new LogicException('expected direct service removal rejection');
    } catch (DomainConfigException $e) {
        check($e->getMessage()===DomainBindings::SERVICE_REMOVAL_REJECTED,'service cannot be removed through website actions');
    }
}
check(array_column($services(),'status')===['active','active'],'direct requests leave service bindings untouched');

$p->prepare(6,60,11,'b.batch.example.com');
$dns->checked=[];
$p->verify(6,60,11,'b.batch.example.com');
check($group()->count()===4 && $dns->checked===['b.batch.example.com'],'reuse skips already-bound companions');
$p->sweep(function($action,$row) { check($row->domain==='b.batch.example.com','no duplicate companion create'); return ['status'=>'active','tenantId'=>'mock-b']; },$pub,$never);
check(count($publishedHosts())===4,'shared aliases published once');
$p->remove(6,60,11,'b.batch.example.com',$pub);
check($publishedHosts()===$firstGroup,'unbinding one website keeps published aliases');
check($group()->whereIn('domain_role',['api','ws'])->where('status','active')->count()===2,'unlinking a website keeps live service aliases');
$db->table('wl_site_domains')->insert(['site_id'=>60,'domain'=>'other.example.org','is_primary'=>false]);
$other = ['binding_id'=>'other-zone-api','tenant_id'=>6,'site_id'=>60,'domain'=>'api.other.example.org',
    'dns_zone'=>'other.example.org','domain_role'=>'api','status'=>'active','cloudfront_tenant_id'=>'unrelated-api'];
$rows->insert($other);
$wsState = fn()=> $group()->where('binding_id',$ws->binding_id);
$wsId = $wsState()->value('cloudfront_tenant_id');
$wsState()->update(['status'=>'creating','cloudfront_tenant_id'=>null]);
$removeWebsite = function($binding,$add) use($p,$db) {
    $input=$p->publishInput($binding,$add,'other.example.org');
    $db->table('wl_site_domains')->where('site_id',60)->delete();
    foreach ($input['domains'] as $row) $db->table('wl_site_domains')->insert($row+['site_id'=>60]);
};
denied(fn()=>$w->remove(6,60,12,$domain,$removeWebsite));
check($db->table('wl_site_domains')->where('domain',$domain)->exists()
    && $group()->where('domain_role','api')->value('status')==='active','unsafe service cleanup rolls back website publication and other service changes');
$wsState()->update(['status'=>'active','cloudfront_tenant_id'=>$wsId]);
$before = $p->quota(6,60);
$w->remove(6,60,12,$domain,$removeWebsite);
$p->remove(6,60,11,$domain,$never);
check($group()->where('status','deleting')->count()===4
    && $group()->where('status','deleting')->where('actor_type','white_label')->count()===3,'last website and its services queue together exactly once');
check($p->quota(6,60)===$before,'queued rows keep their quota');
$deleted = [];
check($w->sweep(function ($action,$row) use ($api,&$deleted) {
    check($action==='deleteDomain','cleanup only calls deleteDomain');
    if ($row->binding_id===$api->binding_id) throw new RuntimeException('mock outage');
    $deleted[]=$row->domain;
    return ['status'=>'deleted','tenantId'=>$row->cloudfront_tenant_id];
},$never,static fn()=>null)===3,'worker schedules the last website, API and WS cleanup');
sort($deleted);
check($deleted===[$domain,$ws->domain] && $services()[0]['canRetryEarly'],'failed API cleanup does not block the other deletions');
$p->retry(6,60,$api->domain);
check($w->sweep(function ($action,$row) use ($api) {
    check($action==='deleteDomain' && $row->binding_id===$api->binding_id,'retry only targets the failed cleanup');
    return ['status'=>'deleted','tenantId'=>$row->cloudfront_tenant_id];
},$never,$never)===1,'retry is processed by the original cleanup worker');
check(array_column($services(),'domain')===[$other['domain']] && $p->quota(6,60)['used']===$before['used']-3,
    'confirmed cleanup releases three slots and preserves other zones');
check($db->table('wl_site_domains')->where('site_id',60)->pluck('domain')->all()===['other.example.org'],'service cleanup never publishes service domains');

$db->table('wl_site_domains')->insert(['site_id'=>70,'domain'=>'api.published.example.com','is_primary'=>false]);
$p->prepare(7,70,11,'a.published.example.com');
check($db->table('wl_domain_bindings')->where('dns_zone','published.example.com')->orderBy('domain_role')->pluck('domain_role')->all()===['website','ws'],
    'own legacy published API is reused, missing WS gets a binding');
$db->table('wl_site_domains')->insert(['site_id'=>80,'domain'=>'ws.conflict.example.com','is_primary'=>false]);
try { $p->prepare(7,70,11,'a.conflict.example.com'); throw new LogicException('expected legacy conflict'); }
catch(DomainConfigException $e) { check($e->getMessage()==='域名无法重复绑定','published-only foreign aliases also conflict'); }

$p->setLimit(8,80,2,static fn()=>null);
denied(fn()=>$w->prepare(8,80,12,'a.cancel.example.com'));
check(!$db->table('wl_domain_bindings')->where('tenant_id',8)->exists(),'an allocation of two cannot partially create a group of three');
$p->setLimit(8,80,4,static fn()=>null);
$w->prepare(8,80,12,'a.cancel.example.com');
$w->remove(8,80,12,'a.cancel.example.com',$never);
check($db->table('wl_domain_bindings')->where('dns_zone','cancel.example.com')->where('status','deleted')->count()===3,
    'canceling the only waiting website releases unpublished companions');
$rows->insert(['binding_id'=>'old-pending','tenant_id'=>8,'site_id'=>80,'domain'=>'legacy.cancel.example.com',
    'dns_zone'=>'cancel.example.com','created_at'=>gmdate('Y-m-d H:i:s').'+00:00','status'=>'waiting_for_dns']);
denied(fn()=>$w->verify(8,80,12,'legacy.cancel.example.com'));
check($db->table('wl_domain_bindings')->where('tenant_id',8)->count()===4,
    'verify also enforces the creation budget before reserving missing services for a legacy website');

$db->statement("insert into wl_tenants(tenant_id,domain_binding_limit) values (9,4)");
$db->statement("insert into wl_sites values(90,9,'enabled')");
$db->statement("insert into wl_site_domains values(90,'legacy-one.example.org',1),(90,'legacy-two.example.org',0)");
try { $w->prepare(9,90,12,'new.cancel.example.com'); throw new LogicException('expected the capacity check before reserving a group'); }
catch (DomainConfigException $e) { check(str_contains($e->getMessage(),'域名配额'),'two free slots cannot fit a new group even with no recent attempts'); }
check(!$db->table('wl_domain_bindings')->where('tenant_id',9)->exists(),'rejected capacity check leaves no partial rows');
echo "OK: lifecycle, ownership conflicts, triple DNS gate, mock parallel invocation, isolated retry, quota and cleanup\n";
