<?php

declare(strict_types=1);

namespace SixMm\Shared\CopyTrading;

use Illuminate\Database\ConnectionInterface;
use Ramsey\Uuid\Uuid;

final class ApplicationReviewService
{
    public function __construct(private ConnectionInterface $connection)
    {
    }

    /** The host authorizes review, derives the tenant grants and identifies the operator. */
    public function review(
        array $owners,
        string $id,
        string $actorId,
        string $authority,
        bool $approve,
        string $reason,
        string $note,
        bool $canRestore = false
    ): array {
        if (!in_array($authority, ['platform_admin', 'merchant_admin'], true) || trim($actorId) === '') {
            throw new ApplicationReviewException(403, '无审核权限');
        }
        if (trim($reason) === '' || mb_strlen($reason) > 500 || mb_strlen($note) > 500 ||
            str_contains($reason . $note, "\0") || !mb_check_encoding($reason . $note, 'UTF-8')) {
            throw new ApplicationReviewException(422, '审核意见不能为空，意见和内部备注各限 500 字');
        }
        if ($approve && $note !== '') {
            throw new ApplicationReviewException(422, '通过申请仅填写内部审核备注');
        }
        $state = $approve ? 'APPROVED' : 'REJECTED';
        $fingerprint = hash('sha256', json_encode([$authority, $id, $state, $reason, $note], JSON_THROW_ON_ERROR));
        return $this->connection->transaction(function () use ($owners, $id, $actorId, $authority, $state, $reason, $note, $canRestore, $fingerprint) {
            // Match the Go service's lock order. After a wait, read the current application under its own lock.
            $query = ApplicationOwnerQuery::scoped($this->connection, $owners)->where('a.id', $id);
            $leader = (clone $query)->lock('for update of l')->first([
                'l.id', 'l.scope', 'l.application_id', 'l.status', 'l.qualification_version',
                'l.platform_cancel_id', 'l.merchant_cancel_id',
            ]);
            if ($leader === null) {
                throw new ApplicationReviewException(404, '未找到申请记录');
            }
            $app = ApplicationApprovalSnapshot::select($query->where('a.leader_id', $leader->id))
                ->lock('for update of a')->first();
            if ($app === null) {
                throw new ApplicationReviewException(404, '未找到申请记录');
            }

            // This command is single-use for an application; replays keep the original operator and content.
            $identity = ['scope' => $leader->scope, 'user_id' => $actorId, 'request_id' => 'admin-review:' . hash('sha256', $id)];
            $prior = $this->connection->table('copytrading.requests')->where($identity)->first(['kind', 'fingerprint', 'reference']);
            if ($prior !== null) {
                if ($prior->kind !== 'ADMIN_APPLICATION_REVIEW' || $prior->reference !== $id ||
                    $prior->fingerprint !== $fingerprint || $app->approval_state !== $state) {
                    throw new ApplicationReviewException(409, '原审核请求内容不一致');
                }
                return ['id' => $id, 'status' => $state, 'outcome' => 'replayed'];
            }
            if ($app->approval_state !== 'PENDING' || $leader->application_id !== $id) {
                throw new ApplicationReviewException(409, '申请状态已变更，请刷新后重试');
            }
            if ($state === 'APPROVED') {
                $this->approve($app, $leader, $actorId, $authority, $canRestore);
            } elseif ($leader->status === 'PENDING') {
                $this->connection->table('copytrading.leaders')->where('id', $leader->id)->update(['status' => 'REJECTED']);
            }

            $this->connection->table('copytrading.applications')->where('id', $id)->update([
                'state' => $state, 'method' => 'MANUAL',
                'reason' => $state === 'REJECTED' ? $reason : '',
                'internal_note' => $state === 'APPROVED' ? $reason : $note,
                'reviewer' => $actorId, 'reviewed_at' => $this->connection->raw('statement_timestamp()'),
            ]);
            $this->connection->table('copytrading.requests')->insert($identity + [
                'kind' => 'ADMIN_APPLICATION_REVIEW', 'fingerprint' => $fingerprint, 'reference' => $id,
            ]);
            $this->audit($leader->scope, $actorId, 'APPLICATION_' . $state, $id);
            return ['id' => $id, 'status' => $state, 'outcome' => 'updated'];
        }, 3);
    }

    private function approve(object $app, object $leader, string $actor, string $authority, bool $canRestore): void
    {
        if (!ApplicationApprovalSnapshot::ready($app)) {
            throw new ApplicationReviewException(409, '申请资格、准入快照或开户身份未就绪，请刷新后核对');
        }
        $cancels = array_filter([$leader->platform_cancel_id, $leader->merchant_cancel_id], static fn ($id) => $id !== '');
        if (($leader->platform_cancel_id !== '' && $authority !== 'platform_admin') || ($cancels && !$canRestore)) {
            throw new ApplicationReviewException(403, '无权解除申请人的资格限制');
        }
        $version = (int) $leader->qualification_version;
        foreach ($cancels as $cancelId) {
            $action = 'qualification-' . Uuid::uuid4()->toString();
            $this->connection->table('copytrading.qualification_actions')->insert([
                'id' => $action, 'leader_id' => $leader->id, 'scope' => $leader->scope, 'actor' => $actor,
                'authority' => $authority, 'kind' => 'RESTORE', 'cancel_id' => $cancelId, 'reason' => 'QUALIFICATION_RESTORED_BY_APPLICATION',
                'effective_at' => $this->connection->raw('statement_timestamp()'), 'version' => ++$version,
            ]);
            $this->audit($leader->scope, $actor, 'QUALIFICATION_RESTORED_BY_APPLICATION', $action);
        }
        $this->connection->table('copytrading.leaders')->where('id', $leader->id)->update([
            'status' => 'APPROVED', 'enabled' => false, 'platform_cancel_id' => '', 'merchant_cancel_id' => '',
            'qualification_version' => $version,
        ]);
    }

    private function audit(string $scope, string $actor, string $action, string $reference): void
    {
        $this->connection->table('copytrading.audit_records')->insert(compact('scope', 'actor', 'action', 'reference'));
        $this->connection->table('copytrading.outbox_events')->insert([
            'scope' => $scope, 'reference' => $reference, 'event_type' => $action,
        ]);
    }
}
