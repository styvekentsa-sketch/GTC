/**
 * Annonces & Vœux Clients — dessin du visuel dans un canevas (aperçus et export PNG).
 *
 * L'affiche validée est vectorielle, avec une composition par format : elle reste nette à toute définition.
 * Les autres modèles et messages sont composés par annonces-modeles.js et annonces-formes.js.
 * Le fichier d'origine et les images envoyées sont des photos (pixels) : elles sont ajustées dans le format.
 *
 *   GTCStudio.draw(canvas, visuel, format, largeur)   → Promise<void>
 *   GTCStudio.blob(visuel, format, échelle)           → Promise<Blob>   (PNG)
 *
 * @typedef {'portrait'|'carre'|'banniere'|'large'} Format
 * @typedef {{source: 'valide'|'original'|'perso', ajust: 'contain'|'cover', marge: number, cadre: boolean,
 *            modele: string, message: string, titre: string, texte: string, signe: string, motif: string, sansAnnee: boolean, annee: string,
 *            feux: boolean, serpentins: boolean, confettis: boolean, etoiles: boolean, ballons: boolean, guirlande: boolean,
 *            filigrane: 'aucun'|'interne'|'validation'}} Visuel
 */
(function () {
  'use strict';

  var FORMATS = {
    portrait: { w: 1080, h: 1440, label: 'Portrait 3:4' },
    carre:    { w: 1080, h: 1080, label: 'Carré' },
    banniere: { w: 1200, h: 628,  label: 'Bannière' },
    large:    { w: 1920, h: 1080, label: 'Écran 16:9' }
  };
  var MARKS = { interne: 'APERÇU INTERNE', validation: 'EN ATTENTE DE VALIDATION' };
  var urls = {};      // adresse par format (affiche validée) + original + perso
  var cache = {};     // adresse → Promise<HTMLImageElement>

  function load(url) {
    if (!cache[url]) {
      cache[url] = new Promise(function (resolve, reject) {
        var img = new Image();
        img.onload = function () { resolve(img); };
        img.onerror = function () { delete cache[url]; reject(new Error('Image introuvable')); };
        img.src = url;
      });
    }
    return cache[url];
  }

  function urlFor(v, format) {
    return v.source === 'valide' ? urls[format] : urls[v.source];
  }

  /** Rectangle de l'image dans la zone (x, y, w, h) : entière (contain) ou remplissant la zone (cover). */
  function fit(iw, ih, x, y, w, h, cover) {
    var s = cover ? Math.max(w / iw, h / ih) : Math.min(w / iw, h / ih);
    return { x: x + (w - iw * s) / 2, y: y + (h - ih * s) / 2, w: iw * s, h: ih * s, s: s };
  }

  function watermark(ctx, W, H, text) {
    var size = Math.round(Math.min(W, H) * 0.05);
    ctx.save();
    ctx.translate(W / 2, H / 2);
    ctx.rotate(-Math.PI / 7);
    ctx.font = '700 ' + size + 'px Inter, Arial, sans-serif';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillStyle = 'rgba(31, 38, 48, 0.17)';
    var stepX = ctx.measureText(text).width + size * 2, stepY = size * 4.2, reach = Math.hypot(W, H) / 2;
    for (var y = -Math.ceil(reach / stepY); y * stepY <= reach; y++) {
      for (var x = -Math.ceil(reach / stepX) - 1; x * stepX <= reach + stepX; x++) {
        ctx.fillText(text, x * stepX + (y % 2 ? stepX / 2 : 0), y * stepY);
      }
    }
    ctx.restore();
  }

  /* Feux d'artifice, placés dans les blancs de chaque format : [x, y (part de l'image), rayon (part du petit côté), couleurs] */
  var FEUX = {
    portrait: [[0.12, 0.915, 0.19, 0], [0.89, 0.91, 0.205, 1], [0.5, 0.97, 0.12, 2], [0.1, 0.075, 0.18, 2], [0.93, 0.065, 0.165, 3], [0.5, 0.035, 0.09, 1], [0.05, 0.665, 0.13, 3], [0.96, 0.655, 0.12, 0]],
    carre:    [[0.09, 0.89, 0.17, 0], [0.92, 0.88, 0.18, 1], [0.08, 0.11, 0.17, 2], [0.91, 0.1, 0.18, 3], [0.06, 0.62, 0.11, 3], [0.95, 0.6, 0.1, 0], [0.5, 1, 0.075, 2]],
    banniere: [[0.045, 0.09, 0.17, 2], [0.96, 0.06, 0.14, 3], [0.07, 0.9, 0.25, 0], [0.31, 0.9, 0.18, 1], [0.52, 0.05, 0.13, 0], [0.6, 0.93, 0.15, 2], [0.945, 0.91, 0.19, 1], [0.3, 0.05, 0.11, 3]]
  };
  FEUX.large = FEUX.banniere;

  /** Tirage fixe : le dessin est toujours le même pour un format, l'aperçu est donc l'image partagée. */
  function dice(seed) { return function () { seed = (seed * 16807) % 2147483647; return seed / 2147483647; }; }

  function fireworks(ctx, W, H, format) {
    var min = Math.min(W, H), rnd = dice(27);
    ctx.save();
    ctx.lineCap = 'round';
    FEUX[format].forEach(function (f) {
      var x = f[0] * W, y = f[1] * H, R = f[2] * min, colors = [[FETE[0], FETE[3]], [FETE[3], FETE[2]], [FETE[1], FETE[0]], [FETE[2], FETE[1]]][f[3]];
      if (zones !== ZONES[format]) {   // modèles composés : le feu s'arrête avant les textes
        var free = Math.min.apply(null, zones.map(function (z) {
          return Math.hypot(Math.max(z[0] * W - x, 0, x - z[2] * W), Math.max(z[1] * H - y, 0, y - z[3] * H));
        })) - min * 0.012;
        if (free < R * 0.4) return;
        R = Math.min(R, free);
      }
      [[1, 26, colors[0]], [0.56, 16, colors[1]]].forEach(function (ring) {
        var turn = rnd() * 6.28;
        for (var i = 0; i < ring[1]; i++) {
          var a = turn + (i + rnd() * 0.35) * 6.2832 / ring[1], len = R * ring[0] * (0.78 + rnd() * 0.22), fall = R * 0.07 * ring[0];
          var at = function (t) { return [x + Math.cos(a) * len * t, y + Math.sin(a) * len * t + fall * t * t]; };
          ctx.strokeStyle = ctx.fillStyle = ring[2];
          for (var s = 0; s < 6; s++) {   // traînée : plus nette et plus épaisse vers la pointe
            var p = at(0.24 + s * 0.12), q = at(0.24 + (s + 1) * 0.12);
            ctx.globalAlpha = 0.12 + s * 0.13;
            ctx.lineWidth = R * (0.006 + s * 0.0026);
            ctx.beginPath();
            ctx.moveTo(p[0], p[1]);
            ctx.lineTo(q[0], q[1]);
            ctx.stroke();
          }
          var tip = at(1.04);
          ctx.globalAlpha = 0.95;
          ctx.beginPath();
          ctx.arc(tip[0], tip[1], R * (0.017 + rnd() * 0.011), 0, 6.2832);
          ctx.fill();
        }
      });
    });
    ctx.restore();
  }

  /* Zones du logo et des textes [gauche, haut, droite, bas] (part de l'image) : confettis et étoiles les évitent */
  var ZONES = {
    portrait: [[0.22, 0.13, 0.78, 0.24], [0.09, 0.31, 0.91, 0.52], [0.19, 0.57, 0.82, 0.68], [0.21, 0.71, 0.79, 0.825], [0.32, 0.845, 0.68, 0.88]],
    carre:    [[0.27, 0.085, 0.73, 0.185], [0.11, 0.245, 0.89, 0.485], [0.23, 0.545, 0.78, 0.65], [0.22, 0.695, 0.78, 0.83], [0.32, 0.87, 0.68, 0.91]],
    banniere: [[0.1, 0.2, 0.44, 0.35], [0.05, 0.44, 0.49, 0.7], [0.51, 0.19, 0.53, 0.8], [0.56, 0.21, 0.95, 0.36], [0.55, 0.45, 0.97, 0.64], [0.61, 0.72, 0.9, 0.78]]
  };
  ZONES.large = ZONES.banniere;
  /* Bleu, vert, magenta, or : plus clairs sur les modèles à fond sombre */
  var PALETTES = { clair: ['#1F6FD0', '#18A558', '#B8358E', '#E5A50A'], sombre: ['#6FB1FF', '#6BDB9B', '#F08CCB', '#FFD15C'], mixte: ['#4C9BF0', '#2DB56A', '#E05BB0', '#F0B429'] };
  var FETE = PALETTES.clair, zones = [];   // réglés avant chaque dessin (decorate)

  /** Décorations cochées, dessinées sur le fond ; taken : zones du logo et des textes. */
  function decorate(ctx, W, H, format, v, taken, palette) {
    zones = taken;
    FETE = PALETTES[palette];
    Object.keys(DECORS).forEach(function (k) {
      if (!v[k]) return;
      ctx.save();
      DECORS[k](ctx, W, H, format);
      ctx.restore();
    });
  }
  /** Vrai si le rectangle (parts de l'image) touche un texte ou le logo. */
  function covers(x0, y0, x1, y1) { return zones.some(function (z) { return x1 > z[0] && x0 < z[2] && y1 > z[1] && y0 < z[3]; }); }

  /** Points répartis au hasard, hors des textes et à distance les uns des autres. */
  function scatter(rnd, W, H, count, pad, gap) {
    var out = [];
    for (var tries = 0; out.length < count && tries < count * 60; tries++) {
      var x = rnd() * W, y = rnd() * H;
      var busy = zones.some(function (z) { return x > z[0] * W - pad && x < z[2] * W + pad && y > z[1] * H - pad && y < z[3] * H + pad; })
        || out.some(function (p) { return Math.hypot(p.x - x, p.y - y) < gap; });
      if (!busy) out.push({ x: x, y: y });
    }
    return out;
  }

  function confettis(ctx, W, H) {
    var u = Math.min(W, H) / 1080, rnd = dice(91);
    scatter(rnd, W, H, 130, 20 * u, 34 * u).forEach(function (p, i) {
      ctx.save();
      ctx.translate(p.x, p.y);
      ctx.rotate(rnd() * 6.28);
      ctx.fillStyle = ctx.strokeStyle = FETE[i % 4];
      var s = (9 + rnd() * 9) * u;
      ctx.beginPath();
      if (i % 5 === 0) { ctx.arc(0, 0, s * 0.45, 0, 6.2832); ctx.fill(); }
      else if (i % 5 === 1) { ctx.lineWidth = 3.4 * u; ctx.lineCap = 'round'; ctx.arc(0, 0, s * 0.8, 0, 2.6); ctx.stroke(); }
      else ctx.fillRect(-s * 0.7, -s * 0.3, s * 1.4, s * 0.6);
      ctx.restore();
    });
  }

  function etoiles(ctx, W, H) {
    var u = Math.min(W, H) / 1080, rnd = dice(45);
    scatter(rnd, W, H, 34, 34 * u, 92 * u).forEach(function (p, i) {
      var thin = i % 3 === 1, tips = thin ? 4 : 5, R = (i % 4 ? 15 + rnd() * 11 : 30 + rnd() * 10) * u, turn = thin ? 0 : rnd() * 0.8 - 0.4;
      ctx.fillStyle = i % 6 === 5 ? FETE[0] : i % 2 ? '#F2BC2B' : FETE[3];
      ctx.beginPath();
      for (var k = 0; k < tips * 2; k++) {
        var a = turn - 1.5708 + k * Math.PI / tips, r = k % 2 ? R * (thin ? 0.22 : 0.44) : R;
        ctx.lineTo(p.x + Math.cos(a) * r, p.y + Math.sin(a) * r);
      }
      ctx.closePath();
      ctx.fill();
    });
  }

  /* Ballons : [x, y (part de l'image), rayon (part du petit côté), couleur] */
  var BALLONS = {
    portrait: [[0.155, 0.8, 0.05, 3], [0.065, 0.765, 0.058, 0], [0.12, 0.87, 0.056, 2], [0.85, 0.8, 0.05, 1], [0.935, 0.755, 0.058, 3], [0.885, 0.865, 0.056, 0]],
    carre:    [[0.15, 0.78, 0.045, 3], [0.065, 0.72, 0.052, 0], [0.11, 0.86, 0.052, 2], [0.85, 0.77, 0.045, 1], [0.935, 0.71, 0.052, 3], [0.89, 0.85, 0.052, 0]],
    banniere: [[0.135, 0.83, 0.058, 3], [0.045, 0.8, 0.066, 0], [0.09, 0.89, 0.06, 2], [0.925, 0.85, 0.056, 1], [0.97, 0.76, 0.06, 3], [0.5, 0.89, 0.05, 0], [0.54, 0.87, 0.05, 2]]
  };
  BALLONS.large = BALLONS.banniere;
  function ballons(ctx, W, H, format) {
    var min = Math.min(W, H);
    var list = BALLONS[format].filter(function (b) { var rx = b[2] * min / W, ry = b[2] * min / H; return !covers(b[0] - rx, b[1] - ry * 1.1, b[0] + rx, b[1] + ry * 1.36); });
    list.forEach(function (b, i) {   // ficelles d'abord, derrière tous les ballons
      var x = b[0] * W, y = b[1] * H, r = b[2] * min, side = i % 2 ? 1 : -1;
      ctx.strokeStyle = '#A9B4C2';
      ctx.lineWidth = min * 0.0022;
      ctx.beginPath();
      ctx.moveTo(x, y + r * 1.3);
      ctx.bezierCurveTo(x + side * r * 0.5, y + r * 2, x - side * r * 0.5, y + r * 2.8, x, Math.max(H, y + r * 4));
      ctx.stroke();
    });
    list.forEach(function (b) {
      var x = b[0] * W, y = b[1] * H, r = b[2] * min;
      ctx.fillStyle = FETE[b[3]];
      ctx.beginPath();   // corps, puis nœud
      ctx.moveTo(x, y + r * 1.2);
      ctx.bezierCurveTo(x - r * 0.62, y + r * 0.9, x - r, y + r * 0.35, x - r, y - r * 0.08);
      ctx.bezierCurveTo(x - r, y - r * 0.68, x - r * 0.56, y - r * 1.1, x, y - r * 1.1);
      ctx.bezierCurveTo(x + r * 0.56, y - r * 1.1, x + r, y - r * 0.68, x + r, y - r * 0.08);
      ctx.bezierCurveTo(x + r, y + r * 0.35, x + r * 0.62, y + r * 0.9, x, y + r * 1.2);
      ctx.moveTo(x, y + r * 1.14);
      ctx.lineTo(x - r * 0.15, y + r * 1.36);
      ctx.lineTo(x + r * 0.15, y + r * 1.36);
      ctx.fill();
      ctx.fillStyle = 'rgba(255, 255, 255, 0.45)';
      ctx.beginPath();
      ctx.ellipse(x - r * 0.42, y - r * 0.5, r * 0.13, r * 0.29, 0.55, 0, 6.2832);
      ctx.fill();
    });
  }

  function CORD() { return FETE === PALETTES.clair ? '#4A5668' : '#C3CDDB'; }
  /** Guirlande lumineuse accrochée en haut de l'image. */
  function guirlande(ctx, W, H, format) {
    var min = Math.min(W, H), n = W / H > 1.3 ? 4 : 3, span = W / n, low = format === 'carre', k = 0;
    var y0 = min * 0.01, drop = min * (low ? 0.028 : 0.062), r = min * (low ? 0.0095 : 0.0125);   // carré : le logo est plus haut
    if (zones !== ZONES[format]) {   // modèles composés : la guirlande reste au-dessus du premier élément
      var room = Math.min.apply(null, zones.map(function (z) { return z[1]; })) * H / (y0 + drop + r * 3.5);
      if (room < 1) { drop *= room; r *= Math.max(room, 0.5); }
    }
    ctx.strokeStyle = CORD();
    ctx.lineWidth = min * 0.0032;
    ctx.beginPath();
    for (var s = 0; s < n; s++) {
      ctx.moveTo(s * span, y0);
      ctx.quadraticCurveTo((s + 0.5) * span, y0 + drop * 2, (s + 1) * span, y0);
    }
    ctx.stroke();
    for (s = 0; s < n; s++) {
      for (var i = 0; i < 6; i++, k++) {
        var t = (i + 0.5) / 6, x = (s + t) * span, y = y0 + 4 * drop * t * (1 - t), c = FETE[[3, 0, 2, 1][k % 4]];
        ctx.fillStyle = c;
        ctx.globalAlpha = 0.18;   // lueur
        ctx.beginPath();
        ctx.arc(x, y + r * 2.1, r * 2.3, 0, 6.2832);
        ctx.fill();
        ctx.globalAlpha = 1;
        ctx.beginPath();
        ctx.ellipse(x, y + r * 2.1, r, r * 1.4, 0, 0, 6.2832);
        ctx.fill();
        ctx.fillStyle = CORD();
        ctx.fillRect(x - r * 0.45, y, r * 0.9, r * 0.9);
      }
    }
  }

  /* Serpentins : [x, longueur (part de la hauteur), couleur] */
  var SERPENTINS = {
    portrait: [[0.035, 0.6, 0], [0.095, 0.27, 3], [0.155, 0.16, 2], [0.965, 0.57, 1], [0.905, 0.25, 2], [0.845, 0.15, 3]],
    carre:    [[0.035, 0.62, 0], [0.095, 0.2, 3], [0.16, 0.13, 2], [0.965, 0.58, 1], [0.905, 0.19, 2], [0.84, 0.12, 3]],
    banniere: [[0.02, 0.72, 0], [0.055, 0.36, 3], [0.09, 0.17, 2], [0.982, 0.68, 1], [0.955, 0.19, 2], [0.915, 0.15, 3]]
  };
  SERPENTINS.large = SERPENTINS.banniere;
  function serpentins(ctx, W, H, format) {
    var min = Math.min(W, H), amp = min * 0.0165, wave = min * 0.062;
    ctx.lineCap = 'round';
    SERPENTINS[format].forEach(function (s, i) {
      if (covers(s[0] - amp / W, 0, s[0] + amp / W, s[1])) return;
      var end = s[1] * H, last = null;
      ctx.strokeStyle = FETE[s[2]];
      for (var y = -wave * 0.3 * (i % 3); y <= end; y += min * 0.0022) {
        var a = y / wave * 6.2832, p = [s[0] * W + Math.sin(a) * amp, y + Math.cos(a) * amp * 0.45];
        if (last) {
          ctx.lineWidth = min * (0.0035 + 0.0055 * Math.abs(Math.cos(a)));   // ruban qui tourne : plein, puis fin
          ctx.beginPath();
          ctx.moveTo(last[0], last[1]);
          ctx.lineTo(p[0], p[1]);
          ctx.stroke();
        }
        last = p;
      }
    });
  }

  /* Décorations à cocher, de la plus lointaine à la plus proche. Mêmes clés : ANNONCE_DECORS (includes/annonces.php). */
  var DECORS = { feux: fireworks, serpentins: serpentins, confettis: confettis, etoiles: etoiles, ballons: ballons, guirlande: guirlande };

  function draw(canvas, v, format, width) {
    var f = FORMATS[format], turn = canvas._turn = (canvas._turn || 0) + 1;
    var font = MARKS[v.filigrane] && document.fonts ? document.fonts.load('700 40px Inter').catch(function () {}) : null;
    var original = v.source !== 'valide' || GTCModeles.isOriginal(v);
    return Promise.all([original ? load(urlFor(v, format)) : GTCModeles.load(), font]).then(function (r) {
      if (turn !== canvas._turn) return;   // un dessin plus récent a été demandé
      var img = r[0], W = Math.round(width), H = Math.round(width * f.h / f.w), ctx = canvas.getContext('2d');
      canvas.width = W;
      canvas.height = H;
      ctx.imageSmoothingQuality = 'high';
      ctx.fillStyle = '#FFFFFF';
      ctx.fillRect(0, 0, W, H);

      var m = Math.min(W, H) * v.marge / 100;
      var box = fit(original ? img.naturalWidth : W, original ? img.naturalHeight : H, m, m, W - 2 * m, H - 2 * m, v.source !== 'valide' && v.ajust === 'cover');
      if (original) decorate(ctx, W, H, format, v, ZONES[format], 'clair');
      ctx.save();
      ctx.beginPath();
      ctx.rect(m, m, W - 2 * m, H - 2 * m);
      ctx.clip();
      if (original) {
        // le blanc de l'affiche laisse voir les décorations, le texte reste devant
        if (Object.keys(DECORS).some(function (k) { return v[k]; })) ctx.globalCompositeOperation = 'darken';
        ctx.drawImage(img, box.x, box.y, box.w, box.h);
      } else {
        ctx.translate(box.x, box.y);
        ctx.scale(box.s, box.s);
        GTCModeles.paint(ctx, W, H, v, function (taken, palette) { decorate(ctx, W, H, format, v, taken, palette); });
      }
      ctx.restore();

      if (v.cadre) {   // deux filets aux couleurs de l'affiche, dans la marge
        var unit = Math.min(W, H) / 1000, at = 22 * unit;
        ctx.lineWidth = 5 * unit;
        ctx.strokeStyle = '#04479D';
        ctx.strokeRect(at, at, W - 2 * at, H - 2 * at);
        ctx.lineWidth = 2 * unit;
        ctx.strokeStyle = '#089547';
        ctx.strokeRect(at + 9 * unit, at + 9 * unit, W - 2 * at - 18 * unit, H - 2 * at - 18 * unit);
      }
      if (MARKS[v.filigrane]) watermark(ctx, W, H, MARKS[v.filigrane]);
    });
  }

  window.GTCStudio = {
    FORMATS: FORMATS,
    setSources: function (map) { Object.keys(map).forEach(function (k) { urls[k] = map[k]; }); },
    draw: draw,
    /** Agrandissement de l'image à l'export (1 = pixels d'origine) ; 0 pour l'affiche vectorielle. */
    upscale: function (v, format, scale) {
      if (v.source === 'valide') return Promise.resolve(0);
      return load(urlFor(v, format)).then(function (img) {
        var f = FORMATS[format], m = Math.min(f.w, f.h) * v.marge / 50;
        return fit(img.naturalWidth, img.naturalHeight, 0, 0, f.w - m, f.h - m, v.ajust === 'cover').s * scale;
      });
    },
    blob: function (v, format, scale) {
      var c = document.createElement('canvas');
      return draw(c, v, format, FORMATS[format].w * scale).then(function () {
        return new Promise(function (resolve, reject) {
          c.toBlob(function (b) { if (b) resolve(b); else reject(new Error('Export impossible')); }, 'image/png');
        });
      });
    }
  };
})();
