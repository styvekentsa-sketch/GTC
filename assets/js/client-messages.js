/**
 * Statuts WhatsApp et messages aux clients (dashboard/client-messages.php) : modèles, choix des clients, aperçu, file d'envoi.
 * Le message définitif est assemblé par le serveur (cm_compose, includes/client_messages.php) ; compose() en est l'aperçu.
 */
(function () {
  'use strict';
  var boot = JSON.parse(document.getElementById('cm-boot').textContent);
  var form = document.getElementById('cm-form');
  var $ = function (s, root) { return (root || form).querySelector(s); };
  var $$ = function (s, root) { return Array.prototype.slice.call((root || form).querySelectorAll(s)); };
  var toast = function (msg, type) { if (window.gtcToast) window.gtcToast(msg, type || 'success'); };
  var fields = { texte: $('#cm-texte'), bonjour: $('#cm-bonjour'), signature: $('#cm-signature'), objet: $('#cm-objet') };
  if (boot.status) delete fields.objet;
  var drafts = {}, current = null, people = [];

  /* 1. Modèles : ce qui est modifié est gardé quand on change de modèle -------------------------------------------- */
  function link() { return ($('[name="lien"]:checked') || {}).value || 'aucun'; }
  function keep() {
    if (current) drafts[current] = { texte: fields.texte.value, bonjour: fields.bonjour.value, signature: fields.signature.value, objet: fields.objet ? fields.objet.value : '', lien: link() };
  }
  function showGroup(group) {
    $$('[data-groups] button').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.value === group)); });
    $$('[data-template]').forEach(function (b) { b.hidden = b.dataset.group !== group; });
  }
  /* Statut : une salutation pour tous, écrite avec sa virgule */
  if (boot.status) Object.keys(boot.templates).forEach(function (k) {
    var t = boot.templates[k];
    t.bonjour = t.groupe === 'anglais' ? 'Dear clients,' : 'Chers clients,';
  });
  function choose(key, fresh) {
    if (!fresh) keep();
    var t = (!fresh && drafts[key]) || boot.templates[key];
    current = key;
    Object.keys(fields).forEach(function (k) { fields[k].value = t[k]; });
    fields.bonjour.dispatchEvent(new Event('change', { bubbles: true }));
    $('[name="lien"][value="' + t.lien + '"]').checked = true;
    $('[data-occasion]').value = key;
    $$('[data-template]').forEach(function (b) {
      b.setAttribute('aria-pressed', String(b.dataset.template === key));
      b.classList.toggle('is-active', b.dataset.template === key);
    });
    showGroup(boot.templates[key].groupe);
    render();
  }

  /* 2. Clients : un seul message par téléphone (sinon par e-mail) --------------------------------------------------- */
  function intl(phone) {
    var raw = String(phone || '').trim().split(/[\/;,|]|\s(?:ou|et)\s/)[0].trim(), d = raw.replace(/\D+/g, '');
    if (raw.indexOf('00') === 0) d = d.slice(2);
    else if (d.length === 9 && raw.charAt(0) !== '+') d = '237' + d;
    return /^[1-9]\d{7,14}$/.test(d) ? d : '';
  }
  function add(name, phone, email) {
    var p = { name: String(name || '').replace(/\s+/g, ' ').trim(), phone: intl(phone), email: String(email || '').trim().toLowerCase() };
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(p.email)) p.email = '';
    p.key = p.phone || p.email;
    if (!p.key) return 'invalid';
    if (people.some(function (o) { return o.key === p.key; })) return 'double';
    people.push(p);
    return 'ok';
  }
  function error(msg) { var el = $('[data-error]'); el.textContent = msg || ''; el.hidden = !msg; }

  /* 3. Aperçu et bouton --------------------------------------------------------------------------------------------- */
  function compose(name) {
    var url = { site: boot.site, avis: boot.review }[link()] || '';
    if (boot.status) return [fields.bonjour.value.trim(), fields.texte.value.trim(), url, fields.signature.value.trim()].filter(Boolean).join('\n\n');
    return [fields.bonjour.value + (name ? ' ' + name : '') + ',', fields.texte.value.trim(), url, fields.signature.value.trim()].filter(Boolean).join('\n\n');
  }
  function typed() { return !!($('#cm-nom').value.trim() || $('#cm-tel').value.trim() || $('#cm-mail').value.trim()); }
  function render() {
    $('[data-restore]').hidden = fields.texte.value === boot.templates[current].texte;
    if (boot.status) { renderStatus(); return; }
    $('[data-preview]').textContent = compose(people.length ? people[0].name : $('#cm-nom').value.trim() || 'M. Kamga');
    var n = people.length, box = $('[data-picked]'), submit = $('[data-submit]');
    $('[data-picked-box]').hidden = !n;
    $('[data-count]').textContent = n + ' client' + (n > 1 ? 's' : '');
    n += typed() ? 1 : 0;   // client saisi mais pas encore ajouté : il le sera à l'envoi
    submit.disabled = !n || n > boot.max || !fields.texte.value.trim();
    submit.querySelector('span').textContent = !n ? 'Ajoutez un client' : n > boot.max ? boot.max + ' clients au maximum' : 'Préparer ' + n + ' message' + (n > 1 ? 's' : '');
    box.textContent = '';
    people.slice(0, 60).forEach(function (p) {
      var li = document.createElement('li'), b = document.createElement('button');
      li.textContent = p.name || (p.phone ? '+' + p.phone : p.email);
      li.title = p.phone ? '+' + p.phone : p.email;
      b.type = 'button'; b.dataset.remove = p.key; b.textContent = '×';
      b.setAttribute('aria-label', 'Retirer ' + li.textContent);
      li.appendChild(b); box.appendChild(li);
    });
    if (people.length > 60) { var more = document.createElement('li'); more.textContent = 'et ' + (people.length - 60) + ' de plus'; box.appendChild(more); }
  }

  form.addEventListener('input', render);
  form.addEventListener('change', render);
  form.addEventListener('click', function (e) {
    var b = e.target.closest('button');
    if (!b) return;
    if (b.closest('[data-groups]')) {
      var first = $('[data-template][data-group="' + b.dataset.value + '"]');
      if (first && boot.templates[current].groupe !== b.dataset.value) choose(first.dataset.template);
    } else if (b.dataset.template) choose(b.dataset.template);
    else if (b.hasAttribute('data-restore')) { fields.texte.value = boot.templates[current].texte; render(); }
    else if (b.dataset.remove) { people = people.filter(function (p) { return p.key !== b.dataset.remove; }); render(); }
    else if (b.hasAttribute('data-clear')) { people = []; render(); }
    else if (b.hasAttribute('data-add')) addManual();
    else if (b.hasAttribute('data-add-list')) addList();
    else if (b.hasAttribute('data-add-all')) addAll(b);
    else if (b.dataset.result) {
      var c = results[+b.dataset.result];
      if (add(c.name, '+' + c.phone, c.email) === 'double') error(c.name + ' est déjà dans la liste.'); else error('');
      search.value = ''; showResults([]); search.focus(); render();
    }
  });

  function addManual() {
    var nom = $('#cm-nom'), tel = $('#cm-tel'), mail = $('#cm-mail');
    if (tel.value.trim() && !intl(tel.value)) { error('Ce numéro de téléphone n\'est pas valide.'); tel.focus(); return false; }
    if (mail.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(mail.value.trim())) { error('Cette adresse e-mail n\'est pas valide.'); mail.focus(); return false; }
    var r = add(nom.value, tel.value, mail.value);
    error(r === 'invalid' ? 'Indiquez un numéro WhatsApp ou un e-mail.' : r === 'double' ? 'Ce client est déjà dans la liste.' : '');
    if (r !== 'ok') { if (r === 'invalid') tel.focus(); return false; }
    nom.value = tel.value = mail.value = '';
    nom.focus(); render();
    return true;
  }
  /** « Nom ; téléphone », « Nom, téléphone » ou « Nom téléphone » ; une adresse e-mail est reconnue aussi. */
  function addList() {
    var area = $('#cm-liste'), bad = [], ok = 0, twice = 0;
    area.value.split('\n').forEach(function (line) {
      if (!line.trim()) return;
      var rest = line, email = (rest.match(/[^\s;,|]+@[^\s;,|]+/) || [''])[0];
      rest = rest.replace(email, ' ');
      var tel = (rest.match(/\+?\d[\d\s().-]{6,}\d/) || [''])[0];
      var r = add(rest.replace(tel, ' ').replace(/[;,|\t]+/g, ' '), tel, email);
      if (r === 'ok') ok++; else if (r === 'double') twice++; else bad.push(line);
    });
    area.value = bad.join('\n');
    error(bad.length ? 'Sans numéro ni e-mail valide, à corriger : ' + bad.length + ' ligne' + (bad.length > 1 ? 's' : '') + '.' : '');
    if (ok || twice) toast(ok + ' client' + (ok > 1 ? 's ajoutés' : ' ajouté') + (twice ? ', ' + twice + ' déjà dans la liste' : ''), ok ? 'success' : 'info');
    render();
  }

  /* 4. Répertoire (si le compte y a droit) ------------------------------------------------------------------------- */
  var search = $('[data-search]'), list = $('[data-results]'), results = [], timer, turn = 0;
  function get(query) {
    return fetch(boot.api + '?' + query, { credentials: 'same-origin' }).then(function (r) {
      return r.json().then(function (d) { if (!r.ok) throw new Error(d.error); return d.results; });
    });
  }
  function showResults(rows, empty) {
    results = rows; list.textContent = ''; list.hidden = !rows.length && !empty;
    if (!rows.length && empty) { var none = document.createElement('li'); none.className = 'cell-sub'; none.textContent = 'Aucun client trouvé.'; list.appendChild(none); }
    rows.forEach(function (c, i) {
      var li = document.createElement('li'), b = document.createElement('button'), s = document.createElement('small');
      b.type = 'button'; b.dataset.result = i; b.textContent = c.name; s.textContent = c.label || c.email;
      b.appendChild(s); li.appendChild(b); list.appendChild(li);
    });
  }
  if (search) {
    search.addEventListener('input', function () {
      clearTimeout(timer);
      var q = search.value.trim(), mine = ++turn;
      if (q.length < 2) { showResults([]); return; }
      timer = setTimeout(function () {
        get('q=' + encodeURIComponent(q)).then(function (rows) { if (mine === turn) showResults(rows, true); }).catch(function (e) { error(e.message || 'Recherche impossible.'); });
      }, 250);
    });
    document.addEventListener('click', function (e) { if (!e.target.closest('.cm-search')) list.hidden = true; });
    search.addEventListener('keydown', function (e) { if (e.key === 'Escape') { turn++; showResults([]); } });
  }
  function addAll(b) {
    b.disabled = true;
    get('all=1').then(function (rows) {
      var ok = 0, room = boot.max - people.length;
      rows.forEach(function (c) { if (ok < room && add(c.name, '+' + c.phone, c.email) === 'ok') ok++; });
      error(people.length >= boot.max && rows.length > boot.max ? 'Limite atteinte : ' + boot.max + ' clients par préparation.' : '');
      toast(ok ? ok + ' client' + (ok > 1 ? 's ajoutés' : ' ajouté') : rows.length ? 'Tous les clients sont déjà dans la liste.' : 'Aucun client enregistré avec un téléphone ou un e-mail.', ok ? 'success' : 'info');
      render();
    }).catch(function (e) { error(e.message || 'Chargement impossible.'); }).then(function () { b.disabled = false; });
  }

  form.addEventListener('keydown', function (e) {   // Entrée : ajoute le client au lieu d'envoyer le formulaire
    if (e.key !== 'Enter' || e.target.tagName !== 'INPUT') return;
    e.preventDefault();
    if (boot.status) return;
    if (e.target.closest('.cm-manual')) addManual();
    else if (e.target === search && results.length) list.querySelector('button').click();
  });
  form.addEventListener('submit', function (e) {
    if (boot.status) { e.preventDefault(); return; }
    if (typed() && !addManual()) { e.preventDefault(); return; }
    if (!people.length || people.length > boot.max) { e.preventDefault(); return; }
    $('[data-clients]').value = JSON.stringify(people.map(function (p) { return { name: p.name, phone: p.phone ? '+' + p.phone : '', email: p.email }; }));
    $('[data-submit]').setAttribute('aria-busy', 'true');
  });
  window.addEventListener('pageshow', function () { if (!boot.status) $('[data-submit]').removeAttribute('aria-busy'); });

  /* 4 bis. Statut WhatsApp. Téléphone : WhatsApp s'ouvre avec le texte, on choisit « Mon statut ». Ordinateur : WhatsApp Web
     ne reçoit pas de texte pour un statut, il est donc copié et il reste à le coller. ------------------------------- */
  var phone = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  function renderStatus() {
    var text = compose(), n = Array.from(text).length, bad = n > boot.statusMax || !fields.texte.value.trim();
    var go = $('[data-publish]'), len = $('[data-length]'), frame = $('[data-status-frame]');
    $('[data-preview]').textContent = text;
    frame.classList.toggle('is-long', n > 330);
    len.textContent = n > boot.statusMax ? 'Trop long : ' + n + ' caractères, ' + boot.statusMax + ' au maximum.' : n + ' / ' + boot.statusMax + ' caractères';
    len.classList.toggle('cm-error', n > boot.statusMax);
    go.setAttribute('aria-disabled', String(bad));
    go.href = phone ? 'https://wa.me/?text=' + encodeURIComponent(text) : 'https://web.whatsapp.com/';
  }
  function copyText(text) {
    return navigator.clipboard && navigator.clipboard.writeText ? navigator.clipboard.writeText(text) : Promise.reject(new Error('presse-papiers'));
  }
  function logStatus(text) {
    var body = new URLSearchParams({ op: 'status', occasion: current, texte: text, csrf_token: boot.csrf });
    fetch(boot.api, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true })
      .then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error); }); })
      .then(refresh).catch(function (err) { toast((err.message || 'Connexion perdue.') + ' Le statut n\'est pas noté dans l\'historique.', 'error'); });
  }
  if (boot.status) {
    $('[data-publish] span').textContent = phone ? 'Publier dans mon statut' : 'Copier et ouvrir WhatsApp Web';
    $('[data-help]').textContent = phone
      ? 'WhatsApp s\'ouvre avec le texte : choisissez « Mon statut », puis envoyez. Le texte est aussi copié, au cas où.'
      : 'Le texte est copié. Dans WhatsApp Web : Statut, +, Texte, puis collez (Ctrl + V). Depuis un téléphone, le texte est déjà écrit.';
    $('[data-publish]').addEventListener('click', function (e) {
      if (this.getAttribute('aria-disabled') === 'true') { e.preventDefault(); fields.texte.focus(); return; }
      var text = compose();
      copyText(text).then(function () { if (!phone) toast('Texte copié : collez-le dans votre statut.'); }, function () { if (!phone) toast('Copie impossible : sélectionnez le texte de l\'aperçu.', 'error'); });
      logStatus(text);
    });
    $('[data-copy-status]').addEventListener('click', function () {
      copyText(compose()).then(function () { toast('Texte copié'); }, function () { toast('Copie impossible sur cet appareil.', 'error'); });
    });
    if (navigator.share) {
      $('[data-share-status]').hidden = false;
      $('[data-share-status]').addEventListener('click', function () { navigator.share({ text: compose() }).catch(function () { /* partage annulé */ }); });
    }
  }

  /* 5. File d'envoi : le lien ouvre l'application, le message est noté envoyé, le client suivant s'affiche ----------- */
  function refresh() {
    return fetch(location.pathname + location.search, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
      var doc = new DOMParser().parseFromString(html, 'text/html');
      if (!doc.getElementById('historique')) { location.reload(); return; }
      ['envoi', 'historique'].forEach(function (id) { if (document.getElementById(id)) document.getElementById(id).replaceWith(document.importNode(doc.getElementById(id), true)); });
      if (!boot.status && document.getElementById('envoi').hidden) toast('Tous vos messages sont traités.');
    });
  }
  document.addEventListener('click', function (e) {
    var copy = e.target.closest('[data-copy-message]');
    if (copy) {
      navigator.clipboard.writeText(document.querySelector('[data-message-full]').textContent)
        .then(function () { toast('Message copié'); }, function () { toast('Copie impossible sur cet appareil.', 'error'); });
      return;
    }
    var b = e.target.closest('[data-send]');
    if (!b) return;
    if (b.dataset.busy) { e.preventDefault(); return; }
    b.dataset.busy = '1';
    var body = new URLSearchParams({ op: 'sent', id: b.dataset.send, channel: b.dataset.channel, csrf_token: boot.csrf });
    fetch(boot.api, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true })
      .then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error); }); })
      .then(refresh)
      .catch(function (err) { delete b.dataset.busy; toast((err.message || 'Connexion perdue') + ' Ce message reste dans la file.', 'error'); });
  });

  choose(boot.first, true);
})();
