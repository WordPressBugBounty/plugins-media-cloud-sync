<?php
namespace Dudlewebs\WPMCS;

defined('ABSPATH') || exit;

class Item {
    private static $instance = null;
    private $assets_url;
    private $version;
    private $token;

    protected $config;
    protected $bucketConfig;
    protected $settings;
    protected $credentials;
    protected $service;

    protected $bucket_name;
    protected $region = '';

    /**
     * Absolute paths restored from cloud (by any integration) pending removal
     * again — fed into the pre-update pipeline if a save happens this request,
     * with a shutdown fallback otherwise. See track_restored_for_cleanup().
     * @since 1.4.0
     */
    protected $pending_restored_files = [];
    protected $pending_cleanup_hooked = false;

    /**
     * Admin constructor.
     * @since 1.0.0
     */
    public function __construct() {
        $this->assets_url   = WPMCS_ASSETS_URL;
        $this->version      = WPMCS_VERSION;
        $this->token        = WPMCS_TOKEN;

        // Initialize setup
        $this->init();
    }

    /**
     * Initialize datas
     */
    public function init() {
        $this->settings     = Utils::get_settings();
        $this->credentials  = Utils::get_credentials();
        $this->config       = isset($this->credentials['config']) && !empty($this->credentials['config']) 
                                ? $this->credentials['config']
                                : [];
        $this->bucketConfig =  isset($this->credentials['bucketConfig']) && !empty($this->credentials['bucketConfig']) 
                                ? $this->credentials['bucketConfig']
                                : [];
        $this->service      =  isset($this->credentials['service']) && !empty($this->credentials['service']) 
                                ? $this->credentials['service']
                                : '';

        $this->bucket_name = isset($this->bucketConfig['bucket_name']) ? $this->bucketConfig['bucket_name'] : '';
        $this->region      = isset($this->config['region']) ? $this->config['region'] : '';
    }

