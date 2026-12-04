<?php

declare(strict_types=1);

namespace FunnelionWP;

use Funnelion\Client;
use Funnelion\Config;
use Funnelion\Cookie\Session;
use Funnelion\Html\ZoneSwapper;
use Funnelion\Http\AfterResponse;
use Funnelion\PageView\Request as PageViewRequest;
use Funnelion\Resolve\Request as ResolveRequest;
use Funnelion\Resolve\Response as ResolveResponse;
use Throwable;

/**
 * Server-mode DNI: resolve the visitor early, set the session cookie while
 * headers are still open, then swap the zones in the fully rendered page
 * via an output buffer. Fail-open at every step. Browser mode (BrowserSwap)
 * reuses resolveVisitor() from a REST endpoint instead.
 */
final class Resolver
{
    private ?ResolveResponse $response = null;

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function boot(): void
    {
        // Priority 1: run before themes emit output, so the cookie header
        // can still be sent and the buffer wraps the whole document.
        add_action('template_redirect', [$this, 'start'], 1);
    }

    public function start(): void
    {
        if (!$this->shouldRun()) {
            return;
        }

        // From here on this page view is visitor-specific, so take it out
        // of every page cache *before* anything can fail. Marking it only
        // on the paths that reach the swap left one hole: a resolve that
        // timed out returned early, and the page — rendered with the
        // hardcoded numbers — was then cached and served to everyone who
        // came after, with no cookie and no swap, until that entry aged
        // out. Fail-open must not mean fail-cached.
        $this->markUncacheable();

        $this->response = $this->resolveVisitor(
            url:      Support::currentUrl(),
            referrer: Support::referrer(),
            language: Support::language(),
        );

        if ($this->response === null) {
            return;
        }

        ob_start([$this, 'swap']);
    }

    /**
     * Resolve the visitor making this request, set or renew their session
     * cookie, and return their swap zones; null on any failure (fail-open).
     *
     * Shared by both swap modes: server mode calls it while rendering the
     * page, browser mode from the same-origin REST endpoint the page's
     * script calls after load (BrowserSwap). The request's own cookie,
     * IP and user agent are the visitor's in both cases; the page URL,
     * referrer and language are passed in because a REST call only knows
     * them from what the browser sends.
     *
     * A known visitor's zones are reused from a transient for the cache
     * TTL, so most page views make no resolve call at all. The TTL is
     * kept well below the pool's idle timeout, so an actively browsing
     * visitor still re-resolves often enough to keep their server-side
     * number assignment alive. A cache hit still reports the page view
     * after the response, or the visitor's path skips every page served
     * from the cache.
     */
    public function resolveVisitor(string $url, ?string $referrer, ?string $language): ?ResolveResponse
    {
        $settings  = Settings::instance();
        $ttl       = $settings->cacheTtl();
        $visitorId = Session::readFromGlobals();

        if ($ttl > 0 && $visitorId !== null) {
            $cached = get_transient($this->cacheKey($visitorId));
            if (is_array($cached)) {
                Support::log('cache hit — no resolve call');
                $this->reportPageViewAfterResponse($visitorId, $url, $language);

                return ResolveResponse::fromArray($cached);
            }
        }

        $client = $this->plugin->client();
        if ($client === null) {
            return null;
        }

        Support::log('resolve API call');

        try {
            $response = $client->resolveOrNull(new ResolveRequest(
                url:         $url,
                ip:          Support::clientIp(),
                referrer:    $referrer,
                userAgent:   Support::userAgent(),
                visitorId:   $visitorId,
                language:    $language,
                gaClientId:  Support::gaClientId(),
                gaSessionId: Support::gaSessionId($settings->gaMeasurementId()),
            ));
        } catch (Throwable $e) {
            Support::log('resolve threw: ' . $e->getMessage());
            $response = null;
        }

        if ($response === null) {
            Support::log('resolve returned null (fail-open)');
            return null;
        }

        // Continue the session on subsequent requests.
        if ($response->visitorId !== null && !headers_sent()) {
            header('Set-Cookie: ' . Session::headerValue(
                visitorId: $response->visitorId,
                secure:    is_ssl(),
            ), false);
        }

        // Cache this visitor's resolution to skip the API call next time.
        if ($ttl > 0 && $response->visitorId !== null) {
            set_transient(
                $this->cacheKey($response->visitorId),
                $this->responseToArray($response),
                $ttl,
            );
        }

        return $response;
    }

    /**
     * Tell Funnelion the visitor opened this page (Client::pageView),
     * once the page itself has gone out.
     *
     * Only for cache hits: a resolve call already carries the URL.
     * AfterResponse::defer() runs it at PHP shutdown — after WordPress's
     * own shutdown hooks have flushed the swapped page — and hands the
     * response to the visitor first under PHP-FPM / LiteSpeed, so the
     * visitor never waits on it. Fail-silent.
     */
    private function reportPageViewAfterResponse(string $visitorId, string $url, ?string $language): void
    {
        $settings = Settings::instance();
        $token    = $settings->token();
        if ($token === '') {
            return;
        }

        // Its own client with a tighter timeout than resolve's: where the
        // SAPI can't hand the response over early (mod_php, CGI) the
        // visitor's connection stays open until this returns, and a lost
        // page view only leaves a gap in one visitor's history.
        $client = new Client(new Config(
            siteToken:      $token,
            baseUri:        $settings->baseUri(),
            timeoutSeconds: min($settings->timeoutSeconds(), 0.5),
        ));

        $request  = new PageViewRequest(
            visitorId:   $visitorId,
            url:         $url,
            language:    $language,
            gaClientId:  Support::gaClientId(),
            gaSessionId: Support::gaSessionId($settings->gaMeasurementId()),
        );

        AfterResponse::defer(static function () use ($client, $request): void {
            Support::log($client->pageViewQuietly($request) ? 'page-view sent' : 'page-view failed');
        });
    }

