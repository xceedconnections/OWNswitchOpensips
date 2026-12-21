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
        var mode = 'register';
        modeInputs.forEach(function (el) {
            if (el.checked) { mode = el.value; }
        });
        document.querySelectorAll('[data-did-panel]').forEach(function (panel) {
            var on = panel.getAttribute('data-did-panel') === mode;
            panel.hidden = !on;
            panel.querySelectorAll('input, select').forEach(function (field) {
                field.disabled = !on;
            });
        });
    };
    modeInputs.forEach(function (el) { el.addEventListener('change', syncMode); });
    if (modeInputs.length) { syncMode(); }

    var textOnly = document.querySelector('.os-did-text-only input');
    if (textOnly) {
        textOnly.addEventListener('change', function () {
            textOnly.form.submit();
        });
    }

    var table = document.querySelector('[data-did-shop-table]');
    var toggles = document.querySelectorAll('[data-did-col-toggle]');
    if (table && toggles.length) {
        var key = 'osDidShopCols';
        var saved = {};
        try { saved = JSON.parse(localStorage.getItem(key) || '{}') || {}; } catch (e) { saved = {}; }
        var apply = function () {
            toggles.forEach(function (box) {
                var col = box.getAttribute('data-did-col-toggle');
                var on = box.checked;
                table.querySelectorAll('[data-did-col="' + col + '"]').forEach(function (cell) {
                    cell.hidden = !on;
                });
                saved[col] = on;
            });
            try { localStorage.setItem(key, JSON.stringify(saved)); } catch (e) {}
        };
        toggles.forEach(function (box) {
            var col = box.getAttribute('data-did-col-toggle');
            if (saved[col] === false) { box.checked = false; }
            box.addEventListener('change', apply);
        });
        apply();
    }
})();
