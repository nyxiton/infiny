<?php

namespace Infiny\Physique;

defined('ABSPATH') || exit;

const SCHEMA = '2';
const ROLE = 'ibp_boutique';
const USER_SHOP = 'ibp_boutique_id';
const USER_CURRENT = 'ibp_boutique_courante';
const META_SHOP = '_ibp_boutique';
const META_RATE = '_ibp_commission_taux';
const META_AUTHOR = '_ibp_auteur';
const CREATED_VIA = 'ibp-physique';
const PAYMENTS = [
    'especes' => 'Espèces',
    'mobile' => 'Mobile Money',
    'carte' => 'Carte',
    'virement' => 'Virement',
    'autre' => 'Autre',
];

require_once __DIR__ . '/journal.php';
require_once __DIR__ . '/boutiques.php';
require_once __DIR__ . '/produits.php';
require_once __DIR__ . '/import.php';
require_once __DIR__ . '/ventes.php';
require_once __DIR__ . '/argent.php';
require_once __DIR__ . '/accueil.php';

function table(string $name): string {
    global $wpdb;
    return $wpdb->prefix . 'ibp_' . $name;
}

add_action('init', function () {
    if (wp_installing() || !is_blog_installed() || get_option('ibp_schema') === SCHEMA) {
        return;
    }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $collate = $wpdb->get_charset_collate();
    dbDelta([
        'CREATE TABLE ' . table('boutiques') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  nom varchar(120) NOT NULL,
  contact varchar(120) NOT NULL DEFAULT '',
  telephone varchar(40) NOT NULL DEFAULT '',
  email varchar(120) NOT NULL DEFAULT '',
  commission_active tinyint(1) NOT NULL DEFAULT 0,
  commission_taux decimal(5,2) NOT NULL DEFAULT 0,
  loyer_actif tinyint(1) NOT NULL DEFAULT 0,
  loyer_montant decimal(19,4) NOT NULL DEFAULT 0,
  loyer_debut date DEFAULT NULL,
  source_url varchar(255) NOT NULL DEFAULT '',
  source_cle varchar(120) NOT NULL DEFAULT '',
  source_secret text NOT NULL,
  statut varchar(20) NOT NULL DEFAULT 'active',
  cree_le datetime NOT NULL,
  modifie_le datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY statut (statut)
) $collate;",
        'CREATE TABLE ' . table('mouvements') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  boutique_id bigint(20) unsigned NOT NULL,
  type varchar(20) NOT NULL,
  montant decimal(19,4) NOT NULL,
  date_mouvement date NOT NULL,
  mois char(7) NOT NULL DEFAULT '',
  paiement varchar(20) NOT NULL DEFAULT '',
  note varchar(255) NOT NULL DEFAULT '',
  auteur_id bigint(20) unsigned NOT NULL DEFAULT 0,
  cree_le datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY boutique (boutique_id,type)
) $collate;",
        'CREATE TABLE ' . table('journal') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  cree_le datetime NOT NULL,
  utilisateur_id bigint(20) unsigned NOT NULL DEFAULT 0,
  utilisateur varchar(120) NOT NULL DEFAULT '',
  role varchar(20) NOT NULL DEFAULT '',
  boutique_id bigint(20) unsigned NOT NULL DEFAULT 0,
  action varchar(60) NOT NULL,
  objet_type varchar(30) NOT NULL DEFAULT '',
  objet_id bigint(20) unsigned NOT NULL DEFAULT 0,
  details longtext NOT NULL,
  ip varchar(45) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY boutique (boutique_id,cree_le),
  KEY cree_le (cree_le),
  KEY action (action)
) $collate;",
    ]);
    if (!get_role(ROLE)) {
        add_role(ROLE, 'Boutique physique', ['read' => true]);
    }
    update_option('ibp_schema', SCHEMA);
}, 5);

/* Accès */

function is_admin_user(): bool {
    return current_user_can('manage_options') && current_user_can('manage_woocommerce');
}

function has_shop_role(?\WP_User $user = null): bool {
    $user = $user ?: wp_get_current_user();
    return $user->exists() && in_array(ROLE, (array) $user->roles, true);
}

