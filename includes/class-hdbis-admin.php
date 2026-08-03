<?php

namespace htrxuan\hdbis;

if (!defined('ABSPATH')) {
    exit;
}

class HDBIS_Admin
{

    private static $instance = null;

    public static function get_instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        add_action('admin_menu', array($this, 'add_menu_page'));
        add_action('admin_init', array($this, 'handle_bulk_actions'));
        add_action('admin_notices', array($this, 'render_batch_result_notice'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
    }

    public function enqueue_admin_assets($hook)
    {
        if ('woocommerce_page_hdbis-waitlist' !== $hook) {
            return;
        }

        wp_enqueue_style('hdbis-admin-css', HDBIS_PLUGIN_URL . 'assets/css/hdbis-admin.css', array(), HDBIS_VERSION);
    }

    public function add_menu_page()
    {
        add_submenu_page(
            'woocommerce',
            __('Back In Stock Waitlist', 'hdwebmobile-back-in-stock-waitlist'),
            __('Waitlist', 'hdwebmobile-back-in-stock-waitlist'),
            'manage_woocommerce',
            'hdbis-waitlist',
            array($this, 'render_page')
        );
    }

    public function render_page()
    {
        require_once HDBIS_PLUGIN_DIR . 'includes/class-hdbis-admin-list-table.php';

        $table = new HDBIS_Admin_List_Table();
        $table->prepare_items();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Back In Stock Waitlist', 'hdwebmobile-back-in-stock-waitlist'); ?></h1>
            <form method="get">
                <input type="hidden" name="page" value="hdbis-waitlist" />
                <?php
                $table->search_box(__('Search email', 'hdwebmobile-back-in-stock-waitlist'), 'hdbis-subscriber-search');
                $table->display();
                ?>
            </form>
        </div>
        <?php
    }

    public function handle_bulk_actions()
    {
        if (empty($_GET['page']) || 'hdbis-waitlist' !== $_GET['page']) {
            return;
        }

        $action = isset($_REQUEST['action']) && '-1' !== $_REQUEST['action']
            ? sanitize_text_field(wp_unslash($_REQUEST['action']))
            : (isset($_REQUEST['action2']) && '-1' !== $_REQUEST['action2'] ? sanitize_text_field(wp_unslash($_REQUEST['action2'])) : '');

        if (empty($action) || empty($_REQUEST['subscriber'])) {
            return;
        }

        check_admin_referer('bulk-subscribers');

        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $ids = array_map('absint', (array) $_REQUEST['subscriber']);

        if ('delete' === $action) {
            HDBIS_Repository::delete_subscribers($ids);
            $this->redirect_with_notice(array('deleted' => count($ids)));
            return;
        }

        if ('notify_batch' === $action) {
            $pairs = array();
            foreach ($ids as $id) {
                $subscriber = HDBIS_Repository::get_subscriber_by_id($id);
                if ($subscriber) {
                    $pairs[$subscriber->product_id . ':' . $subscriber->variation_id] = array((int) $subscriber->product_id, (int) $subscriber->variation_id);
                }
            }

            $totals = array('attempted' => 0, 'notified' => 0, 'failed' => 0);
            foreach ($pairs as $pair) {
                $result = HDBIS_Notifier::get_instance()->process_restock_batch($pair[0], $pair[1]);
                $totals['attempted'] += $result['attempted'];
                $totals['notified']  += $result['notified'];
                $totals['failed']    += $result['failed'];
            }

            $this->redirect_with_notice($totals);
        }
    }

    private function redirect_with_notice($data)
    {
        set_transient('hdbis_admin_notice_' . get_current_user_id(), $data, 30);

        $url = remove_query_arg(array('action', 'action2', 'subscriber', '_wpnonce'));
        wp_safe_redirect($url);
        exit;
    }

    public function render_batch_result_notice()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check, no state change.
        if (empty($_GET['page']) || 'hdbis-waitlist' !== $_GET['page']) {
            return;
        }

        $key  = 'hdbis_admin_notice_' . get_current_user_id();
        $data = get_transient($key);

        if (!$data) {
            return;
        }

        delete_transient($key);

        if (isset($data['deleted'])) {
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html(sprintf(
                    /* translators: %d: number of deleted subscribers */
                    _n('%d subscriber deleted.', '%d subscribers deleted.', $data['deleted'], 'hdwebmobile-back-in-stock-waitlist'),
                    $data['deleted']
                ))
            );
            return;
        }

        printf(
            '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: 1: attempted count, 2: notified count, 3: failed count */
                __('Notify batch complete: %1$d attempted, %2$d notified, %3$d failed.', 'hdwebmobile-back-in-stock-waitlist'),
                $data['attempted'],
                $data['notified'],
                $data['failed']
            ))
        );
    }
}
