<?php

declare(strict_types=1);

namespace SixMm\Shared\CopyTrading;

use Illuminate\Database\ConnectionInterface;
use Ramsey\Uuid\Uuid;

/** Only trusted host directory entries and principals reach the constructor. */
final class ManagementService
{
    private bool $platform;

    public function __construct(
        private ConnectionInterface $db,
        private array $owners,
        private string $actor,
        private string $authority,
        private ?SymbolCatalog $catalog = null
    ) {
        self::require($actor !== '' && in_array($authority, ['platform_admin', 'merchant_admin'], true), 403);
        $this->platform = $authority === 'platform_admin';
    }

    private static function require(bool $ok, int $status = 422): void
    {
        if (!$ok) {
            throw new ApplicationReviewException($status, match ($status) {
                403 => '无权操作该归属或配置',
                409 => '记录已变更或有待生效版本，请刷新后核对',
                default => '请核对输入格式、配置上下限和评级顺序',
            });
        }
    }

    private function targets(string $view): array
    {
        self::require(in_array($view, ['copy-rules', 'copy-application-settings', 'copy-grade-settings'], true));
        self::require($view !== 'copy-rules' || $this->platform, 403);
        // Resolve conflicts globally, before reducing the result to the actor's directory.
        $rows = $this->db->select(<<<'SQL'
            WITH scope_versions AS (
                SELECT scope,body->'PredictionOwner' AS owner,
                    first_value(body->'PredictionOwner') OVER (PARTITION BY scope ORDER BY effective_at DESC) AS current_owner
                FROM copytrading.rule_versions
                WHERE kind='SCOPE' AND business='' AND effective_at<=statement_timestamp()
            ), history AS (
                SELECT DISTINCT a.scope, a.business, a.home_site_id AS site, a.agent_id AS agent,
                    a.owner_context->'TenantID' AS tenant,
                    a.owner_context->'HomeSiteID'=to_jsonb(a.home_site_id)
                        AND a.owner_context->'AgentID'=to_jsonb(a.agent_id) AS consistent,
                    l.id IS NOT NULL AS linked
                FROM copytrading.applications a
                LEFT JOIN copytrading.leaders l ON (l.id,l.scope,l.user_id,l.business)
                    =(a.leader_id,a.scope,a.user_id,a.business)
            ), claims AS (
                SELECT scope, tenant::text, site::text, agent::text, consistent AND linked AS valid,
                    business='PREDICTION' AS eligible FROM history
                UNION ALL
                -- JSON rendering keeps quoted numbers distinct from integers. A later
                -- removal invalidates historical bindings instead of restoring an application.
                SELECT scope, (owner->'TenantID')::text, (owner->'HomeSiteID')::text,
                    (owner->'AgentID')::text, current_owner IS NOT NULL, true
                FROM scope_versions WHERE owner IS NOT NULL
            ), mappings AS (
                SELECT scope,tenant,site,agent,bool_and(valid IS TRUE) AND bool_or(eligible) AS valid
                FROM claims GROUP BY scope,tenant,site,agent
            ), checked AS (
                SELECT *,count(*) OVER (PARTITION BY scope) AS forward_count,
                    count(*) OVER (PARTITION BY tenant,site,agent) AS reverse_count
                FROM mappings
            ), resolved AS (
                SELECT scope,'PREDICTION' AS business,tenant,site,agent
                FROM checked WHERE valid AND forward_count=1 AND reverse_count=1
                    AND tenant ~ '^[1-9][0-9]*$'
                UNION ALL
                -- Existing application grants only. No contract grant via PredictionOwner.
                SELECT h.scope,'CONTRACT',NULL,h.site::text,h.agent::text FROM history h
                WHERE h.linked AND NOT EXISTS (
                    SELECT 1 FROM scope_versions v WHERE v.scope=h.scope AND v.owner IS NOT NULL
                        AND (v.current_owner IS NULL OR v.owner IS DISTINCT FROM v.current_owner OR
                            (v.owner->'TenantID',v.owner->'HomeSiteID',v.owner->'AgentID')
                                IS DISTINCT FROM (h.tenant,to_jsonb(h.site),to_jsonb(h.agent)))
                )
            )
            SELECT DISTINCT g.scope,g.business,d."ownerName",d."ownerType",d."ownerId",
                d."homeSiteId" AS site,d."agentId" AS agent
            FROM resolved x
            JOIN copytrading.rule_gates g ON g.scope=x.scope AND g.business=x.business
            JOIN jsonb_to_recordset(?::jsonb) AS d("tenantId" text, "homeSiteId" bigint,
                "agentId" bigint, "ownerName" text, "ownerType" text, "ownerId" text)
              ON d."homeSiteId">0 AND d."agentId">=0
                AND (x.site,x.agent)=(d."homeSiteId"::text,d."agentId"::text)
                AND (x.business='CONTRACT' OR x.tenant=d."tenantId")
            WHERE NOT EXISTS (SELECT 1 FROM history h WHERE h.scope=g.scope
                AND (h.site,h.agent) IS DISTINCT FROM (d."homeSiteId",d."agentId"))
              AND EXISTS (SELECT 1 FROM copytrading.rule_versions r WHERE r.scope=g.scope
                AND r.business=g.business AND r.kind='PLATFORM' AND r.effective_at<=statement_timestamp())
            ORDER BY g.scope,g.business
            SQL, [json_encode(array_values($this->owners), JSON_THROW_ON_ERROR)]);
        $list = [];
        foreach ($rows as $row) {
            $key = hash('sha256', json_encode([$row->scope, $row->business, $row->site, $row->agent], JSON_THROW_ON_ERROR));
            $list[$key] = ['id' => $key] + (array) $row;
        }
        return $list;
    }

