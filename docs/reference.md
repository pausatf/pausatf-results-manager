# Reference

Every interface Results Manager (RM) exposes, as of version 2.5.2 (see [CHANGELOG.md](../CHANGELOG.md)). Feature gates refer to the toggles in [modules.md](modules.md). A route or hook marked "feature" exists only while that feature is on.

## Content types

| Type | Registered by | Notes |
| --- | --- | --- |
| Post type `pausatf_event` | RM, or PAUSATF Site when its Events module is active | RM registers it (slug `results`) only if no other plugin has. When PAUSATF Site owns it, RM adds `custom-fields` support so the meta below reaches REST, and the site decides the permalink base. RM stores the owner in the option `pausatf_results_event_type_owner` and flushes rewrite rules once when it changes. |
| Post type `pausatf_athlete` | RM | Slug `athletes`; supports title, thumbnail and custom fields. |
| Post type `pausatf_club` | PAUSATF Membership | Club profiles read published directory entries. The standalone `ClubManager::register_post_type()` method skips registration when another plugin owns the type. |
| Post type `pausatf_claim` | Athlete Self-Claim feature | Private, shown under the **PAUSATF Results** menu. |
| Taxonomies | RM, except where noted | `pausatf_event_type`, `pausatf_season`, `pausatf_discipline` and `pausatf_series` on events (PAUSATF Site owns the last two when it has registered them, and RM only attaches its events); `pausatf_division` on events and athletes; `pausatf_region` only with explicit standalone club registration. |

### Event meta

WordPress exposes the following fields in REST. Updating them requires permission to edit the post and the `edit_posts` capability of the user being checked. `_pausatf_event_uid`, `_pausatf_start_datetime`, `_pausatf_end_datetime`, `_pausatf_event_status`, `_pausatf_attendance_mode`, `_pausatf_venue_name`, `_pausatf_address_locality`, `_pausatf_address_region`, `_pausatf_postal_code`, `_pausatf_country`, `_pausatf_map_url`, `_pausatf_registration_url`, `_pausatf_registration_status`, `_pausatf_organizer_name`, `_pausatf_organizer_url`, `_pausatf_source_url`, `_pausatf_source_site`, `_pausatf_source_hash`, `_pausatf_import_confidence`, `_pausatf_review_status` and `_pausatf_last_synced_at`. The athlete type registers `_pausatf_athlete_uid` and `_pausatf_name_normalized`. The contract is described by `schemas/pausatf-event.schema.json`.

Canonical event imports preserve percent escapes in map, organizer, registration and source URLs. The importer keeps saved map, organizer and registration links when a later record omits them or supplies a label instead of a link. Use an HTTP or HTTPS URL without user information. Map, organizer and registration links also accept paths starting with `/`. When changing a venue or organizer with a saved link, supply the new URL or review and clear the previous link before retrying.

A registration-only update keeps the existing race description, times, venue and event status. Supply the usual `publish` flag to keep the event published. A date-only repeat uses the local competition day. Supply the finish when moving a race to a new date or start time. The importer clears the previous finish if you omit it and rejects finishes before the start. If no separate registration status is present, the importer recognizes `Closed`, `Sold Out`, `Sold-Out`, `Full`, `Waitlist` and `Unavailable` in the registration column. Structured data includes a registration offer only for scheduled or rescheduled events with a link and an open or unspecified registration status. Set `registration_status` to `open` to reopen registration.

Supply `import_confidence` as a number from 0 to 1 inclusive. The importer also accepts numeric strings and defaults to 1 for new events. Missing or null values leave the saved confidence unchanged. An invalid value rejects the import before any records change.

Other keys RM reads or writes:

