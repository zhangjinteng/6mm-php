<?php
declare(strict_types=1);

namespace SixMm\Shared\TenantBrand;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use SixMm\Shared\TenantConfig\ConfigSnapshotWriter;

/** One durable intent per hostname. No DNS/AWS calls inside a database transaction. */
final class DomainBindings
{
    public const SERVICE_REMOVAL_REJECTED = 'API/WS 域名不能单独解绑，请解绑该 DNS 区域的最后一个网站域名';

    private const RETRY_STATES = ['creating','provisioning','pending_validation','deploying','publishing','deleting'];

    public function __construct(private ConnectionInterface $db, private BindingDns $dns, private string $actor,
        private string $prefix = 'control_plane.', private bool $apexReady = false) {}
    private function table(string $table) { return $this->db->table($this->prefix.$table); }
    private function rows() { return $this->table('wl_domain_bindings'); }
    private function live() { return $this->rows()->where('status','<>','deleted'); }
    private function fail(string $message): never { throw new DomainConfigException($message); }
    private function now(int $delay=0): string { return gmdate('Y-m-d H:i:s',time()+$delay).'+00:00'; }
    private function publicationLock(): void { (new ConfigSnapshotWriter($this->table(...),$this->fail(...)))->lock(); }
    private function site(int $tenant,int $site): void
    {
        $actual = $this->table('wl_sites')->where('tenant_id',$tenant)
            ->when($this->actor==='white_label',fn($q)=>$q->where('status','enabled'))->orderBy('site_id')->value('site_id');
        if ($site < 1 || (int)$actual !== $site) $this->fail('无权操作该站点');
    }
    private function scoped(int $tenant,int $site) { return $this->live()->where('tenant_id',$tenant)->where('site_id',$site); }
    private function websites(int $tenant,int $site) { return $this->scoped($tenant,$site)->where('domain_role','website'); }
    private function services(int $tenant,int $site) { return $this->scoped($tenant,$site)->whereIn('domain_role',['api','ws']); }

    private function companionNames(string $zone): array
    {
        return ['api'=>'api.'.$zone, 'ws'=>'ws.'.$zone];
    }

    /** Published legacy aliases count as bound; pending bindings keep their original owner and ID. */
    private function companions(object $website, bool $rejectConflict): array
    {
        $names = $this->companionNames($website->dns_zone);
        $bindings = $this->live()->whereIn('domain', $names)->get()->keyBy('domain');
        $published = $this->table('wl_site_domains as d')->join($this->prefix.'wl_sites as s','s.site_id','=','d.site_id')
            ->whereIn('d.domain',$names)->pluck('s.tenant_id','d.domain');
        $result = [];
        foreach ($names as $role=>$host) {
            $binding = $bindings->get($host);
            $owner = $published->get($host);
            if (($binding && (int)$binding->tenant_id !== (int)$website->tenant_id)
                || ($owner !== null && (int)$owner !== (int)$website->tenant_id)) {
                if ($rejectConflict) $this->fail('域名无法重复绑定');
                $result[$role] = ['domain'=>$host,'status'=>'conflict','binding'=>null];
            } else {
                $status = $binding->status ?? ($owner === null ? 'missing' : 'active');
                $result[$role] = ['domain'=>$host,'status'=>$status,'binding'=>$binding];
            }
        }
        return $result;
    }

    private function reserveCompanions(object $website, int $operator, bool $newWebsite = false): array
    {
        $companions = $this->companions($website, true);
        foreach ($companions as $item) {
            if (in_array($item['status'], ['deleting','cleanup_paused','disabled','not_found','certificate_error'], true)) {
                $this->fail('关联域名 '.$item['domain'].' 尚未就绪，请先处理该域名');
            }
        }
        $missing = array_filter($companions, static fn($item)=>$item['status']==='missing');
        $this->assertNewBindingsAllowed((int)$website->tenant_id, (int)$newWebsite + count($missing));
        foreach ($missing as $role=>$item) {
            $binding = $this->newBinding((int)$website->tenant_id,(int)$website->site_id,$operator,
                DomainDns::normalize($item['domain']),$website->dns_zone,
                $this->zoneProof((int)$website->tenant_id,$website->dns_zone),$role);
            $companions[$role] = ['domain'=>$item['domain'],'status'=>'waiting_for_dns','binding'=>(object)$binding];
        }
        return $companions;
    }

