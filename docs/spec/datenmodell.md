# Datenmodell v1 (P0-04, P0-18)

Status: verbindlich für Schema-Version `4` (v1 + `fc_entries.consent_withdrawn_gmt` in v2 + Vorgangsnummer, Sprache und Double-Opt-in-Spalten in v3 + Indizes `created` und `user_id` in v4, siehe „Schema-Versionen“). Maßgeblich im Zweifel: `src/Database/Schema.php`. Alle Tabellen tragen das WordPress-Präfix (`$wpdb->prefix`), Engine InnoDB, Zeichensatz `$wpdb->get_charset_collate()`. Alle Zeitstempel sind `DATETIME` in **UTC** (`gmdate('Y-m-d H:i:s')`), Spaltennamen enden auf `_gmt`.

Keine Fremdschlüssel-Constraints auf Datenbankebene (WordPress-`dbDelta` unterstützt sie nicht zuverlässig, MyISAM-Altinstallationen). Referenzielle Integrität wird in den Repositories durchgesetzt; jede Löschung läuft über den `EntryDeletionService` bzw. `FormRepository::delete()`.

## Tabellen

### `fc_forms`

| Spalte | Typ | Hinweis |
|---|---|---|
| `id` | BIGINT UNSIGNED AUTO_INCREMENT PK | interne ID |
| `public_id` | CHAR(16) NOT NULL UNIQUE | zufällig, `[a-z0-9]`, in Shortcode/Block/REST verwendet |
| `title` | VARCHAR(190) NOT NULL | |
| `status` | VARCHAR(20) NOT NULL | `draft`, `published`, `paused`, `archived` |
| `schema_json` | LONGTEXT NOT NULL | aktueller Arbeitsstand (Entwurf) |
| `schema_version` | INT UNSIGNED NOT NULL | Version des JSON-Formats (`1`) |
| `revision` | INT UNSIGNED NOT NULL DEFAULT 1 | +1 bei jedem Speichern; optimistische Sperre |
| `published_version_id` | BIGINT UNSIGNED NULL | → `fc_form_versions.id` |
| `settings_json` | LONGTEXT NOT NULL | Benachrichtigung, Bestätigung, Darstellung, Retention-Override |
| `created_by` | BIGINT UNSIGNED NOT NULL | WP-User-ID |
| `created_gmt`, `updated_gmt` | DATETIME NOT NULL | |

Indizes: `UNIQUE public_id`, `KEY status (status)`, `KEY updated (updated_gmt)`.

### `fc_form_versions`

Unveränderliche Schnappschüsse; jede Veröffentlichung erzeugt eine Zeile. Entries verweisen darauf, damit historische Antworten lesbar bleiben (P2-16).

| Spalte | Typ |
|---|---|
| `id` | BIGINT UNSIGNED PK |
| `form_id` | BIGINT UNSIGNED NOT NULL |
| `version_no` | INT UNSIGNED NOT NULL (1, 2, …) |
| `schema_json` | LONGTEXT NOT NULL |
| `schema_hash` | CHAR(64) NOT NULL (SHA-256 des kanonischen JSON) |
| `created_gmt` | DATETIME NOT NULL |

Indizes: `UNIQUE form_version (form_id, version_no)`.

### `fc_entries`

