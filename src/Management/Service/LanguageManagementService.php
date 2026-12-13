<?php

/**
 * @copyright   ©2026 Maatify.dev
 * @author      Mohamed Abdulalim (megyptm) <mohamed@maatify.dev>
 * @since       2026-02-04 01:34
 * @see         https://www.maatify.dev Maatify.dev
 * @note        Distributed in the hope that it will be useful - WITHOUT WARRANTY.
 */

declare(strict_types=1);

namespace Maatify\LanguageCore\Management\Service;

use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\DTO\LanguageSettingsDTO;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Command\LanguageNameRules;
use Maatify\LanguageCore\Management\Command\UpdateLanguageSettingsCommand;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageCreateFailedException;
use Maatify\LanguageCore\Exception\LanguageInvalidFallbackException;
use Maatify\LanguageCore\Exception\LanguageNotFoundException;
use Maatify\LanguageCore\Exception\LanguageUpdateFailedException;

/**
 * Management use cases of the language registry: register a language and change its identity, activation,
 * fallback link, presentation settings and sort position.
 *
 * The service opens no transaction of its own (only the sort-order move opens one, when none is open), so a Host that
 * needs several mutations to be atomic opens the shared owner's root (`LanguageCoreMatchedMutations`) and passes its
 * `hostWork` boundary as the constructor's `$trustedWork`, which keeps every management rule and pre-read of these
 * methods while the raw work runs as trusted work (a sort-order move is not part of that composition and is refused); the matched updates refuse a raw caller transaction (Package
 * Reference, Matched updates and connection qualification). An id passed directly to a service
 * method is checked for positivity (`LanguageNotFoundException`); Commands validate their own ids first
 * (`UpdateLanguageSettingsCommand` raises `LanguageCoreInvalidArgumentException` for an id below 1).
 * Activation, rename, code and fallback changes look up the language first, then raise `LanguageNotFoundException`
 * when the write reports no matching target; a sort-order move raises it for no settings row. Settings updates raise
 * `LanguageNotFoundException` at the language lookup, but `LanguageUpdateFailedException` when upsert returns `false`.
 * The matched updates decide their target with a settled locking lookup (DEC-014; acceptance of #1 is pending). A code duplicate (driver 1062) on create becomes
 * `LanguageAlreadyExistsException` in all three PDO error modes with the driver error as its cause; on a code change it does so in all three modes only
 * when the persistence evidence verifies that the intended UPDATE raised it (its cause is that same first failure; in
 * silent and warning modes the real persistence exception, no invented driver error).
 * Other database failures follow the mode-specific Failure Handling table. A Host warning handler can throw before
 * conversion or wrapping; Stable Persistence cleanup preserves the original failure; connection reuse after failed cleanup is unproven (Package Reference).
 */
