/*!
 * GTC-Vault — compression des documents dans le navigateur (Boîte à documents, dashboard/vault/boite.php).
 *
 *   BoxCompress.compress(file, level) → Promise<{ file, before, after, kind } | { skipped, reason, before }>
 *   BoxCompress.sha256(blob)          → Promise<empreinte hexadécimale | null>
 *
 * Rien ne quitte le poste : le fichier est allégé ici, puis envoyé (ou ignoré s'il n'y a rien à gagner).
 *   - Photos et images (JPG, PNG) : redimensionnées (côté le plus long plafonné), réenregistrées en JPEG sur fond blanc,
 *     orientation de l'appareil photo respectée.
 *   - PDF scannés : chaque page est redessinée à une résolution de lecture et d'impression (≈ 150 ppp en qualité
 *     « équilibrée »), puis un PDF d'images JPEG est reconstruit, aux dimensions exactes des pages d'origine.
 *   - PDF contenant du texte (factures émises par un logiciel, scans déjà « OCRisés ») : laissés tels quels, pour garder
 *     le texte sélectionnable et la netteté ; ils sont d'ailleurs déjà légers.
 *   - Le résultat n'est retenu que s'il fait gagner au moins 10 % ; sinon l'original part tel quel.
 * Une seule compression à la fois (mémoire du poste), même si plusieurs envois se font en parallèle.
 * Nécessite pdf.js (window.pdfjsLib, déjà chargé par la page) pour les PDF.
 */
