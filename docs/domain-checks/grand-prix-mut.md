# MUT Grand Prix check

Checked against the sources below, all read on 2026-12-30.

Where the rule documents are silent or conflict, the 2026 standings and results pausatf.org published are the authority (owner's ruling, 2026-12-30). Rule wording problems are listed for the committee below.

## Sources

- USATF Pacific MUT Grand Prix Rules, updated January 13, 2026: https://www.pausatf.org/mut-running/m-u-t-ultra-rules/
- PA LDR Guidelines and Rules, updated 2/27/2026: https://www.pausatf.org/wp-content/uploads/2026/03/ldr-guidelines-update.html
- 2026 final MUT team and individual standings, linked from https://www.pausatf.org/mut-running/ultra-grand-prix-standings/: `2026MUTLongTeamsFinal.pdf`, `2026MUTShortTeamsFinal.pdf`, `2026MUTTeamDetailsFinal.pdf`, `2026MUTLongIndividualsFinal.pdf`, `2026MUTShortIndividualsFinal.pdf` under https://www.pausatf.org/wp-content/uploads/2026/11/

## Checks

| Modelled fact | Code | Value in code | Value in source | Verdict |
| --- | --- | --- | --- | --- |
| Individual points, places 1 to 18 | `GrandPrixRules::MUT_POINTS` | 40 down to 1 | MUT rule 3 | MATCH |
| Divisions | `GrandPrixRules::get` | Open 16-29, then decades to 80 | MUT rule 2 | MATCH |
| Races counted | same | best 7, at most 4 above 1.0 and 1 at 2.0; all if 7 or fewer | MUT rule 3 | MATCH |
| Team scorers and ranking | `GrandPrixStandings::team_races` | top 3 by total time or distance | MUT rule 4; all 102 published teams have 3 runners | MATCH |
| Team divisions | same | Men, Women, Mixed, and Overall as the sum of a club's three counted totals | MUT rule 2; the published Total rows equal that sum, race by race and in total, for all 30 club rows of the two series (published teams: 35 Men, 24 Women, 43 Mixed) | MATCH |
| Mixed team composition | `GrandPrixStandings::mut_squads` | 3 runners, at least 1 man and 1 woman, none also on the club's Men or Women team at that race | MUT rule 2 gives none; all 43 published Mixed teams have both sexes (29 with one woman, 14 with two), and no published runner is on two teams at a race | MATCH |
| Who is on which team | `pausatf_results_gp_mut_team`; otherwise a default | the club's sheet; without one, the fastest 3 men, the fastest 3 women, then the fastest mixed 3 of the rest | MUT rule 11: clubs submit their scoring members; published teams do not follow finishing order | NOT IN SOURCE: which runners a club picks when RM has no sheet; the default is a default |
| Factors multiply points | `GrandPrixStandings::compute` | yes | MUT rule 5; 101 of 102 published team scores equal place points times factor | MATCH |
| Duration races ranked by distance | `GrandPrixStandings::entries` | ranked by distance covered | MUT rule 7; 2026 SF Half Day teams are ranked by summed distance, factor 1.5 | MATCH |
| Duration distance minima | not implemented | factor for every ranked runner | MUT rules 5 and 7: the factor needs a minimum distance, with nothing said below it. At the one 2026 timed race (SF Half Day, 12 hours) all published individual and team scores carry 1.5; the files print no unit, and the distances (31.85 and up) clear 50 km if they are miles | NOT IN SOURCE: what a shorter distance earns; giving it the factor is a default until a case is published |
| Race-day age only | `GrandPrixRules::get()` | no carry-over | MUT rule 8 | MATCH |

## Published results reproduced

With each published team as its sheet, RM gives 101 of the 102 published team scores. The exception is Pamakids' women's team in the 8th Long race (`L08`, factor 1.5): it is published as 40, which is 1st place without the factor. RM gives 60, so its season totals for that club would be 20 above the published ones (Women 340 against 320, Total 1001.5 against 981.5).

No published club has a B team. No published row counts more than seven scores, and the three rows with dropped scores match the MUT rule 3 selection.

## Not modelled

- Distance and prize factors (rules 5 and 6): entered by hand as the event multiplier.
- Petition to stay in a younger division (rule 8).
- Minimum race counts for awards (rules 9 and 10) and prize money.
- Membership and PA-club verification: need a membership data source.
- A duration race with a distance missing keeps the printed places, is unverified and scores no team.
- The duration distance minima (rule 7).

## For the committee (rule wording)

- MUT rule 2 names a Mixed team without saying who makes it up.
- MUT rules 5 and 7 do not say what a runner or team below a duration minimum earns, and the standings print no distance unit.
- LDR 12.1 team points differ from MUT rule 4. Practice follows MUT rule 4.
- LDR 13.2(g)-(h) rates MUT races differently from MUT rules 5-6. RM takes the factor entered.
- The 2026 Long team standings give one 1.5-factor win 40 points (women, `L08`); the scorer may wish to check it.

## How to recheck

Reread the MUT rules page and compare the published team standings. `tests/DomainGrandPrixMutTest.php` pins the values.
