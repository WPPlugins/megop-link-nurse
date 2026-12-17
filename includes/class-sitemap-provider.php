<?php
if (!defined('ABSPATH')) exit;

/**
 * Sitemap cache clearing and read-back, used by the "Refresh sitemap" button.
 *
 * Carried inside Link Nurse so the plugin needs nothing else: it clears the
 * cache of whichever generator is running (Rank Math, Yoast, SEOPress,
 * All in One SEO, or the WordPress core sitemap), then reads the sitemap
 * back over HTTP so the files are rebuilt before a crawler asks for them.
 * MEGOLINU_Sitemap then follows every address the rebuilt sitemap lists.
 *
 * Nothing here writes to the database and nothing is scheduled.
 */
class MEGOLINU_Sitemap_Provider {

    /** How long reading the children may take, in seconds. */
    const BUDGET = 20;

    /** How many child sitemaps are read back at most. */
    const MAX_CHILDREN = 60;

    /**
     * Which generator is actually running.
     *
     * Order matters: a site can have an SEO plugin installed and still fall
     * back to the WordPress sitemap, so the dedicated generators are asked
     * first and core is the last answer, not the first.
     */
    public static function provider() {
        if (class_exists('RankMath\Sitemap\Cache_Watcher')) {
            return 'rankmath';
        }
        if (class_exists('WPSEO_Sitemaps_Cache')) {
            return 'yoast';
        }
        if (defined('SEOPRESS_VERSION')) {
            return 'seopress';
        }
        if (function_exists('aioseo')) {
            return 'aioseo';
        }
        if (function_exists('get_sitemap_url') && get_sitemap_url('index')) {
            return 'core';
        }
        return '';
    }

    /** The generator's name, for the sentence shown to the reader. */
    public static function provider_label($provider = null) {
        $provider = ($provider === null) ? self::provider() : $provider;
        switch ($provider) {
            case 'rankmath':
                return 'Rank Math';
            case 'yoast':
                return 'Yoast SEO';
            case 'seopress':
                return 'SEOPress';
            case 'aioseo':
                return 'All in One SEO';
            case 'core':
                return __('the WordPress sitemap', 'megop-link-nurse');
        }
        return '';
    }

    /**
     * Where the sitemap index lives.
     *
     * Each generator answers for itself where it can; the rest are the
     * addresses those plugins have shipped for years. A site that has moved
     * its sitemap somewhere unusual can say so through the filter.
     */
    public static function index_url() {
        $provider = self::provider();
        $url      = '';

        if ($provider === 'rankmath' && is_callable(array('RankMath\Sitemap\Router', 'get_base_url'))) {
            $url = (string) call_user_func(array('RankMath\Sitemap\Router', 'get_base_url'), 'sitemap_index.xml');
        } elseif ($provider === 'yoast') {
            $url = home_url('/sitemap_index.xml');
        } elseif ($provider === 'seopress' || $provider === 'aioseo') {
            $url = home_url('/sitemap.xml');
        } elseif ($provider === 'core' && function_exists('get_sitemap_url')) {
            $url = (string) get_sitemap_url('index');
        }

        /**
         * Filters the sitemap address the refresh button reads back.
         *
         * @param string $url      The address worked out for this site.
         * @param string $provider The generator that was detected.
         */
        $url = apply_filters('megolinu_sitemap_index_url', $url, $provider);

        return esc_url_raw((string) $url);
    }

    /** Clear step. Returns whether anything was actually cleared. */
    private static function clear($provider) {
        $cleared = false;

        if ($provider === 'rankmath') {
            if (is_callable(array('RankMath\Sitemap\Cache', 'invalidate_storage'))) {
                call_user_func(array('RankMath\Sitemap\Cache', 'invalidate_storage'));
                $cleared = true;
            }
            if (is_callable(array('RankMath\Sitemap\Cache_Watcher', 'clear'))) {
                call_user_func(array('RankMath\Sitemap\Cache_Watcher', 'clear'));
                $cleared = true;
            }
        } elseif ($provider === 'yoast') {
            if (is_callable(array('WPSEO_Sitemaps_Cache', 'clear'))) {
                call_user_func(array('WPSEO_Sitemaps_Cache', 'clear'));
                $cleared = true;
            }
        } elseif ($provider === 'aioseo' && function_exists('aioseo')) {
            $aioseo = aioseo();
            if (isset($aioseo->core->cache) && method_exists($aioseo->core->cache, 'clearPrefix')) {
                $aioseo->core->cache->clearPrefix('aioseo_sitemap');
                $cleared = true;
            }
        }

        /**
         * Fires after the sitemap cache has been cleared.
         *
         * A generator this plugin does not know about can clear itself here.
         *
         * @param string $provider The generator that was detected.
         */
        do_action('megolinu_sitemap_cleared', $provider);

        return $cleared;
    }

