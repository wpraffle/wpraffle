/* Competition page: running total, free entry link and a sticky entry bar on phones. */
(function () {
    var button = document.getElementById('raffle-enter-comp-submit-btn');
    var total = document.querySelector('.raffle-entry-total');
    var slider = document.getElementById('raffle-qty-range-slider');
    if (!button || !total || !slider) { return; }

    var bar = document.createElement('div');
    bar.className = 'raffle-sticky-bar';
    bar.innerHTML = '<div><span></span><strong></strong></div><button type="button"></button>';
    bar.querySelector('button').textContent = button.textContent.trim();
    document.body.appendChild(bar);

    function update() {
        var qty = parseInt(slider.value, 10) || 1;
        var symbol = (window.rafflePublic && window.rafflePublic.currency_symbol) || '';
        var pill = document.querySelector('.raffle-qty-pill.active[data-bundle-price]');
        var sum = pill ? parseFloat(pill.getAttribute('data-bundle-price')) : qty * parseFloat(total.getAttribute('data-price'));
        var label = qty === 1 ? total.getAttribute('data-one') : total.getAttribute('data-many').replace('%s', qty);
        var price = symbol + sum.toFixed(2);
        total.querySelector('.raffle-entry-total-qty').textContent = label;
        total.querySelector('.raffle-entry-total-price').textContent = price;
        bar.querySelector('span').textContent = label;
        bar.querySelector('strong').textContent = price;
    }

    // public.js rewrites the slider tooltip on every quantity change.
    var tooltip = document.getElementById('raffle-qty-slider-tooltip');
    if (tooltip) {
        new MutationObserver(update).observe(tooltip, { childList: true, characterData: true, subtree: true });
    }
    update();

    bar.querySelector('button').addEventListener('click', function () {
        button.scrollIntoView({ block: 'center' });
        button.click();
    });
    if ('IntersectionObserver' in window) {
        new IntersectionObserver(function (entries) {
            var online = document.getElementById('tab-online');
            var hiddenTab = online && online.offsetParent === null;
            bar.classList.toggle('is-visible', !entries[0].isIntersecting && !hiddenTab);
        }).observe(button);
    }

    var free = document.querySelector('.raffle-free-route-link');
    if (free) {
        free.addEventListener('click', function () {
            var tab = document.querySelector('.raffle-tab-btn[data-tab="postal"]');
            if (tab) { tab.click(); tab.scrollIntoView({ block: 'center' }); }
        });
    }
})();
