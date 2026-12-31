/**
 * Annonces & Vœux Clients — modèles de flyers : logo, globe (ou 2027) et message, mis en page par modèle.
 *
 * Le logo et le « 2027 » viennent de l'affiche validée (tracés vectoriels, recolorés selon le modèle) ; le message
 * choisi est écrit avec les polices de l'affiche. Chaque modèle s'adapte aux quatre formats.
 * Six modèles sont ici, les autres formes et les dessins des événements dans annonces-formes.js (chargé avant).
 * L'année (« 2027 », ou celle choisie dans la page) n'est que sur ces six modèles, avec un message de vœux et sans le réglage « sansAnnee ». Partout ailleurs :
 * le globe GTC, le dessin de l'événement et un texte sans année, donc utilisables chaque année.
 * Appelé par annonces-studio.js, sauf pour l'affiche validée d'origine (modèle classique + message validé).
 *
 *   GTCModeles.setup({poster, fonts, messages})   adresses et messages (dashboard/annonces.php)
 *   GTCModeles.load()                             → Promise : tracés et polices prêts
 *   GTCModeles.paint(ctx, W, H, visuel, decorer)  dessin ; decorer(zones, palette) est appelé entre le fond et le texte
 */
(function () {
  'use strict';

  var Formes = window.GTCFormes;
  var config = null, ready = null, parts = null;
  var BLUE = '#04479D', GREEN = '#089547', PINK = '#A2217F', NAVY = '#14204A', GOLD = '#E8C15A';
  var TITLE = '"GTC Playfair", Georgia, serif', TEXT = '"GTC Montserrat", Inter, Arial, sans-serif';

  /* Cadres mesurés dans l'affiche d'origine : [x, y, largeur, hauteur] */
  var BOX = { logo: [162, 148, 439, 84], annee: [56, 343, 644, 188], globe: [205, 338, 200, 194], embleme: [205, 338, 200, 194] };
  var TRACES = { logo: [0, 1], annee: [2, 3, 4, 5, 6, 7], globe: [3], embleme: [3, 4, 5] };   // rang des tracés dans le fichier SVG

  function load() {
    if (!ready) {
      ready = Promise.all([
        fetch(config.poster).then(function (r) { if (!r.ok) throw new Error('Affiche introuvable'); return r.text(); }).then(function (svg) {
          var nodes = new DOMParser().parseFromString(svg, 'image/svg+xml').querySelectorAll('g > path, g > circle');
          parts = Array.prototype.map.call(nodes, function (n) {
            var p = new Path2D(), num = function (k) { return parseFloat(n.getAttribute(k)); };
            if (n.tagName === 'circle') p.arc(num('cx'), num('cy'), num('r'), 0, 6.2832);
            else {
              var t = /translate\(([-\d.]+) ([-\d.]+)\) scale\(([-\d.]+) ([-\d.]+)\)/.exec(n.getAttribute('transform') || '');
              p.addPath(new Path2D(n.getAttribute('d')), t ? new DOMMatrix([+t[3], 0, 0, +t[4], +t[1], +t[2]]) : new DOMMatrix());
            }
            return { path: p, fill: n.getAttribute('fill'), rule: n.getAttribute('fill-rule') || 'nonzero' };
          });
        }),
        Promise.all(config.fonts.map(function (f) {
          return new FontFace(f.family, 'url(' + f.url + ')', { weight: f.weight, style: f.style }).load().then(function (face) { document.fonts.add(face); });
        }))
      ]).catch(function (e) { ready = null; throw e; });
    }
    return ready;
  }

  function yearOf(v) { return v.annee || '2027'; }
  /** Le modèle affiche-t-il l'année avec un message de vœux ? */
  function showsYear(v) { return !v.sansAnnee && !(MODELES[v.modele] || MODELES.classique).place; }

  function message(v) {
    var m = v.message === 'perso' ? null : config.messages[v.message] || config.messages.valide;
    m = m || { titre: (v.titre || '').trim(), texte: (v.texte || '').trim(), signature: (v.signe || '').trim(), motif: v.motif || 'annee' };
    if (m.motif !== 'annee') return m;
    if (showsYear(v)) return { titre: m.titre, texte: v.message === 'perso' ? m.texte : m.texte.replace(/2027/g, yearOf(v)), signature: m.signature, motif: 'annee' };
    return { titre: m.titre, texte: m.annuel || m.texte, signature: m.signature, motif: 'aucun' };
  }

  /** Dessine une partie de l'affiche, largeur w, coin haut gauche (x, y). ink : {couleur d'origine: couleur}. */
  function part(ctx, name, x, y, w, ink) {
    var b = BOX[name], s = w / b[2];
    ctx.save();
    ctx.translate(x - b[0] * s, y - b[1] * s);
    ctx.scale(s, s);
    TRACES[name].forEach(function (i) {
      ctx.fillStyle = (ink && (ink[parts[i].fill] || ink.all)) || parts[i].fill;
      ctx.fill(parts[i].path, parts[i].rule);
    });
    ctx.restore();
  }
  /** L'année, avec le globe à la place du premier zéro. Les tracés de l'affiche donnent le 2 et le 7 ; les autres chiffres
      viennent de Montserrat, resserrée pour avoir le même dessin. Largeur w au plus, coin haut gauche (x, y). */
  function year(ctx, annee, x, y, w, ink, left) {
    if (annee === '2027') return part(ctx, 'annee', x, y, w, ink);
    var b = BOX.annee, NARROW = 0.885, GAP = 11.5, BASE = 529.5, end = 414.5 - GAP;
    ctx.save();
    ctx.font = '800 260.4px ' + TEXT;
    ctx.textAlign = 'left';
    ctx.textBaseline = 'alphabetic';
    var digits = annee.slice(2).split('').map(function (d) {
      var t = ctx.measureText(d), at = end + GAP;
      end = at + (t.actualBoundingBoxLeft + t.actualBoundingBoxRight) * NARROW;
      return { text: d, x: at + t.actualBoundingBoxLeft * NARROW };
    });
    var s = w / Math.max(b[2], end - b[0]);
    ctx.translate(x + (left ? 0 : (w - (end - b[0]) * s) / 2) - b[0] * s, y + (heightOf('annee', w) - b[3] * s) / 2 - b[1] * s);
    ctx.scale(s, s);
    [2, 3, 4, 5].forEach(function (i) {   // premier 2 et globe
      ctx.fillStyle = (ink && ink[parts[i].fill]) || parts[i].fill;
      ctx.fill(parts[i].path, parts[i].rule);
    });
    ctx.fillStyle = (ink && ink[parts[2].fill]) || parts[2].fill;
    digits.forEach(function (d) {
      ctx.save();
      ctx.translate(d.x, BASE);
      ctx.scale(NARROW, 1);
      ctx.fillText(d.text, 0, 0);
      ctx.restore();
    });
    ctx.restore();
  }
  function heightOf(name, w) { return w * BOX[name][3] / BOX[name][2]; }

  function wrap(ctx, text, max) {
    var out = [];
    text.replace(/ ([:;?!»])/g, '\u00A0$1').split('\n').forEach(function (line) {
      var cur = '';
      line.split(' ').forEach(function (word) {
        var next = cur ? cur + ' ' + word : word;
        if (cur && ctx.measureText(next).width > max) { out.push(cur); cur = word; } else cur = next;
      });
      out.push(cur);
    });
    return out;
  }

  /** Lignes équilibrées : la largeur diminue tant que le nombre de lignes reste le même (pas de mot seul à la fin). */
  function balance(ctx, text, max) {
    var lines = wrap(ctx, text, max), n = lines.length;
    for (var w = max * 0.96, next; n > 1 && w > max * 0.5 && (next = wrap(ctx, text, w)).length === n; w -= max * 0.04) {
      if (next.some(function (l) { return ctx.measureText(l).width > w; })) break;
      lines = next;
    }
    return lines;
  }

  /** Dessin de l'événement, titre, texte et signature dans une boîte : la taille baisse jusqu'à ce que tout tienne. */
  function compose(ctx, m, box, size, M) {
    var k = 1, r;
    do {
      var T = size * 2.75 * k, B = size * k, S = size * 0.8 * k, items = [], h = 0;
      if (Formes.connait(m.motif)) items.push({ kind: 'motif', name: m.motif, w: B * 3.1, h: B * 3.7 });
      if (m.titre && M.gras) {
        T = size * 3 * k;
        var caps = m.titre.toLocaleUpperCase('fr'), big = function () { ctx.font = '800 ' + T + 'px ' + TEXT; return wrap(ctx, caps, box.w); }, lines = big();
        var widest = Math.max.apply(null, lines.map(function (l) { return ctx.measureText(l).width; }));
        if (widest > box.w) { T *= box.w / widest; lines = big(); }
        lines.forEach(function (l) { items.push({ kind: 'titre', text: l, size: T, h: T * 1.08, font: '800 ' + T + 'px ' + TEXT }); });
      } else if (m.titre) {
        ctx.font = 'italic 500 ' + T + 'px ' + TITLE;
        var tw = ctx.measureText(m.titre).width;
        if (tw > box.w) T *= box.w / tw;
        items.push({ kind: 'titre', text: m.titre, size: T, h: T * (M.ruban ? 1.55 : 1.3), font: 'italic 500 ' + T + 'px ' + TITLE });
      }
      if (m.texte) {
        ctx.font = '400 ' + B + 'px ' + TEXT;
        balance(ctx, m.texte, box.textW).forEach(function (l, i) {
          items.push({ kind: 'texte', text: l, size: B, h: B * 1.62, gap: i || !m.titre ? 0 : B * (M.ruban ? 1.35 : 0.75), font: '400 ' + B + 'px ' + TEXT });
        });
      }
      if (m.signature) {
        ctx.font = '600 ' + S + 'px ' + TEXT;
        S *= Math.min(1, box.w / ctx.measureText(m.signature).width);
        items.push({ kind: 'signature', text: m.signature, size: S, h: S * 1.4, gap: B * 0.95, font: '600 ' + S + 'px ' + TEXT });
      }
      items.forEach(function (i) { h += i.h + (i.gap || 0); });
      r = { items: items, h: h };
      k -= 0.04;
    } while (h > box.h && k > 0.4);
    return r;
  }

  /** Ruban derrière un titre, avec ses deux pans repliés. */
  function band(ctx, i, box, u, M) {
    var pad = 30 * u, x = Math.max(box.x - pad, i.x - 60 * u), w = box.x * 2 + box.w - 2 * x, y = i.top, h = i.h * 0.94, low = h * 0.2, tail = 34 * u;
    [[x, -1], [x + w, 1]].forEach(function (s) {
      ctx.fillStyle = M.pli;
      ctx.beginPath();
      ctx.moveTo(s[0] - s[1] * tail, y + low);
      ctx.lineTo(s[0] + s[1] * tail, y + low);
      ctx.lineTo(s[0] + s[1] * tail * 0.45, y + low + h / 2);
      ctx.lineTo(s[0] + s[1] * tail, y + low + h);
      ctx.lineTo(s[0] - s[1] * tail, y + low + h);
      ctx.fill();
    });
    ctx.fillStyle = M.ruban;
    ctx.fillRect(x, y, w, h);
  }

  function rounded(ctx, x, y, w, h, r) { ctx.beginPath(); ctx.roundRect(x, y, w, h, r); }
  function dot(ctx, x, y, r, color) { ctx.fillStyle = color; ctx.beginPath(); ctx.arc(x, y, r, 0, 6.2832); ctx.fill(); }

  var WHITE_INK = {}; WHITE_INK[BLUE] = '#FFFFFF'; WHITE_INK[GREEN] = '#7FE0A8'; WHITE_INK[PINK] = GOLD;
  var NAVY_GOLD = {}; NAVY_GOLD[BLUE] = NAVY; NAVY_GOLD[PINK] = '#C2952F';

  /* Modèles. ink : couleurs du logo et du 2027 · colors : titre, texte, signature · palette : décorations
     order 'message' : le message passe avant le 2027 · align 'left' : tout à gauche */
  var MODELES = {
    classique: { colors: [GREEN, NAVY, NAVY], palette: 'clair',
      fond: function (ctx, W, H) { ctx.fillStyle = '#FFFFFF'; ctx.fillRect(0, 0, W, H); } },

    nuit: { ink: WHITE_INK, colors: [GOLD, '#E9EFF8', GOLD], palette: 'sombre',
      fond: function (ctx, W, H, u) {
        ctx.fillStyle = '#0A1E3F';
        ctx.fillRect(0, 0, W, H);
        ctx.globalAlpha = 0.05;   // grand globe en filigrane
        var w = Math.min(W, H) * 1.15;
        part(ctx, 'globe', W - w * 0.62, H - w * 0.66, w, { all: '#FFFFFF' });
        ctx.globalAlpha = 1;
        ctx.strokeStyle = 'rgba(232, 193, 90, 0.75)';
        ctx.lineWidth = 2.5 * u;
        rounded(ctx, 34 * u, 34 * u, W - 68 * u, H - 68 * u, 22 * u);
        ctx.stroke();
      } },

    dore: { ink: NAVY_GOLD, colors: ['#9A7116', NAVY, '#9A7116'], palette: 'clair',
      fond: function (ctx, W, H, u) {
        ctx.fillStyle = '#FCF7EA';
        ctx.fillRect(0, 0, W, H);
        ctx.strokeStyle = '#C9A24A';
        ctx.lineWidth = 7 * u;
        ctx.strokeRect(30 * u, 30 * u, W - 60 * u, H - 60 * u);
        ctx.lineWidth = 2 * u;
        ctx.strokeRect(46 * u, 46 * u, W - 92 * u, H - 92 * u);
        [[46, 46], [W / u - 46, 46], [46, H / u - 46], [W / u - 46, H / u - 46]].forEach(function (c) {   // losanges aux angles
          ctx.save();
          ctx.translate(c[0] * u, c[1] * u);
          ctx.rotate(Math.PI / 4);
          ctx.fillStyle = '#FCF7EA';
          ctx.fillRect(-19 * u, -19 * u, 38 * u, 38 * u);
          ctx.fillStyle = '#C9A24A';
          ctx.fillRect(-11 * u, -11 * u, 22 * u, 22 * u);
          ctx.restore();
        });
      } },

    bandeau: { ink: WHITE_INK, colors: [GREEN, NAVY, BLUE], palette: 'mixte', bloc: true,
      fond: function (ctx, W, H, u, L) {
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(0, 0, W, H);
        [[34, PINK], [20, GREEN], [0, BLUE]].forEach(function (s) {   // bloc bleu à bord courbe, liseré vert et magenta
          ctx.fillStyle = s[1];
          ctx.beginPath();
          if (L.two) {
            var x = L.cut + s[0] * u;
            ctx.moveTo(0, 0);
            ctx.lineTo(x - 26 * u, 0);
            ctx.quadraticCurveTo(x + 38 * u, H / 2, x - 26 * u, H);
            ctx.lineTo(0, H);
          } else {
            var y = L.cut + s[0] * u;
            ctx.moveTo(0, 0);
            ctx.lineTo(W, 0);
            ctx.lineTo(W, y - 40 * u);
            ctx.quadraticCurveTo(W / 2, y + 50 * u, 0, y - 40 * u);
          }
          ctx.fill();
        });
      } },

    emeraude: { ink: WHITE_INK, colors: ['#F6D98A', '#F1F8F4', '#F6D98A'], palette: 'sombre', order: 'message',
      fond: function (ctx, W, H, u) {
        ctx.fillStyle = '#0A5638';
        ctx.fillRect(0, 0, W, H);
        ctx.strokeStyle = 'rgba(255, 255, 255, 0.07)';   // grands cercles discrets
        ctx.lineWidth = 44 * u;
        [0.42, 0.62, 0.82].forEach(function (r) { ctx.beginPath(); ctx.arc(W, 0, Math.min(W, H) * r, 0, 6.2832); ctx.stroke(); });
        ctx.fillStyle = '#F6D98A';
        ctx.fillRect(0, H - 16 * u, W, 16 * u);
      } },

    moderne: { colors: [GREEN, NAVY, BLUE], palette: 'clair', align: 'left',
      fond: function (ctx, W, H, u, L) {
        ctx.fillStyle = '#F4F8FD';
        ctx.fillRect(0, 0, W, H);
        var k = L.two ? 0.4 : 1;
        dot(ctx, W, 0, 250 * u * k, BLUE);
        dot(ctx, W - 262 * u * k, 62 * u * k, 30 * u * k, PINK);
        dot(ctx, W, H, 205 * u * k, GREEN);
        ctx.strokeStyle = '#BFD6F2';
        ctx.lineWidth = 20 * u * k;
        ctx.beginPath();
        ctx.arc(W, H, 262 * u * k, 0, 6.2832);
        ctx.stroke();
        ctx.fillStyle = BLUE;
        ctx.fillRect(0, 0, 18 * u, H);
      } }
  };

  Object.keys(Formes.MODELES).forEach(function (k) { MODELES[k] = Formes.MODELES[k]; });

  /** Places du logo, du 2027 et du message. Unité u : 1/1080 de la largeur (portrait, carré), 1/628 de la hauteur (larges). */
  function layout(W, H, M) {
    var ratio = W / H, two = ratio > 1.3, u = two ? H / 628 : W / 1080, w = W / u, left = M.align === 'left', first = M.order === 'message';
    var L = { u: u, two: two }, at = function (c, width) { return c - width / 2; };
    if (M.place) {
      L = M.place(two ? 't' : ratio > 0.9 ? 'c' : 'p', w, H / u);
      L.u = u;
      L.two = two;
      return L;
    }
    if (two) {
      var a = w * (first ? 0.745 : 0.265), b = w * (first ? 0.285 : 0.755), aw = w * 0.39, bw = w * (first ? 0.42 : 0.37);
      L.logo = [left ? 62 : at(a, aw * 0.72), 158, aw * 0.72];
      L.annee = [left ? 62 : at(a, aw), 316, aw];
      L.box = { x: at(b, bw), y: 104, w: bw, h: 420, size: 24 };
      L.cut = w * 0.515 * u;
    } else if (ratio > 0.9) {
      L.logo = first ? [at(540, 400), 96, 400] : M.bloc ? [at(540, 430), 96, 430] : left ? [84, 100, 430] : [at(540, 480), 96, 480];
      L.annee = first ? [at(540, 600), 806, 600] : M.bloc ? [at(540, 700), 236, 700] : left ? [84, 262, 700] : [at(540, 700), 300, 700];
      L.box = { x: left ? 84 : 170, y: first ? 210 : M.bloc ? 560 : left ? 512 : 545, w: 740, textW: left ? 720 : 640, h: first ? 540 : 440, size: 30 };
      L.cut = 520 * u;
    } else {
      L.logo = first ? [at(540, 500), 140, 500] : M.bloc ? [at(540, 540), 150, 540] : left ? [96, 150, 520] : [at(540, 585), 190, 585];
      L.annee = first ? [at(540, 720), 1080, 720] : M.bloc ? [at(540, 850), 375, 850] : left ? [96, 420, 820] : [at(540, 840), 440, 840];
      L.box = { x: left ? 96 : 150, y: first ? 330 : M.bloc ? 830 : left ? 740 : 770, w: 780, textW: left ? 740 : 640, h: first ? 660 : 500, size: 34 };
      L.cut = 720 * u;
    }
    return L;
  }

  /** Globe GTC dans ses couleurs, posé sur un disque blanc quand le fond est coloré. g : [centre x, centre y, diamètre]. */
  function globe(ctx, g, onDisc) {
    var d = onDisc ? g[2] * 0.72 : g[2];
    if (onDisc) dot(ctx, g[0], g[1], g[2] / 2, '#FFFFFF');
    part(ctx, 'embleme', g[0] - d / 2, g[1] - heightOf('embleme', d) / 2, d);
  }

  function paint(ctx, W, H, v, decorate) {
    var M = MODELES[v.modele] || MODELES.classique, m = message(v), first = M.order === 'message', L = layout(W, H, M), u = L.u, left = M.align === 'left';
    ctx.save();
    if (M.place) {
      ctx.scale(u, u);
      M.fond(ctx, W / u, H / u, L.two ? 't' : W / H > 0.9 ? 'c' : 'p', L);
    } else M.fond(ctx, W, H, u, L);
    ctx.restore();
    var onDisc = M.place ? M.disque : M.palette !== 'clair';
    if (!M.place && m.motif !== 'annee') {   // événement : le globe prend la place du 2027
      var ah = heightOf('annee', L.annee[2]), d = ah * (L.two ? 1.6 : 1.3);
      L.globe = [L.annee[0] + (left ? d : L.annee[2]) / 2, L.annee[1] + ah / 2 - (W / H > 0.9 && !L.two && !M.bloc && !first ? 26 : 0), d];
      L.annee = null;
    }
    if (L.globe) L.globe = L.globe.map(function (n) { return n * u; });

    var b = L.box, box = { x: b.x * u, y: b.y * u, w: b.w * u, h: b.h * u, textW: (b.textW || b.w) * u };
    var c = compose(ctx, m, box, b.size * u, M), y = box.y + (left && !L.two ? 0 : (box.h - c.h) / 2);
    var zones = [L.logo, L.annee].map(function (p, i) {
      if (!p) return [(L.globe[0] - L.globe[2] / 2) / W, (L.globe[1] - L.globe[2] / 2) / H, (L.globe[0] + L.globe[2] / 2) / W, (L.globe[1] + L.globe[2] / 2) / H];
      return [p[0] * u / W, p[1] * u / H, (p[0] + p[2]) * u / W, (p[1] + heightOf(i ? 'annee' : 'logo', p[2])) * u / H];
    });
    c.items.forEach(function (i) {
      ctx.font = i.font;
      var w = i.w || ctx.measureText(i.text).width;
      y += i.gap || 0;
      i.x = left ? box.x : box.x + (box.w - w) / 2;
      i.y = y + i.h / 2;
      i.w = w;
      i.top = y;
      if (i.text || i.name) zones.push([i.x / W, y / H, (i.x + w) / W, (y + i.h) / H]);
      y += i.h;
    });
    decorate(zones, M.palette);

    part(ctx, 'logo', L.logo[0] * u, L.logo[1] * u, L.logo[2] * u, M.ink);
    if (L.globe) globe(ctx, L.globe, onDisc);
    else year(ctx, yearOf(v), L.annee[0] * u, L.annee[1] * u, L.annee[2] * u, M.ink, left);
    ctx.textBaseline = 'middle';
    ctx.textAlign = 'left';
    c.items.forEach(function (i) {
      if (i.kind === 'motif') return Formes.motif(ctx, i.name, i.x, i.top, i.w, M.motif || M.colors[0]);
      if (i.kind === 'titre' && M.ruban) band(ctx, i, box, u, M);
      ctx.font = i.font;
      ctx.fillStyle = M.colors[{ titre: 0, texte: 1, signature: 2 }[i.kind]];
      ctx.fillText(i.text, i.x, i.y);
    });
  }

  window.GTCModeles = {
    setup: function (c) { config = c; },
    load: load,
    paint: paint,
    message: message,
    showsYear: showsYear,
    /** Affiche validée d'origine : dessinée par le studio à partir de son fichier, sans rien recomposer. */
    isOriginal: function (v) { return (v.modele || 'classique') === 'classique' && (v.message || 'valide') === 'valide' && !v.sansAnnee && yearOf(v) === '2027'; }
  };
})();
