<?php
// Usage: factory-report.php collect [--since YYYY-MM-DD | --month YYYY-MM] [--repo owner/name]... > data.json
//        factory-report.php render --inbox [--today YYYY-MM-DD] < data.json
//        factory-report.php render --monthly|--json --month YYYY-MM < data.json
// Measures the factory's own loops. collect makes every API call (read-only);
// render is pure: data.json in, Markdown (or the JSON snapshot) out.
//   --since  how far back to fetch workflow runs (default: 8 days). PRs always
//            go back to adoption, because trust needs them.
//   --month  collect what the monthly report needs: that month's runs, label
//            events, and the Larastan baseline at the last 6 month ends.
//   --repo   overrides discovery ($OWNER's repos with the laravel-factory topic).
// Env: OWNER, FACTORY_BOT_LOGIN, FACTORY_REVIEW_DAYS (default Mon,Thu),
//      FACTORY_REPORT_FIXTURES=dir reads dir/<sanitized-endpoint>.json, not GitHub.
// Any API error exits 1 with nothing on stdout: never a partial report.

// One line per loop. automerge: the loop can enable auto-merge itself once trusted.
const LOOPS = [
    'mutation' => ['prefix' => 'mutation/', 'workflow' => 'factory-mutation-loop.yml', 'deferred' => 'mutation-loop-deferred', 'automerge' => false],
    'larastan' => ['prefix' => 'larastan/', 'workflow' => 'factory-larastan-loop.yml', 'deferred' => 'larastan-loop-deferred', 'automerge' => true],
    'security' => ['prefix' => 'security/', 'workflow' => 'factory-security-loop.yml', 'deferred' => 'security-loop-deferred', 'automerge' => true],
    'prod-error' => ['prefix' => 'prod-error/', 'workflow' => 'factory-prod-error-loop.yml', 'deferred' => 'prod-error-deferred', 'automerge' => false],
    'dependabot' => ['prefix' => 'dependabot/', 'workflow' => 'factory-dependency-fix.yml', 'deferred' => null, 'automerge' => false],
];
const DEPENDABOT = 'dependabot[bot]';
const FAILED = ['failure', 'timed_out', 'startup_failure'];
const TRUST = 5;          // same as open-pr's trust-threshold
const WARN_DAYS = 5;      // flag an open loop PR
const STALE_DAYS = 7;     // same as loop-gate's max-age-days
const INACTIVE_DAYS = 50; // GitHub disables schedules at 60
const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
const BASELINE_MONTHS = 6;
const PARALLEL = 6;

date_default_timezone_set('America/Chicago');
define('BOT', getenv('FACTORY_BOT_LOGIN') ?: 'jasonevans1-laravel-factory[bot]');

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, "factory-report: $message\n");
    exit($code);
}

function usage(): never
{
    fail('usage: collect [--since DATE | --month YYYY-MM] [--repo owner/name]... | render --inbox [--today DATE] | render --monthly|--json --month YYYY-MM', 2);
}

function dateArg(?string $value): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);

    return $date && $date->format('Y-m-d') === $value ? $value : fail("not a YYYY-MM-DD date: $value", 2);
}

function monthArg(?string $value): string
{
    return substr(dateArg("$value-01"), 0, 7);
}

/** The month $n months before $month. */
function monthsBefore(string $month, int $n): string
{
    return date('Y-m', strtotime("$month-01 -$n month"));
}

// --- collect -----------------------------------------------------------------

/**
 * The only way to the API: GETs every endpoint, a few at a time, all pages.
 *
 * @param  array<array-key, string>  $endpoints
 * @return array<array-key, array> decoded bodies under the same keys; lists are merged across pages
 */
