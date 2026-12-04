/*
 * Trip page extras that call free, keyless public services from the browser:
 *   - Weather: Open-Meteo geocoding + 16-day forecast, shown only when trip
 *     days fall inside the forecast window. Sends only the destination text.
 *   - Currency: Frankfurter (European Central Bank reference rates) converts
 *     the budget totals for display, with ExchangeRate-API's open endpoint
 *     for currencies the ECB does not publish. Sends only currency codes.
 * Failures leave the sections hidden; nothing on the page depends on them.
 */
(function () {
    'use strict';

    function store(kind, key, value) {
        try {
            var s = kind === 'local' ? window.localStorage : window.sessionStorage;
            if (value === undefined) return s.getItem(key);
            s.setItem(key, value);
        } catch (e) { return null; }
        return null;
    }

    function getJson(url) {
        return fetch(url, { credentials: 'omit', referrerPolicy: 'no-referrer' }).then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        });
    }

    function isoDate(d) { return d.toISOString().slice(0, 10); }

    // ---- Weather ----
    var WEATHER = {
        0: ['Clear', '☀️'], 1: ['Mostly clear', '🌤️'], 2: ['Partly cloudy', '⛅'], 3: ['Cloudy', '☁️'],
        45: ['Fog', '🌫️'], 48: ['Fog', '🌫️'], 51: ['Light drizzle', '🌦️'], 53: ['Drizzle', '🌦️'], 55: ['Heavy drizzle', '🌧️'],
        56: ['Freezing drizzle', '🌧️'], 57: ['Freezing drizzle', '🌧️'], 61: ['Light rain', '🌦️'], 63: ['Rain', '🌧️'],
        65: ['Heavy rain', '🌧️'], 66: ['Freezing rain', '🌧️'], 67: ['Freezing rain', '🌧️'], 71: ['Light snow', '🌨️'],
        73: ['Snow', '🌨️'], 75: ['Heavy snow', '❄️'], 77: ['Snow grains', '🌨️'], 80: ['Showers', '🌦️'], 81: ['Showers', '🌧️'],
        82: ['Heavy showers', '⛈️'], 85: ['Snow showers', '🌨️'], 86: ['Snow showers', '❄️'], 95: ['Thunderstorm', '⛈️'],
        96: ['Thunderstorm, hail', '⛈️'], 99: ['Thunderstorm, hail', '⛈️']
    };

    function pickPlace(results, destination) {
        if (!results || !results.length) return null;
        var rest = destination.split(',').slice(1).join(',').trim().toLowerCase();
        if (rest) {
            var match = results.find(function (r) {
                return [r.country, r.admin1, r.country_code].filter(Boolean).some(function (v) {
                    return rest.indexOf(String(v).toLowerCase()) !== -1 || String(v).toLowerCase().indexOf(rest) !== -1;
                });
            });
            if (match) return match;
        }
        return results[0];
    }

    function initWeather() {
        var section = document.getElementById('trip-weather');
        if (!section || !window.fetch) return;
        var destination = section.dataset.destination || '';
        var start = section.dataset.start, end = section.dataset.end;
        var today = new Date();
        var last = new Date(today.getTime() + 15 * 86400000);
        if (end < isoDate(today) || start > isoDate(last) || destination.trim().length < 2) return;

        var query = destination.split(',')[0].trim();
        var cacheKey = 'te-weather:' + destination + ':' + isoDate(today);
        var cached = store('session', cacheKey);
        var work = cached ? Promise.resolve(JSON.parse(cached)) :
            getJson('https://geocoding-api.open-meteo.com/v1/search?count=5&language=en&format=json&name=' + encodeURIComponent(query))
                .then(function (geo) {
                    var place = pickPlace(geo.results, destination);
                    if (!place) throw new Error('place not found');
                    return getJson('https://api.open-meteo.com/v1/forecast?latitude=' + place.latitude + '&longitude=' + place.longitude +
                        '&daily=weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max&timezone=auto&forecast_days=16')
                        .then(function (f) {
                            var data = { place: [place.name, place.admin1, place.country].filter(Boolean).join(', '), daily: f.daily };
                            store('session', cacheKey, JSON.stringify(data));
                            return data;
                        });
                });

        work.then(function (data) {
            var d = data.daily, list = section.querySelector('.trip-weather-days');
            list.textContent = '';
            (d.time || []).forEach(function (day, i) {
                if (day < start || day > end) return;
                var w = WEATHER[d.weather_code[i]] || ['—', '🌡️'];
                var li = document.createElement('li');
                var date = new Date(day + 'T00:00:00');
                li.innerHTML = '<span class="wx-day"></span><span class="wx-icon" aria-hidden="true"></span>' +
                    '<span class="wx-label"></span><span class="wx-temp"></span><span class="wx-rain"></span>';
                li.querySelector('.wx-day').textContent = date.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
                li.querySelector('.wx-icon').textContent = w[1];
                li.querySelector('.wx-label').textContent = w[0];
                li.querySelector('.wx-temp').textContent = Math.round(d.temperature_2m_max[i]) + '° / ' + Math.round(d.temperature_2m_min[i]) + '°C';
                var rain = d.precipitation_probability_max ? d.precipitation_probability_max[i] : null;
                li.querySelector('.wx-rain').textContent = rain === null || rain === undefined ? '' : rain + '% rain';
                list.appendChild(li);
            });
            if (!list.children.length) return;
            section.querySelector('.trip-weather-place').textContent = 'For ' + data.place;
            section.hidden = false;
        }).catch(function () { /* leave hidden */ });
    }

    // ---- Currency ----
    var CURRENCIES = ['PHP', 'USD', 'EUR', 'GBP', 'JPY', 'KRW', 'CNY', 'HKD', 'SGD', 'THB', 'VND', 'IDR', 'MYR', 'TWD', 'AUD', 'CAD', 'AED', 'INR'];

    function initCurrency() {
        var box = document.querySelector('.currency-convert');
        if (!box || !window.fetch) return;
        var base = box.dataset.currency;
        var amounts = JSON.parse(box.dataset.amounts || '{}');
        var select = box.querySelector('select');
        var results = box.querySelector('.currency-convert-results');
        var note = box.querySelector('.currency-convert-note');
        var rates = null;

        // European Central Bank rates (Frankfurter) first; ExchangeRate-API's
        // open endpoint fills only the currencies the ECB does not publish
        // (VND, TWD, AED), or all of them when the trip's own currency is one.
        var sources = [];
        var ecb = getJson('https://api.frankfurter.dev/v1/latest?base=' + encodeURIComponent(base))
            .then(function (data) { return data; }, function () { return null; });
        ecb.then(function (data) {
            rates = data && data.rates ? data.rates : {};
            if (data) sources.push('European Central Bank reference rates for ' + data.date);
            var missing = CURRENCIES.filter(function (c) { return c !== base && !rates[c]; });
            if (!missing.length) return;
            return getJson('https://open.er-api.com/v6/latest/' + encodeURIComponent(base)).then(function (er) {
                if (er.result !== 'success' || !er.rates) return;
                var used = false;
                missing.forEach(function (c) { if (er.rates[c]) { rates[c] = er.rates[c]; used = true; } });
                if (used) sources.push((data ? 'VND, TWD and AED: ' : '') + 'ExchangeRate-API');
            }, function () { /* keep what the ECB gave */ });
        }).then(function () {
            CURRENCIES.forEach(function (code) {
                if (code === base || !rates || !rates[code]) return;
                var opt = document.createElement('option');
                opt.value = code; opt.textContent = code;
                select.appendChild(opt);
            });
            if (select.options.length < 2) return;
            note.textContent = 'Rates: ' + sources.join('; ') + '. For planning only; your bank\'s rate will differ. ';
            if (sources.join(' ').indexOf('ExchangeRate-API') !== -1) {
                var a = document.createElement('a');
                a.href = 'https://www.exchangerate-api.com'; a.rel = 'noopener noreferrer'; a.target = '_blank';
                a.textContent = 'Rates By Exchange Rate API';
                note.appendChild(a);
            }
            box.hidden = false;
            var saved = store('local', 'te-convert-to');
            if (saved && rates[saved]) { select.value = saved; render(); }
        }).catch(function () { /* stay hidden */ });

        function render() {
            var code = select.value;
            results.textContent = '';
            results.hidden = note.hidden = !code;
            if (!code) return;
            store('local', 'te-convert-to', code);
            var fmt = new Intl.NumberFormat(undefined, { style: 'currency', currency: code, maximumFractionDigits: 2 });
            [['planned', 'Planned'], ['actual', 'Actual spend'], ['budget', 'Total budget']].forEach(function (pair) {
                if (amounts[pair[0]] === null || amounts[pair[0]] === undefined) return;
                var row = document.createElement('div');
                var dt = document.createElement('dt'), dd = document.createElement('dd');
                dt.textContent = pair[1];
                dd.textContent = '≈ ' + fmt.format(amounts[pair[0]] * rates[code]);
                row.appendChild(dt); row.appendChild(dd);
                results.appendChild(row);
            });
        }
        select.addEventListener('change', render);
    }

    function init() { initWeather(); initCurrency(); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
