<?php

/**
 * @link              https://larapush.com
 * @since             1.0.0
 * @package           Larapush_Auto_Push
 *
 * @wordpress-plugin
 * Plugin Name:       LaraPush Auto Push (Scheduled Category Pushes)
 * Plugin URI:        https://warpperformance.com
 * Description:       Companion add-on for "Push Notifications by LaraPush". Automatically sends a capped number of push notifications per day for NEW posts from selected categories, evenly spread across the day. Reuses the credentials already saved in the main LaraPush plugin.
 * Version:           1.0.0
 * Author:            Saurabh Guttedar
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       larapush-auto-push
 * Requires Plugins:  push-notifications-by-larapush
 */

if (!defined('WPINC')) {
    die();
}

define('LARAPUSH_AUTO_PUSH_VERSION', '1.0.0');
define('LARAPUSH_AUTO_PUSH_CRON_HOOK', 'larapush_auto_push_tick');
define('LARAPUSH_AUTO_PUSH_SCHEDULE', 'larapush_auto_push_interval');

class Larapush_Auto_Push
{
    const OPT_ENABLED      = 'larapush_auto_push_enabled';
    const OPT_CATEGORIES   = 'larapush_auto_push_categories';
    const OPT_DAILY_COUNT  = 'larapush_auto_push_daily_count';
    const OPT_MAX_AGE_HRS  = 'larapush_auto_push_max_age_hours';
    const OPT_BASELINE     = 'larapush_auto_push_baseline_ts';
    const OPT_SENT_DATE    = 'larapush_auto_push_sent_date';
    const OPT_SENT_COUNT   = 'larapush_auto_push_sent_count';
    const OPT_LOG          = 'larapush_auto_push_log';

    const MAIN_URL      = 'unlimited_push_notifications_by_larapush_panel_url';
    const MAIN_EMAIL    = 'unlimited_push_notifications_by_larapush_panel_email';
    const MAIN_PASSWORD = 'unlimited_push_notifications_by_larapush_panel_password';
    const MAIN_DOMAINS  = 'unlimited_push_notifications_by_larapush_panel_domains_selected';

    const META_PUSHED    = '_lpa_pushed';
    const META_PUSHED_AT = '_lpa_pushed_at';

    public function __construct()
    {
        add_filter('cron_schedules', [$this, 'register_cron_schedule']);
        add_action(LARAPUSH_AUTO_PUSH_CRON_HOOK, [$this, 'run_tick']);

        if (is_admin()) {
            add_action('admin_menu', [$this, 'add_menu'], 20);
            add_action('admin_post_larapush_auto_push_save', [$this, 'handle_save']);
            add_action('admin_post_larapush_auto_push_run_now', [$this, 'handle_run_now']);
            add_action('admin_notices', [$this, 'maybe_warn_main_plugin_missing']);
        }
    }

    public function register_cron_schedule($schedules)
    {
        $count = max(1, (int) get_option(self::OPT_DAILY_COUNT, 3));
        $interval = (int) floor(DAY_IN_SECONDS / $count);

        $schedules[LARAPUSH_AUTO_PUSH_SCHEDULE] = [
            'interval' => $interval,
            'display'  => sprintf('LaraPush Auto Push (every %d sec)', $interval),
        ];
        return $schedules;
    }

    public static function reschedule()
    {
        self::clear_schedule();
        if (get_option(self::OPT_ENABLED)) {
            $count = max(1, (int) get_option(self::OPT_DAILY_COUNT, 3));
            $interval = (int) floor(DAY_IN_SECONDS / $count);
            wp_schedule_event(time() + $interval, LARAPUSH_AUTO_PUSH_SCHEDULE, LARAPUSH_AUTO_PUSH_CRON_HOOK);
        }
    }

    public static function clear_schedule()
    {
        $timestamp = wp_next_scheduled(LARAPUSH_AUTO_PUSH_CRON_HOOK);
        while ($timestamp) {
            wp_unschedule_event($timestamp, LARAPUSH_AUTO_PUSH_CRON_HOOK);
            $timestamp = wp_next_scheduled(LARAPUSH_AUTO_PUSH_CRON_HOOK);
        }
    }

