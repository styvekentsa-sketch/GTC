/**
 * Global Trading Corporation — Scripts du Dashboard
 * 1. Barre latérale mobile
 * 2. Confirmation des actions sensibles  (data-confirm)
 * 3. Envoi automatique des listes        (data-autosubmit)
 * 4. Facture : calcul du montant à recevoir
 * 5. Masquage automatique des messages   (data-autohide)
 * 6. Afficher / masquer les mots de passe
 * 7. Onglets de la page Paramètres
 * 8. Taux de change de l'entreprise : écart, lignes modifiées, import du marché
 * 9. Plusieurs onglets : avertissement si le compte change dans un autre onglet
 * 10. Menus d'actions des tableaux (bouton « ⋮ »)
 * 11. Noms des fichiers envoyés : caractères refusés par le pare-feu de l'hébergeur remplacés
 */
(function () {
  'use strict';

  /* ---------- 1. Barre latérale mobile ---------- */
  var sidebar  = document.getElementById('sidebar');
  var toggle   = document.getElementById('sidebar-toggle');
  var backdrop = document.getElementById('sidebar-backdrop');
  var navMenu  = document.querySelector('[data-sidebar-open]');   // « Menu » de la barre du bas (téléphone)

  function setSidebar(open) {
    if (!sidebar || !toggle) return;
    sidebar.classList.toggle('is-open', open);
    toggle.setAttribute('aria-expanded', String(open));
    if (navMenu) navMenu.setAttribute('aria-expanded', String(open));
    if (backdrop) backdrop.hidden = !open;
  }

  if (toggle) {
    toggle.addEventListener('click', function () {
      setSidebar(!sidebar.classList.contains('is-open'));
    });
  }
  if (navMenu) navMenu.addEventListener('click', function () { setSidebar(true); });
  if (backdrop) backdrop.addEventListener('click', function () { setSidebar(false); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') setSidebar(false);
  });
  window.addEventListener('resize', function () {
    if (window.innerWidth > 1024) setSidebar(false);
  });

  /* ---------- 1 bis. Barre latérale réductible (ordinateur) : rail d'icônes ----------
     Bouton de la barre supérieure ou Ctrl + B (⌘ + B sur Mac, sauf pendant la saisie : gras de l'éditeur de courrier).
     Choix mémorisé (localStorage « gtc.sidebar ») et appliqué avant l'affichage par un script de l'en-tête. */
  var root = document.documentElement;
  var collapseBtn = document.getElementById('sidebar-collapse');
  var isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
  function collapsed() { return root.classList.contains('sb-collapsed'); }
  function syncCollapseButton() {
    if (!collapseBtn) return;
    var c = collapsed();
    var label = c ? 'Afficher le menu' : 'Masquer le menu';
    collapseBtn.setAttribute('aria-expanded', String(!c));
    collapseBtn.setAttribute('aria-label', label);
    var l = collapseBtn.querySelector('[data-collapse-label]');
    if (l) l.textContent = label;
  }
  function setCollapsed(c) {
    root.classList.add('sb-anim');            // animation seulement quand l'utilisateur bascule
    root.classList.toggle('sb-collapsed', c);
    try { localStorage.setItem('gtc.sidebar', c ? 'collapsed' : 'expanded'); } catch (e) { /* stockage indisponible */ }
    syncCollapseButton();
    hideTip();
    // Graphiques, tableaux et menus flottants se recalent sur la nouvelle largeur à la fin de l'animation
    setTimeout(function () { window.dispatchEvent(new Event('resize')); }, 240);
  }
  if (collapseBtn && sidebar) {
    if (isMac) { var k = collapseBtn.querySelector('[data-collapse-kbd]'); if (k) k.textContent = '⌘ B'; }
    syncCollapseButton();
    collapseBtn.addEventListener('click', function () { setCollapsed(!collapsed()); });
    document.addEventListener('keydown', function (e) {
      var t = e.target;
      var typing = /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) || t.isContentEditable;
      if ((e.key || '').toLowerCase() === 'b' && (e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && !typing && window.innerWidth > 1024) {
        e.preventDefault();
        setCollapsed(!collapsed());
      }
    });
  }

  // Infobulle des icônes du rail : élément flottant (la barre masque ce qui dépasse de sa largeur)
  var tip = null;
  function hideTip() { if (tip) tip.classList.remove('is-visible'); }
  function showTip(link) {
    if (!collapsed() || window.innerWidth <= 1024) return;
    var label = link.getAttribute('data-tip');
    if (!label) return;
    if (!tip) { tip = document.createElement('div'); tip.className = 'sb-tip'; tip.setAttribute('role', 'tooltip'); document.body.appendChild(tip); }
    var count = link.querySelector('.sidebar__count');
    tip.textContent = label;
    if (count && count.textContent.trim()) {
      var c = document.createElement('span'); c.className = 'sb-tip__count'; c.textContent = count.textContent.trim(); tip.appendChild(c);
    }
    var r = link.getBoundingClientRect();
    tip.style.left = (sidebar.getBoundingClientRect().right + 10) + 'px';   // juste à droite du rail
    tip.style.top = (r.top + r.height / 2 - tip.offsetHeight / 2) + 'px';
    tip.classList.add('is-visible');
  }
  if (sidebar) {
    sidebar.addEventListener('mouseover', function (e) { var a = e.target.closest('[data-tip]'); if (a) showTip(a); });
    sidebar.addEventListener('mouseout', function (e) { if (!e.relatedTarget || !e.relatedTarget.closest || e.relatedTarget.closest('[data-tip]') !== e.target.closest('[data-tip]')) hideTip(); });
    sidebar.addEventListener('focusin', function (e) { var a = e.target.closest('[data-tip]'); if (a && a.matches(':focus-visible')) showTip(a); });
    sidebar.addEventListener('focusout', hideTip);
    var nav = sidebar.querySelector('.sidebar__nav');
    if (nav) nav.addEventListener('scroll', hideTip, { passive: true });
  }

  // Menu de la page en cours toujours visible dans la liste (qui défile sur les écrans peu hauts)
  // (repris au chargement complet : police et logo modifient encore la hauteur des menus)
  var activeLink = sidebar && sidebar.querySelector('.sidebar__nav .sidebar__link.is-active');
  function revealActive() {
    var nav = activeLink.parentNode;
    var top = activeLink.offsetTop - nav.offsetTop;
    if (top + activeLink.offsetHeight > nav.scrollTop + nav.clientHeight || top < nav.scrollTop) {
      nav.scrollTop = top - (nav.clientHeight - activeLink.offsetHeight) / 2;
    }
  }
  if (activeLink) {
    revealActive();
    window.addEventListener('load', revealActive);
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(revealActive);
  }

  /* ---------- 2. Confirmation ---------- */
  document.addEventListener('click', function (e) {
    var el = e.target.closest('[data-confirm]');
    if (el && !window.confirm(el.getAttribute('data-confirm'))) {
      e.preventDefault();
    }
  });

  /* ---------- 3. Envoi automatique ---------- */
  document.querySelectorAll('[data-autosubmit]').forEach(function (select) {
    select.addEventListener('change', function () {
      if (select.form) select.form.requestSubmit ? select.form.requestSubmit() : select.form.submit();
    });
  });

  /* ---------- 4. Facture : calcul automatique du montant à recevoir ---------- */
  var invForm = document.getElementById('invoice-form');
  if (invForm) {
    var rates    = JSON.parse(invForm.getAttribute('data-rates') || '{}');      // grille GTC : { EUR: { buy, sell } } en FCFA
    var decimals = JSON.parse(invForm.getAttribute('data-decimals') || '{}');
    var fAmount  = document.getElementById('amount_given');
    var fSource  = document.getElementById('source_currency');
    var fTarget  = document.getElementById('target_currency');
    var fRate    = document.getElementById('exchange_rate');
    var fDir     = document.getElementById('rate_direction');
    var fFees    = document.getElementById('fees');
    var outNet   = document.getElementById('net-amount');
    var outInfo  = document.getElementById('net-detail');
    var rateTouched = fRate.value !== '';

    var label = function (code) { return code === 'XAF' ? 'FCFA' : code; };
    var num = function (v) {
      var n = parseFloat(String(v).replace(/[\s  ]/g, '').replace(',', '.'));
      return isFinite(n) ? n : NaN;
    };
    var fmt = function (v, code) {
      var d = decimals[code] != null ? decimals[code] : 2;
      return new Intl.NumberFormat('fr-FR', { minimumFractionDigits: d, maximumFractionDigits: d }).format(v) + ' ' + label(code);
    };
    var fmtRate = function (r) {
      return new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 4 }).format(r);
    };

    // Libellés du sens du taux avec les devises choisies : « 1 EUR = taux FCFA »
    var updateDirectionLabels = function () {
      var s = label(fSource.value), t = label(fTarget.value);
      fDir.options[0].text = '1 ' + s + ' = taux ' + t + ' (×)';
      fDir.options[1].text = '1 ' + t + ' = taux ' + s + ' (÷)';
    };

    // Commission par défaut (Paramètres → Taux & commissions) : % du montant versé, recalculé en direct
    // tant que l'agent n'a pas saisi lui-même la commission
    var commission = parseFloat(invForm.getAttribute('data-commission')) || 0;
    var feesAuto = !!fFees && commission > 0 && commission < 100;
    var applyCommission = function () {
      if (!feesAuto || (isPayment && isPayment())) return;
      var a = num(fAmount.value);
      var d = decimals[fSource.value] != null ? decimals[fSource.value] : 2;
      var f = a > 0 ? Math.round(a * commission / 100 * Math.pow(10, d)) / Math.pow(10, d) : 0;
      fFees.value = String(f).replace('.', ',');
    };

    // Mode simple : aucun calcul, l'encadré rappelle ce qui sera imprimé (mêmes règles que parse_exact_amount(), invoices.php)
    var modeInputs = invForm.querySelectorAll('input[name="receipt_mode"]');
    var sIn = document.getElementById('simple_in'), sInCur = document.getElementById('simple_in_currency');
    var sOut = document.getElementById('simple_out'), sOutCur = document.getElementById('simple_out_currency');
    var isSimple = function () { return Array.prototype.some.call(modeInputs, function (i) { return i.checked && i.value === 'simple'; }); };
    // 0 si vide, NaN si l'écriture est invalide ou ambiguë
    var exact = function (input, code) {
      var v = input.value.replace(/[\s\u00A0\u202F]/g, '').replace(',', '.');
      if (v === '') return 0;
      var m = /^\d{1,12}(?:\.(\d+))?$/.exec(v);
      return m && (m[1] || '').length <= (decimals[code] != null ? decimals[code] : 2) ? parseFloat(v) : NaN;
    };
    var computeSimple = function () {
      var pay = isPayment();
      var a = exact(sIn, sInCur.value), b = pay ? 0 : exact(sOut, sOutCur.value);
      var netLabel = document.getElementById('net-label');
      var bad = isNaN(a) || isNaN(b);
      netLabel.textContent = pay ? 'Montant réglé' : (b > 0 ? 'Montant remis' : 'Montant reçu');
      outNet.textContent = bad || (a <= 0 && b <= 0) ? '—' : (b > 0 ? fmt(b, sOutCur.value) : fmt(a, sInCur.value));
      outInfo.textContent = bad ? 'Montant invalide : chiffres uniquement, sans point pour les milliers (ex. 1 250 000).'
        : a <= 0 && b <= 0 ? (pay ? 'Saisissez le montant réglé.' : 'Saisissez au moins un montant.')
        : (a > 0 && b > 0 ? 'Reçu du client : ' + fmt(a, sInCur.value) + '. ' : '') + 'Aucune conversion, aucune commission.';
    };

    var compute = function () {
      if (isSimple()) { computeSimple(); return; }
      updateDirectionLabels();
      applyCommission();
      var a = num(fAmount.value), r = num(fRate.value);
      var f = fFees && fFees.value !== '' ? num(fFees.value) : 0;
      if (!(a > 0) || !(r > 0) || isNaN(f) || f < 0 || f >= a) {
        outNet.textContent = '—';
        outInfo.textContent = 'Saisissez le montant versé et le taux.';
        return;
      }
      var d = decimals[fTarget.value] != null ? decimals[fTarget.value] : 2;
      var divide = fDir.value === 'divide';
      var net = a - f;   // commission prélevée avant conversion (devise source)
      var received = Math.round((divide ? net / r : net * r) * Math.pow(10, d)) / Math.pow(10, d);
      outNet.textContent = fmt(received, fTarget.value);
      outInfo.textContent = (f > 0 ? '(' + fmt(a, fSource.value) + ' − ' + fmt(f, fSource.value) + ')' : fmt(a, fSource.value)) +
        (divide ? ' ÷ ' : ' × ') + fmtRate(r) + ' = ' + fmt(received, fTarget.value);
    };

    // Badge d'état du taux : grille de l'entreprise, ou taux saisi par l'agent
    var badge   = document.getElementById('rate-badge');
    var api     = invForm.getAttribute('data-rates-api');
    var ratesUpdated = invForm.getAttribute('data-rates-updated') || '';
    var setBadge = function (kind, text) {
      if (!badge) return;
      badge.className = 'rate-badge rate-badge--' + kind;
      badge.textContent = text;
    };
    var applyRate = function (r, direction) {
      fDir.value = direction;
      fRate.value = String(Math.round(r * 10000) / 10000).replace('.', ',');
      compute();
    };

    // Taux de la grille chargée avec le formulaire, même règle que le serveur (includes/company_rates.php) :
    // achat de la devise remise ÷ vente de la devise reçue, présenté dans le sens le plus lisible (taux ≥ 1)
    var localRate = function () {
      if (fSource.value === fTarget.value) return { rate: 1, direction: 'multiply' };
      var s = rates[fSource.value], t = rates[fTarget.value];
      var r = s && t ? s.buy / t.sell : NaN;
      if (!isFinite(r) || r <= 0) return null;
      return r >= 1 ? { rate: r, direction: 'multiply' } : { rate: 1 / r, direction: 'divide' };
    };
    var companyBadge = function (updated) {
      setBadge('live', 'Taux de l\'entreprise' + (updated ? ' (grille du ' + updated + ')' : ''));
    };

    // Taux de la grille à jour (dashboard/rates-api.php), sinon celle chargée avec la page
    var requestId = 0;
    var suggestRate = function () {
      var id = ++requestId;
      var fallback = function () {
        var l = localRate();
        if (l) applyRate(l.rate, l.direction); else compute();
        companyBadge(ratesUpdated);
      };
      if (!api || fSource.value === fTarget.value) { fallback(); return; }
      setBadge('loading', 'Récupération du taux de l\'entreprise…');
      fetch(api + '?from=' + encodeURIComponent(fSource.value) + '&to=' + encodeURIComponent(fTarget.value),
        { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
        .then(function (d) {
          if (id !== requestId || rateTouched) return;   // réponse dépassée, ou l'agent a déjà saisi un taux
          applyRate(d.rate, d.direction);
          companyBadge(d.updated);
        })
        .catch(function () { if (id === requestId && !rateTouched) fallback(); });
    };

    // Paiement de fret / transit : pas de conversion (devise cible = devise source, taux 1, sans commission) ;
    // champs de change masqués, champ « Dossier de suivi » affiché, montant final libellé « Montant réglé »
    var fOp = document.getElementById('operation_type');
    var paymentOps = JSON.parse(invForm.getAttribute('data-payment-ops') || '[]');
    var isPayment = function () { return paymentOps.indexOf(fOp.value) !== -1; };
    var wasPayment = false;
    var applyMode = function () {
      var pay = isPayment();
      var simple = isSimple();
      // Un champ peut dépendre du type d'opération (change / paiement) ET du mode (conversion / simple)
      invForm.querySelectorAll('[data-exchange-only], [data-standard-only], [data-simple-only]').forEach(function (el) {
        el.hidden = (pay && el.hasAttribute('data-exchange-only')) || (simple && el.hasAttribute('data-standard-only'))
          || (!simple && el.hasAttribute('data-simple-only'));
      });
      var legend = invForm.querySelector('[data-legend-simple]');
      legend.textContent = legend.getAttribute(simple ? 'data-legend-simple' : 'data-legend-standard');
      invForm.querySelectorAll('[data-payment-only]').forEach(function (el) { el.hidden = !pay; });
      invForm.querySelectorAll('[data-label-payment]').forEach(function (el) {
        el.textContent = el.getAttribute(pay ? 'data-label-payment' : 'data-label-exchange');
      });
      document.getElementById('net-label').textContent = pay ? 'Montant réglé' : 'Montant à recevoir';
      if (pay) {
        fTarget.value = fSource.value;
        fRate.value = '1';
        fDir.value = 'multiply';
        if (fFees) fFees.value = '0';
        rateTouched = true;
        requestId++;   // une réponse de taux encore attendue ne doit pas réécrire le taux 1
      } else if (wasPayment) {
        rateTouched = false;
        suggestRate();
      }
      wasPayment = pay;
      compute();
    };
    fOp.addEventListener('change', applyMode);
    modeInputs.forEach(function (i) {
      i.addEventListener('change', function () {
        // Le montant déjà saisi suit l'agent d'un mode à l'autre
        if (isSimple()) {
          if (sIn.value === '' && fAmount.value !== '') { sIn.value = fAmount.value; sInCur.value = fSource.value; }
        } else if (fAmount.value === '' && sIn.value !== '') {
          fAmount.value = sIn.value;
          if (fSource.value !== sInCur.value) { fSource.value = sInCur.value; rateTouched = false; suggestRate(); }
        }
        applyMode();
      });
    });
    [sIn, sOut].forEach(function (el) { el.addEventListener('input', compute); });
    [sInCur, sOutCur].forEach(function (el) { el.addEventListener('change', compute); });
    fSource.addEventListener('change', function () { if (isPayment()) fTarget.value = fSource.value; });

    fRate.addEventListener('input', function () {
      rateTouched = true;
      requestId++;   // une réponse encore attendue ne doit pas écraser la saisie
      setBadge('custom', 'Taux personnalisé (négocié ou avec marge spécifique)');
      compute();
    });
    fAmount.addEventListener('input', compute);
    if (fFees) fFees.addEventListener('input', function () { feesAuto = false; compute(); });   // saisie manuelle : prioritaire
    fDir.addEventListener('change', compute);
    [fSource, fTarget].forEach(function (el) {
      el.addEventListener('change', function () {
        // Nouvelle paire de devises : le taux précédent ne s'applique plus, le taux de la grille est proposé
        rateTouched = false;
        suggestRate();
      });
    });
    document.getElementById('rate-suggest').addEventListener('click', function () {
      rateTouched = false;
      suggestRate();
    });

    if (fRate.value === '') {
      suggestRate();
    } else {
      // Taux déjà présent (formulaire renvoyé, ou repris du simulateur)
      rateTouched = true;
      setBadge('custom', 'Taux repris de la saisie : « Taux GTC » pour le taux de la grille');
      compute();
    }
    applyMode();
  }

  /* ---------- 6. Afficher / masquer les mots de passe ---------- */
  // Chaque champ type="password" reçoit un bouton « œil » (connexion, installation,
  // changement de mot de passe, création de comptes…), sans modifier le HTML des pages.
  var EYE     = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>';
  var EYE_OFF = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.53 13.53 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><path d="m2 2 20 20"/></svg>';

  document.querySelectorAll('input[type="password"]').forEach(function (input) {
    var wrapper = document.createElement('span');
    wrapper.className = 'password-field';
    input.parentNode.insertBefore(wrapper, input);
    wrapper.appendChild(input);

    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'password-toggle';
    btn.setAttribute('aria-pressed', 'false');
    btn.setAttribute('aria-label', 'Afficher le mot de passe');
    btn.title = 'Afficher le mot de passe';
    btn.innerHTML = EYE;
    wrapper.appendChild(btn);

    btn.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.innerHTML = show ? EYE_OFF : EYE;
      btn.setAttribute('aria-pressed', String(show));
      btn.setAttribute('aria-label', show ? 'Masquer le mot de passe' : 'Afficher le mot de passe');
      btn.title = btn.getAttribute('aria-label');
      // Le curseur reste dans le champ, à la fin du texte
      input.focus();
      var end = input.value.length;
      try { input.setSelectionRange(end, end); } catch (e) { /* champ sans sélection */ }
    });

    // Sécurité : le mot de passe est toujours masqué au moment de l'envoi du formulaire
    if (input.form) {
      input.form.addEventListener('submit', function () {
        input.type = 'password';
      });
    }
  });

  /* ---------- 7. Onglets de la page Paramètres ---------- */
  var settings = document.querySelector('[data-settings-tabs]');
  if (settings) {
    var tabLinks = Array.prototype.slice.call(settings.querySelectorAll('[role="tab"]'));
    var panels = tabLinks.map(function (t) { return document.getElementById(t.getAttribute('aria-controls')); });

    // Panneaux « panel-<nom> », adresse « #<nom> » : pas de saut de défilement natif du navigateur
    var tabName = function (t) { return t.getAttribute('aria-controls').replace(/^panel-/, ''); };

    var showTab = function (name, updateHash) {
      var index = tabLinks.findIndex(function (t) { return tabName(t) === name; });
      if (index < 0) index = 0;
      tabLinks.forEach(function (t, i) {
        var active = i === index;
        t.classList.toggle('is-active', active);
        t.setAttribute('aria-selected', String(active));
        t.tabIndex = active ? 0 : -1;
        panels[i].hidden = !active;
      });
      if (updateHash) history.replaceState(null, '', '#' + tabName(tabLinks[index]));
    };

    tabLinks.forEach(function (tab, i) {
      tab.addEventListener('click', function (e) {
        e.preventDefault();
        showTab(tabName(tab), true);
      });
      tab.addEventListener('keydown', function (e) {
        var step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
        if (!step) return;
        e.preventDefault();
        var next = tabLinks[(i + step + tabLinks.length) % tabLinks.length];
        showTab(tabName(next), true);
        next.focus();
      });
    });

    // Onglet à afficher : erreur de formulaire (data-active), adresse (#taux…), sinon le premier
    showTab(settings.getAttribute('data-active') || location.hash.slice(1), false);
    // Lien vers un onglet depuis cette même page (ex. « Mon profil » dans la barre du haut)
    window.addEventListener('hashchange', function () { showTab(location.hash.slice(1), false); });
  }

  /* ---------- 8. Taux de change de l'entreprise (dashboard/rates.php) ---------- */
  // Écart achat / vente en direct, lignes modifiées signalées, import des cours du marché avec la marge.
  var ratesForm = document.querySelector('[data-company-rates]');
  if (ratesForm) {
    var rNum = function (v) {
      var n = parseFloat(String(v).replace(/[\s  ]/g, '').replace(',', '.'));
      return isFinite(n) ? n : NaN;
    };
    var rStr = function (v) { return String(Math.round(v * 1e6) / 1e6).replace('.', ','); };
    var pending = ratesForm.querySelector('[data-rates-pending]');
    var rows = ratesForm.querySelectorAll('[data-rate-row]');

    var refreshRow = function (row) {
      var buy = row.querySelector('[data-rate-buy]'), sell = row.querySelector('[data-rate-sell]');
      var b = rNum(buy.value), s = rNum(sell.value), out = row.querySelector('[data-rate-spread]');
      out.textContent = b > 0 && s > 0 ? new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 2 }).format((s - b) / b * 100) + ' %' : '—';
      out.classList.toggle('is-negative', b > 0 && s > 0 && s < b);
      var changed = buy.value !== buy.getAttribute('data-initial') || sell.value !== sell.getAttribute('data-initial');
      row.classList.toggle('is-changed', changed);
    };
    var refreshAll = function () {
      rows.forEach(refreshRow);
      if (pending) pending.hidden = !ratesForm.querySelector('.is-changed');
    };
    ratesForm.addEventListener('input', refreshAll);

    var importBtn = ratesForm.querySelector('[data-rates-import]');
    if (importBtn) {
      importBtn.addEventListener('click', function () {
        var m = rNum(ratesForm.querySelector('[data-rates-margin]').value);
        m = m > 0 && m <= 20 ? m / 100 : 0;
        rows.forEach(function (row) {
          var mid = rNum(row.getAttribute('data-market'));
          if (!(mid > 0)) return;
          // Même règle que includes/company_rates.php : le client reçoit un peu moins dans les deux sens
          row.querySelector('[data-rate-buy]').value = rStr(mid * (1 - m));
          row.querySelector('[data-rate-sell]').value = rStr(mid / (1 - m));
        });
        refreshAll();
      });
    }
    refreshAll();
  }

  /* ---------- 9. Plusieurs onglets : changement de compte dans un autre onglet ---------- */
  // Tous les onglets partagent la même session (un seul cookie). Si un autre onglet se connecte avec
  // un autre compte, se déconnecte ou change d'identité (prise de contrôle), cet onglet est averti au lieu
  // de continuer sous une identité qui n'est plus la sienne (ses formulaires seraient de toute façon refusés).
  var sessionBody = document.body;
  if (sessionBody.hasAttribute('data-session')) {
    var SESSION_KEY = 'gtc_session_identity';
    var mine = sessionBody.getAttribute('data-session');
    var sessionWarned = false;
    try {
      localStorage.setItem(SESSION_KEY, JSON.stringify({ id: mine, name: sessionBody.getAttribute('data-session-name') || '' }));
    } catch (e) { /* stockage indisponible : pas d'avertissement entre onglets */ }

    var warnSession = function (other) {
      sessionWarned = true;
      var box = document.createElement('div');
      box.className = 'session-guard';
      box.setAttribute('role', 'alertdialog');
      box.setAttribute('aria-modal', 'true');
      box.setAttribute('aria-labelledby', 'session-guard-title');
      var panel = document.createElement('div');
      panel.className = 'session-guard__panel';
      var title = document.createElement('p');
      title.id = 'session-guard-title';
      title.className = 'session-guard__title';
      title.textContent = other.id ? 'Session modifiée dans un autre onglet' : 'Vous avez été déconnecté';
      var text = document.createElement('p');
      text.textContent = other.id
        ? 'Un autre onglet utilise maintenant le compte « ' + (other.name || 'autre utilisateur') + ' ». Cette page appartient à une session qui n\'est plus active : rechargez-la avant de continuer.'
        : 'La session a été fermée dans un autre onglet. Rechargez la page pour vous reconnecter.';
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'btn btn--primary';
      btn.textContent = 'Recharger la page';
      btn.addEventListener('click', function () { window.location.reload(); });
      panel.appendChild(title);
      panel.appendChild(text);
      panel.appendChild(btn);
      box.appendChild(panel);
      document.body.appendChild(box);
      btn.focus();
    };
    var checkSession = function (raw) {
      if (sessionWarned || !mine) return;   // page de connexion : rien à protéger
      var other;
      try { other = JSON.parse(raw || 'null'); } catch (e) { return; }
      if (other && other.id !== mine) warnSession(other);
    };
    window.addEventListener('storage', function (e) { if (e.key === SESSION_KEY) checkSession(e.newValue); });
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) { try { checkSession(localStorage.getItem(SESSION_KEY)); } catch (e) { /* ignoré */ } }
    });
  }

  /* ---------- 5. Masquage automatique ---------- */
  function hideAlert(alert) {
    if (alert.classList.contains('is-hidden')) return;
    alert.classList.add('is-hidden');
    setTimeout(function () { alert.remove(); }, 450);
  }
  function autohide(alert) {
    var timer = setTimeout(function () { hideAlert(alert); }, 5000);
    // Notification survolée : elle reste affichée le temps de la lire
    if (alert.classList.contains('toast')) {
      alert.addEventListener('mouseenter', function () { clearTimeout(timer); });
      alert.addEventListener('mouseleave', function () { timer = setTimeout(function () { hideAlert(alert); }, 2500); });
    }
  }
  document.querySelectorAll('[data-autohide]').forEach(autohide);
  // Fenêtres à ouvrir dès l'affichage (ex. « Caisse non clôturée », includes/cash_reminder.php)
  document.querySelectorAll('dialog[data-open-on-load]').forEach(function (dlg) {
    if (typeof dlg.showModal === 'function' && !dlg.open) dlg.showModal();
    dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
  });
  document.addEventListener('click', function (e) {
    var close = e.target.closest('[data-toast-close]');
    if (close) hideAlert(close.closest('.toast'));
  });
  /** Notification discrète depuis un script : window.gtcToast('Lien copié', 'success' | 'info' | 'error'). */
  window.gtcToast = function (message, type) {
    var host = document.querySelector('[data-toasts]');
    if (!host) return;
    type = type || 'success';
    var el = document.createElement('div');
    el.className = 'toast alert alert--' + type;
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    var paths = { success: '<path d="m5 12 5 5 9-10"/>', error: '<path d="M12 8v5M12 16h.01"/><circle cx="12" cy="12" r="9"/>', info: '<path d="M12 11v5M12 8h.01"/><circle cx="12" cy="12" r="9"/>' };
    var svg = function (d) { return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + d + '</svg>'; };
    el.innerHTML = '<span class="toast__icon">' + svg(paths[type] || paths.info) + '</span><p></p>'
      + '<button type="button" class="toast__close" data-toast-close aria-label="Fermer">' + svg('<path d="M18 6 6 18M6 6l12 12"/>') + '</button>';
    el.querySelector('p').textContent = message;
    host.appendChild(el);
    autohide(el);
  };

  /* ---------- 10. Menus d'actions des tableaux (« ⋮ », action_menu() dans includes/dashboard.php) ---------- */
  // Le panneau est déplacé à la racine de la page pendant son ouverture et positionné en fixe : il n'est jamais
  // coupé par un tableau à défilement horizontal ni masqué par une colonne épinglée. Ouverture au-dessus du bouton
  // s'il manque de place en dessous. Fermeture : clic ailleurs, Échap, défilement, redimensionnement.
  var openMenu = null;   // { details, panel, summary }

  function placeMenu(m) {
    var gap = 6, edge = 8;
    var r  = m.summary.getBoundingClientRect();
    var pw = m.panel.offsetWidth, ph = m.panel.offsetHeight;
    var vw = document.documentElement.clientWidth, vh = window.innerHeight;
    var left = Math.min(Math.max(edge, r.right - pw), vw - pw - edge);   // aligné sur le bord droit du bouton
    var below = vh - r.bottom - gap - edge, above = r.top - gap - edge;
    var up = ph > below && above > below;
    m.panel.style.maxHeight = Math.max(160, up ? above : below) + 'px';
    ph = Math.min(ph, parseFloat(m.panel.style.maxHeight));
    m.panel.style.left = left + 'px';
    m.panel.style.top = (up ? r.top - gap - ph : r.bottom + gap) + 'px';
    m.panel.setAttribute('data-placement', up ? 'top' : 'bottom');
  }

  function closeMenu(focusToggle) {
    if (!openMenu) return;
    var m = openMenu;
    openMenu = null;
    m.panel.classList.remove('is-open');
    m.details.open = false;
    setTimeout(function () {   // fin de l'animation, puis retour du panneau dans la ligne du tableau
      if (!m.details.open) {
        m.panel.removeAttribute('style');
        m.details.appendChild(m.panel);
      }
    }, 140);
    if (focusToggle) m.summary.focus();
  }

  var initMenu = function (details) {
    if (details.hasAttribute('data-amenu-ready')) return;
    details.setAttribute('data-amenu-ready', '');
    var summary = details.querySelector('summary');
    var panel = details.querySelector('.amenu__panel');
    summary.setAttribute('aria-expanded', 'false');
    details.addEventListener('toggle', function () {
      summary.setAttribute('aria-expanded', String(details.open));
      if (!details.open) {
        if (openMenu && openMenu.details === details) closeMenu(false);
        return;
      }
      if (openMenu) closeMenu(false);
      openMenu = { details: details, panel: panel, summary: summary };
      // Position fixe AVANT le déplacement : le panneau ne modifie jamais la hauteur de la page
      // (sinon le navigateur réajusterait le défilement et le menu se refermerait aussitôt)
      panel.classList.add('amenu__panel--floating');
      document.body.appendChild(panel);
      placeMenu(openMenu);
      var kbd = details.getAttribute('data-kbd') === '1';
      requestAnimationFrame(function () {
        panel.classList.add('is-open');
        var first = panel.querySelector('.amenu__item:not(.amenu__item--off)');
        if (first && kbd) first.focus({ preventScroll: true });
      });
    });
    // Ouverture au clavier : le premier élément reçoit le focus
    summary.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown') {
        details.setAttribute('data-kbd', '1');
        if (e.key === 'ArrowDown' && !details.open) { e.preventDefault(); details.open = true; }
      }
    });
    summary.addEventListener('pointerdown', function () { details.removeAttribute('data-kbd'); });
    // Sous-panneau déplié (droits, mot de passe) : le menu change de taille, il est repositionné
    panel.addEventListener('toggle', function () { if (openMenu && openMenu.panel === panel) placeMenu(openMenu); }, true);
    panel.addEventListener('keydown', function (e) {
      var items = Array.prototype.filter.call(panel.querySelectorAll('.amenu__item'), function (el) { return !el.classList.contains('amenu__item--off') && el.offsetParent; });
      var i = items.indexOf(document.activeElement);
      var step = { ArrowDown: 1, ArrowUp: -1 }[e.key];
      if (step && i !== -1) { e.preventDefault(); items[(i + step + items.length) % items.length].focus(); }
      else if (e.key === 'Home' || e.key === 'End') { e.preventDefault(); items[e.key === 'Home' ? 0 : items.length - 1].focus(); }
    });
  };
  document.querySelectorAll('[data-amenu]').forEach(initMenu);
  // Lignes ajoutées après le chargement (ex. nouvelle conversation insérée par assets/js/messages-live.js)
  if (window.MutationObserver) {
    new MutationObserver(function (mutations) {
      mutations.forEach(function (m) {
        m.addedNodes.forEach(function (n) {
          if (n.nodeType !== 1) return;
          if (n.matches('[data-amenu]')) initMenu(n);
          n.querySelectorAll('[data-amenu]').forEach(initMenu);
        });
      });
    }).observe(document.body, { childList: true, subtree: true });
  }

  document.addEventListener('pointerdown', function (e) {
    if (openMenu && !openMenu.panel.contains(e.target) && !openMenu.details.contains(e.target)) closeMenu(false);
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && openMenu) { e.preventDefault(); closeMenu(true); }
  });
  window.addEventListener('resize', function () { closeMenu(false); });
  // Défilement de la page ou d'un tableau : le menu suit son bouton ; il se ferme quand le bouton quitte l'écran
  window.addEventListener('scroll', function (e) {
    if (!openMenu || (e.target instanceof Node && openMenu.panel.contains(e.target))) return;
    var r = openMenu.summary.getBoundingClientRect();
    if (r.bottom < 0 || r.top > window.innerHeight || r.right < 0 || r.left > document.documentElement.clientWidth) closeMenu(false);
    else placeMenu(openMenu);
  }, true);
  // Lien ou bouton du menu choisi : fermeture (la confirmation éventuelle s'affiche avant)
  document.addEventListener('click', function (e) {
    if (openMenu && e.target.closest('a.amenu__item') && openMenu.panel.contains(e.target)) setTimeout(function () { closeMenu(false); }, 0);
  });

  /* ---------- 11. Partage d'un lien d'invitation (dashboard/reviews.php, [data-share]) ---------- */
  // Le message est modifiable : les adresses des boutons (WhatsApp, Gmail, e-mail, SMS, Telegram) sont recalculées
  // à chaque frappe. « Copier » utilise le presse-papiers ; « Autres applications » le partage natif du téléphone.
  document.querySelectorAll('[data-share]').forEach(function (box) {
    var link = box.getAttribute('data-link');
    var phone = box.getAttribute('data-phone') || '';
    var email = box.getAttribute('data-email') || '';
    var subject = box.getAttribute('data-subject') || '';
    var text = box.querySelector('[data-share-text]');
    var enc = encodeURIComponent;
    var builders = {
      whatsapp: function (m) { return 'https://wa.me/' + phone + '?text=' + enc(m); },
      gmail: function (m) { return 'https://mail.google.com/mail/?view=cm&fs=1&to=' + enc(email) + '&su=' + enc(subject) + '&body=' + enc(m); },
      email: function (m) { return 'mailto:' + enc(email) + '?subject=' + enc(subject) + '&body=' + enc(m); },
      sms: function (m) { return 'sms:' + (phone ? '+' + phone : '') + '?body=' + enc(m); },
      telegram: function (m) { return 'https://t.me/share/url?url=' + enc(link) + '&text=' + enc(m.split(link).join('').trim()); },
      facebook: function () { return 'https://www.facebook.com/sharer/sharer.php?u=' + enc(link); }
    };
    var refresh = function () {
      box.querySelectorAll('[data-share-to]').forEach(function (a) {
        var build = builders[a.getAttribute('data-share-to')];
        if (build) a.href = build(text.value);
      });
    };
    if (text) text.addEventListener('input', refresh);

    var copy = function (value, button) {
      var done = function () {
        var label = button.querySelector('span');
        var before = label.textContent;
        button.classList.add('is-done');
        label.textContent = 'Copié !';
        setTimeout(function () { button.classList.remove('is-done'); label.textContent = before; }, 1800);
      };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(value).then(done, function () { fallback(value); done(); });
      } else { fallback(value); done(); }
    };
    var fallback = function (value) {
      var t = document.createElement('textarea');
      t.value = value; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0';
      document.body.appendChild(t); t.select();
      try { document.execCommand('copy'); } catch (err) { /* sélection laissée à l'utilisateur */ }
      t.remove();
    };
    box.querySelectorAll('[data-copy]').forEach(function (button) {
      button.addEventListener('click', function () { copy(button.getAttribute('data-copy') === 'link' ? link : text.value, button); });
    });

    var native = box.querySelector('[data-share-native]');
    if (native && navigator.share) {
      native.hidden = false;
      native.addEventListener('click', function () {
        navigator.share({ title: subject, text: text.value.split(link).join('').trim(), url: link }).catch(function () { /* partage annulé */ });
      });
    }
  });

  /* ---------- 12. Suivi en direct des invitations à donner un avis (dashboard/reviews.php?f=invites) ---------- */
  // Toutes les 10 s (et dès le retour sur l'onglet) : dashboard/reviews-api.php renvoie l'état des invitations
  // affichées ; seules les lignes qui ont changé sont mises à jour (« Lien ouvert », « Avis reçu »), avec une
  // notification. Pause quand l'onglet est masqué, espacement en cas d'erreur, arrêt si la session a expiré.
  (function () {
    var stats = document.querySelector('[data-invites-live]');
    var rows = document.querySelectorAll('tr[data-invite]');
    if (!stats || !window.fetch) return;
    var api = stats.getAttribute('data-api');
    var INTERVAL = 10000, MAX = 60000, delay = INTERVAL, timer = null, busy = false, stopped = false;

    var notify = function (title, text, kind) {
      var box = document.querySelector('.live-toasts');
      if (!box) {
        box = document.createElement('div');
        box.className = 'live-toasts';
        box.setAttribute('role', 'status');
        box.setAttribute('aria-live', 'polite');
        document.body.appendChild(box);
      }
      var toast = document.createElement('div');
      toast.className = 'live-toast live-toast--' + kind;
      var t = document.createElement('strong'); t.textContent = title;
      var s = document.createElement('span'); s.textContent = text;
      toast.appendChild(t); toast.appendChild(s);
      box.appendChild(toast);
      setTimeout(function () { toast.classList.add('is-leaving'); }, 8000);
      setTimeout(function () { toast.remove(); }, 8600);
    };

    var apply = function (d) {
      Object.keys(d.counts || {}).forEach(function (k) {
        var el = stats.querySelector('[data-stat="' + k + '"]');
        if (el && el.textContent !== String(d.counts[k])) { el.textContent = d.counts[k]; el.classList.remove('is-bumped'); void el.offsetWidth; el.classList.add('is-bumped'); }
      });
      rows.forEach(function (tr) {
        var inv = d.invites && d.invites[tr.getAttribute('data-invite')];
        if (!inv || inv.state === tr.getAttribute('data-invite-state')) return;
        var before = (tr.getAttribute('data-invite-state') || '').split(':')[0];
        tr.setAttribute('data-invite-state', inv.state);
        tr.querySelector('[data-invite-status]').innerHTML = inv.status;   // HTML échappé côté serveur
        tr.querySelector('[data-invite-review]').innerHTML = inv.review;
        tr.classList.remove('is-live-updated'); void tr.offsetWidth; tr.classList.add('is-live-updated');
        var who = inv.name || 'Un client';
        if (inv.key === 'reviewed' && before !== 'reviewed') notify(who + ' a laissé son avis', 'Il attend votre validation dans « En attente ».', 'reviewed');
        else if (inv.key === 'opened' && before === 'sent') notify(who + ' a ouvert votre lien', 'La visite guidée du site a commencé.', 'opened');
      });
    };

    var schedule = function () { clearTimeout(timer); if (!stopped && !document.hidden) timer = setTimeout(poll, delay); };
    var poll = function () {
      if (busy || stopped) return;
      busy = true;
      var ids = Array.prototype.map.call(rows, function (tr) { return tr.getAttribute('data-invite'); }).join(',');
      fetch(api + '?ids=' + encodeURIComponent(ids), { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' })
        .then(function (r) {
          if (r.status === 401 || r.status === 403) { stopped = true; throw new Error('session'); }
          if (!r.ok) throw new Error('http');
          return r.json();
        })
        .then(function (d) { apply(d); delay = INTERVAL; })
        .catch(function () { delay = Math.min(delay * 2, MAX); })
        .then(function () { busy = false; schedule(); });
    };

    document.addEventListener('visibilitychange', function () { if (!document.hidden) { delay = INTERVAL; poll(); } else clearTimeout(timer); });
    window.addEventListener('pageshow', function (e) { if (e.persisted) poll(); });   // retour arrière : page restaurée du cache
    window.addEventListener('focus', function () { poll(); });
    schedule();
  })();

  /* ---------- 11. Noms des fichiers envoyés ----------
   * Le pare-feu de l'hébergeur (règles anti-injection) refuse en 403 tout envoi dont un NOM DE FICHIER contient
   * « ' », « ; » ou « = » (ex. « Relevé d'identité.pdf »). Juste avant l'envoi d'un formulaire avec fichiers, chaque nom
   * est ramené aux caractères sûrs — la règle même que le serveur applique au nom conservé (lettres, chiffres, espace,
   * « . _ ( ) - ») : le nom enregistré ne change donc pas. Écouteur en phase de remontée : il passe après les scripts
   * propres aux pages (contrôles, recopie des fichiers glissés-déposés) et ignore un envoi qu'ils ont annulé. */
  var UNSAFE_NAME = /[^\p{L}\p{N} ._()\-]/gu;
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (e.defaultPrevented || !form || !/multipart/i.test(form.enctype || '')) return;
    form.querySelectorAll('input[type="file"]').forEach(function (input) {
      if (input.disabled || !input.files || !input.files.length) return;
      var changed = false, dt;
      try { dt = new DataTransfer(); } catch (err) { return; }   // navigateur ancien : fichiers envoyés tels quels
      Array.prototype.forEach.call(input.files, function (file) {
        var safe = file.name.replace(UNSAFE_NAME, '_');
        if (safe !== file.name) changed = true;
        dt.items.add(safe === file.name ? file : new File([file], safe, { type: file.type, lastModified: file.lastModified }));
      });
      if (changed) input.files = dt.files;
    });
  });
})();
