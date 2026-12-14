<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration\Support;

use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use PDO;

/**
 * The real `PdoLanguageRepository` that writes down which method was called, in order, so that a test can tell
 * whether the service attempted a write (`create`, `updateCode`, ...) without sleeping or reading the database log.
 */
final class RecordingLanguageRepository implements LanguageRepositoryInterface
{
    /** @var list<string> */
    public array $calls = [];

    private readonly PdoLanguageRepository $inner;

    public function __construct(PDO $pdo)
    {
        $this->inner = new PdoLanguageRepository($pdo);
    }

    public function create(string $name, string $code, bool $isActive, ?int $fallbackLanguageId): int
    {
        $this->calls[] = 'create';

        return $this->inner->create($name, $code, $isActive, $fallbackLanguageId);
    }

    public function getById(int $id): ?LanguageDTO
    {
        $this->calls[] = 'getById';

        return $this->inner->getById($id);
    }

    public function getByIdForUpdate(int $id): ?LanguageDTO
    {
        $this->calls[] = 'getByIdForUpdate';

        return $this->inner->getByIdForUpdate($id);
    }

    public function getByCode(string $code): ?LanguageDTO
    {
        $this->calls[] = 'getByCode';

        return $this->inner->getByCode($code);
    }

    public function getByCodeForUpdate(string $code): ?LanguageDTO
    {
        $this->calls[] = 'getByCodeForUpdate';

        return $this->inner->getByCodeForUpdate($code);
    }

    public function listAll(): LanguageCollectionDTO
    {
        $this->calls[] = 'listAll';

        return $this->inner->listAll();
    }

    public function setActive(int $id, bool $isActive): bool
    {
        $this->calls[] = 'setActive';

        return $this->inner->setActive($id, $isActive);
    }

    public function linkFallbackUnlessCycle(int $id, int $fallbackLanguageId): ?bool
    {
        $this->calls[] = 'linkFallbackUnlessCycle';

        return $this->inner->linkFallbackUnlessCycle($id, $fallbackLanguageId);
    }

    public function clearFallbackLanguage(int $languageId): bool
    {
        $this->calls[] = 'clearFallbackLanguage';

        return $this->inner->clearFallbackLanguage($languageId);
    }

    public function updateName(int $id, string $name): bool
    {
        $this->calls[] = 'updateName';

        return $this->inner->updateName($id, $name);
    }

    public function updateCode(int $id, string $code): bool
    {
        $this->calls[] = 'updateCode';

        return $this->inner->updateCode($id, $code);
    }
}
