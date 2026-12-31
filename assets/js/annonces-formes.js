/**
 * Annonces & Vœux Clients — formes supplémentaires des flyers et petits dessins des événements.
 *
 * Complète annonces-modeles.js (chargé juste après), qui compose le logo, le globe et le message.
 * Chaque forme décrit son fond et ses places dans une unité commune : largeur 1080 (portrait, carré) ou
 * hauteur 628 (bannière, écran large). Le globe GTC est toujours présent, dans ses couleurs d'origine,
 * et l'année n'est jamais écrite : ces modèles servent chaque année.
 *
 *   k : 'p' portrait · 'c' carré · 't' formats larges ; w, h : dimensions dans l'unité
 *   place(k, w, h) → { logo: [x, y, largeur], globe: [centre x, centre y, diamètre], box: message }
 *   disque : globe posé sur un disque blanc · ruban : titre sur un ruban · gras : titre en grandes capitales
 */
(function () {
  'use strict';

  var BLUE = '#04479D', GREEN = '#089547', PINK = '#A2217F', NAVY = '#14204A', GOLD = '#E8C15A';
  var WHITE = {}; WHITE[BLUE] = '#FFFFFF'; WHITE[GREEN] = '#7FE0A8'; WHITE[PINK] = GOLD;

  function fill(ctx, color, x, y, w, h) { ctx.fillStyle = color; ctx.fillRect(x, y, w, h); }
  function disc(ctx, color, x, y, r) { ctx.fillStyle = color; ctx.beginPath(); ctx.arc(x, y, r, 0, 6.2832); ctx.fill(); }
  function ring(ctx, color, x, y, r, width) { ctx.strokeStyle = color; ctx.lineWidth = width; ctx.beginPath(); ctx.arc(x, y, r, 0, 6.2832); ctx.stroke(); }
  function poly(ctx, color, points) {
    ctx.fillStyle = color;
    ctx.beginPath();
    points.forEach(function (p) { ctx.lineTo(p[0], p[1]); });
    ctx.closePath();
    ctx.fill();
  }
  function card(ctx, color, x, y, w, h, r) { ctx.fillStyle = color; ctx.beginPath(); ctx.roundRect(x, y, w, h, r); ctx.fill(); }
  function hexagon(ctx, x, y, r, color, line) {
    ctx.beginPath();
    for (var i = 0; i < 6; i++) ctx.lineTo(x + r * Math.cos(i * 1.0472 + 0.5236), y + r * Math.sin(i * 1.0472 + 0.5236));
    ctx.closePath();
    if (line) { ctx.strokeStyle = color; ctx.lineWidth = line; ctx.stroke(); } else { ctx.fillStyle = color; ctx.fill(); }
  }
  /** Carreau de mosaïque : 0 quart de disque, 1 demi-disque, 2 disque, 3 triangle ; tourné de « turn » quarts de tour. */
  function tile(ctx, x, y, s, kind, turn, back, front) {
    ctx.save();
    ctx.translate(x + s / 2, y + s / 2);
    ctx.rotate(turn * Math.PI / 2);
    fill(ctx, back, -s / 2 - 0.5, -s / 2 - 0.5, s + 1, s + 1);
    ctx.fillStyle = front;
    ctx.beginPath();
    if (kind === 0) { ctx.moveTo(-s / 2, -s / 2); ctx.arc(-s / 2, -s / 2, s, 0, Math.PI / 2); }
    else if (kind === 1) ctx.arc(0, -s / 2, s / 2, 0, Math.PI);
    else if (kind === 2) ctx.arc(0, 0, s * 0.3, 0, 6.2832);
    else { ctx.moveTo(-s / 2, -s / 2); ctx.lineTo(s / 2, -s / 2); ctx.lineTo(-s / 2, s / 2); }
    ctx.fill();
    ctx.restore();
  }
  /** Fanion suspendu en haut de l'image, pointe rentrée. */
  function flag(ctx, color, x, w, h, cut) { poly(ctx, color, [[x, 0], [x + w, 0], [x + w, h], [x + w / 2, h - cut], [x, h]]); }

  /** Logo centré sur cx. */
  function mid(cx, y, w) { return [cx - w / 2, y, w]; }

  var MODELES = {
    /* Globe géant en bas à droite, message en haut à gauche */
    planete: { colors: [GREEN, NAVY, BLUE], palette: 'clair', align: 'left',
      place: function (k, w) {
        if (k === 't') return { logo: [62, 66, 330], globe: [w - 272, 314, 440], box: { x: 62, y: 160, w: w - 590, h: 410, size: 25 } };
        if (k === 'c') return { logo: [80, 84, 400], globe: [815, 830, 390], box: { x: 80, y: 195, w: 860, textW: 760, h: 415, size: 31 } };
        return { logo: [84, 100, 480], globe: [720, 1090, 560], box: { x: 84, y: 250, w: 900, textW: 780, h: 530, size: 37 } };
      },
      fond: function (ctx, w, h, k, L) {
        var g = L.globe, r = g[2] / 2;
        fill(ctx, '#FFFFFF', 0, 0, w, h);
        disc(ctx, '#EAF2FC', g[0], g[1], r * 1.5);
        disc(ctx, '#FFFFFF', g[0], g[1], r * 1.17);
        if (k !== 't') { disc(ctx, GREEN, 0, h, h * 0.13); ring(ctx, '#BFE5CF', 0, h, h * 0.165, 14); }
        disc(ctx, PINK, g[0] - r * 1.15, g[1] + r * 0.72, r * 0.09);
        fill(ctx, BLUE, 0, 0, w, 16);
      } },

    /* Grand médaillon blanc sur fond bleu, globe à cheval sur le bord */
    medaillon: { ink: WHITE, colors: [GREEN, NAVY, BLUE], palette: 'mixte', disque: true,
      place: function (k, w) {
        if (k === 't') return { logo: mid(180, 44, 280), globe: [235, 345, 320], box: { x: 440, y: 140, w: w - 560, h: 350, size: 24 } };
        if (k === 'c') return { logo: mid(540, 46, 330), globe: [540, 238, 200], box: { x: 240, y: 350, w: 600, textW: 560, h: 510, size: 29 } };
        return { logo: mid(540, 90, 500), globe: [540, 370, 270], box: { x: 225, y: 520, w: 630, textW: 590, h: 610, size: 34 } };
      },
      fond: function (ctx, w, h, k, L) {
        fill(ctx, BLUE, 0, 0, w, h);
        var c = k === 'p' ? [540, 820, 475] : [540, 610, 440];
        if (k === 't') {
          card(ctx, 'rgba(255, 255, 255, 0.12)', 195, 76, w - 215, 476, 238);
          card(ctx, '#FFFFFF', 215, 96, w - 255, 436, 218);
        } else {
          ring(ctx, 'rgba(255, 255, 255, 0.10)', c[0], c[1], c[2] * 1.22, 46);
          disc(ctx, GREEN, c[0], c[1], c[2] + 16);
          disc(ctx, '#FFFFFF', c[0], c[1], c[2]);
        }
        disc(ctx, GREEN, L.globe[0], L.globe[1], L.globe[2] / 2 + 12);
      } },

    /* Coupe en diagonale */
    diagonale: { ink: WHITE, colors: [GREEN, NAVY, BLUE], palette: 'mixte', disque: true, align: 'left',
      place: function (k, w) {
        if (k === 't') return { logo: [46, 54, 330], globe: [385, 390, 270], box: { x: 580, y: 84, w: w - 640, h: 460, size: 24 } };
        if (k === 'c') return { logo: [70, 74, 420], globe: [845, 300, 290], box: { x: 70, y: 535, w: 860, textW: 760, h: 450, size: 31 } };
        return { logo: [84, 110, 500], globe: [780, 470, 380], box: { x: 84, y: 760, w: 900, textW: 780, h: 540, size: 37 } };
      },
      fond: function (ctx, w, h, k) {
        fill(ctx, '#FFFFFF', 0, 0, w, h);
        [[52, PINK], [30, GREEN], [0, BLUE]].forEach(function (s) {
          if (k === 't') poly(ctx, s[1], [[0, 0], [470 + s[0], 0], [325 + s[0], h], [0, h]]);
          else poly(ctx, s[1], k === 'p' ? [[0, 0], [w, 0], [w, 390 + s[0]], [0, 660 + s[0]]] : [[0, 0], [w, 0], [w, 235 + s[0]], [0, 430 + s[0]]]);
        });
        if (k !== 't') poly(ctx, '#E4EEFA', [[w, h], [w, h - 210], [w - 420, h]]);
      } },

    /* Vagues en bas de l'image */
    vagues: { colors: [BLUE, NAVY, GREEN], palette: 'clair',
      place: function (k, w) {
        if (k === 't') return { logo: mid(245, 356, 340), globe: [245, 200, 250], box: { x: 470, y: 56, w: w - 540, h: 400, size: 25 } };
        if (k === 'c') return { logo: mid(540, 268, 380), globe: [540, 150, 200], box: { x: 150, y: 365, w: 780, textW: 700, h: 470, size: 31 } };
        return { logo: mid(540, 452, 500), globe: [540, 260, 310], box: { x: 130, y: 585, w: 820, textW: 700, h: 560, size: 37 } };
      },
      fond: function (ctx, w, h, k) {
        fill(ctx, '#FFFFFF', 0, 0, w, h);
        var a = k === 't' ? 150 : 230;   // hauteur des vagues
        [['#CFE1F7', 0, 1], [GREEN, 0.26, -1], [PINK, 0.46, 1], [BLUE, 0.56, 1]].forEach(function (v) {
          var y = h - a * (1 - v[1]), d = a * 0.36 * v[2];
          ctx.fillStyle = v[0];
          ctx.beginPath();
          ctx.moveTo(0, y);
          ctx.bezierCurveTo(w * 0.25, y - d, w * 0.32, y + d, w * 0.55, y);
          ctx.bezierCurveTo(w * 0.75, y - d * 0.9, w * 0.88, y - d * 0.4, w, y + d * 0.6);
          ctx.lineTo(w, h);
          ctx.lineTo(0, h);
          ctx.fill();
        });
      } },

    /* Carte blanche posée sur un fond vert rayé */
    carte: { ink: WHITE, colors: [GREEN, NAVY, BLUE], palette: 'mixte', disque: true,
      place: function (k, w) {
        if (k === 't') return { logo: mid(225, 440, 270), globe: [225, 262, 250], box: { x: 440, y: 86, w: w - 550, h: 456, size: 25 } };
        if (k === 'c') return { logo: mid(540, 906, 400), globe: [540, 165, 220], box: { x: 170, y: 300, w: 740, textW: 680, h: 540, size: 31 } };
        return { logo: mid(540, 1183, 500), globe: [540, 235, 300], box: { x: 170, y: 420, w: 740, textW: 680, h: 660, size: 37 } };
      },
      fond: function (ctx, w, h, k, L) {
        fill(ctx, '#0A7A3D', 0, 0, w, h);
        ctx.strokeStyle = 'rgba(255, 255, 255, 0.07)';
        ctx.lineWidth = 26;
        for (var x = -h; x < w; x += 78) { ctx.beginPath(); ctx.moveTo(x, h); ctx.lineTo(x + h, 0); ctx.stroke(); }
        var c = k === 't' ? [56, 56, w - 112, h - 112] : k === 'c' ? [80, 165, 920, 850] : [90, 235, 900, 1105];
        card(ctx, 'rgba(0, 0, 0, 0.18)', c[0] + 10, c[1] + 14, c[2], c[3], 44);
        card(ctx, '#FFFFFF', c[0], c[1], c[2], c[3], 44);
        ctx.fillStyle = BLUE;   // pied de carte (ou côté) bleu, derrière le logo
        ctx.beginPath();
        if (k === 't') ctx.roundRect(c[0], c[1], 338, c[3], [44, 0, 0, 44]);
        else ctx.roundRect(c[0], c[1] + c[3] - (k === 'c' ? 150 : 210), c[2], k === 'c' ? 150 : 210, [0, 0, 44, 44]);
        ctx.fill();
        if (k !== 't') disc(ctx, '#0A7A3D', L.globe[0], L.globe[1], L.globe[2] / 2 + 14);
      } },

    /* Arche */
    arche: { ink: WHITE, colors: [GOLD, '#FFFFFF', GOLD], palette: 'mixte', disque: true,
      place: function (k, w) {
        if (k === 't') return { logo: mid(275, 432, 280), globe: [275, 268, 260], box: { x: 480, y: 92, w: w - 590, h: 444, size: 24 } };
        if (k === 'c') return { logo: mid(540, 960, 330), globe: [540, 190, 220], box: { x: 230, y: 325, w: 620, textW: 580, h: 585, size: 30 } };
        return { logo: mid(540, 1290, 420), globe: [540, 370, 310], box: { x: 200, y: 560, w: 680, textW: 620, h: 670, size: 36 } };
      },
      fond: function (ctx, w, h, k) {
        fill(ctx, '#E6EFFA', 0, 0, w, h);
        [[34, '#FFFFFF'], [18, GOLD], [10, BLUE]].forEach(function (s) {
          ctx.fillStyle = s[1];
          ctx.beginPath();
          if (k === 't') {
            var r = 244 + s[0];
            ctx.arc(64 + 244, h / 2, r, 1.5708, 4.7124);
            ctx.lineTo(w, h / 2 - r);
            ctx.lineTo(w, h / 2 + r);
          } else {
            var R = (k === 'p' ? 400 : 370) + s[0], cy = k === 'p' ? 550 : 425;
            ctx.arc(540, cy, R, Math.PI, 0);
            ctx.lineTo(540 + R, h);
            ctx.lineTo(540 - R, h);
          }
          ctx.fill();
        });
      } },

    /* Alvéoles */
    alveoles: { colors: [GREEN, NAVY, BLUE], palette: 'clair',
      place: function (k, w) {
        if (k === 't') return { logo: mid(245, 456, 330), globe: [245, 250, 220], box: { x: 540, y: 84, w: w - 620, h: 460, size: 25 } };
        if (k === 'c') return { logo: mid(540, 376, 400), globe: [540, 190, 210], box: { x: 150, y: 480, w: 780, textW: 700, h: 500, size: 31 } };
        return { logo: mid(540, 640, 480), globe: [540, 340, 310], box: { x: 140, y: 760, w: 800, textW: 680, h: 560, size: 37 } };
      },
      fond: function (ctx, w, h, k, L) {
        fill(ctx, '#FFFFFF', 0, 0, w, h);
        var x = L.globe[0], y = L.globe[1], R = L.globe[2] * 0.7, dx = R * 1.83, dy = R * 1.585, c = R * 0.97;
        [[-1, 0, BLUE], [1, 0, GREEN], [-0.5, -1, '#CFE1F7'], [0.5, -1, PINK], [-1.5, -1, GREEN], [1.5, -1, BLUE], [-2, 0, '#CFE1F7'], [2, 0, '#CFE1F7']].forEach(function (a) {
          if (k === 't' && a[0] > 0.9) return;
          hexagon(ctx, x + a[0] * dx, y + a[1] * dy, c, a[2]);
        });
        hexagon(ctx, x, y, c - 6, BLUE, 12);
        [[0, 0, '#E4EEFA'], [-1, 0, '#F1F6FD'], [-0.5, -1, '#F1F6FD']].forEach(function (a) {   // rappel en bas à droite
          hexagon(ctx, w - 20 + a[0] * 183, h - 10 + a[1] * 158, 97, a[2]);
        });
      } },

    /* Rayons de soleil et titre sur un ruban */
    ruban: { ink: WHITE, colors: ['#FFFFFF', '#FFFFFF', GOLD], palette: 'sombre', disque: true, ruban: GREEN, pli: '#056331', motif: GOLD,
      place: function (k, w) {
        if (k === 't') return { logo: mid(235, 66, 320), globe: [235, 350, 310], box: { x: 490, y: 74, w: w - 600, h: 480, size: 25 } };
        if (k === 'c') return { logo: mid(540, 60, 360), globe: [540, 300, 250], box: { x: 170, y: 455, w: 740, textW: 680, h: 565, size: 31 } };
        return { logo: mid(540, 90, 500), globe: [540, 430, 400], box: { x: 170, y: 685, w: 740, textW: 680, h: 655, size: 37 } };
      },
      fond: function (ctx, w, h, k, L) {
        fill(ctx, BLUE, 0, 0, w, h);
        var x = L.globe[0], y = L.globe[1], far = w + h;
        ctx.fillStyle = '#0B55B3';
        for (var i = 0; i < 18; i++) {
          var a = i * 0.34907;
          ctx.beginPath();
          ctx.moveTo(x, y);
          ctx.lineTo(x + far * Math.cos(a), y + far * Math.sin(a));
          ctx.lineTo(x + far * Math.cos(a + 0.1745), y + far * Math.sin(a + 0.1745));
          ctx.fill();
        }
        ring(ctx, GOLD, x, y, L.globe[2] / 2 + 16, 6);
      } },

    /* Très grand titre, bloc de couleur */
    affiche: { ink: WHITE, colors: [BLUE, NAVY, GREEN], palette: 'clair', disque: true, align: 'left', gras: true,
      place: function (k, w) {
        if (k === 't') return { logo: mid(w - 180, 440, 280), globe: [w - 180, 250, 270], box: { x: 62, y: 64, w: w - 490, h: 500, size: 25 } };
        if (k === 'c') return { logo: [70, 915, 430], globe: [860, 850, 300], box: { x: 70, y: 80, w: 900, textW: 780, h: 590, size: 31 } };
        return { logo: [84, 1235, 480], globe: [815, 1120, 400], box: { x: 84, y: 110, w: 912, textW: 800, h: 770, size: 38 } };
      },
      fond: function (ctx, w, h, k) {
        fill(ctx, '#FFFFFF', 0, 0, w, h);
        if (k === 't') {
          fill(ctx, GREEN, w - 372, 0, 372, h);
          fill(ctx, BLUE, w - 360, 0, 360, h);
          fill(ctx, PINK, 62, 0, 150, 18);
          return;
        }
        var y = k === 'p' ? 1120 : 850;
        fill(ctx, GREEN, 0, y - 14, w, 14);
        fill(ctx, BLUE, 0, y, w, h - y);
        fill(ctx, PINK, k === 'p' ? 84 : 70, 0, 190, 24);
      } },

    /* Billet à découper */
    billet: { colors: [BLUE, NAVY, GREEN], palette: 'clair',
      place: function (k, w) {
        if (k === 't') return { logo: mid(232, 440, 290), globe: [232, 270, 250], box: { x: 460, y: 90, w: w - 570, h: 448, size: 25 } };
        if (k === 'c') return { logo: mid(540, 318, 380), globe: [540, 205, 190], box: { x: 170, y: 450, w: 740, textW: 680, h: 530, size: 31 } };
        return { logo: mid(540, 462, 480), globe: [540, 295, 270], box: { x: 170, y: 640, w: 740, textW: 680, h: 640, size: 37 } };
      },
      fond: function (ctx, w, h, k) {
        fill(ctx, '#F2B632', 0, 0, w, h);
        for (var i = 0; i * 54 < w + 54; i++) for (var j = 0; j * 54 < h + 54; j++) disc(ctx, 'rgba(255, 255, 255, 0.28)', i * 54 + (j % 2) * 27, j * 54, 6);
        var m = k === 't' ? 50 : 70, cut = k === 't' ? 405 : k === 'c' ? 420 : 590, r = k === 't' ? 26 : 36, t = k === 't';
        // le billet, avec une encoche de chaque côté de la ligne de découpe
        ctx.fillStyle = '#FFFFFF';
        ctx.beginPath();
        ctx.moveTo(m, m);
        if (t) ctx.arc(cut, m, r, Math.PI, 0, true);
        ctx.lineTo(w - m, m);
        if (!t) ctx.arc(w - m, cut, r, -1.5708, 1.5708, true);
        ctx.lineTo(w - m, h - m);
        if (t) ctx.arc(cut, h - m, r, 0, Math.PI, true);
        ctx.lineTo(m, h - m);
        if (!t) ctx.arc(m, cut, r, 1.5708, -1.5708, true);
        ctx.closePath();
        ctx.fill();
        ctx.setLineDash([16, 14]);
        ctx.strokeStyle = '#9DB4D3';
        ctx.lineWidth = 4;
        ctx.beginPath();
        if (t) { ctx.moveTo(cut, m + r + 14); ctx.lineTo(cut, h - m - r - 8); } else { ctx.moveTo(m + r + 14, cut); ctx.lineTo(w - m - r - 8, cut); }
        ctx.stroke();
        ctx.setLineDash([]);
      } },

    /* Carte qui sort d'une enveloppe, globe en cachet */
    enveloppe: { colors: [GREEN, NAVY, BLUE], palette: 'clair', disque: true,
      place: function (k, w) {
        if (k === 't') return { logo: mid(270, 76, 330), globe: [270, 372, 200], box: { x: 540, y: 90, w: w - 660, h: 448, size: 25 } };
        if (k === 'c') return { logo: mid(540, 88, 350), globe: [540, 852, 200], box: { x: 210, y: 178, w: 660, textW: 620, h: 530, size: 30 } };
        return { logo: mid(540, 145, 460), globe: [540, 1110, 270], box: { x: 200, y: 260, w: 680, textW: 640, h: 640, size: 36 } };
      },
      fond: function (ctx, w, h, k, L) {
        fill(ctx, '#DCE9F9', 0, 0, w, h);
        if (k === 't') {
          card(ctx, '#FFFFFF', 500, 50, w - 550, h - 100, 28);
          card(ctx, BLUE, 60, 190, 420, 330, 20);
          poly(ctx, '#0B55B3', [[60, 518], [270, 340], [480, 518]]);
          poly(ctx, '#033575', [[62, 194], [478, 194], [270, 372]]);
        } else {
          var top = k === 'p' ? 850 : 650, end = h - (k === 'p' ? 70 : 50), tip = k === 'p' ? 1110 : 852;
          poly(ctx, '#033575', [[70, top], [540, top - (tip - top) * 1.2], [1010, top]]);
          card(ctx, 'rgba(4, 71, 157, 0.16)', 146, k === 'p' ? 88 : 48, 788, h * 0.8, 28);
          card(ctx, '#FFFFFF', 150, k === 'p' ? 80 : 40, 780, h * 0.8, 28);
          poly(ctx, BLUE, [[70, top], [540, tip], [1010, top], [1010, end], [70, end]]);
          poly(ctx, '#0B55B3', [[70, end], [540, tip - 20], [1010, end]]);
        }
        disc(ctx, GREEN, L.globe[0], L.globe[1], L.globe[2] / 2 + 12);
      } },

    /* Fanions suspendus */
    fanions: { ink: WHITE, colors: [BLUE, NAVY, GREEN], palette: 'clair', disque: true,
      place: function (k, w) {
        if (k === 't') return { logo: mid(240, 48, 240), globe: [240, 262, 250], box: { x: 520, y: 84, w: w - 610, h: 460, size: 25 } };
        if (k === 'c') return { logo: mid(540, 42, 280), globe: [540, 235, 230], box: { x: 150, y: 475, w: 780, textW: 700, h: 520, size: 31 } };
        return { logo: mid(540, 76, 350), globe: [540, 350, 320], box: { x: 130, y: 700, w: 820, textW: 700, h: 600, size: 37 } };
      },
      fond: function (ctx, w, h, k) {
        fill(ctx, '#FFFFFF', 0, 0, w, h);
        var c = k === 't' ? 240 : 540, half = k === 'p' ? 210 : k === 'c' ? 170 : 150, tall = k === 'p' ? 640 : k === 'c' ? 440 : 520, cut = half * 0.42;
        [[1, GREEN, 0.66], [2, PINK, 0.48], [3, '#CFE1F7', 0.34]].forEach(function (f) {   // fanions latéraux, de plus en plus courts
          var fw = k === 't' ? 62 : half * 0.52, gap = k === 't' ? 8 : 12;
          if (k === 't' && f[0] > 1) return;
          flag(ctx, f[1], c - half - f[0] * (fw + gap), fw, tall * f[2], fw * 0.42);
          flag(ctx, f[1], c + half + f[0] * (fw + gap) - fw, fw, tall * f[2], fw * 0.42);
        });
        flag(ctx, BLUE, c - half, half * 2, tall, cut);
        fill(ctx, GREEN, 0, h - 26, w, 8);
        fill(ctx, BLUE, 0, h - 18, w, 18);
      } },

    /* Bulle de parole : le globe parle */
    bulle: { ink: WHITE, colors: [GREEN, NAVY, BLUE], palette: 'mixte', disque: true,
      place: function (k, w) {
        if (k === 't') return { logo: mid(205, 440, 290), globe: [205, 270, 270], box: { x: 480, y: 92, w: w - 590, h: 444, size: 25 } };
        if (k === 'c') return { logo: [350, 890, 520], globe: [200, 925, 220], box: { x: 150, y: 110, w: 780, textW: 700, h: 580, size: 32 } };
        return { logo: [460, 1175, 510], globe: [260, 1220, 310], box: { x: 150, y: 160, w: 780, textW: 700, h: 740, size: 38 } };
      },
      fond: function (ctx, w, h, k) {
        fill(ctx, '#0A4FA8', 0, 0, w, h);
        [0.3, 0.46, 0.62].forEach(function (r) { ring(ctx, 'rgba(255, 255, 255, 0.07)', k === 't' ? 205 : w * 0.24, k === 't' ? 270 : h * 0.85, Math.min(w, h) * r * 1.4, 34); });
        if (k === 't') {
          card(ctx, '#FFFFFF', 420, 56, w - 470, h - 112, 70);
          poly(ctx, '#FFFFFF', [[424, 220], [352, 262], [424, 310]]);
        } else {
          var b = k === 'p' ? [70, 80, 940, 900] : [70, 60, 940, 680], y = b[1] + b[3];
          card(ctx, '#FFFFFF', b[0], b[1], b[2], b[3], 90);
          poly(ctx, '#FFFFFF', [[250, y - 4], [k === 'p' ? 270 : 225, y + 68], [420, y - 4]]);
        }
      } },

    /* Mosaïque de formes géométriques */
    mosaique: { colors: [BLUE, NAVY, GREEN], palette: 'clair',
      place: function (k, w) {
        if (k === 't') return { logo: mid(471 + (w - 471) / 2, 62, 340), globe: [235, 314, 270], box: { x: 540, y: 150, w: w - 610, h: 410, size: 25 } };
        if (k === 'c') return { logo: mid(540, 398, 380), globe: [540, 180, 270], box: { x: 150, y: 492, w: 780, textW: 700, h: 510, size: 31 } };
        return { logo: mid(540, 600, 480), globe: [540, 270, 400], box: { x: 140, y: 725, w: 800, textW: 700, h: 540, size: 36 } };
      },
      fond: function (ctx, w, h, k) {
        fill(ctx, '#FFFFFF', 0, 0, w, h);
        var A = '#F2B632', P = '#CFE1F7', list = k === 'p' ? [[0, 0, 0, 0, P, BLUE], [0, 1, 1, 3, GREEN, A], [3, 0, 1, 0, PINK, P], [3, 1, 0, 2, A, BLUE]]
          : k === 'c' ? [[0, 0, 0, 0, P, BLUE], [1, 0, 2, 0, A, PINK], [0, 1, 1, 3, GREEN, A], [1, 1, 0, 1, BLUE, P], [4, 0, 0, 2, GREEN, P], [5, 0, 1, 0, PINK, P], [4, 1, 3, 0, P, BLUE], [5, 1, 0, 2, A, BLUE]]
          : [[0, 0, 0, 0, P, BLUE], [1, 0, 1, 2, A, PINK], [2, 0, 0, 3, GREEN, P], [0, 3, 1, 3, GREEN, A], [1, 3, 0, 1, BLUE, P], [2, 3, 2, 0, PINK, P]];
        var s = k === 'p' ? 270 : k === 'c' ? 180 : 157;
        list.forEach(function (t) { tile(ctx, t[0] * s, t[1] * s, s, t[2], t[3], t[4], t[5]); });
        if (k === 'p') for (var i = 0; i < 8; i++) tile(ctx, i * 135, h - 135, 135, [0, 1, 3, 2][i % 4], i, [BLUE, P, GREEN, A][i % 4], [P, PINK, A, BLUE][i % 4]);
      } }
  };

  /* Dessins des événements, au trait dans une grille de 24 */
  var petales = '';
  for (var i = 0; i < 6; i++) {
    var px = 12 + 3.7 * Math.sin(i * 1.0472), py = 8 - 3.7 * Math.cos(i * 1.0472);
    petales += 'M' + (px + 2.3) + ' ' + py + 'a2.3 2.3 0 1 1-4.6 0 2.3 2.3 0 0 1 4.6 0z';
  }
  var rayons = '';
  for (var j = 0; j < 8; j++) {
    var sx = Math.sin(j * 0.7854), sy = -Math.cos(j * 0.7854);
    rayons += 'M' + (12 + sx * 3) + ' ' + (12 + sy * 3) + 'L' + (12 + sx * 7.2) + ' ' + (12 + sy * 7.2) + 'M' + (12 + sx * 10.6) + ' ' + (12 + sy * 10.6) + 'l.01 0';
  }
  var MOTIFS = {
    feu: rayons,
    fleur: petales + 'M13.4 8a1.4 1.4 0 1 1-2.8 0 1.4 1.4 0 0 1 2.8 0zM12 14.3V23M12 20.5c.6-2.6 2.6-3.8 5.4-3.8-.2 2.8-2.4 4.2-5.4 3.8z',
    coeur: 'M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78L12 21.23l8.84-8.84a5.5 5.5 0 0 0 0-7.78z',
    etoile: 'M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01z',
    outil: 'M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94z',
    cravate: 'M9 2.5h6L13.7 7h-3.4zM10.3 7L7.5 17.5 12 22l4.5-4.5L13.7 7',
    croissant: 'M19 14.5A9 9 0 1 1 10.5 3 7.2 7.2 0 0 0 19 14.5zM18 3.2l.9 1.9 2.1.3-1.5 1.5.4 2.1-1.9-1-1.9 1 .4-2.1L15 5.4l2.1-.3z',
    oeuf: 'M12 2.5C8 2.5 4.5 9 4.5 14a7.5 7.5 0 0 0 15 0C19.5 9 16 2.5 12 2.5zM5 11l2.3 2 2.4-2 2.3 2 2.3-2 2.4 2 2.3-2M5.2 17h13.6',
    sapin: 'M12 2l5 6h-2.5l4 5H15l4.5 5.5h-15L9 13H5.5l4-5H7zM12 18.5V22.5',
    livre: 'M2 4h6a4 4 0 0 1 4 4v13a3 3 0 0 0-3-3H2zM22 4h-6a4 4 0 0 0-4 4v13a3 3 0 0 1 3-3h7z',
    promo: 'M19 5L5 19M9 6.5a2.5 2.5 0 1 1-5 0 2.5 2.5 0 0 1 5 0zM20 17.5a2.5 2.5 0 1 1-5 0 2.5 2.5 0 0 1 5 0z',
    colis: 'M21 7.5l-9-5-9 5v9l9 5 9-5zM3 7.5l9 5 9-5M12 12.5v9M7.5 5l9 5',
    annonce: 'M3 10.5v3.5l3 .6L20 19V5.500L6 10zM7.500 14.900V18a2.500 2.500 0 0 0 5 0v-1.600',
    horloge: 'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0zM12 6v6l4 2',
    gateau: 'M4 21v-8a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v8M2 21h20M4 16c1.400 1.400 2.600 1.400 4 0 1.400 1.400 2.600 1.400 4 0 1.400 1.400 2.600 1.400 4 0 1.400 1.400 2.600 1.400 4 0M12 11V7.500M12 2.500c1.400 1.600 1.400 3 0 3-1.400 0-1.400-1.400 0-3z',
    calendrier: 'M5 5h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2zM3 10h18M8 2.500v5M16 2.500v5',
    equipe: 'M15 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M12.500 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0zM19 8v6M22 11h-6'
  };

  /** Dessine un motif dans un carré de côté s, coin haut gauche (x, y). */
  function motif(ctx, name, x, y, s, color) {
    ctx.save();
    ctx.translate(x, y);
    ctx.scale(s / 24, s / 24);
    if (name === 'cameroun') {   // vert, rouge à étoile jaune, jaune
      ctx.beginPath();
      ctx.roundRect(0, 4, 24, 16, 1.6);
      ctx.clip();
      fill(ctx, '#007A5E', 0, 4, 8, 16);
      fill(ctx, '#CE1126', 8, 4, 8, 16);
      fill(ctx, '#FCD116', 16, 4, 8, 16);
      ctx.translate(12 - 12 * 0.24, 12 - 11.8 * 0.24);
      ctx.scale(0.24, 0.24);
      ctx.fill(new Path2D(MOTIFS.etoile));
    } else {
      ctx.strokeStyle = color;
      ctx.lineWidth = 1.5;
      ctx.lineCap = ctx.lineJoin = 'round';
      ctx.stroke(new Path2D(MOTIFS[name]));
    }
    ctx.restore();
  }

  window.GTCFormes = { MODELES: MODELES, motif: motif, connait: function (name) { return name === 'cameroun' || !!MOTIFS[name]; } };
})();
