# Modules, admin screens and importers

Results Manager (RM) is a set of features behind toggles. Core results import and display, athletes, and the sanctions notice shortcodes always load. Everything else loads only while its feature is on.

## Features

Open **PAUSATF Results > Settings > Features**. Use Enter or Space to expand a category and Space to change a checkbox. With JavaScript enabled, selecting a feature also selects its dependencies. Clearing a dependency clears the features that need it. Without JavaScript, check the listed requirements yourself. If any are missing, the form explains what to change and keeps the previous settings.

Choose **Save Feature Settings** to store the choices in `pausatf_features`. Bulk actions affect only the available checkboxes. For example, if PHP temporarily lacks GD, saving leaves the certificate preference intact. This also preserves add-ons that depend on an unavailable feature. If someone has saved a newer selection, reload the page and apply your changes again.

Reload after saving to load the selected features. Webhooks and Grand Prix install missing tables on the next `admin_init`. For other features that own tables, use **Settings > Tools > Repair Database Tables** after enabling them.

| Feature ID | Default | Needs | What it provides |
| --- | --- | --- | --- |
| `core_results`, `core_athletes` | On, fixed | | Results import and display, athlete profiles. |
| `usatf_rules_engine` | On | | The Rules classes. See [classification-and-records.md](classification-and-records.md). |
| `records_database` | On | rules engine | Association records with a pending-review workflow. |
| `ranking_system` | On | rules engine | Seasonal, all-time and age-graded rankings. |
| `age_graded_rankings` | Off | ranking system | Age-graded rankings. Needs an imported factor table. See [age-grading.md](age-grading.md). |
| `athlete_dashboard` | On | | `[pausatf_athlete_dashboard]`. |
| `athlete_claim` | On | | Users claim athlete profiles; an administrator reviews the claim. |
| `certificates` | On | | Finisher certificates and share cards. Certificates download as printable HTML unless the site provides mPDF, which the plugin does not ship. Share cards need the PHP `gd` extension and use its built-in font, enlarged, unless `assets/fonts/` holds Open Sans. |
| `grand_prix` | On | | Grand Prix series and standings. See [grand-prix.md](grand-prix.md). |
| `performance_tracker` | Off | | Personal records and performance trends. |
| `club_manager` | On | | Club profiles, rosters and cross country team standings per race. Team standings read the `sex` column, so results with no stored sex are not scored. |
| `race_director_portal` | On | | Race directors create events and upload results (CSV, HTML or Hy-Tek files) from `[pausatf_rd_portal]`. |
| `csv_importer` | On | | CSV import with flexible column mapping. |
| `data_exporter` | On | | Results export as CSV or PDF. |
| `hytek_importer` | On | | Hy-Tek Meet Manager files. |
| `runsignup_integration` | Off | | RunSignUp race and result import. |
| `athlinks_integration` | Off | | Athlinks athlete history. |
| `usatf_verification` | Off | | USATF membership number lookup. |
| `timing_systems` | Off | | ChronoTrack, MYLAPS, and Webscorer clients. RaceTab is a placeholder. |
| `strava_sync` | Off | | Strava and Garmin activity links. |
| `ultrasignup_import` | Off | | UltraSignup static race results. |
| `rest_api` | On | | The public `pausatf/v1` results routes. |
| `graphql_api` | Off | | The `/pausatf-graphql` endpoint. |
| `webhooks` | Off | | Signed outbound notifications with retry. |
| `rdf_support` | Off | | RDF export and the SPARQL endpoint. |

The integrations and the CSV and Hy-Tek importers are code classes. Apart from the Race Director Portal, which calls the CSV and Hy-Tek importers, and Strava's OAuth callback, they have no admin screen, command or route; a site calls them from its own code. **Settings > Integrations** asks only for Strava credentials. A site whose code calls RunSignUp, Athlinks or USATF verification shows their fields with the `pausatf_results_integration_settings` filter:

```php
add_filter('pausatf_results_integration_settings', static fn(array $ids) => [...$ids, 'runsignup_integration']);
```

 The timing system and Garmin keys are options with no form field.

## Admin screens

All screens need `manage_options`, except the Race Director Portal.

| Screen | Where | What it does |
| --- | --- | --- |
| Dashboard | **PAUSATF Results** | Event, athlete and result counts, quick links and recent imports. |
| Import | **PAUSATF Results > Import** | Import one page by URL, analyze a URL's format, queue a batch import for a year from 1994 through the current site year, upload one `.html` or `.htm` results page (up to 10 MB), and see the next scheduled sync. An upload goes through the same parsers as a URL import (`ResultsImporter::import_from_html()`); it is parsed from PHP's temporary file and not kept. |
| Settings | **PAUSATF Results > Settings** | Four tabs, below. |
| RDF/SPARQL | **PAUSATF Results > RDF/SPARQL** | Endpoint list, query form, export links and documentation. RDF feature only. |
| Webhooks | **PAUSATF Results > Webhooks** | Add and edit endpoints, rotate signing secrets, and pause or resume delivery without deleting configuration or delivery history. Deliveries are logged in `pausatf_webhook_logs`. Webhooks feature only. |
| RD Portal | **PAUSATF Results > RD Portal** | Admin view of the portal. Needs `pausatf_race_director`. |
| Archive review | **PAUSATF Results > Archive review** | The bundled archive workflow. Not loaded while PAUSATF Site's Archive is active. |
| Profile Claims | **PAUSATF Results > Profile Claims** | Claim posts. Athlete Self-Claim only. |

Settings tabs:

