/* Parshwa Trading Company: customer app. Talks to the API in /api. */
(function () {
  "use strict";

  // In the phone apps the shop's files are inside the app, so the API and photos come from the website (app-config.js).
  const APP = window.PTC_APP || {};
  const API = APP.apiBase || "api";
  const ORIGIN = APP.origin || "";
  const media = (u) => (u && ORIGIN && u.charAt(0) === "/" ? ORIGIN + u : u);
  const site = (page) => (APP.native && ORIGIN ? ORIGIN + "/" + page : page);

  // ---------- storage (cart and login token only) ----------
  const store = {
    get(key, fallback) {
      try { const v = localStorage.getItem("ptc." + key); return v == null ? fallback : JSON.parse(v); } catch (e) { return fallback; }
    },
    set(key, value) {
      try { if (value == null) localStorage.removeItem("ptc." + key); else localStorage.setItem("ptc." + key, JSON.stringify(value)); } catch (e) { /* storage unavailable */ }
    }
  };

  const state = {
    config: null,
    categories: [],
    products: [],
    slots: [],
    cart: store.get("cart2", {}),     // { productId: qty }
    token: store.get("token", null),
    user: null,
    addresses: null,
    addressId: store.get("addressId", null),
    slotId: null,
    payment: null,
    tip: 0,
    note: "",
    placing: false,
    loc: store.get("loc", null),       // { lat, lng, text } from the location pop-up
    buyAgain: [],                      // product ids from the customer's recent orders
    recent: store.get("recent", []),   // recent search words
    offers: [],                        // coupons shown in the app
    banners: [],                       // home page banners
    coupon: store.get("coupon", null), // the coupon the customer applied
    couponMsg: "",
    couponChecked: ""
  };
  let bannerTimer = null;
  const FX = window.PTCFX || { confetti() {}, flyToCart() {}, bump() {}, countUp(el, v, f) { if (el) el.textContent = f(v); }, tilt() {}, reveal() {}, success: () => Promise.resolve(), calm: () => true };
  let byId = new Map();
  let catById = new Map();

  // ---------- helpers ----------
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const rupee = (n) => {
    const v = Math.round(Number(n || 0) * 100) / 100;
    return (v < 0 ? "−₹" : "₹") + Math.abs(v).toLocaleString("en-IN", Number.isInteger(v) ? { maximumFractionDigits: 0 } : { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  };
  const esc = (s) => String(s == null ? "" : s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const off = (p) => (p.mrp > p.price ? Math.round(((p.mrp - p.price) / p.mrp) * 100) : 0);
  // No photo yet: show the item's initials on a soft tile (no icons).
  const initials = (name) => String(name || "?").replace(/[^\p{L}\p{N}\s]/gu, " ").trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join("").toUpperCase() || "?";
  const pic = (p, cls = "") => p.image_url ? `<img class="${cls}" src="${esc(media(p.image_url))}" alt="" loading="lazy">` : `<span class="ini">${esc(initials(p.name))}</span>`;

  function toast(msg) {
    const t = $("#toast");
    t.textContent = msg;
    t.classList.add("show");
    clearTimeout(toast._t);
    toast._t = setTimeout(() => t.classList.remove("show"), 2600);
  }

  async function api(method, path, body) {
    const headers = { "Content-Type": "application/json" };
    if (state.token) { headers.Authorization = "Bearer " + state.token; headers["X-Auth-Token"] = state.token; }
    let res;
    // Never let a cache answer: order status must be current.
    const url = `${API}/${path}` + (method === "GET" ? (path.includes("?") ? "&" : "?") + "_=" + Date.now() : "");
    try {
      res = await fetch(url, { method, headers, cache: "no-store", body: body ? JSON.stringify(body) : undefined });
    } catch (e) {
      const err = new Error("No internet connection. Please check and try again."); err.code = "network"; throw err;
    }
    let json = null;
    try { json = await res.json(); } catch (e) { /* not JSON */ }
    if (!res.ok || !json || json.error) {
      const err = new Error((json && json.error && json.error.message) || "Something went wrong. Please try again.");
      err.code = json && json.error ? json.error.code : "http_" + res.status;
      err.details = json && json.error ? json.error.details : null;
      err.status = res.status;
      if (res.status === 401 && state.token) { setToken(null); state.user = null; state.addresses = null; updateHeader(); }
      throw err;
    }
    return json.data;
  }

  function setToken(t) { state.token = t; store.set("token", t); }

  // ---------- data loading ----------
  async function loadCatalog() {
    const data = await api("GET", "catalog");
    state.categories = data.categories;
    state.products = data.products;
    state.banners = data.banners || [];
    state.offers = data.offers || [];
    byId = new Map(state.products.map((p) => [String(p.id), p]));
    catById = new Map(state.categories.map((c) => [String(c.id), c]));
    // drop cart lines that are no longer sold, and clamp to stock
    let changed = false;
    for (const id of Object.keys(state.cart)) {
      const p = byId.get(id);
      if (!p || !p.in_stock) { delete state.cart[id]; changed = true; }
      else if (state.cart[id] > p.max_qty) { state.cart[id] = p.max_qty; changed = true; }
    }
    if (changed) saveCart();
  }
  async function loadSlots() {
    const data = await api("GET", "slots");
    state.slots = data.slots;
  }
  async function loadAccount() {
    if (!state.token) return;
    try {
      state.user = await api("GET", "me");
      document.dispatchEvent(new CustomEvent("ptc:user", { detail: state.user }));
      state.addresses = (await api("GET", "addresses")).addresses;
      if (!state.addresses.some((a) => a.id === state.addressId)) state.addressId = state.addresses.length ? state.addresses[0].id : null;
      loadBuyAgain().catch(() => {});
    } catch (e) { if (e.status !== 401) throw e; }
  }
  // Products from the customer's recent orders, newest first, for the "Buy again" row.
  async function loadBuyAgain() {
    const data = await api("GET", "orders");
    const seen = new Set();
    data.orders.filter((o) => o.status !== "cancelled").forEach((o) => o.items.forEach((i) => seen.add(i.product_id)));
    state.buyAgain = [...seen];
    if (route().name === "home") renderRoute();
  }
  function rememberSearch(q) {
    q = String(q || "").trim();
    if (q.length < 2) return;
    state.recent = [q].concat(state.recent.filter((x) => x.toLowerCase() !== q.toLowerCase())).slice(0, 8);
    store.set("recent", state.recent);
  }

  // ---------- delivery slots ----------
  function currentSlot() {
    const open = state.slots.filter((s) => s.available);
    return open.find((s) => s.id === state.slotId) || open[0] || null;
  }
  function nextDeliveryText() {
    if (state.config && !state.config.accepting_orders) return "Not taking orders now";
    const x = currentSlot();
    if (!x) return "No delivery slots free";
    return (x.day === "Today" ? "Delivery today, " : x.day.startsWith("Tomorrow") ? "Delivery tomorrow, " : "Delivery " + x.day + ", ") + x.time;
  }

  // ---------- cart ----------
  function saveCart() { store.set("cart2", state.cart); }
  function qty(id) { return state.cart[id] || 0; }
  function setQty(id, n) {
    const p = byId.get(String(id));
    if (!p) return;
    if (n > p.max_qty) { toast(p.max_qty ? `Only ${p.max_qty} available` : "Out of stock"); n = p.max_qty; }
    const before = qty(id);
    if (n <= 0) delete state.cart[id]; else state.cart[id] = n;
    if (n > before) { try { navigator.vibrate && navigator.vibrate(12); } catch (e) { /* no vibration */ } }
    saveCart();
    refreshCartUI(n > before);
    $$(`[data-ctl="${id}"] .stepper span`).forEach((sp) => sp.classList.add("fx-pop"));
  }
  function cartLines() {
    return Object.entries(state.cart).map(([id, q]) => ({ p: byId.get(id), q })).filter((l) => l.p);
  }
  // Preview only: the server works out the real bill when the order is placed.
  // The delivery area of the chosen address (only when the shop uses delivery areas).
  function currentArea() {
    const c = state.config;
    if (!c || !c.areas || !c.areas.length) return null;
    const a = (state.addresses || []).find((x) => x.id === state.addressId);
    if (!a) return null;
    const m = /\b([1-9]\d{5})\b/.exec(a.line || "");
    const pin = a.pincode || (m ? m[1] : "");
    return c.areas.find((x) => x.pincodes.includes(pin)) || null;
  }
  function bill(lines = cartLines(), tip = state.tip) {
    const c = state.config;
    const area = currentArea();
    const items = lines.reduce((s, l) => s + l.p.price * l.q, 0);
    const mrp = lines.reduce((s, l) => s + l.p.mrp * l.q, 0);
    const count = lines.reduce((s, l) => s + l.q, 0);
    const empty = items === 0;
    const delivery = empty || items >= c.free_delivery_at ? 0 : (area && area.delivery_fee != null ? area.delivery_fee : c.delivery_fee);
    const handling = empty ? 0 : c.handling_fee;
    const small_cart = !empty && items < c.small_cart_below ? c.small_cart_fee : 0;
    tip = empty ? 0 : tip;
    const cp = couponDiscount(items, delivery);
    const discount = cp.discount;
    return { items, mrp, count, delivery, handling, small_cart, tip, discount, coupon: discount ? state.coupon.code : "", coupon_kind: discount ? state.coupon.kind : "",
      couponShort: cp.short || 0, total: Math.round((items + delivery + handling + small_cart + tip - discount) * 100) / 100, saved: mrp - items };
  }
  // Same rules as the server (server/src/phase4.php coupon_apply); the server checks again when the order is placed.
  function couponDiscount(items, delivery) {
    const cp = state.coupon;
    if (!cp || !items) return { discount: 0 };
    if (items < cp.min_order) return { discount: 0, short: Math.round((cp.min_order - items) * 100) / 100 };
    const paise = Math.round(items * 100);
    let d = cp.kind === "percent" ? Math.floor(paise * cp.value / 100) / 100 : cp.kind === "flat" ? cp.value : delivery;
    if (cp.kind === "percent" && cp.max_discount > 0) d = Math.min(d, cp.max_discount);
    if (cp.kind !== "free_delivery") d = Math.min(d, items);
    return { discount: Math.max(0, d) };
  }
  function setCoupon(cp, msg = "") {
    state.coupon = cp ? { code: cp.code, title: cp.title, text: cp.text, kind: cp.kind, value: cp.value, max_discount: cp.max_discount, min_order: cp.min_order } : null;
    state.couponMsg = msg;
    state.couponChecked = cp && cp.discount != null ? cp.code : "";
    store.set("coupon", state.coupon);
  }
  async function applyCoupon(code, quiet) {
    code = String(code || "").trim().toUpperCase();
    if (!code) return;
    const lines = cartLines();
    if (!state.user || !lines.length) {
      const o = state.offers.find((x) => x.code === code);
      if (o) { setCoupon(o); toast(`${code} will be applied at checkout`); renderRoute(); refreshCartUI(); return; }
      if (!state.user) { openLogin(() => applyCoupon(code)); return; }
      toast("Add items to your cart first"); return;
    }
    try {
      const r = await api("POST", "coupons/check", { code, items: lines.map((l) => ({ product_id: l.p.id, qty: l.q })), address_id: state.addressId });
      setCoupon(r);
      if (!quiet) { toast(`${r.code} applied · you save ${rupee(r.discount)}`); state.couponWon = r.discount; }
    } catch (err) {
      if (quiet) setCoupon(null, err.message);
      else state.couponMsg = err.message;
      if (!quiet && err.code !== "coupon") toast(err.message);
    }
    refreshCartUI();
    renderRoute();
    if (state.couponWon) {
      const won = state.couponWon; state.couponWon = 0;
      const box = $(".coupon-on");
      if (box) {
        box.classList.add("fx-won");
        const r = box.getBoundingClientRect();
        FX.confetti({ count: 110, x: r.left + r.width / 2, y: r.top + 10, spread: 2.2, power: 10 });
        const amt = box.querySelector(".grow b:nth-of-type(2)");
        FX.countUp(amt, won, (v) => rupee(Math.round(v * 100) / 100));
        const row = $(".bill-row.save span:last-child");
        FX.countUp(row, won, (v) => "−" + rupee(Math.round(v * 100) / 100));
      }
    }
  }
  function offerCard(o, applied) {
    const till = o.ends_on ? `Valid till ${new Date(o.ends_on + "T00:00:00").toLocaleDateString("en-IN", { day: "numeric", month: "short" })}` : "";
    const small = [o.title !== o.text ? o.text : "", till].filter(Boolean).join(" · ");
    return `<div class="coupon-card ${applied ? "on" : ""}">
      <span class="tag">%</span>
      <div class="cc-body"><b>${esc(o.title)}</b>${small ? `<small>${esc(small)}</small>` : ""}<span class="cc-code">${esc(o.code)}</span></div>
      ${applied ? `<span class="cc-applied">Applied</span>` : `<button class="btn ghost sm" type="button" data-coupon-apply="${esc(o.code)}">Apply</button>`}
    </div>`;
  }
  function couponPanel(b) {
    const cp = state.coupon;
    const others = state.offers.filter((o) => !cp || o.code !== cp.code);
    const msg = state.couponMsg ? `<div class="notice warn" id="couponMsg">${esc(state.couponMsg)}</div>` : `<div id="couponMsg"></div>`;
    return `<div class="panel coupon-panel"><h3>Offers & coupons</h3>
      ${cp ? `<div class="coupon-on">
          <span class="tag">%</span>
          <div class="grow"><b>${esc(cp.code)}</b> ${b.discount ? `applied · you save <b>${rupee(b.discount)}</b>` : b.couponShort ? `· add items worth <b>${rupee(b.couponShort)}</b> more to use it` : ""}<div class="muted">${esc(cp.text)}</div></div>
          <button class="linkish" type="button" data-coupon-remove>Remove</button></div>`
        : `<form class="coupon-form" id="couponForm"><input id="couponIn" maxlength="20" autocomplete="off" autocapitalize="characters" placeholder="Enter coupon code" aria-label="Coupon code"><button class="btn ghost" type="submit">Apply</button></form>`}
      ${msg}
      ${others.length ? `<div class="coupon-list">${others.slice(0, 3).map((o) => offerCard(o, false)).join("")}</div>
        ${others.length > 3 ? `<a class="linkish" href="#/offers" style="display:inline-block;margin-top:10px">See all ${others.length} offers ›</a>` : ""}` : ""}
    </div>`;
  }

  // ---------- home banners ----------
  function bannerHref(bn) {
    if (bn.link_type === "category") return "#/c/" + bn.link_value;
    if (bn.link_type === "search") return "#/search?q=" + encodeURIComponent(bn.link_value);
    if (bn.link_type === "offers") return "#/offers";
    return "";
  }
  function bannerSlide(bn) {
    const inner = `${bn.image_url ? `<img src="${esc(media(bn.image_url))}" alt=""${esc(bn.title || "Offer")}" loading="lazy">` : ""}
      ${bn.title || bn.subtitle ? `<div class="bn-text ${bn.image_url ? "over" : ""}">${bn.title ? `<b>${esc(bn.title)}</b>` : ""}${bn.subtitle ? `<span>${esc(bn.subtitle)}</span>` : ""}</div>` : ""}`;
    const style = `style="background:${esc(bn.tint)}"`;
    if (bn.link_type === "product") return `<button type="button" class="banner" ${style} data-open="${esc(bn.link_value)}">${inner}</button>`;
    const href = bannerHref(bn);
    return href ? `<a class="banner" ${style} href="${esc(href)}">${inner}</a>` : `<div class="banner" ${style}>${inner}</div>`;
  }
  function bannersHtml() {
    const list = state.banners;
    if (!list.length) return "";
    return `<section class="banners" aria-label="Offers">
      <div class="banner-track" id="bannerTrack">${list.map(bannerSlide).join("")}</div>
      ${list.length > 1 ? `<div class="banner-dots">${list.map((_, i) => `<i class="${i ? "" : "on"}"></i>`).join("")}</div>` : ""}
    </section>`;
  }
  function startBanners() {
    clearInterval(bannerTimer);
    const track = $("#bannerTrack");
    if (!track) return;
    const dots = $$(".banner-dots i");
    const slides = Array.from(track.children);
    const current = () => Math.round(track.scrollLeft / Math.max(1, slides[0].offsetWidth));
    track.addEventListener("scroll", () => { const i = current(); dots.forEach((d, k) => d.classList.toggle("on", k === i)); }, { passive: true });
    if (slides.length < 2 || matchMedia("(prefers-reduced-motion: reduce)").matches) return;
    let paused = false;
    ["pointerenter", "touchstart", "focusin"].forEach((ev) => track.addEventListener(ev, () => { paused = true; }, { passive: true }));
    track.addEventListener("pointerleave", () => { paused = false; });
    bannerTimer = setInterval(() => {
      if (paused || !track.isConnected) return;
      const atEnd = track.scrollLeft + track.clientWidth >= track.scrollWidth - 4;
      track.scrollTo({ left: atEnd ? 0 : track.scrollLeft + slides[0].offsetWidth + 12, behavior: "smooth" });
    }, 5000);
  }

  function viewOffers() {
    const cp = state.coupon;
    return `<div class="cat-title"><h1>Offers & coupons</h1></div>
      ${state.offers.length ? `<div class="coupon-list wide">${state.offers.map((o) => offerCard(o, cp && cp.code === o.code)).join("")}</div>
        <p class="muted" style="margin-top:14px">Apply a coupon here or at checkout. One coupon per order.</p>`
        : `<div class="empty"><div class="big">🏷️</div><h2>No offers right now</h2><p>Check back soon.</p><a class="btn" href="#/">Continue shopping</a></div>`}`;
  }

  function control(p) {
    if (!p.in_stock) return `<span class="oos">Out of stock</span>`;
    const q = qty(p.id);
    if (!q) return `<button class="add-btn" type="button" data-add="${p.id}">ADD</button>`;
    return `<div class="stepper"><button type="button" data-dec="${p.id}" aria-label="Remove one">−</button><span>${q}</span><button type="button" data-inc="${p.id}" aria-label="Add one">+</button></div>`;
  }

  function refreshCartUI(added) {
    $$("[data-ctl]").forEach((el) => { const p = byId.get(el.dataset.ctl); if (p) el.innerHTML = control(p); });
    const b = bill();
    $("#cartBtnText").innerHTML = b.count
      ? `<span class="two-line"><span>${b.count} item${b.count > 1 ? "s" : ""}</span><span>${rupee(b.items)}</span></span>`
      : "My Cart";
    const bar = $("#cartBar");
    bar.hidden = b.count === 0 || route().name === "checkout";
    $("#cartBarItems").textContent = `${b.count} item${b.count > 1 ? "s" : ""} · ${rupee(b.items)}`;
    if (state.config) {
      const need = state.config.free_delivery_at - b.items;
      const was = refreshCartUI.lastItems;
      refreshCartUI.lastItems = b.items;
      if (added && was != null && was < state.config.free_delivery_at && b.items >= state.config.free_delivery_at) {
        FX.confetti({ count: 70, power: 8, y: innerHeight - 90, spread: 1.6 });
        const h = $("#cartBarHint"); if (h) { h.classList.remove("fx-won"); void h.offsetWidth; h.classList.add("fx-won"); }
        toast("🎉 FREE delivery unlocked");
      }
      $("#cartBarHint").textContent = need > 0 ? `Add ${rupee(need)} more for FREE delivery` : "🎉 FREE delivery unlocked";
    }
    $("#cartBarPics").innerHTML = cartLines().slice(-3).reverse().map((l) => `<span class="mini-pic">${pic(l.p)}</span>`).join("");
    if (added && !bar.hidden) { bar.classList.remove("bump"); void bar.offsetWidth; bar.classList.add("bump"); }
    if ($("#cartDrawer").classList.contains("open")) renderCart();
    if (route().name === "checkout" && !state.placing) renderRoute();
  }

  // ---------- pack sizes and per-kg rate ----------
  // "500 g", "1 kg", "25 kg bag", "1 L", "180 ml", "6 pcs" -> { kind: w|v|p, base: grams|ml|pieces }
  function parseSize(text) {
    const m = String(text || "").toLowerCase().replace(/,/g, "").match(/(\d+(?:\.\d+)?)\s*(kgs?|kilo(?:gram)?s?|g|gms?|grams?|l|ltrs?|litres?|liters?|ml|pcs?|pieces?)\b/);
    if (!m) return null;
    const n = parseFloat(m[1]);
    const u = m[2];
    if (/^k/.test(u)) return { kind: "w", base: n * 1000 };
    if (/^g/.test(u)) return { kind: "w", base: n };
    if (u === "ml") return { kind: "v", base: n };
    if (/^l/.test(u)) return { kind: "v", base: n * 1000 };
    return { kind: "p", base: n };
  }
  const num = (x) => String(Math.round(x * 100) / 100);
  function sizeLabel(text) {
    const s = parseSize(text);
    if (!s || !s.base) return "";
    if (s.kind === "w") return s.base >= 1000 ? `${num(s.base / 1000)} kg` : `${num(s.base)} g`;
    if (s.kind === "v") return s.base >= 1000 ? `${num(s.base / 1000)} L` : `${num(s.base)} ml`;
    return `${num(s.base)} pcs`;
  }
  function sizeOrder(label) {
    const s = parseSize(label);
    return s ? ({ w: 0, v: 1, p: 2 }[s.kind]) * 1e9 + s.base : 9e9;
  }
  // Price per kg / L / piece. On cards it's only shown when it differs from the pack price.
  function unitRate(p, always) {
    const s = parseSize(p.size);
    if (!s || !s.base) return "";
    if (s.kind === "w" && (always || s.base !== 1000)) return `${rupee(p.price / (s.base / 1000))}/kg`;
    if (s.kind === "v" && (always || s.base !== 1000)) return `${rupee(p.price / (s.base / 1000))}/L`;
    if (s.kind === "p" && s.base > 1) return `${rupee(p.price / s.base)}/pc`;
    return "";
  }
  const starsText = (p) => p.rating_count ? `<span class="stars">★ ${p.rating}<small> (${p.rating_count})</small></span>` : "";
  const lowLeft = (p) => p.in_stock && p.stock_left <= 5 ? `<span class="low-left">Only ${p.stock_left} left</span>` : "";

  // ---------- product card ----------
  function card(p) {
    const d = off(p);
    const rate = unitRate(p);
    return `<article class="card${p.in_stock ? "" : " is-oos"}">
      ${d ? `<span class="badge">${d}% OFF</span>` : ""}
      <button class="thumb" type="button" data-open="${p.id}" aria-label="View ${esc(p.name)}">${pic(p)}</button>
      ${p.brand ? `<span class="eta-chip">${esc(p.brand)}</span>` : ""}
      <button class="name" type="button" data-open="${p.id}">${esc(p.name)}</button>
      <div class="size">${esc(p.size)}${rate ? ` · <span class="unit-rate">${esc(rate)}</span>` : ""}</div>
      <div class="meta-row">${starsText(p)}${lowLeft(p)}</div>
      <div class="row">
        <div class="price"><b>${rupee(p.price)}</b>${d ? `<s>MRP ${rupee(p.mrp)}</s>` : ""}</div>
        <div data-ctl="${p.id}">${control(p)}</div>
      </div>
    </article>`;
  }

  // ---------- routing ----------
  function route() {
    const raw = location.hash.replace(/^#/, "") || "/";
    const [path, qs] = raw.split("?");
    const params = new URLSearchParams(qs || "");
    const parts = path.split("/").filter(Boolean);
    if (parts[0] === "c" && parts[1]) return { name: "category", id: decodeURIComponent(parts[1]), params };
    if (parts[0] === "categories") return { name: "categories", params };
    if (parts[0] === "search") return { name: "search", params };
    if (parts[0] === "checkout") return { name: "checkout", params };
    if (parts[0] === "order" && parts[1]) return { name: "order", id: decodeURIComponent(parts[1]), params };
    if (parts[0] === "orders") return { name: "orders", params };
    if (parts[0] === "profile") return { name: "profile", params };
    if (parts[0] === "offers") return { name: "offers", params };
    return { name: "home", params };
  }
  const TAB_OF = { home: "home", categories: "categories", category: "categories", orders: "orders", order: "orders", profile: "profile" };

  let ticker = null;
  let renderSeq = 0;
  async function renderRoute() {
    if (!state.config) return; // still loading
    clearInterval(ticker);
    const seq = ++renderSeq;
    const r = route();
    const app = $("#app");
    if (r.name !== "search") $("#searchInput").value = "";
    $("#cartBar").hidden = bill().count === 0 || r.name === "checkout";
    $$("[data-tab]").forEach((a) => a.classList.toggle("on", a.dataset.tab === TAB_OF[r.name]));
    document.body.classList.toggle("on-checkout", r.name === "checkout");
    const sync = { home: viewHome, categories: viewCategories, category: viewCategory, search: viewSearch, checkout: viewCheckout, profile: viewProfile, offers: viewOffers };
    clearInterval(bannerTimer);
    if (sync[r.name]) {
      app.innerHTML = sync[r.name](r);
      if (r.name === "home") startBanners();
      if (r.name === "checkout") bindCheckout();
      if (r.name === "profile") bindProfile();
      return;
    }
    // views that need the server
    if (!state.token) { app.innerHTML = loginWall("Log in to see your orders"); return; }
    app.innerHTML = `<div class="empty"><div class="spinner"></div></div>`;
    try {
      if (r.name === "orders") {
        const data = await api("GET", "orders");
        if (seq === renderSeq) app.innerHTML = viewOrders(data.orders);
        let last = JSON.stringify(data.orders.map((o) => [o.id, o.status, o.payment_status]));
        ticker = setInterval(async () => {
          try {
            const fresh = await api("GET", "orders");
            const sig = JSON.stringify(fresh.orders.map((o) => [o.id, o.status, o.payment_status]));
            if (seq === renderSeq && sig !== last) { last = sig; app.innerHTML = viewOrders(fresh.orders); }
          } catch (e) { /* try again next tick */ }
        }, 8000);
      } else if (r.name === "order") {
        const o = await api("GET", "orders/" + encodeURIComponent(r.id));
        if (seq !== renderSeq) return;
        app.innerHTML = viewOrder(o);
        if (!["delivered", "cancelled"].includes(o.status)) {
          const sig = (x) => [x.status, x.payment_status, x.payment_ref, x.delivery_partner, x.stops_before].join("|");
          let last = sig(o);
          ticker = setInterval(async () => {
            try {
              const fresh = await api("GET", "orders/" + encodeURIComponent(r.id));
              if (seq === renderSeq && sig(fresh) !== last) {
                last = sig(fresh);
                const keep = document.activeElement && document.activeElement.id === "utrIn" ? document.activeElement.value : null;
                app.innerHTML = viewOrder(fresh);
                if (keep !== null && $("#utrIn")) $("#utrIn").value = keep;
                if (["delivered", "cancelled"].includes(fresh.status)) clearInterval(ticker);
                if (fresh.status === "delivered") FX.confetti({ count: 150 });
              }
            } catch (e) { /* try again next tick */ }
          }, 5000);
        }
      }
    } catch (e) {
      if (seq !== renderSeq) return;
      app.innerHTML = e.status === 401 ? loginWall("Log in to see your orders")
        : `<div class="empty"><div class="big">⚠️</div><h2>${esc(e.message)}</h2><button class="btn" type="button" data-retry>Try again</button></div>`;
    }
  }
  function loginWall(title) {
    return `<div class="empty"><div class="big">🔐</div><h2>${esc(title)}</h2><p>We'll send a code to your mobile number.</p><button class="btn" type="button" data-login>Log in</button></div>`;
  }

  // ---------- views ----------
  function storeNotice() {
    const c = state.config;
    if (!c.accepting_orders) return `<div class="notice warn">🚫 ${esc(c.store_message || "We are not taking orders right now. Please check back later.")}</div>`;
    if (c.store_message) return `<div class="notice">📣 ${esc(c.store_message)}</div>`;
    return "";
  }

  function viewHome() {
    const c = state.config;
    const brands = [...new Set(state.products.map((p) => p.brand).filter(Boolean))];
    const again = state.buyAgain.map((id) => byId.get(String(id))).filter((p) => p && p.in_stock).slice(0, 12);
    const deals = state.products.filter((p) => p.in_stock && off(p) >= 8).sort((a, b) => off(b) - off(a)).slice(0, 12);
    const rails = state.categories.map((cat) => {
      const list = state.products.filter((p) => p.category_id === cat.id);
      if (!list.length) return "";
      return `<section class="section">
        <div class="section-head"><h2>${esc(cat.name)}</h2><a href="#/c/${cat.id}">see all</a></div>
        <div class="rail">${list.slice(0, 12).map(card).join("")}</div>
      </section>`;
    }).join("");
    return `
      ${storeNotice()}
      <section class="hero hero-compact">
        <div>
          <h1>${esc(c.company_name)}</h1>
          <p>${esc(c.tagline)}. Free delivery above ${rupee(c.free_delivery_at)}.</p>
        </div>
        <a class="btn" href="#/categories">Shop now</a>
      </section>
      ${bannersHtml()}
      <section class="section first">
        <div class="section-head"><h2>Shop by category</h2><a href="#/categories">see all</a></div>
        <div class="cat-grid">
          ${state.categories.map((cat) => `<a class="cat-tile" href="#/c/${cat.id}"><div class="pic" style="background:${esc(cat.tint)}">${pic(cat)}</div><span>${esc(cat.name)}</span></a>`).join("")}
        </div>
      </section>
      ${again.length ? `<section class="section">
        <div class="section-head"><h2>Buy again</h2><a href="#/orders">your orders</a></div>
        <div class="rail">${again.map(card).join("")}</div>
      </section>` : ""}
      ${state.offers.length ? `<section class="section">
        <div class="section-head"><h2>Offers for you</h2><a href="#/offers">see all</a></div>
        <div class="coupon-rail">${state.offers.slice(0, 6).map((o) => offerCard(o, state.coupon && state.coupon.code === o.code)).join("")}</div>
      </section>` : ""}
      <div class="offer-strip">
        <div class="offer"><b>Delivery when you want</b><span>Pick a time slot, ${hourText(c.open_hour)} – ${hourText(c.close_hour)}, 7 days</span></div>
        <div class="offer"><b>Free delivery</b><span>On orders above ${rupee(c.free_delivery_at)}</span></div>
        <div class="offer"><b>Below MRP</b><span>Great prices on everyday essentials</span></div>
      </div>
      ${deals.length ? `<section class="section">
        <div class="section-head"><h2>Top deals</h2></div>
        <div class="rail">${deals.map(card).join("")}</div>
      </section>` : ""}
      ${brands.length ? `<section class="section">
        <div class="section-head"><h2>Shop by brand</h2></div>
        <div class="tips">${brands.map((b) => `<button class="chip" type="button" data-go="#/search?q=${encodeURIComponent(b)}">${esc(b)}</button>`).join("")}</div>
      </section>` : ""}
      ${rails || `<div class="empty"><div class="big">📦</div><h2>No products yet</h2><p>Please check back soon.</p></div>`}`;
  }
  const hourText = (h) => (h % 12 || 12) + (h < 12 || h === 24 ? " AM" : " PM");

  // All categories, Blinkit style.
  function viewCategories() {
    const count = (id) => state.products.filter((p) => p.category_id === id).length;
    return `${storeNotice()}
      <div class="cat-title"><h1>All categories</h1></div>
      <div class="all-cats">
        ${state.categories.map((cat) => { const n = count(cat.id); return `<a class="cat-tile" href="#/c/${cat.id}"><div class="pic" style="background:${esc(cat.tint)}">${pic(cat)}</div><span>${esc(cat.name)}</span><span class="count">${n} item${n === 1 ? "" : "s"}</span></a>`; }).join("")}
      </div>`;
  }

  // ---------- filters (category and search pages) ----------
  const SORTS = [["", "Relevance"], ["low", "Price: low to high"], ["high", "Price: high to low"], ["off", "Biggest discount"]];
  const PRICES = [
    ["lt100", "Below ₹100", (p) => p.price < 100],
    ["gt100", "Above ₹100", (p) => p.price > 100],
    ["lt500", "Below ₹500", (p) => p.price < 500],
    ["gt500", "Above ₹500", (p) => p.price > 500]
  ];
  const listParam = (params, k) => (params.get(k) || "").split(",").map((x) => x.trim()).filter(Boolean);
  function applyFilters(list, params) {
    const qty = listParam(params, "qty");
    const brands = listParam(params, "brand");
    const price = PRICES.find((x) => x[0] === params.get("price"));
    let out = list.filter((p) =>
      (!qty.length || qty.includes(sizeLabel(p.size))) &&
      (!brands.length || brands.includes(p.brand)) &&
      (!price || price[2](p)));
    const sort = params.get("sort") || "";
    out = out.slice();
    if (sort === "low") out.sort((a, b) => a.price - b.price);
    else if (sort === "high") out.sort((a, b) => b.price - a.price);
    else if (sort === "off") out.sort((a, b) => off(b) - off(a));
    return out;
  }
  function baseList(r) {
    if (r.name === "category") return state.products.filter((p) => String(p.category_id) === String(r.id));
    const q = (r.params.get("q") || "").trim().toLowerCase();
    if (!q) return [];
    const terms = q.split(/\s+/);
    return state.products.filter((p) => {
      const cat = catById.get(String(p.category_id));
      return terms.every((t) => [p.name, p.brand, p.size, cat ? cat.name : ""].join(" ").toLowerCase().includes(t));
    });
  }
  function hashWith(r, params) {
    const qs = params.toString();
    return (r.name === "category" ? `#/c/${r.id}` : "#/search") + (qs ? "?" + qs : "");
  }
  function filterBar(r) {
    const p = r.params;
    const sort = SORTS.find((x) => x[0] === (p.get("sort") || "")) || SORTS[0];
    const price = PRICES.find((x) => x[0] === p.get("price"));
    const nQty = listParam(p, "qty").length;
    const nBrand = listParam(p, "brand").length;
    const any = sort[0] || price || nQty || nBrand;
    const chip = (kind, label, active, n) => `<button class="chip ${active ? "on" : ""}" type="button" data-filter="${kind}">${esc(label)}${n ? ` <span class="n">${n}</span>` : ""} ▾</button>`;
    return `<div class="filter-bar" role="toolbar" aria-label="Filters">
      ${chip("sort", sort[0] ? sort[1] : "Sort", !!sort[0])}
      ${chip("qty", "Quantity", nQty > 0, nQty)}
      ${chip("price", price ? price[1] : "Price", !!price)}
      ${chip("brand", "Brand", nBrand > 0, nBrand)}
      ${any ? `<button class="chip clear" type="button" data-clear-filters>Clear all</button>` : ""}
    </div>`;
  }
  function openFilter(kind) {
    const r = route();
    const base = baseList(r);
    const p = new URLSearchParams(r.params);
    const titles = { sort: "Sort by", qty: "Quantity", price: "Price", brand: "Brand" };
    let opts;
    let multi = false;
    if (kind === "sort") opts = SORTS.map(([v, t]) => [v, t, null]);
    else if (kind === "price") opts = [["", "Any price", null]].concat(PRICES.map(([v, t, f]) => [v, t, base.filter(f).length]));
    else if (kind === "qty") {
      multi = true;
      const counts = {};
      base.forEach((x) => { const l = sizeLabel(x.size); if (l) counts[l] = (counts[l] || 0) + 1; });
      opts = Object.keys(counts).sort((a, b) => sizeOrder(a) - sizeOrder(b)).map((l) => [l, l, counts[l]]);
    } else {
      multi = true;
      const counts = {};
      base.forEach((x) => { if (x.brand) counts[x.brand] = (counts[x.brand] || 0) + 1; });
      opts = Object.keys(counts).sort((a, b) => a.localeCompare(b)).map((b) => [b, b, counts[b]]);
    }
    const chosen = multi ? listParam(p, kind) : [p.get(kind) || ""];
    $("#modal").classList.add("sheet");
    openModal(`<h2>${titles[kind]}</h2>
      ${opts.length ? `<form id="filterForm"><div class="sheet-opts">
        ${opts.map(([v, t, n]) => `<label class="${chosen.includes(v) ? "on" : ""}"><input type="${multi ? "checkbox" : "radio"}" name="f" value="${esc(v)}" ${chosen.includes(v) ? "checked" : ""}>${esc(t)}${n != null ? `<span class="cnt">${n}</span>` : ""}</label>`).join("")}
      </div>
      <div class="sheet-actions"><button class="btn ghost" type="button" id="filterClear">Clear</button><button class="btn" type="submit">Apply</button></div></form>`
      : `<p class="muted">Nothing to filter here.</p>`}`);
    const form = $("#filterForm");
    if (!form) return;
    form.addEventListener("change", (e) => {
      if (!multi) $$(".sheet-opts label", form).forEach((l) => l.classList.toggle("on", l.contains(e.target) && e.target.checked));
      else e.target.closest("label").classList.toggle("on", e.target.checked);
    });
    const go = (values) => {
      const v = values.filter(Boolean);
      if (v.length) p.set(kind, v.join(",")); else p.delete(kind);
      closeModal();
      history.replaceState(null, "", hashWith(r, p));
      renderRoute();
    };
    form.addEventListener("submit", (e) => { e.preventDefault(); go($$("input:checked", form).map((i) => i.value)); });
    $("#filterClear").addEventListener("click", () => go([]));
  }

  function resultsGrid(list) {
    return list.length ? `<div class="grid">${list.map(card).join("")}</div>`
      : `<div class="empty"><div class="big">🔎</div><h2>No products match</h2><p>Try removing a filter.</p><button class="btn ghost" type="button" data-clear-filters>Clear filters</button></div>`;
  }

  function viewCategory(r) {
    const c = catById.get(String(r.id));
    if (!c) return `<div class="empty"><div class="big">🤷</div><h2>Category not found</h2><a class="btn" href="#/categories">All categories</a></div>`;
    const base = baseList(r);
    const list = applyFilters(base, r.params);
    return `${storeNotice()}<div class="cat-layout">
      <nav class="subnav" aria-label="Categories">
        ${state.categories.map((cat) => `<button type="button" class="${cat.id === c.id ? "on" : ""}" data-go="#/c/${cat.id}"><span class="mini" style="background:${esc(cat.tint)}">${pic(cat)}</span>${esc(cat.name)}</button>`).join("")}
      </nav>
      <div>
        <div class="cat-title"><h1>${esc(c.name)} <span class="muted">(${list.length})</span></h1></div>
        ${base.length ? filterBar(r) + resultsGrid(list) : `<div class="empty"><p>No products here yet.</p></div>`}
      </div>
    </div>`;
  }

  function viewSearch(r) {
    const q = (r.params.get("q") || "").trim();
    const input = $("#searchInput");
    if (document.activeElement !== input) input.value = q;
    if (!q) {
      const popular = [...new Set(state.products.map((p) => p.brand).filter(Boolean))].slice(0, 10);
      return `${state.recent.length ? `<section><div class="section-head"><h2>Recent searches</h2><button class="linkish" type="button" data-clear-recent>Clear</button></div>
          <div class="tips">${state.recent.map((t) => `<button class="chip" type="button" data-go="#/search?q=${encodeURIComponent(t)}">🕘 ${esc(t)}</button>`).join("")}</div></section>` : ""}
        <section class="section${state.recent.length ? "" : " first"}"><div class="section-head"><h2>Popular searches</h2></div>
        <div class="tips">${popular.map((t) => `<button class="chip" type="button" data-go="#/search?q=${encodeURIComponent(t)}">🔍 ${esc(t)}</button>`).join("")}</div></section>
        <section class="section"><div class="section-head"><h2>Browse categories</h2></div>
        <div class="cat-grid">${state.categories.map((cat) => `<a class="cat-tile" href="#/c/${cat.id}"><div class="pic" style="background:${esc(cat.tint)}">${pic(cat)}</div><span>${esc(cat.name)}</span></a>`).join("")}</div></section>`;
    }
    const base = baseList(r);
    if (!base.length) return `<div class="empty"><div class="big">🔍</div><h2>No results for "${esc(q)}"</h2><p>Try another product or brand name.</p></div>`;
    const list = applyFilters(base, r.params);
    return `${storeNotice()}<div class="cat-title"><h1>Results for "${esc(q)}" <span class="muted">(${list.length})</span></h1></div>
      ${filterBar(r)}${resultsGrid(list)}`;
  }

  // ---------- profile ----------
  const THEMES = [["light", "☀️ Light"], ["dark", "🌙 Dark"], ["system", "📱 Same as phone"]];
  function currentTheme() { return store.get("theme", "light"); }
  function setTheme(t) {
    store.set("theme", t);
    document.documentElement.setAttribute("data-theme", t);
  }
  function themeCard() {
    const t = currentTheme();
    return `<div class="panel"><h3>Theme</h3>
      <div class="theme-pick">${THEMES.map(([v, label]) => `<button type="button" class="${v === t ? "on" : ""}" data-theme-set="${v}">${label}</button>`).join("")}</div></div>`;
  }
  function locationCard() {
    const loc = state.loc;
    return `<div class="panel"><h3>Your location</h3>
      ${loc ? `<p style="margin:0 0 10px"><span class="loc-badge">📍 Location on</span><br><span class="muted">${esc(loc.text || "Detected")}</span></p>` : `<p class="muted" style="margin:0 0 10px">Turn on location so we can fill in your delivery address.</p>`}
      <button class="btn ghost sm-btn" type="button" data-locate>${loc ? "Update my location" : "Enable location"}</button></div>`;
  }
  function viewProfile() {
    if (!state.user) {
      return `<div class="panel" style="text-align:center;padding:24px"><div class="big" style="font-size:48px">👤</div><h2 style="margin:6px 0">Your profile</h2>
          <p class="muted">Log in to see your orders, addresses and details.</p><button class="btn" type="button" data-login>Log in</button></div>
        <div class="stack" style="margin-top:14px">${themeCard()}${locationCard()}</div>`;
    }
    const u = state.user;
    const c = state.config;
    return `<div class="stack">
      <div class="panel profile-head"><div class="avatar">${esc(initials(u.name || "?"))}</div>
        <div><b style="font-size:18px">${esc(u.name || "Add your name")}</b><div class="muted">+91 ${esc(u.phone)}</div></div></div>
      <form class="panel" id="nameForm"><h3>Your details</h3>
        <div class="field"><label for="pfName">Name</label><input id="pfName" maxlength="100" required value="${esc(u.name || "")}" placeholder="Your full name"></div>
        <div class="field"><label>Mobile number</label><input value="+91 ${esc(u.phone)}" disabled></div>
        <div id="pfErr"></div><button class="btn" type="submit">Save</button></form>
      <div class="panel"><h3>Saved addresses</h3>
        ${(state.addresses || []).length ? state.addresses.map((a) => `<div class="addr-row"><div class="grow"><div><b>${esc(a.label)}</b>${a.lat != null ? ' <span class="loc-badge">📍 pinned</span>' : ""}</div><div>${esc(a.line)}</div></div><button class="icon-btn" type="button" data-del-addr="${a.id}" aria-label="Delete address">🗑</button></div>`).join("") : `<p class="muted" style="margin:0">No saved addresses yet.</p>`}
        <button class="btn ghost block" type="button" data-address style="margin-top:10px">+ Add address</button></div>
      ${themeCard()}
      ${locationCard()}
      <div class="panel menu-list">
        <a href="#/orders"><span>🧾 My orders</span><span>›</span></a>
        ${c.support_phone ? `<a href="tel:${esc(c.support_phone)}"><span>📞 Help · ${esc(c.support_phone)}</span><span>›</span></a>` : ""}
        ${c.support_email ? `<a href="mailto:${esc(c.support_email)}"><span>✉️ ${esc(c.support_email)}</span><span>›</span></a>` : ""}
        <a href="${esc(site("privacy.html"))}" target="_blank" rel="noopener"><span>🔒 Privacy policy</span><span>›</span></a>
        <a href="${esc(site("terms.html"))}" target="_blank" rel="noopener"><span>📄 Terms of use</span><span>›</span></a>
        <button type="button" data-logout><span>🚪 Log out</span><span>›</span></button>
      </div>
      <div class="panel menu-list danger-zone"><button type="button" id="delAccount"><span>Delete my account</span><span>›</span></button></div></div>`;
  }
  function deleteAccount() {
    openModal(`<h2>Delete your account?</h2>
      <p class="muted" style="margin-top:0">This removes your name, phone number, saved addresses and login from ${esc(state.config.company_name)}. You can't undo it.</p>
      <p class="muted" style="font-size:13px">Bills of past orders are kept for ${"6"} years because Indian GST law requires it. They are not used for anything else.</p>
      <div class="field"><label for="delConfirm">Type <b>DELETE</b> to confirm</label><input id="delConfirm" autocomplete="off" autocapitalize="characters" placeholder="DELETE"></div>
      <div id="delErr"></div>
      <button class="btn block danger" type="button" id="delGo">Delete my account</button>
      <button class="btn ghost block" type="button" data-close-modal style="margin-top:8px">Keep my account</button>`);
    $("#delConfirm").addEventListener("input", () => { $("#delErr").innerHTML = ""; });
    $("#delGo").addEventListener("click", async (e) => {
      e.target.disabled = true;
      try {
        try { if (window.PTCNative) await window.PTCNative.beforeLogout(); } catch (x) { /* app only */ }
        await api("POST", "me/delete", { confirm: $("#delConfirm").value });
        setToken(null); state.user = null; state.addresses = null; state.buyAgain = []; state.cart = {}; saveCart();
        closeModal(); updateHeader(); refreshCartUI(); location.hash = "#/"; toast("Your account has been deleted");
      } catch (err) { e.target.disabled = false; $("#delErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`; }
    });
  }
  function bindProfile() {
    const del = $("#delAccount");
    if (del) del.addEventListener("click", deleteAccount);
    const f = $("#nameForm");
    if (!f) return;
    f.addEventListener("submit", async (e) => {
      e.preventDefault();
      try {
        state.user = await api("PATCH", "me", { name: $("#pfName").value.trim() });
        toast("Saved"); renderRoute();
      } catch (err) { $("#pfErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`; }
    });
  }

  function billPanel(b) {
    const c = state.config;
    return `<div class="panel">
      <h3>Bill details</h3>
      <div class="bill-row"><span>Items total ${b.mrp > b.items ? `<s class="muted">${rupee(b.mrp)}</s>` : ""}</span><span>${rupee(b.items)}</span></div>
      <div class="bill-row"><span>Delivery charge</span><span>${b.delivery ? rupee(b.delivery) : `<span class="free">FREE</span>`}</span></div>
      ${b.handling ? `<div class="bill-row"><span>Handling charge</span><span>${rupee(b.handling)}</span></div>` : ""}
      ${b.small_cart ? `<div class="bill-row"><span>Small cart charge <small>(below ${rupee(c.small_cart_below)})</small></span><span>${rupee(b.small_cart)}</span></div>` : ""}
      ${b.tip ? `<div class="bill-row"><span>Tip for delivery partner</span><span>${rupee(b.tip)}</span></div>` : ""}
      ${b.discount ? `<div class="bill-row save"><span>Coupon ${esc(b.coupon)}${b.coupon_kind === "free_delivery" ? " · free delivery" : ""}</span><span>−${rupee(b.discount)}</span></div>` : ""}
      <div class="bill-row total"><span>Grand total</span><span>${rupee(b.total)}</span></div>
      <div class="muted" style="font-size:12px;margin-top:4px">Prices include all taxes.</div>
    </div>`;
  }
  function freeDeliveryNudge(b) {
    const c = state.config;
    if (b.items >= c.free_delivery_at) return `<div class="saving">🎉 You get FREE delivery${b.saved > 0 ? ` and save ${rupee(b.saved)} on MRP` : ""}</div>`;
    const pct = Math.round((b.items / c.free_delivery_at) * 100);
    return `<div class="panel"><div class="muted">Add items worth <b>${rupee(c.free_delivery_at - b.items)}</b> more for FREE delivery</div><div class="progress"><i style="width:${pct}%"></i></div></div>`;
  }
  function tipPanel() {
    const tips = [0].concat(state.config.tips || []);
    if (tips.length < 2) return "";
    if (!tips.includes(state.tip)) state.tip = 0;
    return `<div class="panel"><h3>Tip your delivery partner</h3>
      <p class="muted" style="margin:0 0 10px">The whole tip goes to your delivery partner.</p>
      <div class="tips">${tips.map((t) => `<button class="chip ${state.tip === t ? "on" : ""}" type="button" data-tip="${t}">${t ? rupee(t) : "No tip"}</button>`).join("")}</div>
    </div>`;
  }
  function slotSummary() {
    const s = currentSlot();
    if (!s) return `<div class="eta-panel"><div class="clock">📅</div><div><b>No delivery times free</b><span>Please check again later</span></div></div>`;
    return `<div class="eta-panel"><div class="clock">📅</div><div><b>${esc(s.day)}</b><span>Delivery between ${esc(s.time)}</span></div></div>`;
  }
  function lineItem(l) {
    return `<div class="line-item">
      <div class="pic">${pic(l.p)}</div>
      <div class="info"><div>${esc(l.p.name)}</div><div>${esc(l.p.size)} · ${rupee(l.p.price)} each</div><div><b>${rupee(l.p.price * l.q)}</b></div></div>
      <div data-ctl="${l.p.id}">${control(l.p)}</div>
    </div>`;
  }

  function viewCheckout() {
    const lines = cartLines();
    if (!lines.length) return `<div class="empty"><div class="big">🛒</div><h2>Your cart is empty</h2><p>Add something to check out.</p><a class="btn" href="#/">Start shopping</a></div>`;
    if (!state.user) return loginWall("Log in to check out");
    const c = state.config;
    const b = bill(lines);
    const addr = (state.addresses || []).find((a) => a.id === state.addressId);
    const s = currentSlot();
    const methods = c.payment_methods;
    if (!methods.some((m) => m.id === state.payment)) state.payment = methods.length ? methods[0].id : null;
    const byDay = state.slots.reduce((m, x) => { (m[x.day] = m[x.day] || []).push(x); return m; }, {});
    const area = currentArea();
    const minOrder = area && area.min_order != null ? area.min_order : c.min_order;
    const minShort = minOrder > 0 && b.items < minOrder;
    const blocked = !c.accepting_orders || !s || !state.payment || minShort;
    return `${storeNotice()}<div class="checkout">
      <div class="stack">
        <h1>Checkout</h1>
        <div class="panel">
          <h3>Delivering to</h3>
          ${addr
            ? `<div class="eta-panel"><div class="clock">📍</div><div style="flex:1;min-width:0"><b>${esc(addr.label)}</b><span>${esc(addr.line)}</span></div>
               <button class="btn ghost" type="button" data-address style="height:38px">Change</button></div>`
            : `<button class="btn ghost block" type="button" data-address>+ Add delivery address</button>`}
          <div class="field" style="margin:12px 0 0"><label for="contactName">Your name</label><input id="contactName" maxlength="100" value="${esc(state.user.name || "")}" placeholder="So the delivery partner knows who to ask for"></div>
        </div>
        <div class="panel">
          <h3>Choose a delivery time</h3>
          ${Object.keys(byDay).length ? Object.entries(byDay).map(([day, list]) => `<div style="margin-bottom:10px"><div class="muted" style="font-weight:700;margin-bottom:6px">${esc(day)}</div>
            <div class="tips">${list.map((x) => `<button class="chip ${s && x.id === s.id ? "on" : ""}" type="button" ${x.available ? `data-slot="${esc(x.id)}"` : "disabled"}>${esc(x.time)}${x.available ? "" : " · Full"}</button>`).join("")}</div></div>`).join("")
            : `<p class="muted">No delivery times are open right now.</p>`}
        </div>
        <div class="panel">
          <h3>Note for delivery (optional)</h3>
          <div class="field" style="margin:0"><textarea id="orderNote" rows="2" maxlength="200" placeholder="e.g. Leave at the door, don't ring the bell">${esc(state.note)}</textarea></div>
        </div>
        ${tipPanel()}
        <div class="panel">
          <h3>Payment method</h3>
          ${methods.map((m) => `<label class="opt ${state.payment === m.id ? "on" : ""}"><input type="radio" name="pay" value="${esc(m.id)}" ${state.payment === m.id ? "checked" : ""}><span class="ico">${m.id === "cod" ? "💵" : m.id === "upi_online" ? "⚡" : "📱"}</span><span><div class="t">${esc(m.title)}</div><div class="d">${esc(m.note)}</div></span></label>`).join("")}
        </div>
      </div>
      <div class="stack sticky">
        <div class="panel">
          ${slotSummary()}
          <div style="margin-top:8px">${lines.map(lineItem).join("")}</div>
        </div>
        ${freeDeliveryNudge(b)}
        ${couponPanel(b)}
        ${billPanel(b)}
        ${minShort ? `<div class="panel muted">Minimum order${area ? " for " + esc(area.name) : ""} is ${rupee(minOrder)}. Add ${rupee(minOrder - b.items)} more.</div>` : ""}
        <div id="placeError"></div>
        <button class="btn block split" type="button" id="placeOrder" ${blocked ? "disabled" : ""}>
          <span class="sm">${rupee(b.total)}<small>TOTAL</small></span><span>${!addr ? "Add an address" : state.payment === "upi_online" ? "Place order & pay ›" : "Place order ›"}</span>
        </button>
      </div>
    </div>`;
  }

  function bindCheckout() {
    $$('input[name="pay"]').forEach((el) => el.addEventListener("change", () => { state.payment = el.value; renderRoute(); }));
    const note = $("#orderNote");
    if (note) note.addEventListener("input", () => { state.note = note.value; });
    const name = $("#contactName");
    if (name) name.addEventListener("input", () => { state.user.name = name.value; });
    const btn = $("#placeOrder");
    if (btn) btn.addEventListener("click", placeOrder);
    const cf = $("#couponForm");
    if (cf) cf.addEventListener("submit", (e) => { e.preventDefault(); applyCoupon($("#couponIn").value); });
    // A coupon picked before logging in (or on another day) is checked once with the server.
    if (state.coupon && state.couponChecked !== state.coupon.code && bill().discount > 0) {
      state.couponChecked = state.coupon.code;
      applyCoupon(state.coupon.code, true);
    }
  }

  async function placeOrder() {
    if (!(state.addresses || []).some((a) => a.id === state.addressId)) { openAddress(); return; }
    const btn = $("#placeOrder");
    const slot = currentSlot();
    if (!slot || state.placing) return;
    state.placing = true;
    btn.disabled = true;
    btn.innerHTML = `<span>Placing order…</span>`;
    $("#placeError").innerHTML = "";
    try {
      const o = await api("POST", "orders", {
        items: cartLines().map((l) => ({ product_id: l.p.id, qty: l.q })),
        address_id: state.addressId,
        slot: slot.id,
        payment_method: state.payment,
        tip: state.tip,
        note: state.note.trim(),
        contact_name: (state.user.name || "").trim(),
        coupon: bill().discount > 0 ? state.coupon.code : ""
      });
      const saved = Math.round((Number(o.bill.mrp) - Number(o.bill.items) + Number(o.bill.discount || 0)) * 100) / 100;
      await FX.success("Order placed!", saved > 0 ? `You saved ${rupee(saved)} on this order` : esc(o.slot.label));
      state.cart = {}; saveCart();
      setCoupon(null);
      state.note = ""; state.tip = 0;
      state.placing = false;
      loadCatalog().catch(() => {});
      loadSlots().catch(() => {});
      refreshCartUI();
      location.hash = "#/order/" + o.id;
      loadBuyAgain().catch(() => {});
    } catch (e) {
      state.placing = false;
      if (e.code === "coupon") setCoupon(null, e.message + " The coupon was removed.");
      // refresh what may have changed (stock, prices, slots), then show the reason
      try { await Promise.all([loadCatalog(), loadSlots()]); } catch (x) { /* keep going */ }
      refreshCartUI();
      renderRoute();
      const box = $("#placeError");
      if (box) { box.innerHTML = `<div class="notice warn">${esc(e.message)}</div>`; box.scrollIntoView({ behavior: "smooth", block: "center" }); }
      else toast(e.message);
    }
  }

  const STEPS = ["placed", "confirmed", "packed", "out_for_delivery", "delivered"];
  const STEP_TEXT = {
    placed: ["Order placed", "We have received your order"],
    confirmed: ["Order confirmed", "Your order has been accepted"],
    packed: ["Packed", "Your items are packed and ready"],
    out_for_delivery: ["Out for delivery", "Your delivery partner is on the way"],
    delivered: ["Delivered", "Delivered. Thank you!"]
  };

  // ---------- pay online with UPI ----------
  function upiLink(o) {
    const c = state.config;
    // Standard UPI payment link. The UPI ID keeps its "@" (some apps don't decode %40); no merchant
    // fields, because personal/business UPI IDs without a gateway can be refused when they are present.
    const enc = (v) => encodeURIComponent(v).replace(/%40/g, "@");
    return `upi://pay?pa=${enc(c.upi_id)}&pn=${enc(c.upi_name)}&am=${Number(o.bill.total).toFixed(2)}&cu=INR&tn=${enc("Order " + o.number)}`;
  }
  function qrSvg(text) {
    try {
      const q = qrcode(0, "M");
      q.addData(text);
      q.make();
      return q.createSvgTag({ cellSize: 5, margin: 3, scalable: true });
    } catch (e) { return ""; }
  }
  function upiPanel(o) {
    const c = state.config;
    if (o.payment_method !== "upi_online" || o.status === "cancelled" || !c.upi_id) return "";
    if (o.payment_status === "paid") return `<div class="panel upi-pay paid"><b>✅ Payment received</b><div class="muted">Thank you! ${rupee(o.bill.total)} paid by UPI.</div></div>`;
    const link = upiLink(o);
    return `<div class="panel upi-pay">
      <h3>Pay ${rupee(o.bill.total)} with UPI</h3>
      <p class="muted" style="margin:0 0 10px">Scan with any UPI app (Google Pay, PhonePe, Paytm, BHIM). The amount is filled in for you.</p>
      <div class="upi-qr">${qrSvg(link)}</div>
      <div class="upi-to"><span>To <b>${esc(c.upi_name)}</b></span><span class="upi-id">${esc(c.upi_id)} <button class="linkish" type="button" data-copy="${esc(c.upi_id)}">Copy</button></span></div>
      <a class="btn block upi-app" href="${esc(link)}">⚡ Open UPI app to pay ${rupee(o.bill.total)}</a>
      ${o.payment_ref
        ? `<div class="saving" style="margin-top:12px">Payment reference <b>${esc(o.payment_ref)}</b> sent. We'll confirm it shortly.</div>`
        : `<form id="utrForm" data-order="${o.id}" style="margin-top:12px">
            <div class="field" style="margin-bottom:8px"><label for="utrIn">After paying, enter the UPI reference / UTR number</label>
            <input id="utrIn" inputmode="numeric" maxlength="30" required placeholder="e.g. 412356789012"></div>
            <div id="utrErr"></div><button class="btn ghost block" type="submit">I have paid</button></form>`}
    </div>`;
  }

  const RET_TONE = { requested: "", approved: "", picked_up: "", completed: "ok", rejected: "warn" };
  function returnsPanel(o) {
    const list = o.returns || [];
    if (!list.length && !o.can_return) return "";
    const until = o.return_until ? new Date(o.return_until.replace(" ", "T")).toLocaleString("en-IN", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" }) : "";
    return `<div class="panel"><h3>Returns</h3>
      ${list.map((r) => `<div class="ret-card ${RET_TONE[r.status] || ""}"><div class="ret-head"><b>${esc(r.number)}</b><span class="ret-st">${esc(r.status_label)}</span></div>
        <div class="muted" style="font-size:13px">${r.items.map((i) => `${esc(i.name)} × ${i.qty}`).join(", ")} · ${esc(r.reason_label)}</div>
        ${r.status === "requested" ? `<div class="muted" style="font-size:12px;margin-top:4px">We'll check it and tell you when we'll pick it up.</div>` : ""}
        ${r.status === "approved" ? `<div class="muted" style="font-size:12px;margin-top:4px">${r.status_label.includes("bring") ? "Please bring the items to the shop." : "Our delivery partner will collect the items. Keep them ready."}</div>` : ""}
        ${r.status === "rejected" && r.reject_reason ? `<div style="font-size:13px;margin-top:4px">${esc(r.reject_reason)}</div>` : ""}</div>`).join("")}
      ${o.can_return ? `<button class="btn ghost block" type="button" data-return="${o.id}" style="margin-top:${list.length ? 10 : 0}px">↩ Return items</button>
        <div class="muted" style="font-size:12px;margin-top:6px">You can ask for a return until ${esc(until)}.</div>` : ""}
    </div>`;
  }
  function openReturnForm(o) {
    const reasons = state.config.return_reasons || {};
    const taken = {};
    (o.returns || []).filter((r) => r.status !== "rejected").forEach((r) => r.items.forEach((i) => { taken[i.line_id] = (taken[i.line_id] || 0) + i.qty; }));
    const lines = o.items.map((i) => ({ ...i, max: i.qty - (taken[i.line_id] || 0) })).filter((i) => i.max > 0);
    openModal(`<h2>Return items</h2><p class="muted" style="margin-top:0">Choose what you want to return. We check every request and refund once the items are back with us.</p>
      <div class="ret-lines">${lines.map((i) => `<div class="ret-line" data-line="${i.line_id}" data-max="${i.max}">
        <div class="pic">${pic(i)}</div><div class="nm">${esc(i.name)}<small>${esc(i.size)} · ${rupee(i.price)} each</small></div>
        <div class="stepper"><button type="button" data-rq="-1" aria-label="One less">−</button><span>0</span><button type="button" data-rq="1" aria-label="One more">+</button></div></div>`).join("")}</div>
      <div class="field"><label for="rtReason">Reason</label><select id="rtReason">${Object.entries(reasons).map(([k, v]) => `<option value="${esc(k)}">${esc(v)}</option>`).join("")}</select></div>
      <div class="field"><label for="rtNote">Tell us more (optional)</label><textarea id="rtNote" rows="2" maxlength="300" placeholder="e.g. The oil pouch was leaking"></textarea></div>
      <div id="rtErr"></div><button class="btn block" type="button" id="rtSend">Ask for return</button>`);
    $$("#modalCard .ret-line").forEach((row) => row.querySelectorAll("[data-rq]").forEach((b) => b.addEventListener("click", () => {
      const sp = row.querySelector("span");
      sp.textContent = Math.max(0, Math.min(Number(row.dataset.max), Number(sp.textContent) + Number(b.dataset.rq)));
    })));
    $("#rtSend").addEventListener("click", async (e) => {
      const items = $$("#modalCard .ret-line").map((row) => ({ line_id: Number(row.dataset.line), qty: Number(row.querySelector("span").textContent) })).filter((x) => x.qty > 0);
      if (!items.length) { $("#rtErr").innerHTML = `<div class="notice warn">Tap + on the items you want to return.</div>`; return; }
      e.target.disabled = true;
      try {
        const r = await api("POST", `orders/${o.id}/returns`, { items, reason: $("#rtReason").value, note: $("#rtNote").value.trim() });
        closeModal(); toast(`Return ${r.number} sent. We'll be in touch.`); renderRoute();
      } catch (err) { e.target.disabled = false; $("#rtErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`; }
    });
  }

  function viewOrder(o) {
    state.lastOrder = o;
    const c = state.config;
    const done = o.status === "delivered";
    const cancelled = o.status === "cancelled";
    const idx = STEPS.indexOf(o.status);
    const truck = idx < 3 ? 12 : done ? 88 : 50;
    const hero = cancelled
      ? `<div class="track-hero cancelled"><small>Order ${esc(o.number)}</small><h1>Cancelled</h1><div class="mins">${esc(o.cancel_reason || "This order was cancelled")}</div></div>`
      : `<div class="track-hero ${done ? "done" : ""}"><small>Order ${esc(o.number)}</small><h1>${done ? "Delivered 🎉" : esc(STEP_TEXT[o.status][0])}</h1>
         <div class="mins">${done ? "Thank you for ordering from " + esc(c.company_name) : "Expected " + esc(o.slot.label)}</div></div>`;
    const eventAt = (st) => { const e = o.events.find((x) => x.status === st); return e ? new Date(e.at.replace(" ", "T")).toLocaleString("en-IN", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" }) : ""; };
    return `<div class="checkout">
      <div class="stack">
        ${hero}
        ${upiPanel(o)}
        ${cancelled ? "" : `<div class="map ${o.status === "out_for_delivery" ? "moving" : ""}" aria-hidden="true">
          <div class="route"><i style="width:${((truck - 12) / 76) * 100}%"></i></div>
          <div class="pin" style="left:12%">🏪</div><div class="pin" style="left:88%">🏠</div>
          <div class="rider" style="left:${truck}%">🛵</div>
        </div>`}
        ${o.status === "out_for_delivery" && o.delivery_partner ? `<div class="panel rider-card"><div class="av">🧑</div><div class="grow"><b>${esc(o.delivery_partner)}</b><div class="muted">Your delivery partner${o.stops_before != null ? ` · ${o.stops_before === 0 ? "<b>you're the next stop</b>" : `${o.stops_before} deliver${o.stops_before === 1 ? "y" : "ies"} before yours`}` : ""}</div></div></div>` : ""}
        ${cancelled ? "" : `<div class="panel"><h3>Order status</h3><ol class="steps">${STEPS.map((st, i) => `<li class="${i <= idx || done ? "done" : i === idx + 1 ? "now" : ""}"><span class="dot">${i <= idx || done ? "✓" : i + 1}</span><div><b>${STEP_TEXT[st][0]}</b><span>${eventAt(st) || STEP_TEXT[st][1]}</span></div></li>`).join("")}</ol>
          <p class="muted" style="margin:0">This page updates by itself.</p></div>`}
        ${c.support_phone ? `<div class="panel muted">Need help? Call <a href="tel:${esc(c.support_phone)}"><b>${esc(c.support_phone)}</b></a></div>` : ""}
      </div>
      <div class="stack sticky">
        <div class="panel"><h3>Order ${esc(o.number)}</h3>
          <div class="muted">Delivering to <b>${esc(o.address.label)}</b>, ${esc(o.address.line)}</div>
          ${o.note ? `<div class="muted" style="margin-top:6px">Note: ${esc(o.note)}</div>` : ""}
          <div style="margin-top:8px">${o.items.map((i) => `<div class="line-item"><div class="pic">${pic(i)}</div><div class="info"><div>${esc(i.name)}</div><div>${esc(i.size)} × ${i.qty}</div></div><b>${rupee(i.price * i.qty)}</b></div>`).join("")}</div>
        </div>
        ${billPanel(Object.assign({}, o.bill))}
        <div class="panel muted">Payment: ${esc(o.payment_label)} · ${o.payment_status === "paid" ? "<b style=\"color:var(--ok)\">Paid ✓</b>" : o.payment_method === "upi_online" ? (o.payment_ref ? "Checking your payment" : "Waiting for payment") : "To pay on delivery"}${o.status === "cancelled" && o.payment_status === "paid" ? "<br>Your refund will be sent to the same UPI account." : ""}</div>
        ${o.can_cancel ? `<button class="btn ghost block" type="button" data-cancel="${o.id}">Cancel order</button>` : ""}
        ${returnsPanel(o)}
        ${o.status === "delivered" ? `<div class="panel"><h3>Rate your items</h3>
          ${o.items.map((i) => `<div class="rate-row"><div class="grow">${esc(i.name)}</div><div class="star-pick" role="radiogroup" aria-label="Rate ${esc(i.name)}">${[1, 2, 3, 4, 5].map((n) => `<button type="button" class="${i.my_rating >= n ? "on" : ""}" data-rate="${o.id}:${i.product_id}:${n}" aria-label="${n} star${n > 1 ? "s" : ""}">★</button>`).join("")}</div></div>`).join("")}
        </div>` : ""}
        <button class="btn ghost block" type="button" data-reorder='${esc(JSON.stringify(o.items.map((i) => [i.product_id, i.qty])))}'>Order again</button>
      </div>
    </div>`;
  }

  function viewOrders(orders) {
    const account = `<div class="panel account-row"><div><b>${esc(state.user ? state.user.name || "My account" : "My account")}</b><div class="muted">+91 ${esc(state.user ? state.user.phone : "")}</div></div><button class="btn ghost" type="button" data-logout style="height:38px">Log out</button></div>`;
    if (!orders.length) return `${account}<div class="empty"><div class="big">📦</div><h2>No orders yet</h2><p>Your orders will show up here.</p><a class="btn" href="#/">Start shopping</a></div>`;
    return `${account}<div class="cat-title" style="margin-top:16px"><h1>My orders</h1></div>
      <div class="stack">${orders.map((o) => {
        const when = new Date(o.created_at.replace(" ", "T")).toLocaleString("en-IN", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" });
        const live = !["delivered", "cancelled"].includes(o.status);
        return `<a class="panel order-row" href="#/order/${o.id}">
          <div class="pics">${o.items.slice(0, 3).map((i) => `<span class="mini-pic">${pic(i)}</span>`).join("")}</div>
          <div class="grow"><div>${rupee(o.bill.total)} · ${o.item_count} item${o.item_count > 1 ? "s" : ""}</div><div>Ordered ${when} · ${esc(o.number)}</div></div>
          <span class="status-pill ${live ? "live" : o.status === "cancelled" ? "cancel" : ""}">${esc(o.status_label)}</span>
        </a>`;
      }).join("")}</div>`;
  }

  // ---------- cart drawer ----------
  // "You might also like": other products from the same categories as the cart.
  function suggestions(lines) {
    const inCart = new Set(lines.map((l) => l.p.id));
    const cats = new Set(lines.map((l) => l.p.category_id));
    const list = state.products.filter((p) => p.in_stock && !inCart.has(p.id) && cats.has(p.category_id)).slice(0, 8);
    if (!list.length) return "";
    return `<div class="panel"><h3>You might also like</h3><div class="rail" style="grid-auto-columns:140px">${list.map(card).join("")}</div></div>`;
  }
  function renderCart() {
    const lines = cartLines();
    const body = $("#cartBody");
    const foot = $("#cartFoot");
    if (!lines.length) {
      body.innerHTML = `<div class="empty"><div class="big">🛒</div><h2>Your cart is empty</h2><p>Add items to get started.</p></div>`;
      foot.innerHTML = `<button class="btn block" type="button" data-close-cart>Start shopping</button>`;
      return;
    }
    const b = bill(lines);
    body.innerHTML = `
      <div class="panel">
        ${slotSummary()}
        <div style="margin-top:8px">${lines.map(lineItem).join("")}</div>
      </div>
      ${freeDeliveryNudge(b)}
      ${suggestions(lines)}
      ${state.coupon || state.offers.length ? `<button class="panel coupon-mini" type="button" data-checkout><span class="tag">%</span><span class="grow">${state.coupon
        ? (b.discount ? `<b>${esc(state.coupon.code)}</b> applied · you save ${rupee(b.discount)}` : `<b>${esc(state.coupon.code)}</b>${b.couponShort ? ` · add ${rupee(b.couponShort)} more to use it` : ""}`)
        : `<b>${state.offers.length} offer${state.offers.length > 1 ? "s" : ""} available</b> · apply at checkout`}</span><span>›</span></button>` : ""}
      ${billPanel(b)}
      ${tipPanel()}
      <div class="panel"><h3>Cancellation policy</h3><p class="muted" style="margin:0">You can cancel free of charge until your order is packed.</p></div>`;
    foot.innerHTML = `<button class="btn block split" type="button" data-checkout>
      <span class="sm">${rupee(b.total)}<small>TOTAL</small></span><span>${state.user ? "Proceed ›" : "Login to proceed ›"}</span></button>`;
  }
  function openCart() {
    renderCart();
    $("#scrim").hidden = false;
    const d = $("#cartDrawer");
    d.classList.add("open");
    d.setAttribute("aria-hidden", "false");
  }
  function closeCart() {
    $("#scrim").hidden = true;
    const d = $("#cartDrawer");
    d.classList.remove("open");
    d.setAttribute("aria-hidden", "true");
  }

  // ---------- modals ----------
  function openModal(html) {
    $("#modalCard").innerHTML = `<button class="icon-btn" type="button" data-close-modal aria-label="Close">✕</button>` + html;
    $("#modal").hidden = false;
  }
  function closeModal() { $("#modal").hidden = true; $("#modal").classList.remove("sheet"); $("#modalCard").innerHTML = ""; }

  function openProduct(id) {
    const p = byId.get(String(id));
    if (!p) return;
    const d = off(p);
    const cat = catById.get(String(p.category_id));
    const similar = state.products.filter((x) => x.category_id === p.category_id && x.id !== p.id).slice(0, 6);
    const s = currentSlot();
    openModal(`
      <div class="pd-pic">${pic(p)}</div>
      <h2>${esc(p.name)}</h2>
      <div class="pd-meta">${[p.brand, cat && cat.name].filter(Boolean).map(esc).join(" · ")}</div>
      <div class="pd-facts">
        <div class="pd-fact"><small>Pack / bag size</small><b>${esc(p.size || "—")}</b></div>
        <div class="pd-fact"><small>Rate</small><b>${esc(unitRate(p, true) || rupee(p.price) + " per pack")}</b></div>
        <div class="pd-fact"><small>Rating</small><b>${p.rating_count ? `<span class="stars" style="font-size:15px">★ ${p.rating}</span> <span class="muted" style="font-size:12px">(${p.rating_count} rating${p.rating_count === 1 ? "" : "s"})</span>` : '<span class="muted" style="font-size:13px">No ratings yet</span>'}</b></div>
        <div class="pd-fact"><small>In stock</small><b>${!p.in_stock ? '<span style="color:var(--accent)">Out of stock</span>' : p.stock_left > 500 ? "Yes, available" : `${p.stock_left} left`}</b></div>
      </div>
      ${p.note ? `<div class="pd-note">${esc(p.note)}</div>` : ""}
      <div class="pd-row">
        <div class="pd-price"><b>${rupee(p.price)}</b>${d ? `<s>MRP ${rupee(p.mrp)}</s><em>${d}% OFF</em>` : ""}<div class="muted" style="font-size:12px">Inclusive of all taxes</div></div>
        <div data-ctl="${p.id}">${control(p)}</div>
      </div>
      ${similar.length ? `<h3 style="margin:18px 0 10px;font-size:15px">More in ${esc(cat.name)}</h3><div class="rail" style="grid-auto-columns:150px">${similar.map(card).join("")}</div>` : ""}
      <div class="pd-notes">Sold and delivered by ${esc(state.config.company_name)}.${s ? " Next delivery: " + esc(s.day + ", " + s.time) + "." : ""}</div>`);
  }

  async function openAddress() {
    if (!state.user) { openLogin(openAddress); return; }
    const icon = (l) => /work|office|shop/i.test(l) ? "🏢" : /home|house/i.test(l) ? "🏠" : "📍";
    const list = (state.addresses || []).map((a) => `<div class="opt ${a.id === state.addressId ? "on" : ""}"><label style="display:flex;gap:12px;align-items:center;flex:1;cursor:pointer"><input type="radio" name="addr" value="${a.id}" ${a.id === state.addressId ? "checked" : ""}><span class="ico">${icon(a.label)}</span><span><div class="t">${esc(a.label)}</div><div class="d">${esc(a.line)}</div></span></label><button class="icon-btn" type="button" data-del-addr="${a.id}" aria-label="Delete address">🗑</button></div>`).join("");
    openModal(`<h2>${list ? "Select delivery address" : "Add your delivery address"}</h2>
      ${list}
      ${list ? `<h3 style="margin:18px 0 10px;font-size:15px">Add a new address</h3>` : ""}
      <form id="addrForm">
        <button class="btn ghost block geo-btn" type="button" id="geoFill">📍 Use my current location</button>
        <div class="field"><label for="aLabel">Save as</label><input id="aLabel" required maxlength="30" placeholder="e.g. Home, Work, Mom's place"></div>
        <div class="field"><label for="aLine">Full address</label><textarea id="aLine" required maxlength="200" rows="2" placeholder="Flat / house no., building, street, area, city"></textarea></div>
        <div class="field"><label for="aPin">PIN code</label><input id="aPin" inputmode="numeric" maxlength="6" pattern="[1-9][0-9]{5}" placeholder="6-digit PIN" ${(state.config.areas || []).length ? "required" : ""}>
          <span class="muted" id="pinMsg" style="font-size:13px"></span></div>
        <div id="addrErr"></div>
        <button class="btn block" type="submit">Save address</button>
      </form>`);
    // Pre-fill from the detected location if we already have it.
    const fill = (loc) => {
      const f = $("#addrForm");
      if (!f || !loc) return;
      f.dataset.lat = loc.lat; f.dataset.lng = loc.lng;
      if (loc.text && !$("#aLine").value.trim()) $("#aLine").value = loc.text;
      const pm = /\b([1-9]\d{5})\b/.exec(loc.text || "");
      if (pm && !$("#aPin").value) { $("#aPin").value = pm[1]; $("#aPin").dispatchEvent(new Event("input")); }
      $("#geoFill").textContent = "📍 Location added. Add flat / house no. above if needed";
    };
    // Tell the customer straight away whether we deliver to their PIN code.
    $("#aPin").addEventListener("input", async () => {
      const pin = $("#aPin").value.replace(/\D/g, "");
      const msg = $("#pinMsg");
      $("#addrErr").innerHTML = "";
      if (pin.length !== 6 || !(state.config.areas || []).length) { msg.textContent = ""; return; }
      try {
        const r = await api("GET", "check-pin?pin=" + pin);
        msg.innerHTML = r.ok ? `<span style="color:var(--ok)">✓ We deliver here${r.area ? " (" + esc(r.area) + ")" : ""}</span>` : `<span style="color:var(--accent)">${esc(r.message)}</span>`;
      } catch (e) { msg.textContent = ""; }
    });
    if (state.loc) fill(state.loc);
    $("#geoFill").addEventListener("click", async () => {
      const btn = $("#geoFill");
      btn.disabled = true; btn.textContent = "Finding your location…";
      try { $("#aLine").value = ""; fill(await detectLocation()); }
      catch (err) { btn.textContent = "📍 Use my current location"; $("#addrErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`; }
      finally { btn.disabled = false; }
    });
    $$('input[name="addr"]').forEach((el) => el.addEventListener("change", () => {
      state.addressId = Number(el.value); store.set("addressId", state.addressId); updateHeader(); closeModal(); toast("Delivery address updated");
      if (["checkout", "profile"].includes(route().name)) renderRoute();
    }));
    $("#addrForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const btn = e.target.querySelector("button[type=submit]");
      btn.disabled = true;
      try {
        const form = $("#addrForm");
        const body = { label: $("#aLabel").value.trim(), line: $("#aLine").value.trim(), pincode: $("#aPin").value.trim() };
        if (form.dataset.lat) { body.lat = Number(form.dataset.lat); body.lng = Number(form.dataset.lng); }
        const a = await api("POST", "addresses", body);
        state.addresses.push(a); state.addressId = a.id; store.set("addressId", a.id);
        updateHeader(); closeModal(); toast("Address saved");
        if (["checkout", "profile"].includes(route().name)) renderRoute();
      } catch (err) {
        btn.disabled = false;
        $("#addrErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`;
      }
    });
  }

  function openLogin(then) {
    openModal(`<h2>Log in or sign up</h2>
      <form id="phoneForm">
        <p class="muted" style="margin-top:0">Enter your mobile number. We'll send you a 6-digit code.</p>
        <div class="field"><label for="phone">Mobile number</label><input id="phone" inputmode="numeric" maxlength="10" pattern="[6-9][0-9]{9}" required placeholder="10-digit number" autocomplete="tel-national"></div>
        <div id="loginErr"></div>
        <button class="btn block" type="submit">Send code</button>
      </form>`);
    $("#phone").focus();
    $("#phoneForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const phone = $("#phone").value.trim();
      const btn = e.target.querySelector("button[type=submit]");
      btn.disabled = true;
      try {
        const res = await api("POST", "auth/otp", { phone });
        showOtp(phone, res, then);
      } catch (err) {
        btn.disabled = false;
        $("#loginErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`;
      }
    });
  }
  function showOtp(phone, res, then) {
    openModal(`<h2>Enter the code</h2>
      <p class="muted" style="margin-top:0">We've sent a 6-digit code to +91 ${esc(phone)}.</p>
      ${res.dev_code ? `<div class="notice">Test mode: your code is <b>${esc(res.dev_code)}</b></div>` : ""}
      <form id="otpForm"><div class="otp">${[0, 1, 2, 3, 4, 5].map(() => `<input inputmode="numeric" maxlength="1" aria-label="Code digit" required autocomplete="one-time-code">`).join("")}</div>
      <div id="otpErr"></div>
      <button class="btn block" type="submit">Verify</button></form>
      <button class="btn ghost block" type="button" id="otpBack" style="margin-top:8px">Change number</button>`);
    const boxes = $$(".otp input");
    boxes[0].focus();
    boxes.forEach((b, i) => {
      b.addEventListener("input", () => {
        const digits = b.value.replace(/\D/g, "");
        if (digits.length > 1) { // pasted or autofilled the whole code
          digits.slice(0, 6).split("").forEach((d, k) => { if (boxes[k]) boxes[k].value = d; });
        } else b.value = digits;
        const next = boxes.find((x) => !x.value);
        if (next) { if (b.value) next.focus(); } else $("#otpForm").requestSubmit();
      });
      b.addEventListener("keydown", (ev) => { if (ev.key === "Backspace" && !b.value && boxes[i - 1]) boxes[i - 1].focus(); });
    });
    $("#otpBack").addEventListener("click", () => openLogin(then));
    let busy = false;
    $("#otpForm").addEventListener("submit", async (ev) => {
      ev.preventDefault();
      if (busy) return;
      busy = true;
      try {
        const r = await api("POST", "auth/verify", { phone, code: boxes.map((x) => x.value).join("") });
        setToken(r.token);
        state.user = r.customer;
        await loadAccount();
        updateHeader();
        if ($("#cartDrawer").classList.contains("open")) renderCart();
        const done = () => { closeModal(); toast("Logged in"); if (then) then(); else renderRoute(); };
        if (!state.user.name) askName(done); else done();
      } catch (err) {
        busy = false;
        boxes.forEach((x) => { x.value = ""; });
        boxes[0].focus();
        $("#otpErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`;
      }
    });
  }

  // Profile set-up right after the first login.
  function askName(done) {
    openModal(`<h2>Welcome! What's your name?</h2>
      <p class="muted" style="margin-top:0">So our delivery partner knows who to ask for.</p>
      <form id="setupForm"><div class="field"><label for="suName">Your name</label><input id="suName" maxlength="100" required autocomplete="name" placeholder="Full name"></div>
      <div id="suErr"></div><button class="btn block" type="submit">Continue</button></form>
      <button class="btn ghost block" type="button" id="suSkip" style="margin-top:8px">Skip for now</button>`);
    $("#suName").focus();
    $("#suSkip").addEventListener("click", done);
    $("#setupForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      try { state.user = await api("PATCH", "me", { name: $("#suName").value.trim() }); done(); }
      catch (err) { $("#suErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`; }
    });
  }

  // ---------- location ----------
  function detectLocation() {
    return new Promise((resolve, reject) => {
      if (!navigator.geolocation) { reject(new Error("This browser can't share location.")); return; }
      navigator.geolocation.getCurrentPosition(async (pos) => {
        const loc = { lat: Math.round(pos.coords.latitude * 1e7) / 1e7, lng: Math.round(pos.coords.longitude * 1e7) / 1e7, text: "" };
        loc.text = await placeName(loc.lat, loc.lng);
        state.loc = loc; store.set("loc", loc);
        updateHeader();
        resolve(loc);
      }, (err) => {
        reject(new Error(err.code === 1 ? "Location is blocked. Allow it for this site in your browser or phone settings, or type your address." : "Couldn't find your location. Please type your address."));
      }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 });
    });
  }
  // Turns coordinates into a readable address (OpenStreetMap). Falls back to plain coordinates.
  async function placeName(lat, lng) {
    try {
      const res = await fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&zoom=18&addressdetails=1&lat=${lat}&lon=${lng}`, { headers: { "Accept-Language": "en" } });
      const j = await res.json();
      const a = j.address || {};
      const parts = [[a.house_number, a.road].filter(Boolean).join(" "), a.neighbourhood || a.suburb, a.city || a.town || a.village || a.county, a.postcode].filter(Boolean);
      return parts.length ? parts.join(", ") : (j.display_name || "");
    } catch (e) { return `Near ${lat.toFixed(4)}, ${lng.toFixed(4)}`; }
  }
  function askLocation() {
    store.set("locAsked", Date.now());
    $("#modal").classList.add("sheet");
    openModal(`<div style="text-align:center"><div style="font-size:44px">📍</div>
      <h2 style="padding:0;margin:6px 0">Enable location</h2>
      <p class="muted">Allow location so we can find your address and show delivery times for your area.</p></div>
      <div id="locErr"></div>
      <button class="btn block" type="button" id="locYes">Enable location</button>
      <button class="btn ghost block" type="button" id="locNo" style="margin-top:8px">Enter address manually</button>`);
    $("#locYes").addEventListener("click", async () => {
      const b = $("#locYes"); b.disabled = true; b.textContent = "Finding your location…";
      try { const loc = await detectLocation(); closeModal(); toast("📍 " + (loc.text || "Location on")); if (route().name === "profile") renderRoute(); }
      catch (err) { b.disabled = false; b.textContent = "Try again"; $("#locErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`; }
    });
    $("#locNo").addEventListener("click", () => { closeModal(); openAddress(); });
  }

  function updateHeader() {
    const a = (state.addresses || []).find((x) => x.id === state.addressId);
    $("#addrLabel").textContent = a ? a.label : state.loc ? "📍 Current location" : "Select delivery location";
    $("#addrLine").textContent = a ? a.line : state.loc ? (state.loc.text || "Location on") : "Tap to set your address";
    $("#etaTitle").textContent = state.config ? nextDeliveryText() : "";
  }

  // ---------- events ----------
  document.addEventListener("click", async (e) => {
    const rb = e.target.closest("[data-return]");
    if (rb) { if (state.lastOrder && state.lastOrder.id === Number(rb.dataset.return)) openReturnForm(state.lastOrder); return; }
    const cpb = e.target.closest("[data-coupon-apply],[data-coupon-remove]");
    if (cpb) {
      if (cpb.dataset.couponApply) { cpb.disabled = true; await applyCoupon(cpb.dataset.couponApply); }
      else { setCoupon(null); refreshCartUI(); renderRoute(); toast("Coupon removed"); }
      return;
    }
    const t = e.target.closest("[data-add],[data-inc],[data-dec],[data-open],[data-go],[data-slot],[data-tip],[data-checkout],[data-close-cart],[data-close-modal],[data-address],[data-reorder],[data-login],[data-logout],[data-cancel],[data-del-addr],[data-retry],[data-filter],[data-clear-filters],[data-theme-set],[data-locate],[data-rate],[data-clear-recent]");
    if (!t) return;
    const d = t.dataset;
    if ((d.add || d.open) && route().name === "search") rememberSearch(route().params.get("q"));
    if (d.add) {
      const from = t.closest(".card, .modal-card");
      const pic = from && (from.querySelector(".thumb img, .thumb .ini, .pd-pic img, .pd-pic .ini") || from.querySelector(".thumb, .pd-pic"));
      setQty(d.add, 1);
      if (qty(d.add) > 0) FX.flyToCart(pic);
    }
    else if (d.inc) { setQty(d.inc, qty(d.inc) + 1); }
    else if (d.dec) { setQty(d.dec, qty(d.dec) - 1); }
    else if (d.open) { openProduct(d.open); }
    else if (d.go) { closeModal(); location.hash = d.go; }
    else if (d.slot) { state.slotId = d.slot; updateHeader(); renderRoute(); }
    else if (d.tip != null) { state.tip = Number(d.tip); if ($("#cartDrawer").classList.contains("open")) renderCart(); if (["checkout", "profile"].includes(route().name)) renderRoute(); }
    else if ("checkout" in d) {
      const go = () => { closeCart(); location.hash = "#/checkout"; if (["checkout", "profile"].includes(route().name)) renderRoute(); };
      if (state.user) go(); else openLogin(go);
    }
    else if ("closeCart" in d) { closeCart(); }
    else if ("closeModal" in d) { closeModal(); }
    else if ("address" in d) { openAddress(); }
    else if (d.reorder) {
      let added = 0;
      JSON.parse(d.reorder).forEach(([id, q]) => {
        const p = byId.get(String(id));
        if (p && p.in_stock) { state.cart[id] = Math.min(p.max_qty, (state.cart[id] || 0) + q); added++; }
      });
      saveCart(); refreshCartUI();
      if (added) { openCart(); toast("Items added to cart"); } else toast("These items are not available right now");
    }
    else if ("login" in d) { openLogin(); }
    else if ("logout" in d) {
      try { if (window.PTCNative) await window.PTCNative.beforeLogout(); } catch (x) { /* app only */ }
      try { await api("POST", "auth/logout"); } catch (x) { /* already logged out */ }
      setToken(null); state.user = null; state.addresses = null; state.buyAgain = []; updateHeader(); location.hash = "#/"; toast("Logged out");
    }
    else if (d.cancel) {
      if (!confirm("Cancel this order?")) return;
      t.disabled = true;
      try { await api("POST", `orders/${d.cancel}/cancel`, { reason: "Cancelled by customer" }); toast("Order cancelled"); loadCatalog().catch(() => {}); loadSlots().catch(() => {}); renderRoute(); }
      catch (err) { t.disabled = false; toast(err.message); }
    }
    else if (d.delAddr) {
      if (!confirm("Delete this address?")) return;
      try {
        await api("DELETE", "addresses/" + d.delAddr);
        state.addresses = state.addresses.filter((a) => a.id !== Number(d.delAddr));
        if (state.addressId === Number(d.delAddr)) state.addressId = state.addresses.length ? state.addresses[0].id : null;
        updateHeader();
        if (route().name === "profile") { renderRoute(); } else { openAddress(); if (["checkout", "profile"].includes(route().name)) renderRoute(); }
      } catch (err) { toast(err.message); }
    }
    else if ("retry" in d) { start(); }
    else if (d.filter) { openFilter(d.filter); }
    else if ("clearRecent" in d) { state.recent = []; store.set("recent", []); renderRoute(); }
    else if ("clearFilters" in d) {
      const r = route(); const p = new URLSearchParams(r.params);
      ["sort", "qty", "price", "brand"].forEach((k) => p.delete(k));
      history.replaceState(null, "", hashWith(r, p)); renderRoute();
    }
    else if (d.themeSet) { setTheme(d.themeSet); renderRoute(); }
    else if ("locate" in d) {
      t.disabled = true; t.textContent = "Finding your location…";
      try { const loc = await detectLocation(); toast("📍 " + (loc.text || "Location on")); }
      catch (err) { toast(err.message); }
      renderRoute();
    }
    else if (d.rate) {
      const [oid, pid, stars] = d.rate.split(":").map(Number);
      try {
        const o = await api("POST", `orders/${oid}/ratings`, { product_id: pid, stars });
        $("#app").innerHTML = viewOrder(o); toast("Thanks for rating!");
        loadCatalog().catch(() => {});
      } catch (err) { toast(err.message); }
    }
  });

  document.addEventListener("submit", async (e) => {
    if (e.target.id !== "utrForm") return;
    e.preventDefault();
    const f = e.target;
    const btn = f.querySelector("button");
    btn.disabled = true;
    try {
      const o = await api("POST", `orders/${f.dataset.order}/payment-ref`, { ref: $("#utrIn").value });
      $("#app").innerHTML = viewOrder(o);
      toast("Thanks! We'll confirm your payment shortly.");
    } catch (err) { btn.disabled = false; $("#utrErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`; }
  });
  document.addEventListener("click", (e) => {
    const b = e.target.closest("[data-copy]");
    if (!b) return;
    const done = () => toast("UPI ID copied");
    if (navigator.clipboard) navigator.clipboard.writeText(b.dataset.copy).then(done, () => toast(b.dataset.copy)); else toast(b.dataset.copy);
  });
  document.addEventListener("change", (e) => {
    if (e.target.id === "sortSel") {
      const r = route();
      const q = new URLSearchParams(r.params);
      if (e.target.value) q.set("sort", e.target.value); else q.delete("sort");
      location.hash = `#/c/${r.id}${q.toString() ? "?" + q : ""}`;
    }
  });

  // Motion: animate new cards and tilt photos whenever a page or the product window is drawn.
  let fxRaf = 0;
  const fxScan = () => { cancelAnimationFrame(fxRaf); fxRaf = requestAnimationFrame(() => { FX.reveal($("#app")); FX.tilt($("#app")); FX.tilt($("#modalCard")); FX.reveal($("#modalCard")); }); };
  if ("MutationObserver" in window) {
    new MutationObserver(fxScan).observe($("#app"), { childList: true });
    new MutationObserver(fxScan).observe($("#modalCard"), { childList: true });
  }

  $("#cartBtn").addEventListener("click", openCart);
  $("#cartBar").addEventListener("click", openCart);
  $("#closeCart").addEventListener("click", closeCart);
  $("#scrim").addEventListener("click", closeCart);
  $("#addressBtn").addEventListener("click", openAddress);
  $("#modal").addEventListener("click", (e) => { if (e.target.id === "modal") closeModal(); });
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") { closeModal(); closeCart(); } });

  const searchInput = $("#searchInput");
  let searchT;
  searchInput.addEventListener("input", () => {
    clearTimeout(searchT);
    searchT = setTimeout(() => {
      const target = "#/search?q=" + encodeURIComponent(searchInput.value.trim());
      if (route().name === "search") { history.replaceState(null, "", target); renderRoute(); }
      else location.hash = target;
    }, 150);
  });
  searchInput.addEventListener("focus", () => { if (route().name !== "search") location.hash = "#/search"; });
  $("#searchForm").addEventListener("submit", (e) => { e.preventDefault(); rememberSearch(searchInput.value); searchInput.blur(); });

  window.addEventListener("hashchange", () => { closeModal(); renderRoute(); window.scrollTo(0, 0); });

  // ---------- start ----------
  async function start() {
    $("#app").innerHTML = `<div class="sk sk-hero"></div><div class="sk-cats">${'<div class="sk"></div>'.repeat(8)}</div><div class="sk-rail">${'<div class="sk"></div>'.repeat(4)}</div>`;
    try {
      const [config] = await Promise.all([api("GET", "config"), loadCatalog(), loadSlots(), loadAccount()]);
      state.config = config;
    } catch (e) {
      $("#app").innerHTML = `<div class="empty"><div class="big">⚠️</div><h2>Could not load the shop</h2><p>${esc(e.message)}</p><button class="btn" type="button" data-retry>Try again</button></div>`;
      return;
    }
    document.title = state.config.company_name;
    const hints = state.products.slice(0, 8).map((p) => p.name);
    let hintI = 0;
    if (hints.length) {
      searchInput.placeholder = `Search "${hints[0]}"`;
      clearInterval(start._hints);
      start._hints = setInterval(() => { hintI = (hintI + 1) % hints.length; searchInput.placeholder = `Search "${hints[hintI]}"`; }, 2500);
    }
    // keep slots and stock fresh if the page stays open
    clearInterval(start._refresh);
    start._refresh = setInterval(() => {
      Promise.all([loadSlots(), loadCatalog()]).then(() => { updateHeader(); refreshCartUI(); }).catch(() => {});
    }, 5 * 60 * 1000);
    updateHeader();
    refreshCartUI();
    renderRoute();
    start._loadedAt = Date.now();
    // First visit: ask to enable location (again after a week if they said no).
    const asked = store.get("locAsked", 0);
    if (!state.loc && (!asked || Date.now() - asked > 7 * 86400000)) {
      setTimeout(() => { if ($("#modal").hidden) askLocation(); }, 1200);
    }
  }
  // Coming back to the app on an order page: show the latest status at once.
  document.addEventListener("visibilitychange", () => {
    if (!document.hidden && state.config && ["order", "orders"].includes(route().name)) renderRoute();
  });
  window.addEventListener("focus", () => { if (state.config && route().name === "order") renderRoute(); });
  // When the customer comes back to the app, refresh stock, prices and delivery times.
  document.addEventListener("visibilitychange", () => {
    if (document.hidden || !state.config || Date.now() - (start._loadedAt || 0) < 60000) return;
    start._loadedAt = Date.now();
    Promise.all([loadCatalog(), loadSlots(), api("GET", "config").then((c) => { state.config = c; })])
      .then(() => { updateHeader(); refreshCartUI(); if (route().name !== "checkout") renderRoute(); }).catch(() => {});
  });
  // For the phone app bridge (native.js): talk to the API with the customer's login, open a page.
  window.PTCShop = { api, go: (hash) => { location.hash = hash; }, toast, loggedIn: () => !!state.token };
  start();
})();