    private function assertNewBindingsAllowed(int $tenant, int $newBindings): void
    {
        if ($newBindings === 0) return;
        $limit = $this->tenantLimit($tenant, true);
        if ($newBindings > $limit) {
            $this->fail("本次接入需要 {$newBindings} 次新绑定，超过该白标 24 小时上限 {$limit} 次，请先提高分配上限");
        }
        $remainingSlots = max(0, $limit - $this->used($tenant));
        if ($newBindings > $remainingSlots) {
            $this->fail("该白标域名配额不足（上限 {$limit} 个，剩余 {$remainingSlots} 个，本次需要 {$newBindings} 个）");
        }
        // Canceled bindings still count toward the rolling creation limit.
        $attempts = $this->rows()->where('tenant_id',$tenant)->where('created_at','>',$this->now(-86400))
            ->orderByDesc('created_at')->limit($limit)->pluck('created_at');
        $recent = $attempts->count();
        if ($recent >= $limit) {
            // At most (limit - newBindings) newer attempts may remain, even after a quota reduction.
            $retryAt = \Carbon\CarbonImmutable::parse($attempts[$limit - $newBindings], 'UTC')
                ->utc()->addHours(24)->ceilMinute()->setTimezone(date_default_timezone_get())->format('n月j日H:i');
            $subject = $this->actor === 'white_label' ? '您' : '该白标';
            $this->fail("{$subject}已达新绑定上限（{$limit}次/24小时），请于{$retryAt}后重试");
        }
        if ($recent + $newBindings > $limit) {
            $remaining = $limit - $recent;
            $this->fail("该白标最近 24 小时最多发起 {$limit} 次新绑定，剩余 {$remaining} 次，本次需要 {$newBindings} 次，请稍后再试");
        }
    }

    private function newBinding(int $tenant,int $site,int $operator,string $domain,string $zone,string $proof,string $role): array
    {
        $row = ['binding_id'=>(string)Str::uuid(),'tenant_id'=>$tenant,'site_id'=>$site,'domain'=>$domain,
            'dns_zone'=>$zone,'domain_role'=>$role,'ownership_token'=>$proof,'status'=>'waiting_for_dns',
            'actor_type'=>$this->actor,'operator_id'=>$operator,'created_at'=>$this->now(),'updated_at'=>$this->now()];
        $this->rows()->insert($row);
        return $row;
    }

    private function tenantLimit(int $tenant, bool $lock): int
    {
        $query = $this->table('wl_tenants')->where('tenant_id', $tenant);
        $limit = ($lock ? $query->lockForUpdate() : $query)->value('domain_binding_limit');
        if ($limit === null) $this->fail('白标域名配额不存在');
        return (int)$limit;
    }

    private function used(int $tenant): int
    {
        $published = $this->table('wl_site_domains')->select('domain')->whereIn('site_id',
            $this->table('wl_sites')->select('site_id')->where('tenant_id', $tenant));
        $names = $published->union($this->live()->select('domain')->where('tenant_id', $tenant));
        return $this->db->query()->fromSub($names, 'reserved_domains')->count();
    }

    public function quota(int $tenant, int $site): array
    {
        $this->site($tenant, $site);
        return ['used'=>$this->used($tenant), 'limit'=>$this->tenantLimit($tenant, false)];
    }

    public function allowsRootDomains(): bool
    {
        return $this->apexReady;
    }

