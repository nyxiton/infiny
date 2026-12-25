<?php

namespace Infiny\Physique;

defined('ABSPATH') || exit;

const MOVE_TYPES = [
    'reversement' => 'Versement à la boutique',
    'paiement_boutique' => 'Paiement reçu de la boutique',
    'loyer' => 'Loyer',
];
const RENT_DEDUCTED = 'retenue';

function movements(int $shop, string $type = ''): array {
    global $wpdb;
    $sql = $wpdb->prepare('SELECT * FROM ' . table('mouvements') . ' WHERE boutique_id = %d', $shop);
    if ($type !== '') {
        $sql .= $wpdb->prepare(' AND type = %s', $type);
    }
    return $wpdb->get_results($sql . ' ORDER BY date_mouvement DESC, id DESC', ARRAY_A) ?: [];
}

function movement_payment(array $move): string {
    if ($move['paiement'] === RENT_DEDUCTED) {
        return 'Retenu sur le solde';
    }
    return PAYMENTS[$move['paiement']] ?? '—';
}

/** Mois de loyer, du premier mois dû jusqu'au mois en cours, avec ce qui a été payé. */
function rent_months(array $shop, array $rents): array {
    if (!$shop['loyer_actif'] || !$shop['loyer_debut']) {
        return [];
    }
    $paid = [];
    foreach ($rents as $rent) {
        $paid[$rent['mois']] = ($paid[$rent['mois']] ?? 0) + (float) $rent['montant'];
    }
    $months = [];
    $month = new \DateTimeImmutable(substr($shop['loyer_debut'], 0, 7) . '-01', wp_timezone());
    $current = current_datetime()->format('Y-m');
    $due = (float) $shop['loyer_montant'];
    while ($month->format('Y-m') <= $current && count($months) < 240) {
        $key = $month->format('Y-m');
        $months[$key] = ['du' => $due, 'paye' => $paid[$key] ?? 0.0, 'reste' => max(0, $due - ($paid[$key] ?? 0.0))];
        $month = $month->modify('+1 month');
    }
    return array_reverse($months, true);
}

/** Bilan d'argent d'une boutique. « solde » positif : le local doit à la boutique ; négatif : la boutique doit au local. */
function shop_balance(array $shop): array {
    $id = (int) $shop['id'];
    $sales = sales_totals(shop_sales($id));
    $moves = movements($id);
    $sum = static fn (string $type, ?callable $filter = null) => array_sum(array_map(
        static fn ($move) => (float) $move['montant'],
        array_filter($moves, static fn ($move) => $move['type'] === $type && (!$filter || $filter($move)))
    ));
    $paid_out = $sum('reversement');
    $received = $sum('paiement_boutique');
    $rent_deducted = $sum('loyer', static fn ($move) => $move['paiement'] === RENT_DEDUCTED);
    $rent_unpaid = array_sum(array_column(rent_months($shop, array_filter($moves, static fn ($move) => $move['type'] === 'loyer')), 'reste'));
    return [
        'ventes' => $sales,
        'verse' => $paid_out,
        'recu' => $received,
        'loyer_retenu' => $rent_deducted,
        'loyer_impaye' => $rent_unpaid,
        'solde' => round($sales['solde'] - $paid_out + $received - $rent_deducted, wc_get_price_decimals()),
    ];
}

function balance_label(float $balance): string {
    return $balance < 0 ? 'Dû par la boutique au local' : 'Dû à la boutique';
}

