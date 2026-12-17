<?php
/**
 * Athlete Self-Claim Feature
 *
 * Allows registered users to claim athlete profiles and link their results
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles athlete profile claiming and ownership
 */
class AthleteClaim {
    private static ?AthleteClaim $instance = null;

    public static function instance(): AthleteClaim {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        if (did_action('init')) {
            $this->register_endpoints();
        } else {
            add_action('init', [$this, 'register_endpoints']);
        }
        add_action('wp_ajax_pausatf_claim_athlete', [$this, 'ajax_claim_athlete']);
        add_action('wp_ajax_pausatf_verify_claim', [$this, 'ajax_verify_claim']);
        add_action('wp_ajax_pausatf_unclaim_athlete', [$this, 'ajax_unclaim_athlete']);
        add_action('admin_post_pausatf_claim_athlete', [$this, 'handle_form']);
        add_action('admin_post_pausatf_unclaim_athlete', [$this, 'handle_form']);
        add_action('admin_post_pausatf_verify_claim', [$this, 'ajax_verify_claim']);
        add_action('admin_post_pausatf_review_claim', [$this, 'review_claim']);
        add_action('template_redirect', [$this, 'verification_prompt']);
        add_filter('post_row_actions', [$this, 'review_link'], 10, 2);
        add_action('admin_notices', [$this, 'review_form']);
        add_shortcode('pausatf_my_results', [$this, 'render_my_results']);
        add_shortcode('pausatf_claim_form', [$this, 'render_claim_form']);
    }

    public function register_endpoints(): void {
        add_rewrite_endpoint('claim', EP_PAGES);
        register_post_type('pausatf_claim', [
            'labels' => [
                'name' => __('Profile Claims', 'pausatf-results'),
                'singular_name' => __('Profile Claim', 'pausatf-results'),
            ],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'pausatf-results',
            'supports' => false,
            'map_meta_cap' => false,
            'capabilities' => [
                'edit_posts' => 'manage_options',
                'edit_others_posts' => 'manage_options',
                'read_private_posts' => 'manage_options',
                'read_post' => 'manage_options',
                'edit_post' => 'do_not_allow',
                'delete_post' => 'do_not_allow',
                'create_posts' => 'do_not_allow',
                'publish_posts' => 'do_not_allow',
                'delete_posts' => 'do_not_allow',
            ],
        ]);
    }

    /**
     * Get athlete ID claimed by a user
     *
     * @param int $user_id WordPress user ID
     * @return int|null Athlete post ID
     */
    public function get_user_athlete(int $user_id): ?int {
        return PublicResults::unique_id(get_user_meta($user_id, '_pausatf_athlete_id'));
    }

    /**
     * Get user who claimed an athlete
     *
     * @param int $athlete_id Athlete post ID
     * @return int|null User ID
     */
    public function get_athlete_owner(int $athlete_id): ?int {
        return PublicResults::unique_id(get_post_meta($athlete_id, '_pausatf_claimed_by'));
    }

    /**
     * Check if athlete is claimed
     *
     * @param int $athlete_id Athlete post ID
     * @return bool
     */
    public function is_claimed(int $athlete_id): bool {
        return (bool) get_post_meta($athlete_id, '_pausatf_claimed_by');
    }

