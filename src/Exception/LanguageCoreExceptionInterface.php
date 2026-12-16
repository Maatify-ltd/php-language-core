<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Throwable;

/**
 * Local marker for every exception this package raises intentionally under its own class hierarchy. This interface
 * declares no error-code methods; use the shared Maatify base interfaces for those. The shared base is distinct from
 * this marker — not every type that implements the shared base carries this marker. A native PDO or Host throwable that
 * happens to implement this marker is not thereby a package-originated exception; marker membership is not provenance
 * proof. Shared `maatify/php-persistence` execution exceptions (`PaginationExecutionException`,
 * `OrderingExecutionException`, `TransactionExecutionException`, `MatchedMutationExecutionException`) may also propagate
 * from this package's operations; they do not carry this marker.
 */
interface LanguageCoreExceptionInterface extends Throwable {}
