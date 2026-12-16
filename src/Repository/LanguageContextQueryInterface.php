<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository;

use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;

/**
 * Read model joining a language with its settings row. Failures are raised, never returned: a thrown native or Host
 * throwable propagates unchanged; a returned false from prepare/query/execute raises `LanguageStorageException` with a
 * diagnostic previous only when usable; a returned false from a required cursor close raises `LanguageStorageException`
 * without an invented previous; an unreadable row raises `LanguageStorageException`.
 */
interface LanguageContextQueryInterface
{
    /**
     * Returns the language of any state with the given id, with its optional settings context (LEFT JOIN), or `null`
     * when no match. Runs one query regardless of the id value (no fast-path for id below 1). This method does not
     * open, commit or roll back any transaction.
     */
    public function getByIdWithContext(int $id): ?LanguageDTO;

    /**
     * Returns the language whose code equals the supplied code under the column collation (`utf8mb4_unicode_ci` in the
     * shipped schema, case-insensitive), in any state, with the same optional settings context (LEFT JOIN).
     * Equality, not substring or wildcard matching; the stored code and casing are returned. `null` when no language
     * matches. An empty code is an input fast path that returns `null` without a query. This method does not open,
     * commit or roll back any transaction.
     */
    public function getByCodeWithContext(string $code): ?LanguageDTO;

    /**
     * All languages in any state, with their optional settings context (LEFT JOIN). Languages without a settings row
     * sort last, then by `sort_order` ascending, then by `id` ascending. The collection is complete and never cut off.
     * This method does not open, commit or roll back any transaction.
     */
    public function listAllWithContext(): LanguageCollectionDTO;
}
