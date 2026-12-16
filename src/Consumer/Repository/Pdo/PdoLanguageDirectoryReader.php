<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Consumer\Repository\Pdo;

use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\Consumer\Repository\LanguageDirectoryReaderInterface;
use Maatify\LanguageCore\Repository\Pdo\LanguageDirectorySql;
use Maatify\LanguageCore\Repository\Pdo\LanguageRowMapper;
use Maatify\LanguageCore\Repository\Pdo\PdoStatements;
use PDO;

/**
 * PDO implementation of the Consumer contract `LanguageDirectoryReaderInterface` (`maa_language_core_languages` joined
 * with its `maa_language_core_language_settings` row; `LEFT JOIN` for the entry reads, `INNER JOIN` for
 * `listActiveForSelect`; active rows only). This reader does not consult the matched-mutation retirement fence; the
 * Host owns the connection.
 */
final readonly class PdoLanguageDirectoryReader implements LanguageDirectoryReaderInterface
{
    /**
     * @param PDO $pdo the Host's connection, used as given: this class opens no transaction of its own. Use a connection in `PDO::ERRMODE_EXCEPTION` (see the Package Reference, Failure Handling).
     */
    public function __construct(
        private PDO $pdo,
    ) {}

    /** Active rows only (WHERE `is_active = 1`), optional settings (LEFT JOIN), code equality under column collation. `null` on no match or empty input (fast path, no query). */
    public function findActiveByCode(string $code): ?LanguageDirectoryEntryDTO
    {
        if ($code === '') {
            return null;
        }

        return $this->one(LanguageDirectorySql::SELECT . ' WHERE l.code = :code AND l.is_active = 1 LIMIT 1', ['code' => $code]);
    }

    /** Active rows only (WHERE `is_active = 1`), optional settings (LEFT JOIN). `null` on no match; id below 1 is an input fast path (no query). */
    public function findActiveById(int $id): ?LanguageDirectoryEntryDTO
    {
        if ($id < 1) {
            return null;
        }

        return $this->one(LanguageDirectorySql::SELECT . ' WHERE l.id = :id AND l.is_active = 1 LIMIT 1', ['id' => $id]);
    }

    /** Active rows only, ordered by `l.id ASC`. A row without a settings row is included with settings fields `null`. */
    public function listActive(): array
    {
        $statement = PdoStatements::prepare(
            $this->pdo,
            LanguageDirectorySql::SELECT . ' WHERE l.is_active = 1 ORDER BY l.id ASC',
        );
        PdoStatements::execute($statement);

        return array_map(LanguageRowMapper::directoryEntry(...), PdoStatements::allRows($statement));
    }

    /** Lowest-id active row with no fallback: `ORDER BY l.id ASC LIMIT 1`; `null` when no such row exists. */
    public function findDefaultActive(): ?LanguageDirectoryEntryDTO
    {
        return $this->one(
            LanguageDirectorySql::SELECT . ' WHERE l.is_active = 1 AND l.fallback_language_id IS NULL ORDER BY l.id ASC LIMIT 1',
            [],
        );
    }

    /**
     * Active rows that have a settings row (`INNER JOIN`), ordered by `s.sort_order ASC, l.id ASC`. Rows without a
     * settings row are excluded. Items are `LanguageDTO`; `direction` is populated from the settings row; `icon` may be
     * `null` when the settings row stores no icon or an empty icon (the mapper normalises empty to `null`); `sortOrder`
     * is not carried.
     */
    public function listActiveForSelect(): LanguageCollectionDTO
    {
        $sql = '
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
        INNER JOIN maa_language_core_language_settings s
            ON s.language_id = l.id
        WHERE l.is_active = 1
        ORDER BY s.sort_order ASC, l.id ASC';

        $stmt = PdoStatements::query($this->pdo, $sql);

        return new LanguageCollectionDTO(array_map(LanguageRowMapper::language(...), PdoStatements::allRows($stmt)));
    }

    /**
     * @param array<string, scalar|null> $parameters
     */
    private function one(string $sql, array $parameters): ?LanguageDirectoryEntryDTO
    {
        $statement = PdoStatements::prepare($this->pdo, $sql);
        PdoStatements::execute($statement, $parameters);

        $row = PdoStatements::fetchRow($statement);

        return $row === null ? null : LanguageRowMapper::directoryEntry($row);
    }
}
