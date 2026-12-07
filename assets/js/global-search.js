/* ==========================================================================
   Recherche globale du Dashboard (dashboard/search-api.php, includes/global_search.php)

   - Palette de commande : bouton « Rechercher » de la barre supérieure de chaque page, ou Ctrl + K (⌘ + K sur Mac).
   - Barre de recherche du Hub (première section de dashboard/index.php) : mêmes résultats, sous le champ.
   - Résultats en direct, groupés par catégorie (clients GTC-Vault, reçus, factures, colis, Boîte à documents, modules),
     icône par catégorie, mots trouvés surlignés (accents ignorés : « recu » surligne « Reçu »),
     « Voir les N résultats » vers la liste filtrée de la page.
   - Rapide : résultats gardés en mémoire 60 s (retour arrière instantané), requête précédente annulée à chaque frappe.
   - Recherches récentes : propres à chaque compte (localStorage), proposées dès que le champ est vide ; supprimables.
   - Clavier : ↑ / ↓ pour parcourir, Entrée pour ouvrir (Ctrl + Entrée : nouvel onglet), Échap pour fermer.
   ========================================================================== */
(function () {
  'use strict';

  var API = 'search-api.php';
  var MIN = 2;
  var DELAY = 140;            // ms après la dernière frappe
  var CACHE_TTL = 60000;      // ms
  var RECENT_MAX = 6;
  var isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
  var SVG = function (p) { return '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true">' + p + '</svg>'; };
  var ICON_RECENT = SVG('<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>');
  var ICON_X = SVG('<path d="M18 6 6 18"/><path d="m6 6 12 12"/>');

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // Minuscules sans accents, caractère par caractère (même longueur que le texte : positions conservées)
  function foldChar(c) { return c.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().charAt(0) || c; }
  function fold(s) { var o = ''; for (var i = 0; i < s.length; i++) o += foldChar(s.charAt(i)); return o; }

  // Mots de la recherche surlignés, accents et majuscules ignorés (texte échappé : aucun HTML des données interprété)
  function mark(text, words) {
    text = String(text == null ? '' : text);
    var needles = words.map(fold).filter(function (w) { return w.length > 0; });
    if (!needles.length) return esc(text);
    var hay = fold(text), hits = [];
    needles.forEach(function (w) {
      for (var i = hay.indexOf(w); i !== -1; i = hay.indexOf(w, i + w.length)) hits.push([i, i + w.length]);
    });
    if (!hits.length) return esc(text);
    // Plages triées puis fusionnées quand elles se chevauchent (« jean » et « jeanne »)
    hits.sort(function (a, b) { return a[0] - b[0]; });
    var merged = [hits[0]];
    hits.slice(1).forEach(function (h) { var last = merged[merged.length - 1]; if (h[0] <= last[1]) last[1] = Math.max(last[1], h[1]); else merged.push(h); });
    var out = '', pos = 0;
    merged.forEach(function (h) { out += esc(text.slice(pos, h[0])) + '<mark>' + esc(text.slice(h[0], h[1])) + '</mark>'; pos = h[1]; });
    return out + esc(text.slice(pos));
  }

  /* ---------- Mémoire des résultats (partagée par la palette et la barre du Hub) ---------- */
  var cache = {};
  function cacheGet(q) { var c = cache[fold(q)]; return c && Date.now() - c.t < CACHE_TTL ? c.d : null; }
  function cachePut(q, d) {
    var keys = Object.keys(cache);
    if (keys.length > 40) delete cache[keys[0]];
    cache[fold(q)] = { t: Date.now(), d: d };
  }

  /* ---------- Recherches récentes (par compte : data-gs-user) ---------- */
  var userEl = document.querySelector('[data-gs-user]');
  var RECENT_KEY = userEl ? 'gtc.search.recent.' + userEl.getAttribute('data-gs-user') : null;
  var recent = {
    list: function () {
      if (!RECENT_KEY) return [];
      try { var v = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]'); return Array.isArray(v) ? v.slice(0, RECENT_MAX) : []; } catch (e) { return []; }
    },
    save: function (l) { try { RECENT_KEY && localStorage.setItem(RECENT_KEY, JSON.stringify(l.slice(0, RECENT_MAX))); } catch (e) { /* stockage plein ou interdit */ } },
    add: function (q) {
      q = (q || '').trim();
      if (q.length < MIN) return;
      this.save([q].concat(this.list().filter(function (x) { return fold(x) !== fold(q); })));
    },
    remove: function (q) { this.save(this.list().filter(function (x) { return x !== q; })); },
    html: function (uid) {
      var l = this.list();
      if (!l.length) return '';
      return '<section class="gs-group gs-recent" aria-label="Recherches récentes">'
        + '<h3 class="gs-group__title"><span class="gs-group__icon gs-group__icon--recent" aria-hidden="true">' + ICON_RECENT + '</span>Recherches récentes'
        + '<button type="button" class="gs-recent__clear" data-gs-clear>Effacer</button></h3><ul role="presentation">'
        + l.map(function (q, i) {
          return '<li role="presentation" class="gs-recent__row"><a class="gs-item gs-item--recent" role="option" aria-selected="false" id="' + uid + '-rec-' + i + '" href="#" data-gs-recent="' + esc(q) + '">'
            + '<span class="gs-item__icon gs-group__icon--recent" aria-hidden="true">' + ICON_RECENT + '</span>'
            + '<span class="gs-item__body"><span class="gs-item__title">' + esc(q) + '</span></span></a>'
            + '<button type="button" class="gs-recent__del" data-gs-del="' + esc(q) + '" aria-label="Retirer « ' + esc(q) + ' » des recherches récentes">' + ICON_X + '</button></li>';
        }).join('')
        + '</ul></section>';
    }
  };

  /* ---------- Moteur : un champ + une zone de résultats ---------- */
  function Search(input, panel, opts) {
    var self = this;
    var timer = null, ctrl = null, seq = 0, active = -1, links = [], shown = null;   // shown : saisie des résultats affichés
    var field = input.closest('[data-gs-field]');
    var uid = input.id || 'gs';
    opts = opts || {};

    function show(state) {
      panel.hidden = !state;
      input.setAttribute('aria-expanded', state ? 'true' : 'false');
      if (opts.onToggle) opts.onToggle(state);
    }

    function setActive(i) {
      if (!links.length) return;
      active = (i + links.length) % links.length;
      links.forEach(function (a, k) { a.setAttribute('aria-selected', k === active ? 'true' : 'false'); });
      input.setAttribute('aria-activedescendant', links[active].id);
      links[active].scrollIntoView({ block: 'nearest' });
    }

    function fill(html, select, q) {
      shown = q || null;
      panel.innerHTML = html;
      links = [].slice.call(panel.querySelectorAll('.gs-item'));
      active = -1;
      input.removeAttribute('aria-activedescendant');
      if (select && links.length) setActive(0);
    }

    function message(html, cls, q) {
      fill('<div class="gs-msg ' + (cls || '') + '">' + html + '</div>', false, q);
      show(true);
    }

    // Champ vide : recherches récentes (+ aide de la palette)
    function idle() {
      var rec = recent.html(uid);
      if (opts.idle) { fill(rec + opts.idle, false); show(opts.keepOpen === true || !!rec); return; }
      if (rec && document.activeElement === input) { fill(rec, false); show(true); } else { show(false); }
    }

    function render(d, q) {
      var words = q.split(/\s+/).filter(Boolean);
      if (!d.total) {
        message('<span class="gs-msg__icon" aria-hidden="true">' + (opts.searchIcon || '') + '</span>'
          + '<strong>Aucun résultat pour « ' + esc(q) + ' »</strong>'
          + '<span>Recherche dans : ' + esc((d.scopes || []).join(', ')) + '.</span>'
          + '<span>Vérifiez l\'orthographe, raccourcissez la saisie ou essayez un N° de reçu, de facture, de suivi, un téléphone ou une date (JJ/MM/AAAA).</span>', 'gs-msg--empty', q);
        return;
      }
      var html = '<p class="gs-summary" role="status">' + d.total + ' résultat' + (d.total > 1 ? 's' : '') + ' pour « ' + esc(q) + ' »</p>', n = 0;
      d.categories.forEach(function (c) {
        html += '<section class="gs-group" aria-label="' + esc(c.label) + '">'
          + '<h3 class="gs-group__title"><span class="gs-group__icon gs-group__icon--' + esc(c.key) + '" aria-hidden="true">' + c.icon + '</span>'
          + esc(c.label) + (c.exact ? '<span class="gs-exact">N° exact</span>' : '') + '<span class="gs-group__count">' + c.count + '</span></h3><ul role="presentation">';
        c.items.forEach(function (it) {
          html += '<li role="presentation"><a class="gs-item" role="option" aria-selected="false" id="' + uid + '-opt-' + (n++) + '" href="' + esc(it.url) + '">'
            + '<span class="gs-item__icon gs-group__icon--' + esc(c.key) + '" aria-hidden="true">' + (it.icon || c.icon) + '</span>'
            + '<span class="gs-item__body"><span class="gs-item__title">' + mark(it.title, words) + '</span>'
            + (it.sub ? '<span class="gs-item__sub">' + mark(it.sub, words) + '</span>' : '') + '</span>'
            + (it.meta ? '<span class="gs-item__meta">' + esc(it.meta) + '</span>' : '')
            + (it.badge ? '<span class="badge badge--' + esc(it.badge.tone) + ' gs-item__badge">' + esc(it.badge.label) + '</span>' : '')
            + '</a></li>';
        });
        html += '</ul>';
        if (c.more && c.count > c.items.length) {
          html += '<a class="gs-more gs-item" role="option" aria-selected="false" id="' + uid + '-opt-' + (n++) + '" href="' + esc(c.more) + '">'
            + 'Voir les ' + c.count + ' résultats dans « ' + esc(c.label) + ' »</a>';
        }
        html += '</section>';
      });
      fill(html, true, q);
      show(true);
    }

    function loading(on) { if (field) field.classList.toggle('is-loading', on); }

    function run(q) {
      var hit = cacheGet(q);
      if (hit) { seq++; if (ctrl) ctrl.abort(); loading(false); render(hit, q); return; }
      var mine = ++seq;
      if (ctrl) ctrl.abort();
      ctrl = 'AbortController' in window ? new AbortController() : null;
      loading(true);
      fetch(API + '?q=' + encodeURIComponent(q), { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: ctrl ? ctrl.signal : undefined })
        .then(function (r) {
          if (r.status === 401) throw new Error('Session expirée : rechargez la page pour vous reconnecter.');
          return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || 'Recherche indisponible.'); return d; });
        })
        .then(function (d) { cachePut(q, d); if (mine === seq) render(d, q); })
        .catch(function (e) { if (mine === seq && e.name !== 'AbortError') message(esc(e.message || 'Recherche indisponible.'), 'gs-msg--error'); })
        .then(function () { if (mine === seq) loading(false); });
    }

    function useRecent(q) {
      input.value = q;
      input.focus();
      clearTimeout(timer);
      run(q);
    }

    function open(a, newTab) {
      if (!a) return;
      if (a.hasAttribute('data-gs-recent')) { useRecent(a.getAttribute('data-gs-recent')); return; }
      recent.add(input.value);
      if (newTab) { window.open(a.href, '_blank', 'noopener'); return; }
      window.location.href = a.href;
    }

    input.addEventListener('input', function () {
      var q = input.value.trim();
      clearTimeout(timer);
      if (q.length < MIN) {
        if (ctrl) ctrl.abort();
        seq++;
        loading(false);
        idle();
        return;
      }
      if (cacheGet(q)) { run(q); return; }   // déjà cherché : affichage immédiat
      timer = setTimeout(function () { run(q); }, DELAY);
    });

    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); if (panel.hidden) { idle(); } setActive(active + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(active - 1); }
      else if (e.key === 'Enter') {
        e.preventDefault();
        var q = input.value.trim();
        // Résultats pas encore à jour (frappe en cours) : recherche lancée tout de suite, rien d'ouvert à l'aveugle
        if (q.length >= MIN && shown !== q) { clearTimeout(timer); run(q); return; }
        if (links.length) open(links[active >= 0 ? active : 0], e.ctrlKey || e.metaKey);
      } else if (e.key === 'Escape') {
        if (opts.onEscape) { e.preventDefault(); opts.onEscape(); }
        else if (!panel.hidden) { e.preventDefault(); show(false); }
        else if (input.value) { e.preventDefault(); self.reset(); }
      }
    });

    panel.addEventListener('mousemove', function (e) {
      var a = e.target.closest('.gs-item');
      if (a && links.indexOf(a) !== active) setActive(links.indexOf(a));
    });

    panel.addEventListener('mousedown', function (e) { if (e.target.closest('[data-gs-del], [data-gs-clear]')) e.preventDefault(); });   // le champ garde le focus
    panel.addEventListener('click', function (e) {
      var del = e.target.closest('[data-gs-del]');
      if (del) { e.preventDefault(); recent.remove(del.getAttribute('data-gs-del')); idle(); input.focus(); return; }
      if (e.target.closest('[data-gs-clear]')) { e.preventDefault(); recent.save([]); idle(); input.focus(); return; }
      var rec = e.target.closest('[data-gs-recent]');
      if (rec) { e.preventDefault(); useRecent(rec.getAttribute('data-gs-recent')); return; }
      if (e.target.closest('.gs-item')) recent.add(input.value);   // résultat ouvert : saisie retenue
    });
    panel.addEventListener('auxclick', function (e) { if (e.button === 1 && e.target.closest('.gs-item:not([data-gs-recent])')) recent.add(input.value); });

    self.reset = function () { input.value = ''; clearTimeout(timer); seq++; if (ctrl) ctrl.abort(); input.dispatchEvent(new Event('input')); };
    self.hide = function () { show(false); };
    self.idle = idle;
    self.refresh = function () { var q = input.value.trim(); if (q.length >= MIN) run(q); else idle(); };
  }

  var searchIcon = (document.querySelector('[data-gs-open] svg, [data-gs-field] svg') || {}).outerHTML || '';

  /* ---------- Palette (toutes les pages) ---------- */
  var palette = document.querySelector('[data-gs-palette]');
  var paletteSearch = null, lastFocus = null;
  if (palette) {
    var pInput = palette.querySelector('[data-gs-input]');
    var pPanel = palette.querySelector('[data-gs-results]');
    var idleHtml = pPanel.innerHTML;   // aide affichée tant que rien n'est saisi

    var openPalette = function (prefill) {
      lastFocus = document.activeElement;
      palette.hidden = false;
      document.documentElement.classList.add('gs-lock');
      if (typeof prefill === 'string') { pInput.value = prefill; }
      pInput.focus();
      pInput.select();
      paletteSearch.refresh();
    };
    var closePalette = function () {
      palette.hidden = true;
      document.documentElement.classList.remove('gs-lock');
      if (lastFocus && lastFocus.focus) lastFocus.focus();
    };

    paletteSearch = new Search(pInput, pPanel, { idle: idleHtml, keepOpen: true, onEscape: closePalette, searchIcon: searchIcon });

    document.querySelectorAll('[data-gs-open]').forEach(function (b) {
      b.addEventListener('click', function () { openPalette(); });
    });
    palette.addEventListener('mousedown', function (e) { if (e.target === palette || e.target.hasAttribute('data-gs-close')) { e.preventDefault(); closePalette(); } });
    // Focus gardé dans la palette (Tab ne sort pas de la fenêtre)
    palette.addEventListener('keydown', function (e) { if (e.key === 'Tab') { e.preventDefault(); pInput.focus(); } });

    window.GTCSearch = { open: openPalette, close: closePalette };
  }

  /* ---------- Barre du Hub ---------- */
  var hub = document.querySelector('[data-gs-inline]');
  var hubSearch = null;
  if (hub) {
    var hInput = hub.querySelector('[data-gs-input]');
    var hPanel = hub.querySelector('[data-gs-results]');
    hubSearch = new Search(hInput, hPanel, { searchIcon: searchIcon, onToggle: function (on) { hub.classList.toggle('is-open', on); } });
    document.addEventListener('mousedown', function (e) { if (!hub.contains(e.target)) hubSearch.hide(); });
    hInput.addEventListener('focus', function () { hubSearch.refresh(); });   // résultats ou recherches récentes
  }

  /* ---------- Raccourcis : Ctrl + K / ⌘ + K, et « / » hors d'un champ de saisie ---------- */
  document.addEventListener('keydown', function (e) {
    var k = (e.key || '').toLowerCase();
    var typing = /^(input|textarea|select)$/i.test(e.target.tagName) || e.target.isContentEditable;
    if ((k === 'k' && (e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey) || (k === '/' && !typing && !e.ctrlKey && !e.metaKey)) {
      e.preventDefault();
      if (hub && hub.offsetParent !== null && (!palette || palette.hidden)) {
        hub.querySelector('[data-gs-input]').focus();
        hub.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
      } else if (palette) {
        palette.hidden ? window.GTCSearch.open() : window.GTCSearch.close();
      }
    }
  });

  // Libellé du raccourci selon le système (⌘ K sur Mac)
  if (isMac) document.querySelectorAll('[data-gs-kbd]').forEach(function (k) { k.textContent = '⌘ K'; });
})();
