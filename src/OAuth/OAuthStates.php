<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\OAuth;

use Elcreator\aZoho\Exceptions\OAuthException;
use Elcreator\aZoho\Support\Clock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The `state` of the server-based OAuth flow (§7.2, §29.2): 32 random bytes, base64url, stored
 * as sha256 only, bound to the manager, the connection, the data centre and the redirect URI,
 * valid for `oauth.state_ttl_seconds` and usable once. Consumption is one conditional UPDATE,
 * so two callbacks racing with the same state cannot both pass.
 */
final class OAuthStates
{
    public const TABLE = 'azoho_oauth_states';

    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly Clock $clock = new Clock(), private readonly ?string $connection = null)
    {
    }

    /** @return string the raw state, handed to Zoho in the authorize URL and never stored */
    public function create(string $connectionId, int $userId, DataCentre $dc, string $redirectUri, int $ttlSeconds): string
    {
        $state = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->clock->now();

        $this->db()->table(self::TABLE)->insert([
            'state_hash' => hash('sha256', $state),
            'connection_id' => $connectionId,
            'user_id' => $userId,
            'data_centre' => $dc->value,
            'redirect_uri' => $redirectUri,
            'expires_at' => $now->modify('+' . max(60, $ttlSeconds) . ' seconds')->format(self::FORMAT),
            'created_at' => $now->format(self::FORMAT),
        ]);

        return $state;
    }

    /**
     * Marks the state used and returns what it is bound to. An expired state is consumed too.
     *
     * @return array{connection_id: string, user_id: int, data_centre: string, redirect_uri: string}
     * @throws OAuthException STATE_INVALID, STATE_CONSUMED or STATE_EXPIRED
     */
    public function consume(string $state): array
    {
        if (preg_match('~^[A-Za-z0-9_-]{43}$~', $state) !== 1) {
            throw new OAuthException(OAuthException::STATE_INVALID, 'The OAuth state is malformed.');
        }

        $row = $this->db()->table(self::TABLE)->where('state_hash', hash('sha256', $state))->first();

        if ($row === null) {
            throw new OAuthException(OAuthException::STATE_INVALID, 'The OAuth state is unknown.');
        }

        $now = $this->clock->now()->format(self::FORMAT);
        $taken = $this->db()->table(self::TABLE)->where('id', $row->id)->whereNull('consumed_at')->update(['consumed_at' => $now]);

        if ($taken !== 1) {
            throw new OAuthException(OAuthException::STATE_CONSUMED, 'The OAuth state was used already.');
        }

        if ((string) $row->expires_at < $now) {
            throw new OAuthException(OAuthException::STATE_EXPIRED, 'The OAuth state expired.');
        }

        return [
            'connection_id' => (string) $row->connection_id,
            'user_id' => (int) $row->user_id,
            'data_centre' => (string) $row->data_centre,
            'redirect_uri' => (string) $row->redirect_uri,
        ];
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
