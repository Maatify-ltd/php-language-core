#!/usr/bin/env bash
# Every round starts and finishes with an empty, guarded disposable database.
set -euo pipefail

assert_empty() {
    php -r '
require "vendor/autoload.php";
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
IntegrationDatabase::assertEmpty(IntegrationDatabase::connect());
echo "Residue check passed: disposable database is empty." . PHP_EOL;
'
}

assert_empty
vendor/bin/phpunit --testsuite Integration
assert_empty
vendor/bin/phpunit --testsuite Integration
assert_empty
