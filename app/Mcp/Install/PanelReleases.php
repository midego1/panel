<?php

namespace App\Mcp\Install;

use App\Support\Updates\UpdateSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The panel's releases from the configured update source, for the install
 * MCP: which version to install, and where its install script is.
 */
class PanelReleases
{
    /** The official repository, kept for callers that only need a fallback link. */
    public const REPO = 'serveroshq/panel';

    /**
     * The script from main, like the self-hosting docs: it stays able to
     * install every published image, and --version pins the one to run.
     */
    public const SCRIPT = 'https://raw.githubusercontent.com/serveroshq/panel/main/docker/self-hosted/install.sh';

    public const IMAGE = 'ghcr.io/serveroshq/panel';

    /** @return array{version: string, tag: string, published_at: string|null, url: string, notes: string}|null */
    public function latest(): ?array
    {
        $repo = UpdateSource::repo();
        $feed = UpdateSource::feedUrl();
        if ($repo === null && $feed === null) {
            return null;
        }
        $url = $repo !== null ? 'https://api.github.com/repos/'.$repo.'/releases/latest' : $feed;
        $key = 'install-mcp:latest-release:'.sha1((string) $url);

        /** @var array{version: string, tag: string, published_at: string|null, url: string, notes: string}|false $release */
        $release = Cache::remember($key, now()->addMinutes(10), function () use ($repo, $url): array|false {
            try {
                $response = Http::timeout(5)
                    ->acceptJson()
                    ->withHeaders(['User-Agent' => 'ServerOS install MCP'])
                    ->get((string) $url);
            } catch (Throwable) {
                return false;
            }

            $data = $response->json();
            if (is_array($data) && array_is_list($data)) {
                $data = $data[0] ?? null;
            }
            $tag = is_array($data) ? ($data['tag_name'] ?? null) : null;
            if (! $response->successful() || ! is_array($data) || ! is_string($tag) || ! preg_match('/^v?(\d+\.\d+\.\d+(?:\.\d+)?)$/', $tag, $m)) {
                return false;
            }

            $published = $data['published_at'] ?? null;
            $html = $data['html_url'] ?? null;
            $notes = $data['body'] ?? null;

            return [
                'version' => $m[1],
                'tag' => $tag,
                'published_at' => is_string($published) ? $published : null,
                'url' => is_string($html) ? $html : ($repo !== null ? 'https://github.com/'.$repo.'/releases/tag/'.$tag : (string) $url),
                'notes' => is_string($notes) ? Str::limit(trim($notes), 1500) : '',
            ];
        });

        return $release === false ? null : $release;
    }
}
