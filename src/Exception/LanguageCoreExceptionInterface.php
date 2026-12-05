<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Throwable;

/**
 * Marker for every exception this package raises on purpose, so a consumer can catch the package's failures
 * without naming each class.
 */
interface LanguageCoreExceptionInterface extends Throwable {}
