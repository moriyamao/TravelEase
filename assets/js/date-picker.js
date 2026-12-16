/*
 * TravelEase calendar for date fields.
 *
 * Every <input type="date"> keeps working as a normal field (typing, form
 * validation, the server checks). On devices with a mouse, clicking it opens
 * a calendar instead of the browser's own picker. Fields linked with
 * data-after="<start field id>" form a range: picking the start moves straight
 * on to the end, and the days between are highlighted. A wrapper with
 * [data-range-summary] gets a line like "5 days · Sat, May 1 → Wed, May 5".
 *
 * Keyboard: Alt+Down or F4 opens; arrows move by day/week; PageUp/PageDown
 * change month; Enter picks; Escape closes.
 */
(function () {
    'use strict';
    if (!document.querySelector || !window.addEventListener) return;
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var DOW = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];
    var SHORT = { weekday: 'short', month: 'short', day: 'numeric' };
    var pop = null, active = null, view = null, focusDay = null, rangeStart = null;

    function parse(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || '');
        if (!m) return null;
        var d = new Date(+m[1], +m[2] - 1, +m[3]);
        return d.getMonth() === +m[2] - 1 ? d : null;
    }
    function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
    function addDays(d, n) { return new Date(d.getFullYear(), d.getMonth(), d.getDate() + n); }
    function sameDay(a, b) { return a && b && a.getTime() === b.getTime(); }
    function startOf(input) { var id = input.getAttribute('data-after'); return id ? document.getElementById(id) : null; }
    function endOf(input) { return input.id ? document.querySelector('input[type="date"][data-after="' + input.id + '"]') : null; }
    function bounds(input) {
        var min = parse(input.min), max = parse(input.max);
        var s = startOf(input), sd = s && parse(s.value);
        if (sd && (!min || sd > min)) min = sd;
        var days = parseInt(input.getAttribute('data-max-days') || '', 10);
        if (sd && days > 0) { var cap = addDays(sd, days - 1); if (!max || cap < max) max = cap; }
        return { min: min, max: max };
    }
    function set(input, value) {
        input.value = value;
        input.classList.toggle('has-value', !!value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function close(returnFocus) {
        if (!pop) return;
        pop.remove(); pop = null;
        if (active) { active.setAttribute('aria-expanded', 'false'); if (returnFocus) active.focus(); }
        active = null; rangeStart = null;
        document.removeEventListener('mousedown', outside, true);
    }
    function outside(e) { if (pop && !pop.contains(e.target) && e.target !== active) close(false); }

    function open(input) {
        if (input.disabled || input.readOnly) return;
        close(false);
        active = input;
        var end = endOf(input);
        rangeStart = end ? input : startOf(input);
        var value = parse(input.value), b = bounds(input);
        focusDay = value || (b.min && b.min > new Date() ? b.min : new Date(new Date().setHours(0, 0, 0, 0)));
        if (b.max && focusDay > b.max) focusDay = b.max;
        view = new Date(focusDay.getFullYear(), focusDay.getMonth(), 1);
        pop = document.createElement('div');
        pop.className = 'cal-pop';
        pop.setAttribute('role', 'dialog');
        pop.setAttribute('aria-label', 'Choose ' + (input.getAttribute('data-label') || 'a date'));
        document.body.appendChild(pop);
        input.setAttribute('aria-expanded', 'true');
        // Make room below the field so the calendar never hides under the header.
        var need = input.getBoundingClientRect().bottom + 410 - window.innerHeight;
        if (need > 0) window.scrollBy(0, need);
        render(true);
        place();
        document.addEventListener('mousedown', outside, true);
    }

    function place() {
        if (!pop || !active) return;
        var r = active.getBoundingClientRect();
        var w = pop.offsetWidth, left = r.left + window.scrollX;
        left = Math.max(8 + window.scrollX, Math.min(left, window.scrollX + document.documentElement.clientWidth - w - 8));
        var top = r.bottom + window.scrollY + 6;
        if (r.bottom + pop.offsetHeight + 12 > window.innerHeight && r.top > pop.offsetHeight + 80) top = r.top + window.scrollY - pop.offsetHeight - 6;
        pop.style.left = left + 'px';
        pop.style.top = top + 'px';
    }

    function render(moveFocus) {
        var input = active, b = bounds(input);
        var startInput = rangeStart === input ? input : rangeStart;
        var endInput = startInput ? endOf(startInput) : null;
        var s = startInput && parse(startInput.value), e = endInput && parse(endInput.value);
        var sel = parse(input.value), today = new Date(new Date().setHours(0, 0, 0, 0));
        var prevEnd = new Date(view.getFullYear(), view.getMonth(), 0);
        var nextStart = new Date(view.getFullYear(), view.getMonth() + 1, 1);
        var html = '<div class="cal-head"><button type="button" class="cal-nav" data-nav="-1" aria-label="Previous month"' + (b.min && prevEnd < b.min ? ' disabled' : '') + '>‹</button>'
            + '<span class="cal-title" aria-live="polite">' + MONTHS[view.getMonth()] + ' ' + view.getFullYear() + '</span>'
            + '<button type="button" class="cal-nav" data-nav="1" aria-label="Next month"' + (b.max && nextStart > b.max ? ' disabled' : '') + '>›</button></div><div class="cal-grid" role="grid">';
        DOW.forEach(function (d) { html += '<span class="cal-dow" aria-hidden="true">' + d + '</span>'; });
        var first = addDays(view, -view.getDay());
        for (var i = 0; i < 42; i++) {
            var d = addDays(first, i), cls = ['cal-day'];
            if (d.getMonth() !== view.getMonth()) { if (i >= 35 && d > view) break; cls.push('is-other'); }
            if (sameDay(d, today)) cls.push('is-today');
            if (s && e && d >= s && d <= e) cls.push('in-range');
            if (sameDay(d, s) && endInput) cls.push('is-start');
            if (sameDay(d, e)) cls.push('is-end');
            if (sameDay(d, sel)) cls.push('is-selected');
            var off = (b.min && d < b.min) || (b.max && d > b.max);
            html += '<button type="button" class="' + cls.join(' ') + '" data-day="' + iso(d) + '" tabindex="' + (sameDay(d, focusDay) ? 0 : -1) + '"'
                + (off ? ' disabled' : '') + ' aria-label="' + d.toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }) + '"'
                + (sameDay(d, sel) ? ' aria-selected="true"' : '') + '><span>' + d.getDate() + '</span></button>';
        }
        var hint = endOf(input) ? 'Pick the first day' : (startOf(input) ? 'Pick the last day' : 'Pick a day');
        html += '</div><div class="cal-foot"><span>' + hint + '</span><span>' + (input.value ? '<button type="button" data-clear>Clear</button> ' : '') + '<button type="button" data-today>Today</button></span></div>';
        pop.innerHTML = html;
        if (moveFocus) { var f = pop.querySelector('[tabindex="0"]:not(:disabled)'); if (f) f.focus(); }
    }

    function choose(value) {
        var input = active, end = endOf(input);
        set(input, value);
        if (end) {
            var ed = parse(end.value), sd = parse(value);
            if (ed && sd && ed < sd) set(end, '');
            // Range: continue straight to the last day.
            active.setAttribute('aria-expanded', 'false');
            active = end; rangeStart = input;
            end.setAttribute('aria-expanded', 'true');
            focusDay = parse(end.value) || sd;
            view = new Date(focusDay.getFullYear(), focusDay.getMonth(), 1);
            render(true); place();
            return;
        }
        close(true);
    }

    function onPopClick(e) {
        var t = e.target.closest('button');
        if (!t || t.disabled || !pop.contains(t)) return;
        if (t.hasAttribute('data-nav')) { view = new Date(view.getFullYear(), view.getMonth() + +t.getAttribute('data-nav'), 1); focusDay = view; render(false); return; }
        if (t.hasAttribute('data-clear')) { set(active, ''); close(true); return; }
        if (t.hasAttribute('data-today')) { var td = new Date(new Date().setHours(0, 0, 0, 0)); view = new Date(td.getFullYear(), td.getMonth(), 1); focusDay = td; render(true); return; }
        if (t.hasAttribute('data-day')) choose(t.getAttribute('data-day'));
    }
    function onPopKey(e) {
        var step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[e.key];
        if (e.key === 'Escape') { e.preventDefault(); close(true); return; }
        if (e.key === 'Tab') { return; }
        if (step || e.key === 'PageUp' || e.key === 'PageDown') {
            e.preventDefault();
            focusDay = step ? addDays(focusDay, step) : new Date(focusDay.getFullYear(), focusDay.getMonth() + (e.key === 'PageUp' ? -1 : 1), focusDay.getDate());
            var b = bounds(active);
            if (b.min && focusDay < b.min) focusDay = b.min;
            if (b.max && focusDay > b.max) focusDay = b.max;
            view = new Date(focusDay.getFullYear(), focusDay.getMonth(), 1);
            render(true);
        }
    }

    function summary(wrap) {
        var out = wrap.querySelector('.date-range-summary');
        var inputs = wrap.querySelectorAll('input[type="date"]');
        if (!out || inputs.length < 2) return;
        var s = parse(inputs[0].value), e = parse(inputs[1].value);
        if (s && e && e >= s) {
            var n = Math.round((e - s) / 86400000) + 1;
            out.innerHTML = '<strong>' + n + (n === 1 ? ' day' : ' days') + '</strong> · ' + s.toLocaleDateString(undefined, SHORT) + ' → ' + e.toLocaleDateString(undefined, SHORT) + (s.getFullYear() !== new Date().getFullYear() || e.getFullYear() !== s.getFullYear() ? ', ' + e.getFullYear() : '');
        } else if (s) {
            out.textContent = 'Starts ' + s.toLocaleDateString(undefined, SHORT) + '. Now pick the last day.';
        } else {
            out.textContent = '';
        }
    }

    function init() {
        var fine = !window.matchMedia || window.matchMedia('(pointer: fine)').matches;
        document.querySelectorAll('input[type="date"]').forEach(function (input) {
            input.classList.toggle('has-value', !!input.value);
            input.addEventListener('input', function () { input.classList.toggle('has-value', !!input.value); });
            if (!fine) return;   // phones and tablets keep their own picker
            input.classList.add('has-calendar');
            input.setAttribute('aria-haspopup', 'dialog');
            input.setAttribute('aria-expanded', 'false');
            input.addEventListener('click', function (e) { if (active !== input) { e.preventDefault(); open(input); } });
            input.addEventListener('keydown', function (e) {
                if ((e.altKey && e.key === 'ArrowDown') || e.key === 'F4') { e.preventDefault(); open(input); }
                else if (e.key === 'Escape') close(false);
            });
        });
        document.querySelectorAll('[data-range-summary]').forEach(function (wrap) {
            wrap.addEventListener('input', function () { summary(wrap); });
            summary(wrap);
        });
        document.addEventListener('click', function (e) { if (pop && pop.contains(e.target)) onPopClick(e); });
        document.addEventListener('keydown', function (e) { if (pop && pop.contains(document.activeElement)) onPopKey(e); });
        window.addEventListener('resize', place);
        window.addEventListener('scroll', place, { passive: true });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
