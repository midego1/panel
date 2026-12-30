<?php

/**
 * Lists Look A legacy copies whose upstream counterpart changed since the copy was last
 * synchronised. Run after `git fetch upstream && git merge upstream/main`; the last synchronised
 * upstream commit lives in resources/js/legacy/synced-upstream.
 *
 * Usage: php scripts/check-legacy-sync.php [upstream-ref]
 */
$root = dirname(__DIR__);
$syncFile = $root.'/resources/js/legacy/synced-upstream';
$legacyDir = $root.'/resources/js/legacy';
$upstreamRef = $argv[1] ?? 'upstream/main';

$synced = trim((string) @file_get_contents($syncFile));

if ($synced === '' || ! preg_match('/^[0-9a-f]{7,40}$/', $synced)) {
    fwrite(STDERR, "Missing or invalid upstream commit in resources/js/legacy/synced-upstream\n");
    exit(2);
}

/** @return array{code: int, output: string} */
function git(string $root, array $args): array
{
    $command = 'git -C '.escapeshellarg($root).' '.implode(' ', array_map('escapeshellarg', $args)).' 2>/dev/null';
    $output = [];
    $code = 0;
    exec($command, $output, $code);

    return ['code' => $code, 'output' => implode("\n", $output)];
}

function gitOk(string $root, array $args): bool
{
    return git($root, $args)['code'] === 0;
}

if (! gitOk($root, ['rev-parse', '--verify', '--quiet', $upstreamRef])) {
    fwrite(STDERR, "Unknown upstream ref: {$upstreamRef}\nFetch it first: git fetch upstream\n");
    exit(2);
}

$files = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($legacyDir, FilesystemIterator::SKIP_DOTS),
);

foreach ($iterator as $file) {
    if (! $file->isFile() || ! in_array($file->getExtension(), ['vue', 'ts'], true)) {
        continue;
    }

    $files[] = substr($file->getPathname(), strlen($legacyDir) + 1);
}

sort($files);
$stale = [];

foreach ($files as $relative) {
    $upstream = 'resources/js/'.$relative;
    $exists = gitOk($root, ['cat-file', '-e', $synced.':'.$upstream])
        || gitOk($root, ['cat-file', '-e', $upstreamRef.':'.$upstream]);

    if (! $exists) {
        continue;
    }

    $changed = git($root, ['diff', '--name-only', $synced.'..'.$upstreamRef, '--', $upstream])['output'];

    if ($changed !== '') {
        $stale[] = [
            'legacy' => 'resources/js/legacy/'.$relative,
            'upstream' => $upstream,
            'log' => trim(git($root, ['log', '--oneline', '--no-merges', $synced.'..'.$upstreamRef, '--', $upstream])['output']),
        ];
    }
}

if ($stale === []) {
    echo "All Look A copies are in sync with {$upstreamRef} (synced at ".substr($synced, 0, 8).").\n";
    exit(0);
}

echo 'Look A copies whose upstream file changed since '.substr($synced, 0, 8).":\n\n";

foreach ($stale as $entry) {
    echo "  {$entry['legacy']}\n";
    echo "    upstream: {$entry['upstream']}\n";
    foreach (explode("\n", $entry['log']) as $line) {
        if ($line !== '') {
            echo "    {$line}\n";
        }
    }
}

echo "\nReview these pages/components, port what changed into resources/js/legacy, then store the\n";
echo "upstream commit you synchronised with in resources/js/legacy/synced-upstream.\n";
exit(1);
