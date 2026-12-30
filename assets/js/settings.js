/* Settings screen: search across tabs and highlight the chosen setting. */
(function () {
    var box = document.getElementById('wpr-settings-search');
    var list = document.getElementById('wpr-settings-results');
    var data = document.getElementById('wpr-settings-index');
    if (!box || !list || !data) { return; }
    var items = JSON.parse(data.textContent);

    box.addEventListener('input', function () {
        var q = box.value.trim().toLowerCase();
        list.textContent = '';
        items.filter(function (i) { return q && (i.label + ' ' + i.tab).toLowerCase().indexOf(q) > -1; })
            .slice(0, 8)
            .forEach(function (i) {
                var li = document.createElement('li');
                var a = document.createElement('a');
                var tab = document.createElement('span');
                a.href = i.url;
                a.textContent = i.label;
                tab.textContent = i.tab;
                a.appendChild(tab);
                li.appendChild(a);
                list.appendChild(li);
            });
        list.hidden = !list.children.length;
    });
    box.addEventListener('keydown', function (e) {
        var first = list.querySelector('a');
        if (e.key === 'Enter' && first) { e.preventDefault(); window.location.href = first.href; }
        if (e.key === 'Escape') { list.hidden = true; }
    });

    var find = new URLSearchParams(window.location.search).get('find');
    if (!find) { return; }
    var nodes = document.querySelectorAll('.wpr-settings th, .wpr-settings .rs-card-title');
    for (var n = 0; n < nodes.length; n++) {
        if (nodes[n].textContent.indexOf(find) > -1) {
            var target = nodes[n].closest('tr, .rs-card') || nodes[n];
            target.classList.add('wpr-found');
            target.scrollIntoView({ block: 'center' });
            break;
        }
    }
})();