    public function setLimit(int $tenant, int $site, int $limit, callable $audit): void
    {
        if ($this->actor !== 'platform' || $limit < 1 || $limit > 20) $this->fail('无权调整配额或配额超出范围');
        $this->site($tenant, $site);
        $this->db->transaction(function () use ($tenant, $limit, $audit) {
            // Match prepare()'s table-then-row lock order even when lowering a quota.
            $this->publicationLock();
            $before = $this->tenantLimit($tenant, true);
            if ($before === $limit) return;
            $this->table('wl_tenants')->where('tenant_id',$tenant)->update(['domain_binding_limit'=>$limit]);
            $audit($before, $limit);
        });
    }
    public function needsFirstPublication(int $tenant,int $site): bool
    {
        $this->site($tenant,$site);
        return !$this->table('wl_site_config_snapshots')->where('site_id',$site)->exists();
    }
    public function listing(int $tenant,int $site): array
    {
        $this->site($tenant,$site);
        $websites = $this->websites($tenant,$site)->orderBy('created_at')->get()->map(function($b) {
            $waiting = $b->status === 'waiting_for_dns';
            $records = $this->dns->records($b);
            $details = json_decode((string)($b->upstream_details ?? ''),true) ?: [];
            $companions = $this->isServiceName($b) ? [] : $this->companions($b, false);
            if ($waiting && $records) foreach ($companions as $item) {
                if (!in_array($item['status'], ['waiting_for_dns','missing'],true)) continue;
                $source = $item['binding'] ?? (object)array_replace((array)$b, ['domain'=>$item['domain']]);
                foreach ($this->dns->records($source) as $record) {
                    if (!in_array($record,$records,true)) $records[] = $record;
                }
            }
            $related = array_filter(array_column($companions,'binding'));
            if ($waiting) {
                foreach ($records as $index=>$record) {
                    if ($record['type'] !== 'TXT') {
                        $records[$index]['verified'] = in_array($record['name'],$details['verifiedHosts'] ?? [],true);
                    }
                }
            }
            return ['domain'=>$b->domain,'status'=>$waiting && !$records ? 'waiting_for_platform_ips' : $b->status,
                'dnsAutoChecking'=>$waiting && $b->next_check_at !== null,
                'dnsCheckExpired'=>$waiting && !empty($details['dnsCheckExpired']),
                'ownershipVerified'=>!empty($details['ownershipVerified']) || in_array($b->status, ['creating','provisioning','pending_validation','deploying','publishing','active','certificate_error'],true),
                'progress'=>(object)array_intersect_key($details,array_flip(['certificateStatus','deploymentStatus','domainStatus'])),
                'dnsRecords'=>$records,'error'=>$b->last_error ?: collect($related)->first(fn($r)=>$r->last_error !== null)?->last_error,
                'dependencies'=>array_values(array_map(static fn($item)=>['domain'=>$item['domain'],'status'=>$item['status']],
                    array_filter($companions, static fn($item)=>$item['status']!=='missing'))),
            ] + $this->retryOptions([$b,...$related]);
        })->all();
        $services = $this->services($tenant,$site)->whereIn('status',['active','deleting','cleanup_paused'])
            ->orderBy('dns_zone')->orderBy('domain_role')->get()->map(fn($b)=>[
                'domain'=>$b->domain, 'role'=>$b->domain_role, 'status'=>$b->status,
                'dnsRecords'=>[], 'error'=>$b->last_error,
            ] + $this->retryOptions([$b]))->all();
        return [...$websites,...$services];
    }

    private function retryOptions(array $bindings): array
    {
        return [
            'retryable'=>collect($bindings)->contains(fn($r)=>!$r->next_check_at && (int)$r->attempts>=10),
            'canRetryEarly'=>collect($bindings)->contains(fn($r)=>in_array($r->status,self::RETRY_STATES,true)
                && !$r->lease_id && $r->last_error !== null && (int)$r->attempts > 0 && (int)$r->attempts < 10
                && $r->next_check_at !== null && strtotime($r->next_check_at) > time()),
        ];
    }

    public function prepare(int $tenant,int $site,int $operator,string $input): void
    {
        $this->site($tenant,$site);
        $domain = DomainDns::normalize($input);
        $zone = $this->dns->zone($domain);
        $this->db->transaction(function() use ($tenant,$site,$operator,$domain,$zone) {
            $this->publicationLock();
            $this->site($tenant,$site);
            $existing = $this->websites($tenant,$site)->where('domain',$domain)->first();
            if ($existing && $existing->status !== 'waiting_for_dns') return;
            if ($domain === $zone && !$this->allowsRootDomains()) $this->fail('暂不支持根域名的添加');
            if ($existing) {
                if (!$this->isServiceName($existing)) $this->reserveCompanions($existing,$operator);
                return;
            }
            if ($this->table('wl_site_domains')->where('domain',$domain)->exists() || $this->live()->where('domain',$domain)->exists()) {
                $this->fail('域名已被使用；已上线域名请联系运维迁移');
            }
            if (in_array($domain,$this->companionNames($zone),true)) $this->fail('请先添加网站域名，API 和 WS 域名会自动绑定');
            $this->reserveCompanions((object)['tenant_id'=>$tenant,'site_id'=>$site,'dns_zone'=>$zone],$operator,true);
            $this->newBinding($tenant,$site,$operator,$domain,$zone,$this->zoneProof($tenant,$zone),'website');
        });
    }

    private function isServiceName(object $binding): bool
    {
        return in_array($binding->domain,$this->companionNames($binding->dns_zone),true);
    }

    // Called under the tenant row lock. Unlinking a host does not rotate the zone proof.
    private function zoneProof(int $tenant,string $zone): string
    {
        $scope = $this->rows()->where('tenant_id',$tenant)->where('dns_zone',$zone);
        $proof = (clone $scope)->where('ownership_token','like',DomainDns::ZONE_PROOF_PREFIX.'%')
            ->orderBy('created_at')->value('ownership_token');
        if ($proof !== null) return $proof;
        // Only an old apex binding already used the same TXT name. Never promote a sibling's proof.
        $apex = $scope->where('domain',$zone)->orderByDesc('created_at')->value('ownership_token');
        return DomainDns::ZONE_PROOF_PREFIX.(is_string($apex) && preg_match('/^[0-9a-f]{48}$/D',$apex) ? $apex : bin2hex(random_bytes(24)));
    }

