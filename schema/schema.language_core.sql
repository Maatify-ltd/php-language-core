/* ==========================================================
 * maatify/php-language-core — canonical schema
 * ----------------------------------------------------------
 * Tables (prefix `maa_language_core_`, Package Building §6):
 *   1) maa_language_core_languages          language identity
 *   2) maa_language_core_language_settings  UI presentation settings
 *
 * Policies
 * - Primary key: every table has `PRIMARY KEY (id)`.
 * - Soft delete: none. Rows are never soft-deleted; the Package has
 *   no delete operation (a row is hidden with `is_active = 0`).
 * - Display order: `maa_language_core_language_settings.sort_order`,
 *   lower = earlier. One global sequence (no scope column), moved with
 *   maatify/php-persistence Ordering (moveSortOrder / getNextSortOrder)
 *   or set at creation (upsert's initial position).
 * - Uniqueness: one row per canonical `code`; at most one settings row
 *   per language (`language_id` is unique, `id` is the row identity).
 * - Foreign keys, both inside this Package only:
 *     fallback_language_id -> maa_language_core_languages.id  ON DELETE SET NULL
 *     language_id          -> maa_language_core_languages.id  ON DELETE CASCADE
 *   No FK and no JOIN to a Host table. Host tables MAY reference
 *   `maa_language_core_languages.id` with their own FK; that is a
 *   Host decision and not part of this Package.
 * - Charset/collation: utf8mb4 / utf8mb4_unicode_ci. `code` is matched
 *   case-insensitively by this collation; the Package reads the stored
 *   value verbatim.
 * - Install: this file is DESTRUCTIVE (DROP TABLE IF EXISTS first); run it
 *   only on a fresh database. Upgrading an existing database is the
 *   Host's migration, not part of this Package.
 * ========================================================== */

SET FOREIGN_KEY_CHECKS=0;

DROP TABLE IF EXISTS maa_language_core_language_settings;
DROP TABLE IF EXISTS maa_language_core_languages;

SET FOREIGN_KEY_CHECKS=1;


/* ==========================================================
 * 1) Languages (IDENTITY ONLY)
 * ----------------------------------------------------------
 * A language as a stable identity: en, en-US, ar, ar-EG.
 * Minimal; no translation data, no presentation logic.
 * ========================================================== */

CREATE TABLE maa_language_core_languages (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT
        COMMENT 'Internal numeric identity of the language',

    name VARCHAR(64) NOT NULL
        COMMENT 'Human-readable display name (UI-level only)',

    code VARCHAR(16) NOT NULL
        COMMENT 'Canonical language code, BCP 47 / ISO-compatible (en, en-US, ar, ar-EG); unique',

    is_active TINYINT(1) NOT NULL DEFAULT 1
        COMMENT '1 = language is offered by the application layer, 0 = hidden',

    fallback_language_id INT UNSIGNED NULL
        COMMENT 'Optional regional-to-base fallback (ar-EG -> ar): maa_language_core_languages.id, NULL = none',

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        COMMENT 'Creation timestamp',

    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
        COMMENT 'Last update timestamp, NULL until the first update',

    PRIMARY KEY (id),
    UNIQUE KEY uq_maa_language_core_languages_code (code),
    KEY idx_maa_language_core_languages_is_active (is_active),
    KEY idx_maa_language_core_languages_fallback (fallback_language_id),

    CONSTRAINT fk_maa_language_core_languages_fallback
        FOREIGN KEY (fallback_language_id)
            REFERENCES maa_language_core_languages (id)
            ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
    COMMENT='System-wide language identity. No translation or UI logic. Kernel-grade stable concept.';


/* ==========================================================
 * 2) Language Settings (UI / PRESENTATION ONLY)
 * ----------------------------------------------------------
 * Presentation-level concerns: text direction, display order,
 * icon / flag. Must not influence authorization, translation
 * logic or kernel business rules.
 * ========================================================== */

CREATE TABLE maa_language_core_language_settings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT
        COMMENT 'Internal numeric identity of the settings row',

    language_id INT UNSIGNED NOT NULL
        COMMENT 'Owning language (maa_language_core_languages.id); at most one settings row per language',

    direction ENUM('ltr','rtl') NOT NULL DEFAULT 'ltr'
        COMMENT 'Text direction for UI rendering',

    icon VARCHAR(255) NULL
        COMMENT 'Optional icon / flag path or URL, stored as supplied',

    sort_order INT NOT NULL DEFAULT 0
        COMMENT 'UI display position, lower = earlier (one global sequence)',

    PRIMARY KEY (id),
    UNIQUE KEY uq_maa_language_core_language_settings_language (language_id),
    KEY idx_maa_language_core_language_settings_sort_order (sort_order),

    CONSTRAINT fk_maa_language_core_language_settings_language
        FOREIGN KEY (language_id)
            REFERENCES maa_language_core_languages (id)
            ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
    COMMENT='UI-only language presentation settings. Not part of kernel logic.';
