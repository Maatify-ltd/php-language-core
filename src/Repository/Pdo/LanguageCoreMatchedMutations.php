<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner;
use PDO;
use WeakMap;

/**
 * The one `maatify/php-persistence` matched-mutation owner of a qualified connection, shared by every repository of
 * this package on that connection (the persistence library allows a single live registration per `PDO`).
 *
 * Basic use needs nothing from the Host: the repositories obtain it on first use. A Host that groups several writes
 * into one business unit (Professional use) takes the same owner from here and opens the root itself:
 *
 * ```php
 * $owner = LanguageCoreMatchedMutations::for($pdo)->owner();
 * $owner->newTransaction()->run(static function () use ($languages, $settings): void {
 *     $languages->updateName($id, 'English');
 *     $settings->updateSortOrder($id, 3);
 * });
 * ```
 *
 * The owner uses the guarded non-strict profile: valid updates run in strict and non-strict sessions alike, and the
 * package never changes a session or connection setting. The Host owns the `PDO`, its qualification (an exact
 * non-persistent `PDO` or `Pdo\Mysql` with the default statement class, multi-statements disabled at construction, a
 * stable session without raw aliases), its serialized use and its disposal.
 */
final class LanguageCoreMatchedMutations
{
    /** @var WeakMap<PDO, self>|null */
    private static ?WeakMap $gates = null;

    /**
     * The owners live apart from the gates and are dropped when their connection is retired: a retired owner can keep
     * its connection alive through the persistence library's frames, and nothing may keep a connection that the Host
     * disposes of.
     *
     * @var WeakMap<PDO, PdoMatchedMutationOwner>|null
     */
    private static ?WeakMap $owners = null;

    private ?MatchedMutationSettlementDTO $lastFailureSettlement = null;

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
     * The shared owner: `newTransaction()` opens a Professional root; `isStopped()` tells that the resource was stopped.
     *
     * @throws InvalidTransactionConfigurationException once the connection is retired: dispose of it through its real owner
     */
    public function owner(): PdoMatchedMutationOwner
    {
        $pdo = $this->connection->get();
        $owner = $pdo === null || self::$owners === null ? null : (self::$owners[$pdo] ?? null);

        if ($this->retired || $owner === null) {
            throw new InvalidTransactionConfigurationException('The connection was retired or stopped by a failed matched mutation: stop every alias and dispose of it.');
        }

        return $owner;
    }

    /** Whether a matched mutation retired or stopped this connection: nothing is sent on it any more. */
    public function isRetired(): bool
    {
        return $this->retired;
    }

    /**
     * The receipt of the most recent matched update of this connection that failed (its disposition tells whether the
     * connection may be used, must be reconciled or must be discarded, and what is pending, committed or unknown), or
     * `null` when none failed. Read it before any further SQL on a failure; a later success does not clear it.
     */
    public function lastFailureSettlement(): ?MatchedMutationSettlementDTO
    {
        return $this->lastFailureSettlement;
    }

    /** @internal */
    public function recordFailure(?MatchedMutationSettlementDTO $settlement): void
    {
        $this->lastFailureSettlement = $settlement;
        $this->retireIfUnusable($settlement?->disposition === MatchedMutationDispositionEnum::DiscardRequired);
    }

    /** @internal Drops the owner of a stopped connection (after a failure of trusted Host work or a composite stop). */
    public function retireIfUnusable(bool $force = false): void
    {
        $pdo = $this->connection->get();
        if ($pdo === null || self::$owners === null) {
            return;
        }

        $owner = self::$owners[$pdo] ?? null;
        if ($force || ($owner !== null && $owner->isStopped())) {
            $this->retired = true;
            unset(self::$owners[$pdo]);
        }
    }
}