| Spalte | Typ | Hinweis |
|---|---|---|
| `id` | BIGINT UNSIGNED PK | |
| `form_id` | BIGINT UNSIGNED NOT NULL | |
| `form_version_id` | BIGINT UNSIGNED NOT NULL | Schema zum Zeitpunkt der Einsendung |
| `status` | VARCHAR(20) NOT NULL | `new`, `read`, `archived`, `spam`, `trash` |
| `previous_status` | VARCHAR(20) NULL | für Wiederherstellung aus Papierkorb |
| `request_key` | CHAR(64) NOT NULL UNIQUE | Idempotenz: SHA-256(form_id + Submission-Token-Nonce) |
| `spam_reason` | VARCHAR(40) NULL | `honeypot`, `too_fast`, `blocklist`, `pow_missing`, `pow_invalid`, `pow_replayed`, Erweiterungen; bei einem Eintrag, der **kein** Spam ist, nur der Vermerk `pow_skipped` (ohne JavaScript, ohne Proof-of-Work-Lösung, SET-FC-P4-08) |
| `source_url` | VARCHAR(2048) NULL | Seite der Einsendung, ohne Query-String |
| `source_post_id` | BIGINT UNSIGNED NULL | |
| `user_id` | BIGINT UNSIGNED NULL | eingeloggter Nutzer |
| `context_json` | TEXT NULL | validierter Suite-Kontext (nur Typ+ID) |
| `consent_json` | TEXT NULL | Consent-Feld-ID, Text-Hash, Version, Zeit |
| `created_gmt` | DATETIME NOT NULL | |
| `updated_gmt` | DATETIME NOT NULL | |
| `trashed_gmt` | DATETIME NULL | |
| `expires_gmt` | DATETIME NULL | Retention-Ablauf, NULL = manuell |
| `anonymized_gmt` | DATETIME NULL | gesetzt, wenn der Eraser im Modus `anonymize` lief |
| `consent_withdrawn_gmt` | DATETIME NULL | Schema v2: Zeitpunkt des erfassten Einwilligungswiderrufs (`ConsentService::withdraw()`); einmal gesetzt, nie überschrieben. Gesetzt ⇒ keine neuen Mail-/Connector-Jobs |
| `entry_number` | VARCHAR(40) NULL | Schema v3: Vorgangsnummer (SET-FC-29, `EntryNumbers`), z. B. `REQ-2026-0042`; NULL, solange `general.entry_number_format` leer ist |
| `locale` | VARCHAR(20) NULL | Schema v3: Sprache der Seite mit dem Formular (SET-FC-21, WPML/Polylang); Grundlage für Texte und Mails in dieser Sprache |
| `confirmation_status` | VARCHAR(10) NULL | Schema v3: Double-Opt-in (SET-FC-10): `pending` oder `confirmed`; NULL = Formular ohne Double-Opt-in |
| `confirmation_token` | CHAR(64) NULL | Schema v3: SHA-256 des zuletzt verschickten Bestätigungslinks (der Link selbst wird nie gespeichert) |
| `confirmed_gmt` | DATETIME NULL | Schema v3: Zeitpunkt der Bestätigung (keine IP) |
| `unconfirmed_until_gmt` | DATETIME NULL | Schema v3: bis dahin unbestätigte Einträge löscht die Bereinigung (`delete_after_days` des Formulars) |

Indizes: `UNIQUE request_key`, `KEY form_status_created (form_id, status, created_gmt)`, `KEY status_created (status, created_gmt)`, `KEY expires (expires_gmt)`, `KEY trashed (trashed_gmt)`, `KEY consent_withdrawn (consent_withdrawn_gmt)` (v2, Listenfilter „Einwilligung widerrufen“), `KEY entry_number (entry_number)` (v3, Suche nach Vorgangsnummer), `KEY unconfirmed (confirmation_status, unconfirmed_until_gmt)` (v3, Bereinigung unbestätigter Double-Opt-in-Einträge), `KEY created (created_gmt, id)` (v4, Eintragsliste ohne Formularfilter nach Datum sortiert, ohne Filesort), `KEY user_id (user_id)` (v4, Datenschutz-Export/-Löschung nach Benutzer).

Keine IP-Adresse, kein User-Agent.

### `fc_entry_values`

| Spalte | Typ |
|---|---|
| `id` | BIGINT UNSIGNED PK |
| `entry_id` | BIGINT UNSIGNED NOT NULL |
| `field_id` | VARCHAR(40) NOT NULL (stabile Feld-ID aus Schema) |
| `value` | LONGTEXT NOT NULL (Skalare als String; Mehrfachwerte als JSON-Array) |
| `is_multi` | TINYINT(1) NOT NULL DEFAULT 0 |

Indizes: `UNIQUE entry_field (entry_id, field_id)`, `KEY field_value (field_id, value(64))` (Privacy-Suche per E-Mail).

### `fc_entry_notes`

| Spalte | Typ |
|---|---|
| `id` | BIGINT UNSIGNED PK |
| `entry_id` | BIGINT UNSIGNED NOT NULL |
| `user_id` | BIGINT UNSIGNED NOT NULL |
| `type` | VARCHAR(20) NOT NULL (`note`, `audit`) |
| `message` | TEXT NOT NULL |
| `created_gmt` | DATETIME NOT NULL |

Audit-Einträge (Statuswechsel, Export, Retry) enthalten nur Aktionscode und Benutzer, keine Feldwerte. Index `KEY entry (entry_id, created_gmt)`.