    /** One HTTP read, as a crawler would do it. */
    private static function fetch($url, &$error) {
        $error = '';

        $response = wp_remote_get($url, array(
            'timeout'     => 15,
            'redirection' => 3,
            'headers'     => array('Accept' => 'application/xml, text/xml;q=0.9, */*;q=0.5'),
            'user-agent'  => 'Megop Link Nurse/' . MEGOLINU_VERSION . '; ' . home_url('/'),
        ));

        if (is_wp_error($response)) {
            $error = $response->get_error_message();
            return '';
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            /* translators: %d: the HTTP status code the sitemap answered with. */
            $error = sprintf(__('the address answered with status %d', 'megop-link-nurse'), $code);
            return '';
        }

        return (string) wp_remote_retrieve_body($response);
    }

    /** The <loc> addresses inside a sitemap index. */
    private static function locations($xml) {
        $found = array();

        if (preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $xml, $matches)) {
            foreach ($matches[1] as $raw) {
                $one = esc_url_raw(wp_specialchars_decode($raw, ENT_QUOTES));
                if ($one !== '') {
                    $found[] = $one;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /** How many pages one sitemap file lists. */
    private static function count_urls($xml) {
        return (int) preg_match_all('#<url\b[^>]*>#i', $xml, $ignored);
    }

    /**
     * Warm step.
     *
     * A single-file sitemap is its own answer and is counted where it stands.
     * An index is a list of files that do not exist until someone asks for
     * them, so each one is asked for - up to the budget, after which the rest
     * are left to rebuild on their first real request and the reader is told
     * so rather than being shown a number that looks complete.
     */
    private static function warm($index_url) {
        $result = array(
            'sitemaps' => 0,
            'read'     => 0,
            'urls'     => 0,
            'partial'  => false,
            'error'    => '',
        );

        if ($index_url === '') {
            $result['error'] = __('no sitemap address could be worked out for this site', 'megop-link-nurse');
            return $result;
        }

        $started = microtime(true);
        $error   = '';
        $body    = self::fetch($index_url, $error);

        if ($error !== '') {
            $result['error'] = $error;
            return $result;
        }

        if (stripos($body, '<sitemapindex') === false) {
            $result['sitemaps'] = 1;
            $result['read']     = 1;
            $result['urls']     = self::count_urls($body);
            return $result;
        }

        $host     = wp_parse_url(home_url(), PHP_URL_HOST);
        $children = array();
        foreach (self::locations($body) as $one) {
            if ($one === $index_url) {
                continue;
            }
            if (wp_parse_url($one, PHP_URL_HOST) !== $host) {
                continue;
            }
            $children[] = $one;
        }

        $result['sitemaps'] = count($children);

        foreach ($children as $one) {
            if ($result['read'] >= self::MAX_CHILDREN || (microtime(true) - $started) > self::BUDGET) {
                $result['partial'] = true;
                break;
            }
            $result['read']++;

            $child_error = '';
            $child       = self::fetch($one, $child_error);
            if ($child_error !== '') {
                // One unreadable child is a fact about that file, not a failed
                // run: the other twelve were still rebuilt.
                continue;
            }
            $result['urls'] += self::count_urls($child);
        }

        return $result;
    }

    /** Clear, then warm, then say what happened. */
    public static function refresh() {
        $provider = self::provider();

        if ($provider === '') {
            return array(
                'ok'      => false,
                'message' => __('No sitemap was found on this site, so there is nothing to refresh.', 'megop-link-nurse'),
            );
        }

        $cleared = self::clear($provider);
        $url     = self::index_url();
        $result  = self::warm($url);

        $result['ok']       = ($result['error'] === '');
        $result['provider'] = self::provider_label($provider);
        $result['cleared']  = $cleared;
        $result['url']      = $url;
        $result['message']  = self::message($result);

        return $result;
    }

    /** The one sentence the button prints beside itself. */
    private static function message($result) {
        if (!empty($result['error'])) {
            /* translators: %s: the reason the sitemap could not be read, in lower case. */
            $template = __('The cache was cleared, but the sitemap could not be read back: %s.', 'megop-link-nurse');
            return sprintf($template, $result['error']);
        }

        $urls = number_format_i18n((int) $result['urls']);

        if (!empty($result['partial'])) {
            /* translators: 1: child sitemaps rebuilt so far, 2: child sitemaps in total, 3: URLs counted so far. */
            $template = __('%1$d of %2$d sitemaps rebuilt, %3$s URLs so far. The rest rebuild when they are next requested.', 'megop-link-nurse');
            return sprintf($template, (int) $result['read'], (int) $result['sitemaps'], $urls);
        }

        /* translators: 1: number of sitemaps rebuilt, 2: number of URLs they list. */
        $template = _n(
            '%1$d sitemap rebuilt, %2$s URLs.',
            '%1$d sitemaps rebuilt, %2$s URLs.',
            (int) $result['sitemaps'],
            'megop-link-nurse'
        );

        return sprintf($template, (int) $result['sitemaps'], $urls);
    }
}
