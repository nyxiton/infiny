<?php

namespace Infiny\Physique;

defined('ABSPATH') || exit;

const ACTIONS = [
    'connexion' => 'Connexion',
    'connexion_echouee' => 'Connexion refusée',
    'deconnexion' => 'Déconnexion',
    'boutique_choisie' => 'Boutique de travail changée',
    'boutique_creee' => 'Boutique ajoutée',
    'boutique_modifiee' => 'Boutique modifiée',
    'boutique_archivee' => 'Boutique retirée',
    'boutique_reactivee' => 'Boutique réactivée',
    'boutique_supprimee' => 'Boutique supprimée',
    'compte_cree' => 'Compte boutique créé',
    'compte_mot_de_passe' => 'Mot de passe changé',
    'compte_retire' => 'Compte boutique retiré',
    'produit_cree' => 'Produit ajouté',
    'produit_modifie' => 'Produit modifié',
    'produit_supprime' => 'Produit supprimé',
    'vente_creee' => 'Vente enregistrée',
    'vente_annulee' => 'Vente annulée',
    'loyer_paye' => 'Loyer encaissé',
    'reversement_enregistre' => 'Versement à la boutique',
    'paiement_boutique' => 'Paiement reçu de la boutique',
    'mouvement_supprime' => 'Mouvement d’argent supprimé',
    'journal_exporte' => 'Journal exporté',
    'import_boutique_admin' => 'Import depuis boutique-admin',
    'hors_interface_produit' => 'Produit modifié hors interface',
    'hors_interface_stock' => 'Stock modifié hors interface',
    'hors_interface_vente' => 'Statut de vente modifié hors interface',
];

const FIELD_LABELS = [
    'nom' => 'Nom',
    'contact' => 'Contact',
    'telephone' => 'Téléphone',
    'email' => 'E-mail',
    'commission_active' => 'Commission',
    'commission_taux' => 'Taux de commission',
    'loyer_actif' => 'Loyer',
    'loyer_montant' => 'Loyer mensuel',
    'loyer_debut' => 'Début du loyer',
    'reference' => 'Référence',
    'prix' => 'Prix',
    'stock' => 'Stock',
    'description' => 'Description',
    'photo' => 'Photo',
    'statut' => 'Statut',
    'avant' => 'Avant',
    'apres' => 'Après',
    'motif' => 'Motif',
    'montant' => 'Montant',
    'mois' => 'Mois',
    'paiement' => 'Paiement',
    'note' => 'Note',
    'total' => 'Total',
    'numero' => 'Numéro',
    'lignes' => 'Articles',
    'date' => 'Date',
    'client' => 'Client',
    'login' => 'Identifiant',
    'identifiant' => 'Identifiant',
    'produit' => 'Produit',
    'type' => 'Type',
    'filtres' => 'Filtres',
    'source_url' => 'Adresse boutique-admin',
    'source_cle' => 'Clé API',
    'source_secret' => 'Secret API',
    'source' => 'Source',
    'crees' => 'Créés',
    'mis_a_jour' => 'Mis à jour',
    'inchanges' => 'Inchangés',
    'echecs' => 'Échecs',
    'stock_mode' => 'Stock',
];

/** Interrupteur : vrai pendant une action de l'interface, pour ne pas journaliser deux fois ses effets WooCommerce. */
function internal(?bool $set = null): bool {
    static $internal = false;
    if ($set !== null) {
        $internal = $set;
    }
    return $internal;
}

function client_ip(): string {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    // Derrière Caddy, l'adresse du visiteur arrive dans X-Forwarded-For ; on ne la croit que venant d'un proxy local.
    if ($remote && !filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        $forwarded = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
        if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
            return $forwarded;
        }
    }
    return (string) filter_var($remote, FILTER_VALIDATE_IP);
}

/** Ajoute une ligne au journal. Le journal n'a ni modification ni suppression. */
function journal(string $action, array $details = [], int $shop = 0, string $type = '', int $object = 0, ?\WP_User $user = null): void {
    global $wpdb;
    $user = $user ?: wp_get_current_user();
    $role = '';
    if ($user->exists()) {
        $role = user_can($user, 'manage_options') && user_can($user, 'manage_woocommerce') ? 'admin' : (has_shop_role($user) ? 'boutique' : 'autre');
    }
    $wpdb->insert(table('journal'), [
        'cree_le' => current_time('mysql', true),
        'utilisateur_id' => $user->ID,
        'utilisateur' => $user->exists() ? $user->user_login : '',
        'role' => $role,
        'boutique_id' => $shop,
        'action' => $action,
        'objet_type' => $type,
        'objet_id' => $object,
        'details' => (string) wp_json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'ip' => client_ip(),
    ]);
}

/** Différences entre deux états, sous la forme champ => [avant, après]. */
function diff(array $before, array $after): array {
    $changes = [];
    foreach ($after as $key => $value) {
        $old = $before[$key] ?? null;
        if ((string) $old !== (string) $value) {
            $changes[$key] = [$old, $value];
        }
    }
    return $changes;
}

