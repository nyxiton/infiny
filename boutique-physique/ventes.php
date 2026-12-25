<?php

namespace Infiny\Physique;

defined('ABSPATH') || exit;

const META_KIND = '_ibp_encaissement';
const SALE_KINDS = [
    'sur_place' => 'Payée sur place',
    'boutique' => 'Récupération (payée à la boutique)',
];
const SALE_KIND_HINTS = [
    'sur_place' => 'Le client paie au local. Le local garde l’argent et le doit à la boutique, commission déduite.',
    'boutique' => 'Le client a déjà payé la boutique et vient récupérer son article. Le stock baisse ; la commission éventuelle est due par la boutique au local.',
];

function sale_kind(\WC_Order $order): string {
    return $order->get_meta(META_KIND) === 'boutique' ? 'boutique' : 'sur_place';
}

/**
 * Chiffres d'une vente terminée. « solde » est ce que le local doit à la boutique pour cette vente
 * (négatif quand c'est la boutique qui doit la commission au local).
 */
function sale_figures(\WC_Order $order): array {
    $completed = $order->has_status('completed');
    $total = $completed ? (float) $order->get_total() : 0.0;
    $rate = (float) $order->get_meta(META_RATE);
    $commission = round($total * $rate / 100, wc_get_price_decimals());
    $collected = sale_kind($order) === 'sur_place' ? $total : 0.0;
    return [
        'total' => $total,
        'taux' => $rate,
        'commission' => $commission,
        'encaisse' => $collected,
        'solde' => $collected - $commission,
    ];
}

/** Ventes d'une boutique (0 = toutes) entre deux dates incluses, au format Y-m-d. */
function shop_sales(int $shop, string $from = '', string $to = '', array $statuses = ['wc-completed']): array {
    $args = [
        'limit' => -1,
        'type' => 'shop_order',
        'status' => $statuses,
        'orderby' => 'date',
        'order' => 'DESC',
        'meta_query' => [$shop ? ['key' => META_SHOP, 'value' => (string) $shop] : ['key' => META_SHOP, 'compare' => 'EXISTS']],
    ];
    if ($from !== '' || $to !== '') {
        $args['date_created'] = ($from ?: '2000-01-01') . '...' . ($to ?: '2999-12-31');
    }
    return array_values(array_filter(wc_get_orders($args), static fn ($order) => $order instanceof \WC_Order));
}

function sales_totals(array $orders): array {
    $totals = ['nombre' => 0, 'total' => 0.0, 'commission' => 0.0, 'encaisse' => 0.0, 'solde' => 0.0, 'recuperations' => 0];
    foreach ($orders as $order) {
        if (!$order->has_status('completed')) {
            continue;
        }
        $figures = sale_figures($order);
        $totals['nombre']++;
        $totals['recuperations'] += sale_kind($order) === 'boutique' ? 1 : 0;
        foreach (['total', 'commission', 'encaisse', 'solde'] as $key) {
            $totals[$key] += $figures[$key];
        }
    }
    return $totals;
}

/** Vente d'une boutique, si l'utilisateur connecté a le droit de la voir. */
function shop_sale(int $id): ?\WC_Order {
    $order = $id ? wc_get_order($id) : null;
    if (!$order instanceof \WC_Order) {
        return null;
    }
    $shop = (int) $order->get_meta(META_SHOP);
    return $shop && (is_admin_user() || $shop === user_shop_id()) ? $order : null;
}

function sale_status(\WC_Order $order): string {
    if ($order->has_status('completed')) {
        return '<span class="ibp-pill ibp-ok">Terminée</span>';
    }
    if ($order->has_status('cancelled')) {
        return '<span class="ibp-pill ibp-alert">Annulée</span>';
    }
    return '<span class="ibp-pill">' . esc_html(wc_get_order_status_name($order->get_status())) . '</span>';
}

function sale_payment(\WC_Order $order): string {
    return sale_kind($order) === 'boutique' ? 'Payée à la boutique' : ($order->get_payment_method_title() ?: '—');
}