    public function verify(int $tenant,int $site,int $operator,string $domain): void
    {
        $this->checkRouting($tenant,$site,$operator,DomainDns::normalize($domain));
    }

    private function checkRouting(int $tenant,int $site,int $operator,string $host,?object $scheduled=null): void
    {
        $this->site($tenant,$site);
        $eligible = $this->db->transaction(function() use ($tenant,$site,$operator,$host,$scheduled) {
            $this->publicationLock();
            $b = $this->websites($tenant,$site)->where('domain',$host)->lockForUpdate()->first();
            if ($scheduled && (!$b || $b->binding_id !== $scheduled->binding_id || $b->actor_type !== $this->actor
                || !$b->next_check_at || strtotime($b->next_check_at)>time())) return [];
            if (!$b) $this->fail('绑定不存在');
            if ($b->status !== 'waiting_for_dns') return [];
            if ($b->lease_id && strtotime($b->next_check_at)>time()) return [];
            $related = $this->isServiceName($b) ? [] : $this->reserveCompanions($b,$operator);
            $b->lease_id = (string)Str::uuid();
            $this->rows()->where('binding_id',$b->binding_id)->update(['lease_id'=>$b->lease_id,'next_check_at'=>$this->now(180)]);
            return $this->pendingGroup($b,$related);
        });
        if (!$eligible) return;
        $website = $eligible[0];
        $details = json_decode((string)$website->upstream_details,true) ?: [];
        $verified = [];
        $pending = false;
        try {
            foreach ($eligible as $binding) {
                try {
                    $this->dns->verify($binding);
                    foreach ($this->dns->records($binding) as $record) {
                        if ($record['type'] !== 'TXT') $verified[] = $record['name'];
                    }
                } catch (DomainConfigException $error) {
                    if ($error->getCode() !== DomainDns::ROUTING_PENDING || empty($details['ownershipVerified'])) {
                        throw new DomainConfigException($binding->domain.'：'.$error->getMessage(),0,$error);
                    }
                    $pending = true;
                }
            }
        } catch (\Throwable $error) {
            $this->rows()->where('binding_id',$website->binding_id)->where('lease_id',$website->lease_id)
                ->update(['lease_id'=>null,'next_check_at'=>null,'last_error'=>'DNS 检测已暂停，请核对域名归属后重新检测']);
            throw $error;
        }
        $this->db->transaction(function() use ($tenant,$site,$operator,$host,$eligible,$details,$verified,$pending,$scheduled) {
            $this->publicationLock();
            $this->site($tenant,$site);
            $b = $this->websites($tenant,$site)->where('domain',$host)->first();
            if (!$b || $b->binding_id !== $eligible[0]->binding_id) $this->fail('绑定已变更，请重新验证');
            if ($b->status !== 'waiting_for_dns' || $b->lease_id !== $eligible[0]->lease_id) return;
            $related = $this->isServiceName($b) ? [] : $this->companions($b,true);
            foreach ($related as $item) {
                if (!in_array($item['status'], ['waiting_for_dns','active',...self::RETRY_STATES],true)
                    || $item['status']==='deleting') $this->fail('关联域名已变更，请重新验证');
            }
            $ids = array_column($this->pendingGroup($b,$related),'binding_id');
            if (array_diff($ids,array_column($eligible,'binding_id'))) $this->fail('绑定已变更，请重新验证');
            $now = $this->now();
            if ($pending) {
                $started = (int)($details['dnsStartedAt'] ?? time());
                if (!$scheduled && !empty($details['dnsCheckExpired'])) $started = time();
                $delay = self::dnsDelay(time()-$started);
                $this->rows()->where('binding_id',$b->binding_id)->update([
                    'actor_type'=>$this->actor,'operator_id'=>$operator,'lease_id'=>null,'last_error'=>null,
                    'next_check_at'=>$delay ? $this->now($delay) : null,'updated_at'=>$now,
                    'upstream_details'=>json_encode(['ownershipVerified'=>true,'dnsStartedAt'=>$started,
                        'verifiedHosts'=>$verified,'dnsCheckExpired'=>!$delay],JSON_THROW_ON_ERROR),
                ]);
                return;
            }
            $this->rows()->whereIn('binding_id',$ids)->where('status','waiting_for_dns')
                ->update(['status'=>'creating','actor_type'=>$this->actor,'operator_id'=>$operator,'lease_id'=>null,
                    'last_error'=>null,'next_check_at'=>$now,'updated_at'=>$now]);
        });
    }