function api(array $endpoints): array
{
    $results = [];
    foreach (array_chunk($endpoints, PARALLEL, true) as $chunk) {
        $running = [];
        foreach ($chunk as $key => $endpoint) {
            if ($dir = getenv('FACTORY_REPORT_FIXTURES')) {
                $file = $dir.'/'.preg_replace('/[^A-Za-z0-9.-]+/', '_', $endpoint).'.json';
                is_file($file) || fail("no fixture: $file");
                $results[$key] = merge([json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)]);
                continue;
            }
            // Files, not pipes: a full pipe would block the process.
            [$out, $err] = [tmpfile(), tmpfile()];
            $process = proc_open(['gh', 'api', '--paginate', '--slurp', $endpoint], [1 => $out, 2 => $err], $pipes)
                ?: fail('cannot run gh');
            $running[$key] = [$process, $out, $err, $endpoint];
        }
        foreach ($running as $key => [$process, $out, $err, $endpoint]) {
            $code = proc_close($process);
            rewind($out);
            rewind($err);
            $code === 0 || fail("GET $endpoint: ".trim(stream_get_contents($err)));
            $results[$key] = merge(json_decode(stream_get_contents($out), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    return $results;
}

/** Joins pages: plain lists, or the list inside a {total_count, <items>} wrapper. */
function merge(array $pages): array
{
    if (isset($pages[0]['total_count'])) {
        $items = array_merge(...array_map(fn ($p) => $p['workflow_runs'] ?? $p['check_runs'] ?? $p['items'], $pages));
        // Filtered run listings and searches stop at 1000 results.
        count($items) >= min($pages[0]['total_count'], 1001) || fail('GitHub truncated a listing; use a later --since');

        return $items;
    }

    return array_is_list($pages[0]) ? array_merge(...$pages) : $pages[0];
}

function loopOf(array $pr): ?string
{
    foreach (LOOPS as $loop => $def) {
        if (str_starts_with($pr['head']['ref'], $def['prefix'])) {
            // People use these prefixes too: the author has to match.
            return $pr['user']['login'] === ($loop === 'dependabot' ? DEPENDABOT : BOT) ? $loop : null;
        }
    }

    return null;
}

function collect(array $repos, string $since, ?string $month): array
{
    if (! $repos) {
        $owner = getenv('OWNER') ?: fail('set OWNER or pass --repo', 2);
        $repos = array_column(api(["search/repositories?q=user:$owner+topic:laravel-factory&per_page=100"])[0], 'full_name');
        $repos || fail("no repos owned by $owner have the laravel-factory topic");
    }

    return [
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'since' => $since,
        'month' => $month,
        'repos' => array_map(fn ($repo) => collectRepo($repo, $since, $month), $repos),
    ];
}

function collectRepo(string $repo, string $since, ?string $month): array
{
    $got = api([
        'repo' => "repos/$repo",
        'commits' => "repos/$repo/commits?per_page=100",
        'pulls' => "repos/$repo/pulls?state=all&per_page=100",
        'issues' => "repos/$repo/issues?state=all&per_page=100",
        'runs' => "repos/$repo/actions/runs?created=%3E%3D$since&per_page=100",
        ...($month ? ['events' => "repos/$repo/issues/events?per_page=100"] : []),
    ]);

    $adoption = array_filter($got['commits'], fn ($c) => str_contains($c['commit']['message'], 'laravel-factory'));
    $adoption || fail("$repo: no commit mentions laravel-factory, so it has no adoption date");
    $adopted = min(array_map(fn ($c) => $c['commit']['committer']['date'], $adoption));

    $prs = $extra = [];
    foreach ($got['pulls'] as $pr) {
        $loop = loopOf($pr);
        if ($loop === null || $pr['created_at'] < $adopted) {
            continue;
        }
        $n = $pr['number'];
        $prs[$n] = [
            'number' => $n,
            'loop' => $loop,
            'title' => $pr['title'],
            'url' => $pr['html_url'],
            'labels' => array_column($pr['labels'], 'name'),
            'created_at' => $pr['created_at'],
            'closed_at' => $pr['closed_at'],
            'merged_at' => $pr['merged_at'],
        ];
        $extra["commits $n"] = "repos/$repo/pulls/$n/commits?per_page=100";
        if ($pr['state'] === 'open') {
            $extra["checks $n"] = "repos/$repo/commits/{$pr['head']['sha']}/check-runs?per_page=100";
        }
    }
    $extra = api($extra);
    foreach ($prs as $n => &$pr) {
        $pr['commits'] = array_map(fn ($c) => [
            'author' => $c['author']['login'] ?? $c['commit']['author']['name'],
            'date' => $c['commit']['committer']['date'],
            'merge' => count($c['parents']) > 1,
            'subject' => strtok($c['commit']['message'], "\n"),
        ], $extra["commits $n"]);
        $pr['ci_red'] = (bool) array_intersect(array_column($extra["checks $n"] ?? [], 'conclusion'), FAILED);
    }
    unset($pr);

    $deferrals = array_filter(array_column(LOOPS, 'deferred'));
    $issues = [];
    // dependency-fix labels PRs needs-guardrail. Take PRs from the pulls listing: without
    // pull-requests permission, GitHub silently drops them from the issues listing.
    $onlyIssues = array_filter($got['issues'], fn ($i) => ! isset($i['pull_request']));
    foreach ([...$got['pulls'], ...$onlyIssues] as $issue) {
        $labels = array_column($issue['labels'], 'name');
        if (array_intersect($labels, ['needs-guardrail', ...$deferrals])) {
            $issues[] = [
                'number' => $issue['number'],
                'title' => $issue['title'],
                'url' => $issue['html_url'],
                'labels' => $labels,
                'created_at' => $issue['created_at'],
                'closed_at' => $issue['closed_at'],
            ];
        }
    }

    $workflows = array_combine(array_column(LOOPS, 'workflow'), array_keys(LOOPS));
    $runs = [];
    foreach ($got['runs'] as $run) {
        $loop = $workflows[basename($run['path'])] ?? null;
        if ($loop !== null && $run['created_at'] >= $adopted) {
            $runs[] = [
                'loop' => $loop,
                'name' => $run['name'],
                'url' => $run['html_url'],
                'conclusion' => $run['conclusion'],
                'created_at' => $run['created_at'],
                'updated_at' => $run['updated_at'],
            ];
        }
    }

    return [
        'repo' => $repo,
        'adopted_at' => $adopted,
        'pushed_at' => $got['repo']['pushed_at'],
        'prs' => array_values($prs),
        'issues' => $issues,
        'runs' => $runs,
        ...($month ? [
            'baseline' => baselines($repo, $got['commits'], $adopted, $month),
            'guardrail_events' => array_values(array_map(
                fn ($e) => ['event' => $e['event'], 'number' => $e['issue']['number'], 'created_at' => $e['created_at']],
                array_filter($got['events'], fn ($e) => ($e['label']['name'] ?? '') === 'needs-guardrail'),
            )),
        ] : []),
    ];
}

/** Entries in phpstan-baseline.php at each month end since adoption (null before it). */
function baselines(string $repo, array $commits, string $adopted, string $month): array
{
    $bySha = array_column($commits, null, 'sha');
    $trees = [];
    $counts = [];
    for ($i = BASELINE_MONTHS - 1; $i >= 0; $i--) {
        $m = monthsBefore($month, $i);
        $counts[$m] = null;
        // First parents only: what the default branch held, not when side branches were written.
        $commit = $commits[0];
        while ($commit && substr(day($commit['commit']['committer']['date']), 0, 7) > $m) {
            $commit = $bySha[$commit['parents'][0]['sha'] ?? ''] ?? null;
        }
        if ($commit && $commit['commit']['committer']['date'] >= $adopted) {
            $trees[$m] = "repos/$repo/git/trees/{$commit['sha']}";
        }
    }
    $blobs = [];
    foreach (api($trees) as $m => $tree) {
        $sha = array_column($tree['tree'], 'sha', 'path')['phpstan-baseline.php'] ?? null;
        $counts[$m] = 0; // no file: at the set point
        if ($sha) {
            $blobs[$m] = "repos/$repo/git/blobs/$sha";
        }
    }
    foreach (api($blobs) as $m => $blob) { // counted as text: never run PHP from another repo
        $counts[$m] = substr_count(base64_decode($blob['content']), '$ignoreErrors[] =');
    }

    return $counts;
}

// --- definitions -------------------------------------------------------------

/** Commits by people. Merge commits bring in main; they aren't edits. */
function humanCommits(array $pr, bool $ignoreMerges = true): array
{
    $bots = $pr['loop'] === 'dependabot' ? [DEPENDABOT, BOT] : [BOT];

    return array_filter($pr['commits'], fn ($c) => ! in_array($c['author'], $bots, true) && ! ($ignoreMerges && $c['merge']));
}

function unchanged(array $pr, bool $ignoreMerges = true): bool
{
    return ! humanCommits($pr, $ignoreMerges);
}

/** The report row: a Dependabot PR with a factory commit is a dependency-fix, and only that. */
function row(array $pr): string
{
    return $pr['loop'] === 'dependabot' && in_array(BOT, array_column($pr['commits'], 'author'), true) ? 'dependency-fix' : $pr['loop'];
}

/** The last merged PRs of one loop in one repo, newest first. */
function lastMerged(array $repo, string $loop, string $by): array
{
    $merged = array_filter($repo['prs'], fn ($pr) => row($pr) === $loop && $pr['merged_at']);
    usort($merged, fn ($a, $b) => $b[$by] <=> $a[$by]);

    return array_slice($merged, 0, TRUST);
}

/** '5/5', '4/5', or 'n<5' when too few PRs have merged. */
function trust(array $repo, string $loop): string
{
    $last = lastMerged($repo, $loop, 'merged_at');

    return count($last) < TRUST ? 'n<'.TRUST : count(array_filter($last, unchanged(...))).'/'.TRUST;
}

/** A failed run another section already accounts for: a stalled PR, or a target it deferred. */
function explained(array $run, array $repo): bool
{
    if ($run['loop'] === 'dependabot') {
        return false; // dependency-fix has no staleness gate and opens no deferral issues
    }
    foreach ($repo['prs'] as $pr) {
        if ($pr['loop'] === $run['loop']
            && strtotime($run['updated_at']) - strtotime($pr['created_at']) >= STALE_DAYS * 86400
            && ($pr['closed_at'] === null || $pr['closed_at'] > $run['created_at'])) {
            return true;
        }
    }
    foreach ($repo['issues'] as $issue) {
        if (in_array(LOOPS[$run['loop']]['deferred'], $issue['labels'], true)
            && $issue['created_at'] >= $run['created_at'] && $issue['created_at'] <= $run['updated_at']) {
            return true;
        }
    }

    return false;
}

// --- render ------------------------------------------------------------------

function day(string $timestamp): string
{
    return date('Y-m-d', strtotime($timestamp));
}

/** Calendar days, Central time. */
function age(string $timestamp, string $today): int
{
    return (int) (new DateTimeImmutable(day($timestamp)))->diff(new DateTimeImmutable($today))->format('%r%a');
}

/** The nearest review day, walking from $today by $step days; today counts only going forward. */
function reviewDay(string $today, int $step): DateTimeImmutable
{
    $days = array_map(trim(...), explode(',', getenv('FACTORY_REVIEW_DAYS') ?: 'Mon,Thu'));
    array_diff($days, ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'])
        && fail('FACTORY_REVIEW_DAYS must look like Mon,Thu', 2);
    $date = new DateTimeImmutable($today);
    if ($step < 0) {
        $date = $date->modify("$step day");
    }
    while (! in_array($date->format('D'), $days, true)) {
        $date = $date->modify("$step day");
    }

    return $date;
}

function item(string $repo, array $it, string $note): string
{
    // A code span keeps titles inert: no @mentions, links or formatting.
    $title = str_replace('`', "'", $it['title']);

    return '- ['.basename($repo)." #{$it['number']}]({$it['url']}) `$title` · $note";
}

function renderInbox(array $data, string $today): string
{
    $last = reviewDay($today, -1);
    $lastDay = $last->format('Y-m-d');
    $data['since'] <= $lastDay || fail("runs start at {$data['since']}, after the last review ($lastDay): collect with an earlier --since");

    $merged = $opened = $failed = 0;
    $green = $red = $decide = $plumbing = $promote = [];
    foreach ($data['repos'] as $repo) {
        $name = $repo['repo'];
        $short = basename($name);
        foreach ($repo['prs'] as $pr) {
            $open = $pr['closed_at'] === null;
            $days = age($pr['created_at'], $today);
            if ($pr['loop'] === 'dependabot') { // merges itself when green
                if ($open && $pr['ci_red']) {
                    $tried = in_array('dependency-fix-attempted', $pr['labels'], true) || row($pr) === 'dependency-fix';
                    $plumbing[] = item($name, $pr, "{$days}d · CI red, dependency-fix ".($tried ? 'tried' : 'has not tried yet'));
                }
                continue;
            }
            $opened += day($pr['created_at']) >= $lastDay ? 1 : 0;
            $merged += $pr['merged_at'] && day($pr['merged_at']) >= $lastDay ? 1 : 0;
            if ($open) {
                $line = [$pr['created_at'], item($name, $pr, "{$days}d".($days >= WARN_DAYS ? ' ⚠' : '').($pr['ci_red'] ? ' · CI red' : ''))];
                $pr['ci_red'] ? $red[] = $line : $green[] = $line;
            } elseif (! $pr['merged_at'] && ($ago = age($pr['closed_at'], $today)) <= 7) {
                $decide[$pr['url']] = [2, $pr['closed_at'], item($name, $pr, "closed without merging {$ago}d ago")];
            }
        }
        foreach ($repo['issues'] as $issue) {
            // needs-guardrail is a backlog until the label is removed, even on closed items.
            $guardrail = in_array('needs-guardrail', $issue['labels'], true);
            $open = $issue['closed_at'] === null;
            if ($open || $guardrail) {
                $deferred = (bool) array_intersect($issue['labels'], array_filter(array_column(LOOPS, 'deferred')));
                $why = implode(', ', array_filter([$guardrail ? 'needs guardrail' : '', $deferred ? 'deferred' : '', $open ? '' : 'closed']));
                $decide[$issue['url']] = [$guardrail ? 0 : 1, $issue['created_at'], item($name, $issue, age($issue['created_at'], $today)."d · $why")];
            }
        }
        foreach ($repo['runs'] as $run) {
            if (in_array($run['conclusion'], FAILED, true) && day($run['created_at']) >= $lastDay && ! explained($run, $repo)) {
                $failed++;
                $plumbing[] = "- [$short {$run['name']}]({$run['url']}) run failed · ".age($run['created_at'], $today).'d';
            }
        }
        if (($idle = age($repo['pushed_at'], $today)) >= INACTIVE_DAYS) {
            $plumbing[] = "- [$short](https://github.com/$name) no pushes for {$idle}d · GitHub disables schedules at 60";
        }
        foreach (LOOPS as $loop => $def) {
            // Trusted loops enable auto-merge themselves, but open-pr counts merge
            // commits as edits: list the loops that alone holds back.
            $blockers = array_filter(lastMerged($repo, $loop, 'number'), fn ($pr) => ! unchanged($pr, false));
            if ($def['automerge'] && trust($repo, $loop) === TRUST.'/'.TRUST && $blockers) {
                $links = implode(', ', array_map(fn ($pr) => "[#{$pr['number']}]({$pr['url']})", $blockers));
                $promote[] = "- $short $loop: 5/5 merged unchanged, qualifies for auto-merge · held back by a merge commit on $links";
            }
        }
    }
    sort($green);
    sort($red);
    sort($decide);
    $sections = [
        'Review now' => array_column([...$green, ...$red], 1),
        'Decide' => array_column($decide, 2),
        'Fix the plumbing' => $plumbing,
        'Consider promoting' => $promote,
    ];
    [$review, $decisions, $fixes, $promotions] = array_map(count(...), array_values($sections));

    $out = 'Updated '.date('Y-m-d H:i', strtotime($data['generated_at'])).' CT · Next review: '.reviewDay($today, 1)->format('l')."\n"
        .'Since last review ('.$last->format('D m-d')."): $merged merged · $opened opened · $failed failed run".($failed === 1 ? '' : 's')."\n"
        ."Review now: $review · Decide: $decisions · Plumbing: $fixes · Promote: $promotions\n";
    foreach ($sections as $title => $lines) {
        if ($lines) {
            $out .= "\n### $title\n\n".implode("\n", $lines)."\n";
        }
    }

    return $out;
}

/** The repo as it stood when $month ended: later PRs dropped, later merges undone. */
function asOf(array $repo, string $month): array
{
    $after = fn (?string $t) => $t !== null && inMonth($t) > $month;
    foreach (['prs', 'issues'] as $kind) {
        $repo[$kind] = array_values(array_filter($repo[$kind], fn ($it) => ! $after($it['created_at'])));
        foreach ($repo[$kind] as &$it) {
            if ($after($it['closed_at'])) {
                $it['closed_at'] = null;
                if ($kind === 'prs') {
                    $it['merged_at'] = null;
                }
            }
        }
        unset($it);
    }

    return $repo;
}

function inMonth(string $timestamp): string
{
    return substr(day($timestamp), 0, 7);
}

function median(array $values): ?float
{
    sort($values);
    $n = count($values);

    return $n ? round(($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2, 1) : null;
}

/** PR and deferral counts. $in decides which timestamps count. */
function tally(array $prs, array $deferrals, callable $in): array
{
    $merged = array_filter($prs, fn ($pr) => $pr['merged_at'] && $in($pr['merged_at']));

    return [
        'opened' => count(array_filter($prs, fn ($pr) => $in($pr['created_at']))),
        'unchanged' => $unchanged = count(array_filter($merged, unchanged(...))),
        'edits' => count($merged) - $unchanged,
        'closed' => count(array_filter($prs, fn ($pr) => ! $pr['merged_at'] && $pr['closed_at'] && $in($pr['closed_at']))),
        'deferred' => count(array_filter($deferrals, fn ($issue) => $in($issue['created_at']))),
    ];
}

/** success: the run produced a PR, commit, deferral or guardrail label. noop: it had nothing to do. */
function runHealth(array $run, array $repo): ?string
{
    if ($run['conclusion'] === null) {
        return null; // still running
    }
    if (in_array($run['conclusion'], FAILED, true)) {
        return explained($run, $repo) ? 'stalled' : 'failure';
    }
    $fix = $run['loop'] === 'dependabot';
    $made = [];
    foreach ($repo['prs'] as $pr) {
        if ($pr['loop'] === $run['loop']) {
            $made = [...$made, ...($fix ? array_column(array_filter($pr['commits'], fn ($c) => $c['author'] === BOT), 'date') : [$pr['created_at']])];
        }
    }
    $made = [...$made, ...($fix
        ? array_column($repo['guardrail_events'], 'created_at')
        : array_column(array_filter($repo['issues'], fn ($i) => in_array(LOOPS[$run['loop']]['deferred'], $i['labels'], true)), 'created_at'))];

    return array_filter($made, fn ($t) => $t >= $run['created_at'] && $t <= $run['updated_at']) ? 'success' : 'noop';
}

/** The month's numbers: the JSON snapshot, and all the Markdown is made from. Keep the shape stable or bump schema. */
function monthly(array $data, string $month): array
{
    ($data['month'] ?? null) === $month || fail("collect with --month $month first");
    $in = fn (string $t) => inMonth($t) === $month;
    $rows = [...array_keys(LOOPS), 'dependency-fix'];
    $health = ['success' => 0, 'noop' => 0, 'stalled' => 0, 'failure' => 0];
    $out = ['schema' => 1, 'month' => $month, 'generated_at' => $data['generated_at'], 'apps' => [], 'loops' => [], 'guardrails' => ['labelled' => 0, 'decided' => 0], 'prs' => []];
    $hours = [];
    foreach ($data['repos'] as $raw) {
        if (inMonth($raw['adopted_at']) > $month) {
            continue;
        }
        $repo = asOf($raw, $month);
        $app = ['adopted' => day($repo['adopted_at']), 'loops' => []];
        foreach ($rows as $row) {
            $prs = array_filter($repo['prs'], fn ($pr) => row($pr) === $row);
            $label = LOOPS[$row]['deferred'] ?? null;
            $deferrals = array_filter($repo['issues'], fn ($i) => $label && in_array($label, $i['labels'], true));
            $counts = tally($prs, $deferrals, $in);
            if (array_filter($counts)) {
                $app['loops'][$row] = $counts + ['trust' => trust($repo, $row)];
            }
            foreach ($prs as $pr) {
                if ($pr['merged_at'] && $in($pr['merged_at'])) {
                    $hours[$row][] = (strtotime($pr['merged_at']) - strtotime($pr['created_at'])) / 3600;
                }
                if ($in($pr['created_at']) || ($pr['closed_at'] && $in($pr['closed_at']))) {
                    $out['prs'][] = [
                        'repo' => $repo['repo'],
                        'number' => $pr['number'],
                        'loop' => $row,
                        'opened' => $pr['created_at'],
                        'merged' => $pr['merged_at'],
                        'closed' => $pr['closed_at'],
                        'unchanged' => unchanged($pr),
                        'human_commits' => array_values(array_column(humanCommits($pr), 'subject')),
                    ];
                }
            }
        }
        $deferrals = array_filter($repo['issues'], fn ($i) => array_intersect($i['labels'], array_filter(array_column(LOOPS, 'deferred'))));
        $app['since_adoption'] = tally(array_filter($repo['prs'], fn ($pr) => $pr['loop'] !== 'dependabot'), $deferrals, fn () => true);
        $app['baseline'] = $repo['baseline'];
        foreach ($raw['runs'] as $run) {
            // The raw repo: what a run did is judged by its own time window.
            if ($in($run['created_at']) && ($result = runHealth($run, $raw))) {
                $row = $run['loop'] === 'dependabot' ? 'dependency-fix' : $run['loop'];
                $out['loops'][$row]['runs'] ??= $health;
                $out['loops'][$row]['runs'][$result]++;
            }
        }
        foreach ($repo['guardrail_events'] as $event) {
            if ($in($event['created_at'])) {
                $out['guardrails'][$event['event'] === 'labeled' ? 'labelled' : 'decided']++;
            }
        }
        $out['apps'][$repo['repo']] = $app;
    }
    $loops = [];
    foreach ($rows as $row) {
        if (isset($hours[$row]) || isset($out['loops'][$row])) {
            $loops[$row] = ['median_hours_to_merge' => median($hours[$row] ?? []), 'runs' => $out['loops'][$row]['runs'] ?? $health];
        }
    }
    $out['loops'] = $loops;
    $out['since_adoption'] = [];
    foreach (array_column($out['apps'], 'since_adoption') as $totals) {
        foreach ($totals as $key => $n) {
            $out['since_adoption'][$key] = ($out['since_adoption'][$key] ?? 0) + $n;
        }
    }

    return $out;
}

function renderMonthly(array $data, string $month): string
{
    $m = monthly($data, $month);
    $items = [];
    foreach ($data['repos'] as $repo) {
        foreach ($repo['issues'] as $issue) {
            if (in_array('needs-guardrail', $issue['labels'], true)) {
                $items[] = '- [ ] '.substr(item($repo['repo'], $issue, $issue['closed_at'] ? 'closed' : 'open'), 2);
            }
        }
    }
    $out = $items ? <<<'MD'
        Each item is a loop failure. For each, decide:

        - What class of problem is it?
        - Guardrail: a test, a lint rule, a deterministic step, or a structural change? Or none.
        - Build it in the app where it failed; in the factory if a second app hit the same class.

        Remove the `needs-guardrail` label once decided.


        MD.implode("\n", $items)."\n" : "No `needs-guardrail` items.\n";

    $out .= "\n## Factory report $month\n";
    $total = fn (array $t) => ($t['unchanged'] + $t['edits'])." of {$t['opened']} loop PRs merged, {$t['unchanged']} unchanged and {$t['edits']} with edits · {$t['closed']} closed · {$t['deferred']} deferred";
    foreach ($m['apps'] as $name => $app) {
        $out .= "\n### ".basename($name)."\n\n";
        if ($app['loops']) {
            $out .= "| Loop | Opened | Merged unchanged | With edits | Closed | Deferred | Trust |\n|---|---:|---:|---:|---:|---:|---|\n";
            foreach ($app['loops'] as $loop => $c) {
                $out .= "| $loop | {$c['opened']} | {$c['unchanged']} | {$c['edits']} | {$c['closed']} | {$c['deferred']} | ".str_replace('<', '&lt;', $c['trust'])." |\n";
            }
            $out .= "\n";
        }
        foreach ($m['prs'] as $pr) {
            if ($pr['repo'] === $name && $pr['merged'] && inMonth($pr['merged']) === $month && $pr['human_commits']) {
                $subjects = implode(', ', array_map(fn ($s) => '`'.str_replace('`', "'", $s).'`', $pr['human_commits']));
                $out .= "- Edited [#{$pr['number']}](https://github.com/$name/pull/{$pr['number']}) ({$pr['loop']}): $subjects\n";
            }
        }
        $out = rtrim($out)."\n\nSince adoption ({$app['adopted']}): ".$total($app['since_adoption'])."\n";
    }
    if ($m['since_adoption']) {
        $out .= "\n### All apps\n\nSince adoption: ".$total($m['since_adoption'])."\n";
    }
    $out .= "Guardrails: {$m['guardrails']['labelled']} labelled, {$m['guardrails']['decided']} decided (label removed) this month\n";

    $out .= "\n| Loop | Median hours to merge | Runs that did work | No-op | Stalled or deferred | Failed (plumbing) |\n|---|---:|---:|---:|---:|---:|\n";
    foreach ($m['loops'] as $loop => $l) {
        $out .= "| $loop | ".($l['median_hours_to_merge'] ?? '–')." | {$l['runs']['success']} | {$l['runs']['noop']} | {$l['runs']['stalled']} | {$l['runs']['failure']} |\n";
    }

    $months = array_map(fn ($i) => monthsBefore($month, $i), range(BASELINE_MONTHS - 1, 0));
    $out .= "\nLarastan baseline entries at month end:\n\n| App | ".implode(' | ', $months)." |\n|---|".str_repeat('---:|', BASELINE_MONTHS)."\n";
    foreach ($m['apps'] as $name => $app) {
        $out .= '| '.basename($name).' | '.implode(' | ', array_map(fn ($n) => $n ?? '–', $app['baseline']))." |\n";
    }

    return $out;
}

// --- main --------------------------------------------------------------------

if (realpath($argv[0]) === __FILE__) { // tests include this file for its functions
    $command = $argv[1] ?? '';
    $repos = [];
    $since = date('Y-m-d', strtotime('-8 days'));
    $today = date('Y-m-d');
    $month = $output = null;
    for ($i = 2; $i < $argc; $i++) {
        match ("$command {$argv[$i]}") {
            'collect --since' => $since = dateArg($argv[++$i] ?? null),
            'collect --month', 'render --month' => $month = monthArg($argv[++$i] ?? null),
            'collect --repo' => $repos[] = preg_match('#^[\w.-]+/[\w.-]+$#', $argv[++$i] ?? '') ? $argv[$i] : usage(),
            'render --inbox', 'render --monthly', 'render --json' => $output = substr($argv[$i], 2),
            'render --today' => $today = dateArg($argv[++$i] ?? null),
            default => usage(),
        };
    }

    if ($command === 'collect') {
        $since = $month ? "$month-01" : $since;
        echo json_encode(collect($repos, $since, $month), JSON), "\n";
    } elseif ($command === 'render' && $output && ($output === 'inbox' || $month)) {
        $data = json_decode(stream_get_contents(STDIN), true);
        isset($data['repos'], $data['since']) || fail('stdin is not collect output');
        echo match ($output) {
            'inbox' => renderInbox($data, $today),
            'monthly' => renderMonthly($data, $month),
            'json' => json_encode(monthly($data, $month), JSON)."\n",
        };
    } else {
        usage();
    }
}
