# USATF records check

Checked against the sources below, all read on 2026-12-30.

## Sources

- 2026 USATF Competition Rules (official flipbook; listed at https://www.usatf.org/governance/rule-books, which lists no 2027 edition). Page numbers are the printed footer numbers.
- Readings: the rows read on 2026-12-30 were checked against the flipbook by a separate reader on 2026-12-31, who confirmed the rules, pages and quotes cited here.

## Checks

| Modelled fact | Code | Value in code | Value in source | Verdict |
| --- | --- | --- | --- | --- |
| Record wind limit | `USATFCompetitionRules::WIND_RULES` | 2.0 accepted, over is not | Rule 262.4(a), p. 155 | MATCH |
| Events needing a reading | `USATFRecordCategories::requires_wind_reading` | outdoor to 200 m and 200 m hurdles, long and triple jump | Rule 262.4(a), p. 155 | MATCH |
| 200 m on an outdoor 200 m oval | same | reading still required | Rule 262.4(a) exempts it | NOT IN SOURCE as code: the exemption is not modelled because RM does not store the track size |
| Combined events wind | not implemented | none | Rule 262.4(b), p. 156 | NOT IN SOURCE as code: not modelled |
| Wind measurement periods | `USATFCompetitionRules::WIND_RULES` | 10 s for 100 m and 80 m hurdles, 13 s for 100 and 110 m hurdles, 10 s for the 200 m events, 5 s for long and triple jump | Rule 163.10(a)-(b), p. 70-71 | MATCH; no period is stored for 60 m events, which the rule read does not list |
| Road course length | `USATFCompetitionRules::get_road_certification_rules` | add 1/1000; never short | Rule 240.3(a), p. 143 | MATCH |
| Road record drop and separation | `USATFCompetitionRules::road_course_meets_record_limits` | 1 m per km; 50% | Rule 265.4(a)-(b), p. 159 | MATCH |
| Road time rounding | `USATFCompetitionRules::TIMING_RULES` | up to the next whole second | Rule 165.7(a), p. 73 | MATCH, except the road mile |
| Road mile rounding | not implemented | whole second | Rule 165.11(c), p. 75: up to 0.01 | NOT IN SOURCE as code: results store whole seconds |
| Time basis | `USATFCompetitionRules::TIMING_RULES` | gun, net or combination; records gun time except masters | Rules 165.16, p. 76, and 265.8, p. 159 | MATCH |
| Default when nothing is stated | `PlacementTime::basis` | gun | no rule sets one | NOT IN SOURCE: RM's choice |
| National record categories | `USATFRecordCategories::NATIONAL_CATEGORIES` | six | Rule 261.1, p. 153 | MATCH |
| Road record distances | `USATFRecordCategories::ROAD_EVENTS` | the Rule 267 distances and times | Rule 267, p. 164 | MATCH; 100 mi and 1000 mi included |

## Not modelled

- Sanction, officials and verification requirements (Rules 262.3, 264, 265.1).
- Masters net-time record conditions (Rule 265.8) are data only; record checks do not pick a time basis.
- Women-only and mixed road records (Rule 265.5).
- Altitude data in `USATFCompetitionRules`.

## Open questions

- Should a 200 m on an outdoor 200 m oval be recorded so the wind exemption can apply?

## How to recheck

Reread Rules 163, 165, 240, 261, 262, 265 and 267. `tests/DomainUsatfRecordsTest.php` pins the values.
