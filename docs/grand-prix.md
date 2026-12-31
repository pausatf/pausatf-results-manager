# Grand Prix standings

Results Manager (RM) computes Pacific Association Grand Prix standings for road, cross country (XC) and mountain, ultra and trail (MUT) series under the 2026 PA rules. It does this from the results already in the database, so a standing can be rebuilt at any time and is never edited by hand.

## Status

- **Unofficial output.** The tests use constructed fixtures and a few published 2026 tables, and the [domain checks](domain-checks/) record the comparison with published 2026 results. No whole season has been reconciled from imported results. Treat computed standings as a check on, not a replacement for, the official ones until someone reconciles them.
- **Unverified rows.** A standing is stored with `verified = 0` unless RM can show that every scorer is a current PA member, a PA club member where a club is needed, has a known age, and has an identity confirmed by the PAUSATF Site archive. RM holds no membership or club roster, so until a site supplies that data through the hooks below, every row is unverified. Unverified rows are still ranked.
- **Rules are encoded, not interpreted.** Section [Open questions](#open-questions) lists places where the PA texts are ambiguous or disagree with each other.

## Rule sets

Every new series names a rule set in its `ruleset` column. A series stored earlier with an empty `ruleset` keeps the historical scoring (see [Legacy series](#legacy-series)).

| `ruleset` | Source (copy date) | Sections applied |
| --- | --- | --- |
| `pa_road_2026` | PA LDR Guidelines and Rules, updated 2/27/2026 | 4.1, 7.1, 9.2, 10, 11.1, 12, 13, 18.2, 19, 20 |
| `pa_xc_2026` | PA Cross Country Rules and Guidelines, updated 3/1/26 | 1 to 4 (3.J on drop-downs) |
| `pa_mut_2026` | USATF Pacific MUT Grand Prix Rules, updated January 13, 2026 | 2 to 8 |

| | Road | Cross country | MUT |
| --- | --- | --- | --- |
| Individual points | 150 for 1st down to 1 for 100th (LDR 11.1) | Same table (XC 1) | 40, 31, 24, 19, 16, 14, 12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1 for places 1 to 18 (MUT 3) |
| Divisions | Open (16 to 39), 40, 50, 60, 70, 80 (LDR 10) | Same | Open (16 to 29), 30, 40, 50, 60, 70, 80 (MUT 2) |
| Decade carry-over | Yes | Yes | No. Race-day age only (MUT 8) |
| Age+ standings | Yes | Yes | No |
| Races counted, individuals | All | Best five plus the championship race (XC 4) | Best seven, with at most four above factor 1.0 and at most one at factor 2.0; all races if the series has seven or fewer (MUT 3) |
| Races counted, teams | One fewer than the team-scored road events of the season, both series together (LDR 12.3) | Best five plus the championship race | Same as individuals (MUT 4) |
| Team ranking | Cumulative time of the scorers (LDR 12.2(a)) | Place-sum scoring (XC 3) | Cumulative time of the top three (MUT 4) |
| Team points per race | 10, 9, 8, 7, 6, 5, 4, 3, 2, and 1 from 10th (LDR 12.1) | 15, 13.5, 12, 10.5, 9, 7.5, 6, 4.5, 3, 1.5 for places 1 to 10 (XC 2) | The individual table (MUT 4) |

The 2026 LDR text sets no limit on how many races count toward an individual's road total. LDR 9.2(b) caps the series, at fourteen races plus up to two relays, not the athlete, so the road rule set counts every race. The six-race limit in the 2019 guide does not appear in the 2026 text.

Individual points are multiplied by the event's scoring value (LDR 13.1, MUT 5), and team points by the event's team scoring value.

## Set up a series

RM has no Grand Prix admin screen. With the Grand Prix feature enabled, a season is set up from WP-CLI:

```sh
wp pausatf-results grand-prix create --name="Road Grand Prix, Short" --slug=road-short \
  --year=2027 --ruleset=pa_road_2026 --series-part=short --races=7
wp pausatf-results grand-prix add-event 3 1234 --multiplier=1.0 --distance-m=5000
wp pausatf-results grand-prix calculate 3
```

`create` prints the series ID. `3` and `1234` are placeholders for that ID and an event post ID. `add-event` also takes `--order`, `--team-multiplier`, `--championship`, `--team-only` and `--duration`. Run it once per event. `--races` is the number of races the series schedules; without it RM counts the events linked so far, so "all but one" and the MUT "all races if seven or fewer" change as events are added.

Use the same `--slug` every season. `[pausatf_grand_prix series="road-short"]` and the GraphQL query then show the latest season that has that slug, and `year=` still selects an earlier one.

`--ruleset` is required and takes `pa_road_2026`, `pa_xc_2026` or `pa_mut_2026`. No 2027 rule sets exist, so the 2026 sets are used for 2027 series until PA publishes new ones.

### Series columns

| Column | Meaning |
| --- | --- |
| `name`, `slug`, `season_year` | Identity. `slug` defaults from `name`. `slug` and `season_year` together are unique. |
| `ruleset` | `pa_road_2026`, `pa_xc_2026` or `pa_mut_2026`. Empty only on series stored before it was required. |
| `scheduled_races` | Races the series schedules (`--races`), or empty to count linked events. |
| `series_part` | `short` or `long` for the two road series, otherwise empty. `varchar(10)`. |
| `status` | `active`, `completed` or `archived`. `get_active_series()` returns active series for a year. |
| `place_points`, `min_races`, `max_races`, `drop_worst`, `bonus_points`, `divisions`, `scoring_system` | Used only by the legacy scoring. A rule set ignores them. |

The road Short and Long series are two series rows. The Short series is for events of 10K and shorter and the Long series for 12K up to the marathon, as the PA road racing page describes them. `add_event_to_series()` returns false when the event's `distance_m` does not fit the series part (`GrandPrixRules::road_series_part()`; 10K to 12K fits neither). The check runs only for `pa_road_2026`, when both a part and a distance are present, and not for team-only events.

### Event options

Pass these to `add_event_to_series($series_id, $event_id, $options)`:

| Option | Stored as | Meaning |
| --- | --- | --- |
| `multiplier` | `multiplier` (decimal 3,2; default 1.00) | The event's scoring value: LDR 13.1 for road and XC, the distance factor for MUT (rule 5). |
| `team_multiplier` | `team_multiplier` | The team scoring value when it differs (LDR 13.2(d)). It defaults to `multiplier`. |
| `championship` | `is_championship` | Marks the XC championship race, which always counts (XC 4). |
| `distance_m` | `distance_m` | Race distance in meters. Road team sizes change above 25K (LDR 12.2(a)). |
| `team_only` | `team_only` | Teams score and individuals do not, as for a relay listed as team scoring only. Link a road relay to one of the two series and count it in that series' `--races` only. |
| `duration` | `is_duration` | MUT fixed-time race, ranked by distance covered (rule 7). |
| `order`, `required` | `event_order`, `is_required` | Display order and a flag stored for sites; scoring does not read them. |

## How standings are computed

`GrandPrix::calculate_standings($series_id)` loads the series' published, password-free events and every result row for them, runs `GrandPrixStandings::compute()` and replaces all stored rows for the series. For the road Short and Long series of one season, the team table covers the events of both, the same table is stored under each, and calculating either recalculates both. `compute()` has no database access.

### Who scores

An individual result scores only when it passes all of these. The same finisher test applies to teams and to legacy series.

- The row is a finish: it has a place, time or mark, and its printed time is not DNF, DNS, DNQ, DQ, DSQ or SCR.
- Sex is M or F. A result with no scoring category is left out (see [classification-and-records.md](classification-and-records.md#sex-as-listed)).
- The athlete is not known to be a non-member. `GPEligibility::member()` asks the `pausatf_results_gp_member_status` filter. A false removes the result. A true or an unknown (null) keeps it, and only a true makes the row verified.
- The age is 16 or older (`GrandPrixRules::MIN_AGE`). Younger runners are left out, as LDR 10 and the XC rules allow them to run unattached but not to score.

Residency (LDR 4.1) is not checked.

### Divisions and places

For each race, RM places the eligible athletes within each division and sex, using the printed overall place, or the time when no place is printed. Equal places tie and the next place is skipped. Points come from the rule set's table for that place, times the event multiplier. Because non-members are removed before placing, places are counted among scorers only.

- **Division standings.** An athlete is in the division for their age on race day. A runner in an older division is not counted in a younger one. The decade codes are `OPEN`, `40`, `50`, `60`, `70`, `80` (and `30` for MUT), kept with `gender`.
- **Decade carry-over (road and XC).** An athlete who enters a new decade during the year also scores in the younger division for the rest of that year, and scores in the new one from the birthday (LDR 10). With a birth date from `pausatf_results_gp_birth_date`, RM carries them when the season year minus the birth year equals their age. Without one, RM carries them when the same athlete already raced earlier in the series at the younger age.
- **Age+ standings (road and XC).** Each standing includes everyone at or above that age, labeled `40+`, `50+` and so on, and `OPEN` for everyone 16 and older. The PA texts use these for prize money, with no double dipping (see [Not modeled](#not-modeled)).
- **No age.** The result's listed division is used if it reads as Open or contains a two-digit age, and the row is unverified. RM derives no age from it.

### Race selection

After scoring, the rule set marks which races count toward the total. A race that does not count is kept in the row's `races` data with `counted` false. A total is rounded to two decimals, and ranks within a standing are competition ranks (1, 2, 2, 4) ordered by total points, then name.

### Teams

A team result scores only when the runner's club is not blank or unattached (`unattached`, `unatt`, `ua`, `none`, `n/a` and `-` are ignored), `GPEligibility::check()` does not return false, and the runner has a division. The club key is the lowercase, space-normalized club name.

`GPEligibility::check()` asks `pausatf_results_gp_member_status` and `pausatf_results_gp_is_pa_club`. A false from either removes the runner from team scoring (LDR 7.1, XC 3.B). An unknown counts as eligible and unverified.

- **Road.** A club's scorers are ranked by cumulative official time. Beyond 25K, three scorers are required in every division. At 25K and shorter: five for Open and Men's 40s, four for Men's 50s, three otherwise (LDR 12.2(a)). A team one scorer short in the five and four divisions is scored but ranks after every full team. The club's next runners form a B team (also when short by one in the five and four divisions) that takes a place and scores nothing, which can displace another club's team (LDR 20.1). Team division follows the age, and `pausatf_results_gp_team_division` can move a runner for drop-downs (LDR 18.2, 19).
- **Cross country.** `XCTeamScoring` applies XC section 3. After removing non-scoring runners, a runner's points are their place in the division. Five scorers and two displacers for Open and Men's 40s, and for Women's Open; four scorers and two displacers for Men's 50s; three scorers and two displacers elsewhere. Teams one short in the five-runner divisions and in Men's 50s rank after full teams. Low total wins; a tie goes to the team whose last scorer placed better. The club's next scorers and two displacers form a B team, short where an A team may be. It is ranked with the A teams, takes a team place and scores 0 points (LDR 20.1, XC 3.G). Runners on neither team take no place. XC 3.G words the B window more narrowly; published 2026 results are followed. `pausatf_results_xc_team_division` moves a runner to a younger team division (XC 3.J: only for runners in that team's race, which RM cannot tell from heats).
- **MUT.** Teams are Men, Women and Mixed regardless of age, three runners each, ranked by total time or distance. Mixed has at least one man and one woman, has `gender` `X` and division `MIXED`, and shares no runner with the club's other teams. The club's team sheet comes from `pausatf_results_gp_mut_team`; without one, Men and Women are the fastest three of each sex and Mixed is the fastest mixed three of the rest. An Overall row per club sums its team divisions, with `gender` `X` and division `OVERALL`.

**Duration races (MUT rule 7).** Import the distance as a `distance covered m` column (whole metres) through CSV. When every finisher of the race has one, places and top-three teams follow distance. Otherwise individuals follow the printed places (every runner without a printed place is left out, even one with a distance, so such a race may score nobody), the rows are unverified and no team is scored. The rule 7 distance minima are not applied: every ranked runner gets the event factor.

### Stored rows

Rows go to `{prefix}pausatf_grand_prix_standings`. `entry_type` is `individual` or `team`. `standing_type` is `division`, `age_plus` or `team`. `athlete_key` holds the [identity key](athlete-identity.md) for individuals and `club:<name>` for teams. `results_data` holds the per-race JSON. The old unique key on athlete name is dropped by the GP schema upgrade so that homonyms and the same athlete in a division and an age+ standing can coexist.

## Data a site must supply

RM holds none of this data. Sites supply it with filters, normally from PAUSATF Site or a membership system. At the time of writing RM registers no callbacks, so until a site adds them every row is unverified, no non-member is removed, and decade carry-over relies on the earlier-race rule.

| Filter | Arguments | Return |
| --- | --- | --- |
| `pausatf_results_gp_member_status` | `null`, result row | `true` current PA member, `false` not a member (removes the result), `null` unknown |
| `pausatf_results_gp_is_pa_club` | `null`, club name, result row | `true`, `false` or `null`, for team scoring |
| `pausatf_results_gp_birth_date` | `null`, athlete key, result row | A `Y-m-d` string, used for decade carry-over |
| `pausatf_results_gp_team_division` | division or null, result row | Division code for road team scoring (drop-downs, LDR 18.2 and 19) |
| `pausatf_results_xc_team_division` | division or null, result row | Division code (`OPEN`, `40` to `80`) for XC team scoring |
| `pausatf_results_gp_mut_team` | `null`, result row | `MEN`, `WOMEN` or `MIXED` from the club's MUT team sheet. Once it answers for any of a club's runners at a race, only the runners it places score for that club there |

The result row is the `pausatf_results` row: `athlete_name`, `athlete_id`, `athlete_age`, `club`, `division`, `sex` and the rest. The athlete key is `archive:<page key>`, `rm:<post id>` or `name:<name>`.

## Recomputing

Every RM importer fires `pausatf_results_imported` (event ID, result count) once per event after it stores that event's results: the Import screen, the scheduled sync and batch import, `POST /pausatf/v1/import`, the canonical event import, CSV, Hy-Tek, RunSignUp, Athlinks, the timing systems and UltraSignUp. `GrandPrix` listens for it and recomputes every series containing the event, so standings follow imports without site code. It also listens for `pausatf_result_imported` with the same arguments, which RM never fires, so a site can trigger a recompute for an event itself; or call `calculate_standings()` as in the example above. RM also recomputes when results are deleted and when a series event becomes public or stops being public (draft, private, trash or a password). Recomputing replaces the series' standing rows in one transaction.

## Display

`[pausatf_grand_prix series="slug" year="2026" type="division" division="" gender="" limit="50"]` prints one table per sex and division with rank, athlete, races and points. `type` is `division` (default), `age_plus` or `team`. Rows whose membership or identity is not verified are marked provisional, with a note under the tables. The GraphQL `grandPrix` query returns division standings only, has no `type` argument and returns `verified` on each standing. The mark does not change who scores.

## Legacy series

This table is historical: it predates the 2026 rules, and no new series can use it. A stored series with no `ruleset` is still scored the earlier way: a points table from the series row (the default is the 100-point table in `GrandPrixScoring::PA_ROAD_POINTS_A`, places 1 to 50), the series multiplier per event, `drop_worst`, `max_races` and `min_races`, and the divisions list on the series row (`OPEN`, `M40` and so on). Standings group athletes by identity key, division and sex, and a result with no printed sex and no sex in the division goes to sex `X`. Legacy standings are all `standing_type` `division` and `entry_type` `individual`.

## Not modeled

- Membership and PA-club verification: they need a membership data source. Unverified rows are labelled provisional. Residency (LDR 4.1 and 4.2) and the 90-day rule for changing clubs (LDR 4.4) are not checked, and residency for teams (LDR 12.2(d)) is suspended by the PA Board.
- Drop-downs from team score sheets (LDR 18.2 and 18.3): they need the scorer's sheets as input, so a road team RM scores may differ from one PA's scorer accepted.
- Distance and prize factors: entered by hand as the event multiplier.
- MUT duration minima (rule 7: 42.5 km in 6 hours, 50 km in 12, 100 km in 24) for earning the distance factor.
- The MUT petition to stay in a younger division (rule 8).
- Relay leg results: a relay is entered as team results, and relay members scoring on one team only (LDR 12.2(e)) and one team per athlete per event (LDR 19.3) are not checked.
- Minimum race counts for awards (MUT rules 9 and 10), prize money, entry discounts and the no-double-dipping rule for age+ prizes.
- Series composition limits (LDR 9.2(b)) and the road scoring value cap (LDR 13.2(a)).

## Open questions

These need a decision from the PA scorers or the association. RM follows the reading in the first column.

| Question | What RM does |
| --- | --- |
| MUT 5 and 6 give distance factors of 1.0, 1.5 and 2.0 and a prize enhancement of 0.5 per $1,000 up to 1.5. LDR 13.2(g) and (h) describe a MUT difficulty rating of 1.0 to 8.0 raised by 1.0 per $1,000. | The MUT rules (January 13, 2026). The "at most one at 2.0" limit tests `multiplier >= 2.0`, so ratings above 2.0 would all count against that limit. |
| XC 3.B refers to "sections 5.C and 5.D" for incomplete teams. The 5-page document has no such sections. | Incomplete teams follow 3.C and 3.D. |
| The PA texts say a runner continues in the younger division "if they run in a race that includes that age division". | RM carries the runner on the birth-year test, or the earlier-race test, and does not check whether the race had that division. |
| LDR 12.2(a) team ranking on equal times. | Teams with equal time and equal completeness share a place. |
| Age comes from the printed `athlete_age`, not from the birth date. | A birth date from the filter is used only for carry-over. |
| LDR 12.1 gives 10 to 1 team points for road, XC and MUT; XC 2 and MUT rule 4 give other tables. | XC 2 and MUT rule 4, as in published 2026 practice. |
| LDR 13.2(e) gives championships a 1.5 value; 2026 practice used 1.0. | Published practice; the value is entered per event. |
| LDR 13.2(g) and (h) and MUT rules 5 and 6 rate MUT races differently. | MUT rules 5 and 6. |
| LDR 15.3 lets an athlete collect in two divisions; LDR 14.5 forbids double dipping. | Prize money is not modelled. |
