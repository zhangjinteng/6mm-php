<?php

declare(strict_types=1);

namespace SixMm\Shared\CopyTrading;

use Brick\Math\BigDecimal;
use Illuminate\Database\ConnectionInterface;
use Ramsey\Uuid\Uuid;

final class SymbolRules
{
    public const GLOBAL_SCOPE = 'copy-symbol:platform';
    private const TABLE = 'copytrading.symbol_rules';

    public function __construct(private ConnectionInterface $db, private SymbolCatalog $catalog,
        private array $owners, private bool $platform) {}

    private static function check(bool $ok, int $status = 422): void
    {
        if (!$ok) {
            throw new ApplicationReviewException($status, match ($status) {
                403 => '无权配置该归属或业务',
                409 => '归属、版本或目录已变化，请刷新',
                default => '请核对币种、周期和上级限制',
            });
        }
    }

    // Only a current explicit binding establishes access. All claims can veto it.
    public function current(?string $expected = null): array
    {
        self::reserved($this->db);
        $row = $this->platform
            ? ['scope'=>self::GLOBAL_SCOPE,'parent'=>self::GLOBAL_SCOPE,'homeSiteId'=>0,
                'agentId'=>0,'ownerName'=>'全局币种限制','ownerType'=>'平台','active'=>true]
            : $this->localOwner();
        // Preserve the old identifier only as a guard against stale or foreign requests.
        $id = hash('sha256', json_encode([$row['scope'],$row['homeSiteId'],$row['agentId'],$row['tenantId'] ?? 0]));
        self::check($expected === null || hash_equals($id, $expected), 403);
        return ['id'=>$id] + $row;
    }

    private function localOwner(): array
    {
        self::check(count($this->owners) === 1, 403);
        $owners = $this->catalog->active($this->owners);
        self::check(count($owners) === 1, 403);
        $rows = $this->db->select(<<<'SQL'
            WITH versions AS (
                SELECT scope, effective_at,body->'PredictionOwner' who,body->'Enabled' enabled,
                    min(effective_at) FILTER (WHERE jsonb_exists(body,'PredictionOwner')) OVER (PARTITION BY scope) bound
                FROM copytrading.rule_versions WHERE kind='SCOPE' AND business=''
            ), claims AS (
                SELECT scope,who,jsonb_typeof(enabled)='boolean' valid FROM versions WHERE effective_at>=bound
                UNION ALL
                SELECT scope,jsonb_build_object('TenantID',owner_context->'TenantID','HomeSiteID',home_site_id,'AgentID',agent_id),
                  owner_context->'HomeSiteID'=to_jsonb(home_site_id) AND owner_context->'AgentID'=to_jsonb(agent_id)
                FROM copytrading.applications
                UNION ALL
                SELECT a.scope,jsonb_build_object('TenantID',a.owner_context->'TenantID','HomeSiteID',a.owner_context->'HomeSiteID',
                    'AgentID',a.owner_context->'AgentID'),true
                FROM copytrading.prediction_sources a WHERE a.effective_at<=statement_timestamp() AND a.expires_at>statement_timestamp()
                    AND NOT EXISTS (SELECT FROM copytrading.prediction_sources b WHERE b.project=a.project
                      AND b.user_id=a.user_id AND b.version>a.version AND b.effective_at<=statement_timestamp())
            ), current AS (
                SELECT DISTINCT ON (scope) scope,who,enabled FROM versions WHERE effective_at<=statement_timestamp()
                ORDER BY scope,effective_at DESC
            ), trusted AS (
                SELECT * FROM current v WHERE who IS NOT NULL AND scope<>? AND scope NOT LIKE 'copy-template:%'
                  AND NOT EXISTS (SELECT FROM claims c WHERE
                    (c.scope=v.scope AND (c.who::text IS DISTINCT FROM v.who::text OR c.valid IS NOT TRUE))
                    OR (c.scope<>v.scope AND (c.who->>'TenantID',c.who->>'HomeSiteID',c.who->>'AgentID')
                        =(v.who->>'TenantID',v.who->>'HomeSiteID',v.who->>'AgentID')))
            )
            SELECT d.*,v.scope,p.scope AS parent,v.enabled='true'::jsonb AND p.enabled='true'::jsonb AS active
            FROM jsonb_to_recordset(?::jsonb) d("homeSiteId" bigint,"agentId" bigint,"tenantId" bigint,"ownerName" text,"ownerType" text)
            JOIN trusted v ON v.who::text=jsonb_build_object('TenantID',d."tenantId",'HomeSiteID',d."homeSiteId",'AgentID',d."agentId")::text
            JOIN trusted p ON p.who::text=jsonb_set(v.who,'{AgentID}','0')::text
            WHERE d."tenantId">0 AND d."homeSiteId">0 AND d."agentId">=0 ORDER BY v.scope COLLATE "C"
            SQL, [self::GLOBAL_SCOPE,json_encode($owners, JSON_THROW_ON_ERROR)]);
        self::check(count($rows) === 1, 403);
        return (array) $rows[0];
    }

