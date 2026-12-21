<?php

declare(strict_types=1);

namespace SixMm\Shared\CopyTrading;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

final class ApplicationReadService
{
    private const SORT = [
        'id' => 'id', 'uid' => 'user_id', 'ownerType' => 'owner_type', 'ownerName' => 'owner_name',
        'attempt' => 'number', 'business' => 'business_label', 'check' => 'check_label',
        'method' => 'method_label', 'status' => 'state_label', 'submitted' => 'submitted_at',
        'processed' => 'reviewed_at', 'operator' => 'reviewer',
    ];

    public function __construct(private ConnectionInterface $connection)
    {
    }

    /**
     * Each owner is an authenticated host directory entry: homeSiteId, agentId, ownerId, ownerType, ownerName.
     * White-label direct customers have agentId zero. Unknown historical ownership never matches.
     * Dates refer to the connection's PostgreSQL time zone, also used for displayed timestamps.
     */
    public function paginate(
        array $owners,
        array $filters = [],
        int $page = 1,
        int $pageSize = 20,
        string $sortKey = 'submitted',
        string $sortOrder = 'desc'
    ): array {
        if ($page < 1 || $pageSize < 1 || $pageSize > 100 || $page - 1 > intdiv(PHP_INT_MAX, $pageSize)) {
            throw new InvalidArgumentException('Invalid application pagination.');
        }
        if (!$owners) {
            return ['rows' => [], 'total' => 0];
        }
        $query = $this->scoped($owners);
        foreach (['uid' => 'user_id', 'ownerType' => 'owner_type',
            'business' => 'business_label', 'status' => 'state_label', 'method' => 'method_label'] as $filter => $column) {
            if (isset($filters[$filter]) && $filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }
        if (isset($filters['check']) && $filters['check'] !== '') {
            $query->where('check_label', ['全部符合' => '通过', '不符合' => '未通过'][$filters['check']] ?? $filters['check']);
        }
        if (!empty($filters['ownerName'])) {
            $query->whereRaw('strpos(lower(owner_name), lower(?)) > 0', [trim($filters['ownerName'])]);
        }
        $keyword = trim($filters['keyword'] ?? '');
        if ($keyword !== '') {
            // strpos treats SQL wildcard characters as literal search terms.
            $query->whereRaw('(strpos(lower(id), lower(?)) > 0 or strpos(lower(user_id), lower(?)) > 0)', [$keyword, $keyword]);
        }
        foreach ([0, 1] as $index) {
            $date = $filters['date'][$index] ?? '';
            if ($date === '') {
                continue;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                throw new InvalidArgumentException('Invalid submission date.');
            }
            $query->whereRaw($index === 0 ? 'submitted_at >= ?::date' : 'submitted_at < (?::date + 1)', [$date]);
        }

        $total = $query->count();
        $sort = self::SORT[$sortKey] ?? 'submitted_at';
        $direction = isset(self::SORT[$sortKey]) && strtolower($sortOrder) === 'asc' ? 'asc' : 'desc';
        $rows = $query->orderByRaw("$sort $direction nulls last")->orderBy('id')->forPage($page, $pageSize)->get();
        return ['rows' => $rows->map(fn ($row) => $this->application($row, false))->all(), 'total' => $total];
    }

    public function detail(array $owners, string $applicationId): ?array
    {
        if (!$owners || $applicationId === '') {
            return null;
        }
        $row = $this->scoped($owners, true)->where('id', $applicationId)->first();
        if ($row === null) {
            return null;
        }
        $detail = $this->application($row, true);
        $detail['authorized'] = ApplicationApprovalSnapshot::ready($row)
            && $row->live_platform_cancel === '' && $row->live_merchant_cancel === '';
        $detail['note'] = $row->internal_note;
        $detail['homeSiteId'] = (string) $row->home_site_id;
        $detail['agentId'] = (string) $row->agent_id;
        $detail += $this->openingReceipt($row);
        $detail['history'] = $this->scoped($owners)->where('leader_id', $row->leader_id)
            ->where('home_site_id', $row->home_site_id)->where('agent_id', $row->agent_id)
            ->where('number', '<=', $row->number)->whereNotNull('reviewed_at')
            ->orderByDesc('number')->get(['processed as time', 'state_label as status', 'method_label as method', 'reason as note'])
            ->map(static fn ($entry) => (array) $entry)->all();
        return $detail;
    }

    private function openingReceipt(object $row): array
    {
        // A reapproval may point to the original LEAD receipt. Follow one verified link only.
        $source = $row->reused_lead_application_id ?? $row->id;
        $opening = $this->connection->table('copytrading.account_operations')
            ->when($source !== $row->id, fn ($q) => $q->whereExists(fn ($q) => $q
                ->from('copytrading.applications as src')
                ->where(['src.id' => $source, 'src.state' => 'APPROVED', 'src.leader_id' => $row->leader_id,
                    'src.scope' => $row->scope, 'src.business' => $row->business, 'src.user_id' => $row->user_id,
                    'src.home_site_id' => $row->home_site_id, 'src.agent_id' => $row->agent_id])
                ->whereNull('src.reused_lead_application_id')))
            ->where('id', 'user-opening:LEAD:' . $source)
            ->whereRaw("spec->>'Scope' = ? and spec->>'Subject' = ?", [$row->scope, $row->user_id])
            ->whereRaw("spec->>'Home' = ? and spec->>'Agent' = ?", [(string) $row->home_site_id, (string) $row->agent_id])
            ->whereRaw("spec->'Command'->>'Purpose' = 'LEAD' and spec->'Command'->>'BusinessKey' = ?", [$source])
            ->selectRaw("state, result->>'OwnerUserID' as subject, result->>'ExecutionUserID' as execution_uid, result->>'RelationID' as relation_id")
            ->first();
        $confirmed = $opening && $opening->state === 'SUCCEEDED' && $opening->subject === $row->user_id
            && ctype_digit((string) $opening->execution_uid) && (int) $opening->execution_uid > 0
            && $opening->execution_uid !== $row->user_id && ctype_digit((string) $opening->relation_id) && (int) $opening->relation_id > 0;
        return [
            'openingStatus' => $confirmed ? 'SUCCEEDED' : (($opening->state ?? null) === 'SUBMITTING' ? 'SUBMITTING' : null),
            'executionUserId' => $confirmed ? $opening->execution_uid : null,
            'openingRelationId' => $confirmed ? $opening->relation_id : null,
        ];
    }

    private function scoped(array $owners, bool $withReviewFacts = false): Builder
    {
        $base = ApplicationOwnerQuery::scoped($this->connection, $owners)
            ->select(['a.id', 'a.scope', 'a.home_site_id', 'a.agent_id', 'a.user_id', 'l.id as leader_id', 'a.number', 'a.assessment',
                'a.submitted_at', 'a.reviewed_at', 'a.rule_id', 'a.reason', 'a.reviewer',
                'o.owner_id', 'o.owner_type', 'o.owner_name'])
            ->selectRaw("case a.business when 'CONTRACT' then '合约' when 'PREDICTION' then '预测' else a.business end as business_label")
            ->selectRaw("case a.state when 'PENDING' then '待人工审核' when 'APPROVED' then '已通过' when 'REJECTED' then '未通过' when 'WITHDRAWN' then '已撤回' end as state_label")
            ->selectRaw("case when a.method in ('MANUAL','AWAIT_MANUAL') then '人工' when a.method = 'AUTO' then '自动' when a.method = 'LEGACY_UNKNOWN' then '历史未留存' else a.method end as method_label")
            ->selectRaw("case a.assessment->>'Passed' when 'true' then '通过' when 'false' then '未通过' else '历史未留存' end as check_label")
            ->selectRaw("to_char(a.submitted_at, 'YYYY-MM-DD HH24:MI:SS') as submitted, to_char(a.reviewed_at, 'YYYY-MM-DD HH24:MI:SS') as processed");

        if ($withReviewFacts) {
            ApplicationApprovalSnapshot::select($base)->addSelect('a.internal_note', 'a.reused_lead_application_id', 'a.business');
        }
        return $this->connection->query()->fromSub($base, 'applications');
    }

    private function application(object $row, bool $detail): array
    {
        $assessment = $row->assessment === null ? [] : json_decode($row->assessment, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        $facts = $assessment['Facts'] ?? [];
        $registeredDays = null;
        if (isset($facts['RegisteredAt'], $assessment['CheckedAt'])) {
            $registered = new DateTimeImmutable($facts['RegisteredAt']);
            $checked = new DateTimeImmutable($assessment['CheckedAt']);
            $utc = new DateTimeZone('UTC');
            $registeredDays = $registered->setTimezone($utc)->diff($checked->setTimezone($utc))->days;
        }
        $result = [
            'id' => $row->id, 'uid' => $row->user_id, 'leaderId' => $row->leader_id, 'scope' => $row->scope,
            'ownerId' => $row->owner_id, 'ownerType' => $row->owner_type, 'ownerName' => $row->owner_name,
            'nickname' => '', 'business' => $row->business_label, 'attempt' => (int) $row->number,
            'accountActive' => null, 'ruleId' => $row->rule_id, 'ruleVersion' => null, 'status' => $row->state_label,
            'registeredDays' => $registeredDays, 'trades' => $facts['ClosedOrders'] ?? null,
            'check' => $row->check_label, 'method' => $row->method_label, 'submitted' => $row->submitted ?? '',
            'processed' => $row->processed ?? '', 'operator' => $row->reviewer, 'reason' => $row->reason,
            'note' => '', 'historical' => $row->check_label === '历史未留存', 'authorized' => false,
        ];
        if ($detail) {
            $result['checks'] = $this->checks($assessment, $registeredDays);
        }
        return $result;
    }

    private function checks(array $assessment, ?int $registeredDays): array
    {
        $rules = $assessment['Rules'] ?? [];
        $facts = $assessment['Facts'] ?? [];
        $reasons = $assessment['Reasons'] ?? [];
        $checks = [];
        foreach ([
            ['MinRegistrationDays', '注册天数', $registeredDays, '≥', ['REGISTRATION_MISSING','REGISTRATION_TOO_RECENT']],
            ['MinTradingDays', '交易天数', $facts['TradingDays'] ?? null, '≥', ['TRADING_DAYS_MISSING','TRADING_DAYS_BELOW_MINIMUM']],
            ['MinClosedOrders', '平仓订单数', $facts['ClosedOrders'] ?? null, '≥', ['CLOSED_ORDERS_MISSING','CLOSED_ORDERS_BELOW_MINIMUM']],
            ['MaxDrawdown', '最大回撤（比例）', $facts['MaxDrawdown'] ?? null, '≤', ['DRAWDOWN_MISSING','DRAWDOWN_ABOVE_MAXIMUM']],
        ] as [$key, $item, $actual, $operator, $failures]) {
            if (isset($rules[$key])) {
                $checks[] = [
                    'item' => $item, 'requirement' => $operator . ' ' . $rules[$key],
                    'actual' => $actual === null ? '无数据' : (string) $actual,
                    'result' => array_intersect($failures, $reasons) ? '未通过' : '通过',
                ];
            }
        }
        return $checks;
    }
}
