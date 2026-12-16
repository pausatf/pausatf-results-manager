# Modules, admin screens and importers

Results Manager (RM) is a set of features behind toggles. Core results import and display, athletes, and the sanctions notice shortcodes always load. Everything else loads only while its feature is on.

## Features

Open **PAUSATF Results > Settings > Features**. Use Enter or Space to expand a category and Space to change a checkbox. With JavaScript enabled, selecting a feature also selects its dependencies. Clearing a dependency clears the features that need it. Without JavaScript, check the listed requirements yourself. If any are missing, the form explains what to change and keeps the previous settings.

Choose **Save Feature Settings** to store the choices in `pausatf_features`. Bulk actions affect only the available checkboxes. For example, if PHP temporarily lacks GD, saving leaves the certificate preference intact. This also preserves add-ons that depend on an unavailable feature. If someone has saved a newer selection, reload the page and apply your changes again.

Reload after saving to load the selected features. A newly enabled feature that owns tables creates them on the next `admin_init` or through **Settings > Tools > Repair Database Tables**.

| Feature ID | Default | Needs | What it provides |
| --- | --- | --- | --- |
| `core_results`, `core_athletes` | On, fixed | | Results import and display, athlete profiles. |
| `usatf_rules_engine` | On | | The Rules classes. See [classification-and-records.md](classification-and-records.md). |
| `records_database` | On | rules engine | Association records with a pending-review workflow. |
| `ranking_system` | On | rules engine | Seasonal, all-time and age-graded rankings. |
| `age_graded_rankings` | Off | ranking system | Age-graded rankings. Needs an imported factor table. See [age-grading.md](age-grading.md). |
| `athlete_dashboard` | On | | `[pausatf_athlete_dashboard]`. |
| `athlete_claim` | On | | Users claim athlete profiles; an administrator reviews the claim. |
| `certificates` | On | | Finisher certificates and share cards. Needs the PHP `gd` extension. |
| `grand_prix` | On | | Grand Prix series and standings. See [grand-prix.md](grand-prix.md). |
| `performance_tracker` | On | | Personal records and performance trends. |
| `club_manager` | On | | Club profiles, rosters and cross country team standings per race. Team standings read the `sex` column, so results with no stored sex are not scored. |
| `race_director_portal` | On | | Race directors create events and upload results (CSV, HTML or Hy-Tek files) from `[pausatf_rd_portal]`. |
| `csv_importer` | On | | CSV import with flexible column mapping. |
| `data_exporter` | On | | Results export as CSV or PDF. |
| `hytek_importer` | On | | Hy-Tek Meet Manager files. |
| `runsignup_integration` | On | | RunSignUp race and result import. |
| `athlinks_integration` | Off | | Athlinks athlete history. |
| `usatf_verification` | Off | | USATF membership number lookup. |
| `timing_systems` | On | | ChronoTrack, MYLAPS, and Webscorer clients. RaceTab is a placeholder. |
| `strava_sync` | Off | | Strava and Garmin activity links. |
| `ultrasignup_import` | On | | UltraSignup static race results. |
| `rest_api` | On | | The public `pausatf/v1` results routes. |
| `graphql_api` | Off | | The `/pausatf-graphql` endpoint. |
| `webhooks` | Off | | Signed outbound notifications with retry. |
| `rdf_support` | Off | | RDF export and the SPARQL endpoint. |

The integrations and the CSV and Hy-Tek importers are code classes. Apart from the Race Director Portal, which calls the CSV and Hy-Tek importers, and Strava's OAuth callback, they have no admin screen, command or route; a site calls them from its own code. Credentials for RunSignUp, Athlinks, USATF and Strava are entered on **Settings > Integrations**. The timing system and Garmin keys are options with no form field.

## Admin screens

All screens need `manage_options`, except the Race Director Portal.

| Screen | Where | What it does |
| --- | --- | --- |
| Dashboard | **PAUSATF Results** | Event, athlete and result counts, quick links and recent imports. |
| Import | **PAUSATF Results > Import** | Import one page by URL, analyze a URL's format, queue a batch import for a year from 1994 through the current site year, upload one `.html` or `.htm` results page (up to 10 MB), and see the next scheduled sync. An upload goes through the same parsers as a URL import (`ResultsImporter::import_from_html()`); it is parsed from PHP's temporary file and not kept. |
| Settings | **PAUSATF Results > Settings** | Four tabs, below. |
| RDF/SPARQL | **PAUSATF Results > RDF/SPARQL** | Endpoint list, query form, export links and documentation. RDF feature only. |
| Webhooks | **PAUSATF Results > Webhooks** | List registered webhooks, add one, and see the selectable events. Deliveries are logged in `pausatf_webhook_logs`. Webhooks feature only. |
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
  - Scan All Results for Potential Records, which queues pending records for review. It uses each result's stored sex and skips results with no M or F category (see [classification-and-records.md](classification-and-records.md)).
  - Regenerate All Rankings rebuilds every event, sex and division for the current year.
  - Repair Database Tables re-runs the table installers for enabled features.
  - **Clear Results Manager caches** deletes RM's own database transient rows (`pausatf_usatf_*` and `pausatf_cert_gen_*`) and invalidates RM event summaries. It expires summaries by deleting a single site key. Other groups and sites keep their cached data. Membership lookups and certificate rate limits in a persistent object cache expire separately. The tool preserves PAUSATF Site transients.
  - Delete All Data, described below.

**Delete All Data** empties every table RM creates that exists: `pausatf_results`, `pausatf_imports`, `pausatf_records`, `pausatf_pending_records`, `pausatf_rankings`, `pausatf_grand_prix_series`, `pausatf_grand_prix_events`, `pausatf_grand_prix_standings`, `pausatf_webhooks` and `pausatf_webhook_logs`. It permanently deletes every `pausatf_athlete` and `pausatf_claim` post, in any status. It deletes `pausatf_event` posts only while RM owns that post type (`pausatf_results_event_type_owner` is `pausatf-results`); when PAUSATF Site owns it, or no owner is recorded yet, no event is touched, and RM's meta on those events (such as `_pausatf_result_count`) is left as it was. It invalidates RM event summaries and deletes RM's own database transient rows (`pausatf_usatf_*` and `pausatf_cert_gen_*`). It keeps the bundled archive tables, whose `pausatf_archive_` prefix PAUSATF Site's Archive also uses, the retired sanctions tables, settings, API keys, the schema options and the imported age-grading table. It needs `manage_options`, the page nonce and the browser confirmation, and it cannot be undone.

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
