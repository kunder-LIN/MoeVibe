<?php
/**
 * Plugin Name: MoeVibe
 * Description: Self-hosted MCP for AI clients, with WordPress login, scoped connections and human approval for important deletions.
 * Version: 0.4.0-alpha.19
 * Update URI: false
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * License: GPL-2.0-or-later
 * Text Domain: moeart-site-bridge
 */
if (!defined('ABSPATH')) { exit; }

final class MoeArt_Site_Bridge {
    const ROLE = 'moeart_bridge';
    const CAP = 'moeart_bridge_access';
    const ACCESS = 'moeart_bridge_access_v1';
    const AUDIT = 'moeart_bridge_audit_v1';
    const SCOPES = array('read', 'content:draft', 'media:read', 'content:trash');
    const MAX_BODY = 262144;
    private static $app_user_id = 0;

    public static function activate() {
        add_role(self::ROLE, 'MoeVibe Bridge (restricted)', array('read' => true, self::CAP => true));
        if (class_exists('MoeVibe_Store')) {
            MoeVibe_Store::install(); MoeVibe_HTTP::rules(); flush_rewrite_rules(false);
            if (!wp_next_scheduled('moevibe_cleanup')) { wp_schedule_event(time()+HOUR_IN_SECONDS,'hourly','moevibe_cleanup'); }
        }
    }
    public static function boot() {
        add_action('wp_authenticate_application_password_errors', array(__CLASS__, 'restrict_app_context'), 10, 2);
        add_action('application_password_did_authenticate', array(__CLASS__, 'app_authenticated'), 10, 2);
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_filter('rest_pre_dispatch', array(__CLASS__, 'restrict_native_api'), 1, 3);
        add_filter('rest_post_dispatch', array(__CLASS__, 'response_headers'), 10, 3);
        if (!class_exists('MoeVibe_Admin')) { add_action('admin_menu', array(__CLASS__, 'admin_menu')); }
        add_action('admin_post_moeart_bridge_save', array(__CLASS__, 'save_access'));
    }
    public static function restrict_app_context($error, $user) {
        // Core also supports Application Passwords through XML-RPC. Never expose that channel.
        if (in_array(self::ROLE, $user->roles, true)
            && ((!defined('REST_REQUEST') || !REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST))) {
            $error->add('moeart_rest_only', 'Bridge Application Passwords are valid only for REST requests.');
        }
    }
    public static function app_authenticated($user, $item) {
        // Retain only the verified ID, never the password or its metadata.
        self::$app_user_id = (int) $user->ID;
    }
    public static function dedicated_user($user) {
        if (!$user || count($user->roles) !== 1 || !in_array(self::ROLE, $user->roles, true)) { return false; }
        // Fail closed if another plugin/admin expands this role or grants user-specific capabilities.
        foreach ($user->allcaps as $cap => $granted) {
            if ($granted && !in_array($cap, array('read', self::CAP, self::ROLE), true)) { return false; }
        }
        return !is_super_admin($user->ID) && user_can($user, self::CAP);
    }
    private static function access() {
        $all = get_option(self::ACCESS, array());
        return isset($all[get_current_user_id()]) ? $all[get_current_user_id()] : array();
    }
    private static function error($code, $message, $status) {
        return new WP_Error('moeart_' . $code, $message, array('status' => $status));
    }
    public static function restrict_native_api($result, $server, $request) {
        $user = wp_get_current_user();
        if (self::$app_user_id && in_array(self::ROLE, $user->roles, true)
            && strpos($request->get_route(), '/moeart/v1/') !== 0) {
            return self::error('route_forbidden', 'Bridge Application Passwords are restricted to MoeVibe routes.', 403);
        }
        return $result;
    }
    public static function response_headers($result, $server, $request) {
        if (strpos($request->get_route(), '/moeart/v1/') === 0 && $result instanceof WP_REST_Response) {
            $result->header('Cache-Control', 'private, no-store, max-age=0');
            $result->header('X-Content-Type-Options', 'nosniff');
        }
        return $result;
    }
    public static function permit($scope, $request) {
        if (!is_ssl()) { return self::error('https_required', 'HTTPS is required.', 403); }
        if (!self::$app_user_id || self::$app_user_id !== get_current_user_id()) {
            return self::error('application_password_required', 'Authenticate with a dedicated user Application Password.', 401);
        }
        if (!self::dedicated_user(wp_get_current_user())) { return self::error('restricted_user_required', 'Use an unmodified dedicated MoeVibe Bridge account.', 403); }
        $access = self::access();
        if (empty($access['enabled']) || !in_array($scope, isset($access['scopes']) ? $access['scopes'] : array(), true)) {
            return self::error('scope_denied', 'This account is not enabled for the required scope.', 403);
        }
        if (strlen($request->get_body()) > self::MAX_BODY) { return self::error('body_too_large', 'Body exceeds 256 KiB.', 413); }
        if (class_exists('MoeVibe_Operations') && in_array($scope,array('content:draft','content:trash'),true)) {
            return self::error('mcp_approval_required', 'Use the site MCP endpoint and WordPress approval queue for writes. Legacy Application Password writes are disabled.', 403);
        }
        return true;
    }
    public static function routes() {
        $routes = array(
            array('/site', 'GET', 'site', 'read'),
            array('/content', 'GET', 'content_list', 'read'),
            array('/content/(?P<id>[1-9][0-9]*)', 'GET', 'content_get', 'read'),
            array('/drafts', 'POST', 'draft_create', 'content:draft'),
            array('/drafts/(?P<id>[1-9][0-9]*)', 'PATCH', 'draft_update', 'content:draft'),
            array('/drafts/(?P<id>[1-9][0-9]*)/trash', 'POST', 'draft_trash', 'content:trash'),
            array('/media', 'GET', 'media_list', 'media:read'),
        );
        foreach ($routes as $route) {
            $scope = $route[3];
            register_rest_route('moeart/v1', $route[0], array(
                'methods' => $route[1], 'callback' => array(__CLASS__, $route[2]),
                'permission_callback' => function ($request) use ($scope) { return self::permit($scope, $request); },
            ));
        }
    }
    public static function site($request) {
        return array('name' => get_bloginfo('name'), 'url' => home_url('/'), 'rest_url' => rest_url('moeart/v1/'),
            'version' => '0.2.0', 'scopes' => self::access()['scopes'], 'draft_only' => true);
    }
    private static function pagination($request) {
        $out = array();
        foreach (array('page' => array(1, 10000), 'per_page' => array(20, 100)) as $key => $rule) {
            $raw = $request->get_param($key);
            if ($raw === null) { $raw = $rule[0]; }
            if ((!is_string($raw) && !is_int($raw)) || !preg_match('/^[1-9][0-9]*$/D', (string) $raw) || (int) $raw > $rule[1]) {
                return self::error('invalid_pagination', 'Invalid page or per_page.', 400);
            }
            $out[$key] = (int) $raw;
        }
        return $out;
    }
    private static function item($post) {
        return array('id' => (int) $post->ID, 'type' => $post->post_type, 'status' => $post->post_status,
            'title' => $post->post_title, 'content' => $post->post_content, 'excerpt' => $post->post_excerpt,
            'url' => get_permalink($post), 'modified_gmt' => $post->post_modified_gmt, 'revision' => self::revision($post));
    }
    private static function revision($post) {
        // WP_Post may use integer IDs while wpdb returns numeric strings.
        return hash('sha256', wp_json_encode(array((int) $post->ID, (string) $post->post_type, (string) $post->post_status,
            (int) $post->post_author, (string) $post->post_password, (string) $post->post_title,
            (string) $post->post_content, (string) $post->post_excerpt, (string) $post->post_modified_gmt)));
    }
    private static function matches_revision($request, $post) {
        $expected = $request->get_header('if-match');
        return is_string($expected) && hash_equals('"' . self::revision($post) . '"', $expected);
    }
    private static function readable($post) {
        return $post && in_array($post->post_type, array('post', 'page'), true) && $post->post_password === ''
            && ($post->post_status === 'publish' || ($post->post_status === 'draft' && (int) $post->post_author === get_current_user_id()));
    }
    public static function content_list($request) {
        $type = $request->get_param('type') ?? 'post';
        $status = $request->get_param('status') ?? 'publish';
        if (!in_array($type, array('post', 'page'), true) || !in_array($status, array('draft', 'publish'), true)) {
            return self::error('invalid_filter', 'Only post/page and draft/publish are supported.', 400);
        }
        $page = self::pagination($request);
        if (is_wp_error($page)) { return $page; }
        $args = array('post_type' => $type, 'post_status' => $status, 'has_password' => false,
            'posts_per_page' => $page['per_page'], 'paged' => $page['page'], 'orderby' => 'ID', 'order' => 'DESC');
        if ($status === 'draft') { $args['author'] = get_current_user_id(); }
        $query = new WP_Query($args);
        return array_merge($page, array('items' => array_map(array(__CLASS__, 'item'), array_values(array_filter($query->posts, array(__CLASS__, 'readable')))), 'total' => (int) $query->found_posts));
    }
    public static function content_get($request) {
        $post = get_post((int) $request['id']);
        if (!self::readable($post)) { return self::error('not_found', 'Content is unavailable.', 404); }
        return self::item($post);
    }
    private static function draft_body($request, $creating) {
        if (strlen($request->get_body()) > self::MAX_BODY) { return self::error('body_too_large', 'Body exceeds 256 KiB.', 413); }
        if (!$request->is_json_content_type()) { return self::error('json_required', 'Send application/json.', 415); }
        $data = $request->get_json_params();
        if (is_wp_error($data)) { return $data; }
        // json_decode separately distinguishes an empty object from an array.
        if (!is_object(json_decode($request->get_body())) || !is_array($data)) { return self::error('invalid_body', 'Body must be a JSON object.', 400); }
        $allowed = $creating ? array('type', 'title', 'content', 'excerpt') : array('title', 'content', 'excerpt');
        if (array_diff(array_keys($data), $allowed)) { return self::error('unknown_field', 'Body contains an unsupported field.', 400); }
        if (!$data) { return self::error('empty_body', 'At least one field is required.', 400); }
        foreach ($data as $key => $value) {
            if (!is_string($value)) { return self::error('invalid_field', 'All draft fields must be strings.', 400); }
        }
        if ($creating && (!isset($data['type'], $data['title'], $data['content']) || !in_array($data['type'], array('post', 'page'), true))) {
            return self::error('invalid_draft', 'Provide type (post/page), title, and content.', 400);
        }
        if (isset($data['title']) && (trim($data['title']) === '' || strlen($data['title']) > 1000)) {
            return self::error('invalid_title', 'Title must be nonempty and at most 1000 bytes.', 400);
        }
        $clean = array();
        foreach (array('title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt') as $input => $field) {
            if (array_key_exists($input, $data)) { $clean[$field] = $input === 'title' ? sanitize_text_field($data[$input]) : wp_kses_post($data[$input]); }
        }
        if (isset($clean['post_title']) && trim($clean['post_title']) === '') {
            return self::error('invalid_title', 'Title must contain plain text.', 400);
        }
        if (isset($data['type'])) { $clean['post_type'] = $data['type']; }
        return $clean;
    }
    public static function draft_create($request) {
        if (class_exists('MoeVibe_Operations') && !MoeVibe_Operations::is_execution()) { return self::error('mcp_approval_required','A website-side operation is required.',403); }
        $data = self::draft_body($request, true);
        if (is_wp_error($data)) { return $data; }
        $data['post_status'] = 'draft';
        $data['post_author'] = get_current_user_id();
        $data['comment_status'] = 'closed';
        $data['ping_status'] = 'closed';
        $id = wp_insert_post(wp_slash($data), true);
        if (is_wp_error($id)) { return self::error('write_failed', 'Draft could not be created.', 500); }
        self::audit('draft.create', (int) $id);
        return new WP_REST_Response(self::item(get_post($id)), 201);
    }
    public static function draft_update($request) { return self::draft_mutate($request, false); }
    public static function draft_trash($request) { return self::draft_mutate($request, true); }
    private static function draft_mutate($request, $trashing) {
        if (class_exists('MoeVibe_Operations') && !MoeVibe_Operations::is_execution()) { return self::error('mcp_approval_required','A website-side operation is required.',403); }
        global $wpdb;
        $data = $trashing ? array() : self::draft_body($request, false);
        if (is_wp_error($data)) { return $data; }
        if ($trashing && (!$request->is_json_content_type() || trim($request->get_body()) !== '{}')) {
            return self::error('invalid_body', 'Trash requests require an empty JSON object.', 400);
        }
        // wp_trash_post permanently deletes when the trash is disabled. Fail closed.
        if ($trashing && (!defined('EMPTY_TRASH_DAYS') || (int) EMPTY_TRASH_DAYS <= 0)) {
            return self::error('trash_disabled', 'WordPress trash must be enabled; permanent deletion is never allowed.', 409);
        }
        $id = (int) $request['id'];
        // A locking read prevents a concurrent editor from publishing/reassigning the post
        // between authorization and the WordPress write. Nontransactional storage fails closed.
        $table = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $wpdb->posts));
        if (!$table || strtolower($table->Engine) !== 'innodb') {
            return self::error('transaction_required', 'Draft updates require InnoDB transactional storage.', 503);
        }
        if ($wpdb->query('START TRANSACTION') === false) { return self::error('write_failed', 'Could not begin a safe draft update.', 503); }
        try {
            $post = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $id));
            if (!$post || !in_array($post->post_type, array('post', 'page'), true) || $post->post_status !== 'draft'
                || (int) $post->post_author !== get_current_user_id() || $post->post_password !== '') {
                $wpdb->query('ROLLBACK');
                return self::error('draft_not_found', 'Only your existing unprotected drafts can be updated.', 404);
            }
            if (!self::matches_revision($request, $post)) {
                $wpdb->query('ROLLBACK');
                return self::error('content_changed', 'Content changed or review revision is missing.', 412);
            }
            clean_post_cache($id);
            $data['ID'] = $id;
            $data['post_status'] = 'draft';
            $result = $trashing ? wp_trash_post($id) : wp_update_post(wp_slash($data), true);
            if (is_wp_error($result) || !$result) { throw new RuntimeException('Draft write failed.'); }
            // Read the database directly under the same lock, not a potentially stale object cache.
            $saved = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $id));
            if (!$saved || $saved->post_status !== ($trashing ? 'trash' : 'draft') || (int) $saved->post_author !== get_current_user_id()
                || $saved->post_type !== $post->post_type) { throw new RuntimeException('Draft invariant changed.'); }
            if ($wpdb->query('COMMIT') === false) { throw new RuntimeException('Draft commit failed.'); }
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            clean_post_cache($id);
            return self::error('write_failed', 'Draft could not be safely updated.', 500);
        }
        clean_post_cache($id);
        self::audit($trashing ? 'draft.trash' : 'draft.update', $id);
        return $trashing ? array('id' => $id, 'status' => 'trash', 'recoverable' => true) : self::item($saved);
    }
    public static function media_list($request) {
        $page = self::pagination($request);
        if (is_wp_error($page)) { return $page; }
        // Limit to media uploaded by the dedicated account; do not leak private parent media.
        $query = new WP_Query(array('post_type' => 'attachment', 'post_status' => 'inherit', 'author' => get_current_user_id(),
            'posts_per_page' => $page['per_page'], 'paged' => $page['page'], 'orderby' => 'ID', 'order' => 'DESC'));
        $items = array();
        foreach ($query->posts as $post) {
            $items[] = array('id' => (int) $post->ID, 'title' => $post->post_title, 'url' => wp_get_attachment_url($post->ID),
                'mime_type' => $post->post_mime_type, 'alt' => (string) get_post_meta($post->ID, '_wp_attachment_image_alt', true));
        }
        return array_merge($page, array('items' => $items, 'total' => (int) $query->found_posts));
    }
    private static function audit($action, $object_id = 0) {
        $entries = get_option(self::AUDIT, array());
        $entries[] = array('at' => gmdate('c'), 'actor' => get_current_user_id(), 'action' => $action, 'object_id' => $object_id);
        update_option(self::AUDIT, array_slice($entries, -200), false);
    }
    public static function admin_menu() {
        add_options_page('MoeVibe', 'MoeVibe', 'manage_options', 'moeart-site-bridge', array(__CLASS__, 'admin_page'));
    }
    public static function save_access() {
        if (class_exists('MoeVibe_Native_Admin')) {
            try { MoeVibe_Native_Admin::assert_owner_session(); }
            catch (RuntimeException $e) { wp_die(esc_html($e->getMessage()), 'MoeVibe', array('response'=>403)); }
        }
        if (!current_user_can('manage_options')) { wp_die('Forbidden', '', array('response' => 403)); }
        check_admin_referer('moeart_bridge_access');
        $id = isset($_POST['user_id']) ? absint($_POST['user_id']) : 0;
        $user = get_user_by('id', $id);
        if (!self::dedicated_user($user)) { wp_die('Choose a dedicated, unmodified MoeVibe Bridge user.', '', array('response' => 400)); }
        $raw = isset($_POST['scopes']) && is_array($_POST['scopes']) ? wp_unslash($_POST['scopes']) : array();
        $scopes = array_values(array_intersect(self::SCOPES, array_filter($raw, 'is_string')));
        $all = get_option(self::ACCESS, array());
        $all[$id] = array('enabled' => !empty($_POST['enabled']), 'scopes' => $scopes);
        update_option(self::ACCESS, $all, false);
        self::audit('access.update', $id);
        wp_safe_redirect(admin_url('options-general.php?page=moeart-site-bridge&saved=1'));
        exit;
    }
    public static function admin_page() {
        if (!current_user_can('manage_options')) { return; }
        $all = get_option(self::ACCESS, array());
        echo '<div class="wrap"><h1>MoeVibe</h1><p>Create a separate user with the <strong>MoeVibe Bridge (restricted)</strong> role. Enable only needed scopes below. Create its Application Password from the standard WordPress user profile and store it only in your bridge server secret environment. Never use an administrator account.</p>';
        echo '<p>HTTPS is mandatory. Writes manage owned drafts only. The optional content:trash scope permits moving an owned draft to the WordPress trash after MoeVibe owner approval; keep the Application Password only on the bridge server. Updates and trash require a matching review revision. Read excludes protected content and other authors’ drafts. No publishing, uploads, permanent deletion, settings changes, SQL, or shell commands are exposed.</p>';
        if (isset($_GET['saved'])) { echo '<div class="notice notice-success"><p>Access settings saved.</p></div>'; }
        $users = get_users(array('role' => self::ROLE, 'number' => 200));
        if (!$users) { echo '<p>No dedicated bridge users yet. Add one under Users → Add New.</p>'; }
        foreach ($users as $user) {
            $access = isset($all[$user->ID]) ? $all[$user->ID] : array('enabled' => false, 'scopes' => array());
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="background:#fff;padding:16px;margin:16px 0;max-width:760px">';
            echo '<h2>' . esc_html($user->user_login) . ' (ID ' . (int) $user->ID . ')</h2>';
            wp_nonce_field('moeart_bridge_access');
            echo '<input type="hidden" name="action" value="moeart_bridge_save"><input type="hidden" name="user_id" value="' . (int) $user->ID . '">';
            echo '<p><label><input type="checkbox" name="enabled" value="1" ' . checked(!empty($access['enabled']), true, false) . '> Enable bridge access</label></p>';
            foreach (self::SCOPES as $scope) {
                echo '<p><label><input type="checkbox" name="scopes[]" value="' . esc_attr($scope) . '" ' . checked(in_array($scope, $access['scopes'], true), true, false) . '> ' . esc_html($scope) . '</label></p>';
            }
            submit_button('Save access', 'secondary', 'submit', false);
            echo '</form>';
        }
        echo '<h2>Recent audit events</h2><p>Latest 200 write/access changes. No credentials, request bodies, IP addresses, or content are logged. This local bounded log is not tamper-proof.</p><table class="widefat"><thead><tr><th>UTC time</th><th>Actor ID</th><th>Action</th><th>Object/User ID</th></tr></thead><tbody>';
        foreach (array_reverse(get_option(self::AUDIT, array())) as $event) {
            echo '<tr><td>' . esc_html($event['at']) . '</td><td>' . (int) $event['actor'] . '</td><td>' . esc_html($event['action']) . '</td><td>' . (int) $event['object_id'] . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
// The legacy isolated adapter tests intentionally provide no WordPress core.
// Real installations always load the complete standalone MCP implementation.
if (defined('WPINC')) { require_once __DIR__ . '/includes/bootstrap.php'; }
register_activation_hook(__FILE__, array('MoeArt_Site_Bridge', 'activate'));
MoeArt_Site_Bridge::boot();
