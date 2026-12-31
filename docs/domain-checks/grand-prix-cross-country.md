# Cross country Grand Prix check

Checked against the sources below, all read on 2026-12-30.

## Sources

- PA Cross Country Rules and Guidelines, updated 3/1/26: https://www.pausatf.org/wp-content/uploads/2026/03/PA-Cross-Country-Rules.pdf
- PA LDR Guidelines and Rules, updated 2/27/2026: https://www.pausatf.org/wp-content/uploads/2026/03/ldr-guidelines-update.html
- 2026 Santa Cruz team results: https://www.pausatf.org/data/2026/XCSCRUZ2026ag.html

## Checks

| Modelled fact | Code | Value in code | Value in source | Verdict |
| --- | --- | --- | --- | --- |
| Individual points | `GrandPrixRules::PA_2026_POINTS` | 150 down to 1 | XC 1; LDR 11.1 | MATCH |
| Team points, places 1 to 10 | `XCTeamScoring::TEAM_POINTS` | 15 down to 1.5 | XC 2 | MATCH |
| Scorers, Open, Men's 40, Women's Open | `XCTeamScoring::division_rules` | 5 and 2 displacers; 4-runner teams after | XC 3.C | MATCH |
| Scorers, Men's 50 | same | 4 and 2 displacers; 3-runner teams after | XC 3.D | MATCH |
| Scorers, other divisions | same | 3 and 2 displacers | XC 3.D | MATCH |
| B team window | same | next 5 runners after the displacers | XC 3.G | MATCH |
| Complete B team | `XCTeamScoring::score` | ranked with A teams, takes a place, 0 points | LDR 20.1; XC 3.G; published 3rd place B team with "0 Points" | MATCH |
| Short B team | same | not counted | not stated | OPEN: the rules do not say |
| Tie on score | same | better last scorer | XC 3.E | MATCH |
| Races counted | `GrandPrixRules::get` | championship plus best five | XC 4 | MATCH |
| Divisions and minimum age | same | Open from 16, then decades | LDR 10 | MATCH |
| Carry-over and age-plus | same | yes | LDR 10 | MATCH; without a birth date a runner first seen after the birthday is not carried |

## Not modelled

- Drop-downs from team score sheets: need the scorer's sheets as input (`pausatf_results_xc_team_division` can move a runner).
- Membership and PA-club verification: need a membership data source; unverified rows are labelled provisional.
- Separate heats (XC 3.J) cannot be told apart.

## Open questions

- Does a short B team take a team place?
- XC 3.B refers to sections 5.C and 5.D, which the document does not have. RM follows 3.C and 3.D.

## How to recheck

Reread XC sections 1 to 4 and compare one published race. `tests/DomainGrandPrixCrossCountryTest.php` pins the values.