    public function readPlatformTemplate(string $view, string $scope, ?string $target): array
    {
        self::require($this->platform && !$this->owners, 403);
        self::require(in_array($view, ['copy-rules', 'copy-application-settings', 'copy-grade-settings'], true), 403);
        if (!preg_match('/^copy-template:[A-Za-z0-9_-]{1,64}$/D', $scope)) {
            throw new ApplicationReviewException(409, '请先配置平台默认模板');
        }
        // Use the same dedicated prediction template as account initialization.
        $allowed = $this->db->selectOne(<<<'SQL'
            SELECT 1 FROM copytrading.rule_gates g
            WHERE g.scope=? AND g.business='PREDICTION'
              AND EXISTS (SELECT FROM copytrading.rule_gates WHERE scope=g.scope AND business='')
              AND EXISTS (SELECT FROM copytrading.rule_versions WHERE scope=g.scope AND kind='SCOPE'
                  AND business='' AND effective_at<=statement_timestamp())
              AND EXISTS (SELECT FROM copytrading.rule_versions WHERE scope=g.scope AND kind='PLATFORM'
                  AND business=g.business AND effective_at<=statement_timestamp())
              AND NOT EXISTS (SELECT FROM copytrading.rule_versions WHERE scope=g.scope
                  AND (jsonb_exists(body,'PredictionOwner') OR business NOT IN ('','PREDICTION')))
              AND NOT EXISTS (SELECT FROM copytrading.policies WHERE scope=g.scope AND business<>'PREDICTION')
              AND NOT EXISTS (SELECT FROM copytrading.applications WHERE scope=g.scope)
              AND NOT EXISTS (SELECT FROM copytrading.leaders WHERE scope=g.scope)
              AND NOT EXISTS (SELECT FROM copytrading.prediction_sources WHERE scope=g.scope)
            SQL, [$scope]);
        if (!$allowed) {
            throw new ApplicationReviewException(409, '平台模板未初始化或归属冲突');
        }
        $business = 'PREDICTION';
        $id = hash('sha256', json_encode(['platform', $scope, $business], JSON_THROW_ON_ERROR));
        self::require($target === null || $target === $id, 403);
        $form = (new ManagementRules($this->db, $scope, $business, true))->form($view);
        foreach ($form['sections'] as $i => $section) {
            $form['sections'][$i]['writable'] = false;
        }
        return [
            'target' => $id, 'canWrite' => false,
            'targets' => [compact('id', 'business') + [
                'ownerType' => '平台', 'ownerId' => 'platform', 'ownerName' => '平台',
            ]],
        ] + $form;
    }

    public function settings(string $view, ?string $target): array
    {
        if ($view === 'copy-products') {
            $symbols = new SymbolRules($this->db, $this->catalog, $this->owners, $this->platform);
            $r = $symbols->current($target);
            $option = array_intersect_key($r, array_flip(['id','ownerName','ownerType','agentId','homeSiteId']));
            return ['targets'=>[$option],'target'=>$r['id']] + $symbols->form($r);
        }
        $targets = $this->targets($view);
        $target ??= array_key_first($targets);
        $result = ['targets' => array_values($targets), 'target' => $target];
        if ($target === null) {
            return $result + ['sections' => [], 'version' => ''];
        }
        self::require(isset($targets[$target]), 403);
        $r = $targets[$target];
        $rules = new ManagementRules($this->db, $r['scope'], $r['business'], $this->platform);
        return $result + $rules->form($view);
    }

