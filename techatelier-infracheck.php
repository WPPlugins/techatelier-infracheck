<?php
/**
 * Plugin Name: TechAtelier InfraCheck
 * Description: Analyse le domaine de votre site et affiche les résultats InfraCheck dans WordPress.
 * Version: 0.26.3
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: TechAtelier
 * Author URI: https://techatelier.fr/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: techatelier-infracheck
 */

namespace TechAtelier\WordPress\InfraCheck;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/site-health.php';
require_once __DIR__ . '/local-demo.php';

\add_action('admin_menu', __NAMESPACE__ . '\\register_page');
\add_action('wp_dashboard_setup', __NAMESPACE__ . '\\register_dashboard_widget');
\add_action('admin_post_techatelier_infracheck', __NAMESPACE__ . '\\handle_request');

function register_page(): void
{
    \add_management_page(
        'TechAtelier InfraCheck',
        'TechAtelier InfraCheck',
        'manage_options',
        'techatelier-infracheck',
        __NAMESPACE__ . '\\render_page'
    );
}

function register_dashboard_widget(): void
{
    if (\current_user_can('manage_options')) {
        \wp_add_dashboard_widget(
            'techatelier_infracheck_summary',
            'TechAtelier InfraCheck',
            __NAMESPACE__ . '\\render_dashboard_widget'
        );
    }
}

function latest_result(array $scan): ?array
{
    $result = ($scan['status'] ?? '') === 'completed' ? ($scan['result'] ?? null) : ($scan['previous_report'] ?? null);
    return is_array($result) ? $result : null;
}

function render_dashboard_widget(): void
{
    if (!\current_user_can('manage_options')) {
        return;
    }

    $domain = site_domain();
    $key = (string) \get_option(KEY_OPTION, '');
    $scan = $domain !== '' && $key !== '' ? current_scan($domain, $key) : [];
    $result = latest_result($scan);
    $url = \admin_url('tools.php?page=techatelier-infracheck');
    ?>
    <?php if ($domain !== '') : ?>
        <p>Domaine <strong><?php echo \esc_html($domain); ?></strong></p>
    <?php endif; ?>
    <?php if ($result !== null) :
        $date = is_string($result['analyzed_at'] ?? null) ? strtotime($result['analyzed_at']) : false; ?>
        <?php if ($date !== false) : ?>
            <p>Dernière analyse terminée le <?php echo \esc_html(\wp_date(\get_option('date_format') . ' \à ' . \get_option('time_format'), $date)); ?></p>
        <?php endif; ?>
        <ul>
            <?php if (is_int($result['score'] ?? null)) : ?>
                <li>Score technique <strong><?php echo \esc_html((string) $result['score']); ?>/100</strong></li>
            <?php endif; ?>
            <?php if (is_int($result['seo']['score'] ?? null)) : ?>
                <li>Score SEO <strong><?php echo \esc_html((string) $result['seo']['score']); ?>/100</strong></li>
            <?php endif; ?>
        </ul>
    <?php elseif ($key !== '' && $domain !== '') : ?>
        <p>Aucun rapport terminé pour ce domaine.</p>
    <?php else : ?>
        <p>Configurez InfraCheck pour lancer votre première analyse.</p>
    <?php endif; ?>
    <?php if (in_array($scan['status'] ?? '', ['queued', 'processing'], true)) : ?>
        <p>Analyse en attente ou en cours.</p>
    <?php elseif (($scan['status'] ?? '') === 'failed') : ?>
        <p>La dernière analyse a échoué.</p>
    <?php endif; ?>
    <p><a class="button" href="<?php echo \esc_url($url); ?>"><?php echo $result !== null ? 'Ouvrir le rapport' : 'Ouvrir InfraCheck'; ?></a></p>
    <?php
}

function site_domain(): string
{
    $domain = \wp_parse_url(\home_url('/'), PHP_URL_HOST);
    if (!is_string($domain)) {
        return '';
    }

    $domain = strtolower(rtrim($domain, '.'));
    if (function_exists('idn_to_ascii')) {
        $domain = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain;
    }

    if (strlen($domain) > 253 || strpos($domain, '.') === false
        || filter_var($domain, FILTER_VALIDATE_IP)
        || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || preg_match('/\.(?:localhost|local|internal|test|invalid|example)$/D', $domain)
    ) {
        return '';
    }

    return $domain;
}

\add_action('admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_admin_script');

function enqueue_admin_script(string $hook): void
{
    if ($hook === 'tools_page_techatelier-infracheck') {
        \wp_enqueue_script('techatelier-infracheck-connection', \plugins_url('connection.js', __FILE__), [], '0.24.2', true);
        \wp_enqueue_script('techatelier-infracheck-refresh', \plugins_url('refresh.js', __FILE__), [], '0.18.0', true);
        \wp_enqueue_script('techatelier-infracheck-score-chart', \plugins_url('score-chart.js', __FILE__), [], '0.10.1', true);
        \wp_enqueue_style('techatelier-infracheck-print', \plugins_url('print.css', __FILE__), [], '0.26.3');
    }
}

const AUTO_REFRESH_LIMIT = 10;
const HISTORY_LIMIT = 10;
const KEY_OPTION = 'techatelier_infracheck_api_key';
const SCAN_OPTION = 'techatelier_infracheck_scan';
const CONNECTION_PENDING = 'ta_infracheck_pending_connection';
const CONNECTION_URL = 'https://infra.techatelier.fr/developer/api/wordpress';
const CONNECTION_API = 'https://infra.techatelier.fr/api/v1/wordpress/connection';
const API_URL = 'https://infra.techatelier.fr/api/v1/scans';

function require_admin(): void
{
    if (!\current_user_can('manage_options')) {
        \wp_die(\esc_html__('Accès réservé aux administrateurs du site.', 'techatelier-infracheck'), '', ['response' => 403]);
    }
}

