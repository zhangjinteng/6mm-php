<?php

declare(strict_types=1);

namespace SixMm\Shared\CopyTrading;

use Illuminate\Database\Query\Builder;

/** Persisted application readiness. The host must additionally authorize the operator and check the current user. */
final class ApplicationApprovalSnapshot
{
    public static function select(Builder $query): Builder
    {
        return $query->addSelect([
            'a.state as approval_state', 'a.id as approval_id', 'l.application_id as current_application_id',
            'a.rule_id as application_rule', 'a.limits_id as application_limits',
            'a.qualification_version as applied_version', 'l.qualification_version as live_version',
            'a.platform_cancel_id as applied_platform_cancel', 'l.platform_cancel_id as live_platform_cancel',
            'a.merchant_cancel_id as applied_merchant_cancel', 'l.merchant_cancel_id as live_merchant_cancel',
            'a.user_id as applicant_id', 'a.home_site_id as applicant_site', 'a.agent_id as applicant_agent',
            'a.owner_context', 'a.opening_checked_at',
        ])->selectRaw("a.assessment->>'Passed' as admission_passed");
    }

    public static function ready(object $row): bool
    {
        if ($row->approval_state !== 'PENDING' || $row->approval_id !== $row->current_application_id ||
            $row->application_rule === '' || $row->application_limits === '' || $row->admission_passed !== 'true' ||
            $row->applied_version !== $row->live_version || $row->applied_platform_cancel !== $row->live_platform_cancel ||
            $row->applied_merchant_cancel !== $row->live_merchant_cancel || $row->opening_checked_at === null) {
            return false;
        }

        // Go resumes opening with this exact User owner, including the original identity version.
        $owner = json_decode($row->owner_context ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        foreach (['TenantID', 'EntrySiteID', 'HomeSiteID', 'UserID', 'ProfileVersion', 'UserType'] as $key) {
            if (!is_int($owner[$key] ?? null) || $owner[$key] <= 0) {
                return false;
            }
        }
        return is_int($owner['AgentID'] ?? null) && is_string($owner['EntryMode'] ?? null)
            && preg_match('/^[!-~]+$/D', $owner['EntryMode']) === 1 && (string) $owner['UserID'] === $row->applicant_id
            && (string) $owner['HomeSiteID'] === (string) $row->applicant_site
            && (string) $owner['AgentID'] === (string) $row->applicant_agent;
    }
}