final readonly class LanguageManagementService
{
    /** Same format as `CreateLanguageCommand`: letters and digits in groups separated by single hyphens; the case is kept. */
    private const string CODE_FORMAT = '/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/D';

    /**
     * @param (\Closure(callable(): mixed): mixed)|null $trustedWork Professional composition only: the Host's trusted
     *     non-participating work boundary, for example `static fn(callable $work): mixed => $owner->hostWork($work)`
     *     with the shared owner of `LanguageCoreMatchedMutations`, called inside the Host's root. The service passes
     *     every raw read and write that is not a matched update (the pre-reads, the creation, the settings upsert)
     *     through it, one call each, and never a matched update (`setActive`, `updateName`, `updateCode`, the fallback
     *     operations), so no participating attempt runs inside the boundary. Basic use passes nothing and the calls
     *     run directly. The supported Professional boundary is exactly the operations above: `updateLanguageSortOrder` is the Ordering engine's own operation (it writes behind a savepoint inside a caller transaction, which `hostWork` does not allow), so a service composed with this argument refuses it with `InvalidTransactionConfigurationException` before any SQL; run moves on a service built without `$trustedWork`, outside the matched root (its Basic and raw-transaction contract is unchanged).
     */
    public function __construct(
        private LanguageRepositoryInterface $languageRepository,
        private LanguageSettingsRepositoryInterface $settingsRepository,
        private ?\Closure $trustedWork = null,
    ) {}

    /**
     * @template TResult
     *
     * @param callable(): TResult $work
     *
     * @return TResult
     */
    private function trusted(callable $work): mixed
    {
        if ($this->trustedWork === null) {
            return $work();
        }

        /** @var TResult */
        return ($this->trustedWork)($work);
    }

    /**
     * Registers a language and its settings and returns the new language id.
     *
     * The language is placed at the next sort position (a plain read of the maximum, so two concurrent creations can get the same position). The position is written only on settings INSERT;
     * a settings row initialized or moved by another request keeps its position.
     *
     * @throws \Maatify\LanguageCore\Exception\LanguageStorageException when the next sort position cannot fit the signed INT column (before writes), or the inserted identity id is invalid/unrepresentable (after INSERT, before any settings write; only a caller-owned rollback can undo the identity)
     * @throws LanguageAlreadyExistsException when the code is taken
     * @throws LanguageNotFoundException when the fallback language does not exist
     * @throws LanguageCreateFailedException when the repository returns no positive id (the PDO implementation raises on a failed insert instead)
     * @throws LanguageUpdateFailedException when settings upsert returns false (the identity row stays unless the Host rolls back)
     */
    public function createLanguage(CreateLanguageCommand $command): int
    {
        $code = $command->code;
        $fallbackLanguageId = $command->fallbackLanguageId;

        if ($this->trusted(fn(): ?LanguageDTO => $this->languageRepository->getByCode($code)) !== null) {
            throw new LanguageAlreadyExistsException($code);
        }

        if ($fallbackLanguageId !== null) {
            if ($this->trusted(fn(): ?LanguageDTO => $this->languageRepository->getById($fallbackLanguageId)) === null) {
                throw new LanguageNotFoundException($fallbackLanguageId);
            }
        }

        $sortOrder = $this->trusted(fn(): int => $this->settingsRepository->getNextSortOrder());

        $languageId = $this->trusted(fn(): int => $this->languageRepository->create(
            $command->name,
            $code,
            $command->isActive,
            $fallbackLanguageId,
        ));

        if ($languageId <= 0) {
            throw new LanguageCreateFailedException();
        }

        if (
            !$this->trusted(fn(): bool => $this->settingsRepository->upsert(
                $languageId,
                $command->direction,
                $command->icon,
                $sortOrder,
            ))
        ) {
            throw new LanguageUpdateFailedException('settings');
        }

        return $languageId;
    }

    /**
     * Switches the global activation flag.
     *
     * @throws LanguageNotFoundException
     */
    public function setLanguageActive(int $languageId, bool $isActive): void
    {
        $this->assertLanguageExists($languageId);

        if (!$this->languageRepository->setActive($languageId, $isActive)) {
            throw new LanguageNotFoundException($languageId);
        }
    }

    /**
     * Replaces the direction and icon of a language. A language that has no settings row gets one at the next sort
     * position (a plain read of the maximum, so two concurrent first-time writes can get the same position). The initial position is part of the INSERT,
     * never a later write: if another request initialized or moved the row first, its position is preserved.
     *
     * @throws LanguageNotFoundException when the language lookup finds no language (the Command validates its id before this call)
     * @throws \Maatify\LanguageCore\Exception\LanguageStorageException when a new settings row needs a next position outside the signed INT column, before writing; existing settings keep their position
     * @throws LanguageUpdateFailedException when settings upsert returns false
     */
    public function updateLanguageSettings(UpdateLanguageSettingsCommand $command): void
    {
        $languageId = $command->languageId;

        $this->assertLanguageExists($languageId);

        // A language without a settings row gets one here: it joins the end of the sort sequence instead of the
        // column default 0, which would put it before every other language outside the 1..N positions.
        $sortOrder = $this->trusted(fn(): ?LanguageSettingsDTO => $this->settingsRepository->getByLanguageId($languageId)) === null
            ? $this->trusted(fn(): int => $this->settingsRepository->getNextSortOrder())
            : null;

        if (
            !$this->trusted(fn(): bool => $this->settingsRepository->upsert(
                $languageId,
                $command->direction,
                $command->icon,
                $sortOrder,
            ))
        ) {
            throw new LanguageUpdateFailedException('settings');
        }
    }

    /**
     * Points a language at its fallback language.
     *
     * After the two existence lookups the repository's one guarded operation `linkFallbackUnlessCycle` follows the
     * links stored from the new fallback and writes the link, one fallback change at a time, so two concurrent changes
     * cannot close a cycle between them (see the Package Reference); the link is refused when the chain comes back to
     * the language, and nothing is written.
     *
     * A storage or unexpected failure of the guarded operation is raised unchanged and may follow a committed write:
     * a failed lock release is not a rollback. It does not invalidate a translation cache; the Host owns one
     * reconciliation attempt after a possible write (a failed attempt may leave the cache stale), must not retry, and
     * must not reuse that connection for further database work. A proven release proves the named lock only, not that
     * the connection is safe after a failure. The domain
     * refusals below happen before the guarded write.
     *
     * @throws LanguageInvalidFallbackException when a language is made its own fallback, or the link would close a fallback cycle
     * @throws LanguageNotFoundException when the language or the fallback does not exist
     * @throws \PDOException|\Maatify\LanguageCore\Exception\LanguageStorageException a storage failure of the guarded operation or its cleanup (a Host warning handler's throwable is kept unchanged too)
     */
    public function setFallbackLanguage(
        int $languageId,
        int $fallbackLanguageId,
    ): void {
        $this->assertValidId($languageId);
        $this->assertValidId($fallbackLanguageId);

        if ($languageId === $fallbackLanguageId) {
            throw new LanguageInvalidFallbackException($languageId);
        }

        $this->assertLanguageExists($languageId);
        $this->assertLanguageExists($fallbackLanguageId);

        $linked = $this->languageRepository->linkFallbackUnlessCycle($languageId, $fallbackLanguageId);

        if ($linked === null) {
            throw new LanguageInvalidFallbackException($languageId, $fallbackLanguageId);
        }

        if (!$linked) {
            throw new LanguageNotFoundException($languageId);
        }
    }

    /**
     * Removes the fallback link of a language.
     *
     * @throws LanguageNotFoundException
     */
    public function clearFallbackLanguage(int $languageId): void
    {
        $this->assertLanguageExists($languageId);

        if (!$this->languageRepository->clearFallbackLanguage($languageId)) {
            throw new LanguageNotFoundException($languageId);
        }
    }

    /**
     * Moves a language to a new sort position through `maatify/php-persistence`: a position above the last one is
     * limited to the last one, the languages in between shift by one, and an unchanged position does nothing.
     *
     * @throws LanguageCoreInvalidArgumentException when the position is below 1
     * @throws LanguageNotFoundException when the id is below 1 or the language has no settings row
     * @throws InvalidTransactionConfigurationException on a service composed with `$trustedWork` (see the constructor), after the input validation above and before any SQL
     */
    public function updateLanguageSortOrder(
        int $languageId,
        int $newSortOrder,
    ): void {
        $this->assertValidId($languageId);

        if ($newSortOrder < 1) {
            throw new LanguageCoreInvalidArgumentException('sort order', 'must be at least 1');
        }

        if ($this->trustedWork !== null) {
            // The move is the Ordering engine's own operation: inside a caller transaction it writes behind a savepoint,
            // which trusted `hostWork` does not allow, and wrapping it would not make it a matched attempt. Refused before any SQL.
            throw new InvalidTransactionConfigurationException('A sort-order move cannot run in a service composed with trusted work: use a service built without it, outside the matched root.');
        }

        if (!$this->settingsRepository->moveSortOrder($languageId, $newSortOrder)) {
            throw new LanguageNotFoundException($languageId);
        }
    }

    /**
     * Changes the display name.
     *
     * @throws LanguageNotFoundException
     * @throws LanguageCoreInvalidArgumentException for a name that is not valid UTF-8, is blank, or is longer than 64 characters
     */
    public function updateLanguageName(
        int $languageId,
        string $name,
    ): void {
        $this->assertLanguageExists($languageId);

        if (!mb_check_encoding($name, 'UTF-8')) {
            throw new LanguageCoreInvalidArgumentException('name', 'must be valid UTF-8');
        }

        if (LanguageNameRules::isBlank($name)) {
            throw new LanguageCoreInvalidArgumentException('name', 'must not be empty');
        }

        if (mb_strlen($name, 'UTF-8') > 64) {
            throw new LanguageCoreInvalidArgumentException('name', 'must be at most 64 characters');
        }

        if (!$this->languageRepository->updateName($languageId, $name)) {
            throw new LanguageNotFoundException($languageId);
        }
    }

    /**
     * Changes the language code, the identity other systems reference. The code is stored exactly as supplied.
     *
     * Does not touch translations stored under the old code; the Host re-keys them.
     *
     * @throws LanguageNotFoundException
     * @throws LanguageCoreInvalidArgumentException for a code that is not valid UTF-8, is empty, has surrounding whitespace, is longer than 16 characters, or is not letters and digits in groups separated by single hyphens
     * @throws LanguageAlreadyExistsException when another language owns the code
     */
    public function updateLanguageCode(
        int $languageId,
        string $code,
    ): void {
        $this->assertLanguageExists($languageId);

        // The code is identity: it is stored exactly as supplied, never trimmed.
        // Empty / whitespace-only codes and codes with surrounding whitespace are
        // rejected instead of being silently altered.
        if (!mb_check_encoding($code, 'UTF-8')) {
            throw new LanguageCoreInvalidArgumentException('code', 'must be valid UTF-8');
        }

        if (trim($code) === '' || $code !== trim($code)) {
            throw new LanguageCoreInvalidArgumentException('code', 'must be non-empty and without surrounding whitespace');
        }

        if (mb_strlen($code, 'UTF-8') > 16) {
            throw new LanguageCoreInvalidArgumentException('code', 'must be at most 16 characters');
        }

        if (preg_match(self::CODE_FORMAT, $code) !== 1) {
            throw new LanguageCoreInvalidArgumentException('code', 'must be letters and digits in groups separated by single hyphens');
        }

        $existing = $this->trusted(fn(): ?LanguageDTO => $this->languageRepository->getByCode($code));

        if ($existing !== null && $existing->id !== $languageId) {
            throw new LanguageAlreadyExistsException($code);
        }

        if (
            !$this->languageRepository->updateCode(
                $languageId,
                $code,
            )
        ) {
            throw new LanguageNotFoundException($languageId);
        }
    }

    /**
     * @throws LanguageNotFoundException when the id is below 1 or no language has it
     */
    private function assertLanguageExists(int $languageId): void
    {
        $this->assertValidId($languageId);

        if ($this->trusted(fn(): ?LanguageDTO => $this->languageRepository->getById($languageId)) === null) {
            throw new LanguageNotFoundException($languageId);
        }
    }

    /**
     * @throws LanguageNotFoundException when the id is below 1
     */
    private function assertValidId(int $languageId): void
    {
        if ($languageId < 1) {
            throw new LanguageNotFoundException($languageId);
        }
    }
}