function handle_request(): void
{
    require_admin();
    \check_admin_referer('techatelier_infracheck');
    $operation = is_string($_POST['operation'] ?? null) ? \sanitize_key(\wp_unslash($_POST['operation'])) : '';
    if ($operation === 'complete_connection') {
        // The connection handler matches the hash against the stored request.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the original hash without rewriting it.
        $hash = is_string($_POST['connection_hash'] ?? null) ? \wp_unslash($_POST['connection_hash']) : '';
        $notice = connect_wordpress('finish_connection', $hash);
        \wp_send_json(['connected' => $notice === 'connected', 'notice' => plugin_notices()[$notice] ?? 'La connexion n’a pas abouti.']);
    }
    $notice = 'invalid';
    $configuration = in_array($operation, ['save_key', 'remove_key', 'start_connection', 'finish_connection', 'cancel_connection'], true);

    if ($operation === 'export_report') {
        download_report();
    } elseif ($operation === 'export_history') {
        download_score_history();
    } elseif ($operation === 'export_comparison') {
        download_finding_comparison();
    }

    if ($operation === 'start_connection' || $operation === 'finish_connection') {
        $notice = connect_wordpress($operation);
    } elseif ($operation === 'cancel_connection') {
        \delete_transient(CONNECTION_PENDING);
        $notice = 'connection_cancelled';
    } elseif ($operation === 'save_key') {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The exact credential format is checked below.
        $key = is_string($_POST['api_key'] ?? null) ? trim(\wp_unslash($_POST['api_key'])) : '';
        if (preg_match('/^ta_live_[A-Za-z0-9_-]{43}$/D', $key)) {
            if ($key !== \get_option(KEY_OPTION)) {
                \update_option(KEY_OPTION, $key, false);
                \delete_option(SCAN_OPTION);
            }
            \delete_transient(CONNECTION_PENDING);
            $notice = 'saved';
        } else {
            $notice = 'key_format';
        }
    } elseif ($operation === 'remove_key') {
        \delete_transient(CONNECTION_PENDING);
        \delete_option(KEY_OPTION);
        \delete_option(SCAN_OPTION);
        $notice = 'removed';
    } elseif (in_array($operation, ['launch', 'refresh'], true)) {
        $notice = request_scan($operation);
    }

    $attempt = $operation === 'refresh' && $notice === '' && is_string($_POST['ta_attempt'] ?? null)
        ? min(AUTO_REFRESH_LIMIT, (int) \sanitize_text_field(\wp_unslash($_POST['ta_attempt'])))
        : 0;
    \wp_safe_redirect(\add_query_arg([
        'page' => 'techatelier-infracheck',
        'tab' => $configuration ? 'configuration' : false,
        'ta_notice' => $notice,
        'ta_attempt' => max(0, $attempt),
    ], \admin_url('tools.php')), 303);
    exit;
}

function pending_connection(string $domain): ?array
{
    $pending = \get_transient(CONNECTION_PENDING);
    if (!is_array($pending) || ($pending['domain'] ?? null) !== $domain
        || !is_int($pending['until'] ?? null) || $pending['until'] <= time()
        || !is_string($pending['token'] ?? null) || !preg_match('/^ta_live_[A-Za-z0-9_-]{43}$/D', $pending['token'])) {
        return null;
    }
    return $pending;
}

function connect_wordpress(string $operation, ?string $connection_hash = null): string
{
    $domain = site_domain();
    if ($domain === '') {
        return 'configuration';
    }
    $configured_key = (string) \get_option(KEY_OPTION, '');
    if ($configured_key !== '') {
        return $operation === 'finish_connection' && $connection_hash !== null
            && hash_equals(hash('sha256', $configured_key), $connection_hash) ? 'connected' : 'configuration';
    }

    $pending = pending_connection($domain);
    if ($operation === 'start_connection') {
        if ($pending === null) {
            $token = 'ta_live_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $pending = ['domain' => $domain, 'token' => $token, 'until' => time() + 600];
            if (!\set_transient(CONNECTION_PENDING, $pending, 600)) {
                return 'unavailable';
            }
        }
        return 'connection_started';
    }

    if ($pending === null || ($connection_hash !== null && !hash_equals(hash('sha256', $pending['token']), $connection_hash))) {
        return 'connection_expired';
    }
    $response = \wp_remote_post(CONNECTION_API, [
        'timeout' => 12,
        'redirection' => 0,
        'limit_response_size' => 4096,
        'headers' => ['Authorization' => 'Bearer ' . $pending['token'], 'Accept' => 'application/json'],
        'body' => ['domain' => $domain],
    ]);
    if (\is_wp_error($response)) {
        return 'unavailable';
    }
    $status = (int) \wp_remote_retrieve_response_code($response);
    if ($status !== 200) {
        return [404 => 'connection_pending', 409 => 'connection_limit', 403 => 'connection_refused'][$status] ?? 'unavailable';
    }
    $result = json_decode(\wp_remote_retrieve_body($response), true);
    if (!is_array($result) || ($result['connected'] ?? false) !== true) {
        return 'unavailable';
    }
    if (pending_connection($domain) !== $pending) {
        return (string) \get_option(KEY_OPTION, '') === $pending['token'] ? 'connected' : 'connection_expired';
    }
    if (!\add_option(KEY_OPTION, $pending['token'], '', false)) {
        return (string) \get_option(KEY_OPTION, '') === $pending['token'] ? 'connected' : 'configuration';
    }
    \delete_option(SCAN_OPTION);
    \delete_transient(CONNECTION_PENDING);
    return 'connected';
}

function current_scan(string $domain, string $key): array
{
    $scan = \get_option(SCAN_OPTION);
    if (!is_array($scan) || ($scan['domain'] ?? '') !== $domain
        || ($scan['key_hash'] ?? '') !== hash('sha256', $key)
        || !is_string($scan['id'] ?? null)
        || !preg_match('/^scan_[a-f0-9]{32}$/D', $scan['id'])) {
        return [];
    }
    return $scan;
}

function score_history_entry(array $report): array
{
    $date = is_string($report['analyzed_at'] ?? null) ? strtotime($report['analyzed_at']) : false;
    $score = $report['score'] ?? null;
    $seo_score = $report['seo']['score'] ?? null;
    return [
        'date' => $date,
        'score' => is_int($score) ? $score : null,
        'seo_score' => is_int($seo_score) ? $seo_score : null,
    ];
}

