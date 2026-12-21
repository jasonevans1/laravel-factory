<?php
// Usage: larastan-ratchet-check.php <old baseline> <new baseline> [target file]
// The ratchet: the baseline may only shrink. Fails (exit 1) on any new or
// increased entry, or when the total did not go down. The agent's claim that it
// "fixed errors" never counts; only this comparison does.
// With a target file, only new or increased entries in that file fail. Typing a
// model's relations exposes errors its callers already had; the diff guard keeps
// the change inside the target, so those are newly visible, not new. They are
// listed, and the total must still go down.

function load(string $file): array
{
    if (! is_file($file)) {
        return []; // no baseline = zero entries
    }
    $root = dirname(realpath($file)).'/';
    $map = [];
    foreach ((require $file)['parameters']['ignoreErrors'] ?? [] as $e) {
        $path = str_starts_with($e['path'], $root) ? substr($e['path'], strlen($root)) : $e['path'];
        $key = $path.'|'.($e['identifier'] ?? '').'|'.$e['message'];
        $map[$key] = ($map[$key] ?? 0) + $e['count'];
    }

    return $map;
}

if ($argc < 3) {
    fwrite(STDERR, "usage: larastan-ratchet-check.php <old baseline> <new baseline> [target file]\n");
    exit(2);
}
$old = load($argv[1]);
$new = load($argv[2]);
$target = $argv[3] ?? null;

$failed = false;
foreach ($new as $key => $count) {
    if ($count > ($old[$key] ?? 0)) {
        if ($target !== null && ! str_starts_with($key, $target.'|')) {
            echo "Newly visible outside $target: $key\n";
            continue;
        }
        fwrite(STDERR, "New or increased baseline entry: $key\n");
        $failed = true;
    }
}
[$before, $after] = [array_sum($old), array_sum($new)];
if ($after >= $before) {
    fwrite(STDERR, "Baseline did not shrink ($before -> $after).\n");
    $failed = true;
}

echo "Baseline: $before -> $after\n";
exit($failed ? 1 : 0);