    /**
     * Keep this page out of every page cache. Its numbers belong to one
     * visitor; a cached copy would hand them to everyone who comes next,
     * attributing their calls to a stranger's session. DONOTCACHEPAGE is
     * the flag WP Rocket, W3TC, WP Super Cache, WP-Optimize and LiteSpeed
     * honour; the no-store headers cover proxies and CDNs.
     */
    private function markUncacheable(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (!headers_sent()) {
            nocache_headers();
        }
    }

    private function cacheKey(string $visitorId): string
    {
        return 'funnelion_wp_' . md5($visitorId);
    }

    /**
     * Serialise a Response back to the API-shaped array that
     * ResolveResponse::fromArray() reads, so it round-trips through the
     * transient cache.
     *
     * @return array<string, mixed>
     */
    private function responseToArray(ResolveResponse $r): array
    {
        return [
            'session_id'      => $r->sessionId,
            'visitor_id'      => $r->visitorId,
            'matched_rule_id' => $r->matchedRuleId,
            'reason'          => $r->reason,
            'swap_zones'      => array_map(static fn ($z): array => [
                'name'            => $z->name,
                'channel_kind'    => $z->channelKind,
                'address'         => $z->address,
                'source_label'    => $z->sourceLabel,
                'pool_id'         => $z->poolId,
                'mask_pattern'    => $z->maskPattern,
                'matched_rule_id' => $z->matchedRuleId,
                'start_token'     => $z->startToken,
                'selectors'       => $z->selectors,
            ], $r->swapZones),
        ];
    }

    /**
     * Output-buffer callback: swap the resolved zones into the page.
     * Selector-based swap first (numbers placed by the zone's own CSS
     * selectors, no page markup needed), then the marker-based swap for
     * any data-funnelion elements. Never throws — on any error the
     * original, pre-swap HTML is returned so the page keeps its
     * hardcoded fallbacks.
     */
    public function swap(string $html): string
    {
        if ($this->response === null || $this->response->swapZones === []) {
            return $html;
        }

        $original = $html;

        try {
            $html = (new SelectorSwapper())->swap($html, $this->response);

            if (strpos($html, 'data-funnelion') !== false) {
                $html = (new ZoneSwapper())->swap($html, $this->response);
            }
        } catch (Throwable $e) {
            Support::log('swap threw: ' . $e->getMessage());

            return $original; // fail-open
        }

        return $html;
    }

    /** Only run on real, front-end, GET page views. */
    private function shouldRun(): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return false;
        }
        if (is_admin() || wp_doing_ajax()) {
            return false;
        }
        if ((defined('REST_REQUEST') && REST_REQUEST) || (defined('DOING_CRON') && DOING_CRON) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            return false;
        }
        if (is_feed() || is_robots() || is_trackback() || is_favicon()) {
            return false;
        }
        if (self::isAssetRequest()) {
            return false;
        }

        return (bool) apply_filters('funnelion_should_run', true);
    }

    /**
     * Whether the request is for a static file rather than a page.
     *
     * These only reach PHP at all *because* they 404 — if the file
     * existed the web server would have served it and WordPress would
     * never have booted. So WordPress renders its 404 template,
     * template_redirect fires, and a browser fetching a source map that
     * is not there resolves as though somebody had landed. Funnelion
     * held 1,383 sessions on .js, 412 on .map and 62 on .css this way.
     *
     * Deliberately keyed on the extension and NOT on is_404(): a real
     * person following a dead link also lands on a 404, and that is a
     * genuine visit carrying genuine attribution. Skipping every 404
     * would throw their utm_* and gclid away, and if they then navigated
     * to a working page the session would start there with no source at
     * all — a quiet attribution loss, worse than the noise being
     * removed.
     */
    private static function isAssetRequest(): bool
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        if ($uri === '') {
            return false;
        }

        $path = (string) (wp_parse_url($uri, PHP_URL_PATH) ?? '');
        if ($path === '') {
            return false;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension === '') {
            return false;
        }

        // Mirrors App\Services\Tracking\NonPageUrlDetector server-side,
        // which is the backstop for sites still on an older plugin.
        // .php / .html are absent from both: a customer's real landing
        // page can be one, and scanner probes among them (/wp-config.php,
        // /install.php) are a bot verdict, not a non-page.
        return in_array($extension, [
            'js', 'mjs', 'cjs', 'css', 'map',
            'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'avif', 'ico', 'bmp', 'tiff',
            'woff', 'woff2', 'ttf', 'otf', 'eot',
            'mp4', 'webm', 'ogg', 'mp3', 'wav', 'avi', 'mov',
            'pdf', 'zip', 'gz', 'tgz', 'rar', '7z', 'doc', 'docx', 'xls', 'xlsx',
            'json', 'xml', 'txt', 'csv', 'rss', 'atom',
        ], true);
    }
}
