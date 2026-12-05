<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Repository\LanguageContextQueryInterface;
use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;
use PDO;

/**
 * PDO implementation of `LanguageContextQueryInterface` (`maa_language_core_languages` joined with `maa_language_core_language_settings`).
 */
final readonly class PdoLanguageContextQuery implements LanguageContextQueryInterface
{
    /**
     * @param PDO $pdo the Host's connection, used as given: this class opens no transaction of its own. Use a connection in `PDO::ERRMODE_EXCEPTION` (see the Package Reference, Failure Handling).
     */
    public function __construct(
        private PDO $pdo,
    ) {}

    public function getByIdWithContext(int $id): ?LanguageDTO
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
            LEFT JOIN maa_language_core_language_settings s
                ON s.language_id = l.id
            WHERE l.id = :id
            LIMIT 1
        ';

        $stmt = PdoStatements::prepare($this->pdo, $sql);

        PdoStatements::execute($stmt, [
            'id' => $id,
        ]);

        $row = PdoStatements::fetchRow($stmt);
        if ($row === null) {
            return null;
        }

        return LanguageRowMapper::language($row);
    }

    public function getByCodeWithContext(string $code): ?LanguageDTO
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
            LEFT JOIN maa_language_core_language_settings s
                ON s.language_id = l.id
            WHERE l.code = :code
            LIMIT 1
        ';

        $stmt = PdoStatements::prepare($this->pdo, $sql);

        PdoStatements::execute($stmt, [
            'code' => $code,
        ]);

        $row = PdoStatements::fetchRow($stmt);
        if ($row === null) {
            return null;
        }

        return LanguageRowMapper::language($row);
    }

    public function listAllWithContext(): LanguageCollectionDTO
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
            LEFT JOIN maa_language_core_language_settings s
                ON s.language_id = l.id
            ORDER BY
                CASE WHEN s.sort_order IS NULL THEN 1 ELSE 0 END ASC,
                s.sort_order ASC,
                l.id ASC';

        $stmt = PdoStatements::query($this->pdo, $sql);

        return new LanguageCollectionDTO(array_map(LanguageRowMapper::language(...), PdoStatements::allRows($stmt)));
    }

    public function listActiveWithContext(): LanguageCollectionDTO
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
            LEFT JOIN maa_language_core_language_settings s
                ON s.language_id = l.id
            WHERE l.is_active = 1
            ORDER BY
                CASE WHEN s.sort_order IS NULL THEN 1 ELSE 0 END ASC,
                s.sort_order ASC,
                l.id ASC';

        $stmt = PdoStatements::query($this->pdo, $sql);

        return new LanguageCollectionDTO(array_map(LanguageRowMapper::language(...), PdoStatements::allRows($stmt)));
    }
}
