# Road Grand Prix check

Checked against the sources below, all read on 2026-12-30.

Where the rule documents are silent or conflict, the 2026 standings and results pausatf.org published are the authority (owner's ruling, 2026-12-30). Rule wording problems are listed for the committee below.

## Sources

- PA LDR Guidelines and Rules, updated 2/27/2026: https://www.pausatf.org/wp-content/uploads/2026/03/ldr-guidelines-update.html
- PA road racing page, updated 12/18/2026: https://www.pausatf.org/road-racing/
- 2026 road team and individual standings, 12/27 and 12/14/2026: https://www.pausatf.org/data/2026/RRTeamStand2026.html and https://www.pausatf.org/data/2026/RRMensStand2026.html
- 2026 road team results for the eleven races other than the relay: https://www.pausatf.org/data/2026/RRResults2026.html (pages `RR*2026ag.html`)
- 2027 road schedule, modified 12/22/2026: https://www.pausatf.org/2027-road-racing-grand-prix-schedule/

## Checks

| Modelled fact | Code | Value in code | Value in source | Verdict |
| --- | --- | --- | --- | --- |
| Individual points, places 1 to 100 | `GrandPrixRules::PA_2026_POINTS` | 150 down to 1 | LDR 11.1 table | MATCH |
| Team points | `GrandPrixRules::road_team_points` | 10 down to 2, then 1 from 10th | LDR 12.1 | MATCH |
| Scorers beyond 25K | `GrandPrixRules::road_team_size` | 3 | LDR 12.2(a) | MATCH |
| Scorers, Open and Men's 40 | same | 5; 4-runner teams after | LDR 12.2(a)(i) | MATCH |
| Scorers, Men's 50 | same | 4; 3-runner teams after; men 60 and over are separate divisions of 3 | LDR 12.2(a)(ii) says "50+"; all 38 published 2026 men's 60+ teams in the eleven races have 3 scorers, for example the three-scorer B team at the Oakland Half; outside the marathon, men's 50+ teams have 4 (36) or 3 (12) | MATCH |
| Scorers, other divisions | same | 3, including men 60 and over | LDR 12.2(a)(iii); published 2026 road team results | MATCH |
| Team ranking | `GrandPrixStandings::time_teams` | cumulative time | LDR 12.2(a) | MATCH |
| B team takes a place, scores 0 | same | yes | LDR 20.1 | MATCH |
| B team one runner short | same | ranked after full teams in 5 and 4 divisions, takes a place, 0 points | not in the rules; 2026 8K, 50+ men: Excelsior's B team of 3 is published 6th with 0 points, after the 3-runner team in 5th | MATCH (one published case) |
| Team races counted | `GrandPrixStandings::select` | scheduled or linked events, minus one | LDR 12.3 | MATCH |
| Team table scope | `GrandPrix::road_team_rows` | one table over Short and Long | LDR 12.3; published 2026 team standings | MATCH |
| Individual races counted | `GrandPrixRules::get()` | all | LDR 15.2; published 2026 standings sum all | MATCH |
| Divisions | `GrandPrixRules::get` | Open 16-39, 40, 50, 60, 70, 80 | LDR 10 | MATCH |
| Minimum age | `GrandPrixRules::MIN_AGE` | 16 | LDR 10 | MATCH |
| Decade carry-over | `GrandPrixStandings::divisions` | younger division for rest of year | LDR 10 | MATCH, except: the race including the division is not checked, and without a birth date a runner first seen after the birthday is not carried |
| Age-plus standings | `GrandPrixRules::get()` | yes | LDR 10 | MATCH |
| Short and Long split | `GrandPrixRules::road_series_part` | to 10K; 12K to marathon | PA road racing page | MATCH |
| Team-only race | `GrandPrixStandings::compute` | teams score, individuals do not | 2027 schedule lists one "Team Scoring: Only" | MATCH |

## Published results reproduced

Every team table of the eleven races was rescored from its printed times, and RM gives the published order, places and points in all of them. Imported times are stored in whole seconds, so tenths can change this: in the men's 60+ table of `RRMiD2026ag.html`, printed with tenths, Aggie would tie for 3rd instead of placing 4th.

## Not modelled

- Team score sheets (LDR 18.2, 18.3): drop-downs and which runners a club enters. RM forms a B team from any eligible runners left over.
- Membership and PA-club verification: need a membership data source; unverified rows are labelled provisional.
- Distance and prize factors (LDR 13): entered by hand per event.
- Residency and club-change rules (LDR 4).
- Relay leg results: a relay is entered as team results.
- Prize money and the no-double-dipping rule.

## For the committee (rule wording)

- LDR 12.2(a)(ii) says "Men's 50+: 4 runners". Published teams of men 60 and over have 3.
- LDR 12.2 does not say whether a B team may be one runner short. Published practice allows it.
- LDR 12.1 gives 10 to 1 team points for road, cross country and MUT, but XC section 2 and MUT rule 4 give other tables. Practice follows XC 2 and MUT rule 4.
- LDR 13.2(e) values championships at 1.5; 2026 practice used 1.0.
- LDR 13.2(g)-(h) rates MUT races differently from MUT rules 5-6.
- LDR 15.3 allows collection in two divisions; LDR 14.5 forbids double dipping.

## How to recheck

Reread the LDR sections above and compare one published team standing. `tests/DomainGrandPrixRoadTest.php` pins the values.
