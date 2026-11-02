/* Parshwa Trading Company: customer app. Talks to the API in /api. */
(function () {
  "use strict";

  const API = "api";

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
    placing: false
  };
  let byId = new Map();
  let catById = new Map();

  // ---------- helpers ----------
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const rupee = (n) => "₹" + (Math.round(n * 100) / 100).toLocaleString("en-IN", { maximumFractionDigits: 2 });
  const esc = (s) => String(s == null ? "" : s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const off = (p) => (p.mrp > p.price ? Math.round(((p.mrp - p.price) / p.mrp) * 100) : 0);
  // No photo yet: show the item's initials on a soft tile (no icons).
  const initials = (name) => String(name || "?").replace(/[^\p{L}\p{N}\s]/gu, " ").trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join("").toUpperCase() || "?";
  const pic = (p, cls = "") => p.image_url ? `<img class="${cls}" src="${esc(p.image_url)}" alt="" loading="lazy">` : `<span class="ini">${esc(initials(p.name))}</span>`;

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
    try {
      res = await fetch(`${API}/${path}`, { method, headers, body: body ? JSON.stringify(body) : undefined });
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
      state.addresses = (await api("GET", "addresses")).addresses;
      if (!state.addresses.some((a) => a.id === state.addressId)) state.addressId = state.addresses.length ? state.addresses[0].id : null;
    } catch (e) { if (e.status !== 401) throw e; }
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
    if (n <= 0) delete state.cart[id]; else state.cart[id] = n;
    saveCart();
    refreshCartUI();
  }
  function cartLines() {
    return Object.entries(state.cart).map(([id, q]) => ({ p: byId.get(id), q })).filter((l) => l.p);
  }
  // Preview only: the server works out the real bill when the order is placed.
  function bill(lines = cartLines(), tip = state.tip) {
    const c = state.config;
    const items = lines.reduce((s, l) => s + l.p.price * l.q, 0);
    const mrp = lines.reduce((s, l) => s + l.p.mrp * l.q, 0);
    const count = lines.reduce((s, l) => s + l.q, 0);
    const empty = items === 0;
    const delivery = empty || items >= c.free_delivery_at ? 0 : c.delivery_fee;
    const handling = empty ? 0 : c.handling_fee;
    const small_cart = !empty && items < c.small_cart_below ? c.small_cart_fee : 0;
    tip = empty ? 0 : tip;
    return { items, mrp, count, delivery, handling, small_cart, tip, total: items + delivery + handling + small_cart + tip, saved: mrp - items };
  }

  function control(p) {
    if (!p.in_stock) return `<span class="oos">Out of stock</span>`;
    const q = qty(p.id);
    if (!q) return `<button class="add-btn" type="button" data-add="${p.id}">ADD</button>`;
    return `<div class="stepper"><button type="button" data-dec="${p.id}" aria-label="Remove one">−</button><span>${q}</span><button type="button" data-inc="${p.id}" aria-label="Add one">+</button></div>`;
  }

  function refreshCartUI() {
    $$("[data-ctl]").forEach((el) => { const p = byId.get(el.dataset.ctl); if (p) el.innerHTML = control(p); });
    const b = bill();
    $("#cartBtnText").innerHTML = b.count
      ? `<span class="two-line"><span>${b.count} item${b.count > 1 ? "s" : ""}</span><span>${rupee(b.items)}</span></span>`
      : "My Cart";
    $("#cartBar").hidden = b.count === 0 || route().name === "checkout";
    $("#cartBarItems").textContent = `${b.count} item${b.count > 1 ? "s" : ""} · ${rupee(b.items)}`;
    if ($("#cartDrawer").classList.contains("open")) renderCart();
    if (route().name === "checkout" && !state.placing) renderRoute();
  }

  // ---------- product card ----------
  function card(p) {
    const d = off(p);
    return `<article class="card${p.in_stock ? "" : " is-oos"}">
      ${d ? `<span class="badge">${d}% OFF</span>` : ""}
      <button class="thumb" type="button" data-open="${p.id}" aria-label="View ${esc(p.name)}">${pic(p)}</button>
      ${p.brand ? `<span class="eta-chip">${esc(p.brand)}</span>` : ""}
      <button class="name" type="button" data-open="${p.id}">${esc(p.name)}</button>
      <div class="size">${esc(p.size)}</div>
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
    if (parts[0] === "search") return { name: "search", params };
    if (parts[0] === "checkout") return { name: "checkout", params };
    if (parts[0] === "order" && parts[1]) return { name: "order", id: decodeURIComponent(parts[1]), params };
    if (parts[0] === "orders") return { name: "orders", params };
    return { name: "home", params };
  }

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
    const sync = { home: viewHome, category: viewCategory, search: viewSearch, checkout: viewCheckout };
    if (sync[r.name]) {
      app.innerHTML = sync[r.name](r);
      if (r.name === "checkout") bindCheckout();
      return;
    }
    // views that need the server
    if (!state.token) { app.innerHTML = loginWall("Log in to see your orders"); return; }
    app.innerHTML = `<div class="empty"><div class="spinner"></div></div>`;
    try {
      if (r.name === "orders") {
        const data = await api("GET", "orders");
        if (seq === renderSeq) app.innerHTML = viewOrders(data.orders);
      } else if (r.name === "order") {
        const o = await api("GET", "orders/" + encodeURIComponent(r.id));
        if (seq !== renderSeq) return;
        app.innerHTML = viewOrder(o);
        if (!["delivered", "cancelled"].includes(o.status)) {
          ticker = setInterval(async () => {
            try {
              const fresh = await api("GET", "orders/" + encodeURIComponent(r.id));
              if (seq === renderSeq && fresh.status !== o.status) { o.status = fresh.status; app.innerHTML = viewOrder(fresh); if (["delivered", "cancelled"].includes(fresh.status)) clearInterval(ticker); }
            } catch (e) { /* try again next tick */ }
          }, 15000);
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
      <section class="hero">
        <div>
          <h1>${esc(c.company_name)}</h1>
          <p>${esc(c.tagline)}. Pick a delivery time that suits you, every day from ${hourText(c.open_hour)} to ${hourText(c.close_hour)}. Free delivery on orders above ${rupee(c.free_delivery_at)}.</p>
          ${state.categories.length ? `<a class="btn" href="#/c/${state.categories[0].id}">Shop now</a>` : ""}
        </div>
        <div class="hero-art" aria-hidden="true">🚚📦</div>
      </section>
      <div class="promo-row">
        <div class="promo"><span class="big">📅</span><div><b>Delivery when you want</b><br><span>Choose a delivery time today or later, 7 days a week</span></div></div>
        <div class="promo"><span class="big">🏷️</span><div><b>Best prices</b><br><span>Great offers below MRP on everyday products</span></div></div>
        <div class="promo"><span class="big">🚚</span><div><b>Free delivery</b><br><span>On every order above ${rupee(c.free_delivery_at)}</span></div></div>
      </div>
      <section class="section">
        <div class="section-head"><h2>Shop by category</h2></div>
        <div class="cat-grid">
          ${state.categories.map((cat) => `<a class="cat-tile" href="#/c/${cat.id}"><div class="pic" style="background:${esc(cat.tint)}">${pic(cat)}</div><span>${esc(cat.name)}</span></a>`).join("")}
        </div>
      </section>
      ${brands.length ? `<section class="section">
        <div class="section-head"><h2>Shop by brand</h2></div>
        <div class="tips">${brands.map((b) => `<button class="chip" type="button" data-go="#/search?q=${encodeURIComponent(b)}">${esc(b)}</button>`).join("")}</div>
      </section>` : ""}
      ${rails || `<div class="empty"><div class="big">📦</div><h2>No products yet</h2><p>Please check back soon.</p></div>`}`;
  }
  const hourText = (h) => (h % 12 || 12) + (h < 12 || h === 24 ? " AM" : " PM");

  function sortList(list, sort) {
    const l = list.slice();
    if (sort === "low") l.sort((a, b) => a.price - b.price);
    else if (sort === "high") l.sort((a, b) => b.price - a.price);
    else if (sort === "off") l.sort((a, b) => off(b) - off(a));
    return l;
  }
  function sortSelect(sort) {
    const opts = [["", "Relevance"], ["low", "Price (low to high)"], ["high", "Price (high to low)"], ["off", "Discount"]];
    return `<select class="select" id="sortSel" aria-label="Sort">${opts.map(([v, t]) => `<option value="${v}"${v === sort ? " selected" : ""}>${t}</option>`).join("")}</select>`;
  }

  function viewCategory(r) {
    const c = catById.get(String(r.id));
    if (!c) return `<div class="empty"><div class="big">🤷</div><h2>Category not found</h2><a class="btn" href="#/">Go home</a></div>`;
    const inCat = state.products.filter((p) => p.category_id === c.id);
    const brands = [...new Set(inCat.map((p) => p.brand).filter(Boolean))];
    const brand = r.params.get("brand") || "";
    const sort = r.params.get("sort") || "";
    const list = sortList(brand ? inCat.filter((p) => p.brand === brand) : inCat, sort);
    const navBtn = (value, label, icon) => {
      const q = new URLSearchParams(); if (value) q.set("brand", value); if (sort) q.set("sort", sort);
      return `<button type="button" class="${value === brand ? "on" : ""}" data-go="#/c/${c.id}${q.toString() ? "?" + q : ""}"><span class="mini">${icon}</span>${esc(label)}</button>`;
    };
    return `${storeNotice()}<div class="cat-layout">
      <nav class="subnav" aria-label="Brands">
        ${navBtn("", "All", pic(c))}
        ${brands.map((b) => navBtn(b, b, pic(inCat.find((p) => p.brand === b)))).join("")}
      </nav>
      <div>
        <div class="cat-title"><h1>${esc(c.name)}${brand ? " · " + esc(brand) : ""} <span class="muted">(${list.length})</span></h1>${sortSelect(sort)}</div>
        ${list.length ? `<div class="grid">${list.map(card).join("")}</div>` : `<div class="empty"><p>No products here yet.</p></div>`}
      </div>
    </div>`;
  }

  function viewSearch(r) {
    const q = (r.params.get("q") || "").trim();
    const input = $("#searchInput");
    if (document.activeElement !== input) input.value = q;
    if (!q) {
      const popular = [...new Set(state.products.map((p) => p.brand).filter(Boolean))].slice(0, 10);
      return `<section><div class="section-head"><h2>Popular searches</h2></div>
        <div class="tips">${popular.map((t) => `<button class="chip" type="button" data-go="#/search?q=${encodeURIComponent(t)}">🔍 ${esc(t)}</button>`).join("")}</div></section>`;
    }
    const terms = q.toLowerCase().split(/\s+/);
    const hits = state.products.filter((p) => {
      const cat = catById.get(String(p.category_id));
      const hay = [p.name, p.brand, p.size, cat ? cat.name : ""].join(" ").toLowerCase();
      return terms.every((t) => hay.includes(t));
    });
    if (!hits.length) return `<div class="empty"><div class="big">🔍</div><h2>No results for "${esc(q)}"</h2><p>Try another product or brand name.</p></div>`;
    return `${storeNotice()}<div class="cat-title"><h1>Results for "${esc(q)}" <span class="muted">(${hits.length})</span></h1></div>
      <div class="grid">${hits.map(card).join("")}</div>`;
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
    const minShort = c.min_order > 0 && b.items < c.min_order;
    const blocked = !c.accepting_orders || !s || !addr || !state.payment || minShort;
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
          ${methods.map((m) => `<label class="opt ${state.payment === m.id ? "on" : ""}"><input type="radio" name="pay" value="${esc(m.id)}" ${state.payment === m.id ? "checked" : ""}><span class="ico">${m.id === "cod" ? "💵" : "📱"}</span><span><div class="t">${esc(m.title)}</div><div class="d">${esc(m.note)}</div></span></label>`).join("")}
        </div>
      </div>
      <div class="stack sticky">
        <div class="panel">
          ${slotSummary()}
          <div style="margin-top:8px">${lines.map(lineItem).join("")}</div>
        </div>
        ${freeDeliveryNudge(b)}
        ${billPanel(b)}
        ${minShort ? `<div class="panel muted">Minimum order is ${rupee(c.min_order)}. Add ${rupee(c.min_order - b.items)} more.</div>` : ""}
        <div id="placeError"></div>
        <button class="btn block split" type="button" id="placeOrder" ${blocked ? "disabled" : ""}>
          <span class="sm">${rupee(b.total)}<small>TOTAL</small></span><span>${!addr ? "Add an address" : "Place order ›"}</span>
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
  }

  async function placeOrder() {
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
        contact_name: (state.user.name || "").trim()
      });
      state.cart = {}; saveCart();
      state.note = ""; state.tip = 0;
      state.placing = false;
      loadCatalog().catch(() => {});
      loadSlots().catch(() => {});
      refreshCartUI();
      location.hash = "#/order/" + o.id;
      toast("Order placed!");
    } catch (e) {
      state.placing = false;
      // refresh what may have changed (stock, prices, slots), then show the reason
      try { await Promise.all([loadCatalog(), loadSlots()]); } catch (x) { /* keep going */ }
      refreshCartUI();
      renderRoute();
      const box = $("#placeError");
      if (box) box.innerHTML = `<div class="notice warn">${esc(e.message)}</div>`;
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

  function viewOrder(o) {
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
        ${cancelled ? "" : `<div class="map" aria-hidden="true">
          <div class="route"><i style="width:${((truck - 12) / 76) * 100}%"></i></div>
          <div class="pin" style="left:12%">🏪</div><div class="pin" style="left:88%">🏠</div>
          <div class="rider" style="left:${truck}%">🛵</div>
        </div>`}
        ${o.status === "out_for_delivery" && o.delivery_partner ? `<div class="panel rider-card"><div class="av">🧑</div><div class="grow"><b>${esc(o.delivery_partner)}</b><div class="muted">Your delivery partner</div></div></div>` : ""}
        ${cancelled ? "" : `<div class="panel"><h3>Order status</h3><ol class="steps">${STEPS.map((st, i) => `<li class="${i < idx || done ? "done" : i === idx ? "now" : ""}"><span class="dot">${i < idx || done ? "✓" : i + 1}</span><div><b>${STEP_TEXT[st][0]}</b><span>${eventAt(st) || STEP_TEXT[st][1]}</span></div></li>`).join("")}</ol>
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
        <div class="panel muted">Payment: ${esc(o.payment_label)} · ${o.payment_status === "paid" ? "Paid" : "To pay on delivery"}</div>
        ${o.can_cancel ? `<button class="btn ghost block" type="button" data-cancel="${o.id}">Cancel order</button>` : ""}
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
  function closeModal() { $("#modal").hidden = true; $("#modalCard").innerHTML = ""; }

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
      <div class="pd-meta">${[p.size, p.brand, cat && cat.name].filter(Boolean).map(esc).join(" · ")}</div>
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
        <div class="field"><label for="aLabel">Save as</label><input id="aLabel" required maxlength="30" placeholder="e.g. Home, Work, Mom's place"></div>
        <div class="field"><label for="aLine">Full address</label><textarea id="aLine" required maxlength="200" rows="2" placeholder="Flat / house no., building, street, area, city, PIN"></textarea></div>
        <div id="addrErr"></div>
        <button class="btn block" type="submit">Save address</button>
      </form>`);
    $$('input[name="addr"]').forEach((el) => el.addEventListener("change", () => {
      state.addressId = Number(el.value); store.set("addressId", state.addressId); updateHeader(); closeModal(); toast("Delivery address updated");
      if (route().name === "checkout") renderRoute();
    }));
    $("#addrForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const btn = e.target.querySelector("button[type=submit]");
      btn.disabled = true;
      try {
        const a = await api("POST", "addresses", { label: $("#aLabel").value.trim(), line: $("#aLine").value.trim() });
        state.addresses.push(a); state.addressId = a.id; store.set("addressId", a.id);
        updateHeader(); closeModal(); toast("Address saved");
        if (route().name === "checkout") renderRoute();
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
        closeModal(); toast("Logged in");
        updateHeader();
        if ($("#cartDrawer").classList.contains("open")) renderCart();
        if (then) then(); else renderRoute();
      } catch (err) {
        busy = false;
        boxes.forEach((x) => { x.value = ""; });
        boxes[0].focus();
        $("#otpErr").innerHTML = `<div class="notice warn">${esc(err.message)}</div>`;
      }
    });
  }

  function updateHeader() {
    const a = (state.addresses || []).find((x) => x.id === state.addressId);
    $("#addrLabel").textContent = a ? a.label : (state.user ? "Add address" : "Log in");
    $("#addrLine").textContent = a ? a.line : "to set your delivery address";
    $("#etaTitle").textContent = state.config ? nextDeliveryText() : "";
  }

  // ---------- events ----------
  document.addEventListener("click", async (e) => {
    const t = e.target.closest("[data-add],[data-inc],[data-dec],[data-open],[data-go],[data-slot],[data-tip],[data-checkout],[data-close-cart],[data-close-modal],[data-address],[data-reorder],[data-login],[data-logout],[data-cancel],[data-del-addr],[data-retry]");
    if (!t) return;
    const d = t.dataset;
    if (d.add) { setQty(d.add, 1); }
    else if (d.inc) { setQty(d.inc, qty(d.inc) + 1); }
    else if (d.dec) { setQty(d.dec, qty(d.dec) - 1); }
    else if (d.open) { openProduct(d.open); }
    else if (d.go) { closeModal(); location.hash = d.go; }
    else if (d.slot) { state.slotId = d.slot; updateHeader(); renderRoute(); }
    else if (d.tip != null) { state.tip = Number(d.tip); if ($("#cartDrawer").classList.contains("open")) renderCart(); if (route().name === "checkout") renderRoute(); }
    else if ("checkout" in d) {
      const go = () => { closeCart(); location.hash = "#/checkout"; if (route().name === "checkout") renderRoute(); };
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
      try { await api("POST", "auth/logout"); } catch (x) { /* already logged out */ }
      setToken(null); state.user = null; state.addresses = null; updateHeader(); location.hash = "#/"; toast("Logged out");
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
        updateHeader(); openAddress();
        if (route().name === "checkout") renderRoute();
      } catch (err) { toast(err.message); }
    }
    else if ("retry" in d) { start(); }
  });

  document.addEventListener("change", (e) => {
    if (e.target.id === "sortSel") {
      const r = route();
      const q = new URLSearchParams(r.params);
      if (e.target.value) q.set("sort", e.target.value); else q.delete("sort");
      location.hash = `#/c/${r.id}${q.toString() ? "?" + q : ""}`;
    }
  });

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
  $("#searchForm").addEventListener("submit", (e) => { e.preventDefault(); searchInput.blur(); });

  window.addEventListener("hashchange", () => { closeModal(); renderRoute(); window.scrollTo(0, 0); });

  // ---------- start ----------
  async function start() {
    $("#app").innerHTML = `<div class="empty"><div class="spinner"></div><p>Loading…</p></div>`;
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
  }
  // When the customer comes back to the app, refresh stock, prices and delivery times.
  document.addEventListener("visibilitychange", () => {
    if (document.hidden || !state.config || Date.now() - (start._loadedAt || 0) < 60000) return;
    start._loadedAt = Date.now();
    Promise.all([loadCatalog(), loadSlots(), api("GET", "config").then((c) => { state.config = c; })])
      .then(() => { updateHeader(); refreshCartUI(); if (route().name !== "checkout") renderRoute(); }).catch(() => {});
  });
  start();
})();
