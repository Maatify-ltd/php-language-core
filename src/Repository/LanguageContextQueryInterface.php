<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository;

use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;

/**
 * Read model joining a language with its settings row. Failures are raised, never returned: with the connection in
 * `ERRMODE_EXCEPTION` a database error is its `PDOException`, unchanged; otherwise, and for a stored row that cannot be read
 * as a language, it is a `LanguageStorageException` (in `ERRMODE_WARNING` an exception that a Host error handler throws for the `E_WARNING`
 * replaces it).
 */
interface LanguageContextQueryInterface
{
    /**
     * Returns one language with optional settings context (icon, direction).
     * Uses LEFT JOIN semantics at implementation level.
     */
    public function getByIdWithContext(int $id): ?LanguageDTO;

    /**
     * Returns one language by code equality under the column collation (`utf8mb4_unicode_ci`
     * in the shipped schema, case-insensitive), or `null` when none matches. No substring or
     * wildcard lookup or input normalization is performed; the returned code keeps its stored casing.
     * Optional settings (icon, direction) use LEFT JOIN semantics; missing settings do not hide the language.
     */
    public function getByCodeWithContext(string $code): ?LanguageDTO;

    /**
     * Returns all languages with optional settings context (icon, direction).
     */
    public function listAllWithContext(): LanguageCollectionDTO;

    /**
     * Returns active languages with optional settings context (icon, direction).
     */
    public function listActiveWithContext(): LanguageCollectionDTO;
}