    private function pendingGroup(object $website, array $companions): array
    {
        return [$website,...array_values(array_column(array_filter($companions,
            static fn($item)=>$item['status']==='waiting_for_dns'),'binding'))];
    }

    private static function dnsDelay(int $elapsed): int
    {
        return match (true) {
            $elapsed < 300 => min(30,300-$elapsed),
            $elapsed < 900 => min(60,900-$elapsed),
            $elapsed < 1800 => min(120,1800-$elapsed),
            $elapsed < 3600 => min(300,3600-$elapsed),
            default => 0,
        };
    }

    public function verifyOwnership(int $tenant,int $site,string $domain,?int $operator=null): void
    {
        $this->site($tenant,$site);
        $b=$this->websites($tenant,$site)->where('domain',DomainDns::normalize($domain))->first();
        if (!$b) $this->fail('绑定不存在');
        if ($b->status !== 'waiting_for_dns') return;
        $this->dns->verify($b,true);
        // No Lambda job is scheduled here. Final verification rechecks both records.
        $this->rows()->where('binding_id',$b->binding_id)->where('status','waiting_for_dns')
            ->whereNull('next_check_at')->update(['upstream_details'=>json_encode(['ownershipVerified'=>true,'dnsStartedAt'=>time()]),
                'actor_type'=>$this->actor,'operator_id'=>$operator ?? $b->operator_id,'next_check_at'=>$this->now(30),
                'last_error'=>null,'updated_at'=>$this->now()]);
    }

    public function remove(int $tenant,int $site,int $operator,string $domain,callable $publish,bool $requirePublished = false): void
    {
        $this->db->transaction(function() use ($tenant,$site,$operator,$domain,$publish,$requirePublished) {
            $this->publicationLock();
            $this->site($tenant,$site);
            $b = $this->scoped($tenant,$site)->where('domain',DomainDns::normalize($domain))->lockForUpdate()->first();
            if (!$b) return;
            if ($b->domain_role !== 'website') $this->fail(self::SERVICE_REMOVAL_REJECTED);
            if (in_array($b->status,['deleting','cleanup_paused'],true)) return;
            $this->assertRemovable($b);
            $b->actor_type=$this->actor; $b->operator_id=$operator;
            if ($this->table('wl_site_domains')->where('site_id',$site)->where('domain',$b->domain)->exists()) $publish($b,false);
            elseif ($requirePublished) $this->fail('域名不在本站已发布集合中，请刷新后重新确认');
            $this->queueRemoval($b,$operator);
            if (!$this->isServiceName($b)) $this->removeUnusedServices($b,$operator);
        });
    }

    private function assertRemovable(object $binding): void
    {
        if (!$binding->cloudfront_tenant_id && $binding->status !== 'waiting_for_dns') {
            $this->fail($binding->domain_role === 'website'
                ? '正在确认创建结果，请稍后再解绑'
                : '正在确认关联域名 '.$binding->domain.' 的创建结果，请稍后再解绑');
        }
    }

    private function queueRemoval(object $binding,int $operator): void
    {
        $this->rows()->where('binding_id',$binding->binding_id)->update([
            'status'=>$binding->cloudfront_tenant_id?'deleting':'deleted',
            'actor_type'=>$this->actor,'operator_id'=>$operator,
            'next_check_at'=>$binding->cloudfront_tenant_id?($binding->lease_id ? $binding->next_check_at : $this->now()):null,
            'lease_id'=>null,'last_error'=>null,'attempts'=>0,'updated_at'=>$this->now(),
        ]);
    }

    private function removeUnusedServices(object $website,int $operator): void
    {
        $zone = $website->dns_zone;
        $names = array_values($this->companionNames($zone));
        $owned = $this->live()->where('tenant_id',$website->tenant_id);
        $websites = (clone $owned)->where('domain_role','website')->whereNotIn('domain',$names);
        if ((clone $websites)->where('dns_zone',$zone)->whereNotIn('status',['deleting','cleanup_paused'])->exists()) return;

        // Published legacy websites have no stored DNS zone. Preserve services for names under the zone
        // unless a managed binding identifies them as belonging to a different delegated zone.
        $published = $this->table('wl_site_domains')->whereIn('site_id',
            $this->table('wl_sites')->select('site_id')->where('tenant_id',$website->tenant_id));
        if ((clone $published)->whereNotIn('domain',$names)
            ->where(fn($q)=>$q->where('domain',$zone)->orWhere('domain','like','%.'.$zone))
            ->whereNotIn('domain',(clone $owned)->where('dns_zone','<>',$zone)->select('domain'))->exists()) return;

        $services = (clone $owned)->where('dns_zone',$zone)->whereIn('domain',$names)->whereIn('domain_role',['api','ws'])
            ->whereNotIn('status',['deleting','cleanup_paused'])->orderBy('domain')->lockForUpdate()->get();
        foreach ($services as $service) {
            $this->assertRemovable($service);
            $this->queueRemoval($service,$operator);
        }
    }

