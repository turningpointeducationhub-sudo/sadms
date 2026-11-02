/* QuickMart: a clickable quick-commerce prototype. No backend; state lives in localStorage. */
(function () {
  "use strict";

  const { categories, products, addresses: seedAddresses } = window.QM_DATA;
  const byId = new Map(products.map((p) => [p.id, p]));
  const catById = new Map(categories.map((c) => [c.id, c]));

  const FREE_DELIVERY_AT = 199;
  const DELIVERY_FEE = 25;
  const HANDLING_FEE = 4;
  // Tracking runs fast so the demo is watchable: seconds after the order is placed.
  const STAGES = [
    { at: 0, title: "Order placed", note: "We have received your order" },
    { at: 6, title: "Packing your order", note: "Items are being picked at the store" },
    { at: 16, title: "Out for delivery", note: "Your rider has picked up the order" },
    { at: 40, title: "Arriving", note: "Rider is near your location" },
    { at: 50, title: "Delivered", note: "Enjoy your order!" }
  ];
  const RIDERS = ["Ravi K.", "Imran S.", "Deepak M.", "Suresh P.", "Arjun R."];

  // ---------- storage ----------
  const store = {
    get(key, fallback) {
      try {
        const v = localStorage.getItem("qm." + key);
        return v == null ? fallback : JSON.parse(v);
      } catch (e) { return fallback; }
    },
    set(key, value) {
      try { localStorage.setItem("qm." + key, JSON.stringify(value)); } catch (e) { /* storage unavailable */ }
    }
  };

  const state = {
    cart: store.get("cart", {}),             // { productId: qty }
    addresses: store.get("addresses", seedAddresses),
    addressId: store.get("addressId", "home"),
    user: store.get("user", null),           // { phone }
    orders: store.get("orders", []),
    tip: 0,
    payment: "upi",
    instructions: [],
    etaMins: 8 + Math.floor(Math.random() * 7)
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
  const rupee = (n) => "₹" + Math.round(n).toLocaleString("en-IN");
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

  // ---------- cart ----------
  function qty(id) { return state.cart[id] || 0; }
  function setQty(id, n) {
    if (n <= 0) delete state.cart[id];
    else state.cart[id] = Math.min(n, 10);
    if (n > 10) toast("You can add up to 10 of an item");
    save();
    refreshCartUI();
  }
  function cartLines() {
    return Object.entries(state.cart)
      .map(([id, q]) => ({ p: byId.get(Number(id)), q }))
      .filter((l) => l.p);
  }
  function bill(lines = cartLines(), tip = state.tip) {
    const items = lines.reduce((s, l) => s + l.p.price * l.q, 0);
    const mrp = lines.reduce((s, l) => s + l.p.mrp * l.q, 0);
    const count = lines.reduce((s, l) => s + l.q, 0);
    const delivery = items === 0 || items >= FREE_DELIVERY_AT ? 0 : DELIVERY_FEE;
    const handling = items === 0 ? 0 : HANDLING_FEE;
    return { items, mrp, count, delivery, handling, tip, total: items + delivery + handling + tip, saved: mrp - items };
  }

  function control(p) {
    const q = qty(p.id);
    if (!q) return `<button class="add-btn" type="button" data-add="${p.id}">ADD</button>`;
    return `<div class="stepper"><button type="button" data-dec="${p.id}" aria-label="Remove one">−</button><span>${q}</span><button type="button" data-inc="${p.id}" aria-label="Add one">+</button></div>`;
  }

  function refreshCartUI() {
    $$("[data-ctl]").forEach((el) => { el.innerHTML = control(byId.get(Number(el.dataset.ctl))); });
    const b = bill();
    $("#cartBtnText").innerHTML = b.count
      ? `<span class="two-line"><span>${b.count} item${b.count > 1 ? "s" : ""}</span><span>${rupee(b.items)}</span></span>`
      : "My Cart";
    const bar = $("#cartBar");
    bar.hidden = b.count === 0 || route().name === "checkout";
    $("#cartBarItems").textContent = `${b.count} item${b.count > 1 ? "s" : ""} · ${rupee(b.items)}`;
    if ($("#cartDrawer").classList.contains("open")) renderCart();
    if (route().name === "checkout") renderRoute();
  }

  // ---------- product card ----------
  function card(p) {
    const d = off(p);
    return `<article class="card">
      ${d ? `<span class="badge">${d}% OFF</span>` : ""}
      <button class="thumb" type="button" data-open="${p.id}" aria-label="View ${esc(p.name)}">${p.img}</button>
      <span class="eta-chip">⏱ ${state.etaMins} MINS</span>
      <button class="name" type="button" data-open="${p.id}">${esc(p.name)}</button>
      <div class="size">${esc(p.size)}</div>
      <div class="row">
        <div class="price"><b>${rupee(p.price)}</b>${d ? `<s>${rupee(p.mrp)}</s>` : ""}</div>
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
    if (parts[0] === "c" && parts[1]) return { name: "category", id: parts[1], params };
    if (parts[0] === "search") return { name: "search", params };
    if (parts[0] === "checkout") return { name: "checkout", params };
    if (parts[0] === "order" && parts[1]) return { name: "order", id: parts[1], params };
    if (parts[0] === "orders") return { name: "orders", params };
    return { name: "home", params };
  }

  let ticker = null;
  function renderRoute() {
    clearInterval(ticker);
    const r = route();
    const app = $("#app");
    const views = { home: viewHome, category: viewCategory, search: viewSearch, checkout: viewCheckout, order: viewOrder, orders: viewOrders };
    app.innerHTML = views[r.name](r);
    if (r.name !== "search") $("#searchInput").value = "";
    if (r.name === "order") startTracking(r.id);
    if (r.name === "checkout") bindCheckout();
    $("#cartBar").hidden = bill().count === 0 || r.name === "checkout";
  }

  // ---------- views ----------
  function viewHome() {
    const rails = ["fruits-veg", "dairy", "snacks", "drinks", "breakfast", "sweets"].map((cid) => {
      const c = catById.get(cid);
      const list = products.filter((p) => p.cat === cid).slice(0, 10);
      return `<section class="section">
        <div class="section-head"><h2>${esc(c.name)}</h2><a href="#/c/${cid}">see all</a></div>
        <div class="rail">${list.map(card).join("")}</div>
      </section>`;
    }).join("");
    return `
      <section class="hero">
        <div>
          <h1>Groceries at your door<br>in ${state.etaMins} minutes</h1>
          <p>Fresh fruits, daily essentials and snacks. Free delivery on orders above ${rupee(FREE_DELIVERY_AT)}.</p>
          <a class="btn" href="#/c/fruits-veg">Shop now</a>
        </div>
        <div class="hero-art" aria-hidden="true">🥑🥛🍞</div>
      </section>
      <div class="promo-row">
        <a class="promo" href="#/c/dairy" style="background:var(--card)"><span class="big">🥚</span><div><b>Morning essentials</b><br><span>Milk, bread and eggs, delivered before your chai</span></div></a>
        <a class="promo" href="#/c/cleaning"><span class="big">🧽</span><div><b>Home cleaning</b><br><span>Up to 25% off detergents and cleaners</span></div></a>
        <a class="promo" href="#/c/baby"><span class="big">🍼</span><div><b>Baby care</b><br><span>Diapers, wipes and more, any time of day</span></div></a>
      </div>
      <section class="section">
        <div class="section-head"><h2>Shop by category</h2></div>
        <div class="cat-grid">
          ${categories.map((c) => `<a class="cat-tile" href="#/c/${c.id}"><div class="pic" style="background:${c.tint}">${c.img}</div><span>${esc(c.name)}</span></a>`).join("")}
        </div>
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
    const subs = [...new Set(inCat.map((p) => p.sub))];
    const sub = r.params.get("sub") || "";
    const sort = r.params.get("sort") || "";
    const list = sortList(sub ? inCat.filter((p) => p.sub === sub) : inCat, sort);
    const subBtn = (value, label, icon) => {
      const q = new URLSearchParams(); if (value) q.set("sub", value); if (sort) q.set("sort", sort);
      return `<button type="button" class="${value === sub ? "on" : ""}" data-go="#/c/${c.id}${q.toString() ? "?" + q : ""}"><span class="mini">${icon}</span>${esc(label)}</button>`;
    };
    return `<div class="cat-layout">
      <nav class="subnav" aria-label="Sub-categories">
        ${subBtn("", "All", c.img)}
        ${subs.map((s) => subBtn(s, s, inCat.find((p) => p.sub === s).img)).join("")}
      </nav>
      <div>
        <div class="cat-title"><h1>${esc(sub || c.name)} <span class="muted">(${list.length})</span></h1>${sortSelect(sort)}</div>
        <div class="grid">${list.map(card).join("")}</div>
      </div>
    </div>`;
  }

  function viewSearch(r) {
    const q = (r.params.get("q") || "").trim();
    const input = $("#searchInput");
    if (document.activeElement !== input) input.value = q;
    if (!q) {
      const trending = ["milk", "bread", "eggs", "chips", "banana", "paneer", "ice cream", "atta"];
      return `<section><div class="section-head"><h2>Trending searches</h2></div>
        <div class="tips">${trending.map((t) => `<button class="chip" type="button" data-go="#/search?q=${encodeURIComponent(t)}">🔍 ${t}</button>`).join("")}</div></section>`;
    }
    const terms = q.toLowerCase().split(/\s+/);
    const hits = products.filter((p) => {
      const hay = (p.name + " " + p.sub + " " + catById.get(p.cat).name).toLowerCase();
      return terms.every((t) => hay.includes(t));
    });
    if (!hits.length) return `<div class="empty"><div class="big">🔍</div><h2>No results for "${esc(q)}"</h2><p>Try searching for milk, chips or atta.</p></div>`;
    return `<div class="cat-title"><h1>Results for "${esc(q)}" <span class="muted">(${hits.length})</span></h1></div>
      <div class="grid">${hits.map(card).join("")}</div>`;
  }

  function billPanel(b) {
    return `<div class="panel">
      <h3>Bill details</h3>
      <div class="bill-row"><span>Items total ${b.saved > 0 ? `<s class="muted">${rupee(b.mrp)}</s>` : ""}</span><span>${rupee(b.items)}</span></div>
      <div class="bill-row"><span>Delivery charge</span><span>${b.delivery ? rupee(b.delivery) : `<span class="free">FREE</span>`}</span></div>
      <div class="bill-row"><span>Handling charge</span><span>${rupee(b.handling)}</span></div>
      ${b.tip ? `<div class="bill-row"><span>Tip for rider</span><span>${rupee(b.tip)}</span></div>` : ""}
      <div class="bill-row total"><span>Grand total</span><span>${rupee(b.total)}</span></div>
    </div>`;
  }
  function freeDeliveryNudge(b) {
    if (b.items >= FREE_DELIVERY_AT) return `<div class="saving">🎉 You get FREE delivery${b.saved > 0 ? ` and save ${rupee(b.saved)} on this order` : ""}</div>`;
    const pct = Math.round((b.items / FREE_DELIVERY_AT) * 100);
    return `<div class="panel"><div class="muted">Add items worth <b>${rupee(FREE_DELIVERY_AT - b.items)}</b> more for FREE delivery</div><div class="progress"><i style="width:${pct}%"></i></div></div>`;
  }
  function tipPanel() {
    return `<div class="panel"><h3>Tip your delivery partner</h3>
      <p class="muted" style="margin:0 0 10px">The whole tip goes to your rider.</p>
      <div class="tips">${[0, 20, 30, 50].map((t) => `<button class="chip ${state.tip === t ? "on" : ""}" type="button" data-tip="${t}">${t ? "₹" + t : "No tip"}</button>`).join("")}</div>
    </div>`;
  }

  function viewCheckout() {
    const lines = cartLines();
    if (!lines.length) return `<div class="empty"><div class="big">🛒</div><h2>Your cart is empty</h2><p>Add something to check out.</p><a class="btn" href="#/">Start shopping</a></div>`;
    if (!state.user) return `<div class="empty"><div class="big">🔐</div><h2>Log in to check out</h2><p>We need your mobile number to deliver your order.</p><button class="btn" type="button" data-login>Log in</button></div>`;
    const b = bill(lines);
    const a = currentAddress();
    const pays = [
      ["upi", "📱", "UPI", "Pay with any UPI app"],
      ["card", "💳", "Credit / Debit card", "Visa, Mastercard, RuPay"],
      ["cod", "💵", "Cash on delivery", "Pay when your order arrives"]
    ];
    const instr = [["door", "🚪 Leave at the door"], ["bell", "🔕 Avoid ringing the bell"], ["guard", "💂 Leave with the guard"], ["call", "📵 Don't call"]];
    return `<div class="checkout">
      <div class="stack">
        <h1>Checkout</h1>
        <div class="panel">
          <h3>Delivering to</h3>
          <div class="eta-panel"><div class="clock">📍</div><div style="flex:1;min-width:0"><b>${esc(a.label)}</b><span>${esc(a.line)}</span></div>
          <button class="btn ghost" type="button" data-address style="height:38px">Change</button></div>
        </div>
        <div class="panel">
          <h3>Delivery instructions</h3>
          <div class="tips">${instr.map(([k, t]) => `<button class="chip ${state.instructions.includes(k) ? "on" : ""}" type="button" data-instr="${k}">${t}</button>`).join("")}</div>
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
          <div class="eta-panel"><div class="clock">⏱</div><div><b>Delivery in ${state.etaMins} minutes</b><span>Shipment of ${b.count} item${b.count > 1 ? "s" : ""}</span></div></div>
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
    const btn = $("#placeOrder");
    if (btn) btn.addEventListener("click", placeOrder);
  }

  function placeOrder() {
    if (!state.user) { openLogin(placeOrder); return; }
    const lines = cartLines();
    if (!lines.length) return;
    const btn = $("#placeOrder");
    btn.disabled = true;
    btn.innerHTML = `<span>${state.payment === "cod" ? "Placing order…" : "Processing payment…"}</span>`;
    setTimeout(() => {
      const b = bill(lines);
      const order = {
        id: "QM" + Date.now().toString(36).toUpperCase(),
        items: lines.map((l) => ({ id: l.p.id, name: l.p.name, img: l.p.img, size: l.p.size, price: l.p.price, q: l.q })),
        bill: b,
        address: currentAddress(),
        payment: state.payment,
        instructions: state.instructions.slice(),
        placedAt: Date.now(),
        etaMins: state.etaMins,
        rider: RIDERS[Math.floor(Math.random() * RIDERS.length)]
      };
      state.orders.unshift(order);
      state.cart = {};
      state.tip = 0;
      state.instructions = [];
      save();
      refreshCartUI();
      location.hash = "#/order/" + order.id;
    }, 1200);
  }

  function lineItem(l) {
    return `<div class="line-item">
      <div class="pic">${l.p.img}</div>
      <div class="info"><div>${esc(l.p.name)}</div><div>${esc(l.p.size)}</div><div><b>${rupee(l.p.price * l.q)}</b></div></div>
      <div data-ctl="${l.p.id}">${control(l.p)}</div>
    </div>`;
  }

  function orderProgress(o) {
    const secs = (Date.now() - o.placedAt) / 1000;
    let idx = 0;
    STAGES.forEach((s, i) => { if (secs >= s.at) idx = i; });
    const total = STAGES[STAGES.length - 1].at;
    const frac = Math.min(1, secs / total);
    return { idx, frac, done: idx === STAGES.length - 1, minsLeft: Math.max(1, Math.ceil(o.etaMins * (1 - frac))) };
  }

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
          <div style="margin-top:8px">${o.items.map((i) => `<div class="line-item"><div class="pic">${i.img}</div><div class="info"><div>${esc(i.name)}</div><div>${esc(i.size)} × ${i.q}</div></div><b>${rupee(i.price * i.q)}</b></div>`).join("")}</div>
        </div>
        ${billPanel(o.bill)}
        <div class="panel muted">Paid via ${{ upi: "UPI", card: "card", cod: "cash on delivery" }[o.payment]}${o.instructions.length ? " · instructions noted" : ""}</div>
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
      const riderLeft = 12 + 76 * Math.max(0, Math.min(1, (pr.frac * STAGES[4].at - STAGES[2].at) / (STAGES[4].at - STAGES[2].at)));
      $("#trackTop").innerHTML = `
        <div class="track-hero ${pr.done ? "done" : ""}">
          <small>${pr.done ? "Order delivered" : "Order " + esc(o.id)}</small>
          <h1>${pr.done ? "Delivered! Enjoy 🎉" : stage.title}</h1>
          <div class="mins">${pr.done ? "Thanks for shopping with QuickMart" : `Arriving in about ${pr.minsLeft} minute${pr.minsLeft > 1 ? "s" : ""}`}</div>
        </div>
        <div class="map" aria-hidden="true">
          <div class="route"><i style="width:${riderLeft - 12 <= 0 ? 0 : ((riderLeft - 12) / 76) * 100}%"></i></div>
          <div class="pin" style="left:12%">🏪</div>
          <div class="pin" style="left:88%">🏠</div>
          ${pr.idx >= 2 ? `<div class="rider" style="left:${riderLeft}%">🛵</div>` : ""}
        </div>
        ${pr.idx >= 2 && !pr.done ? `<div class="panel rider-card" style="margin-top:14px"><div class="av">🧑</div><div class="grow"><b>${esc(o.rider)}</b><div class="muted">Your delivery partner</div></div><button class="btn ghost" type="button" data-call style="height:38px">📞 Call</button></div>` : ""}
        <p class="muted" style="margin:10px 2px 0">Prototype: tracking runs fast (about a minute end to end).</p>`;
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
        return `<a class="panel order-row" href="#/order/${esc(o.id)}">
          <div class="pics">${o.items.slice(0, 3).map((i) => i.img).join("")}</div>
          <div class="grow"><div>${rupee(o.bill.total)} · ${o.bill.count} item${o.bill.count > 1 ? "s" : ""}</div><div>${when} · ${esc(o.id)}</div></div>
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
        <div class="eta-panel"><div class="clock">⏱</div><div><b>Delivery in ${state.etaMins} minutes</b><span>Shipment of ${b.count} item${b.count > 1 ? "s" : ""}</span></div></div>
        <div style="margin-top:8px">${lines.map(lineItem).join("")}</div>
      </div>
      ${freeDeliveryNudge(b)}
      ${billPanel(b)}
      ${tipPanel()}
      <div class="panel"><h3>Cancellation policy</h3><p class="muted" style="margin:0">Orders cannot be cancelled once packed. A refund is given if delivery is delayed.</p></div>`;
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
    const d = off(p);
    const similar = products.filter((x) => x.sub === p.sub && x.id !== p.id).slice(0, 6);
    openModal(`
      <div class="pd-pic">${p.img}</div>
      <h2>${esc(p.name)}</h2>
      <div class="pd-meta">${esc(p.size)} · ${esc(catById.get(p.cat).name)} › ${esc(p.sub)}</div>
      <div class="pd-row">
        <div class="pd-price"><b>${rupee(p.price)}</b>${d ? `<s>${rupee(p.mrp)}</s><em>${d}% OFF</em>` : ""}<div class="muted" style="font-size:12px">Inclusive of all taxes</div></div>
        <div data-ctl="${p.id}">${control(p)}</div>
      </div>
      ${similar.length ? `<h3 style="margin:18px 0 10px;font-size:15px">Similar products</h3><div class="rail" style="grid-auto-columns:150px">${similar.map(card).join("")}</div>` : ""}
      <div class="pd-notes">Sample product for the QuickMart prototype. Images are illustrations. Delivered from the nearest store in about ${state.etaMins} minutes.</div>`);
  }

  function openAddress() {
    const list = state.addresses.map((a) => `<label class="opt ${a.id === state.addressId ? "on" : ""}"><input type="radio" name="addr" value="${esc(a.id)}" ${a.id === state.addressId ? "checked" : ""}><span class="ico">${a.label === "Work" ? "🏢" : a.label === "Home" ? "🏠" : "📍"}</span><span><div class="t">${esc(a.label)}</div><div class="d">${esc(a.line)}</div></span></label>`).join("");
    openModal(`<h2>Select delivery address</h2>
      ${list}
      <h3 style="margin:18px 0 10px;font-size:15px">Add a new address</h3>
      <form id="addrForm">
        <div class="field"><label for="aLabel">Save as</label><input id="aLabel" required maxlength="20" placeholder="e.g. Home, Office, Mom's place"></div>
        <div class="field"><label for="aLine">Full address</label><input id="aLine" required maxlength="120" placeholder="Flat, building, area"></div>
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
    $("#etaMins").textContent = state.etaMins;
  }

  // ---------- events ----------
  document.addEventListener("click", (e) => {
    const t = e.target.closest("[data-add],[data-inc],[data-dec],[data-open],[data-go],[data-tip],[data-instr],[data-checkout],[data-close-cart],[data-close-modal],[data-address],[data-reorder],[data-call],[data-login]");
    if (!t) return;
    const d = t.dataset;
    if (d.add) { setQty(Number(d.add), 1); }
    else if (d.inc) { setQty(Number(d.inc), qty(Number(d.inc)) + 1); }
    else if (d.dec) { setQty(Number(d.dec), qty(Number(d.dec)) - 1); }
    else if (d.open) { openProduct(Number(d.open)); }
    else if (d.go) { closeModal(); location.hash = d.go; }
    else if (d.tip != null) { state.tip = Number(d.tip); if ($("#cartDrawer").classList.contains("open")) renderCart(); if (route().name === "checkout") renderRoute(); }
    else if (d.instr) { const i = state.instructions.indexOf(d.instr); if (i >= 0) state.instructions.splice(i, 1); else state.instructions.push(d.instr); renderRoute(); }
    else if ("checkout" in d) {
      const go = () => { closeCart(); location.hash = "#/checkout"; };
      if (state.user) go(); else openLogin(go);
    }
    else if ("closeCart" in d) { closeCart(); }
    else if ("closeModal" in d) { closeModal(); }
    else if ("address" in d) { openAddress(); }
    else if (d.reorder) {
      const o = state.orders.find((x) => x.id === d.reorder);
      o.items.forEach((i) => { if (byId.has(i.id)) state.cart[i.id] = Math.min(10, (state.cart[i.id] || 0) + i.q); });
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

  // rotating search placeholder
  const hints = ["milk", "bread", "chips", "curd", "eggs", "atta", "chocolate", "paneer"];
  let hintI = 0;
  setInterval(() => { hintI = (hintI + 1) % hints.length; searchInput.placeholder = `Search "${hints[hintI]}"`; }, 2500);

  window.addEventListener("hashchange", () => { closeModal(); renderRoute(); window.scrollTo(0, 0); });

  updateHeader();
  renderRoute();
  refreshCartUI();
})();
