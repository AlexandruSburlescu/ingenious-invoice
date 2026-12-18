<?php

declare(strict_types=1);

namespace Modules\Shared\Idempotency;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use JsonException;

/**
 * Database-backed store of idempotency keys.
 *
 * Who owns a key is decided by the unique (scope, key_hash) index: two simultaneous
 * requests cannot both insert it, so exactly one runs.
 */
/**
 * @phpstan-type KeyRow object{id: int, request_hash: string, status: string, locked_at: string, expires_at: string, response_status: int|string|null, response_headers: string|null, response_body: string|null}
 */
final readonly class IdempotencyKeyStore
{
    /** Keys are remembered this long, like Stripe. */
    public const int TTL_HOURS = 24;

    /** An "in progress" key older than this is from a request that died; it may be taken over. */
    public const int STALE_AFTER_SECONDS = 60;

    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    /**
     * @return array{Claim, ?StoredResponse}
     */
    public function claim(string $scope, string $key, string $requestHash): array
    {
        $now = CarbonImmutable::now('UTC');

        return $this->connection->transaction(function () use ($scope, $key, $requestHash, $now): array {
            $inserted = $this->table()->insertOrIgnore([
                'scope' => $scope,
                'key_hash' => self::hashKey($key),
                'request_hash' => $requestHash,
                'status' => 'in_progress',
                'locked_at' => $now,
                'expires_at' => $now->addHours(self::TTL_HOURS),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted === 1) {
                return [Claim::Acquired, null];
            }

            /** @var KeyRow|null $row */
            $row = $this->table()->where('scope', $scope)->where('key_hash', self::hashKey($key))->lockForUpdate()->first();

            if ($row === null || CarbonImmutable::parse($row->expires_at, 'UTC')->lessThanOrEqualTo($now)) {
                // Expired (or deleted in between): treat the key as never seen.
                $this->table()->where('scope', $scope)->where('key_hash', self::hashKey($key))->delete();

                return $this->claim($scope, $key, $requestHash);
            }

            if (! hash_equals($row->request_hash, $requestHash)) {
                return [Claim::Mismatch, null];
            }

            if ($row->status === 'completed') {
                return [Claim::Completed, $this->toResponse($row)];
            }

            if (CarbonImmutable::parse($row->locked_at, 'UTC')->addSeconds(self::STALE_AFTER_SECONDS)->lessThanOrEqualTo($now)) {
                $this->table()->where('id', $row->id)->update(['locked_at' => $now, 'updated_at' => $now]);

                return [Claim::Acquired, null];
            }

            return [Claim::InProgress, null];
        });
    }

    public function complete(string $scope, string $key, StoredResponse $response): void
    {
        $this->table()->where('scope', $scope)->where('key_hash', self::hashKey($key))->update([
            'status' => 'completed',
            'response_status' => $response->status,
            'response_headers' => json_encode($response->headers, JSON_THROW_ON_ERROR),
            'response_body' => $response->body,
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    /**
     * Forgets the key, so the client may retry (used after a server error).
     */
    public function release(string $scope, string $key): void
    {
        $this->table()->where('scope', $scope)->where('key_hash', self::hashKey($key))->delete();
    }

    /**
     * @return int number of expired keys removed
     */
    public function pruneExpired(): int
    {
        return $this->table()->where('expires_at', '<=', CarbonImmutable::now('UTC'))->delete();
    }

    /**
     * Keys are compared by hash: exact (case-sensitive) on every database, fixed length for the index.
     */
    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    private function table(): Builder
    {
        return $this->connection->table('idempotency_keys');
    }

    /**
     * @param  KeyRow  $row
     */
    private function toResponse(object $row): StoredResponse
    {
        try {
            /** @var array<string, string> $headers */
            $headers = json_decode((string) $row->response_headers, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $headers = [];
        }

        return new StoredResponse((int) $row->response_status, $headers, (string) $row->response_body);
    }
}
