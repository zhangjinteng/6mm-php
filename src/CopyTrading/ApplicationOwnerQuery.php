<?php

declare(strict_types=1);

namespace SixMm\Shared\CopyTrading;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use InvalidArgumentException;

/** Host-supplied directory grants. Unknown and historical ownership never match. */
final class ApplicationOwnerQuery
{
    public static function scoped(ConnectionInterface $connection, array $owners): Builder
    {
        $directory = [];
        foreach ($owners as $owner) {
            $site = (string) ($owner['homeSiteId'] ?? '');
            $agent = (string) ($owner['agentId'] ?? '');
            if ($site === '0') {
                throw new InvalidArgumentException('Application owner requires a positive home site ID.');
            }
            foreach ([$site, $agent] as $id) {
                if (!preg_match('/^(0|[1-9][0-9]{0,18})$/D', $id) ||
                    (strlen($id) === 19 && strcmp($id, '9223372036854775807') > 0)) {
                    throw new InvalidArgumentException('Invalid application owner identity.');
                }
            }
            $directory[$site . ':' . $agent] = [
                'site' => $site, 'agent' => $agent, 'owner_id' => (string) $owner['ownerId'],
                'owner_type' => $owner['ownerType'], 'owner_name' => $owner['ownerName'],
            ];
        }

        $directoryQuery = $connection->query()->fromRaw(
            'jsonb_to_recordset(?::jsonb) as d(site bigint, agent bigint, owner_id text, owner_type text, owner_name text)',
            [json_encode(array_values($directory), JSON_THROW_ON_ERROR)]
        );
        return $connection->table('copytrading.applications as a')
            ->joinSub($directoryQuery, 'o', fn (JoinClause $join) =>
                $join->on('o.site', '=', 'a.home_site_id')->on('o.agent', '=', 'a.agent_id'))
            ->join('copytrading.leaders as l', fn (JoinClause $join) => $join
                ->on('l.id', '=', 'a.leader_id')->on('l.scope', '=', 'a.scope')
                ->on('l.user_id', '=', 'a.user_id')->on('l.business', '=', 'a.business'));
    }
}
