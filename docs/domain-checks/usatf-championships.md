# USATF championship rules check

Checked against the sources below, all read on 2026-12-30.

## Sources

- 2026 USATF Competition Rules (official flipbook; listed at https://www.usatf.org/governance/rule-books, which lists no 2027 edition). Page numbers are the printed footer numbers.
- Readings: the rows read on 2026-12-30 were checked against the flipbook by a separate reader on 2026-12-31, who confirmed the rules, pages and quotes cited here.
- Secondary, used where the book was not read: USATF event pages for the 2025-26 cross country championships, https://www.usatf.org/events/2025/2025-26-usatf-cross-country-championships/technical-instructions and the 2025-26 national club cross country championships, https://www.usatf.org/events/2025/2025-26-usatf-national-club-cross-country-champion/technical-instructions, and the 2026-27 club championships, https://www.usatf.org/events/2026/2026-27-usatf-club-cross-country-national-champion/competition-information

## Checks

| Modelled fact | Code | Value in code | Value in source | Verdict |
| --- | --- | --- | --- | --- |
| Cross country, open men and women | `USATFChampionshipRules::XC_RULES` | 10 km | Rules 15.5-15.6, p. 25 | MATCH |
| Cross country, U20 | same | 8 km men, 6 km women | Rules 15.5-15.6, p. 25 | MATCH |
| Cross country, masters | same | 8 km men, 6 km women | the book states none: Rule 15.7, p. 25, points to Rule 341.1, p. 200, which gives scoring only | NOT IN SOURCE: taken from the 2025-26 championship event page |
| Club cross country distances | `USATFChampionshipRules::CLUB_XC_DISTANCES` | open men 10 km, open women 6 km, masters men 10 km (40+) and 8 km (60+), masters women 6 km, U20 men 8 km, U20 women 6 km | club championship event pages: 2025-26 technical instructions and 2026-27 competition information (the 2026-27 page adds the U20 races) | NOT IN SOURCE: the book does not mention the club championship (a search for "Club Cross Country" found nothing); taken from the event pages |
| Open declared and scoring | `USATFChampionshipRules::XC_RULES` | 8 and 5 | Rule 15.6, p. 25 | MATCH |
| U20 declared and scoring | same | 6 and 4 | Rule 15.6, p. 25 | MATCH |
| Masters men 40 and 50 | same | 5 of 9 | Rule 341.1, p. 200 | MATCH |
| Masters men 60 and women | same | 3 of 5 | Rule 341.1, p. 200 | MATCH |
| Tie-break | same | last scoring member | Rule 7.9(b), p. 15 | MATCH |
| Track team points | `USATFChampionshipRules::TRACK_TEAM_POINTS` | 5, 3, 2, 1 | Rule 7.3, p. 14 | MATCH |
| Road team scorers | `USATFChampionshipRules::ROAD_RULES` | men 5 (3 at 30 km, marathon, 1 h), women 3 | Rule 16, p. 26: men score 5 of 8 declared from 5 km to 25 km and 3 of 5 at 30 km, the marathon and the track hour; Rule 20.3, p. 27: women score 3 of 5 | MATCH; declared numbers and the marathon relay are not modelled |
| Masters road team | same | 3 | Rule 341.1, p. 200 | MATCH |
| Masters age | `USATFChampionshipRules::MASTERS_RULES` | program 35, championships from 25 | Rule 330.2, p. 190 | MATCH |

## Not modelled

- Qualifying standards: the outdated table was removed.
- Championship road distances and schedule template are planning data, not rules.
- Residency and membership proof for eligibility.
- Team scoring at mountain, ultra and trail championships (Rule 21.4, p. 28: the top three score, the top five for open men under 30 km, in ten-year divisions). No such championship type exists here.
- Youth cross country distances (Rule 304.2, p. 181).

## Open questions

- None from the rule book. Masters and club cross country distances are set per championship, so recheck the event pages each season.

## How to recheck

Reread Rules 7, 15, 16, 20, 330 and 341. `tests/DomainUsatfChampionshipsTest.php` pins the values.
