# Public competition results sources for 2026

Use the [source inventory](2026-results-sources.csv) to compare official reports with existing events and archive releases. The December 15, 2026 review covers selected championships and the completed races on the Pacific road and cross-country Grand Prix schedules. Each row represents one URL. Several URLs can describe one meet. Inclusion does not establish that an event is missing or authorize an import.

## Read the inventory

Dates are inclusive competition dates. Blank dates indicate a series index or an unverified date. The `kind` column identifies the format. A `web` page can require interactive filters or pagination.

| Review | How to use the source |
| --- | --- |
| `lookup` | Use an `index` to find reports, a `pointer` to reach the provider, or a 2025 `reference` to check the previous layout. |
| `compare` | Check the `results` against the complete stored field. For an event index, follow each event and round. |
| `hold` | Resolve the issue in `notes` first. A `provider` may require an export. A `subset` covers part of the field and a `copy` can disagree with the original. |

## Archived copies

The `wayback_url` column links to 46 of the 47 sources. Save Page Now reported 43 snapshots on December 15, 2026. A separate Wayback lookup found the Masters index and both 2025 reference PDFs. All three replayed successfully.

The Clarksburg timing provider is the only blank entry. Its replay returned HTTP 403. The PA Clarksburg results page has a snapshot.

Check the selected event, filters, pagination and actual rows on replay. Some timing sites load data separately. A timestamped page can be missing results. Keep the publisher’s original files and their checksums for archive review.

## Check before import

1. Match the event by date, venue, distance and source aliases. Check existing and unpublished events as well as archive releases. The [U20 meet](https://www.usatf.org/events/2026/2026-usatf-u20-outdoor-championships) spans two days. DirectAthletics lists the first day.
2. Retain original bytes, exact URL, retrieval time and checksum in controlled storage. Verify PDF conversions against the printed pages. Check every provider page and division. Keep race results separate from scoring tables.
3. Compare places, categories, marks and status by field and round. The [PA marathon table](https://www.pausatf.org/data/2026/RRMarathon2026.html) ends at place 8,539 and has no bib column. [MyRace](https://myrace.ai/races/cim-2026/results) reports 8,540 finishers. Compare the full lists using printed name, age, category, place and time. A final place alone cannot establish a missing result.
4. Check date conflicts against the [Pacific Masters listing](https://www.pausatf.org/masters-tf/) and the [Club Cross Country notice](https://www.usatf.org/events/2026/2026-27-usatf-club-cross-country-national-champion). For [Junior Olympic Cross Country](https://www.usatf.org/events/2026/2026-usatf-national-junior-olympic-cross-country-c), confirm that the organizer has finished corrections and verify the final release.
5. Preserve existing public URLs. Keep ambiguous matches on hold and route archive candidates through the [archive review workflow](archive-context.md) for independent verification before publication.
