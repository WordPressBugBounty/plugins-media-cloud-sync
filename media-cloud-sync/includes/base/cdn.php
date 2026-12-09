<?php
namespace Dudlewebs\WPMCS;

defined('ABSPATH') || exit;

class Cdn {
    private static $instance = null;
    private $assets_url;
    private $version;
    private $token;

    /**
     * Admin constructor.
     * @since 1.0.0
     */
    public function __construct() {
        $this->assets_url   = WPMCS_ASSETS_URL;
        $this->version      = WPMCS_VERSION;
        $this->token        = WPMCS_TOKEN;

        // Initialize setup
        // $this->init();
    }
    /**
     * 
     * CDN url generate
     * @since 1.0.0
     *
     */
    public static function may_generate_cdn_url($url, $key) {
        $settings = Utils::get_settings();

        if (
            isset($settings['enable_cdn'], $settings['cdn_url']) &&
            $settings['enable_cdn'] && !empty($settings['cdn_url']) &&
            isset($url, $key) && !Utils::is_empty($url) && !Utils::is_empty($key)
        ) {
            $url_parts = explode($key, $url);
            if (!empty($url_parts[0])) {
                $cdn_url = self::base_url($settings);
                $new_url = str_replace(trailingslashit($url_parts[0]), trailingslashit($cdn_url), $url);
                $new_url = apply_filters('wpmcs_cdn_url', $new_url, $url, $cdn_url);
                return self::maybe_force_https(preg_replace('/([^:])(\/{2,})/', '$1/', $new_url), $settings); // remove double slashes
            }
        }

        return self::maybe_force_https($url, $settings);
    }


    /**
     * Is CDN URL ?
     * @since 1.3.6
     */
    public static function is_cdn_url($url) {
        $settings = Utils::get_settings();

        if (
            isset($settings['enable_cdn'], $settings['cdn_url']) &&
            $settings['enable_cdn'] && !empty($settings['cdn_url']) &&
            isset($url) && !Utils::is_empty($url)
        ) {
            $cdn_url = self::base_url($settings);
            return (strpos($url, $cdn_url . '/') !== false);
        }

        return false;
    }

   
    /**
     * Get the CDN domain.
     *
     * @since 1.3.6
     * @return string The CDN domain URL if enabled, otherwise an empty string.
     */
    public static function get_domain() {
        $settings = Utils::get_settings();

        if (
            isset($settings['enable_cdn'], $settings['cdn_url']) &&
            $settings['enable_cdn'] && !empty($settings['cdn_url'])
        ) {
            return self::base_url($settings);
        }

        return '';
    }

    
    // Force HTTPS (a common delivery option) upgrades any http:// media URL.
    private static function maybe_force_https($url, $settings) {
        return !empty($settings['force_https']) && is_string($url) ? preg_replace('#^http://#i', 'https://', $url) : $url;
    }

    // The custom domain as configured (https when it has no scheme); Force HTTPS makes it https.
    private static function base_url($settings) {
        $url  = trim((string) $settings['cdn_url']);
        $host = preg_replace('#^https?://#i', '', $url);
        $scheme = !empty($settings['force_https']) || !preg_match('#^http://#i', $url) ? 'https://' : 'http://';
        return $scheme . $host;
    }

    public static function instance(){
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }
}