    /**
     * Check if user can claim athlete
     *
     * @param int $user_id WordPress user ID
     * @param int $athlete_id Athlete post ID
     * @return bool|string True if can claim, error message otherwise
     */
    public function can_claim(int $user_id, int $athlete_id): bool|string {
        if (!$this->may_act_for($user_id) || !get_user_by('id', $user_id)) {
            return __('You must be logged in to claim a profile.', 'pausatf-results');
        }
        if (!PublicResults::post($athlete_id, 'pausatf_athlete')) {
            return __('Athlete not found.', 'pausatf-results');
        }
        if (get_user_meta($user_id, '_pausatf_athlete_id')) {
            return __('You have already claimed an athlete profile.', 'pausatf-results');
        }
        if ($this->is_claimed($athlete_id)) {
            return __('This athlete profile has already been claimed.', 'pausatf-results');
        }
        // Legacy installations may have saved only one side of the relationship.
        // Require both reverse lookups to succeed before reserving a new link.
        global $wpdb;
        $conflict = $wpdb->get_var($wpdb->prepare(
            "SELECT EXISTS (SELECT 1 FROM {$wpdb->postmeta}
                 WHERE meta_key = '_pausatf_claimed_by' AND meta_value = %s)
             OR EXISTS (SELECT 1 FROM {$wpdb->usermeta}
                 WHERE meta_key = '_pausatf_athlete_id' AND meta_value = %s)",
            (string) $user_id, (string) $athlete_id
        ));
        if ((string) $conflict !== '0' || get_post_meta($athlete_id, '_pausatf_claimed_at')) {
            return __('Please contact an administrator to check the profile link.', 'pausatf-results');
        }
        return true;
    }

    private function may_act_for(int $user_id): bool {
        return $user_id > 0 && (get_current_user_id() === $user_id || current_user_can('manage_options'));
    }

    /** @return array{success:false,error:string} */
    private function failure(): array {
        return ['success' => false, 'error' => __('Unable to complete this claim. Check the profile and try again.', 'pausatf-results')];
    }

    /**
     * Serialize both sides of the relationship, including competing requests
     * for different profiles by one user. Connection locks expire on disconnect.
     *
     * @param callable():array<string,mixed> $operation
     * @return array<string,mixed>
     */
    private function locked(callable $operation): array {
        global $wpdb;
        static $busy = false;
        $lock = Storage\ResultsRepository::claim_lock();
        // GET_LOCK alone permits reentry on the connection running reset hooks.
        if ($busy || (int) $wpdb->get_var($wpdb->prepare(
            'SELECT CASE WHEN IS_FREE_LOCK(%s) = 1 THEN GET_LOCK(%s, 0) ELSE 0 END', $lock, $lock
        )) !== 1) {
            return ['success' => false, 'error' => __('Claims are busy. Please try again.', 'pausatf-results')];
        }
        $busy = true;
        try {
            return $operation();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            $busy = false;
        }
    }

    private function refresh(int $user_id, int $athlete_id): void {
        wp_cache_delete($user_id, 'user_meta');
        clean_post_cache($athlete_id);
    }

    /** @return array<string,mixed> */
    public function submit_claim(int $user_id, int $athlete_id, string $verification_method = 'admin'): array {
        if (!$this->may_act_for($user_id) || $athlete_id < 1) {
            return $this->failure();
        }
        $result = $this->locked(function () use ($user_id, $athlete_id, $verification_method): array {
            $this->refresh($user_id, $athlete_id);
            $allowed = $this->can_claim($user_id, $athlete_id);
            if ($allowed !== true) {
                return ['success' => false, 'error' => $allowed];
            }
            $pending = get_posts([
                'post_type' => 'pausatf_claim', 'post_status' => 'pending', 'fields' => 'ids',
                'numberposts' => 1, 'cache_results' => false,
                'meta_query' => [
                    ['key' => '_pausatf_user_id', 'value' => $user_id],
                    ['key' => '_pausatf_athlete_id', 'value' => $athlete_id],
                ],
            ]);
            if ($pending) {
                $id = (int) $pending[0];
                if ($this->pending($id) !== [$user_id, $athlete_id]) {
                    return $this->failure();
                }
                return $this->reserve_delivery($id, $user_id, $athlete_id);
            }
            $claim_id = wp_insert_post([
                'post_type' => 'pausatf_claim',
                'post_title' => sprintf('Claim: %s by User %d', get_the_title($athlete_id), $user_id),
                'post_status' => 'pending',
                'post_author' => $user_id,
                'meta_input' => [
                    '_pausatf_user_id' => $user_id,
                    '_pausatf_athlete_id' => $athlete_id,
                    '_pausatf_verification_method' => $verification_method,
                    '_pausatf_submitted_at' => current_time('mysql'),
                ],
            ], true);
            if (!is_int($claim_id) || !$claim_id || $this->pending($claim_id) !== [$user_id, $athlete_id]) {
                return $this->failure();
            }
            return $this->reserve_delivery($claim_id, $user_id, $athlete_id);
        });
        if (!$result['success'] || isset($result['status'])) {
            return $result;
        }
        $id = $result['claim_id'];
        if (isset($result['token'])) {
            $token = $result['token'];
            unset($result['token']);
            if (!$this->send_verification_email($user_id, $athlete_id, $id, $token)) {
                delete_post_meta($id, '_pausatf_verify_token', hash('sha256', $token));
                return $this->failure();
            }
            return $result + ['status' => 'pending_email',
                'message' => __('Verification email sent. Please check your inbox.', 'pausatf-results')];
        }
        if (!isset($result['delivery'])) {
            return $this->approve($id, 'auto');
        }
        if (!$this->notify_admin_of_claim($id)) {
            delete_post_meta($id, '_pausatf_review_requested', $result['delivery']);
        }
        unset($result['delivery']);
        return $result + ['status' => 'pending_review',
            'message' => __('Your claim has been submitted for review.', 'pausatf-results')];
    }

    /**
     * Reserve delivery before releasing the claim lock. Mail runs outside it.
     * Failed sends only release their own reservation so retries cannot cancel a newer link.
     *
     * @return array<string,mixed>
     */
    private function reserve_delivery(int $id, int $user, int $athlete): array {
        $result = ['success' => true, 'claim_id' => $id];
        if (get_post_meta($id, '_pausatf_review_requested', true)) {
            return $result + ['status' => 'pending_review',
                'message' => __('Your claim is already pending.', 'pausatf-results')];
        }
        $method = get_post_meta($id, '_pausatf_verification_method', true);
        if ($method === 'auto' && $this->verify_email_match($user, $athlete)) {
            return $result;
        }
        if ($method === 'email' && $this->verify_email_match($user, $athlete)) {
            if (get_post_meta($id, '_pausatf_verify_token', true)
                && (int) get_post_meta($id, '_pausatf_token_expires', true) > time()) {
                return $result + ['status' => 'pending_email',
                    'message' => __('Please check your inbox for the verification link.', 'pausatf-results')];
            }
            $this->clear_token($id);
            $token = wp_generate_password(32, false);
            if (!add_post_meta($id, '_pausatf_verify_token', hash('sha256', $token), true)
                || !add_post_meta($id, '_pausatf_token_expires', time() + DAY_IN_SECONDS, true)) {
                delete_post_meta($id, '_pausatf_verify_token', hash('sha256', $token));
                return $this->failure();
            }
            return $result + ['token' => $token];
        }
        $delivery = wp_generate_password(32, false);
        if (!add_post_meta($id, '_pausatf_review_requested', $delivery, true)) {
            return $this->failure();
        }
        return $result + ['delivery' => $delivery];
    }

    /** @return array{int,int}|null */
    private function pending(int $id): ?array {
        if ($id < 1) {
            return null;
        }
        clean_post_cache($id);
        $claim = get_post($id);
        if (!is_object($claim) || $claim->post_type !== 'pausatf_claim' || $claim->post_status !== 'pending') {
            return null;
        }
        $user = PublicResults::unique_id(get_post_meta($id, '_pausatf_user_id'));
        $athlete = PublicResults::unique_id(get_post_meta($id, '_pausatf_athlete_id'));
        return $user && $athlete ? [$user, $athlete] : null;
    }

    private static function id(mixed $value): int {
        return PublicResults::unique_id([$value]) ?? 0;
    }

    /** @return array<string,mixed> */
    public function approve_claim(int $claim_id): array {
        return $this->approve($claim_id, 'admin');
    }

    /** @return array<string,mixed> */
    private function approve(int $claim_id, string $method, string $token = ''): array {
        $result = $this->locked(function () use ($claim_id, $method, $token): array {
            $pending = $this->pending($claim_id);
            if (!$pending) {
                return $this->failure();
            }
            [$user, $athlete] = $pending;
            $this->refresh($user, $athlete);
            if ($method === 'admin') {
                if (!current_user_can('manage_options')) {
                    return $this->failure();
                }
            } elseif (get_current_user_id() !== $user
                || get_post_meta($claim_id, '_pausatf_verification_method', true) !== $method
                || !$this->verify_email_match($user, $athlete)
                || ($method === 'email' && !$this->valid_token($claim_id, $token))) {
                return $this->failure();
            }
            if ($this->can_claim($user, $athlete) !== true || get_post_meta($claim_id, '_pausatf_approved_at')) {
                return $this->failure();
            }
            $now = current_time('mysql');
            // Only link the account to the existing post. Printed names are
            // not identities and can belong to several different competitors.
            if (!add_user_meta($user, '_pausatf_athlete_id', $athlete, true)) {
                return $this->failure();
            }
            $linked = false;
            $committed = false;
            try {
                $linked = (bool) add_post_meta($athlete, '_pausatf_claimed_by', $user, true);
                if (!$linked || !add_post_meta($athlete, '_pausatf_claimed_at', $now, true)
                    || !add_post_meta($claim_id, '_pausatf_approved_at', $now, true)
                    || !$this->set_status($claim_id, 'publish')) {
                    return $this->failure();
                }
                $this->refresh($user, $athlete);
                if (PublicResults::linked_athlete($user) !== $athlete
                    || get_post_meta($athlete, '_pausatf_claimed_at', true) !== $now
                    || get_post_meta($claim_id, '_pausatf_approved_at', true) !== $now) {
                    $this->set_status($claim_id, 'pending');
                    return $this->failure();
                }
                $committed = true;
            } finally {
                if (!$committed) {
                    delete_user_meta($user, '_pausatf_athlete_id', $athlete);
                    if ($linked) {
                        delete_post_meta($athlete, '_pausatf_claimed_by', $user);
                        delete_post_meta($athlete, '_pausatf_claimed_at', $now);
                        delete_post_meta($claim_id, '_pausatf_approved_at', $now);
                    }
                }
            }
            $this->clear_token($claim_id);
            return ['success' => true, 'user' => $user, 'athlete' => $athlete];
        });
        if (!$result['success']) {
            return $result;
        }
        do_action('pausatf_athlete_claimed', $result['athlete'], $result['user']);
        $this->notify_user_approved($result['user'], $result['athlete']);
        return ['success' => true, 'claim_id' => $claim_id, 'status' => 'approved',
            'message' => __('Profile claimed successfully!', 'pausatf-results')];
    }

    private function set_status(int $claim_id, string $status): bool {
        return wp_update_post(['ID' => $claim_id, 'post_status' => $status], true) === $claim_id
            && get_post_status($claim_id) === $status;
    }

    /** @return array<string,mixed> */
    public function deny_claim(int $claim_id, string $reason = ''): array {
        if (!current_user_can('manage_options')) {
            return $this->failure();
        }
        $result = $this->locked(function () use ($claim_id, $reason): array {
            $pending = $this->pending($claim_id);
            if (!$pending) {
                return $this->failure();
            }
            $now = current_time('mysql');
            if (!add_post_meta($claim_id, '_pausatf_denied_at', $now, true)) {
                return $this->failure();
            }
            $saved = add_post_meta($claim_id, '_pausatf_denial_reason', wp_slash($reason), true);
            if (!$saved || !$this->set_status($claim_id, 'trash')
                || get_post_meta($claim_id, '_pausatf_denied_at', true) !== $now
                || get_post_meta($claim_id, '_pausatf_denial_reason') !== [$reason]) {
                if (get_post_status($claim_id) === 'trash') {
                    $this->set_status($claim_id, 'pending');
                }
                if ($saved) {
                    delete_post_meta($claim_id, '_pausatf_denial_reason', wp_slash($reason));
                }
                delete_post_meta($claim_id, '_pausatf_denied_at', $now);
                return $this->failure();
            }
            $this->clear_token($claim_id);
            return ['success' => true, 'user' => $pending[0]];
        });
        if (!$result['success']) {
            return $result;
        }
        $this->notify_user_denied($result['user'], $reason);
        return ['success' => true, 'message' => __('Claim denied.', 'pausatf-results')];
    }

    /** @return array<string,mixed> */
    public function unclaim(int $user_id, ?int $expected = null): array {
        if (!$this->may_act_for($user_id)) {
            return $this->failure();
        }
        return $this->locked(function () use ($user_id, $expected): array {
            wp_cache_delete($user_id, 'user_meta');
            $athlete = $this->get_user_athlete($user_id);
            if (!$athlete || ($expected !== null && $expected !== $athlete)) {
                return $this->failure();
            }
            clean_post_cache($athlete);
            if ($this->get_athlete_owner($athlete) !== $user_id
                || !delete_user_meta($user_id, '_pausatf_athlete_id', $athlete)) {
                return $this->failure();
            }
            if (!delete_post_meta($athlete, '_pausatf_claimed_by', $user_id)) {
                add_user_meta($user_id, '_pausatf_athlete_id', $athlete, true);
                return $this->failure();
            }
            if (get_post_meta($athlete, '_pausatf_claimed_at')
                && !delete_post_meta($athlete, '_pausatf_claimed_at')) {
                // Keep a retryable pair. A lone timestamp prevents a new claim.
                add_post_meta($athlete, '_pausatf_claimed_by', $user_id, true);
                add_user_meta($user_id, '_pausatf_athlete_id', $athlete, true);
                return $this->failure();
            }
            return ['success' => true, 'message' => __('Profile unclaimed.', 'pausatf-results')];
        });
    }

    private function verify_email_match(int $user_id, int $athlete_id): bool {
        $user = get_user_by('id', $user_id);
        $contacts = get_post_meta($athlete_id, '_pausatf_email');
        $contact = is_array($contacts) && count($contacts) === 1 ? $contacts[0] : null;
        return $user && is_string($contact) && is_email($contact) && strcasecmp($user->user_email, $contact) === 0;
    }

    private function valid_token(int $id, string $token): bool {
        $stored = get_post_meta($id, '_pausatf_verify_token', true);
        if (strlen($token) !== 32 || !is_string($stored)
            || time() >= (int) get_post_meta($id, '_pausatf_token_expires', true)) {
            return false;
        }
        // Only previously issued links carry a 32-character plaintext verifier.
        return hash_equals($stored, strlen($stored) === 32 ? $token : hash('sha256', $token));
    }

    private function clear_token(int $id): void {
        delete_post_meta($id, '_pausatf_verify_token');
        delete_post_meta($id, '_pausatf_token_expires');
    }

    private function send_verification_email(int $user_id, int $athlete_id, int $claim_id, string $token): bool {
        $user = get_user_by('id', $user_id);
        if (!$user) {
            return false;
        }
        $url = add_query_arg(['pausatf_verify' => '1', 'claim' => $claim_id, 'token' => $token], home_url());
        return wp_mail(
            $user->user_email,
            __('Verify your PAUSATF athlete profile claim', 'pausatf-results'),
            sprintf(
                // translators: 1 is the athlete name, 2 is a verification link.
                __("Confirm your claim for %1\$s within 24 hours.\n\n%2\$s", 'pausatf-results'),
                get_the_title($athlete_id),
                $url
            )
        );
    }

    /**
     * Notify admin of new claim
     */
    private function notify_admin_of_claim(int $claim_id): bool {
        $admin_email = get_option('admin_email');

        return wp_mail(
            $admin_email,
            __('New athlete profile claim request', 'pausatf-results'),
            sprintf(
                /* translators: %s is the URL where an administrator reviews the claim. */
                __("A new athlete profile claim has been submitted.\n\nReview it here: %s", 'pausatf-results'),
                $this->review_url($claim_id)
            )
        );
    }

    /**
     * Notify user of approval
     */
    private function notify_user_approved(int $user_id, int $athlete_id): void {
        $user = get_user_by('id', $user_id);
        if (!$user) {
            return;
        }

        wp_mail(
            $user->user_email,
            __('Your PAUSATF athlete profile claim has been approved', 'pausatf-results'),
            sprintf(
                /* translators: 1: athlete profile title, 2: profile URL. */
                __("Your claim for the athlete profile \"%1\$s\" has been approved.\n\nView your profile: %2\$s", 'pausatf-results'),
                get_the_title($athlete_id),
                get_permalink($athlete_id)
            )
        );
    }

    /**
     * Notify user of denial
     */
    private function notify_user_denied(int $user_id, string $reason): void {
        $user = get_user_by('id', $user_id);
        if (!$user) {
            return;
        }

        $message = __("Your athlete profile claim has been denied.", 'pausatf-results');
        if ($reason) {
            $message .= "\n\n" . __('Reason:', 'pausatf-results') . ' ' . $reason;
        }

        wp_mail(
            $user->user_email,
            __('Your PAUSATF athlete profile claim status', 'pausatf-results'),
            $message
        );
    }

    private function require_post(): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !get_current_user_id()) {
            wp_die(esc_html__('Please sign in and submit the form.', 'pausatf-results'), '', ['response' => 403]);
        }
    }

    public function ajax_claim_athlete(): void {
        $this->require_post();
        check_ajax_referer('pausatf_claim', 'nonce');
        wp_send_json($this->submit_claim(get_current_user_id(), self::id($_POST['athlete_id'] ?? null), 'auto'));
    }

    public function ajax_unclaim_athlete(): void {
        $this->require_post();
        check_ajax_referer('pausatf_claim', 'nonce');
        wp_send_json($this->unclaim(get_current_user_id()));
    }

    public function handle_form(): void {
        $this->require_post();
        $user = get_current_user_id();
        $athlete = self::id($_POST['athlete_id'] ?? null);
        $unlink = ($_POST['action'] ?? '') === 'pausatf_unclaim_athlete';
        check_admin_referer(($unlink ? 'unclaim_' : 'claim_') . $athlete);
        if ($unlink && ($_POST['confirm'] ?? '') !== '1') {
            wp_die(esc_html__('Confirm the profile removal.', 'pausatf-results'), '', ['response' => 400]);
        }
        $result = $unlink
            ? $this->unclaim($user, $athlete)
            : $this->submit_claim($user, $athlete, 'auto');
        if (!$result['success']) {
            wp_die(esc_html($result['error']), '', ['response' => 409, 'back_link' => true]);
        }
        $url = wp_get_referer() ?: $this->profile_url();
        wp_safe_redirect(add_query_arg('pausatf_claim_status', $result['status'] ?? 'unclaimed', $url), 303);
        exit;
    }

    /** Keep old verification URLs read-only until the claimant confirms with a POST. */
    public function verification_prompt(): void {
        if (($_GET['pausatf_verify'] ?? '') === '1') {
            $this->confirm_email();
        }
    }

    private function confirm_email(): void {
        $id = self::id($_GET['claim'] ?? null);
        $token = $_GET['token'] ?? '';
        if (!get_current_user_id() || !is_string($token)
            || ($this->pending($id)[0] ?? null) !== get_current_user_id() || !$this->valid_token($id, $token)) {
            wp_die(esc_html__('Sign in as the claimant and use a valid verification link.', 'pausatf-results'), '', ['response' => 403]);
        }
        nocache_headers();
        $form = sprintf(
            '<form method="post" action="%s"><input type="hidden" name="action" value="pausatf_verify_claim">'
            . '<input type="hidden" name="claim" value="%d"><input type="hidden" name="token" value="%s">'
            . '%s<button type="submit">%s</button></form>',
            esc_url(admin_url('admin-post.php')), $id, esc_attr($token),
            wp_nonce_field('pausatf_claim', 'nonce', false, false),
            esc_html__('Confirm profile claim', 'pausatf-results')
        );
        wp_die($form, esc_html__('Verify profile', 'pausatf-results'), ['response' => 200]);
    }

    public function ajax_verify_claim(): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
            $this->confirm_email();
            return;
        }
        $this->require_post();
        check_admin_referer('pausatf_claim', 'nonce');
        $token = $_POST['token'] ?? '';
        $result = $this->approve(self::id($_POST['claim'] ?? null), 'email', is_string($token) ? $token : '');
        if (!$result['success']) {
            wp_die(esc_html($result['error']), '', ['response' => 403]);
        }
        wp_safe_redirect(add_query_arg('verified', '1', $this->profile_url()), 303);
        exit;
    }

    private function profile_url(): string {
        $page = get_page_by_path('my-results');
        if (is_object($page) && PublicResults::post((int) $page->ID, 'page')) {
            return get_permalink($page->ID) ?: home_url('/');
        }
        $athlete = PublicResults::linked_athlete(get_current_user_id());
        return $athlete ? (get_permalink($athlete) ?: home_url('/')) : home_url('/');
    }

    private function review_url(int $id): string {
        return add_query_arg(['post_type' => 'pausatf_claim', 'review_claim' => $id], admin_url('edit.php'));
    }

    /**
     * @param array<string,string> $actions
     * @param \WP_Post $post
     * @return array<string,string>
     */
    public function review_link(array $actions, object $post): array {
        if ($post->post_type === 'pausatf_claim' && $post->post_status === 'pending' && current_user_can('manage_options')) {
            $actions['review'] = sprintf('<a href="%s">%s</a>', esc_url($this->review_url($post->ID)),
                esc_html__('Review claim', 'pausatf-results'));
        }
        return $actions;
    }

    public function review_form(): void {
        if (($_GET['post_type'] ?? '') !== 'pausatf_claim' || !current_user_can('manage_options')) {
            return;
        }
        if (($_GET['claim_reviewed'] ?? '') === '1') {
            echo '<div class="notice notice-success"><p>' . esc_html__('Claim decision saved.', 'pausatf-results') . '</p></div>';
        }
        $id = self::id($_GET['review_claim'] ?? null);
        $pending = $this->pending($id);
        if (!$pending) {
            return;
        }
        [$user_id, $athlete_id] = $pending;
        $user = get_user_by('id', $user_id);
        ?>
        <div class="notice notice-info">
            <h2><?php esc_html_e('Review athlete claim', 'pausatf-results'); ?></h2>
            <p><?php
                // translators: 1 and 2 identify the WordPress account, 3 and 4 the athlete post.
                echo esc_html(sprintf(__('Account %1$s (#%2$d) requests %3$s (#%4$d). Verify identity before approving.', 'pausatf-results'),
                    $user ? $user->user_login : '—', $user_id, get_the_title($athlete_id), $athlete_id));
            ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="pausatf_review_claim">
                <input type="hidden" name="claim" value="<?php echo $id; ?>">
                <?php wp_nonce_field('pausatf_review_' . $id, 'pausatf_review_nonce'); ?>
                <p><label for="pausatf-claim-decision"><?php esc_html_e('Decision', 'pausatf-results'); ?></label>
                    <select id="pausatf-claim-decision" name="decision" required>
                        <option value=""><?php esc_html_e('Choose a decision', 'pausatf-results'); ?></option>
                        <option value="approve"><?php esc_html_e('Approve claim', 'pausatf-results'); ?></option>
                        <option value="deny"><?php esc_html_e('Deny claim', 'pausatf-results'); ?></option>
                    </select>
                </p>
                <p><label for="pausatf-claim-reason"><?php esc_html_e('Reason if denying (sent to the claimant)', 'pausatf-results'); ?></label>
                    <input type="text" id="pausatf-claim-reason" name="reason" maxlength="500">
                </p>
                <p>
                    <button class="button button-primary" type="submit"><?php esc_html_e('Save decision', 'pausatf-results'); ?></button>
                </p>
            </form>
        </div>
        <?php
    }

    public function review_claim(): void {
        $this->require_post();
        $id = self::id($_POST['claim'] ?? null);
        check_admin_referer('pausatf_review_' . $id, 'pausatf_review_nonce');
        $reason = $_POST['reason'] ?? '';
        $result = match ($_POST['decision'] ?? '') {
            'approve' => $this->approve_claim($id),
            'deny' => $this->deny_claim($id, is_string($reason) ? sanitize_text_field(wp_unslash($reason)) : ''),
            default => $this->failure(),
        };
        if (!$result['success']) {
            wp_die(esc_html($result['error']), '', ['response' => 409, 'back_link' => true]);
        }
        wp_safe_redirect(admin_url('edit.php?post_type=pausatf_claim&claim_reviewed=1'), 303);
        exit;
    }

    private function profile_button(int $athlete_id, bool $unlink = false, string $name = ''): void {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo $unlink ? 'pausatf_unclaim_athlete' : 'pausatf_claim_athlete'; ?>">
            <input type="hidden" name="athlete_id" value="<?php echo $athlete_id; ?>">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce(($unlink ? 'unclaim_' : 'claim_') . $athlete_id)); ?>">
            <?php wp_referer_field(); ?>
            <?php if ($unlink) : ?>
                <label><input type="checkbox" required name="confirm" value="1"> <?php esc_html_e('Disconnect this profile from my account', 'pausatf-results'); ?></label>
            <?php endif; ?>
            <button type="submit" class="pausatf-btn pausatf-claim-btn">
                <?php echo $unlink ? esc_html__('Unclaim this profile', 'pausatf-results') : esc_html__('Claim this profile', 'pausatf-results'); ?>
                <?php if (!$unlink) : ?>
                    <span class="screen-reader-text"><?php echo esc_html($name . ' (#' . $athlete_id . ')'); ?></span>
                <?php endif; ?>
            </button>
        </form>
        <?php
    }

    /** @param array<string,mixed>|string $atts */
    public function render_my_results(array|string $atts = []): string {
        if (!is_user_logged_in()) {
            return '<p>' . esc_html__('Please log in to view your results.', 'pausatf-results') . '</p>';
        }
        $athlete = PublicResults::linked_athlete(get_current_user_id());
        if (!$athlete) {
            return $this->render_claim_form();
        }

        ob_start();
        ?>
        <div class="pausatf-my-results">
            <?php echo Shortcodes::instance()->render_athlete(['id' => $athlete]); ?>
            <?php $this->profile_button($athlete, true); ?>
        </div>
        <?php
        return ob_get_clean() ?: '';
    }

    /** @param array<string,mixed>|string $atts */
    public function render_claim_form(array|string $atts = []): string {
        global $wpdb;
        if (!is_user_logged_in()) {
            return '<p>' . esc_html__('Please log in to claim a profile.', 'pausatf-results') . '</p>';
        }
        $user = get_current_user_id();
        $existing = $this->get_user_athlete($user);
        if (get_user_meta($user, '_pausatf_athlete_id')) {
            if (!$existing || !PublicResults::linked_athlete($user)) {
                return '<p>' . esc_html__('Please contact an administrator to check your existing profile link.', 'pausatf-results') . '</p>';
            }
            return sprintf('<p>%s <a href="%s">%s</a></p>', esc_html__('Your linked profile', 'pausatf-results'),
                esc_url(get_permalink($existing) ?: ''), esc_html(get_the_title($existing)));
        }
        $name = $_GET['claim_search'] ?? '';
        $name = is_string($name) ? trim(wp_unslash($name)) : '';
        $page = self::id($_GET['claim_page'] ?? 1);
        $valid = $page && $page <= intdiv(PHP_INT_MAX, 20) && preg_match('/^.{1,255}$/usD', $name);
        $profiles = [];
        if ($valid) {
            $profiles = $wpdb->get_results($wpdb->prepare(
                "SELECT a.ID, a.post_title FROM {$wpdb->posts} a
                 WHERE a.post_type = 'pausatf_athlete' AND a.post_status = 'publish' AND a.post_password = ''
                 AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = a.ID AND m.meta_key = '_pausatf_claimed_by')
                 AND a.post_title LIKE %s ORDER BY a.post_title, a.ID LIMIT 21 OFFSET %d",
                '%' . $wpdb->esc_like($name) . '%', ($page - 1) * 20
            ));
        }
        $id = wp_unique_id('pausatf-claim-');
        ob_start();
        ?>
        <div class="pausatf-claim-form">
            <?php if (($_GET['pausatf_claim_status'] ?? '') === 'unclaimed') : ?>
                <p role="status"><?php esc_html_e('Profile disconnected.', 'pausatf-results'); ?></p>
            <?php elseif (($_GET['pausatf_claim_status'] ?? '') === 'pending_review') : ?>
                <p role="status"><?php esc_html_e('Your claim is pending review.', 'pausatf-results'); ?></p>
            <?php endif; ?>
            <form method="get">
                <?php PublicResults::route_fields(); ?>
                <label for="<?php echo esc_attr($id); ?>"><?php esc_html_e('Athlete name', 'pausatf-results'); ?></label>
                <input type="search" id="<?php echo esc_attr($id); ?>" name="claim_search" value="<?php echo esc_attr($name); ?>" required>
                <button type="submit" class="pausatf-btn"><?php esc_html_e('Search', 'pausatf-results'); ?></button>
            </form>
            <?php if (isset($_GET['claim_search']) && !$valid) : ?>
                <p role="alert"><?php esc_html_e('Check the athlete name and page number.', 'pausatf-results'); ?></p>
            <?php elseif ($valid && !$profiles) : ?>
                <p><?php esc_html_e('No matching athlete profiles.', 'pausatf-results'); ?></p>
            <?php elseif ($profiles) : ?>
                <ul class="pausatf-claim-list">
                    <?php foreach (array_slice($profiles, 0, 20) as $profile) : ?>
                        <li>
                            <a href="<?php echo esc_url(get_permalink($profile->ID) ?: ''); ?>"><?php
                                echo esc_html($profile->post_title . ' (#' . $profile->ID . ')');
                            ?></a>
                            <?php $this->profile_button((int) $profile->ID, false, $profile->post_title); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($valid && ($page > 1 || count($profiles) > 20)) : ?>
                <form method="get">
                    <?php PublicResults::route_fields(); ?>
                    <input type="hidden" name="claim_search" value="<?php echo esc_attr($name); ?>">
                    <?php if ($page > 1) : ?>
                        <button name="claim_page" value="<?php echo $page - 1; ?>"><?php esc_html_e('Previous page', 'pausatf-results'); ?></button>
                    <?php endif; ?>
                    <?php if (count($profiles) > 20) : ?>
                        <button name="claim_page" value="<?php echo $page + 1; ?>"><?php esc_html_e('Next page', 'pausatf-results'); ?></button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean() ?: '';
    }
}

// The feature manager loads the class during init.
AthleteClaim::instance();
