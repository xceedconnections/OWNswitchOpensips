/* Ownswitch CRM UI helpers. No inline JS; no innerHTML with untrusted data. */
(function () {
    'use strict';

    // data-confirm: two-click arm (no window.confirm). Browsers that block dialogs
    // ("don't show again") make confirm() always false and permanently stop submit.
    (function () {
        var disarmTimers = new WeakMap();
        var armConfirm = function (form, btn, msg) {
            form.setAttribute('data-confirm-armed', '1');
            if (btn) {
                if (!btn.getAttribute('data-confirm-orig')) {
                    btn.setAttribute('data-confirm-orig', (btn.textContent || '').trim());
                }
                btn.textContent = 'Click again to confirm';
                btn.classList.add('btn-warning');
                btn.title = msg || 'Click again to confirm';
            }
            var prev = disarmTimers.get(form);
            if (prev) { window.clearTimeout(prev); }
            disarmTimers.set(form, window.setTimeout(function () {
                form.removeAttribute('data-confirm-armed');
                if (btn && btn.getAttribute('data-confirm-orig')) {
                    btn.textContent = btn.getAttribute('data-confirm-orig');
                    btn.classList.remove('btn-warning');
                    btn.removeAttribute('title');
                }
            }, 8000));
        };
        document.addEventListener('submit', function (ev) {
            var form = ev.target;
            if (!form || !form.getAttribute) { return; }
            var msg = form.getAttribute('data-confirm');
            if (!msg) { return; }
            if (form.getAttribute('data-confirm-armed') === '1') {
                form.removeAttribute('data-confirm-armed');
                var t = disarmTimers.get(form);
                if (t) { window.clearTimeout(t); }
                return;
            }
            ev.preventDefault();
            ev.stopImmediatePropagation();
            armConfirm(form, ev.submitter || form.querySelector('button[type="submit"]'), msg);
        }, true);
        document.querySelectorAll('form[data-submitter-confirm]').forEach(function (form) {
            form.addEventListener('submit', function (ev) {
                var btn = ev.submitter;
                var msg = btn && btn.getAttribute ? btn.getAttribute('data-confirm') : null;
                if (!msg) { return; }
                if (form.getAttribute('data-confirm-armed') === '1') {
                    form.removeAttribute('data-confirm-armed');
                    return;
                }
                ev.preventDefault();
                ev.stopImmediatePropagation();
                armConfirm(form, btn, msg);
            }, true);
        });
    })();
    document.querySelectorAll('[data-check-all]').forEach(function (master) {
        master.addEventListener('change', function () {
            var root = master.closest('form') || document;
            var sel = master.getAttribute('data-check-all');
            if (!sel) { return; }
            root.querySelectorAll(sel).forEach(function (cb) { cb.checked = master.checked; });
        });
    });

    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        var back = form && form.getAttribute ? form.getAttribute('data-return') : null;
        if (!back || ev.defaultPrevented) { return; }
        ev.preventDefault();
        var btn = form.querySelector('button[type="submit"]');
        if (btn) {
            btn.disabled = true;
        }
        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin',
            redirect: 'manual'
        }).finally(function () {
            window.location.assign(back);
        });
    });

    document.addEventListener('submit', function (ev) {
        if (ev.defaultPrevented) { return; }
        var btns = ev.target.querySelectorAll('button[type="submit"][data-once]');
        btns.forEach(function (b) {
            window.setTimeout(function () {
                b.disabled = true;
                b.classList.add('disabled');
            }, 0);
        });
    });

    document.querySelectorAll('select[data-autosubmit]').forEach(function (sel) {
        sel.addEventListener('change', function () { if (sel.form) { sel.form.submit(); } });
    });

    // List header column filters: Enter or short debounce → submit (keeps sort/dir).
    (function () {
        var timers = new WeakMap();
        var submitForm = function (el) {
            var form = el.form || (el.getAttribute('form') ? document.getElementById(el.getAttribute('form')) : null);
            if (form) { form.submit(); }
        };
        document.querySelectorAll('[data-os-col-filter]').forEach(function (el) {
            if (el.tagName === 'SELECT') {
                el.addEventListener('change', function () { submitForm(el); });
                return;
            }
            el.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter') {
                    ev.preventDefault();
                    submitForm(el);
                }
            });
            el.addEventListener('input', function () {
                var prev = timers.get(el);
                if (prev) { window.clearTimeout(prev); }
                timers.set(el, window.setTimeout(function () { submitForm(el); }, 450));
            });
        });
    })();

    // Tariff import: toggle CSV vs custom panes for increment + other fields (CSP-safe).
    document.querySelectorAll('form[data-tariff-import-map]').forEach(function (form) {
        var mode = form.querySelector('[data-inc-mode]');
        var custom = form.querySelector('[data-inc-custom]');
        var csv = form.querySelector('[data-inc-csv]');
        if (mode) {
            var syncInc = function () {
                var v = mode.value;
                if (custom) { custom.hidden = v !== 'custom'; }
                if (csv) { csv.hidden = v !== 'csv'; }
            };
            mode.addEventListener('change', syncInc);
            syncInc();
        }
        form.querySelectorAll('[data-field-apply]').forEach(function (box) {
            var sel = box.querySelector('[data-field-mode]');
            var csvPane = box.querySelector('[data-field-csv]');
            var customPane = box.querySelector('[data-field-custom]');
            if (!sel) { return; }
            var syncField = function () {
                var isCustom = sel.value === 'custom';
                if (csvPane) { csvPane.hidden = isCustom; }
                if (customPane) { customPane.hidden = !isCustom; }
            };
            sel.addEventListener('change', syncField);
            syncField();
        });
    });

    // Billing → Refills: two-card UI — refill type toggles user vs provider fields (CSP-safe).
    (function () {
        var form = document.querySelector('form[data-refill-form]');
        var target = document.querySelector('[data-refill-target]');
        if (!form || !target) { return; }
        var custPane = form.querySelector('[data-refill-pane="customer"]');
        var provPane = form.querySelector('[data-refill-pane="provider"]');
        var emailPane = form.querySelector('[data-refill-pane-email]');
        var cust = form.querySelector('[data-refill-customer]');
        var prov = form.querySelector('[data-refill-provider]');
        var email = form.querySelector('[data-refill-email]');
        var hintCust = document.querySelector('[data-refill-hint="customer"]');
        var hintProv = document.querySelector('[data-refill-hint="provider"]');
        var method = form.querySelector('[data-refill-method]');
        var bankWrap = form.querySelector('[data-refill-bank-wrap]');
        var bank = form.querySelector('[data-refill-bank]');
        var emailsOn = form.getAttribute('data-refill-emails') === '1';
        if (!custPane || !provPane || !cust || !prov) { return; }

        var syncBank = function () {
            if (!bankWrap || !method) { return; }
            var show = method.value === 'bank';
            bankWrap.classList.toggle('d-none', !show);
            if (bank && !show) { bank.value = ''; }
        };

        var sync = function () {
            var provider = target.value === 'provider';
            custPane.classList.toggle('d-none', provider);
            provPane.classList.toggle('d-none', !provider);
            if (emailPane) { emailPane.classList.toggle('d-none', provider); }
            if (hintCust) { hintCust.classList.toggle('d-none', provider); }
            if (hintProv) { hintProv.classList.toggle('d-none', !provider); }

            cust.disabled = provider;
            cust.required = !provider;
            prov.disabled = !provider;
            prov.required = provider;

            if (provider) {
                cust.value = '';
                if (email) {
                    email.checked = false;
                    email.disabled = true;
                }
            } else {
                prov.value = '';
                if (email) {
                    email.disabled = !emailsOn;
                }
            }
            syncBank();
        };

        target.addEventListener('change', sync);
        if (method) { method.addEventListener('change', syncBank); }
        sync();
    })();

    // Appearance: bluish light/dark theme + font size (localStorage; Settings → Font setting).
    (function () {
        var themeKey = 'osTheme';
        var fontKey = 'osFontSize';
        var root = document.documentElement;
        var readTheme = function () {
            var t = null;
            try { t = localStorage.getItem(themeKey); } catch (e) {}
            return (t === 'dark' || t === 'light') ? t : 'light';
        };
        var readFont = function () {
            var f = null;
            try { f = localStorage.getItem(fontKey); } catch (e) {}
            return (f === 'large' || f === 'small') ? f : 'small';
        };
        var applyTheme = function (theme) {
            if (theme !== 'dark' && theme !== 'light') { theme = 'light'; }
            root.setAttribute('data-theme', theme);
            try { localStorage.setItem(themeKey, theme); } catch (e) {}
            document.querySelectorAll('[data-os-theme]').forEach(function (btn) {
                btn.classList.toggle('is-active', btn.getAttribute('data-os-theme') === theme);
            });
        };
        var applyFont = function (size) {
            if (size !== 'large' && size !== 'small') { size = 'small'; }
            root.setAttribute('data-font-size', size);
            try { localStorage.setItem(fontKey, size); } catch (e) {}
            document.querySelectorAll('[data-os-font-size]').forEach(function (btn) {
                btn.classList.toggle('is-active', btn.getAttribute('data-os-font-size') === size);
            });
        };
        applyTheme(readTheme());
        applyFont(readFont());
        document.querySelectorAll('[data-os-theme]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                applyTheme(btn.getAttribute('data-os-theme') || 'light');
            });
        });
        document.querySelectorAll('[data-os-font-size]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                applyFont(btn.getAttribute('data-os-font-size') || 'small');
            });
        });
    })();

    // Left menu: pin keeps it docked; unpin hides it (WordPress-style). Overlay until pinned again.
    var sidebar = document.getElementById('osSidebar');
    if (sidebar) {
        var pinBtn = document.getElementById('osSidebarPin');
        var openBtn = document.getElementById('osSidebarOpen');
        var backdrop = document.getElementById('osSidebarBackdrop');
        var pinKey = 'osSidebarPinned';
        var mobileNav = function () {
            return window.matchMedia('(max-width: 991.98px)').matches;
        };
        var pinned = function () {
            return !document.documentElement.classList.contains('os-sidebar-hidden');
        };
        var paintPin = function (isPinned) {
            if (!pinBtn) { return; }
            pinBtn.setAttribute('aria-pressed', isPinned ? 'true' : 'false');
            pinBtn.setAttribute('title', isPinned ? 'Unpin menu' : 'Pin menu');
            pinBtn.setAttribute('aria-label', isPinned ? 'Unpin menu' : 'Pin menu');
            var icon = pinBtn.querySelector('i');
            if (icon) {
                icon.className = isPinned ? 'bi bi-pin-angle-fill' : 'bi bi-pin-angle';
            }
        };
        var setPinned = function (isPinned) {
            document.documentElement.classList.toggle('os-sidebar-hidden', !isPinned);
            document.documentElement.classList.remove('os-sidebar-open');
            if (openBtn) { openBtn.setAttribute('aria-expanded', 'false'); }
            if (backdrop) { backdrop.hidden = true; }
            try { localStorage.setItem(pinKey, isPinned ? '1' : '0'); } catch (e) {}
            paintPin(isPinned);
        };
        var setOpen = function (open) {
            if (pinned() && !mobileNav()) { return; }
            document.documentElement.classList.toggle('os-sidebar-open', open);
            if (openBtn) { openBtn.setAttribute('aria-expanded', open ? 'true' : 'false'); }
            if (backdrop) { backdrop.hidden = !open; }
        };
        paintPin(pinned());
        if (pinBtn) {
            pinBtn.addEventListener('click', function () {
                setPinned(!pinned());
            });
        }
        if (openBtn) {
            openBtn.addEventListener('click', function () {
                setOpen(!document.documentElement.classList.contains('os-sidebar-open'));
            });
        }
        if (backdrop) {
            backdrop.addEventListener('click', function () { setOpen(false); });
        }
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') { setOpen(false); }
        });
        sidebar.querySelectorAll('a').forEach(function (link) {
            link.addEventListener('click', function () {
                if (!pinned() || mobileNav()) { setOpen(false); }
            });
        });
        sidebar.querySelectorAll('.os-side-group-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var group = btn.closest('.os-side-group');
                if (!group) { return; }
                var open = !group.classList.contains('is-open');
                group.classList.toggle('is-open', open);
                btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
        });

        // Indexed quick search for menus / pages / parameters (above Dashboard).
        (function () {
            var root = sidebar.querySelector('[data-os-menu-search]');
            if (!root) { return; }
            var input = root.querySelector('#osMenuSearch');
            var clearBtn = root.querySelector('[data-os-menu-search-clear]');
            var results = root.querySelector('[data-os-menu-search-results]');
            if (!input || !results) { return; }

            var index = [];
            try {
                // data-* attributes are entity-decoded by the browser (unlike <script> text).
                index = JSON.parse(root.getAttribute('data-os-menu-search-index') || '[]');
                if (!Array.isArray(index)) { index = []; }
            } catch (err) {
                index = [];
            }

            var activeIdx = -1;
            var currentHits = [];

            var norm = function (s) {
                return String(s || '').toLowerCase().replace(/\s+/g, ' ').trim();
            };

            var scoreEntry = function (entry, q) {
                if (!q) { return 0; }
                var title = norm(entry.title);
                var section = norm(entry.section);
                var blurb = norm(entry.blurb);
                var keywords = Array.isArray(entry.keywords) ? entry.keywords.map(norm) : [];
                var score = 0;

                if (title === q) { score = 1200; }
                else if (title.indexOf(q) === 0) { score = 1000; }
                else if ((' ' + title).indexOf(' ' + q) !== -1) { score = 860; }
                else if (title.indexOf(q) !== -1) { score = 720; }

                keywords.forEach(function (kw) {
                    if (!kw) { return; }
                    if (kw === q) { score = Math.max(score, 1100); }
                    else if (kw.indexOf(q) === 0) { score = Math.max(score, 940); }
                    else if (kw.indexOf(q) !== -1) { score = Math.max(score, 700); }
                });

                if (section.indexOf(q) === 0) { score = Math.max(score, 520); }
                else if (section.indexOf(q) !== -1) { score = Math.max(score, 400); }
                if (blurb.indexOf(q) !== -1) { score = Math.max(score, 360); }

                // Token AND: "trunk cap" matches title/keywords containing both tokens.
                var tokens = q.split(' ').filter(Boolean);
                if (tokens.length > 1) {
                    var hay = [title, section, blurb].concat(keywords).join(' ');
                    var all = tokens.every(function (t) { return hay.indexOf(t) !== -1; });
                    if (all) { score = Math.max(score, 800); }
                    else { return 0; }
                }

                if (entry.type === 'param' && score > 0) { score += 15; }
                return score;
            };

            var search = function (raw) {
                var q = norm(raw);
                if (q.length < 1) { return []; }
                var hits = [];
                index.forEach(function (entry, i) {
                    var s = scoreEntry(entry, q);
                    if (s > 0) {
                        hits.push({ score: s, entry: entry, i: i });
                    }
                });
                hits.sort(function (a, b) {
                    if (b.score !== a.score) { return b.score - a.score; }
                    var at = String(a.entry.title || '');
                    var bt = String(b.entry.title || '');
                    if (at < bt) { return -1; }
                    if (at > bt) { return 1; }
                    return a.i - b.i;
                });
                return hits.slice(0, 12);
            };

            var paintActive = function () {
                results.querySelectorAll('[data-os-menu-hit]').forEach(function (el, idx) {
                    el.classList.toggle('is-active', idx === activeIdx);
                });
            };

            var hideResults = function () {
                results.hidden = true;
                results.textContent = '';
                activeIdx = -1;
                currentHits = [];
            };

            var showResults = function (hits) {
                currentHits = hits;
                activeIdx = hits.length ? 0 : -1;
                results.textContent = '';
                if (!hits.length) {
                    var empty = document.createElement('div');
                    empty.className = 'os-menu-search-empty';
                    empty.textContent = 'No matching menus or parameters';
                    results.appendChild(empty);
                    results.hidden = false;
                    return;
                }
                hits.forEach(function (hit, idx) {
                    var entry = hit.entry || {};
                    var a = document.createElement('a');
                    a.className = 'os-menu-search-item' + (idx === 0 ? ' is-active' : '');
                    a.href = String(entry.href || entry.path || '/');
                    a.setAttribute('role', 'option');
                    a.setAttribute('data-os-menu-hit', String(idx));

                    var title = document.createElement('span');
                    title.className = 'os-menu-search-item-title';
                    var badge = document.createElement('span');
                    badge.className = 'os-menu-search-badge ' + (entry.type === 'param' ? 'is-param' : 'is-page');
                    badge.textContent = entry.type === 'param' ? 'Param' : 'Page';
                    title.appendChild(badge);
                    title.appendChild(document.createTextNode(String(entry.title || '')));

                    var meta = document.createElement('span');
                    meta.className = 'os-menu-search-item-meta';
                    if (entry.blurb) {
                        meta.textContent = String(entry.blurb);
                    } else if (entry.section) {
                        meta.textContent = 'In ' + String(entry.section);
                    }

                    a.appendChild(title);
                    a.appendChild(meta);
                    a.addEventListener('mouseenter', function () {
                        activeIdx = idx;
                        paintActive();
                    });
                    results.appendChild(a);
                });
                results.hidden = false;
            };

            var run = function () {
                var q = input.value || '';
                if (clearBtn) { clearBtn.hidden = !String(q).length; }
                if (!String(q).trim()) {
                    hideResults();
                    return;
                }
                showResults(search(q));
            };

            input.addEventListener('input', run);
            input.addEventListener('focus', run);
            input.addEventListener('keydown', function (ev) {
                if (results.hidden && (ev.key === 'ArrowDown' || ev.key === 'Enter')) {
                    run();
                }
                if (ev.key === 'Escape') {
                    hideResults();
                    input.blur();
                    return;
                }
                if (!currentHits.length) { return; }
                if (ev.key === 'ArrowDown') {
                    ev.preventDefault();
                    activeIdx = (activeIdx + 1) % currentHits.length;
                    paintActive();
                } else if (ev.key === 'ArrowUp') {
                    ev.preventDefault();
                    activeIdx = (activeIdx - 1 + currentHits.length) % currentHits.length;
                    paintActive();
                } else if (ev.key === 'Enter' && activeIdx >= 0) {
                    ev.preventDefault();
                    var link = results.querySelector('[data-os-menu-hit="' + activeIdx + '"]');
                    if (link && link.href) {
                        window.location.assign(link.href);
                    }
                }
            });
            if (clearBtn) {
                clearBtn.addEventListener('click', function () {
                    input.value = '';
                    hideResults();
                    clearBtn.hidden = true;
                    input.focus();
                });
            }
            document.addEventListener('click', function (ev) {
                if (!root.contains(ev.target)) {
                    hideResults();
                }
            });
        })();
    }

    var form = document.getElementById('billing-preview-form');
    var hint = document.getElementById('billing-live-hint');
    if (form && hint) {
        var calc = function () {
            var I = parseInt(form.elements.initial.value, 10);
            var S = parseInt(form.elements.subsequent.value, 10);
            var D = parseInt(form.elements.duration.value, 10);
            if (!(I > 0) || !(S > 0) || !(D >= 0)) { hint.textContent = ''; return; }
            var b = D === 0 ? 0 : (D <= I ? I : I + Math.ceil((D - I) / S) * S);
            hint.textContent = 'Estimated billable seconds: ' + b + ' (server result below is authoritative)';
        };
        form.addEventListener('input', calc);
        calc();
    }

    /* Magnus-style multi-select chips (codecs, etc.) — textContent only, no innerHTML */
    document.querySelectorAll('[data-os-multiselect]').forEach(function (wrap) {
        if (wrap.getAttribute('data-readonly') === '1') { return; }
        var hidden = wrap.querySelector('input[type="hidden"]');
        var chips = wrap.querySelector('[data-chips]');
        var add = wrap.querySelector('[data-add]');
        var tpl = wrap.querySelector('[data-chip-tpl]');
        if (!hidden || !chips || !add || !tpl) { return; }

        var sync = function () {
            var vals = [];
            chips.querySelectorAll('.os-ms-chip').forEach(function (chip) {
                var v = chip.getAttribute('data-value');
                if (v) { vals.push(v); }
            });
            hidden.value = vals.join(',');
            Array.prototype.forEach.call(add.options, function (opt) {
                if (!opt.value) { return; }
                opt.disabled = vals.indexOf(opt.value) !== -1;
            });
            add.value = '';
        };

        add.addEventListener('change', function () {
            var v = add.value;
            if (!v) { return; }
            var already = false;
            chips.querySelectorAll('.os-ms-chip').forEach(function (chip) {
                if (chip.getAttribute('data-value') === v) { already = true; }
            });
            if (already) { sync(); return; }
            var label = add.options[add.selectedIndex] ? add.options[add.selectedIndex].textContent : v;
            var node = tpl.content.firstElementChild.cloneNode(true);
            node.setAttribute('data-value', v);
            node.querySelector('.os-ms-chip-label').textContent = label;
            var btn = node.querySelector('[data-remove]');
            if (btn) { btn.setAttribute('aria-label', 'Remove ' + v); }
            chips.appendChild(node);
            sync();
        });

        chips.addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-remove]');
            if (!btn || !chips.contains(btn)) { return; }
            var chip = btn.closest('.os-ms-chip');
            if (chip) { chip.remove(); }
            sync();
        });

        sync();
    });

    /* Trunk-group waterfall: drag/drop order + on/off + last-hour sort presets */
    document.querySelectorAll('[data-os-waterfall]').forEach(function (root) {
        if (root.getAttribute('data-readonly') === '1') { return; }
        var onList = root.querySelector('[data-wf-on]');
        var offList = root.querySelector('[data-wf-off]');
        var onInput = root.querySelector('[data-wf-on-input]');
        var offInput = root.querySelector('[data-wf-off-input]');
        var add = root.querySelector('[data-wf-add]');
        var flow = root.querySelector('[data-wf-flow]');
        var tpl = root.querySelector('[data-wf-row-tpl]');
        if (!onList || !offList || !onInput || !offInput || !tpl) { return; }

        var dragEl = null;

        var ordinal = function (n) {
            var v = n % 100;
            if (v >= 11 && v <= 13) { return n + 'th'; }
            return n + (['th', 'st', 'nd', 'rd', 'th', 'th', 'th', 'th', 'th', 'th'][n % 10] || 'th');
        };

        var clearEmpty = function () {
            var empty = root.querySelector('[data-wf-empty-on]');
            if (onList.children.length === 0) {
                if (!empty) {
                    empty = document.createElement('div');
                    empty.className = 'os-wf-empty';
                    empty.setAttribute('data-wf-empty-on', '1');
                    empty.textContent = 'No trunks on yet — add one below, then drag to set order.';
                    onList.insertAdjacentElement('afterend', empty);
                }
            } else if (empty) {
                empty.remove();
            }
        };

        var refreshRanks = function () {
            var best = null;
            var bestAsr = -1;
            Array.prototype.forEach.call(onList.querySelectorAll('[data-wf-row]'), function (row, i) {
                var rank = row.querySelector('[data-wf-rank]');
                if (rank) {
                    rank.textContent = ordinal(i + 1);
                    rank.classList.remove('is-off');
                }
                row.classList.remove('is-off');
                var tog = row.querySelector('[data-wf-toggle]');
                if (tog) { tog.checked = true; }
                var asr = parseFloat(row.getAttribute('data-asr') || '0');
                var attempts = parseInt(row.getAttribute('data-attempts') || '0', 10);
                if (attempts > 0 && asr > bestAsr) {
                    bestAsr = asr;
                    best = row;
                }
            });
            Array.prototype.forEach.call(offList.querySelectorAll('[data-wf-row]'), function (row) {
                var rank = row.querySelector('[data-wf-rank]');
                if (rank) {
                    rank.textContent = 'Off';
                    rank.classList.add('is-off');
                }
                row.classList.add('is-off');
                var tog = row.querySelector('[data-wf-toggle]');
                if (tog) { tog.checked = false; }
                var top = row.querySelector('[data-wf-top]');
                if (top) { top.hidden = true; }
            });
            Array.prototype.forEach.call(onList.querySelectorAll('[data-wf-row]'), function (row) {
                var top = row.querySelector('[data-wf-top]');
                if (top) { top.hidden = row !== best; }
            });
        };

        var sync = function () {
            var onIds = [];
            var names = [];
            Array.prototype.forEach.call(onList.querySelectorAll('[data-wf-row]'), function (row) {
                var id = row.getAttribute('data-id');
                if (id) {
                    onIds.push(id);
                    var nm = row.querySelector('.os-wf-name, [data-wf-name]');
                    names.push(nm ? nm.textContent : ('#' + id));
                }
            });
            var offIds = [];
            Array.prototype.forEach.call(offList.querySelectorAll('[data-wf-row]'), function (row) {
                var id = row.getAttribute('data-id');
                if (id) { offIds.push(id); }
            });
            onInput.value = onIds.join(',');
            offInput.value = offIds.join(',');
            if (flow) {
                flow.textContent = '';
                if (names.length === 0) {
                    flow.textContent = 'Add trunks to build your waterfall.';
                } else {
                    var lead = document.createElement('span');
                    lead.textContent = 'Each call → ';
                    flow.appendChild(lead);
                    names.forEach(function (name, i) {
                        if (i > 0) {
                            var arrow = document.createElement('span');
                            arrow.textContent = ' → ';
                            flow.appendChild(arrow);
                        }
                        var step = document.createElement('span');
                        step.className = 'os-wf-step';
                        var em = document.createElement('em');
                        em.textContent = String(i + 1);
                        step.appendChild(em);
                        var strong = document.createElement('strong');
                        strong.textContent = name;
                        step.appendChild(strong);
                        flow.appendChild(step);
                    });
                    var stop = document.createElement('span');
                    stop.textContent = ' → then stops';
                    flow.appendChild(stop);
                }
            }
            if (add) {
                var used = onIds.concat(offIds);
                Array.prototype.forEach.call(add.options, function (opt) {
                    if (!opt.value) { return; }
                    opt.disabled = used.indexOf(opt.value) !== -1;
                });
                add.value = '';
            }
            refreshRanks();
            clearEmpty();
        };

        var bindRow = function (row) {
            row.setAttribute('draggable', 'true');
            row.addEventListener('dragstart', function (ev) {
                dragEl = row;
                row.classList.add('is-dragging');
                if (ev.dataTransfer) {
                    ev.dataTransfer.effectAllowed = 'move';
                    try { ev.dataTransfer.setData('text/plain', row.getAttribute('data-id') || ''); } catch (e) {}
                }
            });
            row.addEventListener('dragend', function () {
                row.classList.remove('is-dragging');
                root.querySelectorAll('.is-drag-over').forEach(function (el) { el.classList.remove('is-drag-over'); });
                dragEl = null;
                sync();
            });
            var tog = row.querySelector('[data-wf-toggle]');
            if (tog) {
                tog.addEventListener('change', function () {
                    if (tog.checked) {
                        onList.appendChild(row);
                    } else {
                        offList.appendChild(row);
                    }
                    sync();
                });
            }
            var removeBtn = row.querySelector('[data-wf-remove]');
            if (removeBtn && !removeBtn._wfBound) {
                removeBtn._wfBound = true;
                removeBtn.addEventListener('click', function (ev) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    row.remove();
                    sync();
                });
            }
        };

        var placeBefore = function (list, target, moving) {
            if (!moving || moving === target) { return; }
            var rect = target.getBoundingClientRect();
            var before = (window.event && window.event.clientY < rect.top + rect.height / 2);
            // fallback: use last dragover Y stored on element
            var y = target._wfY;
            if (typeof y === 'number') {
                before = y < rect.top + rect.height / 2;
            }
            if (before) {
                list.insertBefore(moving, target);
            } else {
                list.insertBefore(moving, target.nextSibling);
            }
        };

        var bindList = function (list) {
            list.addEventListener('dragover', function (ev) {
                ev.preventDefault();
                if (!dragEl) { return; }
                var target = ev.target.closest('[data-wf-row]');
                list.querySelectorAll('.is-drag-over').forEach(function (el) { el.classList.remove('is-drag-over'); });
                if (target && list.contains(target) && target !== dragEl) {
                    target._wfY = ev.clientY;
                    target.classList.add('is-drag-over');
                    placeBefore(list, target, dragEl);
                } else if (!target) {
                    list.appendChild(dragEl);
                }
            });
            list.addEventListener('drop', function (ev) {
                ev.preventDefault();
                sync();
            });
        };

        bindList(onList);
        bindList(offList);
        onList.querySelectorAll('[data-wf-row]').forEach(bindRow);
        offList.querySelectorAll('[data-wf-row]').forEach(bindRow);

        root.querySelectorAll('[data-wf-sort]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var key = btn.getAttribute('data-wf-sort');
                var attr = key === 'long' ? 'data-long-acd' : 'data-asr';
                var rows = Array.prototype.slice.call(onList.querySelectorAll('[data-wf-row]'));
                rows.sort(function (a, b) {
                    var av = parseFloat(a.getAttribute(attr) || '0');
                    var bv = parseFloat(b.getAttribute(attr) || '0');
                    if (bv !== av) { return bv - av; }
                    return parseInt(b.getAttribute('data-attempts') || '0', 10) - parseInt(a.getAttribute('data-attempts') || '0', 10);
                });
                rows.forEach(function (row) { onList.appendChild(row); });
                sync();
            });
        });

        if (add) {
            add.addEventListener('change', function () {
                var v = add.value;
                if (!v) { return; }
                var opt = add.options[add.selectedIndex];
                var node = tpl.content.firstElementChild.cloneNode(true);
                node.setAttribute('data-id', v);
                node.setAttribute('data-asr', opt.getAttribute('data-asr') || '0');
                node.setAttribute('data-acd', opt.getAttribute('data-acd') || '0');
                node.setAttribute('data-long-acd', opt.getAttribute('data-long-acd') || '0');
                node.setAttribute('data-attempts', opt.getAttribute('data-attempts') || '0');
                var nameEl = node.querySelector('[data-wf-name]');
                if (nameEl) { nameEl.textContent = opt.getAttribute('data-name') || opt.textContent; }
                var car = node.querySelector('[data-wf-carrier]');
                var carrier = opt.getAttribute('data-carrier') || '';
                if (car) {
                    if (carrier) {
                        car.textContent = carrier;
                        car.hidden = false;
                    } else {
                        car.hidden = true;
                    }
                }
                var asr = parseFloat(opt.getAttribute('data-asr') || '0');
                var meter = node.querySelector('[data-wf-meter]');
                var fill = node.querySelector('[data-wf-meter-fill]');
                if (meter) {
                    meter.classList.remove('is-good', 'is-mid', 'is-low');
                    meter.classList.add(asr >= 70 ? 'is-good' : (asr >= 40 ? 'is-mid' : 'is-low'));
                }
                if (fill) { fill.style.width = Math.max(0, Math.min(100, asr)) + '%'; }
                var asrEl = node.querySelector('[data-wf-asr]');
                if (asrEl) { asrEl.textContent = String(Math.round(asr)); }
                var ansEl = node.querySelector('[data-wf-answered]');
                if (ansEl) { ansEl.textContent = opt.getAttribute('data-answered') || '0'; }
                var failEl = node.querySelector('[data-wf-failed]');
                if (failEl) { failEl.textContent = opt.getAttribute('data-failed') || '0'; }
                var acdEl = node.querySelector('[data-wf-acd-label]');
                if (acdEl) { acdEl.textContent = opt.getAttribute('data-acd-label') || '0s'; }
                var attEl = node.querySelector('[data-wf-attempts]');
                if (attEl) { attEl.textContent = opt.getAttribute('data-attempts') || '0'; }
                var shareEl = node.querySelector('[data-wf-share]');
                if (shareEl) { shareEl.textContent = String(Math.round(parseFloat(opt.getAttribute('data-share') || '0'))); }
                var tog = node.querySelector('[data-wf-toggle]');
                if (tog) { tog.setAttribute('aria-label', 'Use ' + (opt.getAttribute('data-name') || v) + ' for calls'); }
                onList.appendChild(node);
                bindRow(node);
                sync();
            });
        }

        sync();
    });

    /* Live concurrent CC pill (allowed / using) — poll every 10s */
    document.querySelectorAll('[data-os-cc]').forEach(function (el) {
        var url = el.getAttribute('data-url');
        var out = el.querySelector('[data-os-cc-value]');
        if (!url || !out) { return; }
        var tick = function () {
            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                    if (!data) { return; }
                    var allowed = data.unlimited ? '∞' : String(data.allowed != null ? data.allowed : '—');
                    out.textContent = allowed + ' / ' + String(data.using != null ? data.using : '—');
                })
                .catch(function () { /* keep last */ });
        };
        tick();
        window.setInterval(tick, 10000);
    });

    /* Live dial stats (concurrent + CPS) — Calls Online / Dial Lab */
    document.querySelectorAll('[data-os-dial-stats]').forEach(function (root) {
        var url = root.getAttribute('data-url');
        if (!url) { return; }
        var interval = parseInt(root.getAttribute('data-interval') || '2000', 10);
        if (!(interval >= 1000)) { interval = 2000; }
        var tick = function () {
            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                    if (!data) { return; }
                    ['concurrent', 'trying', 'ringing', 'connected', 'cps'].forEach(function (k) {
                        root.querySelectorAll('[data-ds="' + k + '"]').forEach(function (node) {
                            if (data[k] != null) { node.textContent = String(data[k]); }
                        });
                    });
                    if (data.sip && data.sip.using != null) {
                        root.querySelectorAll('[data-ds="sip-using"]').forEach(function (node) {
                            var max = data.sip.unlimited_channels ? '∞' : String(data.sip.max_channels);
                            node.textContent = String(data.sip.using) + ' / ' + max;
                        });
                    }
                })
                .catch(function () { /* keep last */ });
        };
        tick();
        window.setInterval(tick, interval);
    });

    /* Dashboard attention carousel (< > + auto-slide + 15-min dismiss). */
    function osInitAttentionSliders(scope) {
        var root = scope || document;
        var storeKey = 'os_attn_snooze_v1';
        var readSnooze = function () {
            try {
                var raw = window.localStorage.getItem(storeKey);
                var map = raw ? JSON.parse(raw) : {};
                if (!map || typeof map !== 'object') { return {}; }
                var now = Date.now();
                var cleaned = {};
                Object.keys(map).forEach(function (k) {
                    var until = parseInt(map[k], 10) || 0;
                    if (until > now) { cleaned[k] = until; }
                });
                return cleaned;
            } catch (e) { return {}; }
        };
        var writeSnooze = function (map) {
            try { window.localStorage.setItem(storeKey, JSON.stringify(map)); } catch (e) { /* ignore */ }
        };
        // Live countdowns on ASR cool-down attention cards (client stamp; avoids server/browser clock skew).
        if (!window.__osAttnRemainTick) {
            Array.prototype.forEach.call(document.querySelectorAll('[data-os-attn-remain]'), function (el) {
                if (!el.getAttribute('data-remain-at-client')) {
                    el.setAttribute('data-remain-at', String(Date.now()));
                    el.setAttribute('data-remain-at-client', '1');
                }
            });
            window.__osAttnRemainTick = setInterval(function () {
                var now = Date.now();
                Array.prototype.forEach.call(document.querySelectorAll('[data-os-attn-remain]'), function (el) {
                    if (!el.getAttribute('data-remain-at-client')) {
                        el.setAttribute('data-remain-at', String(now));
                        el.setAttribute('data-remain-at-client', '1');
                    }
                    var base = parseInt(el.getAttribute('data-remain-sec') || '0', 10) || 0;
                    var at = parseInt(el.getAttribute('data-remain-at') || String(now), 10) || now;
                    var rem = Math.max(0, base - Math.floor((now - at) / 1000));
                    var m = Math.floor(rem / 60);
                    var s = rem % 60;
                    el.textContent = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
                });
            }, 1000);
        }
        Array.prototype.forEach.call(root.querySelectorAll('[data-os-attention-slider]'), function (slider) {
            if (slider.getAttribute('data-os-attn-ready') === '1') { return; }
            var snoozeMs = parseInt(slider.getAttribute('data-os-attn-snooze-ms') || '900000', 10);
            if (!snoozeMs || snoozeMs < 60000) { snoozeMs = 900000; }
            var snoozed = readSnooze();
            var allSlides = Array.prototype.slice.call(slider.querySelectorAll('[data-os-attn-slide]'));
            allSlides.forEach(function (s) {
                var key = s.getAttribute('data-os-attn-key') || '';
                if (key && snoozed[key]) {
                    s.classList.add('is-snoozed');
                    s.setAttribute('hidden', 'hidden');
                }
            });
            var slides = allSlides.filter(function (s) { return !s.classList.contains('is-snoozed'); });
            var dotsWrap = slider.querySelector('[data-os-attn-dots]');
            var rebuildDots = function () {
                if (!dotsWrap) { return []; }
                dotsWrap.innerHTML = '';
                if (slides.length <= 1) {
                    dotsWrap.setAttribute('hidden', 'hidden');
                    return [];
                }
                dotsWrap.removeAttribute('hidden');
                return slides.map(function (_s, i) {
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'os-attention-dot' + (i === 0 ? ' is-active' : '');
                    b.setAttribute('data-os-attn-dot', String(i));
                    b.setAttribute('aria-label', 'Show attention ' + (i + 1));
                    dotsWrap.appendChild(b);
                    return b;
                });
            };
            var dots = rebuildDots();
            var updateLabels = function () {
                slides.forEach(function (s, i) {
                    var pos = s.querySelector('[data-os-attn-pos]');
                    var tot = s.querySelector('[data-os-attn-total]');
                    if (pos) { pos.textContent = String(i + 1); }
                    if (tot) { tot.textContent = String(slides.length); }
                });
            };
            updateLabels();
            if (slides.length === 0) {
                slider.setAttribute('hidden', 'hidden');
                slider.setAttribute('data-os-attn-ready', '1');
                return;
            }
            var idx = 0;
            var timer = null;
            var interval = parseInt(slider.getAttribute('data-interval') || '6000', 10);
            if (!interval || interval < 2500) { interval = 6000; }
            var show = function (n) {
                if (!slides.length) { return; }
                idx = ((n % slides.length) + slides.length) % slides.length;
                slides.forEach(function (s, i) {
                    var on = i === idx;
                    s.classList.toggle('is-active', on);
                    s.setAttribute('aria-hidden', on ? 'false' : 'true');
                });
                dots.forEach(function (d, i) {
                    d.classList.toggle('is-active', i === idx);
                });
            };
            var stop = function () {
                if (timer) { window.clearInterval(timer); timer = null; }
            };
            var start = function () {
                stop();
                if (slides.length <= 1) { return; }
                timer = window.setInterval(function () { show(idx + 1); }, interval);
            };
            var dismissCurrent = function (slide) {
                var key = slide.getAttribute('data-os-attn-key') || '';
                if (key) {
                    snoozed = readSnooze();
                    snoozed[key] = Date.now() + snoozeMs;
                    writeSnooze(snoozed);
                }
                slide.classList.add('is-snoozed');
                slide.setAttribute('hidden', 'hidden');
                slide.classList.remove('is-active');
                slides = allSlides.filter(function (s) { return !s.classList.contains('is-snoozed'); });
                dots = rebuildDots();
                updateLabels();
                if (!slides.length) {
                    stop();
                    slider.setAttribute('hidden', 'hidden');
                    return;
                }
                show(Math.min(idx, slides.length - 1));
                start();
            };
            Array.prototype.forEach.call(slider.querySelectorAll('[data-os-attn-dismiss]'), function (btn) {
                btn.addEventListener('click', function (ev) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    var slide = btn.closest('[data-os-attn-slide]');
                    if (slide) { dismissCurrent(slide); }
                });
            });
            var prev = slider.querySelector('[data-os-attn-prev]');
            var next = slider.querySelector('[data-os-attn-next]');
            if (prev) {
                prev.addEventListener('click', function () { show(idx - 1); start(); });
            }
            if (next) {
                next.addEventListener('click', function () { show(idx + 1); start(); });
            }
            dots.forEach(function (d) {
                d.addEventListener('click', function () {
                    var n = parseInt(d.getAttribute('data-os-attn-dot') || '0', 10);
                    show(n);
                    start();
                });
            });
            if (dotsWrap) {
                dotsWrap.addEventListener('click', function (ev) {
                    var t = ev.target;
                    if (!t || !t.getAttribute) { return; }
                    if (!t.hasAttribute('data-os-attn-dot')) { return; }
                    var n = parseInt(t.getAttribute('data-os-attn-dot') || '0', 10);
                    show(n);
                    start();
                });
            }
            slider.addEventListener('mouseenter', stop);
            slider.addEventListener('mouseleave', start);
            slider.setAttribute('data-os-attn-ready', '1');
            show(0);
            start();
        });
    }
    osInitAttentionSliders(document);

    /* Admin dashboard — load KPI / money / report sections one-by-one (spread CPU). */
    (function () {
        var root = document.querySelector('[data-os-dash-lazy]');
        if (!root) { return; }
        var base = root.getAttribute('data-url');
        if (!base) { return; }
        var nodes = Array.prototype.slice.call(root.querySelectorAll('[data-dash-section]'));
        if (!nodes.length) { return; }
        var i = 0;
        var loadNext = function () {
            if (i >= nodes.length) { return; }
            var el = nodes[i++];
            var name = el.getAttribute('data-dash-section');
            if (!name) { loadNext(); return; }
            var sep = base.indexOf('?') >= 0 ? '&' : '?';
            fetch(base + sep + 'section=' + encodeURIComponent(name), {
                credentials: 'same-origin',
                headers: { 'Accept': 'text/html' }
            })
                .then(function (r) { return r.ok ? r.text() : Promise.reject(new Error('bad')); })
                .then(function (html) {
                    el.innerHTML = html;
                    osInitAttentionSliders(el);
                })
                .catch(function () {
                    el.innerHTML = '<div class="alert alert-warning mb-0">Could not load this section. Refresh to retry.</div>';
                })
                .then(function () {
                    // 2s gap so MySQL/CPU can breathe between heavy CDR packs.
                    window.setTimeout(loadNext, 2000);
                });
        };
        // Let host metrics request start first, then pull sections sequentially.
        window.setTimeout(loadNext, 2000);
    })();

    /* Admin host resources — poll every 10s */
    document.querySelectorAll('[data-os-host]').forEach(function (root) {
        var url = root.getAttribute('data-url');
        if (!url) { return; }
        var setMeter = function (key, pct) {
            var meter = root.querySelector('[data-h-meter="' + key + '"]');
            if (!meter) { return; }
            var fill = meter.querySelector('span');
            var n = Math.max(0, Math.min(100, Number(pct) || 0));
            if (fill) { fill.style.width = n + '%'; }
            meter.classList.remove('is-warn', 'is-hot');
            if (n >= 90) { meter.classList.add('is-hot'); }
            else if (n >= 75) { meter.classList.add('is-warn'); }
        };
        var tick = function () {
            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                    if (!data) { return; }
                    Object.keys(data).forEach(function (k) {
                        root.querySelectorAll('[data-h="' + k + '"]').forEach(function (node) {
                            node.textContent = String(data[k]);
                        });
                    });
                    setMeter('cpu_pct', data.cpu_pct);
                    setMeter('ram_pct', data.ram_pct);
                    setMeter('disk_pct', data.disk_pct);
                })
                .catch(function () { /* keep last */ });
        };
        tick();
        window.setInterval(tick, 10000);
    });

    /* SIP Users Live column / IPs tab — poll OPTIONS RTT from this switch */
    (function () {
        function msClass(ms) {
            if (ms == null || !(ms > 0)) { return ''; }
            if (ms < 80) { return 'text-success'; }
            if (ms < 200) { return 'text-warning'; }
            return 'text-danger';
        }
        function peerCardClass(online, ms) {
            if (!online) { return 'os-ip-latency-card--off'; }
            if (ms != null && ms > 0) {
                if (ms < 80) { return 'os-ip-latency-card--ok'; }
                if (ms < 200) { return 'os-ip-latency-card--warn'; }
                return 'os-ip-latency-card--bad';
            }
            return 'os-ip-latency-card--ok';
        }
        function paintCell(cell, item) {
            if (!cell || !item) { return; }
            var online = !!item.online;
            var ms = (item.ms != null && Number(item.ms) > 0) ? Number(item.ms) : null;
            var state = String(item.state || (online ? 'IP AUTH' : 'offline'));
            var fwBlocked = !!item.asr_fw_blocked || String(state).toLowerCase() === 'asr blocked';
            var peers = Array.isArray(item.peers) ? item.peers : [];
            var dot = cell.querySelector('[data-os-sip-live-dot]');
            var label = cell.querySelector('[data-os-sip-live-ms]') || cell;
            if (dot) {
                dot.classList.toggle('os-presence-dot--on', online && !fwBlocked);
                dot.classList.toggle('os-presence-dot--off', !online || fwBlocked);
                dot.setAttribute('title', fwBlocked ? 'ASR cool-down firewall DENY' : state);
                dot.setAttribute('aria-label', fwBlocked ? 'Blocked' : (online ? 'Online' : 'Offline'));
            }
            if (fwBlocked) {
                label.className = 'small text-danger';
                label.setAttribute('data-os-sip-live-ms', '');
                label.setAttribute('title', 'SIP IP blocked by ASR cool-down');
                label.textContent = 'blocked';
            } else if (online && ms != null) {
                label.className = 'os-mono ' + msClass(ms);
                label.setAttribute('data-os-sip-live-ms', '');
                label.removeAttribute('title');
                label.textContent = ms + ' ms';
            } else if (online) {
                label.className = 'small text-muted';
                label.setAttribute('data-os-sip-live-ms', '');
                label.removeAttribute('title');
                label.textContent = state || 'IP AUTH';
            } else {
                label.className = 'small text-muted';
                label.setAttribute('data-os-sip-live-ms', '');
                label.removeAttribute('title');
                label.textContent = 'offline';
            }
            var hint = cell.querySelector('[data-os-sip-live-hint]');
            if (peers.length > 1) {
                var rowsHtml = '';
                peers.forEach(function (p) {
                    var ip = String(p.ip || '');
                    if (!ip) { return; }
                    var port = Number(p.port || 5060);
                    var pOnline = !!p.online;
                    var pMs = (p.ms != null && Number(p.ms) > 0) ? Number(p.ms) : null;
                    var pState = String(p.state || (pOnline ? 'IP AUTH' : 'offline'));
                    var msLbl = (pOnline && pMs != null) ? (pMs + ' ms') : (pOnline ? pState : 'offline');
                    rowsHtml += '<div class="os-live-hint-row"><span class="os-mono">' + ip + (port > 0 ? ':' + port : '') + '</span><span class="os-mono">' + msLbl + '</span></div>';
                });
                if (!hint) {
                    hint = document.createElement('span');
                    hint.className = 'os-live-hint';
                    hint.setAttribute('data-os-sip-live-hint', '');
                    hint.setAttribute('tabindex', '0');
                    hint.setAttribute('title', 'All peer IPs');
                    hint.innerHTML = '<span class="os-live-hint-badge"></span><span class="os-live-hint-box" data-os-sip-live-hint-box></span>';
                    cell.appendChild(hint);
                }
                var badge = hint.querySelector('.os-live-hint-badge');
                var box = hint.querySelector('[data-os-sip-live-hint-box]');
                if (badge) { badge.textContent = '+' + peers.length; }
                if (box) { box.innerHTML = rowsHtml; }
                hint.hidden = false;
            } else if (hint) {
                hint.hidden = true;
            }
        }
        function paintPeerCard(card, peer) {
            if (!card || !peer) { return; }
            var online = !!peer.online;
            var ms = (peer.ms != null && Number(peer.ms) > 0) ? Number(peer.ms) : null;
            var state = String(peer.state || (online ? 'IP AUTH' : 'offline'));
            var fwBlocked = !!peer.asr_fw_blocked || String(state).toLowerCase() === 'asr blocked';
            card.classList.remove('os-ip-latency-card--ok', 'os-ip-latency-card--warn', 'os-ip-latency-card--bad', 'os-ip-latency-card--off');
            card.classList.add(fwBlocked ? 'os-ip-latency-card--off' : peerCardClass(online, ms));
            var dot = card.querySelector('[data-os-sip-live-dot]');
            var label = card.querySelector('[data-os-sip-live-ms]');
            if (dot) {
                dot.classList.toggle('os-presence-dot--on', online && !fwBlocked);
                dot.classList.toggle('os-presence-dot--off', !online || fwBlocked);
                dot.setAttribute('title', fwBlocked ? 'ASR cool-down firewall DENY' : state);
            }
            if (!label) { return; }
            if (fwBlocked) {
                label.innerHTML = '<span class="text-danger">blocked</span>';
            } else if (online && ms != null) {
                label.innerHTML = '<span class="os-mono">' + ms + ' ms</span>';
            } else if (online) {
                label.innerHTML = '<span class="text-muted">' + (state || 'IP AUTH') + '</span>';
            } else {
                label.innerHTML = '<span class="text-muted">offline</span>';
            }
        }

        document.querySelectorAll('[data-os-sip-live]').forEach(function (root) {
            var url = root.getAttribute('data-url');
            if (!url) { return; }
            var interval = parseInt(root.getAttribute('data-interval') || '10000', 10);
            if (!(interval >= 5000)) { interval = 10000; }
            var busy = false;
            var tick = function () {
                if (busy) { return; }
                var rows = Array.prototype.slice.call(root.querySelectorAll('[data-os-sip-live-row][data-id]'));
                if (!rows.length) { return; }
                var ids = rows.map(function (tr) { return tr.getAttribute('data-id'); }).filter(Boolean);
                var q = url + (url.indexOf('?') >= 0 ? '&' : '?') + 'ids=' + encodeURIComponent(ids.join(','));
                var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
                var timer = ctrl ? window.setTimeout(function () { try { ctrl.abort(); } catch (e) {} }, 8000) : null;
                busy = true;
                fetch(q, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctrl ? ctrl.signal : undefined })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (data) {
                        if (!data || !Array.isArray(data.items)) { return; }
                        var byId = {};
                        data.items.forEach(function (it) { byId[String(it.id)] = it; });
                        rows.forEach(function (tr) {
                            var id = tr.getAttribute('data-id');
                            var item = byId[String(id)];
                            if (!item) { return; }
                            paintCell(tr.querySelector('[data-os-sip-live-cell]'), item);
                        });
                    })
                    .catch(function () { /* keep last */ })
                    .finally(function () {
                        if (timer) { window.clearTimeout(timer); }
                        busy = false;
                    });
            };
            tick();
            window.setInterval(tick, interval);
        });

        document.querySelectorAll('[data-os-sip-live-ips]').forEach(function (root) {
            var url = root.getAttribute('data-url');
            var id = root.getAttribute('data-id');
            if (!url || !id) { return; }
            var interval = parseInt(root.getAttribute('data-interval') || '10000', 10);
            if (!(interval >= 5000)) { interval = 10000; }
            var busy = false;
            var tick = function () {
                if (busy) { return; }
                var q = url + (url.indexOf('?') >= 0 ? '&' : '?') + 'id=' + encodeURIComponent(id);
                var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
                var timer = ctrl ? window.setTimeout(function () { try { ctrl.abort(); } catch (e) {} }, 8000) : null;
                busy = true;
                fetch(q, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctrl ? ctrl.signal : undefined })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (data) {
                        if (!data || !Array.isArray(data.items) || !data.items.length) { return; }
                        var item = data.items[0];
                        var peers = Array.isArray(item.peers) ? item.peers : [];
                        var byIp = {};
                        peers.forEach(function (p) { byIp[String(p.ip)] = p; });
                        root.querySelectorAll('[data-os-sip-live-peer][data-ip]').forEach(function (card) {
                            var peer = byIp[card.getAttribute('data-ip')];
                            if (peer) { paintPeerCard(card, peer); }
                        });
                    })
                    .catch(function () { /* keep last */ })
                    .finally(function () {
                        if (timer) { window.clearTimeout(timer); }
                        busy = false;
                    });
            };
            tick();
            window.setInterval(tick, interval);
        });
    })();

    // SIP Users: Dynamic vs IP based — password / Allowed IPs / port
    document.querySelectorAll('[data-os-sip-auth]').forEach(function (root) {
        var modeEl = root.querySelector('#f_connection_mode');
        var hostEl = root.querySelector('#f_sip_host');
        var passWrap = root.querySelector('#f_password');
        var hostWrap = hostEl ? hostEl.closest('.col-12, .col-md-6') : null;
        var passCol = passWrap ? passWrap.closest('.col-12, .col-md-6') : null;
        var portEl = root.querySelector('#f_sip_port');
        var portCol = portEl ? portEl.closest('.col-12, .col-md-6') : null;
        if (!modeEl) { return; }

        var apply = function () {
            var mode = String(modeEl.value || 'dynamic');
            var ip = mode === 'ip';
            if (passCol) {
                passCol.classList.toggle('d-none', ip);
                if (passWrap) {
                    passWrap.required = !ip && passWrap.hasAttribute('data-force-required');
                    if (ip) { passWrap.value = ''; }
                }
            }
            if (hostWrap) {
                // Username/password: hide IPs and force dynamic. IP based: show multiline IP field.
                hostWrap.classList.toggle('d-none', !ip);
            }
            if (hostEl) {
                if (!ip) {
                    hostEl.value = 'dynamic';
                    hostEl.readOnly = true;
                } else {
                    hostEl.readOnly = false;
                    if (String(hostEl.value).toLowerCase() === 'dynamic') {
                        hostEl.value = '';
                    }
                    hostEl.placeholder = 'One IP per line\n192.0.2.10\n203.0.113.20';
                }
            }
            if (portCol) {
                portCol.classList.toggle('d-none', !ip);
            }
        };

        modeEl.addEventListener('change', function () {
            var next = String(modeEl.value || 'dynamic');
            if (next === 'dynamic') {
                if (hostEl && String(hostEl.value).toLowerCase() !== 'dynamic' && String(hostEl.value).trim() !== '') {
                    if (passWrap) {
                        passWrap.setAttribute('data-force-required', '1');
                        passWrap.required = true;
                        window.alert('Switched to username/password. Allowed IPs were cleared. Enter a SIP password before saving.');
                    }
                }
                if (hostEl) { hostEl.value = 'dynamic'; }
            }
            apply();
        });
        apply();
    });

    // Trunks: Auth IP hides username/password; Register/Invite shows them.
    document.querySelectorAll('[data-os-trunk-auth]').forEach(function (root) {
        var modeEl = root.querySelector('#f_auth_mode');
        var userEl = root.querySelector('#f_auth_username');
        var passEl = root.querySelector('#f_auth_secret');
        if (!modeEl) { return; }
        var userCol = userEl ? userEl.closest('.col-12, .col-md-6') : null;
        var passCol = passEl ? passEl.closest('.col-12, .col-md-6') : null;
        var apply = function () {
            var ip = String(modeEl.value || 'ip') === 'ip';
            if (userCol) { userCol.classList.toggle('d-none', ip); }
            if (passCol) { passCol.classList.toggle('d-none', ip); }
            if (ip) {
                if (userEl) { userEl.value = ''; userEl.required = false; }
                if (passEl) { passEl.value = ''; passEl.required = false; }
            } else if (userEl) {
                userEl.required = true;
            }
        };
        modeEl.addEventListener('change', apply);
        apply();
    });

    // Max call duration: Default (0) vs custom seconds.
    document.querySelectorAll('[data-os-duration]').forEach(function (box) {
        var mode = box.querySelector('[data-duration-mode]');
        var hidden = box.querySelector('[data-duration-value]');
        var custom = box.querySelector('[data-duration-custom]');
        var hint = box.querySelector('[data-duration-hint]');
        if (!mode || !hidden || !custom) { return; }
        var min = parseInt(custom.getAttribute('min') || '60', 10) || 60;
        var max = parseInt(custom.getAttribute('max') || '604800', 10) || 604800;
        var sync = function () {
            var isDefault = String(mode.value) === 'default';
            custom.disabled = isDefault;
            if (isDefault) {
                hidden.value = '0';
                custom.value = '';
                if (hint) { hint.textContent = 'Uses Settings → Prepaid hard max call duration.'; }
            } else {
                var n = parseInt(String(custom.value || '').replace(/[^\d]/g, ''), 10);
                if (!n || n < min) { n = min; }
                if (n > max) { n = max; }
                custom.value = String(n);
                hidden.value = String(n);
                if (hint) { hint.textContent = 'Enter ' + min + '–' + max + ' seconds.'; }
            }
        };
        mode.addEventListener('change', function () {
            if (String(mode.value) === 'custom' && !custom.value) {
                custom.value = String(min);
            }
            sync();
            if (String(mode.value) === 'custom') { custom.focus(); }
        });
        custom.addEventListener('input', function () {
            if (String(mode.value) !== 'custom') { return; }
            var raw = String(custom.value || '').replace(/[^\d]/g, '');
            custom.value = raw;
            if (raw !== '') {
                var n = parseInt(raw, 10);
                if (n > max) {
                    n = max;
                    custom.value = String(n);
                }
                hidden.value = String(n);
            }
        });
        custom.addEventListener('change', sync);
        sync();
    });
})();

