<?php

declare(strict_types=1);

namespace FunnelionWP;

use Funnelion\Resolve\SwapZone;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Browser-mode DNI: the page is rendered and cached exactly as the theme
 * prints it, and a small deferred script (assets/browser-swap.js) swaps
 * the numbers in after load.
 *
 * The script asks this site, not Funnelion: POST /wp-json/funnelion/v1/session
 * runs the same Resolver::resolveVisitor() the server mode uses, so the
 * visitor's IP, user agent and HttpOnly session cookie travel exactly as
 * they do there. Same-origin also keeps ad blockers (which block
 * third-party tracking calls) and Safari ITP (which caps cookies written
 * by JavaScript at 7 days) out of the way.
 *
 * Nothing here ever runs while the page itself renders, so pages stay
 * cacheable and never wait on the Funnelion API.
 */
final class BrowserSwap
{
    private const ROUTE_NAMESPACE = 'funnelion/v1';
    private const ROUTE           = '/session';
    private const HANDLE          = 'funnelion-wp-browser-swap';

    public function __construct(private readonly Resolver $resolver)
    {
    }

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'registerRoute']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue']);
    }

    public function enqueue(): void
    {
        if (!(bool) apply_filters('funnelion_should_run', true)) {
            return;
        }

        wp_enqueue_script(
            self::HANDLE,
            plugins_url('assets/browser-swap.js', FUNNELION_WP_FILE),
            [],
            FUNNELION_WP_VERSION,
            ['in_footer' => true, 'strategy' => 'defer'],
        );

        // Baked into the cached page, so only what is the same for every
        // visitor of this URL: the endpoint, the page language, the TTL.
        $config = wp_json_encode([
            'endpoint' => rest_url(self::ROUTE_NAMESPACE . self::ROUTE),
            'language' => Support::language(),
            'ttl'      => Settings::instance()->cacheTtl(),
        ]);
        if ($config !== false) {
            wp_add_inline_script(self::HANDLE, 'window.FunnelionWP=' . $config . ';', 'before');
        }
    }

    public function registerRoute(): void
    {
        register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE, [
            'methods'             => 'POST',
            'callback'            => [$this, 'session'],
            'permission_callback' => '__return_true', // every visitor, logged in or not
        ]);
    }

    public function session(WP_REST_Request $request): WP_REST_Response
    {
        // One visitor's numbers: never let a proxy or CDN keep this.
        $headers = ['Cache-Control' => 'no-store, private'];

        if (!(bool) apply_filters('funnelion_should_run', true)) {
            return new WP_REST_Response(['zones' => []], 200, $headers);
        }

        $url      = $this->sameSiteUrl($request->get_param('url'));
        $referrer = $request->get_param('referrer');
        $language = $request->get_param('language');

        $response = $this->resolver->resolveVisitor(
            url:      $url,
            referrer: is_string($referrer) && $referrer !== '' ? $referrer : null,
            language: is_string($language) && $language !== '' ? substr($language, 0, 16) : null,
        );

        $zones = [];
        foreach ($response?->swapZones ?? [] as $zone) {
            $presented = $this->present($zone);
            if ($presented !== null) {
                $zones[] = $presented;
            }
        }

        return new WP_REST_Response(['zones' => $zones], 200, $headers);
    }

    /**
     * What the script needs to place one zone, already formatted so the
     * browser applies exactly what the server mode would print.
     *
     * @return array{kind: string, href: string, display: string, selectors: list<string>}|null
     */
    private function present(mixed $zone): ?array
    {
        if (!$zone instanceof SwapZone || $zone->address === null || $zone->address === '' || $zone->selectors === []) {
            return null;
        }
        if ($zone->channelKind !== 'phone' && $zone->channelKind !== 'email') {
            return null; // the server mode places neither either
        }

        return [
            'kind'      => $zone->channelKind,
            'href'      => SelectorSwapper::hrefFor($zone->channelKind, $zone->address),
            'display'   => $zone->channelKind === 'email' ? $zone->address : Mask::apply($zone->maskPattern, $zone->address),
            'selectors' => array_values(array_map('strval', $zone->selectors)),
        ];
    }

    /**
     * The page URL the browser reports, as long as it is on this site;
     * otherwise the home URL. The endpoint is public, so it must not be
     * a way to file sessions for other people's pages.
     */
    private function sameSiteUrl(mixed $url): string
    {
        $home = home_url('/');
        if (!is_string($url) || $url === '') {
            return $home;
        }

        $host     = wp_parse_url($url, PHP_URL_HOST);
        $homeHost = wp_parse_url($home, PHP_URL_HOST);
        $bare = static fn (string $h): string => (string) preg_replace('/^www\./i', '', $h);
        if (!is_string($host) || !is_string($homeHost) || strcasecmp($bare($host), $bare($homeHost)) !== 0) {
            return $home;
        }

        return $url;
    }
}