    public function run_tick()
    {
        if (!get_option(self::OPT_ENABLED)) {
            return;
        }

        if (!$this->acquire_lock()) {
            return;
        }

        try {
            $today = current_time('Y-m-d');
            if (get_option(self::OPT_SENT_DATE) !== $today) {
                update_option(self::OPT_SENT_DATE, $today);
                update_option(self::OPT_SENT_COUNT, 0);
            }

            $count_today = (int) get_option(self::OPT_SENT_COUNT, 0);
            $daily_limit = max(1, (int) get_option(self::OPT_DAILY_COUNT, 3));
            if ($count_today >= $daily_limit) {
                return;
            }

            $post = $this->find_next_post();
            if (!$post) {
                return;
            }

            update_post_meta($post->ID, self::META_PUSHED, 1);
            update_post_meta($post->ID, self::META_PUSHED_AT, current_time('mysql'));

            $result = $this->send_post($post);

            if ($result['success']) {
                update_option(self::OPT_SENT_COUNT, $count_today + 1);
                $this->log(sprintf('Sent "%s" (post #%d). %s', get_the_title($post), $post->ID, $result['message']));
            } else {
                $this->log(sprintf('FAILED "%s" (post #%d): %s', get_the_title($post), $post->ID, $result['message']));
            }
        } finally {
            $this->release_lock();
        }
    }

    private function acquire_lock()
    {
        if (get_transient('larapush_auto_push_lock')) {
            return false;
        }
        set_transient('larapush_auto_push_lock', 1, 60);
        return true;
    }

    private function release_lock()
    {
        delete_transient('larapush_auto_push_lock');
    }

    private function find_next_post()
    {
        $categories = (array) get_option(self::OPT_CATEGORIES, []);
        if (empty($categories)) {
            return null;
        }

        $baseline = (int) get_option(self::OPT_BASELINE, time());
        $max_age  = max(1, (int) get_option(self::OPT_MAX_AGE_HRS, 48));
        $earliest = max($baseline, time() - ($max_age * HOUR_IN_SECONDS));

        $query = new WP_Query([
            'post_type'           => 'post',
            'post_status'         => 'publish',
            'posts_per_page'      => 1,
            'orderby'             => 'date',
            'order'               => 'DESC',
            'ignore_sticky_posts' => true,
            'no_found_rows'       => true,
            'category__in'        => array_map('intval', $categories),
            'date_query'          => [
                ['after' => gmdate('Y-m-d H:i:s', $earliest), 'column' => 'post_date_gmt', 'inclusive' => false],
            ],
            'meta_query'          => [
                ['key' => self::META_PUSHED, 'compare' => 'NOT EXISTS'],
            ],
        ]);

        return $query->have_posts() ? $query->posts[0] : null;
    }

    private function send_post($post)
    {
        $creds = $this->get_credentials();
        if (!$creds) {
            return ['success' => false, 'message' => 'Main LaraPush plugin is not connected (missing URL/email/password).'];
        }

        $domains = (array) get_option(self::MAIN_DOMAINS, []);
        $endpoint = $this->assemble_url($creds['url'], '/api/createCampaign');

        $image = get_the_post_thumbnail_url($post->ID, 'full');
        $icon  = get_site_icon_url(192);

        $response = wp_remote_post($endpoint, [
            'timeout' => 20,
            'headers' => [
                'Accept'       => 'application/json',
                'content-type' => 'application/json',
            ],
            'body' => wp_json_encode([
                'email'        => $creds['email'],
                'password'     => $creds['password'],
                'domains'      => array_values($domains),
                'title'        => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
                'message'      => $this->get_description($post),
                'icon'         => $icon ?: '',
                'image'        => $image ?: '',
                'url'          => get_permalink($post),
                'schedule_now' => 1,
                'source'       => 'WordPress Auto Push Add-on',
            ]),
        ]);

        if (is_wp_error($response)) {
            return ['success' => false, 'message' => $response->get_error_message()];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response));

        if ($code !== 200 || !$body || empty($body->success)) {
            $msg = ($body && isset($body->message)) ? $body->message : ('HTTP ' . $code);
            return ['success' => false, 'message' => $msg];
        }

