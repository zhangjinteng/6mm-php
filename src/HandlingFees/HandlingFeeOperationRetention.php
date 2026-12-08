<?php
declare(strict_types=1);

namespace SixMm\Shared\HandlingFees;

final class HandlingFeeOperationRetention
{
    public static function requestIssuedAt(string $requestId): ?int
    {
        if (!preg_match('/^fee-([0-9]{13})-[A-Za-z0-9_-]{16,44}$/D', $requestId, $match)) return null;

        // Round client milliseconds up to the journal clock's second precision.
        return intdiv((int) $match[1] + 999, 1000);
    }

    public static function apply(array $operation, int $now): array
    {
        $finished = $operation['status'] === 'rejected'
            || ($operation['status'] === 'applied' && !empty($operation['vip_recalculated_at']));
        if ($finished) {
            // Keep the receipt until the request can no longer start a new command.
            $operation['completed_at'] ??= gmdate('Y-m-d H:i:s', $now);
            $operation['expires_at'] ??= max($now, self::requestIssuedAt($operation['request_id']) ?? $now)
                + HandlingFeeOperationStore::RETENTION_SECONDS;
        } else {
            unset($operation['completed_at'], $operation['expires_at']);
        }
        $operation['updated_at'] = gmdate('Y-m-d H:i:s', $now);
        return $operation;
    }
}
