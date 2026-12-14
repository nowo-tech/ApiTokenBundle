<?php

declare(strict_types=1);

namespace Nowo\ApiTokenBundle\Infrastructure\Persistence;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Exception;
use JsonException;
use LogicException;
use Nowo\ApiTokenBundle\Contract\Exception\ApiTokenConflictException;
use Nowo\ApiTokenBundle\Contract\Exception\InvalidApiTokenArgumentException;
use Nowo\ApiTokenBundle\Contract\LookupId;
use Nowo\ApiTokenBundle\Contract\OwnerRef;
use Nowo\ApiTokenBundle\Contract\TokenId;
use Nowo\ApiTokenBundle\Domain\ApiToken;
use Nowo\ApiTokenBundle\Domain\ApiTokenStoreInterface;
use Nowo\ApiTokenBundle\Domain\LookupIdTakenException;
use Nowo\ApiTokenBundle\Infrastructure\Doctrine\ApiTokenMetadataListener;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\TransientFailureClassifier;
use Nowo\TransactionDoctrine\TransientFailureKind;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_key_exists;
use function implode;
use function is_array;
use function is_int;
use function is_numeric;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Default {@see ApiTokenStoreInterface}: plain DBAL on the connection of `doctrine.entity_manager` (contract §5.4).
 *
 * - Never flushes an EntityManager and never hydrates a managed entity: rows become {@see ApiToken} objects by hand.
 * - Writes run in a transaction opened and closed in the same call, through transaction-doctrine's
 *   {@see DoctrineTransactionRunner} on the connection (savepoint-aware repair after a nested failure, REQ-RUNTIME-003
 *   rule 3); inside a host transaction they join it and the after-commit work waits for the host's commit
 *   ({@see AfterCommitQueue}); it then runs at the next safe point at nesting level 0: the store's next unit of work,
 *   or the request / command / message boundary at the latest (audit ZJM: never inside the driver commit).
 * - Lock conflicts are replayed up to `$attempts` times when the store opened the transaction (never inside a host
 *   transaction), then thrown as {@see ApiTokenConflictException}; on PostgreSQL a transaction the store opens gets
 *   `SET LOCAL lock_timeout` (rule 9).
 * - Reads, and writes outside a host transaction, retry once when the connection was lost between requests.
 * - Times are stored and read as UTC. Every owner-scoped result is re-checked in PHP (`===`, audit LQ).
 * - No query compares the secret hash.
 *
 * Stateless (worker mode): the connection is resolved per call.
 */
