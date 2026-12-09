/*
 * Live form validation (usability only; the server re-checks everything).
 *
 * Opt in with <form data-live-validate>. Each input, select and textarea is
 * checked from its own attributes:
 *   required, minlength, maxlength, type="email"
 *   data-rule="name" | "password" | "money"  (money: data-min-amount="100" sets a minimum)
 *   data-match="other-field-id"    must equal that field (confirm password)
 *   data-differs="other-field-id"  must not equal that field (password vs email)
 *   data-differs-value="text"      must not equal this saved value (the account email)
 *   data-min-local="3"             email: at least this many characters before the @
 *   data-name-source="field-id"    password must not contain words of that name field
 *   data-name-value="Ana Reyes"    same, for a saved name; data-email-source / data-email-value
 *                                  do the same for the part of the email before the @
 *   data-strength                  password: show a strength meter under the field
 *   data-no-paste                  pasting and dropping text are blocked (confirm password)
 *   Every password field gets a Show/Hide button.
 *   Required fields get a red asterisk after their label; error text has no marker.
 *   data-after="other-field-id"    date on or after that field's date
 *   data-start-time="field-id"     end time: needs that start time and must be later
 *   data-rule="latitude" | "longitude"  -90..90 / -180..180
 *   data-pair="other-field-id"     both filled or both empty (coordinates)
 *   type="file" + data-max-bytes   size and accept="" types of the chosen file
 *   form data-no-lock              the page's own script submits it (no "Sending…" lock)
 *   data-original="saved value"    the saved value is always accepted (rules apply to changes)
 *   data-type-message="…"          message for a file of the wrong type
 *   data-label="Trip name"         name used in messages (defaults to the <label>)
 *   pattern="..."                  checked against the whole value; message from
 *                                  data-pattern-message
 *   data-hint="2–100 characters"   grey help text shown until there is an error
 *
 * Form options:
 *   data-sequential      fields after the first invalid one are disabled, so
 *                        people fill the form in order
 *   [data-show-when-valid] inside the form: hidden until every field is valid
 *
 * Submit buttons stay disabled until every field is valid. Errors appear under
 * the field as soon as someone types in it or leaves it, never on an untouched
 * empty field.
 */
