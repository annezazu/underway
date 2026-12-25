<?php
declare(strict_types=1);

namespace FutureDrafts\Dashboard;

use FutureDrafts\Rest\Controller;
use WP_REST_Request;

final class Widget
{
    private const WIDGET_ID = 'future_drafts_widget';
    private const HANDLE    = 'future-drafts-widget';

    public function __construct(private readonly string $pluginFile)
    {
    }

    public function register(): void
    {
        add_action('wp_dashboard_setup', [$this, 'addWidget']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    public function addWidget(): void
    {
        if (!current_user_can('edit_posts')) {
            return;
        }
        wp_add_dashboard_widget(
            self::WIDGET_ID,
            __('Future Drafts', 'future-drafts'),
            [$this, 'renderRoot']
        );
    }

    public function renderRoot(): void
    {
        echo '<div id="future-drafts-root"></div>';
    }

    public function enqueueAssets(string $hook): void
    {
        if ($hook !== 'index.php') {
            return;
        }

        $build = plugin_dir_path($this->pluginFile) . 'build/widget.asset.php';
        $asset = file_exists($build)
            ? require $build
            : ['dependencies' => ['wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n'], 'version' => '0.2.5'];

        wp_enqueue_script(
            self::HANDLE,
            plugins_url('build/widget.js', $this->pluginFile),
            $asset['dependencies'],
            $asset['version'],
            true
        );

        wp_enqueue_style(
            self::HANDLE,
            plugins_url('build/widget.css', $this->pluginFile),
            ['wp-components'],
            $asset['version']
        );

        wp_localize_script(self::HANDLE, 'futureDrafts', [
            'restNamespace' => Controller::NAMESPACE,
            'today'         => wp_date('Y-m-d'),
            'subtitle'      => __("Create a draft for your future self. We'll bring it back when you're ready.", 'future-drafts'),
        ]);

        wp_set_script_translations(self::HANDLE, 'future-drafts');

        $this->preloadEntries();
    }

    /**
     * Embed the widget's first GET /entries response in the page so the app
     * renders without a second request (and a second WordPress bootstrap).
     * The path must match api.js listEntries() exactly. apiFetch's preloading
     * middleware serves a GET once, so later re-fetches still hit the server.
     *
     * The list callback is called directly rather than through
     * rest_preload_api_request(), which would boot the REST server (firing
     * rest_api_init and registering every route) on each dashboard load just
     * for this one response. The trade-off: rest_pre_dispatch,
     * rest_post_dispatch and rest_request_*_callbacks filters do not run for
     * this first render; the widget's later requests still go through them.
     */
    private function preloadEntries(): void
    {
        $controller = new Controller();
        if (!$controller->canEditPosts()) {
            return;
        }

        $path     = '/' . Controller::NAMESPACE . '/entries';
        $response = rest_ensure_response($controller->list(new WP_REST_Request('GET', $path)));

        if ($response->is_error() || $response->get_status() !== 200) {
            return;
        }

        $preloaded = [
            $path => [
                'body'    => $response->get_data(),
                'headers' => (object) $response->get_headers(),
            ],
        ];

        wp_add_inline_script(
            'wp-api-fetch',
            sprintf('wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( %s ) );', wp_json_encode($preloaded)),
            'after'
        );
    }
}