    public function retry(int $tenant,int $site,string $domain): void
    {
        $this->site($tenant,$site);
        $now = $this->now();
        $host = DomainDns::normalize($domain);
        $b = $this->websites($tenant,$site)->where('domain',$host)->first();
        $related = $b && !$this->isServiceName($b) ? array_filter(array_column($this->companions($b,false),'binding')) : [];
        $b ??= $this->services($tenant,$site)->where('domain',$host)->where('status','deleting')->first();
        if (!$b) return;
        $rows = $this->live()->where('tenant_id',$tenant)->whereIn('binding_id',array_column([$b,...$related],'binding_id'))
            ->whereIn('status',self::RETRY_STATES)->whereNull('lease_id');
        (clone $rows)->whereNull('next_check_at')->where('attempts','>=',10)
            ->update(['attempts'=>0,'last_error'=>null,'next_check_at'=>$now,'updated_at'=>$now]);
        $rows->whereBetween('attempts',[1,9])->whereNotNull('last_error')
            ->where('next_check_at','>',$now)->update(['last_error'=>null,'next_check_at'=>$now,'updated_at'=>$now]);
    }

    /** The editor may select websites only. The revision still covers the entire gateway set. */
    public function websiteDetail(array $detail): array
    {
        foreach ($detail['sites'] as &$site) {
            $services = $this->services((int)$detail['tenant_id'], (int)$site['site_id'])->pluck('domain')->all();
            $site['domains'] = array_values(array_filter($site['domains'], fn($r)=>!in_array($r['domain'],$services,true)));
        }
        return $detail;
    }

    /** Ordinary brand saves must preserve the server-owned gateway aliases. */
    public function guardSave(array $input): array
    {
        $this->publicationLock();
        $site=(int)$input['site_id']; $this->site((int)$input['tenant_id'],$site);
        $current=$this->table('wl_site_domains')->where('site_id',$site)->pluck('domain')->all();
        $desired=DomainConfigValidator::normalize($input['domains'], $current === []);
        $services=$this->services((int)$input['tenant_id'],$site)->whereIn('domain',$current)->pluck('domain')->all();
        foreach ($desired as $row) {
            if ($row['is_primary'] && in_array($row['domain'],$services,true)) $this->fail('API/WS 不能设为主域名');
        }
        $wanted=array_column($desired,'domain');
        if (array_diff($wanted,$current)) $this->fail('请在域名接入中验证新域名');
        $removed=array_diff($current,$wanted,$services);
        if ($removed && $this->live()->where('site_id',$site)->whereIn('domain',$removed)->exists()) $this->fail('请使用解绑操作移除该域名');
        foreach (array_diff($services,$wanted) as $host) $desired[]=['domain'=>$host,'is_primary'=>false];
        $input['domains']=$desired;
        return $input;
    }

    /** Merge only verified aliases owned by this site. Legacy sites may not have managed services. */
    private function includeServices(object $website, array $rows): array
    {
        if (empty($website->dns_zone) || $this->isServiceName($website)) return $rows;
        $companions = $this->companions($website,true);
        if (!array_filter(array_column($companions,'binding'))) return $rows;
        foreach ($companions as $role=>$item) {
            $binding=$item['binding'];
            if ($item['status']!=='active' || ($binding && ((int)$binding->site_id!==(int)$website->site_id
                || $binding->dns_zone!==$website->dns_zone || $binding->domain_role!==$role))) {
                $this->fail('关联域名 '.$item['domain'].' 尚未就绪或不属于本站');
            }
            if (!in_array($item['domain'],array_column($rows,'domain'),true)) {
                if (!$binding) $this->fail('域名无法重复绑定');
                $rows[]=['domain'=>$item['domain'],'is_primary'=>false];
            }
        }
        return $rows;
    }

