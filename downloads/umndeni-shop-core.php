<?php
/**
 * Plugin Name: Umndeni Shop Core
 * Description: WordPress customer accounts, Google sign-in, customer profiles and persistent shop orders for the Umndeni static shop.
 * Version: 1.8.0
 * Author: Reverb Daily Media
 * Requires at least: 6.2
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) exit;

final class Umndeni_Shop_Core {
    const VERSION = '1.8.0';
    const REST_NS = 'umndeni/v1';
    const OPTION = 'umndn_shop_settings';

    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        register_activation_hook(__FILE__, array(__CLASS__, 'activate'));
        add_action('rest_api_init', array($this, 'register_routes'));
        add_filter('rest_authentication_errors', array($this, 'allow_public_account_routes_without_nonce'), 99);
        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_post_umndn_retry_shiplogic', array($this, 'admin_retry_shiplogic'));
        add_action('admin_post_umndn_mark_packed', array($this, 'admin_mark_packed'));
        add_action('admin_post_umndn_rebuild_retry_shiplogic', array($this, 'admin_rebuild_retry_shiplogic'));
        add_action('admin_post_umndn_order_trash', array($this, 'admin_order_trash'));
        add_action('admin_post_umndn_order_restore', array($this, 'admin_order_restore'));
        add_action('admin_post_umndn_order_delete', array($this, 'admin_order_delete'));
        add_action('admin_post_umndn_orders_bulk', array($this, 'admin_orders_bulk'));
        add_action('admin_post_umndn_approve_shop_user', array($this, 'admin_approve_shop_user'));
        add_action('admin_post_umndn_send_password_reset', array($this, 'admin_send_password_reset'));
        add_action('init', array($this, 'ensure_shop_manager_role'), 1);
        add_action('init', array($this, 'google_oauth_routes'));
        add_action('rest_api_init', array($this, 'register_payfast_routes'));
        add_action('rest_api_init', array($this, 'register_bobgo_routes'));
        add_action('init', array($this, 'maybe_upgrade_schema'), 5);
    }

    private function tables() {
        global $wpdb;
        return array(
            'customers' => $wpdb->prefix . 'umndn_customers',
            'orders' => $wpdb->prefix . 'umndn_orders',
            'items' => $wpdb->prefix . 'umndn_order_items',
            'addresses' => $wpdb->prefix . 'umndn_addresses',
        );
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::instance()->tables();
        $collate = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE {$t['customers']} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            phone varchar(40) NOT NULL DEFAULT '',
            business varchar(190) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_id (user_id)
        ) $collate;");

        dbDelta("CREATE TABLE {$t['orders']} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_number varchar(32) NOT NULL,
            user_id bigint(20) unsigned NULL,
            customer_name varchar(190) NOT NULL,
            customer_email varchar(190) NOT NULL,
            customer_phone varchar(40) NOT NULL DEFAULT '',
            business varchar(190) NOT NULL DEFAULT '',
            delivery_address text NULL,
            delivery_method varchar(80) NOT NULL DEFAULT '',
            tracking_number varchar(100) NOT NULL DEFAULT '',
            tracking_url text NULL,
            shiplogic_payload longtext NULL,
            shiplogic_shipment_id varchar(100) NOT NULL DEFAULT '',
            shiplogic_tracking_reference varchar(100) NOT NULL DEFAULT '',
            shiplogic_label_url text NULL,
            shiplogic_status varchar(30) NOT NULL DEFAULT 'not_booked',
            shiplogic_tracking_history longtext NULL,
            shiplogic_error text NULL,
            trashed_at datetime NULL,
            subtotal decimal(12,2) NOT NULL DEFAULT 0.00,
            delivery_fee decimal(12,2) NOT NULL DEFAULT 0.00,
            total decimal(12,2) NOT NULL DEFAULT 0.00,
            status varchar(30) NOT NULL DEFAULT 'pending',
            payment_status varchar(30) NOT NULL DEFAULT 'unpaid',
            payment_reference varchar(100) NOT NULL DEFAULT '',
            access_token_hash char(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY order_number (order_number),
            KEY user_id (user_id),
            KEY customer_email (customer_email),
            KEY status (status)
        ) $collate;");

        dbDelta("CREATE TABLE {$t['addresses']} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            label varchar(100) NOT NULL DEFAULT '',
            recipient varchar(190) NOT NULL DEFAULT '',
            phone varchar(40) NOT NULL DEFAULT '',
            street_address varchar(255) NOT NULL,
            area varchar(190) NOT NULL DEFAULT '',
            city varchar(190) NOT NULL,
            province varchar(100) NOT NULL,
            postal_code varchar(20) NOT NULL,
            is_default tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id)
        ) $collate;");

        dbDelta("CREATE TABLE {$t['items']} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL,
            product_id varchar(100) NOT NULL,
            product_name varchar(190) NOT NULL,
            variant varchar(190) NOT NULL DEFAULT '',
            quantity int(10) unsigned NOT NULL DEFAULT 1,
            unit_price decimal(12,2) NOT NULL DEFAULT 0.00,
            line_total decimal(12,2) NOT NULL DEFAULT 0.00,
            PRIMARY KEY  (id),
            KEY order_id (order_id)
        ) $collate;");

        update_option('umndn_schema_version', self::VERSION);

        if (!get_option(self::OPTION)) {
            add_option(self::OPTION, array('google_client_id' => '', 'google_client_secret' => '', 'payfast_merchant_id' => '', 'payfast_merchant_key' => '', 'payfast_passphrase' => '', 'payfast_sandbox' => 1, 'bobgo_api_key' => '', 'bobgo_sandbox' => 1));
        }
    }

    public function maybe_upgrade_schema() {
        if (get_option('umndn_schema_version') !== self::VERSION) self::activate();
    }

    public function register_routes() {
        register_rest_route(self::REST_NS, '/shipping/webhook', array('methods' => 'POST', 'callback' => array($this, 'shiplogic_tracking_webhook'), 'permission_callback' => '__return_true'));
        register_rest_route(self::REST_NS, '/config', array(
            'methods' => 'GET', 'callback' => array($this, 'config'),
            'permission_callback' => '__return_true'
        ));
        register_rest_route(self::REST_NS, '/register', array(
            'methods' => 'POST', 'callback' => array($this, 'register_customer'),
            'permission_callback' => '__return_true'
        ));
        register_rest_route(self::REST_NS, '/login', array(
            'methods' => 'POST', 'callback' => array($this, 'login_customer'),
            'permission_callback' => '__return_true'
        ));
        register_rest_route(self::REST_NS, '/password-reset/request', array('methods' => 'POST', 'callback' => array($this, 'request_password_reset'), 'permission_callback' => '__return_true'));
        register_rest_route(self::REST_NS, '/password-reset/verify', array('methods' => 'POST', 'callback' => array($this, 'verify_password_reset'), 'permission_callback' => '__return_true'));
        register_rest_route(self::REST_NS, '/logout', array(
            'methods' => 'POST', 'callback' => array($this, 'logout_customer'),
            'permission_callback' => 'is_user_logged_in'
        ));
        register_rest_route(self::REST_NS, '/me', array(
            'methods' => 'GET', 'callback' => array($this, 'current_customer'),
            'permission_callback' => 'is_user_logged_in'
        ));
        register_rest_route(self::REST_NS, '/account', array(
            'methods' => 'POST', 'callback' => array($this, 'save_account'),
            'permission_callback' => array($this, 'valid_logged_in_request')
        ));
        register_rest_route(self::REST_NS, '/addresses', array(
            array('methods' => 'GET', 'callback' => array($this, 'customer_addresses'), 'permission_callback' => 'is_user_logged_in'),
            array('methods' => 'POST', 'callback' => array($this, 'save_address'), 'permission_callback' => array($this, 'valid_logged_in_request'))
        ));
        register_rest_route(self::REST_NS, '/addresses/(?P<id>\\d+)', array(
            'methods' => 'DELETE', 'callback' => array($this, 'delete_address'), 'permission_callback' => array($this, 'valid_logged_in_request')
        ));
        register_rest_route(self::REST_NS, '/password', array(
            'methods' => 'POST', 'callback' => array($this, 'change_password'), 'permission_callback' => array($this, 'valid_logged_in_request')
        ));
        register_rest_route(self::REST_NS, '/orders', array(
            array('methods' => 'GET', 'callback' => array($this, 'customer_orders'), 'permission_callback' => 'is_user_logged_in'),
            array('methods' => 'POST', 'callback' => array($this, 'create_order'), 'permission_callback' => '__return_true')
        ));
        register_rest_route(self::REST_NS, '/orders/(?P<id>\d+)', array(
            'methods' => 'GET', 'callback' => array($this, 'get_order'),
            'permission_callback' => '__return_true'
        ));
        register_rest_route(self::REST_NS, '/admin/orders/(?P<id>\\d+)', array(
            'methods' => 'POST', 'callback' => array($this, 'admin_update_order'),
            'permission_callback' => array($this, 'can_manage_shop')
        ));
        register_rest_route(self::REST_NS, '/admin/orders', array(
            'methods' => 'GET', 'callback' => array($this, 'admin_list_orders'),
            'permission_callback' => array($this, 'can_manage_shop')
        ));
        register_rest_route(self::REST_NS, '/admin/accounts', array(
            'methods' => 'GET', 'callback' => array($this, 'admin_list_accounts'),
            'permission_callback' => array($this, 'is_primary_shop_admin')
        ));
        register_rest_route(self::REST_NS, '/admin/access-requests', array(
            'methods' => 'GET', 'callback' => array($this, 'admin_access_requests'),
            'permission_callback' => array($this, 'can_manage_shop')
        ));
        register_rest_route(self::REST_NS, '/admin/access-requests/(?P<id>\\d+)/approve', array(
            'methods' => 'POST', 'callback' => array($this, 'admin_approve_access_request'),
            'permission_callback' => array($this, 'is_primary_shop_admin')
        ));
        register_rest_route(self::REST_NS, '/admin/password-reset', array(
            'methods' => 'POST', 'callback' => array($this, 'admin_password_reset'),
            'permission_callback' => array($this, 'is_primary_shop_admin')
        ));
        register_rest_route(self::REST_NS, '/admin/accounts/(?P<id>\\d+)', array(
            'methods' => 'DELETE', 'callback' => array($this, 'admin_delete_account'),
            'permission_callback' => array($this, 'is_primary_shop_admin')
        ));
    }

    /**
     * Public account endpoints must remain callable when the browser already
     * has a WordPress auth cookie but has no current REST nonce yet.
     * The config callback validates the signed login cookie itself and then
     * issues a fresh REST nonce for subsequent authenticated requests.
     */
    public function ensure_shop_manager_role() {
        if (!get_role('umndn_shop_manager')) add_role('umndn_shop_manager', 'Umndeni Shop Manager', array('read' => true, 'umndn_manage_shop' => true));
        $administrator = get_role('administrator');
        if ($administrator) $administrator->add_cap('umndn_manage_shop');
    }
    public function can_manage_shop() {
        return is_user_logged_in() && (current_user_can('manage_options') || current_user_can('manage_woocommerce') || current_user_can('umndn_manage_shop'));
    }
    public function is_primary_shop_admin() {
        if (!is_user_logged_in() || !current_user_can('manage_options')) return false;
        $user = wp_get_current_user();
        return strtolower($user->user_email) === 'lonwabommms@gmail.com';
    }
    public function admin_list_orders() {
        global $wpdb; $t = $this->tables();
        $orders = $wpdb->get_results("SELECT * FROM {$t['orders']} WHERE trashed_at IS NULL ORDER BY id DESC LIMIT 200");
        $out = array();
        foreach ($orders as $order) {
            $items = $wpdb->get_results($wpdb->prepare("SELECT product_name, variant, quantity, unit_price, line_total FROM {$t['items']} WHERE order_id = %d", $order->id), ARRAY_A);
            $out[] = array(
                'id' => (int) $order->id, 'order_number' => $order->order_number,
                'customer_name' => $order->customer_name, 'customer_email' => $order->customer_email,
                'customer_phone' => $order->customer_phone, 'delivery_address' => $order->delivery_address,
                'delivery_method' => $order->delivery_method, 'tracking_number' => $order->tracking_number,
                'tracking_url' => $order->tracking_url, 'shiplogic_status' => $order->shiplogic_status,
                'shiplogic_tracking_history' => json_decode((string) ($order->shiplogic_tracking_history ?? ''), true) ?: array(),
                'shiplogic_shipment_id' => $order->shiplogic_shipment_id,
                'subtotal' => (float) $order->subtotal, 'delivery_fee' => (float) $order->delivery_fee,
                'total' => (float) $order->total,
                'status' => $order->status, 'payment_status' => $order->payment_status,
                'created_at' => $order->created_at, 'items' => $items
            );
        }
        return rest_ensure_response($out);
    }
    public function admin_list_accounts() {
        $users = get_users(array('orderby' => 'display_name', 'order' => 'ASC', 'number' => 200));
        $out = array();
        foreach ($users as $user) $out[] = array('id' => (int) $user->ID, 'name' => $user->display_name, 'email' => $user->user_email, 'role' => implode(', ', $user->roles), 'status' => get_user_meta($user->ID, 'umndn_admin_access_status', true));
        return rest_ensure_response($out);
    }

    public function admin_delete_account($request) {
        if (!$this->is_primary_shop_admin()) return new WP_Error('forbidden', 'Only the primary shop administrator can delete accounts.', array('status' => 403));
        $user_id = absint($request['id']);
        $user = get_userdata($user_id);
        if (!$user) return new WP_Error('user_not_found', 'Account not found.', array('status' => 404));
        if ($user_id === get_current_user_id() || in_array('administrator', (array) $user->roles, true) || in_array('umndn_shop_manager', (array) $user->roles, true)) {
            return new WP_Error('account_protected', 'This administrator account is protected and cannot be deleted here.', array('status' => 403));
        }
        global $wpdb;
        $t = $this->tables();
        // Preserve order history and payment/shipping records, but detach it from the deleted login.
        $wpdb->update($t['orders'], array('user_id' => null, 'updated_at' => current_time('mysql')), array('user_id' => $user_id));
        $wpdb->delete($t['customers'], array('user_id' => $user_id), array('%d'));
        $wpdb->delete($t['addresses'], array('user_id' => $user_id), array('%d'));
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $deleted = wp_delete_user($user_id);
        if (!$deleted) return new WP_Error('delete_failed', 'WordPress could not delete this account.', array('status' => 500));
        return rest_ensure_response(array('success' => true, 'message' => 'Account permanently deleted. Existing orders were retained.'));
    }

    public function admin_access_requests() {
        $users = get_users(array('meta_key' => 'umndn_admin_access_status', 'meta_value' => 'pending', 'number' => 100));
        $out = array();
        foreach ($users as $user) $out[] = array('id' => (int) $user->ID, 'name' => $user->display_name, 'email' => $user->user_email, 'registered' => $user->user_registered);
        return rest_ensure_response($out);
    }
    public function admin_approve_access_request($request) {
        $user = get_userdata(absint($request['id']));
        if (!$user || strtolower($user->user_email) !== 'zinhles@umndenihealth.com' || get_user_meta($user->ID, 'umndn_admin_access_status', true) !== 'pending') return new WP_Error('not_eligible', 'This account is not an eligible pending shop-admin request.', array('status' => 404));
        $user->set_role('umndn_shop_manager');
        update_user_meta($user->ID, 'umndn_admin_access_status', 'approved');
        update_user_meta($user->ID, 'umndn_admin_access_approved_by', get_current_user_id());
        update_user_meta($user->ID, 'umndn_admin_access_approved_at', current_time('mysql'));
        return rest_ensure_response(array('success' => true, 'message' => 'Shop admin access approved.'));
    }
    public function admin_password_reset($request) {
        $user = get_userdata(absint($request->get_param('user_id')));
        if (!$user) return new WP_Error('user_not_found', 'Account not found.', array('status' => 404));
        $result = retrieve_password($user->user_login);
        if (is_wp_error($result)) return new WP_Error('reset_email_failed', $result->get_error_message(), array('status' => 500));
        return rest_ensure_response(array('success' => true, 'message' => 'Password reset link sent to ' . $user->user_email . '.'));
    }
    public function admin_approve_shop_user() {
        if (!$this->is_primary_shop_admin()) wp_die('You are not allowed to do this.');
        $user_id = absint($_POST['user_id'] ?? 0); check_admin_referer('umndn_approve_shop_user_' . $user_id);
        $user = get_userdata($user_id);
        if ($user && strtolower($user->user_email) === 'zinhles@umndenihealth.com' && get_user_meta($user_id, 'umndn_admin_access_status', true) === 'pending') {
            $user->set_role('umndn_shop_manager'); update_user_meta($user_id, 'umndn_admin_access_status', 'approved');
            update_user_meta($user_id, 'umndn_admin_access_approved_by', get_current_user_id()); update_user_meta($user_id, 'umndn_admin_access_approved_at', current_time('mysql'));
        }
        wp_safe_redirect(admin_url('admin.php?page=umndeni-access&approved=1')); exit;
    }
    public function admin_send_password_reset() {
        if (!$this->is_primary_shop_admin()) wp_die('You are not allowed to do this.');
        $user_id = absint($_POST['user_id'] ?? 0); check_admin_referer('umndn_send_password_reset');
        $user = get_userdata($user_id); $status = 'failed';
        if ($user && !is_wp_error(retrieve_password($user->user_login))) $status = 'sent';
        wp_safe_redirect(admin_url('admin.php?page=umndeni-access&reset=' . $status)); exit;
    }
    public function access_management_page() {
        if (!$this->is_primary_shop_admin()) return;
        $pending = get_users(array('meta_key' => 'umndn_admin_access_status', 'meta_value' => 'pending', 'number' => 100));
        $users = get_users(array('orderby' => 'display_name', 'order' => 'ASC', 'number' => 200));
        echo '<div class="wrap"><h1>Umndeni Access Management</h1>';
        if (isset($_GET['approved'])) echo '<div class="notice notice-success"><p>Access request approved.</p></div>';
        if (isset($_GET['reset'])) echo '<div class="notice notice-' . ($_GET['reset'] === 'sent' ? 'success' : 'error') . '"><p>' . ($_GET['reset'] === 'sent' ? 'Password reset email sent.' : 'Could not send the password reset email.') . '</p></div>';
        echo '<h2>Pending shop-admin requests</h2>';
        if (!$pending) echo '<p>No pending requests.</p>';
        foreach ($pending as $user) {
            echo '<div class="card" style="max-width:650px;padding:16px;margin:12px 0"><strong>' . esc_html($user->display_name) . '</strong><br>' . esc_html($user->user_email) . '<p>Registered: ' . esc_html($user->user_registered) . '</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="umndn_approve_shop_user"><input type="hidden" name="user_id" value="' . (int) $user->ID . '">';
            wp_nonce_field('umndn_approve_shop_user_' . (int) $user->ID); echo '<button class="button button-primary">Approve shop admin</button></form></div>';
        }
        echo '<hr><h2>Send a password reset link</h2><p>Choose an account; WordPress emails its standard one-time reset link to that account.</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="umndn_send_password_reset"><select name="user_id" required><option value="">Choose an account</option>';
        foreach ($users as $user) echo '<option value="' . (int) $user->ID . '">' . esc_html($user->display_name . ' — ' . $user->user_email) . '</option>';
        echo '</select> ';
        wp_nonce_field('umndn_send_password_reset');
        echo '<button class="button button-secondary">Send reset link</button>';
        echo '</form></div>';
    }

    public function allow_public_account_routes_without_nonce($result) {
        if (is_wp_error($result) && $result->get_error_code() === 'rest_cookie_invalid_nonce') {
            $route = rest_get_server()->get_current_route();
            $public_routes = array(
                '/' . self::REST_NS . '/config',
                '/' . self::REST_NS . '/login',
                '/' . self::REST_NS . '/register'
            );
            if (in_array($route, $public_routes, true)) return null;
        }
        return $result;
    }

    public function valid_logged_in_request($request) {
        if (!is_user_logged_in()) return false;
        $nonce = $request->get_header('X-WP-Nonce');
        return $nonce && wp_verify_nonce($nonce, 'wp_rest');
    }

    public function config() {
        // Restore the logged-in customer from the WordPress auth cookie.
        // REST cookie authentication normally requires a nonce, but this
        // endpoint supplies a fresh nonce after validating the signed cookie.
        if (!is_user_logged_in()) {
            $user_id = wp_validate_auth_cookie('', 'logged_in');
            if ($user_id) wp_set_current_user($user_id);
        }
        $settings = get_option(self::OPTION, array());
        return rest_ensure_response(array(
            'logged_in' => is_user_logged_in(),
            'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            'current_user' => is_user_logged_in() ? array('id' => get_current_user_id(), 'email' => wp_get_current_user()->user_email, 'name' => wp_get_current_user()->display_name) : null,
            'google_enabled' => !empty($settings['google_client_id']) && !empty($settings['google_client_secret']),
            'google_start_url' => home_url('/?umndn_google_start=1'),
            'currency' => 'ZAR'
        ));
    }

    private function customer_role() { return get_role('customer') ? 'customer' : 'subscriber'; }

    private function input_text($request, $key, $max = 190) {
        return sanitize_text_field((string) $request->get_param($key));
    }

    public function register_customer($request) {
        $name = $this->input_text($request, 'name');
        $email = sanitize_email((string) $request->get_param('email'));
        $phone = $this->input_text($request, 'phone', 40);
        $business = $this->input_text($request, 'business');
        $password = (string) $request->get_param('password');

        if (!$name || !is_email($email) || strlen($password) < 8) {
            return new WP_Error('invalid_registration', 'Enter your name, a valid email and a password of at least 8 characters.', array('status' => 400));
        }
        if (email_exists($email)) return new WP_Error('email_exists', 'An account already exists for this email. Please log in.', array('status' => 409));

        $username = sanitize_user(current(explode('@', $email)), true);
        if (!$username) $username = 'customer';
        $base = $username; $i = 1;
        while (username_exists($username)) { $username = $base . $i; $i++; }

        $user_id = wp_insert_user(array(
            'user_login' => $username, 'user_pass' => $password, 'user_email' => $email,
            'display_name' => $name, 'first_name' => $name, 'role' => $this->customer_role()
        ));
        if (is_wp_error($user_id)) return $user_id;

        if (strtolower($email) === 'zinhles@umndenihealth.com') update_user_meta($user_id, 'umndn_admin_access_status', 'pending');
        $this->save_customer_row($user_id, $phone, $business);
        wp_set_current_user($user_id);
        wp_set_auth_cookie($user_id, true, is_ssl());

        return rest_ensure_response(array('success' => true, 'nonce' => wp_create_nonce('wp_rest'), 'customer' => $this->customer_data($user_id)));
    }

    public function login_customer($request) {
        $identifier = sanitize_text_field((string) ($request->get_param('identifier') ?: $request->get_param('email')));
        $password = (string) $request->get_param('password');
        $user = is_email($identifier) ? get_user_by('email', sanitize_email($identifier)) : get_user_by('login', $identifier);
        if (!$user) return new WP_Error('login_failed', 'Username/email or password is incorrect.', array('status' => 401));
        $signed = wp_signon(array('user_login' => $user->user_login, 'user_password' => $password, 'remember' => true), is_ssl());
        if (is_wp_error($signed)) return new WP_Error('login_failed', 'Username/email or password is incorrect.', array('status' => 401));
        wp_set_current_user($signed->ID);
        wp_set_auth_cookie($signed->ID, true, is_ssl());
        return rest_ensure_response(array('success' => true, 'nonce' => wp_create_nonce('wp_rest'), 'customer' => $this->customer_data($signed->ID)));
    }

    public function request_password_reset($request) {
        $email = sanitize_email((string) $request->get_param('email'));
        if (!is_email($email)) return new WP_Error('invalid_email', 'Please enter a valid email address.', array('status' => 400));
        $user = get_user_by('email', $email);
        if (!$user) return new WP_Error('email_not_registered', 'This email address is not registered as an account on Umndeni.', array('status' => 404));
        $key = 'umndn_reset_' . hash('sha256', strtolower($email));
        $attempt_key = 'umndn_reset_rate_' . hash('sha256', strtolower($email) . '|' . (isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field($_SERVER['REMOTE_ADDR']) : ''));
        $attempts = (int) get_transient($attempt_key);
        if ($attempts >= 3) return new WP_Error('rate_limited', 'Too many reset requests. Please try again in 30 minutes.', array('status' => 429));
        set_transient($attempt_key, $attempts + 1, 30 * MINUTE_IN_SECONDS);
        $code = (string) random_int(100000, 999999);
        set_transient($key, array('user_id' => (int) $user->ID, 'hash' => wp_hash_password($code), 'attempts' => 0), 10 * MINUTE_IN_SECONDS);
        $subject = 'Umndeni password reset code';
        $message = "Your Umndeni password reset code is: {$code}\n\nThis code expires in 10 minutes and can be used once. If you did not request this, you can ignore this email.";
        if (!wp_mail($email, $subject, $message)) { delete_transient($key); return new WP_Error('email_failed', 'We could not send the reset email. Please try again later.', array('status' => 500)); }
        return rest_ensure_response(array('success' => true, 'message' => 'A six-digit reset code has been emailed to you.'));
    }

    public function verify_password_reset($request) {
        $email = sanitize_email((string) $request->get_param('email'));
        $code = preg_replace('/\\D/', '', (string) $request->get_param('code'));
        $password = (string) $request->get_param('password');
        $confirm = (string) $request->get_param('confirm_password');
        if (!is_email($email) || strlen($code) !== 6) return new WP_Error('invalid_input', 'Enter a valid email and six-digit code.', array('status' => 400));
        if (strlen($password) < 8) return new WP_Error('weak_password', 'Your password must be at least 8 characters.', array('status' => 400));
        if ($password !== $confirm) return new WP_Error('password_mismatch', 'Your passwords do not match.', array('status' => 400));
        $key = 'umndn_reset_' . hash('sha256', strtolower($email));
        $record = get_transient($key);
        if (!$record) return new WP_Error('expired_code', 'Your code has expired. Please request a new one.', array('status' => 400));
        if ((int) $record['attempts'] >= 5) { delete_transient($key); return new WP_Error('attempt_limit', 'Too many incorrect attempts. Request a new code.', array('status' => 429)); }
        if (!wp_check_password($code, $record['hash'])) {
            $record['attempts'] = (int) $record['attempts'] + 1; set_transient($key, $record, 10 * MINUTE_IN_SECONDS);
            return new WP_Error('incorrect_code', 'That six-digit code is incorrect.', array('status' => 400));
        }
        $user = get_userdata((int) $record['user_id']);
        if (!$user || strtolower($user->user_email) !== strtolower($email)) { delete_transient($key); return new WP_Error('reset_invalid', 'This reset request is invalid. Please request a new code.', array('status' => 400)); }
        wp_set_password($password, $user->ID);
        delete_transient($key);
        return rest_ensure_response(array('success' => true, 'message' => 'Your password has been reset. You can now log in.'));
    }

    public function logout_customer() {
        wp_logout();
        return rest_ensure_response(array('success' => true));
    }

    private function save_customer_row($user_id, $phone, $business) {
        global $wpdb;
        $t = $this->tables();
        $now = current_time('mysql');
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t['customers']} WHERE user_id = %d", $user_id));
        $data = array('phone' => $phone, 'business' => $business, 'updated_at' => $now);
        if ($exists) $wpdb->update($t['customers'], $data, array('user_id' => $user_id));
        else $wpdb->insert($t['customers'], $data + array('user_id' => $user_id, 'created_at' => $now));
    }

    private function customer_data($user_id) {
        global $wpdb;
        $user = get_userdata($user_id);
        if (!$user) return null;
        $t = $this->tables();
        $row = $wpdb->get_row($wpdb->prepare("SELECT phone, business FROM {$t['customers']} WHERE user_id = %d", $user_id), ARRAY_A);
        return array(
            'id' => (int) $user_id, 'name' => $user->display_name, 'email' => $user->user_email,
            'phone' => $row ? $row['phone'] : '', 'business' => $row ? $row['business'] : ''
        );
    }

    public function current_customer() {
        return rest_ensure_response(array('customer' => $this->customer_data(get_current_user_id())));
    }

    public function save_account($request) {
        $user_id = get_current_user_id();
        $name = $this->input_text($request, 'name');
        $email = sanitize_email((string) $request->get_param('email'));
        if (!$name || !is_email($email)) return new WP_Error('invalid_details', 'Please enter a name and valid email.', array('status' => 400));
        $existing = get_user_by('email', $email);
        if ($existing && (int) $existing->ID !== $user_id) return new WP_Error('email_in_use', 'That email is already used by another account.', array('status' => 409));
        $updated = wp_update_user(array('ID' => $user_id, 'display_name' => $name, 'first_name' => $name, 'user_email' => $email));
        if (is_wp_error($updated)) return $updated;
        $this->save_customer_row($user_id, $this->input_text($request, 'phone', 40), $this->input_text($request, 'business'));
        return rest_ensure_response(array('success' => true, 'customer' => $this->customer_data($user_id)));
    }

    public function customer_addresses() {
        global $wpdb;
        $t = $this->tables();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id,label,recipient,phone,street_address,area,city,province,postal_code,is_default FROM {$t['addresses']} WHERE user_id = %d ORDER BY is_default DESC, id DESC", get_current_user_id()), ARRAY_A);
        return rest_ensure_response($rows);
    }

    public function save_address($request) {
        global $wpdb;
        $t = $this->tables();
        $user_id = get_current_user_id();
        $data = array(
            'label' => $this->input_text($request, 'label', 100),
            'recipient' => $this->input_text($request, 'recipient'),
            'phone' => $this->input_text($request, 'phone', 40),
            'street_address' => $this->input_text($request, 'street_address', 255),
            'area' => $this->input_text($request, 'area'),
            'city' => $this->input_text($request, 'city'),
            'province' => $this->input_text($request, 'province', 100),
            'postal_code' => $this->input_text($request, 'postal_code', 20),
            'updated_at' => current_time('mysql')
        );
        if (!$data['street_address'] || !$data['city'] || !$data['province'] || !$data['postal_code']) {
            return new WP_Error('address_required', 'Enter a street address, city, province and postal code.', array('status' => 400));
        }
        $id = absint($request->get_param('id'));
        $is_default = (bool) $request->get_param('is_default');
        if ($is_default || !$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['addresses']} WHERE user_id = %d", $user_id))) {
            $wpdb->update($t['addresses'], array('is_default' => 0), array('user_id' => $user_id));
            $is_default = true;
        }
        $data['is_default'] = $is_default ? 1 : 0;
        if ($id) {
            $updated = $wpdb->update($t['addresses'], $data, array('id' => $id, 'user_id' => $user_id));
            if ($updated === false || $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t['addresses']} WHERE id = %d AND user_id = %d", $id, $user_id)) === null) {
                return new WP_Error('address_not_found', 'That saved address could not be found.', array('status' => 404));
            }
        } else {
            $data['user_id'] = $user_id;
            $data['created_at'] = current_time('mysql');
            if (!$wpdb->insert($t['addresses'], $data)) return new WP_Error('address_save_failed', 'The address could not be saved.', array('status' => 500));
        }
        return rest_ensure_response(array('success' => true, 'addresses' => $this->customer_addresses()->get_data()));
    }

    public function delete_address($request) {
        global $wpdb;
        $t = $this->tables();
        $id = absint($request['id']);
        $deleted = $wpdb->delete($t['addresses'], array('id' => $id, 'user_id' => get_current_user_id()));
        if (!$deleted) return new WP_Error('address_not_found', 'That saved address could not be found.', array('status' => 404));
        return rest_ensure_response(array('success' => true));
    }

    public function change_password($request) {
        $user = wp_get_current_user();
        $current = (string) $request->get_param('current_password');
        $new = (string) $request->get_param('new_password');
        $confirm = (string) $request->get_param('confirm_password');
        if (!$current || !wp_check_password($current, $user->user_pass, $user->ID)) return new WP_Error('wrong_password', 'Your current password is incorrect.', array('status' => 403));
        if (strlen($new) < 8) return new WP_Error('weak_password', 'Your new password must be at least 8 characters.', array('status' => 400));
        if ($new !== $confirm) return new WP_Error('password_mismatch', 'The new passwords do not match.', array('status' => 400));
        wp_set_password($new, $user->ID);
        return rest_ensure_response(array('success' => true, 'message' => 'Your password has been changed. Please log in again.'));
    }

    private function catalog() {
        return array(
            'umndeni-petroleum-jelly-125ml-80' => array('name' => 'Umndeni Petroleum Jelly', 'variant' => '80 units × 125ml', 'price' => 1800.00, 'parcel_key' => '125ml80'),
            'umndeni-petroleum-jelly-125ml-24' => array('name' => 'Umndeni Petroleum Jelly', 'variant' => '24 units × 125ml', 'price' => 540.00, 'parcel_key' => '125ml24'),
            'umndeni-petroleum-jelly-250ml-48' => array('name' => 'Umndeni Petroleum Jelly', 'variant' => '48 units × 250ml', 'price' => 1920.00, 'parcel_key' => '250ml48')
        );
    }

    public function register_bobgo_routes() {
        register_rest_route(self::REST_NS, '/shipping/quote', array(
            'methods' => 'POST', 'callback' => array($this, 'bobgo_quote'),
            'permission_callback' => '__return_true'
        ));
    }

    private function bobgo_address_settings($settings) {
        return array(
            'type' => 'business',
            'company' => sanitize_text_field($settings['bobgo_collection_company'] ?? ''),
            'street_address' => sanitize_text_field($settings['bobgo_collection_street'] ?? ''),
            'local_area' => sanitize_text_field($settings['bobgo_collection_area'] ?? ''),
            'city' => sanitize_text_field($settings['bobgo_collection_city'] ?? ''),
            'zone' => sanitize_text_field($settings['bobgo_collection_zone'] ?? ''),
            'country' => 'ZA',
            'code' => sanitize_text_field($settings['bobgo_collection_code'] ?? '')
        );
    }

    private function get_shiplogic_webhook_secret() {
        $settings = get_option(self::OPTION, array());
        $secret = (string) ($settings['shiplogic_webhook_secret'] ?? '');
        if ($secret === '') {
            $secret = wp_generate_password(64, false, false);
            $settings['shiplogic_webhook_secret'] = $secret;
            update_option(self::OPTION, $settings);
        }
        return $secret;
    }

    public function shiplogic_tracking_webhook($request) {
        global $wpdb;
        $expected = $this->get_shiplogic_webhook_secret();
        $provided = (string) $request->get_param('token');
        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            return new WP_Error('webhook_forbidden', 'Invalid webhook token.', array('status' => 403));
        }
        $payload = $request->get_json_params();
        if (!is_array($payload)) return new WP_Error('invalid_webhook', 'Invalid tracking notification.', array('status' => 400));
        if (isset($payload['shipment_id']) || isset($payload['id'])) $payload = array($payload);
        $t = $this->tables();
        $processed = 0;
        foreach ($payload as $event) {
            if (!is_array($event)) continue;
            $shipment_id = sanitize_text_field((string) ($event['shipment_id'] ?? $event['id'] ?? ''));
            $tracking = sanitize_text_field((string) ($event['custom_tracking_reference'] ?? $event['short_tracking_reference'] ?? $event['tracking_reference'] ?? ''));
            if ($shipment_id === '' && $tracking === '') continue;
            $order = null;
            if ($shipment_id !== '') $order = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['orders']} WHERE shiplogic_shipment_id = %s LIMIT 1", $shipment_id));
            if (!$order && $tracking !== '') $order = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['orders']} WHERE shiplogic_tracking_reference = %s OR tracking_number = %s ORDER BY id DESC LIMIT 1", $tracking, $tracking));
            if (!$order) continue;
            $raw_status = sanitize_key((string) ($event['status'] ?? ''));
            if ($raw_status === '') continue;
            $normal_status = str_replace('_', '-', $raw_status);
            $order_status = null;
            $error = '';
            if (in_array($normal_status, array('delivered', 'delivery-complete', 'completed'), true) || !empty($event['shipment_delivered_date'])) {
                $order_status = 'completed';
            } elseif (in_array($normal_status, array('collected', 'collection-complete', 'picked-up', 'in-transit', 'out-for-delivery', 'at-destination-hub', 'at-origin-hub'), true)) {
                if ($order->payment_status === 'paid') $order_status = 'shipped';
            } elseif (strpos($normal_status, 'failed') !== false || strpos($normal_status, 'exception') !== false || strpos($normal_status, 'returned') !== false || strpos($normal_status, 'cancelled') !== false) {
                $error = 'Courier tracking update: ' . $normal_status;
            }
            $history = json_decode((string) ($order->shiplogic_tracking_history ?? ''), true);
            if (!is_array($history)) $history = array();
            $last = end($history);
            $event_time = sanitize_text_field((string) ($event['shipment_time_modified'] ?? $event['shipment_delivered_date'] ?? current_time('mysql', true)));
            if (!is_array($last) || ($last['status'] ?? '') !== $normal_status || ($last['time'] ?? '') !== $event_time) {
                $history[] = array('status' => $normal_status, 'time' => $event_time, 'shipment_id' => $shipment_id, 'tracking_reference' => $tracking, 'delivered_date' => sanitize_text_field((string) ($event['shipment_delivered_date'] ?? '')));
                if (count($history) > 50) $history = array_slice($history, -50);
            }
            $updates = array('shiplogic_status' => substr($normal_status, 0, 30), 'shiplogic_tracking_history' => wp_json_encode($history), 'updated_at' => current_time('mysql'));
            if ($order_status !== null && $order->payment_status === 'paid') $updates['status'] = $order_status;
            if ($error !== '') $updates['shiplogic_error'] = $error;
            $wpdb->update($t['orders'], $updates, array('id' => (int) $order->id));
            $processed++;
        }
        return rest_ensure_response(array('success' => true, 'processed' => $processed));
    }

    public function bobgo_quote($request) {
        $settings = get_option(self::OPTION, array());
        $api_key = trim((string) ($settings['courier_guy_api_key'] ?? ''));
        $collection = $this->bobgo_address_settings($settings);

        if (!$api_key || empty($collection['street_address']) || empty($collection['city']) || empty($collection['zone']) || empty($collection['code'])) {
            return new WP_Error('shiplogic_not_configured', 'The Courier Guy delivery settings are incomplete. Please contact the shop.', array('status' => 503));
        }

        $items = $request->get_param('items');
        if (!is_array($items) || empty($items) || count($items) > 30) {
            return new WP_Error('invalid_items', 'Your cart does not contain valid items.', array('status' => 400));
        }

        $catalog = $this->catalog();
        $shiplogic_parcels = array();
        $clean_items = array();
        $subtotal = 0.0;

        foreach ($items as $item) {
            $pid = isset($item['product_id']) ? sanitize_key($item['product_id']) : '';
            // Accept legacy cart identifiers during the product-name transition.
            if ($pid === 'umndeni-petroleum-jelly-100g') $pid = 'umndeni-petroleum-jelly-125ml-80';
            if ($pid === 'umndeni-petroleum-jelly-250g') $pid = 'umndeni-petroleum-jelly-250ml-48';
            $qty = isset($item['quantity']) ? absint($item['quantity']) : 0;
            if (!isset($catalog[$pid]) || $qty < 1 || $qty > 100) {
                return new WP_Error('invalid_item', 'One or more order items are invalid.', array('status' => 400));
            }

            $p = $catalog[$pid];
            $parcel_key = $p['parcel_key'];
            // Retain existing saved dimensions for the two renamed package sizes.
            $prefix = array('125ml80' => 'bobgo_100g_', '125ml24' => 'bobgo_125ml24_', '250ml48' => 'bobgo_250g_')[$parcel_key];
            $length = (float) ($settings[$prefix . 'length'] ?? 0);
            $width = (float) ($settings[$prefix . 'width'] ?? 0);
            $height = (float) ($settings[$prefix . 'height'] ?? 0);
            $weight = (float) ($settings[$prefix . 'weight'] ?? 0);

            if ($length <= 0 || $width <= 0 || $height <= 0 || $weight <= 0) {
                return new WP_Error('shiplogic_parcels_missing', 'Parcel measurements have not been configured yet. Please contact the shop.', array('status' => 503));
            }

            $subtotal += $p['price'] * $qty;
            $clean_items[] = array('product_id' => $pid, 'quantity' => $qty);
            for ($i = 0; $i < $qty; $i++) {
                $shiplogic_parcels[] = array(
                    'parcel_description' => $p['name'] . ' - ' . $p['variant'],
                    'submitted_length_cm' => $length,
                    'submitted_width_cm' => $width,
                    'submitted_height_cm' => $height,
                    'submitted_weight_kg' => $weight
                );
            }
        }

        $delivery = $request->get_param('delivery_address');
        if (!is_array($delivery)) return new WP_Error('delivery_required', 'Please enter your delivery address.', array('status' => 400));
        $address = array(
            'type' => 'residential',
            'street_address' => sanitize_text_field($delivery['street_address'] ?? ''),
            'local_area' => sanitize_text_field($delivery['local_area'] ?? ''),
            'city' => sanitize_text_field($delivery['city'] ?? ''),
            'zone' => sanitize_text_field($delivery['zone'] ?? ''),
            'country' => 'ZA',
            'code' => sanitize_text_field($delivery['code'] ?? '')
        );
        if (!$address['street_address'] || !$address['city'] || !$address['zone'] || !$address['code']) {
            return new WP_Error('delivery_required', 'Please complete your street address, city, province and postal code.', array('status' => 400));
        }

        $base = (($settings['courier_guy_environment'] ?? 'sandbox') === 'live')
            ? 'https://api.portal.thecourierguy.co.za/v2'
            : 'https://api.shiplogic.com/v2';

        $payload = array(
            'collection_address' => $collection,
            'delivery_address' => $address,
            'parcels' => $shiplogic_parcels,
            'declared_value' => (int) round($subtotal)
        );

        $response = wp_remote_post($base . '/rates', array(
            'timeout' => 25,
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'body' => wp_json_encode($payload)
        ));

        if (is_wp_error($response)) {
            return new WP_Error('shiplogic_unavailable', 'We could not reach The Courier Guy. Please try again.', array('status' => 502));
        }

        $status = wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);
        $body = json_decode($raw_body, true);
        if ($status < 200 || $status >= 300 || !is_array($body)) {
            // Log only courier error details, never credentials or customer address fields.
            $diagnostic = array('http_status' => (int) $status);
            if (is_array($body)) {
                foreach (array('error', 'errors', 'message', 'detail', 'code') as $field) {
                    if (isset($body[$field])) $diagnostic[$field] = $body[$field];
                }
            } else {
                $diagnostic['response'] = substr(wp_strip_all_tags((string) $raw_body), 0, 1000);
            }
            error_log('[Umndeni ShipLogic quote] ' . wp_json_encode($diagnostic));
            return new WP_Error('shiplogic_quote_failed', 'The Courier Guy could not return delivery options. Please check the delivery address and courier account settings.', array('status' => 502));
        }

        $rates = isset($body['rates']) && is_array($body['rates']) ? $body['rates'] : array();
        $safe_rates = array();
        foreach ($rates as $rate) {
            if (!is_array($rate)) continue;
            $service = isset($rate['service_level']) && is_array($rate['service_level']) ? $rate['service_level'] : array();
            $service_code = sanitize_text_field((string) ($service['code'] ?? $rate['service_level_code'] ?? ''));
            $service_name = sanitize_text_field((string) ($service['name'] ?? $rate['service_level_name'] ?? $service_code));
            $service_id = (string) ($service['id'] ?? $rate['service_level_id'] ?? $service_code);
            $price = (float) ($rate['rate'] ?? 0);
            if ($service_id === '' || $service_code === '' || $price < 0 || $price > 5000) continue;

            $safe_rates[] = array(
                'id' => $service_id,
                'provider_slug' => sanitize_key((string) ($rate['provider']['slug'] ?? $rate['provider_slug'] ?? 'tcg')),
                'service_name' => $service_name,
                'service_code' => $service_code,
                'total_price' => $price,
                'min_delivery_date' => sanitize_text_field((string) ($service['delivery_date_from'] ?? $rate['estimated_delivery_from'] ?? '')),
                'max_delivery_date' => sanitize_text_field((string) ($service['delivery_date_to'] ?? $rate['estimated_delivery_to'] ?? '')),
                'type' => 'door'
            );
        }

        if (!$safe_rates) {
            return rest_ensure_response(array('success' => true, 'rates' => array(), 'message' => 'No delivery services are available for this address.'));
        }

        $token = wp_generate_password(48, false, false);
        set_transient('umndn_shiplogic_quote_' . hash('sha256', $token), array(
            'rates' => $safe_rates,
            'items' => $clean_items,
            'address' => $address,
            'collection' => $collection,
            'parcels' => $shiplogic_parcels,
            'subtotal' => $subtotal
        ), 5 * MINUTE_IN_SECONDS);

        return rest_ensure_response(array('success' => true, 'quote_token' => $token, 'rates' => $safe_rates));
    }

    public function create_order($request) {
        global $wpdb;
        $items = $request->get_param('items');
        if (!is_array($items) || empty($items) || count($items) > 30) return new WP_Error('invalid_items', 'Your order does not contain valid items.', array('status' => 400));
        $name = $this->input_text($request, 'name');
        $email = sanitize_email((string) $request->get_param('email'));
        if (!$name || !is_email($email)) return new WP_Error('customer_required', 'A name and valid email are required.', array('status' => 400));

        $catalog = $this->catalog();
        $clean_items = array(); $subtotal = 0;
        foreach ($items as $item) {
            $pid = isset($item['product_id']) ? sanitize_key($item['product_id']) : '';
            $qty = isset($item['quantity']) ? absint($item['quantity']) : 0;
            if (!isset($catalog[$pid]) || $qty < 1 || $qty > 100) return new WP_Error('invalid_item', 'One or more order items are invalid.', array('status' => 400));
            $p = $catalog[$pid]; $line = $p['price'] * $qty; $subtotal += $line;
            $clean_items[] = array('product_id' => $pid, 'product_name' => $p['name'], 'variant' => $p['variant'], 'quantity' => $qty, 'unit_price' => $p['price'], 'line_total' => $line);
        }
        $quote_token = sanitize_text_field((string) $request->get_param('quote_token'));
        $quote = $quote_token ? get_transient('umndn_shiplogic_quote_' . hash('sha256', $quote_token)) : false;
        if (!$quote || !isset($quote['rates'], $quote['items'], $quote['subtotal'])) {
            return new WP_Error('delivery_quote_expired', 'Your delivery quote has expired. Please get a new quote.', array('status' => 400));
        }
        $selected_rate_id = sanitize_text_field((string) $request->get_param('rate_id'));
        $selected_rate = null;
        foreach ($quote['rates'] as $rate) if ((string) $rate['id'] === $selected_rate_id) { $selected_rate = $rate; break; }
        if (!$selected_rate || count($clean_items) !== count($quote['items'])) {
            return new WP_Error('invalid_delivery_quote', 'Please select a valid delivery option and request a fresh quote.', array('status' => 400));
        }
        foreach ($clean_items as $index => $item) {
            if ($item['product_id'] !== $quote['items'][$index]['product_id'] || (int) $item['quantity'] !== (int) $quote['items'][$index]['quantity']) {
                return new WP_Error('quote_cart_mismatch', 'Your cart changed after the delivery quote. Please request a new quote.', array('status' => 409));
            }
        }
        if (abs($subtotal - (float) $quote['subtotal']) > 0.01) {
            return new WP_Error('quote_total_mismatch', 'Your order total changed. Please request a new delivery quote.', array('status' => 409));
        }
        $delivery_fee = (float) $selected_rate['total_price'];
        $delivery_address = $quote['address']['street_address'] . ', ' . $quote['address']['local_area'] . ', ' . $quote['address']['city'] . ', ' . $quote['address']['zone'] . ', ' . $quote['address']['code'] . ', South Africa';
        $delivery_method = $selected_rate['service_name'] . ' (' . $selected_rate['service_code'] . ')';
        $user_id = is_user_logged_in() ? get_current_user_id() : null;
        $access_token = wp_generate_password(48, false, false);
        $t = $this->tables(); $now = current_time('mysql');
        $number = 'UMN-' . gmdate('ymd') . '-' . strtoupper(wp_generate_password(6, false, false));
        $shiplogic_payload = array(
            'provider_slug' => $selected_rate['provider_slug'] ?? 'tcg',
            'service_level_code' => $selected_rate['service_code'],
            'collection_address' => $quote['collection'],
            'delivery_address' => $quote['address'],
            'collection_contact' => array('name' => sanitize_text_field($quote['collection']['company'] ?? 'Umndeni'), 'email' => sanitize_email(get_option('admin_email'))),
            'delivery_contact' => array('name' => $name, 'email' => $email, 'mobile_number' => $this->input_text($request, 'phone', 40)),
            'parcels' => $quote['parcels'],
            'declared_value' => (int) round($subtotal),
            'customer_reference' => $number
        );
        $wpdb->insert($t['orders'], array(
            'order_number' => $number, 'user_id' => $user_id, 'customer_name' => $name, 'customer_email' => $email,
            'customer_phone' => $this->input_text($request, 'phone', 40), 'business' => $this->input_text($request, 'business'),
            'delivery_address' => $delivery_address,
            'delivery_method' => $delivery_method,
            'shiplogic_payload' => wp_json_encode($shiplogic_payload),
            'shiplogic_status' => 'awaiting_payment',
            'subtotal' => $subtotal, 'delivery_fee' => $delivery_fee, 'total' => $subtotal + $delivery_fee,
            'status' => 'pending', 'payment_status' => 'pending', 'access_token_hash' => hash('sha256', $access_token), 'created_at' => $now, 'updated_at' => $now
        ));
        $order_id = (int) $wpdb->insert_id;
        if (!$order_id) return new WP_Error('order_failed', 'The order could not be saved. Please try again.', array('status' => 500));
        foreach ($clean_items as $item) $wpdb->insert($t['items'], $item + array('order_id' => $order_id));
        delete_transient('umndn_shiplogic_quote_' . hash('sha256', $quote_token));
        return new WP_REST_Response(array('success' => true, 'order_id' => $order_id, 'order_number' => $number, 'total' => $subtotal + $delivery_fee, 'payment_status' => 'pending', 'payment_token' => $access_token), 201);
    }

    private function order_data($order) {
        global $wpdb;
        $t = $this->tables();
        $items = $wpdb->get_results($wpdb->prepare("SELECT product_id, product_name, variant, quantity, unit_price, line_total FROM {$t['items']} WHERE order_id = %d", $order->id), ARRAY_A);
        return array(
            'id' => (int) $order->id, 'order_number' => $order->order_number,
            'name' => $order->customer_name, 'email' => $order->customer_email,
            'phone' => $order->customer_phone, 'business' => $order->business,
            'delivery_address' => $order->delivery_address, 'delivery_method' => $order->delivery_method,
            'tracking_number' => $order->tracking_number ?? '', 'tracking_url' => $order->tracking_url ?? '',
            'shiplogic_status' => $order->shiplogic_status ?? 'not_booked',
            'shiplogic_tracking_history' => json_decode((string) ($order->shiplogic_tracking_history ?? ''), true) ?: array(),
            'shiplogic_tracking_reference' => $order->shiplogic_tracking_reference ?? '',
            'shiplogic_label_url' => $order->shiplogic_label_url ?? '',
            'shiplogic_error' => $order->shiplogic_error ?? '',
            'subtotal' => (float) $order->subtotal, 'delivery_fee' => (float) $order->delivery_fee,
            'total' => (float) $order->total, 'status' => $order->status,
            'payment_status' => $order->payment_status, 'created_at' => $order->created_at, 'items' => $items
        );
    }

    public function customer_orders() {
        global $wpdb;
        if (!is_user_logged_in()) return new WP_Error('not_logged_in', 'Please log in to view your orders.', array('status' => 401));
        $t = $this->tables();
        $user_id = get_current_user_id();
        $user = wp_get_current_user();
        $email = sanitize_email($user->user_email);
        // Match orders by account ID OR exact account email. Checkout can run without
        // the WordPress login cookie, and older orders may have been saved with a
        // stale/non-matching user_id. The email is the verified checkout identity.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t['orders']} WHERE trashed_at IS NULL AND (user_id = %d OR LOWER(TRIM(customer_email)) = LOWER(%s)) ORDER BY id DESC LIMIT 100",
            $user_id,
            $email
        ));
        if ($rows) {
            foreach ($rows as $row) {
                if (empty($row->user_id)) {
                    $wpdb->query($wpdb->prepare(
                        "UPDATE {$t['orders']} SET user_id = %d, updated_at = %s WHERE id = %d AND (user_id IS NULL OR user_id = 0)",
                        $user_id,
                        current_time('mysql'),
                        (int) $row->id
                    ));
                    $row->user_id = $user_id;
                }
            }
        }
        return rest_ensure_response(array_map(array($this, 'order_data'), $rows));
    }

    public function get_order($request) {
        global $wpdb;
        $t = $this->tables();
        $order = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['orders']} WHERE id = %d", absint($request['id'])));
        if (!$order) return new WP_Error('not_found', 'Order not found.', array('status' => 404));
        if (!current_user_can('manage_options')) {
            if (!is_user_logged_in()) return new WP_Error('forbidden', 'You are not allowed to view this order.', array('status' => 403));
            $user = wp_get_current_user();
            $owns_by_id = (int) $order->user_id === get_current_user_id();
            $owns_by_email = strtolower(trim((string) $order->customer_email)) === strtolower(trim((string) $user->user_email));
            if (!$owns_by_id && !$owns_by_email) return new WP_Error('forbidden', 'You are not allowed to view this order.', array('status' => 403));
        }
        return rest_ensure_response($this->order_data($order));
    }

    public function admin_update_order($request) {
        global $wpdb;
        $allowed_status = array('pending', 'processing', 'packed', 'shipped', 'completed', 'cancelled');
        $allowed_payment = array('unpaid', 'pending', 'paid', 'failed', 'refunded');
        $status = sanitize_key((string) $request->get_param('status'));
        $payment = sanitize_key((string) $request->get_param('payment_status'));
        if (!in_array($status, $allowed_status, true) || !in_array($payment, $allowed_payment, true)) {
            return new WP_Error('invalid_status', 'Invalid order or payment status.', array('status' => 400));
        }
        $t = $this->tables();
        $updates = array('status' => $status, 'payment_status' => $payment, 'updated_at' => current_time('mysql'));
        if ($request->get_param('tracking_number') !== null) $updates['tracking_number'] = sanitize_text_field((string) $request->get_param('tracking_number'));
        if ($request->get_param('tracking_url') !== null) {
            $url = esc_url_raw((string) $request->get_param('tracking_url'));
            if ($url && !wp_http_validate_url($url)) return new WP_Error('invalid_tracking_url', 'Enter a valid tracking URL.', array('status' => 400));
            $updates['tracking_url'] = $url;
        }
        $wpdb->update($t['orders'], $updates, array('id' => absint($request['id'])));
        return rest_ensure_response(array('success' => true));
    }


    public function register_payfast_routes() {
        register_rest_route(self::REST_NS, '/orders/(?P<id>\\d+)/payfast', array(
            'methods' => 'POST', 'callback' => array($this, 'start_payfast_payment'),
            'permission_callback' => '__return_true'
        ));
        register_rest_route(self::REST_NS, '/payfast/itn', array(
            'methods' => 'POST', 'callback' => array($this, 'payfast_itn'),
            'permission_callback' => '__return_true'
        ));
    }

    private function payfast_settings() {
        return get_option(self::OPTION, array());
    }

    private function payfast_signature($data, $passphrase = '') {
        unset($data['signature']);
        $parts = array();
        foreach ($data as $key => $value) {
            if ($value !== '' && $value !== null) $parts[] = $key . '=' . urlencode(trim((string) $value));
        }
        $query = implode('&', $parts);
        if ($passphrase !== '') $query .= '&passphrase=' . urlencode(trim($passphrase));
        return md5($query);
    }

    public function start_payfast_payment($request) {
        global $wpdb;
        $settings = $this->payfast_settings();
        if (empty($settings['payfast_merchant_id']) || empty($settings['payfast_merchant_key'])) {
            return new WP_Error('payfast_not_configured', 'PayFast has not been configured by the shop administrator.', array('status' => 503));
        }
        $t = $this->tables();
        $order = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['orders']} WHERE id = %d", absint($request['id'])));
        if (!$order) return new WP_Error('order_not_found', 'Order not found.', array('status' => 404));
        $token = sanitize_text_field((string) $request->get_param('payment_token'));
        $is_owner = is_user_logged_in() && (int) $order->user_id === get_current_user_id();
        $is_guest_token = $token && !empty($order->access_token_hash) && hash_equals($order->access_token_hash, hash('sha256', $token));
        if (!$is_owner && !$is_guest_token && !current_user_can('manage_options')) {
            return new WP_Error('forbidden', 'You are not authorised to pay for this order.', array('status' => 403));
        }
        if ($order->payment_status === 'paid') return new WP_Error('already_paid', 'This order has already been paid.', array('status' => 409));
        $amount = number_format((float) $order->total, 2, '.', '');
        if ((float) $amount < 5) return new WP_Error('minimum_amount', 'PayFast requires a payment of at least R5.00.', array('status' => 400));
        $first = sanitize_text_field((string) strtok($order->customer_name, ' '));
        $last = trim(substr($order->customer_name, strlen($first)));
        $base = home_url('/shop/confirmation.html');
        $data = array(
            'merchant_id' => (string) $settings['payfast_merchant_id'],
            'merchant_key' => (string) $settings['payfast_merchant_key'],
            'return_url' => add_query_arg(array('payment' => 'return', 'order' => rawurlencode($order->order_number)), $base),
            'cancel_url' => add_query_arg(array('payment' => 'cancel', 'order' => rawurlencode($order->order_number)), $base),
            'notify_url' => rest_url(self::REST_NS . '/payfast/itn'),
            'name_first' => $first,
            'name_last' => $last,
            'email_address' => $order->customer_email,
            'm_payment_id' => $order->order_number,
            'amount' => $amount,
            'item_name' => 'Umndeni Shop Order ' . $order->order_number
        );
        $data['signature'] = $this->payfast_signature($data, (string) ($settings['payfast_passphrase'] ?? ''));
        $wpdb->update($t['orders'], array('payment_status' => 'pending', 'updated_at' => current_time('mysql')), array('id' => $order->id));
        return rest_ensure_response(array(
            'success' => true,
            'action' => !empty($settings['payfast_sandbox']) ? 'https://sandbox.payfast.co.za/eng/process' : 'https://www.payfast.co.za/eng/process',
            'fields' => $data
        ));
    }

    private function payfast_valid_source_ip() {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        if (!$remote || !filter_var($remote, FILTER_VALIDATE_IP)) return false;
        $hosts = array('www.payfast.co.za', 'w1w.payfast.co.za', 'w2w.payfast.co.za', 'sandbox.payfast.co.za');
        $ips = array();
        foreach ($hosts as $host) {
            $resolved = gethostbynamel($host);
            if (is_array($resolved)) $ips = array_merge($ips, $resolved);
        }
        return in_array($remote, array_unique($ips), true);
    }

    private function payfast_itn_log($event, $context = array()) {
        $safe = array('event' => sanitize_key($event), 'time' => current_time('mysql'));
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value === null) $safe[sanitize_key($key)] = is_string($value) ? substr(sanitize_text_field($value), 0, 300) : $value;
        }
        error_log('[Umndeni PayFast ITN] ' . wp_json_encode($safe));
    }

    public function payfast_itn($request) {
        global $wpdb;
        $settings = $this->payfast_settings();
        $data = $request->get_body_params();
        if (empty($data) && !empty($_POST)) $data = wp_unslash($_POST);
        $order_number = sanitize_text_field($data['m_payment_id'] ?? '');
        $remote_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        if (empty($data['signature'])) {
            $this->payfast_itn_log('missing_signature', array('order' => $order_number, 'remote_ip' => $remote_ip));
            return new WP_Error('invalid_signature', 'Missing PayFast signature.', array('status' => 400));
        }
        if (empty($settings['payfast_merchant_id']) || !isset($data['merchant_id']) || !hash_equals((string) $settings['payfast_merchant_id'], (string) $data['merchant_id'])) {
            $this->payfast_itn_log('merchant_mismatch', array('order' => $order_number, 'remote_ip' => $remote_ip));
            return new WP_Error('invalid_merchant', 'PayFast merchant could not be verified.', array('status' => 403));
        }
        // PayFast ITNs use the exact posted field order. Unlike checkout
        // signatures, blank fields must remain in the ITN parameter string.
        // Match PayFast's documented ITN example: stripslashes each value,
        // encode each field up to (but not including) signature, then append
        // the configured passphrase.
        foreach ($data as $key => $value) {
            if (is_scalar($value)) {
                $data[$key] = stripslashes((string) $value);
            }
        }
        $provided = strtolower(sanitize_text_field($data['signature']));
        $itn_parameters = '';
        foreach ($data as $key => $value) {
            if ($key === 'signature') break;
            if (is_scalar($value)) {
                $itn_parameters .= $key . '=' . urlencode((string) $value) . '&';
            }
        }
        $itn_parameters = rtrim($itn_parameters, '&');
        $passphrase = (string) ($settings['payfast_passphrase'] ?? '');
        if ($passphrase !== '') {
            $itn_parameters .= '&passphrase=' . urlencode($passphrase);
        }
        $expected = md5($itn_parameters);
        if (!hash_equals($expected, $provided)) {
            $this->payfast_itn_log('signature_mismatch', array('order' => $order_number, 'remote_ip' => $remote_ip));
            return new WP_Error('invalid_signature', 'PayFast signature verification failed.', array('status' => 400));
        }
        if (!$this->payfast_valid_source_ip()) {
            $this->payfast_itn_log('source_ip_rejected', array('order' => $order_number, 'remote_ip' => $remote_ip));
            return new WP_Error('invalid_source', 'Payment notification source could not be verified.', array('status' => 403));
        }
        $sandbox = !empty($settings['payfast_sandbox']);
        $validate_url = $sandbox ? 'https://sandbox.payfast.co.za/eng/query/validate' : 'https://www.payfast.co.za/eng/query/validate';
        $validation = wp_remote_post($validate_url, array('timeout' => 20, 'body' => $data));
        if (is_wp_error($validation)) {
            $this->payfast_itn_log('validation_request_error', array('order' => $order_number, 'error' => $validation->get_error_message()));
            return new WP_Error('itn_validation_failed', 'PayFast transaction validation failed.', array('status' => 400));
        }
        $validation_code = wp_remote_retrieve_response_code($validation);
        $validation_body = trim(wp_remote_retrieve_body($validation));
        if ($validation_code !== 200 || $validation_body !== 'VALID') {
            $this->payfast_itn_log('validation_rejected', array('order' => $order_number, 'http_code' => $validation_code, 'response' => $validation_body));
            return new WP_Error('itn_validation_failed', 'PayFast transaction validation failed.', array('status' => 400));
        }
        if (empty($data['m_payment_id']) || empty($data['payment_status']) || $data['payment_status'] !== 'COMPLETE') {
            $this->payfast_itn_log('notification_ignored', array('order' => $order_number, 'payment_status' => $data['payment_status'] ?? 'missing'));
            return new WP_REST_Response(array('received' => true, 'ignored' => true), 200);
        }
        $t = $this->tables();
        $order = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['orders']} WHERE order_number = %s", $order_number));
        if (!$order) {
            $this->payfast_itn_log('order_not_found', array('order' => $order_number));
            return new WP_Error('order_not_found', 'Matching order not found.', array('status' => 404));
        }
        $order_total = number_format((float) $order->total, 2, '.', '');
        $paid_total = number_format((float) ($data['amount_gross'] ?? 0), 2, '.', '');
        if ($order_total !== $paid_total) {
            $this->payfast_itn_log('amount_mismatch', array('order' => $order_number, 'order_total' => $order_total, 'paid_total' => $paid_total));
            return new WP_Error('amount_mismatch', 'Payment amount does not match the order total.', array('status' => 400));
        }
        if ($order->payment_status !== 'paid') {
            $updated = $wpdb->update($t['orders'], array(
                'payment_status' => 'paid', 'status' => 'processing',
                'payment_reference' => sanitize_text_field($data['pf_payment_id'] ?? ''),
                'updated_at' => current_time('mysql')
            ), array('id' => $order->id));
            if ($updated === false) {
                $this->payfast_itn_log('database_update_failed', array('order' => $order_number, 'db_error' => $wpdb->last_error));
                return new WP_Error('order_update_failed', 'Order payment status could not be updated.', array('status' => 500));
            }
        }
        $this->payfast_itn_log('payment_confirmed', array('order' => $order_number, 'payment_status' => 'paid'));
        $this->create_shiplogic_shipment((int) $order->id);
        return new WP_REST_Response(array('received' => true), 200);
    }


    private function create_shiplogic_shipment($order_id) {
        global $wpdb;
        $t = $this->tables();
        $order = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['orders']} WHERE id = %d", $order_id));
        if (!$order || $order->payment_status !== 'paid') return new WP_Error('not_paid', 'Only paid orders can be sent to ShipLogic.');
        if (!empty($order->shiplogic_shipment_id)) return true;
        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE {$t['orders']} SET shiplogic_status = 'booking' WHERE id = %d AND payment_status = 'paid' AND shiplogic_shipment_id = '' AND shiplogic_status <> 'booking'",
            $order_id
        ));
        if (!$claimed) return true;
        $settings = get_option(self::OPTION, array());
        $api_key = trim((string) ($settings['courier_guy_api_key'] ?? ''));
        $payload = json_decode((string) ($order->shiplogic_payload ?? ''), true);
        if (!$api_key || !is_array($payload) || empty($payload['service_level_code']) || empty($payload['parcels'])) {
            $wpdb->update($t['orders'], array('shiplogic_status' => 'failed', 'shiplogic_error' => 'ShipLogic credentials or saved shipment details are missing.'), array('id' => $order_id));
            return new WP_Error('shiplogic_not_ready', 'ShipLogic credentials or saved shipment details are missing.');
        }
        $payload['collection_contact'] = is_array($payload['collection_contact'] ?? null) ? $payload['collection_contact'] : array();
        $payload['collection_contact']['name'] = sanitize_text_field($settings['bobgo_collection_contact_name'] ?? ($settings['bobgo_collection_company'] ?? 'Umndeni'));
        $payload['collection_contact']['email'] = sanitize_email($settings['bobgo_collection_email'] ?? get_option('admin_email'));
        $payload['collection_contact']['mobile_number'] = sanitize_text_field($settings['bobgo_collection_phone'] ?? '');
        $payload['special_instructions_collection'] = sanitize_textarea_field($settings['bobgo_collection_instructions'] ?? '');
        $wpdb->update($t['orders'], array('shiplogic_payload' => wp_json_encode($payload)), array('id' => $order_id));
        $base = (($settings['courier_guy_environment'] ?? 'sandbox') === 'live') ? 'https://api.portal.thecourierguy.co.za/v2' : 'https://api.shiplogic.com/v2';
        $response = wp_remote_post($base . '/shipments', array(
            'timeout' => 30,
            'headers' => array('Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json', 'Accept' => 'application/json'),
            'body' => wp_json_encode($payload)
        ));
        if (is_wp_error($response)) {
            $message = $response->get_error_message();
            $wpdb->update($t['orders'], array('shiplogic_status' => 'failed', 'shiplogic_error' => substr($message, 0, 1000)), array('id' => $order_id));
            return $response;
        }
        $code = wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $body = json_decode($raw, true);
        if ($code < 200 || $code >= 300 || !is_array($body) || empty($body['id'])) {
            $message = is_array($body) ? ($body['message'] ?? $body['error'] ?? wp_json_encode($body)) : wp_strip_all_tags($raw);
            $wpdb->update($t['orders'], array('shiplogic_status' => 'failed', 'shiplogic_error' => substr((string) $message, 0, 1000)), array('id' => $order_id));
            error_log('[Umndeni ShipLogic booking] ' . wp_json_encode(array('order' => $order->order_number, 'http_status' => $code, 'message' => substr((string) $message, 0, 500))));
            return new WP_Error('shiplogic_booking_failed', 'ShipLogic booking failed: ' . substr((string) $message, 0, 300));
        }
        $tracking = sanitize_text_field((string) ($body['custom_tracking_reference'] ?? $body['short_tracking_reference'] ?? $body['tracking_reference'] ?? ''));
        $wpdb->update($t['orders'], array(
            'shiplogic_shipment_id' => sanitize_text_field((string) $body['id']),
            'shiplogic_tracking_reference' => $tracking,
            'tracking_number' => $tracking,
            'shiplogic_status' => 'booked',
            'shiplogic_error' => '',
            'updated_at' => current_time('mysql')
        ), array('id' => $order_id));
        return true;
    }


    /**
     * Rebuild a missing ShipLogic payload for a paid order using its saved
     * order items, delivery address, customer details and current parcel settings.
     */
    public function admin_rebuild_retry_shiplogic() {
        if (!$this->can_manage_shop()) wp_die('You are not allowed to do this.');
        $order_id = absint($_GET['order_id'] ?? 0);
        check_admin_referer('umndn_rebuild_retry_shiplogic_' . $order_id);
        global $wpdb;
        $t = $this->tables();
        $order = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['orders']} WHERE id = %d", $order_id));
        if (!$order || $order->payment_status !== 'paid' || !empty($order->shiplogic_shipment_id)) {
            wp_safe_redirect(admin_url('admin.php?page=umndeni-orders'));
            exit;
        }

        $settings = get_option(self::OPTION, array());
        $items = $wpdb->get_results($wpdb->prepare("SELECT product_id, product_name, variant, quantity FROM {$t['items']} WHERE order_id = %d ORDER BY id ASC", $order_id), ARRAY_A);
        $address_parts = array_map('trim', explode(',', (string) $order->delivery_address));
        if (count($address_parts) < 6) {
            $wpdb->update($t['orders'], array('shiplogic_status' => 'failed', 'shiplogic_error' => 'Cannot rebuild shipment: the saved delivery address is incomplete.'), array('id' => $order_id));
            wp_safe_redirect(admin_url('admin.php?page=umndeni-orders'));
            exit;
        }

        // The stored format is street, area, city, province, postal code, South Africa.
        $country = array_pop($address_parts);
        $postal = array_pop($address_parts);
        $zone = array_pop($address_parts);
        $city = array_pop($address_parts);
        $area = array_pop($address_parts);
        $street = implode(', ', $address_parts);
        $delivery_address = array(
            'type' => 'residential',
            'street_address' => $street,
            'local_area' => $area,
            'city' => $city,
            'zone' => $zone,
            'country' => 'ZA',
            'code' => $postal
        );

        $delivery_method = (string) $order->delivery_method;
        if (!preg_match('/\(([^()]*)\)\s*$/', $delivery_method, $service_match)) {
            $wpdb->update($t['orders'], array('shiplogic_status' => 'failed', 'shiplogic_error' => 'Cannot rebuild shipment: the selected courier service code is missing.'), array('id' => $order_id));
            wp_safe_redirect(admin_url('admin.php?page=umndeni-orders'));
            exit;
        }
        $service_code = sanitize_text_field($service_match[1]);
        $collection = $this->bobgo_address_settings($settings);
        $parcels = array();
        foreach ($items as $item) {
            $pid = sanitize_key($item['product_id']);
            $prefix = $pid === 'umndeni-petroleum-jelly-100g' ? 'bobgo_100g_' : ($pid === 'umndeni-petroleum-jelly-250g' ? 'bobgo_250g_' : '');
            if (!$prefix) continue;
            $length = (float) ($settings[$prefix . 'length'] ?? 0);
            $width = (float) ($settings[$prefix . 'width'] ?? 0);
            $height = (float) ($settings[$prefix . 'height'] ?? 0);
            $weight = (float) ($settings[$prefix . 'weight'] ?? 0);
            if ($length <= 0 || $width <= 0 || $height <= 0 || $weight <= 0) continue;
            for ($i = 0; $i < (int) $item['quantity']; $i++) {
                $parcels[] = array(
                    'parcel_description' => sanitize_text_field($item['product_name'] . ' - ' . $item['variant']),
                    'submitted_length_cm' => $length,
                    'submitted_width_cm' => $width,
                    'submitted_height_cm' => $height,
                    'submitted_weight_kg' => $weight
                );
            }
        }
        if (!$items || !$parcels || empty($collection['street_address']) || empty($collection['city']) || empty($collection['zone']) || empty($collection['code']) || !$delivery_address['street_address'] || !$delivery_address['city'] || !$delivery_address['zone'] || !$delivery_address['code']) {
            $wpdb->update($t['orders'], array('shiplogic_status' => 'failed', 'shiplogic_error' => 'Cannot rebuild shipment: saved items, parcel measurements or collection/delivery address details are incomplete.'), array('id' => $order_id));
            wp_safe_redirect(admin_url('admin.php?page=umndeni-orders'));
            exit;
        }

        $payload = array(
            'provider_slug' => 'tcg',
            'service_level_code' => $service_code,
            'collection_address' => $collection,
            'delivery_address' => $delivery_address,
            'collection_contact' => array('name' => sanitize_text_field($collection['company'] ?: 'Umndeni'), 'email' => sanitize_email(get_option('admin_email'))),
            'delivery_contact' => array('name' => sanitize_text_field($order->customer_name), 'email' => sanitize_email($order->customer_email), 'mobile_number' => sanitize_text_field($order->customer_phone)),
            'parcels' => $parcels,
            'declared_value' => (int) round((float) $order->subtotal),
            'customer_reference' => sanitize_text_field($order->order_number)
        );
        $wpdb->update($t['orders'], array('shiplogic_payload' => wp_json_encode($payload), 'shiplogic_status' => 'awaiting_payment', 'shiplogic_error' => '', 'updated_at' => current_time('mysql')), array('id' => $order_id));
        $this->create_shiplogic_shipment($order_id);
        wp_safe_redirect(admin_url('admin.php?page=umndeni-orders'));
        exit;
    }

    public function admin_mark_packed() {
        if (!$this->can_manage_shop()) wp_die('You are not allowed to do this.');
        $order_id = absint($_GET['order_id'] ?? 0);
        check_admin_referer('umndn_mark_packed_' . $order_id);
        global $wpdb;
        $t = $this->tables();
        $order = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['orders']} WHERE id = %d", $order_id));
        if ($order && $order->payment_status === 'paid' && !empty($order->shiplogic_shipment_id) && in_array($order->status, array('processing', 'packed'), true)) {
            $wpdb->update($t['orders'], array('status' => 'packed', 'updated_at' => current_time('mysql')), array('id' => $order_id));
        }
        wp_safe_redirect(admin_url('admin.php?page=umndeni-orders'));
        exit;
    }

    public function admin_retry_shiplogic() {
        if (!$this->can_manage_shop()) wp_die('You are not allowed to do this.');
        $order_id = absint($_GET['order_id'] ?? 0);
        check_admin_referer('umndn_retry_shiplogic_' . $order_id);
        $this->create_shiplogic_shipment($order_id);
        wp_safe_redirect(admin_url('admin.php?page=umndeni-orders'));
        exit;
    }

    public function register_settings() {
        register_setting('umndn_shop_settings_group', self::OPTION, array($this, 'sanitize_settings'));
    }

    public function sanitize_settings($input) {
        return array(
            'google_client_id' => isset($input['google_client_id']) ? sanitize_text_field($input['google_client_id']) : '',
            'google_client_secret' => !empty($input['google_client_secret']) ? sanitize_text_field($input['google_client_secret']) : (get_option(self::OPTION, array())['google_client_secret'] ?? ''),
            'payfast_merchant_id' => isset($input['payfast_merchant_id']) ? sanitize_text_field($input['payfast_merchant_id']) : '',
            'payfast_merchant_key' => !empty($input['payfast_merchant_key']) ? sanitize_text_field($input['payfast_merchant_key']) : (get_option(self::OPTION, array())['payfast_merchant_key'] ?? ''),
            'payfast_passphrase' => !empty($input['payfast_passphrase']) ? sanitize_text_field($input['payfast_passphrase']) : (get_option(self::OPTION, array())['payfast_passphrase'] ?? ''),
            'payfast_sandbox' => !empty($input['payfast_sandbox']) ? 1 : 0,
            'courier_guy_api_key' => !empty($input['courier_guy_api_key']) ? sanitize_text_field($input['courier_guy_api_key']) : (get_option(self::OPTION, array())['courier_guy_api_key'] ?? ''),
            'courier_guy_provider_id' => sanitize_text_field($input['courier_guy_provider_id'] ?? 'LON001'),
            'courier_guy_environment' => (isset($input['courier_guy_environment']) && $input['courier_guy_environment'] === 'live') ? 'live' : 'sandbox',
            'shiplogic_webhook_secret' => (get_option(self::OPTION, array())['shiplogic_webhook_secret'] ?? '') ?: wp_generate_password(64, false, false),
            'bobgo_api_key' => !empty($input['bobgo_api_key']) ? sanitize_text_field($input['bobgo_api_key']) : (get_option(self::OPTION, array())['bobgo_api_key'] ?? ''),
            'bobgo_sandbox' => !empty($input['bobgo_sandbox']) ? 1 : 0,
            'bobgo_collection_company' => sanitize_text_field($input['bobgo_collection_company'] ?? ''),
            'bobgo_collection_contact_name' => sanitize_text_field($input['bobgo_collection_contact_name'] ?? ''),
            'bobgo_collection_email' => sanitize_email($input['bobgo_collection_email'] ?? ''),
            'bobgo_collection_phone' => sanitize_text_field($input['bobgo_collection_phone'] ?? ''),
            'bobgo_collection_instructions' => sanitize_textarea_field($input['bobgo_collection_instructions'] ?? ''),
            'bobgo_collection_street' => sanitize_text_field($input['bobgo_collection_street'] ?? ''),
            'bobgo_collection_area' => sanitize_text_field($input['bobgo_collection_area'] ?? ''),
            'bobgo_collection_city' => sanitize_text_field($input['bobgo_collection_city'] ?? ''),
            'bobgo_collection_zone' => sanitize_text_field($input['bobgo_collection_zone'] ?? ''),
            'bobgo_collection_code' => sanitize_text_field($input['bobgo_collection_code'] ?? ''),
            'bobgo_100g_length' => max(0, (float) ($input['bobgo_100g_length'] ?? 0)),
            'bobgo_100g_width' => max(0, (float) ($input['bobgo_100g_width'] ?? 0)),
            'bobgo_100g_height' => max(0, (float) ($input['bobgo_100g_height'] ?? 0)),
            'bobgo_100g_weight' => max(0, (float) ($input['bobgo_100g_weight'] ?? 0)),
            'bobgo_125ml24_length' => max(0, (float) ($input['bobgo_125ml24_length'] ?? 0)),
            'bobgo_125ml24_width' => max(0, (float) ($input['bobgo_125ml24_width'] ?? 0)),
            'bobgo_125ml24_height' => max(0, (float) ($input['bobgo_125ml24_height'] ?? 0)),
            'bobgo_125ml24_weight' => max(0, (float) ($input['bobgo_125ml24_weight'] ?? 0)),
            'bobgo_250g_length' => max(0, (float) ($input['bobgo_250g_length'] ?? 0)),
            'bobgo_250g_width' => max(0, (float) ($input['bobgo_250g_width'] ?? 0)),
            'bobgo_250g_height' => max(0, (float) ($input['bobgo_250g_height'] ?? 0)),
            'bobgo_250g_weight' => max(0, (float) ($input['bobgo_250g_weight'] ?? 0))
        );
    }

    public function admin_menu() {
        add_options_page('Umndeni Shop', 'Umndeni Shop', 'manage_options', 'umndeni-shop', array($this, 'settings_page'));
        add_menu_page('Umndeni Orders', 'Umndeni Orders', 'umndn_manage_shop', 'umndeni-orders', array($this, 'orders_page'), 'dashicons-store', 56);
        add_submenu_page('umndeni-orders', 'Access Management', 'Access Management', 'manage_options', 'umndeni-access', array($this, 'access_management_page'));
    }

    public function settings_page() {
        if (!current_user_can('manage_options')) return;
        $settings = get_option(self::OPTION, array());
        $redirect = esc_url(home_url('/?umndn_google_callback=1'));
        echo '<div class="wrap"><h1>Umndeni Shop Settings</h1><form method="post" action="options.php">';
        settings_fields('umndn_shop_settings_group');
        echo '<table class="form-table"><tr><th>Google OAuth Client ID</th><td><input class="regular-text" name="' . esc_attr(self::OPTION) . '[google_client_id]" value="' . esc_attr($settings['google_client_id'] ?? '') . '"></td></tr>';
        echo '<tr><th>Google OAuth Client Secret</th><td><input type="password" autocomplete="new-password" class="regular-text" name="' . esc_attr(self::OPTION) . '[google_client_secret]" value="" placeholder="Leave blank to keep saved secret"></td></tr></table>';
        echo '<h2>PayFast Payments</h2><table class="form-table"><tr><th>Merchant ID</th><td><input class="regular-text" name="' . esc_attr(self::OPTION) . '[payfast_merchant_id]" value="' . esc_attr($settings['payfast_merchant_id'] ?? '') . '"></td></tr>';
        echo '<tr><th>Merchant Key</th><td><input type="password" autocomplete="new-password" class="regular-text" name="' . esc_attr(self::OPTION) . '[payfast_merchant_key]" value="" placeholder="Leave blank to keep saved key"></td></tr>';
        echo '<tr><th>Passphrase</th><td><input type="password" autocomplete="new-password" class="regular-text" name="' . esc_attr(self::OPTION) . '[payfast_passphrase]" value="" placeholder="Leave blank to keep saved passphrase"></td></tr>';
        echo '<tr><th>Environment</th><td><label><input type="checkbox" name="' . esc_attr(self::OPTION) . '[payfast_sandbox]" value="1" ' . checked(!empty($settings['payfast_sandbox']), true, false) . '> Enable sandbox/test mode</label></td></tr></table>';
        echo '<h2>The Courier Guy (ShipLogic)</h2><p>Enter your ShipLogic API credentials here. The API key is stored privately in WordPress and is never sent to the shop browser. Select Sandbox while testing; switch to Live when your production account is ready.</p><table class="form-table">';
        echo '<tr><th>ShipLogic API Key</th><td><input type="password" autocomplete="new-password" class="regular-text" name="' . esc_attr(self::OPTION) . '[courier_guy_api_key]" value="" placeholder="Leave blank to keep saved API key"></td></tr>';
        echo '<tr><th>Environment</th><td><select name="' . esc_attr(self::OPTION) . '[courier_guy_environment]"><option value="sandbox" ' . selected(($settings['courier_guy_environment'] ?? 'sandbox'), 'sandbox', false) . '>Sandbox / Testing</option><option value="live" ' . selected(($settings['courier_guy_environment'] ?? 'sandbox'), 'live', false) . '>Live / Production</option></select></td></tr>';
        echo '<tr><th>Collection company</th><td><input class="regular-text" name="' . esc_attr(self::OPTION) . '[bobgo_collection_company]" value="' . esc_attr($settings['bobgo_collection_company'] ?? '') . '"></td></tr>';
        echo '<tr><th>Collection contact name and surname</th><td><input class="regular-text" name="' . esc_attr(self::OPTION) . '[bobgo_collection_contact_name]" value="' . esc_attr($settings['bobgo_collection_contact_name'] ?? '') . '" placeholder="e.g. Full name of contact person"></td></tr>';
        echo '<tr><th>Collection contact email address</th><td><input type="email" class="regular-text" name="' . esc_attr(self::OPTION) . '[bobgo_collection_email]" value="' . esc_attr($settings['bobgo_collection_email'] ?? '') . '" placeholder="e.g. shipping@example.com"></td></tr>';
        echo '<tr><th>Collection telephone number</th><td><input type="tel" class="regular-text" name="' . esc_attr(self::OPTION) . '[bobgo_collection_phone]" value="' . esc_attr($settings['bobgo_collection_phone'] ?? '') . '" placeholder="e.g. 082 123 4567"><p class="description">The number The Courier Guy can call about collecting your parcels.</p></td></tr>';
        echo '<tr><th>Collection / shipping instructions</th><td><textarea class="large-text" rows="3" name="' . esc_attr(self::OPTION) . '[bobgo_collection_instructions]">' . esc_textarea($settings['bobgo_collection_instructions'] ?? '') . '</textarea><p class="description">Optional instructions for the courier at the collection address.</p></td></tr>';
        foreach (array('street' => 'Collection street address', 'area' => 'Collection suburb / area', 'city' => 'Collection city', 'zone' => 'Collection province', 'code' => 'Collection postal code') as $key => $label) echo '<tr><th>' . esc_html($label) . '</th><td><input class="regular-text" name="' . esc_attr(self::OPTION) . '[bobgo_collection_' . esc_attr($key) . ']" value="' . esc_attr($settings['bobgo_collection_' . $key] ?? '') . '"></td></tr>';
        $webhook_secret = $this->get_shiplogic_webhook_secret();
        $webhook_url = add_query_arg('token', $webhook_secret, rest_url(self::REST_NS . '/shipping/webhook'));
        echo '</table><h3>Tracking webhook</h3><p>Copy this URL into The Courier Guy portal under Settings → Webhook subscriptions. Select the <strong>Tracking event</strong> topic and enable the subscription. Keep this URL private; its token authorises incoming tracking updates.</p><p><strong>Webhook URL:</strong><br><code style="user-select:all;word-break:break-all">' . esc_html($webhook_url) . '</code></p><h3>Parcel measurements (per package)</h3><p>Enter dimensions in centimetres and packed weight in kilograms after measuring each box.</p><table class="form-table">';
        foreach (array('100g' => '80 units × 125ml package', '125ml24' => '24 units × 125ml package', '250g' => '48 units × 250ml package') as $size => $label) {
            echo '<tr><th>' . esc_html($label) . '</th><td>';
            foreach (array('length' => 'Length (cm)', 'width' => 'Width (cm)', 'height' => 'Height (cm)', 'weight' => 'Weight (kg)') as $field => $field_label) echo '<label style="display:inline-block;margin:0 12px 8px 0">' . esc_html($field_label) . '<br><input type="number" min="0" step="0.01" style="width:110px" name="' . esc_attr(self::OPTION) . '[bobgo_' . esc_attr($size) . '_' . esc_attr($field) . ']" value="' . esc_attr($settings['bobgo_' . $size . '_' . $field] ?? '') . '"></label>';
            echo '</td></tr>';
        }
        echo '</table>';
        echo '<p><strong>PayFast ITN URL:</strong><br><code>' . esc_url(rest_url(self::REST_NS . '/payfast/itn')) . '</code></p>';
        echo '<p><strong>Google authorised redirect URI:</strong><br><code>' . $redirect . '</code></p>';
        submit_button(); echo '</form><hr><p>REST API base: <code>' . esc_html(rest_url(self::REST_NS . '/')) . '</code></p></div>';
    }

    public function admin_order_trash() {
        if (!$this->can_manage_shop()) wp_die('You are not allowed to do this.');
        $id = absint($_GET['order_id'] ?? 0);
        check_admin_referer('umndn_order_trash_' . $id);
        global $wpdb; $t = $this->tables();
        $wpdb->update($t['orders'], array('trashed_at' => current_time('mysql'), 'updated_at' => current_time('mysql')), array('id' => $id));
        wp_safe_redirect(admin_url('admin.php?page=umndeni-orders'));
        exit;
    }

    public function admin_order_restore() {
        if (!$this->can_manage_shop()) wp_die('You are not allowed to do this.');
        $id = absint($_GET['order_id'] ?? 0);
        check_admin_referer('umndn_order_restore_' . $id);
        global $wpdb; $t = $this->tables();
        $wpdb->update($t['orders'], array('trashed_at' => null, 'updated_at' => current_time('mysql')), array('id' => $id));
        wp_safe_redirect(admin_url('admin.php?page=umndeni-orders&view=trash'));
        exit;
    }

    public function admin_order_delete() {
        if (!$this->can_manage_shop()) wp_die('You are not allowed to do this.');
        $id = absint($_GET['order_id'] ?? 0);
        check_admin_referer('umndn_order_delete_' . $id);
        global $wpdb; $t = $this->tables();
        $is_trashed = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t['orders']} WHERE id = %d AND trashed_at IS NOT NULL", $id));
        if ($is_trashed) {
            $wpdb->delete($t['items'], array('order_id' => $id), array('%d'));
            $wpdb->delete($t['orders'], array('id' => $id), array('%d'));
        }
        wp_safe_redirect(admin_url('admin.php?page=umndeni-orders&view=trash'));
        exit;
    }

    public function admin_orders_bulk() {
        if (!$this->can_manage_shop()) wp_die('You are not allowed to do this.');
        check_admin_referer('umndn_orders_bulk');
        $ids = array_values(array_unique(array_filter(array_map('absint', (array) ($_POST['order_ids'] ?? array())))));
        $action = sanitize_key($_POST['bulk_action'] ?? '');
        if (!$ids || !in_array($action, array('trash', 'restore', 'delete'), true)) {
            wp_safe_redirect(admin_url('admin.php?page=umndeni-orders')); exit;
        }
        global $wpdb; $t = $this->tables();
        foreach ($ids as $id) {
            if ($action === 'trash') {
                $wpdb->update($t['orders'], array('trashed_at' => current_time('mysql'), 'updated_at' => current_time('mysql')), array('id' => $id));
            } elseif ($action === 'restore') {
                $wpdb->update($t['orders'], array('trashed_at' => null, 'updated_at' => current_time('mysql')), array('id' => $id));
            } else {
                $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t['orders']} WHERE id = %d AND trashed_at IS NOT NULL", $id));
                if ($exists) {
                    $wpdb->delete($t['items'], array('order_id' => $id), array('%d'));
                    $wpdb->delete($t['orders'], array('id' => $id), array('%d'));
                }
            }
        }
        $destination = ($action === 'restore') ? '' : '&view=trash';
        wp_safe_redirect(admin_url('admin.php?page=umndeni-orders' . $destination));
        exit;
    }

    public function orders_page() {
        if (!$this->can_manage_shop()) return;
        global $wpdb; $t = $this->tables();
        $view = (isset($_GET['view']) && $_GET['view'] === 'trash') ? 'trash' : 'active';
        $where = ($view === 'trash') ? 'trashed_at IS NOT NULL' : 'trashed_at IS NULL';
        $orders = $wpdb->get_results("SELECT * FROM {$t['orders']} WHERE {$where} ORDER BY id DESC LIMIT 200");
        $active_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t['orders']} WHERE trashed_at IS NULL");
        $trash_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t['orders']} WHERE trashed_at IS NOT NULL");
        echo '<div class="wrap"><h1>Umndeni Orders</h1>';
        echo '<nav class="nav-tab-wrapper"><a class="nav-tab ' . ($view === 'active' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=umndeni-orders')) . '">Orders (' . $active_count . ')</a><a class="nav-tab ' . ($view === 'trash' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=umndeni-orders&view=trash')) . '">Trash (' . $trash_count . ')</a></nav>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(this.bulk_action.value === \'delete\' ? \'Permanently delete selected orders? This cannot be undone.\' : \'Apply this action to the selected orders?\');">';
        echo '<input type="hidden" name="action" value="umndn_orders_bulk">';
        wp_nonce_field('umndn_orders_bulk');
        echo '<p><select name="bulk_action" required><option value="">Bulk actions</option>';
        if ($view === 'active') echo '<option value="trash">Move to trash</option>';
        else echo '<option value="restore">Restore</option><option value="delete">Delete permanently</option>';
        echo '</select> <button type="submit" class="button action">Apply</button></p>';
        echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" onclick="document.querySelectorAll(\'.umndn-order-check\').forEach(c=>c.checked=this.checked)"></td><th>Order</th><th>Customer</th><th>Total</th><th>Status</th><th>Payment</th><th>ShipLogic</th><th>Date</th><th>Actions</th></tr></thead><tbody>';
        foreach ($orders as $o) {
            $ship_cell = esc_html($o->shiplogic_status ?? 'not_booked');
            if ($view === 'active' && $o->payment_status === 'paid' && empty($o->shiplogic_shipment_id)) {
                if (empty($o->shiplogic_payload)) {
                    $url = wp_nonce_url(admin_url('admin-post.php?action=umndn_rebuild_retry_shiplogic&order_id=' . (int) $o->id), 'umndn_rebuild_retry_shiplogic_' . (int) $o->id);
                    $ship_cell .= '<br><a class="button button-small" href="' . esc_url($url) . '">Rebuild &amp; retry</a>';
                } else {
                    $url = wp_nonce_url(admin_url('admin-post.php?action=umndn_retry_shiplogic&order_id=' . (int) $o->id), 'umndn_retry_shiplogic_' . (int) $o->id);
                    $ship_cell .= '<br><a class="button button-small" href="' . esc_url($url) . '">Retry booking</a>';
                }
            }
            if (!empty($o->shiplogic_error)) $ship_cell .= '<br><small>' . esc_html($o->shiplogic_error) . '</small>';
            if (!empty($o->shiplogic_tracking_reference)) $ship_cell .= '<br><small>' . esc_html($o->shiplogic_tracking_reference) . '</small>';
            $tracking_history = json_decode((string) ($o->shiplogic_tracking_history ?? ''), true);
            if (is_array($tracking_history) && $tracking_history) { $latest_event = end($tracking_history); if (is_array($latest_event)) $ship_cell .= '<br><small>Last update: ' . esc_html(str_replace('-', ' ', $latest_event['status'] ?? '')) . ' — ' . esc_html($latest_event['time'] ?? '') . '</small>'; }
            echo '<tr><th class="check-column"><input class="umndn-order-check" type="checkbox" name="order_ids[]" value="' . (int) $o->id . '"></th><td>' . esc_html($o->order_number) . '</td><td>' . esc_html($o->customer_name . ' — ' . $o->customer_email) . '</td><td>R' . esc_html(number_format((float) $o->total, 2)) . '</td><td>' . esc_html($o->status) . '</td><td>' . esc_html($o->payment_status) . '</td><td>' . $ship_cell . '</td><td>' . esc_html($o->created_at) . '</td><td>';
            if ($view === 'active') {
                $url = wp_nonce_url(admin_url('admin-post.php?action=umndn_order_trash&order_id=' . (int) $o->id), 'umndn_order_trash_' . (int) $o->id);
                echo '<a href="' . esc_url($url) . '" onclick="return confirm(\'Move this order to the trash?\')">Move to trash</a>';
            } else {
                $restore = wp_nonce_url(admin_url('admin-post.php?action=umndn_order_restore&order_id=' . (int) $o->id), 'umndn_order_restore_' . (int) $o->id);
                $delete = wp_nonce_url(admin_url('admin-post.php?action=umndn_order_delete&order_id=' . (int) $o->id), 'umndn_order_delete_' . (int) $o->id);
                echo '<a href="' . esc_url($restore) . '">Restore</a> | <a href="' . esc_url($delete) . '" style="color:#b32d2e" onclick="return confirm(\'Permanently delete this order? This cannot be undone.\')">Delete permanently</a>';
            }
            echo '</td></tr>';
        }
        if (!$orders) echo '<tr><td colspan="9">No orders in this view.</td></tr>';
        echo '</tbody></table></form>';
        if ($view === 'trash') echo '<p>Orders in the trash are hidden from customer accounts. Permanently deleting an order also deletes its line items; it does not cancel any shipment already booked with The Courier Guy.</p>';
        echo '</div>';
    }

    public function google_oauth_routes() {
        if (isset($_GET['umndn_google_start'])) $this->google_start();
        if (isset($_GET['umndn_google_callback'])) $this->google_callback();
    }

    private function google_start() {
        $s = get_option(self::OPTION, array());
        if (empty($s['google_client_id']) || empty($s['google_client_secret'])) wp_die('Google sign-in has not been configured yet.');
        $state = wp_generate_password(32, false, false);
        set_transient('umndn_google_state_' . $state, 1, 10 * MINUTE_IN_SECONDS);
        $redirect = home_url('/?umndn_google_callback=1');
        $url = add_query_arg(array(
            'client_id' => $s['google_client_id'], 'redirect_uri' => $redirect,
            'response_type' => 'code', 'scope' => 'openid email profile',
            'state' => $state, 'prompt' => 'select_account'
        ), 'https://accounts.google.com/o/oauth2/v2/auth');
        wp_redirect($url); exit;
    }

    private function google_callback() {
        if (isset($_GET['error'])) wp_die('Google sign-in was cancelled or denied.');
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        if (!$state || !get_transient('umndn_google_state_' . $state)) wp_die('Google sign-in could not be verified. Please try again.');
        delete_transient('umndn_google_state_' . $state);
        $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        $s = get_option(self::OPTION, array());
        $redirect = home_url('/?umndn_google_callback=1');
        $response = wp_remote_post('https://oauth2.googleapis.com/token', array(
            'timeout' => 20,
            'body' => array('code' => $code, 'client_id' => $s['google_client_id'], 'client_secret' => $s['google_client_secret'], 'redirect_uri' => $redirect, 'grant_type' => 'authorization_code')
        ));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) wp_die('Google sign-in failed while verifying your account.');
        $token = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($token['id_token'])) wp_die('Google did not return a valid identity token.');
        $verify = wp_remote_get('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($token['id_token']), array('timeout' => 20));
        if (is_wp_error($verify) || wp_remote_retrieve_response_code($verify) !== 200) wp_die('Google identity verification failed.');
        $claims = json_decode(wp_remote_retrieve_body($verify), true);
        if (empty($claims['email']) || empty($claims['email_verified']) || $claims['aud'] !== $s['google_client_id']) wp_die('Google account could not be verified.');
        $email = sanitize_email($claims['email']);
        $user = get_user_by('email', $email);
        if (!$user) {
            $base = sanitize_user(current(explode('@', $email)), true); if (!$base) $base = 'googleuser';
            $username = $base; $i = 1; while (username_exists($username)) { $username = $base . $i; $i++; }
            $user_id = wp_insert_user(array('user_login' => $username, 'user_pass' => wp_generate_password(40, true, true), 'user_email' => $email, 'display_name' => sanitize_text_field($claims['name'] ?? $email), 'role' => $this->customer_role()));
            if (is_wp_error($user_id)) wp_die('Could not create your customer account.');
            $user = get_user_by('id', $user_id);
        }
        wp_set_current_user($user->ID); wp_set_auth_cookie($user->ID, true, is_ssl());
        wp_safe_redirect(home_url('/shop/account.html?google=success')); exit;
    }
}

Umndeni_Shop_Core::instance();
