/** Carte de vœux (voeux.php) : ouverture de l'enveloppe, confettis aux couleurs de GTC, partage. */
(function () {
  'use strict';
  var root = document.documentElement, card = document.querySelector('[data-card]');
  var calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function confetti() {
    var c = document.querySelector('[data-confetti]'), ctx = c.getContext('2d'), k = Math.min(2, window.devicePixelRatio || 1);
    var W = c.width = innerWidth * k, H = c.height = innerHeight * k, colors = ['#04479D', '#089547', '#A3247D', '#9DBFE6'];
    var bits = Array.from({ length: 110 }, function () {
      return { x: W / 2, y: H * 0.42, vx: (Math.random() - 0.5) * 17 * k, vy: -(4 + Math.random() * 13) * k, r: Math.random() * 6, s: (5 + Math.random() * 6) * k, c: colors[Math.floor(Math.random() * colors.length)] };
    });
    var start = 0, last = 0;
    requestAnimationFrame(function step(t) {
      start = start || t;
      var dt = Math.min(2.5, (t - (last || t)) / 16.7), age = t - start;
      last = t;
      ctx.clearRect(0, 0, W, H);
      if (age > 3800) return;
      ctx.globalAlpha = Math.min(1, (3800 - age) / 900);
      bits.forEach(function (b) {
        b.vy += 0.32 * k * dt;
        b.vx *= Math.pow(0.985, dt);
        b.x += b.vx * dt;
        b.y += Math.min(b.vy, 7 * k) * dt;
        b.r += 0.12 * dt;
        ctx.save();
        ctx.translate(b.x, b.y);
        ctx.rotate(b.r);
        ctx.fillStyle = b.c;
        ctx.fillRect(-b.s / 2, -b.s / 4 * Math.abs(Math.cos(b.r)), b.s, b.s / 2);
        ctx.restore();
      });
      requestAnimationFrame(step);
    });
  }

  function open() {
    if (!root.classList.contains('is-closed') || root.classList.contains('is-opening')) return;
    root.classList.add('is-opening');
    setTimeout(function () {
      root.classList.remove('is-closed', 'is-opening');
      root.classList.add('is-open');
      window.scrollTo(0, 0);
      card.focus({ preventScroll: true });
      if (!calm) confetti();
    }, calm ? 0 : 900);
  }
  document.querySelectorAll('[data-open]').forEach(function (b) { b.addEventListener('click', open); });

  var share = document.querySelector('[data-share]');
  if (navigator.share) {
    share.hidden = false;
    share.addEventListener('click', function () {
      navigator.share({ title: share.dataset.title, url: share.dataset.url }).catch(function () { /* partage annulé */ });
    });
  }
})();
