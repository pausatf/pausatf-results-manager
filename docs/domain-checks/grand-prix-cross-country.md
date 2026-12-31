# Cross country Grand Prix check

Checked against the sources below, all read on 2026-12-30.

Where the rule documents are silent or conflict, the 2026 standings and results pausatf.org published are the authority (owner's ruling, 2026-12-30). Rule wording problems are listed for the committee below.

## Sources

- PA Cross Country Rules and Guidelines, updated 3/1/26: https://www.pausatf.org/wp-content/uploads/2026/03/PA-Cross-Country-Rules.pdf
- PA LDR Guidelines and Rules, updated 2/27/2026: https://www.pausatf.org/wp-content/uploads/2026/03/ldr-guidelines-update.html
- 2026 team results for all nine races, 89 division tables, for example Santa Cruz: https://www.pausatf.org/data/2026/XCSCRUZ2026ag.html (the others replace `SCRUZ` with `AGGIES`, `Champs`, `EMP`, `GAR`, `GGP`, `REBEL`, `TAM` or `WILLOW`)

## Checks

| Modelled fact | Code | Value in code | Value in source | Verdict |
| --- | --- | --- | --- | --- |
| Individual points | `GrandPrixRules::PA_2026_POINTS` | 150 down to 1 | XC 1; LDR 11.1 | MATCH |
| Team points, places 1 to 10 | `XCTeamScoring::TEAM_POINTS` | 15 down to 1.5 | XC 2 | MATCH |
| Scorers, Open, Men's 40, Women's Open | `XCTeamScoring::division_rules` | 5 and 2 displacers; 4-runner teams after | XC 3.C | MATCH |
| Scorers, Men's 50 | same | 4 and 2 displacers; 3-runner teams after | XC 3.D | MATCH |
| Scorers, other divisions | same | 3 and 2 displacers | XC 3.D | MATCH |
| B team window | same | scorers plus two displacers after the A team | XC 3.G says the next 5; published B teams have the A team's shape, for example the 50+ men's championship table, where a B team's fifth and sixth runners (the club's 11th and 12th) take places | MATCH (published practice) |
| Runners on neither team | same | take no place | every published place, in all 89 tables, belongs to a listed A or B team runner | MATCH (published practice) |
| Complete B team | `XCTeamScoring::score` | ranked with A teams, takes a place, 0 points | LDR 20.1; XC 3.G; published 3rd place B team with "0 Points" | MATCH |
| Short B team | same | counted where a short A team is: one short in the five and four divisions; takes a place, 0 points | not in the rules; 2026 Golden Gate published three: Open men with 4 of 5 (place 7), and 50+ men with 3 of 4 twice (places 8 and 10), each with 0 points | MATCH |
| Tie on score | same | better last scorer | XC 3.E | MATCH |
| Races counted | `GrandPrixRules::get` | championship plus best five | XC 4 | MATCH |
| Divisions and minimum age | same | Open from 16, then decades | LDR 10 | MATCH |
| Carry-over and age-plus | same | yes | LDR 10 | MATCH; without a birth date a runner first seen after the birthday is not carried |

## Published results reproduced

Each of the 89 tables was rescored from the places it prints. RM gives the published order, scores and points in 88. The exception is Tamalpa Open women, where Women's Run Club East Bay's B team is the club's sixth to tenth runners and no displacers are listed, against two displacers first in the other 13 published B teams. RM follows the other 13.

## Not modelled

- Team score sheets: which runners a club enters, drop-downs included (`pausatf_results_xc_team_division` can move a runner). RM forms a B team from any eligible runners left over, so it can form one that PA's scorer did not list. At the 2026 Aggie race, Impala had eight finishers among women 40 to 49, three past a full A team, and no B team was published.
- Membership and PA-club verification: need a membership data source; unverified rows are labelled provisional.
- Separate heats (XC 3.J) cannot be told apart.

## For the committee (rule wording)

- XC 3.C and 3.D do not say whether a B team may be short. Published practice allows it.
- XC 3.G gives the B team the 8th to 12th, 7th to 11th or 6th to 10th runners. Published B teams take scorers plus two displacers: 8th to 14th and 7th to 12th for the five and four divisions.
- XC 3.B refers to sections 5.C and 5.D, which the document does not have. RM follows 3.C and 3.D.

## How to recheck

Reread XC sections 1 to 4 and compare one published race. `tests/DomainGrandPrixCrossCountryTest.php` pins the values.