function money_page(): void {
    $shop_id = current_shop_id();
    if (!$shop_id) {
        money_overview();
        return;
    }
    $shop = shop($shop_id);
    $balance = shop_balance($shop);
    $admin = is_admin_user();
    $moves = movements($shop_id);
    $by_type = static fn (string $type) => array_values(array_filter($moves, static fn ($move) => $move['type'] === $type));
    ?>
    <div class="ibp-cards">
        <?php
        card(balance_label($balance['solde']), money(abs($balance['solde'])), 'Après versements, paiements et loyers retenus', $balance['solde'] < 0 ? 'warn' : 'accent');
        card('Total versé à la boutique', money($balance['verse']), count($by_type('reversement')) . ' versement(s)');
        card('Commission du local', money($balance['ventes']['commission']), $shop['commission_active'] ? 'Taux actuel ' . wc_format_localized_decimal(wc_format_decimal($shop['commission_taux'], 2, true)) . ' %' : 'Pas de commission');
        if ($shop['loyer_actif']) {
            card('Loyer impayé', money($balance['loyer_impaye']), wp_strip_all_tags(wc_price($shop['loyer_montant'])) . ' par mois', $balance['loyer_impaye'] > 0 ? 'warn' : '');
        }
        ?>
    </div>

    <section class="ibp-panel">
        <h2>Calcul du solde</h2>
        <dl class="ibp-facts ibp-facts-list">
            <div><dt>Ventes payées sur place, encaissées par le local</dt><dd><?php echo money($balance['ventes']['encaisse']); ?></dd></div>
            <div><dt>− Commission du local (toutes ventes)</dt><dd><?php echo money($balance['ventes']['commission']); ?></dd></div>
            <div><dt>− Versements faits à la boutique</dt><dd><?php echo money($balance['verse']); ?></dd></div>
            <div><dt>+ Paiements reçus de la boutique</dt><dd><?php echo money($balance['recu']); ?></dd></div>
            <div><dt>− Loyers retenus sur le solde</dt><dd><?php echo money($balance['loyer_retenu']); ?></dd></div>
            <div class="ibp-facts-total"><dt><?php echo esc_html(balance_label($balance['solde'])); ?></dt><dd><?php echo money(abs($balance['solde'])); ?></dd></div>
        </dl>
        <p class="ibp-muted">Les récupérations payées directement à la boutique ne passent pas par la caisse du local : seule leur commission compte, au profit du local.</p>
    </section>

    <section class="ibp-panel">
        <h2>Versements à la boutique</h2>
        <?php
        if ($admin) {
            movement_form($shop, 'reversement', max(0, $balance['solde']));
        }
        movements_by_month($by_type('reversement'));
        movements_table($by_type('reversement'), $admin);
        ?>
    </section>

    <?php if ($balance['solde'] < 0 || $by_type('paiement_boutique')) : ?>
        <section class="ibp-panel">
            <h2>Paiements reçus de la boutique</h2>
            <p class="ibp-muted">Argent remis au local par la boutique, par exemple la commission sur les récupérations payées à la boutique.</p>
            <?php
            if ($admin) {
                movement_form($shop, 'paiement_boutique', max(0, -$balance['solde']));
            }
            movements_table($by_type('paiement_boutique'), $admin);
            ?>
        </section>
    <?php endif; ?>

    <?php if ($shop['loyer_actif'] || $by_type('loyer')) : ?>
        <section class="ibp-panel">
            <h2>Loyers</h2>
            <?php
            $months = rent_months($shop, $by_type('loyer'));
            if ($admin && $shop['loyer_actif']) {
                movement_form($shop, 'loyer', 0, $months);
            }
            if ($months) {
                echo '<div class="ibp-table"><table><thead><tr><th>Mois</th><th>Dû</th><th>Payé</th><th>Reste</th><th>Statut</th></tr></thead><tbody>';
                foreach ($months as $month => $row) {
                    $paid = $row['reste'] <= 0;
                    echo '<tr><td>' . esc_html(month_label($month)) . '</td><td>' . money($row['du']) . '</td><td>' . money($row['paye']) . '</td><td>' . money($row['reste']) . '</td>';
                    echo '<td><span class="ibp-pill ' . ($paid ? 'ibp-ok' : ($row['paye'] > 0 ? 'ibp-warn' : 'ibp-alert')) . '">' . ($paid ? 'Payé' : ($row['paye'] > 0 ? 'Partiel' : 'Impayé')) . '</span></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '<h3>Paiements de loyer</h3>';
            movements_table($by_type('loyer'), $admin);
            ?>
        </section>
    <?php endif;
}

function money_overview(): void {
    $shops = shops();
    if (!$shops) {
        choose_shop_notice('suivre son argent');
        return;
    }
    echo '<p class="ibp-muted">Choisissez une boutique pour enregistrer un versement, un paiement ou un loyer.</p>';
    echo '<div class="ibp-table"><table><thead><tr><th>Boutique</th><th>Ventes</th><th>Commission</th><th>Versé</th><th>Solde</th><th>Loyer impayé</th><th>Action</th></tr></thead><tbody>';
    foreach ($shops as $shop) {
        $balance = shop_balance($shop);
        echo '<tr><td><strong>' . esc_html($shop['nom']) . '</strong></td>';
        echo '<td>' . money($balance['ventes']['total']) . '</td><td>' . money($balance['ventes']['commission']) . '</td><td>' . money($balance['verse']) . '</td>';
        echo '<td>' . money(abs($balance['solde'])) . '<small class="ibp-muted"> ' . esc_html($balance['solde'] < 0 ? 'dû au local' : 'dû à la boutique') . '</small></td>';
        echo '<td>' . ($shop['loyer_actif'] ? money($balance['loyer_impaye']) : '—') . '</td><td>';
        button('Ouvrir', switch_url((int) $shop['id'], 'argent'));
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function movement_form(array $shop, string $type, float $suggested, array $months = []): void {
    $labels = [
        'reversement' => 'Enregistrer un versement à la boutique',
        'paiement_boutique' => 'Enregistrer un paiement reçu de la boutique',
        'loyer' => 'Enregistrer un paiement de loyer',
    ];
    $unpaid = array_filter($months, static fn ($row) => $row['reste'] > 0);
    $default_month = $unpaid ? array_key_last($unpaid) : current_datetime()->format('Y-m');
    if ($type === 'loyer') {
        $suggested = $unpaid ? $unpaid[$default_month]['reste'] : (float) $shop['loyer_montant'];
    }
    ?>
    <details class="ibp-form-toggle"<?php echo $type === 'reversement' ? ' open' : ''; ?>>
        <summary><?php echo esc_html($labels[$type]); ?></summary>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="ibp_mouvement">
            <input type="hidden" name="type" value="<?php echo esc_attr($type); ?>">
            <input type="hidden" name="boutique" value="<?php echo esc_attr($shop['id']); ?>">
            <?php wp_nonce_field('ibp-mouvement-' . $shop['id']); ?>
            <div class="ibp-fields">
                <?php if ($type === 'loyer') : ?>
                    <label>Mois payé <input type="month" name="mois" required value="<?php echo esc_attr($default_month); ?>"></label>
                <?php endif; ?>
                <label>Montant (<?php echo esc_html(get_woocommerce_currency()); ?>)
                    <input name="montant" inputmode="decimal" required value="<?php echo esc_attr($suggested > 0 ? wc_format_decimal($suggested, wc_get_price_decimals()) : ''); ?>">
                </label>
                <label>Date <input type="date" name="date_mouvement" required max="<?php echo esc_attr(today()); ?>" value="<?php echo esc_attr(today()); ?>"></label>
                <label>Moyen
                    <select name="paiement">
                        <?php foreach (PAYMENTS as $key => $label) : ?>
                            <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                        <?php if ($type === 'loyer') : ?>
                            <option value="<?php echo esc_attr(RENT_DEDUCTED); ?>">Retenu sur le solde dû à la boutique</option>
                        <?php endif; ?>
                    </select>
                </label>
            </div>
            <label class="ibp-wide">Note <input name="note" maxlength="255" placeholder="Référence Mobile Money, personne qui a reçu l’argent…"></label>
            <button class="ibp-button ibp-primary"><?php echo esc_html($labels[$type]); ?></button>
        </form>
    </details>
    <?php
}

function movements_by_month(array $moves): void {
    if (count($moves) < 2) {
        return;
    }
    $months = [];
    foreach ($moves as $move) {
        $month = substr($move['date_mouvement'], 0, 7);
        $months[$month] = ($months[$month] ?? 0) + (float) $move['montant'];
    }
    echo '<div class="ibp-month-chips" aria-label="Total par mois">';
    foreach ($months as $month => $total) {
        echo '<span><small>' . esc_html(month_label($month)) . '</small>' . money($total) . '</span>';
    }
    echo '</div>';
}

function movements_table(array $moves, bool $admin): void {
    if (!$moves) {
        echo '<p class="ibp-empty">Rien d’enregistré pour le moment.</p>';
        return;
    }
    echo '<div class="ibp-table"><table><thead><tr><th>Date</th>' . ($moves[0]['type'] === 'loyer' ? '<th>Mois</th>' : '') . '<th>Montant</th><th>Moyen</th><th>Note</th><th>Saisi par</th>' . ($admin ? '<th>Supprimer</th>' : '') . '</tr></thead><tbody>';
    foreach ($moves as $move) {
        $author = get_userdata((int) $move['auteur_id']);
        echo '<tr><td>' . esc_html(mysql2date('d/m/Y', $move['date_mouvement'])) . '</td>';
        if ($move['type'] === 'loyer') {
            echo '<td>' . esc_html(month_label($move['mois'])) . '</td>';
        }
        echo '<td><strong>' . money($move['montant']) . '</strong></td><td>' . esc_html(movement_payment($move)) . '</td>';
        echo '<td>' . esc_html($move['note'] ?: '—') . '</td><td>' . esc_html($author ? $author->user_login : '—') . '</td>';
        if ($admin) {
            ?>
            <td>
                <form class="ibp-inline" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-ibp-confirm="Supprimer ce mouvement ? La suppression reste visible dans le journal.">
                    <input type="hidden" name="action" value="ibp_mouvement_supprimer">
                    <input type="hidden" name="id" value="<?php echo esc_attr($move['id']); ?>">
                    <?php wp_nonce_field('ibp-mouvement-supprimer-' . $move['id']); ?>
                    <label class="screen-reader-text" for="ibp-motif-<?php echo esc_attr($move['id']); ?>">Motif</label>
                    <input id="ibp-motif-<?php echo esc_attr($move['id']); ?>" name="motif" required maxlength="255" placeholder="Motif">
                    <button class="ibp-button ibp-danger">Supprimer</button>
                </form>
            </td>
            <?php
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

add_action('admin_post_ibp_mouvement', function () {
    $shop_id = absint(input($_POST, 'boutique'));
    guard('ibp-mouvement-' . $shop_id, true);
    $shop = shop($shop_id);
    $destination = url('argent');
    if (!$shop || $shop['statut'] !== 'active' || $shop_id !== current_shop_id()) {
        finish($destination, 'La boutique choisie a changé. Vérifiez la boutique en haut de la page avant de réessayer.');
    }
    $type = input($_POST, 'type');
    $amount = price(input($_POST, 'montant'));
    $date = input($_POST, 'date_mouvement');
    $payment = input($_POST, 'paiement');
    $month = $type === 'loyer' ? input($_POST, 'mois') : '';
    if (!isset(MOVE_TYPES[$type]) || ($type === 'loyer' && !$shop['loyer_actif'])) {
        finish($destination, 'Type de mouvement inconnu.');
    }
    if ($amount === null || (float) $amount <= 0) {
        finish($destination, 'Saisissez un montant positif, par exemple 50000.');
    }
    if (!valid_date($date) || $date > today()) {
        finish($destination, 'Choisissez une date valide, aujourd’hui ou avant.');
    }
    if (!isset(PAYMENTS[$payment]) && !($type === 'loyer' && $payment === RENT_DEDUCTED)) {
        finish($destination, 'Choisissez le moyen de paiement.');
    }
    if ($type === 'loyer' && !valid_month($month)) {
        finish($destination, 'Choisissez le mois de loyer payé.');
    }
    $note = mb_substr(input($_POST, 'note'), 0, 255);
    global $wpdb;
    $saved = $wpdb->insert(table('mouvements'), [
        'boutique_id' => $shop_id,
        'type' => $type,
        'montant' => $amount,
        'date_mouvement' => $date,
        'mois' => $month,
        'paiement' => $payment,
        'note' => $note,
        'auteur_id' => get_current_user_id(),
        'cree_le' => current_time('mysql'),
    ]);
    if (!$saved) {
        finish($destination, 'Le mouvement n’a pas pu être enregistré.');
    }
    $actions = ['reversement' => 'reversement_enregistre', 'paiement_boutique' => 'paiement_boutique', 'loyer' => 'loyer_paye'];
    journal($actions[$type], array_filter([
        'montant' => $amount,
        'date' => $date,
        'mois' => $month,
        'paiement' => movement_payment(['paiement' => $payment]),
        'note' => $note,
    ]), $shop_id, 'mouvement', (int) $wpdb->insert_id);
    finish($destination);
});

add_action('admin_post_ibp_mouvement_supprimer', function () {
    $id = absint(input($_POST, 'id'));
    guard('ibp-mouvement-supprimer-' . $id, true);
    global $wpdb;
    $move = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . table('mouvements') . ' WHERE id = %d', $id), ARRAY_A);
    $reason = mb_substr(input($_POST, 'motif'), 0, 255);
    if (!$move) {
        finish(url('argent'), 'Mouvement introuvable.');
    }
    if ($reason === '') {
        finish(url('argent'), 'Indiquez le motif de la suppression.');
    }
    $wpdb->delete(table('mouvements'), ['id' => $id]);
    journal('mouvement_supprime', array_filter([
        'type' => MOVE_TYPES[$move['type']] ?? $move['type'],
        'montant' => $move['montant'],
        'date' => $move['date_mouvement'],
        'mois' => $move['mois'],
        'paiement' => movement_payment($move),
        'note' => $move['note'],
        'motif' => $reason,
    ]), (int) $move['boutique_id'], 'mouvement', $id);
    finish(url('argent'));
});
