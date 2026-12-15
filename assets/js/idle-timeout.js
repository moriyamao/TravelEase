/*
 * Idle sign-out countdown. The server ends a session after SESSION_IDLE_SECONDS
 * without a request; this shows a warning shortly before, offers "Stay signed
 * in" (which makes a request), and at zero opens the sign-in page, where the
 * server explains that the session ended.
 */
(function () {
    var script = document.currentScript;
    var idle = parseInt(script && script.dataset.idle, 10);
    var box = document.getElementById('idle-warning');
    if (!idle || !box) return;
    var warnFor = Math.min(30, Math.max(10, Math.floor(idle / 4)));
    var counter = box.querySelector('[data-idle-seconds]');
    var deadline, warnTimer, tick;

    function start() {
        clearTimeout(warnTimer); clearInterval(tick);
        box.hidden = true;
        deadline = Date.now() + idle * 1000;
        warnTimer = setTimeout(warn, (idle - warnFor) * 1000);
    }
    function warn() {
        box.hidden = false;
        update();
        tick = setInterval(update, 1000);
    }
    function update() {
        var left = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        counter.textContent = String(left);
        if (left <= 0) {
            clearInterval(tick);
            // A moment after the server's limit, so the server ends the session.
            setTimeout(function () { window.location.href = '/auth/login.php?idle=1'; }, 1500);
        }
    }
    // Typing, clicking or scrolling counts as activity: at most once a minute
    // it quietly tells the server (which resets its own timer) and restarts
    // the countdown, so nobody is signed out in the middle of filling a form.
    var lastPing = Date.now();
    ['keydown', 'pointerdown', 'input', 'wheel', 'touchstart'].forEach(function (type) {
        document.addEventListener(type, function () {
            if (!box.hidden || Date.now() - lastPing < 60000) return;
            lastPing = Date.now();
            fetch('/auth/keepalive.php', { method: 'POST', credentials: 'same-origin' }).then(function (r) {
                if (r.status === 204) start();
            }).catch(function () {});
        }, { passive: true, capture: true });
    });
    box.querySelector('[data-idle-stay]').addEventListener('click', function () {
        fetch('/auth/keepalive.php', { method: 'POST', credentials: 'same-origin' }).then(function (r) {
            if (r.status === 204) start(); else window.location.href = '/auth/login.php?idle=1';
        }).catch(start);
    });
    start();
})();
