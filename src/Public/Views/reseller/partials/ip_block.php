<?php
// XC_DM v081: whether an address is blocked, and the reseller's request to the
// admin to unblock it. Used by the IP popups (Live Connections, Line Activity,
// Users, Enigmas) and the dashboard's Check IP card: they hand the `blocked`
// object of ip_whois or ip_check to XcdmIpBlock.render(element).
?>
<script>
    window.XcdmIpBlock = window.XcdmIpBlock || (function() {
        var t = <?= json_encode([
            'blocked' => $language::get('ip_blocked'),
            'not_blocked' => $language::get('ip_not_blocked'),
            'since' => $language::get('ip_blocked_since'),
            'reason' => $language::get('ip_block_reason'),
            'request' => $language::get('ip_request_unblock'),
            'note' => $language::get('ip_request_note'),
            'sent' => $language::get('ip_unblock_sent'),
            'too_soon' => $language::get('ip_unblock_too_soon'),
            'limit' => $language::get('ip_unblock_limit'),
            'off' => $language::get('ip_unblock_off'),
            'failed' => $language::get('ip_unblock_failed'),
            'invalid' => $language::get('ip_invalid'),
            'not_blocked_now' => $language::get('ip_not_blocked'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        var esc = function(s) {
            return (s == null ? '' : String(s)).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        };
        var when = function(ts) {
            return ts ? new Date(ts * 1000).toLocaleString() : '';
        };
        var answers = {
            sent: ['success', t.sent],
            too_soon: ['warning', t.too_soon],
            limit: ['warning', t.limit],
            off: ['secondary', t.off],
            failed: ['danger', t.failed],
            invalid: ['danger', t.invalid],
            not_blocked: ['success', t.not_blocked_now]
        };

        function render(el, b) {
            if (!el) {
                return;
            }
            if (!b) {
                el.innerHTML = '';
                return;
            }
            if (!b.blocked) {
                el.innerHTML = '<div class="alert alert-success d-flex align-items-center gap-2 mb-0 py-2"><i class="icon-base ti tabler-circle-check"></i><span>' + esc(t.not_blocked) + '</span></div>';
                return;
            }
            el.innerHTML =
                '<div class="alert alert-danger mb-0 py-2">' +
                '<div class="fw-semibold mb-1"><i class="icon-base ti tabler-ban me-1"></i>' + esc(t.blocked) + '</div>' +
                '<div class="small">' + esc(t.reason) + ': ' + esc(b.reason) + (b.since ? '<br>' + esc(t.since) + ': ' + esc(when(b.since)) : '') + '</div>' +
                '<div class="mt-2"><input type="text" class="form-control form-control-sm mb-2 js-xb-note" maxlength="200" placeholder="' + esc(t.note) + '">' +
                '<button type="button" class="btn btn-sm btn-outline-danger js-xb-request">' + esc(t.request) + '</button>' +
                '<div class="small mt-2 js-xb-answer"></div></div></div>';
            var button = el.querySelector('.js-xb-request');
            button.addEventListener('click', function() {
                var body = new URLSearchParams();
                body.set('ip', b.ip);
                body.set('note', el.querySelector('.js-xb-note').value || '');
                button.disabled = true;
                fetch('./api?action=ip_unblock_request', {
                        method: 'POST',
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest',
                            'Content-Type': 'application/x-www-form-urlencoded'
                        },
                        body: body.toString()
                    })
                    .then(function(r) {
                        return r.json();
                    })
                    .then(function(r) {
                        var a = answers[(r && r.status) || 'failed'] || answers.failed;
                        el.querySelector('.js-xb-answer').innerHTML = '<span class="text-' + a[0] + '">' + esc(a[1]) + '</span>';
                        if (!r || r.status !== 'sent') {
                            button.disabled = false;
                        }
                    })
                    .catch(function() {
                        el.querySelector('.js-xb-answer').innerHTML = '<span class="text-danger">' + esc(t.failed) + '</span>';
                        button.disabled = false;
                    });
            });
        }

        function check(ip, el) {
            el.innerHTML = '<div class="text-center py-2"><span class="spinner-border spinner-border-sm" role="status"></span></div>';
            fetch('./api?action=ip_check&ip=' + encodeURIComponent(ip), {
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                })
                .then(function(r) {
                    return r.json();
                })
                .then(function(r) {
                    if (!r || !r.result) {
                        el.innerHTML = '<div class="alert alert-danger mb-0 py-2">' + esc(t.invalid) + '</div>';
                        return;
                    }
                    render(el, r.blocked);
                })
                .catch(function() {
                    el.innerHTML = '<div class="alert alert-danger mb-0 py-2">' + esc(t.failed) + '</div>';
                });
        }

        return {
            render: render,
            check: check
        };
    })();
</script>