/* Recording player and row checkboxes. Kept in this file because CSP blocks inline scripts. */
(function () {
    'use strict';

    var bar = document.getElementById('os-player');
    var audio = document.getElementById('os-player-audio');
    var label = document.getElementById('os-player-label');
    var dl = document.getElementById('os-player-dl');
    if (bar && audio && label && dl) {
        audio.addEventListener('error', function () {
            label.textContent = 'This recording could not be played';
        });
        document.addEventListener('click', function (ev) {
            var btn = ev.target.closest ? ev.target.closest('[data-os-play]') : null;
            if (!btn) { return; }
            ev.preventDefault();
            var src = btn.getAttribute('data-src') || '';
            var down = btn.getAttribute('data-download') || src;
            var text = btn.getAttribute('data-label') || 'Recording';
            if (!src) { return; }
            bar.hidden = false;
            document.body.style.paddingBottom = '4.5rem';
            label.textContent = text;
            dl.href = down;
            audio.pause();
            audio.src = src;
            audio.load();
            var play = audio.play();
            if (play && play.catch) {
                play.catch(function () {
                    label.textContent = 'Press play on the player';
                });
            }
        });
    }

    var cdrAll = document.getElementById('cdr-check-all');
    if (cdrAll) {
        cdrAll.addEventListener('change', function () {
            document.querySelectorAll('.cdr-row-check').forEach(function (cb) { cb.checked = cdrAll.checked; });
        });
    }

    var backupForm = document.getElementById('backup-bulk-form');
    var backupAll = document.getElementById('backup-check-all');
    var backupBulk = document.getElementById('backup-delete-selected');
    var backupFilesBox = document.getElementById('backup-bulk-files');
    if (backupForm) {
        var syncBackup = function () {
            var boxes = document.querySelectorAll('.backup-row-check');
            var n = 0;
            boxes.forEach(function (cb) { if (cb.checked) { n++; } });
            if (backupBulk) {
                backupBulk.disabled = n === 0;
                backupBulk.textContent = n > 0 ? 'Delete selected (' + n + ')' : 'Delete selected';
            }
            if (backupAll) { backupAll.checked = boxes.length > 0 && n === boxes.length; }
            if (backupFilesBox) {
                backupFilesBox.innerHTML = '';
                boxes.forEach(function (cb) {
                    if (!cb.checked) { return; }
                    var inp = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = 'files[]';
                    inp.value = cb.value;
                    backupFilesBox.appendChild(inp);
                });
            }
        };
        if (backupAll) {
            backupAll.addEventListener('change', function () {
                document.querySelectorAll('.backup-row-check').forEach(function (cb) { cb.checked = backupAll.checked; });
                syncBackup();
            });
        }
        var backupSelectAllBtn = document.getElementById('backup-select-all-btn');
        if (backupSelectAllBtn) {
            backupSelectAllBtn.addEventListener('click', function () {
                document.querySelectorAll('.backup-row-check').forEach(function (cb) { cb.checked = true; });
                if (backupAll) { backupAll.checked = true; }
                syncBackup();
            });
        }
        document.querySelectorAll('.backup-row-check').forEach(function (cb) {
            cb.addEventListener('change', syncBackup);
        });
        backupForm.addEventListener('submit', function (ev) {
            syncBackup();
            var btn = ev.submitter;
            if (btn && btn.getAttribute('data-bulk') === '1' && !document.querySelector('.backup-row-check:checked')) {
                ev.preventDefault();
                ev.stopImmediatePropagation();
                return;
            }
            var msg = btn && btn.getAttribute('data-confirm');
            if (msg && !window.confirm(msg)) {
                ev.preventDefault();
                ev.stopImmediatePropagation();
            }
        });
        syncBackup();
    }

    // Recordings bulk delete — Backup-style hidden ids. NO window.confirm/alert:
    // browsers "don't show dialogs again" make confirm() always return false and
    // permanently block submit. Use a 2-click confirm on the button instead.
    var recForm = document.getElementById('rec-bulk-form');
    var recAll = document.getElementById('rec-check-all');
    var recBulk = document.getElementById('rec-delete-selected');
    var recIdsBox = document.getElementById('rec-bulk-ids');
    if (recForm && recIdsBox) {
        var recArmed = false;
        var recArmTimer = null;
        var disarmRec = function () {
            recArmed = false;
            if (recArmTimer) { window.clearTimeout(recArmTimer); recArmTimer = null; }
        };
        var syncRec = function () {
            var boxes = document.querySelectorAll('.rec-row-check');
            var n = 0;
            recIdsBox.innerHTML = '';
            boxes.forEach(function (cb) {
                if (!cb.checked) { return; }
                n++;
                var inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'ids[]';
                inp.value = cb.value;
                recIdsBox.appendChild(inp);
            });
            if (n === 0) { disarmRec(); }
            if (recBulk) {
                recBulk.disabled = n === 0;
                recBulk.classList.toggle('disabled', n === 0);
                if (recArmed && n > 0) {
                    recBulk.textContent = 'Click again to confirm (' + n + ')';
                    recBulk.classList.add('btn-danger');
                    recBulk.classList.remove('btn-outline-danger');
                } else {
                    recBulk.textContent = n > 0 ? ('Delete selected (' + n + ')') : 'Delete selected';
                    recBulk.classList.add('btn-outline-danger');
                    recBulk.classList.remove('btn-danger');
                }
            }
            if (recAll) {
                recAll.checked = boxes.length > 0 && n === boxes.length;
                recAll.indeterminate = n > 0 && n < boxes.length;
            }
            var hint = document.getElementById('rec-selected-hint');
            if (hint) {
                if (recArmed && n > 0) {
                    hint.textContent = 'Click Delete again to permanently remove ' + n + ' recording(s)';
                } else if (n > 0) {
                    hint.textContent = n + ' selected — click Delete selected, then click again to confirm';
                } else {
                    hint.textContent = 'Select rows, then delete — removes DB rows and WAV/pcap files';
                }
            }
        };
        if (recAll) {
            recAll.addEventListener('change', function () {
                document.querySelectorAll('.rec-row-check').forEach(function (cb) { cb.checked = recAll.checked; });
                disarmRec();
                syncRec();
            });
        }
        var recSelectAllBtn = document.getElementById('rec-select-all-btn');
        if (recSelectAllBtn) {
            recSelectAllBtn.addEventListener('click', function () {
                document.querySelectorAll('.rec-row-check').forEach(function (cb) { cb.checked = true; });
                if (recAll) { recAll.checked = true; recAll.indeterminate = false; }
                disarmRec();
                syncRec();
            });
        }
        document.querySelectorAll('.rec-row-check').forEach(function (cb) {
            cb.addEventListener('change', function () { disarmRec(); syncRec(); });
        });
        syncRec();
        recForm.addEventListener('submit', function (ev) {
            syncRec();
            if (!document.querySelector('.rec-row-check:checked')) {
                ev.preventDefault();
                ev.stopImmediatePropagation();
                disarmRec();
                syncRec();
                var hint = document.getElementById('rec-selected-hint');
                if (hint) { hint.textContent = 'Select at least one recording first.'; }
                return;
            }
            // First click arms; second click within 8s actually deletes (no native dialog).
            if (!recArmed) {
                ev.preventDefault();
                ev.stopImmediatePropagation();
                recArmed = true;
                syncRec();
                if (recArmTimer) { window.clearTimeout(recArmTimer); }
                recArmTimer = window.setTimeout(function () { disarmRec(); syncRec(); }, 8000);
                return;
            }
            disarmRec();
            // Let the POST proceed — do not call window.confirm.
        });
    }

    // Recordings per-row delete: 2-click confirm (no window.confirm — blocked dialogs break it).
    document.querySelectorAll('form[data-rec-delete]').forEach(function (form) {
        var armed = false;
        var timer = null;
        var btn = form.querySelector('button[type="submit"]');
        form.addEventListener('submit', function (ev) {
            if (armed) {
                armed = false;
                if (timer) { window.clearTimeout(timer); timer = null; }
                return; // allow POST
            }
            ev.preventDefault();
            ev.stopImmediatePropagation();
            armed = true;
            if (btn) {
                btn.textContent = 'Confirm?';
                btn.classList.add('btn-danger');
                btn.classList.remove('btn-outline-danger');
            }
            if (timer) { window.clearTimeout(timer); }
            timer = window.setTimeout(function () {
                armed = false;
                if (btn) {
                    btn.textContent = 'Delete';
                    btn.classList.add('btn-outline-danger');
                    btn.classList.remove('btn-danger');
                }
            }, 8000);
        });
    });

    var bulkAll = document.getElementById('os-bulk-all');
    var bulkBoxes = document.querySelectorAll('.os-bulk-id');
    if (bulkAll && bulkBoxes.length) {
        var syncBulkAll = function () {
            var n = 0;
            bulkBoxes.forEach(function (cb) { if (cb.checked) { n++; } });
            bulkAll.checked = n === bulkBoxes.length;
            bulkAll.indeterminate = n > 0 && n < bulkBoxes.length;
        };
        bulkAll.addEventListener('change', function () {
            bulkBoxes.forEach(function (cb) { cb.checked = bulkAll.checked; });
            bulkAll.indeterminate = false;
        });
        bulkBoxes.forEach(function (cb) {
            cb.addEventListener('change', syncBulkAll);
        });
    }

    // CSP blocks inline onclick — set bulk-delete mode from data-bulk-mode on the submitter.
    var bulkForm = document.getElementById('os-bulk-form');
    if (bulkForm) {
        bulkForm.addEventListener('submit', function (ev) {
            var modeInput = document.getElementById('os-bulk-mode');
            var btn = ev.submitter;
            var mode = (btn && btn.getAttribute && btn.getAttribute('data-bulk-mode')) || 'selected';
            if (modeInput) {
                modeInput.value = mode;
            }
            if (mode === 'selected') {
                var n = 0;
                document.querySelectorAll('.os-bulk-id:checked').forEach(function () { n++; });
                if (n === 0) {
                    ev.preventDefault();
                    window.alert('Select at least one row to delete, or use Delete matching filter.');
                }
            }
        });
    }

    var batchForm = document.getElementById('os-batch-rate-form');
    if (batchForm) {
        var modeInput = document.getElementById('os-batch-selection-mode');
        var checkedLabel = document.getElementById('os-batch-checked-count');
        var scopeSelected = document.getElementById('batch_scope_selected');
        var scopePrefix = document.getElementById('batch_scope_prefix');
        var scopeFiltered = document.getElementById('batch_scope_filtered');
        var prefixFilter = document.getElementById('prefix_filter');
        var prefixMode = document.getElementById('prefix_mode');
        var paintCheckedCount = function () {
            var n = 0;
            document.querySelectorAll('.os-bulk-id:checked').forEach(function () { n++; });
            if (checkedLabel) {
                checkedLabel.textContent = '(' + n + ' checked)';
            }
            return n;
        };
        var currentScope = function () {
            if (scopePrefix && scopePrefix.checked) { return 'prefix'; }
            if (scopeFiltered && scopeFiltered.checked) { return 'filtered'; }
            return 'selected';
        };
        var syncScopeMode = function () {
            var mode = currentScope();
            if (modeInput) {
                modeInput.value = mode;
            }
            return mode;
        };
        document.addEventListener('change', function (ev) {
            if (ev.target && ev.target.classList && ev.target.classList.contains('os-bulk-id')) {
                paintCheckedCount();
            }
            if (ev.target && ev.target.id === 'os-bulk-all') {
                window.setTimeout(paintCheckedCount, 0);
            }
        });
        [scopeSelected, scopePrefix, scopeFiltered].forEach(function (el) {
            if (el) { el.addEventListener('change', syncScopeMode); }
        });
        if (prefixFilter) {
            prefixFilter.addEventListener('focus', function () {
                if (scopePrefix) {
                    scopePrefix.checked = true;
                    syncScopeMode();
                }
            });
        }
        paintCheckedCount();
        syncScopeMode();

        var batchModal = document.getElementById('os-batch-rate-modal');
        if (batchModal) {
            batchModal.addEventListener('show.bs.modal', function () {
                paintCheckedCount();
                syncScopeMode();
                var dest = document.getElementById('batch_destination');
                if (dest) {
                    window.setTimeout(function () { dest.focus(); }, 200);
                }
            });
        }

        batchForm.addEventListener('submit', function (ev) {
            var selectionMode = syncScopeMode();
            var box = document.getElementById('os-batch-rate-ids');
            if (!box) { return; }
            while (box.firstChild) { box.removeChild(box.firstChild); }
            if (selectionMode === 'prefix') {
                if (!prefixFilter || String(prefixFilter.value || '').trim() === '') {
                    ev.preventDefault();
                    window.alert('Enter a prefix (e.g. 1 or 1213), or choose checked rows / current search.');
                    if (prefixFilter) { prefixFilter.focus(); }
                }
                return;
            }
            if (selectionMode === 'filtered') {
                if (scopeFiltered && scopeFiltered.disabled) {
                    ev.preventDefault();
                    window.alert('Search or filter the list first, or use Prefix match / checked rows.');
                }
                return;
            }
            var n = 0;
            document.querySelectorAll('.os-bulk-id:checked').forEach(function (cb) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'ids[]';
                input.value = cb.value;
                box.appendChild(input);
                n++;
            });
            if (n === 0) {
                ev.preventDefault();
                window.alert('Tick at least one row, or choose “All rows with this prefix”.');
            }
        });
        if (prefixFilter && prefixMode) {
            var paintPrefixMode = function () {
                var sample = String(prefixFilter.value || '').trim();
                var starts = prefixMode.querySelector('option[value="starts"]');
                var exact = prefixMode.querySelector('option[value="exact"]');
                if (starts) {
                    starts.textContent = sample === ''
                        ? 'Starts with'
                        : 'Starts with (' + sample + '…)';
                }
                if (exact) {
                    exact.textContent = sample === ''
                        ? 'Exact only'
                        : 'Exact only (' + sample + ')';
                }
            };
            prefixFilter.addEventListener('input', paintPrefixMode);
            paintPrefixMode();
        }
    }

    var batchPrefixForm = document.getElementById('os-batch-prefix-form');
    if (batchPrefixForm) {
        batchPrefixForm.addEventListener('submit', function (ev) {
            var match = document.getElementById('prefix_match');
            var hasMatch = match && String(match.value || '').trim() !== '';
            var box = document.getElementById('os-batch-prefix-ids');
            if (!box) { return; }
            while (box.firstChild) { box.removeChild(box.firstChild); }
            var n = 0;
            document.querySelectorAll('.os-bulk-id:checked').forEach(function (cb) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'ids[]';
                input.value = cb.value;
                box.appendChild(input);
                n++;
            });
            if (!hasMatch && n === 0) {
                ev.preventDefault();
                window.alert('Select at least one row, or enter matching prefixes (e.g. 1,1213).');
            }
        });
    }

    // Field "?" help popovers (CRUD + Settings)
    if (window.bootstrap && bootstrap.Popover) {
        document.querySelectorAll('[data-bs-toggle="popover"].os-field-help').forEach(function (el) {
            bootstrap.Popover.getOrCreateInstance(el, {
                container: 'body',
                sanitize: true
            });
        });
    }

    var planSel = document.getElementById('f_rate_plan_id');
    var prefixSel = document.getElementById('f_plan_prefix_id');
    if (planSel && prefixSel) {
        var syncPlanPrefix = function () {
            var pid = String(planSel.value || '');
            Array.prototype.forEach.call(prefixSel.options, function (opt) {
                if (!opt.value) {
                    opt.hidden = false;
                    opt.disabled = false;
                    return;
                }
                var ok = opt.getAttribute('data-plan') === pid;
                opt.hidden = !ok;
                opt.disabled = !ok;
            });
            var selected = prefixSel.options[prefixSel.selectedIndex];
            if (!selected || selected.disabled) {
                prefixSel.value = '';
            }
        };
        planSel.addEventListener('change', syncPlanPrefix);
        syncPlanPrefix();
    }

    /** Client-side ASC/DESC for static (non-paginated) tables. */
    document.querySelectorAll('table[data-os-client-sort]').forEach(function (table) {
        var tbody = table.tBodies[0];
        if (!tbody) { return; }
        Array.prototype.forEach.call(table.querySelectorAll('thead th'), function (th, colIdx) {
            if (th.querySelector('.os-sort-link') || th.querySelector('input') || th.classList.contains('os-col-actions')) {
                return;
            }
            if (th.getAttribute('data-os-no-sort') !== null || !String(th.textContent || '').trim()) {
                return;
            }
            var label = String(th.textContent || '').trim();
            th.textContent = '';
            var link = document.createElement('button');
            link.type = 'button';
            link.className = 'os-sort-link';
            link.setAttribute('aria-label', 'Sort by ' + label);
            var labelSpan = document.createElement('span');
            labelSpan.textContent = label;
            var arrows = document.createElement('span');
            arrows.className = 'os-sort-arrows';
            arrows.setAttribute('aria-hidden', 'true');
            var up = document.createElement('i');
            up.className = 'bi bi-arrow-up';
            var down = document.createElement('i');
            down.className = 'bi bi-arrow-down';
            arrows.appendChild(up);
            arrows.appendChild(down);
            link.appendChild(labelSpan);
            link.appendChild(arrows);
            th.appendChild(link);
            var state = 0; // 0 none, 1 asc, 2 desc
            link.addEventListener('click', function () {
                state = state === 1 ? 2 : 1;
                Array.prototype.forEach.call(table.querySelectorAll('thead .os-sort-link'), function (other) {
                    other.classList.remove('is-active');
                    var icons = other.querySelectorAll('.os-sort-arrows .bi');
                    if (icons[0]) { icons[0].classList.remove('is-on'); }
                    if (icons[1]) { icons[1].classList.remove('is-on'); }
                });
                link.classList.add('is-active');
                up.classList.toggle('is-on', state === 1);
                down.classList.toggle('is-on', state === 2);
                var rows = Array.prototype.slice.call(tbody.rows);
                var dir = state === 1 ? 1 : -1;
                var numeric = th.classList.contains('os-num') || th.getAttribute('data-sort') === 'num';
                rows.sort(function (a, b) {
                    var av = (a.cells[colIdx] && a.cells[colIdx].textContent || '').trim();
                    var bv = (b.cells[colIdx] && b.cells[colIdx].textContent || '').trim();
                    if (numeric) {
                        var an = parseFloat(av.replace(/[^0-9.\-]/g, ''));
                        var bn = parseFloat(bv.replace(/[^0-9.\-]/g, ''));
                        if (!isNaN(an) && !isNaN(bn) && an !== bn) {
                            return (an - bn) * dir;
                        }
                    }
                    return av.localeCompare(bv, undefined, { numeric: true, sensitivity: 'base' }) * dir;
                });
                rows.forEach(function (row) { tbody.appendChild(row); });
            });
        });
    });

    // CDR bulk delete with centralized progress % modal.
    (function () {
        var form = document.querySelector('form[data-cdr-delete-progress]');
        if (!form) { return; }
        var progressUrl = form.getAttribute('data-progress-url') || '';
        if (!progressUrl) { return; }

        var overlay = null;
        var ensureOverlay = function () {
            if (overlay) { return overlay; }
            overlay = document.createElement('div');
            overlay.className = 'os-cdr-progress';
            overlay.setAttribute('role', 'dialog');
            overlay.setAttribute('aria-modal', 'true');
            overlay.setAttribute('aria-labelledby', 'osCdrProgressTitle');
            overlay.hidden = true;
            overlay.innerHTML =
                '<div class="os-cdr-progress-card">' +
                '  <button type="button" class="os-cdr-progress-close" data-cdr-progress-close hidden aria-label="Close">&times;</button>' +
                '  <div class="os-cdr-progress-icon" aria-hidden="true"><i class="bi bi-trash3"></i></div>' +
                '  <h2 class="os-cdr-progress-title" id="osCdrProgressTitle">Deleting CDRs</h2>' +
                '  <p class="os-cdr-progress-sub" data-cdr-progress-sub>Preparing…</p>' +
                '  <div class="os-cdr-progress-pct" data-cdr-progress-pct>0%</div>' +
                '  <div class="os-cdr-progress-bar" aria-hidden="true"><span data-cdr-progress-bar style="width:0%"></span></div>' +
                '  <p class="os-cdr-progress-meta" data-cdr-progress-meta></p>' +
                '  <div class="os-cdr-progress-result" data-cdr-progress-result hidden></div>' +
                '  <button type="button" class="btn btn-primary btn-sm os-cdr-progress-done-btn" data-cdr-progress-done hidden>Close &amp; refresh</button>' +
                '</div>';
            document.body.appendChild(overlay);
            var closeAndRefresh = function () {
                hideProgress();
                window.location.reload();
            };
            var closeBtn = overlay.querySelector('[data-cdr-progress-close]');
            var doneBtn = overlay.querySelector('[data-cdr-progress-done]');
            if (closeBtn) { closeBtn.addEventListener('click', closeAndRefresh); }
            if (doneBtn) { doneBtn.addEventListener('click', closeAndRefresh); }
            return overlay;
        };

        var setProgress = function (percent, sub, meta, opts) {
            opts = opts || {};
            var el = ensureOverlay();
            el.hidden = false;
            document.body.classList.add('os-cdr-progress-open');
            el.classList.toggle('is-done', !!opts.done);
            var pct = Math.max(0, Math.min(100, Math.round(Number(percent) || 0)));
            var pctEl = el.querySelector('[data-cdr-progress-pct]');
            var barEl = el.querySelector('[data-cdr-progress-bar]');
            var subEl = el.querySelector('[data-cdr-progress-sub]');
            var metaEl = el.querySelector('[data-cdr-progress-meta]');
            var titleEl = el.querySelector('#osCdrProgressTitle');
            var resultEl = el.querySelector('[data-cdr-progress-result]');
            var closeBtn = el.querySelector('[data-cdr-progress-close]');
            var doneBtn = el.querySelector('[data-cdr-progress-done]');
            if (pctEl) { pctEl.textContent = pct + '%'; }
            if (barEl) { barEl.style.width = pct + '%'; }
            if (subEl && sub) { subEl.textContent = sub; }
            if (metaEl) { metaEl.textContent = meta || ''; }
            if (titleEl) { titleEl.textContent = opts.done ? 'Delete complete' : 'Deleting CDRs'; }
            if (resultEl) {
                if (opts.done && opts.resultHtml) {
                    resultEl.innerHTML = opts.resultHtml;
                    resultEl.hidden = false;
                } else {
                    resultEl.innerHTML = '';
                    resultEl.hidden = true;
                }
            }
            if (closeBtn) { closeBtn.hidden = !opts.done; }
            if (doneBtn) { doneBtn.hidden = !opts.done; }
        };

        var hideProgress = function () {
            if (!overlay) { return; }
            overlay.hidden = true;
            overlay.classList.remove('is-done');
            document.body.classList.remove('os-cdr-progress-open');
        };

        var csrfName = '_csrf';
        var csrfVal = '';
        var csrfInput = form.querySelector('input[name="_csrf"]');
        if (csrfInput) {
            csrfName = csrfInput.name;
            csrfVal = csrfInput.value;
        }

        // Two-click confirm (no window.confirm — browsers that block dialogs break delete).
        // Delete all requires a second arm (double confirmation).
        var cdrArm = { mode: '', step: 0, timer: null, btn: null, orig: '' };
        var disarmCdr = function () {
            if (cdrArm.timer) { window.clearTimeout(cdrArm.timer); cdrArm.timer = null; }
            if (cdrArm.btn && cdrArm.orig) {
                cdrArm.btn.textContent = cdrArm.orig;
                cdrArm.btn.classList.remove('btn-warning');
                cdrArm.btn.removeAttribute('title');
            }
            cdrArm = { mode: '', step: 0, timer: null, btn: null, orig: '' };
        };
        var armCdr = function (btn, mode, step, msg) {
            if (cdrArm.btn && cdrArm.btn !== btn) { disarmCdr(); }
            cdrArm.mode = mode;
            cdrArm.step = step;
            cdrArm.btn = btn;
            if (!cdrArm.orig) { cdrArm.orig = (btn.textContent || '').trim(); }
            btn.textContent = step >= 2 ? 'Click again — final confirm' : 'Click again to confirm';
            btn.classList.add('btn-warning');
            btn.title = msg || '';
            if (cdrArm.timer) { window.clearTimeout(cdrArm.timer); }
            cdrArm.timer = window.setTimeout(disarmCdr, 10000);
        };

        form.addEventListener('submit', function (ev) {
            var btn = ev.submitter;
            if (!btn || !btn.name || btn.name !== 'mode') { return; }
            var mode = btn.value || 'selected';
            var confirmKey = mode === 'all' ? 'data-confirm-all'
                : (mode === 'filtered' ? 'data-confirm-filtered' : 'data-confirm-selected');
            var msg = form.getAttribute(confirmKey) || 'Delete CDRs?';
            var msg2 = form.getAttribute('data-confirm-all-2') || 'Final confirm: delete ALL CDR records?';

            // Arm / double-arm before running delete.
            if (!(cdrArm.mode === mode && cdrArm.btn === btn && cdrArm.step >= (mode === 'all' ? 2 : 1))) {
                ev.preventDefault();
                ev.stopPropagation();
                if (mode === 'all') {
                    if (cdrArm.mode === mode && cdrArm.btn === btn && cdrArm.step === 1) {
                        armCdr(btn, mode, 2, msg2);
                    } else {
                        armCdr(btn, mode, 1, msg);
                    }
                } else {
                    armCdr(btn, mode, 1, msg);
                }
                return;
            }
            disarmCdr();
            ev.preventDefault();
            ev.stopPropagation();

            var bodyBase = new FormData(form);
            bodyBase.set('mode', mode);

            // Applied search filters: prefer server snapshot, then URL, then visible filter form.
            var filterKeys = ['from', 'to', 'tz', 'customer_id', 'carrier_id', 'src', 'dst', 'min_duration'];
            var appliedFilters = {};
            var appliedDispositions = [];
            try {
                var rawSnap = form.getAttribute('data-cdr-filters') || '{}';
                var snap = JSON.parse(rawSnap);
                if (snap && typeof snap === 'object') {
                    filterKeys.forEach(function (k) {
                        if (snap[k] != null && String(snap[k]) !== '') {
                            appliedFilters[k] = String(snap[k]);
                        }
                    });
                    if (Array.isArray(snap.disposition)) {
                        appliedDispositions = snap.disposition.map(String).filter(Boolean);
                    } else if (snap.disposition != null && String(snap.disposition) !== '') {
                        appliedDispositions = String(snap.disposition).split(',').map(function (s) { return s.trim(); }).filter(Boolean);
                    }
                }
            } catch (e) { /* ignore bad snapshot */ }
            try {
                var urlParams = new URLSearchParams(window.location.search || '');
                filterKeys.forEach(function (k) {
                    if (appliedFilters[k] != null) { return; }
                    var uv = urlParams.get(k);
                    if (uv != null && String(uv) !== '') {
                        appliedFilters[k] = String(uv);
                    }
                });
                if (appliedDispositions.length === 0) {
                    var ud = urlParams.getAll('disposition[]');
                    if (!ud.length) { ud = urlParams.getAll('disposition'); }
                    appliedDispositions = ud.map(String).filter(Boolean);
                }
            } catch (e2) { /* ignore */ }
            var filterForm = document.querySelector('form.os-report-filters');
            if (filterForm) {
                filterKeys.forEach(function (k) {
                    if (appliedFilters[k] != null) { return; }
                    var el = filterForm.querySelector('[name="' + k + '"]');
                    if (el && el.value != null && String(el.value) !== '') {
                        appliedFilters[k] = String(el.value);
                    }
                });
                if (appliedDispositions.length === 0) {
                    var dispEl = filterForm.querySelector('select[name="disposition[]"], select[name="disposition"]');
                    if (dispEl && dispEl.selectedOptions) {
                        Array.prototype.forEach.call(dispEl.selectedOptions, function (opt) {
                            if (opt.value) { appliedDispositions.push(String(opt.value)); }
                        });
                    }
                    filterForm.querySelectorAll('input[name="disposition[]"]:checked').forEach(function (box) {
                        if (box.value) { appliedDispositions.push(String(box.value)); }
                    });
                }
            }
            filterKeys.forEach(function (k) {
                if (appliedFilters[k] != null) {
                    bodyBase.set(k, appliedFilters[k]);
                }
            });
            bodyBase.delete('disposition');
            bodyBase.delete('disposition[]');
            appliedDispositions.forEach(function (d) {
                bodyBase.append('disposition[]', d);
            });

            var ids = [];
            form.querySelectorAll('input.cdr-row-check:checked').forEach(function (cb) {
                if (cb.value) { ids.push(cb.value); }
            });
            if (mode === 'selected' && ids.length === 0) {
                window.alert('Select at least one CDR to delete.');
                return;
            }
            if (mode === 'filtered' && (!appliedFilters.from || !appliedFilters.to)) {
                window.alert('Delete filtered needs From and To dates from your current search.');
                return;
            }

            var disabled = [];
            form.querySelectorAll('button[type="submit"]').forEach(function (b) {
                b.disabled = true;
                disabled.push(b);
            });

            var rangeLabel = (mode === 'filtered' && appliedFilters.from && appliedFilters.to)
                ? (appliedFilters.from + ' → ' + appliedFilters.to)
                : '';
            setProgress(0, rangeLabel ? ('Counting CDRs for ' + rangeLabel + '…') : 'Counting CDRs…', '');

            var post = function (fields) {
                var fd = new FormData();
                bodyBase.forEach(function (v, k) {
                    if (k === 'ids[]' || k === 'mode' || k === 'phase' || k === 'total' || k === 'deleted_so_far' || k === 'batch') {
                        return;
                    }
                    fd.append(k, v);
                });
                if (mode === 'filtered' || mode === 'all') {
                    filterKeys.forEach(function (k) {
                        if (appliedFilters[k] != null) {
                            fd.set(k, appliedFilters[k]);
                        }
                    });
                    fd.delete('disposition');
                    fd.delete('disposition[]');
                    appliedDispositions.forEach(function (d) {
                        fd.append('disposition[]', d);
                    });
                }
                fd.set(csrfName, csrfVal);
                fd.set('mode', mode);
                Object.keys(fields).forEach(function (k) {
                    var v = fields[k];
                    if (Array.isArray(v)) {
                        v.forEach(function (item) { fd.append(k, item); });
                    } else {
                        fd.set(k, String(v));
                    }
                });
                return fetch(progressUrl, {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                }).then(function (res) {
                    return res.text().then(function (text) {
                        var data = null;
                        var raw = String(text || '').trim();
                        if (raw) {
                            try {
                                data = JSON.parse(raw);
                            } catch (parseErr) {
                                var hint = (res.status === 502 || res.status === 504)
                                    ? 'Server timed out while deleting. Refresh and retry — some rows may already be gone.'
                                    : ('Server returned non-JSON (HTTP ' + res.status + ').');
                                throw new Error(hint);
                            }
                        }
                        if (!res.ok || !data || data.ok === false) {
                            throw new Error((data && data.detail) || ('HTTP ' + res.status));
                        }
                        return data;
                    });
                });
            };

            var remainingIds = ids.slice();
            var total = 0;
            var deletedSoFar = 0;

            var finishOk = function (deletedCount) {
                var resultHtml =
                    '<div class="os-cdr-progress-stat"><span class="lbl">Deleted</span><span class="val">' +
                    Number(deletedCount || 0).toLocaleString() +
                    '</span></div>' +
                    (rangeLabel
                        ? ('<div class="os-cdr-progress-stat"><span class="lbl">Period</span><span class="val">' + rangeLabel + '</span></div>')
                        : '');
                setProgress(100, 'Finished successfully.', Number(deletedCount || 0).toLocaleString() + ' CDR(s) removed.', {
                    done: true,
                    resultHtml: resultHtml
                });
                disabled.forEach(function (b) { b.disabled = false; });
            };

            post({ phase: 'count', 'ids[]': remainingIds })
                .then(function (countRes) {
                    total = Math.max(0, Number(countRes.total) || 0);
                    if (countRes.filters && countRes.filters.from && countRes.filters.to) {
                        rangeLabel = countRes.filters.from + ' → ' + countRes.filters.to;
                    }
                    if (total === 0) {
                        finishOk(0);
                        return null;
                    }
                    setProgress(
                        0,
                        rangeLabel ? ('Deleting CDRs for ' + rangeLabel + '…') : 'Deleting CDRs…',
                        '0 / ' + total.toLocaleString() + ' deleted · ' + total.toLocaleString() + ' left'
                    );
                    var step = function () {
                        return post({
                            phase: 'delete',
                            total: total,
                            deleted_so_far: deletedSoFar,
                            batch: 10000,
                            'ids[]': remainingIds
                        }).then(function (res) {
                            if (mode === 'selected' && Array.isArray(res.next_ids)) {
                                remainingIds = res.next_ids.map(String);
                            }

                            // Prefer server cumulative; fall back to adding this chunk.
                            var serverDeleted = Number(res.deleted_so_far);
                            if (!isNaN(serverDeleted) && serverDeleted >= deletedSoFar) {
                                deletedSoFar = serverDeleted;
                            } else {
                                deletedSoFar += Math.max(0, Number(res.deleted) || 0);
                            }
                            if (total > 0) {
                                deletedSoFar = Math.min(total, deletedSoFar);
                            }

                            var left = Math.max(0, Number(res.remaining) || 0);
                            if (mode === 'filtered' || mode === 'all') {
                                left = total > 0 ? Math.max(0, total - deletedSoFar) : left;
                            }

                            var finished = !!(res.done) || left === 0 || (Number(res.deleted) || 0) === 0;
                            var pct = finished
                                ? 100
                                : (total > 0
                                    ? Math.min(99, Math.floor((deletedSoFar / total) * 100))
                                    : 0);

                            setProgress(
                                pct,
                                rangeLabel ? ('Deleting CDRs for ' + rangeLabel + '…') : 'Deleting CDRs…',
                                deletedSoFar.toLocaleString() + ' / ' + total.toLocaleString() +
                                    ' deleted · ' + left.toLocaleString() + ' left'
                            );

                            if (finished) {
                                finishOk(total > 0 ? Math.min(total, deletedSoFar || total) : deletedSoFar);
                                return;
                            }
                            return step();
                        });
                    };
                    return step();
                })
                .catch(function (err) {
                    hideProgress();
                    disabled.forEach(function (b) { b.disabled = false; });
                    window.alert('CDR delete failed: ' + (err && err.message ? err.message : String(err)));
                });
        }, true);
    })();

    /* Prefer a form tab from ?tab= (e.g. /users/1/edit?tab=stats). */
    (function () {
        var host = document.querySelector('[data-os-prefer-tab]');
        if (!host) { return; }
        var tid = host.getAttribute('data-os-prefer-tab');
        if (!tid) { return; }
        var btn = document.getElementById(tid + '-btn');
        if (btn && window.bootstrap && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance(btn).show();
        }
    })();

    /* Hide Save footer while Stats tab is active (read-only metrics). */
    (function () {
        var foot = document.querySelector('[data-os-form-foot]');
        if (!foot) { return; }
        var sync = function (targetId) {
            var id = String(targetId || '').replace(/^#/, '').toLowerCase();
            var onStats = id === 'tab_stats';
            foot.classList.toggle('d-none', !!onStats);
        };
        Array.prototype.forEach.call(document.querySelectorAll('[data-bs-toggle="tab"]'), function (btn) {
            btn.addEventListener('shown.bs.tab', function (ev) {
                var t = ev.target && ev.target.getAttribute('data-bs-target');
                sync(t || '');
            });
        });
        var active = document.querySelector('.nav-link.active[data-bs-toggle="tab"]');
        if (active) { sync(active.getAttribute('data-bs-target') || ''); }
        if ((window.location.search || '').toLowerCase().indexOf('tab=stats') >= 0) {
            sync('tab_stats');
        }
    })();

    /* User edit → Stats tab: SIP tabs + window + filters + CDR pack. */
    (function () {
        var root = document.querySelector('[data-os-user-stats]');
        if (!root) { return; }
        var base = root.getAttribute('data-url');
        if (!base) { return; }
        var winLabels = { 5: 'Last 5 min', 15: 'Last 15 min', 30: 'Last 30 min', 60: 'Last 1 hour' };
        var esc = function (s) {
            return String(s == null ? '' : s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        };
        var badgeCls = function (disp) {
            if (disp === 'ANSWERED') { return 'text-bg-success'; }
            if (disp === 'BUSY' || disp === 'NO_ANSWER') { return 'text-bg-warning'; }
            return 'text-bg-secondary';
        };
        var asrTone = function (attempts, asr) {
            if (!attempts) { return 'muted'; }
            if (asr >= 60) { return 'good'; }
            if (asr >= 30) { return 'mid'; }
            return 'bad';
        };
        var fillTrunks = function (trunks, selected) {
            var sel = root.querySelector('[data-os-user-stats-trunk]');
            if (!sel) { return; }
            var cur = String(selected || sel.value || '0');
            var opts = '<option value="0">All trunks</option>';
            (Array.isArray(trunks) ? trunks : []).forEach(function (t) {
                var id = String(t.id || 0);
                opts += '<option value="' + esc(id) + '"' + (id === cur ? ' selected' : '') + '>' + esc(t.label || ('#' + id)) + '</option>';
            });
            sel.innerHTML = opts;
        };
        var render = function (pack) {
            var setText = function (sel, val) {
                var el = root.querySelector(sel);
                if (el) { el.textContent = val; }
            };
            var attempts = parseInt(pack.attempts || 0, 10) || 0;
            var answered = parseInt(pack.answered || 0, 10) || 0;
            var failed = parseInt(pack.failed != null ? pack.failed : Math.max(0, attempts - answered), 10) || 0;
            var asr = parseFloat(pack.asr || 0) || 0;
            setText('[data-us-asr]', (pack.asr || '0.00') + '%');
            setText('[data-us-answered]', String(answered));
            setText('[data-us-attempts]', String(attempts));
            setText('[data-us-failed]', String(failed));
            setText('[data-us-acd]', pack.acd_label || ((pack.acd || '0') + 's'));
            setText('[data-us-charged]', pack.charged_label || String(pack.charged || '0'));
            setText('[data-us-profit]', pack.profit_label || String(pack.profit || '0'));
            setText('[data-us-sip-label]', (pack.sip && pack.sip.username) ? pack.sip.username : '');
            var win = parseInt(pack.window_minutes || root.getAttribute('data-window') || '5', 10) || 5;
            setText('[data-us-win-lbl]', winLabels[win] || ('Last ' + win + ' min'));
            var kpiAsr = root.querySelector('.os-user-stats-kpi');
            if (kpiAsr) {
                kpiAsr.classList.remove('os-user-stats-kpi--good', 'os-user-stats-kpi--mid', 'os-user-stats-kpi--bad', 'os-user-stats-kpi--muted');
                kpiAsr.classList.add('os-user-stats-kpi--' + asrTone(attempts, asr));
            }
            var filt = pack.filters || {};
            fillTrunks(pack.filter_trunks || [], filt.trunk_id || 0);
            var dispSel = root.querySelector('[data-os-user-stats-disposition]');
            if (dispSel && typeof filt.disposition === 'string') {
                dispSel.value = filt.disposition || '';
            }
            var box = root.querySelector('[data-us-calls]');
            var countEl = root.querySelector('[data-us-call-count]');
            if (!box) { return; }
            var calls = Array.isArray(pack.calls) ? pack.calls : [];
            if (countEl) { countEl.textContent = calls.length + ' rows'; }
            if (!calls.length) {
                box.innerHTML = '<div class="os-empty py-4"><div class="os-empty-title">No CDRs in this window</div><div>Try a wider window or clear disposition / trunk filters.</div></div>';
                return;
            }
            var rows = calls.map(function (c) {
                var disp = c.disposition || '—';
                var ok = disp === 'ANSWERED';
                var sipLabel = c.sip_code_label || c.sip_code_short || c.sip_code || '—';
                var err = c.error || '';
                var errHtml = (!ok && err && err !== sipLabel)
                    ? ('<div class="text-danger">' + esc(err) + '</div>')
                    : '';
                var pp = c.plan_prefix || '';
                var ip = c.source_ip || '';
                var trunk = c.trunk_name || '';
                var cid = parseInt(c.id || 0, 10) || 0;
                var traceCls = c.has_sip_trace ? '' : ' text-muted';
                return '<tr class="' + (ok ? 'is-ok' : 'is-fail') + '">'
                    + '<td class="text-center"><a href="/cdrs/' + cid + '#sip-trace" class="btn btn-link btn-sm p-0' + traceCls + '" title="Open SIP trace"><i class="bi bi-diagram-3"></i></a></td>'
                    + '<td class="os-mono small">' + esc(c.setup_at_local || c.setup_at || '') + '</td>'
                    + '<td class="os-mono">' + esc(c.src || '') + '</td>'
                    + '<td class="os-mono">' + (pp ? esc(pp) : '<span class="text-muted">—</span>') + '</td>'
                    + '<td class="os-mono">' + esc(c.dst || '') + '</td>'
                    + '<td class="small">' + (trunk ? esc(trunk) : '<span class="text-muted">—</span>') + '</td>'
                    + '<td><span class="badge ' + badgeCls(disp) + '">' + esc(disp) + '</span></td>'
                    + '<td class="small"><div class="os-mono">' + esc(sipLabel) + '</div>' + errHtml + '</td>'
                    + '<td class="os-num os-mono">' + esc(c.duration_label || c.talk_label || String(c.duration || 0)) + '</td>'
                    + '<td class="os-mono small">' + (ip ? esc(ip) : '<span class="text-muted">—</span>') + '</td>'
                    + '</tr>';
            }).join('');
            box.innerHTML = '<table class="table table-sm mb-0 os-table os-user-stats-table"><thead><tr>'
                + '<th class="text-center" style="width:2.2rem" title="SIP trace"></th>'
                + '<th>Time</th><th>CLI</th><th>PP</th><th>Destination</th><th>Trunk</th><th>Status</th><th>SIP / error</th>'
                + '<th class="os-num">Duration</th><th>SIP IP</th>'
                + '</tr></thead><tbody>' + rows + '</tbody></table>';
        };
        var loadPack = function () {
            var sipId = root.getAttribute('data-active-sip') || '';
            var win = root.getAttribute('data-window') || '5';
            var disp = root.getAttribute('data-disposition') || '';
            var trunk = root.getAttribute('data-trunk-id') || '0';
            if (!sipId) { return; }
            root.classList.add('is-loading');
            var sep = base.indexOf('?') >= 0 ? '&' : '?';
            var qs = 'sip=' + encodeURIComponent(sipId)
                + '&window=' + encodeURIComponent(win)
                + '&disposition=' + encodeURIComponent(disp)
                + '&trunk_id=' + encodeURIComponent(trunk);
            fetch(base + sep + qs, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            })
                .then(function (r) { return r.ok ? r.json() : Promise.reject(new Error('bad')); })
                .then(function (data) {
                    if (!data || !data.ok) { throw new Error('bad'); }
                    render(data);
                })
                .catch(function () { /* keep prior pack */ })
                .finally(function () { root.classList.remove('is-loading'); });
        };
        Array.prototype.forEach.call(root.querySelectorAll('[data-os-user-stats-sip]'), function (btn) {
            btn.addEventListener('click', function () {
                var sipId = btn.getAttribute('data-os-user-stats-sip') || '';
                Array.prototype.forEach.call(root.querySelectorAll('[data-os-user-stats-sip]'), function (b) {
                    var on = b === btn;
                    b.classList.toggle('is-active', on);
                    b.setAttribute('aria-selected', on ? 'true' : 'false');
                });
                root.setAttribute('data-active-sip', sipId);
                loadPack();
            });
        });
        Array.prototype.forEach.call(root.querySelectorAll('[data-os-user-stats-window]'), function (btn) {
            btn.addEventListener('click', function () {
                var win = btn.getAttribute('data-os-user-stats-window') || '5';
                Array.prototype.forEach.call(root.querySelectorAll('[data-os-user-stats-window]'), function (b) {
                    b.classList.toggle('is-active', b === btn);
                });
                root.setAttribute('data-window', win);
                loadPack();
            });
        });
        var dispSel = root.querySelector('[data-os-user-stats-disposition]');
        if (dispSel) {
            dispSel.addEventListener('change', function () {
                root.setAttribute('data-disposition', dispSel.value || '');
                loadPack();
            });
        }
        var trunkSel = root.querySelector('[data-os-user-stats-trunk]');
        if (trunkSel) {
            trunkSel.addEventListener('change', function () {
                root.setAttribute('data-trunk-id', trunkSel.value || '0');
                loadPack();
            });
        }
        var refreshBtn = root.querySelector('[data-os-user-stats-refresh]');
        if (refreshBtn) {
            refreshBtn.addEventListener('click', function () { loadPack(); });
        }
    })();

/** ConnexCS-style /users/{id}/edit and /providers/{id}/edit — tabs + concurrent poll. */
    (function initCxUserPage() {
        var root = document.querySelector('[data-os-cx-user], [data-os-cx-provider]');
        if (!root) { return; }

        var navSelect = root.querySelector('[data-os-cx-nav-select]');

        function activateTab(id) {
            root.querySelectorAll('[data-os-cx-tab]').forEach(function (btn) {
                var on = btn.getAttribute('data-os-cx-tab') === id;
                btn.classList.toggle('is-active', on);
                btn.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            root.querySelectorAll('[data-os-cx-panel]').forEach(function (panel) {
                var on = panel.getAttribute('data-os-cx-panel') === id;
                panel.classList.toggle('is-active', on);
                if (on) { panel.removeAttribute('hidden'); }
                else { panel.setAttribute('hidden', ''); }
            });
            if (navSelect && navSelect.value !== id) {
                navSelect.value = id;
            }
            try {
                if (window.history && window.history.replaceState) {
                    var u = new URL(window.location.href);
                    u.hash = id;
                    window.history.replaceState(null, '', u.pathname + u.search + u.hash);
                }
            } catch (e) { /* ignore */ }
        }

        root.querySelectorAll('[data-os-cx-tab]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                activateTab(btn.getAttribute('data-os-cx-tab') || 'main');
            });
        });
        if (navSelect) {
            navSelect.addEventListener('change', function () {
                activateTab(navSelect.value || 'main');
            });
        }

        var hash = (window.location.hash || '').replace(/^#/, '');
        var initial = root.getAttribute('data-os-cx-initial-tab') || '';
        if (hash && root.querySelector('[data-os-cx-panel="' + hash + '"]')) {
            activateTab(hash);
        } else if (initial && root.querySelector('[data-os-cx-panel="' + initial + '"]')) {
            activateTab(initial);
        }

        root.querySelectorAll('[data-os-cx-refresh]').forEach(function (btn) {
            btn.addEventListener('click', function () { window.location.reload(); });
        });

        function showSipDetail(id) {
            root.querySelectorAll('[data-os-cx-sip-detail]').forEach(function (el) {
                var on = String(el.getAttribute('data-os-cx-sip-detail')) === String(id);
                if (on) { el.removeAttribute('hidden'); }
                else { el.setAttribute('hidden', ''); }
            });
            root.querySelectorAll('.os-cx-sip-row').forEach(function (row) {
                row.classList.toggle('is-active', String(row.getAttribute('data-os-cx-sip')) === String(id));
            });
        }

        root.querySelectorAll('[data-os-cx-sip-link]').forEach(function (a) {
            a.addEventListener('click', function (ev) {
                ev.preventDefault();
                var id = a.getAttribute('data-os-cx-sip-link');
                activateTab('auth');
                showSipDetail(id);
                var detail = root.querySelector('[data-os-cx-sip-detail="' + id + '"]');
                if (detail && detail.scrollIntoView) {
                    detail.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            });
        });

        root.querySelectorAll('[data-os-cx-sip-subtabs]').forEach(function (bar) {
            bar.querySelectorAll('button[data-sub]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var sub = btn.getAttribute('data-sub');
                    var card = bar.closest('.os-cx-sip-detail');
                    if (!card) { return; }
                    bar.querySelectorAll('button').forEach(function (b) {
                        b.classList.toggle('is-active', b === btn);
                    });
                    card.querySelectorAll('[data-subpanel]').forEach(function (p) {
                        var on = p.getAttribute('data-subpanel') === sub;
                        if (on) { p.removeAttribute('hidden'); }
                        else { p.setAttribute('hidden', ''); }
                    });
                });
            });
        });

        var liveUrl = root.getAttribute('data-live-url') || '';
        var usingEl = root.querySelector('[data-os-cx-cc-using]');
        var cpsUsingEl = root.querySelector('[data-os-cx-cps-using]');
        function pollCc() {
            if (!liveUrl || (!usingEl && !cpsUsingEl)) { return; }
            fetch(liveUrl, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                    if (!data) { return; }
                    if (usingEl && typeof data.using !== 'undefined') {
                        usingEl.textContent = String(data.using);
                    }
                    if (cpsUsingEl) {
                        var cps = data.cps_using;
                        if (typeof cps === 'undefined') { cps = data.cpsUsing; }
                        if (typeof cps === 'undefined') { cps = data.cps; }
                        if (typeof cps !== 'undefined') {
                            cpsUsingEl.textContent = String(cps);
                        }
                    }
                })
                .catch(function () { /* ignore */ });
        }
        pollCc();
        setInterval(pollCc, 5000);
    })();

    /* ASR cool-down blocked list: 1s countdown + Unblock (CSP blocks page inline scripts). */
    (function () {
        function fmtRemain(sec) {
            sec = Math.max(0, sec | 0);
            var m = Math.floor(sec / 60);
            var s = sec % 60;
            return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
        }
        function esc(s) {
            return String(s || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/"/g, '&quot;');
        }
        function ensureEndsAt(tr) {
            if (tr.getAttribute('data-ends-at')) { return; }
            var rem = parseInt(tr.getAttribute('data-remain-sec') || '0', 10) || 0;
            tr.setAttribute('data-ends-at', String(Date.now() + Math.max(0, rem) * 1000));
        }
        function remFor(tr) {
            ensureEndsAt(tr);
            var ends = parseInt(tr.getAttribute('data-ends-at') || '0', 10) || 0;
            return Math.max(0, Math.ceil((ends - Date.now()) / 1000));
        }
        function bindPanel(panel) {
            if (!panel || panel.getAttribute('data-os-asr-ready') === '1') { return; }
            panel.setAttribute('data-os-asr-ready', '1');
            var body = panel.querySelector('[data-os-asr-body]') || panel.querySelector('tbody');
            var countEl = panel.querySelector('[data-os-asr-count]');
            var emptyEl = panel.querySelector('[data-os-asr-empty]');
            var wrapEl = panel.querySelector('[data-os-asr-wrap]');
            var csrfEl = panel.querySelector('[data-os-asr-csrf]');
            var url = panel.getAttribute('data-blocks-url') || '';
            var unblockUrl = panel.getAttribute('data-unblock-url') || '';
            var returnTab = panel.getAttribute('data-return-tab') || 'asr-cooldown';
            var remainClass = panel.getAttribute('data-remain-class') || 'asr-remain';
            var colSpan = parseInt(panel.getAttribute('data-empty-cols') || '8', 10) || 8;
            if (!body) { return; }

            function syncEmpty() {
                var n = body.querySelectorAll('tr[data-remain-sec]').length;
                if (countEl) { countEl.textContent = n + ' blocked'; }
                if (wrapEl) { wrapEl.classList.toggle('d-none', n === 0); }
                if (emptyEl) { emptyEl.classList.toggle('d-none', n > 0); }
                if (n === 0 && !body.querySelector('tr.asr-empty') && !emptyEl) {
                    body.innerHTML = '<tr class="asr-empty"><td colspan="' + colSpan + '" class="text-muted small">No SIP users are in cool-down right now.</td></tr>';
                }
            }
            function tick() {
                body.querySelectorAll('tr[data-remain-sec]').forEach(function (tr) {
                    var rem = remFor(tr);
                    var cell = tr.querySelector('.' + remainClass) || tr.querySelector('[data-os-asr-remain]');
                    if (cell) { cell.textContent = fmtRemain(rem); }
                    if (rem <= 0) { tr.remove(); }
                });
                syncEmpty();
            }
            function rowHtml(b, stamp) {
                var user = String(b.username || '');
                var rem = Math.max(0, parseInt(b.remaining_sec || 0, 10) || 0);
                var until = parseInt(b.until_unix || 0, 10) || 0;
                var untilLocal = String(b.until_local || '');
                var ip = String(b.blocked_ip || '');
                var fw = !!b.fw_applied;
                var ends = stamp + rem * 1000;
                var fwHtml = fw
                    ? '<span class="badge text-bg-danger">DENY</span>'
                    : '<span class="badge text-bg-secondary">' + (returnTab === 'firewall' ? 'pending' : 'dial-only') + '</span>';
                if (returnTab === 'firewall') {
                    return '<tr data-user="' + esc(user).replace(/"/g, '') + '" data-until="' + until + '"'
                        + ' data-remain-sec="' + rem + '" data-ends-at="' + ends + '">'
                        + '<td><code>' + esc(user) + '</code></td>'
                        + '<td>' + (ip ? ('<code>' + esc(ip) + '</code>') : '—') + '</td>'
                        + '<td>' + fwHtml + '</td>'
                        + '<td class="' + remainClass + ' fw-semibold font-monospace" data-os-asr-remain>' + fmtRemain(rem) + '</td>'
                        + '<td class="text-end"><button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" data-asr-unblock="' + esc(user).replace(/"/g, '') + '">Unblock</button></td>'
                        + '</tr>';
                }
                return '<tr data-user="' + esc(user).replace(/"/g, '') + '" data-until="' + until + '"'
                    + ' data-remain-sec="' + rem + '" data-ends-at="' + ends + '">'
                    + '<td><code>' + esc(user) + '</code></td>'
                    + '<td>' + (ip ? ('<code>' + esc(ip) + '</code>') : '<span class="text-muted">—</span>') + '</td>'
                    + '<td>' + fwHtml + '</td>'
                    + '<td>' + (parseInt(b.asr_pct || 0, 10) || 0) + '%</td>'
                    + '<td>' + (parseInt(b.attempts || 0, 10) || 0) + '</td>'
                    + '<td class="' + remainClass + ' fw-semibold font-monospace" data-os-asr-remain>' + fmtRemain(rem) + '</td>'
                    + '<td class="asr-until small text-muted">' + esc(untilLocal) + '</td>'
                    + '<td class="text-end"><button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" data-asr-unblock="' + esc(user).replace(/"/g, '') + '">Unblock</button></td>'
                    + '</tr>';
            }
            function render(blocks) {
                blocks = Array.isArray(blocks) ? blocks : [];
                var stamp = Date.now();
                if (blocks.length === 0) {
                    body.innerHTML = emptyEl ? '' : ('<tr class="asr-empty"><td colspan="' + colSpan + '" class="text-muted small">No SIP users are in cool-down right now.</td></tr>');
                    syncEmpty();
                    return;
                }
                var html = '';
                blocks.forEach(function (b) { html += rowHtml(b, stamp); });
                body.innerHTML = html;
                syncEmpty();
            }
            function refresh() {
                if (!url) { return; }
                fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (data) {
                        if (!data || !data.ok) { return; }
                        // Preserve smooth local countdown for rows whose until_unix is unchanged.
                        var prevEnds = {};
                        var prevUntil = {};
                        body.querySelectorAll('tr[data-user]').forEach(function (tr) {
                            var u = tr.getAttribute('data-user') || '';
                            prevEnds[u] = tr.getAttribute('data-ends-at') || '';
                            prevUntil[u] = tr.getAttribute('data-until') || '';
                        });
                        render(data.blocks || []);
                        body.querySelectorAll('tr[data-user]').forEach(function (tr) {
                            var u = tr.getAttribute('data-user') || '';
                            if (prevEnds[u] && prevUntil[u] && prevUntil[u] === (tr.getAttribute('data-until') || '')) {
                                tr.setAttribute('data-ends-at', prevEnds[u]);
                                var cell = tr.querySelector('[data-os-asr-remain]') || tr.querySelector('.' + remainClass);
                                if (cell) { cell.textContent = fmtRemain(remFor(tr)); }
                            }
                        });
                    })
                    .catch(function () { /* ignore */ });
            }
            function resetUnblockBtn(btn) {
                if (!btn) { return; }
                btn.disabled = false;
                btn.removeAttribute('data-asr-armed');
                btn.classList.remove('btn-warning');
                btn.textContent = btn.getAttribute('data-asr-orig') || 'Unblock';
            }
            function showUnblockError(btn, msg) {
                resetUnblockBtn(btn);
                if (!btn) { return; }
                var prev = btn.getAttribute('data-asr-orig') || 'Unblock';
                btn.classList.add('btn-warning');
                btn.textContent = msg || 'Failed — retry';
                window.setTimeout(function () {
                    if (btn.textContent.indexOf('Failed') === 0 || btn.textContent.indexOf('retry') >= 0) {
                        btn.classList.remove('btn-warning');
                        btn.textContent = prev;
                    }
                }, 4000);
            }
            function doUnblock(user, btn) {
                if (!unblockUrl || !user) { return; }
                if (btn) {
                    if (!btn.getAttribute('data-asr-orig')) {
                        btn.setAttribute('data-asr-orig', (btn.textContent || 'Unblock').trim());
                    }
                    btn.disabled = true;
                    btn.textContent = 'Unblocking…';
                }
                var fd = new FormData();
                fd.append('username', user);
                fd.append('ajax', '1');
                fd.append('return_tab', returnTab);
                var csrf = (csrfEl && csrfEl.value) ? csrfEl.value : '';
                if (!csrf) {
                    var anyCsrf = document.querySelector('input[name="_csrf"]');
                    if (anyCsrf && anyCsrf.value) { csrf = anyCsrf.value; }
                }
                if (csrf) { fd.append('_csrf', csrf); }
                fetch(unblockUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: fd
                })
                    .then(function (r) {
                        return r.json().then(function (data) {
                            return { status: r.status, data: data };
                        }).catch(function () {
                            return { status: r.status, data: null };
                        });
                    })
                    .then(function (res) {
                        var data = res.data;
                        if (!data || !data.ok) {
                            var err = (data && data.error) ? String(data.error) : ('HTTP ' + res.status);
                            if (res.status === 419) { err = 'CSRF expired — reload page'; }
                            showUnblockError(btn, err.length > 28 ? 'Failed — retry' : err);
                            return;
                        }
                        var row = body.querySelector('tr[data-user="' + user.replace(/"/g, '') + '"]');
                        if (row) { row.remove(); }
                        tick();
                        refresh();
                    })
                    .catch(function () {
                        showUnblockError(btn, 'Network error');
                    });
            }
            // Two-click confirm — never window.confirm (browsers that block dialogs make it always false).
            body.addEventListener('click', function (ev) {
                var btn = ev.target && ev.target.closest ? ev.target.closest('[data-asr-unblock]') : null;
                if (!btn || btn.disabled) { return; }
                var user = btn.getAttribute('data-asr-unblock') || '';
                if (!user) { return; }
                if (btn.getAttribute('data-asr-armed') === '1') {
                    btn.removeAttribute('data-asr-armed');
                    doUnblock(user, btn);
                    return;
                }
                if (!btn.getAttribute('data-asr-orig')) {
                    btn.setAttribute('data-asr-orig', (btn.textContent || 'Unblock').trim());
                }
                btn.setAttribute('data-asr-armed', '1');
                btn.classList.add('btn-warning');
                btn.textContent = 'Click again to unblock';
                btn.title = 'Click again to clear cool-down + firewall DENY for ' + user;
                window.setTimeout(function () {
                    if (btn.getAttribute('data-asr-armed') === '1') {
                        resetUnblockBtn(btn);
                        btn.removeAttribute('title');
                    }
                }, 8000);
            });
            // Stamp ends-at for server-rendered rows using client clock.
            body.querySelectorAll('tr[data-remain-sec]').forEach(ensureEndsAt);
            tick();
            window.setInterval(tick, 1000);
            window.setInterval(refresh, 8000);
            refresh();
        }
        document.querySelectorAll('[data-os-asr-panel]').forEach(bindPanel);
    })();

    // Opened menus stay in a tab row. Closing a tab returns to the previous open menu.
    (function () {
        var bar = document.getElementById('osOpenTabs');
        var row = bar ? bar.querySelector('[data-os-open-tabs-row]') : null;
        if (!bar || !row) { return; }
        var key = 'osOpenMenus:' + (bar.getAttribute('data-user') || '0');
        var current = {
            path: bar.getAttribute('data-path') || '/',
            title: bar.getAttribute('data-title') || 'Page',
            icon: bar.getAttribute('data-icon') || 'bi-window',
            href: bar.getAttribute('data-href') || bar.getAttribute('data-home') || '/'
        };
        var home = bar.getAttribute('data-home') || '/';
        var read = function () {
            try {
                var raw = JSON.parse(localStorage.getItem(key) || '[]');
                return Array.isArray(raw) ? raw : [];
            } catch (e) {
                return [];
            }
        };
        var write = function (tabs) {
            try { localStorage.setItem(key, JSON.stringify(tabs.slice(-16))); } catch (e) {}
        };
        var tabs = read().filter(function (tab) {
            return tab && typeof tab.path === 'string' && typeof tab.href === 'string' && typeof tab.title === 'string';
        });
        var found = false;
        tabs = tabs.map(function (tab) {
            if (tab.path === current.path) {
                found = true;
                return current;
            }
            return tab;
        });
        if (!found) { tabs.push(current); }
        write(tabs);

        var render = function () {
            row.textContent = '';
            tabs.forEach(function (tab) {
                var link = document.createElement('a');
                link.className = 'os-open-tab' + (tab.path === current.path ? ' is-active' : '');
                link.href = tab.href;
                link.title = tab.title;
                if (tab.path === current.path) { link.setAttribute('aria-current', 'page'); }
                var icon = document.createElement('i');
                var iconName = /^bi-[a-z0-9-]+$/.test(tab.icon || '') ? tab.icon : 'bi-window';
                icon.className = 'bi ' + iconName;
                icon.setAttribute('aria-hidden', 'true');
                var label = document.createElement('span');
                label.textContent = tab.title;
                var close = document.createElement('button');
                close.type = 'button';
                close.className = 'os-open-tab-close';
                close.setAttribute('aria-label', 'Close ' + tab.title);
                close.innerHTML = '&times;';
                close.addEventListener('click', function (ev) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    var idx = tabs.findIndex(function (item) { return item.path === tab.path; });
                    tabs = tabs.filter(function (item) { return item.path !== tab.path; });
                    write(tabs);
                    if (tab.path !== current.path) {
                        render();
                        return;
                    }
                    var next = tabs[idx] || tabs[idx - 1] || null;
                    window.location.href = next ? next.href : home;
                });
                link.appendChild(icon);
                link.appendChild(label);
                link.appendChild(close);
                row.appendChild(link);
            });
            var active = row.querySelector('.os-open-tab.is-active');
            if (active && active.scrollIntoView) {
                active.scrollIntoView({ inline: 'nearest', block: 'nearest' });
            }
        };
        render();
    })();

    (function () {
        var body = document.body;
        if (!body || !body.classList.contains('os-app')) return;
        var hide = function (sel) {
            document.querySelectorAll(sel).forEach(function (el) {
                el.hidden = true;
                el.setAttribute('aria-hidden', 'true');
            });
        };
        if (body.getAttribute('data-perm-add') === '0') {
            hide('a[href*="/create"]');
        }
        if (body.getAttribute('data-perm-delete') === '0') {
            hide('form[action*="/delete"], form[action*="/release"], form[action*="/wipe-reports"]');
            hide('button[aria-label="Delete"], .btn-outline-danger .bi-trash');
        }
        if (body.getAttribute('data-perm-edit') === '0') {
            document.querySelectorAll('form[method="post"]').forEach(function (form) {
                var action = form.getAttribute('action') || '';
                if (/\/(delete|release|create)(\/|$|\?)/.test(action) || action.indexOf('/logout') !== -1) return;
                if (action.indexOf('/settings/admin-access') !== -1) return;
                form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (btn) {
                    btn.hidden = true;
                });
            });
        }
    })();
})();
