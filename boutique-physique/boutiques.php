<?php

namespace Infiny\Physique;

defined('ABSPATH') || exit;

const SHOP_FIELDS = ['nom', 'contact', 'telephone', 'email', 'commission_active', 'commission_taux', 'loyer_actif', 'loyer_montant', 'loyer_debut', 'source_url', 'source_cle'];

function shop(int $id): ?array {
    global $wpdb;
    static $cache = [];
    if ($id <= 0) {
        return null;
    }
    if (!array_key_exists($id, $cache)) {
        $cache[$id] = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . table('boutiques') . ' WHERE id = %d', $id), ARRAY_A) ?: null;
    }
    return $cache[$id];
}

function shops(bool $with_archived = false): array {
    global $wpdb;
    return $wpdb->get_results('SELECT * FROM ' . table('boutiques') . ($with_archived ? '' : " WHERE statut = 'active'") . ' ORDER BY statut = \'active\' DESC, nom ASC', ARRAY_A) ?: [];
}

function shop_name(int $id): string {
    $shop = shop($id);
    return $shop ? $shop['nom'] : ($id ? 'Boutique #' . $id : 'Toutes les boutiques');
}

function shop_accounts(int $id): array {
    return get_users(['role' => ROLE, 'meta_key' => USER_SHOP, 'meta_value' => $id, 'orderby' => 'login']);
}

/** État lisible d'une boutique, pour comparer avant et après une modification. */
function shop_state(?array $shop): array {
    $state = [];
    foreach (SHOP_FIELDS as $field) {
        $value = $shop[$field] ?? '';
        if (in_array($field, ['commission_active', 'loyer_actif'], true)) {
            $value = $value ? 'oui' : 'non';
        } elseif (in_array($field, ['commission_taux', 'loyer_montant'], true)) {
            $value = $value === '' ? '' : wc_format_decimal($value, 2, true);
        } elseif ($field === 'source_cle') {
            $value = $value === '' ? '' : '…' . substr($value, -4);
        } elseif ($field === 'loyer_debut') {
            $value = $value ? substr($value, 0, 7) : '';
        }
        $state[$field] = $value;
    }
    return $state;
}

function money_options(array $shop): string {
    $options = [];
    if ($shop['commission_active']) {
        $options[] = 'Commission ' . wc_format_localized_decimal(wc_format_decimal($shop['commission_taux'], 2, true)) . ' %';
    }
    if ($shop['loyer_actif']) {
        $options[] = 'Loyer ' . wp_strip_all_tags(wc_price($shop['loyer_montant'])) . ' / mois';
    }
    return $options ? implode(' · ', $options) : 'Versements seulement';
}

