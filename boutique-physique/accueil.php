<?php

namespace Infiny\Physique;

defined('ABSPATH') || exit;

function dashboard(): void {
    $shop_id = current_shop_id();
    if (!$shop_id) {
        dashboard_all();
        return;
    }
    $shop = shop($shop_id);
    $now = current_datetime();
    $today = sales_totals(shop_sales($shop_id, today(), today()));
    $month = sales_totals(shop_sales($shop_id, $now->format('Y-m-01'), today()));
    $balance = shop_balance($shop);
    [$low] = shop_products($shop_id, '', 0, true);
    ?>
    <div class="ibp-toolbar">
        <?php
        if (is_admin_user()) {
            button('Nouvelle vente', url('ventes', ['nouveau' => 1]), true);
        }
        button('Ajouter un produit', url('produits', ['nouveau' => 1]), !is_admin_user());
        ?>
    </div>
    <div class="ibp-cards">
        <?php
        card('Ventes du jour', money($today['total']), sprintf('%d vente(s)', $today['nombre']));
        card('Ventes du mois', money($month['total']), sprintf('%d vente(s), dont %d récupération(s)', $month['nombre'], $month['recuperations']));
        card(balance_label($balance['solde']), money(abs($balance['solde'])), 'Total versé : ' . wp_strip_all_tags(wc_price($balance['verse'])), $balance['solde'] < 0 ? 'warn' : 'accent');
        if ($shop['loyer_actif']) {
            card('Loyer impayé', money($balance['loyer_impaye']), '', $balance['loyer_impaye'] > 0 ? 'warn' : '');
        }
        card('Stock faible', (string) count($low), 'Produits à ' . low_stock_amount() . ' unité(s) ou moins', $low ? 'warn' : '');
        ?>
    </div>
    <div class="ibp-columns">
        <section class="ibp-panel">
            <h2>Dernières ventes</h2>
            <?php
            $recent = array_slice(shop_sales($shop_id, '', '', ['wc-completed', 'wc-cancelled']), 0, 6);
            if (!$recent) {
                echo '<p class="ibp-empty">Aucune vente pour le moment.</p>';
            } else {
                echo '<ul class="ibp-list">';
                foreach ($recent as $order) {
                    $date = $order->get_date_created();
                    printf('<li><a href="%s">#%s</a><span>%s · %s</span><strong>%s</strong></li>',
                        esc_url(url('ventes', ['id' => $order->get_id()])), esc_html($order->get_order_number()),
                        esc_html($date ? wc_format_datetime($date, 'd/m H:i') : ''), esc_html(sale_kind($order) === 'boutique' ? 'Récupération' : 'Sur place'),
                        money($order->get_total()));
                }
                echo '</ul>';
            }
            ?>
        </section>
        <section class="ibp-panel">
            <h2>Stock à surveiller</h2>
            <?php
            if (!$low) {
                echo '<p class="ibp-empty">Aucun produit en stock faible.</p>';
            } else {
                echo '<ul class="ibp-list">';
                foreach (array_slice($low, 0, 8) as $product) {
                    printf('<li><a href="%s">%s</a><span></span>%s</li>', esc_url(url('produits', ['id' => $product->get_id()])), esc_html($product->get_name()), stock_pill($product));
                }
                echo '</ul>';
                if (count($low) > 8) {
                    button('Voir tout le stock faible', url('produits', ['faible' => 1]));
                }
            }
            ?>
        </section>
    </div>
    <section class="ibp-panel">
        <h2>Dernières actions</h2>
        <?php journal_table(journal_rows(['boutique' => $shop_id, 'type_action' => '', 'du' => '', 'au' => ''], 8), false); ?>
        <?php button('Voir tout le journal', url('journal')); ?>
    </section>
    <?php
}

function dashboard_all(): void {
    $shops = shops();
    if (!$shops) {
        echo '<div class="ibp-empty"><p>Bienvenue. Commencez par ajouter les boutiques qui louent un espace dans le local.</p>';
        button('Ajouter une boutique', url('boutiques', ['nouveau' => 1]), true);
        echo '</div>';
        return;
    }
    $now = current_datetime();
    $rows = [];
    $totals = ['jour' => 0.0, 'mois' => 0.0, 'commission' => 0.0, 'loyer' => 0.0];
    foreach ($shops as $shop) {
        $id = (int) $shop['id'];
        $month = sales_totals(shop_sales($id, $now->format('Y-m-01'), today()));
        $day = sales_totals(shop_sales($id, today(), today()));
        $balance = shop_balance($shop);
        [$low] = shop_products($id, '', 0, true);
        $rows[] = [$shop, $day, $month, $balance, count($low)];
        $totals['jour'] += $day['total'];
        $totals['mois'] += $month['total'];
        $totals['commission'] += $month['commission'];
        $totals['loyer'] += $balance['loyer_impaye'];
    }
    ?>
    <div class="ibp-cards">
        <?php
        card('Ventes du jour', money($totals['jour']), count($shops) . ' boutique(s) active(s)');
        card('Ventes du mois', money($totals['mois']));
        card('Commissions du mois', money($totals['commission']), '', 'accent');
        card('Loyers impayés', money($totals['loyer']), '', $totals['loyer'] > 0 ? 'warn' : '');
        ?>
    </div>
    <p class="ibp-muted">Choisissez une boutique pour enregistrer ses ventes et ses mouvements d’argent.</p>
    <div class="ibp-table"><table><thead><tr><th>Boutique</th><th>Aujourd’hui</th><th>Ce mois</th><th>Solde</th><th>Loyer impayé</th><th>Stock faible</th><th>Action</th></tr></thead><tbody>
        <?php foreach ($rows as [$shop, $day, $month, $balance, $low]) : ?>
            <tr>
                <td><strong><?php echo esc_html($shop['nom']); ?></strong></td>
                <td><?php echo money($day['total']); ?></td>
                <td><?php echo money($month['total']); ?></td>
                <td><?php echo money(abs($balance['solde'])); ?><small class="ibp-muted"> <?php echo esc_html($balance['solde'] < 0 ? 'dû au local' : 'dû à la boutique'); ?></small></td>
                <td><?php echo $shop['loyer_actif'] ? money($balance['loyer_impaye']) : '—'; ?></td>
                <td><?php echo esc_html($low); ?></td>
                <td><?php button('Travailler dessus', switch_url((int) $shop['id']), true); ?></td>
            </tr>
        <?php endforeach; ?>
    </tbody></table></div>
    <?php
}
