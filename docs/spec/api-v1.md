# Öffentliche API v1 (P0-09, P8-01, P8-24)

Nur das in diesem Dokument Aufgeführte ist öffentliche API. Klassen unter `FormCaptain\` außerhalb von `FormCaptain\Integrations\` (Interfaces) und `FormCaptain\Api\` sowie Tabellen sind **intern**.

## Version

```php
FORM_CAPTAIN_CONTRACT_VERSION // '1.6.0' (seit 08.12.2026; 1.0.0 → 1.1.0 → 1.2.0 → 1.3.0 → 1.4.0 → 1.5.0 → 1.6.0 jeweils additiv)
form_captain_contract_version(): string
```

- **1.1.0** (16.11.2026): „Erweiterungspunkte für Pro-Funktionen“, `form_captain_validate_v1`, `context_ref` in `form_captain_get_render_v1`, Versionsbindung `version_for`.
- **1.2.0** (23.11.2026, Einstellungs-Baustein): `form_captain_settings_fields_v1`, `form_captain_mail_attachments_v1`, `form_captain_editor_extensions_v1`, `form_captain_captcha_providers_v1`, `form_captain_accepted_context_purposes_v1`, `form_captain_minimum_db_versions_v1`, `form_captain_entry_pending_v1` (SET-FC-P4-04) und alle Filter unter „Einstellungen und Geschäftsregeln“. Einige davon kamen nach dem 16.11. noch unter der Nummer 1.1.0 hinzu; ein Add-on, das einen dieser Punkte braucht, prüft auf `1.2.0` oder neuer (vorher wird der Filter nur nicht angewendet).
- **1.3.0** (23.11.2026, Abschluss der Prüfphase): `form_captain_settings_covered_hints_v1` (Add-on meldet Hinweiszeilen ohne eigenes Einstellungsfeld ab, SET-FC-P6-01), mehrere Dateien je Upload-Feld (Kontext `files` in `form_captain_validate_field_v1`, `multiple_files` in `form_captain_render_field_v1`, SET-FC-39) und `form_captain_pow_nojs_rate_limit_v1` (SET-FC-P4-08). Ein Add-on prüft auf `1.3.0` oder neuer; ältere Kerne geben nur eine Datei (`file`) und kennen den Filter nicht.
- **1.4.0** (23.11.2026, SET-FC-40): weitere Ereignisse für Formularaktionen – `events` in `form_captain_register_action_v1` nimmt neben `entry_created` auch `entry_status_changed`, `consent_withdrawn` und `entry_deleted` an (Abschnitt „Ereignisse für Formularaktionen“); der Callback bekommt zusätzlich `event` und `event_data`. Ein Add-on prüft auf `1.4.0` oder neuer; ältere Kerne verwerfen die neuen Ereignisnamen still (die Aktion hört dann nur auf `entry_created`) und übergeben weder `event` noch `event_data`. Außerdem `double_opt_in` (bool) in der Formularübersicht von `form_captain_get_form_v1` (wirksames Double-Opt-in, z. B. für die Warnung im Produkteditor von Form Captain Pro, SET-FC-P2-7a); ältere Kerne liefern den Schlüssel nicht.
- **1.5.0** (24.11.2026, SET-FC-36, Entscheidung 23): Formularinhalte je Sprache – Filter `form_captain_translation_providers_v1` und Interface `FormCaptain\Integrations\TranslationProviderInterface` (Abschnitt „Mehrsprachigkeit“). Der Kern bringt Adapter für WPML und Polylang mit. Außerdem `locale` im Einwilligungsnachweis (`consent_json`) und die Spalte `meta:locale` im CSV-Export. Ein Add-on, das einen eigenen Anbieter anmeldet, prüft auf `1.5.0` oder neuer; ältere Kerne wenden den Filter nicht an.
- **1.6.0** (08.12.2026, REV-FC-01): Aktion `form_captain_entry_stored_v1` – nach dem Commit jeder gespeicherten öffentlichen Einsendung genau einmal, auch für Spam und für Einträge, die auf die Double-Opt-in-Bestätigung warten. Ein Add-on, das Daten der Anfrage (z. B. Uploads) daran verknüpft, prüft auf `1.6.0` oder neuer; ältere Kerne feuern die Aktion nicht (dann weiter `entry_created_v1`/`entry_pending_v1`, Spam bleibt unverknüpft). Außerdem Filter `form_captain_trusted_proxy_hops_v1` (REV-FC-04): bei `X-Forwarded-For` gilt jetzt die rechteste, vom eigenen Proxy angehängte Adresse statt der ersten.

SemVer: Minor = additive Erweiterungen (neue optionale Payload-Schlüssel, neue Funktionen); Major = inkompatibel, neue Namensfamilie `_v2`, `_v1` bleibt mindestens 12 Monate parallel bestehen. Deprecations werden im Changelog geführt.

**Abkündigungsfrist** (verbindlich, `docs/RELEASE.md` Abschnitt 1, Suite-Spezifikation 1.0.0 R-3.7): Eine abgekündigte Action oder ein abgekündigter Filter dieses Vertrags bleibt mindestens **zwei MINOR-Versionen** von `FORM_CAPTAIN_CONTRACT_VERSION` **und** mindestens **sechs Monate** erhalten – es gilt, was später endet – und feuert in dieser Zeit weiter über `do_action_deprecated()` bzw. `apply_filters_deprecated()`. Entfernt wird erst danach und nur mit einer MAJOR-Version.

## Lebenszyklus

| Hook | Wann | Argumente |
|---|---|---|
| `form_captain_loaded_v1` (action) | `plugins_loaded` Prio 20, nachdem Kern bereit | `string $contract_version` |
| `form_captain_admin_menu_built_v1` (action) | nach Registrierung des Menüs | `string $parent_slug` |

Adapter registrieren sich ausschließlich in oder nach `form_captain_loaded_v1`.

## Ereignisse (alle nach Commit; Ausnahme Savepoint-Modus, siehe unten)

| Action | Argumente |
|---|---|
| `form_captain_form_created_v1` | `array $form` (Form-DTO) |
| `form_captain_form_updated_v1` | `array $form`, `string $change` (`saved`, `published`, `paused`, `unpublished`, `archived`) |
| `form_captain_entry_created_v1` | `array $event` (Entry-Event, s. u.) |
| `form_captain_entry_pending_v1` | `int $entry_id`, `int $form_id` – nach dem Commit einer öffentlichen Einsendung, die auf die Double-Opt-in-Bestätigung wartet (SET-FC-P4-04). Keine Werte; `entry_created_v1` folgt erst in der Bestätigungsanfrage. Für Erweiterungen, die Daten dieser Anfrage (z. B. hochgeladene Dateien) dem Eintrag zuordnen müssen |
| `form_captain_entry_stored_v1` | `int $entry_id`, `int $form_id`, `string $status` (`new` oder `spam`) – seit 1.6.0 nach dem Commit **jeder** gespeicherten öffentlichen Einsendung genau einmal: neu, wartend auf Double-Opt-in (Status `new`, vor `entry_pending_v1`) und als Spam eingestuft (REV-FC-01). Feuert vor `entry_created_v1`/`entry_pending_v1`; nie für Importe, Duplikate oder vertrauenswürdige Aufrufe über `form_captain_submit_v1`. Keine Werte. Für Erweiterungen, die Daten der Anfrage (z. B. hochgeladene Dateien) dem Eintrag zuordnen; bestehende Ereignisse unverändert |
| `form_captain_entry_status_changed_v1` | `int $entry_id`, `string $old`, `string $new`, `int $form_id` |
| `form_captain_entry_deleted_v1` | `int $entry_id`, `int $form_id`, `string $reason` (`manual`, `retention`, `erasure`, `anonymized`, `form_deleted`, `consent_withdrawn`, `import_reverted`) |
| `form_captain_entries_imported_v1` | `string $import_id`, `int $form_id`, `int $count` – nach jedem Import-Schritt mit neu angelegten Entries (CSV-Eintragsimport, `docs/planung/import.md` 7); für importierte Entries gibt es kein `entry_created_v1` |
| `form_captain_consent_withdrawn_v1` | `int $entry_id`, `int $form_id`, `string $source` (`admin`, `api`, `cli`, `privacy_request`, `system`), `array $event` (4. Argument, optional per `accepted_args`; s. u.) |
| `form_captain_notification_failed_v1` | `int $entry_id`, `int $form_id`, `string $job_type`, `string $error_code` – nur wenn ein Job mit Typ `mail.*` (`mail.admin`, `mail.confirmation`, `mail.double_opt_in`) endgültig scheitert (Zustand `dead`, keine weiteren Versuche) und zu einem Eintrag gehört; nicht bei einzelnen Fehlversuchen mit Wiederholung, nicht für Connector-Jobs |

`form_captain_entry_created_v1` wird **nicht** für Spam gefeuert.

**Zeitpunkt „nach Commit“ und Savepoint-Modus (FC-2 b).** Alle Ereignisse feuern nach dem `COMMIT` der eigenen Transaktion oder nach Schreibvorgängen im Autocommit. Ausnahme: Ruft Servercode `form_captain_submit_v1()` innerhalb einer **eigenen, noch offenen Transaktion** auf (`@@autocommit = 0`), öffnet Form Captain keine Transaktion, sondern setzt einen Savepoint (`SAVEPOINT fc_submission`, `src/Service/SubmissionService.php`, `begin()`/`commit()`). `form_captain_entry_created_v1` feuert dann nach `RELEASE SAVEPOINT`, also **vor** dem Commit des Aufrufers. Rollt der Aufrufer danach zurück, gibt es den Eintrag nicht mehr, obwohl das Ereignis gefeuert hat. Das Verhalten ist so gewollt und bleibt (kein Aufschieben bis zum äußeren Commit; WordPress hat dafür keinen Hook). Folgen für Listener: Wer im selben Aufruf über `$wpdb` schreibt (z. B. der Consumer der Suite), schreibt in dieselbe Transaktion und wird mit ihr zurückgerollt; wer etwas außerhalb der Datenbank tut (HTTP, Mail), muss damit rechnen, dass der Eintrag nie bestätigt wird, und den Eintrag vor der Wirkung gegenlesen. Der Suite-Katalog nennt das in `wp-workflowmaster` `docs/SPEC-suite-events.md`, R-4.21. Ohne äußere Transaktion (Formular im Frontend, REST, Import) tritt der Fall nicht auf. Der Filter `form_captain_db_in_outer_transaction` (Savepoints in `EntryRepository`, nur für Testumgebungen) wirkt gleich.

**Suite-Katalog.** Die Abbildung dieser Ereignisse auf Suite-Ereignisse `form.*` (Namen, erlaubte Felder, freigegebene Antworten nur über `form_captain_event_value_allowlist_v1`) steht allein in der Suite-Spezifikation (`wp-workflowmaster`, `docs/SPEC-suite-events.md`, Abschnitt 4.6, ab Version 1.0.0-draft.7). Form Captain veröffentlicht keinen eigenen Suite-Vertrag (F-12, FC-3).

### Entry-Event-Payload

```php
[
  'contract'   => '1.5.0',            // FORM_CAPTAIN_CONTRACT_VERSION beim Feuern
  'entry_id'   => 123,
  'form_id'    => 7,
  'form_public_id' => 'a1b2c3d4e5f6g7h8',
  'form_version' => 3,
  'status'     => 'new',
  'created_gmt'=> '2026-11-16T10:00:00Z',
  'request_id' => '9f…',            // Korrelations-ID
  'context'    => ['ref_type' => 'event', 'ref_id' => '42'] | null,
  'values'     => [ 'email' => '…' ], // NUR Felder aus der Allowlist (Filter form_captain_event_value_allowlist_v1, Standard: leer)
]
```

Nie enthalten: IP, User-Agent, vollständige WP-/Woo-Objekte, sensible Felder.

### Consent-Widerruf-Payload (`form_captain_consent_withdrawn_v1`, seit Kern-Schema v2)

Gefeuert **einmal** je Entry, nachdem `consent_withdrawn_gmt` gespeichert und offene `mail.*`-/`connector.*`-Jobs storniert wurden, und **vor** einer optionalen Anonymisierung/Löschung (die ihrerseits `entry_deleted_v1` feuert). Fixture: `tests/fixtures/contract/v1/consent-withdrawn.json`.

```php
[
  'contract'       => '1.5.0',        // FORM_CAPTAIN_CONTRACT_VERSION beim Feuern
  'entry_id'       => 123,
  'form_id'        => 7,
  'form_public_id' => 'a1b2c3d4e5f6g7h8',
  'withdrawn_gmt'  => '2026-11-16T10:00:00Z',
  'source'         => 'admin',
  'then'           => 'keep' | 'anonymize' | 'delete', // geplanter Folgeschritt
]
```

Nie enthalten: Feldwerte, Kontext, Consent-Text, IP, User-Agent. Adapter dürfen Daten im Fremdsystem nur löschen, wenn das vertraglich konfiguriert ist; Standard ist Kennzeichnen. Nach dem Widerruf erhalten Aktionen für diesen Entry keine Jobs mehr (`fail` mit Code `consent_withdrawn`). **Ausnahme (seit 1.4.0, SET-FC-40):** genau ein Job je Aktion, die das Ereignis `consent_withdrawn` abonniert – der Widerruf selbst, nur mit IDs (Abschnitt „Ereignisse für Formularaktionen“). Danach entsteht für den Entry kein weiterer Job, auch nicht für Statuswechsel oder die Löschung.

## Funktionen

```php
form_captain_get_form_v1( int|string $form_id ): array|WP_Error
form_captain_get_entry_v1( int $entry_id, array $scopes = ['meta'] ): array|WP_Error
form_captain_submit_v1( int|string $form_id, array $payload, array $context = [] ): array
form_captain_register_action_v1( string $key, array $definition, callable $callback ): true|WP_Error
form_captain_get_render_v1( int|string $form_id, array $args = [] ): string // $args: context (signierter Wert, nur aus PHP), title, seit 1.1.0 context_ref {purpose, ref_type, ref_id} für den Ausgabeweg public_endpoint
form_captain_sign_context_v1( string $purpose, int $form_id, string $ref_type, string $ref_id, int $ttl = 0 ): array
form_captain_register_context_purpose_v1( string $purpose, array $definition ): true|WP_Error
form_captain_validate_v1( int|string $form_id, array $values, array $only = [] ): array|WP_Error // seit 1.1.0: prüft gegen die veröffentlichte Version, speichert nichts; nur Fehler der Felder in $only (leer = alle); Rückgabe {valid, errors, codes}
```

Signierter Suite-Kontext: siehe [`suite-kontext.md`](suite-kontext.md).

- `get_form_v1`: Form-DTO `{id, public_id, title, status, version, fields:[{id,key,type,label,required,sensitive,options}], double_opt_in}`; `double_opt_in` (bool, seit 1.4.0) ist `true`, wenn Double-Opt-in für das Formular wirksam ist – eingeschaltet und ein E-Mail-Feld der veröffentlichten Version gewählt, nach dem Filter `form_captain_double_opt_in_v1`; dieselbe Prüfung wie bei einer öffentlichen Einsendung (`DoubleOptIn::required_for()`); erfordert `form_captain_manage_forms` **oder** `published`-Status (dann ohne `hidden`-Defaults).
- `get_entry_v1`: Scopes `meta` (Status, Zeiten, Form-ID, `anonymized`/`anonymized_gmt`, `consent_withdrawn`/`consent_withdrawn_gmt` – additiv seit Schema v2), `values` (alle nicht sensiblen Werte), `sensitive` (auch sensible). Erfordert `form_captain_read_entries`; `sensitive` zusätzlich `form_captain_export_entries`. Im Cron-/Job-Kontext prüft der Kern die Rechte über die vom Admin freigegebene Aktionskonfiguration.
- `submit_v1`: programmatische Einsendung durch vertrauenswürdigen Servercode; durchläuft dieselbe Validierung, aber kein Honeypot/Mindestzeit. `$context` kann `['signed_context' => '…']` enthalten. Rückgabe: Ergebnisobjekt.
- `get_render_v1`: HTML für Einbettung (z. B. Pass Captain).

### Ergebnisobjekt

Zusätzlich: `detail_code` (nur bei vertrauenswürdigen PHP-Aufrufen, z. B. genauer Kontext-Fehlercode) und in REST-Antworten `error_codes` (field_id => Fehlercode, maschinenlesbar neben den übersetzten `errors`).

```php
['success' => bool, 'code' => 'created'|'validation_failed'|…, 'form_id' => 7, 'entry_id' => 123|null, 'request_id' => '…', 'errors' => ['f_x' => 'message']]
```

### Formular-Einstellungen für Suite-Kontext und Ausgabe

| Schlüssel | Bedeutung |
|---|---|
| `accepted_context_purposes` | Liste der Kontext-Zwecke, die dieses Formular akzeptiert (leer = keiner) |
| `context_required` | bool – Einsendung ohne gültigen signierten Kontext wird abgelehnt (`invalid_context`) |
| `submit_label` | Beschriftung des Absende-Buttons |

## HTTP-Statuscodes der öffentlichen Submission

201 neuer Entry, 200 wiederholter Request (gleiches Ergebnis, keine neuen Jobs), 400 Validierungs-/Token-/Kontextfehler, 403, 404, 405 falsche Methode, 409 Formular nimmt nicht an, 413 zu groß, 415 falscher Content-Type, 429 Rate-Limit, 503 Speicherfehler. Zu schnelle Einsendungen (Mindestzeit) werden als Spam (`too_fast`) gespeichert und dem Besucher neutral bestätigt.

## Fehlercodes (stabil)

`forbidden`, `invalid_nonce`, `invalid_token`, `form_not_found`, `form_not_accepting`, `validation_failed`, `rate_limited`, `spam_suspected`, `payload_too_large`, `too_many_fields`, `storage_failed`, `schema_invalid`, `schema_unsupported`, `revision_conflict`, `incompatible_contract`, `connector_disabled`, `connector_not_found`, `invalid_context`, `context_expired`, `context_replayed`, `job_not_found`, `entry_not_found`, `not_ready`, `context_purpose_unknown`, `invalid_scope`, `invalid_request`, `conflict`, `job_not_retryable`, `method_not_allowed`, `export_too_large`, `internal_error`, `unsupported_media_type` (HTTP 415, Content-Type der Einsendung weder JSON noch Formular-/Multipart-Daten), `context_purpose_duplicate` (`WP_Error` von `form_captain_register_context_purpose_v1()`, wenn der Zweck schon registriert ist).

## Formularaktionen und Connectoren

### `form_captain_register_action_v1( $key, $definition, $callback )`

`$key`: `^[a-z0-9_]+\.[a-z0-9_]+$` (z. B. `reference.create_ticket`). `$definition`:

```php
[
  'label'        => 'Ticket anlegen',
  'version'      => '1.0.0',
  'contract'     => '^1.0',           // erwartete Vertrags-Major
  'connector'    => 'reference',      // Connector-Key oder null
  'settings'     => [ ['key' => 'queue', 'type' => 'text', 'label' => 'Queue', 'required' => true] ],
  'mapping'      => [ ['key' => 'email', 'label' => 'E-Mail', 'types' => ['email'], 'required' => true] ],
  'events'       => ['entry_created'],  // seit 1.4.0 auch 'entry_status_changed', 'consent_withdrawn', 'entry_deleted'
  'requires'     => [],               // z. B. ['entitlement' => 'form.workflows'] nur für Pro
]
```

Callback-Signatur: `function( array $job ): array` mit

```php
$job = ['form_id', 'entry_id', 'idempotency_key', 'action_key', 'instance_id', 'attempt', 'settings' => [...], 'values' => [mapping_key => value], 'context' => [...], 'test_mode' => bool,
        'event' => 'entry_created', 'event_data' => [...]] // event/event_data seit 1.4.0; fehlt event (älterer Kern), ist es entry_created