/** Boutique rattachée au compte boutique connecté, si elle est active. */
function user_shop_id(): int {
    if (!has_shop_role()) {
        return 0;
    }
    $id = (int) get_user_meta(get_current_user_id(), USER_SHOP, true);
    $shop = shop($id);
    return $shop && $shop['statut'] === 'active' ? $id : 0;
}

function is_shop_user(): bool {
    return !is_admin_user() && user_shop_id() > 0;
}

/** Boutique sur laquelle on travaille : celle choisie par l'admin (0 = toutes), ou celle du compte boutique. */
function current_shop_id(): int {
    if (!is_admin_user()) {
        return user_shop_id();
    }
    $id = (int) get_user_meta(get_current_user_id(), USER_CURRENT, true);
    $shop = shop($id);
    return $shop && $shop['statut'] === 'active' ? $id : 0;
}

/** Les comptes boutique utilisent uniquement l'interface : pas de tableau de bord WordPress ni de barre d'administration. */
add_action('admin_init', function () {
    if (has_shop_role() && !is_admin_user() && !wp_doing_ajax() && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'admin-post.php') {
        wp_safe_redirect(url());
        exit;
    }
});
add_filter('show_admin_bar', fn ($show) => has_shop_role() && !is_admin_user() ? false : $show);
add_filter('login_redirect', function ($redirect, $requested, $user) {
    return $user instanceof \WP_User && has_shop_role($user) ? url() : $redirect;
}, 10, 3);

/* Outils communs */

function url(string $tab = 'accueil', array $args = []): string {
    return add_query_arg(['physique' => '1'] + ($tab === 'accueil' ? [] : ['vue' => $tab]) + $args, home_url('/'));
}

function input(array $source, string $key): string {
    return isset($source[$key]) && is_string($source[$key]) ? sanitize_text_field(wp_unslash($source[$key])) : '';
}

function button(string $text, string $href, bool $primary = false): void {
    printf('<a class="ibp-button%s" href="%s">%s</a>', $primary ? ' ibp-primary' : '', esc_url($href), esc_html($text));
}

function money($value): string {
    return $value === '' || $value === null ? '—' : wp_kses_post(wc_price($value));
}

function price(string $input): ?string {
    $normalized = str_replace([' ', ','], ['', '.'], trim($input));
    return preg_match('/^\d+(?:\.\d+)?$/D', $normalized) ? wc_format_decimal($normalized) : null;
}

function valid_date(string $date): bool {
    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed && $parsed->format('Y-m-d') === $date && (int) $parsed->format('Y') >= 2000;
}

function valid_month(string $month): bool {
    return preg_match('/^\d{4}-\d{2}$/D', $month) && valid_date($month . '-01');
}

function today(): string {
    return current_datetime()->format('Y-m-d');
}

function month_label(string $month): string {
    return wp_date('F Y', (new \DateTimeImmutable($month . '-15', wp_timezone()))->getTimestamp());
}

function finish(string $destination, string $error = '', string $success = ''): void {
    if ($success !== '') {
        set_transient('ibp_info_' . get_current_user_id(), $success, MINUTE_IN_SECONDS);
    }
    if ($error !== '') {
        set_transient('ibp_erreur_' . get_current_user_id(), $error, MINUTE_IN_SECONDS);
    } else {
        $destination = add_query_arg('enregistre', 1, $destination);
    }
    wp_safe_redirect($destination);
    exit;
}

/** Vérifie le jeton du formulaire et l'accès, avant toute modification. */
function guard(string $nonce, bool $admin_only): void {
    check_admin_referer($nonce);
    if (!class_exists('WooCommerce') || ($admin_only ? !is_admin_user() : !is_admin_user() && !is_shop_user())) {
        wp_die('Accès indisponible.', '', ['response' => 403]);
    }
}

function pagination(string $tab, int $pages, array $args): void {
    if ($pages <= 1) {
        return;
    }
    $base = url($tab, array_filter($args) + ['numero' => 'IBPPAGE']);
    echo '<nav class="ibp-pages" aria-label="Pagination">' . wp_kses_post(paginate_links([
        'base' => str_replace('IBPPAGE', '%#%', $base),
        'current' => max(1, absint(input($_GET, 'numero'))),
        'total' => $pages,
        'prev_text' => 'Précédent',
        'next_text' => 'Suivant',
    ])) . '</nav>';
}