(function () {
    'use strict';

    var EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
    var NAME = /^[\p{L}\p{M}][\p{L}\p{M} .'\-]*$/u;
    var MONEY = /^\d{1,8}(\.\d{1,2})?$/;
    // Keep in step with EMAIL_DOMAIN_TYPOS in includes/validation.php.
    var EMAIL_TYPOS = {
        'gmail.co': 'gmail.com', 'gmail.cm': 'gmail.com', 'gmail.om': 'gmail.com', 'gmail.comm': 'gmail.com',
        'gmial.com': 'gmail.com', 'gmai.com': 'gmail.com', 'gamil.com': 'gmail.com', 'gmal.com': 'gmail.com',
        'gmaill.com': 'gmail.com', 'gnail.com': 'gmail.com', 'gmali.com': 'gmail.com', 'gimail.com': 'gmail.com',
        'yaho.com': 'yahoo.com', 'yahooo.com': 'yahoo.com', 'yahoo.cm': 'yahoo.com',
        'hotmial.com': 'hotmail.com', 'hotmal.com': 'hotmail.com', 'hotmail.co': 'hotmail.com', 'hotmai.com': 'hotmail.com',
        'outlok.com': 'outlook.com', 'outllok.com': 'outlook.com', 'outlook.co': 'outlook.com',
        'iclod.com': 'icloud.com', 'icoud.com': 'icloud.com', 'icloud.co': 'icloud.com'
    };

    /** "name@gmail.con" -> "name@gmail.com"; null when the address looks fine. */
    function emailSuggestion(value) {
        var at = value.lastIndexOf('@');
        if (at < 1) return null;
        var local = value.slice(0, at), domain = value.slice(at + 1).toLowerCase();
        if (EMAIL_TYPOS[domain]) return local + '@' + EMAIL_TYPOS[domain];
        var m = domain.match(/^(.+)\.(con|cmo|ocm|comm|vom|xom)$/);
        if (m) { var fixed = m[1] + '.com'; return local + '@' + (EMAIL_TYPOS[fixed] || fixed); }
        return null;
    }

    function byteLength(value) {
        return new TextEncoder().encode(value).length;
    }

    function charLength(value) {
        return Array.from(value).length;
    }

    function labelFor(field) {
        if (field.dataset.label) return field.dataset.label;
        var label = field.id ? document.querySelector('label[for="' + field.id + '"]') : null;
        if (!label) return 'This field';
        var clone = label.cloneNode(true);
        clone.querySelectorAll('span').forEach(function (s) { s.remove(); });
        return clone.textContent.trim() || 'This field';
    }

    // A password field shown as text by its Show button is still a password field.
    function fieldType(field) {
        return field.dataset.passwordField ? 'password' : (field.type || '').toLowerCase();
    }

    // Words (3+ letters) from the user's name and the part of the email before the @.
    function personalWords(field) {
        var words = [];
        var nameField = field.dataset.nameSource ? document.getElementById(field.dataset.nameSource) : null;
        var name = nameField ? nameField.value : (field.dataset.nameValue || '');
        name.toLowerCase().split(/[^a-z\u00c0-\u024f]+/).forEach(function (w) { if (w.length >= 3) words.push(w); });
        var emailField = field.dataset.emailSource ? document.getElementById(field.dataset.emailSource) : null;
        var email = emailField ? emailField.value : (field.dataset.emailValue || '');
        var local = email.split('@')[0].toLowerCase().replace(/[^a-z0-9]/g, '');
        if (local.length >= 3) words.push(local);
        return words;
    }

    function containsPersonal(field, raw) {
        var lower = raw.toLowerCase();
        return personalWords(field).filter(function (w) { return lower.indexOf(w) !== -1; })[0] || '';
    }

    /** 0..4: length, character variety, no repeats, no personal words. */
    function strengthScore(field, raw) {
        if (!raw) return 0;
        var score = 0;
        if (raw.length >= 8) score++;
        if (raw.length >= 12) score++;
        var kinds = [/[a-z]/, /[A-Z]/, /\d/, /[^A-Za-z0-9]/].filter(function (r) { return r.test(raw); }).length;
        if (kinds >= 3) score++;
        if (kinds === 4 && raw.length >= 10) score++;
        if (/(.)\1\1/.test(raw) || /^(?:password|qwerty|123456|abc123|travelease)/i.test(raw)) score = Math.min(score, 1);
        if (containsPersonal(field, raw)) score = 0;
        return Math.max(0, Math.min(4, score));
    }

    function isCheckable(field) {
        if (!field.name && !field.id) return false;
        if (field.hidden) return false;
        var type = fieldType(field);
        return ['hidden', 'submit', 'button', 'reset', 'image'].indexOf(type) === -1;
    }

    /** Returns an error message, or '' when the field is valid. */
    function check(field) {
        var type = fieldType(field);
        if (type === 'radio' || type === 'checkbox') {
            if (!field.required || type === 'checkbox') return '';
            var group = field.form.querySelectorAll('input[type="radio"][name="' + field.name + '"]');
            return Array.prototype.some.call(group, function (r) { return r.checked; }) ? '' : 'Choose an option.';
        }

        if (type === 'file') {
            var file = field.files && field.files[0];
            if (!file) return field.required ? 'Choose a file.' : '';
            var maxBytes = parseInt(field.dataset.maxBytes || '0', 10);
            if (maxBytes && file.size > maxBytes) return 'That file is too large. The limit is ' + Math.round(maxBytes / 1048576 * 10) / 10 + ' MB.';
            var accept = (field.getAttribute('accept') || '').split(',').map(function (a) { return a.trim(); }).filter(Boolean);
            if (accept.length && accept.indexOf(file.type) === -1) return field.dataset.typeMessage || 'Choose a PDF, JPEG or PNG file.';
            return '';
        }

        var raw = field.value || '';
        var value = field.tagName === 'TEXTAREA' || type === 'password' ? raw : raw.trim();
        var label = labelFor(field);
        var rule = field.dataset.rule || '';

        // A value already saved (e.g. a name from Google) is not re-judged by newer rules.
        if (field.dataset.original !== undefined && value !== '' && value === field.dataset.original.trim()) return '';

        if (value === '' && field.dataset.pair) {
            var partner = document.getElementById(field.dataset.pair);
            if (partner && partner.value.trim() !== '') return 'Enter both latitude and longitude, or leave both empty.';
        }
        if (value === '') {
            if (type === 'date' && field.validity && field.validity.badInput) return label + ' must be a valid date.';
            return field.required ? label + ' is required.' : '';
        }

        var min = parseInt(field.getAttribute('minlength') || field.dataset.minlength || '0', 10);
        var max = parseInt(field.getAttribute('maxlength') || field.dataset.maxlength || '0', 10);
        var length = charLength(value);
        if (min && length < min) return label + ' must be at least ' + min + ' characters.';
        if (max && length > max) return label + ' must be ' + max + ' characters or fewer.';

        if (type === 'email' && !EMAIL.test(value)) return 'Enter a valid email address, like name@example.com.';
        if (type === 'email' && field.dataset.minLocal) {
            var minLocal = parseInt(field.dataset.minLocal, 10);
            if (value.split('@')[0].length < minLocal) return 'Use at least ' + minLocal + ' characters before the @ in your email address.';
        }
        if (type === 'email' && field.hasAttribute('data-email-typo')) {
            var suggestion = emailSuggestion(value);
            if (suggestion) return 'Did you mean ' + suggestion + '?';
        }

        if (rule === 'name') {
            if (!NAME.test(value)) return label + ' can only use letters, spaces, periods, apostrophes and hyphens.';
        } else if (rule === 'password') {
            if (byteLength(raw) > 72) return 'Password is too long. Use 72 characters or fewer.';
            if (!/[A-Za-z]/.test(raw) || !/\d/.test(raw)) return 'Password needs at least one letter and one number.';
            var personal = containsPersonal(field, raw);
            if (personal) return 'Password must not contain your name or email name ("' + personal + '").';
        } else if (rule === 'latitude' || rule === 'longitude') {
            var limit = rule === 'latitude' ? 90 : 180;
            var num = /^-?\d{1,3}(\.\d+)?$/.test(value) ? parseFloat(value) : NaN;
            if (isNaN(num) || num < -limit || num > limit) return label + ' must be a number from -' + limit + ' to ' + limit + '.';
        } else if (rule === 'money') {
            if (!MONEY.test(value.replace(/,/g, ''))) return label + ' must be a number with up to 2 decimal places, like 25000 or 1500.50.';
            var minAmount = parseFloat(field.dataset.minAmount || '');
            if (!isNaN(minAmount) && parseFloat(value.replace(/,/g, '')) < minAmount) return label + ' must be at least ' + minAmount + '.';
        }

        var pattern = field.getAttribute('pattern');
        if (pattern) {
            var re;
            try { re = new RegExp('^(?:' + pattern + ')$', 'u'); } catch (e) { re = null; }
            if (re && !re.test(value)) {
                return field.dataset.patternMessage || (label + ' is not in the right format.');
            }
        }

        if (field.dataset.match) {
            var other = document.getElementById(field.dataset.match);
            if (other && other.value !== raw) return 'Passwords do not match.';
        }

        if (field.dataset.differs || field.dataset.differsValue) {
            var otherField = field.dataset.differs ? document.getElementById(field.dataset.differs) : null;
            var avoid = otherField ? otherField.value : field.dataset.differsValue;
            if (avoid && raw.trim().toLowerCase() === avoid.trim().toLowerCase()) {
                return label + ' must not be the same as your email address.';
            }
        }

        if (field.dataset.startTime) {
            var startField = document.getElementById(field.dataset.startTime);
            if (startField && !startField.value) return 'Add a start time before adding an end time.';
            if (startField && value <= startField.value) return 'End time must be later than the start time on the same day.';
        }

        if (type === 'date' || type === 'datetime-local') {
            var minDate = field.getAttribute('min');
            var maxDate = field.getAttribute('max');
            var tooEarly = minDate && value < minDate, tooLate = maxDate && value > maxDate;
            if (tooEarly || tooLate) {
                if (type === 'datetime-local') return tooEarly ? 'Choose a time in the future.' : label + ' is too far ahead.';
                if (minDate && maxDate) return label + ' must be between ' + minDate + ' and ' + maxDate + '.';
                return tooEarly ? label + ' must be on or after ' + minDate + '.' : label + ' must be on or before ' + maxDate + '.';
            }
        }

        if (field.dataset.after) {
            var start = document.getElementById(field.dataset.after);
            if (start && start.value && value < start.value) {
                return label + ' cannot be before ' + labelFor(start).toLowerCase() + '.';
            }
            var maxDays = parseInt(field.dataset.maxDays || '0', 10);
            if (start && start.value && maxDays) {
                var days = Math.round((Date.parse(value + 'T00:00:00Z') - Date.parse(start.value + 'T00:00:00Z')) / 86400000) + 1;
                if (days > maxDays) return 'A trip can be at most ' + maxDays + ' days long.';
            }
        }
        return '';
    }

    function messageEl(field) {
        var id = (field.id || field.name) + '-feedback';
        var el = document.getElementById(id);
        if (el) return el;
        el = document.createElement('p');
        el.id = id;
        el.className = 'field-feedback';
        el.setAttribute('aria-live', 'polite');
        // Keep radio groups' message after the whole group.
        var anchor = field.type === 'radio' ? field.closest('fieldset') || field : (field.closest('.password-wrap') || field);
        var meter = anchor.nextElementSibling && anchor.nextElementSibling.classList.contains('strength-meter') ? anchor.nextElementSibling : null;
        (meter || anchor).insertAdjacentElement('afterend', el);
        var described = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
        if (described.indexOf(id) === -1) described.push(id);
        field.setAttribute('aria-describedby', described.join(' '));
        return el;
    }

    function render(field, error, touched) {
        var el = messageEl(field);
        var showError = touched && error !== '' && !field.disabled;
        field.classList.toggle('is-invalid', showError);
        field.classList.toggle('is-valid', touched && error === '' && field.value.trim() !== '');
        if (showError) {
            field.setAttribute('aria-invalid', 'true');
            var fix = field.type === 'email' && field.hasAttribute('data-email-typo') ? emailSuggestion(field.value.trim()) : null;
            // Same message as already shown: leave it, so a "Use …" button
            // being pressed or focused is not replaced mid-click.
            if (el.dataset.shown === error + '|' + fix) return;
            el.dataset.shown = error + '|' + fix;
            el.textContent = error;
            el.className = 'field-feedback field-error';
            if (fix) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'field-fix';
                btn.textContent = 'Use ' + fix;
                btn.addEventListener('click', function () {
                    field.value = fix;
                    field.dispatchEvent(new Event('input', { bubbles: true }));
                    field.focus();
                });
                el.appendChild(document.createTextNode(' '));
                el.appendChild(btn);
            }
        } else {
            field.removeAttribute('aria-invalid');
            delete el.dataset.shown;
            el.textContent = field.dataset.hint || '';
            el.className = 'field-feedback' + (field.dataset.hint ? ' field-hint-text' : '');
        }
    }

    function setup(form) {
        var touched = new WeakSet();
        var sequential = form.hasAttribute('data-sequential');
        var fields = Array.prototype.filter.call(form.elements, function (f) {
            return (f.tagName === 'INPUT' || f.tagName === 'SELECT' || f.tagName === 'TEXTAREA') && isCheckable(f);
        });
        // One message per radio group (on its first radio).
        var radioSeen = {};
        var checked = fields.filter(function (f) {
            if (f.type !== 'radio') return true;
            if (radioSeen[f.name]) return false;
            radioSeen[f.name] = true;
            return true;
        });
        var buttons = Array.prototype.filter.call(form.querySelectorAll('button, input[type="submit"]'), function (b) {
            return (b.type || 'submit').toLowerCase() === 'submit' && !b.hasAttribute('data-skip-validation');
        });
        var showWhenValid = form.querySelectorAll('[data-show-when-valid]');

        // Reserve each field's message slot now (empty), so the first error does
        // not change the form's height.
        checked.forEach(function (f) {
            if (f.type !== 'checkbox' && f.type !== 'radio' && f.type !== 'hidden') messageEl(f);
        });

        // Values that are already there (sent back by the server) count as touched.
        checked.forEach(function (f) {
            if (f.type !== 'radio' && f.type !== 'checkbox' && f.value.trim() !== '' && f.tagName !== 'SELECT') touched.add(f);
        });

        function update() {
            var allValid = true;
            var blocked = false;
            checked.forEach(function (field) {
                var group = field.type === 'radio'
                    ? form.querySelectorAll('input[type="radio"][name="' + field.name + '"]') : [field];
                if (sequential) {
                    Array.prototype.forEach.call(group, function (g) {
                        g.disabled = blocked;
                        var wrapper = g.closest('.form-row > div') || null;
                        if (wrapper) wrapper.classList.toggle('is-locked', blocked);
                        g.classList.toggle('is-locked', blocked);
                    });
                }
                var error = check(field);
                render(field, error, touched.has(field));
                if (error !== '') {
                    allValid = false;
                    blocked = true;
                }
            });
            buttons.forEach(function (b) {
                if (form.dataset.sending === '1') return;   // stays locked while the request is sent
                b.disabled = !allValid;
                b.setAttribute('aria-disabled', allValid ? 'false' : 'true');
            });
            showWhenValid.forEach(function (el) { el.hidden = !allValid; });
            return allValid;
        }

        fields.forEach(function (field) {
            var mark = function () {
                var target = field.type === 'radio' ? checked.filter(function (c) { return c.name === field.name; })[0] : field;
                if (target) touched.add(target);
                update();
            };
            field.addEventListener('input', mark);
            field.addEventListener('change', mark);
            field.addEventListener('blur', function () {
                if (field.type !== 'radio' && (field.value !== '' || field.required)) touched.add(field);
                update();
            });
        });

        // Linked fields re-check each other (confirm password, return date).
        checked.forEach(function (field) {
            ['match', 'differs', 'after', 'startTime', 'pair', 'nameSource', 'emailSource'].forEach(function (key) {
                var other = field.dataset[key] ? document.getElementById(field.dataset[key]) : null;
                if (!other) return;
                other.addEventListener('input', function () {
                    // Typing one coordinate shows "enter both" on its empty partner straight away.
                    if (key === 'pair' && other.value.trim() !== '') touched.add(field);
                    update();
                });
            });
        });

        form.addEventListener('submit', function (event) {
            // A "go back" button (formnovalidate / data-skip-validation) never waits for valid input.
            var by = event.submitter;
            if (by && (by.hasAttribute('formnovalidate') || by.hasAttribute('data-skip-validation'))) {
                if (!form.hasAttribute('data-no-lock')) lockWhileSending(form, by, event);
                return;
            }
            checked.forEach(function (f) { touched.add(f); });
            if (!update()) {
                event.preventDefault();
                var first = form.querySelector('.is-invalid');
                if (first) first.focus();
                return;
            }
            if (!form.hasAttribute('data-no-lock')) lockWhileSending(form, event.submitter, event);
        });

        // Browsers may autofill after load without firing input events.
        update();
        window.setTimeout(update, 600);
    }

    /*
     * After a valid submit, disable the form's submit buttons and show
     * "Sending…" so a slow request (some send an email first) is not sent
     * two or three times. The pressed button's name/value is kept in a
     * hidden field, because a disabled button is not submitted.
     */
    function lockWhileSending(form, submitter, event) {
        if (event && event.defaultPrevented) return;   // e.g. "Are you sure?" was cancelled
        if (form.dataset.sending === '1') return;
        form.dataset.sending = '1';
        if (submitter && submitter.name) {
            var keep = document.createElement('input');
            keep.type = 'hidden'; keep.name = submitter.name; keep.value = submitter.value;
            keep.setAttribute('data-submitter-copy', '');
            form.appendChild(keep);
        }
        window.setTimeout(function () {
            form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]').forEach(function (b) {
                b.disabled = true;
                b.setAttribute('aria-disabled', 'true');
            });
            if (submitter && submitter.tagName === 'BUTTON') {
                submitter.dataset.label = submitter.innerHTML;
                submitter.textContent = 'Sending…';
            }
        }, 0);
    }

    /* Coming back with the browser's Back button restores a usable form. */
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        document.querySelectorAll('form[data-sending="1"]').forEach(function (form) {
            delete form.dataset.sending;
            form.querySelectorAll('[data-submitter-copy]').forEach(function (el) { el.remove(); });
            form.querySelectorAll('button[data-label]').forEach(function (b) { b.innerHTML = b.dataset.label; delete b.dataset.label; });
            form.querySelectorAll('button, input[type="submit"]').forEach(function (b) { b.disabled = false; b.removeAttribute('aria-disabled'); });
            form.dispatchEvent(new Event('input'));
        });
    });

    // Show/Hide button for every password field (item: password visibility).
    function addPasswordToggle(input) {
        if (input.dataset.passwordField) return;
        input.dataset.passwordField = '1';
        var wrap = document.createElement('div');
        wrap.className = 'password-wrap';
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'password-toggle';
        btn.setAttribute('data-skip-validation', '');
        btn.setAttribute('aria-pressed', 'false');
        btn.setAttribute('aria-label', 'Show password');
        btn.textContent = 'Show';
        btn.addEventListener('click', function () {
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.textContent = show ? 'Hide' : 'Show';
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            input.focus();
        });
        wrap.appendChild(btn);
    }

    var STRENGTH_LABELS = ['Too weak', 'Weak', 'Fair', 'Good', 'Strong'];
    function addStrengthMeter(input) {
        var meter = document.createElement('div');
        meter.className = 'strength-meter';
        meter.id = (input.id || input.name) + '-strength';
        meter.setAttribute('aria-live', 'polite');
        meter.innerHTML = '<span class="strength-bar"><span></span></span><span class="strength-label"></span>';
        var anchor = input.closest('.password-wrap') || input;
        anchor.parentNode.insertBefore(meter, anchor.nextSibling);
        function draw() {
            var raw = input.value || '';
            var score = strengthScore(input, raw);
            meter.dataset.score = raw ? String(score) : '';
            meter.querySelector('.strength-bar span').style.width = raw ? ((score + 1) * 20) + '%' : '0';
            meter.querySelector('.strength-label').textContent = raw ? 'Password strength: ' + STRENGTH_LABELS[score]
                + (containsPersonal(input, raw) ? ' (contains your name or email)' : '') : '';
        }
        input.addEventListener('input', draw);
        ['nameSource', 'emailSource'].forEach(function (k) {
            var other = input.dataset[k] ? document.getElementById(input.dataset[k]) : null;
            if (other) other.addEventListener('input', draw);
        });
        draw();
    }

    function blockPaste(input) {
        var note = function (event) {
            event.preventDefault();
            var hint = document.getElementById((input.id || input.name) + '-paste');
            if (!hint) {
                hint = document.createElement('p');
                hint.id = (input.id || input.name) + '-paste';
                hint.className = 'field-hint paste-hint';
                hint.setAttribute('role', 'status');
                var anchor = input.closest('.password-wrap') || input;
                anchor.parentNode.insertBefore(hint, anchor.nextSibling);
            }
            hint.textContent = 'Pasting is turned off here. Type your password again to confirm it.';
        };
        input.addEventListener('paste', note);
        input.addEventListener('drop', note);
    }

    // Required fields get an asterisk after their label (and radio groups
    // after their legend). Screen readers already hear "required" from the
    // field itself, so the mark is hidden from them.
    function markRequired() {
        var mark = function (el) {
            if (!el || el.querySelector('.required-mark')) return;
            var star = document.createElement('span');
            star.className = 'required-mark';
            star.setAttribute('aria-hidden', 'true');
            star.textContent = '*';
            el.appendChild(star);
        };
        document.querySelectorAll('input[required], select[required], textarea[required]').forEach(function (field) {
            if (field.type === 'hidden' || field.type === 'checkbox') return;
            if (field.type === 'radio') {
                var fs = field.closest('fieldset');
                mark(fs && fs.querySelector('legend'));
                return;
            }
            Array.prototype.forEach.call(field.labels || [], mark);
        });
        // Explain the asterisk once at the top of each validated form that has one.
        document.querySelectorAll('form[data-live-validate]').forEach(function (form) {
            if (!form.querySelector('.required-mark') || form.querySelector('.required-note')) return;
            var note = document.createElement('p');
            note.className = 'required-note';
            note.innerHTML = '<span class="required-mark" aria-hidden="true">*</span>Required';
            var first = form.querySelector('label, fieldset');
            while (first && first.parentNode !== form) first = first.parentNode;   // top level of the form
            form.insertBefore(note, first || form.firstChild);
        });
    }

    function init() {
        markRequired();
        document.querySelectorAll('input[type="password"]').forEach(addPasswordToggle);
        document.querySelectorAll('input[data-strength]').forEach(addStrengthMeter);
        document.querySelectorAll('input[data-no-paste]').forEach(blockPaste);
        document.querySelectorAll('form[data-live-validate]').forEach(setup);
        // Plain forms (for example "Resend verification email") opt in with data-submit-once.
        document.querySelectorAll('form[data-submit-once]:not([data-live-validate])').forEach(function (form) {
            form.addEventListener('submit', function (event) { lockWhileSending(form, event.submitter, event); });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
