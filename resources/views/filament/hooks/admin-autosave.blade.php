{{-- Form backup: local recovery for dirty forms + server recovery for unfinished create forms. --}}
<script>
(function () {
    if (window.__alternovaAutosaveV4) return;
    window.__alternovaAutosaveV4 = true;

    var S = {
        cfg: null,
        lt: null,
        st: null,
        lj: '',
        sj: '',
        sa: 0,
        el: null,
        on: navigator.onLine !== false,
        rest: {},
        bound: false,
        baselineKey: '',
        baselineJson: null,
        serverPending: false,
        discardPending: false
    };

    var MEANINGFUL = [
        'name', 'title', 'slug', 'description', 'repo_url', 'website_url',
        'intro_html', 'body_html', 'body', 'content', 'meta_title',
        'meta_description', 'focus_keyword', 'target_audience'
    ];

    function pageRoot() {
        return document.querySelector('.fi-resource-create-record-page, .fi-resource-edit-record-page');
    }

    function isPage() {
        return !!pageRoot();
    }

    function findWire() {
        if (!window.Livewire) return null;

        try {
            var page = pageRoot();
            var candidates = [];

            if (page) {
                if (page.hasAttribute('wire:id')) candidates.push(page);
                var pageNodes = page.querySelectorAll('[wire\\:id]');
                for (var p = 0; p < pageNodes.length; p++) candidates.push(pageNodes[p]);
            }

            // Prefer the Livewire component that owns the actual resource form.
            for (var i = 0; i < candidates.length; i++) {
                var pageId = candidates[i].getAttribute('wire:id');
                if (!pageId) continue;
                var pageComponent = Livewire.find(pageId);
                if (!pageComponent) continue;
                try {
                    var pageData = pageComponent.get('data');
                    if (pageData !== undefined && pageData !== null && typeof pageData === 'object') {
                        return pageComponent;
                    }
                } catch (e) {}
            }

            // Fallback for Filament versions whose resource page root is nested.
            var nodes = document.querySelectorAll('[wire\\:id]');
            for (var j = 0; j < nodes.length; j++) {
                var id = nodes[j].getAttribute('wire:id');
                if (!id) continue;
                var component = Livewire.find(id);
                if (!component) continue;
                try {
                    var data = component.get('data');
                    if (data !== undefined && data !== null && typeof data === 'object') return component;
                } catch (e) {}
            }

            if (typeof Livewire.all === 'function') {
                var all = Livewire.all();
                for (var k = 0; k < all.length; k++) {
                    try {
                        var allData = all[k].get('data');
                        if (allData !== undefined && allData !== null && typeof allData === 'object') return all[k];
                    } catch (e) {}
                }
            }
        } catch (e) {}

        return null;
    }

    function wm(el) {
        if (!el || !el.attributes) return null;
        for (var i = 0; i < el.attributes.length; i++) {
            var name = el.attributes[i].name;
            if (name === 'wire:model' || name.indexOf('wire:model.') === 0) return el.attributes[i].value;
        }
        return null;
    }

    function setPath(object, path, value) {
        if (!path) return;
        var parts = path.replace(/\\[(\\d+)\\]/g, '.$1').split('.');
        var current = object;

        for (var i = 0; i < parts.length - 1; i++) {
            var key = parts[i];
            if (current[key] == null || typeof current[key] !== 'object') {
                current[key] = /^\\d+$/.test(parts[i + 1]) ? [] : {};
            }
            current = current[key];
        }

        current[parts[parts.length - 1]] = value;
    }

    function valueOf(el) {
        if (!el) return null;
        var type = (el.type || '').toLowerCase();
        var tag = (el.tagName || '').toLowerCase();

        if (type === 'checkbox') {
            return el.value && el.value !== 'on' ? (el.checked ? el.value : null) : !!el.checked;
        }
        if (type === 'radio') return el.checked ? el.value : undefined;
        if (tag === 'select' && el.multiple) {
            return Array.prototype.map.call(el.selectedOptions, function (option) { return option.value; });
        }

        return el.value;
    }

    function collect() {
        var data = {};
        var component = findWire();

        if (component) {
            try {
                var live = component.get('data');
                if (live && typeof live === 'object') data = JSON.parse(JSON.stringify(live));
            } catch (e) {}
        }

        var root = pageRoot() || document;
        var fields = root.querySelectorAll('input, textarea, select');

        for (var i = 0; i < fields.length; i++) {
            var el = fields[i];
            var model = wm(el);
            if (!model || model.indexOf('data.') !== 0) continue;

            var value = valueOf(el);
            if (value === undefined) continue;
            setPath(data, model.slice(5), value);
        }

        // TinyMCE is wire:ignored; its Alpine component syncs content into Livewire.
        if (window.tinymce && tinymce.editors) {
            for (var j = 0; j < tinymce.editors.length; j++) {
                var editor = tinymce.editors[j];
                if (!editor || editor.isHidden()) continue;

                var textarea = editor.getElement && editor.getElement();
                var editorModel = textarea ? wm(textarea) : null;
                if (!editorModel && editor.id && editor.id.indexOf('data.') === 0) editorModel = editor.id;

                if (editorModel && editorModel.indexOf('data.') === 0) {
                    try { setPath(data, editorModel.slice(5), editor.getContent()); } catch (e) {}
                }
            }
        }

        return data;
    }

    function stableValue(value) {
        if (Array.isArray(value)) return value.map(stableValue);
        if (value && typeof value === 'object') {
            var result = {};
            Object.keys(value).sort().forEach(function (key) {
                result[key] = stableValue(value[key]);
            });
            return result;
        }
        return value;
    }

    function snapshot(data) {
        try { return JSON.stringify(stableValue(data || {})); } catch (e) { return null; }
    }

    function captureBaseline() {
        if (!S.cfg || !findWire()) return false;
        var initial = snapshot(collect());
        if (initial === null) return false;
        S.baselineKey = S.cfg.key;
        S.baselineJson = initial;
        return true;
    }

    function isDirty(data) {
        if (S.baselineJson === null) return false;
        return snapshot(data) !== S.baselineJson;
    }

    function meaningful(data) {
        if (!data || typeof data !== 'object') return false;

        for (var i = 0; i < MEANINGFUL.length; i++) {
            var key = MEANINGFUL[i];
            if (typeof data[key] === 'string' && data[key].replace(/<[^>]+>/g, '').trim().length > 0) return true;
        }

        for (var name in data) {
            if (!Object.prototype.hasOwnProperty.call(data, name)) continue;
            var value = data[name];
            if (typeof value === 'string' && value.replace(/<[^>]+>/g, '').trim().length >= 2) return true;
        }

        return false;
    }

    function status(message, kind) {
        if (!isPage()) return;

        if (!S.el || !document.body.contains(S.el)) {
            var heading = document.querySelector('.fi-header-heading, h1.fi-header-heading, .fi-page-header');
            if (!heading) return;

            S.el = document.createElement('div');
            S.el.id = 'alternova-autosave-status';
            S.el.setAttribute('aria-live', 'polite');
            S.el.style.cssText = 'font-size:12px;font-weight:500;margin-top:6px;opacity:.9;';
            if (heading.parentNode) heading.parentNode.insertBefore(S.el, heading.nextSibling);
        }

        if (!S.el) return;
        S.el.textContent = message || '';
        S.el.style.color = kind === 'error' ? '#dc2626' : (kind === 'ok' ? '#059669' : '#64748b');
        S.el.style.display = message ? '' : 'none';
    }

    function removeLocal() {
        if (!S.cfg || !S.cfg.key) return;
        try { localStorage.removeItem(S.cfg.key); } catch (e) {}
    }

    function discardServerIfClean() {
        if (!S.cfg || !S.cfg.isCreate || !S.sj || S.serverPending || S.discardPending) return;

        var component = findWire();
        if (!component) return;

        S.discardPending = true;
        Promise.resolve(component.call('discardAutoSaveDraft'))
            .then(function () { S.sj = ''; })
            .catch(function () {})
            .finally(function () { S.discardPending = false; });
    }

    function saveLocal(data) {
        if (!S.cfg || !S.cfg.key || S.baselineJson === null) return;

        if (!meaningful(data) || !isDirty(data)) {
            removeLocal();
            S.lj = '';
            discardServerIfClean();
            if (!meaningful(data)) status('', null);
            return;
        }

        var dataJson = snapshot(data);
        if (!dataJson || dataJson === S.lj) return;

        try {
            var payload = {
                t: Date.now(),
                resource: S.cfg.resource,
                recordId: S.cfg.recordId,
                data: data
            };
            var json = JSON.stringify(payload);

            if (json.length > 1500000) {
                status('Backup too large', 'error');
                return;
            }

            localStorage.setItem(S.cfg.key, json);
            S.lj = dataJson;
            status('Unsaved changes backed up · ' + new Date().toLocaleTimeString(), 'ok');
        } catch (e) {
            status('Could not back up on this device', 'error');
        }
    }

    function readLocal() {
        if (!S.cfg || !S.cfg.key) return null;
        try {
            var raw = localStorage.getItem(S.cfg.key);
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    function clearKey(key) {
        try { if (key) localStorage.removeItem(key); } catch (e) {}
        if (S.cfg && S.cfg.key === key) {
            S.lj = '';
            S.sj = '';
            S.baselineKey = key;
            S.baselineJson = snapshot(collect());
            status('', null);
        }
    }

    function clearLocal() {
        removeLocal();
        S.lj = '';
        S.sj = '';
        S.baselineKey = S.cfg ? S.cfg.key : '';
        S.baselineJson = snapshot(collect());
        status('', null);
    }

    function syncServer(data, force) {
        if (!S.cfg || !S.cfg.isCreate || S.cfg.demo || (!S.on && !force)) return;

        if (!meaningful(data) || !isDirty(data)) {
            discardServerIfClean();
            return;
        }

        var component = findWire();
        if (!component) return;

        var json = snapshot(data);
        var now = Date.now();

        if (!json || json === S.sj || S.serverPending) return;
        if (!force && (now - S.sa) < (S.cfg.serverMs || 60000)) return;

        S.sa = now;
        S.serverPending = true;

        Promise.resolve(component.call('persistAutoSaveDraft', data))
            .then(function () {
                S.sj = json;
            })
            .catch(function () {
                S.sj = '';
                S.sa = 0;
            })
            .finally(function () {
                S.serverPending = false;
                var latest = collect();
                if (!meaningful(latest) || !isDirty(latest)) discardServerIfClean();
            });
    }

    function tickLocal() {
        if (!isPage() || !S.cfg) return;
        saveLocal(collect());
    }

    function tickServer() {
        if (!S.on || !isPage() || !S.cfg) return;
        syncServer(collect(), false);
    }

    function schedule() {
        clearInterval(S.lt);
        clearInterval(S.st);

        if (!S.cfg || !S.cfg.enabled) return;

        S.lt = setInterval(tickLocal, S.cfg.localMs || 2500);
        S.st = setInterval(tickServer, S.cfg.serverMs || 60000);
    }

    function tryRestore() {
        if (!isPage() || !S.cfg) return;

        var restoreState = S.rest[S.cfg.key];
        if (restoreState === 'done' || restoreState === 'inflight') return;

        var component = findWire();
        if (!component) {
            setTimeout(tryRestore, 400);
            return;
        }

        var current = collect();
        if (S.baselineKey !== S.cfg.key || S.baselineJson === null) {
            captureBaseline();
            if (S.baselineJson === null) {
                setTimeout(tryRestore, 400);
                return;
            }
        }

        var local = readLocal();

        if (local && local.data && meaningful(local.data)) {
            if (local.t && (Date.now() - local.t) > 7 * 24 * 3600 * 1000) {
                removeLocal();
                S.lj = '';
            } else if (snapshot(local.data) !== S.baselineJson) {
                S.rest[S.cfg.key] = 'inflight';
                Promise.resolve(component.call('restoreAutoSaveDraft', local.data, true))
                    .then(function () {
                        S.lj = snapshot(local.data) || '';
                        status('Restored unsaved backup · ' + (local.t ? new Date(local.t).toLocaleString() : ''), 'ok');
                    })
                    .catch(function () {
                        S.rest[S.cfg.key] = 'failed';
                        status('Could not restore the local backup', 'error');
                    })
                    .finally(function () {
                        if (S.rest[S.cfg.key] === 'inflight') S.rest[S.cfg.key] = 'done';
                    });
                return;
            } else {
                // A backup identical to the current saved form is stale, not work to restore.
                removeLocal();
                S.lj = '';
            }
        }

        if (S.cfg.isCreate) {
            S.rest[S.cfg.key] = 'inflight';
            Promise.resolve(component.call('loadServerDraftIfNeeded', !!S.cfg.resume))
                .then(function () {
                    // Remember a restored server draft so clearing/reverting the
                    // create form also removes the old server copy.
                    var restored = collect();
                    S.sj = isDirty(restored) && meaningful(restored) ? snapshot(restored) : '';
                })
                .catch(function () {})
                .finally(function () {
                    S.rest[S.cfg.key] = 'done';
                });
        } else {
            S.rest[S.cfg.key] = 'done';
        }
    }

    function onActivity() {
        clearTimeout(S._db);
        S._db = setTimeout(tickLocal, 800);
    }

    function bind() {
        if (S.bound) return;
        S.bound = true;

        document.addEventListener('input', function () {
            if (S.cfg && isPage()) onActivity();
        }, true);

        document.addEventListener('change', function () {
            if (S.cfg && isPage()) onActivity();
        }, true);

        window.addEventListener('online', function () {
            S.on = true;
            tickLocal();
            syncServer(collect(), true);
        });

        window.addEventListener('offline', function () {
            S.on = false;
            tickLocal();
        });

        window.addEventListener('beforeunload', function () {
            tickLocal();
        });
    }

    window.__alternovaAutosave = {
        init: function (config) {
            if (!config || !config.enabled || !isPage()) return;

            bind();
            var sameKey = S.cfg && S.cfg.key === config.key;
            S.cfg = config;

            if (!sameKey) {
                S.el = null;
                S.lj = '';
                S.sj = '';
                S.sa = 0;
                S.baselineKey = config.key;
                S.baselineJson = null;
                captureBaseline();
                S.serverPending = false;
                S.discardPending = false;
                schedule();

                S.rest[config.key] = 'scheduled';
                setTimeout(tryRestore, 600);
            } else {
                if (!S.lt || !S.st) schedule();
                if (S.baselineJson === null && S.rest[config.key] !== 'inflight') {
                    captureBaseline();
                    S.rest[config.key] = 'scheduled';
                    setTimeout(tryRestore, 300);
                }
            }
        },
        clear: function () {
            clearLocal();
        },
        clearKey: function (key) {
            clearKey(key);
        },
        dump: function () {
            var data = collect();
            return {
                cfg: S.cfg,
                draft: data,
                stored: readLocal(),
                dirty: isDirty(data),
                meaningful: meaningful(data)
            };
        }
    };

    var livewireEventsBound = false;

    function bindLivewireEvents() {
        if (!window.Livewire || livewireEventsBound || typeof Livewire.on !== 'function') return;

        livewireEventsBound = true;

        Livewire.on('autosave-clear', function () {
            window.__alternovaAutosave.clear();
        });

        Livewire.on('autosave-init', function (payload) {
            var config = payload && payload.config ? payload.config : payload;
            if (config) window.__alternovaAutosave.init(config);
        });
    }

    // The panel hook is rendered after Livewire's scripts in some deployments,
    // so bind immediately when Livewire is already available as well as on init.
    bindLivewireEvents();
    document.addEventListener('livewire:init', bindLivewireEvents);

    document.addEventListener('livewire:navigated', function () {
        S.el = null;
        S.rest = {};
        S.baselineKey = '';
        S.baselineJson = null;
    });
})();
</script>
