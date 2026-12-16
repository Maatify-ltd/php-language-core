<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Exception\Validation\InvalidArgumentMaatifyException;

/**
 * An input to a Command, search criteria, service method or repository is outside its contract: a literal-empty or
 * non-UTF-8 name or code, a column character-limit violation; command/service blank-name and code-format violations;
 * a non-UTF-8 or over-long icon; a non-null `CreateLanguageCommand` fallback id or an
 * `UpdateLanguageSettingsCommand` language id below 1; a non-list ids/codes criteria input, a criteria ids member
 * that is not a positive PHP int, a criteria codes member that is not a non-empty valid UTF-8 string, a criteria
 * scalar string filter (code, codeContains, nameContains, text) that is a literal empty string, a move position
 * below 1, a raw repository sort_order outside signed INT (-2147483648..2147483647), or an identity assigned to
 * an unsigned INT column outside 0..4294967295 (upsert language_id, initial or linked fallback_language_id).
 * Service id below 1 on direct-id service methods raises `LanguageNotFoundException`, not this exception.
 * Rejected inputs never start a write. Commands, criteria and repository column guards reject before any SQL;
 * a service rejects either before SQL (a move position below 1) or after the language lookup (a name or code).
 * The unsigned stored-id check includes zero and does not apply to WHERE targets; an in-range missing FK is a
 * database error. The linked fallback check occurs before lock acquisition. Post-insert lastInsertId failures are
 * `LanguageStorageException` and are separate from this input validation.
 * Raw sort_order accepts zero and negative values within signed INT. A large valid move request is clamped by
 * Ordering instead; exhaustion of the computed next position is `LanguageStorageException`, not this exception.
 * Invalid-argument category.
 */
final class LanguageCoreInvalidArgumentException extends InvalidArgumentMaatifyException implements LanguageCoreExceptionInterface
{
    /**
     * @param string $field the name of the rejected input, as shown in the message
     * @param string $reason why it was rejected, as shown in the message
     */
    public function __construct(string $field, string $reason)
    {
        parent::__construct(
            message: sprintf('Invalid %s: %s.', $field, $reason),
            policy: LanguageCoreErrorPolicy::instance(),
        );
    }
}
