// Opens an RSVP link (public/rsvp.php). The secret is in the URL fragment,
// which browsers never send to the server; this copies it into the hidden
// form, removes it from the address bar and submits the form by POST.
// A link pasted into the same tab later changes only the fragment, so the
// hashchange event opens it too.
(function () {
    'use strict';
    var form = document.querySelector('[data-rsvp-open]');
    if (!form) {
        return;
    }
    function open(fromLoad) {
        var token = window.location.hash.replace(/^#/, '');
        if (!/^[0-9a-f]{64}$/.test(token)) {
            var status = document.querySelector('[data-rsvp-status]');
            if (status && (fromLoad || token !== '')) {
                status.textContent = 'This RSVP link is incomplete. Copy the whole link from your invitation and try again.';
                status.classList.add('share-error');
            }
            return;
        }
        form.querySelector('[data-rsvp-token]').value = token;
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', window.location.pathname);
        }
        form.submit();
    }
    window.addEventListener('hashchange', function () { open(false); });
    if (document.querySelector('[data-rsvp-status]')) {
        open(true);
    }
})();
