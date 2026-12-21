(function () {
    'use strict';

    var boxes = document.querySelectorAll('[data-did-country], input[name="country"]');
    boxes.forEach(function (input) {
        if (!(input instanceof HTMLInputElement)) { return; }
        var suggestUrl = input.getAttribute('data-did-country-url') || '/dids/countries';
        var list = document.getElementById('did-country-live');
        if (!list) {
            list = document.createElement('datalist');
            list.id = 'did-country-live';
            document.body.appendChild(list);
        }
        input.setAttribute('list', 'did-country-live');
        var timer = 0;
        var load = function () {
            var q = input.value.trim();
            fetch(suggestUrl + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                .then(function (res) { return res.ok ? res.json() : { countries: [] }; })
                .then(function (data) {
                    list.textContent = '';
                    (data.countries || []).forEach(function (row) {
                        var opt = document.createElement('option');
                        opt.value = row.name;
                        if (row.dial_code) { opt.label = '+' + row.dial_code; }
                        list.appendChild(opt);
                    });
                })
                .catch(function () {});
        };
        input.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(load, 180);
        });
        input.addEventListener('focus', load);
    });

    var all = document.querySelector('[data-did-check-all]');
    if (all) {
        all.addEventListener('change', function () {
            document.querySelectorAll('input[name="ids[]"]').forEach(function (box) {
                box.checked = all.checked;
            });
        });
    }

    var modeInputs = document.querySelectorAll('[data-did-mode]');
    var syncMode = function () {
        var mode = 'ip';
        modeInputs.forEach(function (el) {
            if (el.checked) { mode = el.value; }
        });
        document.querySelectorAll('[data-did-panel]').forEach(function (panel) {
            panel.hidden = panel.getAttribute('data-did-panel') !== mode;
        });
    };
    modeInputs.forEach(function (el) { el.addEventListener('change', syncMode); });
    if (modeInputs.length) { syncMode(); }
})();
