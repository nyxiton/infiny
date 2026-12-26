<?php

namespace Infiny\Physique;

defined('ABSPATH') || exit;

function low_stock_amount(): int {
    return max(0, (int) get_option('woocommerce_notify_low_stock_amount', 2));
}

/** Produit d'une boutique, si l'utilisateur connecté a le droit de le voir. */
function shop_product(int $id): ?\WC_Product {
    $product = $id ? wc_get_product($id) : null;
    if (!$product instanceof \WC_Product || get_post_status($id) === 'trash') {
        return null;
    }
    $shop = (int) $product->get_meta(META_SHOP);
    if (!$shop || (!is_admin_user() && $shop !== user_shop_id())) {
        return null;
    }
    return $product;
}

/**
 * @return array{0: \WC_Product[], 1: int}
 */
function shop_products(int $shop, string $search = '', int $page = 0, bool $low_only = false): array {
    $query = new \WP_Query([
        'post_type' => 'product',
        'post_status' => ['publish', 'private', 'draft', 'pending'],
        'posts_per_page' => $page > 0 && !$low_only ? 30 : -1,
        'paged' => max(1, $page),
        'orderby' => 'title',
        'order' => 'ASC',
        's' => $search,
        'fields' => 'ids',
        'meta_query' => [$shop ? ['key' => META_SHOP, 'value' => (string) $shop] : ['key' => META_SHOP, 'compare' => 'EXISTS']],
    ]);
    $products = array_filter(array_map('wc_get_product', $query->posts));
    if ($low_only) {
        $products = array_filter($products, 'Infiny\\Physique\\is_low');
    }
    return [array_values($products), (int) $query->max_num_pages];
}

function is_low(\WC_Product $product): bool {
    return $product->managing_stock() && (int) $product->get_stock_quantity() <= low_stock_amount();
}

function stock_pill(\WC_Product $product): string {
    if (!$product->managing_stock()) {
        return '<span class="ibp-pill">Non suivi</span>';
    }
    $stock = (int) $product->get_stock_quantity();
    $tone = $stock <= 0 ? ' ibp-alert' : (is_low($product) ? ' ibp-warn' : ' ibp-ok');
    return '<span class="ibp-pill' . $tone . '">' . esc_html($stock <= 0 ? 'Rupture (' . $stock . ')' : $stock) . '</span>';
}

