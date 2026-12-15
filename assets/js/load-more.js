/*
 * "Load more" for long lists (B7): a list with data-load-more="3" shows its
 * first 3 items and a button that reveals the next batch (data-load-step,
 * default 5). Without JavaScript every item stays visible.
 */
(function () {
    'use strict';
    document.querySelectorAll('[data-load-more]').forEach(function (list) {
        var first = parseInt(list.getAttribute('data-load-more'), 10) || 3;
        var step = parseInt(list.getAttribute('data-load-step'), 10) || 5;
        var items = Array.prototype.slice.call(list.children);
        if (items.length <= first) return;
        var shown = first;
        items.forEach(function (li, i) { li.hidden = i >= first; });
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn-secondary btn-sm load-more';
        button.setAttribute('aria-controls', list.id || '');
        var status = document.createElement('p');
        status.className = 'sr-only';
        status.setAttribute('aria-live', 'polite');
        function label() {
            var left = items.length - shown;
            button.textContent = 'Load more (' + left + ' more ' + (list.getAttribute('data-load-noun') || 'items') + ')';
        }
        button.addEventListener('click', function () {
            var next = Math.min(items.length, shown + step);
            for (var i = shown; i < next; i++) { items[i].hidden = false; items[i].classList.add('is-revealed'); }
            var focusTarget = items[shown];
            shown = next;
            status.textContent = 'Showing ' + shown + ' of ' + items.length + '.';
            if (shown >= items.length) { button.remove(); } else { label(); }
            if (focusTarget) { focusTarget.setAttribute('tabindex', '-1'); focusTarget.focus({ preventScroll: true }); }
        });
        label();
        list.insertAdjacentElement('afterend', button);
        button.insertAdjacentElement('afterend', status);
    });
})();
