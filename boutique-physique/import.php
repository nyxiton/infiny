<?php

namespace Infiny\Physique;

defined('ABSPATH') || exit;

/*
 * Import des produits depuis le boutique-admin (WordPress + WooCommerce) d'une boutique,
 * par l'API REST WooCommerce en lecture seule. Les produits importés restent liés à leur
 * produit d'origine : un nouvel import met à jour les mêmes fiches au lieu de les dupliquer.
 */

const META_SOURCE_ID = '_ibp_source_id';
const META_SOURCE_IMAGE = '_ibp_source_image';
const STOCK_MODES = [
    'garder' => 'Garder le stock du local (0 pour un nouveau produit)',
    'reprendre' => 'Reprendre le stock de la boutique en ligne',
];

/** Adresse https, ou http vers un service Docker du même serveur (nom sans point, par exemple http://wordpress). */
function source_url_allowed(string $url): string {
    $url = esc_url_raw($url, ['http', 'https']);
    $parts = wp_parse_url($url);
    if (!$parts || empty($parts['host']) || isset($parts['query']) || isset($parts['user'])) {
        return '';
    }
    if ($parts['scheme'] === 'http' && strpos($parts['host'], '.') !== false) {
        return '';
    }
    return $url;
}

function shop_source(array $shop): bool {
    return ($shop['source_url'] ?? '') !== '' && ($shop['source_cle'] ?? '') !== '' && ($shop['source_secret'] ?? '') !== '';
}

function secret_key(): string {
    return hash('sha256', 'ibp-source|' . wp_salt('auth'), true);
}

function encrypt_secret(string $secret): string {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($secret, $nonce, secret_key()));
}

function decrypt_secret(string $stored): string {
    $raw = base64_decode($stored, true);
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return '';
    }
    $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), secret_key());
    return $plain === false ? '' : $plain;
}

/**
 * Produits simples publiés ou privés du boutique-admin.
 *
 * @return array|\WP_Error
 */
function source_products(array $shop) {
    $secret = decrypt_secret($shop['source_secret']);
    if ($secret === '') {
        return new \WP_Error('secret', 'Le secret API enregistré ne peut pas être lu. Saisissez-le à nouveau dans la fiche de la boutique.');
    }
    $headers = ['Authorization' => 'Basic ' . base64_encode($shop['source_cle'] . ':' . $secret), 'Accept' => 'application/json'];
    if (wp_parse_url($shop['source_url'], PHP_URL_SCHEME) === 'http') {
        // Service Docker interne : la connexion ne sort pas du serveur ; WooCommerce exige https pour la clé API.
        $headers['X-Forwarded-Proto'] = 'https';
    }
    $products = [];
    for ($page = 1; $page <= 20; $page++) {
        $endpoint = add_query_arg(['rest_route' => '/wc/v3/products', 'per_page' => 100, 'page' => $page, 'status' => 'any', 'orderby' => 'title', 'order' => 'asc'], $shop['source_url'] . '/');
        $response = wp_remote_get($endpoint, ['headers' => $headers, 'timeout' => 30, 'redirection' => 0]);
        if (is_wp_error($response)) {
            return new \WP_Error('reseau', 'Le boutique-admin ne répond pas : ' . $response->get_error_message());
        }
        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($code === 401 || $code === 403) {
            return new \WP_Error('acces', 'Le boutique-admin refuse la clé API. Vérifiez la clé, le secret et la permission « Lecture ».');
        }
        if ($code !== 200 || !is_array($body)) {
            return new \WP_Error('reponse', sprintf('Réponse inattendue du boutique-admin (code %d). Vérifiez l’adresse du site et que WooCommerce y est actif.', $code));
        }
        foreach ($body as $item) {
            if (is_array($item) && isset($item['id']) && in_array($item['status'] ?? '', ['publish', 'private'], true)) {
                $products[] = $item;
            }
        }
        if ($page >= (int) wp_remote_retrieve_header($response, 'x-wp-totalpages') || count($body) < 100) {
            break;
        }
    }
    return $products;
}