    private function withoutWebsite(object $website, array $rows, ?string $replacement): array
    {
        $zone=$website->dns_zone;
        $services=$this->services((int)$website->tenant_id,(int)$website->site_id)->get(['domain','dns_zone']);
        $others=array_diff(array_column($rows,'domain'),[$website->domain],$services->pluck('domain')->all());
        $zones=$this->websites((int)$website->tenant_id,(int)$website->site_id)
            ->whereIn('domain',$others)->pluck('dns_zone','domain');
        $remove=[$website->domain];
        // Respect delegated zones; fall back to suffix matching only for legacy website rows.
        $shared=false;
        foreach ($others as $host) {
            if ($zones->has($host) ? $zones[$host]===$zone : ($host===$zone || str_ends_with($host,'.'.$zone))) {
                $shared=true;
                break;
            }
        }
        if (!$shared) $remove=array_merge($remove,$services->where('dns_zone',$zone)->pluck('domain')->all());
        $rows=array_values(array_filter($rows,fn($row)=>!in_array($row['domain'],$remove,true)));
        if ($replacement!==null) {
            if (!in_array($replacement,$others,true)) $this->fail('请选择已启用的网站域名');
            foreach ($rows as &$row) $row['is_primary']=$row['domain']===$replacement;
        }
        if ($rows && !array_filter($rows,fn($row)=>$row['is_primary'])) $this->fail('请先将其他已启用域名设为主域名，再解绑');
        return $rows;
    }

    /** Only add missing aliases to already-published active websites. Never schedule DNS/CDN work. */
    public function republishServices(int $tenant, int $site, ?callable $save = null): array
    {
        return $this->db->transaction(function () use ($tenant,$site,$save) {
            if ($save) $this->publicationLock();
            $input=$this->currentPublication($tenant,$site);
            if (!$input['expected_config_version']) $this->fail('站点尚未发布');
            $published=array_column($input['domains'],'domain');
            $websites=$this->websites($tenant,$site)->where('status','active')->whereIn('domain',$published)->get();
            foreach ($websites->unique('dns_zone') as $website) {
                $input['domains']=$this->includeServices($website,$input['domains']);
            }
            $missing=array_values(array_diff(array_column($input['domains'],'domain'),$published));
            if ($missing && $save) $save($input);
            return $missing;
        });
    }

    private function currentPublication(int $tenant, int $site): array
    {
        $this->site($tenant,$site);
        $rows=$this->table('wl_site_domains')->where('site_id',$site)->orderBy('domain')->get(['domain','is_primary'])
            ->map(fn($r)=>['domain'=>$r->domain,'is_primary'=>(bool)$r->is_primary])->all();
        // Match DomainConfigStore's byte-wise revision order regardless of database collation.
        usort($rows,static fn($a,$b)=>strcmp($a['domain'],$b['domain']));
        $revision=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
        $version=$this->table('wl_site_config_snapshots')->where('site_id',$site)->max('config_version');
        return ['tenant_id'=>(string)$tenant,'site_id'=>(string)$site,'expected_revision'=>$revision,
            'expected_config_version'=>(string)($version??0),'domains'=>$rows];
    }

    public function publishInput(object $b,bool $add,?string $replacement=null): array
    {
        if (($b->domain_role ?? 'website')!=='website') $this->fail('请通过网站域名发布 API/WS');
        $input=$this->currentPublication((int)$b->tenant_id,(int)$b->site_id);
        $rows=$input['domains'];
        if ($add) {
            if (!in_array($b->domain,array_column($rows,'domain'),true)) $rows[]=['domain'=>$b->domain,'is_primary'=>!$rows];
            $rows=$this->includeServices($b,$rows);
        } else {
            $rows=$this->withoutWebsite($b,$rows,$replacement);
        }
        $input['domains']=$rows;
        return $input;
    }

    public function sweepDns(callable $log): void
    {
        $jobs = $this->rows()->where('actor_type',$this->actor)->where('domain_role','website')
            ->where('status','waiting_for_dns')->where('next_check_at','<=',$this->now())
            ->orderBy('next_check_at')->limit(20)->get();
        foreach ($jobs as $job) {
            try {
                $this->checkRouting((int)$job->tenant_id,(int)$job->site_id,(int)$job->operator_id,$job->domain,$job);
            } catch (\Throwable $e) {
                // A disabled site or conflict can fail before the DNS lease is acquired.
                $this->rows()->where('binding_id',$job->binding_id)->where('actor_type',$this->actor)
                    ->where('status','waiting_for_dns')->where('next_check_at',$job->next_check_at)
                    ->update(['next_check_at'=>null,'lease_id'=>null,'last_error'=>'自动检测已暂停，请检查站点和域名状态']);
                $log($job->binding_id,$e);
            }
        }
    }

    private function due()
    {
        return $this->rows()->where('actor_type',$this->actor)->whereIn('status',self::RETRY_STATES)->where('next_check_at','<=',$this->now());
    }