- **Features.** The toggles, with Enable All, Disable Optional and Reset to Defaults buttons.
- **General.** Automatic sync (on or off, and `hourly`, `twicedaily`, `daily` or `weekly`), a retained automatic creation preference, the minimum event count for the bulk profile tool (1 to 20), and the read-only legacy source URL (`https://www.pausatf.org/data/`, the constant `PAUSATF_LEGACY_SOURCE_URL`).
- **Integrations.** Enter a key and secret for RunSignUp or USATF, a key for Athlinks, or a client ID and secret for Strava. The form shows only enabled providers. Blank fields keep their saved values. To clear one, leave it blank, select **Remove** and save. Disabling a provider keeps its settings.
- **Tools.** Bulk operations and maintenance:
  - [Create Missing Athlete Profiles](reference.md#bulk-athlete-profiles) counts distinct public events. It skips ambiguous names and never reassigns a result.
  - [Review import sources](reference.md#review-import-sources) compares historical PAUSATF pages with published results. It leaves the results and the import log intact.
  - Scan All Results for Potential Records, which lists up to 25 potential records from published events and saves nothing. It uses each result's stored sex and skips results with no M or F category (see [classification-and-records.md](classification-and-records.md)).
  - Regenerate All Rankings rebuilds every event, sex and division for the current year.
  - Repair Database Tables re-runs the table installers for enabled features.
  - **Clear Results Manager caches** deletes RM's own database transient rows (`pausatf_usatf_*` and `pausatf_cert_gen_*`) and invalidates RM event summaries. It expires summaries by deleting a single site key. Other groups and sites keep their cached data. Membership lookups and certificate rate limits in a persistent object cache expire separately. The tool preserves PAUSATF Site transients.
  - Delete All Data, described below.

### Delete All Data

Only an administrator with `manage_options` can confirm this operation on the Tools page. Verify a restorable backup first. Pause imports, scheduled jobs and other writers. Review and undo active corrections, and resolve claimed athlete links. A reset has no undo command. Use the [recovery notes](upgrading.md#reset-recovery) if the request stops or the browser loses its connection.

The reset empties these Results Manager tables in one InnoDB transaction. Optional tables may be absent. Row IDs continue from their previous sequence.

- `pausatf_results` and `pausatf_imports`
- `pausatf_records`, `pausatf_pending_records` and `pausatf_rankings`
- `pausatf_grand_prix_series`, `pausatf_grand_prix_events` and `pausatf_grand_prix_standings`
- `pausatf_webhooks` and `pausatf_webhook_logs`

After commit, WordPress deletes athlete and claim posts. It deletes event posts only when both the WordPress option and its database value identify Results Manager as the owner. The selection keeps the status exclusions from WordPress's `any` query, including trash. A hook can prevent deletion. Results Manager stops on the first failed post and reports partial cleanup.

The reset invalidates event summaries and clears its own database transients. It preserves PAUSATF Site events and their migration metadata, shared archive tables, retired sanctions tables, settings, API keys, schema options and imported age-grading factors. Site migration metadata can describe a previous import after the live table is cleared.

## How results get in

| Path | Entry point | Stores through | Notes |
| --- | --- | --- | --- |
| Legacy HTML by URL or upload | Import screen (URL or file), `POST /pausatf/v1/import`, the sync | `ResultsImporter` | Detects table, fixed-width and Word-generated HTML. Replaces the event's existing results. |
| Scheduled sync and batch | `pausatf_results_sync`, `pausatf_batch_import` | `ResultsImporter` | Reads new pages from `PAUSATF_LEGACY_SOURCE_URL`. [Scheduling and recovery](reference.md#cron). |
| Canonical event JSON | `POST /pausatf/v1/events/import`, the calendar command | `CanonicalEventService`, then `ResultsRepository` | Creates or updates the event by `event_uid`. Links athletes by source identifier. Sets PAUSATF Site's start, timezone and state keys when that module is loaded. |
| CSV | Race Director Portal upload handler and site code | `CSVImporter`, then `ResultsRepository` | [Validation and recovery](reference.md#csv-imports). |
| Hy-Tek | Race Director Portal and site code | `HyTekImporter` | [Supported records and limits](reference.md#director-uploads). |
| ChronoTrack, MYLAPS, Webscorer | Code | `ProviderRace` and `ResultsRepository` | [Feed validation and draft recovery](reference.md#timing-system-imports). |
| RunSignup | Code | `RunSignUpIntegration` and `ProviderRace` | [Event selection and result sets](reference.md#runsignup-imports). |
| Athlinks | Code | `AthlinksIntegration` and `ProviderRace` | [Athlete history and retries](reference.md#athlinks-history). |
| UltraSignup | Code | `UltraSignupImport` and `ProviderRace` | [Static table requirements and recovery](reference.md#ultrasignup-imports). |

All of them write the legacy `_pausatf_event_date`. Which of them keep sex as listed is in [classification-and-records.md](classification-and-records.md#sex-as-listed). Every outbound request (the sync's and batch import's directory listings, the Import screen's Analyze request, and the result pages that `ResultsImporter::import_from_url()` fetches) verifies TLS certificates against WordPress's CA bundle.

## Parsers

`ParserDetector` tries the registered parsers in priority order, lowest number first, and uses the first that can parse the page: `ParserWord` (10, Word-generated HTML), `ParserTable` (20, HTML tables, 2008 and later) and `ParserPre` (30, fixed-width text, 1996 to 2007). To add one, implement `ParserInterface` (`can_parse()`, `parse()`, `get_priority()`, `get_id()`) and register it in `ParserDetector::register_default_parsers()`.