    private static function reserved(ConnectionInterface $db): void
    {
        $used = $db->selectOne('SELECT FROM copytrading.rule_versions WHERE scope=?
            UNION ALL SELECT FROM copytrading.applications WHERE scope=? UNION ALL SELECT FROM copytrading.leaders WHERE scope=?
            UNION ALL SELECT FROM copytrading.prediction_sources WHERE scope=? UNION ALL SELECT FROM copytrading.policies WHERE scope=? LIMIT 1',
            array_fill(0,5,self::GLOBAL_SCOPE));
        self::check(!$used, 409);
    }

    private static function gates(ConnectionInterface $db, array $scopes, array $businesses): void
    {
        $scopes = array_unique($scopes);
        sort($scopes, SORT_STRING);
        foreach (['', ...$businesses] as $business) {
            foreach ($scopes as $scope) {
                if ($scope === self::GLOBAL_SCOPE && $business === '') {
                    continue;
                }
                $gate = compact('scope','business');
                $db->table('copytrading.rule_gates')->insertOrIgnore($gate);
                $db->table('copytrading.rule_gates')->where($gate)->lockForUpdate()->first(['scope']);
            }
        }
    }

    public function lock(array $r, string $actor, string $section): void
    {
        $gate = ['scope'=>$r['scope'],'user_id'=>$actor];
        $this->db->table('copytrading.user_gates')->insertOrIgnore($gate);
        $this->db->table('copytrading.user_gates')->where($gate)->lockForUpdate()->first(['scope']);
        self::gates($this->db, [$r['scope'],$r['parent'],self::GLOBAL_SCOPE], [self::business(explode('/', $section)[0])]);
        self::check($this->current() === $r, 409);
        self::check($this->catalog->maySave() && $this->writable($r['scope'],self::business(explode('/', $section)[0])), 403);
    }

    private static function business(string $play): string
    {
        self::check(in_array($play,['CONTRACT','HIGH_LOW','UP_DOWN','GRID'],true));
        return $play === 'CONTRACT' ? 'CONTRACT' : 'PREDICTION';
    }

    private function writable(string $scope, string $business): bool
    {
        if ($this->platform) {
            return true;
        }
        $row = $this->db->selectOne("SELECT body->'MerchantCanConfigure'='true'::jsonb allowed FROM copytrading.rule_versions
            WHERE scope=? AND business=? AND kind='PLATFORM' AND effective_at<=statement_timestamp() ORDER BY effective_at DESC LIMIT 1",
            [$scope,$business]);
        return ($row->allowed ?? false) === true;
    }

    private static function lower(?string $a, ?string $b): ?string
    {
        return $b === null || ($a !== null && BigDecimal::of($a)->isLessThan($b)) ? $a : $b;
    }