function products_page(int $id): void {
    $shop = current_shop_id();
    if (input($_GET, 'import') === '1') {
        $shop ? import_page(shop($shop)) : choose_shop_notice('importer ses produits');
        return;
    }
    if ($id || input($_GET, 'nouveau') === '1') {
        if (!$id && !$shop) {
            choose_shop_notice('ajouter un produit');
            return;
        }
        product_form($id ? shop_product($id) : null, $id);
        return;
    }
    $search = input($_GET, 'recherche');
    $low = input($_GET, 'faible') === '1';
    [$products, $pages] = shop_products($shop, $search, max(1, absint(input($_GET, 'numero'))), $low);
    ?>
    <div class="ibp-toolbar">
        <form method="get" action="<?php echo esc_url(home_url('/')); ?>">
            <input type="hidden" name="physique" value="1">
            <input type="hidden" name="vue" value="produits">
            <?php if ($low) : ?><input type="hidden" name="faible" value="1"><?php endif; ?>
            <label>Nom ou référence <input type="search" name="recherche" value="<?php echo esc_attr($search); ?>"></label>
            <button class="ibp-button">Rechercher</button>
        </form>
        <?php
        button($low ? 'Voir tout le stock' : 'Voir le stock faible', url('produits', $low ? [] : ['faible' => 1]));
        if ($shop) {
            if (shop_source(shop($shop))) {
                button('Importer depuis boutique-admin', url('produits', ['import' => 1]));
            }
            button('Ajouter un produit', url('produits', ['nouveau' => 1]), true);
        }
        ?>
    </div>
    <?php
    if (!$shop && is_admin_user()) {
        echo '<p class="ibp-muted">Vous voyez les produits de toutes les boutiques. Choisissez une boutique en haut de la page pour en ajouter.</p>';
    }
    if (!$products) {
        echo '<p class="ibp-empty">Aucun produit trouvé.</p>';
        return;
    }
    echo '<div class="ibp-table"><table><thead><tr><th>Produit</th><th>Référence</th>';
    if (!$shop) {
        echo '<th>Boutique</th>';
    }
    echo '<th>Prix</th><th>Stock</th><th>Action</th></tr></thead><tbody>';
    foreach ($products as $product) {
        echo '<tr><td><div class="ibp-product">';
        if ($product->get_image_id()) {
            echo wp_get_attachment_image($product->get_image_id(), [44, 44], false, ['alt' => '']);
        }
        echo '<strong>' . esc_html($product->get_name()) . '</strong></div></td>';
        echo '<td>' . esc_html($product->get_sku() ?: '—') . '</td>';
        if (!$shop) {
            echo '<td>' . esc_html(shop_name((int) $product->get_meta(META_SHOP))) . '</td>';
        }
        echo '<td>' . money($product->get_regular_price()) . '</td><td>' . stock_pill($product) . '</td><td>';
        button('Modifier', url('produits', ['id' => $product->get_id()]));
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
    pagination('produits', $low ? 1 : $pages, ['recherche' => $search]);
}

function product_state(\WC_Product $product): array {
    return [
        'nom' => $product->get_name('edit'),
        'reference' => $product->get_sku('edit'),
        'prix' => $product->get_regular_price('edit'),
        'stock' => $product->managing_stock() ? (string) $product->get_stock_quantity('edit') : '',
        'description' => $product->get_short_description('edit'),
        'photo' => $product->get_image_id() ? 'oui' : 'non',
    ];
}

function product_form(?\WC_Product $product, int $id): void {
    echo '<div class="ibp-toolbar">';
    button('Retour aux produits', url('produits'));
    echo '</div>';
    if ($id && !$product) {
        echo '<p class="ibp-empty">Produit introuvable ou réservé à une autre boutique.</p>';
        return;
    }
    if ($product && !$product->is_type('simple')) {
        echo '<p class="ibp-empty">Ce produit a des variantes : gérez-le dans WooCommerce.</p>';
        return;
    }
    $shop = $product ? (int) $product->get_meta(META_SHOP) : current_shop_id();
    ?>
    <form class="ibp-panel" method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <h2><?php echo esc_html($product ? $product->get_name() : 'Nouveau produit'); ?></h2>
        <p class="ibp-muted">Boutique : <strong><?php echo esc_html(shop_name($shop)); ?></strong></p>
        <input type="hidden" name="action" value="ibp_produit">
        <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
        <input type="hidden" name="boutique" value="<?php echo esc_attr($shop); ?>">
        <?php if ($product) : ?>
            <input type="hidden" name="stock_initial" value="<?php echo esc_attr($product->managing_stock() ? (string) $product->get_stock_quantity('edit') : ''); ?>">
        <?php endif; ?>
        <?php wp_nonce_field('ibp-produit-' . $id); ?>
        <div class="ibp-fields">
            <label>Nom <input name="nom" required maxlength="200" value="<?php echo esc_attr($product ? $product->get_name('edit') : ''); ?>"></label>
            <label>Référence <input name="reference" maxlength="100" value="<?php echo esc_attr($product ? $product->get_sku('edit') : ''); ?>"></label>
            <label>Prix de vente (<?php echo esc_html(get_woocommerce_currency()); ?>)
                <input name="prix" inputmode="decimal" required value="<?php echo esc_attr($product ? $product->get_regular_price('edit') : ''); ?>">
            </label>
            <label>Stock
                <input name="stock" type="number" step="1" required value="<?php echo esc_attr($product && $product->managing_stock() ? (string) $product->get_stock_quantity('edit') : ''); ?>">
            </label>
        </div>
        <label class="ibp-wide">Description courte
            <textarea name="description" rows="3" maxlength="1000"><?php echo esc_textarea($product ? wp_strip_all_tags($product->get_short_description('edit')) : ''); ?></textarea>
        </label>
        <fieldset class="ibp-photo">
            <legend>Photo</legend>
            <?php if ($product && $product->get_image_id()) : ?>
                <?php echo wp_get_attachment_image($product->get_image_id(), 'thumbnail', false, ['alt' => '']); ?>
                <label class="ibp-check"><input type="checkbox" name="retirer_photo" value="1"> Retirer la photo</label>
            <?php endif; ?>
            <label><?php echo $product && $product->get_image_id() ? 'Remplacer la photo' : 'Ajouter une photo'; ?>
                <input type="file" name="photo" accept="image/*">
            </label>
        </fieldset>
        <button class="ibp-button ibp-primary">Enregistrer le produit</button>
    </form>
    <?php if ($product) : ?>
        <form class="ibp-panel ibp-panel-danger" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-ibp-confirm="Supprimer <?php echo esc_attr($product->get_name()); ?> ? Les ventes passées le gardent dans leur détail.">
            <h2>Supprimer le produit</h2>
            <input type="hidden" name="action" value="ibp_produit_supprimer">
            <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
            <?php wp_nonce_field('ibp-produit-supprimer-' . $id); ?>
            <button class="ibp-button ibp-danger">Supprimer le produit</button>
        </form>
        <section class="ibp-panel">
            <h2>Historique de ce produit</h2>
            <?php journal_table(product_history($id), false); ?>
        </section>
    <?php endif;
}

function product_history(int $id): array {
    global $wpdb;
    return $wpdb->get_results($wpdb->prepare(
        'SELECT * FROM ' . table('journal') . " WHERE objet_type = 'produit' AND objet_id = %d ORDER BY id DESC LIMIT 30",
        $id
    ), ARRAY_A) ?: [];
}

add_action('admin_post_ibp_produit', function () {
    $id = absint(input($_POST, 'id'));
    guard('ibp-produit-' . $id, false);
    $product = $id ? shop_product($id) : new \WC_Product_Simple();
    $shop = $id && $product ? (int) $product->get_meta(META_SHOP) : absint(input($_POST, 'boutique'));
    if (!$product || ($id && !$product->is_type('simple'))) {
        finish(url('produits'), 'Produit introuvable ou réservé à une autre boutique.');
    }
    // Un compte boutique ne crée des produits que pour sa boutique ; l'admin, pour la boutique choisie.
    if (!$id && $shop !== current_shop_id()) {
        finish(url('produits'), 'La boutique choisie a changé. Vérifiez la boutique en haut de la page avant de réessayer.');
    }
    $destination = url('produits', $id ? ['id' => $id] : ['nouveau' => 1]);
    $name = mb_substr(input($_POST, 'nom'), 0, 200);
    $sku = mb_substr(input($_POST, 'reference'), 0, 100);
    $retail = price(input($_POST, 'prix'));
    $stock = input($_POST, 'stock');
    $description = mb_substr(sanitize_textarea_field(wp_unslash($_POST['description'] ?? '')), 0, 1000);
    if ($name === '' || $retail === null) {
        finish($destination, 'Saisissez le nom et un prix valide, par exemple 15000 ou 15000,50.');
    }
    if (filter_var($stock, FILTER_VALIDATE_INT) === false) {
        finish($destination, 'Saisissez un stock en nombre entier.');
    }
    if ($id && input($_POST, 'stock_initial') !== ($product->managing_stock() ? (string) $product->get_stock_quantity('edit') : '')) {
        finish($destination, 'Le stock a changé depuis l’ouverture du formulaire (une vente a peut-être été enregistrée). Vérifiez la quantité avant de réessayer.');
    }
    $before = $id ? product_state($product) : [];

    internal(true);
    try {
        $product->set_name($name);
        $product->set_sku($sku);
        $product->set_regular_price($retail);
        $product->set_short_description($description);
        $product->set_manage_stock(true);
        $product->set_stock_quantity((int) $stock);
        if (!$id) {
            $product->set_status('private');
            $product->set_catalog_visibility('hidden');
            $product->update_meta_data(META_SHOP, (string) $shop);
        }
        $id = $product->save();
    } catch (\WC_Data_Exception $error) {
        internal(false);
        finish($destination, $error->getErrorCode() === 'product_invalid_sku'
            ? 'Cette référence est déjà utilisée par un autre produit.'
            : 'Vérifiez les informations du produit et réessayez.');
    }
    $photo_error = save_photo($product);
    internal(false);

    $after = product_state(wc_get_product($id));
    if ($before) {
        $changes = diff($before, $after);
        if ($changes) {
            journal('produit_modifie', ['produit' => $after['nom']] + $changes, $shop, 'produit', $id);
        }
    } else {
        journal('produit_cree', $after, $shop, 'produit', $id);
    }
    finish(url('produits', ['id' => $id]), $photo_error ? 'Le produit est enregistré, mais la photo n’a pas pu être ajoutée.' : '');
});

function save_photo(\WC_Product $product): bool {
    $remove = input($_POST, 'retirer_photo') === '1';
    $upload = $_FILES['photo'] ?? null;
    $has_upload = is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if (!$remove && !$has_upload) {
        return false;
    }
    if ($remove) {
        $product->set_image_id(0);
    }
    $failed = false;
    if ($has_upload) {
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        $types = array_filter(get_allowed_mime_types(), static fn ($mime) => strpos($mime, 'image/') === 0);
        $photo = media_handle_upload('photo', $product->get_id(), [], ['test_form' => false, 'mimes' => $types]);
        if (is_wp_error($photo)) {
            $failed = true;
        } else {
            $product->set_image_id($photo);
        }
    }
    $product->save();
    return $failed;
}

add_action('admin_post_ibp_produit_supprimer', function () {
    $id = absint(input($_POST, 'id'));
    guard('ibp-produit-supprimer-' . $id, false);
    $product = shop_product($id);
    if (!$product) {
        finish(url('produits'), 'Produit introuvable ou réservé à une autre boutique.');
    }
    $shop = (int) $product->get_meta(META_SHOP);
    $state = product_state($product);
    internal(true);
    $product->delete(false);
    internal(false);
    journal('produit_supprime', $state, $shop, 'produit', $id);
    finish(url('produits'));
});
