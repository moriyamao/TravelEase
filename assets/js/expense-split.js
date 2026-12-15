/*
 * Shared expense split preview (B20): shows each person's share as the
 * amount, mode and ticked travelers change, and for custom splits how much
 * is still unassigned. Display only; the server computes the real shares.
 */
(function () {
    'use strict';
    var box = document.querySelector('[data-split-preview]');
    if (!box) return;
    var form = box.closest('form');
    var amount = form.querySelector('[name="amount"]');
    var payer = form.querySelector('[name="payer_id"]');
    var currency = box.getAttribute('data-currency') || '';
    var summary = box.querySelector('.split-summary');
    var fmt;
    try { fmt = new Intl.NumberFormat(undefined, { style: 'currency', currency: currency }); } catch (e) { fmt = null; }
    var money = function (minor) { var v = minor / 100; return fmt ? fmt.format(v) : currency + ' ' + v.toFixed(2); };
    var toMinor = function (text) { var m = /^\s*(\d{1,8})(?:\.(\d{1,2}))?\s*$/.exec(text || ''); return m ? +m[1] * 100 + +((m[2] || '0') + '0').slice(0, 2) : null; };

    function update() {
        var mode = (form.querySelector('[name="split_mode"]:checked') || {}).value || 'equal';
        box.classList.toggle('is-custom', mode === 'custom');
        var total = toMinor(amount && amount.value);
        var rows = Array.prototype.slice.call(box.querySelectorAll('.split-list li'));
        var ticked = rows.filter(function (li) { return li.querySelector('input[type="checkbox"]').checked; });
        var payerName = payer && payer.selectedOptions[0] ? payer.selectedOptions[0].textContent.trim() : 'the payer';
        rows.forEach(function (li) {
            var on = li.querySelector('input[type="checkbox"]').checked;
            li.classList.toggle('is-off', !on);
            var share = li.querySelector('.split-share');
            share.disabled = mode !== 'custom' || !on;
            li.querySelector('.split-each').textContent = '';
        });
        if (!ticked.length) { summary.textContent = 'Tick at least one traveler to share this cost.'; summary.className = 'split-summary is-warning'; return; }
        if (total === null || total === 0) { summary.textContent = 'Enter the amount to see each person’s share.'; summary.className = 'split-summary'; return; }
        if (mode === 'equal') {
            var base = Math.floor(total / ticked.length), extra = total - base * ticked.length;
            ticked.forEach(function (li, i) { li.querySelector('.split-each').textContent = money(base + (i < extra ? 1 : 0)); });
            summary.textContent = money(total) + ' split ' + ticked.length + ' way' + (ticked.length === 1 ? '' : 's') + '. Everyone except ' + payerName + ' will owe ' + payerName + ' their share.';
            summary.className = 'split-summary is-ok';
        } else {
            var sum = 0, bad = false;
            ticked.forEach(function (li) { var v = toMinor(li.querySelector('.split-share').value); if (v === null) bad = true; else sum += v; });
            var left = total - sum;
            if (bad) { summary.textContent = 'Type a share for every ticked traveler.'; summary.className = 'split-summary is-warning'; }
            else if (left === 0) { summary.textContent = 'The shares add up to ' + money(total) + '.'; summary.className = 'split-summary is-ok'; }
            else { summary.textContent = (left > 0 ? money(left) + ' still to assign' : money(-left) + ' too much') + ' (shares must add up to ' + money(total) + ').'; summary.className = 'split-summary is-warning'; }
        }
    }
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    update();
})();
