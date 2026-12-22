<?php

declare(strict_types=1);

namespace SixMm\Shared\CopyTrading;

use Illuminate\Database\ConnectionInterface;
use Brick\Math\BigDecimal;

/** Only read established products. Never initialize source directories on GET. */
final class SymbolCatalog
{
    public function __construct(
        private ConnectionInterface $host,
        private string $home,
        private \Closure $maySave,
        private \Closure $prediction,
        private \Closure $grid,
        private \Closure $rules
    ) {}

    public function maySave(): bool
    {
        return ($this->maySave)();
    }

    public function active(array $owners): array
    {
        $rows = $this->host->select(<<<'SQL'
            SELECT d.idx FROM jsonb_array_elements(?::jsonb) WITH ORDINALITY d(o,idx)
            JOIN control_plane.wl_sites s ON s.site_id::text=o->>'homeSiteId' AND s.status='enabled'
            JOIN control_plane.wl_tenants t ON t.tenant_id=s.tenant_id AND t.status='enabled'
            WHERE t.tenant_id::text=o->>'tenantId' AND NOT EXISTS (
                SELECT FROM control_plane.wl_sites x WHERE x.tenant_id=t.tenant_id AND x.status='enabled' AND x.site_id<>s.site_id)
              AND (o->>'agentId'='0' OR (s.site_id::text=? AND EXISTS (
                  SELECT FROM public.agents a WHERE a.home_site_id=s.site_id AND a.id::text=o->>'agentId'
                    AND a.pid=0 AND a.status='ACTIVE' AND a.deleted_at IS NULL)))
            SQL, [json_encode(array_values($owners), JSON_THROW_ON_ERROR), $this->home]);
        $owners = array_values($owners);
        return array_map(fn ($row) => $owners[$row->idx - 1], $rows);
    }

    public function read(string $site, string $agent, ?string $only = null): array
    {
        $symbols = $this->host->select(<<<'SQL'
            SELECT b.symbol,b.base_asset,b.quote_asset
            FROM public.symbol_config c
            JOIN public.symbol_config b ON b.id=coalesce(c.base_config_id,c.id)
              AND b.agent_id=0 AND b.home_site_id=0 AND b.deleted_at IS NULL AND b.is_active=1 AND b.is_visible IS TRUE
            LEFT JOIN public.symbol_config s ON s.base_config_id=b.id AND s.home_site_id=c.home_site_id
              AND s.agent_id=0 AND s.deleted_at IS NULL
            WHERE c.home_site_id=? AND c.agent_id=? AND c.deleted_at IS NULL AND c.symbol=b.symbol
              AND (c.agent_id=0 OR s.id IS NOT NULL) AND coalesce(s.is_active,b.is_active)=1
              AND coalesce(s.is_visible,b.is_visible,true) AND coalesce(c.is_active,s.is_active,b.is_active)=1
              AND coalesce(c.is_visible,s.is_visible,b.is_visible,true)
              AND b.symbol COLLATE "C" ~ '^[A-Z0-9][A-Z0-9_.-]{0,63}$' ORDER BY b.symbol
            SQL, [$site,$agent]);
        $products = $errors = [];
        if (!$symbols) {
            return compact('products','errors');
        }
        foreach ($only ? [$only] : ['CONTRACT','UP_DOWN','HIGH_LOW','GRID'] as $play) {
            try {
                $available = match ($play) {
                    'CONTRACT' => $this->host->table('leverage_margin_deposit_config')->whereNull('deleted_at')
                        ->where('max_leverage','>',0)->groupBy('symbol')
                        ->selectRaw('symbol,max(max_leverage)::integer AS leverage')->pluck('leverage','symbol')->all(),
                    'GRID' => $this->gridProducts($site, $agent),
                    default => $this->periods($site, $agent, $play),
                };
                foreach ($symbols as $base) {
                    $symbol = $base->symbol;
                    if (!isset($available[$symbol])) {
                        continue;
                    }
                    $value = $available[$symbol];
                    $products[$play.'/'.$symbol] = compact('play','symbol') + [
                        'pair' => $base->base_asset.'/'.$base->quote_asset,
                        'periodLimits' => is_array($value) ? $value : [],
                        'maxLeverage' => $play === 'CONTRACT' ? (int) $value : null,
                        'singleLimit' => $play === 'GRID' ? (string) $value : null,
                    ];
                }
            } catch (\Throwable $e) {
                $errors[] = $play;
            }
        }
        return compact('products','errors');
    }

    private function periods(string $site, string $agent, string $play): array
    {
        $pdo = ($this->prediction)();
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $out = [];
            foreach (($this->rules)($pdo, $site, $agent, $play) as $rule) {
                $key = $rule['key'];
                $seconds = $key['durationSeconds'];
                if ($rule['enabled'] === true && $key['gameType'] === $play &&
                    $seconds > ($play === 'UP_DOWN' ? 30 : 0) && BigDecimal::of($rule['maximumStake'])->isPositive()) {
                    $out[$key['symbol']][$seconds] = $rule['maximumStake'];
                }
            }
            return $out;
        } finally {
            $pdo->rollBack();
        }
    }

    private function gridProducts(string $site, string $agent): array
    {
        $pdo = ($this->grid)();
        $q = $pdo->prepare(<<<'SQL'
            WITH params AS (SELECT ?::bigint site, ?::bigint agent, extract(epoch FROM statement_timestamp())*1000 ms)
            SELECT l.symbol,CASE WHEN site=0 THEN g.max_order_amount
              WHEN agent=0 THEN coalesce(d.max_order_amount,g.max_order_amount)
              ELSE least(a.max_order_amount,coalesce(d.max_order_amount,g.max_order_amount)) END AS cap
            FROM params CROSS JOIN public.grid_layout_config l
            JOIN public.grid_admin_symbol_availability v ON v.symbol=l.symbol AND v.enabled
            LEFT JOIN public.grid_global_config g ON g.symbol=l.symbol AND g.effective_from_ms<=ms
            LEFT JOIN public.grid_contract_config d ON d.site_id=site::text AND d.agent_id IS NULL AND d.symbol=l.symbol
            LEFT JOIN public.grid_contract_config a ON a.site_id=site::text AND a.agent_id=agent AND a.symbol=l.symbol
            WHERE l.row_count>0 AND l.column_count>0 AND l.column_duration_seconds>0 AND l.effective_from_ms<=ms
              AND (site=0 OR (d.enabled AND d.effective_from_ms<=ms AND coalesce(d.max_order_amount,g.max_order_amount)>0
                AND (agent=0 OR (a.enabled AND a.effective_from_ms<=ms AND a.max_order_amount>0))))
            SQL);
        $q->execute([$site,$agent]);
        return array_filter($q->fetchAll(\PDO::FETCH_KEY_PAIR), fn ($v) => $v !== null && BigDecimal::of($v)->isPositive());
    }
}
