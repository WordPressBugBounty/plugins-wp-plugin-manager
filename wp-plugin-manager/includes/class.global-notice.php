<?php
/**
 * Global (cross-plugin) promo notice.
 *
 * Several HasThemes plugins can ship the same promo banner (e.g. Black Friday).
 * Notices that share the same "global_group" are treated as ONE banner:
 *
 *  - only the first plugin that reaches admin_notices renders it (per request),
 *  - dismissing it in any plugin hides it in all of them (shared storage key),
 *  - one dismiss ajax action + one css/js block, no matter how many plugins
 *    include this file (class_exists guard => first loaded copy wins).
 *
 * One shared remote file (FEED_URL) feeds every plugin. Each plugin calls
 * HT_Global_Notice::get_feed_notices( 'its-slug' ) and passes the results to its
 * own notice class. A notice may also carry "global_group" in a plugin's own
 * feed to join a shared banner.
 *
 * Feed entry (JSON array of objects), only "global_group" is required:
 *   global_group, plugins[], start, end, banner{url,image}, button{url,text},
 *   message, message_type, close_by (transient|user), expire_time (seconds),
 *   dismissible, disable, priority
 *
 * Feed is cached 6h (1h on failure) in one transient shared by all plugins.
 *
 * IMPORTANT: keep this file identical in every plugin. Bump VERSION on change.
 *
 * @version 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

if ( ! class_exists( 'HT_Global_Notice' ) ) {

    class HT_Global_Notice {

        const VERSION     = '1.0.0';
        const ACTION      = 'ht_global_notice_dismiss';
        const NONCE       = 'ht_global_notice_dismiss';
        const KEY_PREFIX  = 'ht_gn_';
        const MAX_GROUP   = 64;

        /** Shared remote feed: ONE file for every plugin. */
        const FEED_URL       = 'https://feed.hasthemes.com/notices/global-notice.json';
        const FEED_TRANSIENT = 'ht_gn_feed';

        /** @var self|null */
        private static $instance = null;

        /** Groups already printed in this request: [ group => true ] */
        private static $rendered = [];

        /** Footer assets queued? */
        private static $assets_hooked = false;

        /** Parsed feed, memoised per request so N plugins = 1 lookup. */
        private static $feed = null;

        /**
         * Notices from the shared feed that apply to the given plugin.
         * Plugins call this and pass each result to their own set_notice().
         *
         * Optional per-notice feed fields:
         *   plugins : ["wp-plugin-manager","ht-mega-for-elementor"]  limit to these slugs
         *   start   : "2026-11-25" / "2026-11-25 10:00" / unix timestamp (UTC), show only after
         *   end     : same formats; a date without time ends at 23:59:59 of that day (UTC)
         *
         * @param string   $plugin_slug Slug of the calling plugin (folder name).
         * @param int|null $now         Current unix time (for tests). Default time().
         * @return array
         */
        public static function get_feed_notices( $plugin_slug = '', $now = null ) {
            if ( null === self::$feed ) {
                self::$feed = self::load_feed();
            }

            $plugin_slug = sanitize_key( $plugin_slug );
            $now         = null === $now ? time() : (int) $now;
            $result      = [];

            foreach ( self::$feed as $item ) {
                if ( ! empty( $item['disable'] ) ) {
                    continue;
                }
                if ( ! empty( $item['plugins'] ) && ! in_array( $plugin_slug, $item['plugins'], true ) ) {
                    continue;
                }
                if ( ! empty( $item['start'] ) && $now < $item['start'] ) {
                    continue;
                }
                if ( ! empty( $item['end'] ) && $now > $item['end'] ) {
                    continue;
                }
                $result[] = $item;
            }

            return $result;
        }

        /**
         * Fetch (or read cached) shared feed. One transient for all plugins, so
         * the remote file is requested once per TTL no matter how many plugins
         * are active. Failures are cached too (1h) to avoid hammering/slow admin.
         */
        private static function load_feed() {
            $cached = get_transient( self::FEED_TRANSIENT );
            if ( is_array( $cached ) ) {
                return $cached;
            }

            $list = [];
            $ttl  = 6 * HOUR_IN_SECONDS;

            $response = wp_remote_get( self::FEED_URL, [
                'timeout'             => 5,
                'limit_response_size' => 100 * KB_IN_BYTES,
                'user-agent'          => 'WordPress/' . get_bloginfo( 'version' ), // no site URL leaked
            ] );

            if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
                $data = json_decode( wp_remote_retrieve_body( $response ), true );
                if ( is_array( $data ) ) {
                    foreach ( $data as $item ) {
                        $clean = self::clean_feed_item( $item );
                        if ( $clean ) {
                            $list[] = $clean;
                        }
                    }
                } else {
                    $ttl = HOUR_IN_SECONDS;
                }
            } else {
                $ttl = HOUR_IN_SECONDS;
            }

            set_transient( self::FEED_TRANSIENT, $list, $ttl );
            return $list;
        }

        /**
         * Whitelist + sanitize one remote item. Unknown keys are dropped.
         *
         * @return array|null
         */
        private static function clean_feed_item( $item ) {
            if ( ! is_array( $item ) ) {
                return null;
            }

            $group = self::sanitize_group( isset( $item['global_group'] ) ? $item['global_group'] : '' );
            if ( '' === $group ) {
                return null;
            }

            $banner = [];
            if ( isset( $item['banner']['url'], $item['banner']['image'] ) && is_string( $item['banner']['url'] ) && is_string( $item['banner']['image'] ) ) {
                $banner = [
                    'url'   => esc_url_raw( $item['banner']['url'], [ 'http', 'https' ] ),
                    'image' => wp_kses_post( $item['banner']['image'] ),
                ];
            }

            $button = [];
            if ( isset( $item['button']['url'], $item['button']['text'] ) && is_string( $item['button']['url'] ) && is_string( $item['button']['text'] ) ) {
                $button = [
                    'url'  => esc_url_raw( $item['button']['url'], [ 'http', 'https' ] ),
                    'text' => sanitize_text_field( $item['button']['text'] ),
                ];
            }

            $plugins = [];
            if ( isset( $item['plugins'] ) && is_array( $item['plugins'] ) ) {
                foreach ( $item['plugins'] as $slug ) {
                    if ( is_string( $slug ) && '' !== sanitize_key( $slug ) ) {
                        $plugins[] = sanitize_key( $slug );
                    }
                }
            }

            $start = self::parse_time( isset( $item['start'] ) ? $item['start'] : '', false );
            $end   = self::parse_time( isset( $item['end'] ) ? $item['end'] : '', true );

            // A start/end that was given but cannot be read: drop the notice
            // rather than silently showing it forever.
            if ( null === $start || null === $end ) {
                return null;
            }

            $message = ( isset( $item['message'] ) && is_string( $item['message'] ) ) ? wp_kses_post( $item['message'] ) : '';

            // Nothing left to display after sanitizing (e.g. unsafe banner url): skip it.
            $has_banner = ! empty( $banner['url'] ) && ! empty( $banner['image'] );
            $has_button = ! empty( $button['url'] ) && ! empty( $button['text'] );
            if ( ! $has_banner && ! $has_button && '' === $message ) {
                return null;
            }

            return [
                'id'           => 'ht-global-' . $group,
                'global_group' => $group,
                'message'      => $message,
                'message_type' => ( isset( $item['message_type'] ) && 'html' === $item['message_type'] ) ? 'html' : 'text',
                'banner'       => $banner,
                'button'       => $button,
                'close_by'     => ( isset( $item['close_by'] ) && 'user' === $item['close_by'] ) ? 'user' : 'transient',
                'expire_time'  => isset( $item['expire_time'] ) ? absint( $item['expire_time'] ) : WEEK_IN_SECONDS,
                'dismissible'  => ! isset( $item['dismissible'] ) || ! empty( $item['dismissible'] ),
                'disable'      => ! empty( $item['disable'] ),
                'priority'     => isset( $item['priority'] ) ? (int) $item['priority'] : -2,
                'plugins'      => $plugins,
                'start'        => $start,
                'end'          => $end,
            ];
        }

        /**
         * Parse a feed date. Returns 0 when empty (no limit), null when invalid.
         * Strings are read as UTC. Date-only end values run to the end of that day.
         *
         * @param mixed $value
         * @param bool  $is_end
         * @return int|null
         */
        private static function parse_time( $value, $is_end ) {
            if ( is_int( $value ) ) {
                return max( 0, $value );
            }
            if ( ! is_string( $value ) ) {
                return null === $value || '' === $value ? 0 : null;
            }

            $value = trim( $value );
            if ( '' === $value ) {
                return 0;
            }
            if ( ctype_digit( $value ) ) {
                return strlen( $value ) >= 9 ? (int) $value : null; // unix timestamp only
            }

            try {
                $date = new DateTime( $value, new DateTimeZone( 'UTC' ) );
            } catch ( Exception $e ) {
                return null;
            }

            $timestamp = $date->getTimestamp();
            if ( $is_end && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
                $timestamp += DAY_IN_SECONDS - 1;
            }

            return max( 0, $timestamp );
        }

        public static function instance() {
            if ( is_null( self::$instance ) ) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        private function __construct() {
            add_action( 'wp_ajax_' . self::ACTION, [ $this, 'ajax_dismiss' ] );
        }

        /**
         * Normalise group id coming from remote JSON / ajax. Returns '' if invalid.
         */
        public static function sanitize_group( $group ) {
            if ( ! is_string( $group ) ) {
                return '';
            }
            return substr( sanitize_key( $group ), 0, self::MAX_GROUP );
        }

        private static function storage_key( $group ) {
            return self::KEY_PREFIX . $group;
        }

        /**
         * Dismissed by anyone? Checks both storages so plugins whose feed uses a
         * different close_by value still agree with each other.
         */
        public static function is_dismissed( $group ) {
            $key = self::storage_key( $group );

            if ( false !== get_transient( $key ) ) {
                return true;
            }

            $user_id = get_current_user_id();
            return $user_id && ! empty( get_user_meta( $user_id, $key, true ) );
        }

        /**
         * Render the notice once per request, unless dismissed.
         *
         * @param array $notice Prepared notice array from HTPM_Notice.
         * @return bool True when the banner was printed by this call.
         */
        public static function maybe_render( $notice ) {
            $group = isset( $notice['global_group'] ) ? self::sanitize_group( $notice['global_group'] ) : '';

            if ( '' === $group ) {
                return false;
            }

            // Another plugin already printed this banner on this page.
            if ( isset( self::$rendered[ $group ] ) ) {
                return false;
            }

            if ( self::is_dismissed( $group ) ) {
                return false;
            }

            self::$rendered[ $group ] = true;
            self::print_notice( $group, $notice );

            if ( ! self::$assets_hooked ) {
                self::$assets_hooked = true;
                add_action( 'admin_footer', [ __CLASS__, 'print_assets' ], 999 );
            }

            return true;
        }

        private static function print_notice( $group, $notice ) {
            $dismissible = ! empty( $notice['dismissible'] );
            $close_by    = ( isset( $notice['close_by'] ) && 'user' === $notice['close_by'] ) ? 'user' : 'transient';
            $expire      = isset( $notice['expire_time'] ) ? absint( $notice['expire_time'] ) : WEEK_IN_SECONDS;
            $classes     = 'notice notice-info hastech-global-notice' . ( ! empty( $notice['banner'] ) ? ' promo-banner' : '' ) . ( $dismissible ? ' is-dismissible' : '' );
            $banner      = ( ! empty( $notice['banner'] ) && is_array( $notice['banner'] ) ) ? $notice['banner'] : [];
            $message     = isset( $notice['message'] ) ? $notice['message'] : '';
            $button      = ( ! empty( $notice['button'] ) && is_array( $notice['button'] ) ) ? $notice['button'] : [];
            ?>
            <div id="<?php echo esc_attr( 'hastech-global-notice-' . $group ); ?>"
                class="<?php echo esc_attr( $classes ); ?>"
                data-ht-gn-group="<?php echo esc_attr( $group ); ?>"
                data-ht-gn-close-by="<?php echo esc_attr( $close_by ); ?>"
                data-ht-gn-expire="<?php echo esc_attr( $expire ); ?>"
                data-ht-gn-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>">
                <?php
                if ( ! empty( $banner['url'] ) && ! empty( $banner['image'] ) ) {
                    printf(
                        '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
                        esc_url( $banner['url'], [ 'http', 'https' ] ),
                        wp_kses_post( $banner['image'] )
                    );
                }

                if ( ! empty( $message ) ) {
                    if ( isset( $notice['message_type'] ) && 'html' === $notice['message_type'] ) {
                        echo wp_kses_post( $message );
                    } else {
                        printf( '<p>%s</p>', wp_kses_post( $message ) );
                    }
                }

                if ( ! empty( $button['url'] ) && ! empty( $button['text'] ) ) {
                    printf(
                        '<p><a href="%1$s" class="button-primary" target="_blank" rel="noopener noreferrer">%2$s</a></p>',
                        esc_url( $button['url'], [ 'http', 'https' ] ),
                        esc_html( $button['text'] )
                    );
                }
                ?>
            </div>
            <?php
        }

        /**
         * Footer css + js. Hooked at most once per request (static flag) and the
         * JS has its own window-level guard in case several copies of the class
         * ever coexist.
         */
        public static function print_assets() {
            $css = '.hastech-global-notice.promo-banner{position:relative;padding:10px!important}'
                 . '.hastech-global-notice img{width:100%;display:block}'
                 . '.hastech-global-notice .notice-dismiss:before{color:#ddd}';

            $js = '(function(){'
                . 'if(window.htGlobalNoticeInit){return;}window.htGlobalNoticeInit=true;'
                . 'document.addEventListener("click",function(e){'
                . 'var t=e.target;if(!t||!t.closest){return;}'
                . 'var btn=t.closest(".hastech-global-notice .notice-dismiss, .hastech-global-notice .hastech-notice-close");'
                . 'if(!btn){return;}'
                . 'var w=btn.closest(".hastech-global-notice");'
                . 'if(!w||w.getAttribute("data-ht-gn-sent")){return;}'
                . 'w.setAttribute("data-ht-gn-sent","1");'
                . 'var b=new URLSearchParams();'
                . 'b.append("action",' . wp_json_encode( self::ACTION ) . ');'
                . 'b.append("group",w.getAttribute("data-ht-gn-group")||"");'
                . 'b.append("close_by",w.getAttribute("data-ht-gn-close-by")||"");'
                . 'b.append("expire",w.getAttribute("data-ht-gn-expire")||"");'
                . 'b.append("nonce",w.getAttribute("data-ht-gn-nonce")||"");'
                . 'fetch(ajaxurl,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded; charset=UTF-8"},body:b.toString()}).catch(function(){});'
                . 'w.style.display="none";'
                . '});'
                . '})();';

            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            printf( '<style>%s</style><script>%s</script>', $css, $js );
        }

        /**
         * Ajax: store the shared dismissal. Everything is validated server side;
         * only the group id and an (clamped) expiry come from the client.
         */
        public function ajax_dismiss() {
            $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';

            if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
                wp_send_json_error( [ 'message' => 'Invalid request.' ], 403 );
            }

            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( [ 'message' => 'You are not authorized.' ], 403 );
            }

            $group = isset( $_POST['group'] ) ? self::sanitize_group( wp_unslash( $_POST['group'] ) ) : '';
            if ( '' === $group ) {
                wp_send_json_error( [ 'message' => 'Invalid notice.' ], 400 );
            }

            $close_by = ( isset( $_POST['close_by'] ) && 'user' === sanitize_key( wp_unslash( $_POST['close_by'] ) ) ) ? 'user' : 'transient';
            $key      = self::storage_key( $group );

            if ( 'user' === $close_by ) {
                update_user_meta( get_current_user_id(), $key, 1 );
            } else {
                // Clamp: min 1 hour, max 30 days (client value is not trusted).
                $expire = isset( $_POST['expire'] ) ? absint( wp_unslash( $_POST['expire'] ) ) : WEEK_IN_SECONDS;
                $expire = max( HOUR_IN_SECONDS, min( 30 * DAY_IN_SECONDS, $expire ) );
                set_transient( $key, 1, $expire );
            }

            wp_send_json_success();
        }
    }

    HT_Global_Notice::instance();
}
