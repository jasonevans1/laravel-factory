# factory-report — spec

A deterministic sensor that measures the factory's own loops. It produces two outputs from one collection pass:

1. **Factory inbox** (daily): one pinned issue in `laravel-factory`, body rewritten in place, listing what needs me. Read on review days, **Monday and Thursday**.
2. **Monthly report** (1st of the month): a report card per loop and app, added to the guardrail review issue, plus a JSON snapshot for history.

Factory rules apply: scripts only, no Claude. The report reads; it never changes app repos. It recommends, and I decide.

---

## 1. Inputs

### Which repos
- Repos owned by `$OWNER` with the GitHub topic **`laravel-factory`**.
  - `adopt.sh` sets the topic on adoption (new step).
  - One-time: add the topic to `klaus`, `project-yeschef`, `project-forklore`, `project-bothy`.
- `--repo owner/name` (repeatable) overrides discovery, for local runs.
- **Adoption date** per repo: the date of the first commit whose message contains `laravel-factory` (as in `Adopt laravel-factory`). Ignore PRs and runs from before it. yeschef has pre-factory `security/` PRs from July 2026 by `github-actions[bot]` that must not count.

### Which PRs belong to which loop
Match on the PR's head branch (`head.ref`):

| Loop | Branch prefix |
|---|---|
| mutation | `mutation/` |
| larastan | `larastan/` |
| security | `security/` |
| prod-error | `prod-error/` |
| dependabot | `dependabot/` |

`dependency-fix` works *on* Dependabot PRs. A Dependabot PR with a factory-bot commit on it = a dependency-fix run. Report it as its own row.

Keep the prefixes in one table at the top of the script so a new loop is a one-line change.

### Bot identity
- Factory bot login: `jasonevans1-laravel-factory[bot]` (configurable: `FACTORY_BOT_LOGIN`).
- Dependabot: `dependabot[bot]`.

### Data (GitHub REST via `gh api`, paginated)
- `GET /search/repositories?q=user:$OWNER+topic:laravel-factory`
- `GET /repos/{r}/pulls?state=all&per_page=100`
- `GET /repos/{r}/pulls/{n}/commits`: commit authors (this is what makes "unchanged" measurable through squash merges)
- `GET /repos/{r}/commits/{sha}/check-runs` or `.../status` for a PR's head: is CI red?
- `GET /repos/{r}/issues?labels=needs-guardrail&state=all` and deferral issues (use the label the loops already apply)
- `GET /repos/{r}/actions/runs?created=>=DATE`: loop workflow runs and conclusions
- `GET /repos/{r}`: `pushed_at`, for the 60-day inactivity warning
- Contents of `phpstan-baseline.php` at month-end commits (monthly only): `git` on a shallow fetch, or `GET /repos/{r}/contents/phpstan-baseline.php?ref=SHA`

---

## 2. Definitions

| Term | Definition |
|---|---|
| **Merged unchanged** | Merged, and every *non-merge* commit on the PR is by the factory bot (or Dependabot, for Dependabot PRs). Commits with 2+ parents (update-branch, "Merge branch 'main'") are ignored: they bring in main, not edits. |
| **Merged with edits** | Merged, with at least one non-merge commit by a human. List the human commit subjects; they show what the loop got wrong. |
| **Closed** | Closed without merging. |
| **Trust** | Of the loop's last 5 merged PRs (per app), how many merged unchanged. `5/5` = trusted, matching the README's "once trusted" rule. Fewer than 5 merged → show `n<5`. |
| **Deferred** | Deferral issues opened by the loop (targets it gave up on). |
| **Time to merge** | Median hours from PR opened to merged. |
| **Run health** | Loop workflow runs: success / skipped-or-noop / failure. Failures here are plumbing, not loop results. |

---

## 3. Output A: factory inbox (daily)

### Where
- One open issue in `laravel-factory` with label **`factory-inbox`**, pinned. Create it if missing; otherwise **edit the body** (`PATCH /issues/{n}`). Never comment, so there are no daily notifications.
- Title: `Factory inbox`.

### Header
```
Updated 2026-12-31 06:00 CT · Next review: Thursday
Since last review (Mon 12-28): 5 merged · 3 opened · 1 failed run
Review now: 2 · Decide: 3 · Plumbing: 1 · Promote: 1
```
"Last review" = the most recent Monday or Thursday before today. Review days are configurable: `FACTORY_REVIEW_DAYS=Mon,Thu`.

### Sections (in this order; skip empty sections, but always show the header)
Each item is one line with a link, the repo, and its age. The list is a **view of state**: an item disappears on the next run once its condition clears. There are no checkboxes to maintain.

