/**
 * Gallery for Immich: settings page. Warns before saving an http:// server URL, and runs the
 * connection test. Texts and settings come from gfiAdmin (see Gallery_For_Immich_Admin).
 */
(function() {
    var input  = document.getElementById('gfi-server-url');
    var modal  = document.getElementById('gfi-http-modal');
    var btnOk  = document.getElementById('gfi-http-confirm');
    var btnNo  = document.getElementById('gfi-http-cancel');
    if (!input || !modal) return;

    var form = input.closest('form');
    if (!form) return;

    var confirmed = false;

    function showModal() {
        modal.style.display = 'flex';
        btnNo.focus();
    }
    function hideModal() {
        modal.style.display = 'none';
    }

    form.addEventListener('submit', function(e) {
        if (confirmed) return; // already approved, let it through
        var val  = input.value.trim();
        var host = val.replace(/^http:\/\//i, '').split('/')[0].split(':')[0];
        if (val.toLowerCase().indexOf('http://') === 0 && host !== 'localhost' && host !== '127.0.0.1') {
            e.preventDefault();
            showModal();
        }
    });

    btnOk.addEventListener('click', function() {
        hideModal();
        confirmed = true;
        form.requestSubmit ? form.requestSubmit() : form.submit();
    });

    btnNo.addEventListener('click', hideModal);

    // Close on backdrop click
    modal.addEventListener('click', function(e) {
        if (e.target === modal || e.target === modal.firstElementChild) hideModal();
    });

    // Close on Escape
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && modal.style.display === 'flex') hideModal();
    });
})();

(function() {
    var btn        = document.getElementById('gfi-test-btn');
    var resultsDiv = document.getElementById('gfi-test-results');
    if (!btn) return;

    var labels    = gfiAdmin.labels;
    var nonce     = gfiAdmin.nonce;
    var ajaxUrl   = gfiAdmin.ajaxUrl;
    var videoMode = gfiAdmin.videoMode;
    var permissions = ['album.read', 'asset.read', 'asset.view'];
    if (videoMode === 'shared') {
        permissions.push('sharedLink.create', 'sharedLink.delete');
    }

    btn.addEventListener('click', function () {
        btn.disabled    = true;
        btn.textContent = labels.checking;
        resultsDiv.innerHTML = '';

        var data = new FormData();
        data.append('action', 'gallery_for_immich_test_connection');
        data.append('nonce', nonce);

        fetch(ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (resp) {
                btn.disabled    = false;
                btn.textContent = labels.check;

                if (!resp.success) {
                    resultsDiv.innerHTML =
                        '<div class="notice notice-error inline" style="margin:0;"><p>' +
                        escHtml(resp.data.message) + '</p></div>';
                    return;
                }

                var r       = resp.data.results;
                var details = resp.data.details || {};
                var allGood = true;
                var hasWarn = false;
                var only403 = true;
                var rows    = '';
                var notes   = '';

                /* Connection row */
                var connOk = r['connection'] === true;
                if (!connOk) allGood = false;
                rows += row(labels.connection, connOk ? true : false);

                /* Permission rows */
                permissions.forEach(function (p) {
                    var val = r[p];
                    if (val === false) {
                        allGood = false;
                        if (details[p] && details[p].status !== 403) only403 = false;
                    } else if (val !== true) {
                        /* 'not_owned' or null: the permission is present, the probe was
                           just inconclusive. Warn, but do not report it as missing. */
                        hasWarn = true;
                        if (val === 'not_owned') {
                            notes += '<p style="max-width:560px;margin-top:12px;">' + escHtml(labels.notOwnedHelp) + '</p>';
                        }
                    }
                    rows += row(p, val, details[p]);
                });

                var summary;
                if (!allGood) {
                    summary = '<div class="notice notice-error inline" style="margin:0 0 12px;"><p>' + escHtml(only403 ? labels.someKo : labels.someFailed) + '</p></div>';
                } else if (hasWarn) {
                    summary = '<div class="notice notice-warning inline" style="margin:0 0 12px;"><p>' + escHtml(labels.someWarn) + '</p></div>';
                } else {
                    summary = '<div class="notice notice-success inline" style="margin:0 0 12px;"><p>' + escHtml(labels.allOk) + '</p></div>';
                }

                summary += '<p>' + escHtml(labels.version) + ' <strong>' + escHtml(resp.data.version || labels.versionUnknown) + '</strong></p>';

                resultsDiv.innerHTML =
                    summary +
                    '<table class="widefat striped" style="max-width:560px;">' +
                    '<thead><tr><th>' + escHtml(labels.permission) + '</th><th>' + escHtml(labels.status) + '</th></tr></thead>' +
                    '<tbody>' + rows + '</tbody></table>' +
                    notes;
            })
            .catch(function (err) {
                btn.disabled    = false;
                btn.textContent = labels.check;
                resultsDiv.innerHTML =
                    '<div class="notice notice-error inline" style="margin:0;"><p>' +
                    escHtml(err.message) + '</p></div>';
            });
    });

    function row(label, val, detail) {
        var color, text;
        if (val === true)  { color = '#00a32a'; text = '✓ ' + labels.ok; }
        else if (val === false) {
            /* Show what Immich actually answered: a 403 is a missing permission, anything
               else (an error page from a reverse proxy, a 500) is a different problem. */
            color = '#d63638';
            text  = '✗ ' + (detail && detail.status !== 403 ? labels.failed : labels.missing);
            if (detail) text += ' (' + detail.text + ')';
        }
        else if (val === 'not_owned') { color = '#996800'; text = '! ' + labels.notOwned; }
        else               { color = '#996800'; text = '? ' + labels.unknown; }
        return '<tr><td><code>' + escHtml(label) + '</code></td>' +
               '<td style="color:' + color + ';font-weight:600;">' + escHtml(text) + '</td></tr>';
    }

    function escHtml(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }
})();
