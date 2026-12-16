# Database Schema: Maatify/LanguageCore

The canonical definition is [`schema/schema.language_core.sql`](schema/schema.language_core.sql): it holds the policies
(primary key, display order, uniqueness, foreign keys, charset), a `COMMENT` on every column and the
install statements. This page summarises it; the schema file wins on any disagreement. The package owns exactly two
tables, both with the table prefix `maa_language_core_` and `PRIMARY KEY (id)`, both `InnoDB` with charset `utf8mb4`
and collation `utf8mb4_unicode_ci`. The collation compares text case-insensitively, so a `code` that differs from an
existing one only in case is a duplicate under the unique key. The package never deletes a row. `is_active` is a
global activation flag, not a soft-delete mechanism: only the Consumer reads and an explicit `isActive` filter apply it, and the
Management, context and identity reads may return inactive languages.

Install the schema file on a **fresh** database only: it contains `DROP TABLE IF EXISTS` statements that destroy existing data
in these tables. It is not a migration or upgrade; changing an existing database is the Host's own migration, not part of
this package.

## 1. maa_language_core_languages

The canonical registry of supported languages.

| Column                 | Type           | Description                                                                 |
|:-----------------------|:---------------|:----------------------------------------------------------------------------|
| `id`                   | `INT UNSIGNED` | Primary Key, auto-increment.                                                |
| `name`                 | `VARCHAR(64)`  | Display Name (e.g., "English (US)").                                        |
| `code`                 | `VARCHAR(16)`  | Language code, the identity; unique under the column collation. Storage and uniqueness do not validate BCP 47 or ISO codes; the service's own grammar is in the Package Reference. |
| `is_active`            | `TINYINT(1)`   | Global activation switch, default `1`.                                      |
| `fallback_language_id` | `INT UNSIGNED` | Pointer to the fallback language (self-reference), `NULL` = none.           |
| `created_at`           | `DATETIME`     | Creation timestamp.                                                         |
| `updated_at`           | `DATETIME`     | Last update timestamp, `NULL` until the first update.                       |

**Keys and constraints:**
*   `PRIMARY KEY (id)`.
*   `UNIQUE KEY uq_maa_language_core_languages_code (code)`.
*   `KEY idx_maa_language_core_languages_is_active (is_active)` and `KEY idx_maa_language_core_languages_fallback (fallback_language_id)`.
*   `fk_maa_language_core_languages_fallback`: `fallback_language_id` references `maa_language_core_languages(id)`, `ON DELETE SET NULL`. The schema does not stop a language from being its own fallback or a fallback cycle (a `CHECK` is impossible on a column with `ON DELETE SET NULL`, and no trigger is used, see [DEC-015](docs/decisions/DEC-015-fallback-integrity-in-guarded-writes.md)): the guarded interfaces (`linkFallbackUnlessCycle`, `LanguageManagementService::setFallbackLanguage`) refuse a self-link and closing a new cycle for the writes that go through them; they neither repair nor globally validate cycles that external SQL stored earlier, and a writer that issues SQL against the table owns the invariant.

## 2. maa_language_core_language_settings

UI-specific configuration for languages. At most one row per language.

| Column        | Type             | Description                                                              |
|:--------------|:-----------------|:-------------------------------------------------------------------------|
| `id`          | `INT UNSIGNED`   | Primary Key, auto-increment. An internal surrogate; no package table references it. |
| `language_id` | `INT UNSIGNED`   | The owning language, `maa_language_core_languages(id)`. Unique.          |
| `direction`   | `ENUM(ltr, rtl)` | Text direction. Default `ltr`.                                           |
| `icon`        | `VARCHAR(255)`   | Path or URL to the flag icon, stored as supplied; `NULL` = none.         |
| `sort_order`  | `INT`            | Display priority (Lower = Earlier), default `0`, not unique. One global sequence. |

**Keys and constraints:**
*   `PRIMARY KEY (id)`.
*   `UNIQUE KEY uq_maa_language_core_language_settings_language (language_id)`: at most one settings row per language. The
    key forbids a second row; it does not require a row, so the settings row is optional and a language can have none
    (the Operational Read contracts join it with a `LEFT JOIN`, and `LanguageDirectoryEntryDTO::hasSettings()` tells).
    The repositories write a row by `language_id`, and an upsert updates the existing row instead of adding a second one; the sort-position read and move are global over the table.
*   `KEY idx_maa_language_core_language_settings_sort_order (sort_order)`.
*   `fk_maa_language_core_language_settings_language`: `language_id` references `maa_language_core_languages(id)`, `ON DELETE CASCADE`.

`id` values can have gaps (an `INSERT ... ON DUPLICATE KEY UPDATE` that updates an existing row may still consume an
auto-increment value); treat the value as an identity, not as a count.

## 3. Host tables

The package has no foreign key and no join to a Host table. A Host table may reference
`maa_language_core_languages(id)` with its own foreign key; that is a Host decision and is not part of this schema.
