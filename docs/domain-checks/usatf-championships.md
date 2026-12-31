# USATF championship rules check

Checked against the sources below, all read on 2026-12-30.

## Sources

- 2026 USATF Competition Rules (official flipbook; listed at https://www.usatf.org/governance/rule-books, which lists no 2027 edition). Page numbers are the printed footer numbers.
- Secondary, used where the book was not read: USATF event pages for the 2025-26 cross country championships, https://www.usatf.org/events/2025/2025-26-usatf-cross-country-championships/technical-instructions and the 2025-26 national club cross country championships, https://www.usatf.org/events/2025/2025-26-usatf-national-club-cross-country-champion/technical-instructions, and the 2026-27 club championships, https://www.usatf.org/events/2026/2026-27-usatf-club-cross-country-national-champion/competition-information

## Checks

| Modelled fact | Code | Value in code | Value in source | Verdict |
| --- | --- | --- | --- | --- |
| Cross country, open men and women | `USATFChampionshipRules::XC_RULES` | 10 km | Rules 15.5-15.6, p. 25 | MATCH |
| Cross country, U20 | same | 8 km men, 6 km women | Rules 15.5-15.6, p. 25 | MATCH |
| Cross country, masters | same | 8 km men, 6 km women | event pages only | OPEN: not read in the book |
| Club cross country distances | `USATFChampionshipRules::CLUB_XC_DISTANCES` | open men 10 km, open women 6 km, masters men 10 km (40+) and 8 km (60+), masters women 6 km, U20 men 8 km, U20 women 6 km | club championship event pages: 2025-26 technical instructions and 2026-27 competition information (the 2026-27 page adds the U20 races) | OPEN: taken from the event pages; not read in the book |
| Open declared and scoring | `USATFChampionshipRules::XC_RULES` | 8 and 5 | Rule 15.6, p. 25 | MATCH |
| U20 declared and scoring | same | 6 and 4 | Rule 15.6, p. 25 | MATCH |
| Masters men 40 and 50 | same | 5 of 9 | Rule 341.1, p. 200 | MATCH |
| Masters men 60 and women | same | 3 of 5 | Rule 341.1, p. 200 | MATCH |
| Tie-break | same | last scoring member | Rule 7.9(b), p. 15 | MATCH |
| Track team points | `USATFChampionshipRules::TRACK_TEAM_POINTS` | 5, 3, 2, 1 | Rule 7.3, p. 14 | MATCH |
| Road team scorers | `USATFChampionshipRules::ROAD_RULES` | men 5 (3 at 30 km, marathon, 1 h), women 3 | Rules 16 and 20, p. 26-27: "mostly" these | OPEN: per-championship exceptions not listed |
| Masters road team | same | 3 | Rule 341.1, p. 200 | MATCH |
| Masters age | `USATFChampionshipRules::MASTERS_RULES` | program 35, championships from 25 | Rule 330.2, p. 190 | MATCH |

## Not modelled

- Qualifying standards: the outdated table was removed.
- Championship road distances and schedule template are planning data, not rules.
- Residency and membership proof for eligibility.

## Open questions

- Which distances do masters and club cross country championships use?
- Which championships score other than five men or three women on the road?

## How to recheck

Reread Rules 7, 15, 16, 20, 330 and 341. `tests/DomainUsatfChampionshipsTest.php` pins the values.