    public function form(array $r, ?string $only = null): array
    {
        $scope = $r['scope'];
        $parents = array_diff(array_unique([self::GLOBAL_SCOPE,$r['parent']]),[$scope]);
        $snapshot = $this->db->select(<<<'SQL'
            SELECT DISTINCT ON(scope,play,symbol) scope,play,symbol,id,enabled,single_limit::text AS "singleLimit",
              open_limit::text AS "openLimit",array_to_json(period_seconds) AS periods,max_leverage AS "maxLeverage",
              effective_at AS "updatedAt",effective_at>statement_timestamp() AS "pendingOnly",bool_or(effective_at>statement_timestamp()) OVER (PARTITION BY scope,play,symbol) pending
            FROM copytrading.symbol_rules WHERE scope IN (?,?,?)
            ORDER BY scope,play,symbol,(effective_at<=statement_timestamp()) DESC,effective_at DESC
            SQL, [$scope,$r['parent'],self::GLOBAL_SCOPE]);
        $versions = [];
        foreach ($snapshot as $row) {
            $row->periods = json_decode($row->periods, true);
            $versions[$row->scope][$row->play.'/'.$row->symbol] = $row;
        }
        $catalog = $this->catalog->read((string) $r['homeSiteId'], (string) $r['agentId'], $only);
        $products = $rights = [];
        foreach ($catalog['products'] as $section => $item) {
            $play = $item['play'];
            $business = self::business($play);
            $rights[$business] ??= $this->writable($scope, $business);
            $row = $versions[$scope][$section] ?? null;
            $caps = ['enabled'=>$r['active'],'periods'=>array_keys($item['periodLimits']),
                'singleLimit'=>$item['singleLimit'],'openLimit'=>null,'maxLeverage'=>$item['maxLeverage']];
            $ids = [$row->id ?? null];
            foreach ($parents as $parent) {
                $p = $versions[$parent][$section] ?? null;
                $ids[] = $p->id ?? null;
                if (!$p || !$p->enabled || $p->pendingOnly) {
                    $caps['enabled'] = false;
                    continue;
                }
                $caps['periods'] = array_values(array_intersect($caps['periods'],$p->periods));
                foreach (['singleLimit','openLimit'] as $k) {
                    $caps[$k] = self::lower($caps[$k],$p->$k);
                }
                if ($p->maxLeverage !== null) {
                    $caps['maxLeverage'] = min($caps['maxLeverage'],$p->maxLeverage);
                }
            }
            if ($item['periodLimits'] && !$caps['periods']) {
                $caps['enabled'] = false;
            }
            $pending = $row->pending ?? false;
            $writable = $rights[$business] && !$pending;
            $version = hash('sha256',json_encode([$r['id'],$item,$ids,$caps],JSON_THROW_ON_ERROR));
            $values = $row && !$row->pendingOnly ? array_intersect_key((array)$row,$caps) : [
                'enabled'=>false,'singleLimit'=>null,'openLimit'=>null,'periods'=>[],'maxLeverage'=>null];
            $updatedAt = $row && !$row->pendingOnly ? $row->updatedAt : null;
            $products[] = compact('section','play','caps','version','pending','writable','updatedAt','values')
                + array_intersect_key($item,array_flip(['symbol','pair','periodLimits']));
        }
        return ['products'=>$products,'errors'=>$catalog['errors']];
    }