    private function claim(object $candidate, bool $parallel): array
    {
        return $this->db->transaction(function() use ($candidate,$parallel) {
            if ($parallel) $this->publicationLock();
            $due = $this->due()->where('binding_id',$candidate->binding_id)->where('status',$candidate->status);
            if (!$due->exists()) return [];
            $rows = $parallel
                ? $this->due()->where('status','creating')->where('tenant_id',$candidate->tenant_id)
                    ->where('dns_zone',$candidate->dns_zone)
                    ->orderByRaw("CASE WHEN domain_role IN ('api','ws') THEN 0 ELSE 1 END")
                    ->orderBy('next_check_at')->orderBy('binding_id')->limit(3)->get()
                : $due->get();
            $claimed = [];
            foreach ($rows as $row) {
                $lease = (string)Str::uuid();
                if ($this->due()->where('binding_id',$row->binding_id)->where('status',$row->status)
                    ->update(['lease_id'=>$lease,'next_check_at'=>$this->now(180)])) {
                    $row->lease_id = $lease;
                    $claimed[$row->binding_id] = $row;
                }
            }
            return $claimed;
        });
    }

    public function sweep(callable $invoke, callable $publish, callable $log, ?callable $invokeBatch = null): int
    {
        $due = $this->due()->orderBy('next_check_at')->orderBy('binding_id')->limit(20)->get();
        $count = 0;
        foreach ($due as $item) {
            $rows = $this->claim($item,$invokeBatch !== null && $item->status === 'creating');
            $count += count($rows);
            if (count($rows) > 1) {
                try {
                    $results = $invokeBatch($rows);
                } catch (\Throwable $error) {
                    $results = array_fill_keys(array_keys($rows),$error);
                }
                foreach ($rows as $id=>$b) $this->advance($b,$publish,$log,fn() =>
                    $results[$id] ?? throw new \UnexpectedValueException('Missing Lambda batch result'));
            } else {
                foreach ($rows as $b) $this->advance($b,$publish,$log,fn() => $invoke(match($b->status) {
                    'creating'=>'createDomain','deleting'=>'deleteDomain',default=>'getDomainStatus',
                },$b));
            }
        }
        return $count;
    }

    private function advance(object $b, callable $publish, callable $log, callable $invoke): void
    {
        $id = $b->binding_id;
        $owned = fn()=>$this->rows()->where('binding_id',$id)->where('lease_id',$b->lease_id);
        try {
            $r=$b->status==='publishing' ? ['status'=>'active','tenantId'=>$b->cloudfront_tenant_id] : $invoke();
            if ($r instanceof \Throwable) throw $r;
            if ($r['status']==='active' && $b->status!=='publishing') {
                // Persist remote success before local publication. A failed snapshot must not lose the AWS identity.
                if (!$owned()->update(['status'=>'publishing','cloudfront_tenant_id'=>$r['tenantId']])) return;
            }
            $this->db->transaction(function() use($owned,$r,$b,$publish) {
                $this->publicationLock();
                if (!$owned()->lockForUpdate()->first()) return; // old poll lost to unlink or another lease
                if ($r['status']==='active' && $b->domain_role==='website') {
                    if (!$this->isServiceName($b)) {
                        $companions = $this->companions($b,false);
                        $managed = array_filter(array_column($companions,'binding'));
                        if ($managed && array_column($companions,'status') !== ['active','active']) {
                            $owned()->update(['lease_id'=>null,'next_check_at'=>$this->now(30),'attempts'=>0,
                                'last_error'=>null,'updated_at'=>$this->now()]);
                            return;
                        }
                    }
                    $publish($b,true);
                }
                $delay=match($r['status']) {
                    'deleting'=>max(1,min(86400,(int)($r['retryAfterSeconds']??30))),
                    'provisioning','pending_validation','deploying'=>60,
                    default=>0,
                };
                $diagnostics=array_filter(array_intersect_key($r,array_flip(['domainStatus','certificateStatus','deploymentStatus'])),'is_string');
                $owned()->update(['cloudfront_tenant_id'=>$r['tenantId'],'status'=>$r['status'],'lease_id'=>null,
                    'upstream_details'=>json_encode(array_map(fn($v)=>substr($v,0,120),$diagnostics),JSON_THROW_ON_ERROR),
                    'attempts'=>0,'last_error'=>null,'next_check_at'=>$delay?$this->now($delay):null,'updated_at'=>$this->now()]);
            });
        } catch (\Throwable $e) {
            $log($id,$e);
            $attempt=(int)$b->attempts+1;
            $owned()->update(['attempts'=>$attempt,'lease_id'=>null,'last_error'=>$attempt>=10?'多次失败，请联系运维核查':'上游或发布暂时失败，后台将重试',
                'next_check_at'=>$attempt>=10?null:$this->now(min(1800,30*(2**min(6,$attempt)))),'updated_at'=>$this->now()]);
        }
    }
}
