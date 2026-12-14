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
    /** The joined read: a language with its optional settings row (the columns `LanguageRowMapper::language` reads). */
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

    /** Settings-less languages last, then by sort position, then by id. */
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

    public function getByIdWithContext(int $id): ?LanguageDTO
    {
        return $this->findOne('l.id = :id', ['id' => $id]);
    }

    public function getByCodeWithContext(string $code): ?LanguageDTO
    {
        return $this->findOne('l.code = :code', ['code' => $code]);
    }

    public function listAllWithContext(): LanguageCollectionDTO
    {
        return $this->listOrdered('');
    }

    public function listActiveWithContext(): LanguageCollectionDTO
    {
        return $this->listOrdered(' WHERE l.is_active = 1');
    }

    /**
     * @param array<string, int|string> $params
     */
    private function findOne(string $condition, array $params): ?LanguageDTO
    {
        $stmt = PdoStatements::prepare($this->pdo, self::SELECT_CONTEXT . ' WHERE ' . $condition . ' LIMIT 1');

        PdoStatements::execute($stmt, $params);

        $row = PdoStatements::fetchRow($stmt);

        return $row === null ? null : LanguageRowMapper::language($row);
    }

    private function listOrdered(string $where): LanguageCollectionDTO
    {
        $stmt = PdoStatements::query($this->pdo, self::SELECT_CONTEXT . $where . self::ORDER_BY_POSITION);

        return new LanguageCollectionDTO(array_map(LanguageRowMapper::language(...), PdoStatements::allRows($stmt)));
    }
}