function shops_page(int $id): void {
    if (!is_admin_user()) {
        echo '<p class="ibp-empty">Page réservée à l’administrateur.</p>';
        return;
    }
    $shop = shop($id);
    if ($id && !$shop) {
        echo '<p class="ibp-empty">Boutique introuvable.</p>';
        return;
    }
    if ($shop || input($_GET, 'nouveau') === '1') {
        echo '<div class="ibp-toolbar">';
        button('Retour aux boutiques', url('boutiques'));
        if ($shop && $shop['statut'] === 'active') {
            button('Travailler sur cette boutique', switch_url($id), true);
        }
        echo '</div>';
        shop_form($shop);
        if ($shop) {
            shop_accounts_panel($shop);
            shop_status_panel($shop);
        }
        return;
    }

    $archived = input($_GET, 'archivees') === '1';
    echo '<div class="ibp-toolbar">';
    button('Ajouter une boutique', url('boutiques', ['nouveau' => 1]), true);
    button($archived ? 'Masquer les boutiques retirées' : 'Voir aussi les boutiques retirées', url('boutiques', $archived ? [] : ['archivees' => 1]));
    echo '</div>';
    $list = shops($archived);
    if (!$list) {
        echo '<p class="ibp-empty">Aucune boutique pour le moment. Ajoutez la première boutique qui loue un espace dans le local.</p>';
        return;
    }
    echo '<div class="ibp-table"><table><thead><tr><th>Boutique</th><th>Contact</th><th>Argent</th><th>Comptes</th><th>Statut</th><th>Action</th></tr></thead><tbody>';
    foreach ($list as $row) {
        $active = $row['statut'] === 'active';
        echo '<tr><td><strong>' . esc_html($row['nom']) . '</strong>' . (shop_source($row) ? ' <span class="ibp-pill">boutique-admin</span>' : '') . '</td>';
        echo '<td>' . esc_html(trim($row['contact'] . ' ' . $row['telephone']) ?: '—') . '</td>';
        echo '<td>' . esc_html(money_options($row)) . '</td>';
        echo '<td>' . esc_html(count(shop_accounts((int) $row['id']))) . '</td>';
        echo '<td><span class="ibp-pill' . ($active ? ' ibp-ok' : ' ibp-alert') . '">' . ($active ? 'Active' : 'Retirée') . '</span></td><td>';
        button('Modifier', url('boutiques', ['id' => $row['id']]));
        if ($active) {
            echo ' ';
            button('Choisir', switch_url((int) $row['id']));
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function shop_form(?array $shop): void {
    $id = (int) ($shop['id'] ?? 0);
    $value = static fn (string $key) => $shop[$key] ?? '';
    ?>
    <form class="ibp-panel" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <h2><?php echo $id ? 'Informations de la boutique' : 'Nouvelle boutique'; ?></h2>
        <input type="hidden" name="action" value="ibp_boutique">
        <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
        <?php wp_nonce_field('ibp-boutique-' . $id); ?>
        <div class="ibp-fields">
            <label>Nom de la boutique <input name="nom" required maxlength="120" value="<?php echo esc_attr($value('nom')); ?>"></label>
            <label>Personne de contact <input name="contact" maxlength="120" value="<?php echo esc_attr($value('contact')); ?>"></label>
            <label>Téléphone <input name="telephone" type="tel" maxlength="40" value="<?php echo esc_attr($value('telephone')); ?>"></label>
            <label>E-mail <input name="email" type="email" maxlength="120" value="<?php echo esc_attr($value('email')); ?>"></label>
        </div>
        <fieldset class="ibp-options">
            <legend>Argent entre le local et la boutique</legend>
            <p class="ibp-muted">Cochez les options qui s’appliquent à cette boutique. Elles peuvent se combiner. Les versements à la boutique sont toujours suivis.</p>
            <div class="ibp-option">
                <label class="ibp-check"><input type="checkbox" name="commission_active" value="1" <?php checked((bool) $value('commission_active')); ?>> Commission sur les ventes</label>
                <label>Taux (%) <input name="commission_taux" inputmode="decimal" value="<?php echo esc_attr($value('commission_taux') === '' ? '' : wc_format_decimal($value('commission_taux'), 2, true)); ?>"></label>
                <small>Le local garde ce pourcentage sur chaque vente. Pour une récupération payée à la boutique, la commission est due par la boutique.</small>
            </div>
            <div class="ibp-option">
                <label class="ibp-check"><input type="checkbox" name="loyer_actif" value="1" <?php checked((bool) $value('loyer_actif')); ?>> Loyer mensuel fixe</label>
                <label>Montant (<?php echo esc_html(get_woocommerce_currency()); ?>) <input name="loyer_montant" inputmode="decimal" value="<?php echo esc_attr($value('loyer_montant') === '' ? '' : wc_format_decimal($value('loyer_montant'), 2, true)); ?>"></label>
                <label>Premier mois dû <input name="loyer_debut" type="month" value="<?php echo esc_attr($value('loyer_debut') ? substr($value('loyer_debut'), 0, 7) : current_datetime()->format('Y-m')); ?>"></label>
            </div>
        </fieldset>
        <fieldset class="ibp-options">
            <legend>Boutique en ligne boutique-admin</legend>
            <p class="ibp-muted">Si la boutique a aussi son WordPress boutique-admin chez vous, reliez-le pour importer ses produits (nom, référence, prix, description, photo) sans les ressaisir.</p>
            <div class="ibp-option">
                <label class="ibp-check"><input type="checkbox" name="source_active" value="1" <?php checked($value('source_url') !== ''); ?>> Relier son boutique-admin</label>
                <label>Adresse du site <input name="source_url" type="url" placeholder="https://boutique.infiny.mg ou http://wordpress" value="<?php echo esc_attr($value('source_url')); ?>"></label>
                <label>Clé client (ck_…) <input name="source_cle" autocomplete="off" value="<?php echo esc_attr($value('source_cle')); ?>"></label>
                <label>Secret client (cs_…)
                    <input name="source_secret" type="password" autocomplete="new-password" placeholder="<?php echo esc_attr($value('source_secret') !== '' ? 'Enregistré — laisser vide pour le garder' : ''); ?>">
                </label>
                <small>Dans le boutique-admin de la boutique : WooCommerce › Réglages › Avancé › API REST › Ajouter une clé, avec la permission « Lecture ».</small>
            </div>
        </fieldset>
        <button class="ibp-button ibp-primary">Enregistrer la boutique</button>
    </form>
    <?php
}

add_action('admin_post_ibp_boutique', function () {
    $id = absint(input($_POST, 'id'));
    guard('ibp-boutique-' . $id, true);
    $before = $id ? shop($id) : null;
    if ($id && !$before) {
        finish(url('boutiques'), 'Boutique introuvable.');
    }
    $destination = url('boutiques', $id ? ['id' => $id] : ['nouveau' => 1]);
    $data = [
        'nom' => mb_substr(input($_POST, 'nom'), 0, 120),
        'contact' => mb_substr(input($_POST, 'contact'), 0, 120),
        'telephone' => mb_substr(input($_POST, 'telephone'), 0, 40),
        'email' => mb_substr(sanitize_email(input($_POST, 'email')), 0, 120),
        'commission_active' => input($_POST, 'commission_active') === '1' ? 1 : 0,
        'loyer_actif' => input($_POST, 'loyer_actif') === '1' ? 1 : 0,
    ];
    if ($data['nom'] === '') {
        finish($destination, 'Saisissez le nom de la boutique.');
    }
    $rate = input($_POST, 'commission_taux');
    $rate = $rate === '' ? '0' : price($rate);
    if ($rate === null || (float) $rate > 100 || ($data['commission_active'] && (float) $rate <= 0)) {
        finish($destination, 'Saisissez un taux de commission entre 0 et 100, par exemple 10 ou 12,5.');
    }
    $rent = input($_POST, 'loyer_montant');
    $rent = $rent === '' ? '0' : price($rent);
    $start = input($_POST, 'loyer_debut');
    if ($rent === null || ($data['loyer_actif'] && ((float) $rent <= 0 || !valid_month($start)))) {
        finish($destination, 'Saisissez le montant du loyer et le premier mois dû.');
    }
    $data['commission_taux'] = $rate;
    $data['loyer_montant'] = $rent;
    $data['loyer_debut'] = valid_month($start) ? $start . '-01' : null;
    $data['modifie_le'] = current_time('mysql');

    // Liaison boutique-admin : le secret est chiffré, et gardé tel quel si le champ reste vide.
    $secret_changed = false;
    if (input($_POST, 'source_active') === '1') {
        $source = source_url_allowed(untrailingslashit(input($_POST, 'source_url')));
        $key = input($_POST, 'source_cle');
        $secret = input($_POST, 'source_secret');
        $stored = $before['source_secret'] ?? '';
        if ($source === '' || !preg_match('/^ck_[a-f0-9]{20,64}$/D', $key) || ($secret === '' && $stored === '') || ($secret !== '' && !preg_match('/^cs_[a-f0-9]{20,64}$/D', $secret))) {
            finish($destination, 'Pour relier le boutique-admin, saisissez une adresse https (ou http://nom-du-service Docker), une clé ck_… et un secret cs_… valides.');
        }
        $data['source_url'] = $source;
        $data['source_cle'] = $key;
        $data['source_secret'] = $secret !== '' ? encrypt_secret($secret) : $stored;
        $secret_changed = $secret !== '';
    } else {
        $data['source_url'] = '';
        $data['source_cle'] = '';
        $data['source_secret'] = '';
        $secret_changed = ($before['source_secret'] ?? '') !== '';
    }

    global $wpdb;
    if ($id) {
        $saved = $wpdb->update(table('boutiques'), $data, ['id' => $id]) !== false;
        $changes = diff(shop_state($before), shop_state($data));
        if ($secret_changed) {
            $changes['source_secret'] = $data['source_secret'] === '' ? 'retiré' : 'modifié';
        }
        if ($saved && $changes) {
            journal('boutique_modifiee', $changes, $id, 'boutique', $id);
        }
    } else {
        $data['statut'] = 'active';
        $data['cree_le'] = $data['modifie_le'];
        $saved = (bool) $wpdb->insert(table('boutiques'), $data);
        $id = (int) $wpdb->insert_id;
        if ($saved) {
            journal('boutique_creee', shop_state($data), $id, 'boutique', $id);
        }
    }
    if (!$saved) {
        finish($destination, 'La boutique n’a pas pu être enregistrée.');
    }
    finish(url('boutiques', ['id' => $id]));
});

function shop_accounts_panel(array $shop): void {
    $id = (int) $shop['id'];
    $accounts = shop_accounts($id);
    ?>
    <section class="ibp-panel">
        <h2>Comptes de la boutique</h2>
        <p class="ibp-muted">Un compte boutique se connecte pour consulter ses ventes, son argent et son journal. Il peut ajouter et modifier ses produits et son stock. Il ne peut pas enregistrer de vente.</p>
        <?php if ($accounts) : ?>
            <div class="ibp-table"><table><thead><tr><th>Identifiant</th><th>Nom</th><th>E-mail</th><th>Nouveau mot de passe</th><th>Retirer</th></tr></thead><tbody>
                <?php foreach ($accounts as $account) : ?>
                    <tr>
                        <td><strong><?php echo esc_html($account->user_login); ?></strong></td>
                        <td><?php echo esc_html($account->display_name); ?></td>
                        <td><?php echo esc_html($account->user_email); ?></td>
                        <td>
                            <form class="ibp-inline" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="ibp_compte_mot_de_passe">
                                <input type="hidden" name="compte" value="<?php echo esc_attr($account->ID); ?>">
                                <?php wp_nonce_field('ibp-compte-' . $account->ID); ?>
                                <label class="screen-reader-text" for="ibp-pass-<?php echo esc_attr($account->ID); ?>">Nouveau mot de passe</label>
                                <input id="ibp-pass-<?php echo esc_attr($account->ID); ?>" type="password" name="mot_de_passe" minlength="8" autocomplete="new-password" required>
                                <button class="ibp-button">Changer</button>
                            </form>
                        </td>
                        <td>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-ibp-confirm="Retirer le compte <?php echo esc_attr($account->user_login); ?> ? Il ne pourra plus se connecter.">
                                <input type="hidden" name="action" value="ibp_compte_retirer">
                                <input type="hidden" name="compte" value="<?php echo esc_attr($account->ID); ?>">
                                <?php wp_nonce_field('ibp-compte-' . $account->ID); ?>
                                <button class="ibp-button ibp-danger">Retirer</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table></div>
        <?php else : ?>
            <p class="ibp-empty">Aucun compte pour cette boutique.</p>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <h3>Créer un compte</h3>
            <input type="hidden" name="action" value="ibp_compte">
            <input type="hidden" name="boutique" value="<?php echo esc_attr($id); ?>">
            <?php wp_nonce_field('ibp-compte-boutique-' . $id); ?>
            <div class="ibp-fields">
                <label>Identifiant <input name="identifiant" required maxlength="60" autocomplete="off"></label>
                <label>Nom affiché <input name="nom" maxlength="120" value="<?php echo esc_attr($shop['contact'] ?: $shop['nom']); ?>"></label>
                <label>E-mail <input name="email" type="email" required maxlength="120" value="<?php echo esc_attr($shop['email']); ?>"></label>
                <label>Mot de passe <input name="mot_de_passe" type="password" required minlength="8" autocomplete="new-password"></label>
            </div>
            <button class="ibp-button ibp-primary">Créer le compte</button>
        </form>
    </section>
    <?php
}

add_action('admin_post_ibp_compte', function () {
    $shop_id = absint(input($_POST, 'boutique'));
    guard('ibp-compte-boutique-' . $shop_id, true);
    $destination = url('boutiques', ['id' => $shop_id]);
    if (!shop($shop_id)) {
        finish(url('boutiques'), 'Boutique introuvable.');
    }
    $login = sanitize_user(input($_POST, 'identifiant'), true);
    $email = sanitize_email(input($_POST, 'email'));
    $password = isset($_POST['mot_de_passe']) && is_string($_POST['mot_de_passe']) ? wp_unslash($_POST['mot_de_passe']) : '';
    if ($login === '' || !is_email($email) || strlen($password) < 8) {
        finish($destination, 'Saisissez un identifiant, un e-mail valide et un mot de passe d’au moins 8 caractères.');
    }
    if (username_exists($login) || email_exists($email)) {
        finish($destination, 'Cet identifiant ou cet e-mail est déjà utilisé.');
    }
    $user_id = wp_insert_user([
        'user_login' => $login,
        'user_email' => $email,
        'user_pass' => $password,
        'display_name' => input($_POST, 'nom') ?: $login,
        'role' => ROLE,
        'show_admin_bar_front' => 'false',
    ]);
    if (is_wp_error($user_id)) {
        finish($destination, 'Le compte n’a pas pu être créé : ' . $user_id->get_error_message());
    }
    update_user_meta($user_id, USER_SHOP, $shop_id);
    journal('compte_cree', ['identifiant' => $login, 'email' => $email], $shop_id, 'compte', (int) $user_id);
    finish($destination);
});

/** Compte boutique visé par un formulaire, après vérification du jeton. */
function posted_account(): \WP_User {
    $user_id = absint(input($_POST, 'compte'));
    guard('ibp-compte-' . $user_id, true);
    $user = get_userdata($user_id);
    if (!$user || !has_shop_role($user) || user_can($user, 'manage_options')) {
        finish(url('boutiques'), 'Compte introuvable.');
    }
    return $user;
}

add_action('admin_post_ibp_compte_mot_de_passe', function () {
    $user = posted_account();
    $shop_id = (int) get_user_meta($user->ID, USER_SHOP, true);
    $password = isset($_POST['mot_de_passe']) && is_string($_POST['mot_de_passe']) ? wp_unslash($_POST['mot_de_passe']) : '';
    if (strlen($password) < 8) {
        finish(url('boutiques', ['id' => $shop_id]), 'Le mot de passe doit contenir au moins 8 caractères.');
    }
    wp_set_password($password, $user->ID);
    journal('compte_mot_de_passe', ['identifiant' => $user->user_login], $shop_id, 'compte', $user->ID);
    finish(url('boutiques', ['id' => $shop_id]));
});

add_action('admin_post_ibp_compte_retirer', function () {
    $user = posted_account();
    $shop_id = (int) get_user_meta($user->ID, USER_SHOP, true);
    require_once ABSPATH . 'wp-admin/includes/user.php';
    if (!wp_delete_user($user->ID)) {
        finish(url('boutiques', ['id' => $shop_id]), 'Le compte n’a pas pu être retiré.');
    }
    journal('compte_retire', ['identifiant' => $user->user_login, 'email' => $user->user_email], $shop_id, 'compte', $user->ID);
    finish(url('boutiques', ['id' => $shop_id]));
});

function shop_has_history(int $id): bool {
    global $wpdb;
    $products = get_posts(['post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_key' => META_SHOP, 'meta_value' => (string) $id]);
    $orders = wc_get_orders(['limit' => 1, 'return' => 'ids', 'status' => 'any', 'meta_query' => [['key' => META_SHOP, 'value' => (string) $id]]]);
    $moves = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . table('mouvements') . ' WHERE boutique_id = %d', $id));
    return $products || $orders || $moves;
}

function shop_status_panel(array $shop): void {
    $id = (int) $shop['id'];
    $active = $shop['statut'] === 'active';
    $history = shop_has_history($id);
    ?>
    <section class="ibp-panel ibp-panel-danger">
        <h2><?php echo $active ? 'Retirer la boutique' : 'Boutique retirée'; ?></h2>
        <p class="ibp-muted">
            <?php echo $active
                ? 'Une boutique retirée disparaît des choix et ses comptes ne peuvent plus se connecter. Ses ventes, son argent et son journal sont conservés.'
                : 'Cette boutique est retirée. Vous pouvez la réactiver pour lui rendre l’accès.'; ?>
        </p>
        <form class="ibp-inline" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
            data-ibp-confirm="<?php echo esc_attr($active ? 'Retirer ' . $shop['nom'] . ' ?' : 'Réactiver ' . $shop['nom'] . ' ?'); ?>">
            <input type="hidden" name="action" value="ibp_boutique_statut">
            <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
            <input type="hidden" name="statut" value="<?php echo $active ? 'archivee' : 'active'; ?>">
            <?php wp_nonce_field('ibp-boutique-statut-' . $id); ?>
            <button class="ibp-button<?php echo $active ? ' ibp-danger' : ' ibp-primary'; ?>"><?php echo $active ? 'Retirer la boutique' : 'Réactiver la boutique'; ?></button>
        </form>
        <?php if (!$history) : ?>
            <form class="ibp-inline" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-ibp-confirm="Supprimer définitivement <?php echo esc_attr($shop['nom']); ?> ?">
                <input type="hidden" name="action" value="ibp_boutique_statut">
                <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
                <input type="hidden" name="statut" value="supprimer">
                <?php wp_nonce_field('ibp-boutique-statut-' . $id); ?>
                <button class="ibp-button ibp-danger">Supprimer définitivement</button>
                <small>Possible tant que la boutique n’a ni produit, ni vente, ni mouvement d’argent.</small>
            </form>
        <?php endif; ?>
    </section>
    <?php
}

add_action('admin_post_ibp_boutique_statut', function () {
    $id = absint(input($_POST, 'id'));
    guard('ibp-boutique-statut-' . $id, true);
    $shop = shop($id);
    if (!$shop) {
        finish(url('boutiques'), 'Boutique introuvable.');
    }
    global $wpdb;
    $status = input($_POST, 'statut');
    if ($status === 'supprimer') {
        if (shop_has_history($id)) {
            finish(url('boutiques', ['id' => $id]), 'Cette boutique a un historique : retirez-la plutôt que de la supprimer.');
        }
        foreach (shop_accounts($id) as $account) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($account->ID);
            journal('compte_retire', ['identifiant' => $account->user_login, 'email' => $account->user_email], $id, 'compte', $account->ID);
        }
        $wpdb->delete(table('boutiques'), ['id' => $id]);
        journal('boutique_supprimee', shop_state($shop), $id, 'boutique', $id);
        finish(url('boutiques'));
    }
    if (!in_array($status, ['active', 'archivee'], true) || $status === $shop['statut']) {
        finish(url('boutiques', ['id' => $id]));
    }
    $wpdb->update(table('boutiques'), ['statut' => $status, 'modifie_le' => current_time('mysql')], ['id' => $id]);
    journal($status === 'active' ? 'boutique_reactivee' : 'boutique_archivee', ['nom' => $shop['nom']], $id, 'boutique', $id);
    finish(url('boutiques', ['id' => $id]));
});