function score_history(array $scan): array
{
    $history = $scan['score_history'] ?? [];
    if (!isset($scan['score_history']) && is_array($scan['previous_report'] ?? null)) {
        $history[] = score_history_entry($scan['previous_report']);
    }
    if (($scan['status'] ?? '') === 'completed' && is_array($scan['result'] ?? null)) {
        array_unshift($history, score_history_entry($scan['result']));
    }
    return array_slice($history, 0, HISTORY_LIMIT);
}

function render_score_history(array $history, bool $demo = false): void
{
    if ($history === []) {
        return;
    }
    $date_format = \get_option('date_format') . ' \à ' . \get_option('time_format');
    ?>
    <h2>Historique des analyses</h2>
    <?php
    $scores = array_map(static function (array $entry): array {
        return [$entry['score'], $entry['seo_score']];
    }, array_reverse($history));
    ?>
    <div data-ta-score-chart="<?php echo \esc_attr(\wp_json_encode($scores)); ?>" hidden aria-hidden="true">
        <canvas style="display:block;width:100%;max-width:720px;height:210px"></canvas>
        <p>Score technique · point plein, trait continu &nbsp; | &nbsp; Score SEO · cercle, pointillés</p>
    </div>
    <?php if (!$demo) : ?>
    <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
        <?php action_fields('export_history'); ?>
        <?php \submit_button('Télécharger l’historique CSV', 'secondary'); ?>
    </form>
    <?php endif; ?>
    <table class="widefat striped">
        <thead><tr><th scope="col">Date de l’analyse</th><th scope="col">Score technique</th><th scope="col">Score SEO</th></tr></thead>
        <tbody>
        <?php foreach ($history as $entry) : ?>
            <tr>
                <th scope="row"><?php echo \esc_html($entry['date'] === false ? 'Date indisponible' : \wp_date($date_format, $entry['date'])); ?></th>
                <td><?php echo \esc_html($entry['score'] === null ? '—' : $entry['score'] . '/100'); ?></td>
                <td><?php echo \esc_html($entry['seo_score'] === null ? '—' : $entry['seo_score'] . '/100'); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

function request_scan(string $operation): string
{
    $domain = site_domain();
    $key = (string) \get_option(KEY_OPTION, '');
    if ($key === '' || $domain === '') {
        return 'configuration';
    }

    $previous = current_scan($domain, $key);
    $launch = $operation === 'launch';
    $id = $previous['id'] ?? '';
    if (($launch && in_array($previous['status'] ?? '', ['queued', 'processing'], true))
        || (!$launch && $id === '')) {
        return 'invalid';
    }

    $args = [
        'timeout' => 12,
        'redirection' => 0,
        'limit_response_size' => 1024 * 1024,
        'headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'],
    ];
    if ($launch) {
        $args['headers']['Content-Type'] = 'application/json';
        // Concurrent submissions and retries for the same preceding scan share one key.
        $args['headers']['Idempotency-Key'] = hash_hmac('sha256', $domain . '|' . $id, \wp_salt('nonce'));
        $args['body'] = \wp_json_encode(['domain' => $domain]);
        $response = \wp_remote_post(API_URL, $args);
    } else {
        $response = \wp_remote_get(API_URL . '/' . rawurlencode($id), $args);
    }

    if (\is_wp_error($response)) {
        return 'unavailable';
    }
    $status = (int) \wp_remote_retrieve_response_code($response);
    if ($status !== ($launch ? 202 : 200)) {
        return [401 => 'unauthorized', 403 => 'unauthorized', 404 => 'missing', 422 => 'domain', 429 => 'quota'][$status] ?? 'unavailable';
    }

    $body = json_decode(\wp_remote_retrieve_body($response), true);
    $data = $body['data'] ?? null;
    if (!is_array($data) || ($data['domain'] ?? null) !== $domain
        || !is_string($data['id'] ?? null) || !preg_match('/^scan_[a-f0-9]{32}$/D', $data['id'])
        || (!$launch && $data['id'] !== $id)
        || !in_array($data['status'] ?? null, ['queued', 'processing', 'completed', 'failed'], true)
        || (!$launch && $data['status'] === 'completed' && !is_array($data['result'] ?? null))) {
        return 'unavailable';
    }

    // A replay can return an already finished job without its report.
    if ($launch && in_array($data['status'], ['completed', 'failed'], true)) {
        $data['status'] = 'processing';
    }
    // Keep the last completed report while the next scan is running or if it fails.
    $data['previous_report'] = ($previous['status'] ?? '') === 'completed'
        && is_array($previous['result'] ?? null)
        && ($previous['id'] ?? null) !== $data['id']
        ? $previous['result']
        : ($previous['previous_report'] ?? null);
    unset($data['score_history']);
    if (($previous['id'] ?? null) !== $data['id']) {
        $data['score_history'] = score_history($previous);
    } elseif (isset($previous['score_history'])) {
        $data['score_history'] = $previous['score_history'];
    }
    $data['key_hash'] = hash('sha256', $key);
    if ($key === \get_option(KEY_OPTION) && $previous === current_scan($domain, $key)) {
        \update_option(SCAN_OPTION, $data, false);
    }
    return '';
}

function action_fields(string $operation): void
{
    \wp_nonce_field('techatelier_infracheck');
    echo '<input type="hidden" name="action" value="techatelier_infracheck">';
    echo '<input type="hidden" name="operation" value="' . \esc_attr($operation) . '">';
}

