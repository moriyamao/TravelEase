/*
 * TravelEase theme and header behaviour, loaded in <head> on every page.
 *
 * - Light/dark mode: follows the device setting until the visitor picks one
 *   with the moon/sun button; the choice is remembered in this browser only.
 *   The theme is applied before the page paints, so there is no light flash.
 * - Switching animates: a circular reveal from the button where the browser
 *   supports view transitions, otherwise a short colour fade. Both are skipped
 *   for people who ask for reduced motion.
 * - Glass header: headers become more opaque with a soft shadow once the page
 *   is scrolled.
 */
(function () {
    'use strict';
    var KEY = 'travelease-theme';
    var root = document.documentElement;
    var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function stored() {
        try { var v = localStorage.getItem(KEY); return v === 'dark' || v === 'light' ? v : null; } catch (e) { return null; }
    }
    function current() { return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'; }
    function apply(theme) {
        root.setAttribute('data-theme', theme);
        root.style.colorScheme = theme;
        var buttons = document.querySelectorAll('[data-theme-toggle]');
        for (var i = 0; i < buttons.length; i++) label(buttons[i]);
        document.dispatchEvent(new CustomEvent('travelease:theme', { detail: { theme: theme } }));
    }
    apply(stored() || (media && media.matches ? 'dark' : 'light'));
    if (media && media.addEventListener) {
        media.addEventListener('change', function (e) { if (!stored()) apply(e.matches ? 'dark' : 'light'); });
    }

    var MOON = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M20.7 14.6A8.5 8.5 0 0 1 9.4 3.3a.75.75 0 0 0-1-.9 10 10 0 1 0 13.2 13.2.75.75 0 0 0-.9-1Z"/></svg>';
    var SUN = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="4.5" fill="currentColor"/><g stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 1.8v2.4M12 19.8v2.4M1.8 12h2.4M19.8 12h2.4M4.8 4.8l1.7 1.7M17.5 17.5l1.7 1.7M4.8 19.2l1.7-1.7M17.5 6.5l1.7-1.7"/></g></svg>';

    function label(button) {
        var dark = current() === 'dark';
        button.innerHTML = (dark ? SUN : MOON) + '<span class="sr-only">' + (dark ? 'Switch to light mode' : 'Switch to dark mode') + '</span>';
        button.setAttribute('aria-pressed', dark ? 'true' : 'false');
        button.title = dark ? 'Light mode' : 'Dark mode';
    }

    function toggle(event) {
        var next = current() === 'dark' ? 'light' : 'dark';
        try { localStorage.setItem(KEY, next); } catch (e) { /* private mode: still switch for this page */ }
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (reduce) { apply(next); return; }
        if (document.startViewTransition) {
            var rect = event.currentTarget.getBoundingClientRect();
            var x = rect.left + rect.width / 2, y = rect.top + rect.height / 2;
            var r = Math.hypot(Math.max(x, innerWidth - x), Math.max(y, innerHeight - y));
            var t = document.startViewTransition(function () { apply(next); });
            t.ready.then(function () {
                root.animate({ clipPath: ['circle(0px at ' + x + 'px ' + y + 'px)', 'circle(' + r + 'px at ' + x + 'px ' + y + 'px)'] },
                    { duration: 520, easing: 'cubic-bezier(.4,0,.2,1)', pseudoElement: '::view-transition-new(root)' });
            }).catch(function () {});
            return;
        }
        root.classList.add('theme-fading');
        apply(next);
        setTimeout(function () { root.classList.remove('theme-fading'); }, 450);
    }

    function makeButton(extraClass) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'theme-toggle' + (extraClass ? ' ' + extraClass : '');
        b.setAttribute('data-theme-toggle', '');
        label(b);
        b.addEventListener('click', toggle);
        return b;
    }

    function init() {
        // The calendar for date fields loads only on pages that have one.
        if (document.querySelector('input[type="date"]') && !document.querySelector('script[src^="/assets/js/date-picker.js"]')) {
            var s = document.createElement('script');
            s.src = '/assets/js/date-picker.js';
            document.head.appendChild(s);
        }
        // Put the button in the page's own navigation when there is one.
        var nav = document.querySelector('.app-nav, .landing-nav');
        if (nav) {
            var signout = nav.querySelector('.nav-signout-form');
            nav.insertBefore(makeButton(), signout || null);
        } else if (!document.body.classList.contains('no-theme-toggle')) {
            document.body.appendChild(makeButton('theme-toggle-floating'));
        }
        var headers = document.querySelectorAll('.app-header, .landing-header');
        if (headers.length) {
            var ticking = false;
            var update = function () {
                ticking = false;
                var scrolled = window.scrollY > 8;
                for (var i = 0; i < headers.length; i++) headers[i].classList.toggle('is-scrolled', scrolled);
            };
            window.addEventListener('scroll', function () { if (!ticking) { ticking = true; requestAnimationFrame(update); } }, { passive: true });
            update();
        }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
