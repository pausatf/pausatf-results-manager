# Changelog

This file follows the [Keep a Changelog](https://keepachangelog.com/) layout. Pull request numbers refer to the `pausatf/pausatf-results-manager` repository. Upgrade steps are in [docs/upgrading.md](docs/upgrading.md). History before 2.4.0 is in the git log and the version tags.

## Unreleased

### Changed

- Unified all eight WordPress admin screens (`Overview`, `Import`, `Corrections`, `Settings`, `RDF/SPARQL`, `Archive Review`, `Race Director Portal`, and `Webhooks`) under a shared Jetpack UI masthead (`PAUSATF\Results\JetpackShell`), capability-scoped horizontal navigation tabs, live feature-status chips, `#f6f7f7` canvas surfaces, and instant client-side feature filtering, plus hardened the SPARQL admin query preview renderer to construct DOM nodes without HTML string interpolation.
- Unverified Grand Prix standings are marked provisional in the shortcode and carry `verified` in GraphQL.
- `performance_tracker`, `runsignup_integration`, `timing_systems` and `ultrasignup_import` are off by default, and the settings screen asks for Strava keys only unless `pausatf_results_integration_settings` adds a provider.
- The Race Director Portal no longer asks whether an event is USATF sanctioned.
- PHP 8.5 is now the minimum, the version Ubuntu 26.04 LTS ships. CI, container images and static analysis use it.
- Grand Prix follows published 2026 practice where the rule texts are silent: MUT Mixed teams are scored and count in Overall (team sheets through `pausatf_results_gp_mut_team`); a cross country B team may be one runner short and takes scorers plus two displacers; runners on neither cross country team no longer take places. Recalculate MUT and cross country series.
- Grand Prix: complete cross country B teams take a team place and score 0; the road Short and Long series share one team table; new series require a rule set; series can store a scheduled race count (GP schema 3).

### Fixed

- Grand Prix and cross country team scoring no longer count DNF, DNS or DQ rows.
- RM no longer replaces PAUSATF Site's `pausatf_discipline` and `pausatf_series` registrations.
- `[pausatf_results]` is left to PAUSATF Site when it has registered it. RM's results tables are available as `[pausatf_event_results]`.
- Grand Prix standings and rankings use public events only, follow status and password changes and result deletion, and are replaced in one transaction.
- Age-graded rankings match the event as a whole token, so a 15K no longer counts as a 5K.
- Rankings use the Grand Prix athlete identity instead of the printed name.
- The Strava OAuth callback is registered when the integration loads, so authorizing now completes.
- The settings record scan covers every public event instead of treating the year as an event ID, and no longer reads a 15K as a 5K.
- Scheduled and batch imports process a bounded number of pages and back off pages that fail.
- `event.created` fires when an event is first published, including imports, and paused webhooks receive no queued or retried deliveries.
- Deactivation removes queued import and webhook jobs.
- RDF and SPARQL include event distance and athlete club from the keys the plugin writes.
- Share card text is readable without font files, and certificates are described as printable HTML unless mPDF is installed.
- Stored standings and rankings are corrected after a permanent event deletion or a replacement import, and ranking generation upgrades its table first.
- USATF rules data now follows the 2026 rule book: record wind readings apply outdoors to the Rule 262.4(a) events, road courses must not be short, cross country distances and declared or scoring runners (Rules 15.5, 15.6, 341.1), men's masters hurdle heights, youth Junior Olympic age rules, road record distances, and masters championship eligibility from 25. The unused 0.24 second hand-time conversion and the outdated event standards table are removed.
- Club cross country has its own distances, taken from the USATF club championship event pages: open women 6 km, masters men 10 km from age 40 and 8 km from age 60.
- Wind measurement periods follow Rule 163.10 for the 80 m hurdles, the 200 m events and the horizontal jumps as well as the 100 m and sprint hurdles.

### Security

- Certificate templates are chosen from the stored result. The personal record template is removed.
- The SPARQL endpoint limits query size, complexity, run time, data loaded and request rate.
- GraphQL caps page and request sizes and request rate, and answers for records, rankings and Grand Prix only while the feature is on.
- Uninstall blanks webhook secrets, removes the schema options, both sides of athlete claims and the race director role and capability.

### Added

- `wp pausatf-results grand-prix create`, `add-event` and `calculate`. Standings without a year show the latest season that has the series.
- Grand Prix team-only events, and MUT duration races ranked by distance covered (CSV column `distance covered m`).
- Written checks of the Grand Prix and USATF rule data against their sources in `docs/domain-checks/`, each pinned by a test.

## 2.5.2 - 2026-12-21

### Added

- Athlete profiles show paged histories with event names, competition dates and clubs. Existing REST clients can opt into paging with `page` or `limit`.
- Administrators can [correct and undo a live result](docs/reference.md#correct-a-live-result) with a reason and history. Active corrections block event replacement until reviewed and reversed. The results, posts and post meta tables must use InnoDB.
- Administrators can manage outbound webhooks from the settings screen, with webhook tables provisioned automatically when the feature is enabled (#239).
- Added the `languages/pausatf-results.pot` translation template, textdomain loading, localized admin/public script strings, and translated Grand Prix standings (#217, #230, #250).

### Security

- Validated the Strava OAuth callback `state` parameter before exchanging tokens (#229).
- Routed outbound webhook deliveries through `wp_safe_remote_post` (#235) and enforced 10 MB read limits on admin HTML uploads and remote HTML fetches (#234, #247).

### Fixed

- Enforced referential integrity across atomic record approvals, feature-table schema verification, Grand Prix parent series checks, and post/user deletion cleanup (#252).
- Hardened import ownership, concurrency locking, validation, and frontend/archive WCAG accessibility across event, division, and archive views (#202-#215, #226, #228, #241, #242).
- Results without a finishing place, such as DNF, now follow the finishers in event tables, division lists, REST and GraphQL responses, linked data, club entries and downloads.
- Directory imports now read the selected folder literally, including brackets in its name. They distinguish missing folders from empty folders and preserve the CLI execution limit.
- [Scheduled imports](docs/reference.md#cron) register both callbacks during startup and honor the saved interval. Batch imports accept the current year and report duplicate or failed queue requests. Background imports skip completed sources and leave existing events for manual review.
- [Integration settings](docs/modules.md) preserve saved values for disabled providers and blank fields. Administrators can set the USATF secret and see the Strava callback URL used by the plugin.
- [Import matching](docs/athlete-identity.md#import-matching) checks conflicting profile metadata, source identifiers and existing finishers before assigning an athlete. Unresolved results keep their source data.
- [Bulk athlete creation](docs/reference.md#bulk-athlete-profiles) submits once, preserves existing links and skips conflicting names and source identifiers.
- Interactive tables reuse event counts and division labels until the next results write or cache expiry. Deleting an event's results now updates its stored count in the same transaction. Live REST result responses discourage caching.
- Club profiles read published PAUSATF Membership entries, separate namesakes with different athlete IDs and fetch only the ten displayed athletes.
- [Fixed-width HTML imports](docs/reference.md#fixed-width-html-results) preserve international names, displayed marks and decoded source lines across sections. A malformed numbered row stops the import before replacement.
- [Athlinks history](docs/reference.md#athlinks-history) checks every page and compares complete result IDs. Retrying an import preserves corrected rows and only adds new performances. A failed race leaves the sync timestamp unchanged.
- [RunSignup imports](docs/reference.md#runsignup-imports) use the selected event date and a single public result set. They check all pages before publication and keep separate editions and distances distinct.
- [UltraSignup imports](docs/reference.md#ultrasignup-imports) reject partial tables and invalid times, retain original cell text and verify race metadata before publication. A retry preserves existing results.
- [Timing imports](docs/reference.md#timing-system-imports) check complete feeds and save rows before publishing. Retrying a failed publication preserves the saved results. Repeated race IDs require review.
- The [Race Director Portal](docs/reference.md#director-portal) now supports draft submission, event renaming, result uploads and event navigation from the dashboard and shortcode.
- [Director uploads](docs/reference.md#director-uploads) now apply HTML and Hy-Tek results to the selected event. The importer checks all supported ZIP entries before saving. Relay results require separate review.
- HTML and canonical imports replace an event's rows in one InnoDB transaction. An empty HTML table, a numbered finisher without a name, or a failed database write no longer counts as a completed import. See [import recovery](docs/reference.md#import-recovery).
- Calendar updates with missing or empty results preserve the stored rows and count. Canonical imports check dates, row types, storage limits and repeated identified rows before updating the event. Multi-day race times can exceed 72 hours.
- [CSV imports](docs/reference.md#csv-imports) validate the file before creating a draft, detect repeated uploads and save complete batches. The portal uses the temporary CSV file. The replacement checkbox now replaces existing rows when explicitly selected.
- The results repository updates the total count in the row transaction. Use `pausatf_results_imported` for completed imports. Count changes still fire post-write metadata actions. Check custom pre-write filters before upgrading.

## 2.5.1 - 2026-11-20

### Fixed

- **Clear All Caches** deleted every `pausatf_` transient, including PAUSATF Site's. It now deletes only RM's (`pausatf_usatf_*` and `pausatf_cert_gen_*`), the same list Delete All Data uses.
- The records scan uses a result's stored sex (`sex_listed`, then `sex`, through `ListedSex::category()`) instead of the division label. A listed sex other than M or F is never matched against men's or women's records; only legacy rows with no stored sex fall back to the label.
- The `record.approved` webhook event now fires. `RecordsDatabase::approve_record()` fires the new `pausatf_record_approved` action and Webhooks sends it.
- Removed the `result.updated` webhook event. RM has no flow that edits a stored result, and a re-import replaces the event's rows and sends `result.created`. It never fired, so a webhook that still lists it loses nothing; re-save it to drop the stale entry.

## 2.5.0 - 2026-11-20

Changes since 2.4.0, in merge order.

### Added

- The Import screen's **Upload HTML File** form now imports the page. It had no handler. It accepts one `.html` or `.htm` file up to 10 MB, checks the nonce and `manage_options`, and parses through `ResultsImporter` like a URL import.
- Grand Prix standings for the PA 2026 road, cross country and MUT rules. Series gain `ruleset` and `series_part`, series events gain `team_multiplier`, `is_championship` and `distance_m`, and standings gain `athlete_key`, `entry_type`, `standing_type` and `verified`. Series without a ruleset keep the earlier scoring. See [docs/grand-prix.md](docs/grand-prix.md). (#118)
- Athlete identity through PAUSATF Site's Archive, with a fallback to RM's athlete post and then a normalized name. See [docs/athlete-identity.md](docs/athlete-identity.md). (#117)
- Cross country team scoring after the PA Cross Country Rules updated 3/1/26: divisions, displacers, B teams, short teams and tie-breaks. (#116)
- Age grading from an imported factor table, with `wp pausatf-results age-grading import` and `status`. See [docs/age-grading.md](docs/age-grading.md). (#115)
- Placement time by the event's stated basis (gun, net or combination), with official times rounded up to the next whole second (Rules 165.11(c) and 165.16). (#113)
- Rule 265.4 road record course limits as `USATFCompetitionRules::road_course_meets_record_limits()`. (#112)
- A `sex_listed` column that keeps sex as the results list it. (#111)
- Rule 141 classifications per discipline, and Rule 320.2 masters-meet groups M/W25 and M/W30. (#110)
- `EventDate`, the single reader of an event's competition date. (#109)
- `SECURITY.md`. (#107)
- `.gitattributes` export rules that keep development files out of dist archives. (#102)

### Changed

- Event dates are read from `_pausatf_event_start` first, then `_pausatf_event_date`. (#109)
- Age divisions depend on the discipline: masters start at 35 for track and field and race walking and 40 for long distance running; Open is 14 or 16 by discipline; U20 is a date test. (#110)
- Results store the scoring category in `sex` (M, F or null). A sex other than M or F is shown and not scored, and is no longer treated as male. (#111)
- Age-graded rankings are off by default and show only rows from the loaded table edition. Earlier rows computed from placeholder factors are hidden. (#115)
- ChronoTrack, Athlinks, MYLAPS, RunSignUp and UltraSignUp importers round times up to the next whole second and place by the event's basis, gun time by default. (#113)
- Road record checks no longer say point-to-point courses are never eligible. (#112)
- When PAUSATF Site's Archive module is active, the bundled archive (admin menu, `pausatf/v1/archive/*` routes, `[pausatf_archive_release]` and the `archive` CLI) does not load. The `pausatf_results_defer_archive_to_site` filter forces either behavior. (#104)
- Documentation rewritten to match the code: README, `readme.txt`, and the pages under `docs/`.

### Removed

- `ResultsImporterV2` with its `ImportResult` and `BatchImportResult` classes (`includes/class-results-importer-v2.php`), and the abstract `RestController` (`includes/api/class-rest-controller.php`), which nothing loaded or referenced. The hooks only `ResultsImporterV2` declared (`pausatf_pre_parse_html`, `pausatf_validate_parsed_results`, `pausatf_should_skip_import_file`, `pausatf_batch_import_file_processed`, `pausatf_import_completed`) never ran and are gone with it.
- The Sanctions Manager: its admin page, AJAX actions, REST routes, forms, fee table, notification emails, reminder cron job and Features entry. Its tables, option and role capabilities are kept. The three sanction shortcodes print a notice linking to PA's sanctions page. See [docs/sanctions-retirement.md](docs/sanctions-retirement.md). (#114)

### Fixed

- Grand Prix standings now recompute after every import. RM's importers fire `pausatf_results_imported` once per event after storing its results, and Grand Prix listens for it as well as `pausatf_result_imported`. Approving an athlete claim fires `pausatf_athlete_claimed`, and **Regenerate All Rankings** fires `pausatf_rankings_updated` once per event, so the `result.created`, `athlete.claimed` and `ranking.updated` webhooks are sent. See [docs/reference.md](docs/reference.md#actions).
- Placeholder age factors and an age-graded percentage that ignored the factor. (#115)
- **Delete All Data** empties exactly the tables RM creates, including the Grand Prix series and standings, `pausatf_pending_records` and the webhook log, and no longer tries table names RM never creates. It deletes event posts only while RM owns the `pausatf_event` type, so it never deletes PAUSATF Site's events, and it deletes only RM's own transients. See [docs/modules.md](docs/modules.md).
- XC club team standings that depended on an unspecified MySQL variable ordering. (#116)
- Sex as listed is stored by every importer. The legacy HTML importer (Import screen, sync, batch, `POST /import`), Hy-Tek, RunSignUp, Athlinks and the timing system importers dropped it, and the CSV importer wrote the printed value into the one-character `sex` column. All now write the category to `sex` and the printed value to `sex_listed` through `ListedSex`. The fixed-width parser no longer upper-cases the printed letter, and `USATFAgeDivisions::scoring_sex()` uses `ListedSex::category()`, so both accept MALE, WOMEN, GIRLS and the other spelled-out forms.

### Security

- Verify TLS certificates on outbound requests. The scheduled sync's and batch import's directory listings and the Import screen's Analyze request had verification turned off; the 2.2.0 entry "TLS verification enabled on imports" covered only the result page fetches.

### CI and dependencies

- Grouped `github/codeql-action` updates, with `init`, `autobuild` and `analyze` on one version. (#103)
- MySQL 8.4 in end-to-end tests, no package cache in the SBOM workflow, exact pin comments, and the `develop` branch trigger removed. (#107)
- Dependency updates: PHPUnit 13.4.6, `softprops/action-gh-release` 3.0.4, and the npm group. (#97, #99, #100)

## 2.4.0

- Defers the `pausatf_event` post type to PAUSATF Site when its Events module is active, and keeps canonical event imports publishable. (#101)

## 2.2.0

- Security hardening for certificate and share-card generation, DOM-safe athlete search, TLS verification enabled on imports.