```

Rückgabe: `['status' => 'success'|'retry'|'fail', 'code' => '…', 'message' => '…', 'remote_id' => '…']`. Exceptions werden als `retry` mit Code `exception` gewertet.

Idempotency-Key: `form-captain:{site_id}:{entry_id}:{action_key}:{action_instance_id}` (Ereignis `entry_created`; Schlüssel der übrigen Ereignisse im nächsten Abschnitt).

### Ereignisse für Formularaktionen (seit 1.4.0, SET-FC-40)

Eine Aktion abonniert Ereignisse über `events` (Standard `['entry_created']`; unbekannte Namen werden verworfen, bleibt nichts übrig, gilt `entry_created`). Für jedes Ereignis entsteht je aktivierter Aktionsinstanz des Formulars, deren Definition das Ereignis nennt, ein Job vom Typ `connector.action`; eine Aktion ohne das Ereignis bekommt keinen Job (auch nicht `entry_created`, wenn sie es nicht nennt). Ausgeführt wird wie bisher nur im Outbox-Worker (Connector deaktiviert → Job pausiert, Rechte-Tor, Wiederholungen). Ziele einer Übergabe (`core.handoff`) warten auf die manuelle Bestätigung und bekommen keine Ereignis-Jobs.

| Ereignis | Ausgelöst von | `values` / `context` | Idempotency-Key |
|---|---|---|---|
| `entry_created` | Einsendung angenommen (wie bisher) | gemappte Werte, Kontext | `form-captain:{site_id}:{entry_id}:{action_key}:{instance_id}` |
| `entry_status_changed` | `form_captain_entry_status_changed_v1` | gemappte Werte wie bei `entry_created` (der Worker liest den Eintrag beim Lauf) | `form-captain:{site_id}:{entry_id}:entry_status_changed:{old}-{new}:{mikrosekunden}:{action_key}:{instance_id}` |
| `consent_withdrawn` | `form_captain_consent_withdrawn_v1` | **nur IDs**: `values` und `context` immer leer, Mapping wird nicht ausgewertet | `form-captain:{site_id}:{entry_id}:consent_withdrawn:{action_key}:{instance_id}` (einmal je Eintrag) |
| `entry_deleted` | `form_captain_entry_deleted_v1` | **nur IDs**: `values` und `context` immer leer, Mapping wird nicht ausgewertet | `form-captain:{site_id}:{entry_id}:entry_deleted:{action_key}:{instance_id}` (einmal je Eintrag) |

`event_data` (alle Ereignisse; nie Feldwerte, IP, User-Agent, Kontext oder Einwilligungstext):

```php
[
  'event'          => 'entry_deleted',     // entry_created | entry_status_changed | consent_withdrawn | entry_deleted
  'contract'       => '1.5.0',             // Vertragsversion beim Anlegen des Jobs
  'entry_id'       => 123,
  'form_id'        => 7,
  'form_public_id' => 'a1b2c3d4e5f6g7h8',
  'entry_number'   => '2026-0042' | null,  // Vorgangsnummer, vor der Löschung gelesen
  'created_gmt'    => '2026-11-16T10:00:00Z',
  // entry_status_changed:
  'old_status'     => 'new', 'new_status' => 'archived', 'changed_gmt' => '2026-11-23T10:00:00Z',
  // consent_withdrawn:
  'withdrawn_gmt'  => '2026-11-23T10:00:00Z', 'source' => 'admin', 'then' => 'keep' | 'anonymize' | 'delete',
  // entry_deleted:
  'deleted_gmt'    => '2026-11-23T10:00:00Z', 'reason' => 'manual' | 'retention' | 'erasure' | 'anonymized' | 'consent_withdrawn',
]
```

Regeln:
- Jobs entstehen nur für Einträge, die Connectoren erhalten konnten: nicht Spam, nicht auf die Double-Opt-in-Bestätigung wartend, nicht importiert. Statuswechsel von oder zu `spam` erzeugen keinen Job.
- `entry_status_changed` verhält sich wie `entry_created`: Der Job hängt am Eintrag und wird mit ihm storniert (Löschung, Anonymisierung, Widerruf); beim Lauf gelten dieselben Prüfungen (`entry_deleted`, `entry_anonymized`, `consent_withdrawn`, `entry_spam`).
- `consent_withdrawn` und `entry_deleted` tragen nur IDs. Der Job hängt nicht am Eintrag (`entry_id` steht nur in der Nutzlast), damit eine Löschung oder Anonymisierung direkt nach dem Widerruf ihn nicht storniert; im Callback ist `entry_id` gesetzt, der Eintrag ist aber evtl. nicht mehr lesbar (keine Feldfreigabe). Formular und aktivierte Aktionsinstanz müssen beim Lauf noch bestehen (sonst `form_not_found`, `action_removed`, `action_disabled`).
- Der Widerruf-Job ist die einzige Ausnahme von „nach dem Widerruf keine Jobs mehr“ (Abschnitt Consent-Widerruf-Payload): Nach dem Widerruf erzeugen weder Statuswechsel noch Löschung oder Anonymisierung einen Job.
- `entry_deleted` entsteht auch bei der Anonymisierung (`reason` = `anonymized`), aber nur einmal je Eintrag. Keine Jobs beim Löschen eines ganzen Formulars (`form_deleted`, die Aktionsinstanzen verschwinden mit ihm) und beim Rückgängigmachen eines Imports (`import_reverted`).
- Nennt die Aktion das Ereignis beim Lauf nicht mehr, endet der Job mit `event_not_subscribed`.
- Ein Testlauf (Integrationen) ruft den Callback mit `event` = `entry_created` und leerem `event_data`.

### Connector-Registry `form_captain_connectors_v1` (Filter)

```php
add_filter( 'form_captain_connectors_v1', fn( array $c ) => $c + [ 'reference' => new MyConnector() ] );
```

Interface `FormCaptain\Integrations\ConnectorInterface`:

```php
public function key(): string;               // stabil, ^[a-z0-9_]+$
public function label(): string;
public function version(): string;           // Plugin-Version
public function contract(): string;          // unterstützte Vertragsversion, z. B. '1.0'
public function capabilities(): array;       // Liste Aktions-Keys
public function requirements(): array;       // ['ok' => bool, 'messages' => [...]]
public function settings_schema(): array;    // globale Connector-Einstellungen
public function register_actions(): void;    // ruft form_captain_register_action_v1
```

Connectoren sind nach Installation **deaktiviert**; nur aktivierte Connectoren dürfen Aktionen ausführen. Inkompatible Major-Version → Zustand `incompatible`, Code `incompatible_contract`.

## Weitere Filter

| Filter | Zweck |
|---|---|
| `form_captain_field_types_v1` | zusätzliche Feldtypen (Pro) |
| `form_captain_condition_evaluators_v1` | zusätzliche Bedingungslogik (Pro). `( array $visible, array $fields, array $values )` → sichtbare Feld-IDs. Maßgeblich für die Serverprüfung ausgeblendeter Felder. |
| `form_captain_event_value_allowlist_v1` | Feld-Keys, die in Entry-Events landen dürfen. `( string[] $field_keys, int $form_id )` → Feld-Keys, Standard leer. |
| `form_captain_delete_entry_files_v1` | Pro löscht Dateien zu Entry. Wird wie eine Action aufgerufen: `( int $entry_id )`, Rückgabe ignoriert. |
| `form_captain_entry_detail_sections_v1` | zusätzliche Abschnitte in Entry-Detail. `( array $sections, array $entry )` → Abschnitte. |
| `form_captain_csv_columns_v1` | zusätzliche CSV-Spalten (nur Metadaten). Spalten: `( array $columns, array $form )` → `key => label`; Werte je Zeile: `form_captain_csv_row` `( array $cells, array $entry )` → `key => Wert` (Name ohne `_v1` aus Version 1.0, bleibt). |
| `form_captain_spam_checks_v1` | zusätzliche Spamprüfungen (z. B. Prüfung eines Captcha-Anbieters, opt-in). `( ?string $reason, array $context, array $values )` → Grund (`^[a-z0-9_]{1,40}$`) oder `null`. `$context`: `form_id`, `public_id`, `trusted`, `raw` (Anfrage), `captcha` (für dieses Formular geltender Anbieter oder `none`), `spam_mode`. |
| `form_captain_signed_context_purposes_v1` | registrierte Kontext-Zwecke |
| `form_captain_accepted_context_purposes_v1` | (seit Contract 1.1.0) Kontext-Zwecke, die ein Formular annimmt: `( string[] $purposes, int $form_id )`. Für das Add-on, dem ein Zweck gehört und das das Formular zuordnet (z. B. Käuferfragebogen an einem Produkt); Signatur, TTL und Prüfungen bleiben unverändert. |
| `form_captain_minimum_db_versions_v1` | Mindestversionen des Datenbankservers für die Warnung im Systemstatus und in Site Health: `( array{mysql:string,mariadb:string} $versions )`, Standard `9.7` / `12.3` (Entscheidung 21). Nur zum Absenken für einen vom Betreiber geprüften Server; ungültige Werte werden ignoriert. Ein älterer Server wird nie gesperrt. |
| `form_captain_pro_active` | Pro meldet sich: `( bool $active )` → bool. Nur für sparsame Hinweise im Free (Dashboard, Integrationen); der Kern zeigt keine Lizenzdaten. Die Hinweiszeilen der Einstellungen richten sich nicht danach, sondern nach angemeldeten Feldern (`form_captain_settings_fields_v1`). |
| `form_captain_entitlement_granted` | `( bool $granted, string $key )` → bool, Standard `false`. Gefragt für jeden Schlüssel in `requires.entitlement` einer Formularaktion (`form_captain_register_action_v1`); `false` → Aktion nicht verfügbar, Code `entitlement_missing`. Der Kern kennt keine Schlüssel und prüft keine Lizenz; antworten darf nur das Add-on, dem der Schlüssel gehört. Das ist ein allgemeines Tor mit Standard „nicht gewährt“, keine Lizenzprüfung; S1 erlaubt es ausdrücklich (Entscheidung 22 (6), SET-FC-P6-02): kein Lizenzcode, keine Rechteschlüssel und keine Lizenzabfragen im Kern. |
| `form_captain_captcha_providers_v1` | (seit 1.2.0) Externe Captcha-Anbieter für die Auswahl `spam.captcha_provider`: `( array $providers )` → `key => { type: 'captcha', label, data, purpose, privacy_url }`; Schlüssel `^[a-z0-9_]{2,40}$`, nicht `none`/`pow`. Die Prüfung der Einsendung läuft über `form_captain_spam_checks_v1`, wenn `$context['captcha']` der eigene Schlüssel ist. |
| `form_captain_render_context_v1` | `( string $context, array $form )` → signierter Kontextwert für die Ausgabe (siehe `suite-kontext.md`). |
| `form_captain_entry_locales_v1` | `( string[] $locales )` → Sprachen, die eine Einsendung als Sprache der Seite mitgeben darf (SET-FC-21); Standard `en_US`, Sprache der Website und installierte Sprachen. |
| `form_captain_client_ip` | `( string $ip )` → Adresse für Rate-Limits; gewinnt über `spam.client_ip_source`. Kein `_v1`, aus Version 1.0. |
| `form_captain_trusted_proxy_hops_v1` | (seit 1.6.0, REV-FC-04) `( int $hops )` → Zahl der eigenen Proxys, die an `X-Forwarded-For` anhängen, Standard 1, begrenzt auf 1–10. Nur bei `spam.client_ip_source` = `x_forwarded_for`: Besucheradresse ist der `$hops`-te Eintrag von rechts; ist die Liste kürzer oder der Eintrag ungültig, gilt `REMOTE_ADDR`. |

**Versionsbindung (seit Contract 1.1.0):** Eine Zweck-Definition für `form_captain_register_context_purpose_v1()` darf `version_for` enthalten: `callable( string $ref_type, string $ref_id, int $form_id ): int` liefert die Versionsnummer, an die der Kontext gebunden ist (0 = aktuelle Version). Nur zusammen mit `submit_check`. Liegt ein verifizierter Kontext vor, rendert und prüft Form Captain gegen diese veröffentlichte Version und speichert den Eintrag mit ihr; fehlt die Version, wird abgelehnt (`invalid_context`, keine andere Version). Die Version kommt nur vom Eigentümer des Zwecks, nie aus der Anfrage. Ältere Kerne ignorieren den Schlüssel.

## Mehrsprachigkeit (seit 1.5.0, SET-FC-36)

Formularinhalte erscheinen in der Sprache der aufgerufenen Seite (Variante A aus `docs/planung/mehrsprachigkeit.md`, Entscheidung 23): ein Formular, eine Feldstruktur, dieselbe `public_id` in allen Sprachen. Feldwerte und Optionswerte werden nie übersetzt; Validierung und Bedingungen arbeiten nur mit IDs und Optionswerten.

### `form_captain_translation_providers_v1` (Filter)

`( TranslationProviderInterface[] $providers )` → Liste. Standard: die Adapter des Kerns für WPML (ab 4.7.0, Texte über String Translation) und Polylang (ab 3.7.0). Ein Add-on hängt einen eigenen Anbieter an oder entfernt einen. Einträge, die das Interface nicht erfüllen, eine ungültige oder doppelte `id()` haben oder eine Ausnahme werfen, werden ignoriert. **Genau ein** Anbieter darf aktiv sein (`is_active()`): Sind mehrere aktiv, nutzt der Kern keinen, zeigt alle Formulare in der Quellsprache und meldet es im Systemstatus (`translation_providers`). Eine installierte, aber zu alte WPML- oder Polylang-Version meldet der Systemstatus ebenfalls (`translation_provider_<id>`); der Adapter bleibt dann aus.

```php
namespace FormCaptain\Integrations;
interface TranslationProviderInterface {
    public function id(): string;                 // ^[a-z0-9_]{2,40}$, z. B. 'wpml', 'polylang'
    public function is_active(): bool;
    public function current_language(): ?string;  // Sprachcode des Plugins, z. B. 'en'
    public function languages(): array;           // aktive Sprachcodes
    public function locale( string $lang ): ?string; // 'en' → 'en_US'
    public function register( string $context, string $name, string $value ): void;
    public function translate( string $context, string $name, string $value, ?string $lang = null ): string; // ohne Übersetzung $value
    public function translated_post_id( int $post_id, string $lang ): ?int;
}
```

- **Registrierung:** beim Veröffentlichen aus dem Snapshot der Version (dazu beim Speichern eines veröffentlichten Formulars die sofort wirksamen Einstellungstexte). Kontext `form-captain/{public_id}`, Namen: `title`, `{field_id}.label|help|placeholder`, `{field_id}.option.{value}` (Werte über 100 Zeichen als `h` + 12 Zeichen MD5), `{field_id}.content` (`html`), `{field_id}.consent_text`, `settings.confirmation.message`, `settings.paused_message`, `settings.confirmation_mail.subject|body`, außerdem `settings.submit_label`, `settings.texts.required_hint|error_summary`, `settings.limits.closed_message`, `settings.double_opt_in.subject|body|pending_message`. Die Admin-Mail wird nicht übersetzt.
- **Quellhash:** Je registriertem Text speichert der Kern den Hash des Quelltexts (Option `form_captain_i18n_{form_id}`, keine Übersetzungen). Ändert sich der Quelltext, gilt eine vorhandene Übersetzung als veraltet: Ausgabe in der Quellsprache, Hinweis im Formular-Editor („N Übersetzungen veraltet“), bis die Übersetzung im Mehrsprachigkeits-Plugin geändert wurde. Fehlende Übersetzung → Quellsprache.
- **Ausgabe:** übersetzte `html`-Inhalte und Einwilligungstexte durchlaufen die HTML-Allowlist erneut. `confirmation.page_id` → `translated_post_id()`, ohne veröffentlichte Übersetzung die Originalseite.
- **Anfragen:** Token und Einsendung sind sprachunabhängig. `lang` (Token-Endpunkt und Einsendung, dazu das Formularfeld `_fc_lang`) wird nur angenommen, wenn der Anbieter die Sprache als aktiv meldet; dann folgen Formulartexte und Meldungen dieser Sprache.
- **Daten:** `fc_entries.locale` = Locale der Sprache (`locale()`), sonst wie bisher die Sprache der Seite. `consent_json` je Feld zusätzlich `locale`; `text_hash` ist der Hash des **angezeigten** Texts; `revision` steigt, wenn sich der Quelltext oder eine Übersetzung des Einwilligungstexts ändert (erkannt beim Veröffentlichen/Speichern und bei der ersten Einsendung mit dem geänderten Text). Bestätigungs- und Double-Opt-in-Mail in der Sprache des Eintrags (`switch_to_locale()` im Job). CSV: Spalte `meta:locale`. Der Formular-JSON-Export enthält nur die Quellsprache.

## Einstellungen und Geschäftsregeln (seit 1.2.0)

Grundregel S2: Die Einstellung liefert den Wert, der Filter gewinnt, der Kern begrenzt danach auf den erlaubten Bereich (Bereiche in `docs/spec/einstellungen.md`).

| Filter | Argumente → Rückgabe |
|---|---|
| `form_captain_limits_v1` | `( array<string,int> $limits )` → Budgets (`docs/spec/budgets.md`) |
| `form_captain_spam_limits_v1` | `( array{window_minutes:int,form_total:int,receipts_per_hour:int,rate_limit:int,min_seconds:int} $values )` → Werte; fehlende oder nicht numerische Schlüssel behalten den Einstellungswert, danach Begrenzung auf die Bereiche aus `einstellungen.md` (`rate_limit` 1–100, `min_seconds` 0–60) |
| `form_captain_pow_max_number_v1` | `( int $max_number )` → Schwierigkeit des Proof-of-Work (Standard 50 000) |
| `form_captain_pow_nojs_rate_limit_v1` | (seit 1.3.0) `( int $limit, int $per_visitor_limit )` → Einsendungen je Formular, Besucher und Zeitfenster ohne JavaScript und ohne Proof-of-Work-Lösung (Modus „global“, Anbieter `pow`); Standard max(1, `spam.rate_limit` / 5), Werte unter 1 zählen als 1 (SET-FC-P4-08) |
| `form_captain_retention_seconds_v1` | `( ?int $seconds, string $mode, string $created_gmt )` → Sekunden oder `null` (= keine automatische Löschung); höchstens ein Tag Minimum |
| `form_captain_retention_grace_days_v1` | `( int $days )` → Schonfrist vor der Löschung |
| `form_captain_trash_days_v1` | `( int $days )` → Tage im Papierkorb vor dem endgültigen Löschen (Einstellung `privacy.trash_days`, danach auf 1–365 begrenzt, SET-FC-P1-07) |
| `form_captain_expiry_notice_days_v1` | `( int $days )` → Vorwarnung in der Eintragsliste |
| `form_captain_log_level_v1` | `( string $level )` → `error`/`warning`/`info`/`debug` |
| `form_captain_log_days_v1` | `( int $days )` → Aufbewahrung des Protokolls |
| `form_captain_change_log_months_v1` | `( int $months )` → Aufbewahrung des Änderungsprotokolls (1–120) |
| `form_captain_mail_footer_v1` | `( string $footer, string $kind, array $form )` → Fußzeile; `$kind` = `admin`/`confirmation`/`double_opt_in`/`test` |
| `form_captain_double_opt_in_v1` | `( array $settings, array $form )` → Double-Opt-in-Werte des Formulars |
| `form_captain_form_limits_v1` | `( array{open:bool,reason:string,message:string} $state, array $form )` → Zustand (Zeitraum, Höchstzahl) |
| `form_captain_entry_number_v1` | `( string $number, array $form, int $seq )` → Vorgangsnummer |
| `form_captain_validation_patterns_v1` | `( array $patterns )` → zusätzliche Muster `key => { label, regex, message }` |
| `form_captain_country_presets_v1` | `( array $profiles )` → Länderprofile (`DE`, `AT`, `CH`, `EU`, `OTHER`) |

**Interne Hooks (keine API, können sich ändern):** `form_captain_job_handlers` (Job-Typen des Kerns), `form_captain_cleanup` (täglicher Aufräumlauf, auch `wp form-captain cleanup`), `form_captain_db_in_outer_transaction` (Tests). Test: `tests/integration/Contract/HookDocumentationTest.php` – jeder Hook im Code steht in diesem Dokument.

## Erweiterungspunkte für Pro-Funktionen (seit Contract 1.1.0)

Für Uploads, Mehrschritt-Formulare und erweiterte Bedingungen/Routing (P7-07, P7-08, P7-10). Alle Punkte sind additiv. Ohne Erweiterung verhält sich der Kern wie in 1.0.0. Getestet in `tests/integration/Contract/ExtensionPointsTest.php`.

| Hook | Art | Argumente → Rückgabe | Regeln des Kerns |
|---|---|---|---|
| `form_captain_render_field_v1` | Filter | `null`, `array $field`, `array $ctx` (`id`, `name`, `value`, `required`, `invalid`, `aria-describedby`; seit 1.3.0 `multiple_files` = `true`: der Kern nimmt mehrere Dateien unter `<name>[]` an) → HTML des Bedienelements | Nur für Feldtypen aus `form_captain_field_types_v1`. Wrapper, Label, Hilfe- und Fehlerelement samt IDs liefert der Kern. Ohne Rückgabe entfällt das Feld. Die Erweiterung escaped ihr HTML selbst. |
| `form_captain_validate_field_v1` | Filter | `null`, `array $field`, `string\|array\|null $value`, `array $ctx` (`file`: erste hochgeladene Datei im `$_FILES`-Format oder `null`; seit 1.3.0 `files`: Liste aller Dateien des Felds in Sendereihenfolge, leer ohne Datei; `form`) → `array{value:string\|string[]\|null}` oder `array{code:string}` | Nur für Erweiterungs-Feldtypen. Ohne Validator: Pflichtfeld → `required`, sonst kein Wert. Werte höchstens 5000 Zeichen. Fehlercodes `^[a-z][a-z0-9_]{1,40}$`. Ist eine öffentliche Einsendung schon vor der Feldprüfung Spam (Honeypot, Mindestzeit, Proof of Work), ruft der Kern den Filter nicht auf und speichert das Feld leer – die Erweiterung legt so keine Datei für Spam ab (SET-FC-P4-09). |
| `form_captain_field_error_message_v1` | Filter | `''`, `string $code`, `array $field` → Text | Für eigene Fehlercodes. HTML wird entfernt. |
| `form_captain_normalize_field_v1` | Filter | `null`, `array $raw_field`, `array $ids` (Feld-ID → Typ, bis einschließlich dieses Felds) → `array{settings?:array, errors?:array<string,string>}` | Gespeichert unter `field.x` (höchstens 8 KB JSON). Fehler erscheinen als `fields.N.x.<key>`. Der Kern wertet `x` nie aus. |
| `form_captain_normalize_form_settings_v1` | Filter | `null`, `array $x`, `array $schema` → wie oben | Gespeichert unter `settings.x` (höchstens 16 KB). Ohne Erweiterung bleibt ein gespeichertes `x` unverändert erhalten; Lizenzende löscht nichts. |
| `form_captain_form_attributes_v1` | Filter | `array()`, `array $form` → Attribute | Angenommen werden nur `data-fc-x-*`, zusätzliche Klassen und `enctype="multipart/form-data"`. Kern-Attribute sind nicht überschreibbar. |
| `form_captain_field_attributes_v1` | Filter | `array()`, `array $field` → Attribute | Nur `data-fc-x-*` und zusätzliche Klassen (z. B. Schrittnummer, Bedingungsgruppe für eigenes JavaScript). |

| `form_captain_notification_recipients_v1` | Filter | `string\|array $to`, `array $form`, `int $entry_id`, `array $values` → Empfängerliste | Routing. Das Ergebnis durchläuft dieselbe Prüfung wie konfigurierte Adressen (Header-Injection, `is_email`). |
| `form_captain_confirmation_v1` | Filter | `array $confirmation` (Form wie `settings.confirmation`), `array $form`, `int $entry_id`, `array $values` (geprüfte Werte, Feld-ID → Wert; bei Doppelversand die gespeicherten) → Bestätigung | Bedingte Bestätigung. Eine Seite muss veröffentlicht und intern sein, sonst bleibt es bei der Meldung. |
| `form_captain_display_value_v1` | Filter | `string $display`, `array $field`, `string\|array $value` → Klartext | Nur Erweiterungs-Feldtypen. Gilt für Admin-Detail, CSV und Mail. HTML wird entfernt, die Aufrufer escapen. |
| `form_captain_mail_attachments_v1` | Filter | `string[] $files`, `array $context` (`kind` = `admin`/`confirmation`/`double_opt_in`, `entry`, `form`, `values`) → Dateipfade | Anhänge je Mail (z. B. PDF der Einsendung aus einem Add-on). Bei jedem Zustellversuch neu ermittelt; nur lesbare Dateien unter `wp-content` oder dem Temp-Verzeichnis, höchstens 10, doppelte entfernt. |
| `form_captain_settings_fields_v1` | Filter | Liste von Feldern oder Zuordnung Reiter → Felder | Echte Einstellungsfelder von Add-ons; zwei Formen (Rückrufe `get`/`set` oder `storage`/`sanitize`), siehe `docs/spec/einstellungen.md` (Pro-Hinweiszeilen und Felder von Erweiterungen). |
| `form_captain_settings_covered_hints_v1` | Filter | `string[] $hint_ids` (Standard leer) → IDs von Hinweiszeilen | (seit 1.3.0, SET-FC-P6-01) Ein aktives Add-on meldet Hinweiszeilen der Einstellungsseite ab, deren Funktion es anbietet, ohne ein globales Feld mit derselben `id` anzumelden (z. B. `recipient_rules`, Routing je Formular). Nur IDs aus `SettingsSchema::pro_hints()` zählen, alles andere wird ignoriert; ein Nicht-Array zählt als leer. |

**Ereignis im Browser:** Nach erfolgreicher Einsendung über das Frontend-Skript löst das Formular-Element das DOM-Ereignis `fc:submitted` aus (`bubbles: true`, ohne Daten).

**Gruppierte Bedingungen im Browser:** Trägt ein Feld das Attribut `data-fc-x-condition` mit JSON `{ "action": "show"|"hide", "match": "all"|"any", "rules": [ { "field", "operator", "value" } ] }`, wertet das Frontend-Skript des Kerns diese Gruppe statt `data-fc-condition` aus. Es gelten dieselben Operatoren und dieselbe Regel für ausgeblendete Bezugsfelder. Maßgeblich bleibt die Serverprüfung der Erweiterung über `form_captain_condition_evaluators_v1`.

**Einstellungen im Formular-Editor:** Filter `form_captain_editor_extensions_v1` (`array $panels` → Panels).

- **Panel:** `key` (`^[a-z][a-z0-9_]{1,40}$`, eindeutig), `scope` (`field` oder `form`), `label`, `description`, `types` (Feldtypen, für die das Panel erscheint; leer = alle), `controls`, `messages` (Fehlercode → Text; Meldungen des Kerns haben Vorrang).
- **Control:** `key`, `type` (`text`, `textarea`, `number`, `checkbox`, `select` mit `options`, `rules`, `json`), `label`, `help`.
- **Speicherort:** Der Editor speichert den Wert unter `field.x[<control key>]` bzw. `settings.x[<control key>]`. Prüfung und Fehler (`x.<key>…`) kommen von `form_captain_normalize_field_v1` / `form_captain_normalize_form_settings_v1`.
- **`rules`:** eine Gruppe `{ action, match, rules: [ { field, operator, value } ] }` auf frühere Felder; im Formular-Scope ohne `action`.
- **`json`:** für Strukturen ohne eigenes Bedienelement.
- **Bereinigung:** Unbekannte Typen, doppelte Schlüssel und Panels ohne Controls verwirft der Kern; Texte werden von HTML befreit. Test: `ExtensionPointsTest::test_editor_extension_panels_are_cleaned`.

**Dateien:** Formulareingaben heißen `fc[<field_id>]`. REST-Einsendung (`multipart/form-data`) und admin-post geben `$_FILES` über `FormCaptain\Support\UploadedFiles::lists_by_field()` als `field_id → Liste von Dateien` an den Validator weiter (höchstens 20 Dateien je Anfrage). `fc[<field_id>]` ergibt eine Liste mit einer Datei, `fc[<field_id>][]` (Eingabe mit `multiple`, seit 1.3.0, SET-FC-39) alle Dateien; tiefere Verschachtelung wird ignoriert. Der Validator bekommt `files` (Liste) und `file` (erste Datei, wie 1.1.0); ob ein Feld mehrere Dateien zulässt, entscheidet die Erweiterung (z. B. Fehlercode `too_many_files`). Mit `enctype="multipart/form-data"` (über `form_captain_form_attributes_v1`) sendet das Frontend-Skript des Kerns `FormData` statt JSON. Dateigrößen zählen nicht gegen `request_bytes`; dieses Limit gilt dann nur für die übrigen Felder. Der Kern verschiebt, speichert oder öffnet hochgeladene Dateien nie. Ablage, Prüfung, Quarantäne und Löschung (`form_captain_delete_entry_files_v1`) liegen bei der Erweiterung.
