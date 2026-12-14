<?php
namespace Dudlewebs\WPMCS;

defined('ABSPATH') || exit;

/**
 * Last-resort, read-only fallback for wpmcs_get_attached_file — every
 * specific integration (Compatibility, EWWW, Meta Slider, all priority 10)
 * runs first and wins if it matches; this only engages when nothing else
 * has already resolved a real local path.
 *
 * @since 1.4.3
 */
class StreamWrapper {
    private static $instance = null;
    const PROTOCOL = 'wpmcssw';
    private $registered = false;
    private $bucket_name = null;
    private $failed_bucket = null;
    // SDK wrapper class once activate() has registered it.
    private $active = false;

    public function __construct() {
        add_filter('wpmcs_get_attached_file', [$this, 'stream_wrapper_fallback'], 999, 4);
    }

    public function stream_wrapper_fallback($url, $file, $attachment_id, $item) {
        // Skip the filtered wp_get_upload_dir() call when $url is clearly still a cloud URL, not a local path.
        $looks_like_url = stripos((string) $url, 'http') === 0;
        if (!$looks_like_url) {
            $upload_basedir = trailingslashit(wp_get_upload_dir()['basedir']);
            if (strpos((string) $url, $upload_basedir) === 0 && file_exists($url)) {
                return $url;
            }
        }
        if (empty($item) || empty($item['key'])) {
            return $url;
        }
        // Lets an integration keep the local path it chose, e.g. one WordPress builds new file names from.
        if (!apply_filters('wpmcs_use_stream_wrapper', true, $url, $file, $attachment_id)) {
            return $url;
        }
        if ($this->register()) {
            // $url always resolves to the main file's URL regardless of which WP core hook fired; $file doesn't, so use it to detect an original-image request.
            $key = $item['key'];
            if (!empty($item['original_source_path']) && !empty($item['original_key'])
                && basename((string) $file) === basename($item['original_source_path'])) {
                $key = $item['original_key'];
            }
            return self::PROTOCOL . '://' . $this->bucket_name . '/' . $key;
        }
        // No disk-restore fallback here on purpose — that's what a dedicated integration is for.
        return $url;
    }

    private function register() {
        $bucket_name = Utils::get_credentials('bucketConfig')['bucket_name'] ?? null;
        if ($this->registered && $this->bucket_name === $bucket_name) {
            return true;
        }
        // Bucket-keyed failure memoization avoids re-attempting/re-logging on every call of a persistently broken setup.
        if ($this->failed_bucket === $bucket_name) {
            return false;
        }
        if (empty($bucket_name) || !Service::instance()->get_handler()) {
            return false;
        }
        // No keys, no client: keep the cloud URL rather than a path that can't be read.
        $config = (array) Utils::get_credentials('config');
        foreach (Service::get_required_config_keys(Utils::get_credentials('service')) as $key) {
            if (empty($config[$key])) {
                return false;
            }
        }
        // The stand-in needs no SDK; activate() swaps in the real wrapper on first read.
        if (in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::PROTOCOL);
        }
        stream_wrapper_register(self::PROTOCOL, LazyStreamWrapper::class);
        $this->registered  = true;
        $this->active      = false;
        $this->bucket_name = $bucket_name;
        return true;
    }

    /** Registers the SDK wrapper for the protocol (building the client); its class name, or false. */
    public function activate() {
        if ($this->active) {
            return $this->active;
        }
        $service = Utils::get_credentials('service');
        $client  = Service::instance()->get_active_client();
        if (empty($client)) {
            $this->failed_bucket = $this->bucket_name;
            return false;
        }
        // Branches on the credential value, not instanceof, to avoid force-loading the GCS SDK on non-GCS sites.
        $class = $service === 'gcloud' ? ReadOnlyGcsStreamWrapper::class : ReadOnlyS3StreamWrapper::class;

        try {
            // Unregister explicitly first — the two vendor register() methods aren't consistently idempotent.
            if (in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
                stream_wrapper_unregister(self::PROTOCOL);
            }
            $class::register($client, self::PROTOCOL);
        } catch (\Throwable $e) {
            // Must never propagate — this runs inside a filter WP core fires broadly.
            Logger::instance()->add_log('stream_wrapper_register_failed', 0, 'media_library', ['message' => $e->getMessage()]);
            $this->registered = false;
            $this->failed_bucket = $this->bucket_name;
            return false;
        }

        // Default context ensures unaware callers get seekable reads (needed by e.g. getimagesize()).
        stream_context_set_default([self::PROTOCOL => ['seekable' => true]]);

        $this->active = $class;
        $this->failed_bucket = null;
        return $class;
    }

    public static function instance() {
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }
}