(function (global) {
  'use strict';

  var LEVELS = {
    balanced: { label: 'Équilibrée', edge: 2400, quality: 0.82, dpi: 150, pdfEdge: 2200, pdfQuality: 0.72 },
    strong:   { label: 'Maximale',   edge: 1600, quality: 0.7,  dpi: 110, pdfEdge: 1600, pdfQuality: 0.6 }
  };
  var MIN_GAIN = 0.1;          // au moins 10 % de gagné, sinon l'original est gardé
  var MAX_PAGES = 400;         // au-delà : PDF laissé tel quel (temps et mémoire)
  var TEXT_CHARS = 40;         // caractères de texte sur une page : PDF « numérique », non compressé

  // ---------- File d'attente : une compression à la fois ----------
  var chain = Promise.resolve();
  function serial(task) {
    var run = chain.then(task, task);
    chain = run.then(function () {}, function () {});
    return run;
  }

  function kindOf(file) {
    var t = (file.type || '').toLowerCase(), n = (file.name || '').toLowerCase();
    if (t === 'application/pdf' || /\.pdf$/.test(n)) return 'pdf';
    if (t === 'image/png' || /\.png$/.test(n)) return 'png';
    if (t === 'image/jpeg' || /\.jpe?g$/.test(n)) return 'jpg';
    return '';
  }
  function jpegName(name) { return String(name).replace(/\.(png|jpe?g)$/i, '') + '.jpg'; }
  function toBlob(canvas, quality) {
    return new Promise(function (resolve, reject) {
      canvas.toBlob(function (b) { b ? resolve(b) : reject(new Error('encodage')); }, 'image/jpeg', quality);
    });
  }
  function release(canvas) { canvas.width = canvas.height = 0; }

  // ---------- Images ----------
  function decodeImage(file) {
    if (global.createImageBitmap) {
      return createImageBitmap(file, { imageOrientation: 'from-image' }).catch(function () { return decodeWithImg(file); });
    }
    return decodeWithImg(file);
  }
  function decodeWithImg(file) {
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(file), img = new Image();
      img.onload = function () { URL.revokeObjectURL(url); resolve(img); };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('image illisible')); };
      img.src = url;
    });
  }
  function compressImage(file, lv) {
    return decodeImage(file).then(function (img) {
      var w = img.width || img.naturalWidth, h = img.height || img.naturalHeight;
      var scale = Math.min(1, lv.edge / Math.max(w, h));
      var canvas = document.createElement('canvas');
      canvas.width = Math.max(1, Math.round(w * scale)); canvas.height = Math.max(1, Math.round(h * scale));
      var ctx = canvas.getContext('2d');
      ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);   // transparence d'un PNG : fond blanc
      ctx.imageSmoothingEnabled = true; ctx.imageSmoothingQuality = 'high';
      ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
      if (img.close) img.close();
      return toBlob(canvas, lv.quality).then(function (blob) {
        release(canvas);
        return new File([blob], jpegName(file.name), { type: 'image/jpeg', lastModified: file.lastModified || Date.now() });
      });
    });
  }

  // ---------- PDF ----------
  function hasText(pdf) {
    // Texte sur l'une des 3 premières pages : PDF « numérique » (ou déjà reconnu), on n'y touche pas
    var n = Math.min(pdf.numPages, 3), checks = [];
    for (var i = 1; i <= n; i++) {
      checks.push(pdf.getPage(i).then(function (page) {
        return page.getTextContent().then(function (tc) {
          return tc.items.reduce(function (s, it) { return s + String(it.str || '').replace(/\s+/g, '').length; }, 0);
        });
      }));
    }
    return Promise.all(checks).then(function (counts) { return counts.some(function (c) { return c >= TEXT_CHARS; }); });
  }
  function compressPdf(file, lv) {
    if (!global.pdfjsLib) return Promise.reject(new Error('pdf.js absent'));
    return file.arrayBuffer().then(function (buf) {
      return pdfjsLib.getDocument({ data: new Uint8Array(buf), isEvalSupported: false, enableXfa: false, disableAutoFetch: true }).promise;
    }).then(function (pdf) {
      var done = function (v) { pdf.destroy(); return v; };
      if (pdf.numPages > MAX_PAGES) return done({ skipped: true, reason: 'pages' });
      return hasText(pdf).then(function (text) {
        if (text) return done({ skipped: true, reason: 'text' });
        var pages = [], n = 0;
        function next() {
          if (++n > pdf.numPages) return Promise.resolve();
          return pdf.getPage(n).then(function (page) {
            var base = page.getViewport({ scale: 1 });   // en points, rotation de la page comprise
            var scale = Math.min(lv.dpi / 72, lv.pdfEdge / Math.max(base.width, base.height));
            var vp = page.getViewport({ scale: scale });
            var canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.floor(vp.width)); canvas.height = Math.max(1, Math.floor(vp.height));
            var ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
            return page.render({ canvasContext: ctx, viewport: vp }).promise
              .then(function () { return toBlob(canvas, lv.pdfQuality); })
              .then(function (blob) { return blob.arrayBuffer(); })
              .then(function (jpeg) {
                pages.push({ w: base.width, h: base.height, iw: canvas.width, ih: canvas.height, jpeg: new Uint8Array(jpeg) });
                release(canvas); page.cleanup();
                return next();
              });
          });
        }
        return next().then(function () {
          var bytes = buildPdf(pages);
          return done(new File([bytes], file.name, { type: 'application/pdf', lastModified: file.lastModified || Date.now() }));
        });
      }, function (e) { pdf.destroy(); throw e; });
    });
  }

  /** PDF minimal : une image JPEG pleine page par page (DCTDecode, aucune autre ressource). */
  function buildPdf(pages) {
    var enc = new TextEncoder(), parts = [], offsets = [], pos = 0;
    function push(x) { var b = typeof x === 'string' ? enc.encode(x) : x; parts.push(b); pos += b.length; }
    function num(v) { return (Math.round(v * 100) / 100).toString(); }
    function obj(id, body, stream) {
      offsets[id] = pos;
      push(id + ' 0 obj\n' + body);
      if (stream) { push('\nstream\n'); push(stream); push('\nendstream'); }
      push('\nendobj\n');
    }
    push('%PDF-1.4\n'); push(new Uint8Array([37, 226, 227, 207, 211, 10]));   // en-tête binaire
    var kids = pages.map(function (_, i) { return (3 + i * 3) + ' 0 R'; }).join(' ');
    obj(1, '<< /Type /Catalog /Pages 2 0 R >>');
    obj(2, '<< /Type /Pages /Kids [' + kids + '] /Count ' + pages.length + ' >>');
    pages.forEach(function (p, i) {
      var id = 3 + i * 3, w = num(p.w), h = num(p.h);
      var content = enc.encode('q ' + w + ' 0 0 ' + h + ' 0 0 cm /Im0 Do Q');
      obj(id, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + w + ' ' + h + '] /Resources << /XObject << /Im0 ' + (id + 2) + ' 0 R >> >> /Contents ' + (id + 1) + ' 0 R >>');
      obj(id + 1, '<< /Length ' + content.length + ' >>', content);
      obj(id + 2, '<< /Type /XObject /Subtype /Image /Width ' + p.iw + ' /Height ' + p.ih + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + p.jpeg.length + ' >>', p.jpeg);
    });
    var count = 3 + pages.length * 3, xref = pos, table = 'xref\n0 ' + count + '\n0000000000 65535 f \n';
    for (var id = 1; id < count; id++) table += String(offsets[id]).padStart(10, '0') + ' 00000 n \n';
    push(table + 'trailer\n<< /Size ' + count + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF\n');
    return new Blob(parts, { type: 'application/pdf' });
  }

  // ---------- API ----------
  function compress(file, level) {
    var lv = LEVELS[level] || LEVELS.balanced, kind = kindOf(file), before = file.size;
    if (!kind) return Promise.resolve({ skipped: true, reason: 'type', before: before });
    return serial(function () {
      var job = kind === 'pdf' ? compressPdf(file, lv) : compressImage(file, lv);
      return job.then(function (out) {
        if (!out || out.skipped) return { skipped: true, reason: out ? out.reason : 'error', before: before };
        if (out.size > before * (1 - MIN_GAIN)) return { skipped: true, reason: 'gain', before: before };
        return { file: out, before: before, after: out.size, kind: kind };
      }, function () { return { skipped: true, reason: 'error', before: before }; });
    });
  }

  function sha256(blob) {
    if (!global.crypto || !crypto.subtle) return Promise.resolve(null);   // hors HTTPS : empreinte non calculée
    return blob.arrayBuffer().then(function (buf) { return crypto.subtle.digest('SHA-256', buf); }).then(function (h) {
      return Array.prototype.map.call(new Uint8Array(h), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }, function () { return null; });
  }

  /** Raison lisible d'une compression non retenue. */
  var REASONS = {
    text: 'PDF avec texte, gardé tel quel',
    gain: 'déjà léger, gardé tel quel',
    pages: 'trop de pages, gardé tel quel',
    type: 'format non compressible',
    error: 'non compressible, envoyé tel quel'
  };

  global.BoxCompress = { compress: compress, sha256: sha256, LEVELS: LEVELS, REASONS: REASONS };
})(window);
