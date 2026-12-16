// Switches a form's wording between Trip and Event when the
// "What are you planning?" choice changes (includes/plan_kind.php).
(function () {
    function apply(kind) {
        document.querySelectorAll('[data-trip][data-event]').forEach(function (el) {
            el.textContent = el.getAttribute('data-' + kind);
        });
        document.querySelectorAll('[data-trip-placeholder]').forEach(function (el) {
            el.placeholder = el.getAttribute('data-' + kind + '-placeholder');
        });
        document.querySelectorAll('[data-trip-label]').forEach(function (el) {
            el.setAttribute('data-label', el.getAttribute('data-' + kind + '-label'));
        });
    }
    document.addEventListener('change', function (event) {
        var target = event.target;
        if (target && target.name === 'kind' && target.checked && (target.value === 'trip' || target.value === 'event')) {
            apply(target.value);
        }
    });
})();