### `fc_jobs` (Outbox/Queue)

| Spalte | Typ |
|---|---|
| `id` | BIGINT UNSIGNED PK |
| `type` | VARCHAR(60) NOT NULL (Jobtypen siehe unten) |
| `entry_id` | BIGINT UNSIGNED NULL |
| `form_id` | BIGINT UNSIGNED NULL |
| `idempotency_key` | VARCHAR(191) NOT NULL UNIQUE |
| `payload_json` | LONGTEXT NOT NULL (nur Referenzen/Konfiguration, **keine Feldwerte**; Werte werden beim Ausführen frisch geladen) |
| `status` | VARCHAR(20) NOT NULL |
| `attempts` | SMALLINT UNSIGNED NOT NULL DEFAULT 0 |
| `max_attempts` | SMALLINT UNSIGNED NOT NULL DEFAULT 8 |
| `run_after_gmt` | DATETIME NOT NULL |
| `locked_until_gmt` | DATETIME NULL |
| `lock_token` | CHAR(32) NULL |
| `last_error_code` | VARCHAR(60) NULL |
| `last_error_message` | VARCHAR(255) NULL (redigiert) |
| `result_json` | TEXT NULL (z. B. Remote-ID) |
| `created_gmt`, `updated_gmt`, `finished_gmt` | DATETIME |

Indizes: `UNIQUE idempotency_key`, `KEY runnable (status, run_after_gmt)`, `KEY entry (entry_id)`.

Jobtypen des Kerns (Handler über den internen Filter `form_captain_job_handlers`; ein Job ohne Handler endet mit `no_handler`):

| Typ | Zweck | Quelle |
|---|---|---|
| `mail.admin` | Benachrichtigung an die Empfänger des Formulars (auch „erneut senden“) | `OutboxPlanner`, `EntryService` |
| `mail.confirmation` | Bestätigungsmail an die einsendende Person | `OutboxPlanner` |
| `mail.double_opt_in` | Mail mit Bestätigungslink (SET-FC-10) | `OutboxPlanner`, `DoubleOptIn::JOB_TYPE` |
| `connector.action` | Formularaktion eines Connectors oder eine eingebaute Aktion `core.notify_admin`, `core.set_status`, `core.anonymize_after`, `core.handoff` (Schlüssel `action_key` im Payload); auch die Ereignis-Jobs nach `entry_created` (Vertrag 1.4.0, `ConnectorEvents`) | `OutboxPlanner`, `ConnectorEvents`, `CoreActions` |
| `core.anonymize` | verzögerte Anonymisierung aus der Aktion `core.anonymize_after` | `CoreActions::ANONYMIZE_JOB` |
| `cleanup.retention` | tägliche Bereinigung (`task = run`) und Neuberechnung der Ablaufdaten nach Fristwechsel (`task = recalculate`) | `RetentionService` |
| `network.migrate` | Massenmigration aller Websites im Netzwerk, ein Job je Abschnitt | `NetworkMigration` (nur Multisite) |

Mit `mail.` beginnende Jobs, die endgültig scheitern (`dead`), lösen `form_captain_notification_failed_v1` aus (api-v1.md). Öffentliche Ereignisse laufen nicht über einen Job (kein Typ `event.dispatch`).

### `fc_files` (Altlast, von Form Captain Pro nicht genutzt)

Ursprünglich für Pro-Uploads reserviert. Form Captain Pro speichert seine Upload-Datensätze in einer eigenen Tabelle `{prefix}fcp_files` (captain-pro `docs/FORM-PRO.md`, Abschnitt Uploads) und benutzt keine Kerntabellen. Der Kern legt `fc_files` weiterhin an (Schema-Verify erwartet alle Tabellen aus `Tables::ALL`) und löscht beim Endlöschen eines Eintrags dessen Zeilen (`EntryRepository::delete_file_rows()`), damit fremde Erweiterungen, die die Tabelle doch beschreiben, konsistent bleiben. Neue Erweiterungen sollen eigene Tabellen anlegen. Spalten:

`id`, `entry_id`, `field_id`, `storage_key` VARCHAR(191) (zufälliger Name), `original_name` VARCHAR(255), `mime` VARCHAR(100), `size` BIGINT, `sha256` CHAR(64), `status` (Vorgabe `quarantine`), `created_gmt`, `expires_gmt`. Indizes `UNIQUE storage_key`, `KEY entry (entry_id)`. Die Dateien selbst löschen Erweiterungen über den Filter `form_captain_delete_entry_files_v1`, den der Kern bei jeder Endlöschung aufruft (auch Erasure und Retention).

