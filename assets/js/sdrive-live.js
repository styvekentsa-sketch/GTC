/**
 * Global Trading Corporation — Page S-Drive en direct (dashboard/sdrive.php)
 *
 * Interroge dashboard/sdrive-api.php toutes les 4 secondes : état de la connexion, compteurs, fil des échanges.
 * Pause quand l'onglet est masqué, espacement progressif en cas d'erreur, arrêt si la session a expiré.
 */
(function () {
  'use strict';

  var root = document.querySelector('[data-sdrive-live]');
  if (!root || !window.fetch) return;

  var INTERVAL = 4000, MAX_INTERVAL = 60000;
  var api = root.getAttribute('data-sdrive-live');
  var badge = root.querySelector('[data-sd-badge]');
  var text = root.querySelector('[data-sd-text]');
  var feed = root.querySelector('[data-sd-feed]');
  var delay = INTERVAL, timer = null, busy = false, stopped = false;
  var lastFeed = '';   // le HTML relu diffère de celui du serveur : on compare les réponses entre elles

  var apply = function (d) {
    badge.className = 'badge badge--' + d.health.tone;
    badge.textContent = d.health.label;
    text.textContent = d.health.text;
    Object.keys(d.numbers).forEach(function (k) {
      var el = root.querySelector('[data-sd="' + k + '"]');
      if (el) el.textContent = d.numbers[k];
    });
    ['missing', 'failed'].forEach(function (k) {
      root.querySelectorAll('[data-sd-note="' + k + '"]').forEach(function (el) { el.hidden = !(d.numbers[k] > 0); });
    });
    // Fragment déjà échappé côté PHP ; remplacé seulement s'il change (la lecture n'est pas interrompue)
    if (d.feed !== lastFeed) { feed.innerHTML = d.feed; lastFeed = d.feed; }
  };

  var schedule = function () {
    clearTimeout(timer);
    if (!stopped && !document.hidden) timer = setTimeout(poll, delay);
  };

  var poll = function () {
    if (busy || stopped) return;
    busy = true;
    fetch(api, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) {
        if (r.status === 401 || r.status === 403) { stopped = true; text.textContent = 'Session expirée : rechargez la page.'; }
        return r.ok ? r.json() : Promise.reject(r.status);
      })
      .then(function (d) { apply(d); delay = INTERVAL; })
      .catch(function () { delay = Math.min(delay * 2, MAX_INTERVAL); })
      .then(function () { busy = false; schedule(); });
  };

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) clearTimeout(timer); else { delay = INTERVAL; poll(); }
  });
  schedule();
})();
