/* Parshwa Trading Company: delivery app prototype. No backend; state lives in localStorage. */
(function () {
  "use strict";

  const { company, categories, products, addresses: seedAddresses } = window.QM_DATA;
  products.forEach((p) => { if (p.id == null) p.id = p.sku; p.id = String(p.id); });
  const byId = new Map(products.map((p) => [p.id, p]));
  const catById = new Map(categories.map((c) => [c.id, c]));

  // Charges (change these to set your own rules)
  const FREE_DELIVERY_AT = 199;   // free delivery when items total reaches this
  const DELIVERY_FEE = 30;        // delivery fee below that
  const HANDLING_FEE = 4;         // per order
  const SMALL_CART_BELOW = 99;    // small-cart fee applies below this items total
  const SMALL_CART_FEE = 20;
  const TIPS = [0, 20, 30, 50];
  // Delivery slots: 2-hour windows every day between these hours; today's slots need this much notice.
  const OPEN_HOUR = 8;
  const CLOSE_HOUR = 22;
  const SLOT_HOURS = 2;
  const NOTICE_HOURS = 1;
  const DAYS_AHEAD = 3;
  // Status steps. "at" is seconds after ordering: the prototype moves through them quickly so the flow can be seen.
  const STAGES = [
    { at: 0, title: "Order placed", note: "We have received your order" },
    { at: 6, title: "Order confirmed", note: "Parshwa Trading Company has accepted your order" },
    { at: 14, title: "Packed", note: "Your items are packed and ready" },
    { at: 24, title: "Out for delivery", note: "Your delivery partner is on the way" },
    { at: 36, title: "Delivered", note: "Delivered. Thank you!" }
  ];
  const DRIVERS = ["Ravi K.", "Imran S.", "Deepak M.", "Suresh P.", "Arjun R."];

  // ---------- storage ----------
  const store = {
    get(key, fallback) {
      try {
        const v = localStorage.getItem("ptc." + key);
        return v == null ? fallback : JSON.parse(v);
      } catch (e) { return fallback; }
    },
    set(key, value) {
      try { localStorage.setItem("ptc." + key, JSON.stringify(value)); } catch (e) { /* storage unavailable */ }
    }
  };

  const state = {
    cart: store.get("cart", {}),             // { productId: qty }
    addresses: store.get("addresses", seedAddresses),
    addressId: store.get("addressId", seedAddresses[0].id),
    user: store.get("user", null),           // { phone, name }
    orders: store.get("orders", []),
    payment: "upi",
    slotId: null,
    note: "",
    tip: 0
  };
  function save() {
    store.set("cart", state.cart);
    store.set("addresses", state.addresses);
    store.set("addressId", state.addressId);
    store.set("user", state.user);
    store.set("orders", state.orders);
  }

  // ---------- helpers ----------
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const rupee = (n) => "₹" + (Math.round(n * 100) / 100).toLocaleString("en-IN", { maximumFractionDigits: 2 });
  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const off = (p) => (p.mrp > p.price ? Math.round(((p.mrp - p.price) / p.mrp) * 100) : 0);
  const currentAddress = () => state.addresses.find((a) => a.id === state.addressId) || state.addresses[0];

  function toast(msg) {
    const t = $("#toast");
    t.textContent = msg;
    t.classList.add("show");
    clearTimeout(toast._t);
    toast._t = setTimeout(() => t.classList.remove("show"), 1800);
  }

  // ---------- delivery slots (every day, 2-hour windows) ----------
  const hourText = (h) => (h % 12 || 12) + (h < 12 || h === 24 ? " AM" : " PM");
  function dayLabel(d) {
    const today = new Date(); today.setHours(0, 0, 0, 0);
    const diff = Math.round((d - today) / 86400000);
    const date = d.toLocaleDateString("en-IN", { weekday: "short", day: "numeric", month: "short" });
    return diff === 0 ? "Today" : diff === 1 ? "Tomorrow, " + date : date;
  }
  function slots() {
    const now = new Date();
    const out = [];
    for (let i = 0; i < DAYS_AHEAD; i++) {
      const d = new Date(); d.setHours(0, 0, 0, 0); d.setDate(d.getDate() + i);
      for (let h = OPEN_HOUR; h + SLOT_HOURS <= CLOSE_HOUR; h += SLOT_HOURS) {
        const start = new Date(d); start.setHours(h);
        if (start - now < NOTICE_HOURS * 3600000) continue;
        const time = hourText(h) + " – " + hourText(h + SLOT_HOURS);
        const day = dayLabel(d);
        out.push({ id: d.toDateString() + "@" + h, day, time, label: day + ", " + time });
      }
    }
    return out;
  }
  function currentSlot() {
    const all = slots();
    return all.find((x) => x.id === state.slotId) || all[0];
  }
  function nextDeliveryText() {
    const x = currentSlot();
    return (x.day === "Today" ? "Delivery today, " : x.day.startsWith("Tomorrow") ? "Delivery tomorrow, " : "Delivery " + x.day + ", ") + x.time;
  }

  // ---------- cart ----------
  function qty(id) { return state.cart[id] || 0; }
  function setQty(id, n) {
    if (n > 99) { toast("You can add up to 99 of an item"); n = 99; }
    if (n <= 0) delete state.cart[id];
    else state.cart[id] = n;
    save();
    refreshCartUI();
  }
  function cartLines() {
    return Object.entries(state.cart)
      .map(([id, q]) => ({ p: byId.get(id), q }))
      .filter((l) => l.p);
  }
  function bill(lines = cartLines(), tip = state.tip) {
    const items = lines.reduce((s, l) => s + l.p.price * l.q, 0);
    const mrp = lines.reduce((s, l) => s + l.p.mrp * l.q, 0);
    const count = lines.reduce((s, l) => s + l.q, 0);
    const empty = items === 0;
    const delivery = empty || items >= FREE_DELIVERY_AT ? 0 : DELIVERY_FEE;
    const handling = empty ? 0 : HANDLING_FEE;
    const smallCart = !empty && items < SMALL_CART_BELOW ? SMALL_CART_FEE : 0;
    tip = empty ? 0 : tip;
    return { items, mrp, count, delivery, handling, smallCart, tip, total: items + delivery + handling + smallCart + tip, saved: mrp - items };
  }

  function control(p) {
    const q = qty(p.id);
    if (!q) return `<button class="add-btn" type="button" data-add="${esc(p.id)}">ADD</button>`;
    return `<div class="stepper"><button type="button" data-dec="${esc(p.id)}" aria-label="Remove one">−</button><span>${q}</span><button type="button" data-inc="${esc(p.id)}" aria-label="Add one">+</button></div>`;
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
    if (route().name === "checkout") renderRoute();
  }

  // ---------- product card ----------
  function card(p) {
    const d = off(p);
    return `<article class="card">
      ${d ? `<span class="badge">${d}% OFF</span>` : ""}
      <button class="thumb" type="button" data-open="${esc(p.id)}" aria-label="View ${esc(p.name)}">${p.img}</button>
      <span class="eta-chip">${esc(p.brand)}</span>
      <button class="name" type="button" data-open="${esc(p.id)}">${esc(p.name)}</button>
      <div class="size">${esc(p.size)}</div>
      <div class="row">
        <div class="price"><b>${rupee(p.price)}</b>${d ? `<s>MRP ${rupee(p.mrp)}</s>` : ""}</div>
        <div data-ctl="${esc(p.id)}">${control(p)}</div>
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
  function renderRoute() {
    clearInterval(ticker);
    const r = route();
    const views = { home: viewHome, category: viewCategory, search: viewSearch, checkout: viewCheckout, order: viewOrder, orders: viewOrders };
    $("#app").innerHTML = views[r.name](r);
    if (r.name !== "search") $("#searchInput").value = "";
    if (r.name === "order") startTracking(r.id);
    if (r.name === "checkout") bindCheckout();
    $("#cartBar").hidden = bill().count === 0 || r.name === "checkout";
  }

  // ---------- views ----------
  function viewHome() {
    const brands = [...new Set(products.map((p) => p.brand))];
    const rails = categories.map((c) => {
      const list = products.filter((p) => p.cat === c.id);
      if (!list.length) return "";
      return `<section class="section">
        <div class="section-head"><h2>${esc(c.name)}</h2><a href="#/c/${encodeURIComponent(c.id)}">see all</a></div>
        <div class="rail">${list.slice(0, 12).map(card).join("")}</div>
      </section>`;
    }).join("");
    return `
      <section class="hero">
        <div>
          <h1>${esc(company.name)}</h1>
          <p>${esc(company.tagline)}. Pick a delivery time that suits you, every day from ${hourText(OPEN_HOUR)} to ${hourText(CLOSE_HOUR)}. Free delivery on orders above ${rupee(FREE_DELIVERY_AT)}.</p>
          <a class="btn" href="#/c/${encodeURIComponent(categories[0].id)}">Shop now</a>
        </div>
        <div class="hero-art" aria-hidden="true">🚚📦</div>
      </section>
      <div class="promo-row">
        <div class="promo"><span class="big">📅</span><div><b>Delivery when you want</b><br><span>Choose a 2-hour slot today or later, 7 days a week</span></div></div>
        <div class="promo"><span class="big">🏷️</span><div><b>Best prices</b><br><span>Great offers below MRP on everyday products</span></div></div>
        <div class="promo"><span class="big">🚚</span><div><b>Free delivery</b><br><span>On every order above ${rupee(FREE_DELIVERY_AT)}</span></div></div>
      </div>
      <section class="section">
        <div class="section-head"><h2>Shop by category</h2></div>
        <div class="cat-grid">
          ${categories.map((c) => `<a class="cat-tile" href="#/c/${encodeURIComponent(c.id)}"><div class="pic" style="background:${c.tint}">${c.img}</div><span>${esc(c.name)}</span></a>`).join("")}
        </div>
      </section>
      <section class="section">
        <div class="section-head"><h2>Shop by brand</h2></div>
        <div class="tips">${brands.map((b) => `<button class="chip" type="button" data-go="#/search?q=${encodeURIComponent(b)}">${esc(b)}</button>`).join("")}</div>
      </section>
      ${rails}`;
  }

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
    const c = catById.get(r.id);
    if (!c) return `<div class="empty"><div class="big">🤷</div><h2>Category not found</h2><a class="btn" href="#/">Go home</a></div>`;
    const inCat = products.filter((p) => p.cat === c.id);
    const brands = [...new Set(inCat.map((p) => p.brand))];
    const brand = r.params.get("brand") || "";
    const sort = r.params.get("sort") || "";
    const list = sortList(brand ? inCat.filter((p) => p.brand === brand) : inCat, sort);
    const navBtn = (value, label, icon) => {
      const q = new URLSearchParams(); if (value) q.set("brand", value); if (sort) q.set("sort", sort);
      return `<button type="button" class="${value === brand ? "on" : ""}" data-go="#/c/${encodeURIComponent(c.id)}${q.toString() ? "?" + q : ""}"><span class="mini">${icon}</span>${esc(label)}</button>`;
    };
    return `<div class="cat-layout">
      <nav class="subnav" aria-label="Brands">
        ${navBtn("", "All", c.img)}
        ${brands.map((b) => navBtn(b, b, inCat.find((p) => p.brand === b).img)).join("")}
      </nav>
      <div>
        <div class="cat-title"><h1>${esc(c.name)}${brand ? " · " + esc(brand) : ""} <span class="muted">(${list.length})</span></h1>${sortSelect(sort)}</div>
        <div class="grid">${list.map(card).join("")}</div>
      </div>
    </div>`;
  }

  function viewSearch(r) {
    const q = (r.params.get("q") || "").trim();
    const input = $("#searchInput");
    if (document.activeElement !== input) input.value = q;
    if (!q) {
      const popular = [...new Set(products.map((p) => p.brand))].concat(["tea", "biscuits", "butter", "soap"]);
      return `<section><div class="section-head"><h2>Popular searches</h2></div>
        <div class="tips">${popular.map((t) => `<button class="chip" type="button" data-go="#/search?q=${encodeURIComponent(t)}">🔍 ${esc(t)}</button>`).join("")}</div></section>`;
    }
    const terms = q.toLowerCase().split(/\s+/);
    const hits = products.filter((p) => {
      const hay = [p.name, p.brand, p.sku, p.size, catById.get(p.cat).name].join(" ").toLowerCase();
      return terms.every((t) => hay.includes(t));
    });
    if (!hits.length) return `<div class="empty"><div class="big">🔍</div><h2>No results for "${esc(q)}"</h2><p>Try a brand like Amul, Parle or Tata.</p></div>`;
    return `<div class="cat-title"><h1>Results for "${esc(q)}" <span class="muted">(${hits.length})</span></h1></div>
      <div class="grid">${hits.map(card).join("")}</div>`;
  }

  function billPanel(b) {
    return `<div class="panel">
      <h3>Bill details</h3>
      <div class="bill-row"><span>Items total ${b.saved > 0 ? `<s class="muted">${rupee(b.mrp)}</s>` : ""}</span><span>${rupee(b.items)}</span></div>
      <div class="bill-row"><span>Delivery charge</span><span>${b.delivery ? rupee(b.delivery) : `<span class="free">FREE</span>`}</span></div>
      ${b.handling ? `<div class="bill-row"><span>Handling charge</span><span>${rupee(b.handling)}</span></div>` : ""}
      ${b.smallCart ? `<div class="bill-row"><span>Small cart charge <small>(below ${rupee(SMALL_CART_BELOW)})</small></span><span>${rupee(b.smallCart)}</span></div>` : ""}
      ${b.tip ? `<div class="bill-row"><span>Tip for delivery partner</span><span>${rupee(b.tip)}</span></div>` : ""}
      <div class="bill-row total"><span>Grand total</span><span>${rupee(b.total)}</span></div>
      <div class="muted" style="font-size:12px;margin-top:4px">Prices include all taxes.</div>
    </div>`;
  }
  function freeDeliveryNudge(b) {
    if (b.items >= FREE_DELIVERY_AT) return `<div class="saving">🎉 You get FREE delivery${b.saved > 0 ? ` and save ${rupee(b.saved)} on MRP` : ""}</div>`;
    const pct = Math.round((b.items / FREE_DELIVERY_AT) * 100);
    return `<div class="panel"><div class="muted">Add items worth <b>${rupee(FREE_DELIVERY_AT - b.items)}</b> more for FREE delivery</div><div class="progress"><i style="width:${pct}%"></i></div></div>`;
  }
  function tipPanel() {
    return `<div class="panel"><h3>Tip your delivery partner</h3>
      <p class="muted" style="margin:0 0 10px">The whole tip goes to your delivery partner.</p>
      <div class="tips">${TIPS.map((t) => `<button class="chip ${state.tip === t ? "on" : ""}" type="button" data-tip="${t}">${t ? rupee(t) : "No tip"}</button>`).join("")}</div>
    </div>`;
  }
  function slotSummary() {
    const s = currentSlot();
    return `<div class="eta-panel"><div class="clock">📅</div><div><b>${esc(s.day)}</b><span>Delivery between ${esc(s.time)}</span></div></div>`;
  }

  function viewCheckout() {
    const lines = cartLines();
    if (!lines.length) return `<div class="empty"><div class="big">🛒</div><h2>Your cart is empty</h2><p>Add something to check out.</p><a class="btn" href="#/">Start shopping</a></div>`;
    if (!state.user) return `<div class="empty"><div class="big">🔐</div><h2>Log in to check out</h2><p>We need your mobile number to deliver your order.</p><button class="btn" type="button" data-login>Log in</button></div>`;
    const b = bill(lines);
    const a = currentAddress();
    const s = currentSlot();
    const pays = [
      ["upi", "📱", "UPI", "Pay with any UPI app"],
      ["card", "💳", "Credit / Debit card", "Visa, Mastercard, RuPay"],
      ["cod", "💵", "Cash on delivery", "Pay when your order arrives"]
    ];
    const byDay = slots().reduce((m, x) => { (m[x.day] = m[x.day] || []).push(x); return m; }, {});
    return `<div class="checkout">
      <div class="stack">
        <h1>Checkout</h1>
        <div class="panel">
          <h3>Delivering to</h3>
          <div class="eta-panel"><div class="clock">📍</div><div style="flex:1;min-width:0"><b>${esc(a.label)}</b><span>${esc(a.line)}</span></div>
          <button class="btn ghost" type="button" data-address style="height:38px">Change</button></div>
        </div>
        <div class="panel">
          <h3>Choose a delivery time</h3>
          ${Object.entries(byDay).map(([day, list]) => `<div style="margin-bottom:10px"><div class="muted" style="font-weight:700;margin-bottom:6px">${esc(day)}</div>
            <div class="tips">${list.map((x) => `<button class="chip ${x.id === s.id ? "on" : ""}" type="button" data-slot="${esc(x.id)}">${esc(x.time)}</button>`).join("")}</div></div>`).join("")}
        </div>
        <div class="panel">
          <h3>Note for delivery (optional)</h3>
          <div class="field" style="margin:0"><textarea id="orderNote" rows="2" maxlength="200" placeholder="e.g. Leave at the door, don't ring the bell">${esc(state.note)}</textarea></div>
        </div>
        ${tipPanel()}
        <div class="panel">
          <h3>Payment method</h3>
          ${pays.map(([k, ico, t, d]) => `<label class="opt ${state.payment === k ? "on" : ""}"><input type="radio" name="pay" value="${k}" ${state.payment === k ? "checked" : ""}><span class="ico">${ico}</span><span><div class="t">${t}</div><div class="d">${d}</div></span></label>`).join("")}
          <p class="muted" style="margin:10px 0 0">Prototype: no real payment is taken.</p>
        </div>
      </div>
      <div class="stack sticky">
        <div class="panel">
          ${slotSummary()}
          <div style="margin-top:8px">${lines.map(lineItem).join("")}</div>
        </div>
        ${freeDeliveryNudge(b)}
        ${billPanel(b)}
        <button class="btn block split" type="button" id="placeOrder">
          <span class="sm">${rupee(b.total)}<small>TOTAL</small></span><span>Place order ›</span>
        </button>
      </div>
    </div>`;
  }

  function bindCheckout() {
    $$('input[name="pay"]').forEach((el) => el.addEventListener("change", () => { state.payment = el.value; renderRoute(); }));
    const note = $("#orderNote");
    if (note) note.addEventListener("input", () => { state.note = note.value; });
    const btn = $("#placeOrder");
    if (btn) btn.addEventListener("click", placeOrder);
  }

  function placeOrder() {
    if (!state.user) { openLogin(placeOrder); return; }
    const lines = cartLines();
    if (!lines.length) return;
    const btn = $("#placeOrder");
    btn.disabled = true;
    btn.innerHTML = `<span>Placing order…</span>`;
    setTimeout(() => {
      const order = {
        id: "PTC" + Date.now().toString(36).toUpperCase(),
        items: lines.map((l) => ({ id: l.p.id, sku: l.p.sku, name: l.p.name, img: l.p.img, size: l.p.size, price: l.p.price, q: l.q })),
        bill: bill(lines),
        address: currentAddress(),
        slot: currentSlot(),
        payment: state.payment,
        note: state.note.trim(),
        placedAt: Date.now(),
        driver: DRIVERS[Math.floor(Math.random() * DRIVERS.length)]
      };
      state.orders.unshift(order);
      state.cart = {};
      state.note = "";
      state.tip = 0;
      save();
      refreshCartUI();
      location.hash = "#/order/" + encodeURIComponent(order.id);
    }, 1000);
  }

  function lineItem(l) {
    return `<div class="line-item">
      <div class="pic">${l.p.img}</div>
      <div class="info"><div>${esc(l.p.name)}</div><div>${esc(l.p.size)} · ${rupee(l.p.price)} each</div><div><b>${rupee(l.p.price * l.q)}</b></div></div>
      <div data-ctl="${esc(l.p.id)}">${control(l.p)}</div>
    </div>`;
  }

  function orderProgress(o) {
    const secs = (Date.now() - o.placedAt) / 1000;
    let idx = 0;
    STAGES.forEach((s, i) => { if (secs >= s.at) idx = i; });
    return { idx, done: idx === STAGES.length - 1 };
  }
  const payLabel = { upi: "UPI", card: "card", cod: "cash on delivery" };

  function viewOrder(r) {
    const o = state.orders.find((x) => x.id === r.id);
    if (!o) return `<div class="empty"><div class="big">📦</div><h2>Order not found</h2><a class="btn" href="#/orders">My orders</a></div>`;
    return `<div class="checkout">
      <div class="stack">
        <div id="trackTop"></div>
        <div class="panel"><h3>Order status</h3><ol class="steps" id="trackSteps"></ol></div>
      </div>
      <div class="stack sticky">
        <div class="panel"><h3>Order ${esc(o.id)}</h3>
          <div class="muted">Delivering to <b>${esc(o.address.label)}</b>, ${esc(o.address.line)}</div>
          ${o.note ? `<div class="muted" style="margin-top:6px">Note: ${esc(o.note)}</div>` : ""}
          <div style="margin-top:8px">${o.items.map((i) => `<div class="line-item"><div class="pic">${i.img}</div><div class="info"><div>${esc(i.name)}</div><div>${esc(i.size)} × ${i.q}</div></div><b>${rupee(i.price * i.q)}</b></div>`).join("")}</div>
        </div>
        ${billPanel(o.bill)}
        <div class="panel muted">Payment: ${payLabel[o.payment] || esc(o.payment)}</div>
        <button class="btn ghost block" type="button" data-reorder="${esc(o.id)}">Order again</button>
      </div>
    </div>`;
  }

  function startTracking(id) {
    const o = state.orders.find((x) => x.id === id);
    if (!o) return;
    const draw = () => {
      const pr = orderProgress(o);
      const stage = STAGES[pr.idx];
      const truck = pr.idx < 3 ? 12 : pr.done ? 88 : 50;
      $("#trackTop").innerHTML = `
        <div class="track-hero ${pr.done ? "done" : ""}">
          <small>Order ${esc(o.id)}</small>
          <h1>${pr.done ? "Delivered 🎉" : esc(stage.title)}</h1>
          <div class="mins">${pr.done ? "Thank you for ordering from " + esc(company.name) : `Expected ${esc(o.slot.day)}, ${esc(o.slot.time)}`}</div>
        </div>
        <div class="map" aria-hidden="true">
          <div class="route"><i style="width:${((truck - 12) / 76) * 100}%"></i></div>
          <div class="pin" style="left:12%">🏪</div>
          <div class="pin" style="left:88%">🏠</div>
          <div class="rider" style="left:${truck}%">🛵</div>
        </div>
        ${pr.idx === 3 ? `<div class="panel rider-card" style="margin-top:14px"><div class="av">🧑</div><div class="grow"><b>${esc(o.driver)}</b><div class="muted">Your delivery partner</div></div><button class="btn ghost" type="button" data-call style="height:38px">📞 Call</button></div>` : ""}
        <p class="muted" style="margin:10px 2px 0">Prototype: the status moves quickly so you can see each step.</p>`;
      $("#trackSteps").innerHTML = STAGES.map((s, i) => `<li class="${i < pr.idx || pr.done ? "done" : i === pr.idx ? "now" : ""}"><span class="dot">${i < pr.idx || pr.done ? "✓" : i + 1}</span><div><b>${s.title}</b><span>${s.note}</span></div></li>`).join("");
      if (pr.done) clearInterval(ticker);
    };
    draw();
    ticker = setInterval(draw, 1000);
  }

  function viewOrders() {
    if (!state.orders.length) return `<div class="empty"><div class="big">📦</div><h2>No orders yet</h2><p>Your orders will show up here.</p><a class="btn" href="#/">Start shopping</a></div>`;
    return `<div class="cat-title"><h1>My orders</h1></div>
      <div class="stack">${state.orders.map((o) => {
        const pr = orderProgress(o);
        const when = new Date(o.placedAt).toLocaleString("en-IN", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" });
        return `<a class="panel order-row" href="#/order/${encodeURIComponent(o.id)}">
          <div class="pics">${o.items.slice(0, 3).map((i) => i.img).join("")}</div>
          <div class="grow"><div>${rupee(o.bill.total)} · ${o.bill.count} item${o.bill.count > 1 ? "s" : ""}</div><div>Ordered ${when} · ${esc(o.id)}</div></div>
          <span class="status-pill ${pr.done ? "" : "live"}">${pr.done ? "Delivered" : STAGES[pr.idx].title}</span>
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
      <div class="panel"><h3>Cancellation policy</h3><p class="muted" style="margin:0">You can cancel free of charge until the order is packed.</p></div>`;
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
    const p = byId.get(id);
    if (!p) return;
    const d = off(p);
    const similar = products.filter((x) => x.cat === p.cat && x.id !== p.id).slice(0, 6);
    openModal(`
      <div class="pd-pic">${p.img}</div>
      <h2>${esc(p.name)}</h2>
      <div class="pd-meta">${esc(p.size)} · ${esc(p.brand)} · ${esc(catById.get(p.cat).name)}</div>
      <div class="pd-row">
        <div class="pd-price"><b>${rupee(p.price)}</b>${d ? `<s>MRP ${rupee(p.mrp)}</s><em>${d}% OFF</em>` : ""}<div class="muted" style="font-size:12px">Inclusive of all taxes</div></div>
        <div data-ctl="${esc(p.id)}">${control(p)}</div>
      </div>
      ${similar.length ? `<h3 style="margin:18px 0 10px;font-size:15px">More in ${esc(catById.get(p.cat).name)}</h3><div class="rail" style="grid-auto-columns:150px">${similar.map(card).join("")}</div>` : ""}
      <div class="pd-notes">Sold and delivered by ${esc(company.name)}. Next delivery: ${esc(currentSlot().label)}.</div>`);
  }

  function openAddress() {
    const icon = (l) => /work|office|shop|store/i.test(l) ? "🏪" : /home/i.test(l) ? "🏠" : "📍";
    const list = state.addresses.map((a) => `<label class="opt ${a.id === state.addressId ? "on" : ""}"><input type="radio" name="addr" value="${esc(a.id)}" ${a.id === state.addressId ? "checked" : ""}><span class="ico">${icon(a.label)}</span><span><div class="t">${esc(a.label)}</div><div class="d">${esc(a.line)}</div></span></label>`).join("");
    openModal(`<h2>Select delivery address</h2>
      ${list}
      <h3 style="margin:18px 0 10px;font-size:15px">Add a new address</h3>
      <form id="addrForm">
        <div class="field"><label for="aLabel">Save as</label><input id="aLabel" required maxlength="30" placeholder="e.g. Home, Work, Mom's place"></div>
        <div class="field"><label for="aLine">Full address</label><input id="aLine" required maxlength="160" placeholder="Flat / house no., building, area, city, PIN"></div>
        <button class="btn block" type="submit">Save address</button>
      </form>`);
    $$('input[name="addr"]').forEach((el) => el.addEventListener("change", () => {
      state.addressId = el.value; save(); updateHeader(); closeModal(); toast("Delivery address updated");
      if (route().name === "checkout") renderRoute();
    }));
    $("#addrForm").addEventListener("submit", (e) => {
      e.preventDefault();
      const a = { id: "a" + Date.now(), label: $("#aLabel").value.trim(), line: $("#aLine").value.trim() };
      if (!a.label || !a.line) return;
      // replace the "add your address" placeholder the first time a real one is saved
      state.addresses = state.addresses.filter((x) => !(x.id === "home" && x.line === seedAddresses[0].line));
      state.addresses.push(a); state.addressId = a.id; save(); updateHeader(); closeModal(); toast("Address saved");
      if (route().name === "checkout") renderRoute();
    });
  }

  function openLogin(then) {
    openModal(`<h2>Log in or sign up</h2>
      <form id="phoneForm">
        <p class="muted" style="margin-top:0">Enter your mobile number to continue.</p>
        <div class="field"><label for="phone">Mobile number</label><input id="phone" inputmode="numeric" maxlength="10" pattern="[6-9][0-9]{9}" required placeholder="10-digit number"></div>
        <button class="btn block" type="submit">Continue</button>
      </form>`);
    $("#phone").focus();
    $("#phoneForm").addEventListener("submit", (e) => {
      e.preventDefault();
      const phone = $("#phone").value;
      openModal(`<h2>OTP verification</h2>
        <p class="muted" style="margin-top:0">We've sent a 4-digit code to +91 ${esc(phone)}.<br><b>Prototype:</b> enter any 4 digits.</p>
        <form id="otpForm"><div class="otp">${[0, 1, 2, 3].map(() => `<input inputmode="numeric" maxlength="1" aria-label="OTP digit" required>`).join("")}</div>
        <button class="btn block" type="submit">Verify</button></form>`);
      const boxes = $$(".otp input");
      boxes[0].focus();
      boxes.forEach((b, i) => {
        b.addEventListener("input", () => { b.value = b.value.replace(/\D/g, ""); if (b.value && boxes[i + 1]) boxes[i + 1].focus(); if (boxes.every((x) => x.value)) $("#otpForm").requestSubmit(); });
        b.addEventListener("keydown", (ev) => { if (ev.key === "Backspace" && !b.value && boxes[i - 1]) boxes[i - 1].focus(); });
      });
      $("#otpForm").addEventListener("submit", (ev) => {
        ev.preventDefault();
        state.user = { phone }; save(); closeModal(); toast("Logged in");
        if ($("#cartDrawer").classList.contains("open")) renderCart();
        if (then) then();
      });
    });
  }

  function updateHeader() {
    const a = currentAddress();
    $("#addrLabel").textContent = a.label;
    $("#addrLine").textContent = a.line;
    $("#etaTitle").textContent = nextDeliveryText();
  }

  // ---------- events ----------
  document.addEventListener("click", (e) => {
    const t = e.target.closest("[data-add],[data-inc],[data-dec],[data-open],[data-go],[data-slot],[data-tip],[data-checkout],[data-close-cart],[data-close-modal],[data-address],[data-reorder],[data-call],[data-login]");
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
      const go = () => { closeCart(); location.hash = "#/checkout"; };
      if (state.user) go(); else openLogin(go);
    }
    else if ("closeCart" in d) { closeCart(); }
    else if ("closeModal" in d) { closeModal(); }
    else if ("address" in d) { openAddress(); }
    else if (d.reorder) {
      const o = state.orders.find((x) => x.id === d.reorder);
      o.items.forEach((i) => { if (byId.has(String(i.id))) state.cart[i.id] = Math.min(99, (state.cart[i.id] || 0) + i.q); });
      save(); refreshCartUI(); openCart(); toast("Items added to cart");
    }
    else if ("login" in d) { openLogin(() => renderRoute()); }
    else if ("call" in d) { toast("Prototype: calling is not available"); }
  });

  document.addEventListener("change", (e) => {
    if (e.target.id === "sortSel") {
      const r = route();
      const q = new URLSearchParams(r.params);
      if (e.target.value) q.set("sort", e.target.value); else q.delete("sort");
      location.hash = `#/c/${encodeURIComponent(r.id)}${q.toString() ? "?" + q : ""}`;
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

  // rotating search placeholder
  const hints = ["Amul butter", "Parle-G", "Tata tea", "Surf Excel", "Haldiram", "toor dal"];
  let hintI = 0;
  setInterval(() => { hintI = (hintI + 1) % hints.length; searchInput.placeholder = `Search "${hints[hintI]}"`; }, 2500);

  window.addEventListener("hashchange", () => { closeModal(); renderRoute(); window.scrollTo(0, 0); });

  // keep header slot current if the page stays open past a slot's cut-off
  setInterval(updateHeader, 60000);

  document.title = company.name;
  updateHeader();
  renderRoute();
  refreshCartUI();
})();
