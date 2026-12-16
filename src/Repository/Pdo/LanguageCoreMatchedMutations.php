<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain;
use PDO;
use WeakMap;

/**
 * The one `maatify/php-persistence` matched-mutation owner of a qualified connection, used by the identity
 * repository's matched updates (four ordinary settled changes plus the guarded fallback link); settings operations
 * are raw, not matched. The persistence library allows a single live registration per `PDO`. Both the identity and
 * settings repositories consult this fence at their operation entry boundaries; context, directory and search readers
 * do not.
 *
 * Basic use needs nothing from the Host: the repositories obtain the owner on first use. A Host that groups matched
 * updates with other work into one business unit (Professional use) takes the same owner from here, retains the root it opens
 * (`$root = $owner->newTransaction()`) and runs the unit with `$root->run(...)`. The matched updates are called outside
 * `hostWork`; the Host's own raw reads and writes of the same connection go inside it. The Host then reads the receipt
 * that fits what actually happened, and sends no further SQL on the connection before it has:
 *
 * - on a natural return of `run()`, `$root->settlement()`; on a throw, `$root->failureOf($caught)` for that exact
 *   throwable. The receipt must be the one of this attempt, not an earlier one;
 * - after either path the connection is cleared only when that receipt shows ownership `Owned`, the outcome the Host
 *   expected and host action `None`, together with a gate that is not retired (the gate's retirement is a separate
 *   observation, not part of the receipt). A missing receipt, an unexpected outcome or a stop means the Host withholds
 *   the resource: no probe, no speculative rollback and no retry.
 *
 * The one canonical recipe is in the Package Reference, Matched updates and connection qualification (*Consuming a
 * retained root's receipt*), and runs in `examples/05-caller-owned-transaction.php`.
 *
 * The owner uses the guarded non-strict profile: valid updates run in strict and non-strict sessions alike, and the
 * package never changes a session or connection setting. The Host owns the `PDO`, its qualification (an exact
 * non-persistent `PDO` or `Pdo\Mysql` with the default statement class, multi-statements disabled at construction, a
 * stable session without raw aliases), its serialized use and its disposal.
 *
 * The plans of the five matched updates need the connection's actual database name. It is read once, as trusted Host
 * work inside the persistence resource scope of the first matched update (so after the library admitted the
 * connection), and then kept for the life of the connection together with the reusable plans: the Host must not change
 * the connection's default database afterwards. A Host that opens its own resource scope before the first matched
 * update calls {@see self::adoptSchema()} inside it.
 */
final class LanguageCoreMatchedMutations
{
    /** @var WeakMap<PDO, self>|null */
    private static ?WeakMap $gates = null;

    /**
     * The owners live apart from the gates and are dropped when their connection is observed stopped: a retired owner
     * can keep its connection alive through the persistence library's frames, and nothing may keep a connection that
     * the Host disposes of.
     *
     * @var WeakMap<PDO, PdoMatchedMutationOwner>|null
     */
    private static ?WeakMap $owners = null;

    private ?MatchedMutationSettlementDTO $lastAttemptSettlement = null;

    private ?MatchedMutationFailureEvidenceDTO $lastFailureEvidence = null;

    private ?string $schema = null;

    /** @var array<string, SafeMatchedIdentityMutationPlan> */
    private array $plans = [];

    private bool $retired = false;

    /** @var \WeakReference<PDO> */
    private \WeakReference $connection;

    private function __construct(PDO $pdo)
    {
        $this->connection = \WeakReference::create($pdo);
    }

    /**
     * Registers the owner for the connection on first use (memory only: no SQL, no setting change).
     *
     * @throws InvalidTransactionConfigurationException when the connection is already claimed, leased or retired, or has an owner this package did not create
     */
    public static function for(PDO $pdo): self
    {
        self::$gates ??= new WeakMap();
        self::$owners ??= new WeakMap();

        $gate = self::$gates[$pdo] ?? null;
        if ($gate === null) {
            $gate = new self($pdo);
            self::$owners[$pdo] = PdoMatchedMutationOwner::guardedNonStrictIdentity($pdo);
            self::$gates[$pdo] = $gate;
        }

        return $gate;
    }

    /**
     * Refuses, before any SQL, a connection that a matched mutation stopped or retired. Memory only; it registers
     * nothing, so an unregistered connection (one that never ran through `for()`) is left alone without throwing.
     * Called once per operation call at the PDO identity/create and settings entry boundaries — not before each
     * individual prepare/execute/fetch/close — and at the `fromPdo` creation boundary before transaction control.
     * When `isRetired()` returns `true` every fenced entry is forced to refuse; `false` is not a clearance. Stopping
     * unfenced aliases is the Host's responsibility. It cannot fence raw aliases, independent context, directory and
     * search readers or Host statements.
     *
     * @throws InvalidTransactionConfigurationException when the connection is stopped or retired
     */
    public static function fence(PDO $pdo): void
    {
        $gate = self::$gates === null ? null : (self::$gates[$pdo] ?? null);
        if ($gate !== null && $gate->isRetired()) {
            throw new InvalidTransactionConfigurationException('The connection was stopped or retired by a failed matched mutation: stop every alias and dispose of it through its real owner.');
        }
    }

    /**
     * The shared owner: `newTransaction()` opens a Professional root. An absent weak reference (the connection was
     * collected), a stopped or retired connection, or an absent owner all refuse.
     *
     * @throws InvalidTransactionConfigurationException when the connection is gone, stopped or retired
     */
    public function owner(): PdoMatchedMutationOwner
    {
        $pdo = $this->connection->get();
        if ($pdo === null) {
            throw new InvalidTransactionConfigurationException('The connection no longer exists.');
        }
        self::fence($pdo);

        return self::$owners[$pdo] ?? throw new InvalidTransactionConfigurationException('The connection was retired: dispose of it through its real owner.');
    }