/** Produit du local déjà lié à ce produit d'origine, ou de même référence dans la même boutique. */
function linked_product(int $shop_id, array $remote): ?\WC_Product {
    $by = static fn (string $key, string $value) => get_posts([
        'post_type' => 'product',
        'post_status' => ['publish', 'private', 'draft', 'pending'],
        'posts_per_page' => 1,
        'fields' => 'ids',
        'meta_query' => [['key' => META_SHOP, 'value' => (string) $shop_id], ['key' => $key, 'value' => $value]],
    ]);
    $ids = $by(META_SOURCE_ID, (string) $remote['id']);
    if (!$ids && ($remote['sku'] ?? '') !== '') {
        $ids = $by('_sku', (string) $remote['sku']);
    }
    $product = $ids ? wc_get_product($ids[0]) : null;
    return $product instanceof \WC_Product ? $product : null;
}

function remote_image(array $remote): string {
    return (string) ($remote['images'][0]['src'] ?? '');
}

function remote_description(array $remote): string {
    $text = $remote['short_description'] ?? '' ?: ($remote['description'] ?? '');
    return mb_substr(trim(wp_strip_all_tags(html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8'))), 0, 1000);
}

/** Ce qui changerait dans le produit du local si on importait ce produit d'origine. */
function import_changes(?\WC_Product $local, array $remote, string $stock_mode): array {
    $wanted = [
        'nom' => html_entity_decode((string) $remote['name'], ENT_QUOTES, 'UTF-8'),
        'reference' => (string) ($remote['sku'] ?? ''),
        'prix' => (string) ($remote['regular_price'] ?? '' ?: ($remote['price'] ?? '')),
        'description' => remote_description($remote),
    ];
    if ($stock_mode === 'reprendre' && !empty($remote['manage_stock'])) {
        $wanted['stock'] = (string) (int) $remote['stock_quantity'];
    }
    if (!$local) {
        return $wanted;
    }
    $current = product_state($local);
    $current['description'] = wp_strip_all_tags($current['description']);
    $changes = diff(array_intersect_key($current, $wanted), $wanted);
    if (remote_image($remote) !== '' && $local->get_meta(META_SOURCE_IMAGE) !== remote_image($remote)) {
        $changes['photo'] = ['', 'nouvelle'];
    }
    if ((int) $local->get_meta(META_SOURCE_ID) !== (int) $remote['id']) {
        $changes['source'] = ['', 'liaison'];
    }
    return $changes;
}

function import_page(array $shop): void {
    echo '<div class="ibp-toolbar">';
    button('Retour aux produits', url('produits'));
    if (is_admin_user()) {
        button('Réglages de la liaison', url('boutiques', ['id' => $shop['id']]));
    }
    echo '</div>';
    if (!shop_source($shop)) {
        echo '<div class="ibp-empty"><p>Le boutique-admin de cette boutique n’est pas encore relié.</p>';
        if (is_admin_user()) {
            button('Relier le boutique-admin', url('boutiques', ['id' => $shop['id']]), true);
        } else {
            echo '<p>Demandez à l’administrateur du local de le relier.</p>';
        }
        echo '</div>';
        return;
    }
    $remote = source_products($shop);
    if (is_wp_error($remote)) {
        echo '<div class="ibp-notice ibp-notice-error" role="alert">' . esc_html($remote->get_error_message()) . '</div>';
        return;
    }
    $stock_mode = input($_GET, 'stock') === 'reprendre' ? 'reprendre' : 'garder';
    ?>
    <section class="ibp-panel">
        <h2>Produits de <?php echo esc_html(wp_parse_url($shop['source_url'], PHP_URL_HOST)); ?></h2>
        <p class="ibp-muted">Cochez les produits à importer. Un produit déjà importé est mis à jour, jamais dupliqué. Seuls les produits simples peuvent être importés ; les produits à variantes sont ignorés.</p>
        <form class="ibp-toolbar" method="get" action="<?php echo esc_url(home_url('/')); ?>">
            <input type="hidden" name="physique" value="1">
            <input type="hidden" name="vue" value="produits">
            <input type="hidden" name="import" value="1">
            <label>Stock
                <select name="stock" data-ibp-autosubmit>
                    <?php foreach (STOCK_MODES as $key => $label) : ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($stock_mode, $key); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="ibp-button" data-ibp-autosubmit-button>Afficher</button>
        </form>
        <?php if (!$remote) : ?>
            <p class="ibp-empty">Aucun produit publié dans ce boutique-admin.</p>
        <?php return; endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="ibp_import">
            <input type="hidden" name="boutique" value="<?php echo esc_attr($shop['id']); ?>">
            <input type="hidden" name="stock_mode" value="<?php echo esc_attr($stock_mode); ?>">
            <?php wp_nonce_field('ibp-import-' . $shop['id']); ?>
            <div class="ibp-table"><table><thead><tr><th>Importer</th><th>Produit</th><th>Référence</th><th>Prix</th><th>Stock en ligne</th><th>Dans le local</th></tr></thead><tbody>
                <?php foreach ($remote as $item) :
                    $simple = ($item['type'] ?? '') === 'simple';
                    $local = $simple ? linked_product((int) $shop['id'], $item) : null;
                    $changes = $simple ? import_changes($local, $item, $stock_mode) : [];
                    if (!$simple) {
                        $state = '<span class="ibp-pill">Variantes : ignoré</span>';
                    } elseif (!$local) {
                        $state = '<span class="ibp-pill ibp-warn">Nouveau</span>';
                    } elseif ($changes) {
                        $state = '<span class="ibp-pill ibp-warn">À mettre à jour</span> <small class="ibp-muted">' . esc_html(implode(', ', array_map(static fn ($key) => FIELD_LABELS[$key] ?? $key, array_keys($changes)))) . '</small>';
                    } else {
                        $state = '<span class="ibp-pill ibp-ok">À jour</span>';
                    }
                    ?>
                    <tr>
                        <td><?php if ($simple) : ?><input type="checkbox" name="produits[]" value="<?php echo esc_attr($item['id']); ?>" <?php checked(!$local || $changes); ?> aria-label="Importer <?php echo esc_attr(wp_strip_all_tags($item['name'])); ?>"><?php endif; ?></td>
                        <td><div class="ibp-product"><?php if (remote_image($item)) : ?><img src="<?php echo esc_url(remote_image($item)); ?>" alt="" width="44" height="44" loading="lazy"><?php endif; ?><strong><?php echo esc_html(html_entity_decode((string) $item['name'], ENT_QUOTES, 'UTF-8')); ?></strong></div></td>
                        <td><?php echo esc_html($item['sku'] ?: '—'); ?></td>
                        <td><?php echo money($item['regular_price'] ?: $item['price']); ?></td>
                        <td><?php echo esc_html(!empty($item['manage_stock']) ? (int) $item['stock_quantity'] : 'Non suivi'); ?></td>
                        <td><?php echo $state; ?><?php if ($local) : ?> <small class="ibp-muted">stock <?php echo esc_html($local->managing_stock() ? (int) $local->get_stock_quantity() : '—'); ?></small><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table></div>
            <p class="ibp-muted">Stock : <?php echo esc_html(STOCK_MODES[$stock_mode]); ?>.</p>
            <button class="ibp-button ibp-primary">Importer les produits cochés</button>
        </form>
    </section>
    <?php
}

add_action('admin_post_ibp_import', function () {
    $shop_id = absint(input($_POST, 'boutique'));
    guard('ibp-import-' . $shop_id, false);
    $shop = shop($shop_id);
    $destination = url('produits', ['import' => 1]);
    if (!$shop || $shop_id !== current_shop_id() || !shop_source($shop)) {
        finish(url('produits'), 'La boutique choisie a changé ou n’est pas reliée à un boutique-admin.');
    }
    $wanted = array_map('absint', (array) ($_POST['produits'] ?? []));
    $stock_mode = input($_POST, 'stock_mode') === 'reprendre' ? 'reprendre' : 'garder';
    if (!$wanted) {
        finish($destination, 'Cochez au moins un produit à importer.');
    }
    $remote = source_products($shop);
    if (is_wp_error($remote)) {
        finish($destination, $remote->get_error_message());
    }
    if (function_exists('set_time_limit')) {
        set_time_limit(300);
    }
    require_once ABSPATH . 'wp-admin/includes/image.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';

    $count = ['crees' => 0, 'mis_a_jour' => 0, 'inchanges' => 0];
    $failures = [];
    internal(true);
    foreach ($remote as $item) {
        if (!in_array((int) $item['id'], $wanted, true) || ($item['type'] ?? '') !== 'simple') {
            continue;
        }
        $local = linked_product($shop_id, $item);
        $changes = import_changes($local, $item, $stock_mode);
        $name = html_entity_decode((string) $item['name'], ENT_QUOTES, 'UTF-8');
        if ($local && !$changes) {
            $count['inchanges']++;
            continue;
        }
        $price = price((string) ($item['regular_price'] ?: $item['price']));
        if ($price === null) {
            $failures[] = $name . ' (sans prix)';
            continue;
        }
        $product = $local ?: new \WC_Product_Simple();
        $before = $local ? product_state($local) : [];
        try {
            $product->set_name($name);
            $product->set_sku((string) ($item['sku'] ?? ''));
            $product->set_regular_price($price);
            $product->set_short_description(remote_description($item));
            $product->set_manage_stock(true);
            if (!$local) {
                $product->set_status('private');
                $product->set_catalog_visibility('hidden');
                $product->update_meta_data(META_SHOP, (string) $shop_id);
                $product->set_stock_quantity($stock_mode === 'reprendre' && !empty($item['manage_stock']) ? (int) $item['stock_quantity'] : 0);
            } elseif ($stock_mode === 'reprendre' && !empty($item['manage_stock'])) {
                $product->set_stock_quantity((int) $item['stock_quantity']);
            }
            $product->update_meta_data(META_SOURCE_ID, (string) (int) $item['id']);
            $id = $product->save();
        } catch (\WC_Data_Exception $error) {
            $failures[] = $name . ($error->getErrorCode() === 'product_invalid_sku' ? ' (référence déjà utilisée par une autre boutique)' : '');
            continue;
        }
        $image = remote_image($item);
        if ($image !== '' && $product->get_meta(META_SOURCE_IMAGE) !== $image) {
            $attachment = media_sideload_image($image, $id, $name, 'id');
            if (!is_wp_error($attachment)) {
                $product->set_image_id((int) $attachment);
                $product->update_meta_data(META_SOURCE_IMAGE, $image);
                $product->save();
            }
        }
        $after = product_state(wc_get_product($id));
        if ($local) {
            $count['mis_a_jour']++;
            journal('produit_modifie', ['produit' => $after['nom'], 'source' => 'boutique-admin'] + diff($before, $after), $shop_id, 'produit', $id);
        } else {
            $count['crees']++;
            journal('produit_cree', ['source' => 'boutique-admin'] + $after, $shop_id, 'produit', $id);
        }
    }
    internal(false);
    journal('import_boutique_admin', $count + ['echecs' => $failures ? implode(', ', $failures) : '0', 'stock_mode' => STOCK_MODES[$stock_mode]], $shop_id, 'boutique', $shop_id);
    $summary = sprintf('%d créé(s), %d mis à jour, %d déjà à jour.', $count['crees'], $count['mis_a_jour'], $count['inchanges']);
    finish($destination, $failures ? $summary . ' Non importés : ' . implode(', ', $failures) . '.' : '', 'Import terminé : ' . $summary);
});