/* Connexions et changements faits en dehors de l'interface (administration WordPress, WooCommerce) */

add_action('wp_login', function ($login, $user) {
    if ($user instanceof \WP_User && (has_shop_role($user) || user_can($user, 'manage_options'))) {
        journal('connexion', [], has_shop_role($user) ? (int) get_user_meta($user->ID, USER_SHOP, true) : 0, 'compte', $user->ID, $user);
    }
}, 10, 2);

add_action('wp_logout', function ($user_id = 0) {
    $user = get_userdata((int) $user_id);
    if ($user && (has_shop_role($user) || user_can($user, 'manage_options'))) {
        journal('deconnexion', [], has_shop_role($user) ? (int) get_user_meta($user->ID, USER_SHOP, true) : 0, 'compte', $user->ID, $user);
    }
});

add_action('wp_login_failed', function ($login) {
    journal('connexion_echouee', ['identifiant' => mb_substr((string) $login, 0, 60)], 0, 'compte', 0, new \WP_User(0));
});

add_action('woocommerce_update_product', function ($id, $product = null) {
    $shop = (int) get_post_meta($id, META_SHOP, true);
    if (!internal() && $shop) {
        $product = $product instanceof \WC_Product ? $product : wc_get_product($id);
        journal('hors_interface_produit', ['produit' => $product ? $product->get_name() : '#' . $id], $shop, 'produit', (int) $id);
    }
}, 10, 2);

add_action('woocommerce_product_set_stock', function ($product) {
    $shop = $product instanceof \WC_Product ? (int) $product->get_meta(META_SHOP) : 0;
    if (!internal() && $shop) {
        journal('hors_interface_stock', ['produit' => $product->get_name(), 'stock' => $product->get_stock_quantity()], $shop, 'produit', $product->get_id());
    }
});

add_action('woocommerce_order_status_changed', function ($id, $from, $to, $order = null) {
    $shop = $order instanceof \WC_Order ? (int) $order->get_meta(META_SHOP) : 0;
    if (!internal() && $shop) {
        journal('hors_interface_vente', ['numero' => $order->get_order_number(), 'statut' => [$from, $to]], $shop, 'vente', (int) $id);
    }
}, 10, 4);

/* Affichage */

function details_text($details): string {
    if (!is_array($details) || !$details) {
        return '';
    }
    $parts = [];
    foreach ($details as $key => $value) {
        $label = FIELD_LABELS[$key] ?? (is_int($key) ? '' : $key);
        if (is_array($value) && array_keys($value) === [0, 1] && !is_array($value[0]) && !is_array($value[1])) {
            $text = detail_value($value[0]) . ' → ' . detail_value($value[1]);
        } elseif (is_array($value)) {
            $text = implode(', ', array_map(static fn ($item) => is_array($item) ? implode(' ', array_map('strval', $item)) : (string) $item, $value));
        } else {
            $text = detail_value($value);
        }
        $parts[] = ($label !== '' ? $label . ' : ' : '') . $text;
    }
    return implode(' · ', $parts);
}

function detail_value($value): string {
    if ($value === null || $value === '') {
        return 'vide';
    }
    if (is_bool($value)) {
        return $value ? 'oui' : 'non';
    }
    return (string) $value;
}

/** Filtres du journal, communs à l'affichage et à l'export. Un compte boutique ne voit que sa boutique. */
function journal_filters(): array {
    $shop = is_admin_user() ? absint(input($_GET, 'boutique')) : user_shop_id();
    $action = input($_GET, 'type_action');
    $from = input($_GET, 'du');
    $to = input($_GET, 'au');
    return [
        'boutique' => $shop,
        'type_action' => isset(ACTIONS[$action]) ? $action : '',
        'du' => valid_date($from) ? $from : '',
        'au' => valid_date($to) ? $to : '',
    ];
}

function journal_where(array $filters): array {
    global $wpdb;
    $where = ['1=1'];
    if ($filters['boutique']) {
        $where[] = $wpdb->prepare('boutique_id = %d', $filters['boutique']);
    }
    if ($filters['type_action']) {
        $where[] = $wpdb->prepare('action = %s', $filters['type_action']);
    }
    if ($filters['du']) {
        $where[] = $wpdb->prepare('cree_le >= %s', get_gmt_from_date($filters['du'] . ' 00:00:00'));
    }
    if ($filters['au']) {
        $where[] = $wpdb->prepare('cree_le <= %s', get_gmt_from_date($filters['au'] . ' 23:59:59'));
    }
    return $where;
}

function journal_rows(array $filters, int $limit, int $offset = 0): array {
    global $wpdb;
    $sql = 'SELECT * FROM ' . table('journal') . ' WHERE ' . implode(' AND ', journal_where($filters)) . ' ORDER BY id DESC';
    if ($limit > 0) {
        $sql .= $wpdb->prepare(' LIMIT %d OFFSET %d', $limit, $offset);
    }
    return $wpdb->get_results($sql, ARRAY_A) ?: [];
}