function switch_url(int $shop, string $tab = 'accueil'): string {
    return wp_nonce_url(add_query_arg(['action' => 'ibp_choisir', 'boutique' => $shop, 'vue' => $tab], admin_url('admin-post.php')), 'ibp-choisir');
}

/** Choix de la boutique de travail par l'admin. */
add_action('admin_post_ibp_choisir', function () {
    guard('ibp-choisir', true);
    $id = absint(input($_REQUEST, 'boutique'));
    $shop = $id ? shop($id) : null;
    if ($id && (!$shop || $shop['statut'] !== 'active')) {
        finish(url(), 'Cette boutique n’est pas disponible.');
    }
    $before = current_shop_id();
    update_user_meta(get_current_user_id(), USER_CURRENT, $id);
    if ($before !== $id) {
        journal('boutique_choisie', ['avant' => shop_name($before), 'apres' => shop_name($id)], $id);
    }
    $tab = input($_REQUEST, 'vue');
    wp_safe_redirect(url(isset(tabs()[$tab]) ? $tab : 'accueil'));
    exit;
});

/* Page */

function tabs(): array {
    $tabs = ['accueil' => 'Tableau de bord'];
    if (is_admin_user()) {
        $tabs['boutiques'] = 'Boutiques';
    }
    return $tabs + [
        'ventes' => 'Ventes',
        'produits' => 'Produits et stock',
        'argent' => 'Loyers et reversements',
        'journal' => 'Journal',
    ];
}

add_action('template_redirect', function () {
    $requested = input($_GET, 'physique') === '1';
    if (!$requested) {
        // Ce WordPress est dédié au local : sa page d'accueil ouvre directement la gestion.
        if (is_front_page() && !$_GET) {
            wp_safe_redirect(url());
            exit;
        }
        return;
    }
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow');
    $tab = input($_GET, 'vue');
    if (!is_user_logged_in()) {
        wp_safe_redirect(wp_login_url(url($tab ?: 'accueil')));
        exit;
    }
    if (!class_exists('WooCommerce')) {
        wp_die('Activez WooCommerce pour utiliser la gestion multi boutique physique.', 'WooCommerce requis', ['response' => 503]);
    }
    if (!is_admin_user() && !is_shop_user()) {
        wp_die(has_shop_role()
            ? 'Votre boutique n’est pas active pour le moment. Contactez l’administrateur du local.'
            : 'Cette page est réservée à l’administrateur du local et aux boutiques.', 'Accès refusé', ['response' => 403]);
    }
    status_header(200);
    $asset = static fn (string $file) => add_query_arg('ver', filemtime(__DIR__ . '/' . $file), content_url('mu-plugins/boutique-physique/' . $file));
    ?>
    <!doctype html>
    <html lang="fr">
    <head>
        <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Gestion multi boutique physique</title>
        <link rel="stylesheet" href="<?php echo esc_url(includes_url('css/dashicons.min.css')); ?>">
        <link rel="stylesheet" href="<?php echo esc_url($asset('physique.css')); ?>">
        <script defer src="<?php echo esc_url($asset('physique.js')); ?>"></script>
    </head>
    <body class="ibp-page">
        <?php render(isset(tabs()[$tab]) ? $tab : 'accueil'); ?>
    </body>
    </html>
    <?php
    exit;
}, 0);