function plugin_notices(): array
{
    return [
        'connection_started' => 'Ouvrez TechAtelier pour autoriser le site.',
        'connected' => 'Le site est connecté à InfraCheck.',
        'connection_cancelled' => 'Demande de connexion annulée.',
        'connection_expired' => 'La demande de connexion a expiré. Lancez une nouvelle demande.',
        'connection_pending' => 'Autorisez le site sur TechAtelier avant de terminer la connexion.',
        'connection_limit' => 'Votre offre a atteint sa limite de clés actives. Gérez vos clés sur TechAtelier et réessayez.',
        'connection_refused' => 'TechAtelier a refusé la connexion. Vérifiez le domaine et votre compte.',
        'saved' => 'Clé API enregistrée.',
        'removed' => 'Clé API et analyse locale supprimées.',
        'key_format' => 'Le format de la clé API InfraCheck est invalide.',
        'unauthorized' => 'InfraCheck a refusé la clé. Vérifiez sa validité et le droit scans:write.',
        'quota' => 'Le quota mensuel de cette clé API est épuisé.',
        'domain' => 'InfraCheck a refusé le domaine du site.',
        'missing' => 'InfraCheck ne retrouve plus cette analyse. Retirez puis reconfigurez la clé pour repartir.',
        'unavailable' => 'L’API InfraCheck est indisponible ou a retourné une réponse inattendue. Réessayez.',
        'configuration' => 'Configurez une clé API et une adresse publique de site valide.',
        'invalid' => 'Cette action est indisponible. Rechargez la page.',
    ];
}

function render_page(): void
{
    require_admin();
    $key = (string) \get_option(KEY_OPTION, '');
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- These parameters only select a view and a notice.
    $configuration = is_string($_GET['tab'] ?? null) && \sanitize_key(\wp_unslash($_GET['tab'])) === 'configuration';
    $demo = is_local_site() && isset($_GET['tab']) && $_GET['tab'] === 'demo';
    $report_url = \admin_url('tools.php?page=techatelier-infracheck');
    $configuration_url = \add_query_arg('tab', 'configuration', $report_url);
    $notice = is_string($_GET['ta_notice'] ?? null) ? \sanitize_key(\wp_unslash($_GET['ta_notice'])) : '';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    $notices = plugin_notices();
    ?>
    <div class="wrap ta-infracheck">
        <h1>TechAtelier InfraCheck</h1>
        <nav class="nav-tab-wrapper" aria-label="InfraCheck">
            <a href="<?php echo \esc_url($report_url); ?>" class="nav-tab<?php echo ($configuration || $demo) ? '' : ' nav-tab-active'; ?>"<?php if (!$configuration && !$demo) : ?> aria-current="page"<?php endif; ?>>Rapport</a>
            <a href="<?php echo \esc_url($configuration_url); ?>" class="nav-tab<?php echo $configuration ? ' nav-tab-active' : ''; ?>"<?php if ($configuration) : ?> aria-current="page"<?php endif; ?>>Configuration</a>
            <?php if (is_local_site()) : ?>
                <a href="<?php echo \esc_url(\add_query_arg('tab', 'demo', $report_url)); ?>" class="nav-tab<?php echo $demo ? ' nav-tab-active' : ''; ?>"<?php if ($demo) : ?> aria-current="page"<?php endif; ?>>Démonstration locale</a>
            <?php endif; ?>
        </nav>
        <?php if (isset($notices[$notice])) : ?>
            <div class="notice <?php echo in_array($notice, ['saved', 'removed', 'connection_started', 'connected', 'connection_cancelled'], true) ? 'notice-success' : 'notice-error'; ?>">
                <p><?php echo \esc_html($notices[$notice]); ?></p>
            </div>
        <?php endif; ?>
        <?php if ($demo) {
            render_local_demo();
        } elseif ($configuration) {
            render_configuration($key);
        } else {
            render_report_page(site_domain(), $key, $notice, $configuration_url);
        } ?>
    </div>
    <?php
}

function render_configuration(string $key): void
{
    if (is_local_site()) {
        render_local_site_notice();
        if ($key !== '') { ?>
            <p>Une clé API est déjà enregistrée. Vous pouvez retirer sa copie locale sans contacter TechAtelier. Sa révocation reste à effectuer dans votre compte TechAtelier.</p>
            <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
                <?php action_fields('remove_key'); ?>
                <?php \submit_button('Retirer la clé', 'secondary'); ?>
            </form>
        <?php }
        return;
    }
    $domain = site_domain();
    $pending = $key === '' ? pending_connection($domain) : null;
    ?>
    <h2>Connexion à InfraCheck</h2>
    <?php if ($key !== '') : ?>
        <p>Une clé API est configurée pour ce site. <a href="https://infra.techatelier.fr/developer/api">Gérer ou révoquer la clé dans TechAtelier</a></p>
    <?php elseif ($domain !== '') : ?>
        <?php if ($pending !== null) :
            $hash = hash('sha256', $pending['token']);
            $url = \add_query_arg(['domain' => $domain, 'hash' => $hash, 'until' => $pending['until']], CONNECTION_URL);
            ?>
            <?php
            $proof = hash_hmac('sha256', 'wordpress-browser-connection', $pending['token']);
            $challenge = hash('sha256', $hash . ':' . $proof);
            ?>
            <form data-ta-connection method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>" hidden>
                <?php action_fields('complete_connection'); ?>
                <input type="hidden" name="connection_hash" value="<?php echo \esc_attr($hash); ?>">
                <button type="button" class="button button-primary" data-ta-authorize
                    data-url="<?php echo \esc_url($url); ?>"
                    data-hash="<?php echo \esc_attr($hash); ?>"
                    data-proof="<?php echo \esc_attr($proof); ?>"
                    data-challenge="<?php echo \esc_attr($challenge); ?>">Autoriser sur TechAtelier</button>
                <p data-ta-connection-status role="status"></p>
            </form>
            <details data-ta-connection-manual>
                <summary>Autre méthode de connexion</summary>
                <p>Code à saisir sur TechAtelier <strong><code><?php echo \esc_html(strtoupper(substr($hash, 0, 8))); ?></code></strong></p>
                <p><a href="<?php echo \esc_url($url); ?>" class="button" target="_blank" rel="noopener noreferrer">Ouvrir TechAtelier</a></p>
                <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
                    <?php action_fields('finish_connection'); ?>
                    <?php \submit_button('Terminer la connexion', 'secondary'); ?>
                </form>
            </details>
            <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
                <?php action_fields('cancel_connection'); ?>
                <?php \submit_button('Annuler la demande', 'secondary'); ?>
            </form>
        <?php else : ?>
            <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
                <?php action_fields('start_connection'); ?>
                <?php \submit_button('Connecter ce site à InfraCheck', 'primary'); ?>
            </form>
        <?php endif; ?>
    <?php endif; ?>
    <h2>Configuration manuelle de la clé API</h2>
    <p><?php echo $key === '' ? 'Saisissez une clé InfraCheck avec le droit scans:write.' : 'Une clé API est configurée. Saisissez une nouvelle clé pour la remplacer.'; ?></p>
    <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
        <?php action_fields('save_key'); ?>
        <label for="ta-infracheck-key">Clé API</label>
        <input id="ta-infracheck-key" type="password" name="api_key" class="regular-text" autocomplete="new-password" required>
        <?php \submit_button('Enregistrer la clé', 'secondary'); ?>
    </form>
    <?php if ($key !== '') : ?>
        <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
            <?php action_fields('remove_key'); ?>
            <?php \submit_button('Retirer la clé', 'secondary'); ?>
        </form>
    <?php endif; ?>
    <?php
}