    /**
     * Memory-only observation: a missing connection, a missing owner or a stopped owner latches retirement and drops
     * the owner from the map. `true` makes fenced entries refuse; the Host must stop all unfenced aliases and dispose
     * of the session. `false` is not clearance: consult the settlement of the current attempt or root.
     */
    public function isRetired(): bool
    {
        if ($this->retired) {
            return true;
        }

        $pdo = $this->connection->get();
        $owner = $pdo === null || self::$owners === null ? null : (self::$owners[$pdo] ?? null);
        if ($pdo === null || $owner === null || $owner->isStopped()) {
            $this->retired = true;
            if ($pdo !== null && self::$owners !== null) {
                unset(self::$owners[$pdo]);
            }

            return true;
        }

        return false;
    }

    /**
     * The receipt of the most recent matched update attempt of this connection that actually ran. A call that was
     * refused without touching the connection (no receipt, or a `NoAccess` disposition: a raw transaction, a stopped or
     * unqualified connection, a refused scope or root before any attempt) does not replace it. Historical evidence
     * only: it says what that attempt left behind (its disposition, what is pending, committed or unknown), never that
     * the connection is clear now and never that an earlier receipt still grants authority after a later refusal or
     * failure. The current state is the settlement of the operation or root that just ended, read from the retained
     * root or attempt, together with `isRetired()`.
     */
    public function lastAttemptSettlement(): ?MatchedMutationSettlementDTO
    {
        return $this->lastAttemptSettlement;
    }

    /**
     * The persistence evidence of the first Throwable of the last attempt that ran, when that attempt failed (its
     * source, site and verified facts; no cause is invented), and `null` when it succeeded. It stays readable after
     * retirement.
     */
    public function lastFailureEvidence(): ?MatchedMutationFailureEvidenceDTO
    {
        return $this->lastFailureEvidence;
    }

    /**
     * Reads the connection's actual database name, once, as trusted Host work of `$scope` (the resource scope the Host
     * or the package opened on this owner): the persistence library has admitted the connection and checks its boundary
     * afterwards. A Host that opens its own scope calls this first; repeated calls send nothing.
     *
     * @throws InvalidTransactionConfigurationException when `$scope` is not this connection's own owner (nothing is sent or cached)
     * @throws LanguageStorageException when the name cannot be read
     */
    public function adoptSchema(PdoMatchedMutationOwner $scope): void
    {
        $pdo = $this->connection->get();
        $own = $pdo === null || self::$owners === null ? null : (self::$owners[$pdo] ?? null);
        if ($pdo === null || $own === null || $scope !== $own) {
            // A scope of another owner (another connection) must neither read nor change what this gate keeps, also once
            // the schema is known: nothing is sent and nothing is cached.
            throw new InvalidTransactionConfigurationException('The scope does not belong to the owner of this connection.');
        }

        if ($this->schema !== null) {
            return;
        }

        $this->schema = $scope->hostWork(static function (PDO $given) use ($pdo): string {
            if ($given !== $pdo) {
                throw new InvalidTransactionConfigurationException('The scope\'s connection is not the connection of this gate.');
            }

            return self::discoverSchema($given);
        });
    }

    /** @internal */
    public function hasSchema(): bool
    {
        return $this->schema !== null;
    }

    /**
     * Cached by table once the schema is adopted; the same key column and writable set must be passed on each call.
     *
     * @internal
     *
     * @param list<string> $writable
     */
    public function plan(string $table, string $keyColumn, array $writable): SafeMatchedIdentityMutationPlan
    {
        if ($this->schema === null) {
            throw new InvalidTransactionConfigurationException('The database name was not adopted inside an admitted scope.');
        }

        return $this->plans[$table] ??= new SafeMatchedIdentityMutationPlan($this->schema, $table, [$keyColumn => MatchedMutationIdentityDomain::integer('0', '4294967295')], $writable);
    }

    /**
     * A null settlement or a known `NoAccess` disposition is ignored without updating the historical evidence (the call
     * never took the connection). Otherwise replaces the historical settlement and failure evidence. The historical
     * receipt does not grant reuse authority; consult the current attempt's settlement.
     *
     * @internal
     */
    public function recordAttempt(?MatchedMutationSettlementDTO $settlement, ?MatchedMutationFailureEvidenceDTO $evidence): void
    {
        if ($settlement === null || $settlement->disposition === MatchedMutationDispositionEnum::NoAccess) {
            return;
        }

        $this->lastAttemptSettlement = $settlement;
        $this->lastFailureEvidence = $evidence;
    }

    /**
     * Trusted work: the read and its cursor are checked, and any failure is thrown unchanged.
     *
     * @throws LanguageStorageException
     */
    private static function discoverSchema(PDO $pdo): string
    {
        $statement = PdoStatements::query($pdo, 'SELECT DATABASE() AS schema_name');
        try {
            $row = PdoStatements::fetchRow($statement);
        } catch (\Throwable $primary) {
            try {
                $statement->closeCursor();
            } catch (\Throwable) {
                // The primary failure is the one that escapes.
            }

            throw $primary;
        }
        if ($statement->closeCursor() === false) {
            throw LanguageStorageException::statementFailed('database cursor');
        }

        $schema = $row['schema_name'] ?? null;
        if (!is_string($schema) || $schema === '') {
            throw LanguageStorageException::statementFailed('database');
        }

        return $schema;
    }
}
