/**
 * Global Trading Corporation — Menus déroulants personnalisés (site public & Dashboard)
 *
 * Chaque <select> simple est doublé d'un bouton et d'une liste HTML/CSS (assets/css/custom-select.css) :
 * ombre douce, survol aux couleurs du site, animation d'ouverture, coche sur l'option choisie.
 *
 * Le <select> natif reste dans le formulaire, simplement masqué : la valeur envoyée, la validation
 * et les événements « change » (envoi automatique, calculs en direct…) fonctionnent comme avant.
 * Les scripts qui modifient le select (select.value = …, texte des options) sont suivis automatiquement.
 *
 * Accessibilité : modèle « combobox / listbox » de l'ARIA, navigation clavier complète
 * (flèches, Origine/Fin, Page préc./suiv., Entrée, Espace, Échap, Tab, recherche par saisie).
 *
 * Non transformés :
 *   - les écrans tactiles : la roue native du téléphone reste plus ergonomique (le select garde son style CSS) ;
 *   - select multiple ou size > 1, attribut data-native ;
 *   - le sélecteur de langue de la barre de navigation et le widget Google Traduction.
 *
 * Contenu ajouté plus tard : window.GTCSelect.enhance(conteneur).
 */
(function () {
  'use strict';

  if (!window.matchMedia || !('MutationObserver' in window) || !Element.prototype.closest) return;
  if (window.matchMedia('(hover: none), (pointer: coarse)').matches) return;

  var SKIP     = '[multiple], [data-native], .lang-switch__select, .goog-te-combo';
  var MAX_H    = 288;   // hauteur maximale de la liste (px)
  var GAP      = 6;     // écart entre le bouton et la liste
  var MARGIN   = 8;     // marge minimale avec les bords de la fenêtre
  var CHEVRON  = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m6 9 6 6 6-6"/></svg>';
  var CHECK    = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>';
  var valueDesc = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');
  var indexDesc = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'selectedIndex');
  var uid = 0;
  var current = null;   // instance ouverte

  var fold = function (s) {
    return String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
  };

  function enhance(select) {
    if (select.hasAttribute('data-cselect') || select.matches(SKIP) || select.size > 1) return;
    select.setAttribute('data-cselect', '');

    var id = 'cselect-' + (++uid);
    var items = [];
    var active = -1;
    var isOpen = false;
    var hideTimer = 0;
    var typed = '';
    var typedTimer = 0;
    var rebuildQueued = false;

    /* ---------- Structure ---------- */
    var wrap = document.createElement('div');
    wrap.className = ('cselect ' + select.className).trim();
    select.parentNode.insertBefore(wrap, select);
    wrap.appendChild(select);
    select.tabIndex = -1;
    select.setAttribute('aria-hidden', 'true');

    var trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.id = id + '-trigger';
    trigger.className = 'cselect__trigger';
    trigger.setAttribute('role', 'combobox');
    trigger.setAttribute('aria-haspopup', 'listbox');
    trigger.setAttribute('aria-expanded', 'false');
    trigger.setAttribute('aria-controls', id + '-list');

    var valueEl = document.createElement('span');
    valueEl.className = 'cselect__value';
    var sizer = document.createElement('span');   // réserve la largeur de l'option la plus longue
    sizer.className = 'cselect__sizer';
    sizer.setAttribute('aria-hidden', 'true');
    var arrow = document.createElement('span');
    arrow.className = 'cselect__arrow';
    arrow.innerHTML = CHEVRON;
    trigger.appendChild(valueEl);
    trigger.appendChild(sizer);
    trigger.appendChild(arrow);
    wrap.appendChild(trigger);

    var menu = document.createElement('div');
    menu.id = id + '-list';
    menu.className = 'cselect__menu';
    menu.setAttribute('role', 'listbox');
    menu.tabIndex = -1;
    menu.hidden = true;
    document.body.appendChild(menu);

    // Nom accessible : <label for>, sinon aria-label / title du select
    var labelIds = Array.prototype.map.call(select.labels || [], function (label, i) {
      if (!label.id) label.id = id + '-label-' + i;
      return label.id;
    });
    if (labelIds.length) {
      trigger.setAttribute('aria-labelledby', labelIds.join(' '));
      menu.setAttribute('aria-labelledby', labelIds.join(' '));
    } else {
      var name = select.getAttribute('aria-label') || select.title || '';
      if (name) { trigger.setAttribute('aria-label', name); menu.setAttribute('aria-label', name); }
    }

    /* ---------- Options ---------- */
    function addOption(option, parent, groupDisabled) {
      if (option.hidden) return;
      var index = items.length;
      var text = option.label || option.text;
      var el = document.createElement('div');
      el.id = id + '-opt-' + index;
      el.className = 'cselect__option';
      el.setAttribute('role', 'option');
      el.setAttribute('data-index', index);
      var label = document.createElement('span');
      label.className = 'cselect__text';
      label.textContent = text;
      var check = document.createElement('span');
      check.className = 'cselect__check';
      check.innerHTML = CHECK;
      el.appendChild(label);
      el.appendChild(check);
      var disabled = option.disabled || groupDisabled;
      if (disabled) el.setAttribute('aria-disabled', 'true');
      parent.appendChild(el);
      items.push({ el: el, option: option, text: fold(text), disabled: disabled });

      var size = document.createElement('span');
      size.textContent = text;
      sizer.appendChild(size);
    }

    function build() {
      rebuildQueued = false;
      var activeOption = items[active] ? items[active].option : null;
      menu.textContent = '';
      sizer.textContent = '';
      items = [];
      Array.prototype.forEach.call(select.children, function (node) {
        if (node.tagName === 'OPTGROUP') {
          var group = document.createElement('div');
          group.className = 'cselect__group';
          group.setAttribute('role', 'group');
          var title = document.createElement('div');
          title.className = 'cselect__group-label';
          title.id = id + '-group-' + menu.children.length;
          title.textContent = node.label;
          group.setAttribute('aria-labelledby', title.id);
          group.appendChild(title);
          menu.appendChild(group);
          Array.prototype.forEach.call(node.children, function (option) { addOption(option, group, node.disabled); });
        } else if (node.tagName === 'OPTION') {
          addOption(node, menu, false);
        }
      });
      sync();
      if (isOpen) {
        var keep = items.findIndex(function (it) { return it.option === activeOption; });
        setActive(keep >= 0 ? keep : selectedItem(), false);
        position();
      }
    }

    // Affichage de la valeur choisie (appelé après chaque changement du select)
    function sync() {
      var option = select.options[indexDesc.get.call(select)];
      valueEl.textContent = option ? (option.label || option.text) : '';
      items.forEach(function (it) { it.el.setAttribute('aria-selected', it.option.selected ? 'true' : 'false'); });
      trigger.disabled = select.disabled;
      if (select.getAttribute('aria-invalid') === 'true') trigger.setAttribute('aria-invalid', 'true');
      else trigger.removeAttribute('aria-invalid');
      wrap.classList.toggle('is-placeholder', !!option && option.value === '');
      wrap.classList.toggle('is-disabled', select.disabled);
    }

    function selectedItem() {
      var i = items.findIndex(function (it) { return it.option.selected; });
      return i >= 0 && !items[i].disabled ? i : step(-1, 1);
    }

    /* ---------- Navigation ---------- */
    // Prochaine option active non désactivée à partir de « from », dans le sens « dir »
    function step(from, dir) {
      for (var i = from + dir; i >= 0 && i < items.length; i += dir) {
        if (!items[i].disabled) return i;
      }
      return from >= 0 && from < items.length ? from : -1;
    }

    function setActive(index, center) {
      if (items[active]) items[active].el.classList.remove('is-active');
      active = index;
      var item = items[index];
      if (!item) { trigger.removeAttribute('aria-activedescendant'); return; }
      item.el.classList.add('is-active');
      trigger.setAttribute('aria-activedescendant', item.el.id);
      var top = item.el.offsetTop, bottom = top + item.el.offsetHeight;
      if (center) menu.scrollTop = top - (menu.clientHeight - item.el.offsetHeight) / 2;
      else if (top < menu.scrollTop) menu.scrollTop = top - GAP;
      else if (bottom > menu.scrollTop + menu.clientHeight) menu.scrollTop = bottom - menu.clientHeight + GAP;
    }

    function move(delta) {
      var target = active;
      var dir = delta > 0 ? 1 : -1;
      for (var n = Math.abs(delta); n > 0; n--) {
        var next = step(target, dir);
        if (next === target) break;
        target = next;
      }
      setActive(target < 0 ? step(-1, 1) : target, false);
    }

    function choose(index) {
      var item = items[index];
      if (!item || item.disabled) return;
      var changed = !item.option.selected;
      item.option.selected = true;
      sync();
      if (changed) {
        select.dispatchEvent(new Event('input', { bubbles: true }));
        select.dispatchEvent(new Event('change', { bubbles: true }));
      }
    }

    // Recherche par saisie : « e » → Euro, « ca » → Dollar canadien…
    function typeahead(char) {
      clearTimeout(typedTimer);
      typedTimer = setTimeout(function () { typed = ''; }, 600);
      var repeat = typed.length === 1 && typed === fold(char);
      typed = repeat ? typed : typed + fold(char);
      var from = isOpen ? active : selectedItem();
      var start = repeat || typed.length === 1 ? from + 1 : from;
      for (var n = 0; n < items.length; n++) {
        var i = (start + n + items.length) % items.length;
        if (!items[i].disabled && items[i].text.indexOf(typed) === 0) {
          if (isOpen) setActive(i, false); else choose(i);
          return;
        }
      }
    }

    /* ---------- Ouverture / fermeture ---------- */
    function position() {
      var r = trigger.getBoundingClientRect();
      var vw = document.documentElement.clientWidth, vh = window.innerHeight;
      if (r.bottom < 0 || r.top > vh || (r.width === 0 && r.height === 0)) { close(false); return; }

      menu.style.minWidth = r.width + 'px';
      menu.style.maxWidth = Math.max(r.width, Math.min(420, vw - 2 * MARGIN)) + 'px';
      menu.style.maxHeight = '';
      var below = vh - r.bottom - GAP - MARGIN, above = r.top - GAP - MARGIN;
      var natural = Math.min(menu.scrollHeight + 2, MAX_H);
      var down = below >= natural || below >= above;
      menu.style.maxHeight = Math.max(96, Math.min(MAX_H, down ? below : above)) + 'px';

      var left = Math.max(MARGIN, Math.min(r.left, vw - menu.offsetWidth - MARGIN));
      menu.style.left = left + 'px';
      menu.style.top = (down ? r.bottom + GAP : r.top - GAP - menu.offsetHeight) + 'px';
      menu.setAttribute('data-placement', down ? 'bottom' : 'top');
    }

    function open() {
      if (isOpen || select.disabled || !items.length) return;
      if (current) current.close(false);
      current = api;
      isOpen = true;
      clearTimeout(hideTimer);
      // Dans une fenêtre modale (<dialog>, « top layer »), la liste doit être dans la fenêtre pour passer au-dessus
      var host = wrap.closest('dialog[open], [popover]') || document.body;
      if (menu.parentNode !== host) host.appendChild(menu);
      menu.hidden = false;
      position();
      setActive(selectedItem(), true);
      trigger.setAttribute('aria-expanded', 'true');
      wrap.classList.add('is-open');
      requestAnimationFrame(function () { if (isOpen) menu.classList.add('is-open'); });
      document.addEventListener('pointerdown', onOutside, true);
      window.addEventListener('scroll', position, true);
      window.addEventListener('resize', position);
      window.addEventListener('blur', onBlur);
    }

    function close(focusTrigger) {
      if (!isOpen) return;
      isOpen = false;
      if (current === api) current = null;
      trigger.setAttribute('aria-expanded', 'false');
      trigger.removeAttribute('aria-activedescendant');
      wrap.classList.remove('is-open');
      menu.classList.remove('is-open');
      hideTimer = setTimeout(function () { if (!isOpen) menu.hidden = true; }, 180);
      document.removeEventListener('pointerdown', onOutside, true);
      window.removeEventListener('scroll', position, true);
      window.removeEventListener('resize', position);
      window.removeEventListener('blur', onBlur);
      if (focusTrigger) trigger.focus();
    }

    function onOutside(e) {
      if (!wrap.contains(e.target) && !menu.contains(e.target)) close(false);
    }
    function onBlur() { close(false); }

    /* ---------- Événements ---------- */
    trigger.addEventListener('pointerdown', function (e) {
      if (e.button !== 0 || trigger.disabled) return;
      e.preventDefault();   // évite la perte de focus ; le focus reste sur le bouton
      trigger.focus();
      if (isOpen) close(false); else open();
    });
    // Clic « virtuel » des lecteurs d'écran (sans pointeur ni clavier)
    trigger.addEventListener('click', function (e) {
      if (e.detail === 0 && !e.clientX && !e.clientY) { if (isOpen) close(true); else open(); }
    });

    trigger.addEventListener('keydown', function (e) {
      var k = e.key;
      if (!isOpen) {
        if (k === 'ArrowDown' || k === 'ArrowUp' || k === 'Enter' || k === ' ' || k === 'F4') {
          e.preventDefault();
          open();
        } else if (k === 'Home' || k === 'End') {
          e.preventDefault();
          open();
          setActive(k === 'Home' ? step(-1, 1) : step(items.length, -1), false);
        } else if (k.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
          e.preventDefault();
          typeahead(k);
        }
        return;
      }

      switch (k) {
        case 'ArrowDown': move(1); break;
        case 'ArrowUp':
          if (e.altKey) { choose(active); close(true); } else { move(-1); }
          break;
        case 'PageDown': move(10); break;
        case 'PageUp': move(-10); break;
        case 'Home': setActive(step(-1, 1), false); break;
        case 'End': setActive(step(items.length, -1), false); break;
        case 'Escape':
          e.stopPropagation();   // ferme la liste, pas la fenêtre modale ou le menu latéral
          close(true);
          break;
        case 'Tab':
          choose(active);
          close(false);
          return;                // le focus passe normalement au champ suivant
        case 'Enter':
          choose(active);
          close(true);
          break;
        case ' ':
          if (typed) { typeahead(k); break; }
          choose(active);
          close(true);
          break;
        default:
          if (k.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) { typeahead(k); break; }
          return;
      }
      e.preventDefault();
    });

    menu.addEventListener('pointerdown', function (e) { e.preventDefault(); });
    menu.addEventListener('pointermove', function (e) {
      var el = e.target.closest('.cselect__option');
      if (el && !items[+el.getAttribute('data-index')].disabled && +el.getAttribute('data-index') !== active) {
        setActive(+el.getAttribute('data-index'), false);
      }
    });
    menu.addEventListener('click', function (e) {
      var el = e.target.closest('.cselect__option');
      if (!el || items[+el.getAttribute('data-index')].disabled) return;
      choose(+el.getAttribute('data-index'));
      close(true);
    });

    // Clic sur le <label for> : le focus va au bouton
    select.addEventListener('focus', function () { trigger.focus(); });
    select.addEventListener('change', sync);
    if (select.form) {
      select.form.addEventListener('reset', function () { setTimeout(sync, 0); });
    }

    // Modifications faites par les autres scripts
    ['value', 'selectedIndex'].forEach(function (prop) {
      var desc = prop === 'value' ? valueDesc : indexDesc;
      Object.defineProperty(select, prop, {
        configurable: true,
        enumerable: true,
        get: function () { return desc.get.call(this); },
        set: function (v) { desc.set.call(this, v); sync(); }
      });
    });
    new MutationObserver(function () {
      if (rebuildQueued) return;
      rebuildQueued = true;
      Promise.resolve().then(build);
    }).observe(select, {
      childList: true, subtree: true, characterData: true, attributes: true,
      attributeFilter: ['disabled', 'label', 'selected', 'hidden', 'aria-invalid']
    });

    var api = { open: open, close: close, sync: sync, rebuild: build, select: select, menu: menu };
    select.gtcSelect = api;
    instances.push(api);
    build();
  }

  var instances = [];

  function enhanceAll(root) {
    if (root && root.matches && root.matches('select')) { enhance(root); return; }
    (root || document).querySelectorAll('select').forEach(enhance);
  }

  window.GTCSelect = { enhance: enhanceAll };
  enhanceAll(document);

  /*
   * Contenu ajouté ou retiré par les autres scripts (navigation partielle, listes construites en JavaScript,
   * fenêtres remplies à la volée) : les nouveaux <select> sont transformés automatiquement, et la liste d'un
   * select retiré de la page est supprimée avec lui.
   */
  var pending = false;
  var added = [];
  new MutationObserver(function (records) {
    var removed = false;
    records.forEach(function (r) {
      r.addedNodes.forEach(function (n) { if (n.nodeType === 1 && n.tagName !== 'OPTION') added.push(n); });
      if (r.removedNodes.length) removed = true;
    });
    if (pending || (!added.length && !removed)) return;
    pending = true;
    setTimeout(function () {
      pending = false;
      var nodes = added;
      added = [];
      nodes.forEach(function (n) { if (n.isConnected) enhanceAll(n); });
      instances = instances.filter(function (it) {
        if (it.select.isConnected) return true;
        it.close(false);
        it.menu.remove();
        return false;
      });
    }, 0);
  }).observe(document.body, { childList: true, subtree: true });
})();