function render_report_page(string $domain, string $key, string $notice, string $configuration_url): void
{
    $scan = current_scan($domain, $key);
    $pending = in_array($scan['status'] ?? '', ['queued', 'processing'], true);
    $complete = ($scan['status'] ?? '') === 'completed';
    $previous_report = is_array($scan['previous_report'] ?? null) ? $scan['previous_report'] : null;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only controls the display of the nonce-protected refresh form.
    $attempt = is_string($_GET['ta_attempt'] ?? null) ? max(0, (int) \sanitize_text_field(\wp_unslash($_GET['ta_attempt']))) : 0;
    $auto_refresh = $pending && $notice === '' && $attempt < AUTO_REFRESH_LIMIT;
    ?>
    <h2>Analyse du site</h2>
    <?php if ($domain === '') : ?>
        <?php if (is_local_site()) {
            render_local_site_notice();
        } else { ?>
            <p>L’adresse publique de WordPress doit contenir un nom de domaine valide.</p>
        <?php } ?>
    <?php else : ?>
        <p>Domaine du site <strong><?php echo \esc_html($domain); ?></strong></p>
        <p><a class="button" href="<?php echo \esc_url(\add_query_arg('domain', $domain, 'https://infra.techatelier.fr/monitoring')); ?>">Configurer la surveillance dans TechAtelier</a></p>
        <p>TechAtelier peut contrôler ce domaine chaque jour et signaler les dégradations importantes. L’activation se confirme dans TechAtelier.</p>
        <?php if ($key !== '') : ?>
            <p>Le lancement envoie ce domaine à l’API InfraCheck et utilise le quota de votre clé.</p>
            <?php if ($pending) : ?>
                <p><?php echo $auto_refresh
                    ? 'Analyse en attente ou en cours. Le résultat s’actualise automatiquement.'
                    : 'Analyse en attente ou en cours. Vous pouvez actualiser le résultat manuellement.'; ?></p>
            <?php elseif (($scan['status'] ?? '') === 'failed') : ?>
                <p>L’analyse a échoué. Vous pouvez en lancer une nouvelle.</p>
            <?php endif; ?>
            <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
                <?php if ($auto_refresh) : ?>
                    <input type="hidden" name="ta_attempt" value="0" data-ta-next-attempt="<?php echo \esc_attr((string) ($attempt + 1)); ?>">
                <?php endif; ?>
                <?php action_fields($pending ? 'refresh' : 'launch'); ?>
                <?php \submit_button($pending ? 'Actualiser le résultat' : 'Analyser mon domaine'); ?>
            </form>
            <?php if ($complete || $previous_report !== null) : ?>
                <div class="ta-infracheck-report">
                    <p class="ta-infracheck-print-domain">Domaine analysé <strong><?php echo \esc_html($domain); ?></strong></p>
                    <?php if ($complete) {
                        render_result($scan['result'], $previous_report);
                    } else {
                        render_result($previous_report, null, 'Dernier rapport terminé');
                    } ?>
                </div>
                <?php render_score_history(score_history($scan)); ?>
            <?php endif; ?>
        <?php else : ?>
            <p><a class="button button-primary" href="<?php echo \esc_url($configuration_url); ?>">Configurer InfraCheck</a></p>
        <?php endif; ?>
    <?php endif; ?>
    <?php
}

function score_delta($score, $previous_score): string
{
    if (!is_int($score) || !is_int($previous_score)) {
        return '';
    }
    $difference = $score - $previous_score;
    return $difference === 0 ? 'Stable' : sprintf('%+d points', $difference);
}

