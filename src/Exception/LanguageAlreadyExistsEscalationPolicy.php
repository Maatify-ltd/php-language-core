<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Contracts\ErrorCategoryInterface;
use Maatify\Exceptions\Contracts\ErrorPolicyInterface;
use Maatify\Exceptions\Contracts\EscalationPolicyInterface;

/**
 * Noop escalation policy that keeps CONFLICT/409 regardless of the previous exception's severity.
 * Provided to `LanguageAlreadyExistsException` so that wrapping a SYSTEM previous (such as a
 * `MatchedMutationExecutionException`) never escalates the duplicate-code signal away from CONFLICT.
 *
 * @internal
 */
final class LanguageAlreadyExistsEscalationPolicy implements EscalationPolicyInterface
{
    private static ?self $instance = null;

    private function __construct() {}

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function escalateCategory(
        ErrorCategoryInterface $current,
        ErrorCategoryInterface $previous,
        ErrorPolicyInterface $policy,
    ): ErrorCategoryInterface {
        return $current;
    }

    public function escalateHttpStatus(int $currentStatus, int $previousStatus): int
    {
        return $currentStatus;
    }
}