    /**
     * Add Item In database
     * @since 1.0.0
     * @param
     */
    public function add(
        $source_id,
        $url,
        $key,
        $source_path,
        $original_source_path = '',
        $original_key = '',
        $meta = array(),
        $source_type = 'media_library',
        $is_private = 0
    ) {
        global $wpdb;
        $item_id = false;
        $data = array(
            'provider'      => $this->service,
            'region'        => $this->region,
            'storage'       => $this->bucket_name,
            'source_id'     => $source_id,
            'source_path'   => $source_path,
            'source_type'   => $source_type,
            'url'           => $url,
            'key'           => $key,
            'original_source_path' => $original_source_path,
            'original_key'  => $original_key,
            'is_private'    => $is_private,
            'extra'         => Utils::maybe_serialize($meta),
        );

        // Do some pre-update actions
        $this->pre_update_item($source_id, $data, [], $source_type);

        // Upsert instead of a plain insert — two independent triggers (this plugin's bulk
        // sync, WordPress's own metadata hook, Imagify's re-sync) can land on the same
        // attachment around the same time; this converges on one row instead of erroring.
        $table = Db::get_table_name();
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i
                (provider, region, storage, source_id, source_path, source_type, url, `key`, original_source_path, original_key, is_private, extra)
            VALUES (%s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %d, %s)
            ON DUPLICATE KEY UPDATE
                id = LAST_INSERT_ID(id),
                source_path = VALUES(source_path),
                url = VALUES(url),
                `key` = VALUES(`key`),
                original_source_path = VALUES(original_source_path),
                original_key = VALUES(original_key),
                is_private = VALUES(is_private),
                extra = VALUES(extra)",
            $table, $data['provider'], $data['region'], $data['storage'], $data['source_id'], $data['source_path'],
            $data['source_type'], $data['url'], $data['key'], $data['original_source_path'], $data['original_key'],
            $data['is_private'], $data['extra']
        ));

        if ($inserted !== false) {
            // rows_affected: 1 = new row, 2 = existing row updated. Capture before any
            // other query on $wpdb overwrites it.
            $is_new_row = (int) $wpdb->rows_affected === 1;

            $item_id = (int) $wpdb->insert_id;
            $data['id'] = $item_id;
            Integration::update_meta($source_id, 'item', $data, false, false, $source_type);
            Cache::update_item_cache($source_id.'_item_'.$source_type, $data);

            // Only count a genuinely new item, not a duplicate-collision update.
            if ($is_new_row) {
                Counter::add( 'uploaded', $source_type );
            }
        }

        // Do some post-update actions
        $this->post_update_item($source_id, $data, $source_type);

        return $item_id;
    }


    /**
     * Get Item From Db
     */
    public function get($source_id, $source_type = 'media_library') {
        global $wpdb;
        $item = Cache::get_item_cache($source_id.'_item_'.$source_type, false); 
        if($item === false) {
            $item = Integration::get_meta($source_id, 'item', false, false, false, $source_type);
            if($item == false){
                $item_table = Db::get_table_name();
                if(!empty($this->region)) {
                    $item = $wpdb->get_row($wpdb->prepare(
                        "SELECT * FROM %i WHERE source_id = %d AND source_type = %s AND provider = %s AND storage = %s AND region = %s",
                        $item_table, $source_id, $source_type, $this->service, $this->bucket_name, $this->region
                    ), ARRAY_A);
                } else {
                    $item = $wpdb->get_row($wpdb->prepare(
                        "SELECT * FROM %i WHERE source_id = %d AND source_type = %s AND provider = %s AND storage = %s",
                        $item_table, $source_id, $source_type, $this->service, $this->bucket_name
                    ), ARRAY_A);
                }

                if($wpdb->last_error || null === $item || !(isset($item) && !empty($item))) {
                    Cache::update_item_cache($source_id.'_item_'.$source_type, '');
                    return false;
                }

                Integration::update_meta($source_id, 'item', $item, false, false, $source_type);
            } 
            // Update cache
            Cache::update_item_cache($source_id.'_item_'.$source_type, $item == false ? '' : $item);
        }
        
        /**
         * Filter to modify item data when retrieved
         * @param array|false $item
         * @param int $source_id
         * @param string $source_type
         * @since 1.3.5
         */
        return apply_filters( 'wpmcs_get_item' , !empty($item) ? $item : false, $source_id, $source_type );
    }

    /**
     * Function to delete item from data base
     * @since 1.0.0
     */
    public function delete($source_id, $source_type = 'media_library'){
        global $wpdb;
        if (isset($source_id) && !Utils::is_empty($source_id)) {
            // Delete attachments by item from cloud
            $item = $this->get($source_id, $source_type);
            $this->delete_attachments_by_item($item);

            $where = array(
                'source_id' => $source_id, 
                'source_type' => $source_type, 
                'provider' => $this->service,
                'storage' => $this->bucket_name,
            );
            if(!empty($this->region)) {
                $where['region'] = $this->region;
            }
            $rows = $wpdb->delete( Db::get_table_name(), $where );
            if ($wpdb->last_error || false === $rows) {
                return false;
            }
            Integration::delete_meta($source_id, 'item', false, $source_type);
            Cache::delete_item_cache($source_id.'_item_'.$source_type);
            Counter::remove( 'uploaded', $source_type );

            // Remove logs by media ID & source type 
            Logger::instance()->remove_log_by_media_id($source_id, $source_type);

            return true;
        }
        return false;
    }


     /**
     * Function to update item in data base
     * @since 1.0.0
     * @param array|null $target_identity Optional ['provider'=>, 'storage'=>, 'region'=>] to
     *                                     move the row to a different connection's identity.
     *                                     The WHERE clause still uses this instance's own
     *                                     (source) binding to locate the row — only the SET
     *                                     values change. @since 1.4.0
     */
    public function update($source_id, $data, $source_type = 'media_library', $target_identity = null) {
        global $wpdb;
        if (isset($source_id) && !Utils::is_empty($source_id)) {
            $data['provider'] = $target_identity['provider'] ?? $this->service;
            $data['storage'] = $target_identity['storage'] ?? $this->bucket_name;
            $data['region'] = $target_identity['region'] ?? $this->region;

            $old_item = $this->get($source_id, $source_type);

            // update data from $old_item if not exists in $data
            if (isset($old_item) && !empty($old_item)) {
                foreach ($old_item as $key => $value) {
                    if (!isset($data[$key])) {
                        $data[$key] = $value;
                    }
                }
            }

            // Do some pre-update actions
            $this->pre_update_item($source_id, $data, $old_item, $source_type);

            // Moving to a different identity (e.g. bucket_to_bucket migration) can collide
            // with a stale row already sitting at that target identity — e.g. an interrupted
            // earlier migration attempt, or the same item independently tracked under a
            // connection this site used previously. uidx_item_source is UNIQUE on
            // (source_id, source_type, provider, storage, region), so the UPDATE below would
            // otherwise fail outright. The row being updated here is the current, live one;
            // a pre-existing row already at the target is stale by definition — clear it
            // first rather than letting the whole update silently fail.
            $is_identity_move = $target_identity !== null && (
                $data['provider'] !== $this->service ||
                $data['storage'] !== $this->bucket_name ||
                $data['region'] !== $this->region
            );
            if ($is_identity_move) {
                $target_where = array(
                    'source_id'   => $source_id,
                    'source_type' => $source_type,
                    'provider'    => $data['provider'],
                    'storage'     => $data['storage'],
                    'region'      => $data['region'],
                );
                $wpdb->delete(Db::get_table_name(), $target_where);
            }

            $where = array(
                'source_id'     => $source_id,
                'source_type'   => $source_type,
                'provider'      => $this->service,
                'storage'       => $this->bucket_name,
            );
            if(!empty($this->region)) {
                $where['region'] = $this->region;
            }
            $rows = $wpdb->update(Db::get_table_name(), $data, $where);
            if ($wpdb->last_error || false === $rows) {
                return false;
            }

            Integration::delete_meta($source_id, 'item', false, $source_type);
            Cache::delete_item_cache($source_id.'_item_'.$source_type);

            if ($target_identity === null) {
                // Reset cache — skipped when moving to a different identity: this instance's
                // get() would search under the now-stale source identity and cache a false
                // negative; the delete_item_cache() above is sufficient on its own there.
                $this->get($source_id, $source_type);
            }
            // Do some post-update actions
            $this->post_update_item($source_id, $data, $source_type);

            return true;
        }
        return false;
    }

    /**
     * Get extra values of item from database
     * @since 1.0.0
     * @param
     */
    public function get_extras($source_id, $field = false, $source_type = 'media_library'){
        $data = $this->get($source_id, $source_type); 
        if ($data) {
            if (isset($data['extra']) && !empty($data['extra'])) {

                if(!Utils::is_empty($field)) {
                    $extras = Utils::maybe_unserialize($data['extra']);
                    return isset($extras[$field]) && !empty($extras[$field]) ? $extras[$field] : false;
                }

                return Utils::maybe_unserialize($data['extra']);
            }
        }
        return false;
    }


    /**
     * Get column of item from database
     * @since 1.0.0
     * @param
     */
    public function get_field($source_id, $field, $source_type = 'media_library'){
        $data = $this->get($source_id, $source_type); 
        if ($data) {
            if (isset($data[$field]) && !empty($data[$field])) {
                return $data[$field];
            }
        }
        return false;
    }


    /**
     * Get backup values of item from database
     * @since 1.0.0
     * @param
     */
    public function get_backup($source_id, $source_type = 'media_library'){
        $data = $this->get_extras($source_id, false, $source_type);
        if ($data) {
            if (isset($data['backup']) && !empty($data['backup'])) {
                return Utils::maybe_unserialize($data['backup']);
            }
        }
        return false;
    }


    /**
     * Checking Item that is served by provider And Is rewrite URL is enabled
     * @since 1.0.0
     * @param
     */
    public function is_available_from_provider($attachment_id, $check_rewrite = true, $source_type = 'media_library') {
        $item = $this->get($attachment_id, $source_type);
        if(Utils::is_empty($item)) {
            return false;
        }

        if (
            $item['provider'] == $this->service && 
            $item['storage'] == $this->bucket_name && 
            $item['source_type'] == $source_type 
        ) {
            if(
                ($check_rewrite && (isset($this->settings['rewrite_url']) && $this->settings['rewrite_url'])) ||
                !$check_rewrite
            ) {
                if ($check_rewrite) {
                    return (bool) apply_filters('wpmcs_is_available_from_provider', true, $attachment_id, $source_type);
                }
                return true;
            }
        }
        return false;
    }

    /**
     * Get items by source paths
     *
     * @param array|string $paths
     * @param bool         $exact_match Kept for compatibility; paths always match exactly
     * @param bool         $first_only  Return only the first matched item
     *
     * @return array
     */
    public function get_items_by_paths( $paths, $exact_match = true, $first_only = false, $type = 'source' ) {
        global $wpdb;

        if ( ! is_array( $paths ) && is_string( $paths ) && ! empty( $paths ) ) {
            $paths = [ $paths ];
        }

        if ( Utils::is_empty( $paths ) ) {
            return [];
        }

        /**
         * Field => Index mapping
         * field_name => index_name
         */
        switch ( $type ) {
            case 'key':
                $fields = [
                    'key'          => 'uidx_key',
                    'original_key' => 'uidx_original_key',
                ];
                break;

            default:
                $fields = [
                    'source_path'          => 'uidx_source_path',
                    'original_source_path' => 'uidx_original_source_path',
                ];
                break;
        }

        if ( empty( $fields ) ) {
            return [];
        }

        // Normalize & deduplicate
        $paths = array_values( array_unique( $paths ) );

        $table   = Db::get_table_name();
        $columns = array_keys( $fields );
        $indexes = array_values( $fields );

        if ( ! empty( $this->region ) ) {
            $results = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT DISTINCT source_id, source_type FROM %i USE INDEX (%i, %i)
                    WHERE provider = %s AND storage = %s AND region = %s
                    AND ( %i IN (" . implode( ',', array_fill( 0, count( $paths ), '%s' ) ) . ")
                        OR %i IN (" . implode( ',', array_fill( 0, count( $paths ), '%s' ) ) . ") )",
                    array_merge(
                        [ $table, $indexes[0], $indexes[1], $this->service, $this->bucket_name, $this->region, $columns[0] ],
                        $paths,
                        [ $columns[1] ],
                        $paths
                    )
                ),
                ARRAY_A
            );
        } else {
            $results = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT DISTINCT source_id, source_type FROM %i USE INDEX (%i, %i)
                    WHERE provider = %s AND storage = %s
                    AND ( %i IN (" . implode( ',', array_fill( 0, count( $paths ), '%s' ) ) . ")
                        OR %i IN (" . implode( ',', array_fill( 0, count( $paths ), '%s' ) ) . ") )",
                    array_merge(
                        [ $table, $indexes[0], $indexes[1], $this->service, $this->bucket_name, $columns[0] ],
                        $paths,
                        [ $columns[1] ],
                        $paths
                    )
                ),
                ARRAY_A
            );
        }

        if ( $wpdb->last_error || empty( $results ) ) {
            return [];
        }

        // Lowest source_id first, as the old ORDER BY did.
        if ( $first_only ) {
            usort( $results, function ( $a, $b ) {
                return (int) $a['source_id'] <=> (int) $b['source_id'];
            } );
        }

        // Hydration
        if ( $first_only ) {
            return $this->get(
                (int) $results[0]['source_id'],
                $results[0]['source_type']
            );
        }

        $items = [];

        foreach ( $results as $row ) {
            $item = $this->get(
                (int) $row['source_id'],
                $row['source_type']
            );

            if ( ! Utils::is_empty( $item ) ) {
                $items[] = $item;
            }
        }

        return $items;
    }


    /**
     * Get similar existing files by source path prefix
     * Searches in source_path and original_source_path
     *
     * @since 1.0.0
     */
    public function get_similar_files_by_path( $path ) {
        global $wpdb;

        if ( Utils::is_empty( $path ) ) {
            return false;
        }

        $table = Db::get_table_name();
        $like  = $wpdb->esc_like( $path ) . '%';

        if ( ! empty( $this->region ) ) {
            $results = $wpdb->get_results(
                $wpdb->prepare(
                    "(SELECT source_path FROM %i USE INDEX (idx_source_path_provider)
                        WHERE provider = %s AND storage = %s AND region = %s AND source_path LIKE %s)
                    UNION DISTINCT
                    (SELECT original_source_path AS source_path FROM %i USE INDEX (uidx_original_source_path)
                        WHERE provider = %s AND storage = %s AND region = %s AND original_source_path LIKE %s)",
                    $table, $this->service, $this->bucket_name, $this->region, $like,
                    $table, $this->service, $this->bucket_name, $this->region, $like
                ),
                ARRAY_A
            );
        } else {
            $results = $wpdb->get_results(
                $wpdb->prepare(
                    "(SELECT source_path FROM %i USE INDEX (idx_source_path_provider)
                        WHERE provider = %s AND storage = %s AND source_path LIKE %s)
                    UNION DISTINCT
                    (SELECT original_source_path AS source_path FROM %i USE INDEX (uidx_original_source_path)
                        WHERE provider = %s AND storage = %s AND original_source_path LIKE %s)",
                    $table, $this->service, $this->bucket_name, $like,
                    $table, $this->service, $this->bucket_name, $like
                ),
                ARRAY_A
            );
        }

        return ( $wpdb->last_error || empty( $results ) )
            ? false
            : array_column( $results, 'source_path' );
    }


     /**
     * Get service url of item from database
     * @since 1.0.0
     * @param
     */
    public function get_url($source_id, $size = 'full', $source_type = 'media_library'){
        if ($data = $this->get($source_id, $source_type)) {
            $key = '';
            switch($size) {
                case 'full':
                    $key = $data['key'];
                    break;
                case 'original':
                    if( isset($data['original_key']) && !empty($data['original_key']) ) {
                        $key = $data['original_key'];
                    }
                    break;
                default:
                    // Only named sizes need extras — skip fetching them for 'full'/'original'.
                    $extras = $this->get_extras($source_id, false, $source_type) ?: [];
                    if(
                        isset($extras) && !empty($extras) &&
                        isset($extras['sizes']) && !empty($extras['sizes']) &&
                        isset($extras['sizes'][$size]) && !empty($extras['sizes'][$size])
                    ) {
                        $key = $extras['sizes'][$size]['key'];
                    }
            }

            if(!empty($key)){
                if (!empty($data['is_private'])) {
                    // Private items are served by an add-on; without one there's no cloud URL (the server copy is used).
                    return apply_filters( 'wpmcs_private_item_url', false, $data, $key, $size, $source_type );
                } else {
                    $url = Service::instance()->get_url($key);
                    if(!Utils::is_empty($url)) {
                        // Lets integrations serve another tracked file for this size (e.g. an optimizer's WebP copy).
                        return apply_filters('wpmcs_item_url', Cdn::may_generate_cdn_url($url, $key), $source_id, $size, $source_type);
                    }
                }
            }
        }
        return false;
    }


   
    /**
     * Copy back an item from the service to the server
     *
     * @since 1.0.0
     * @param array $item
     * @param string $size
     * @param bool $all
     * @param string $log_type error-log bucket to write to on failure
     * @return array|string
     */
    public function moveToServerByItem( $item = [], $size = 'full', $all = false, $log_type = 'restore_to_server' ) {
        $source_id   = (int) ( $item['source_id'] ?? 0 );
        // Validate source ID
        if( $source_id <= 0 ) {
            return false;
        }

        $source_type = $item['source_type'] ?? 'media_library';
        $extras      = ! empty( $item['extra'] ) ? Utils::maybe_unserialize( $item['extra'] ) : [];

        // Build file map once
        $files = [
            'full'     => [
                'key'  => $item['key'] ?? null,
                'path' => $item['source_path'] ?? null,
            ],
            'original' => [
                'key'  => $item['original_key'] ?? null,
                'path' => $item['original_source_path'] ?? null,
            ],
        ];

        if ( ! empty( $extras['sizes'] ) ) {
            foreach ( $extras['sizes'] as $name => $data ) {
                $files[ $name ] = [
                    'key'  => $data['key'] ?? null,
                    'path' => $data['source_path'] ?? null,
                ];
            }
        }

        if ( ! empty( $extras['additional_files'] ) ) {
            foreach ( $extras['additional_files'] as $name => $data ) {
                $files[ $name ] = [
                    'key'  => $data['key'] ?? null,
                    'path' => $data['source_path'] ?? null,
                ];
            }
        }

        // ALL files
        if ( $all ) {
            $results = [];

            foreach ( $files as $label => $data ) {
                if ( $file = $this->move_to_server_by_key_and_path(
                    $data['key'],
                    $data['path'],
                    $source_id,
                    $source_type,
                    $log_type
                ) ) {
                    $results[ $label ] = $file;
                }
            }

            return $results;
        }

        // SINGLE file
        if ( isset( $files[ $size ] ) ) {
            return $this->move_to_server_by_key_and_path(
                $files[ $size ]['key'],
                $files[ $size ]['path'],
                $source_id,
                $source_type,
                $log_type
            );
        }

        return false;
    }

    /**
     * Get service path of item from database by source url
     * @since 1.0.0
     * @param int $source_id
     * @param string $file
     * @param string $source_type
     * @return bool
     */
    public function moveToServerBySourcePath( $source_id, $file, $source_type = 'media_library' ) {
        $source_id = (int) $source_id;

        $item = $this->get( $source_id, $source_type );
        if ( Utils::is_empty( $item ) ) {
            return false;
        }

        $source_path = Utils::get_attachment_source_path( $file );
        if ( empty( $source_path ) ) {
            return false;
        }

        // 1. Check main file
        if (
            isset( $item['source_path'] ) &&
            ! empty( $item['source_path'] ) &&
            $item['source_path'] === $source_path &&
            $this->move_to_server_by_key_and_path(
                $item['key'] ?? null,
                $item['source_path'],
                $source_id,
                $source_type
            )
        ) {
            return true;
        }


        // 2. Check original
        if (
            isset( $item['original_source_path'] ) && ! empty( $item['original_source_path'] ) &&
            $item['original_source_path'] === $source_path &&
            $this->move_to_server_by_key_and_path(
                $item['original_key'] ?? null,
                $item['original_source_path'],
                $source_id,
                $source_type
            )
        ) {
            return true;
        }

        $extras = $this->get_extras( $source_id, false, $source_type ) ?: [];

        // 3. Check sizes
        if ( ! empty( $extras['sizes'] ) ) {
            foreach ( $extras['sizes'] as $size ) {
                if (
                    isset( $size['source_path'] ) &&
                    ! empty( $size['source_path'] ) &&
                    $size['source_path'] === $source_path &&
                    $this->move_to_server_by_key_and_path(
                        $size['key'] ?? null,
                        $size['source_path'],
                        $source_id,
                        $source_type
                    )
                ) {
                    return true;
                }
            }
        }

        // 4. Check additional files (HEIC source, animated-GIF video/poster)
        if ( ! empty( $extras['additional_files'] ) ) {
            foreach ( $extras['additional_files'] as $additional_file ) {
                if (
                    isset( $additional_file['source_path'] ) &&
                    ! empty( $additional_file['source_path'] ) &&
                    $additional_file['source_path'] === $source_path &&
                    $this->move_to_server_by_key_and_path(
                        $additional_file['key'] ?? null,
                        $additional_file['source_path'],
                        $source_id,
                        $source_type
                    )
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Copy back a file from the service to the server
     *
     * @param string $key
     * @param string $relative_path
     * @param int    $source_id
     * @param string $source_type
     * @param string $log_type error-log bucket to write to on failure
     *
     * @return string|false
     */
    protected function move_to_server_by_key_and_path( $key, $relative_path, $source_id = 0, $source_type = 'media_library', $log_type = 'restore_to_server' ) {
        if ( empty( $key ) || empty( $relative_path ) ) {
            return false;
        }

        $upload_dir = wp_get_upload_dir();
        $file       = trailingslashit( $upload_dir['basedir'] ) . $relative_path;

        if ( file_exists( $file ) ) {
            return $file;
        }

        // Checked on disk rather than trusting the return value alone — at least one
        // provider (Cloudflare R2) has been observed writing the file successfully while
        // still reporting failure (an SDK-level error thrown after the save completes).
        Service::instance()->object_to_server( $key, $file );

        if ( file_exists( $file ) ) {
            return $file;
        }

        Logger::instance()->add_log( $log_type, $source_id, $source_type, [
            'message' => __( 'The file could not be copied to the server. Please try again.', 'media-cloud-sync' ),
            'file'    => $key,
            'code'    => 404,
        ] );

        return false;
    }


    /**
     * Delete media item
     */
    public function delete_attachments_by_item($item, $delete_backup = true, $keep_item = []) {
        // Lets an integration veto the delete when another row still relies on the same key.
        if (!apply_filters('wpmcs_should_delete_cloud_files', true, $item)) {
            return;
        }

        // Keys a newer record of the same image still uses (same file names) stay.
        $keep = $keep_item ? $this->get_cloud_keys($keep_item) : [];
        foreach (array_diff($this->get_cloud_keys($item, false), $keep) as $key) {
            Service::instance()->deleteSingle($key);
        }

        // The backup goes through here again, so the veto applies to it too.
        $backup = $delete_backup ? $this->get_backup_item($item) : [];
        if (!empty($backup)) {
            $this->delete_attachments_by_item($backup, false);
        }
    }

    /**
     * Every bucket key an item record holds: sizes, additional files, original, main file and, optionally, the backup's.
     * @since 1.5.0
     */
    public function get_cloud_keys($item, $with_backup = true) {
        $keys   = [];
        $extras = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
        foreach (['sizes', 'additional_files'] as $group) {
            if (!empty($extras[$group]) && is_array($extras[$group])) {
                foreach ($extras[$group] as $file) {
                    if (!empty($file['key'])) {
                        $keys[] = $file['key'];
                    }
                }
            }
        }
        if (!empty($item['original_key'])) {
            $keys[] = $item['original_key'];
        }
        if (!empty($item['key'])) {
            $keys[] = $item['key'];
        }
        $backup = $with_backup ? $this->get_backup_item($item) : [];
        if (!empty($backup)) {
            $keys = array_merge($keys, $this->get_cloud_keys($backup, false));
        }
        return array_values(array_unique($keys));
    }

    /**
     * Uploads-relative paths of every file an item record holds, its backup's included.
     * @since 1.5.2
     */
    public function get_source_paths($item) {
        $paths  = [];
        $extras = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
        foreach (['sizes', 'additional_files'] as $group) {
            foreach ((array) ($extras[$group] ?? []) as $file) {
                if (!empty($file['source_path'])) {
                    $paths[] = $file['source_path'];
                }
            }
        }
        foreach (['source_path', 'original_source_path'] as $field) {
            if (!empty($item[$field])) {
                $paths[] = $item[$field];
            }
        }
        $backup = $this->get_backup_item($item);
        if (!empty($backup)) {
            $paths = array_merge($paths, $this->get_source_paths($backup));
        }
        return array_values(array_unique($paths));
    }

    // The backup record kept in an item's extras, or [].
    private function get_backup_item($item) {
        $extras = !empty($item['extra']) ? Utils::maybe_unserialize($item['extra']) : [];
        $backup = !empty($extras['backup']) ? Utils::maybe_unserialize($extras['backup']) : [];
        return is_array($backup) ? $backup : [];
    }


    /**
     * Delete Cloud Files by Keys
     * @since 1.3.6
     */
    public function delete_cloud_files_by_keys( $keys = [] ) {
        if (Utils::is_empty($keys) || !is_array($keys)) {
            return false;
        }

        foreach ($keys as $key) {
            Service::instance()->deleteSingle( $key );
        }
        return true;
    }
    


    /**
     * Pre-update item actions
     * @since 1.2.13
     * @param int $source_id
     * @param array $data
     * @param string $source_type
     */
    public function pre_update_item($source_id, $new_item, $old_item = [], $source_type = 'media_library') {
        // Hook for pre-update actions
        do_action('wpmcs_pre_update_item', $source_id, $new_item, $old_item, $source_type);

        // Additional filter to modify files to be removed from server if needed
        $files_to_remove = apply_filters('wpmcs_pre_update_item_additional_files_to_remove_from_server', [], $source_id, $new_item, $old_item, $source_type);

        // Delete files if any
        if (!Utils::is_empty($files_to_remove)) {
            $this->may_be_delete_server_files_by_source_paths($files_to_remove);
        }
    }


    /**
     * Post-update item actions
     * @since 1.2.13
     * @param int $source_id
     * @param array $data
     * @param string $source_type
     * This function is called after an item has been updated in the database.
     * It triggers a WordPress action hook 'wpmcs_post_update_item' to allow other functions to hook into this event.
     * After that, it calls may_be_delete_server_files_by_id to potentially delete server files associated with the item.
     * 
     * @example
     * $item = Item::instance();
     * $item->post_update_item(123, $data, 'media_library');
     * 
     * This example will trigger the post-update actions for the item with ID 123.
     * It will execute any functions hooked to 'wpmcs_post_update_item' and may delete server files if the settings allow it.
     */
    public function post_update_item($source_id, $data, $source_type = 'media_library') {
        // Hook for post-update actions
        do_action('wpmcs_post_update_item', $source_id, $data, $source_type);

        // May be delete server files; a job can return false here to keep them.
        if (apply_filters('wpmcs_remove_server_files_after_item_update', true, $source_id, $source_type)) {
            $this->may_be_delete_server_files_by_id($source_id, $source_type, true, true);
        }
    }

    /**
     * Track paths restored from cloud (by any integration) so they get removed
     * again later, honoring "Remove from server" the way the normal sync pipeline
     * would. Fed into the pre-update pipeline if a save happens this request (fast
     * path — matches how the item's own pending removals already work), with a
     * shutdown fallback (priority 1, ahead of most other plugins' shutdown hooks)
     * for requests where nothing ever triggers a save.
     *
     * @param string[] $paths Absolute paths of the restored files.
     * @return void
     * @since 1.4.0
     */
    public function track_restored_for_cleanup(array $paths) {
        foreach ($paths as $path) {
            if (!in_array($path, $this->pending_restored_files, true)) {
                $this->pending_restored_files[] = $path;
            }
        }

        if ($this->pending_cleanup_hooked) {
            return;
        }
        $this->pending_cleanup_hooked = true;

        add_filter('wpmcs_pre_update_item_additional_files_to_remove_from_server', function ($files_to_remove) {
            $files_to_remove = array_merge((array) $files_to_remove, $this->pending_restored_files);
            $this->pending_restored_files = [];
            return $files_to_remove;
        });

        add_action('shutdown', array($this, 'flush_pending_restored_files'), 1);
    }

    /**
     * Shutdown fallback for track_restored_for_cleanup() — removes anything the
     * pre-update pipeline didn't already pick up this request.
     *
     * @return void
     * @since 1.4.0
     */
    public function flush_pending_restored_files() {
        if (empty($this->pending_restored_files)) {
            return;
        }
        $this->may_be_delete_server_files_by_source_paths($this->pending_restored_files);
        $this->pending_restored_files = [];
    }


    public function may_be_delete_server_files_by_source_paths($source_paths) {
        if (Utils::is_empty($source_paths) || !is_array($source_paths)) {
            return false;
        }

        if( !( isset($this->settings['remove_from_server']) && $this->settings['remove_from_server'] ) ) {
            return false;
        }

        foreach ($source_paths as $path) {
            if(file_exists($path)) {
                wp_delete_file($path, true);
            }
        }
        return true;
    }

    /**
     * Function to remove media from server by id
     * @param int $attachment_id
     * @param string $source_type
     * @param bool $delete_main_file
     * @param bool $delete_backup
     * 
     * This function checks if the item exists and if the setting to remove from server is enabled.
     * If so, it deletes the main file and any backup files associated with the item.
     * It also checks if the item has any extra data, and if so, it attempts to delete the backup files if specified.
     * Finally, it deletes the main file associated with the item.
     * 
     * @since 1.2.13
     * @return bool Returns true if the deletion process was initiated, false otherwise.
     * 
     * @throws \Exception If the item does not exist or if the removal from server setting is not enabled.
     * 
     * @example
     * $item = Item::instance();
     * $item->may_be_delete_server_files_by_id(123, 'media_library', true, true);
     * 
     * This example will attempt to delete the server files for the attachment with ID 123,
     * including the main file and any backup files, if the settings allow it.
     * 
     * @see Item::may_be_delete_server_files_by_item() for the function that actually performs the deletion.
     */
    public function may_be_delete_server_files_by_id($attachment_id, $source_type = 'media_library', $delete_main_file=false, $delete_backup = false) {
        $item = $this->get($attachment_id, $source_type);
        if(Utils::is_empty($item)) {
            return false;
        }

        if( !( isset($this->settings['remove_from_server']) && $this->settings['remove_from_server'] ) ) {
            return false;
        }

        if (isset($item['extra']) && !empty($item['extra'])) {
            $extras = Utils::maybe_unserialize($item['extra']);
            if (
                isset($extras) && !empty($extras) &&
                isset($extras['backup']) && !empty($extras['backup']) &&
                $delete_backup
            ) {
                $backup = Utils::maybe_unserialize($extras['backup']);
                if (isset($backup) && !empty($backup)) {
                    $this->may_be_delete_server_files_by_item($backup, $delete_main_file);
                }
            }
        }

        $this->may_be_delete_server_files_by_item($item, $delete_main_file);

        return true;
    }

    /**
     * Function to remove media from server by item
     */
    public function may_be_delete_server_files_by_item( $item, $delete_main_file=false ) {
        if(Utils::is_empty($item)) {
            return false;
        }

        if( !( isset($this->settings['remove_from_server']) && $this->settings['remove_from_server'] ) ) {
            return false;
        }

        return $this->delete_server_files_by_item( $item, $delete_main_file );
    }


    /**
     * Function to remove media from server by item
     */
    public function delete_server_files_by_item( $item, $delete_main_file=false, $keep_item = [] ) {
        $upload_dir     = wp_get_upload_dir();
        $has_original   = false;
        $files_to_remove  = array();

        $file_path = trailingslashit($upload_dir['basedir']) . $item['source_path'];

        if (isset($item['extra']) && !empty($item['extra'])) {
            $extras = Utils::maybe_unserialize($item['extra']);
            if (
                isset($extras) && !empty($extras) &&
                isset($extras['sizes']) && !empty($extras['sizes'])
            ) {
                foreach ($extras['sizes'] as $sub_image) {
                    if (isset($sub_image['source_path']) && !empty($sub_image['source_path'])) {
                        $file = trailingslashit($upload_dir['basedir']) . $sub_image['source_path'];
                        if(file_exists($file)) {
                            $files_to_remove[] = $file;
                        }
                    }
                }
            }
            if (
                isset($extras) && !empty($extras) &&
                isset($extras['additional_files']) && !empty($extras['additional_files'])
            ) {
                // animated_video/animated_video_poster are resolved client-side by slicing
                // the main image's own (possibly presigned) source_url down to its directory
                // and appending the file's filename — verified in WP core's shipped JS
                // (block-library.js). That trick drops any presigned-URL query string, so for
                // a private item it produces an unsigned request to a private S3 key, which
                // fails once the local copy is gone. Keep these two local for private items;
                // source_image is unaffected (never fetched by any client, private or not).
                $unsafe_when_private = ['animated_video', 'animated_video_poster'];
                foreach ($extras['additional_files'] as $name => $additional_file) {
                    if (!empty($item['is_private']) && in_array($name, $unsafe_when_private, true)) {
                        continue;
                    }
                    if (isset($additional_file['source_path']) && !empty($additional_file['source_path'])) {
                        $file = trailingslashit($upload_dir['basedir']) . $additional_file['source_path'];
                        if(file_exists($file)) {
                            $files_to_remove[] = $file;
                        }
                    }
                }
            }
        }
        if (
            isset($item['original_source_path']) && !empty($item['original_source_path'])
        ) {
            $has_original = true;
            $file = trailingslashit($upload_dir['basedir']).$item['original_source_path'];
            if(file_exists($file) && $delete_main_file) {
                $files_to_remove[] = $file;
            }
        }
        if(file_exists($file_path)) {
            if ($has_original || (!$has_original && $delete_main_file)) {
                $files_to_remove[] = $file_path;
            }
        }
        // Files a newer record of the same image still uses stay.
        if ($keep_item) {
            $base            = trailingslashit($upload_dir['basedir']);
            $files_to_remove = array_diff($files_to_remove, array_map(static fn ($path) => $base . $path, $this->get_source_paths($keep_item)));
        }

        $files_to_remove = apply_filters('wpmcs_files_to_remove_from_server', array_unique($files_to_remove), $item['source_id'], $item);

        if (!Utils::is_empty($files_to_remove)) {
            foreach ($files_to_remove as $file) {
                wp_delete_file($file, true);
            }
        }

        return true;
    }

    /**
     * Ensures only one instance of Class is loaded or can be loaded.
     *
     * @return Item Class instance
     * @since 1.0.0
     * @static
     */
    public static function instance(){
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }
}