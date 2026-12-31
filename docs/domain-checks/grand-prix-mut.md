# MUT Grand Prix check

Checked against the sources below, all read on 2026-12-30.

## Sources

- USATF Pacific MUT Grand Prix Rules, updated January 13, 2026: https://www.pausatf.org/mut-running/m-u-t-ultra-rules/
- PA LDR Guidelines and Rules, updated 2/27/2026: https://www.pausatf.org/wp-content/uploads/2026/03/ldr-guidelines-update.html

## Checks

| Modelled fact | Code | Value in code | Value in source | Verdict |
| --- | --- | --- | --- | --- |
| Individual points, places 1 to 18 | `GrandPrixRules::MUT_POINTS` | 40 down to 1 | MUT rule 3 | MATCH |
| Divisions | `GrandPrixRules::get` | Open 16-29, then decades to 80 | MUT rule 2 | MATCH |
| Races counted | same | best 7, at most 4 above 1.0 and 1 at 2.0; all if 7 or fewer | MUT rule 3 | MATCH |
| Team scorers and ranking | `GrandPrixStandings::team_races` | top 3 by total time or distance | MUT rule 4 | MATCH |
| Team divisions | same | Men, Women, Overall | MUT rule 2 | MATCH for Men and Women; OPEN for Overall, which includes Mixed |
| Mixed team division | not implemented | none | MUT rule 2 names it without a composition | OPEN: composition not stated |
| Factors multiply points | `GrandPrixStandings::compute` | yes | MUT rule 5 | MATCH |
| Duration races ranked by distance | `GrandPrixStandings::entries` | ranked by distance covered | MUT rule 7 | MATCH |
| Duration distance minima | not implemented | factor for every ranked runner | MUT rules 5 and 7: factor needs a minimum distance | OPEN: the rules do not say what a shorter distance earns |
| Race-day age only | `GrandPrixRules::get()` | no carry-over | MUT rule 8 | MATCH |

## Not modelled

- Distance and prize factors (rules 5 and 6): entered by hand as the event multiplier.
- Petition to stay in a younger division (rule 8).
- Minimum race counts for awards (rules 9 and 10) and prize money.
- Membership and PA-club verification: need a membership data source.
- A duration race with a distance missing keeps the printed places, is unverified and scores no team.
- The duration distance minima (rule 7).

## Open questions

- Who makes up a Mixed team?
- What does a runner below a duration minimum earn?
- LDR 12.1 team points differ from MUT rule 4. RM follows MUT rule 4.
- LDR 13.2(g)-(h) rates MUT races differently from MUT rules 5-6. RM takes the factor entered.

## How to recheck

Reread the MUT rules page. `tests/DomainGrandPrixMutTest.php` pins the values.
