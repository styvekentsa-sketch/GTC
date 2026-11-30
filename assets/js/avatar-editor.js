/**
 * Global Trading Corporation — Photo de profil (Paramètres → Mon profil, dashboard/avatar.php)
 *
 * Choix d'un fichier (ou glisser-déposer), recadrage carré, envoi d'un JPEG de 512 px déjà recadré :
 * la photo d'origine (souvent plusieurs Mo, avec position GPS) ne quitte jamais l'appareil.
 *   Souris / doigt : déplacer ; molette, pincement, curseur : zoom ; flèches, + et - : au clavier.
 * Après l'enregistrement, tous les avatars du compte affichés sur la page sont mis à jour.
 */
(function () {
  'use strict';

  var root = document.querySelector('[data-avatar-editor]');
  if (!root || !window.fetch || !window.HTMLDialogElement) return;

  var OUT = 512, STAGE = 640, SOURCE_MAX = 2400, MAX_ZOOM = 4, MAX_FILE = 30 * 1024 * 1024;
  var api = root.getAttribute('data-avatar-editor');
  var userId = root.getAttribute('data-user');
  var csrf = root.querySelector('input[name="csrf_token"]').value;
  var $ = function (name) { return root.querySelector('[data-av="' + name + '"]'); };
  var input = $('input'), pick = $('pick'), remove = $('remove'), msg = $('message');
  var dialog = $('dialog'), stage = $('stage'), preview = $('preview'), zoom = $('zoom'), save = $('save'), dlgMsg = $('dialog-message');
  var ctx = stage.getContext('2d'), pctx = preview.getContext('2d');
  stage.width = stage.height = STAGE;
  preview.width = preview.height = 192;

  var src = null;                          // image source, remise à l'endroit (canvas)
  var view = { x: 0, y: 0, s: 1 };         // centre du cadrage (px de la source) et échelle
  var busy = false;

  var say = function (el, text, error) {
    el.textContent = text || '';
    el.hidden = !text;
    el.classList.toggle('is-error', !!error);
  };

  /* ---------- Dessin ---------- */
  // s = 1 : le plus petit côté de la photo remplit exactement le cadre
  var side = function () { return Math.min(src.width, src.height) / view.s; };
  var clamp = function () {
    view.s = Math.min(MAX_ZOOM, Math.max(1, view.s));
    var h = side() / 2;
    view.x = Math.min(src.width - h, Math.max(h, view.x));
    view.y = Math.min(src.height - h, Math.max(h, view.y));
  };
  var paint = function (c, size) {
    var d = side();
    c.imageSmoothingQuality = 'high';
    c.fillStyle = '#fff';                  // transparence (PNG) → fond blanc
    c.fillRect(0, 0, size, size);
    c.drawImage(src, view.x - d / 2, view.y - d / 2, d, d, 0, 0, size, size);
  };
  var queued = false;
  var draw = function () {
    clamp();
    zoom.value = String(Math.round(view.s * 100));
    if (queued) return;
    queued = true;
    requestAnimationFrame(function () {
      queued = false;
      if (!src) return;
      paint(ctx, STAGE);
      paint(pctx, 192);
    });
  };

  /* ---------- Chargement ---------- */
  var toCanvas = function (img, w, h) {
    var k = Math.min(1, SOURCE_MAX / Math.max(w, h));
    var c = document.createElement('canvas');
    c.width = Math.max(1, Math.round(w * k));
    c.height = Math.max(1, Math.round(h * k));
    var g = c.getContext('2d');
    g.imageSmoothingQuality = 'high';
    g.drawImage(img, 0, 0, c.width, c.height);   // l'orientation EXIF est appliquée par le navigateur
    return c;
  };

  var open = function (file) {
    say(msg, '');
    if (!file) return;
    if (file.type && file.type.indexOf('image/') !== 0) { say(msg, 'Choisissez une image (JPG, PNG, WebP…).', true); return; }
    if (file.size > MAX_FILE) { say(msg, 'Cette image dépasse 30 Mo.', true); return; }
    var url = URL.createObjectURL(file);
    var img = new Image();
    img.onload = function () {
      URL.revokeObjectURL(url);
      if (Math.min(img.naturalWidth, img.naturalHeight) < 128) { say(msg, 'Image trop petite : 128 pixels de côté au minimum.', true); return; }
      src = toCanvas(img, img.naturalWidth, img.naturalHeight);
      // Portrait en hauteur : cadrage un peu au-dessus du centre, là où se trouve le visage
      view = { x: src.width / 2, y: src.height > src.width ? src.height * 0.42 : src.height / 2, s: 1 };
      say(dlgMsg, '');
      dialog.showModal();
      draw();
      stage.focus();
    };
    img.onerror = function () {
      URL.revokeObjectURL(url);
      say(msg, 'Image illisible par ce navigateur. Essayez un fichier JPG ou PNG.', true);
    };
    img.src = url;
  };

  pick.addEventListener('click', function () { input.click(); });
  input.addEventListener('change', function () { var f = input.files[0]; input.value = ''; open(f); });

  // Glisser-déposer sur le panneau
  var depth = 0;
  root.addEventListener('dragenter', function (e) { e.preventDefault(); depth++; root.classList.add('is-drop'); });
  root.addEventListener('dragover', function (e) { e.preventDefault(); });
  root.addEventListener('dragleave', function () { depth = Math.max(0, depth - 1); if (!depth) root.classList.remove('is-drop'); });
  root.addEventListener('drop', function (e) {
    e.preventDefault();
    depth = 0;
    root.classList.remove('is-drop');
    if (!dialog.open && !busy) open(e.dataTransfer.files[0]);
  });

  /* ---------- Cadrage ---------- */
  // Pixels de la source par pixel d'écran
  var ratio = function () { return side() / stage.getBoundingClientRect().width; };
  // Zoom autour d'un point de l'écran (il reste sous le doigt ou le pointeur)
  var zoomAt = function (s, px, py) {
    var r = stage.getBoundingClientRect();
    var dx = px === undefined ? 0 : px - r.left - r.width / 2, dy = py === undefined ? 0 : py - r.top - r.height / 2;
    var before = ratio();
    view.s = Math.min(MAX_ZOOM, Math.max(1, s));
    var after = ratio();
    view.x += dx * (before - after);
    view.y += dy * (before - after);
    draw();
  };

  var pts = new Map();
  var gesture = function () {
    var p = Array.from(pts.values());
    if (p.length < 2) return { x: p[0].x, y: p[0].y, d: 0 };
    return { x: (p[0].x + p[1].x) / 2, y: (p[0].y + p[1].y) / 2, d: Math.hypot(p[0].x - p[1].x, p[0].y - p[1].y) };
  };
  stage.addEventListener('pointerdown', function (e) {
    if (pts.size >= 2) return;
    stage.setPointerCapture(e.pointerId);
    pts.set(e.pointerId, { x: e.clientX, y: e.clientY });
  });
  stage.addEventListener('pointermove', function (e) {
    if (!pts.has(e.pointerId) || !src) return;
    var a = gesture();
    pts.set(e.pointerId, { x: e.clientX, y: e.clientY });
    var b = gesture(), k = ratio();
    view.x -= (b.x - a.x) * k;
    view.y -= (b.y - a.y) * k;
    if (a.d > 0 && b.d > 0) zoomAt(view.s * b.d / a.d, b.x, b.y); else draw();
  });
  ['pointerup', 'pointercancel'].forEach(function (t) {
    stage.addEventListener(t, function (e) { pts.delete(e.pointerId); });
  });
  stage.addEventListener('wheel', function (e) {
    e.preventDefault();
    zoomAt(view.s * Math.exp(-e.deltaY / 500), e.clientX, e.clientY);
  }, { passive: false });
  zoom.addEventListener('input', function () { zoomAt(Number(zoom.value) / 100); });
  stage.addEventListener('keydown', function (e) {
    var step = side() / 30;
    var moves = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
    if (moves[e.key]) { view.x += moves[e.key][0] * step; view.y += moves[e.key][1] * step; draw(); }
    else if (e.key === '+' || e.key === '=') zoomAt(view.s * 1.1);
    else if (e.key === '-') zoomAt(view.s / 1.1);
    else return;
    e.preventDefault();
  });

  $('rotate').addEventListener('click', function () {
    var c = document.createElement('canvas');
    c.width = src.height;
    c.height = src.width;
    var g = c.getContext('2d');
    g.translate(c.width, 0);
    g.rotate(Math.PI / 2);
    g.drawImage(src, 0, 0);
    // Le point central du cadrage tourne avec la photo
    view = { x: src.height - view.y, y: view.x, s: view.s };
    src = c;
    draw();
  });

  var close = function () { if (!busy) dialog.close(); };
  root.querySelectorAll('[data-av="cancel"]').forEach(function (b) { b.addEventListener('click', close); });
  dialog.addEventListener('cancel', function (e) { if (busy) e.preventDefault(); });
  dialog.addEventListener('close', function () { src = null; pts.clear(); pick.focus(); });

  /* ---------- Envoi ---------- */
  var setBusy = function (on) {
    busy = on;
    [save, pick, remove].forEach(function (b) { b.disabled = on; });
    dialog.setAttribute('aria-busy', String(on));
  };
  var request = function (data) {
    data.append('csrf_token', csrf);
    return fetch(api, { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) {
          if (!r.ok) throw new Error(d.error || (r.status === 413 ? 'La photo est trop lourde.' : '') || 'Le serveur n\'a pas répondu correctement. Réessayez.');
          return d;
        });
      }, function () { throw new Error('Connexion impossible. Vérifiez votre réseau et réessayez.'); });
  };
  var refresh = function (url) {
    document.querySelectorAll('[data-avatar-user="' + userId + '"]').forEach(function (a) {
      var img = a.querySelector('.avatar__img');
      if (!url) { if (img) img.remove(); return; }
      if (!img) {
        img = document.createElement('img');
        img.className = 'avatar__img';
        img.alt = '';
        a.appendChild(img);
      }
      img.src = url;
    });
    remove.hidden = !url;
    pick.querySelector('[data-av="pick-label"]').textContent = url ? 'Changer la photo' : 'Ajouter une photo';
  };

  save.addEventListener('click', function () {
    if (busy || !src) return;
    var c = document.createElement('canvas');
    c.width = c.height = OUT;
    paint(c.getContext('2d'), OUT);
    setBusy(true);
    say(dlgMsg, 'Enregistrement…');
    new Promise(function (resolve) { c.toBlob(resolve, 'image/jpeg', 0.9); })
      .then(function (blob) {
        if (!blob) throw new Error('Photo impossible à préparer. Essayez une autre image.');
        var data = new FormData();
        data.append('action', 'save');
        data.append('photo', blob, 'photo.jpg');
        return request(data);
      })
      .then(function (d) {
        setBusy(false);
        refresh(d.url);
        dialog.close();
        say(msg, 'Photo enregistrée.');
      })
      .catch(function (e) { setBusy(false); say(dlgMsg, e.message, true); });
  });

  remove.addEventListener('click', function () {
    if (busy || !window.confirm('Retirer votre photo de profil ? Vos initiales seront affichées.')) return;
    var data = new FormData();
    data.append('action', 'delete');
    setBusy(true);
    request(data)
      .then(function () { setBusy(false); refresh(null); say(msg, 'Photo retirée.'); pick.focus(); })
      .catch(function (e) { setBusy(false); say(msg, e.message, true); });
  });
})();
