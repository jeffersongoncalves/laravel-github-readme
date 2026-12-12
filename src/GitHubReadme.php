<?php

namespace JeffersonGoncalves\GitHubReadme;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use JeffersonGoncalves\GitHubReadme\Jobs\RevalidateReadmeJob;
use JeffersonGoncalves\GitHubReadme\Models\ReadmeCache;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\MarkdownConverter;

class GitHubReadme
{
    /**
     * An HTML attribute value in any quoting style: "double" (group 1),
     * 'single' (group 2) or unquoted (group 3).
     */
    private const ATTR_VALUE = '(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))';

    /**
     * Return the rendered README HTML for a repo, backed by a disk cache.
     *
     * Flow: within the check window the cached file is served with no GitHub
     * call at all. Otherwise a conditional request (`If-None-Match`) is made —
     * a `304 Not Modified` reuses the cached file (and does not count against
     * the rate limit), a `200` re-renders and rewrites the disk file. On a
     * network/API error the stale file is served if present.
     *
     * With `revalidate_in_background` on, a stale cached file is returned
     * immediately and the conditional request runs in a queued
     * RevalidateReadmeJob instead. A first fetch (no file) stays synchronous.
     *
     * NOTE: the returned HTML is UNTRUSTED (it comes from a third-party
     * GitHub README). Sanitize it before display, e.g. with
     * jeffersongoncalves/laravel-html-sanitizer.
     */
    public static function fetchHtml(string $githubUrl, ?string $ref = null): ?string
    {
        $repo = self::repoFromUrl($githubUrl);

        if (! $repo) {
            return null;
        }

        $cache = ReadmeCache::query()->firstOrNew(['repo' => $repo, 'ref' => $ref ?: 'default']);
        $disk = Storage::disk(self::disk());

        $hasFile = $cache->html_path !== null && $disk->exists($cache->html_path);

        // Skip window — recently verified, serve the file without touching GitHub.
        if ($hasFile && $cache->checked_at !== null
            && $cache->checked_at->gt(now()->subMinutes(self::checkIntervalMinutes()))) {
            return $disk->get($cache->html_path);
        }

        // Negative cache — a recent 404 left the row with no file; don't re-ask GitHub.
        if ($cache->html_path === null && $cache->checked_at !== null
            && $cache->checked_at->gt(now()->subMinutes(self::missingTtlMinutes()))) {
            return null;
        }

        // Stale-while-revalidate — serve the stale file now, check GitHub in a job.
        // A queue or unique-lock store outage must not stop the stale file from being served.
        if ($hasFile && config('github-readme.revalidate_in_background')) {
            try {
                RevalidateReadmeJob::dispatch($repo, $ref);
            } catch (\Throwable $e) {
                Log::warning('GitHubReadme revalidation dispatch failed', [
                    'repo' => $repo,
                    'error' => $e->getMessage(),
                ]);
            }

            return $disk->get($cache->html_path);
        }

        return self::refresh($repo, $ref, $cache, $hasFile);
    }

    /**
     * Run the conditional GitHub request for a repo now, ignoring the check
     * window: `304` bumps `checked_at`, `200` re-renders and persists. Used
     * by RevalidateReadmeJob; returns the resulting HTML (or null).
     */
    public static function revalidate(string $repo, ?string $ref = null): ?string
    {
        $cache = ReadmeCache::query()->firstOrNew(['repo' => $repo, 'ref' => $ref ?: 'default']);
        $hasFile = $cache->html_path !== null && Storage::disk(self::disk())->exists($cache->html_path);

        return self::refresh($repo, $ref, $cache, $hasFile);
    }