### `fc_rate_limits`

`bucket` CHAR(64) PK (HMAC aus Formular + IP + Tagessalt), `form_id`, `hits` INT, `window_start_gmt` DATETIME. Index `KEY window_start (window_start_gmt)`. Bereinigung stündlich.

### `fc_log`

`id`, `level` (`debug`, `info`, `warning`, `error`), `code` VARCHAR(60), `correlation_id` CHAR(32), `form_id`, `entry_id`, `job_id`, `message` VARCHAR(255) (redigiert), `created_gmt`. Index `KEY created (created_gmt)`, `KEY correlation (correlation_id)`. Aufbewahrung nach Einstellung `privacy.log_days` (1–365, Vorgabe 30 Tage; Filter `form_captain_log_days_v1`, bis 3650).

## Schema-Versionen (`Migrator::TARGET_VERSION`)

| Version | Schritt | Inhalt | Verify |
|---|---|---|---|
| 1 | `install_v1()` | alle Tabellen per `dbDelta()` | alle Tabellen aus `Tables::ALL` vorhanden |
| 2 | `migrate_v2()` | `fc_entries.consent_withdrawn_gmt DATETIME NULL` + `KEY consent_withdrawn` per `dbDelta()` (idempotent) | zusätzlich Spalte `consent_withdrawn_gmt` vorhanden |
| 3 | `migrate_v3()` | `fc_entries.entry_number`, `locale`, `confirmation_status`, `confirmation_token`, `confirmed_gmt`, `unconfirmed_until_gmt` + `KEY entry_number`, `KEY unconfirmed` per `dbDelta()` (ein Schritt für SET-FC-29 und SET-FC-10/21, idempotent) | zusätzlich alle Spalten aus `Migrator::V3_COLUMNS` vorhanden |
| 4 | `migrate_v4()` | nur Indizes: `fc_entries` `KEY created (created_gmt, id)` und `KEY user_id (user_id)` per `dbDelta()` (additiv, idempotent) | zusätzlich Indizes `created` und `user_id` vorhanden (`Migrator::V4_INDEXES`, Test `tests/integration/Entries/EntryIndexesTest.php`) |

`Schema::definitions()` beschreibt immer den aktuellen Stand; eine Neuinstallation (Schritte 1–4) und ein Upgrade von v1, v2 oder v3 ergeben dasselbe Schema (Test `tests/integration/Privacy/ConsentWithdrawalTest.php`). Downgrade-Schutz unverändert: `form_captain_db_version > TARGET_VERSION` → `schema_newer_than_plugin`, keine Änderung.

## Optionen (`wp_options`)

Je Website (bei Multisite in den Optionen jeder Website). Alle werden bei bestätigter Datenlöschung von `Uninstaller` entfernt (`Uninstaller::OPTIONS` und die Präfixe unten).

| Option | Inhalt | autoload |
|---|---|---|
| `form_captain_db_version` | installierte Schema-Version (int) | yes |
| `form_captain_migration_state` | `{target, step, started_gmt, error}` während laufender Migration | no |
| `form_captain_settings` | globale Einstellungen (Schema siehe `docs/spec/einstellungen.md`) | yes |
| `form_captain_settings_migrations` | Merker erledigter Einstellungsmigrationen (`SettingsMigrations`) | yes |
| `form_captain_settings_changelog` | Änderungsprotokoll der Einstellungen, höchstens 1000 Einträge (einstellungen.md, SET-FC-15) | no |
| `form_captain_secret` | 64-Byte-Zufallsschlüssel (hex) für HMAC; nie ausgegeben | no |
| `form_captain_secret_previous`, `form_captain_secret_previous_until` | vorheriger Schlüssel und Ende seiner Gültigkeit nach einer Schlüsselrotation | no |
| `form_captain_rl_salt` | Tagessalz für die Sendegrenzen (`RateLimiter`) | no |
| `form_captain_connectors` | Opt-in-Zustand je Connector-Key | no |
| `form_captain_i18n_{form_id}` | Übersetzungen eines Formulars je Sprache (SET-FC-21, `Translations`) | no |
| `form_captain_entry_seq_{jahr\|all}` | Zähler der Vorgangsnummern (`EntryNumbers`) | no |
| `form_captain_import_{form_id}` | Bericht eines Formularimports (Quelle, Befunde, Feldzuordnung) samt Liste der Eintragsimporte in dieses Formular (`ImportService`) | no |
| `form_captain_entry_import_runs` | letzte Läufe des CSV-Eintragsimports (`EntryImportService`) | no |
| `form_captain_retention_modes` | zuletzt bekannte Aufbewahrung je Formular (Erkennung eines Fristwechsels) | no |
| `form_captain_last_cleanup`, `form_captain_last_cleanup_at`, `form_captain_cleanup_failures` | Kennzahlen, Zeitpunkt und Fehlschläge der letzten Bereinigung (Systemstatus) | no |
| `form_captain_setup_steps` | erledigte Schritte der Ersteinrichtung | no |
| `form_captain_activation_redirect` | einmalige Weiterleitung nach der Aktivierung (danach gelöscht) | yes (WordPress-Vorgabe) |
| `form_captain_install_pending` | Website im Netzwerk wartet auf ihre Einrichtung (`Network`) | no |

