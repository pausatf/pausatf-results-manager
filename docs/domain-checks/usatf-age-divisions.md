# USATF age divisions check

Checked against the sources below, all read on 2026-12-30.

## Sources

- 2026 USATF Competition Rules (official flipbook; listed at https://www.usatf.org/governance/rule-books, which lists no 2027 edition). Page numbers are the printed footer numbers.

## Checks

| Modelled fact | Code | Value in code | Value in source | Verdict |
| --- | --- | --- | --- | --- |
| Open minimum | `USATFAgeDivisions::AGE_RULES` | 14 track and race walk; 16 cross country and long distance | Rule 141.1(a), p. 48 | OPEN: confirmed in an earlier review, not reread 2026-12-30 |
| U20 | `USATFAgeDivisions::is_u20` | at least 14, not turning 20 that year | Rule 141.1(b), p. 48 | MATCH |
| Masters start | `USATFAgeDivisions::AGE_RULES` | 35 track and race walk, 40 long distance | Rule 141.1(d), p. 48 | MATCH |
| Over half marathon or 1 hour | `USATFAgeDivisions::minimum_age_for_event` | 16 | Rule 141.3(a), p. 48 | MATCH |
| Over marathon or 2 hours | same | 18 | Rule 141.3(b), p. 49 | MATCH |
| Youth bands, by birth year | `USATFAgeDivisions::YOUTH_DIVISIONS` | 8 and under to 17-18 | Rule 300.1(b), p. 166 | MATCH |
| Youth band names | `USATFAgeDivisions::YOUTH_DIVISIONS` | Sub-Bantam to Young | not in the 2026 book | NOT IN SOURCE: former USATF names kept as labels |
| Youth championship minimum | `USATFAgeDivisions::meets_youth_championship_age` | 7 on December 31 | Rule 300.1(c), p. 166 | MATCH |
| 18 through the Junior Olympics | `USATFAgeDivisions::get_youth_division_for_birth_date` | stays 17-18; not cross country | Rule 300.1(d), p. 166 | MATCH |
| Masters meet groups | `USATFAgeDivisions::MASTERS_DIVISIONS` | five-year groups from 25-29 | Rule 320.2, p. 189 | MATCH |
| Masters age date, track | `USATFAgeDivisions::AGE_RULES` | first day of meet | Rules 141.1(d), p. 48, and 320.4, p. 189 | MATCH |
| Masters age date, road | `USATFAgeDivisions::AGE_RULES` | race day | Rule 341.4, p. 200 | MATCH |
| Masters hurdle heights, men 25-49 | `USATFRecordCategories::get_hurdle_specs` with `$masters_competition` | 0.991 m (60, 110), 0.914 m (400) | Rule 332.2(i), p. 194-195 | MATCH; nothing in RM calls it yet |

## Not modelled

- Other hurdle heights and implement weights in `USATFRecordCategories` were not checked.
- High School and High Performance divisions (Rule 300.1(b)).

## Open questions

- Which age groups apply to individual masters long distance championships? Rules 341.4 and 341.10 do not say.

## How to recheck

Reread Rules 141, 300, 320 and 332. `tests/DomainUsatfAgeDivisionsTest.php` pins the values.