**1. Review now**
- Open loop PRs, oldest first, with age in days. Flag **≥ 5 days** with ⚠: the loop's 7-day staleness alarm fails the job at 7.
- Open loop PRs whose head CI is red (put these last; don't spend review time on them first).

**2. Decide**
- Open items labelled `needs-guardrail` (build a guardrail or deliberately skip it; remove the label).
- Open deferral issues (the loop skips that target until the issue is closed).
- Loop PRs closed without merging in the last 7 days.

**3. Fix the plumbing**
- Failed loop workflow runs since last review (setup and infrastructure errors).
- Dependabot PRs open with red CI that dependency-fix hasn't fixed.
- Repos with `pushed_at` **≥ 50 days** ago: GitHub disables scheduled workflows after 60 days without activity.

**4. Consider promoting**
- Loops at `5/5` trust that don't auto-merge yet → "qualifies for auto-merge". I decide.

---

## 4. Output B: monthly report (1st of the month)

### Where
- Appended as a section to the body of the `Guardrail review YYYY-MM` issue that `guardrail-review.yml` creates (same run, after the issue is created). If there are no guardrail items, still create the issue so the report has a home.
- Snapshot: `reports/YYYY-MM.json`, committed to the factory repo. **Check branch protection first.** If pushes to `main` are protected, commit to a `reports` branch instead (still public). Decide and record which in the README.

### Content
Per app, a table by loop for the previous calendar month:

```
| Loop     | Opened | Merged unchanged | With edits | Closed | Deferred | Trust |
|----------|-------:|-----------------:|-----------:|-------:|---------:|-------|
```
Then:
- **Totals since adoption**, per app and overall (the track-record line).
- **Larastan baseline**: entry count in `phpstan-baseline.php` at each month end, last 6 months, per app.
- **Guardrails**: `needs-guardrail` opened vs. closed this month.
- **Median time to merge**, per loop.
- **Run health**: success / noop / failure counts, per loop.

### JSON snapshot
Everything in the tables, plus the raw per-PR records (repo, number, loop, opened, merged/closed, unchanged bool, human commit subjects). Future trend lines read only from these snapshots, so the format must be stable: add a `"schema": 1` field.

---

## 5. Structure

- **`scripts/factory-report.php`** with subcommands:
  - `collect [--since DATE] [--repo R]... > data.json`: all API calls happen here, and only here.
  - `render --inbox [--today DATE] < data.json`
  - `render --monthly --month YYYY-MM < data.json`
  - Splitting collect from render keeps rendering pure and easy to test.
- API access goes through one function that shells out to `gh api --paginate`. If `FACTORY_REPORT_FIXTURES=dir` is set, it reads `dir/<sanitized-endpoint>.json` instead. That's how `collect` is tested.
- **Self-tests** in `tests/run.sh` (same `check` helper), with fixtures in `tests/fixtures/factory-report/`:
  - unchanged vs. edits: squash-merged PR with a human commit → edits; PR with only a "Merge branch 'main'" human commit → unchanged
  - pre-adoption PRs excluded
  - trust: `5/5`, `4/5`, `n<5`
  - staleness flag at 5 days, not 4
  - inactivity warning at 50 days
  - "last review" date for each weekday with Mon,Thu
  - empty sections hidden; header always shown
- Lint with the existing tooling (`actionlint`, `shellcheck` for any shell, Pint for PHP if the repo uses it).

---

## 6. Workflows

- **`factory-report.yml`** (reusable, `workflow_call` + `workflow_dispatch`), input `mode: inbox|monthly`.
- **Daily inbox:** schedule `0 12 * * *` (06:00 CT standard time). Before committing, check the loop schedules in the adopt templates and move this later if any loop finishes after 12:00 UTC.
- **Monthly:** called from `guardrail-review.yml` after it creates the issue.
- **Permissions:** `issues: write` (inbox and the review issue), `contents: write` only in the monthly job (snapshot). Reading public app repos needs no extra access. `github.token` is enough while the repos are public (the existing guardrail-review note applies: a private app would need the factory App token).

---

## 7. Build order (tracer bullet; stop for review between steps)

1. **`collect` + inbox render, local only.** Run against the four real apps with my `gh` login. Show me the inbox markdown in the terminal.
2. **Check against known numbers** (from git history on 2026-12-24; the API should match or explain any difference):
   - project-forklore: mutation 7/7, larastan 5/5, security 3/3 merged unchanged (merge-commit PRs)
   - klaus: mutation 5/6 unchanged (#56 has a human strict-types commit), security 1/1
   - project-yeschef: 16 larastan, 5 mutation, 3 factory security PRs merged (squash merges; unchanged status only visible through the API)
   - project-bothy: no loop PRs yet (adopted 2026-12-22)
3. **Self-tests** for everything in §5.
4. **Daily workflow**, then one manual `workflow_dispatch` run. Pin the inbox issue by hand once.
5. **Monthly render + JSON + guardrail-review wiring.** Manual run before 2027-02-01.
6. **README:** a "Measurement" section (what's measured, the definitions above, where to find the inbox and reports) and the `adopt.sh` topic step.

## Out of scope for v1
- Mutation score trend (needs the mutation loop to write its score somewhere machine-readable)
- Claude minutes per merged PR
- Acting on anything: no auto-merge switching, no label changes, no closing issues
