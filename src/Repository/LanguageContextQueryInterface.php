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
     * Returns the language whose code equals the supplied code under the column collation (`utf8mb4_unicode_ci` in the
     * shipped schema, case-insensitive), in any state, with the same optional settings context as `getByIdWithContext`.
     * Equality, not substring or wildcard matching; the stored code and casing are returned. `null` when no language
     * matches; an empty code cannot exist, so it finds nothing without a query.
     */
    public function getByCodeWithContext(string $code): ?LanguageDTO;

    /**
     * Returns all languages with optional settings context (icon, direction).
     */
    public function listAllWithContext(): LanguageCollectionDTO;
}