| Key | Role |
| --- | --- |
| `_pausatf_event_start`, `_pausatf_event_timezone` | Written by PAUSATF Site. The competition date comes from the start key first. See [Event dates](#event-dates). |
| `_pausatf_event_date` | The legacy date. Every RM importer still writes it, and RM reads it when no start key exists. |
| `_pausatf_placement_time` | `gun`, `net` or `combination`. Set by a site or an editor, never by RM. See [classification-and-records.md](classification-and-records.md#placement-time-rule-165). |
| `_pausatf_event_location`, `_pausatf_imported_at`, `_pausatf_result_count` | Set by importers. |
| `_pausatf_claimed_by` | Athlete post meta: the user who claimed the profile. |
| `_pausatf_athlete_id` | User meta: the athlete post a user claimed. |

### Event dates

`EventDate::get($event_id)` returns a `Y-m-d` string, or an empty string. It prefers `_pausatf_event_start`, a wall-clock `Y-m-d H:i:s` in the event's own timezone (`_pausatf_event_timezone`), and uses its date part without shifting it. A start that carries an explicit offset (for example `2026-03-07T08:00:00Z`) is converted into the event timezone when that is a valid identifier. If no valid start exists, it returns `_pausatf_event_date` unchanged. SQL readers use `EventDate::sql_join()` and `EventDate::sql_expr()`, which join both keys and take the first 10 characters of the start meta, else the legacy value. `EventDate::order_query($args, 'ASC'|'DESC')` orders `get_posts()` and `WP_Query` by competition date through the `pausatf_event_date_order` query var.

## Database

Core tables are created on activation and upgraded on `admin_init` (see [upgrading.md](upgrading.md)). Names carry the site's table prefix.

| Table | Purpose |
| --- | --- |
| `pausatf_results` | One row per result. Includes `sex`, `sex_listed`, `athlete_age`, `place`, `division`, `time_seconds`, `club`, `raw_data` and others. |
| `pausatf_imports` | Import log (`pending`, `processing`, `completed`, `failed`). |
| `pausatf_records`, `pausatf_pending_records` | Association records and the submissions awaiting review. Records feature. |
| `pausatf_rankings` | Seasonal, all-time and age-graded rankings, with `age_grade_edition`. Ranking System feature. |
| `pausatf_grand_prix_series`, `pausatf_grand_prix_events`, `pausatf_grand_prix_standings` | Grand Prix. See [grand-prix.md](grand-prix.md). |
| `pausatf_webhooks`, `pausatf_webhook_logs` | Webhooks feature. |
| `pausatf_archive_*` | Bundled archive tables (schema version 2). Created only by an explicit install. See [archive-context.md](archive-context.md). |
| `pausatf_sanctions`, `pausatf_sanction_coi`, `pausatf_sanction_reports`, `pausatf_sanction_history` | Retired. RM no longer reads or writes them. See [sanctions-retirement.md](sanctions-retirement.md). |

### Options

| Option | Purpose |
| --- | --- |
| `pausatf_features` | Feature toggles. |
| `pausatf_sync_enabled`, `pausatf_sync_frequency` | Scheduled sync switch and interval (`hourly`, `twicedaily`, `daily`, `weekly`). |
| `pausatf_auto_create_athletes`, `pausatf_min_events_for_athlete` | The first flag is retained for compatibility. Results Manager creates missing profiles through Tools. The bulk minimum is 1 to 20 events and defaults to 3. |
| `pausatf_results_version` | Installed plugin version, used to trigger the schema upgrade. |
| `pausatf_results_schema` | Results schema revision (1 adds `sex_listed`). |
| `pausatf_results_gp_schema` | Grand Prix schema revision (2 adds `ruleset` and drops the name key; 3 adds `scheduled_races`, `team_only` and `is_duration`). |
| `pausatf_results_age_grading_table` | The imported age-grading table. Not autoloaded. |
| `pausatf_results_rankings_schema` | Rankings schema revision (1 adds `athlete_key`). |
| `pausatf_results_sync_failures` | Retry times for pages that failed to import. Not autoloaded. |
| `pausatf_results_event_type_owner` | `pausatf-site` or `pausatf-results`. |
| Integration credentials | `pausatf_runsignup_api_key` and `_api_secret`, `pausatf_athlinks_api_key`, `pausatf_usatf_api_key` and `_api_secret`, `pausatf_strava_client_id` and `_client_secret`, `pausatf_garmin_consumer_key` and `_consumer_secret`, `pausatf_chronotrack_api_key`, `pausatf_mylaps_api_key`, `pausatf_webscorer_api_key`, `pausatf_racetab_api_key`. Uninstall deletes all of them. |
| `pausatf_sanctions_notification_email` | Retired. Uninstall deletes it. |

Uninstall removes the options listed in `uninstall.php`, user tokens, athlete claims and the race director role and capability. It keeps every table and blanks webhook secrets. See [upgrading.md](upgrading.md#uninstalling).

## Capabilities

RM checks `manage_options` for its admin screens, settings and the import routes. The Race Director Portal uses `pausatf_race_director`, which RM adds to the Administrator role and to a `race_director` role it creates (with `read` and `upload_files`).

## REST API

Namespace `pausatf/v1`. The routes marked public use `permission_callback => __return_true`.

| Method and route | Access | Feature | Purpose |
| --- | --- | --- | --- |
| `GET /events/{id}/results` | Public | REST API | Filter by `division`, `club` or `q` (name or club). Use `page` and `limit` (default 100, maximum 500). |
| `GET /athletes/search` | Public | REST API | Filter by printed name (`q`, 2–255 characters), `club` (up to 100 characters, minimum two when used alone), or both. Omit `q` for club searches. `page` starts at 1. `limit` defaults to 20 and caps at 50. The response contains `athletes`, `count` for this page, `page` and `has_more`. |
| `GET /athletes/{name}/results` | Public | REST API | Matches a printed name and can include namesakes. Omit both paging parameters for the original full response. Supply `page` or `limit` for a page (defaults of 1 and 100, maximum 500 rows). `count` covers that page, `stats` covers all matches, and `has_more` flags another page. Retry a `409 pausatf_history_changed` response after concurrent changes. |
| `GET /leaderboard` | Public | REST API | Parameters: `division`, `year`, `limit` (default 50, maximum 100). |
| `GET /divisions`, `GET /seasons` | Public | REST API | Terms with results. |
| `POST /import` | `manage_options` | REST API | Parameter `url`: import one results page by URL. |
| `POST /events/import` | `manage_options` | REST API | JSON body: one canonical event record (`event_uid` and `name` required). Parameter `publish` (default false): without it the event is a draft. Returns the event ID, UID, result count and status. |
| `GET /rdf/{events\|athletes\|results\|ontology\|void}`, `GET /rdf/{type}/{id}` | Public | RDF and Linked Data | Parameter `format`: `turtle` (default), `rdfxml`, `jsonld` or `ntriples`. |
| `GET` and `POST /sparql` | Public | RDF and Linked Data | SPARQL query (`query`, `format`). |
| `GET /archive/releases/{id}`, `GET /archive/releases/{id}/{collection}` | Public, published releases only | Bundled archive | Collections: `performances`, `rankings`, `series_standings`, `association_records` and the other entity collections. `page` and `per_page` (maximum 100). |
| `GET /archive/review/{id}` | `manage_options` | Bundled archive | Private review view of a release. |

The archive routes exist only while the bundled archive is loaded, that is, while PAUSATF Site's Archive is not active.

Event results and athlete searches start at page 1. Keep filters and page size constant and increment `page` while `has_more` is true. The `count` field gives the size of this page. Club and name searches treat `%` and `_` literally. A single event counts once per athlete even when it has multiple results.

Public result queries include published events without a password. Public REST result rows retain the `raw_data` key with a null value. Administrative imports and stored source records are unchanged.

### Import recovery

For a calendar update, omit `results` or send an empty list. The response reports zero rows imported and the previous results and count stay in place. A nonempty list replaces the complete set. Check the source for missing people before submitting it.

Canonical imports reject malformed dates, missing athlete names, invalid field types and rows too large to store. A repeated row with the same bib or source athlete identifier and identical fields is an error. The message gives both row numbers. A different heat or leg makes a separate result. Without a bib or source athlete identifier, matching names and times can belong to different finishers. The importer keeps both.

HTML, CSV and canonical imports require InnoDB for posts, post meta and results, and a writable, idle MySQLi connection. They leave the archive tables alone. After a failed import, check the event and the original source before retrying.

- If a row write fails, the importer requests a rollback. A new event can remain in draft. Check the saved rows if the connection failed during commit.
- If WordPress rejects the event update after the rows commit, the error includes the event ID. The new rows are already stored. Check the title, dates, source and publication status. The private post meta `_pausatf_pending_result_update` records the count, requested status and UTC time. Correct the event and retry with the same event ID or original URL. For a file upload, use the existing event ID. Uploading identical bytes without a target stops while the update is pending, even after a rename. A successful replacement clears the marker and notifies listeners.
- A failed URL fetch or parse remains eligible for scheduled sync. A successful replacement changes the live result rows. For historical corrections, retain the original evidence and use the [reviewed archive workflow](archive-context.md) provided by the active archive owner.

### Matching an existing event

When you have not selected an event ID, a full HTML import checks the exact source URL, current and older identifiers, and the event title and local competition date when available. Conflicting evidence or more than one matching post stops the import. Inspect both event records, including private and draft posts. A filename alone cannot identify a competition. Keep separate race distances apart even when one page lists both races.

A new full HTML import records a SHA-256 digest of the received bytes. An identical copy at a second URL requires review, including when the original update is pending. The importer never merges posts on the strength of this digest. Changed markup can produce a different digest. Older imports have no digest until updated.

For compatibility, event lookup also checks a legacy MD5-derived UID for older imported events without source metadata. New fallback event UIDs use SHA-256. The legacy digest is used only for UID lookup and the matching import reservation, not for authentication, authorization, signatures or integrity checks. Removing it would disable this UID-based compatibility path for some historical events.

The HTML importer reserves the source URL, filename, received content and supplied or generated event identifiers during lookup and storage. Canonical imports reserve the identifier and any supplied source URL. Dated imports also reserve the local competition day to account for title matching across database collations. Two different races on the same day may therefore need to run in sequence.

Once an import has a WordPress event ID, it reserves that post through publication so an overlapping upload cannot replace its rows before the source is saved. These reservations apply to cooperating importers on the same database server. If a reservation fails, wait for the other import to finish and review the saved event before retrying. If the connection or site changes during an import, check the event ID on the original site. Its rows may already be committed.

Existing HTML events keep their publication status. A source that omits the date, location, file or URL leaves the corresponding value in place. If a pending publication requests a different status, review the event and decide whether publication is appropriate before retrying. An intentional withdrawal should stay private. Check the committed rows before resolving the pending update.

### Review import sources

With `manage_options`, open **Import → Review import sources**. Select **Completed**, **Failed** or **Pending**. Each page shows up to 20 distinct source URLs with the latest entry for each URL in that status. A source can appear under several statuses. **Recorded rows** comes from that log entry.

Choose **Check source** to download and parse one page. With JavaScript enabled, **Check this page** runs the eligible checks in sequence. **Stop after this source** pauses the batch. Continue on the same page or retry an individual check. Leaving the page clears the messages. Checks never replace results, queue work or update the log.

The checker accepts HTML files (`.htm` or `.html`) under a four-digit year at `PAUSATF_LEGACY_SOURCE_URL`. It skips uploads, other providers and URLs with query strings. It rejects redirects and pages larger than 10 MiB. For a new URL, **Analyze Only** previews the parser output without importing results.

Compare the row count and warnings with the original page. If exactly one published, password-free event links to that URL, **Source only** and **Live only** count unmatched performances, including repeated rows. The comparison checks name, bib, age, club, division, overall and division places, displayed time, scored seconds, pace, points and payout. After the results schema upgrade it also checks the printed sex and scoring category. Earlier imports may lack a printed value. A changed performance counts once on each side even if several fields changed. Check source notes, hometown, printed age bands and other details saved only in `raw_data` separately before [correcting a live result](#correct-a-live-result).

The `pausatf_reparse_all` AJAX action accepts POST with the settings nonce. Without `pausatf_check_source` it returns a message and `review_url`. Supply an import log ID in `pausatf_check_source` to check one source.

### HTML results tables

If the importer cannot read the complete table, keep the original file and export a fresh HTML copy. A null byte, an unfinished comment or too many nested elements can hide subsequent finishers from the HTML reader.

URL imports and uploaded HTML files are limited to 10 MiB. A larger source is rejected before parsing or saving results; keep the original and prepare a smaller, complete event export.

Use one event per import. The preview and importer stop on recognized entry forms, series standings with numbered race scores, or different values in an Event column. Keep the original report intact. Obtain separate event exports for a multi-event meet. Preserve series standings in the reviewed archive.

The preview, source check and import notice show the first parser warning. When a table repeats its complete results heading, the race director’s receipt also shows how many headings the importer skipped. Check the finisher count against the original. Uploading the same report again checks both the corrected count and the earlier batch including the headings. Existing events keep their stored rows until a reviewed correction. Inspect partial headings and layout changes manually.

The table importer retains the decoded text of cells headed **City** and **State** in the private source fields `raw_data.city_raw` and `raw_data.state_raw`. An empty cell stays empty. A missing column produces no field. Printed hometowns do not set the event venue or distinguish uploads of the same performance. Keep the original HTML with its checksum for review.

In historical overall tables, **Age** can be followed by a combined **Age Group**, **Div Pl** or **Division** cell before **Time** and **Pace** or **Heat**. For example, `7 F 40-44` records seventh in the printed F 40-44 division. The athlete’s age comes from the separate Age column. The original group cell stays in `raw_data.age_group_raw`. Check printed rank discrepancies and missing categories against the original. A truncated row, contradictory age band or conflicting category stops the import. Existing events require separate review.

### Word exports

Check the preview before importing. In supported reports, the importer reads names and cities inside Word smart tags, ignores empty paragraph placeholders and preserves spacing in fixed-width results. If Word markup prevents a reliable read, save the original and export one event as plain HTML. When appending a report containing Word tags, a matching place, bib and time can indicate a previous upload with incomplete names. Review the existing event before trying again, especially when any of those fields are missing. If the report lacks all three fields, compare older versions manually. The importer can still recognize an unchanged result batch.

### Fixed-width HTML results

Use one race per document. The importer reads individual finishers from `<pre>` sections. It accepts UTF-8 and can convert a declared Windows-1252 or ISO-8859-1 source. Keep the original file separately. Each accepted row stores its decoded text in `raw_data.source_line`. HTML tags and original file bytes are not stored there.

- Keep each numbered performance on one line. Use explicit headings for bib, age, division, finish and pace. A separate pace is not a substitute for a missing finish. Displayed fractions remain in the result. Scoring rounds up to a whole second. A numbered `DNF` or `DNS` has no elapsed seconds.
- Keep the `O'All` road race heading, its line above and the dashed rule together in one `<pre>` block. A printed page break can precede a finisher. The importer checks bibs, overall order, places by sex and each printed age group's places and total. Only a matching `MENS RESULTS` or `WOMENS RESULTS` heading before the block allows gaps in overall places. A report listing only one sex starts a draft even if the heading is missing. It cannot replace saved results or publish in the background. If an insert fails and leaves an empty draft, retry the original file unchanged. Select the draft and append the other list without replacing rows. Both files need the same event title and date, distinct bibs and consecutive overall places in finish order when combined. If the browser titles differ only by the category in `Mens Results` and `Womens Results`, use the same plain-text `<h1>` race heading in both files. Review the draft and its divisions before publishing. A missing entire group can escape the totals check. The importer keeps the printed town and ambiguous `Club or Special` text in `raw_data` and leaves club affiliation blank.
- For a two-line `DIV PL` and `PACE` heading above `PLACE /TOTAL … TIME /MILE`, keep both lines together and retain the original column spacing. The importer reads the printed sex on each row. It leaves age and division place empty when both are blank. The town stays in the source line. Repeated lines stop the import for review even if the overall place, spacing or letter case changes. Different towns can distinguish tied finishers. A conflict between the printed sex and the race heading produces a warning and stops unattended imports. Compare standalone division totals yourself. Keep HTML tables separate from printed reports.
- Keep the navigation links, both overall races and both age-group tables together. The importer matches each summary by race, overall place, name, age, town and time. Club reports also compare state and keep the overall club. Pace reports check the printed division rank and total, including the last group. A finisher with blank age and division place stays in the overall race only. Each matched finish keeps the second line in `raw_data.division_source_line`. Missing or conflicting summaries stop the import.
- Check all pages, section totals and headings before replacing an event. Separate team standings, simultaneous races, side-by-side tables and multiple timing bases for review. The importer cannot verify a missing page against the printed total.
- If a section fails, check the section and line numbers in the message. Line counts start at one within each `<pre>` block and include blank lines and HTML line breaks. Resolve split or ambiguous rows against the original before retrying. The importer discards the parsed batch on error.
- Reformatting a row with the same bib, place and displayed mark does not make a new result. When the older parser lost a finish entirely, a matching name, place and bib also block an append. Check results without bibs manually before appending.

Run `php tests/performance/fixed-width.php` from the plugin directory to compare 5,000 synthetic rows. The script verifies seven ordered fields and reports peak memory and parsing times. It does not write to WordPress.

### CSV imports

Use UTF-8 text with a header and one record per performance. The delimiter can be a comma, tab, semicolon or vertical bar. Use doubled quotes inside a quoted field. Existing backslash-escaped quotes also work. Avoid mixing escape styles. A record including its line endings can occupy up to 65,535 bytes and its stored source must fit a MySQL `TEXT` column. The importer accepts up to 100,000 results per file. Uploaded files must also fit the smaller of 10 MB and the server upload limit.

- Start from `CSVImporter::get_template()`. Use one unambiguous label for each column. For example, `Place` and `Division Place` are different fields. Choose one finish time when the sheet includes both gun and chip times. Numbered errors count the header as record 1 and count a quoted multiline record once.
- Use positive places, ages from 1 through 120 and nonnegative points with up to two decimal places. Times accept `M:SS` or `H:MM:SS` with optional fractional seconds. Display text retains the fraction. Stored seconds keep the previous whole-second parsing behavior. Nonfinishes such as `DNF` and `DNS` have no elapsed seconds.
- For an existing event pass `event_id`. The default appends. The count includes earlier results. An explicit boolean `replace => true` replaces the entire event, subject to the active correction check. Verify the event, back up the current data and confirm the replacement contains every performance first.
- The mapped source cells and row and batch hashes stay in `raw_data`. Unmapped columns contribute to the hash so different heats can remain distinct. Keep the original spreadsheet separately. Private spreadsheet columns cannot be reconstructed from the hashes.
- A matching identified row with a bib blocks the batch. The same batch in another order also blocks an append. Without a bib the importer keeps ties and cannot reliably identify partial overlap. Older imports can lack source fields and batch hashes. Check those against the original file before appending.
- Site code that supplies `event_name` without an ID creates a draft after validation. For a failed write or publication, inspect the returned event ID. Retry with the same user, event details and input. The importer checks the private `_pausatf_csv_creation` and `_pausatf_csv_pending` keys. It can reuse an empty draft or finish publishing a matching complete one. If a draft has changed, review it before proceeding. A hard process interruption can leave a creation lock. Check for an active importer and the event before considering manual recovery.

The repository writes `_pausatf_result_count` in the results transaction and invalidates the post meta cache after commit. Integrations should use `pausatf_results_imported` for completed imports. The importer sends WordPress post-write actions for count changes. Pre-write metadata filters and actions cannot run inside this transaction.

### Director portal

Open **RD Portal** in the WordPress dashboard or use a page with `[pausatf_rd_portal]`. Keep this personalized page out of shared full-page caches. The dashboard lists your published events, pending submissions and drafts. The totals come from stored results. A pending upload appears only when the importer links it to one of your events.

Select **Save as draft** to keep an event for later or **Submit for review** to request publication. Use **Edit** to rename a draft or pending event. For published events this opens the WordPress editor if you have access. Ask an editor for date, course or calendar changes. This keeps PAUSATF Site's calendar fields intact.

The forms work without JavaScript. With JavaScript, use **Event year** and **Event status** to narrow the list, then **Previous events** or **Next events** to move ten at a time. Choose **Upload** beside an event to select it in the form. Uploads require `upload_files` as well as the director capability. Only enabled formats appear.

The three authenticated `pausatf_rd_*` actions accept POST through `admin-post.php` for forms and `admin-ajax.php` for JSON. Include the matching hidden nonce from the current form. Reload before editing if another user has changed a draft. The AJAX create response retains `message`, `event_id` and `status`.

### Timing system imports

With `timing_systems` enabled, site code can call `$client->import_results($system, $race_id)` on a `TimingSystems` instance. The caller controls access. Use a trusted job or check the user's permission to create and publish events first. The supported feeds are `chronotrack`, `mylaps` and `webscorer`. RaceTab remains unavailable.

The importer uses the timing system and race ID to find existing events. It checks the race and the entire response before creating a draft. It rejects repeated result IDs, exact repeats of rows with bibs, failed pages and inconsistent totals. Identical performances without identifiers can represent different finishers. MYLAPS reads up to 200 pages of 500 rows. ChronoTrack requests 5,000 rows and requires a matching total when the response reaches that limit. Check the provider's export if a response looks truncated.

Results and counts commit together on InnoDB. Each result retains the provider fields in `raw_data`. Publication follows the commit. Only a published import sends `pausatf_results_imported`.

If an import fails, inspect `error` and the returned `event_id` when present. The same user can retry the same feed in the same row order to finish an unchanged draft. A failed publication can leave all results in that draft. A retry checks the saved count and rows before publishing. If a calendar update changes the competition day, the results stay in draft. Restore a trashed event before reviewing it. Review changed drafts, existing events and reused race IDs manually. A repeat import cannot replace published results. If another import seems to be running, confirm the job has ended and inspect drafts and the provider ID before investigating a stale `pausatf_race_create_` option.

### Athlinks history

Enable `athlinks_integration`, add it to the `pausatf_results_integration_settings` filter ([modules](modules.md)) and enter the API key under **Settings > Integrations**. The integration uses the existing v1 client. Confirm access and response fields with the provider before enabling scheduled imports. Call it from trusted code that checks permission to manage the athlete and publish results.

1. Match a published `pausatf_athlete` to the correct profile. `link_athlete($athlete_id, $athlinks_id)` verifies the profile ID before saving. A profile already linked to another athlete requires review.
2. Call `sync_athlete_results($athlete_id, $athlinks_id)`. The client checks pages of 100 before importing, with a limit of 100,000 results. Overlapping pages, contradictory totals and invalid times stop the sync. The competition day follows the supplied race date. The event's placement setting selects gun or chip time. An explicit nonfinish carries no scoring time.
3. Check `success` before using the returned counts. After validation the importer reserves the athlete link and saves each race separately. A new race starts as a draft. An existing published Athlinks race accepts additional results when its identity and competition details agree. Replaying the same ID skips the row and preserves corrections. Older records contain only source and race and result IDs, so their original timing fields cannot be compared.
4. If a later race fails, `imported` and `skipped` cover earlier completed races. The importer rechecks the published athlete and profile link before every race and before recording a completed sync. If the athlete is withdrawn or unlinked, later races stop and the previous sync timestamp stays unchanged. Review any returned `event_id` and retry the same history as the same user. Resolve conflicting IDs, changed source fields and edited drafts before retrying. Do not delete and recreate the race.

Only one history can write at a time. The importer scans legacy Athlinks records in bounded pages to compare exact IDs across athletes and events. Each changed race fires `pausatf_results_imported` once with the number of new results. To measure identity checks, use the archive integration test environment variables with a local disposable MySQL 8.4 database and run `php tests/performance/athlinks-history.php`. It creates temporary tables and checks for conflicting results and duplicate race metadata.

### RunSignup imports

Use `RunSignUpIntegration` from a trusted job or from code that checks who can create and publish events. Enable `runsignup_integration`, add it to the `pausatf_results_integration_settings` filter ([modules](modules.md)) and configure the key and secret in **Settings > Integrations**. Existing keys use the legacy format. For a [v2 API key](https://runsignup.com/API/ApiKeys), set the PHP constant `PAUSATF_RUNSIGNUP_V2` to `true`. Load any secrets from the site's secret store.

RunSignup has [announced a caller registration requirement](https://runsignup.com/API/ChangeLog) for January 1, 2027 or later. Supply the caller token and password together through `PAUSATF_RUNSIGNUP_API_REG` and `PAUSATF_RUNSIGNUP_API_REG_SECRET`. Caller registration is separate from race access. Check [access to historical results](https://runsignup.com/API/race/:race_id/results/get-results/GET) before importing races over a year old.

1. Call `get_race($race_id)`. Find the intended distance and year in `events`. The same race can contain [several years of events](https://runsignup.com/API/race/:race_id/GET).
2. Call `get_result_sets($race_id, $event_id)` to list the [result sets](https://runsignup.com/API/race/:race_id/results/get-result-sets/GET). Choose one final public set. Site code can read a single page with `get_results($race_id, $event_id, $params)`.
3. Call `import_race_results($race_id, ['event_id' => $event_id, 'individual_result_set_id' => $set_id])`. Both IDs come from RunSignup. You can omit an ID when the corresponding list contains only one choice. The returned `event_id` identifies the local WordPress post.

The importer checks pages of 1,000 rows against the reported total. It stops on missing rows, repeated result IDs, conflicting times, or a total outside 1 to 100,000. If a set includes nonfinishers that the provider excludes from its count, review the full export. The event start supplies the local competition date. The importer uses the reported result age or computes age on race day from a supplied date of birth. Conflicting ages, birth dates, names, bibs and listed sex values require review. A current profile age alone cannot supply historical age.

Results for different distances or years can share a race ID. An existing event or set ID, an older import without those IDs, or a matching event in the trash needs review. Only an unchanged pending draft is eligible for [automatic recovery](#timing-system-imports). A second leaderboard cannot replace the first.

### UltraSignup imports

With `ultrasignup_import` enabled, trusted site code can call `$client->import_race($race_id)` on an `UltraSignupImport` instance. Pass the positive `did` from the results URL. The caller controls access. The importer reads one complete static UTF-8 HTML table with ID `list` or a class containing `results`. PHP DOM and mbstring are required. A JavaScript-only table, a page advertising more results, or an ambiguous layout needs a complete export for manual review. Check the provider's total before relying on a page with no published count.

Use a row per runner and distinct column headings. Split mixed events and distances before import. A table with hidden cells, conflicting runner names or finish times, or cells outside a row requires review. A runner needs a name and a time or status. Both `MM:SS` and `HH:MM:SS` can include fractional seconds. The original time stays visible and the official time rounds up to the next second. A nonfinish status such as `DNF` gets no numeric time. Submitted cells are kept in `_source` within the stored row JSON, with normalized header keys. This preserves text, including extra fields, without storing markup.

The importer checks the event type and, when a date is available, the season before saving results and again before publication. If either changes during import, review the saved draft before retrying. It follows the [timing draft recovery procedure](#timing-system-imports). If a race ID already exists, review that event and its stored rows before taking further action. The import does not update a published event or the reviewed archive.

### Director uploads

Choose one of your events and check its date before uploading. The portal reads the temporary file directly. Keep your original file separately. The server upload limit and a 10 MB portal limit both apply. CSV, HTML and Hy-Tek uploads append by default. **Replace existing results** requires a complete file and discards the previous live rows. Back up the event first. The portal preserves the event title, public URL and publication status.

- For Hy-Tek, use HY3, CL2 or HYV files or a ZIP containing those files. The combined limit is 10 MB uncompressed and 20,000 team, athlete and result records. Use individual results. Relay results require separate review. Meet athlete identifiers stay in the source data.
- All supported files in a ZIP must pass validation before the first write. A portal upload saves the combined rows in one transaction. When site code omits the event ID, each meet creates a separate event. If a later write fails, check the imported count and existing events before retrying.
- When appending, check older rows and partial overlaps manually. The importer detects repeated batches and identical identified rows when the stored source permits a match. Keep the source format consistent.

### Correct a live result

1. Open **PAUSATF Results → Corrections**. Enter the event post ID and optionally part of an athlete name or an exact bib. You need `manage_options` and permission to edit the event.
2. Check the event title and result ID. Select one field, enter the new value and a reason, then choose **Record change**. The new value may be blank to clear a bib, club, division, place, division place or pace. A finish time must be a positive whole-second duration in `M:SS` or `H:MM:SS` form. It updates stored seconds and clears the old pace. Review places, awards and any other affected results separately.
3. Check the change under **Correction history**. To reverse it, select **Undo correction**, leave the value empty and give a reason. Undo works from newest to oldest for each result. If another editor changed the row, review the latest values before submitting a new form.

The row ID, raw source, import timestamp, athlete link and event URL stay in place. Each change appends a private `_pausatf_result_change` entry to the event with the user ID, UTC time, reason, before and after values, source digest and any reversed entry ID. Keep reasons free of sensitive personal information. The checksum detects damage within an entry. It cannot establish authenticity or recover deleted evidence. Back up posts, post meta and result tables together.

A Strava link changes the stored source data, so you can link the activity only when that result has no active corrections. Clearing a place gives the finisher zero place points in a legacy Grand Prix series.

Active corrections block HTML, CSV and canonical replacement, repository deletion and [Delete All Data](modules.md#delete-all-data). If a corrected source is ready, pause scheduled imports, retain the original evidence, review and undo any active changes, then import the corrected source. Event history remains available after replacement. If history cannot be verified, stop and compare the backup. The global reset preflight does not lock out concurrent writers. Stop editors and automated imports before a reset. Keep the [reviewed archive workflow](archive-context.md) for historical releases.

### Local HTML directories

Pass a literal directory path to `ResultsImporter::import_from_directory()`. The importer reads visible `.html` entries in that directory only. If it cannot list the directory, the batch returns an `error` message with zero counts. An empty directory returns zero counts without an error. Check `failed` and `details` for individual file errors. CLI imports keep the execution limit set by the caller.

### Other endpoints

| Endpoint | Feature | Notes |
| --- | --- | --- |
| `/pausatf-graphql` (rewrite rule) | GraphQL API (off by default) | Reads the query and variables from a JSON request body. Sends `Access-Control-Allow-Origin: *`. Queries: `events`, `event`, `athletes`, `athlete`, `results`, `records`, `rankings` and `grandPrix`. No mutations. The endpoint applies no authentication. Page sizes are capped (events and athletes 100, rankings 200, results, records and standings 500) and request bodies at 16 KB. Anonymous callers get 60 requests a minute per address. `records`, `rankings` and `grandPrix` return null with an error while their feature is off. |
| `/rdf/events`, `/rdf/athletes`, `/rdf/results`, each with `/{id}`, plus `/rdf/ontology` and `/rdf/void` | RDF and Linked Data (off by default) | Content-negotiated RDF. |
| `/sparql` | RDF and Linked Data | SELECT, CONSTRUCT, ASK and DESCRIBE, with a 10,000 row limit. A query fails, rather than returning part of an answer, when it is over 4 KB, has more than 20 triple patterns, matches more than 20,000 intermediate bindings or runs over 10 seconds, or when more than 20,000 results or 2,000 events or athletes are public. Anonymous callers get 30 requests a minute per address. |
| `admin-post.php?action=pausatf_archive_context` | Bundled archive | Administrator form handler. |

The front-controller paths `/pausatf-graphql`, `/rdf/...` and `/sparql` allow requests from any origin and do not send `Access-Control-Allow-Credentials`. GraphQL also allows the `Authorization` request header, but does not authenticate it. RDF and SPARQL expose published, password-free event and athlete data and public result fields. GraphQL exposes the documented read-only fields; its event, athlete and result resolvers apply public visibility checks. Keep account-specific and private data out of these responses. GraphQL has no mutations. The corresponding REST routes under `/wp-json/pausatf/v1/` use WordPress REST CORS handling.

## Athlete profiles and claims

Enable Athlete Self-Claim and put `[pausatf_my_results]` on a page for signed-in athletes. Exclude the page and the athlete dashboard from shared page caches. The form searches published athlete profiles and distinguishes namesakes by their profile links and post IDs. Visitors can also use a separate `[pausatf_claim_form]` page. No REST or JavaScript dependency is required.

The account can link to one profile. An automatic request uses a matching contact address already on file. Other requests go to **PAUSATF Results → Profile Claims**. An administrator selects **Review claim**, verifies identity and chooses whether to approve or deny. A denial reason goes to the claimant. The optional email verification method requires a matching account and a confirmation form. Email links expire in 24 hours.

Linking and unlinking only change ownership metadata and claim records. Results remain attached to their original athlete IDs. Resolve missing or incorrect historical associations separately. `[pausatf_athlete_dashboard]` shows recent published results, personal records, enabled rankings, verified records and read-only account details for the linked user. Personal records use recognized distances in event titles and skip ambiguous titles. An event with several distances needs separate classification before its results can reliably establish personal records.

Use `[pausatf_athlete id="123"]` for a specific published profile. It includes results linked to that ID even when the printed name changed. Use `[pausatf_athlete name="Lee Runner" per_page="25"]` to list all results under a printed name. Those rows can belong to more than one person. Both views show public events newest first, breaking ties by result ID. Printed dates such as `September 12, 1998` keep their labels. Unrecognized or missing dates appear last. Profiles show 50 results per page by default, with a maximum of 500. Totals cover every page. The signed-in `[pausatf_my_results]` view uses the linked ID.

## Interactive event results

Use `[pausatf_results_table event_id="123" division="Open" per_page="50"]` to restrict a table to one division. Omit `division` to offer all divisions in the event. CSV and print links cover the entire published event, including when a filter is active.

Up to 500 finishers in the selected scope, JavaScript filters and sorts the loaded rows and enables Show More. Larger fields use GET requests for filters, sorting and paging. The Apply filters button also works without JavaScript. Use the column buttons to change the order. Apply new filters before paging. Search matches text in the name or club, including literal `%` and `_` characters.

The interactive table checks that the event is public on every request. Results Manager caches the whole-event count and up to 128 division labels in the WordPress object cache for 60 seconds. Fixed-division summaries and result rows always query the database. When a write invalidates the summary during a paged read, the table retries once. If it changes again, reload the page. There is no new persistent cache dependency. With the default WordPress object cache, only repeated renders in the same request reuse the summary.

A committed import, correction, reversal or result deletion invalidates that event's summary, including replacements that keep the same count. If an external tool writes rows directly, call `PAUSATF\Results\EventSummaryCache::invalidate($event_id)` after commit. After restoring a database, clear Results Manager caches. Full-page caches and CDNs operate separately. Exclude live standings and result pages from those caches or purge them when the underlying content changes. The event results, leaderboard, athlete search and athlete history REST handlers send `Cache-Control: private, no-store`.

## Shortcodes

The recent results widget and the GraphQL `event` and `events` queries count current rows for each published, password-free event. An empty event has `resultCount` zero and no count label in the widget. PAUSATF Site can retain the earlier import count for migration after a reset.

Run `php tests/performance/live-event-counts.php` with PDO SQLite to compare 100 events before and after clearing 50,000 synthetic results in memory. It measures the event and count queries only. The WordPress integration test also checks taxonomy reads, the shortcode and stored counts after reset.

| Shortcode | Attributes (defaults) | Source |
| --- | --- | --- |
| `[pausatf_event_results]` | `event_id`, `year`, `type`, `division`, `limit` (100) | Core |
| `[pausatf_results]` | Same as `[pausatf_event_results]` | Alias, registered only when no other plugin has the tag. With PAUSATF Site's Results Library active the tag is the site's, so use `[pausatf_event_results]` for RM's tables. |
| `[pausatf_athlete]` | `id`, `name`, `per_page` | Core. History shows 50 results per page by default, up to 500. |
| `[pausatf_leaderboard]` | `division`, `year`, `limit` (25) | Core |
| `[pausatf_search]` | none | Core. The GET form accepts `athlete_search` (including single-character names), `club_search` and `athlete_page`. It shows 20 results per page and keeps the WordPress post page separate from the search page. Enter up to 255 characters for the athlete and 100 for the club. A club-only search requires at least two characters. With REST and JavaScript enabled, typing at least two characters offers name suggestions filtered by the current club. |
| `[pausatf_results_table]` | `event_id` (required), `division`, `filterable`, `sortable`, `exportable` (all `true`), `per_page` (50, maximum 500). Legacy `year` and `type` are accepted but do not select the event. | Core |
| `[pausatf_upcoming]`, `[pausatf_recent_results]` | `limit` (5), `type` | Core |
| `[pausatf_club_profile]` | `id`, `name` | Requires Club Manager. Use a published club ID or its exact title. Shows the ten most active athletes by number of public events. Groups by printed name and athlete ID. Where two directory titles differ only by case or accents under the database collation, only an exact spelling links results to either club. Other clubs retain the existing collation match. |
| `[pausatf_embed]` | `event_id`, `type` (`results`), `width` (100%), `height` (400), `theme` (`light`) | Core |
| `[pausatf_grand_prix]` | `series`, `year` (latest season with that series), `division`, `gender`, `type`, `limit` | Grand Prix |
| `[pausatf_athlete_dashboard]` | none | Athlete Dashboard |
| `[pausatf_my_results]`, `[pausatf_claim_form]` | none | Athlete Self-Claim |
| `[pausatf_certificate_download]` | `result_id`, `template` (`finisher`), `text` | Certificates. `overall_winner` needs overall place 1, `age_group_winner` division place 1, and `record_holder` a verified record linked to the result. Any other request gets the finisher certificate. Results that are not finishes have none. |
| `[pausatf_share_result]` | `result_id` | Certificates |
| `[pausatf_rd_portal]` | none | Race Director Portal |
| `[pausatf_archive_release]` | `id` | Bundled archive |
| `[pausatf_sanction_form]`, `[pausatf_my_sanctions]`, `[pausatf_sanctioned_events]` | ignored | Retired. Print a notice that links to PA's sanctions page. |

## WP-CLI

| Command | Purpose |
| --- | --- |
| `wp pausatf-results age-grading import <file>` | Validate and store an age-grading table. See [age-grading.md](age-grading.md). |
| `wp pausatf-results age-grading status` | Show the loaded edition. |
| `wp pausatf-results grand-prix create\|add-event\|calculate` | Set up and score a Grand Prix season. Needs the Grand Prix feature. See [grand-prix.md](grand-prix.md). |
| `wp pausatf-results archive install\|stage\|inspect\|review\|publish\|withdraw` | The bundled archive workflow. Needs `--user=<admin>`. Not registered while PAUSATF Site's Archive is active. See [archive-context.md](archive-context.md). |
| `wp --require=tools/import-2026-calendar-events.php pausatf import-2026-calendars` | Imports the 2026 MUT and XC schedule sources as published events through `CanonicalEventService`. The command lives in `tools/import-2026-calendar-events.php`, which the plugin does not load itself. |

RM has no CLI command for sanctions export or rankings. The sanctions export uses plain `wp db` commands; see [sanctions-retirement.md](sanctions-retirement.md).

## Cron

Set the interval in **Settings > General**. **Import** shows the next run in the site time zone. WP-Cron needs traffic or a system scheduler to run due events. Activation checks the saved switch and interval. Deactivation removes the recurring job. An administrator opening a dashboard page also reconciles old schedules after an upgrade. If a change fails, an earlier job can remain active. Check WP-Cron and save General settings again. Turning sync off also prevents the callback from fetching results.

One run tries at most 25 new pages and stops starting pages after two minutes. A batch import schedules itself again while pages remain. A page that fails waits 6 hours, doubling after each further failure up to 30 days; the times are kept in the `pausatf_results_sync_failures` option. To retry sooner, delete that option or import the page from **Import**.

A batch request is independent of the recurring switch. Check the import log before retrying a year. Both jobs require a successful directory listing and skip completed URLs. One job at a time can import a given year. If the year is busy, check the server log and queue the batch again after the other job finishes. A failed fetch or parse can be retried. A matching source, event identifier or title and date requires review. Compare the source and current results before [replacing an event](#fixed-width-html-results). A background job checks for an empty draft before writing and checks visibility again before publishing.

Background jobs require a title, a competition date, at least one timed finisher with a positive place and a time or recognized status for every row. Missing or invalid times, duplicate rows and parser warnings require manual review. Reports with event or distance columns need review before import. Jobs compare competition dates in the event’s local time zone. A same-title event with an uncertain date also needs review.

The [2026 source inventory](2026-results-sources.md) lists 22 PA archive pages awaiting review. Scheduled and batch imports skip those pages, including the marathon with conflicting finisher counts. Keep those filenames in the scheduler’s review list until reconciliation is complete.

| Hook | Schedule | Purpose |
| --- | --- | --- |
| `pausatf_results_sync` | Scheduled when enabled, daily by default | Reads `PAUSATF_LEGACY_SOURCE_URL` for the current year and imports new `.html` files, skipping index, schedule, form, flyer and info pages. Does nothing unless `pausatf_sync_enabled` is on. |
| `pausatf_batch_import` | Single event queued from **Import > Batch Import by Year** | Checks new pages for a year from 1994 through the current year in the site time zone. |
| `pausatf_deliver_webhook` | Single event per delivery | Webhook delivery and retry (1 minute, 5 minutes, 30 minutes, 2 hours, 6 hours; five attempts). |
| `pausatf_sanction_reminders` | Retired | Cleared on the next `init` and on deactivation. |

A `weekly` schedule is added to WP-Cron.

## Bulk athlete profiles

Under **Settings → Tools**, **Create Missing Athlete Profiles** publishes profiles and links unassigned performances. Check shared names before confirming. A printed name alone cannot prove identity. The administrator needs permission to create and publish athletes and edit each included event.

The minimum counts distinct published events without passwords. Results on other posts stay untouched. The tool skips existing profiles and linked names, names split by the Site archive, competing aliases, conflicting identifiers, and multiple bibs for one name in the same event. A stable source ID shared across spellings requires review even when only one spelling meets the threshold. Results Manager reads the archive’s decisions without changing them.

Run outside import windows. A per-site lock serializes bulk runs. Each profile starts as a draft. The tool rechecks row identities, publication and source data inside the same InnoDB transaction that sets the missing links. Publishing follows the commit, with statistics and division terms from public results. The tool checks the saved profile, results, account links, statistics and division terms after WordPress runs its save hooks. Adding or renaming another athlete profile during the run can stop it for review. The first failure stops the run. Earlier successful profiles stay published. Review the reported athlete ID, links, title, author and source results before retrying. A failed publication may leave linked rows on a draft. Retrying skips existing profiles and assigned results.

## Admin AJAX actions

The `pausatf_delete_all` action requires POST. Treat a missing response as an unknown outcome. Check [reset recovery](upgrading.md#reset-recovery) before another request.

Settings tools, which require `manage_options` and the `pausatf_ajax` nonce: `pausatf_bulk_create_athletes`, `pausatf_reparse_all`, `pausatf_scan_records`, `pausatf_regenerate_rankings`, `pausatf_repair_tables`, `pausatf_clear_cache`, `pausatf_delete_all`. The other actions check their own nonce: `pausatf_claim_athlete`, `pausatf_unclaim_athlete` and `pausatf_verify_claim` (nonce `pausatf_claim`), `pausatf_dashboard_data`, `pausatf_export`, `pausatf_rd_upload`, `pausatf_rd_create_event`, `pausatf_rd_update_event`, `pausatf_strava_callback`. `pausatf_filter_results`, `pausatf_generate_certificate` and `pausatf_generate_share_card` are also registered for logged-out visitors.

## Hooks RM provides

### Filters

| Filter | Arguments | Purpose |
| --- | --- | --- |
| `pausatf_results_gp_member_status` | `null`, result row | Current PA membership: true, false or null. See [grand-prix.md](grand-prix.md). |
| `pausatf_results_gp_is_pa_club` | `null`, club, result row | Whether the club is a PA club. |
| `pausatf_results_gp_birth_date` | `null`, athlete key, result row | `Y-m-d` birth date for decade carry-over. |
| `pausatf_results_gp_team_division` | division, result row | Road team division. |
| `pausatf_results_xc_team_division` | division, result row | XC team division. |
| `pausatf_results_gp_mut_team` | `null`, result row | MUT team sheet: `MEN`, `WOMEN` or `MIXED`. |
| `pausatf_results_placement_time` | stored basis, event ID | `gun`, `net` or `combination` for an event. |
| `pausatf_results_placement_time_combination` | `gun`, provider fields | `gun` or `net` for one result. |
| `pausatf_results_age_rules` | rules array | Open, masters and youth age rules per discipline. |
| `pausatf_results_defer_archive_to_site` | detected boolean | Force the archive to defer to PAUSATF Site, or not. |
| `pausatf_results_sanctions_url` | URL | Link in the retired sanctions notice. |
| `pausatf_find_athlete` | `null`, result row | Propose a public athlete post ID for an unmatched canonical row. See [import matching](athlete-identity.md#import-matching). |

### Actions

| Action | Arguments | Fired when |
| --- | --- | --- |
| `pausatf_results_age_grading_imported` | edition | An age-grading table is stored. |
| `pausatf_new_record` | record ID, record data | A record is approved. Webhooks send `record.created`. |
| `pausatf_record_approved` | record ID, record data, pending record ID | `RecordsDatabase::approve_record()` stores an approved record, after `pausatf_new_record`. Webhooks send `record.approved`. Nothing in RM's admin screens calls `approve_record()` yet, so the event fires only when site code does. |
| `pausatf_result_corrected` | event ID, result ID | Fires after a committed live correction or undo. Grand Prix recomputes affected series. Corrections do not send import webhooks. |
| `pausatf_results_imported` | event ID, count | Once per event, after any RM importer stores that event's results (count is the rows stored). An Athlinks sync fires once for each event it added rows to. Grand Prix recomputes on it and webhooks send `result.created`. |
| `pausatf_athlete_claimed` | athlete ID, user ID | `AthleteClaim::approve_claim()` links an athlete profile to a user, by admin approval or automatic verification. Webhooks send `athlete.claimed`. |
| `pausatf_rankings_updated` | event, count | **Regenerate All Rankings**, once for each ranked event (5K to Marathon). The count is ranking rows written for that event across sexes and divisions, so an athlete in both an open and a masters list counts twice. Webhooks send `ranking.updated`. |
| `pausatf_event_created`, `pausatf_event_updated` | event ID, parsed results, metadata | `ResultsRepository::store_event()` successfully creates or updates an event. An invalid competition date or failed post write returns a `WP_Error` without sending either action. |
| `pausatf_results_stored` | event ID, storage result | `ResultsRepository` stores results. |
| `pausatf_results_deleted` | event ID, count | `ResultsRepository` deletes an event's results. |
| `pausatf_set_event_taxonomies` | event ID, parsed results, metadata | `ResultsRepository` assigns taxonomies. |

The direct `store_event()` method uses the printed competition year for the season. A time zone offset cannot shift it to a different year. Omit the date if it is unknown. Supply complete calendar dates for repository and canonical imports. A month alone or a relative date such as `+1 day` stops the import before a post is written.

The canonical event import (`POST /events/import` and the calendar command) uses `replace_event_results()`. The admin import, the sync and `POST /import` use `ResultsImporter`, which fires only `pausatf_results_imported` of the actions above.

### Actions RM listens for and never fires

| Action | Listener | Effect |
| --- | --- | --- |
| `pausatf_result_imported` (event ID, count) | Grand Prix | Recomputes every series containing the event. RM fires the plural `pausatf_results_imported` instead; this one is for site code that wants a recompute. |

Webhooks do send `event.created` (when an event is first published, including imports) and `event.updated` (on later saves of a published event) and `record.created` (on `pausatf_new_record`). `record.approved` is sent on `pausatf_record_approved`. There is no `result.updated` event: RM has no flow that edits a stored result row, and a re-import replaces the event's rows and sends `result.created`. Webhook payloads are signed with HMAC-SHA256 in the `X-PAUSATF-Signature` header (`sha256=<hex>`), with `X-PAUSATF-Event` and `X-PAUSATF-Delivery` headers. A queued or retrying delivery to a paused webhook is marked failed and not sent.
