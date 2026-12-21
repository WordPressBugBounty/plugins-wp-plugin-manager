<?php
namespace htpmOptions\Api;

use WP_REST_Controller;
use WP_Error;

/**
 * Changelog Handler
 */
class ChangeLog extends WP_REST_Controller {

    /**
     * Instance
     */
    private static $_instance = null;

    /**
     * Get instance
     */
    public static function instance() {
        if (is_null(self::$_instance)) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    /**
     * Constructor
     */
    public function __construct() {
        $this->namespace = 'htpm/v1';
        $this->rest_base = 'changelog';

        // Register routes on REST API init
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    /**
     * Register Routes
     */
    public function register_routes() {
        // Get changelog data
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base,
            [
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [$this, 'get_changelog'],
                    'permission_callback' => [$this, 'permissions_check'],
                ]
            ]
        );

        // Mark as read
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/mark-read',
            [
                [
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => [$this, 'mark_as_read'],
                    'permission_callback' => [$this, 'permissions_check'],
                ]
            ]
        );

        // Get notification status
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/status',
            [
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [$this, 'get_status'],
                    'permission_callback' => [$this, 'permissions_check'],
                ]
            ]
        );
    }

    /**
     * Permission Check
     */
    public function permissions_check($request) {
        if (!current_user_can('manage_options')) {
            return new WP_Error(
                'rest_forbidden',
                esc_html__('You do not have permissions to manage this resource.', 'wp-plugin-manager'),
                ['status' => 401]
            );
        }
        return true;
    }

    /**
     * Get Changelog Data
     */
    public function get_changelog($request) {
        try {
            // Get changelog data from your source
            $changelog = $this->get_changelog_data();
            
            return rest_ensure_response([
                'success' => true,
                'data'    => $changelog
            ]);

        } catch (\Exception $e) {
            return new WP_Error(
                'changelog_error',
                $e->getMessage(),
                ['status' => 500]
            );
        }
    }

    /**
     * Mark Changelog as Read
     */
    public function mark_as_read($request) {
        try {
            $user_id = get_current_user_id();
            $last_version = $this->get_latest_version();
            
            update_user_meta($user_id, 'htpm_changelog_read', $last_version);
            
            return rest_ensure_response([
                'success' => true,
                'message' => __('Marked as read successfully', 'wp-plugin-manager')
            ]);

        } catch (\Exception $e) {
            return new WP_Error(
                'mark_read_error',
                $e->getMessage(),
                ['status' => 500]
            );
        }
    }

    /**
     * Get Notification Status
     */
    public function get_status($request) {
        try {
            $user_id = get_current_user_id();
            $last_read = get_user_meta($user_id, 'htpm_changelog_read', true);
            $latest_version = $this->get_latest_version();
            
            $has_unread = version_compare($last_read, $latest_version, '<');
            
            return rest_ensure_response([
                'success' => true,
                'data'    => [
                    'has_unread' => $has_unread,
                    'last_read'  => $last_read,
                    'latest'     => $latest_version
                ]
            ]);

        } catch (\Exception $e) {
            return new WP_Error(
                'status_error',
                $e->getMessage(),
                ['status' => 500]
            );
        }
    }

    /**
     * Get Latest Version
     */
    private function get_latest_version() {
        $changelog = $this->get_changelog_data();
        return !empty($changelog[0]['version']) ? $changelog[0]['version'] : '1.0.0';
    }

    /**
     * Get Changelog Data
     */
    private function get_changelog_data() {
        return [
            [
                'version' => '1.5.2',
                'date'    => '2026-12-21',
                'changes' => [
                    'Tested' => [
                        'Compatibility with the latest version of WordPress.',
                    ],
                ],
            ],
            [
                'version' => '1.5.1',
                'date'    => '2026-12-02',
                'changes' => [
                    'Fixed' => [
                        'A few minor issues.',
                    ],
                    'Tested' => [
                        'Compatibility with the latest version of WordPress.',
                    ],
                ],
            ],
            [
                'version' => '1.5.0',
                'date' => '2026-11-03',
                'changes' => [
                    'Added' => [
                        'Plugin Groups — create a group, set its frontend rules once and apply them to many plugins at a time. A plugin can be in several groups and keep its own rules too; it is disabled wherever any of them says so.',
                        'Plugin Groups on multisite — create groups in Network Admin to apply them to every site, and each site can switch a network group on or off for itself.',
                    ],
                    'Tested' => [
                        'Compatibility with the latest version of WordPress.',
                    ],
                ],
            ],
            [
                'version' => '1.4.16',
                'date'    => '2026-09-09',
                'changes' => [
                    'Added' => [
                        'Multisite support — configure plugin rules once at Network Admin level and apply them across every site, with the option to override on individual sites.',
                    ],
                    'Fixed' => [
                        'Plugins activated at the network level not appearing correctly in the plugin list.',
                        '"Optimize Now" quick action not disabling the plugin on the frontend by default.',
                        'Selected page/post targeting not matching correctly across different site domains.',
                    ],
                    'Tested' => [
                        'Compatibility with the latest version of WordPress.',
                    ],
                ],
            ],
            [
                'version' => '1.4.15',
                'date'    => '2026-08-23',
                'changes' => [
                    'Fixed' => [
                        'A few minor issues.',
                    ],
                    'Tested' => [
                        'Compatibility with the latest version of WordPress.',
                    ],
                ],
            ],
            [
                'version' => '1.4.14',
                'date'    => '2026-07-23',
                'changes' => [
                    'Fixed' => [
                        'A few minor issues.',
                    ],
                    'Tested' => [
                        'Compatibility with the latest version of WordPress.',
                    ],
                ],
            ],
            [
                'version' => '1.4.13',
                'date'    => '2026-06-17',
                'changes' => [
                    'Fixed' => [
                        'Post type select dropdown in Settings page now hides already-selected items from the list.',
                    ],
                    'Tested' => [
                        'Compatibility with the latest version of WordPress.',
                    ],
                ],
            ],
            [
                'version' => '1.4.12',
                'date'    => '2026-03-25',
                'changes' => [
                    'Fixed' => [
                        'Plugin incorrectly disabled on child pages when parent page was selected.',
                        '"All Pages" now applies to homepage and child pages.',
                        '"All Posts" incorrectly firing on homepage.',
                        'Individual post URL matching not working.',
                    ],
                ],
            ],
            [
                'version' => '1.4.7',
                'date'    => '2025-10-23',
                'changes' => [
                    'Improved' => [
                        'Minor UI update and optimizations.',
                    ],
                ],
            ],
            [
                'version' => '1.4.6',
                'date'    => '2025-09-07',
                'changes' => [
                    'Updated' => [
                        'Language translation .pot file.',
                    ],
                    'Fixed' => [
                        'API request status content translation issues.',
                        'A few minor issues.',
                    ],
                ],
            ],
            [
                'version' => '1.4.5',
                'date'    => '2025-08-24',
                'changes' => [
                    'Updated' => [
                        'Language translation .pot file.',
                    ],
                    'Fixed' => [
                        'String translation issue.',
                        'A few minor issues.',
                    ],
                ],
            ],
            [
                'version' => '1.4.4',
                'date'    => '2025-08-11',
                'changes' => [
                    'Improved' => [
                        'Manage plugin list Style.',
                    ],
                    'Fixed' => [
                        'Plugin Enable/Disable Confirm popup issue in Manage Plugin List.',
                        'A few minor issues.',
                    ],
                ],
            ],
            [
                'version' => '1.4.3',
                'date'    => '2025-07-29',
                'changes' => [
                    'Updated' => [
                        'Language translation .pot file.',
                    ],
                    'Fixed' => [
                        'Infinite loading issue when an error occurs while fetching the plugin list',
                        'A few minor issues.',
                    ]
                ],
            ],
            [
                'version' => '1.4.2',
                'date'    => '2025-07-14',
                'changes' => [
                    'Improved' => [
                        'Disabled WP Plugin Manager plugin from Manage Plugin List.',
                    ],
                    'Fixed' => [
                        'A few minor issues.',
                    ]
                ],
            ],
            [
                'version' => '1.4.1',
                'date'    => '2025-06-15',
                'changes' => [
                    'Added' => [
                        'Filter Option to optimized, Not Yet Optimized, Frontend Optimized and all plugins in Manage PLugin List.',
                    ],
                    'Fixed' => [
                        'Fixed: A few minor issues.',
                    ],
                ],
            ],
            [
                'version' => '1.4.0',
                'date'    => '2025-05-21',
                'changes' => [
                    'Improvements' => [
                        'Enhanced dashboard performance.',
                        'Better UI/UX.'
                    ],
                    'Compatibility' => [
                        'Latest WordPress version.'
                    ],
                ]
            ],
            [
                'version' => '1.3.1',
                'date'    => '2025-04-17',
                'changes' => [
                    'Updated' => [
                        'Language translation .pot file.'
                    ]
                ]
            ],
            [
                'version' => '1.3.0',
                'date'    => '2025-04-17',
                'changes' => [
                    'Updated' => [
                        'Plugin text domain for improved translation support.'
                    ],
                    'Compatibility' => [
                        'Tested with the latest version of WordPress.'
                    ]
                ]
            ],
            [
                'version' => '1.2.9',
                'date'    => '2025-02-09',
                'changes' => [
                    'Improved' => [
                        'User interface for better user experience.'
                    ]
                ]
            ]
        ];
    }
    
}

// Initialize the changelog
\htpmOptions\Api\ChangeLog::instance();