function journal_count(array $filters): int {
    global $wpdb;
    return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . table('journal') . ' WHERE ' . implode(' AND ', journal_where($filters)));
}

function journal_table(array $rows, bool $show_shop): void {
    if (!$rows) {
        echo '<p class="ibp-empty">Aucune action enregistrée.</p>';
        return;
    }
    echo '<div class="ibp-table"><table><thead><tr><th>Date</th><th>Par</th>';
    if ($show_shop) {
        echo '<th>Boutique</th>';
    }
    echo '<th>Action</th><th>Détails</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $who = $row['utilisateur'] !== '' ? $row['utilisateur'] : 'Visiteur';
        $role = ['admin' => 'Admin', 'boutique' => 'Boutique'][$row['role']] ?? '';
        echo '<tr><td>' . esc_html(get_date_from_gmt($row['cree_le'], 'd/m/Y H:i:s')) . '</td>';
        echo '<td><strong>' . esc_html($who) . '</strong>' . ($role ? '<small class="ibp-muted"> ' . esc_html($role) . '</small>' : '') . '</td>';
        if ($show_shop) {
            echo '<td>' . esc_html($row['boutique_id'] ? shop_name((int) $row['boutique_id']) : '—') . '</td>';
        }
        $label = ACTIONS[$row['action']] ?? $row['action'];
        $tone = strpos($row['action'], 'hors_interface') === 0 || in_array($row['action'], ['connexion_echouee', 'vente_annulee', 'mouvement_supprime', 'boutique_supprimee', 'produit_supprime', 'compte_retire'], true) ? ' ibp-alert' : '';
        echo '<td><span class="ibp-pill' . $tone . '">' . esc_html($label) . '</span></td>';
        echo '<td class="ibp-details">' . esc_html(details_text(json_decode($row['details'], true))) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function journal_page(): void {
    $filters = journal_filters();
    if (is_admin_user() && !isset($_GET['boutique'])) {
        $filters['boutique'] = current_shop_id();
    }
    $page = max(1, absint(input($_GET, 'numero')));
    $per_page = 50;
    $total = journal_count($filters);
    ?>
    <div class="ibp-toolbar">
        <form method="get" action="<?php echo esc_url(home_url('/')); ?>">
            <input type="hidden" name="physique" value="1">
            <input type="hidden" name="vue" value="journal">
            <?php if (is_admin_user()) : ?>
                <label>Boutique
                    <select name="boutique">
                        <option value="0">Toutes</option>
                        <?php foreach (shops(true) as $shop) : ?>
                            <option value="<?php echo esc_attr($shop['id']); ?>" <?php selected($filters['boutique'], (int) $shop['id']); ?>><?php echo esc_html($shop['nom']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <label>Action
                <select name="type_action">
                    <option value="">Toutes</option>
                    <?php foreach (ACTIONS as $key => $label) : ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($filters['type_action'], $key); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Du <input type="date" name="du" value="<?php echo esc_attr($filters['du']); ?>"></label>
            <label>Au <input type="date" name="au" value="<?php echo esc_attr($filters['au']); ?>"></label>
            <button class="ibp-button">Filtrer</button>
        </form>
        <?php if (is_admin_user()) {
            button('Exporter en CSV', wp_nonce_url(add_query_arg(['action' => 'ibp_journal_csv'] + array_filter($filters), admin_url('admin-post.php')), 'ibp-journal-csv'));
        } ?>
    </div>
    <p class="ibp-muted"><?php echo esc_html(sprintf(_n('%s action enregistrée', '%s actions enregistrées', $total), number_format_i18n($total))); ?>. Le journal ne peut être ni modifié ni effacé depuis l’interface.</p>
    <?php
    journal_table(journal_rows($filters, $per_page, ($page - 1) * $per_page), is_admin_user() && !$filters['boutique']);
    pagination('journal', (int) ceil($total / $per_page), $filters);
}

add_action('admin_post_ibp_journal_csv', function () {
    check_admin_referer('ibp-journal-csv');
    if (!is_admin_user()) {
        wp_die('Accès indisponible.', '', ['response' => 403]);
    }
    $filters = journal_filters();
    journal('journal_exporte', ['filtres' => array_filter($filters)], $filters['boutique']);
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="journal-boutiques-' . today() . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Date', 'Utilisateur', 'Rôle', 'Boutique', 'Action', 'Objet', 'Détails', 'Adresse IP'], ';');
    foreach (journal_rows($filters, 0) as $row) {
        fputcsv($out, [
            get_date_from_gmt($row['cree_le'], 'Y-m-d H:i:s'),
            $row['utilisateur'],
            $row['role'],
            $row['boutique_id'] ? shop_name((int) $row['boutique_id']) : '',
            ACTIONS[$row['action']] ?? $row['action'],
            $row['objet_type'] . ($row['objet_id'] ? ' #' . $row['objet_id'] : ''),
            details_text(json_decode($row['details'], true)),
            $row['ip'],
        ], ';');
    }
    fclose($out);
    exit;
});
