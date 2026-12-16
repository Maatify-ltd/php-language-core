<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Repository\LanguageContextQueryInterface;
use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;
use PDO;

/**
 * PDO implementation of `LanguageContextQueryInterface`. Queries `maa_language_core_languages` LEFT-joined with
 * `maa_language_core_language_settings`; returns any-state languages with optional joined settings. This reader does
 * not consult the matched-mutation retirement fence; the Host owns the connection. See the interface for result and
 * failure contracts.
 */
final readonly class PdoLanguageContextQuery implements LanguageContextQueryInterface
{
    private const SELECT_CONTEXT = '
            SELECT
                l.id,
                l.name,
                l.code,
                l.is_active,
                l.fallback_language_id,
                l.created_at,
                l.updated_at,
                s.icon,
                s.direction
            FROM maa_language_core_languages l
            LEFT JOIN maa_language_core_language_settings s
                ON s.language_id = l.id';

    private const ORDER_BY_POSITION = '
            ORDER BY
                CASE WHEN s.sort_order IS NULL THEN 1 ELSE 0 END ASC,
                s.sort_order ASC,
                l.id ASC';

    /**
     * @param PDO $pdo the Host's connection, used as given: this class opens no transaction of its own. Use a connection in `PDO::ERRMODE_EXCEPTION` (see the Package Reference, Failure Handling).
     */
    public function __construct(
        private PDO $pdo,
    ) {}

    /** Any state, optional settings (LEFT JOIN); `null` on no match. No input fast path: queries even when `$id` is below 1. */
    public function getByIdWithContext(int $id): ?LanguageDTO
    {
        return $this->contextBy('id', $id);
    }

    /** Any state, optional settings (LEFT JOIN); `null` on no match or empty input (fast path, no query). */
    public function getByCodeWithContext(string $code): ?LanguageDTO
    {
        if ($code === '') {
            return null;
        }

        return $this->contextBy('code', $code);
    }

    /** All states ordered settings-less rows last, then by position and `l.id ASC`; complete collection. */
    public function listAllWithContext(): LanguageCollectionDTO
    {
        $stmt = PdoStatements::query($this->pdo, self::SELECT_CONTEXT . self::ORDER_BY_POSITION);

        return new LanguageCollectionDTO(array_map(LanguageRowMapper::language(...), PdoStatements::allRows($stmt)));
    }

    /**
     * The language of any state whose identity column equals the bound value, with its optional settings context: one statement.
     *
     * @param 'id'|'code' $column a fixed identity column chosen by the caller, never input
     */
    private function contextBy(string $column, int|string $value): ?LanguageDTO
    {
        $stmt = PdoStatements::prepare($this->pdo, self::SELECT_CONTEXT . ' WHERE l.' . $column . ' = :' . $column . ' LIMIT 1');

        PdoStatements::execute($stmt, [$column => $value]);

        $row = PdoStatements::fetchRow($stmt);

        return $row === null ? null : LanguageRowMapper::language($row);
    }
}