function sales_page(int $id): void {
    if ($id) {
        sale_detail(shop_sale($id));
        return;
    }
    $shop = current_shop_id();
    if (input($_GET, 'nouveau') === '1') {
        if (!is_admin_user()) {
            echo '<p class="ibp-empty">Seul l’administrateur du local enregistre les ventes.</p>';
        } elseif (!$shop) {
            choose_shop_notice('enregistrer une vente');
        } else {
            sale_form(shop($shop));
        }
        return;
    }
    $month = input($_GET, 'mois');
    $month = valid_month($month) ? $month : current_datetime()->format('Y-m');
    $start = new \DateTimeImmutable($month . '-01', wp_timezone());
    $orders = shop_sales($shop, $start->format('Y-m-d'), $start->modify('last day of this month')->format('Y-m-d'), ['wc-completed', 'wc-cancelled']);
    $totals = sales_totals($orders);
    ?>
    <div class="ibp-toolbar">
        <form method="get" action="<?php echo esc_url(home_url('/')); ?>">
            <input type="hidden" name="physique" value="1">
            <input type="hidden" name="vue" value="ventes">
            <label>Mois <input type="month" name="mois" value="<?php echo esc_attr($month); ?>"></label>
            <button class="ibp-button">Afficher</button>
        </form>
        <?php if (is_admin_user() && $shop) {
            button('Nouvelle vente', url('ventes', ['nouveau' => 1]), true);
        } ?>
    </div>
    <div class="ibp-cards">
        <?php
        card('Ventes de ' . month_label($month), money($totals['total']), sprintf('%d vente(s), dont %d récupération(s)', $totals['nombre'], $totals['recuperations']));
        card('Encaissé par le local', money($totals['encaisse']), 'Ventes payées sur place');
        card('Commission du local', money($totals['commission']));
        card($totals['solde'] < 0 ? 'Dû par la boutique' : 'Dû à la boutique', money(abs($totals['solde'])), 'Pour ce mois, avant versements');
        ?>
    </div>
    <?php
    if (!$orders) {
        echo '<p class="ibp-empty">Aucune vente ce mois-ci.</p>';
        return;
    }
    echo '<div class="ibp-table"><table><thead><tr><th>Vente</th><th>Date</th>';
    if (!$shop) {
        echo '<th>Boutique</th>';
    }
    echo '<th>Type</th><th>Articles</th><th>Paiement</th><th>Total</th><th>Statut</th></tr></thead><tbody>';
    foreach ($orders as $order) {
        $date = $order->get_date_created();
        echo '<tr><td>';
        button('#' . $order->get_order_number(), url('ventes', ['id' => $order->get_id()]));
        echo '</td><td>' . esc_html($date ? wc_format_datetime($date, 'd/m/Y H:i') : '—') . '</td>';
        if (!$shop) {
            echo '<td>' . esc_html(shop_name((int) $order->get_meta(META_SHOP))) . '</td>';
        }
        echo '<td>' . esc_html(sale_kind($order) === 'boutique' ? 'Récupération' : 'Sur place') . '</td>';
        echo '<td>' . esc_html($order->get_item_count()) . '</td>';
        echo '<td>' . esc_html(sale_payment($order)) . '</td>';
        echo '<td>' . money($order->get_total()) . '</td><td>' . sale_status($order) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function sale_form(array $shop): void {
    [$products] = shop_products((int) $shop['id']);
    $products = array_filter($products, static fn ($product) => $product->is_type('simple') && $product->get_regular_price() !== '' &&
        (!$product->managing_stock() || (int) $product->get_stock_quantity() > 0));
    echo '<div class="ibp-toolbar">';
    button('Retour aux ventes', url('ventes'));
    echo '</div>';
    if (!$products) {
        echo '<p class="ibp-empty">Aucun produit en stock pour ' . esc_html($shop['nom']) . '.</p>';
        button('Voir les produits', url('produits'));
        return;
    }
    $rate = $shop['commission_active'] ? (float) $shop['commission_taux'] : 0;
    ?>
    <form class="ibp-panel ibp-sale" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
        data-ibp-sale data-currency="<?php echo esc_attr(get_woocommerce_currency_symbol()); ?>" data-rate="<?php echo esc_attr($rate); ?>">
        <h2>Vente pour <?php echo esc_html($shop['nom']); ?></h2>
        <input type="hidden" name="action" value="ibp_vente">
        <input type="hidden" name="boutique" value="<?php echo esc_attr($shop['id']); ?>">
        <?php wp_nonce_field('ibp-vente-' . $shop['id']); ?>

        <fieldset class="ibp-kinds">
            <legend>Type de vente</legend>
            <?php foreach (SALE_KINDS as $key => $label) : ?>
                <label class="ibp-kind">
                    <input type="radio" name="encaissement" value="<?php echo esc_attr($key); ?>" required <?php checked($key, 'sur_place'); ?>>
                    <span><strong><?php echo esc_html($label); ?></strong><small><?php echo esc_html(SALE_KIND_HINTS[$key]); ?></small></span>
                </label>
            <?php endforeach; ?>
        </fieldset>

        <label class="ibp-filter">Filtrer les produits <input type="search" data-ibp-filter placeholder="Nom ou référence"></label>
        <div class="ibp-table"><table><thead><tr><th>Produit</th><th>Prix</th><th>Stock</th><th>Quantité</th></tr></thead><tbody>
            <?php foreach ($products as $product) : ?>
                <tr data-ibp-row="<?php echo esc_attr(mb_strtolower($product->get_name() . ' ' . $product->get_sku())); ?>">
                    <td><strong><?php echo esc_html($product->get_name()); ?></strong><?php if ($product->get_sku()) : ?> <small class="ibp-muted"><?php echo esc_html($product->get_sku()); ?></small><?php endif; ?></td>
                    <td><?php echo money($product->get_regular_price()); ?></td>
                    <td><?php echo stock_pill($product); ?></td>
                    <td><input class="ibp-qty" type="number" min="0" step="1" name="quantite[<?php echo esc_attr($product->get_id()); ?>]" value="0"
                        <?php if ($product->managing_stock()) : ?>max="<?php echo esc_attr((int) $product->get_stock_quantity()); ?>"<?php endif; ?>
                        data-price="<?php echo esc_attr($product->get_regular_price()); ?>" aria-label="Quantité de <?php echo esc_attr($product->get_name()); ?>"></td>
                </tr>
            <?php endforeach; ?>
        </tbody></table></div>

        <div class="ibp-fields">
            <label>Date de la vente <input type="date" name="date_vente" required max="<?php echo esc_attr(today()); ?>" value="<?php echo esc_attr(today()); ?>"></label>
            <label data-ibp-payment>Paiement
                <select name="paiement">
                    <?php foreach (PAYMENTS as $key => $label) : ?>
                        <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Nom du client <input name="client" maxlength="120"></label>
            <label>Téléphone du client <input name="client_telephone" type="tel" maxlength="40"></label>
        </div>
        <label class="ibp-wide">Note <input name="note" maxlength="255"></label>
        <p class="ibp-sale-total" data-ibp-total aria-live="polite"></p>
        <button class="ibp-button ibp-primary">Enregistrer la vente</button>
    </form>
    <?php
}

add_action('admin_post_ibp_vente', function () {
    $shop_id = absint(input($_POST, 'boutique'));
    guard('ibp-vente-' . $shop_id, true);
    $shop = shop($shop_id);
    $destination = url('ventes', ['nouveau' => 1]);
    if (!$shop || $shop['statut'] !== 'active') {
        finish(url('ventes'), 'Cette boutique n’est pas active.');
    }
    if ($shop_id !== current_shop_id()) {
        finish($destination, 'La boutique choisie a changé. Vérifiez la boutique en haut de la page avant de réessayer.');
    }
    $kind = input($_POST, 'encaissement');
    $payment = input($_POST, 'paiement');
    $date = input($_POST, 'date_vente');
    if (!isset(SALE_KINDS[$kind]) || ($kind === 'sur_place' && !isset(PAYMENTS[$payment]))) {
        finish($destination, 'Choisissez le type de vente et le moyen de paiement.');
    }
    if (!valid_date($date) || $date > today()) {
        finish($destination, 'Choisissez une date de vente valide, aujourd’hui ou avant.');
    }
    $lines = [];
    foreach ((array) ($_POST['quantite'] ?? []) as $product_id => $quantity) {
        $quantity = filter_var(wp_unslash($quantity), FILTER_VALIDATE_INT);
        if (!$quantity) {
            continue;
        }
        $product = wc_get_product(absint($product_id));
        if ($quantity < 0 || !$product instanceof \WC_Product || (int) $product->get_meta(META_SHOP) !== $shop_id || get_post_status($product->get_id()) === 'trash') {
            finish($destination, 'Un produit ne correspond pas à cette boutique.');
        }
        if ($product->managing_stock() && $quantity > (int) $product->get_stock_quantity()) {
            finish($destination, sprintf('Stock insuffisant pour %s : %d disponible(s).', $product->get_name(), (int) $product->get_stock_quantity()));
        }
        $lines[] = [$product, $quantity];
    }
    if (!$lines) {
        finish($destination, 'Saisissez la quantité d’au moins un produit.');
    }

    internal(true);
    $order = wc_create_order(['created_via' => CREATED_VIA]);
    if (is_wp_error($order)) {
        internal(false);
        finish($destination, 'La vente n’a pas pu être créée.');
    }
    foreach ($lines as [$product, $quantity]) {
        $order->add_product($product, $quantity);
    }
    $client = mb_substr(input($_POST, 'client'), 0, 120);
    $phone = mb_substr(input($_POST, 'client_telephone'), 0, 40);
    $note = mb_substr(input($_POST, 'note'), 0, 255);
    $order->set_billing_first_name($client);
    $order->set_billing_phone($phone);
    if ($kind === 'sur_place') {
        $order->set_payment_method($payment);
        $order->set_payment_method_title(PAYMENTS[$payment]);
    } else {
        $order->set_payment_method('boutique');
        $order->set_payment_method_title('Payée à la boutique');
    }
    $time = $date === today() ? current_datetime()->format('H:i:s') : '12:00:00';
    $timestamp = (new \DateTimeImmutable($date . ' ' . $time, wp_timezone()))->getTimestamp();
    $order->set_date_created($timestamp);
    $order->set_date_paid($timestamp);
    $rate = $shop['commission_active'] ? (float) $shop['commission_taux'] : 0.0;
    $order->update_meta_data(META_SHOP, (string) $shop_id);
    $order->update_meta_data(META_KIND, $kind);
    $order->update_meta_data(META_RATE, wc_format_decimal($rate, 2));
    $order->update_meta_data(META_AUTHOR, get_current_user_id());
    $order->calculate_totals(false);
    $order->save();
    if ($note !== '') {
        $order->add_order_note($note, 0, true);
    }
    // Le passage à « terminée » fait baisser le stock par WooCommerce.
    $order->update_status('completed', 'Vente enregistrée dans la gestion multi boutique physique.');
    internal(false);

    $figures = sale_figures($order);
    journal('vente_creee', [
        'numero' => $order->get_order_number(),
        'type' => SALE_KINDS[$kind],
        'total' => $figures['total'],
        'commission' => $figures['commission'],
        'paiement' => sale_payment($order),
        'date' => $date,
        'client' => trim($client . ' ' . $phone),
        'lignes' => array_map(static fn ($line) => [$line[1] . ' ×', $line[0]->get_name()], $lines),
    ], $shop_id, 'vente', $order->get_id());
    finish(url('ventes', ['id' => $order->get_id()]));
});

function sale_detail(?\WC_Order $order): void {
    echo '<div class="ibp-toolbar">';
    button('Retour aux ventes', url('ventes'));
    if (is_admin_user() && current_shop_id()) {
        button('Nouvelle vente', url('ventes', ['nouveau' => 1]), true);
    }
    echo '</div>';
    if (!$order) {
        echo '<p class="ibp-empty">Vente introuvable.</p>';
        return;
    }
    $figures = sale_figures($order);
    $kind = sale_kind($order);
    $date = $order->get_date_created();
    $author = get_userdata((int) $order->get_meta(META_AUTHOR));
    $client = trim($order->get_billing_first_name() . ' ' . $order->get_billing_phone());
    ?>
    <section class="ibp-panel">
        <h2>Vente #<?php echo esc_html($order->get_order_number()); ?> <?php echo sale_status($order); ?></h2>
        <dl class="ibp-facts">
            <div><dt>Boutique</dt><dd><?php echo esc_html(shop_name((int) $order->get_meta(META_SHOP))); ?></dd></div>
            <div><dt>Date</dt><dd><?php echo esc_html($date ? wc_format_datetime($date, 'd/m/Y H:i') : '—'); ?></dd></div>
            <div><dt>Type</dt><dd><?php echo esc_html(SALE_KINDS[$kind]); ?></dd></div>
            <div><dt>Paiement</dt><dd><?php echo esc_html(sale_payment($order)); ?></dd></div>
            <div><dt>Client</dt><dd><?php echo esc_html($client ?: '—'); ?></dd></div>
            <div><dt>Enregistrée par</dt><dd><?php echo esc_html($author ? $author->user_login : '—'); ?></dd></div>
        </dl>
        <div class="ibp-table"><table><thead><tr><th>Produit</th><th>Quantité</th><th>Montant</th></tr></thead><tbody>
            <?php foreach ($order->get_items() as $item) : ?>
                <tr><td><?php echo esc_html($item->get_name()); ?></td><td><?php echo esc_html($item->get_quantity()); ?></td><td><?php echo money($order->get_line_total($item, true)); ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <dl class="ibp-facts">
            <div><dt>Total</dt><dd><?php echo money($order->get_total()); ?></dd></div>
            <div><dt>Commission (<?php echo esc_html(wc_format_localized_decimal(wc_format_decimal($figures['taux'], 2, true))); ?> %)</dt><dd><?php echo money($figures['commission']); ?></dd></div>
            <div><dt>Encaissé par le local</dt><dd><?php echo money($figures['encaisse']); ?></dd></div>
            <div><dt><?php echo $figures['solde'] < 0 ? 'Dû par la boutique' : 'Dû à la boutique'; ?></dt><dd><?php echo money(abs($figures['solde'])); ?></dd></div>
        </dl>
        <?php foreach (wc_get_order_notes(['order_id' => $order->get_id(), 'type' => 'customer']) as $note) : ?>
            <p class="ibp-muted">Note : <?php echo esc_html(wp_strip_all_tags($note->content)); ?></p>
        <?php endforeach; ?>
    </section>
    <?php if (is_admin_user() && $order->has_status('completed')) : ?>
        <form class="ibp-panel ibp-panel-danger" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-ibp-confirm="Annuler cette vente ? Le stock des produits sera remis.">
            <h2>Annuler la vente</h2>
            <p class="ibp-muted">Le stock est remis automatiquement et la vente ne compte plus dans les montants. L’annulation reste visible dans le journal.</p>
            <input type="hidden" name="action" value="ibp_vente_annuler">
            <input type="hidden" name="id" value="<?php echo esc_attr($order->get_id()); ?>">
            <?php wp_nonce_field('ibp-vente-annuler-' . $order->get_id()); ?>
            <label class="ibp-wide">Motif de l’annulation <input name="motif" required maxlength="255"></label>
            <button class="ibp-button ibp-danger">Annuler la vente</button>
        </form>
    <?php endif;
}

add_action('admin_post_ibp_vente_annuler', function () {
    $id = absint(input($_POST, 'id'));
    guard('ibp-vente-annuler-' . $id, true);
    $order = shop_sale($id);
    $reason = mb_substr(input($_POST, 'motif'), 0, 255);
    if (!$order || !$order->has_status('completed')) {
        finish(url('ventes'), 'Cette vente ne peut pas être annulée.');
    }
    if ($reason === '') {
        finish(url('ventes', ['id' => $id]), 'Indiquez le motif de l’annulation.');
    }
    $figures = sale_figures($order);
    internal(true);
    $order->update_status('cancelled', 'Vente annulée : ' . $reason);
    internal(false);
    journal('vente_annulee', ['numero' => $order->get_order_number(), 'total' => $figures['total'], 'motif' => $reason], (int) $order->get_meta(META_SHOP), 'vente', $id);
    finish(url('ventes', ['id' => $id]));
});
