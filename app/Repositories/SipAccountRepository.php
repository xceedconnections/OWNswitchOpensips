<?php

declare(strict_types=1);

namespace Ownswitch\Repositories;

use PDO;

final class SipAccountRepository extends BaseRepository
{
    public function __construct(PDO $pdo)
    {
        parent::__construct(
            $pdo,
            'sip_accounts',
            [
                'reseller_id', 'customer_id', 'is_admin_sip', 'username', 'domain', 'ha1', 'ha1b', 'password_enc',
                'caller_id', 'caller_id_mode', 'cid_min_len', 'cid_max_len',
                'sip_host', 'connection_mode', 'sip_port', 'codecs', 'disallow', 'nat', 'directmedia', 'qualify',
                'routing_plan_id', 'dtmfmode', 'dtmf_pass', 'insecure', 'peer_type', 'allowtransfer',
                'max_channels', 'max_cps', 'max_call_duration', 'rate_cap', 'rate_cap_type', 'rounding_method', 'dst_format', 'dst_prefix_map', 'dnc_group_id', 'callerid_group_id',
                'stir_certificate_id', 'stir_attestation',
                'media_policy', 'status', 'notes', 'password_changed_at',
            ],
            'owned',
            ['username', 'caller_id'],
            ['id', 'username', 'sip_host', 'media_policy', 'max_channels', 'max_cps', 'max_call_duration', 'status', 'created_at']
        );
    }

    /** @return array<string,mixed>|null */
    public function findByUsername(string $username, string $domain): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM sip_accounts WHERE username = ? AND domain = ? LIMIT 1');
        $st->execute([$username, $domain]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    /**
     * Hide System Tools Admin SIP rows from the normal SIP Users CRUD.
     *
     * @param array<string,mixed> $filters
     * @return array{0:string,1:list<mixed>}
     */
    protected function buildWhere(\Ownswitch\Support\TenantScope $scope, array $filters, ?string $search): array
    {
        [$sql, $params] = parent::buildWhere($scope, $filters, $search);
        if (!isset($filters['is_admin_sip'])) {
            $sql .= ' AND COALESCE(is_admin_sip, 0) = 0';
        }
        return [$sql, $params];
    }
}
