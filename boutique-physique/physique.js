(() => {
    const shell = document.querySelector('.ibp-shell');
    const toggle = shell?.querySelector('.ibp-menu-toggle');
    if (toggle) {
        const setMenu = open => {
            shell.dataset.menu = open ? 'open' : 'closed';
            toggle.setAttribute('aria-expanded', String(open));
        };
        setMenu(false);
        toggle.addEventListener('click', () => setMenu(toggle.getAttribute('aria-expanded') !== 'true'));
    }

    // Le choix de la boutique s'applique dès la sélection ; le bouton reste pour les navigateurs sans JavaScript.
    for (const select of document.querySelectorAll('[data-ibp-autosubmit]')) {
        select.form.querySelector('[data-ibp-autosubmit-button]')?.setAttribute('hidden', '');
        select.addEventListener('change', () => select.form.submit());
    }

    for (const form of document.querySelectorAll('[data-ibp-confirm]')) {
        form.addEventListener('submit', event => {
            if (!window.confirm(form.dataset.ibpConfirm)) event.preventDefault();
        });
    }

    // Tableaux lisibles sur téléphone : chaque cellule reçoit le nom de sa colonne.
    for (const table of document.querySelectorAll('.ibp-table > table')) {
        const headers = Array.from(table.tHead?.rows[0]?.cells ?? []).map(cell => cell.textContent.trim());
        for (const row of table.tBodies[0]?.rows ?? []) {
            Array.from(row.cells).forEach((cell, index) => cell.dataset.label = headers[index] ?? '');
        }
    }

    const sale = document.querySelector('[data-ibp-sale]');
    if (!sale) return;
    const rate = Number(sale.dataset.rate) || 0;
    const format = value => new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 2 }).format(value) + ' ' + sale.dataset.currency;
    const total = sale.querySelector('[data-ibp-total]');
    const payment = sale.querySelector('[data-ibp-payment]');

    function refresh() {
        let sum = 0;
        let items = 0;
        for (const input of sale.querySelectorAll('.ibp-qty')) {
            const quantity = Math.max(0, Number(input.value) || 0);
            sum += quantity * Number(input.dataset.price);
            items += quantity;
            input.closest('tr').classList.toggle('ibp-selected', quantity > 0);
        }
        const pickup = sale.querySelector('input[name="encaissement"]:checked')?.value === 'boutique';
        payment.hidden = pickup;
        payment.querySelector('select').disabled = pickup;
        const commission = Math.round(sum * rate) / 100;
        total.textContent = items
            ? `${items} article(s) · Total ${format(sum)}` + (rate ? ` · Commission ${format(commission)}` : '') +
              (pickup ? ' · Rien à encaisser : payé à la boutique' : ` · À encaisser ${format(sum)}`)
            : 'Saisissez les quantités vendues.';
    }

    sale.addEventListener('input', refresh);
    sale.addEventListener('change', refresh);
    refresh();

    const filter = sale.querySelector('[data-ibp-filter]');
    filter.addEventListener('input', () => {
        const query = filter.value.trim().toLowerCase();
        for (const row of sale.querySelectorAll('[data-ibp-row]')) {
            row.hidden = query !== '' && !row.dataset.ibpRow.includes(query) && !row.classList.contains('ibp-selected');
        }
    });
    sale.addEventListener('submit', event => {
        if (![...sale.querySelectorAll('.ibp-qty')].some(input => Number(input.value) > 0)) {
            event.preventDefault();
            total.textContent = 'Saisissez la quantité d’au moins un produit.';
        }
    });
})();
