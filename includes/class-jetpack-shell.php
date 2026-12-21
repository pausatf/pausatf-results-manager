<?php
/**
 * Unified Jetpack-modeled admin masthead, tab navigation, and body-class helper.
 *
 * @package PAUSATF\Results
 */

declare(strict_types=1);

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shared Jetpack UI shell for all PAUSATF Results Manager admin screens.
 */
final class JetpackShell
{
    /**
     * Every admin page slug owned by PAUSATF Results Manager.
     *
     * @var list<string>
     */
    public const SHELL_SLUGS = [
        'pausatf-results',
        'pausatf-results-import',
        'pausatf-results-settings',
        'pausatf-results-corrections',
        'pausatf-results-semantic',
        'pausatf-archive-review',
        'pausatf-rd-portal',
        'pausatf-webhooks',
    ];

    /**
     * Whether a WordPress admin screen hook suffix belongs to PAUSATF Results Manager.
     */
    public static function is_shell_hook(string $hook_suffix): bool
    {
        if ($hook_suffix === 'toplevel_page_pausatf-results' || $hook_suffix === 'toplevel_page_pausatf-rd-portal') {
            return true;
        }

        foreach (self::SHELL_SLUGS as $slug) {
            if (str_ends_with($hook_suffix, '_page_' . $slug)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Append the full-bleed Jetpack body class on Results Manager admin screens.
     */
    public static function filter_body_class(string $classes): string
    {
        $screen = \function_exists('get_current_screen') ? \get_current_screen() : null;
        if ($screen instanceof \WP_Screen && self::is_shell_hook($screen->id)) {
            $classes .= ' pausatf-jp-results-body';
        }

        return $classes;
    }

    /**
     * Open the Jetpack admin shell with brand masthead, status chips, and horizontal tabs.
     */
    public static function open_page(
        string $active_slug,
        string $page_title,
        string $subtitle = '',
        string $extra_wrap_class = ''
    ): void {
        $wrap_classes = 'wrap pausatf-jp-shell';
        if (trim($extra_wrap_class) !== '') {
            $wrap_classes .= ' ' . trim($extra_wrap_class);
        }

        $sub_text = $subtitle !== ''
            ? $subtitle
            : __('Pacific Association Competition Results & Athlete Tracking', 'pausatf-results');

        $is_admin = self::user_can('manage_options');
        $enabled_cnt = 0;
        $total_cnt = 0;
        if ($is_admin && \class_exists(FeatureManager::class)) {
            $states = FeatureManager::get_all_states();
            $total_cnt = count($states);
            foreach ($states as $on) {
                if ($on) {
                    ++$enabled_cnt;
                }
            }
        }

        $site_url = (\function_exists('menu_page_url') && self::user_can('edit_posts'))
            ? (string) \menu_page_url('pausatf-site', false)
            : '';
        $hub_url = (\function_exists('menu_page_url') && $is_admin)
            ? (string) \menu_page_url('pausatf-hub', false)
            : '';
        $tabs = self::navigation_tabs($active_slug, $page_title);
        ?>
        <div class="<?php echo esc_attr($wrap_classes); ?>">
            <div class="pausatf-jp-masthead">
                <div class="pausatf-jp-masthead__inner">
                    <div class="pausatf-jp-brand">
                        <span class="pausatf-jp-crest" aria-hidden="true">PA</span>
                        <div>
                            <div class="pausatf-jp-heading-row">
                                <h1><?php echo esc_html($page_title); ?></h1>
                                <span class="pausatf-jp-tag"><?php echo esc_html(__('PAUSATF Results', 'pausatf-results')); ?></span>
                            </div>
                            <span class="pausatf-jp-sub"><?php echo esc_html($sub_text); ?></span>
                        </div>
                    </div>

                    <div class="pausatf-jp-chips">
                        <?php if ($is_admin && $total_cnt > 0) : ?>
                            <span class="pausatf-jp-chip">
                                <span class="pausatf-jp-dot" aria-hidden="true"></span>
                                <?php /* translators: 1: enabled feature count, 2: total feature count. */ ?>
                                <span><?php echo esc_html(sprintf(__('%1$d/%2$d features active', 'pausatf-results'), $enabled_cnt, $total_cnt)); ?></span>
                            </span>
                        <?php elseif (self::user_can('pausatf_race_director')) : ?>
                            <span class="pausatf-jp-chip">
                                <span class="pausatf-jp-dot" aria-hidden="true"></span>
                                <span><?php echo esc_html(__('Race Director', 'pausatf-results')); ?></span>
                            </span>
                        <?php endif; ?>
                        <?php if ($site_url !== '') : ?>
                            <a class="pausatf-jp-chip" href="<?php echo self::safe_url($site_url); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped via esc_url wrapper. ?>">
                                <?php echo esc_html(__('Editor Start', 'pausatf-results')); ?> &rarr;
                            </a>
                        <?php endif; ?>
                        <?php if ($hub_url !== '') : ?>
                            <a class="pausatf-jp-chip" href="<?php echo self::safe_url($hub_url); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped via esc_url wrapper. ?>">
                                <?php echo esc_html(__('Business Hub', 'pausatf-results')); ?> &rarr;
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($tabs !== []) : ?>
                    <div class="pausatf-jp-tabs" role="navigation" aria-label="<?php echo esc_attr(__('PAUSATF Results workspace', 'pausatf-results')); ?>">
                        <?php foreach ($tabs as $tab) : ?>
                            <?php $current = $tab['slug'] === $active_slug; ?>
                            <a
                                class="pausatf-jp-tab<?php echo $current ? ' is-active' : ''; ?>"
                                href="<?php echo self::safe_url($tab['url']); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped via esc_url wrapper. ?>"
                                <?php echo $current ? 'aria-current="page"' : ''; ?>
                            >
                                <span><?php echo esc_html($tab['label']); ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="pausatf-jp-body">
                <hr class="wp-header-end">
        <?php
    }

    /**
     * Close the Jetpack admin shell opened by open_page().
     */
    public static function close_page(): void
    {
        echo '</div></div>';
    }

    /**
     * Capability-scoped navigation tabs for the Jetpack masthead.
     *
     * @return list<array{slug:string,label:string,url:string}>
     */
    private static function navigation_tabs(string $active_slug, string $page_title): array
    {
        $tabs = [];
        $has_feature = static fn(string $id): bool => \class_exists(FeatureManager::class) && FeatureManager::is_enabled($id);

        if (self::user_can('manage_options')) {
            $tabs[] = [
                'slug' => 'pausatf-results',
                'label' => __('Overview', 'pausatf-results'),
                'url' => self::admin_link('admin.php?page=pausatf-results'),
            ];
            $tabs[] = [
                'slug' => 'pausatf-results-import',
                'label' => __('Import', 'pausatf-results'),
                'url' => self::admin_link('admin.php?page=pausatf-results-import'),
            ];
            $tabs[] = [
                'slug' => 'pausatf-results-corrections',
                'label' => __('Corrections', 'pausatf-results'),
                'url' => self::admin_link('admin.php?page=pausatf-results-corrections'),
            ];
            $tabs[] = [
                'slug' => 'pausatf-results-settings',
                'label' => __('Settings', 'pausatf-results'),
                'url' => self::admin_link('admin.php?page=pausatf-results-settings'),
            ];

            if ($has_feature('rdf_support') || $active_slug === 'pausatf-results-semantic') {
                $tabs[] = [
                    'slug' => 'pausatf-results-semantic',
                    'label' => __('RDF/SPARQL', 'pausatf-results'),
                    'url' => self::admin_link('admin.php?page=pausatf-results-semantic'),
                ];
            }
            if (($has_feature('race_director_portal') && self::user_can('pausatf_race_director')) || $active_slug === 'pausatf-rd-portal') {
                $tabs[] = [
                    'slug' => 'pausatf-rd-portal',
                    'label' => __('RD Portal', 'pausatf-results'),
                    'url' => self::admin_link('admin.php?page=pausatf-rd-portal'),
                ];
            }
            if ($has_feature('webhooks') || $active_slug === 'pausatf-webhooks') {
                $tabs[] = [
                    'slug' => 'pausatf-webhooks',
                    'label' => __('Webhooks', 'pausatf-results'),
                    'url' => self::admin_link('admin.php?page=pausatf-webhooks'),
                ];
            }
            $archive_owned_by_site = \class_exists(Archive\ArchiveOwnership::class) && Archive\ArchiveOwnership::site_provides();
            if (!$archive_owned_by_site || $active_slug === 'pausatf-archive-review') {
                $tabs[] = [
                    'slug' => 'pausatf-archive-review',
                    'label' => __('Archive Review', 'pausatf-results'),
                    'url' => self::admin_link('admin.php?page=pausatf-archive-review'),
                ];
            }
        } elseif (self::user_can('pausatf_race_director')) {
            $tabs[] = [
                'slug' => 'pausatf-rd-portal',
                'label' => __('Race Director Portal', 'pausatf-results'),
                'url' => self::admin_link('admin.php?page=pausatf-rd-portal'),
            ];
        }

        $found = false;
        foreach ($tabs as $tab) {
            if ($tab['slug'] === $active_slug) {
                $found = true;
                break;
            }
        }
        if (!$found && $active_slug !== '' && $page_title !== '') {
            $tabs[] = [
                'slug' => $active_slug,
                'label' => $page_title,
                'url' => self::admin_link('admin.php?page=' . $active_slug),
            ];
        }

        return $tabs;
    }

    /**
     * Resolve current_user_can across global WordPress and isolated test namespaces.
     */
    private static function user_can(string $capability): bool
    {
        foreach (['\\current_user_can', __NAMESPACE__ . '\\current_user_can', __NAMESPACE__ . '\\Admin\\current_user_can'] as $fn) {
            if (\is_callable($fn)) {
                return (bool) $fn($capability);
            }
        }

        return false;
    }

    /**
     * Resolve admin_url across global WordPress and isolated test namespaces.
     */
    private static function admin_link(string $path): string
    {
        foreach (['\\admin_url', __NAMESPACE__ . '\\admin_url', __NAMESPACE__ . '\\Admin\\admin_url'] as $fn) {
            if (\is_callable($fn)) {
                return (string) $fn($path);
            }
        }

        return '/wp-admin/' . ltrim($path, '/');
    }

    /**
     * Resolve esc_url across global WordPress and isolated test namespaces.
     */
    private static function safe_url(string $url): string
    {
        foreach (['\\esc_url', __NAMESPACE__ . '\\esc_url', __NAMESPACE__ . '\\Admin\\esc_url'] as $fn) {
            if (\is_callable($fn)) {
                return (string) $fn($url);
            }
        }

        if (!preg_match('~^(?:https?://|/)~i', $url)) {
            return '';
        }

        return esc_attr($url);
    }
}
