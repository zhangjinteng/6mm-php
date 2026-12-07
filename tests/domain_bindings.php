<?php
declare(strict_types=1);

use Illuminate\Database\SQLiteConnection;
use SixMm\Shared\TenantBrand\{BindingDns,DomainBindings,DomainConfigException,DomainDns};

require dirname(__DIR__).'/vendor/autoload.php';
function check(bool $ok,string $why): void { if (!$ok) throw new RuntimeException($why); }
function denied(callable $f): void { try {$f();} catch(DomainConfigException){return;} throw new RuntimeException('Expected rejection'); }
$db=new SQLiteConnection(new PDO('sqlite::memory:'),':memory:','',['driver'=>'sqlite']);
foreach ([
    'create table wl_tenants(tenant_id integer primary key,domain_binding_limit integer default 3 not null)',
    'insert into wl_tenants(tenant_id) values (1),(2)',
    'create table wl_sites(site_id integer,tenant_id integer,status text)',
    'create table wl_site_domains(site_id integer,domain text unique,is_primary integer)',
    'create table wl_site_config_snapshots(site_id integer, config_version integer)',
    'create table wl_domain_bindings(binding_id text primary key,tenant_id integer,site_id integer,domain text,dns_zone text,
        ownership_token text,cloudfront_tenant_id text,status text,actor_type text,operator_id integer,attempts integer default 0,
        next_check_at text,lease_id text,last_error text,upstream_details text,created_at text,updated_at text)',
    "create unique index live_domain on wl_domain_bindings(domain) where status <> 'deleted'",
    "insert into wl_sites values(10,1,'enabled'),(20,2,'enabled')",
    "insert into wl_site_domains values(10,'old.example',1),(20,'elsewhere.example',1)",
    'insert into wl_site_config_snapshots values(10,8),(20,3)',
] as $sql) $db->statement($sql);
$dns=new class implements BindingDns {
    public bool $ready=false;
    public function zone(string $d):string {return str_ends_with($d,'.delegated.example.com') ? 'delegated.example.com' : 'example.com';}
    public function records(object $b):array {return [['type'=>'TXT']];}
    public function verify(object $b,bool $ownershipOnly=false):void {if (!$ownershipOnly && !$this->ready) throw new DomainConfigException('missing routing record');}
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
$w->prepare(1,10,9,'Shop.Example.com.'); $p->prepare(1,10,9,$domain);
$id=$rows->value('binding_id'); check($rows->count()===1,'dedup across apps'); denied(fn()=>$p->prepare(2,20,8,$domain));
$p->verifyOwnership(1,10,$domain);
check($w->listing(1,10)[0]['ownershipVerified'] && $rows->value('status')==='waiting_for_dns','TXT verification resumes across hosts without scheduling Lambda');
denied(fn()=>$p->verify(1,10,9,$domain)); check($p->sweep($never,$never,$never)===0,'no AWS before routing proof');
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
check($db->table('wl_site_domains')->where('site_id',10)->where('is_primary',1)->value('domain')==='old.example','primary unchanged');
check($db->table('wl_site_domains')->where('domain',$domain)->exists(),'published when active');
check($w->quota(1,10)===['used'=>2,'limit'=>3],'published binding counts only once');
$db->statement("insert into wl_sites values(11,1,'enabled')");
$db->statement("insert into wl_site_domains values(11,'another.example',1)");
denied(fn()=>$p->prepare(1,10,9,'overflow.example.com'));
$p->prepare(1,10,9,$domain); // existing reservation is still idempotent
denied(fn()=>$w->setLimit(1,10,10,$never));
$audit=[];
$p->setLimit(1,10,2,function($old,$new)use(&$audit){$audit[]=[$old,$new];});
check($audit===[[3,2]],'platform change audited');
try { $p->setLimit(1,10,8,$never); throw new LogicException('expected audit failure'); }
catch(RuntimeException $e) { check($e->getMessage()==='unexpected invocation','audit failure propagated'); }
check($w->quota(1,10)===['used'=>3,'limit'=>2],'lowering preserves existing domains');
$p->remove(1,10,8,$domain,$pub);
check($p->quota(1,10)['used']===3,'deleting still reserves capacity');
denied(fn()=>$w->prepare(2,20,9,$domain));
$p->sweep(fn()=>['tenantId'=>'aws-7','status'=>'deleting','retryAfterSeconds'=>30],$pub,$never);
$due();$p->sweep(fn()=>['tenantId'=>'aws-7','status'=>'deleted'],$pub,$never);
check($p->quota(1,10)['used']===2,'confirmed deletion releases capacity');
$p->setLimit(1,10,3,static fn()=>null);
$w->prepare(2,20,9,$domain); check($rows->where('site_id',20)->value('binding_id')!==$id,'new id after deleted');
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
$db->statement("insert into wl_tenants(tenant_id,domain_binding_limit) values (3,10),(4,10)");
$db->statement("insert into wl_sites values(30,3,'enabled'),(40,4,'enabled')");
$p->prepare(3,30,8,'one.example.com');
$p->remove(3,30,8,'one.example.com',$never);
$w->prepare(3,30,9,'one.example.com'); // a new reservation after unbinding
$p->prepare(3,30,8,'two.example.com');
$w->prepare(3,30,9,'two.example.com'); // idempotent even at the rolling limit
check($p->quota(3,30)===['used'=>2,'limit'=>10],'live quota is independent of creation history');
denied(fn()=>$w->prepare(3,30,9,'three.example.com'));
check($db->table('wl_domain_bindings')->where('tenant_id',3)->count()===3,'fourth request creates no row');
$w->prepare(4,40,9,'other.example.com'); // separate tenant, same operator
$db->table('wl_domain_bindings')->where('tenant_id',3)->where('status','deleted')
    ->update(['created_at'=>gmdate('Y-m-d H:i:s',time()-86400).'+00:00']);
$w->prepare(3,30,9,'three.example.com');
denied(fn()=>$p->prepare(3,30,8,'four.example.com'));
$cfg=['cname_target'=>'target.example.net','apex_ready'=>true,'apex_ipv4'=>['1.1.1.1','8.8.8.8','9.9.9.9']];
$b=(object)['domain'=>'brand.co.uk','dns_zone'=>'brand.co.uk','ownership_token'=>'abc'];
check((new DomainDns([]))->records($b)===[],'apex pending');
check((new DomainDns($cfg))->records($b)[1]['name']==='@','apex A records');
$b->domain='shop.brand.co.uk'; check((new DomainDns($cfg))->records($b)[1]['name']==='shop','zone-relative CNAME');
check((new DomainDns($cfg))->records($b)[0]===['type'=>'TXT','name'=>'_6mm-verify.shop','values'=>['abc']],'pending legacy hostname proof unchanged');
$proofFor=fn(int $tenant,string $host)=>$db->table('wl_domain_bindings')->where('tenant_id',$tenant)->where('domain',$host)->first();
$one=$proofFor(3,'one.example.com'); $two=$proofFor(3,'two.example.com');
$proof=(new DomainDns($cfg))->records($two);
check($proof[0]['name']==='_6mm-verify' && $proof[0]['ownershipZone']==='example.com' && $proof[1]['name']==='two','TXT at zone, CNAME at new hostname');
check($one->ownership_token===$two->ownership_token && $proofFor(3,'three.example.com')->ownership_token===$two->ownership_token,'same tenant and zone reuse TXT across actors, even after deletion');
check($proofFor(4,'other.example.com')->ownership_token!==$two->ownership_token,'separate tenants cannot share proof');
$p->prepare(4,40,8,'host.delegated.example.com');
$delegated=$proofFor(4,'host.delegated.example.com');
check($delegated->ownership_token!==$proofFor(4,'other.example.com')->ownership_token && (new DomainDns($cfg))->records($delegated)[0]['ownershipZone']==='delegated.example.com','delegated zone needs its own proof');
$w->verify(3,30,8,'three.example.com');
$dns->ready=false;
denied(fn()=>$p->verify(3,30,8,'two.example.com'));
check($proofFor(3,'two.example.com')->status==='waiting_for_dns','reuse never bypasses live DNS checks');
$db->statement("insert into wl_tenants(tenant_id) values (5)");
$db->statement("insert into wl_sites values(50,5,'enabled')");
$legacyToken=bin2hex(random_bytes(24));
$db->table('wl_domain_bindings')->insert(['binding_id'=>'old-apex','tenant_id'=>5,'site_id'=>50,'domain'=>'example.com',
    'dns_zone'=>'example.com','ownership_token'=>$legacyToken,'status'=>'active']);
$p->prepare(5,50,9,'after-apex.example.com');
check((new DomainDns($cfg))->records($proofFor(5,'after-apex.example.com'))[0]['values']===[$legacyToken],'old apex TXT remains usable at its original name');
denied(fn()=>DomainDns::normalize('*.example.com')); check(DomainDns::normalize('bücher.example')==='xn--bcher-kva.example','IDNA');
echo "OK: shared binding lifecycle, isolation, retry, publication, deletion, DNS records and legacy preservation\n";
