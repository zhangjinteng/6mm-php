<?php

declare(strict_types=1);

namespace SixMm\Shared\CopyTrading;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/** Read-only administrative views. The caller supplies a trusted directory, never a client scope. */
final class WorkspaceReadService
{
    private const SORT = [
        'copy-leaders' => ['time', 'uid', 'occupied', 'active'],
        'copy-leader-changes' => ['time', 'uid'],
        'copy-follow-accounts' => ['time', 'uid', 'capitalBase', 'cumulative'],
        'copy-lead-orders' => ['time', 'seq', 'accepted', 'skipped'],
        'copy-follow-orders' => ['time', 'uid', 'amount', 'latency'],
        'copy-executions' => ['time', 'uid', 'amount', 'latency'],
        'copy-settlements' => ['time', 'uid', 'amount', 'cumulative'],
        'copy-exit-losses' => ['time', 'uid', 'remaining'],
    ];

    public function __construct(private ConnectionInterface $db)
    {
    }

    public function paginate(array $owners, string $view, array $filters): array
    {
        $sorts = self::SORT[$view] ?? throw new InvalidArgumentException('Unknown copy view.');
        $sort = $filters['sortKey'] ?? $sorts[0];
        $order = $filters['sortOrder'] ?? 'desc';
        $page = (int) ($filters['page'] ?? 1);
        $size = (int) ($filters['size'] ?? 20);
        if ($page < 1 || $page > 1000000 || $size < 1 || $size > 100 ||
            !in_array($sort, $sorts, true) || !in_array($order, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('Invalid record query.');
        }
        if (!$owners) {
            return ['rows' => [], 'total' => 0];
        }

        $query = $this->db->query()->fromSub($this->records($owners, $view), 'records');
        foreach (['business', 'ownerType', 'status', 'userId' => 'uid'] as $key => $column) {
            $value = trim($filters[is_int($key) ? $column : $key] ?? '');
            if ($value !== '') {
                $query->where($column, $value);
            }
        }
        if (($name = trim($filters['ownerName'] ?? '')) !== '') {
            $query->whereRaw('strpos(lower("ownerName"), lower(?)) > 0', [$name]);
        }
        if (($word = trim($filters['keyword'] ?? '')) !== '') {
            $query->whereRaw('strpos(lower(search), lower(?)) > 0', [$word]);
        }
        // A page and its total must see the same commits. Avoid repeating the execution rollup.
        $items = (clone $query)->selectRaw('records.*, count(*) over () as record_count')
            ->orderByRaw('"'.$sort.'" '.$order.' nulls last')
            ->orderBy('projectId')->orderBy('id')->forPage($page, $size);
        $withResults = in_array($view, ['copy-follow-orders', 'copy-executions'], true);
        if ($withResults) {
            $items = $this->withPostedResults($items)
                ->orderByRaw('"'.$sort.'" '.$order.' nulls last')->orderBy('projectId')->orderBy('id');
        }
        $items = $items->get();
        $total = $items->isEmpty() ? ($page === 1 ? 0 : $query->count()) : (int) $items->first()->record_count;
        $rows = $items->map(static function (object $row) use ($withResults): array {
            unset($row->search, $row->record_count);
            if ($withResults) {
                $posted = json_decode($row->posted ?? '{}', true, 8, JSON_THROW_ON_ERROR);
                unset($row->posted, $row->account_id, $row->request_id, $row->provider);
                foreach (['outcome', 'returned', 'net', 'bookedAt'] as $field) {
                    $row->$field = $posted[$field] ?? null;
                }
            }
            foreach (['time', 'bookedAt'] as $field) {
                if (isset($row->$field)) {
                    $date = new \DateTimeImmutable($row->$field);
                    $row->$field = $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
                }
            }
            return (array) $row;
        })->all();

        return ['rows' => $rows, 'total' => $total];
    }

    private function withPostedResults(Builder $page): Builder
    {
        // Only the visible page needs P&L. A missing or ambiguous booking is not a zero return.
        return $this->db->query()->fromSub($page, 'v')->selectRaw(<<<'SQL'
            v.*, (SELECT json_build_object(
                'outcome', max(p.body#>>'{Prediction,Outcome}'),
                'returned', max(p.body#>>'{Prediction,Returned}'),
                'net', max(p.net)::text, 'bookedAt', max(p.booked_at))
              FROM copytrading.pnl_entries p
              WHERE v.status='ACCEPTED' AND p.provider=v.provider
                AND p.subscription_id=v."subscriptionId" AND p.order_id=v."targetOrder"
                AND p.body->>'AccountID'=v.account_id
                AND p.body#>>'{Prediction,RequestID}'=v.request_id
              HAVING count(*)=1) as posted
            SQL);
    }

    private function projects(array $owners, bool $byFollower = false): Builder
    {
        // One approved owner per project, even when a new application reuses the same LEAD.
        $query = ApplicationOwnerQuery::scoped($this->db, $owners, $byFollower)
            ->where('a.state', 'APPROVED')
            ->whereNotExists(static fn (Builder $newer) => $newer->from('copytrading.applications as n')
                ->whereColumn('n.leader_id', 'a.leader_id')->where('n.state', 'APPROVED')
                ->whereColumn('n.number', '>', 'a.number'))
            ->select(['o.owner_type as ownerType', 'o.owner_name as ownerName', 'o.owner_id as ownerId',
                'l.business', 'l.id as projectId']);
        return $byFollower
            ? $query->selectRaw('case when lead_grant.site is not null then l.user_id end as "leaderUid"')
            : $query->addSelect('l.user_id as leaderUid');
    }

    private function opening(Builder $query, bool $lead): Builder
    {
        $purpose = $lead ? 'LEAD' : 'COPY';
        $key = $lead ? 'coalesce(a.reused_lead_application_id, a.id)' : 's.id';
        $subject = $lead ? 'l.user_id' : 's.user_id';

        return $query->leftJoin('copytrading.account_operations as op', static fn ($join) => $join
            ->whereRaw("op.id='user-opening:$purpose:'||$key AND op.state='SUCCEEDED'
                AND op.spec->>'Scope'=l.scope AND op.spec->>'Subject'=$subject
                AND op.spec->>'Home'=a.home_site_id::text AND op.spec->>'Agent'=o.agent::text
                AND op.spec#>>'{Command,Purpose}'='$purpose' AND op.spec#>>'{Command,BusinessKey}'=$key
                AND op.result->>'OwnerUserID'=$subject"))
            ->selectRaw("op.result->>'ExecutionUserID' as \"executionUid\"");
    }

    private function records(array $owners, string $view): Builder
    {
        $byFollower = !in_array($view, ['copy-leaders', 'copy-leader-changes', 'copy-lead-orders'], true);
        $q = $this->projects($owners, $byFollower);
        if ($view === 'copy-leaders') {
            // Same as occupiedSeats in the service. EXITING keeps the prior release decision.
            $stats = ApplicationOwnerQuery::subscriptions($this->projects($owners))
                ->selectRaw("count(*)::int as occupied,
                    count(*) filter (where s.state='JOINING')::int as reserved,
                    count(*) filter (where s.state<>'JOINING')::int as held,
                    count(*) filter (where s.state='OPEN' and s.run_state='ACTIVE'
                    and s.leader_epoch=l.qualification_epoch and l.enabled and l.status='APPROVED'
                    and l.platform_cancel_id='' and l.merchant_cancel_id='')::int as active")
                ->where('s.state', '<>', 'CLOSED')
                ->whereNotExists(static fn (Builder $released) => $released->from('copytrading.prediction_seat_releases as r')
                    ->whereColumn('r.subscription_id', 's.id')->whereNull('r.resumed_at'))
                ->groupBy('l.id', 'o.owner_type', 'o.owner_name', 'o.owner_id');
            return $this->opening($q, true)
                ->leftJoinSub($stats, 'members', 'members.projectId', '=', 'l.id')
                ->selectRaw(<<<'SQL'
                    l.id, l.user_id as uid, a.submitted_at as time,
                    case when l.platform_cancel_id<>'' or l.merchant_cancel_id<>'' then 'DISQUALIFIED'
                         when l.enabled and l.status='APPROVED' then 'ENABLED' else 'DISABLED' end as status,
                    l.grade, l.grade_locked as locked, l.qualification_version::text as "qualificationVersion",
                    l.platform_cancel_id as "platformCancelId", l.merchant_cancel_id as "merchantCancelId",
                    coalesce(members.reserved,0) as reserved, coalesce(members.held,0) as held,
                    coalesce(members.occupied,0) as occupied, coalesce(members.active,0) as active,
                    concat_ws(' ',l.id,l.user_id,op.result->>'ExecutionUserID') as search
                    SQL);
        }
        if ($view === 'copy-leader-changes') {
            return $q->join('copytrading.qualification_actions as h', static fn ($j) => $j
                ->on('h.leader_id', '=', 'l.id')->on('h.scope', '=', 'l.scope'))
                ->selectRaw("h.id,l.user_id as uid,h.kind as status,h.authority,h.reason,h.allow_reapply as \"allowReapply\",h.cancel_id as \"cancelId\",h.effective_at as time,
                    concat_ws(' ',h.id,l.id,l.user_id) as search");
        }
        if ($view === 'copy-lead-orders') {
            return $this->leadOrders($owners, $q);
        }
        $q->addSelect(['s.user_id as uid', 's.id as subscriptionId']);
        if ($view === 'copy-follow-accounts' || $view === 'copy-exit-losses') {
            if ($view === 'copy-exit-losses') {
                $q->whereColumn('s.high_water', '>', 's.cumulative');
            }
            return $this->opening($q, false)->selectRaw(<<<'SQL'
                s.id, case when s.state='OPEN' and s.run_state='ACTIVE' and
                    (s.leader_epoch<>l.qualification_epoch or not l.enabled or l.status<>'APPROVED'
                    or l.platform_cancel_id<>'' or l.merchant_cancel_id<>'') then 'QUALIFICATION_PAUSED'
                    when s.state='OPEN' or s.run_state='JOIN_REJECTED' then s.run_state else s.state end as status,
                s.initial, s.capital_base as "capitalBase", s.cumulative, s.confirmed_share as "confirmedShare",
                greatest(s.high_water-s.cumulative,0) as remaining,
                case when isfinite(s.last_cutoff) then s.last_cutoff end as time,
                concat_ws(' ',s.id,l.id,case when lead_grant.site is not null then l.user_id end,s.user_id,op.result->>'ExecutionUserID') as search
                SQL);
        }
        if ($view === 'copy-settlements') {
            return $q->join('copytrading.bills as b', 'b.subscription_id', '=', 's.id')
                ->selectRaw(<<<'SQL'
                    b.id,b.kind,b.cutoff as time,b.state as status,b.cumulative,b.amount,
                    b.rate*100 as rate,greatest(b.high_before-b.cumulative,0) as remaining,
                    concat_ws(' ',b.id,s.id,l.id,case when lead_grant.site is not null then l.user_id end,s.user_id) as search
                    SQL);
        }
        $grid = $this->gridExecutions(clone $q, $view === 'copy-follow-orders');
        $this->executions($q);
        if ($view === 'copy-follow-orders') {
            $q->where('x.state', 'ACCEPTED');
        }
        return $q->selectRaw(<<<'SQL'
            'PREDICTION'::text as provider, null::text as "gridCell",
            x.id, x.state as status, nullif(x.reason,'') as reason,x.amount,s.account_id,
            case when x.result->>'ID'=x.result#>>'{FollowReceipt,target_order_id}'
                and x.command->>'AccountID'=s.account_id then x.command->>'ID' end as request_id,
            g.body->>'Play' as play, (g.body->>'AcceptedAt')::timestamptz as time,
            g.body#>>'{Prediction,Round}' as round,
            case when lead_grant.site is not null then x.command#>>'{Follow,source_order_id}' end as "sourceOrder",
            x.command#>>'{Follow,key,execution_user_id}' as "executionUid",
            x.result#>>'{FollowReceipt,target_order_id}' as "targetOrder",
            x.result#>>'{FollowReceipt,target_round_id}' as "targetRound",
            (x.result#>>'{FollowReceipt,accepted_at_unix_ms}')::bigint -
                round(extract(epoch from (g.body->>'AcceptedAt')::timestamptz)*1000)::bigint as latency,
            concat_ws(' ',x.id,l.id,case when lead_grant.site is not null then l.user_id end,s.id,s.user_id,g.body#>>'{Prediction,Round}',
                case when lead_grant.site is not null then x.command#>>'{Follow,source_order_id}' end,x.result#>>'{FollowReceipt,target_order_id}') as search
            SQL)->unionAll($grid);
    }

    // Only a proved debit belongs to the order list. Attempts without it
    // remain visible to their owner in the execution log.
    private function gridSources(Builder $q): Builder
    {
        return $q->join('copytrading.grid_orders as gl', 'gl.project_id', '=', 'l.id')
            ->whereNull('gl.source_id')->whereNotNull('gl.debit_ledger')
            ->whereRaw(<<<'SQL'
                l.business='PREDICTION' AND gl.request->>'ClientID'=gl.client_id
                AND gl.request#>>'{Quote,Actor,Owner}'=l.user_id
                AND gl.request#>>'{Quote,Actor,Site}'=a.home_site_id::text
                AND gl.request#>>'{Quote,Actor,Agent}'=a.agent_id::text
                AND gl.request#>>'{Quote,Actor,Tenant}'=a.owner_context->>'TenantID'
                AND gl.receipt#>'{Proof,Actor}'=gl.request#>'{Quote,Actor}'
                AND gl.receipt#>>'{Proof,ClientID}'=gl.client_id
                AND gl.receipt#>>'{Proof,OrderID}'=gl.provider_id::text
                AND gl.receipt#>>'{Proof,Debit,Ledger}'=gl.debit_ledger::text
                SQL);
    }

    private function gridCopies(Builder $q): Builder
    {
        return $this->gridSources($q)
            ->join('copytrading.grid_orders as gc', static fn ($j) => $j
                ->on('gc.source_id', '=', 'gl.client_id')->on('gc.project_id', '=', 'gl.project_id')
                ->on('gc.subscription_id', '=', 's.id'))
            ->whereRaw(<<<'SQL'
                gc.request->>'ClientID'=gc.client_id
                AND gc.request#>>'{Quote,Actor,Owner}'=s.user_id
                AND gc.request#>>'{Quote,Actor,Site}'=a.home_site_id::text
                AND gc.request#>>'{Quote,Actor,Agent}'=s.opening_owner_context->>'AgentID'
                AND gc.request#>>'{Quote,Actor,Tenant}'=s.opening_owner_context->>'TenantID'
                AND (gc.debit_ledger IS NULL OR (
                    gc.receipt#>'{Proof,Actor}'=gc.request#>'{Quote,Actor}'
                    AND gc.receipt#>>'{Proof,ClientID}'=gc.client_id
                    AND gc.receipt#>>'{Proof,OrderID}'=gc.provider_id::text
                    AND gc.receipt#>>'{Proof,Debit,Ledger}'=gc.debit_ledger::text
                    AND gc.receipt#>>'{Proof,Debit,AccountID}'=s.account_id))
                SQL);
    }

    private function gridExecutions(Builder $q, bool $ordersOnly): Builder
    {
        $this->gridCopies($q);
        if ($ordersOnly) {
            $q->whereNotNull('gc.debit_ledger');
        }
        return $q->selectRaw(<<<'SQL'
            'GRID'::text as provider,
            concat(gc.request#>>'{Quote,Cell,Symbol}',' ',gc.request#>>'{Quote,Cell,Low}','–',gc.request#>>'{Quote,Cell,High}') as "gridCell",
            'grid:'||gc.client_id as id,
            case when gc.debit_ledger is not null then 'ACCEPTED'
                 when gc.state='PENDING_DEBIT' then 'PENDING' else gc.state end as status,
            nullif(gc.reason,'') as reason, (gc.request->>'Amount')::numeric as amount, s.account_id,
            gc.client_id as request_id, 'GRID'::text as play, (gl.receipt#>>'{Proof,AcceptedAt}')::timestamptz as time,
            null::text as round,
            case when lead_grant.site is not null then gl.provider_id::text end as "sourceOrder",
            gc.request#>>'{Quote,Actor,UID}' as "executionUid",
            gc.provider_id::text as "targetOrder", null::text as "targetRound",
            case when gc.debit_ledger is not null then round(extract(epoch from
              ((gc.receipt#>>'{Proof,AcceptedAt}')::timestamptz-(gl.receipt#>>'{Proof,AcceptedAt}')::timestamptz))*1000)::bigint end as latency,
            concat_ws(' ',gc.client_id,l.id,s.id,s.user_id,gc.provider_id,gc.request#>>'{Quote,Cell,Symbol}',
                case when lead_grant.site is not null then concat_ws(' ',l.user_id,gl.provider_id) end) as search
            SQL);
    }

    private function gridLeadOrders(array $owners, Builder $q): Builder
    {
        $counts = $this->gridCopies(ApplicationOwnerQuery::subscriptions($this->projects($owners)))
            ->selectRaw(<<<'SQL'
                gc.source_id,
                count(gc.debit_ledger)::int as accepted,
                count(*) filter (where gc.state in ('SKIPPED','REJECTED'))::int as skipped,
                count(*) filter (where gc.debit_ledger is null and gc.state not in ('SKIPPED','REJECTED'))::int as pending
                SQL)->groupBy('l.id','o.owner_type','o.owner_name','o.owner_id','gc.source_id');

        return $this->gridSources($q)
            ->leftJoinSub($counts, 'd', 'd.source_id', '=', 'gl.client_id')
            ->selectRaw(<<<'SQL'
                concat(gl.request#>>'{Quote,Cell,Symbol}',' ',gl.request#>>'{Quote,Cell,Low}','–',gl.request#>>'{Quote,Cell,High}') as "gridCell",
                'grid:'||gl.client_id as id, l.user_id as uid, null::bigint as seq,
                gl.request#>>'{Quote,Actor,UID}' as "executionUid",
                'ACCEPTED' as status,(gl.receipt#>>'{Proof,AcceptedAt}')::timestamptz as time,
                gl.provider_id::text as "sourceOrder",'GRID' as play,null::text as round,
                coalesce(d.accepted,0) as accepted,coalesce(d.skipped,0) as skipped,coalesce(d.pending,0) as pending,
                concat_ws(' ',gl.client_id,l.id,l.user_id,gl.provider_id,gl.request#>>'{Quote,Cell,Symbol}') as search
                SQL);
    }

    private function executions(Builder $q): Builder
    {
        return $q->join('copytrading.executions as x', 'x.subscription_id', '=', 's.id')
            ->join('copytrading.signals as g', 'g.id', '=', 'x.signal_id')
            ->whereRaw(<<<'SQL'
                g.body->>'Scope'=s.scope AND g.body->>'LeaderID'=s.leader_id AND g.body->>'Business'=s.business
                AND x.command#>>'{Follow,key,subscription_id}'=s.id AND x.command#>>'{Follow,key,project_id}'=s.leader_id
                AND x.command#>>'{Follow,key,home_site_id}'=a.home_site_id::text
                SQL);
    }

    private function leadOrders(array $owners, Builder $q): Builder
    {
        $grid = $this->gridLeadOrders($owners, clone $q);
        // Keep admissions with no executions. Never decode the provider's binary payload in PHP.
        $counts = $this->executions(ApplicationOwnerQuery::subscriptions($this->projects($owners)))
            ->selectRaw(<<<'SQL'
                x.command#>>'{Follow,event_id}' as event, g.body->>'Stream' as stream,
                g.body->>'Sequence' as sequence,
                max(x.command#>>'{Follow,source_order_id}') as source,
                max(g.body->>'Play') as play,max(g.body#>>'{Prediction,Round}') as round,
                max((g.body->>'AcceptedAt')::timestamptz) as time,
                count(*) filter(where x.state='ACCEPTED')::int as accepted,
                count(*) filter(where x.state='SKIPPED')::int as skipped,
                count(*) filter(where x.state not in ('ACCEPTED','SKIPPED'))::int as pending
                SQL)->groupBy('l.id','o.owner_type','o.owner_name','o.owner_id','event','stream','sequence');
        return $q->join('copytrading.prediction_acceptance_cursors as c', 'c.id', '=', 'l.id')
            ->whereColumn('c.home_site_id', 'a.home_site_id')
            ->join('copytrading.prediction_acceptances as p', 'p.leader_id', '=', 'l.id')
            ->leftJoinSub($counts, 'd', static fn ($j) => $j
                ->on('d.projectId', '=', 'l.id')->on('d.event', '=', 'p.event_id')
                ->on('d.stream', '=', 'p.epoch')->whereRaw('d.sequence=p.seq::text'))
            ->selectRaw(<<<'SQL'
                null::text as "gridCell",p.event_id as id, l.user_id as uid, p.seq,case when p.epoch=c.epoch then c.execution_uid::text end as "executionUid",
                'ACCEPTED' as status,d.time,d.source as "sourceOrder",d.play,d.round,
                coalesce(d.accepted,0) as accepted,coalesce(d.skipped,0) as skipped,coalesce(d.pending,0) as pending,
                concat_ws(' ',p.event_id,l.id,l.user_id,d.source,d.round) as search
                SQL)->unionAll($grid);
    }
}
