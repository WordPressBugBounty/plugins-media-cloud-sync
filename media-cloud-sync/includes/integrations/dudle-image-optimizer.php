<?php
namespace Dudlewebs\WPMCS;

defined('ABSPATH') || exit;

/**
 * Dudle Image Optimizer compatibility.
 *
 * - New uploads are offloaded once, after the optimizer has finished (originals if it skipped).
 * - Its copies (WebP, AVIF…) are uploaded and tracked as `{size}-{format}` entries in the item's
 *   extra sizes, so URL rewriting, cloud deletion and "remove from server" cover them.
 * - Files the optimizer changes later (bulk, restore, re-crop) are uploaded again; sizes it deletes leave the bucket.
 * - Images removed from the server are copied back before a run, and removed again after it.
 * - Its backup of the full file goes to the bucket too (and leaves the server), so restores still work.
 * - Old files Pro's PNG to JPEG keeps stay in the bucket as `dudleio-kept-*` entries until it lets them go.
 * - The duplicates scan reads offloaded images through the stream wrapper (so does Pro's AI alt text, any size); missing width/height come from metadata.
 *
 * Uses only the optimizer's public hooks and classes (`dudleio_*`, `\Dudlewebs\DIO\Stats`, `\Dudlewebs\DIO\Copies`, `\Dudlewebs\DIO\Backup`).
 *
 * @since 1.5.2
 */
class DudleImageOptimizer {
    protected static $instance = null;

    // After this long in the optimizer's queue (e.g. WP-Cron not running), offload without waiting.
    const WAIT_LIMIT = 15 * MINUTE_IN_SECONDS;
    // Set on an image this plugin held back for the optimizer, so its first upload follows the optimization.
    const WAITING_META = '_wpmcs_waiting_for_optimizer';
    // Extra-size entry of the optimizer's backup of the full file.
    const BACKUP = 'dudleio-original';
    // Extra-size entries (prefix + md5 of the path) of old files Pro's PNG to JPEG keeps: links still point at them, or outside links may.
    const KEPT       = 'dudleio-kept-';
    const KEPT_META  = '_dudleio_pro_png_kept';
    const LINKS_META = '_dudleio_pro_png_links';

    private $pending    = []; // id => paths the optimizer changed
    private $restored   = []; // ids whose files were put back on this server for the optimizer
    private $running    = []; // ids the optimizer is working on in this request
    private $uploaded   = [];
    private $persisting = false;
    private $pairs      = []; // per request: "id|formats" => copy_pairs()
    private $kept_dirty = []; // ids whose kept old files changed

    public static function is_installed() {
        return class_exists('\Dudlewebs\DIO\Stats') && class_exists('\Dudlewebs\DIO\Copies') && class_exists('\Dudlewebs\DIO\Backup');
    }

