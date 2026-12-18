/* GDMS Integration configuration behavior. Loaded by GLPI's nonce-aware script hook. */
(function () {
    'use strict';

    function initConfigurationForm() {

        var configForm = document.getElementById('main-config-form');
        if (configForm) {
            var entitySelect = configForm.querySelector('[name="entities_id"]');
            if (entitySelect) {
                var loadedEntity = entitySelect.value;

                function formState() {
                    var data = new FormData(configForm);
                    data.delete('entities_id');

                    return JSON.stringify(Array.from(data.entries()).map(function (entry) {
                        var value = entry[1];
                        return [
                            entry[0],
                            typeof value === 'string'
                                ? value
                                : [value.name || '', value.size || 0, value.lastModified || 0]
                        ];
                    }));
                }

                var initialFormState = formState();
                window.jQuery(entitySelect).on('change', function () {
                    if (entitySelect.value === loadedEntity) {
                        return;
                    }

                    if (
                        formState() !== initialFormState
                        && !window.confirm('Discard unsaved changes and switch entity?')
                    ) {
                        // Scope the event to Select2 so this handler is not called
                        // again while the visible selection is restored.
                        window.jQuery(entitySelect).val(loadedEntity).trigger('change.select2');
                        return;
                    }

                    var targetUrl = new URL(window.location.href);
                    targetUrl.searchParams.set('entities_id', entitySelect.value || '0');
                    window.location.assign(targetUrl.toString());
                });
            }
        }

document.querySelectorAll('.gdms-pw-toggle').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var input = document.getElementById(this.dataset.target);
        if (!input) return;
        input.type = input.type === 'password' ? 'text' : 'password';
        this.querySelector('i').className = input.type === 'password' ? 'ti ti-eye' : 'ti ti-eye-slash';
    });
});
document.querySelectorAll('.gdms-import-form').forEach(function(form) {
    form.addEventListener('submit', function(e) {
        var btn = form.querySelector('.gdms-import-btn');
        if (!btn) return;
        var spin = btn.querySelector('.gdms-spin');
        var icon = btn.querySelector('.gdms-icon');

        if (form.dataset.download) {
            e.preventDefault();
            if (spin) spin.classList.remove('d-none');
            if (icon) icon.classList.add('d-none');
            btn.disabled = true;

            var fd = new FormData(form);
            var submitter = e.submitter || form.querySelector('[type="submit"]');
            if (submitter && submitter.name) fd.append(submitter.name, submitter.value || '1');
            var token = fd.get('_glpi_csrf_token') || '';
            fd.delete('_glpi_csrf_token');

            var requestHeaders = { 'X-Requested-With': 'XMLHttpRequest' };
            if (token) {
                requestHeaders['X-Glpi-Csrf-Token'] = token;
            }

            fetch(location.href, {
                method: 'POST',
                headers: requestHeaders,
                body: fd
            }).then(function(r) {
                var cd = r.headers.get('Content-Disposition') || '';
                var m  = cd.match(/filename="([^"]+)"/);
                var fn = m ? m[1] : 'gdms_config.json';
                var newToken = token ? r.headers.get('X-Gdms-New-Csrf-Token') : null;
                if (newToken) {
                    var ti = form.querySelector('[name="_glpi_csrf_token"]');
                    if (ti) ti.value = newToken;
                }
                return r.blob().then(function(blob) {
                    var a = document.createElement('a');
                    a.href = URL.createObjectURL(blob);
                    a.download = fn;
                    document.body.appendChild(a);
                    a.click();
                    setTimeout(function() { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
                });
            }).finally(function() {
                btn.disabled = false;
                if (spin) spin.classList.add('d-none');
                if (icon) icon.classList.remove('d-none');
            });
        } else {
            if (spin) spin.classList.remove('d-none');
            if (icon) icon.classList.add('d-none');
            setTimeout(function() { btn.disabled = true; }, 0);
        }
    });
});

    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initConfigurationForm, { once: true });
    } else {
        initConfigurationForm();
    }
})();