    public function save(string $view, array $input): array
    {
        $key = $input['requestId'] ?? null;
        self::require(is_string($key) && preg_match('/^[A-Za-z0-9_-]{12,96}$/D', $key) === 1);
        return $this->db->transaction(function () use ($view, $input, $key) {
            if ($view === 'copy-leaders') {
                self::require(is_string($input['projectId'] ?? null) && $input['projectId'] !== '');
                $leader = ApplicationOwnerQuery::scoped($this->db, $this->owners)
                    ->where('l.id', $input['projectId'])->where('a.state', 'APPROVED')
                    ->whereNotExists(fn ($q) => $q->from('copytrading.applications as n')
                        ->whereColumn('n.leader_id', 'a.leader_id')->where('n.state', 'APPROVED')
                        ->whereColumn('n.number', '>', 'a.number'))
                    ->lock('for update of l')->first(['l.*']);
                self::require($leader !== null, 403);
                $scope = $leader->scope;
            } elseif ($view === 'copy-products') {
                $symbols = new SymbolRules($this->db, $this->catalog, $this->owners, $this->platform);
                self::require(is_string($input['target'] ?? null), 403);
                $r = $symbols->current($input['target']);
                $scope = $r['scope'];
                $symbols->lock($r, $this->actor, $input['section']);
            } else {
                $id = $input['target'] ?? null;
                $targets = $this->targets($view);
                self::require(is_string($id) && isset($targets[$id]), 403);
                $scope = $targets[$id]['scope'];
                $business = $targets[$id]['business'];
                // Same gates as the Go rule writer. Lock the cross-business gate first.
                foreach (['', $business] as $product) {
                    $gate = ['scope' => $scope, 'business' => $product];
                    $this->db->table('copytrading.rule_gates')->insertOrIgnore($gate);
                    $this->db->table('copytrading.rule_gates')->where($gate)->lockForUpdate()->first();
                }
                // A new owner version may have become current while waiting for the gates.
                self::require(isset($this->targets($view)[$id]), 409);
            }

            $identity = ['scope' => $scope, 'user_id' => $this->actor, 'request_id' => 'management:'.$key];
            ksort($input);
            if (is_array($input['changes'] ?? null)) {
                ksort($input['changes']);
            }
            $fingerprint = hash('sha256', json_encode([$this->authority, $view, $input], JSON_THROW_ON_ERROR));
            $requests = $this->db->table('copytrading.requests');
            // Reserve the key in the same transaction before mutating any business rows.
            $reference = 'admin-'.Uuid::uuid4()->toString();
            if (!$requests->insertOrIgnore($identity + ['kind' => 'ADMIN_'.$view, 'reference' => $reference,
                'fingerprint' => $fingerprint])) {
                $old = $requests->where($identity)->first();
                self::require($old && hash_equals($old->fingerprint, $fingerprint), 409);
                return ['reference' => $old->reference, 'outcome' => 'replayed'];
            }
            if (isset($symbols)) {
                $symbols->publish($r, $input, $reference);
                $this->audit($scope, 'SYMBOL_RULE_SAVED', $reference);
            } elseif (isset($leader)) {
                $this->qualification($leader, $input, $reference);
                $this->audit($scope, 'QUALIFICATION_'.$input['kind'], $reference);
            } else {
                $rules = new ManagementRules($this->db, $scope, $business, $this->platform);
                foreach ($rules->publish($view, $input, $reference) as $ref => $event) {
                    $this->audit($scope, $event, $ref);
                }
            }
            return ['reference' => $reference, 'outcome' => 'updated'];
        });
    }

    private function audit(string $scope, string $action, string $reference): void
    {
        $this->db->table('copytrading.audit_records')->insert(compact('scope', 'action', 'reference') + ['actor' => $this->actor]);
        $this->db->table('copytrading.outbox_events')->insert(compact('scope','reference') + ['event_type' => $action]);
    }

    private function qualification(object $l, array $in, string $id): void
    {
        $kind = $in['kind'] ?? '';
        $reason = is_string($in['reason'] ?? null) ? trim($in['reason']) : '';
        $reapply = $in['allowReapply'] ?? false;
        $cancel = $in['cancelId'] ?? '';
        self::require($reason !== '' && mb_strlen($reason) <= 500 && !str_contains($reason, "\0") &&
            is_bool($reapply) && is_string($cancel) && ($kind === 'CANCEL' ? $cancel === '' :
            ($kind === 'RESTORE' && $cancel !== '' && !$reapply)));
        self::require($l->status === 'APPROVED' && ($in['expectedVersion'] ?? null) === (string) $l->qualification_version, 409);
        $column = $this->platform ? 'platform_cancel_id' : 'merchant_cancel_id';
        $epoch = $l->qualification_epoch;
        if ($kind === 'CANCEL') {
            self::require($l->$column === '', 409);
            ++$epoch;
        } else {
            $column = $cancel === $l->platform_cancel_id ? 'platform_cancel_id' : 'merchant_cancel_id';
            self::require($this->platform || $column === 'merchant_cancel_id', 403);
            self::require($cancel === $l->$column, 409);
        }
        $version = $l->qualification_version + 1;
        $this->db->table('copytrading.qualification_actions')->insert(compact('id','kind','reason','version') + [
            'leader_id' => $l->id, 'scope' => $l->scope, 'actor' => $this->actor, 'authority' => $this->authority,
            'cancel_id' => $cancel, 'allow_reapply' => $reapply, 'effective_at' => $this->db->raw('clock_timestamp()'),
        ]);
        $this->db->table('copytrading.leaders')->where('id', $l->id)->update([
            $column => $kind === 'CANCEL' ? $id : '', 'enabled' => false,
            'qualification_epoch' => $epoch, 'qualification_version' => $version,
        ]);
    }
}
