/*
 * Profile picture editor (B5): the pencil on the avatar opens a file picker,
 * then a crop window (drag to move, slider or mouse wheel to zoom, arrow keys
 * to nudge). "Save picture" puts a 512×512 JPEG of the circle into the
 * profile form's picture field and sends the form. The server checks the
 * file exactly as before (type, size, real image).
 */
(function () {
    'use strict';
    var editor = document.querySelector('[data-avatar-editor]');
    if (!editor || !window.HTMLCanvasElement || !window.DataTransfer) return;
    var form = editor.closest('form') || document.querySelector('form[action="/profile.php"]');
    var target = document.getElementById('profile_picture');
    var picker = document.getElementById('avatar-picker');
    var pick = editor.querySelector('[data-avatar-pick]');
    var note = editor.querySelector('.avatar-message');
    var dialog = document.getElementById('avatar-crop');
    if (!form || !target || !picker || !pick || !dialog) return;
    var canvas = dialog.querySelector('canvas');
    var ctx = canvas.getContext('2d');
    var zoom = dialog.querySelector('#avatar-zoom');
    var save = dialog.querySelector('[data-crop-save]');
    var SIZE = canvas.width;              // square crop area in canvas pixels
    var MAX = 2 * 1024 * 1024;
    var img = null, base = 1, scale = 1, x = 0, y = 0, drag = null;

    editor.classList.add('is-enhanced');
    form.classList.add('has-avatar-editor');
    function say(text) { if (note) { note.textContent = text; note.hidden = !text; } }

    function clamp() {
        var w = img.width * scale, h = img.height * scale;
        x = Math.min(0, Math.max(SIZE - w, x));
        y = Math.min(0, Math.max(SIZE - h, y));
    }
    function draw() {
        ctx.clearRect(0, 0, SIZE, SIZE);
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, SIZE, SIZE);
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(img, x, y, img.width * scale, img.height * scale);
    }
    function setZoom(z, cx, cy) {
        cx = cx === undefined ? SIZE / 2 : cx; cy = cy === undefined ? SIZE / 2 : cy;
        var next = base * z;
        x = cx - (cx - x) * (next / scale);
        y = cy - (cy - y) * (next / scale);
        scale = next; clamp(); draw();
    }

    pick.addEventListener('click', function () { picker.value = ''; picker.click(); });
    picker.addEventListener('change', function () {
        var file = picker.files && picker.files[0];
        say('');
        if (!file) return;
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { say('Choose a JPG, PNG or WEBP image.'); return; }
        if (file.size > 15 * 1024 * 1024) { say('That image is too large. Choose one under 15 MB.'); return; }
        var url = URL.createObjectURL(file);
        var image = new Image();
        image.onload = function () {
            img = image;
            base = Math.max(SIZE / img.width, SIZE / img.height);
            scale = base;
            x = (SIZE - img.width * scale) / 2;
            y = (SIZE - img.height * scale) / 2;
            zoom.value = 1;
            draw();
            if (dialog.showModal) dialog.showModal(); else dialog.setAttribute('open', '');
            canvas.focus();
        };
        image.onerror = function () { URL.revokeObjectURL(url); say('That file could not be opened as an image.'); };
        image.src = url;
    });

    zoom.addEventListener('input', function () { if (img) setZoom(parseFloat(zoom.value)); });
    canvas.addEventListener('wheel', function (e) {
        if (!img) return;
        e.preventDefault();
        var r = canvas.getBoundingClientRect(), k = SIZE / r.width;
        var z = Math.min(+zoom.max, Math.max(+zoom.min, parseFloat(zoom.value) - e.deltaY * 0.002));
        zoom.value = z;
        setZoom(z, (e.clientX - r.left) * k, (e.clientY - r.top) * k);
    }, { passive: false });
    canvas.addEventListener('pointerdown', function (e) {
        if (!img) return;
        canvas.setPointerCapture(e.pointerId);
        drag = { px: e.clientX, py: e.clientY, x: x, y: y };
    });
    canvas.addEventListener('pointermove', function (e) {
        if (!drag) return;
        var k = SIZE / canvas.getBoundingClientRect().width;
        x = drag.x + (e.clientX - drag.px) * k;
        y = drag.y + (e.clientY - drag.py) * k;
        clamp(); draw();
    });
    ['pointerup', 'pointercancel'].forEach(function (t) { canvas.addEventListener(t, function () { drag = null; }); });
    canvas.addEventListener('keydown', function (e) {
        var step = e.shiftKey ? 20 : 6;
        var d = { ArrowLeft: [step, 0], ArrowRight: [-step, 0], ArrowUp: [0, step], ArrowDown: [0, -step] }[e.key];
        if (d && img) { e.preventDefault(); x += d[0]; y += d[1]; clamp(); draw(); }
        if ((e.key === '+' || e.key === '=' || e.key === '-') && img) {
            e.preventDefault();
            zoom.value = Math.min(+zoom.max, Math.max(+zoom.min, parseFloat(zoom.value) + (e.key === '-' ? -0.1 : 0.1)));
            setZoom(parseFloat(zoom.value));
        }
    });

    dialog.querySelectorAll('[data-crop-cancel]').forEach(function (b) {
        b.addEventListener('click', function () { dialog.close ? dialog.close() : dialog.removeAttribute('open'); });
    });

    save.addEventListener('click', function () {
        if (!img) return;
        var out = document.createElement('canvas');
        out.width = out.height = 512;
        var o = out.getContext('2d'), k = 512 / SIZE;
        o.fillStyle = '#ffffff';
        o.fillRect(0, 0, 512, 512);
        o.imageSmoothingQuality = 'high';
        o.drawImage(img, x * k, y * k, img.width * scale * k, img.height * scale * k);
        save.disabled = true;
        save.textContent = 'Saving…';
        out.toBlob(function (blob) {
            if (!blob || blob.size > MAX) { save.disabled = false; save.textContent = 'Save picture'; say('The cropped picture is too large. Try zooming in.'); return; }
            var dt = new DataTransfer();
            dt.items.add(new File([blob], 'profile-picture.jpg', { type: 'image/jpeg' }));
            target.files = dt.files;
            target.dispatchEvent(new Event('change', { bubbles: true }));
            var preview = editor.querySelector('.avatar-frame img, .avatar-frame .profile-picture-placeholder');
            if (preview) {
                var fresh = document.createElement('img');
                fresh.className = 'profile-picture-img';
                fresh.alt = 'Your new profile picture';
                fresh.src = out.toDataURL('image/jpeg', 0.9);
                preview.replaceWith(fresh);
            }
            if (dialog.close) dialog.close(); else dialog.removeAttribute('open');
            say('Saving your new picture…');
            var submit = form.querySelector('button[type="submit"]');
            if (submit) submit.disabled = false;
            if (form.requestSubmit) form.requestSubmit(submit || undefined); else form.submit();
        }, 'image/jpeg', 0.9);
    });
})();
