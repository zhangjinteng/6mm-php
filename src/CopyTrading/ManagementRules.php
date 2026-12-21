<?php

declare(strict_types=1);

namespace SixMm\Shared\CopyTrading;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;

/** Edit only fields consumed by the service. Keep the existing immutable snapshot format. */
final class ManagementRules
{
    private array $current = [];
    private array $pending = [];
    private DateTimeImmutable $now;
    private string $version;

    public function __construct(
        private ConnectionInterface $db,
        private string $scope,
        private string $business,
        private bool $platform
    ) {
        // One statement for bounds, policies and pending versions, including the shared scope limit.
        $rows = $db->select(<<<'SQL'
            WITH versions AS (
                SELECT id, kind, effective_at, body FROM copytrading.rule_versions
                  WHERE scope=? AND (business=? OR (business='' AND kind='SCOPE'))
                UNION ALL
                SELECT id,'policy.'||grade,effective_at,body FROM copytrading.policies
                  WHERE scope=? AND business=?
            ), timed AS (
                SELECT *,effective_at>statement_timestamp() AS scheduled FROM versions
            )
            SELECT DISTINCT ON (kind,scheduled) *, statement_timestamp() AS observed FROM timed
             ORDER BY kind,scheduled,CASE WHEN scheduled THEN effective_at END, effective_at DESC
            SQL, [$scope, $business, $scope, $business]);
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = $row->id;
            $body = json_decode($row->body, true, 32, JSON_THROW_ON_ERROR);
            if ($row->scheduled) {
                $this->pending[$row->kind] = $body;
            } else {
                $this->current[$row->kind] = $body;
            }
        }
        if (!isset($this->current['PLATFORM'])) {
            throw new ApplicationReviewException(409, '该业务尚未初始化平台规则');
        }
        $this->now = (new DateTimeImmutable($rows[0]->observed))->setTimezone(new DateTimeZone('Asia/Shanghai'));
        $this->version = hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR));
    }

    private function check(bool $ok): void
    {
        if (!$ok) {
            throw new ApplicationReviewException(422, '请核对配置范围、最小单位和评级顺序');
        }
    }

    private static function plain(BigDecimal $number): string
    {
        $v = (string) $number;
        return str_contains($v, '.') ? rtrim(rtrim($v, '0'), '.') : $v;
    }

    private static function percent(string $value): string
    {
        return self::plain(BigDecimal::of($value)->multipliedBy(100));
    }

    public function form(string $view): array
    {
        $p = $this->current['PLATFORM'];
        $scope = $this->current['SCOPE'] ?? [];
        $sections = [];
        $add = function (string $id, array $values, array $kinds, array $bounds = [], bool $next = false) use (&$sections, $p) {
            $pending = array_intersect_key($this->pending, array_flip(array_merge($kinds, ['PLATFORM'])));
            $sections[] = [
                'id' => $id, 'values' => $values, 'bounds' => $bounds, 'nextDay' => $next,
                'writable' => !$pending && ($this->platform || ($id !== 'capacity' && $p['MerchantCanConfigure'])),
                'pending' => $pending ? reset($pending)['EffectiveAt'] : null,
            ];
        };
        $floor = $p['Funding'] ?? ['LeadMinimum' => $p['Minimum'], 'FollowMinimum' => $p['Minimum']];
        if ($view === 'copy-rules' && $this->platform) {
            $add('business', ['Enabled' => $scope['Enabled'] ?? true, 'MaxLeaders' => $scope['MaxLeaders'] ?? null,
                'InsufficientDays' => $scope['InsufficientDays'] ?? null,
                'MerchantCanConfigure' => $p['MerchantCanConfigure'], 'MinReapplyDays' => $p['MinReapplyDays'],
                'MaxReapplyDays' => $p['MaxReapplyDays']] + $floor, ['SCOPE','PLATFORM']);
        } elseif ($view === 'copy-application-settings') {
            $a = $this->current['APPLICATION'] ?? [];
            $rules = ($a['Admission'] ?? []) + ['Enabled' => true, 'ManualReview' => true, 'WindowDays' => 0,
                'MinRegistrationDays' => null,'MinTradingDays' => null,'MinClosedOrders' => null,'MaxDrawdown' => null];
            if (isset($rules['MaxDrawdown'])) {
                $rules['MaxDrawdown'] = self::percent($rules['MaxDrawdown']);
            }
            $add('application', ['ReapplyDays' => $a['ReapplyDays'] ?? null] + $rules, ['APPLICATION'],
                ['MinReapplyDays' => $p['MinReapplyDays'], 'MaxReapplyDays' => $p['MaxReapplyDays']]);
            $add('funding', $this->current['FUNDING']['Minimums'] ?? ['LeadMinimum'=>null,'FollowMinimum'=>null],
                ['FUNDING'], $floor + ['Unit' => $p['Unit']]);
        } elseif ($view === 'copy-grade-settings') {
            $limits = ['InactiveDays' => $p['InactiveDays'] ?? null];
            $rating = $p['PredictionRating'] ?? null;
            if ($rating) {
                $limits['DowngradeDays'] = $rating['DowngradeDays'];
            }
            $grades = $rating ? array_column($rating['Levels'], 'Grade') : array_keys($p['Grades']);
            foreach ($grades as $index => $grade) {
                $bound = $p['Grades'][$grade];
                $limits["cap.$grade"] = self::percent($bound['Rate']);
                if (!isset($p['SeatRules'])) {
                    $limits["seats.$grade"] = $bound['Seats'];
                }
                if ($rating) {
                    foreach (['SettledStake','Equity','Followers'] as $field) {
                        $limits[$field.'.'.$grade] = $rating['Levels'][$index][$field];
                    }
                }
            }
            if ($this->platform) {
                $add('limits', $limits, ['PLATFORM'], [], true);
            }
            $capacity = $p['SeatRules'] ?? null;
            if ($this->business === 'PREDICTION' && ($this->platform || $capacity)) {
                $fields = [];
                for ($i = 1; $i <= 6; ++$i) {
                    $fields["Start.$i"] = $capacity['Tiers'][$i - 1]['Start'] ?? null;
                    $fields["Base.$i"] = $capacity['Tiers'][$i - 1]['Seats'] ?? null;
                }
                foreach ($grades as $grade) {
                    $fields["Bonus.$grade"] = $capacity['Bonus'][$grade] ?? null;
                }
                $add('capacity', $fields, ['PLATFORM'], [], true);
            }
            foreach ($grades as $grade) {
                $id = 'policy.'.$grade;
                $policy = $this->current[$id] ?? [];
                $add($id, [
                    'Rate' => isset($policy['Rate']) ? self::percent($policy['Rate']) : null,
                    'Minimum' => $policy['Minimum'] ?? null,
                ] + ($capacity ? [] : ['MaxSeats' => $policy['MaxSeats'] ?? null]), [$id], [
                    'cap' => $limits["cap.$grade"], 'Unit' => $p['Unit'], 'Minimum' => $p['Minimum'],
                ] + ($capacity ? [] : ['seats' => $limits["seats.$grade"]]), true);
            }
        }
        return ['sections' => $sections, 'version' => $this->version];
    }

    private function parse(string $field, mixed $value): mixed
    {
        $key = explode('.', $field, 2)[0];
        if (in_array($key, ['Enabled','ManualReview','MerchantCanConfigure'], true)) {
            $this->check(is_bool($value));
            return $value;
        }
        if (($value === null || $value === '') && in_array($key,
            ['MinRegistrationDays','MinTradingDays','MinClosedOrders','MaxDrawdown','InsufficientDays','InactiveDays'], true)) {
            return null;
        }
        $this->check(is_int($value) || is_string($value));
        $value = (string) $value;
        $this->check(preg_match('/^[0-9]{1,18}(?:\.[0-9]{1,18})?$/D', $value) === 1);
        $n = BigDecimal::of($value);
        if (in_array($key, ['Rate','cap','MaxDrawdown'], true)) {
            $this->check($n->isLessThanOrEqualTo($key === 'MaxDrawdown' ? 100 : 20));
            if ($key === 'cap') {
                $this->check($n->remainder('0.1')->isZero());
            }
            return self::plain($n->multipliedBy('0.01'));
        }
        if ($key === 'Start') {
            $this->check($n->isLessThanOrEqualTo(100000000) && $n->remainder('0.01')->isZero());
            return self::plain($n);
        }
        if (in_array($key, ['Minimum','LeadMinimum','FollowMinimum','SettledStake','Equity'], true)) {
            if (!in_array($key, ['SettledStake','Equity'], true)) {
                $this->check($n->isPositive() && $n->remainder($this->current['PLATFORM']['Unit'])->isZero());
            }
            return self::plain($n);
        }
        $this->check(ctype_digit($value));
        [$min,$max] = match ($key) {
            'Base','Bonus' => [0,100000],
            'MaxLeaders' => [1,100],
            'InsufficientDays','InactiveDays' => [0,365],
            'DowngradeDays' => [1,30],
            'MinReapplyDays','MaxReapplyDays','ReapplyDays','WindowDays','MinRegistrationDays','MinTradingDays' => [0,36500],
            default => [0,PHP_INT_MAX],
        };
        $this->check((int) $value >= $min && (int) $value <= $max);
        return (int) $value;
    }

    private function admission(array $a, array $p): void
    {
        $this->check($a['ReapplyDays'] >= $p['MinReapplyDays'] && $a['ReapplyDays'] <= $p['MaxReapplyDays']);
        $b = $p['Admission'] ?? [];
        $this->check((!$a['Enabled'] || ($b['Enabled'] ?? true)) &&
            ($a['ManualReview'] || !($b['ManualReview'] ?? false)) &&
            (empty($b['WindowDays']) || $a['WindowDays'] === $b['WindowDays']));
        foreach (['MinRegistrationDays','MinTradingDays','MinClosedOrders'] as $key) {
            $this->check(!isset($b[$key]) || (isset($a[$key]) && $a[$key] >= $b[$key]));
        }
        $this->check(!isset($b['MaxDrawdown']) || (isset($a['MaxDrawdown']) &&
            BigDecimal::of($a['MaxDrawdown'])->isLessThanOrEqualTo($b['MaxDrawdown'])));
        $this->check(($a['MinTradingDays'] ?? 0) <= $a['WindowDays'] && ($a['WindowDays'] > 0 ||
            (!isset($a['MinTradingDays']) && !isset($a['MinClosedOrders']) && !isset($a['MaxDrawdown']))));
    }

    private function capacity(array $values, array $platform): array
    {
        $tiers = $bonus = [];
        for ($i = 1; $i <= 6; ++$i) {
            $start = BigDecimal::of($values["Start.$i"]);
            $seats = $values["Base.$i"];
            $this->check($i === 1 ? $start->isZero() :
                ($start->isGreaterThan($tiers[$i-2]['Start']) && $seats >= $tiers[$i-2]['Seats']));
            $tiers[] = ['Start' => self::plain($start), 'Seats' => $seats];
        }
        foreach ($platform['Grades'] as $grade => $_) {
            $bonus[$grade] = $values["Bonus.$grade"];
        }
        $platform['SeatRules'] = ['Tiers' => $tiers, 'Bonus' => $bonus];
        return $platform;
    }

    private function limits(array $v, array $p): array
    {
        if ($v['InactiveDays'] !== null) {
            $p['InactiveDays'] = $v['InactiveDays'];
        } else {
            unset($p['InactiveDays']);
        }
        foreach ($p['Grades'] as $grade => $limit) {
            $p['Grades'][$grade] = ['Rate' => $v["cap.$grade"], 'Seats' => $v["seats.$grade"] ?? $limit['Seats']];
        }
        if (isset($p['PredictionRating'])) {
            $p['PredictionRating']['DowngradeDays'] = $v['DowngradeDays'];
            $last = [];
            foreach ($p['PredictionRating']['Levels'] as $i => $row) {
                $grade = $row['Grade'];
                foreach (['SettledStake','Equity','Followers'] as $key) {
                    $value = $v[$key.'.'.$grade];
                    $this->check(BigDecimal::of($value)->isGreaterThanOrEqualTo($last[$key] ?? 0));
                    $last[$key] = $value;
                }
                $this->check(($last['Equity'] === '0') === ($last['Followers'] === 0));
                $p['PredictionRating']['Levels'][$i] = ['Grade' => $grade] + $last;
            }
        }
        return $p;
    }

    public function publish(string $view, array $input, string $reference): array
    {
        $id = $input['section'] ?? null;
        $changes = $input['changes'] ?? null;
        $this->check(is_string($id) && is_array($changes) && $changes !== []);
        $form = $this->form($view);
        $section = array_column($form['sections'], null, 'id')[$id] ?? null;
        if (!$section || (!$section['writable'] && !$section['pending'])) {
            throw new ApplicationReviewException(403, '无权修改该项配置');
        }
        if (!$section['writable'] || ($input['version'] ?? null) !== $this->version) {
            throw new ApplicationReviewException(409, '配置已更新或待生效，请刷新后核对');
        }
        $this->check(!array_diff_key($changes, $section['values']));
        $v = [];
        foreach (array_replace($section['values'], $changes) as $key => $value) {
            $v[$key] = $this->parse($key, $value);
        }
        $p = $this->current['PLATFORM'];
        $writes = [];
        if ($id === 'business') {
            $this->check($v['MinReapplyDays'] <= $v['MaxReapplyDays']);
            $s = $this->current['SCOPE'] ?? [];
            if ($v['Enabled'] !== ($s['Enabled'] ?? true) || $v['MaxLeaders'] !== ($s['MaxLeaders'] ?? null)
                || $v['InsufficientDays'] !== ($s['InsufficientDays'] ?? null)) {
                $s['Enabled'] = $v['Enabled'];
                $s['MaxLeaders'] = $v['MaxLeaders'];
                if ($v['InsufficientDays'] !== null) {
                    $s['InsufficientDays'] = $v['InsufficientDays'];
                } else {
                    unset($s['InsufficientDays']);
                }
                $writes['SCOPE'] = $s;
            }
            foreach (['MerchantCanConfigure','MinReapplyDays','MaxReapplyDays'] as $key) {
                $p[$key] = $v[$key];
            }
            if (isset($changes['LeadMinimum']) || isset($changes['FollowMinimum'])) {
                $p['Funding'] = array_intersect_key($v, array_flip(['LeadMinimum','FollowMinimum']));
            }
            if ($p !== $this->current['PLATFORM']) {
                $writes['PLATFORM'] = $p;
            }
        } elseif ($id === 'application') {
            $this->admission($v, $p);
            $days = $v['ReapplyDays'];
            unset($v['ReapplyDays']);
            $writes['APPLICATION'] = ['ReapplyDays' => $days, 'Admission' => $v];
        } elseif ($id === 'funding') {
            foreach (['LeadMinimum','FollowMinimum'] as $field) {
                $this->check(BigDecimal::of($v[$field])->isGreaterThanOrEqualTo($section['bounds'][$field]));
            }
            $writes['FUNDING'] = ['Minimums' => $v];
        } elseif ($id === 'capacity') {
            $writes['PLATFORM'] = $this->capacity($v, $p);
        } elseif ($id === 'limits') {
            $writes['PLATFORM'] = $this->limits($v, $p);
        } else {
            $grade = substr($id, strlen('policy.'));
            $bound = $p['Grades'][$grade];
            if (isset($p['SeatRules'])) {
                // Preserve the old field for older readers. Dynamic admission does not use it.
                $v['MaxSeats'] = min($this->current[$id]['MaxSeats'] ?? 0, $bound['Seats']);
            }
            $this->check($v['MaxSeats'] <= $bound['Seats'] && BigDecimal::of($v['Rate'])->isLessThanOrEqualTo($bound['Rate'])
                && BigDecimal::of($v['Minimum'])->isGreaterThanOrEqualTo($p['Minimum']));
            $writes['POLICY'] = $v + ['Grade' => $grade, 'LimitsID' => '', 'Unit' => $p['Unit']];
        }
        $this->check($writes !== []);
        $at = $section['nextDay'] ? $this->now->modify('tomorrow midnight') : $this->now;
        $events = [];
        foreach ($writes as $kind => $data) {
            $ref = $events ? $reference.'-'.$kind : $reference;
            $product = $kind === 'SCOPE' ? '' : $this->business;
            $effective = $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
            $body = ['ID'=>$ref,'Scope'=>$this->scope,'Business'=>$product,'EffectiveAt'=>$effective] + $data;
            $row = ['id'=>$ref,'scope'=>$this->scope,'business'=>$product,'effective_at'=>$effective,
                'body'=>json_encode($body, JSON_THROW_ON_ERROR)];
            if ($kind === 'POLICY') {
                $this->db->table('copytrading.policies')->insert($row + ['grade'=>$grade]);
                $events[$ref] = 'POLICY_SAVED';
            } else {
                $this->db->table('copytrading.rule_versions')->insert($row + ['kind'=>$kind]);
                $events[$ref] = $kind.'_RULE_SAVED';
            }
            if ($kind === 'PLATFORM' && isset($data['PredictionRating'])) {
                $this->db->update(<<<'SQL'
                    UPDATE copytrading.leaders l SET rating_check_at=?
                    FROM copytrading.applications a WHERE l.scope=? AND l.business='PREDICTION'
                      AND l.status='APPROVED' AND NOT l.grade_locked AND l.rating_check_at IS NULL
                      AND a.id=l.application_id AND a.scope=l.scope AND a.leader_id=l.id
                      AND a.business=l.business AND a.user_id=l.user_id
                      AND a.state='APPROVED' AND a.reviewed_at IS NOT NULL
                    SQL, [$this->now->modify('tomorrow midnight')->format(DATE_ATOM), $this->scope]);
            }
        }
        return $events;
    }
}