    public function publish(array $r, array $input, string $id): void
    {
        $section = $input['section'];
        $play = explode('/', $section)[0];
        $form = $this->form($r,$play);
        $row = array_column($form['products'],null,'section')[$section] ?? null;
        self::check($row && $row['writable'] && hash_equals($row['version'],$input['version']),409);
        $v = $input['changes'];
        $caps = $row['caps'];
        self::check(!array_diff_key($v,$caps) && !array_diff_key($caps,$v) && is_bool($v['enabled']));
        $on = $v['enabled'];
        $contract = $play === 'CONTRACT';
        $periods = $v['periods'];
        $leverage = $v['maxLeverage'];
        $single = $v['singleLimit'];
        $open = $v['openLimit'];
        // A stop remains possible even if a parent has since tightened its limits.
        $previous = $row['values'];
        $previous['enabled'] = false;
        ksort($previous);
        ksort($v);
        $stop = !$on && $v === $previous;
        self::check(!$on || $caps['enabled']);
        self::check(is_array($periods) && array_is_list($periods) && count(array_unique($periods,SORT_REGULAR))===count($periods));
        foreach ($periods as $seconds) {
            self::check(is_int($seconds) && ($stop || in_array($seconds,$caps['periods'],true)));
        }
        self::check(!$on || !in_array($play,['UP_DOWN','HIGH_LOW'],true) || $periods);
        self::check($leverage === null ? (!$on || !$contract) :
            ($contract && is_int($leverage) && $leverage>0 && ($stop || $leverage<=$caps['maxLeverage'])));
        foreach (['singleLimit','openLimit'] as $key) {
            $amount = $v[$key];
            if ($amount === null) {
                self::check(!$on || ($contract && $key==='openLimit'));
                continue;
            }
            self::check(is_string($amount) && preg_match('/^(0|[1-9]\d{0,19})(\.\d{1,18})?$/D',$amount)===1);
            $n = BigDecimal::of($amount);
            self::check($n->isPositive() && ($stop || $caps[$key]===null || $n->isLessThanOrEqualTo($caps[$key])));
            if ($key==='singleLimit' && !$stop) {
                foreach ($periods as $seconds) {
                    self::check($n->isLessThanOrEqualTo($row['periodLimits'][$seconds]));
                }
            }
        }
        self::check($contract || $single===null || $open===null || BigDecimal::of($open)->isGreaterThanOrEqualTo($single));
        sort($periods,SORT_NUMERIC);
        $this->db->table(self::TABLE)->insert([
            'id'=>$id,'scope'=>$r['scope'],'business'=>self::business($play),'play'=>$play,'symbol'=>$row['symbol'],
            'effective_at'=>$this->db->raw('clock_timestamp()'),'enabled'=>$on,'single_limit'=>$single,'open_limit'=>$open,
            'max_leverage'=>$leverage,'period_seconds'=>'{'.implode(',',$periods).'}',
        ]);
    }

    /** No directory creation or authorization. The caller verifies the owner again under the gates. */
    public static function inherit(ConnectionInterface $db, string $scope, string $source, bool $apply, \Closure $verify): array
    {
        $db->statement("SET LOCAL lock_timeout='2s'");
        $db->statement("SET LOCAL statement_timeout='5s'");
        self::check($scope !== $source && $scope !== self::GLOBAL_SCOPE,409);
        if (!$db->table(self::TABLE)->where('scope',$source)->whereRaw('effective_at<=statement_timestamp()')->exists()) {
            return ['source'=>$source,'append'=>[]];
        }
        if ($apply) {
            self::gates($db,[$scope,$source,self::GLOBAL_SCOPE],['CONTRACT','PREDICTION']);
        }
        self::reserved($db);
        $verify();
        $rows = $db->select(<<<'SQL'
            SELECT DISTINCT ON (s.business,s.play,s.symbol) s.business,s.play,s.symbol,s.enabled,s.single_limit,
                   s.open_limit,s.period_seconds,s.max_leverage
            FROM copytrading.symbol_rules s WHERE s.scope=? AND s.effective_at<=statement_timestamp()
              AND NOT EXISTS (SELECT FROM copytrading.symbol_rules x WHERE x.scope=? AND
                  (x.business,x.play,x.symbol)=(s.business,s.play,s.symbol))
            ORDER BY s.business,s.play,s.symbol,s.effective_at DESC
            SQL, [$source,$scope]);
        $append = [];
        foreach ($rows as $row) {
            $append[] = $row->play.'/'.$row->symbol;
            if (!$apply) {
                continue;
            }
            $reference = 'init-'.Uuid::uuid4()->toString();
            $db->table(self::TABLE)->insert((array)$row + ['id'=>$reference,'scope'=>$scope,
                'effective_at'=>$db->raw('clock_timestamp()')]);
            $db->table('copytrading.audit_records')->insert(compact('scope','reference') +
                ['actor'=>'platform:copy-init','action'=>'SYMBOL_RULE_SAVED']);
            $db->table('copytrading.outbox_events')->insert(compact('scope','reference') + ['event_type'=>'SYMBOL_RULE_SAVED']);
        }
        return compact('source','append');
    }
}
