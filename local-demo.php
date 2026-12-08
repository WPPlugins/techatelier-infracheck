<?php

namespace TechAtelier\WordPress\InfraCheck;

if (!defined('ABSPATH')) {
    exit;
}

/** Local display only: never substitute this hostname in site_domain() or API requests. */
function is_local_site(): bool
{
    $host = strtolower(rtrim((string) \wp_parse_url(\home_url('/'), PHP_URL_HOST), '.'));
    $ip = trim($host, '[]');
    if (filter_var($ip, FILTER_VALIDATE_IP)) {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
    return $host !== '' && (strpos($host, '.') === false
        || preg_match('/\.(?:localhost|local|internal|test|invalid|example)$/D', $host) === 1);
}

function render_local_site_notice(): void
{
    ?>
    <h2>WordPress est configuré avec une adresse locale</h2>
    <p>La connexion à TechAtelier et les analyses distantes nécessitent le domaine public du site. Elles ne sont pas disponibles pour localhost, les adresses privées et les domaines locaux. Une clé API ne lève pas cette restriction.</p>
    <p>Conservez WordPress en local : la démonstration permet de tester l’affichage avec des données fictives, sans compte, sans clé API et sans consommer de quota.</p>
    <p><a class="button button-primary" href="<?php echo \esc_url(\admin_url('tools.php?page=techatelier-infracheck&tab=demo')); ?>">Ouvrir la démonstration locale</a></p>
    <?php
}

/** Fixed, synthetic reports: no HTTP calls, options, transients, credentials or scan IDs. */
function local_demo_reports(): array
{
    $previous = [
        'analyzed_at' => '2026-01-01T10:00:00Z', 'score' => 68,
        'section_scores' => [
            ['key' => 'http', 'title' => 'HTTP', 'score' => 60, 'passed' => 3, 'failed' => 2, 'unavailable' => 0],
            ['key' => 'tls', 'title' => 'TLS', 'score' => 90, 'passed' => 9, 'failed' => 1, 'unavailable' => 0],
        ],
        'issues' => [
            ['section' => 'HTTP', 'label' => 'HSTS', 'priority' => 'high', 'recommendation' => 'Exemple fictif : vérifier la politique des en-têtes HTTP.'],
            ['section' => 'TLS', 'label' => 'Certificat de démonstration', 'priority' => 'low', 'recommendation' => 'Exemple fictif : contrôler le renouvellement du certificat.'],
        ],
        'seo' => ['score' => 72, 'checks' => []],
    ];
    $current = [
        'analyzed_at' => '2026-01-08T10:00:00Z', 'score' => 82,
        'section_scores' => [
            ['key' => 'http', 'title' => 'HTTP', 'score' => 80, 'passed' => 4, 'failed' => 1, 'unavailable' => 0],
            ['key' => 'tls', 'title' => 'TLS', 'score' => 100, 'passed' => 10, 'failed' => 0, 'unavailable' => 0],
        ],
        'issues' => [
            ['section' => 'HTTP', 'label' => 'HSTS', 'priority' => 'medium', 'recommendation' => 'Exemple fictif : vérifier la politique des en-têtes HTTP.'],
            ['section' => 'HTTP', 'label' => 'X-Content-Type-Options', 'priority' => 'high', 'recommendation' => 'Exemple fictif : envoyer l’en-tête X-Content-Type-Options: nosniff.'],
        ],
        'seo' => ['score' => 88, 'checks' => [
            ['label' => 'Description de démonstration', 'priority' => 'low', 'ok' => false, 'recommendation' => 'Exemple fictif : rédiger une description précise.'],
        ]],
    ];
    return [$current, $previous];
}

function render_local_demo(): void
{
    require_admin();
    if (!is_local_site()) {
        return;
    }
    [$current, $previous] = local_demo_reports();
    ?>
    <div class="ta-infracheck-report">
        <p class="notice notice-info ta-infracheck-demo-label"><strong>DÉMONSTRATION — DONNÉES FICTIVES</strong><br>Ces résultats illustrent le plugin. Ils ne décrivent ni ce WordPress ni un site réel. Aucun appel à l’API InfraCheck et aucun quota consommé.</p>
        <p>Les exports CSV sont réservés aux rapports réels. L’impression conserve la mention de démonstration.</p>
        <?php render_result($current, $previous, 'Rapport de démonstration locale', true); ?>
        <?php render_score_history([
            ['date' => strtotime($current['analyzed_at']), 'score' => $current['score'], 'seo_score' => $current['seo']['score']],
            ['date' => strtotime($previous['analyzed_at']), 'score' => $previous['score'], 'seo_score' => $previous['seo']['score']],
        ], true); ?>
    </div>
    <?php
}
