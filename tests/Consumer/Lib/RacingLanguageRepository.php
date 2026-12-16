<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Consumer\Lib;

use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use PDO;

/**
 * The installed `PdoLanguageRepository` behind the public `LanguageRepositoryInterface`, with one hook: the first time
 * `getByCode` finds nothing, the hook runs before the result is returned. It stands for "another writer commits the
 * same code after this writer's existence check and before its insert", the window of the same-code race, at an exact
 * and repeatable point (no sleep, no timing). Plain PHP, public contracts only.
 */
final class RacingLanguageRepository implements LanguageRepositoryInterface
{
    private readonly PdoLanguageRepository $inner;

    /** @var (callable(): void)|null */
    private $afterMissOnGetByCode;

    public bool $hookRan = false;

    /** @param callable(): void $afterMissOnGetByCode */
    public function __construct(PDO $pdo, callable $afterMissOnGetByCode)
    {
        $this->inner = new PdoLanguageRepository($pdo);
        $this->afterMissOnGetByCode = $afterMissOnGetByCode;
    }

    public function create(string $name, string $code, bool $isActive, ?int $fallbackLanguageId): int
    {
        return $this->inner->create($name, $code, $isActive, $fallbackLanguageId);
    }

    public function getById(int $id): ?LanguageDTO
    {
        return $this->inner->getById($id);
    }

    public function getByIdForUpdate(int $id): ?LanguageDTO
    {
        return $this->inner->getByIdForUpdate($id);
    }

    /** Delegates to the inner repository; on the first miss, clears the hook and fires it once (the hook is cleared before it is invoked, even if it throws). */
    public function getByCode(string $code): ?LanguageDTO
    {
        $found = $this->inner->getByCode($code);
        if ($found === null && $this->afterMissOnGetByCode !== null) {
            $hook = $this->afterMissOnGetByCode;
            $this->afterMissOnGetByCode = null;
            $hook();
            $this->hookRan = true;
        }

        return $found;
    }

    public function getByCodeForUpdate(string $code): ?LanguageDTO
    {
        return $this->inner->getByCodeForUpdate($code);
    }

    public function listAll(): LanguageCollectionDTO
    {
        return $this->inner->listAll();
    }

    public function setActive(int $id, bool $isActive): bool
    {
        return $this->inner->setActive($id, $isActive);
    }

    public function linkFallbackUnlessCycle(int $id, int $fallbackLanguageId): ?bool
    {
        return $this->inner->linkFallbackUnlessCycle($id, $fallbackLanguageId);
    }

    public function clearFallbackLanguage(int $languageId): bool
    {
        return $this->inner->clearFallbackLanguage($languageId);
    }

    public function updateName(int $id, string $name): bool
    {
        return $this->inner->updateName($id, $name);
    }

    public function updateCode(int $id, string $code): bool
    {
        return $this->inner->updateCode($id, $code);
    }
}