function render(string $tab): void {
    $icons = [
        'accueil' => 'dashboard',
        'boutiques' => 'store',
        'ventes' => 'cart',
        'produits' => 'archive',
        'argent' => 'money-alt',
        'journal' => 'list-view',
    ];
    $current = current_shop_id();
    echo '<div class="ibp"><header class="ibp-shell"><div class="ibp-header">';
    echo '<a class="ibp-brand" href="' . esc_url(url()) . '"><span class="ibp-logo" aria-hidden="true"><span></span></span>';
    echo '<span><strong>Gestion multi boutique physique</strong><small>' . esc_html(is_admin_user() ? 'Administrateur du local' : 'Espace boutique') . '</small></span></a>';
    echo '<div class="ibp-header-actions">';
    if (is_admin_user()) {
        shop_switcher($current, $tab);
        button('Administration WordPress', admin_url());
    } else {
        echo '<span class="ibp-shop-badge"><span class="dashicons dashicons-store" aria-hidden="true"></span>' . esc_html(shop_name($current)) . '</span>';
    }
    button('Se déconnecter', wp_logout_url(url()));
    echo '<button type="button" class="ibp-button ibp-menu-toggle" aria-expanded="false" aria-controls="ibp-nav"><span class="dashicons dashicons-menu" aria-hidden="true"></span>Menu</button>';
    echo '</div></div><nav id="ibp-nav" class="ibp-nav" aria-label="Navigation">';
    foreach (tabs() as $key => $label) {
        printf('<a href="%s"%s><span class="dashicons dashicons-%s" aria-hidden="true"></span>%s</a>',
            esc_url(url($key)), $key === $tab ? ' aria-current="page"' : '', esc_attr($icons[$key]), esc_html($label));
    }
    echo '</nav></header><main>';
    echo '<p class="ibp-eyebrow">' . esc_html($current ? shop_name($current) : 'Toutes les boutiques') . '</p>';
    echo '<h1>' . esc_html(tabs()[$tab]) . '</h1>';

    $error_key = 'ibp_erreur_' . get_current_user_id();
    $error = get_transient($error_key);
    if ($error) {
        delete_transient($error_key);
        echo '<div class="ibp-notice ibp-notice-error" role="alert">' . esc_html($error) . '</div>';
    }
    $info = get_transient('ibp_info_' . get_current_user_id());
    if ($info) {
        delete_transient('ibp_info_' . get_current_user_id());
    }
    if ($info || input($_GET, 'enregistre') === '1') {
        echo '<div class="ibp-notice ibp-notice-ok" role="status">' . esc_html($info ?: 'Modifications enregistrées.') . '</div>';
    }

    $id = absint(input($_GET, 'id'));
    switch ($tab) {
        case 'boutiques':
            shops_page($id);
            break;
        case 'ventes':
            sales_page($id);
            break;
        case 'produits':
            products_page($id);
            break;
        case 'argent':
            money_page();
            break;
        case 'journal':
            journal_page();
            break;
        default:
            dashboard();
    }
    echo '</main></div>';
}

function shop_switcher(int $current, string $tab): void {
    $shops = shops();
    ?>
    <form class="ibp-switcher" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="ibp_choisir">
        <input type="hidden" name="vue" value="<?php echo esc_attr($tab); ?>">
        <?php wp_nonce_field('ibp-choisir'); ?>
        <label for="ibp-current-shop">Boutique</label>
        <select id="ibp-current-shop" name="boutique" data-ibp-autosubmit>
            <option value="0">Toutes les boutiques</option>
            <?php foreach ($shops as $shop) : ?>
                <option value="<?php echo esc_attr($shop['id']); ?>" <?php selected($current, (int) $shop['id']); ?>><?php echo esc_html($shop['nom']); ?></option>
            <?php endforeach; ?>
        </select>
        <button class="ibp-button" data-ibp-autosubmit-button>Changer</button>
    </form>
    <?php
}

/** Message affiché quand une action demande de choisir une boutique précise. */
function choose_shop_notice(string $what): void {
    echo '<div class="ibp-empty"><p>Choisissez une boutique en haut de la page pour ' . esc_html($what) . '.</p>';
    if (!shops()) {
        button('Ajouter une boutique', url('boutiques', ['nouveau' => 1]), true);
    }
    echo '</div>';
}

function card(string $label, string $value, string $hint = '', string $tone = ''): void {
    printf('<div class="ibp-card%s"><span>%s</span><strong>%s</strong>%s</div>',
        $tone ? ' ibp-card-' . esc_attr($tone) : '', esc_html($label), wp_kses_post($value), $hint !== '' ? '<small>' . esc_html($hint) . '</small>' : '');
}
