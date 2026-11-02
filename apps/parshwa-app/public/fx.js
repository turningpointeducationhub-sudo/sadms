/* Parshwa shop: motion effects (no libraries). Everything is skipped when the phone asks for reduced motion. */
(function () {
  "use strict";
  const mq = window.matchMedia ? matchMedia("(prefers-reduced-motion: reduce)") : { matches: false };
  const calm = () => mq.matches;
  const COLORS = ["#5b3cc4", "#ff6b4a", "#1f9d55", "#f5b400", "#2a78d6", "#e87ba4"];

  // ---------- confetti on a throwaway canvas ----------
  function confetti(opts = {}) {
    if (calm()) return;
    const count = opts.count || 120;
    const cv = document.createElement("canvas");
    cv.className = "fx-canvas";
    cv.setAttribute("aria-hidden", "true");
    document.body.appendChild(cv);
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    const W = innerWidth, H = innerHeight;
    cv.width = W * dpr; cv.height = H * dpr;
    const ctx = cv.getContext("2d");
    ctx.scale(dpr, dpr);
    const ox = opts.x != null ? opts.x : W / 2, oy = opts.y != null ? opts.y : H * 0.35;
    const parts = Array.from({ length: count }, () => {
      const a = (opts.spread ? -Math.PI / 2 + (Math.random() - 0.5) * opts.spread : Math.random() * Math.PI * 2);
      const v = (opts.power || 9) * (0.45 + Math.random() * 0.75);
      return { x: ox, y: oy, vx: Math.cos(a) * v, vy: Math.sin(a) * v - (opts.spread ? 0 : 4), w: 6 + Math.random() * 6, h: 4 + Math.random() * 6,
        r: Math.random() * 6, vr: (Math.random() - 0.5) * 0.4, c: COLORS[(Math.random() * COLORS.length) | 0], round: Math.random() < 0.3 };
    });
    const start = performance.now(), life = opts.life || 1800;
    function frame(t) {
      const k = (t - start) / life;
      ctx.clearRect(0, 0, W, H);
      for (const p of parts) {
        p.vy += 0.28; p.vx *= 0.985; p.vy *= 0.985;
        p.x += p.vx; p.y += p.vy; p.r += p.vr;
        ctx.save();
        ctx.globalAlpha = Math.max(0, 1 - k * k);
        ctx.translate(p.x, p.y); ctx.rotate(p.r);
        ctx.fillStyle = p.c;
        if (p.round) { ctx.beginPath(); ctx.arc(0, 0, p.w / 2.4, 0, Math.PI * 2); ctx.fill(); }
        else ctx.fillRect(-p.w / 2, -p.h / 2, p.w, p.h * Math.abs(Math.cos(p.r * 1.7)) + 1);
        ctx.restore();
      }
      if (k < 1) requestAnimationFrame(frame); else cv.remove();
    }
    requestAnimationFrame(frame);
  }

  // ---------- product photo flies into the cart ----------
  function flyToCart(fromEl) {
    if (calm() || !fromEl) return bump();
    const bar = document.getElementById("cartBar");
    const shown = (el) => el && !el.hidden && el.getClientRects().length > 0;
    const target = shown(bar) ? bar.querySelector(".cb-pics") || bar : document.getElementById("cartBtn");
    if (!target) return;
    const a = fromEl.getBoundingClientRect(), b = target.getBoundingClientRect();
    if (!a.width || !b.width) return bump();
    const ghost = fromEl.cloneNode(true);
    ghost.className = "fx-fly " + (fromEl.className || "");
    const size = Math.min(a.width, a.height, 110);
    Object.assign(ghost.style, { left: a.left + a.width / 2 - size / 2 + "px", top: a.top + a.height / 2 - size / 2 + "px", width: size + "px", height: size + "px" });
    document.body.appendChild(ghost);
    const dx = b.left + b.width / 2 - (a.left + a.width / 2), dy = b.top + b.height / 2 - (a.top + a.height / 2);
    const anim = ghost.animate([
      { transform: "translate(0,0) scale(1) rotate(0deg)", opacity: 1 },
      { transform: `translate(${dx * 0.45}px, ${dy * 0.45 - 90}px) scale(.7) rotate(-12deg)`, opacity: 1, offset: 0.5 },
      { transform: `translate(${dx}px, ${dy}px) scale(.18) rotate(8deg)`, opacity: 0.6 }
    ], { duration: 650, easing: "cubic-bezier(.45,.05,.35,1)" });
    anim.onfinish = () => { ghost.remove(); bump(); };
  }
  function bump() {
    ["cartBtn", "cartBar"].forEach((id) => {
      const el = document.getElementById(id);
      if (!el || calm()) return;
      el.classList.remove("fx-bump"); void el.offsetWidth; el.classList.add("fx-bump");
    });
  }

  // ---------- numbers count up (₹ saved) ----------
  function countUp(el, to, fmt) {
    if (!el) return;
    if (calm()) { el.textContent = fmt(to); return; }
    const start = performance.now(), dur = 900;
    (function step(t) {
      const k = Math.min(1, (t - start) / dur);
      el.textContent = fmt(to * (1 - Math.pow(1 - k, 3)));
      if (k < 1) requestAnimationFrame(step); else el.textContent = fmt(to);
    })(start);
  }

  // ---------- 3D tilt with a light shine on product photos ----------
  function tilt(root) {
    if (calm() || !root) return;
    root.querySelectorAll(".card .thumb, .pd-pic").forEach((el) => {
      if (el.dataset.fxTilt) return;
      el.dataset.fxTilt = "1";
      const max = el.classList.contains("pd-pic") ? 14 : 10;
      let raf = 0;
      // Listen on the card around the photo: the tilted photo itself moves under the pointer.
      const host = el.closest(".card") || el.parentElement || el;
      const clamp = (v) => Math.max(-0.5, Math.min(0.5, v));
      const move = (e) => {
        const r = el.getBoundingClientRect();
        const px = clamp(((e.clientX - r.left) / r.width) - 0.5), py = clamp(((e.clientY - r.top) / r.height) - 0.5);
        cancelAnimationFrame(raf);
        raf = requestAnimationFrame(() => {
          el.style.setProperty("--rx", (-py * max).toFixed(2) + "deg");
          el.style.setProperty("--ry", (px * max).toFixed(2) + "deg");
          el.style.setProperty("--sx", ((px + 0.5) * 100).toFixed(1) + "%");
          el.style.setProperty("--sy", ((py + 0.5) * 100).toFixed(1) + "%");
          el.classList.add("fx-tilting");
        });
      };
      const reset = () => { cancelAnimationFrame(raf); el.classList.remove("fx-tilting"); el.style.removeProperty("--rx"); el.style.removeProperty("--ry"); };
      host.addEventListener("pointermove", move);
      host.addEventListener("pointerleave", reset);
      host.addEventListener("pointercancel", reset);
      host.addEventListener("pointerup", (e) => { if (e.pointerType !== "mouse") reset(); });
    });
  }

  // ---------- cards and tiles rise in as they scroll into view ----------
  let io = null;
  function reveal(root) {
    if (!root) return;
    const items = root.querySelectorAll(".card:not(.fx-in), .cat-tile:not(.fx-in), .coupon-card:not(.fx-in), .banner:not(.fx-in)");
    if (calm() || !("IntersectionObserver" in window)) { items.forEach((el) => el.classList.add("fx-in")); return; }
    io = io || new IntersectionObserver((entries) => {
      let n = 0;
      entries.forEach((en) => {
        if (!en.isIntersecting) return;
        en.target.style.setProperty("--fx-delay", Math.min(n++ * 45, 360) + "ms");
        en.target.classList.add("fx-in");
        io.unobserve(en.target);
      });
    }, { rootMargin: "0px 0px -6% 0px", threshold: 0.05 });
    items.forEach((el) => { el.classList.add("fx-pre"); io.observe(el); });
  }

  // ---------- full-screen "order placed" moment ----------
  function success(title, sub) {
    return new Promise((resolve) => {
      const ov = document.createElement("div");
      ov.className = "fx-success";
      ov.setAttribute("role", "status");
      ov.innerHTML = `<div class="fx-success-card">
        <svg viewBox="0 0 120 120" aria-hidden="true"><circle class="c" cx="60" cy="60" r="52"/><path class="t" d="M36 62 L53 78 L86 44"/></svg>
        <h2>${title}</h2>${sub ? `<p>${sub}</p>` : ""}</div>`;
      document.body.appendChild(ov);
      requestAnimationFrame(() => ov.classList.add("on"));
      setTimeout(() => confetti({ count: 160, y: innerHeight * 0.42 }), calm() ? 0 : 420);
      setTimeout(() => { ov.classList.remove("on"); ov.classList.add("off"); resolve(); setTimeout(() => ov.remove(), 450); }, calm() ? 900 : 1900);
    });
  }

  window.PTCFX = { confetti, flyToCart, bump, countUp, tilt, reveal, success, calm };
})();
