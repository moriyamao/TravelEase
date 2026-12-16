/*
 * Live destination map (B3): as the traveler types a destination, the map
 * moves to that place. Place names are looked up with Open-Meteo's free
 * geocoding service straight from the browser (only the typed place name is
 * sent, no key, no account data). Map tiles come from OpenStreetMap through
 * Leaflet. If either is unavailable, the illustration stays in place.
 *
 * Markup: <div data-destination-map data-for="destination-input-id"
 *               data-destination="initial text (optional)"> ... </div>
 */
(function () {
    'use strict';
    var box = document.querySelector('[data-destination-map]');
    if (!box || !window.fetch) return;
    var input = box.getAttribute('data-for') ? document.getElementById(box.getAttribute('data-for')) : null;
    var canvas = box.querySelector('.destination-map-canvas');
    var caption = box.querySelector('.destination-map-caption');
    var map = null, marker = null, timer = null, lastQuery = '', seq = 0;

    function zoomFor(place) {
        var code = place.feature_code || '';
        if (code === 'PCLI' || code === 'PCLD' || code === 'PCLS') return 5;
        if (code === 'ADM1') return 7;
        if (code === 'ADM2' || code === 'ISL' || code === 'ISLS') return 9;
        if (code === 'PPLC' || code === 'PPLA') return 11;
        return 12;
    }
    function pick(results, text) {
        if (!results || !results.length) return null;
        var rest = text.split(',').slice(1).join(',').trim().toLowerCase();
        if (rest) {
            for (var i = 0; i < results.length; i++) {
                var r = results[i];
                var hit = [r.country, r.admin1, r.admin2, r.country_code].filter(Boolean).some(function (v) {
                    v = String(v).toLowerCase();
                    return rest.indexOf(v) !== -1 || v.indexOf(rest) !== -1;
                });
                if (hit) return r;
            }
        }
        return results[0];
    }
    function ensureMap() {
        if (!window.L || !canvas) return null;
        box.classList.add('has-map');
        if (!canvas.clientWidth || !canvas.clientHeight) {
            if (!map) box.classList.remove('has-map');
            return null;
        }
        if (map) return map;
        map = L.map(canvas, { zoomControl: true, attributionControl: true, scrollWheelZoom: false }).setView([12.8797, 121.774], 4);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 18,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
        }).addTo(map);
        return map;
    }
    function say(text, state) {
        if (!caption) return;
        caption.textContent = text;
        box.setAttribute('data-state', state || '');
    }
    function lookup(text) {
        text = (text || '').trim();
        var query = text.split(',')[0].trim();
        if (query.length < 2) { say('Type a destination to see it on the map.', ''); return; }
        if (text === lastQuery) return;
        lastQuery = text;
        var mine = ++seq;
        say('Finding ' + query + '…', 'busy');
        fetch('https://geocoding-api.open-meteo.com/v1/search?count=5&language=en&format=json&name=' + encodeURIComponent(query),
              { credentials: 'omit', referrerPolicy: 'no-referrer' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
            .then(function (data) {
                if (mine !== seq) return;
                var place = pick(data.results, text);
                if (!place) { say('We couldn’t find “' + query + '” on the map. You can still use it.', 'missing'); return; }
                var m = ensureMap();
                var label = [place.name, place.admin1, place.country].filter(Boolean).filter(function (v, i, a) { return a.indexOf(v) === i; }).join(', ');
                say(label, 'found');
                if (!m) return;
                var at = [place.latitude, place.longitude];
                if (!marker) marker = L.marker(at, { title: label, alt: label }).addTo(m); else marker.setLatLng(at);
                marker.bindTooltip(label);
                var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                if (reduce) m.setView(at, zoomFor(place)); else m.flyTo(at, zoomFor(place), { duration: 1.2 });
            })
            .catch(function () { if (mine === seq) { lastQuery = ''; say('The map is unavailable right now.', 'missing'); } });
    }

    function start() {
        ensureMap();
        var initial = input ? input.value : (box.getAttribute('data-destination') || '');
        if (initial) lookup(initial); else say('Type a destination to see it on the map.', '');
        if (input) {
            input.addEventListener('input', function () {
                clearTimeout(timer);
                timer = setTimeout(function () { lookup(input.value); }, 650);
            });
            input.addEventListener('change', function () { clearTimeout(timer); lookup(input.value); });
        }
    }
    if (document.readyState === 'complete') start(); else window.addEventListener('load', start);
})();