Netzwerkweit (Multisite, `get_site_option()`):

| Option | Inhalt |
|---|---|
| `form_captain_network` | Aktivierungsart, Fortschritt der Massenmigration, Schalter Superadmin-Zugriff auf Einträge, Erlaubnis zur Datenlöschung je Website, Vorgaben für neue Websites (`NetworkSettings`, docs/planung/multisite.md); nie Inhalte |

`form_captain_worker_lock` steht nur noch in der Löschliste des Uninstallers (Altlast früherer Versionen).

## Integrität und Löschsemantik (P0-18)

- **Eindeutige Schlüssel:** `fc_forms.public_id`, `fc_entries.request_key`, `fc_entry_values(entry_id, field_id)`, `fc_jobs.idempotency_key`, `fc_form_versions(form_id, version_no)`.
- **Transaktionen:** Submission schreibt `fc_entries`, `fc_entry_values` und die Outbox-Jobs in **einer** Transaktion (`START TRANSACTION … COMMIT`). Ohne Transaktionsunterstützung (MyISAM): Reihenfolge Entry → Werte → Jobs; bei Fehler werden bereits geschriebene Zeilen kompensierend gelöscht; ein Integritätscheck im Systemstatus meldet Entries ohne Werte. Öffentliche Events (`form_captain_entry_created_v1`) werden erst **nach** `COMMIT` direkt ausgelöst (kein eigener Job).
- **Soft-Delete:** Entry-Status `trash` + `trashed_gmt`; `trashed_gmt` wird auch beim Wechsel nach `spam` gesetzt (Beginn der Löschfrist für Spam); Wiederherstellung innerhalb der Papierkorbfrist `privacy.trash_days` (Vorgabe 30 Tage, `previous_status`). Danach endgültige Löschung durch den Bereinigungsjob.
- **Einwilligungswiderruf:** `consent_withdrawn_gmt` setzen → offene `mail.*`-/`connector.*`-Jobs → `cancelled` (Code `consent_withdrawn`) → Audit-Notiz `consent_withdrawn_{source}` → Event `form_captain_consent_withdrawn_v1` → optional Anonymisierung oder Hard-Delete (Grund `consent_withdrawn`).
- **Hard-Delete Entry:** Reihenfolge: offene Jobs des Entries → `cancelled` (P4-18) → Dateien (Filter `form_captain_delete_entry_files_v1`, danach Zeilen in `fc_files`) → `fc_entry_values` → `fc_entry_notes` → `fc_entries` → Event `form_captain_entry_deleted_v1` (nur IDs).
- **Formular löschen:** nur möglich, wenn der Nutzer `form_captain_manage_forms` **und** `form_captain_delete_entries` hat oder das Formular keine Entries hat. Sonst Archivieren. Formularlöschung löscht Entries nach obiger Regel batchweise.
- **Teilweiser DB-Ausfall:** Fehlgeschlagene Submission → Rollback, Antwort `storage_failed` (HTTP 503), Besucher sieht neutrale Meldung, Eingaben bleiben im Formular erhalten. Keine Mail ohne gespeicherten Entry.
- **Datenexport/-import** von Formularen enthält niemals Entries, Dateien oder Secrets.