function render_result(array $result, ?array $previous_report = null, string $heading = 'Résultats InfraCheck', bool $demo = false): void
{
    $analyzed_at = is_string($result['analyzed_at'] ?? null) ? strtotime($result['analyzed_at']) : false;
    $sections = is_array($result['section_scores'] ?? null) ? $result['section_scores'] : [];
    $previous_sections = [];
    foreach ((array) ($previous_report['section_scores'] ?? []) as $section) {
        if (is_string($section['key'] ?? null) && is_int($section['score'] ?? null)) {
            $previous_sections[$section['key']] = $section['score'];
        }
    }
    $issues = is_array($result['issues'] ?? null) ? $result['issues'] : null;
    $comparison = report_findings_comparison($result, $previous_report);
    $checks = is_array($result['seo']['checks'] ?? null) ? $result['seo']['checks'] : null;
    $seo_issues = array_filter($checks ?? [], static function ($check): bool {
        return is_array($check) && ($check['ok'] ?? null) === false;
    });
    ?>
    <header class="ta-infracheck-report-header">
        <h2><?php echo \esc_html($heading); ?></h2>
        <div class="ta-infracheck-report-actions">
            <?php if (!$demo) : ?>
            <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
                <?php action_fields('export_report'); ?>
                <?php \submit_button('Télécharger le rapport CSV', 'secondary', 'submit', false); ?>
            </form>
            <?php endif; ?>
            <button type="button" class="button" data-ta-print-report hidden>Imprimer / Enregistrer en PDF</button>
        </div>
    </header>
    <?php if ($analyzed_at !== false) : ?>
        <p>Analyse du <?php echo \esc_html(\wp_date(\get_option('date_format') . ' \à ' . \get_option('time_format'), $analyzed_at)); ?></p>
    <?php endif; ?>
    <p>Score technique <?php echo \esc_html((string) ($result['score'] ?? '—')); ?>/100</p>
    <p>Score SEO <?php echo \esc_html((string) ($result['seo']['score'] ?? '—')); ?>/100</p>
    <?php if ($previous_report !== null) :
        $technical_delta = score_delta($result['score'] ?? null, $previous_report['score'] ?? null);
        $seo_delta = score_delta($result['seo']['score'] ?? null, $previous_report['seo']['score'] ?? null);
        $previous_date = is_string($previous_report['analyzed_at'] ?? null) ? strtotime($previous_report['analyzed_at']) : false;
        if ($technical_delta !== '' || $seo_delta !== '') : ?>
            <h3>Évolution depuis le rapport précédent</h3>
            <?php if ($previous_date !== false) : ?>
                <p>Rapport précédent du <?php echo \esc_html(\wp_date(\get_option('date_format') . ' \à ' . \get_option('time_format'), $previous_date)); ?></p>
            <?php endif; ?>
            <ul>
                <?php if ($technical_delta !== '') : ?><li>Technique <?php echo \esc_html($technical_delta); ?></li><?php endif; ?>
                <?php if ($seo_delta !== '') : ?><li>SEO <?php echo \esc_html($seo_delta); ?></li><?php endif; ?>
            </ul>
        <?php endif;
    endif; ?>
    <?php if ($comparison !== null) : ?>
        <h3>Évolution des constats de sécurité</h3>
        <ul>
            <li>Nouveaux constats <strong><?php echo \esc_html((string) count($comparison['new'])); ?></strong></li>
            <li>Toujours signalés <strong><?php echo \esc_html((string) count($comparison['unchanged'])); ?></strong></li>
            <?php if ($comparison['changed_priorities'] !== []) : ?>
                <li>Priorité modifiée <strong><?php echo \esc_html((string) count($comparison['changed_priorities'])); ?></strong></li>
            <?php endif; ?>
            <li>Plus signalés <strong><?php echo \esc_html((string) count($comparison['missing'])); ?></strong></li>
        </ul>
        <?php if (!$demo) : ?>
        <form class="ta-infracheck-comparison-export" method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
            <?php action_fields('export_comparison'); ?>
            <?php \submit_button('Télécharger l’évolution des constats (CSV)', 'secondary'); ?>
        </form>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($sections !== []) : ?>
        <h3>Scores par catégorie</h3>
        <table class="widefat striped">
            <thead><tr><th scope="col">Catégorie</th><th scope="col">Score</th><?php if ($previous_sections !== []) : ?><th scope="col">Évolution</th><?php endif; ?><th scope="col">Réussis</th><th scope="col">À corriger</th><th scope="col">Indisponibles</th></tr></thead>
            <tbody>
            <?php foreach ($sections as $section) : ?>
                <tr>
                    <th scope="row"><?php echo \esc_html($section['title'] ?? ''); ?></th>
                    <td><?php echo \esc_html((string) ($section['score'] ?? '—')); ?>/100</td>
                    <?php if ($previous_sections !== []) :
                        $key = $section['key'] ?? null;
                        $previous_score = is_string($key) ? ($previous_sections[$key] ?? null) : null;
                        $delta = score_delta($section['score'] ?? null, $previous_score);
                        ?>
                        <td><?php echo \esc_html($delta === '' ? '—' : $delta); ?></td>
                    <?php endif; ?>
                    <td><?php echo \esc_html((string) ($section['passed'] ?? '—')); ?></td>
                    <td><?php echo \esc_html((string) ($section['failed'] ?? '—')); ?></td>
                    <td><?php echo \esc_html((string) ($section['unavailable'] ?? '—')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    <h3>Constats de sécurité</h3>
    <?php render_findings(
        $issues ?? [],
        'Aucun constat de sécurité renvoyé par l’API.',
        true,
        $comparison['new'] ?? null,
        $comparison['changed_priorities'] ?? []
    );
    render_no_longer_reported($comparison['missing'] ?? []); ?>
    <?php if ($checks !== null) : ?>
        <h3>SEO</h3>
        <?php render_findings($seo_issues, 'Aucun contrôle SEO à corriger dans ce rapport.'); ?>
    <?php endif;
}

function finding_key(array $finding): string
{
    return serialize([$finding['section'] ?? '', $finding['label'] ?? '']);
}

function finding_priorities(): array
{
    return [
        'critical' => 'Critique',
        'high' => 'Élevée',
        'medium' => 'Moyenne',
        'low' => 'Faible',
    ];
}

function index_findings(array $findings): ?array
{
    $indexed = [];
    foreach ($findings as $finding) {
        if (!is_array($finding) || !is_string($finding['label'] ?? null) || trim($finding['label']) === '') {
            return null;
        }
        $indexed[finding_key($finding)] = $finding;
    }
    return $indexed;
}

function report_findings_comparison(array $current, ?array $previous): ?array
{
    if (!is_array($previous['issues'] ?? null) || !is_array($current['issues'] ?? null)) {
        return null;
    }
    return compare_findings($previous['issues'], $current['issues']);
}

function compare_findings(array $previous, array $current): ?array
{
    $previous_by_key = index_findings($previous);
    $current_by_key = index_findings($current);
    if ($previous_by_key === null || $current_by_key === null) {
        return null;
    }

    $persistent = array_intersect_key($current_by_key, $previous_by_key);
    $priorities = finding_priorities();
    $changed_priorities = [];
    foreach ($persistent as $key => $finding) {
        $before = $previous_by_key[$key]['priority'] ?? null;
        $after = $finding['priority'] ?? null;
        if (is_string($before) && is_string($after) && $before !== $after && isset($priorities[$before], $priorities[$after])) {
            $changed_priorities[$key] = $before;
        }
    }

    return [
        'new' => array_diff_key($current_by_key, $previous_by_key),
        'unchanged' => $persistent,
        'changed_priorities' => $changed_priorities,
        'missing' => array_diff_key($previous_by_key, $current_by_key),
    ];
}

function render_no_longer_reported(array $missing): void
{
    if ($missing === []) {
        return;
    }

    $priorities = finding_priorities();
    ?>
    <h3>Constats qui ne sont plus signalés</h3>
    <p>Ces constats figuraient dans le rapport précédent. Vérifiez que le contrôle a bien pu être exécuté avant de conclure à une correction.</p>
    <table class="widefat striped">
        <thead><tr><th scope="col">Constat</th><th scope="col">Catégorie</th><th scope="col">Priorité précédente</th></tr></thead>
        <tbody>
        <?php foreach ($missing as $finding) :
            $priority = $finding['priority'] ?? '';
            ?>
            <tr>
                <th scope="row"><?php echo \esc_html($finding['label']); ?></th>
                <td><?php echo \esc_html($finding['section'] ?? ''); ?></td>
                <td><?php echo \esc_html($priorities[$priority] ?? $priority); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

function render_findings(array $findings, string $empty_message, bool $show_corrections = false, ?array $new_findings = null, array $changed_priorities = []): void
{
    if ($findings === []) {
        echo '<p>' . \esc_html($empty_message) . '</p>';
        return;
    }
    $priorities = finding_priorities();
    ?>
    <?php if ($show_corrections) : ?>
        <p data-ta-priority-filter hidden>
            <label for="ta-infracheck-priority">Filtrer par priorité</label>
            <select id="ta-infracheck-priority" aria-controls="ta-infracheck-security">
                <option value="">Toutes les priorités</option>
                <?php foreach ($priorities as $value => $label) : ?>
                    <option value="<?php echo \esc_attr($value); ?>"><?php echo \esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($new_findings !== null) : ?>
                <label>
                    <input type="checkbox" data-ta-new-only aria-controls="ta-infracheck-security">
                    Nouveaux constats uniquement
                </label>
            <?php endif; ?>
            <span data-ta-priority-count role="status" aria-atomic="true"></span>
        </p>
    <?php endif; ?>
    <table class="widefat striped"<?php if ($show_corrections) : ?> id="ta-infracheck-security"<?php endif; ?>>
        <thead><tr><th scope="col">Constat</th><th scope="col">Priorité</th><th scope="col">Recommandation</th></tr></thead>
        <tbody>
        <?php foreach ($findings as $finding) :
            $priority = $finding['priority'] ?? '';
            $key = finding_key($finding);
            $new = isset($new_findings[$key]);
            $old_priority = $changed_priorities[$key] ?? null;
            ?>
            <tr<?php if ($show_corrections) : ?> data-ta-priority="<?php echo \esc_attr($priority); ?>"<?php endif; ?><?php if ($new) : ?> data-ta-new-finding<?php endif; ?>>
                <th scope="row">
                    <?php echo \esc_html($finding['label'] ?? ''); ?>
                    <?php if ($new) : ?><br><small>Nouveau depuis l’analyse précédente</small><?php endif; ?>
                </th>
                <td>
                    <?php echo \esc_html($priorities[$priority] ?? $priority); ?>
                    <?php if ($old_priority !== null) : ?>
                        <br><small>Priorité précédente <?php echo \esc_html($priorities[$old_priority]); ?></small>
                    <?php endif; ?>
                </td>
                <td>
                    <?php echo \esc_html($finding['recommendation'] ?? ''); ?>
                    <?php $guide_url = $show_corrections ? correction_guide_url($finding['label'] ?? '') : ''; ?>
                    <?php if ($guide_url !== '') : ?>
                        <p class="ta-infracheck-correction"><a href="<?php echo \esc_url($guide_url); ?>" referrerpolicy="no-referrer">Voir la correction sur TechAtelier</a></p>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

function correction_guide_url(string $label): string
{
    $scenarios = [
        'DKIM version' => 'dkim-version',
        'DKIM clé publique' => 'dkim-key',
        'DKIM robustesse de clé' => 'dkim-strength',
        'DKIM mode test' => 'dkim-test',
        'SAN' => 'cert-san',
        'Nom de domaine couvert' => 'cert-name',
        'Certificat auto-signé' => 'cert-self-signed',
        'Type de clé' => 'cert-key-type',
        'Taille de clé' => 'cert-key-size',
        'Algorithme de signature' => 'cert-signature',
        'Certificat valide' => 'invalid',
        'Expiration' => 'expiry',
        'Expiration de la chaîne TLS' => 'chain',
        'Suites TLS faibles' => 'tls-ciphers',
        'Connexion HTTPS' => 'https-connect',
        'TLS 1.0 obsolète' => 'tls-10',
        'TLS 1.1 obsolète' => 'tls-11',
        'TLS 1.2' => 'tls-12',
        'TLS 1.3' => 'tls-13',
        'Résolution DNS externe Sentinel' => 'dns-sentinel',
        'CNAME de sous-domaines' => 'dns-cname',
        'TTL IPv4' => 'dns-ttl',
        'Transport DNS autoritatif IPv4/IPv6' => 'dns-transport',
        'Cohérence DNS multi-résolveurs' => 'dns-consistency',
        'Reverse DNS IPv4' => 'dns-ptr',
        'IPv4' => 'dns-ipv4',
        'IPv6' => 'dns-ipv6',
        'Serveurs NS' => 'dns-ns',
        'Redondance NS' => 'dns-redundancy',
        'SOA' => 'dns-soa',
        'Wildcard DNS' => 'dns-wildcard',
        'Expiration du domaine' => 'domain-expiry',
        'CAA' => 'dns-caa',
        'DNSSEC' => 'dns-dnssec',
        'DNSKEY' => 'dns-dnskey',
        'Disponibilité externe Sentinel' => 'http-sentinel',
        'Réponse HTTPS' => 'http-response',
        'Temps de réponse HTTPS' => 'http-response-time',
        'Sécurité des cookies' => 'http-cookies',
        'HSTS' => 'http-hsts',
        'CSP' => 'http-csp',
        'X-Content-Type-Options' => 'http-nosniff',
        'Referrer-Policy' => 'http-referrer',
        'Permissions-Policy' => 'http-permissions',
        'Protection contre l’intégration' => 'http-framing',
        'Redirection HTTP vers HTTPS' => 'http-redirect',
        'security.txt' => 'http-security-txt',
        'SPF recherches DNS' => 'spf-lookups',
        'MX STARTTLS' => 'mx-starttls',
        'MX' => 'mx',
        'SPF' => 'spf',
        'DKIM' => 'dkim',
        'DMARC' => 'dmarc',
        'MTA-STS' => 'mta-sts',
        'TLS-RPT' => 'tls-rpt',
    ];

    return isset($scenarios[$label])
        ? 'https://infra.techatelier.fr/corrections/demo?scenario=' . $scenarios[$label]
        : '';
}

function download_report(): void
{
    $domain = site_domain();
    $key = (string) \get_option(KEY_OPTION, '');
    $scan = $domain !== '' && $key !== '' ? current_scan($domain, $key) : [];
    $result = latest_result($scan);
    if ($result === null) {
        \wp_die('Aucun rapport terminé à télécharger.', '', ['response' => 404]);
        return;
    }

    download_csv('infracheck-' . $domain . '.csv', report_csv_rows($result, $domain));
}

function finding_comparison_csv_rows(array $comparison, string $domain, array $previous, array $current): iterable
{
    yield ['Évolution', 'Catégorie', 'Constat', 'Priorité', 'Domaine', 'Date du rapport précédent', 'Date du rapport actuel', 'Priorité précédente (si modifiée)'];
    $previous_date = $previous['analyzed_at'] ?? '';
    $current_date = $current['analyzed_at'] ?? '';
    yield ['Comparaison', '', '', '', $domain, $previous_date, $current_date, ''];

    $labels = ['new' => 'Nouveau', 'unchanged' => 'Toujours signalé', 'missing' => 'Plus signalé'];
    $priorities = finding_priorities();
    foreach ($labels as $status => $label) {
        foreach ($comparison[$status] as $key => $finding) {
            $priority = $finding['priority'] ?? '';
            $old_priority = $comparison['changed_priorities'][$key] ?? '';
            yield [$label, $finding['section'] ?? '', $finding['label'], $priorities[$priority] ?? $priority, $domain, $previous_date, $current_date, $priorities[$old_priority] ?? ''];
        }
    }
}

function download_finding_comparison(): void
{
    $domain = site_domain();
    $key = (string) \get_option(KEY_OPTION, '');
    $scan = $domain !== '' && $key !== '' ? current_scan($domain, $key) : [];
    $current = ($scan['status'] ?? '') === 'completed' && is_array($scan['result'] ?? null) ? $scan['result'] : [];
    $previous = is_array($scan['previous_report'] ?? null) ? $scan['previous_report'] : null;
    $comparison = report_findings_comparison($current, $previous);
    if ($comparison === null) {
        \wp_die('Deux rapports comparables sont nécessaires pour cet export.', '', ['response' => 404]);
        return;
    }

    download_csv('infracheck-evolution-' . $domain . '.csv', finding_comparison_csv_rows($comparison, $domain, $previous, $current));
}

function download_score_history(): void
{
    $domain = site_domain();
    $key = (string) \get_option(KEY_OPTION, '');
    $scan = $domain !== '' && $key !== '' ? current_scan($domain, $key) : [];
    $history = score_history($scan);
    if ($history === []) {
        \wp_die('Aucun historique d’analyses à télécharger.', '', ['response' => 404]);
        return;
    }

    download_csv('infracheck-historique-' . $domain . '.csv', score_history_csv_rows($history, $domain));
}

function score_history_csv_rows(array $history, string $domain): iterable
{
    yield ['Domaine', 'Date de l’analyse (UTC)', 'Score technique sur 100', 'Score SEO sur 100'];
    foreach ($history as $entry) {
        yield [
            $domain,
            $entry['date'] === false ? '' : gmdate('Y-m-d\TH:i:s\Z', $entry['date']),
            $entry['score'],
            $entry['seo_score'],
        ];
    }
}

function download_csv(string $filename, iterable $rows): void
{
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        \wp_die('Impossible de préparer le téléchargement.', '', ['response' => 500]);
        return;
    }
    \nocache_headers();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send the BOM to the HTTP response stream.
    fwrite($output, "\xEF\xBB\xBF");
    foreach ($rows as $row) {
        fputcsv($output, array_map(__NAMESPACE__ . '\\csv_cell', $row), ';', '"', '');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the HTTP response stream.
    fclose($output);
    exit;
}

function csv_cell($value): string
{
    if (!is_string($value) && !is_int($value)) {
        return '';
    }
    $cell = (string) $value;
    // Formula-like values must stay literal when opened in a spreadsheet.
    return preg_match('/^[\x00-\x20\p{Z}\x{FEFF}]*[=+@-]|^[\t\r\n]/u', $cell) ? "'" . $cell : $cell;
}

function report_csv_rows(array $result, string $domain): iterable
{
    yield ['Type', 'Libellé', 'Score sur 100', 'Réussis', 'À corriger', 'Indisponibles', 'Priorité', 'Recommandation', 'Date de l’analyse'];
    yield ['Rapport', $domain, '', '', '', '', '', '', $result['analyzed_at'] ?? ''];
    yield ['Score', 'Technique', $result['score'] ?? '', '', '', '', '', '', ''];
    yield ['Score', 'SEO', $result['seo']['score'] ?? '', '', '', '', '', '', ''];
    foreach ((array) ($result['section_scores'] ?? []) as $section) {
        yield ['Catégorie', $section['title'] ?? '', $section['score'] ?? '', $section['passed'] ?? '',
            $section['failed'] ?? '', $section['unavailable'] ?? '', '', '', ''];
    }
    foreach ((array) ($result['issues'] ?? []) as $finding) {
        yield ['Sécurité', $finding['label'] ?? '', '', '', '', '', $finding['priority'] ?? '', $finding['recommendation'] ?? '', ''];
    }
    foreach ((array) ($result['seo']['checks'] ?? []) as $check) {
        if (($check['ok'] ?? null) === false) {
            yield ['SEO', $check['label'] ?? '', '', '', '', '', $check['priority'] ?? '', $check['recommendation'] ?? '', ''];
        }
    }
}