        return ['success' => true, 'message' => isset($body->message) ? $body->message : 'OK'];
    }

    private function get_credentials()
    {
        $url      = $this->decode(get_option(self::MAIN_URL, ''));
        $email    = $this->decode(get_option(self::MAIN_EMAIL, ''));
        $password = $this->decode(get_option(self::MAIN_PASSWORD, ''));

        if (empty($url) || empty($email) || empty($password)) {
            return false;
        }
        return ['url' => $url, 'email' => $email, 'password' => $password];
    }

    private function decode($msg)
    {
        if (!is_string($msg) || strpos($msg, '-') === false) {
            return $msg;
        }
        $parts = explode('-', $msg);
        $chars = array_map(function ($n) {
            return chr((int) $n - 415);
        }, $parts);
        return base64_decode(implode('', $chars));
    }

    private function assemble_url($url, $path)
    {
        $parsed = wp_parse_url(trim($url));
        $base = ($parsed['scheme'] ?? 'https') . '://'
            . ($parsed['host'] ?? 'localhost')
            . (isset($parsed['port']) ? ':' . $parsed['port'] : '');

        return $base . $path
            . '?plugin_version=' . LARAPUSH_AUTO_PUSH_VERSION
            . '&wordpress_version=' . get_bloginfo('version');
    }

    private function get_description($post)
    {
        $desc = $post->post_excerpt;
        if (empty($desc)) {
            foreach (['_yoast_wpseo_metadesc', 'rank_math_description', '_aioseo_og_description'] as $key) {
                $val = get_post_meta($post->ID, $key, true);
                if (!empty($val) && is_string($val)) {
                    $desc = $val;
                    break;
                }
            }
        }
        if (empty($desc)) {
            $desc = wp_strip_all_tags($post->post_content);
        }
        $desc = html_entity_decode($desc, ENT_QUOTES, 'UTF-8');
        return wp_trim_words($desc, 20, '');
    }

    private function log($line)
    {
        $log = (array) get_option(self::OPT_LOG, []);
        array_unshift($log, '[' . current_time('Y-m-d H:i') . '] ' . $line);
        update_option(self::OPT_LOG, array_slice($log, 0, 20));
    }

    public function add_menu()
    {
        $parent = 'unlimited-push-notifications-by-larapush';
        global $admin_page_hooks;
        if (!isset($admin_page_hooks[$parent])) {
            $parent = 'options-general.php';
        }
        add_submenu_page(
            $parent,
            'LaraPush Auto Push',
            'Auto Push',
            'manage_options',
            'larapush-auto-push',
            [$this, 'render_settings']
        );
    }

    public function maybe_warn_main_plugin_missing()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $screen = get_current_screen();
        if (!$screen || strpos($screen->id, 'larapush-auto-push') === false) {
            return;
        }
        if (!$this->get_credentials()) {
            echo '<div class="notice notice-error"><p><strong>LaraPush Auto Push:</strong> the main "Push Notifications by LaraPush" plugin is not connected. Configure and connect it first &mdash; this add-on reuses its panel credentials.</p></div>';
        }
    }

    public function render_settings()
    {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }

        $enabled    = (bool) get_option(self::OPT_ENABLED);
        $selected   = (array) get_option(self::OPT_CATEGORIES, []);
        $daily      = (int) get_option(self::OPT_DAILY_COUNT, 3);
        $max_age    = (int) get_option(self::OPT_MAX_AGE_HRS, 48);
        $log        = (array) get_option(self::OPT_LOG, []);
        $sent_today = (get_option(self::OPT_SENT_DATE) === current_time('Y-m-d')) ? (int) get_option(self::OPT_SENT_COUNT, 0) : 0;
        $connected  = (bool) $this->get_credentials();
        $next       = wp_next_scheduled(LARAPUSH_AUTO_PUSH_CRON_HOOK);
        $domains    = (array) get_option(self::MAIN_DOMAINS, []);

        $categories = get_categories(['hide_empty' => false]);
        ?>
        <div class="wrap">
            <h1>LaraPush Auto Push</h1>
            <p>Automatically send up to a set number of push notifications per day for <strong>new posts</strong> from the categories you choose, evenly spread across the day. Old/back-catalogue posts are never sent.</p>

            <table class="form-table">
                <tr>
                    <th>Connection</th>
                    <td><?php echo $connected
                        ? '<span style="color:green;">&#10003; Using main plugin credentials</span>'
                        : '<span style="color:red;">&#10007; Main plugin not connected</span>'; ?></td>
                </tr>
                <tr>
                    <th>Status</th>
                    <td>
                        <?php echo $enabled ? '<strong style="color:green;">Active</strong>' : '<strong>Paused</strong>'; ?>
                        &nbsp;&middot;&nbsp; Sent today: <strong><?php echo (int) $sent_today; ?></strong> / <?php echo (int) $daily; ?>
                        <?php if ($enabled && $next) { ?>
                            &nbsp;&middot;&nbsp; Next check: <?php echo esc_html(get_date_from_gmt(gmdate('Y-m-d H:i:s', $next), 'Y-m-d H:i')); ?>
                        <?php } ?>
                        <?php if (empty($domains)) { ?>
                            <br><em style="color:#b32d2e;">No target domains selected in the main plugin &mdash; the campaign will be sent with an empty domain list.</em>
                        <?php } ?>
                        <?php if (get_option('unlimited_push_notifications_by_larapush_push_on_publish', '0') === '1') { ?>
                            <br><strong style="color:#b32d2e;">&#9888; "Push on Publish" is ON in the main plugin.</strong>
                            <em>New posts may then be notified twice (once on publish, once here). Turn one of them off for any overlapping category to avoid duplicate notifications.</em>
                        <?php } ?>
                    </td>
                </tr>
            </table>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="larapush_auto_push_save">
                <?php wp_nonce_field('larapush_auto_push_save'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">Enable automation</th>
                        <td><label><input type="checkbox" name="enabled" value="1" <?php checked($enabled); ?>> Send scheduled pushes</label></td>
                    </tr>
                    <tr>
                        <th scope="row">Categories</th>
                        <td>
                            <select name="categories[]" multiple size="8" style="min-width:280px;">
                                <?php foreach ($categories as $cat) { ?>
                                    <option value="<?php echo (int) $cat->term_id; ?>" <?php selected(true, in_array($cat->term_id, $selected)); ?>>
                                        <?php echo esc_html($cat->name); ?> (<?php echo (int) $cat->count; ?>)
                                    </option>
                                <?php } ?>
                            </select>
                            <p class="description">Only new posts in these categories are eligible. Hold Ctrl/Cmd to pick more than one.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Max pushes per day</th>
                        <td>
                            <input type="number" name="daily_count" min="1" max="48" value="<?php echo (int) $daily; ?>">
                            <p class="description">Evenly spread across 24h (e.g. 3 &rarr; one check every 8 hours).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Freshness window (hours)</th>
                        <td>
                            <input type="number" name="max_age_hours" min="1" max="720" value="<?php echo (int) $max_age; ?>">
                            <p class="description">A post is only eligible if published within this many hours. Guarantees "new posts only".</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Save Settings'); ?>
            </form>

            <hr>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="larapush_auto_push_run_now">
                <?php wp_nonce_field('larapush_auto_push_run_now'); ?>
                <p>
                    <button type="submit" class="button">Send next eligible post now</button>
                    <span class="description">Runs one tick immediately (respects the daily cap). Useful for testing.</span>
                </p>
            </form>

            <h2>Recent activity</h2>
            <?php if (empty($log)) { ?>
                <p><em>No activity yet.</em></p>
            <?php } else { ?>
                <ul style="font-family:monospace;font-size:12px;">
                    <?php foreach ($log as $line) { ?>
                        <li><?php echo esc_html($line); ?></li>
                    <?php } ?>
                </ul>
            <?php } ?>
        </div>
        <?php
    }

    public function handle_save()
    {
        if (!current_user_can('manage_options') || !check_admin_referer('larapush_auto_push_save')) {
            wp_die('Unauthorized.');
        }

        $was_enabled = (bool) get_option(self::OPT_ENABLED);

        $enabled    = !empty($_POST['enabled']);
        $categories = isset($_POST['categories']) ? array_map('intval', (array) $_POST['categories']) : [];
        $daily      = isset($_POST['daily_count']) ? max(1, min(48, (int) $_POST['daily_count'])) : 3;
        $max_age    = isset($_POST['max_age_hours']) ? max(1, min(720, (int) $_POST['max_age_hours'])) : 48;

        update_option(self::OPT_ENABLED, $enabled);
        update_option(self::OPT_CATEGORIES, $categories);
        update_option(self::OPT_DAILY_COUNT, $daily);
        update_option(self::OPT_MAX_AGE_HRS, $max_age);

        if ($enabled && !$was_enabled) {
            update_option(self::OPT_BASELINE, time());
        }

        self::reschedule();

        wp_safe_redirect(add_query_arg(['page' => 'larapush-auto-push', 'saved' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_run_now()
    {
        if (!current_user_can('manage_options') || !check_admin_referer('larapush_auto_push_run_now')) {
            wp_die('Unauthorized.');
        }
        $this->run_tick();
        wp_safe_redirect(add_query_arg(['page' => 'larapush-auto-push', 'ran' => '1'], admin_url('admin.php')));
        exit;
    }
}

new Larapush_Auto_Push();

register_activation_hook(__FILE__, function () {
    if (get_option(Larapush_Auto_Push::OPT_BASELINE, null) === null) {
        update_option(Larapush_Auto_Push::OPT_BASELINE, time());
    }
    Larapush_Auto_Push::reschedule();
});

register_deactivation_hook(__FILE__, function () {
    Larapush_Auto_Push::clear_schedule();
});
