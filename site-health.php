<?php

namespace TechAtelier\WordPress\InfraCheck;

if (!defined('ABSPATH')) {
    exit;
}

\add_filter('site_status_tests', __NAMESPACE__ . '\\register_site_health_tests');

function register_site_health_tests(array $tests): array
{
    $tests['direct']['techatelier_infracheck_debug_log'] = [
        'label' => __('Journal de débogage WordPress', 'techatelier-infracheck'),
        'test' => __NAMESPACE__ . '\\site_health_debug_log',
    ];
    $tests['direct']['techatelier_infracheck_indexing'] = [
        'label' => __('Visibilité dans les moteurs de recherche', 'techatelier-infracheck'),
        'test' => __NAMESPACE__ . '\\site_health_indexing',
    ];
    if (site_health_update_sources() !== []) {
        $tests['direct']['techatelier_infracheck_updates'] = [
            'label' => __('Mises à jour WordPress', 'techatelier-infracheck'),
            'test' => __NAMESPACE__ . '\\site_health_updates',
        ];
    }
    return $tests;
}

function site_health_update_sources(): array
{
    return array_filter([
        'core' => 'update_core',
        'plugins' => 'update_plugins',
        'themes' => 'update_themes',
    ], 'current_user_can');
}

function site_health_updates(): array
{
    $sources = site_health_update_sources();
    $test = 'techatelier_infracheck_updates';
    $counts = \wp_get_update_data()['counts'];
    $pending = (int) $counts['wordpress'] + (int) $counts['plugins'] + (int) $counts['themes'];
    $action = site_health_link(\network_admin_url('update-core.php'), __('Ouvrir les mises à jour', 'techatelier-infracheck'));
    if ($pending > 0) {
        return site_health_result(
            $test,
            /* translators: %s: Number of pending WordPress, plugin, and theme updates. */
            sprintf(_n('%s mise à jour en attente', '%s mises à jour en attente', $pending, 'techatelier-infracheck'), \number_format_i18n($pending)),
            'recommended',
            __('Consultez les mises à jour signalées dans le dernier relevé WordPress.', 'techatelier-infracheck'),
            $action
        );
    }

    foreach (array_keys($sources) as $source) {
        $cache = \get_site_transient('update_' . $source);
        $updates = $source === 'core' ? ($cache->updates ?? null) : ($cache->response ?? null);
        if (empty($cache->last_checked) || !is_array($updates)) {
            return site_health_result(
                $test,
                __('Relevé des mises à jour incomplet', 'techatelier-infracheck'),
                'recommended',
                __('Ouvrez l’écran des mises à jour pour vérifier la disponibilité de nouvelles versions.', 'techatelier-infracheck'),
                $action
            );
        }
    }

    return site_health_result(
        $test,
        __('Aucune mise à jour signalée', 'techatelier-infracheck'),
        'good',
        __('Le dernier relevé WordPress ne signale aucune mise à jour dans les catégories que vous pouvez gérer.', 'techatelier-infracheck')
    );
}

function site_health_debug_log(): array
{
    $enabled = defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_LOG')
        && (is_string(WP_DEBUG_LOG) || WP_DEBUG_LOG === true || WP_DEBUG_LOG === 1);

    return site_health_result(
        'techatelier_infracheck_debug_log',
        $enabled
            ? __('Journal de débogage activé', 'techatelier-infracheck')
            : __('Journal de débogage désactivé', 'techatelier-infracheck'),
        $enabled ? 'recommended' : 'good',
        $enabled
            ? __('Sur un site public, gardez le journal actif uniquement le temps du diagnostic. Vérifiez ce réglage dans wp-config.php ou auprès de votre hébergeur.', 'techatelier-infracheck')
            : __('Le journal de débogage de WordPress est désactivé dans la configuration actuelle.', 'techatelier-infracheck'),
        $enabled ? site_health_link('https://developer.wordpress.org/advanced-administration/debug/debug-wordpress/', __('Consulter la documentation WordPress', 'techatelier-infracheck')) : ''
    );
}

function site_health_indexing(): array
{
    $discouraged = (string) \get_option('blog_public') === '0';

    return site_health_result(
        'techatelier_infracheck_indexing',
        $discouraged
            ? __('WordPress décourage l’indexation', 'techatelier-infracheck')
            : __('WordPress autorise l’indexation dans ses réglages', 'techatelier-infracheck'),
        $discouraged ? 'recommended' : 'good',
        $discouraged
            ? __('Ce réglage peut être volontaire sur un site de test. Si le site doit apparaître dans les moteurs de recherche, vérifiez sa visibilité dans Réglages → Lecture.', 'techatelier-infracheck')
            : __('Ce contrôle porte sur le réglage WordPress. Le rapport InfraCheck vérifie les signaux d’indexation visibles sur le domaine.', 'techatelier-infracheck'),
        $discouraged && \current_user_can('manage_options')
            ? site_health_link(\admin_url('options-reading.php'), __('Ouvrir les réglages de lecture', 'techatelier-infracheck'))
            : ''
    );
}

function site_health_link(string $url, string $label): string
{
    return '<p><a href="' . \esc_url($url) . '">' . \esc_html($label) . '</a></p>';
}

function site_health_result(string $test, string $label, string $status, string $description, string $actions = ''): array
{
    return [
        'test' => $test,
        'label' => $label,
        'status' => $status,
        'badge' => ['label' => 'InfraCheck', 'color' => 'blue'],
        'description' => '<p>' . \esc_html($description) . '</p>',
        'actions' => $actions,
    ];
}