final readonly class DbalApiTokenStore implements ApiTokenStoreInterface
{
    private const COLUMNS = 'id, lookup_id, secret_hash, hash_version, owner_type, owner_id, name, grants, reach_everything, reach, created_at, expires_at, last_used_at, created_via, legacy_hash';

    private string $table;

    private string $lockTable;

    private TransientFailureClassifier $classifier;

    /**
     * @param string $entityManager `doctrine.entity_manager` (falls back to a DBAL connection of that name)
     * @param string $tablePrefix `doctrine.table_prefix`
     * @param int $attempts `concurrency.attempts`: tries of a unit the store opened, on lock conflicts (1 = no replay)
     * @param int $lockTimeoutMs `concurrency.lock_timeout_ms`: PostgreSQL `lock_timeout` of a transaction the store opens (0 = server default)
     * @param int $retryAfterSeconds `conflict_response.retry_after`: the hint carried by the conflict
     */
    public function __construct(
        private ManagerRegistry $registry,
        private AfterCommitQueue $afterCommit,
        private string $entityManager = 'default',
        string $tablePrefix = 'nowo_',
        private ?LoggerInterface $logger = null,
        private int $attempts = 3,
        private int $lockTimeoutMs = 5000,
        private int $retryAfterSeconds = 1,
    ) {
        $this->table      = $tablePrefix . ApiTokenMetadataListener::TABLE;
        $this->lockTable  = $tablePrefix . ApiTokenMetadataListener::LOCK_TABLE;
        $this->classifier = new TransientFailureClassifier();
    }

    /**
     * {@inheritDoc}
     */
    public function transactional(Closure $work, ?Closure $afterCommit = null): mixed
    {
        $connection = $this->connection();
        $this->drainAtLevelZero($connection);
        $joined = $connection->isTransactionActive();
        $result = $joined ? $this->unit($connection, $work, 1) : $this->retrying($connection, fn (Connection $c): mixed => $this->unit($c, $work, $this->attempts));
        if ($afterCommit instanceof Closure) {
            $then = static function () use ($afterCommit, $result): void {
                $afterCommit($result);
            };
            $native = $joined ? $connection->getNativeConnection() : null;
            if (is_object($native) && $connection->isTransactionActive()) {
                $this->afterCommit->hold($native, $then, $connection->getTransactionNestingLevel());
            } else {
                // Behind the ready work, run at level 0 in order (also when this call comes from a listener while the
                // queue drains).
                $this->afterCommit->defer($then);
            }
        }
        $this->drainAtLevelZero($connection);

        return $result;
    }

    /**
     * A safe point (audit ZJM): with the connection at nesting level 0, work made ready by an earlier host commit runs
     * now. Never inside a transaction, so never inside the driver commit.
     */
    private function drainAtLevelZero(Connection $connection): void
    {
        if (!$connection->isTransactionActive()) {
            $this->afterCommit->drain();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function lockOwner(OwnerRef $owner): void
    {
        $connection = $this->connection();
        if (!$connection->isTransactionActive()) {
            throw new LogicException('nowo_api_token: lockOwner() must run inside transactional().');
        }
        $update = sprintf('UPDATE %s SET version = version + 1 WHERE owner_type = ? AND owner_id = ?', $this->lockTable);
        $params = [$owner->type, $owner->id];
        if ((int) $connection->executeStatement($update, $params) > 0) {
            return;
        }
        try {
            // A savepoint: on PostgreSQL a unique violation would otherwise abort the whole transaction.
            $connection->transactional(fn (Connection $c): int|string => $c->insert($this->lockTable, ['owner_type' => $owner->type, 'owner_id' => $owner->id, 'version' => 1], ['version' => ParameterType::INTEGER]));

            return;
        } catch (UniqueConstraintViolationException) {
            // Another caller created the row first (or a stored id differs only in trailing spaces on MySQL, which
            // shares the row: the lock is merely broader). Its UPDATE waits for that caller's commit.
        }
        if ((int) $connection->executeStatement($update, $params) === 0) {
            throw new LogicException('nowo_api_token: the owner lock row could not be taken.');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function insert(ApiToken $token): void
    {
        try {
            $this->connection()->insert($this->table, [
                'id'               => $token->id()->value,
                'lookup_id'        => $token->lookupId()->value,
                'secret_hash'      => $token->secretHash(),
                'hash_version'     => $token->hashVersion(),
                'owner_type'       => $token->owner()->type,
                'owner_id'         => $token->owner()->id,
                'name'             => $token->name(),
                'name_key'         => $token->nameKey(),
                'grants'           => json_encode($token->grants()->toArray(), JSON_THROW_ON_ERROR),
                'reach_everything' => $token->reach()->isEverything(),
                'reach'            => json_encode($token->reach()->storedEntries(), JSON_THROW_ON_ERROR),
                'created_at'       => $this->utc($token->createdAt()),
                'expires_at'       => $this->utc($token->expiresAt()),
                'last_used_at'     => $token->lastUsedAt() instanceof DateTimeImmutable ? $this->utc($token->lastUsedAt()) : null,
                'created_via'      => $token->createdVia(),
                'legacy_hash'      => $token->legacyHash(),
            ], [
                'hash_version'     => ParameterType::INTEGER,
                'reach_everything' => Types::BOOLEAN,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            throw new LookupIdTakenException('The lookup id, the token id or the owner\'s token name already exists.', 0, $exception);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function findById(TokenId $id): ?ApiToken
    {
        $token = $this->one('id = ?', [$id->value]);

        return $token instanceof ApiToken && $token->id()->value === $id->value ? $token : null;
    }

    /**
     * {@inheritDoc}
     */
    public function findByLookupId(LookupId $lookupId): ?ApiToken
    {
        $token = $this->one('lookup_id = ?', [$lookupId->value]);

        return $token instanceof ApiToken && $token->lookupId()->value === $lookupId->value ? $token : null;
    }

    /**
     * {@inheritDoc}
     */
    public function ofOwner(OwnerRef $owner, int $limit): array
    {
        return $this->ownedBy($owner, $this->many(
            sprintf('SELECT %s FROM %s WHERE owner_type = ? AND owner_id = ? ORDER BY created_at DESC, id DESC', self::COLUMNS, $this->table),
            [$owner->type, $owner->id],
            $limit,
        ));
    }

    /**
     * {@inheritDoc}
     */
    public function countLive(OwnerRef $owner, DateTimeImmutable $now): int
    {
        $rows = $this->read(fn (Connection $c): array => $c->fetchAllAssociative(
            sprintf('SELECT owner_type, owner_id FROM %s WHERE owner_type = ? AND owner_id = ? AND expires_at > ?', $this->table),
            [$owner->type, $owner->id, $this->utc($now)],
        ));
        $count = 0;
        foreach ($rows as $row) {
            if ($row['owner_type'] === $owner->type && $row['owner_id'] === $owner->id) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * {@inheritDoc}
     */
    public function delete(TokenId $id): bool
    {
        return (int) $this->connection()->delete($this->table, ['id' => $id->value]) > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function page(?TokenId $after, int $limit, ?OwnerRef $owner = null): array
    {
        $where  = [];
        $params = [];
        if ($after instanceof TokenId) {
            $where[]  = 'id < ?';
            $params[] = $after->value;
        }
        if ($owner instanceof OwnerRef) {
            $where[]  = 'owner_type = ? AND owner_id = ?';
            $params[] = $owner->type;
            $params[] = $owner->id;
        }
        $tokens = $this->many(
            sprintf('SELECT %s FROM %s%s ORDER BY id DESC', self::COLUMNS, $this->table, $where === [] ? '' : ' WHERE ' . implode(' AND ', $where)),
            $params,
            $limit,
        );

        return $owner instanceof OwnerRef ? $this->ownedBy($owner, $tokens) : $tokens;
    }

    /**
     * {@inheritDoc}
     */
    public function expiredBatch(DateTimeImmutable $cutoff, int $limit, ?string $afterId = null): array
    {
        $sql    = sprintf('SELECT %s FROM %s WHERE expires_at < ?%s ORDER BY id ASC', self::COLUMNS, $this->table, $afterId === null ? '' : ' AND id > ?');
        $params = $afterId === null ? [$this->utc($cutoff)] : [$this->utc($cutoff), $afterId];
        $rows   = $this->read(static fn (Connection $c): array => $c->fetchAllAssociative($c->getDatabasePlatform()->modifyLimitQuery($sql, $limit), $params));
        $batch  = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            if (is_string($id)) {
                $batch[] = ['id' => $id, 'token' => $this->hydrate($row)];
            }
        }

        return $batch;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteRow(string $id): bool
    {
        return (int) $this->connection()->delete($this->table, ['id' => $id]) > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function touchLastUsed(TokenId $id, DateTimeImmutable $now, DateTimeImmutable $olderThan): bool
    {
        $connection = $this->connection();
        if ($connection->isTransactionActive()) {
            return false;
        }

        return (int) $connection->executeStatement(
            sprintf('UPDATE %s SET last_used_at = ? WHERE id = ? AND (last_used_at IS NULL OR last_used_at < ?)', $this->table),
            [$this->utc($now), $id->value, $this->utc($olderThan)],
        ) > 0;
    }

    /**
     * One write unit through the runner: a lock conflict is replayed until `$attempts` tries are spent, then thrown as
     * a `CONFLICT_001` {@see ApiTokenConflictException}; a lost savepoint with no deadlock behind it (outcome unknown)
     * as `CONFLICT_002`. Anything else (a refusal, a unique violation, a lost connection) is rethrown unchanged.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function unit(Connection $connection, Closure $work, int $attempts): mixed
    {
        $runner = DoctrineTransactionRunner::forConnection($connection, $this->retryAfterSeconds, $this->logger);
        $opened = !$connection->isTransactionActive() && $this->lockTimeoutMs > 0 && $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        $body   = $opened ? function () use ($connection, $work): mixed {
            $connection->executeStatement(sprintf("SET LOCAL lock_timeout = '%dms'", $this->lockTimeoutMs));

            return $work();
        } : $work;
        for ($attempt = 1;; ++$attempt) {
            try {
                return $runner->run($body);
            } catch (ApiTokenConflictException $conflict) {
                throw $conflict;
            } catch (TransientStorageFailure $failure) {
                $cause = $failure->getPrevious() ?? $failure;
                if ($attempt >= $attempts) {
                    throw ApiTokenConflictException::retrySafe($cause, $this->classifier->classify($cause) ?? TransientFailureKind::Retryable, $attempt, $this->retryAfterSeconds);
                }
                ($this->logger ?? new NullLogger())->info('nowo_api_token: lock conflict on attempt {attempt}, replaying the unit.', ['attempt' => $attempt, 'class' => $cause::class]);
            } catch (Throwable $failure) {
                if ($this->classifier->isCommitOutcomeUnknown($failure)) {
                    throw ApiTokenConflictException::committed($failure, TransientFailureKind::Retryable, $attempt);
                }

                throw $failure;
            }
        }
    }

    /**
     * @param list<mixed> $params
     */
    private function one(string $condition, array $params): ?ApiToken
    {
        return $this->many(sprintf('SELECT %s FROM %s WHERE %s', self::COLUMNS, $this->table, $condition), $params, 1)[0] ?? null;
    }

    /**
     * @param list<mixed> $params
     *
     * @return list<ApiToken>
     */
    private function many(string $sql, array $params, int $limit): array
    {
        $rows   = $this->read(static fn (Connection $c): array => $c->fetchAllAssociative($c->getDatabasePlatform()->modifyLimitQuery($sql, $limit), $params));
        $tokens = [];
        foreach ($rows as $row) {
            $token = $this->hydrate($row);
            if ($token instanceof ApiToken) {
                $tokens[] = $token;
            }
        }

        return $tokens;
    }

    /**
     * @param list<ApiToken> $tokens
     *
     * @return list<ApiToken>
     */
    private function ownedBy(OwnerRef $owner, array $tokens): array
    {
        $owned = [];
        foreach ($tokens as $token) {
            if ($token->owner()->equals($owner)) {
                $owned[] = $token;
            }
        }

        return $owned;
    }

    /**
     * A damaged row (invalid identifier or date) is skipped and logged: it can never authenticate or be listed.
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ?ApiToken
    {
        try {
            return new ApiToken(
                $this->string($row, 'id'),
                $this->string($row, 'lookup_id'),
                $this->string($row, 'secret_hash'),
                $this->int($row, 'hash_version'),
                $this->string($row, 'owner_type'),
                $this->string($row, 'owner_id'),
                $this->string($row, 'name'),
                $this->json($row['grants'] ?? null),
                (bool) $row['reach_everything'],
                $this->json($row['reach'] ?? null),
                $this->date($this->string($row, 'created_at')),
                $this->date($this->string($row, 'expires_at')),
                is_string($row['last_used_at'] ?? null) ? $this->date($row['last_used_at']) : null,
                $this->string($row, 'created_via'),
                is_string($row['legacy_hash'] ?? null) ? $row['legacy_hash'] : null,
            );
        } catch (InvalidApiTokenArgumentException|LogicException $exception) {
            ($this->logger ?? new NullLogger())->warning('nowo_api_token: skipped a damaged token row: {message}', ['message' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * @template T
     *
     * @param Closure(Connection): T $operation
     *
     * @return T
     */
    private function read(Closure $operation): mixed
    {
        return $this->retrying($this->connection(), $operation);
    }

    /**
     * Runs the operation, and once more on a fresh connection when the first try lost the connection.
     *
     * @template T
     *
     * @param Closure(Connection): T $operation
     *
     * @return T
     */
    private function retrying(Connection $connection, Closure $operation): mixed
    {
        try {
            return $operation($connection);
        } catch (ConnectionLost $exception) {
            if ($connection->isTransactionActive()) {
                throw $exception;
            }
            ($this->logger ?? new NullLogger())->info('nowo_api_token: database connection lost, reconnecting once.');
            $connection->close();

            return $operation($connection);
        }
    }

    private function connection(): Connection
    {
        if (array_key_exists($this->entityManager, $this->registry->getManagerNames())) {
            $manager = $this->registry->getManager($this->entityManager);
            if ($manager instanceof EntityManagerInterface) {
                return $manager->getConnection();
            }
        }
        $connection = $this->registry->getConnection($this->entityManager);
        if (!$connection instanceof Connection) {
            throw new LogicException(sprintf('nowo_api_token.doctrine.entity_manager "%s" names neither an ORM entity manager nor a DBAL connection.', $this->entityManager));
        }

        return $connection;
    }

    private function utc(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format($this->connection()->getDatabasePlatform()->getDateTimeFormatString());
    }

    private function date(string $value): DateTimeImmutable
    {
        $utc    = new DateTimeZone('UTC');
        $format = $this->connection()->getDatabasePlatform()->getDateTimeFormatString();
        $date   = DateTimeImmutable::createFromFormat('!' . $format, $value, $utc);
        if ($date === false) {
            try {
                $date = new DateTimeImmutable($value, $utc);
            } catch (Exception $exception) {
                throw new LogicException('Invalid stored date.', 0, $exception);
            }
        }

        // @igor-ignore - DateTimeImmutable::setTimezone() returns a new value.
        return $date->setTimezone($utc);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function string(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (!is_string($value)) {
            throw new LogicException(sprintf('Column "%s" is not a string.', $column));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function int(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (!is_int($value) && !is_numeric($value)) {
            throw new LogicException(sprintf('Column "%s" is not a number.', $column));
        }

        return (int) $value;
    }

    /**
     * Decoded JSON array; anything else (damaged, not an array) becomes [] and narrows to nothing.
     *
     * @return array<mixed>
     */
    private function json(mixed $value): array
    {
        if (!is_string($value)) {
            return [];
        }
        try {
            $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
