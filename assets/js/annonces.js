/**
 * Annonces & Vœux Clients (dashboard/annonces.php) — éditeur, aperçus, copies, exports, statuts, historique.
 *
 * 1. État et brouillon local   4. Studio et exports     7. Rendu général
 * 2. Textes et variables       5. Statuts et planification
 * 3. Aperçus et copies         6. Historique
 *
 * L'état enregistré vient du serveur (annonces-api.php). Entre deux enregistrements, la saisie est gardée sur
 * l'appareil (localStorage) : une page fermée par erreur ou une session expirée ne fait rien perdre.
 */
(function () {
  'use strict';

  var bootEl = document.getElementById('an-boot');
  if (!bootEl || !window.GTCStudio) return;
  var B = JSON.parse(bootEl.textContent), Studio = window.GTCStudio;
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var clone = function (o) { return JSON.parse(JSON.stringify(o)); };
  var toast = function (m, t) { if (window.gtcToast) window.gtcToast(m, t || 'success'); };

  /* ---------- 1. État et brouillon local ---------- */
  var KEY = 'gtc.annonces.voeux-2027.' + B.user;
  var state = B.state;             // dernier état connu du serveur
  var data = clone(state.data);    // contenu en cours de modification
  var option = 'institutionnelle';
  var preview = { institutionnelle: 'mail', courte: 'bulle', chaleureuse: 'carre' };
  var busy = false;

  var isDirty = function () { return JSON.stringify(data) !== JSON.stringify(state.data); };
  function store(value) {
    try { if (value) localStorage.setItem(KEY, JSON.stringify(value)); else localStorage.removeItem(KEY); } catch (e) { /* stockage indisponible */ }
  }
  function setImage(url) { if (url) Studio.setSources({ perso: url }); }

  Studio.setSources(B.posters);
  window.GTCModeles.setup({ poster: B.posters.portrait, fonts: B.fonts, messages: B.messages });
  setImage(state.image);
  try {
    var local = JSON.parse(localStorage.getItem(KEY) || 'null');
    if (local && local.version === state.version && JSON.stringify(local.data) !== JSON.stringify(data)) {
      data = local.data;
      data.visuel = Object.assign(clone(state.data.visuel), data.visuel);   // réglages ajoutés depuis ce brouillon
      setImage(local.image);
      $('[data-draft-notice]').hidden = false;
    } else if (local) {
      store(null);
      if (local.version !== state.version) toast('L\'annonce a été modifiée depuis : votre brouillon local, plus ancien, n\'a pas été repris.', 'info');
    }
  } catch (e) { /* brouillon illisible : ignoré */ }
  var image = state.image;

  function api(op, fields) {
    var body = new FormData();
    body.append('op', op);
    body.append('csrf_token', B.csrf);
    Object.keys(fields || {}).forEach(function (k) { body.append(k, fields[k]); });
    return fetch(B.api, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) {
      return r.json().catch(function () { throw new Error('Réponse illisible du serveur. Réessayez.'); }).then(function (j) {
        if (!r.ok) throw new Error(j.error || 'Action refusée.');
        return j;
      });
    }, function () { throw new Error('Connexion impossible. Vos textes restent gardés sur cet appareil.'); });
  }
  function fail(e) { toast(e.message, 'error'); }

  function save() {
    if (!isDirty()) return Promise.resolve();
    var sent = JSON.stringify(data);
    return api('save', { data: sent, version: state.version }).then(function (j) {
      state = j.state;
      if (JSON.stringify(data) === sent) data = clone(state.data);   // sinon : saisie continuée pendant l'envoi
      store(isDirty() ? { version: state.version, data: data, image: image } : null);
      $('[data-draft-notice]').hidden = true;
      renderAll(false);
    });
  }

  /** Une seule action serveur à la fois ; le bouton est désactivé pendant l'envoi. */
  function run(button, task) {
    if (busy) return;
    busy = true;
    if (button) button.setAttribute('aria-busy', 'true');
    renderSaved();
    Promise.resolve().then(task).catch(fail).then(function () {
      busy = false;
      if (button) button.removeAttribute('aria-busy');
      renderSaved();
      renderStatus();
    });
  }
  function log(action, details) {
    api('log', { action: action, details: details }).then(function (j) {
      state.journal = j.state.journal;
      renderHistory();
    }).catch(function () { /* la copie ou l'export a réussi : le journal n'interrompt pas le travail */ });
  }

  /* ---------- 2. Textes et variables ---------- */
  var LABELS = { institutionnelle: 'texte institutionnel', courte: 'texte court', chaleureuse: 'texte chaleureux' };
  var LIMITS = {
    institutionnelle: [['LinkedIn', 3000]],
    courte: [['WhatsApp', 4096], ['Statut WhatsApp', 700], ['X', 280]],
    chaleureuse: [['Instagram', 2200], ['Facebook', 63206]]
  };
  var corps = $('[data-corps]'), objet = $('[data-objet]');

  function values() {
    return { annee: data.vars.annee, signature: data.vars.signature, entreprise: B.company, site: B.site, telephone: B.phone };
  }
  function fill(text) {
    var v = values();
    return text.replace(/\{\{\s*([a-z]+)\s*\}\}/gi, function (all, k) { k = k.toLowerCase(); return k in v ? v[k] : all; })
      .replace(/\{\{\s*([^{}]*?)\s*\}\}/g, '$1');   // « {{GTC}} » : aucune variable de ce nom, les accolades ne partent jamais
  }
  function tagLine() {
    var c = data.textes.chaleureuse;
    return c.tagsOn ? c.tags.filter(function (t) { return t.on; }).map(function (t) { return fill(t.t); }).join(' ') : '';
  }
  function finalText(o) {
    var t = fill(data.textes[o].corps).trim(), tags = o === 'chaleureuse' ? tagLine() : '';
    return tags ? t + '\n\n' + tags : t;
  }
  /** Longueur selon X : un lien compte 23, les caractères hors alphabets courants comptent double. */
  function xLength(t) {
    var n = 0;
    t = t.replace(/(https?:\/\/\S+|\b[a-z0-9-]+(\.[a-z0-9-]+)*\.(com|net|org|cm|fr)\b\S*)/gi, function () { n += 23; return ''; });
    Array.from(t).forEach(function (c) {
      var p = c.codePointAt(0);
      n += p <= 4351 || (p >= 8192 && p <= 8205) || (p >= 8208 && p <= 8223) || (p >= 8242 && p <= 8247) ? 1 : 2;
    });
    return n;
  }
  function renderCounts() {
    var box = $('[data-counts]'), text = finalText(option);
    box.textContent = '';
    LIMITS[option].forEach(function (l) {
      var n = l[0] === 'X' ? xLength(text) : Array.from(text).length, over = n > l[1];
      var el = document.createElement('span');
      el.className = 'an-count' + (over ? ' is-over' : '');
      el.textContent = l[0] + ' : ' + n.toLocaleString('fr-FR') + ' / ' + l[1].toLocaleString('fr-FR') + (over ? ' (trop long de ' + (n - l[1]) + ')' : '');
      box.appendChild(el);
    });
    var raw = data.textes[option].corps + (option === 'institutionnelle' ? ' ' + data.textes.institutionnelle.objet : '');
    var warn = [], known = values(), unknown = (raw.match(/\{\{[^{}]*\}\}/g) || []).filter(function (t) { return !(t.slice(2, -2).trim().toLowerCase() in known); });
    if (unknown.length) warn.push('Variable inconnue : ' + unknown.join(', ') + '. Le texte partira sans les accolades.');
    if (!/^\d{4}$/.test(data.vars.annee)) warn.push('L\'année doit avoir 4 chiffres.');
    if (option === 'chaleureuse' && tagLine().split(' ').filter(function (t) { return t[0] === '#'; }).length > 5) warn.push('Plus de 5 hashtags : gardez les plus utiles pour Instagram.');
    var w = $('[data-warn]');
    w.hidden = !warn.length;
    w.textContent = warn.join(' ');
  }
  function renderTags() {
    var list = $('[data-tags]'), c = data.textes.chaleureuse;
    list.textContent = '';
    c.tags.forEach(function (t, i) {
      var chip = document.createElement('span'), on = document.createElement('button'), del = document.createElement('button');
      chip.className = 'an-tag';
      on.type = del.type = 'button';
      on.textContent = fill(t.t);
      on.setAttribute('aria-pressed', String(t.on));
      on.addEventListener('click', function () { t.on = !t.on; changed(); renderTags(); $$('[data-tags] [aria-pressed]')[i].focus(); });
      del.className = 'an-tag__del';
      del.setAttribute('aria-label', 'Retirer ' + fill(t.t));
      del.innerHTML = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
      del.addEventListener('click', function () { c.tags.splice(i, 1); changed(); renderTags(); $('[data-tag-input]').focus(); });
      chip.append(on, del);
      list.appendChild(chip);
    });
    $('[data-tags-on]').checked = c.tagsOn;
  }
  function addTag() {
    var input = $('[data-tag-input]'), v = input.value.trim().replace(/\s+/g, '');
    if (!v) return;
    if (!/^[#@]/.test(v)) v = '#' + v;
    if (!/^[#@][\p{L}\p{N}_.{}]+$/u.test(v)) return toast('Lettres, chiffres et « _ » seulement.', 'error');
    var tags = data.textes.chaleureuse.tags;
    if (tags.some(function (t) { return t.t.toLowerCase() === v.toLowerCase(); })) return toast('Déjà dans la liste.', 'info');
    if (tags.length >= 30) return toast('30 hashtags et mentions au maximum.', 'error');
    tags.push({ t: v, on: true });
    input.value = '';
    changed();
    renderTags();
  }

  corps.addEventListener('input', function () { data.textes[option].corps = corps.value; changed(); });
  objet.addEventListener('input', function () { data.textes.institutionnelle.objet = objet.value; changed(); });
  $$('[data-varval]').forEach(function (el) {
    el.addEventListener('input', function () { data.vars[el.dataset.varval] = el.value; changed(); renderTags(); });
  });
  var lastField = corps;
  [corps, objet].forEach(function (f) { f.addEventListener('focus', function () { lastField = f; }); });
  $$('[data-var]').forEach(function (b) {
    b.addEventListener('click', function () {
      var f = option === 'institutionnelle' ? lastField : corps, tag = '{{' + b.dataset.var + '}}';
      f.focus();
      f.setRangeText(tag, f.selectionStart, f.selectionEnd, 'end');
      f.dispatchEvent(new Event('input', { bubbles: true }));
    });
  });
  $('[data-tags-on]').addEventListener('change', function (e) { data.textes.chaleureuse.tagsOn = e.target.checked; changed(); });
  $('[data-tag-add]').addEventListener('click', addTag);
  $('[data-tag-input]').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); addTag(); } });
  $('[data-reset]').addEventListener('click', function () {
    var what = state.defaultsApproved ? 'la dernière version approuvée par la Direction' : 'le texte d\'origine de la campagne';
    if (!window.confirm('Remplacer le ' + LABELS[option] + ' par ' + what + ' ?')) return;
    data.textes[option] = clone(state.defaults.textes[option]);
    changed();
    renderEditor();
    toast('Texte rétabli.');
  });

  /* ---------- 3. Aperçus et copies ---------- */
  function esc(s) { return s.replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }
  function paragraphs(text, style) {
    return text.split(/\n{2,}/).map(function (p) { return '<p' + (style ? ' style="' + style + '"' : '') + '>' + esc(p).replace(/\n/g, '<br>') + '</p>'; }).join('\n');
  }
  function renderPreview() {
    var text = finalText(option), pv = preview[option];
    $$('[data-pv]').forEach(function (el) { el.hidden = el.dataset.pv.split(' ').indexOf(pv) === -1; });
    $('[data-stage]').dataset.view = pv;
    $$('[data-out=text]').forEach(function (el) { el.textContent = text; });
    $('[data-out=objet]').textContent = fill(data.textes.institutionnelle.objet) || '(sans objet)';
    $('[data-out=html]').innerHTML = paragraphs(text);
    var d = state.plan.date;
    $$('[data-pv-time]').forEach(function (el) { el.textContent = d ? d.slice(11) : ''; });
    $('[data-pv-when]').textContent = d ? longDate(d) : '';
    drawVisible();
    renderSend();
  }
  var frame = 0;
  function drawVisible() {
    cancelAnimationFrame(frame);
    frame = requestAnimationFrame(function () {
      var social = $('[data-visuel-social]');
      social.dataset.visuel = preview[option] === 'linkedin' ? 'banniere' : preview.chaleureuse;
      $$('canvas[data-visuel]').concat($('[data-studio]')).forEach(function (c) {
        var w = c.clientWidth;
        if (!w) return;   // aperçu masqué
        var f = c.dataset.visuel || data.visuel.ratio;
        Studio.draw(c, data.visuel, f, Math.min(1600, w * Math.max(2, window.devicePixelRatio || 1))).catch(fail);
      });
    });
  }
  function download(blob, name) {
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(function () { URL.revokeObjectURL(a.href); }, 10000);
  }
  function plainCopy(text) {
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
    var t = document.createElement('textarea');
    t.value = text;
    t.style.cssText = 'position:fixed;opacity:0';
    document.body.appendChild(t);
    t.select();
    var ok = document.execCommand('copy');
    t.remove();
    return ok ? Promise.resolve() : Promise.reject();
  }
  $$('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var rich = b.dataset.copy === 'rich';
      (rich ? copyEmail() : plainCopy(finalText(option))).then(function () {
        if (rich) { toast('Newsletter copiée. Collez-la dans votre e-mail (Ctrl + V).'); log('copy', 'newsletter mise en page'); return; }
        toast('Texte copié.');
        log('copy', LABELS[option]);
      }, function () { toast(rich ? 'Copie refusée par le navigateur : utilisez « E-mail HTML ».' : 'Copie refusée par le navigateur : sélectionnez le texte à la main.', 'error'); });
    });
  });

  /** Newsletter : tableaux et styles en ligne (Gmail, Outlook), image hébergée sur le site. */
  function emailImage() {
    var v = data.visuel;
    return B.siteUrl + (v.source === 'valide' ? '/assets/img/annonces/voeux-2027-banniere.png'
      : v.source === 'original' ? '/assets/img/annonces/voeux-2027-original.jpg' : '/image.php?d=annonces&f=' + encodeURIComponent(v.fichier));
  }
  function emailTable() {
    var font = 'font-family:Arial,Helvetica,sans-serif;';
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F3F4F6;"><tr><td align="center" style="padding:24px 12px;">\n'
      + '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#FFFFFF;">\n'
      + '<tr><td><img src="' + esc(emailImage()) + '" width="600" alt="Bonne année ' + esc(data.vars.annee) + ' — ' + esc(B.company) + '" style="display:block;width:100%;height:auto;border:0;"></td></tr>\n'
      + '<tr><td align="left" style="padding:28px 32px 12px;">\n' + paragraphs(finalText('institutionnelle'), 'margin:0 0 16px;' + font + 'font-size:16px;line-height:1.6;color:#26303C;') + '\n</td></tr>\n'
      + '<tr><td align="left" style="padding:16px 32px 28px;border-top:1px solid #E5E7EB;' + font + 'font-size:12px;line-height:1.6;color:#5F6C80;">' + esc(B.company) + '<br>' + esc(B.address) + '<br>' + esc(B.phone)
      + ' · <a href="' + esc(B.siteUrl) + '" style="color:#0051A5;">' + esc(B.site) + '</a></td></tr>\n</table>\n</td></tr></table>';
  }
  function emailHtml() {
    return '<!DOCTYPE html>\n<html lang="fr">\n<head>\n<meta charset="UTF-8">\n<meta name="viewport" content="width=device-width, initial-scale=1">\n<title>' + esc(fill(data.textes.institutionnelle.objet)) + '</title>\n</head>\n'
      + '<body style="margin:0;padding:0;background:#F3F4F6;">\n' + emailTable() + '\n</body>\n</html>\n';
  }
  /** Newsletter dans le presse-papiers : collée dans Gmail ou Outlook, elle garde sa présentation. */
  function copyEmail() {
    if (!window.ClipboardItem || !navigator.clipboard || !navigator.clipboard.write) return Promise.reject();
    var probe = new Image();
    probe.onerror = function () { toast('L\'image de l\'e-mail n\'est pas encore en ligne sur ' + B.site + ' : elle n\'apparaîtra pas chez vos clients.', 'error'); };
    probe.src = emailImage();
    return navigator.clipboard.write([new ClipboardItem({
      'text/html': new Blob([emailTable()], { type: 'text/html' }), 'text/plain': new Blob([finalText('institutionnelle')], { type: 'text/plain' })
    })]);
  }
  $('[data-email-html]').addEventListener('click', function () {
    download(new Blob([emailHtml()], { type: 'text/html;charset=utf-8' }), 'gtc-voeux-' + data.vars.annee + '-newsletter.html');
    toast('E-mail HTML téléchargé.');
    log('export', 'e-mail HTML');
  });

  /* ---------- 4. Studio et exports ---------- */
  /* Flyer préparé d'avance : la copie et le partage doivent partir dès le clic (exigence des navigateurs). */
  var shareImage = null, shareKey = '', shareTimer = 0;
  function prepareShare() {
    var format = CHANNELS[channel].format, v = clone(data.visuel), key = JSON.stringify([format, v, image]);
    if (key === shareKey) return;
    shareKey = key;
    shareImage = null;
    clearTimeout(shareTimer);
    shareTimer = setTimeout(function () {
      Studio.blob(v, format, 1).then(function (b) {
        if (key !== shareKey) return;
        shareImage = { blob: b, name: fileName(format, 1) };
        var img = $('[data-send-preview]');
        if (img.src) URL.revokeObjectURL(img.src);
        img.src = URL.createObjectURL(b);
      }).catch(function () { shareKey = ''; });
    }, 250);
  }
  function readyImage() {
    if (!shareImage) { prepareShare(); toast('Le flyer se prépare : réessayez dans une seconde.', 'info'); }
    return shareImage;
  }
  function fileName(format, scale) {
    var f = Studio.FORMATS[format];
    var v = data.visuel, model = v.source === 'valide' && v.modele !== 'classique' ? '-' + v.modele : '';
    var motif = v.message === 'perso' ? v.motif : (B.messages[v.message] || {}).motif;   // vœux : l'année ; autre événement : son nom
    var event = v.source !== 'valide' || !motif || motif === 'annee' ? 'voeux' + (v.source === 'valide' && !window.GTCModeles.showsYear(v) ? '' : '-' + (v.source === 'valide' ? v.annee : data.vars.annee)) : v.message === 'perso' ? 'flyer' : v.message;
    return 'gtc-' + event + model + '-' + format + '-' + f.w * scale + 'x' + f.h * scale + (data.visuel.filigrane !== 'aucun' ? '-apercu' : '') + '.png';
  }
  function exportFormats(formats) {
    var scale = +$('[data-scale]').value, v = clone(data.visuel);
    return formats.reduce(function (p, f) {
      return p.then(function () { return Studio.blob(v, f, scale); }).then(function (b) {
        download(b, fileName(f, scale));
        return new Promise(function (r) { setTimeout(r, formats.length > 1 ? 400 : 0); });
      });
    }, Promise.resolve()).then(function () {
      toast(formats.length > 1 ? formats.length + ' images téléchargées.' : 'Image téléchargée.');
      log('export', 'PNG ' + formats.map(function (f) { return Studio.FORMATS[f].label; }).join(', ') + ' × ' + scale + (v.filigrane !== 'aucun' ? ', avec filigrane' : ''));
    });
  }
  $('[data-export]').addEventListener('click', function (e) { run(e.currentTarget, function () { return exportFormats([data.visuel.ratio]); }); });
  $('[data-export-all]').addEventListener('click', function (e) { run(e.currentTarget, function () { return exportFormats(Object.keys(Studio.FORMATS)); }); });

  /* Partage : uniquement le flyer (image), jamais de texte.
     Téléphone : le menu de partage reçoit l'image. Ordinateur : un site ne peut pas déposer une image dans une autre
     application, elle est donc copiée (téléchargée pour Instagram) et le réseau s'ouvre : il reste à coller. */
  var CHANNELS = {
    whatsapp:  { name: 'WhatsApp',  format: 'portrait', url: 'https://web.whatsapp.com/', help: 'WhatsApp s\'ouvre : choisissez le client, collez le flyer (Ctrl + V), puis envoyez.' },
    facebook:  { name: 'Facebook',  format: 'carre',    url: B.pages.facebook || 'https://www.facebook.com/', help: 'Facebook s\'ouvre : créez une publication, collez le flyer (Ctrl + V), puis publiez.' },
    instagram: { name: 'Instagram', format: 'portrait', url: 'https://www.instagram.com/', file: true, help: 'Le flyer est téléchargé et Instagram s\'ouvre : cliquez sur « Créer », puis choisissez-le.' },
    linkedin:  { name: 'LinkedIn',  format: 'banniere', url: 'https://www.linkedin.com/feed/', help: 'LinkedIn s\'ouvre : commencez un post, collez le flyer (Ctrl + V), puis publiez.' },
    x:         { name: 'X',         format: 'large',    url: 'https://x.com/compose/post', help: 'X s\'ouvre : collez le flyer (Ctrl + V), puis postez.' },
    gmail:     { name: 'Gmail',     format: 'portrait', url: 'https://mail.google.com/mail/?view=cm&fs=1', help: 'Gmail s\'ouvre : collez le flyer dans le message (Ctrl + V). Mettez les clients en Cci pour ne pas montrer leurs adresses.' }
  };
  var channel = 'whatsapp', canShare = false;
  try { canShare = window.matchMedia('(pointer: coarse)').matches && !!(navigator.canShare && navigator.canShare({ files: [new File([''], 'a.png', { type: 'image/png' })] })); } catch (e) { /* partage de fichiers indisponible */ }

  function renderSend() {
    var c = CHANNELS[channel];
    $$('[data-channel]').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.channel === channel)); });
    press('send', c.format);
    $('[data-send-logo]').replaceChildren($('[data-channel=' + channel + '] svg').cloneNode(true));
    $('[data-send-label]').textContent = 'Partager sur ' + c.name;
    $('[data-send-help]').textContent = canShare ? 'Choisissez ' + c.name + ' dans la liste : seul le flyer est envoyé.' : c.help;
    prepareShare();
  }
  $$('[data-channel]').forEach(function (b) { b.addEventListener('click', function () { channel = b.dataset.channel; renderSend(); }); });

  $('[data-send-share]').addEventListener('click', function () {
    var img = readyImage(), c = CHANNELS[channel], what = 'flyer ' + Studio.FORMATS[c.format].label + ', ' + c.name;
    if (!img) return;
    if (canShare) {
      navigator.share({ files: [new File([img.blob], img.name, { type: 'image/png' })] }).then(function () { log('share', what); }, function (e) {
        if (e.name !== 'AbortError') fail(new Error('Partage impossible : téléchargez le flyer, puis joignez-le dans ' + c.name + '.'));
      });
      return;
    }
    function go(message) {
      var w = window.open(c.url, '_blank');
      if (w) w.opener = null;
      toast(message + (w ? '' : ' Ouvrez ' + c.name + ' vous-même : le navigateur a bloqué la fenêtre.'), 'info');
      log('share', what);
    }
    function asFile() { download(img.blob, img.name); go('Flyer téléchargé. Joignez-le dans ' + c.name + '.'); }
    if (c.file || !window.ClipboardItem || !navigator.clipboard || !navigator.clipboard.write) return asFile();
    navigator.clipboard.write([new ClipboardItem({ 'image/png': img.blob })]).then(function () { go('Flyer copié. Collez-le dans ' + c.name + ' (Ctrl + V).'); }, asFile);
  });
  $('[data-send-download]').addEventListener('click', function () {
    var img = readyImage();
    if (!img) return;
    download(img.blob, img.name);
    toast('Flyer téléchargé.');
    log('export', 'flyer ' + Studio.FORMATS[CHANNELS[channel].format].label);
  });

  $('[data-file]').addEventListener('change', function (e) {
    var file = e.target.files[0];
    e.target.value = '';
    if (!file) return;
    if (!/^image\/(png|jpeg)$/.test(file.type)) return toast('Choisissez une image JPG ou PNG.', 'error');
    if (file.size > 8 * 1024 * 1024) return toast('L\'image est trop lourde (8 Mo au maximum).', 'error');
    run(null, function () {
      $('[data-upload-label]').textContent = 'Envoi en cours…';
      return api('upload', { image: file }).then(function (j) {
        image = j.image;
        setImage(image);
        data.visuel.fichier = j.file;
        data.visuel.nom = file.name.slice(0, 120);
        data.visuel.source = 'perso';
        changed();
        toast('Image prête. Enregistrez pour la garder.');
      }).finally(renderStudio);
    });
  });
  /* Modèle et message du flyer : les choisir revient au « Modèle GTC » si une autre image était affichée. */
  function choose(k, value) { data.visuel[k] = value; data.visuel.source = 'valide'; wantUpload = false; changed(); renderStudio(); }
  $$('[data-modele]').forEach(function (b) { b.addEventListener('click', function () { choose('modele', b.dataset.modele); }); });
  $$('[data-message]').forEach(function (b) {
    b.addEventListener('click', function () {
      choose('message', b.dataset.message);
      if (b.dataset.message === 'perso' && !data.visuel.texte) $('#an-texte').focus();
    });
  });
  /* Groupes de messages : on ouvre celui du message choisi. */
  function groupOf(key) { return (B.messages[key] || { groupe: 'perso' }).groupe; }
  function showGroup(name) {
    press('groupe', name);
    $$('[data-message]').forEach(function (b) { b.hidden = b.dataset.groupe !== name; });
  }
  /* « Modifier ce message » : le message choisi devient le point de départ de « Mon message ». */
  $('[data-own-copy] button').addEventListener('click', function () {
    var v = data.visuel, m = B.messages[v.message] && window.GTCModeles.message(v);
    if (!m) return;
    if (v.texte && !Object.keys(B.messages).some(function (k) { return B.messages[k].texte === v.texte.replace(/20[2-9]\d/g, '2027') || B.messages[k].annuel === v.texte; })
      && !window.confirm('Remplacer le texte que vous aviez écrit dans « Mon message » ?')) return;
    v.titre = m.titre;
    v.texte = m.texte;
    v.signe = m.signature;
    v.motif = B.messages[v.message].motif;
    choose('message', 'perso');
    $('#an-texte').focus();
  });
  $$('[data-own-field]').forEach(function (f) { f.addEventListener('input', function () { choose(f.dataset.ownField, f.value); }); });

  /* Année affichée : appliquée dès qu'elle est complète ; une saisie incomplète est annulée en quittant le champ. */
  var yearInput = $('[data-annee]');
  yearInput.addEventListener('input', function () { if (/^20[2-9]\d$/.test(yearInput.value)) choose('annee', yearInput.value); });
  yearInput.addEventListener('change', function () {
    if (yearInput.value === data.visuel.annee) return;
    yearInput.value = data.visuel.annee;
    toast('Choisissez une année entre 2020 et 2099.', 'error');
  });
  $('[data-sans-annee]').addEventListener('change', function (e) { choose('sansAnnee', e.target.checked); });

  /** Vignettes des modèles, avec le message choisi (redessinées seulement quand il change). */
  var thumbKey = '', thumbTimer = 0, openFor = '';
  function renderModels() {
    var v = data.visuel, on = v.source === 'valide' && !wantUpload;
    $$('[data-modele]').forEach(function (b) { b.setAttribute('aria-pressed', String(on && b.dataset.modele === v.modele)); });
    $$('[data-message]').forEach(function (b) { b.setAttribute('aria-pressed', String(on && b.dataset.message === v.message)); });
    $('[data-own]').hidden = !(on && v.message === 'perso');
    $('[data-own-copy]').hidden = !(on && v.message !== 'perso');
    if (openFor !== v.message) { openFor = v.message; showGroup(groupOf(v.message)); }
    $$('[data-own-field]').forEach(function (f) { if (f.value !== v[f.dataset.ownField]) f.value = v[f.dataset.ownField]; });
    $('[data-sans-annee]').checked = yearInput.disabled = v.sansAnnee;
    $('[data-annee-texte]').textContent = v.annee;
    if (yearInput !== document.activeElement) yearInput.value = v.annee;
    $$('[data-message-text]').forEach(function (s) {   // le texte montré est celui du flyer : avec ou sans année
      var m = window.GTCModeles.message({ modele: v.modele, sansAnnee: v.sansAnnee, annee: v.annee, message: s.parentNode.dataset.message });
      s.textContent = m.titre + '. ' + m.texte;
    });
    $('[data-campaign]').textContent = v.source !== 'valide' ? 'Annonces et vœux' : v.message === 'perso' ? v.titre || 'Mon message' : B.messages[v.message].motif !== 'annee' ? B.messages[v.message].nom
      : 'Bonne année' + (window.GTCModeles.showsYear(v) ? ' ' + v.annee : '');
    var key = JSON.stringify([v.sansAnnee, v.annee, v.message, v.message === 'perso' ? [v.titre, v.texte, v.signe, v.motif] : 0]);
    if (key === thumbKey) return;
    thumbKey = key;
    clearTimeout(thumbTimer);
    thumbTimer = setTimeout(function () {
      $$('[data-modele]').forEach(function (b) {
        Studio.draw($('canvas', b), { source: 'valide', ajust: 'contain', marge: 0, cadre: false, filigrane: 'aucun', modele: b.dataset.modele, message: v.message, titre: v.titre, texte: v.texte, signe: v.signe, motif: v.motif, sansAnnee: v.sansAnnee, annee: v.annee }, 'portrait', 330).catch(fail);
      });
    }, 150);
  }
  function setVisuel(k, v) { data.visuel[k] = v; changed(); renderStudio(); }
  $('[data-marge]').addEventListener('input', function (e) { setVisuel('marge', +e.target.value); });
  $('[data-cadre]').addEventListener('change', function (e) { setVisuel('cadre', e.target.checked); });
  $$('[data-decor]').forEach(function (c) { c.addEventListener('change', function () { setVisuel(c.dataset.decor, c.checked); }); });
  $('[data-filigrane]').addEventListener('change', function (e) { setVisuel('filigrane', e.target.value); });
  $('[data-scale]').addEventListener('change', renderStudio);

  function press(name, value) {
    $$('[data-seg="' + name + '"] button').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.value === value)); });
  }
  var wantUpload = false;
  function renderStudio() {
    var v = data.visuel, scale = +$('[data-scale]').value, f = Studio.FORMATS[v.ratio], size = $('[data-studio-size]');
    renderModels();
    press('ratio', v.ratio);
    press('source', wantUpload ? 'perso' : v.source);
    press('ajust', v.ajust);
    $('[data-studio]').style.aspectRatio = f.w + ' / ' + f.h;
    $('[data-studio]').dataset.ratio = v.ratio;
    $('[data-upload]').hidden = !(wantUpload || v.source === 'perso');
    $('[data-ajust]').hidden = v.source === 'valide';
    $('[data-upload-label]').textContent = v.fichier ? 'Remplacer l\'image' : 'Choisir une image';
    $('[data-source-hint]').textContent = (v.source === 'valide' ? 'Modèle et message choisis plus haut, nets à toute taille.'
      : v.source === 'original' ? 'Image reçue, 763 × 1080 pixels.' : v.nom)
      + (v.source === 'original' && v.annee !== B.posterYear ? ' Attention : cette affiche porte l\'année ' + B.posterYear + '.' : '');
    $('[data-marge]').value = v.marge;
    $('[data-marge-out]').textContent = v.marge + ' %';
    $('[data-cadre]').checked = v.cadre;
    $$('[data-decor]').forEach(function (c) { c.checked = !!v[c.dataset.decor]; });
    $('[data-filigrane]').value = v.filigrane;
    $('[data-filigrane-hint]').textContent = v.filigrane !== 'aucun' ? 'Le filigrane apparaît aussi sur les images exportées.'
      : state.status === 'draft' || state.status === 'pending' ? 'Annonce non approuvée : ajoutez un filigrane si vous faites circuler l\'image.' : '';
    var base = 'Export : ' + f.w * scale + ' × ' + f.h * scale + ' pixels';
    size.textContent = base;
    Studio.upscale(v, v.ratio, scale).then(function (s) {
      if (s > 1.3) size.textContent = base + '. L\'image sera agrandie ' + s.toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' fois : elle peut paraître floue.';
    }).catch(function () { /* signalé par le dessin */ });
    drawVisible();
  }

  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-seg] button');
    if (!b) return;
    var name = b.parentNode.dataset.seg, value = b.dataset.value;
    if (name.indexOf('pv-') === 0) { preview[name.slice(3)] = value; press(name, value); renderPreview(); return; }
    if (name === 'send') { CHANNELS[channel].format = value; renderSend(); return; }
    if (name === 'groupe') { showGroup(value); return; }
    if (name === 'histo') { press(name, value); $('[data-journal]').hidden = value !== 'journal'; $('[data-versions]').hidden = value !== 'versions'; return; }
    if (name === 'source') {
      wantUpload = value === 'perso' && !data.visuel.fichier;
      if (wantUpload) { renderStudio(); $('[data-file]').click(); return; }
    }
    setVisuel(name, value);
  });

  /* ---------- 5. Statuts et planification ---------- */
  var ORDER = ['draft', 'pending', 'approved', 'published'];
  var NEXT = {
    draft: [['pending', 'Soumettre à la Direction', 'primary']],
    pending: [['approved', 'Approuver', 'primary', true], ['draft', 'Renvoyer en brouillon', 'ghost']],
    approved: [['published', 'Marquer comme publié', 'primary'], ['draft', 'Remettre en brouillon', 'ghost']],
    published: [['draft', 'Rouvrir en brouillon', 'ghost', true]]
  };
  function longDate(v) {
    var s = new Date(v + ':00Z').toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
    return s + ' à ' + v.slice(11);
  }
  function shortDate(v) { return v ? v.slice(8, 10) + '/' + v.slice(5, 7) + '/' + v.slice(0, 4) + ' ' + v.slice(11) : ''; }
  function ready() { return !!state.plan.date && Object.keys(B.checklist).every(function (k) { return state.plan.checks[k]; }); }

  function renderSaved() {
    var dirty = isDirty(), b = $('[data-save]');
    b.disabled = !dirty || busy;
    $('[data-saved]').textContent = dirty ? 'Modifications non enregistrées' + (state.status !== 'draft' && substance(data) !== substance(state.data) ? ' : enregistrer remettra l\'annonce en brouillon' : '')
      : state.updated.by ? 'Enregistré par ' + state.updated.by + ' le ' + shortDate(state.updated.at) : 'Contenu initial de la campagne';
  }
  function substance(d) { d = clone(d); delete d.visuel.ratio; delete d.visuel.filigrane; return JSON.stringify(d); }

  function renderStatus() {
    var s = B.statuses[state.status], badge = $('[data-status-badge]'), at = ORDER.indexOf(state.status), box = $('[data-status-actions]');
    badge.className = 'badge badge--' + s.tone;
    badge.textContent = s.label;
    $$('[data-step]').forEach(function (li, i) {
      li.className = i < at || state.status === 'published' ? 'is-done' : i === at ? 'is-current' : '';
      if (i === at) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
    });
    box.textContent = '';
    NEXT[state.status].forEach(function (n) {
      if (n[3] && !B.admin) return;
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn--' + n[2];
      b.textContent = n[1];
      b.disabled = busy;
      b.addEventListener('click', function () { changeStatus(n[0], b); });
      box.appendChild(b);
    });
    if (state.status === 'pending' && !B.admin) {
      var p = document.createElement('span');
      p.className = 'cell-sub';
      p.textContent = 'La Direction doit approuver.';
      box.prepend(p);
    }
  }
  function changeStatus(to, button) {
    if (isDirty() && to !== 'pending') return toast('Enregistrez d\'abord vos modifications.', 'error');
    if (to === 'published' && !ready()) {
      $('#an-plan').scrollIntoView({ block: 'start' });
      return toast('Terminez la liste de contrôle avant de publier.', 'error');
    }
    if (to === 'published' && !window.confirm('L\'annonce est-elle en ligne sur vos réseaux ? Elle sera marquée comme publiée.')) return;
    run(button, function () {
      return save().then(function () { return api('status', { to: to, version: state.version }); }).then(function (j) {
        state = j.state;
        data = clone(state.data);
        store(null);
        renderAll(true);
        toast('Statut : ' + B.statuses[state.status].label + '.');
      });
    });
  }

  function renderPlan() {
    var d = state.plan.date, when = $('[data-when]');
    $('[data-date]').value = d;
    $$('[data-check]').forEach(function (c) { c.checked = !!state.plan.checks[c.dataset.check]; });
    var auto = { approved: state.status === 'approved' || state.status === 'published', date: !!d };
    $$('[data-auto]').forEach(function (p) {
      var ok = auto[p.dataset.auto];
      p.classList.toggle('is-ok', ok);
      $('[data-auto-text]', p).textContent = ok ? '(fait)' : '(à faire)';
    });
    if (!d) { when.textContent = 'Aucune date choisie.'; return; }
    var t = Date.parse(d + ':00+01:00'), min = Math.round((t - Date.now()) / 60000), abs = Math.abs(min);
    var delay = abs < 60 ? abs + ' min' : abs < 2880 ? Math.floor(abs / 60) + ' h ' + String(abs % 60).padStart(2, '0') : Math.floor(abs / 1440) + ' jours';
    var here = new Date(t), text = longDate(d) + (state.status === 'published' ? '' : min >= 0 ? ', dans ' + delay : ', dépassée depuis ' + delay) + '.';
    if (here.getTimezoneOffset() !== -60) text += ' Sur votre appareil : ' + here.toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' }) + '.';
    when.textContent = text;
    when.classList.toggle('field__error', min < 0 && state.status !== 'published');
  }
  var planQueue = Promise.resolve();
  function savePlan(change) {
    change(state.plan);
    renderPlan();
    var plan = JSON.stringify(state.plan);
    planQueue = planQueue.then(function () { return api('plan', { plan: plan }); }).then(function (j) {
      state.journal = j.state.journal;
      renderHistory();
      renderPreview();
    }).catch(fail);
  }
  $('[data-date]').addEventListener('change', function (e) { savePlan(function (p) { p.date = e.target.value; }); });
  $$('[data-preset]').forEach(function (b) { b.addEventListener('click', function () { savePlan(function (p) { p.date = b.dataset.preset; }); }); });
  $$('[data-check]').forEach(function (c) { c.addEventListener('change', function () { savePlan(function (p) { p.checks[c.dataset.check] = c.checked; }); }); });

  /* ---------- 6. Historique ---------- */
  var VERBS = { save: 'a modifié', plan: 'a planifié', pending: 'a soumis l\'annonce à la Direction', approved: 'a approuvé l\'annonce', published: 'a marqué l\'annonce comme publiée', draft: 'a remis l\'annonce en brouillon', copy: 'a copié', export: 'a exporté', share: 'a partagé' };
  function entry(who, what, when, extra) {
    var li = document.createElement('li'), p = document.createElement('p'), b = document.createElement('strong'), s = document.createElement('p');
    b.textContent = who;
    p.append(b, ' ' + what);
    s.className = 'cell-sub';
    s.textContent = when;
    li.append(p, s);
    if (extra) li.appendChild(extra);
    return li;
  }
  function empty(text) { var li = document.createElement('li'); li.className = 'an-log__empty'; li.textContent = text; return li; }
  function renderHistory() {
    var j = $('[data-journal]'), v = $('[data-versions]');
    j.replaceChildren.apply(j, state.journal.length ? state.journal.map(function (e) {
      var verb = VERBS[e.action] || e.action, status = !!B.statuses[e.action];
      return entry(e.by, status ? verb : verb + ' : ' + e.details, shortDate(e.at));
    }) : [empty('Aucune action pour l\'instant. Les modifications, copies, exports et validations apparaîtront ici.')]);
    v.replaceChildren.apply(v, state.versions.length ? state.versions.map(function (e) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn--ghost btn--sm';
      b.textContent = 'Reprendre cette version';
      b.addEventListener('click', function () { restore(e, b); });
      return entry(e.by, e.label, shortDate(e.at), b);
    }) : [empty('Chaque enregistrement crée une version que vous pourrez reprendre ici.')]);
  }
  function restore(e, button) {
    if (!window.confirm('Remplacer le contenu affiché par la version du ' + shortDate(e.at) + ' ?')) return;
    run(button, function () {
      return fetch(B.api + '?version=' + e.id, { credentials: 'same-origin' }).then(function (r) {
        return r.json().then(function (j) { if (!r.ok) throw new Error(j.error); return j; });
      }).then(function (j) {
        data = j.data;
        image = j.image;
        setImage(image);
        changed();
        renderEditor();
        renderStudio();
        toast('Version reprise. Enregistrez pour la garder.');
      });
    });
  }

  /* ---------- 7. Rendu général ---------- */
  function changed() {
    store(isDirty() ? { version: state.version, data: data, image: image } : null);
    renderSaved();
    renderCounts();
    renderPreview();
  }
  function renderEditor() {
    var t = data.textes[option];
    if (corps.value !== t.corps) corps.value = t.corps;
    if (objet.value !== data.textes.institutionnelle.objet) objet.value = data.textes.institutionnelle.objet;
    $$('[data-varval]').forEach(function (el) { if (el.value !== data.vars[el.dataset.varval]) el.value = data.vars[el.dataset.varval]; });
    $$('[data-only]').forEach(function (el) { el.hidden = el.dataset.only !== option; });
    $$('[data-option]').forEach(function (b) {
      var on = b.dataset.option === option;
      b.setAttribute('aria-selected', String(on));
      b.tabIndex = on ? 0 : -1;
    });
    $('#an-editor').setAttribute('aria-labelledby', 'tab-' + option);
    renderTags();
    renderCounts();
    renderPreview();
  }
  function renderAll(editor) {
    renderSaved();
    renderStatus();
    renderPlan();
    renderHistory();
    renderStudio();
    if (editor) renderEditor(); else renderPreview();
  }

  var tabs = $$('[data-option]');
  tabs.forEach(function (b, i) {
    b.addEventListener('click', function () { option = b.dataset.option; renderEditor(); });
    b.addEventListener('keydown', function (e) {
      var to = { ArrowRight: i + 1, ArrowDown: i + 1, ArrowLeft: i - 1, ArrowUp: i - 1, Home: 0, End: tabs.length - 1 }[e.key];
      if (to === undefined) return;
      e.preventDefault();
      to = tabs[(to + tabs.length) % tabs.length];
      to.focus();
      to.click();
    });
  });
  $('[data-save]').addEventListener('click', function (e) {
    run(e.currentTarget, function () { return save().then(function () { toast('Annonce enregistrée.'); }); });
  });
  $('[data-draft-drop]').addEventListener('click', function () {
    data = clone(state.data);
    image = state.image;
    setImage(image);
    store(null);
    $('[data-draft-notice]').hidden = true;
    renderAll(true);
  });

  var themeBtn = $('[data-theme-toggle]'), root = document.documentElement;
  function renderTheme() {
    var dark = root.classList.contains('an-dark');
    themeBtn.setAttribute('aria-pressed', String(dark));
    themeBtn.title = dark ? 'Thème clair' : 'Thème sombre';
    $('[data-theme-moon]').hidden = dark;
    $('[data-theme-sun]').hidden = !dark;
  }
  themeBtn.addEventListener('click', function () {
    root.classList.toggle('an-dark');
    try { localStorage.setItem('gtc.annonces.theme', root.classList.contains('an-dark') ? 'dark' : 'light'); } catch (e) { /* stockage indisponible */ }
    renderTheme();
  });
  var resize = 0;
  window.addEventListener('resize', function () { clearTimeout(resize); resize = setTimeout(drawVisible, 150); });
  setInterval(renderPlan, 60000);

  renderTheme();
  renderAll(true);
})();
