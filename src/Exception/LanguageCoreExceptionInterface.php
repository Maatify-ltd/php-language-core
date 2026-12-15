<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Throwable;

/**
 * Marker for every exception this package raises intentionally under its own class hierarchy, so a consumer can catch
 * them without naming each class. Shared `maatify/php-persistence` execution exceptions (`PaginationExecutionException`,
 * `OrderingExecutionException`, `TransactionExecutionException`, `MatchedMutationExecutionException`) may also propagate
 * from this package's operations; they do not carry this marker.
 */
interface LanguageCoreExceptionInterface extends Throwable {}