    private static function refresh(string $repo, ?string $ref, ReadmeCache $cache, bool $hasFile): ?string
    {
        $refKey = $ref ?: 'default';
        $disk = Storage::disk(self::disk());

        // Only send If-None-Match when the cached file is actually on disk.
        // Otherwise a 304 (etag still matches) would leave us with no body to
        // render and no file to fall back on — yielding a permanent null. This
        // happens whenever the ReadmeCache row survives but its file doesn't
        // (e.g. a fresh deploy disk with the DB carried over). Forcing a full
        // 200 in that case re-renders and re-persists the file.
        $result = self::fetchConditional($repo, $ref, $hasFile ? $cache->etag : null);

        // 304 Not Modified — README unchanged, reuse the cached file.
        if ($result['status'] === 304 && $hasFile) {
            $cache->checked_at = now();
            $cache->save();

            return $disk->get($cache->html_path);
        }

        // 200 — content changed (or first fetch): re-render and store on disk.
        if ($result['status'] === 200 && $result['body'] !== null) {
            $branch = $ref ?: self::defaultBranch($repo, $cache);
            $markdown = self::rewriteRelativeAssets($result['body'], $repo, $branch);
            $html = self::renderMarkdown($markdown);
            $html = self::rewriteRelativeLinks($html, $repo, $branch);

            $path = 'readme/'.str_replace('/', '__', $repo).'/'.$refKey.'.html';

            // Cache write is best-effort — a permission-denied volume must
            // not break the page render. Serve the freshly rendered HTML
            // even when persistence fails.
            try {
                $disk->put($path, $html);

                $now = now();

                ReadmeCache::query()->upsert(
                    [[
                        'repo' => $repo,
                        'ref' => $refKey,
                        'etag' => $result['etag'],
                        'default_branch' => $branch,
                        'html_path' => $path,
                        'fetched_at' => $now,
                        'checked_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]],
                    ['repo', 'ref'],
                    ['etag', 'default_branch', 'html_path', 'fetched_at', 'checked_at', 'updated_at']
                );
            } catch (\Throwable $e) {
                Log::warning('GitHubReadme cache write failed', [
                    'repo' => $repo,
                    'path' => $path,
                    'error' => $e->getMessage(),
                ]);
            }

            return $html;
        }

        // Network/API error — fall back to the stale cached file if present.
        if ($hasFile) {
            $cache->checked_at = now();
            $cache->save();

            return $disk->get($cache->html_path);
        }

        // 404 with no file (no README, deleted repo, dead ref) — remember it so
        // fetchHtml() skips GitHub for missing_ttl_minutes. Best-effort, like the 200 write.
        // Conditional so a concurrent 200 (which bumps fetched_at) is never clobbered.
        if ($result['status'] === 404) {
            $now = now();

            try {
                if ($cache->exists) {
                    ReadmeCache::query()
                        ->whereKey($cache->getKey())
                        ->where('fetched_at', $cache->getRawOriginal('fetched_at'))
                        ->update(['etag' => null, 'html_path' => null, 'checked_at' => $now, 'updated_at' => $now]);
                } else {
                    ReadmeCache::query()->insertOrIgnore([
                        'repo' => $repo,
                        'ref' => $refKey,
                        'checked_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            } catch (\Throwable) {
                // A failed marker write only means the next fetch asks GitHub again.
            }
        }

        return null;
    }

    /**
     * Decorate absolute http(s) anchors that point off-site with
     * target="_blank" + rel="nofollow noopener". Existing target/rel
     * attributes are preserved (never duplicated, never overwritten).
     */
    public static function markExternalLinks(string $html, string $selfHost): string
    {
        $selfHost = strtolower(trim($selfHost));

        return preg_replace_callback(
            '~<a([^>]*?)\shref="(https?://[^"]+)"([^>]*)>~i',
            function (array $m) use ($selfHost): string {
                $url = $m[2];
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));

                if ($host === '' || $host === $selfHost) {
                    return $m[0];
                }

                $attrs = $m[1].$m[3];
                $extras = '';

                if (! preg_match('/\btarget\s*=/i', $attrs)) {
                    $extras .= ' target="_blank"';
                }

                if (! preg_match('/\brel\s*=/i', $attrs)) {
                    $extras .= ' rel="nofollow noopener"';
                }

                if ($extras === '') {
                    return $m[0];
                }

                return '<a'.$m[1].' href="'.$url.'"'.$m[3].$extras.'>';
            },
            $html
        ) ?? $html;
    }

    /**
     * Defer README images: `decoding="async"` on all, `loading="lazy"` on every
     * image except the first. The first image (usually the project's hero/logo
     * banner) stays eager so it isn't deprioritised as the LCP candidate; the
     * rest load as they near the viewport, cutting bandwidth and the layout
     * shift from many below-the-fold images decoding at once. Existing
     * loading/decoding attributes are preserved (never duplicated).
     */
    public static function lazyloadImages(string $html): string
    {
        $index = 0;

        return preg_replace_callback(
            '~<img\b([^>]*?)>~i',
            function (array $m) use (&$index): string {
                // Drop a self-closing slash so extras don't land after it (`<img a="b" / x>`).
                // Only a slash after whitespace/quote: an unquoted `src=x/` keeps its own.
                $attrs = preg_replace('~(?:\s+/|(?<=["\'])/|^/)?\s*$~', '', $m[1]) ?? $m[1];
                $isFirst = $index === 0;
                $index++;

                $extras = '';

                if (! preg_match('/\bdecoding\s*=/i', $attrs)) {
                    $extras .= ' decoding="async"';
                }

                if (! $isFirst && ! preg_match('/\bloading\s*=/i', $attrs)) {
                    $extras .= ' loading="lazy"';
                }

                if ($extras === '') {
                    return $m[0];
                }

                return '<img'.$attrs.$extras.'>';
            },
            $html
        ) ?? $html;
    }

    /**
     * Wrap every rendered README `<table>` in a horizontally-scrollable
     * container so wide tables (e.g. a 16-column comparison matrix) scroll
     * inside the article column instead of overflowing the page. Markdown
     * tables never nest, so a non-greedy match is safe.
     */
    public static function wrapTables(string $html): string
    {
        return preg_replace(
            '~<table\b[^>]*>.*?</table>~is',
            '<div class="md-table-scroll">$0</div>',
            $html
        ) ?? $html;
    }

    public static function repoFromUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        if (! preg_match('~github\.com/([^/]+/[^/?#]+)~i', $url, $m)) {
            return null;
        }

        return rtrim($m[1], '/');
    }

    /**
     * Rewrite relative `<a href="...">` URLs in rendered README HTML into
     * absolute GitHub blob URLs. README links like `[License](LICENSE)` come
     * out as `<a href="LICENSE">` and would otherwise resolve to a 404 under
     * the local site path. Absolute URLs, mailto/tel/hash links and root-
     * relative paths are passed through unchanged. Double-quoted, single-
     * quoted and unquoted hrefs are matched; rewritten ones are emitted
     * double-quoted.
     */
    public static function rewriteRelativeLinks(string $html, string $repo, ?string $ref = null): string
    {
        $branch = $ref ?: 'HEAD';
        $base = "https://github.com/{$repo}/blob/{$branch}/";

        return preg_replace_callback(
            '~<a([^>]*?)\shref='.self::ATTR_VALUE.'([^>]*)>~i',
            function (array $m) use ($base): string {
                // Only one of the three quoting-style groups is non-empty.
                $href = trim($m[2].$m[3].$m[4]);

                if ($href === '' || preg_match('~^(https?:|//|mailto:|tel:|javascript:|data:|#)~i', self::decodeEntities($href))) {
                    return $m[0];
                }

                $url = str_replace('"', '&quot;', $base.self::stripRelativePrefix($href));

                return '<a'.$m[1].' href="'.$url.'"'.$m[5].'>';
            },
            $html
        ) ?? $html;
    }

    /**
     * Attribute values may be entity-encoded (`https:&#x2F;&#x2F;github.com&#x2F;x.png`,
     * emitted by sponsor/contributor bots); decode before the absolute-URL
     * check or they get prefixed with the repo base.
     */
    private static function decodeEntities(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Strip leading `./`, `../` and `/` segments so the path joins the repo-root
     * base URL. Prefix-only on purpose: `ltrim($path, './')` treats its argument
     * as a character list and would eat the dot of `.github/logo.png`. `../`
     * clamps to the root, matching how GitHub resolves paths above a root README.
     */
    private static function stripRelativePrefix(string $path): string
    {
        return preg_replace('#^(?:\.{1,2}(?:/|$)|/)+#', '', $path) ?? $path;
    }

    public static function rewriteRelativeAssets(string $markdown, string $repo, ?string $ref = null): string
    {
        $branch = $ref ?: 'HEAD';
        $base = "https://raw.githubusercontent.com/{$repo}/{$branch}/";

        $rewrite = static function (string $src) use ($base): string {
            $src = trim($src);

            if (preg_match('#^(https?://|//|data:)#i', self::decodeEntities($src))) {
                return $src;
            }

            // Drop the GitHub `?raw=true` hint — raw.githubusercontent serves raw bytes already.
            $clean = preg_replace('/[?&]raw=true\b/i', '', $src) ?? $src;

            return $base.self::stripRelativePrefix($clean);
        };

        // Markdown image syntax: ![alt](src)
        $markdown = preg_replace_callback(
            '~(!\[[^\]]*\]\()([^)]+)(\))~',
            fn ($m) => $m[1].$rewrite($m[2]).$m[3],
            $markdown
        ) ?? $markdown;

        // Raw HTML images: <img ... src="src" ...> — common in README logo/banner blocks.
        // Single-quoted and unquoted src are matched too; rewritten ones are emitted double-quoted.
        return preg_replace_callback(
            '~<img\b([^>]*?)\ssrc='.self::ATTR_VALUE.'~i',
            function (array $m) use ($rewrite): string {
                // Trailing unmatched groups are absent from $m, hence the ??.
                $src = trim($m[2].($m[3] ?? '').($m[4] ?? ''));
                $url = $rewrite($src);

                if ($src === '' || $url === $src) {
                    return $m[0];
                }

                return '<img'.$m[1].' src="'.str_replace('"', '&quot;', $url).'"';
            },
            $markdown
        ) ?? $markdown;
    }

    /**
     * Issue a conditional request for the repo README.
     *
     * @return array{status:int, body:?string, etag:?string}
     */
    private static function fetchConditional(string $repo, ?string $ref, ?string $etag): array
    {
        $headers = self::githubHeaders(['Accept' => 'application/vnd.github.raw']);

        if ($etag !== null && $etag !== '') {
            $headers['If-None-Match'] = $etag;
        }

        try {
            $response = Http::timeout(self::timeout())
                ->withHeaders($headers)
                ->get('https://api.github.com/repos/'.self::encodeRepoPath($repo).'/readme', $ref ? ['ref' => $ref] : []);
        } catch (ConnectionException|RequestException $e) {
            Log::warning('GitHubReadme API request failed', [
                'repo' => $repo,
                'error' => $e->getMessage(),
            ]);

            return ['status' => 0, 'body' => null, 'etag' => $etag];
        }

        if ($response->status() === 304) {
            return ['status' => 304, 'body' => null, 'etag' => $etag];
        }

        if ($response->successful()) {
            $newEtag = $response->header('ETag');

            return [
                'status' => 200,
                'body' => $response->body(),
                'etag' => $newEtag !== '' ? $newEtag : $etag,
            ];
        }

        self::logErrorResponse('GitHubReadme API request returned an error status', $repo, $ref, $response);

        return ['status' => $response->status(), 'body' => null, 'etag' => $etag];
    }

    private static function defaultBranch(string $repo, ReadmeCache $cache): ?string
    {
        if ($cache->default_branch !== null && $cache->default_branch !== '') {
            return $cache->default_branch;
        }

        try {
            $response = Http::timeout(self::timeout())
                ->withHeaders(self::githubHeaders(['Accept' => 'application/vnd.github+json']))
                ->get('https://api.github.com/repos/'.self::encodeRepoPath($repo));
        } catch (ConnectionException|RequestException $e) {
            Log::warning('GitHubReadme default branch lookup failed', [
                'repo' => $repo,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            self::logErrorResponse('GitHubReadme default branch lookup returned an error status', $repo, null, $response);

            return null;
        }

        $branch = $response->json('default_branch');

        return is_string($branch) ? $branch : null;
    }

    /**
     * Log a non-2xx GitHub response; GitHub's `message` field names the cause
     * (bad ref, bad credentials, rate limit). A logging failure (e.g. an
     * unwritable log file) must not break the caller's fallback.
     */
    private static function logErrorResponse(string $event, string $repo, ?string $ref, Response $response): void
    {
        $remaining = $response->header('X-RateLimit-Remaining');

        try {
            Log::warning($event, [
                'repo' => $repo,
                'ref' => $ref,
                'status' => $response->status(),
                'message' => $response->json('message'),
                'rate_limit_remaining' => $remaining !== '' ? $remaining : null,
            ]);
        } catch (\Throwable) {
            // Best-effort logging.
        }
    }

    /**
     * rawurlencode each segment of an `owner/repo` path before interpolating it
     * into a GitHub API URL, so unusual characters cannot break out of the path
     * or alter the request. The `/` separator is preserved between segments.
     */
    private static function encodeRepoPath(string $repo): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $repo)));
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private static function githubHeaders(array $extra = []): array
    {
        $headers = array_merge(['User-Agent' => self::userAgent()], $extra);

        if ($token = self::token()) {
            $headers['Authorization'] = "Bearer {$token}";
        }

        return $headers;
    }

    private static function renderMarkdown(string $markdown): string
    {
        $renderer = config('github-readme.renderer');

        if (is_callable($renderer)) {
            return (string) $renderer($markdown);
        }

        // README output is UNTRUSTED — sanitize it before display.
        return self::defaultRenderer($markdown);
    }

    private static function defaultRenderer(string $markdown): string
    {
        $environment = new Environment([
            // Strip raw HTML from the third-party README rather than passing it
            // through ('allow'). Without this a malicious README could embed a
            // <script> tag that becomes stored XSS unless the consumer sanitizes.
            // Users who DO sanitize can opt back into 'allow' via a custom
            // `renderer` callable in the config.
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'heading_permalink' => [
                'symbol' => '#',
                'html_class' => 'md-anchor',
            ],
        ]);

        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new GithubFlavoredMarkdownExtension);
        $environment->addExtension(new HeadingPermalinkExtension);

        return (new MarkdownConverter($environment))->convert($markdown)->getContent();
    }

    private static function disk(): string
    {
        return (string) config('github-readme.disk', 'local');
    }

    private static function checkIntervalMinutes(): int
    {
        return (int) config('github-readme.check_interval_minutes', 10);
    }

    private static function missingTtlMinutes(): int
    {
        return (int) config('github-readme.missing_ttl_minutes', 1440);
    }

    private static function timeout(): int
    {
        return (int) config('github-readme.timeout', 8);
    }

    private static function userAgent(): string
    {
        return (string) config('github-readme.user_agent', 'laravel-github-readme');
    }

    private static function token(): ?string
    {
        $token = config('github-readme.token') ?? config('services.github.token');

        return $token !== null ? (string) $token : null;
    }
}