    protected function __construct() {
        add_filter('wpmcs_wait_for_generate_attachment_metadata', [$this, 'wait_for_optimizer'], 10, 3);

        add_action('dudleio_optimized', [$this, 'queue_held'], 10, 1);
        add_action('dudleio_files_changed', [$this, 'queue_sync'], 10, 2);
        add_action('dudleio_prepare_files', [$this, 'prepare_files'], 10, 1);
        add_filter('dudleio_can_restore', [$this, 'can_restore'], 10, 2);
        add_filter('dudleio_original_url', [$this, 'original_url'], 10, 2);

        add_filter('wpmcs_pre_update_item_additional_files_to_remove_from_server', [$this, 'upload_copies'], 8, 5);
        add_action('wpmcs_post_update_item', [$this, 'track_copies'], 10, 3);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, [$this, 'kept_changed'], 10, 3);
        }

        add_filter('dudleio_planner_local_url', [$this, 'planner_local_url']);
        add_filter('dudleio_readable_file', [$this, 'readable_file'], 10, 2);
        add_filter('dudleio_image_size', [$this, 'image_size'], 10, 2);

        // WebP/AVIF delivery by URL rewrite: MCS builds the cloud URLs, so it points them at the copies.
        add_filter('wpmcs_item_url', [$this, 'copy_url'], 10, 4);
        add_filter('wp_calculate_image_srcset', [$this, 'srcset_sources'], 9, 5);
        // <picture> delivery: the optimizer asks for copies of URLs that aren't local uploads.
        add_filter('dudleio_copy_url', [$this, 'picture_copy'], 10, 4);
        foreach (['the_content', 'the_excerpt', 'widget_block_content', 'widget_text_content'] as $hook) {
            add_filter($hook, [$this, 'content_copies'], 15);
        }
    }

    // The optimizer's local copy URLs (srcset at 5) back to their sources, so MCS (10) matches each size and serves its tracked copy.
    public function srcset_sources($sources, $size_array = [], $image_src = '', $image_meta = [], $attachment_id = 0) {
        $attachment_id = (int) $attachment_id;
        if (!is_array($sources) || !$attachment_id || !Utils::should_serve_from_cloud($attachment_id)) {
            return $sources;
        }
        $item = Item::instance()->get($attachment_id, 'media_library');
        if (Utils::is_empty($item)) {
            return $sources;
        }

        // Only files MCS serves from the cloud; the rest keep the optimizer's local copy.
        $offloaded = array_flip(array_map('wp_basename', $this->source_paths($item)));
        foreach ($sources as $width => $source) {
            if (empty($source['url'])) {
                continue;
            }
            $original = \Dudlewebs\DIO\Copies::source_url($source['url']);
            if ($original !== $source['url'] && isset($offloaded[wp_basename($original)])) {
                $sources[$width]['url'] = $original;
            }
        }
        return $sources;
    }

    /**
     * Points <img> tags at the copies after core adds srcset (12); the early content pass keeps the
     * original format there, or core can't match the src to a size.
     */
    public function content_copies($html) {
        if (!is_string($html) || stripos($html, 'wp-image-') === false || !$this->rewrite_formats()) {
            return $html;
        }
        return preg_replace_callback('/<img\b[^>]*\bwp-image-(\d+)\b[^>]*>/i', function ($m) {
            $pairs = $this->cached_pairs((int) $m[1], $this->rewrite_formats());
            return $pairs ? strtr($m[0], $pairs) : $m[0];
        }, $html);
    }

    public function picture_copy($copy, $url, $format, $attachment_id = 0) {
        if ($copy || !$attachment_id) {
            return $copy;
        }
        $id = (int) $attachment_id;
        // The <img> may already show another format's copy (rewrite delivery): look up by its source.
        foreach (array_keys(\Dudlewebs\DIO\Copies::formats()) as $other) {
            $source = $other !== $format ? array_search($url, $this->cached_pairs($id, [$other]), true) : false;
            if ($source !== false) {
                $url = $source;
                break;
            }
        }
        return $this->cached_pairs($id, [$format])[$url] ?? $copy;
    }

    private function cached_pairs($attachment_id, array $formats) {
        $key = $attachment_id . '|' . implode(',', $formats);
        if (!isset($this->pairs[$key])) {
            $this->pairs[$key] = $this->copy_pairs($attachment_id, $formats);
        }
        return $this->pairs[$key];
    }

    /**
     * The tracked copy's cloud URL for a size when the optimizer serves that format by URL rewrite.
     * Works from the tracked copies, so it holds once local files are removed.
     */
    public function copy_url($url, $source_id, $size, $source_type = 'media_library') {
        // The early content pass (before core's srcset) keeps the original; content_copies() follows.
        if ($source_type !== 'media_library' || $size === 'original' || $this->is_extra($size) || doing_action('the_post') || doing_filter('content_pagination')) {
            return $url;
        }

        $formats = $this->rewrite_formats();
        if (!$formats) {
            return $url;
        }

        $sizes = (array) (Item::instance()->get_extras($source_id, false, $source_type)['sizes'] ?? []);
        foreach ($formats as $format) {
            if (!empty($sizes["{$size}-{$format}"]['key'])) {
                $copy = Item::instance()->get_url($source_id, "{$size}-{$format}", $source_type);
                return $copy ?: $url;
            }
        }
        return $url;
    }

    /**
     * Holds a new upload while the optimizer has it queued (fresh queue only).
     */
    public function wait_for_optimizer($wait, $attachment_id = 0, $attachment_meta = []) {
        if ($wait || !$attachment_id) {
            return $wait;
        }

        // Mid-run metadata writes (e.g. a forced re-optimize rebuilding sizes) wait for the run to finish.
        $data = \Dudlewebs\DIO\Stats::get((int) $attachment_id);
        $fresh = ($data['status'] ?? '') === 'queued' && time() - (int) ($data['queued_at'] ?? 0) < self::WAIT_LIMIT;
        if (!$fresh && !isset($this->running[(int) $attachment_id])) {
            return $wait;
        }

        update_post_meta((int) $attachment_id, self::WAITING_META, 1);
        return true;
    }

    // A finished run releases an image held back for it; changed files come through queue_sync.
    public function queue_held($attachment_id) {
        unset($this->running[(int) $attachment_id]);
        if (get_post_meta((int) $attachment_id, self::WAITING_META, true)) {
            $this->queue_sync($attachment_id);
        }
    }

    // One sync per image per request, after the optimizer's own metadata writes.
    public function queue_sync($attachment_id, $paths = []) {
        $attachment_id = (int) $attachment_id;
        unset($this->running[$attachment_id]);
        if (!$attachment_id) {
            return;
        }
        if (!$this->pending) {
            add_action('shutdown', [$this, 'run_sync']);
        }
        $this->pending[$attachment_id] = array_merge($this->pending[$attachment_id] ?? [], array_map('strval', (array) $paths));
    }

    // Puts an offloaded image's files back on this server before the optimizer reads them.
    public function prepare_files($attachment_id) {
        $attachment_id = (int) $attachment_id;
        if (!$attachment_id || isset($this->restored[$attachment_id])) {
            return;
        }
        $item = Item::instance()->get($attachment_id, 'media_library');
        if (Utils::is_empty($item) || empty($item['source_path'])) {
            return;
        }
        if (!$this->running) {
            add_action('shutdown', [$this, 'release_running'], 5);
        }
        $this->running[$attachment_id] = true;

        $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
        $missing = !file_exists($basedir . $item['source_path'])
            || (!empty($item['original_source_path']) && !file_exists($basedir . $item['original_source_path']));
        // A renamed image (e.g. a converted PNG) keeps its old file's original in the backup item.
        $extras   = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
        $previous = !empty($extras['backup']) ? (array) Utils::maybe_unserialize($extras['backup']) : [];
        $prev_ex  = !empty($previous['extra']) ? Utils::maybe_unserialize($previous['extra']) : [];
        $prev_org = $prev_ex['sizes'][self::BACKUP] ?? [];
        $prev_org = !empty($prev_org['key']) && !empty($prev_org['source_path']) && !file_exists($basedir . $prev_org['source_path']) ? $prev_org : [];
        if (!$missing && !$prev_org) {
            return;
        }

        if ($missing) {
            Item::instance()->moveToServerByItem($item, 'full', true);
        }
        if ($prev_org) {
            Item::instance()->moveToServerByItem($previous + ['source_id' => $attachment_id], self::BACKUP);
        }
        if (!$this->restored) {
            add_action('shutdown', [$this, 'remove_restored'], 20);
        }
        $this->restored[$attachment_id] = true;
    }

    // An original moved to the bucket still counts: prepare_files() puts it back before a restore.
    public function can_restore($can, $attachment_id = 0) {
        if ($can || !$attachment_id) {
            return $can;
        }
        $item = Item::instance()->get((int) $attachment_id, 'media_library');
        if (Utils::is_empty($item)) {
            return $can;
        }
        $extras = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
        return !empty($extras['sizes'][self::BACKUP]['key']) || !empty($item['original_key']);
    }

    // "View original" for an original that is only in the bucket.
    public function original_url($url, $attachment_id = 0) {
        if ($url !== '' || !$attachment_id) {
            return $url;
        }
        $item = Item::instance();
        return (string) ($item->get_url((int) $attachment_id, self::BACKUP, 'media_library') ?: $item->get_url((int) $attachment_id, 'original', 'media_library') ?: '');
    }

    // Runs that ended without a result hook (nothing changed) release what they held.
    public function release_running() {
        foreach (array_keys($this->running) as $attachment_id) {
            $this->queue_held($attachment_id);
        }
    }

    // Files put back for a run that changed nothing go again ("remove from server"); synced ones went with the upload.
    public function remove_restored() {
        foreach (array_keys($this->restored) as $attachment_id) {
            Item::instance()->may_be_delete_server_files_by_id($attachment_id, 'media_library', true, true);
        }
        $this->restored = [];
    }

    /**
     * Uploads images the optimizer finished or changed: the first upload for images held back,
     * a full re-upload for offloaded ones (same file names, so it must be forced).
     */
    public function run_sync() {
        foreach ($this->pending as $attachment_id => $paths) {
            $waited = (bool) get_post_meta($attachment_id, self::WAITING_META, true);
            $item   = Item::instance()->get($attachment_id, 'media_library');
            // Images never offloaded (and not held back) stay as they are; the bulk sync handles them.
            if (get_post_type($attachment_id) !== 'attachment' || (!$waited && Utils::is_empty($item))) {
                continue;
            }
            delete_post_meta($attachment_id, self::WAITING_META);
            unset($this->restored[$attachment_id]);
            $extras = Utils::is_empty($item) || empty($item['extra']) ? [] : Utils::maybe_unserialize($item['extra']);
            $before = is_array($extras) ? (array) ($extras['sizes'] ?? []) : [];

            add_filter('wpmcs_do_reupload_media', '__return_true', 10, 3);
            // Sizes the optimizer deleted on purpose aren't "still being made".
            add_filter('intermediate_image_sizes_advanced', [$this, 'existing_sizes'], 999, 2);
            do_action('wpmcs_do_update_attachment_metadata', false, $attachment_id);
            remove_filter('intermediate_image_sizes_advanced', [$this, 'existing_sizes'], 999);
            remove_filter('wpmcs_do_reupload_media', '__return_true', 10);

            $this->prune_sizes($attachment_id, $before, $paths);
        }
        $this->pending = [];
    }

    // Registered sizes, limited to the ones the image has.
    public function existing_sizes($sizes, $meta = []) {
        return is_array($meta) && isset($meta['sizes']) ? array_intersect_key((array) $sizes, (array) $meta['sizes']) : $sizes;
    }

    /**
     * Drops sizes whose files the optimizer deleted or renamed: the entry when the size is gone, and the old cloud object.
     */
    private function prune_sizes($attachment_id, array $before, array $changed) {
        if (!$before || !$changed) {
            return;
        }
        $item = Item::instance()->get($attachment_id, 'media_library');
        if (Utils::is_empty($item)) {
            return;
        }

        $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
        $changed = array_flip($changed);
        $live    = (array) (wp_get_attachment_metadata($attachment_id)['sizes'] ?? []);
        $extras  = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
        $extras  = is_array($extras) ? $extras : [];
        $sizes   = (array) ($extras['sizes'] ?? []);
        $stale   = [];

        foreach ($before as $name => $old) {
            if ($this->is_extra($name) || empty($old['key']) || empty($old['source_path']) || !isset($changed[$basedir . $old['source_path']])) {
                continue;
            }
            if (!isset($live[$name])) {
                unset($sizes[$name]);
                $stale[] = $old['key'];
            } elseif (($sizes[$name]['key'] ?? '') !== $old['key']) {
                $stale[] = $old['key'];
            }
        }

        // Keys the item or its backup (e.g. a PNG conversion's) still use stay.
        $keep = $this->item_keys(['extra' => ['sizes' => $sizes]] + $item);
        if (!empty($extras['backup'])) {
            $keep = array_merge($keep, $this->item_keys((array) Utils::maybe_unserialize($extras['backup'])));
        }
        $stale = array_values(array_diff($stale, $keep));
        if ($stale) {
            Item::instance()->delete_cloud_files_by_keys($stale);
        }
        if ($sizes === (array) ($extras['sizes'] ?? [])) {
            return;
        }
        $extras['sizes']  = $sizes;
        $this->persisting = true;
        try {
            Item::instance()->update($attachment_id, ['extra' => Utils::maybe_serialize($extras)], 'media_library');
        } finally {
            $this->persisting = false;
        }
    }

    // Cloud keys of an item's main file, original and sizes.
    private function item_keys(array $item) {
        $extras = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
        $sizes  = is_array($extras) ? (array) ($extras['sizes'] ?? []) : [];
        return array_filter(array_merge([$item['key'] ?? '', $item['original_key'] ?? ''], array_column($sizes, 'key')));
    }

    /**
     * Uploads the optimizer's local copies of the item's files, and lets "remove from server" take them.
     */
    public function upload_copies($files_to_remove, $source_id, $new_item, $old_item = [], $source_type = 'media_library') {
        if ($this->persisting || $source_type !== 'media_library' || !Utils::is_ok_to_upload($source_id)) {
            return $files_to_remove;
        }

        $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
        $extras  = !empty($new_item['extra']) ? Utils::maybe_unserialize($new_item['extra']) : [];
        $prefix  = $extras['prefix'] ?? '';
        $private = !empty($new_item['is_private']);

        foreach ($this->source_paths($new_item) as $size_name => $relative_path) {
            foreach (array_keys(\Dudlewebs\DIO\Copies::formats()) as $format) {
                $copy = \Dudlewebs\DIO\Copies::find($basedir . $relative_path, $format);
                if (!$copy) {
                    continue;
                }
                $copy_relative = ltrim(substr($copy, strlen($basedir)), '/');
                $uploaded      = Service::instance()->uploadSingle($copy, $copy_relative, $prefix, $private);
                if (empty($uploaded['success']) || empty($uploaded['key'])) {
                    Logger::instance()->add_log('sync_to_cloud', $source_id, $source_type, [
                        /* translators: %s: file path in the uploads folder */
                        'message' => sprintf(__('Could not upload the optimized copy %s.', 'media-cloud-sync'), $copy_relative),
                        'code'    => 500,
                    ]);
                    continue;
                }
                $this->uploaded[$source_id]["{$size_name}-{$format}"] = [
                    'source_path' => $copy_relative,
                    'key'         => $uploaded['key'],
                    'url'         => Service::instance()->get_url($uploaded['key']),
                ];
                $files_to_remove[] = $copy_relative;
            }
        }

        // Kept old files stay in the bucket under the keys they had; ones only on this server go up.
        $known = $this->bucket_files($old_item) + $this->bucket_files($new_item);
        foreach ($this->kept_paths($source_id) as $relative) {
            $name  = self::KEPT . md5($relative);
            $local = file_exists($basedir . $relative);
            if (empty($extras['sizes'][$name]['key'])) {
                if (isset($known[$relative])) {
                    $this->uploaded[$source_id][$name] = array_intersect_key($known[$relative], array_flip(['source_path', 'key', 'url']));
                } elseif ($local) {
                    $uploaded = Service::instance()->uploadSingle($basedir . $relative, $relative, $prefix, $private);
                    if (empty($uploaded['success']) || empty($uploaded['key'])) {
                        continue;
                    }
                    $this->uploaded[$source_id][$name] = ['source_path' => $relative, 'key' => $uploaded['key'], 'url' => Service::instance()->get_url($uploaded['key'])];
                } else {
                    continue;
                }
            }
            if ($local) {
                $files_to_remove[] = $relative;
            }
        }

        // The optimizer's backup never changes once made: uploaded once, then left to "remove from server".
        $backup = !empty($new_item['source_path']) ? \Dudlewebs\DIO\Backup::path_for($basedir . $new_item['source_path']) : null;
        if ($backup && file_exists($backup)) {
            $backup_relative = ltrim(substr($backup, strlen($basedir)), '/');
            $tracked         = (array) ($extras['sizes'][self::BACKUP] ?? []);
            if (empty($tracked['key']) || ($tracked['source_path'] ?? '') !== $backup_relative) {
                $uploaded = Service::instance()->uploadSingle($backup, $backup_relative, $prefix, $private);
                if (empty($uploaded['success']) || empty($uploaded['key'])) {
                    Logger::instance()->add_log('sync_to_cloud', $source_id, $source_type, [
                        /* translators: %s: file path in the uploads folder */
                        'message' => sprintf(__('Could not upload the original kept by the image optimizer, %s.', 'media-cloud-sync'), $backup_relative),
                        'code'    => 500,
                    ]);
                    return $files_to_remove;
                }
                $this->uploaded[$source_id][self::BACKUP] = [
                    'source_path' => $backup_relative,
                    'key'         => $uploaded['key'],
                    'url'         => Service::instance()->get_url($uploaded['key']),
                ];
            }
            $files_to_remove[] = $backup_relative;
        }

        return $files_to_remove;
    }

    /**
     * Records uploaded copies in the item's extra sizes, and drops (and deletes from the bucket)
     * copies the optimizer no longer has, e.g. after a restore.
     */
    public function track_copies($source_id, $data, $source_type = 'media_library') {
        if ($this->persisting || $source_type !== 'media_library') {
            return;
        }
        $item = Item::instance()->get($source_id, $source_type);
        if (Utils::is_empty($item)) {
            return;
        }

        $extras    = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
        $old_sizes = (array) ($extras['sizes'] ?? []);
        $new_sizes = array_merge($old_sizes, $this->uploaded[$source_id] ?? []);
        unset($this->uploaded[$source_id]);

        // The optimizer's stats say which copies exist, even once local files are removed.
        $files = (array) (\Dudlewebs\DIO\Stats::get($source_id)['files'] ?? []);
        $stale   = [];
        $local   = [];
        $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
        foreach ($new_sizes as $name => $size) {
            $format = $this->copy_format($name);
            if (!$format) {
                continue;
            }
            $real = substr($name, 0, -strlen($format) - 1);
            if (empty($files[$real][$format])) {
                if (!empty($size['key'])) {
                    $stale[] = $size['key'];
                }
                if (!empty($size['source_path'])) {
                    $local[] = $basedir . $size['source_path'];
                }
                unset($new_sizes[$name]);
            }
        }
        // The backup goes once the optimizer no longer keeps one (a restore used it).
        if (isset($new_sizes[self::BACKUP]) && empty(\Dudlewebs\DIO\Stats::get($source_id)['backup'])) {
            if (!empty($new_sizes[self::BACKUP]['key'])) {
                $stale[] = $new_sizes[self::BACKUP]['key'];
            }
            unset($new_sizes[self::BACKUP]);
        }
        // Kept old files: ones the record already has in the bucket are tracked; ones Pro let go are dropped.
        $kept  = $this->kept_paths($source_id);
        $known = $this->bucket_files($item);
        foreach ($kept as $relative) {
            if (empty($new_sizes[self::KEPT . md5($relative)]) && isset($known[$relative])) {
                $new_sizes[self::KEPT . md5($relative)] = array_intersect_key($known[$relative], array_flip(['source_path', 'key', 'url']));
            }
        }
        $kept_names = array_map(static fn ($relative) => self::KEPT . md5($relative), $kept);
        foreach ($new_sizes as $name => $size) {
            if (strpos($name, self::KEPT) === 0 && !in_array($name, $kept_names, true)) {
                if (!empty($size['key'])) {
                    $stale[] = $size['key'];
                }
                unset($new_sizes[$name]);
            }
        }
        // Keys the record still uses under another entry (same file names) stay.
        $extras['sizes'] = $new_sizes;
        $stale           = array_diff($stale, Item::instance()->get_cloud_keys(['extra' => Utils::maybe_serialize($extras)] + $item));
        if ($stale) {
            Item::instance()->delete_cloud_files_by_keys($stale);
        }
        // Copied back with the item but no longer tracked, so "remove from server" won't find them.
        Item::instance()->may_be_delete_server_files_by_source_paths($local);

        if ($new_sizes === $old_sizes) {
            return;
        }
        $extras['sizes'] = $new_sizes;
        $this->persisting = true;
        try {
            Item::instance()->update($source_id, ['extra' => Utils::maybe_serialize($extras)], $source_type);
        } finally {
            $this->persisting = false;
        }
    }

    /**
     * Size Planner: bucket/CDN URLs back to local uploads URLs (keys end with the uploads-relative path).
     */
    public function planner_local_url($url) {
        $host   = wp_parse_url($url, PHP_URL_HOST);
        $origin = static fn ($u) => wp_parse_url($u, PHP_URL_HOST) . ':' . wp_parse_url($u, PHP_URL_PORT);
        if (!$host || $origin($url) === $origin(home_url())) {
            return $url;
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $tail = preg_match('#(\d{4}/\d{2}/[^/]+)$#', $path, $m) ? $m[1] : wp_basename($path);

        return $tail ? untrailingslashit(wp_get_upload_dir()['baseurl']) . '/' . $tail : $url;
    }

    // An offloaded image's file read from the bucket through the read-only stream wrapper (e.g. the duplicates scan, AI alt text), never copied here.
    public function readable_file($file, $attachment_id = 0) {
        if (!$attachment_id || ($file && file_exists($file))) {
            return $file;
        }
        $item = Item::instance()->get((int) $attachment_id, 'media_library');
        if (Utils::is_empty($item) || empty($item['key'])) {
            return $file;
        }
        $stream = StreamWrapper::instance()->stream_wrapper_fallback('', $file, (int) $attachment_id, $item);
        if (!is_string($stream) || strpos($stream, StreamWrapper::PROTOCOL . '://') !== 0) {
            return $file;
        }
        // A size or copy: the same bucket, that file's key.
        $entry = $this->bucket_files($item)[_wp_relative_upload_path((string) $file)] ?? null;
        $root  = substr($stream, 0, (int) strpos($stream, '/', strlen(StreamWrapper::PROTOCOL) + 3) + 1);
        return $entry ? $root . $entry['key'] : $stream;
    }

    // Width and height of an offloaded content image (or its copy) from the attachment's metadata.
    public function image_size($size, $url) {
        if ($size) {
            return $size;
        }
        $baseurl  = Utils::remove_scheme(untrailingslashit(wp_get_upload_dir()['baseurl'])) . '/';
        $local    = Utils::remove_scheme((string) strtok($this->planner_local_url((string) $url), '?#'));
        $relative = strpos($local, $baseurl) === 0 ? rawurldecode(substr($local, strlen($baseurl))) : '';
        if ($relative === '') {
            return $size;
        }
        $stem  = preg_replace('/(-\d{1,4}x\d{1,4})?(\.[a-z0-9]+)+$/i', '', $relative);
        $items = Item::instance()->get_items_by_paths((array) Item::instance()->get_similar_files_by_path($stem));
        foreach ((array) $items as $row) {
            $item = Item::instance()->get((int) $row['source_id'], $row['source_type']);
            if (Utils::is_empty($item) || $row['source_type'] !== 'media_library') {
                continue;
            }
            $meta  = (array) wp_get_attachment_metadata((int) $row['source_id']);
            $dir   = trailingslashit(dirname((string) ($meta['file'] ?? '')));
            $match = ($meta['file'] ?? '') === $relative ? 'full' : null;
            foreach ((array) ($meta['sizes'] ?? []) as $name => $data) {
                if (!$match && $dir . ($data['file'] ?? '') === $relative) {
                    $match = $name;
                }
            }
            // A copy stands for the size it was made from.
            $extras = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
            foreach ((array) ($extras['sizes'] ?? []) as $name => $data) {
                $format = $this->copy_format($name);
                if (!$match && $format && ($data['source_path'] ?? '') === $relative) {
                    $match = substr($name, 0, -strlen($format) - 1);
                }
            }
            $dims = $match === 'full' ? $meta : ($match ? ($meta['sizes'][$match] ?? []) : []);
            if (!empty($dims['width']) && !empty($dims['height'])) {
                return [(int) $dims['width'], (int) $dims['height']];
            }
        }
        return $size;
    }

    // The item's main file and sizes, by name; copy entries excluded.
    private function source_paths($item) {
        $paths = [];
        if (!empty($item['source_path'])) {
            $paths['full'] = $item['source_path'];
        }
        $extras = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
        foreach ((array) ($extras['sizes'] ?? []) as $name => $size) {
            if (!empty($size['source_path']) && !$this->is_extra($name)) {
                $paths[$name] = $size['source_path'];
            }
        }
        return $paths;
    }

    private function rewrite_formats() {
        return class_exists('\Dudlewebs\DIO\Delivery') ? \Dudlewebs\DIO\Delivery::instance()->rewrite_formats() : [];
    }

    // Cloud URL of each of the image's files => its tracked copy's cloud URL, first of $formats that has one.
    private function copy_pairs($attachment_id, array $formats) {
        $sizes = (array) (Item::instance()->get_extras($attachment_id, false, 'media_library')['sizes'] ?? []);
        $names = array_merge(['full'], array_filter(array_keys($sizes), fn ($name) => !$this->is_extra($name)));
        $pairs = [];
        if (!$formats) {
            return $pairs;
        }

        remove_filter('wpmcs_item_url', [$this, 'copy_url'], 10);
        foreach ($names as $name) {
            foreach ($formats as $format) {
                if (empty($sizes["{$name}-{$format}"]['key'])) {
                    continue;
                }
                $source = Item::instance()->get_url($attachment_id, $name, 'media_library');
                $copy   = Item::instance()->get_url($attachment_id, "{$name}-{$format}", 'media_library');
                if ($source && $copy) {
                    $pairs[$source] = $copy;
                }
                break;
            }
        }
        add_filter('wpmcs_item_url', [$this, 'copy_url'], 10, 4);

        return $pairs;
    }

    // A tracked file that isn't one of the image's sizes: a copy, the optimizer's backup or a kept old file.
    private function is_extra($name) {
        return $name === self::BACKUP || strpos((string) $name, self::KEPT) === 0 || (bool) $this->copy_format($name);
    }

    // Upload-relative paths of the image's old files: kept, or waiting for their links to be updated.
    private function kept_paths($attachment_id) {
        $links = get_post_meta($attachment_id, self::LINKS_META, true);
        $paths = array_merge((array) get_post_meta($attachment_id, self::KEPT_META, true), is_array($links) ? (array) ($links['remove'] ?? []) : []);
        return array_values(array_unique(array_filter(array_map('strval', $paths))));
    }

    // Every file a record (and its backup) has in the bucket: upload-relative path => entry.
    private function bucket_files($item) {
        if (Utils::is_empty($item)) {
            return [];
        }
        $extras = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
        $files  = [];
        foreach ([['source_path', 'key'], ['original_source_path', 'original_key']] as [$path, $key]) {
            if (!empty($item[$path]) && !empty($item[$key])) {
                $files[$item[$path]] = ['source_path' => $item[$path], 'key' => $item[$key], 'url' => Service::instance()->get_url($item[$key])];
            }
        }
        foreach ((array) ($extras['sizes'] ?? []) as $size) {
            if (!empty($size['source_path']) && !empty($size['key'])) {
                $files[$size['source_path']] = $size + ['url' => Service::instance()->get_url($size['key'])];
            }
        }
        $backup = !empty($extras['backup']) ? (array) Utils::maybe_unserialize($extras['backup']) : [];
        return $files + $this->bucket_files($backup);
    }

    // Pro's kept old files changed (e.g. "Remove old files" cleared them): re-check the item once the request ends.
    public function kept_changed($meta_id, $object_id, $meta_key) {
        if ($meta_key !== self::KEPT_META && $meta_key !== self::LINKS_META) {
            return;
        }
        if (!$this->kept_dirty) {
            add_action('shutdown', [$this, 'sync_kept'], 15);
        }
        $this->kept_dirty[(int) $object_id] = true;
    }

    public function sync_kept() {
        foreach (array_keys($this->kept_dirty) as $attachment_id) {
            $this->track_copies($attachment_id, []);
        }
        $this->kept_dirty = [];
    }

    // "thumbnail-webp" -> "webp"; null for a real size.
    private function copy_format($name) {
        foreach (array_keys(\Dudlewebs\DIO\Copies::formats()) as $format) {
            if (substr((string) $name, -strlen($format) - 1) === '-' . $format) {
                return $format;
            }
        }
        return null;
    }

    public static function instance() {
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }
}
