/* Parshwa Trading Company: admin panel. Talks to ../api/admin/*. */
(function () {
  "use strict";

  const API = "../api";
  const state = {
    token: null,
    admin: null,
    lastOrderId: null,
    products: null,
    categories: null,
    settings: null
  };
  try { state.token = localStorage.getItem("ptc.adminToken"); } catch (e) { /* storage unavailable */ }

  // ---------- helpers ----------
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const esc = (s) => String(s == null ? "" : s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const rupee = (n) => "₹" + (Math.round(n * 100) / 100).toLocaleString("en-IN", { maximumFractionDigits: 2 });
  const when = (s) => s ? new Date(s.replace(" ", "T")).toLocaleString("en-IN", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" }) : "—";
  const today = () => { const d = new Date(); return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0"); };
  const STATUS = { placed: "New", confirmed: "Confirmed", packed: "Packed", out_for_delivery: "Out for delivery", delivered: "Delivered", cancelled: "Cancelled" };
  const ACTION = { confirmed: "Accept order", packed: "Mark packed", out_for_delivery: "Send out for delivery", delivered: "Mark delivered", cancelled: "Cancel order" };
  const pill = (st, label) => `<span class="pill ${esc(st)}">${esc(label || STATUS[st] || st)}</span>`;
  // No photo yet: show the item's initials on a soft tile (no icons).
  const initials = (name) => String(name || "?").replace(/[^\p{L}\p{N}\s]/gu, " ").trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join("").toUpperCase() || "?";
  const pic = (p) => p.image_url ? `<img src="${esc(p.image_url)}" alt="">` : `<span class="ini">${esc(initials(p.name))}</span>`;
  const thumb = (p) => `<div class="thumbcell">${pic(p)}</div>`;

  function toast(msg) {
    const t = $("#toast");
    t.textContent = msg;
    t.classList.add("show");
    clearTimeout(toast._t);
    toast._t = setTimeout(() => t.classList.remove("show"), 2800);
  }

  async function api(method, path, body, isForm) {
    const headers = {};
    if (!isForm) headers["Content-Type"] = "application/json";
    if (state.token) { headers.Authorization = "Bearer " + state.token; headers["X-Auth-Token"] = state.token; }
    let res;
    try {
      res = await fetch(`${API}/${path}`, { method, headers, body: isForm ? body : body ? JSON.stringify(body) : undefined });
    } catch (e) { throw new Error("No internet connection. Please try again."); }
    let json = null;
    try { json = await res.json(); } catch (e) { /* not JSON */ }
    if (res.status === 401 && path !== "admin/login") { setToken(null); showLogin(); throw new Error("Please log in again."); }
    if (!res.ok || !json || json.error) {
      const err = new Error((json && json.error && json.error.message) || "Something went wrong (" + res.status + ").");
      err.details = json && json.error ? json.error.details : null;
      throw err;
    }
    return json.data;
  }
  function setToken(t) {
    state.token = t;
    try { if (t) localStorage.setItem("ptc.adminToken", t); else localStorage.removeItem("ptc.adminToken"); } catch (e) { /* ignore */ }
  }

  // ---------- modal / drawer ----------
  function openModal(html) {
    $("#modalCard").innerHTML = `<button class="icon-btn" type="button" data-close-modal aria-label="Close">✕</button>` + html;
    $("#modal").hidden = false;
    const first = $("#modalCard input, #modalCard select, #modalCard textarea");
    if (first) first.focus();
  }
  function closeModal() { $("#modal").hidden = true; $("#modalCard").innerHTML = ""; }
  function openDrawer(html) {
    $("#drawerInner").innerHTML = html;
    $("#scrim").hidden = false;
    $("#drawer").classList.add("open");
    $("#drawer").setAttribute("aria-hidden", "false");
  }
  function closeDrawer() {
    $("#scrim").hidden = true;
    $("#drawer").classList.remove("open");
    $("#drawer").setAttribute("aria-hidden", "true");
    if (/^#\/orders\/\d+/.test(location.hash)) history.replaceState(null, "", "#/orders" + (closeDrawer.back || ""));
  }
  function formError(el, msg) { el.innerHTML = msg ? `<div class="notice warn">${esc(msg)}</div>` : ""; }

  // ---------- login ----------
  function showLogin() {
    $("#shell").hidden = true;
    $("#login").hidden = false;
    closeDrawer(); closeModal();
    $("#lUser").focus();
  }
  $("#loginForm").addEventListener("submit", async (e) => {
    e.preventDefault();
    const btn = e.target.querySelector("button");
    btn.disabled = true;
    try {
      const r = await api("POST", "admin/login", { username: $("#lUser").value.trim(), password: $("#lPass").value });
      setToken(r.token);
      state.admin = r.admin;
      $("#lPass").value = "";
      formError($("#loginErr"), "");
      boot();
    } catch (err) {
      formError($("#loginErr"), err.message);
    } finally { btn.disabled = false; }
  });
  $("#logoutBtn").addEventListener("click", async () => {
    try { await api("POST", "admin/logout"); } catch (e) { /* already out */ }
    setToken(null); showLogin();
  });

  // ---------- routing ----------
  function route() {
    const raw = location.hash.replace(/^#\/?/, "") || "dashboard";
    const [path, qs] = raw.split("?");
    const parts = path.split("/");
    return { page: parts[0] || "dashboard", id: parts[1] ? Number(parts[1]) : null, params: new URLSearchParams(qs || "") };
  }
  let pageSeq = 0;
  async function render() {
    if (!state.token) return showLogin();
    const r = route();
    $$("[data-nav]").forEach((a) => a.classList.toggle("on", a.dataset.nav === r.page));
    const pages = { dashboard: pageDashboard, orders: pageOrders, products: pageProducts, categories: pageCategories, customers: pageCustomers, settings: pageSettings };
    const fn = pages[r.page] || pageDashboard;
    const seq = ++pageSeq;
    const el = $("#page");
    if (!el.dataset.page || el.dataset.page !== r.page) el.innerHTML = `<div class="empty"><div class="spinner"></div></div>`;
    el.dataset.page = r.page;
    try {
      const html = await fn(r);
      if (seq !== pageSeq) return;
      if (html != null) el.innerHTML = html;
      if (fn.after) fn.after(r);
    } catch (err) {
      if (seq === pageSeq && state.token) el.innerHTML = `<div class="empty"><div class="big">⚠️</div><h2>${esc(err.message)}</h2><button class="btn" type="button" onclick="location.reload()">Reload</button></div>`;
    }
  }
  window.addEventListener("hashchange", render);

  // ---------- dashboard ----------
  async function pageDashboard() {
    const d = await api("GET", "admin/dashboard");
    updateBadge(d.open_total);
    const order = ["placed", "confirmed", "packed", "out_for_delivery"];
    return `
      <div class="page-head"><h1>Good ${new Date().getHours() < 12 ? "morning" : new Date().getHours() < 17 ? "afternoon" : "evening"}, ${esc(d.admin)}</h1>
        <label class="switch"><input type="checkbox" id="storeOpen" ${d.accepting_orders ? "checked" : ""}><i></i><span>${d.accepting_orders ? "Shop is open for orders" : "Shop is closed for orders"}</span></label>
      </div>
      <div class="stats">
        <div class="stat"><div class="k">Orders today</div><div class="v">${d.orders_today}</div></div>
        <div class="stat"><div class="k">Sales today</div><div class="v">${rupee(d.sales_today)}</div></div>
        <div class="stat"><div class="k">Orders to handle</div><div class="v">${d.open_total}</div></div>
        <div class="stat"><div class="k">Customers</div><div class="v">${d.customers_total}</div></div>
      </div>
      <div class="two-col">
        <div class="panel"><h3>Orders to handle</h3>
          ${order.map((s) => `<a class="kv" href="#/orders?status=${s}"><span>${pill(s)}</span><b>${d.open_by_status[s] || 0}</b></a>`).join("")}
          <a class="btn sm ghost block" href="#/orders?status=open" style="margin-top:10px">See all open orders</a>
        </div>
        <div class="panel"><h3>Deliveries today</h3>
          ${d.deliveries_today.length ? d.deliveries_today.map((s) => `<div class="kv"><span>${esc(s.time)}</span><b>${s.orders} order${s.orders > 1 ? "s" : ""}</b></div>`).join("") : `<p class="muted">No deliveries booked for today.</p>`}
          <div class="kv"><span>Delivered today</span><b>${d.delivered_today}</b></div>
        </div>
        <div class="panel"><h3>Low stock (5 or fewer)</h3>
          ${d.low_stock.length ? d.low_stock.map((p) => `<a class="kv" href="#/products?edit=${p.id}"><span>${esc(p.name)} <span class="muted">${esc(p.size)}</span></span><b style="color:${p.stock ? "var(--accent)" : "var(--ink-3)"}">${p.stock ? p.stock + " left" : "Out of stock"}</b></a>`).join("") : `<p class="muted">All products have enough stock.</p>`}
        </div>
      </div>`;
  }
  pageDashboard.after = () => {
    const sw = $("#storeOpen");
    if (sw) sw.addEventListener("change", async () => {
      try {
        await api("PUT", "admin/settings", { accepting_orders: sw.checked });
        toast(sw.checked ? "Shop is open for orders" : "Shop is closed. Customers can't place orders.");
        render();
      } catch (e) { sw.checked = !sw.checked; toast(e.message); }
    });
  };

  // ---------- orders ----------
  async function pageOrders(r) {
    const status = r.params.has("status") ? r.params.get("status") : "open";
    const date = r.params.get("date") || "";
    const q = r.params.get("q") || "";
    const qs = new URLSearchParams();
    if (status) qs.set("status", status);
    if (date) qs.set("date", date);
    if (q) qs.set("q", q);
    const data = await api("GET", "admin/orders?" + qs);
    const tabs = [["open", "To handle"], ["placed", "New"], ["confirmed", "Confirmed"], ["packed", "Packed"], ["out_for_delivery", "Out for delivery"], ["delivered", "Delivered"], ["cancelled", "Cancelled"], ["", "All"]];
    const link = (s) => { const p = new URLSearchParams(); p.set("status", s); if (date) p.set("date", date); if (q) p.set("q", q); return "#/orders?" + p; };
    if (r.id && !$("#drawer").classList.contains("open")) setTimeout(() => openOrder(r.id), 0);
    return `
      <div class="page-head"><h1>Orders</h1><div class="actions"><button class="btn sm ghost" type="button" id="refreshOrders">↻ Refresh</button></div></div>
      <div class="tabs">${tabs.map(([s, t]) => `<a class="chip ${s === status ? "on" : ""}" href="${link(s)}">${t}</a>`).join("")}</div>
      <form class="filters" id="orderFilters">
        <input class="search-box" name="q" value="${esc(q)}" placeholder="Search order no., phone or name">
        <input type="date" name="date" value="${esc(date)}" aria-label="Delivery date">
        <button class="btn sm" type="submit">Search</button>
        ${date || q ? `<a class="btn sm ghost" href="${"#/orders?status=" + encodeURIComponent(status)}">Clear</a>` : `<button class="btn sm ghost" type="button" data-today>Today's deliveries</button>`}
      </form>
      <div class="table-wrap"><table class="t">
        <thead><tr><th>Order</th><th>Customer</th><th class="hide-sm">Delivery time</th><th class="num">Total</th><th class="hide-sm">Payment</th><th>Status</th></tr></thead>
        <tbody>${data.orders.length ? data.orders.map((o) => `
          <tr class="click" data-order="${o.id}">
            <td><b>${esc(o.number)}</b><div class="sub">${when(o.created_at)}</div></td>
            <td>${esc(o.customer.name || "—")}<div class="sub">${esc(o.customer.phone)}</div></td>
            <td class="hide-sm">${esc(o.slot)}</td>
            <td class="num">${rupee(o.total)}</td>
            <td class="hide-sm">${esc(o.payment_label)}<div>${o.payment_status === "paid" ? pill("paid", "Paid") : o.payment_ref ? pill("pending", "To verify") : pill("pending", o.payment_label.startsWith("UPI (paid") ? "Awaiting payment" : "To collect")}</div></td>
            <td>${pill(o.status)}</td>
          </tr>`).join("") : `<tr><td colspan="6" class="empty-row">No orders here.</td></tr>`}</tbody>
      </table></div>`;
  }
  pageOrders.after = (r) => {
    $("#orderFilters").addEventListener("submit", (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      const p = new URLSearchParams();
      p.set("status", r.params.has("status") ? r.params.get("status") : "open");
      if (f.get("q")) p.set("q", f.get("q").trim());
      if (f.get("date")) p.set("date", f.get("date"));
      location.hash = "#/orders?" + p;
    });
    const t = $("[data-today]");
    if (t) t.addEventListener("click", () => { location.hash = "#/orders?status=open&date=" + today(); });
    $("#refreshOrders").addEventListener("click", render);
  };

  async function openOrder(id) {
    const qs = location.hash.includes("?") ? "?" + location.hash.split("?")[1] : "";
    closeDrawer.back = qs;
    history.replaceState(null, "", "#/orders/" + id + qs);
    openDrawer(`<div class="drawer-head"><h2>Order</h2><button class="icon-btn" type="button" data-close-drawer aria-label="Close">✕</button></div><div class="drawer-body"><div class="empty"><div class="spinner"></div></div></div>`);
    try { renderOrder(await api("GET", "admin/orders/" + id)); }
    catch (e) { $("#drawerInner .drawer-body").innerHTML = `<div class="notice warn">${esc(e.message)}</div>`; }
  }
  function renderOrder(o) {
    const next = o.next_statuses.filter((s) => s !== "cancelled");
    const canCancel = o.next_statuses.includes("cancelled");
    const map = "https://www.google.com/maps/search/?api=1&query=" + (o.address.lat != null ? `${o.address.lat},${o.address.lng}` : encodeURIComponent(o.address.line));
    $("#drawerInner").innerHTML = `
      <div class="drawer-head"><h2>${esc(o.number)} ${pill(o.status)}</h2><button class="icon-btn" type="button" data-close-drawer aria-label="Close">✕</button></div>
      <div class="drawer-body">
        ${next.length || canCancel ? `<div class="od-actions no-print">
          ${next.map((s) => `<button class="btn ${s === "delivered" ? "ok" : ""}" type="button" data-status="${s}" data-id="${o.id}">${ACTION[s]}</button>`).join("")}
          ${canCancel ? `<button class="btn ghost" type="button" data-status="cancelled" data-id="${o.id}">Cancel order</button>` : ""}
        </div>` : ""}
        ${o.status === "cancelled" && o.cancel_reason ? `<div class="notice warn">Cancelled: ${esc(o.cancel_reason)}</div>` : ""}
        ${o.status === "cancelled" && o.payment_status === "paid" ? `<div class="notice warn">💸 This order was paid (${rupee(o.bill.total)}) and then cancelled. Refund the customer${o.payment_ref ? ` (UPI ref ${esc(o.payment_ref)})` : ""}.</div>` : ""}
        ${o.payment_method === "upi_online" && o.payment_status !== "paid" && o.status !== "cancelled" ? (o.payment_ref
          ? `<div class="notice">💳 Customer says they paid ${rupee(o.bill.total)} by UPI. Reference (UTR): <b>${esc(o.payment_ref)}</b>. Find it in your bank app, then tick <b>Payment received</b> below.</div>`
          : `<div class="notice">⏳ Waiting for the customer to pay ${rupee(o.bill.total)} by UPI.</div>`) : ""}
        <div class="panel">
          <h3>Delivery</h3>
          <div class="kv"><span>Customer</span><span><b>${esc(o.customer.name || "—")}</b> · <a href="tel:+91${esc(o.customer.phone)}">${esc(o.customer.phone)}</a></span></div>
          <div class="kv"><span>Address</span><span style="text-align:right"><b>${esc(o.address.label)}</b>, ${esc(o.address.line)}<br><a class="no-print" href="${map}" target="_blank" rel="noopener">${o.address.lat != null ? "📍 Open exact location in Maps ↗" : "Open in Maps ↗"}</a></span></div>
          <div class="kv"><span>Delivery time</span><b>${esc(o.slot.label)}</b></div>
          ${o.note ? `<div class="kv"><span>Customer note</span><b>${esc(o.note)}</b></div>` : ""}
          <div class="kv"><span>Payment</span><span>${esc(o.payment_label)} ${pill(o.payment_status, o.payment_status === "paid" ? "Paid" : o.payment_ref ? "To verify" : "To collect " + rupee(o.bill.total))}</span></div>
          ${o.payment_ref ? `<div class="kv"><span>UPI reference (UTR)</span><b>${esc(o.payment_ref)}</b></div>` : ""}
        </div>
        <div class="panel">
          <h3>Items (${o.item_count})</h3>
          ${o.items.map((i) => `<div class="line-item"><div class="pic">${pic(i)}</div><div class="info"><div>${esc(i.name)}</div><div>${esc(i.size)} · ${esc(i.sku)} · ${rupee(i.price)} each</div></div><b>× ${i.qty}</b><b style="min-width:70px;text-align:right">${rupee(i.price * i.qty)}</b></div>`).join("")}
        </div>
        <div class="panel">
          <h3>Bill</h3>
          <div class="bill-row"><span>Items</span><span>${rupee(o.bill.items)}</span></div>
          <div class="bill-row"><span>Delivery</span><span>${rupee(o.bill.delivery)}</span></div>
          ${o.bill.handling ? `<div class="bill-row"><span>Handling</span><span>${rupee(o.bill.handling)}</span></div>` : ""}
          ${o.bill.small_cart ? `<div class="bill-row"><span>Small cart</span><span>${rupee(o.bill.small_cart)}</span></div>` : ""}
          ${o.bill.tip ? `<div class="bill-row"><span>Tip (for delivery partner)</span><span>${rupee(o.bill.tip)}</span></div>` : ""}
          <div class="bill-row total"><span>Total</span><span>${rupee(o.bill.total)}</span></div>
        </div>
        <form class="panel no-print" id="orderMeta">
          <h3>Delivery partner & notes</h3>
          <div class="field"><label for="omPartner">Delivery partner (name and phone, shown to the customer)</label><input id="omPartner" maxlength="100" value="${esc(o.delivery_partner)}" placeholder="e.g. Ravi · 98200 00000"></div>
          <div class="field"><label for="omNote">Private note (only admins see this)</label><textarea id="omNote" rows="2" maxlength="500">${esc(o.admin_note)}</textarea></div>
          ${o.status !== "cancelled" ? `<label class="switch" style="margin-bottom:12px"><input type="checkbox" id="omPaid" ${o.payment_status === "paid" ? "checked" : ""}><i></i><span>Payment received</span></label>` : ""}
          <div id="omErr"></div>
          <button class="btn sm" type="submit">Save</button>
        </form>
        <div class="panel"><h3>History</h3><ul class="timeline">${o.events.map((e) => `<li><span>${esc(e.label)}${e.note ? " — " + esc(e.note) : ""}</span><span class="muted">${when(e.at)} · ${esc(e.actor)}</span></li>`).join("")}</ul></div>
        <button class="btn ghost block no-print" type="button" onclick="window.print()">🖨 Print packing slip</button>
      </div>`;
    $("#orderMeta").addEventListener("submit", async (e) => {
      e.preventDefault();
      const body = { delivery_partner: $("#omPartner").value, admin_note: $("#omNote").value };
      if ($("#omPaid")) body.payment_status = $("#omPaid").checked ? "paid" : "pending";
      try { renderOrder(await api("PATCH", "admin/orders/" + o.id, body)); toast("Saved"); refreshOrdersPage(); }
      catch (err) { formError($("#omErr"), err.message); }
    });
  }
  async function setStatus(id, status, btn) {
    let note = "";
    if (status === "cancelled") {
      note = prompt("Reason for cancelling (the customer will see this):", "Item not available");
      if (note === null) return;
    }
    if (btn) btn.disabled = true;
    try {
      const o = await api("POST", `admin/orders/${id}/status`, { status, note });
      renderOrder(o);
      toast(`${o.number}: ${STATUS[o.status]}`);
      refreshOrdersPage();
    } catch (e) { if (btn) btn.disabled = false; toast(e.message); }
  }
  // Refresh the list behind the open order so its status pill is current.
  function refreshOrdersPage() { if (["orders", "dashboard"].includes(route().page)) render(); }

  // ---------- products ----------
  async function loadProducts() {
    const d = await api("GET", "admin/products");
    state.products = d.products;
    state.categories = d.categories;
  }
  async function pageProducts(r) {
    await loadProducts();
    const q = (r.params.get("q") || "").toLowerCase();
    const cat = r.params.get("cat") || "";
    const show = r.params.get("show") || "";
    const catName = new Map(state.categories.map((c) => [c.id, c.name]));
    const list = state.products.filter((p) =>
      (!q || [p.name, p.sku, p.brand].join(" ").toLowerCase().includes(q)) &&
      (!cat || String(p.category_id) === cat) &&
      (!show || (show === "low" ? p.stock <= 5 : show === "hidden" ? !p.active : true)));
    if (r.params.get("edit")) setTimeout(() => editProduct(Number(r.params.get("edit"))), 0);
    return `
      <div class="page-head"><h1>Products <span class="muted">(${state.products.length})</span></h1>
        <div class="actions">
          <button class="btn sm ghost" type="button" id="exportCsv">⬇ Export CSV</button>
          <button class="btn sm ghost" type="button" id="importCsv">⬆ Import CSV</button>
          <button class="btn sm ghost" type="button" id="bulkPhotos">📷 Bulk photos</button>
          <button class="btn sm" type="button" data-new-product>+ Add product</button>
        </div></div>
      <form class="filters" id="prodFilters">
        <input class="search-box" name="q" value="${esc(r.params.get("q") || "")}" placeholder="Search name, code or brand">
        <select name="cat" aria-label="Category"><option value="">All categories</option>${state.categories.map((c) => `<option value="${c.id}" ${String(c.id) === cat ? "selected" : ""}>${esc(c.name)}</option>`).join("")}</select>
        <select name="show" aria-label="Show"><option value="">All products</option><option value="low" ${show === "low" ? "selected" : ""}>Low stock</option><option value="hidden" ${show === "hidden" ? "selected" : ""}>Hidden from shop</option></select>
        <button class="btn sm" type="submit">Filter</button>
      </form>
      <div class="bulk-bar" id="bulkBar" hidden>
        <b id="bulkCount"></b>
        <button class="btn sm ghost" type="button" data-bulk="hide">Hide from shop</button>
        <button class="btn sm ghost" type="button" data-bulk="show">Show in shop</button>
        <button class="btn sm danger" type="button" data-bulk="delete">Delete</button>
      </div>
      <div class="table-wrap"><table class="t">
        <thead><tr><th class="chk"><input type="checkbox" id="selAll" aria-label="Select all"></th><th></th><th>Product</th><th class="hide-sm">Category</th><th class="num">Price</th><th class="num hide-sm">MRP</th><th class="num">Stock</th><th>In shop</th></tr></thead>
        <tbody>${list.length ? list.map((p) => `
          <tr>
            <td class="chk"><input type="checkbox" data-sel="${p.id}" aria-label="Select ${esc(p.name)}"></td>
            <td>${thumb(p)}</td>
            <td><a href="#" data-edit-product="${p.id}"><b>${esc(p.name)}</b></a><div class="sub">${esc([p.size, p.brand, p.sku].filter(Boolean).join(" · "))}${p.rating_count ? ` · ★ ${p.rating} (${p.rating_count})` : ""}</div></td>
            <td class="hide-sm">${esc(catName.get(p.category_id) || "")}</td>
            <td class="num">${rupee(p.price)}</td>
            <td class="num hide-sm">${rupee(p.mrp)}</td>
            <td class="num"><input class="stock-in ${p.stock <= 5 ? "low" : ""}" type="number" min="0" step="1" value="${p.stock}" data-stock="${p.id}" aria-label="Stock for ${esc(p.name)}"></td>
            <td><label class="switch"><input type="checkbox" data-active="${p.id}" ${p.active ? "checked" : ""}><i></i></label></td>
          </tr>`).join("") : `<tr><td colspan="8" class="empty-row">No products match.</td></tr>`}</tbody>
      </table></div>`;
  }
  pageProducts.after = () => {
    $("#prodFilters").addEventListener("submit", (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      const p = new URLSearchParams();
      for (const k of ["q", "cat", "show"]) if (f.get(k)) p.set(k, f.get(k));
      location.hash = "#/products" + (p.toString() ? "?" + p : "");
    });
    $$("[data-stock]").forEach((el) => el.addEventListener("change", async () => {
      const v = Number(el.value);
      if (!Number.isInteger(v) || v < 0) { toast("Stock must be a whole number"); return; }
      try { await api("PATCH", "admin/products/" + el.dataset.stock, { stock: v }); el.classList.toggle("low", v <= 5); toast("Stock updated"); }
      catch (e) { toast(e.message); }
    }));
    $$("[data-active]").forEach((el) => el.addEventListener("change", async () => {
      try { await api("PATCH", "admin/products/" + el.dataset.active, { active: el.checked }); toast(el.checked ? "Shown in shop" : "Hidden from shop"); }
      catch (e) { el.checked = !el.checked; toast(e.message); }
    }));
    $("#exportCsv").addEventListener("click", exportCsv);
    $("#importCsv").addEventListener("click", importCsv);
    $("#bulkPhotos").addEventListener("click", bulkPhotos);
    // selection for bulk actions
    const boxes = $$("[data-sel]");
    const sync = () => {
      const n = boxes.filter((b) => b.checked).length;
      $("#bulkBar").hidden = n === 0;
      $("#bulkCount").textContent = `${n} selected`;
      $("#selAll").checked = n > 0 && n === boxes.length;
      $("#selAll").indeterminate = n > 0 && n < boxes.length;
    };
    boxes.forEach((b) => b.addEventListener("change", sync));
    $("#selAll").addEventListener("change", (e) => { boxes.forEach((b) => { b.checked = e.target.checked; }); sync(); });
    $$("[data-bulk]").forEach((btn) => btn.addEventListener("click", async () => {
      const ids = boxes.filter((b) => b.checked).map((b) => Number(b.dataset.sel));
      const action = btn.dataset.bulk;
      if (action === "delete" && !confirm(`Delete ${ids.length} product${ids.length > 1 ? "s" : ""}? This cannot be undone.\n\nProducts that have been ordered before are kept (hide them instead).`)) return;
      btn.disabled = true;
      try {
        const r = await api("POST", "admin/products/bulk", { action, ids });
        const verb = { hide: "hidden", show: "shown", delete: "deleted" }[action];
        if (r.skipped.length) {
          openModal(`<h2>${r.done} product${r.done === 1 ? "" : "s"} ${verb}</h2>
            <p class="muted">These were kept because customers have ordered them. You can hide them from the shop instead:</p>
            <div class="notice" style="max-height:220px;overflow:auto">${r.skipped.map(esc).join("<br>")}</div>
            <button class="btn block" type="button" data-close-modal>OK</button>`);
        } else toast(`${r.done} product${r.done === 1 ? "" : "s"} ${verb}`);
        render();
      } catch (e) { btn.disabled = false; toast(e.message); }
    }));
  };

  // Photo box used in the product and category forms. New items: the photo is uploaded right after saving.
  function photoPicker(item, tint) {
    const has = item && item.image_url;
    return `<div class="photo-row" style="margin-bottom:14px">
      <div class="thumbcell" id="phPrev" ${tint ? `style="background:${esc(tint)}"` : ""}>${has ? `<img src="${esc(item.image_url)}" alt="">` : `<span class="ph-empty">📷</span>`}</div>
      <div><label class="btn sm ghost" style="cursor:pointer">📷 <span id="phLabel">${has ? "Change photo" : "Add photo"}</span><input type="file" id="photoIn" accept="image/jpeg,image/png,image/webp,.heic,.heif" hidden></label>
      ${has ? `<button class="btn sm ghost" type="button" id="photoDel">Remove</button>` : ""}
      <div class="hint muted" style="font-size:12px;margin-top:4px">JPG, PNG or WebP. Square photos look best. Big phone photos are made smaller automatically.</div></div></div>`;
  }
  // Returns () => the photo chosen for a new item (or null).
  function bindPhotoPicker({ id, uploadPath, deletePath, onDone, errBox }) {
    let pending = null;
    const input = $("#photoIn");
    input.addEventListener("change", async () => {
      const file = input.files[0];
      if (!file) return;
      try {
        const ready = await prepareImage(file);
        if (!id) { // not saved yet: preview now, upload after saving
          pending = ready;
          $("#phPrev").innerHTML = `<img src="${URL.createObjectURL(ready)}" alt="">`;
          $("#phLabel").textContent = "Change photo";
          return;
        }
        const fd = new FormData(); fd.append("image", ready);
        await api("POST", uploadPath(id), fd, true);
        toast("Photo saved"); onDone();
      } catch (err) { formError(errBox(), err.message); }
    });
    const del = $("#photoDel");
    if (del) del.addEventListener("click", async () => {
      try { await api("DELETE", deletePath(id)); toast("Photo removed"); onDone(); }
      catch (err) { formError(errBox(), err.message); }
    });
    return () => pending;
  }
  async function uploadPending(file, path) {
    if (!file) return;
    const fd = new FormData(); fd.append("image", file);
    await api("POST", path, fd, true);
  }

  function productForm(p) {
    const isNew = !p;
    p = p || { sku: "", name: "", brand: "", size: "", price: "", mrp: "", stock: 0, emoji: "📦", active: true, category_id: state.categories[0] ? state.categories[0].id : "" };
    if (!state.categories.length) return `<h2>Add a category first</h2><p class="muted">Products belong to a category.</p><a class="btn" href="#/categories" data-close-modal>Go to categories</a>`;
    return `<h2>${isNew ? "Add product" : "Edit product"}</h2>
      <form id="prodForm">
        ${photoPicker(isNew ? null : p)}
        <div class="form-grid">
          <div class="field full"><label for="pName">Name</label><input id="pName" name="name" required maxlength="150" value="${esc(p.name)}"></div>
          <div class="field"><label for="pSku">Product code</label><input id="pSku" name="sku" required maxlength="40" value="${esc(p.sku)}" placeholder="e.g. BEV-0004"></div>
          <div class="field"><label for="pCat">Category</label><select id="pCat" name="category_id">${state.categories.map((c) => `<option value="${c.id}" ${c.id === p.category_id ? "selected" : ""}>${esc(c.name)}</option>`).join("")}</select></div>
          <div class="field"><label for="pBrand">Brand</label><input id="pBrand" name="brand" maxlength="80" value="${esc(p.brand)}"></div>
          <div class="field"><label for="pSize">Pack size</label><input id="pSize" name="size" maxlength="40" value="${esc(p.size)}" placeholder="e.g. 500 g, 1 L, 6 pcs"></div>
          <div class="field"><label for="pPrice">Selling price (₹)</label><input id="pPrice" name="price" type="number" step="0.01" min="0.01" required value="${esc(p.price)}"></div>
          <div class="field"><label for="pMrp">MRP (₹)</label><input id="pMrp" name="mrp" type="number" step="0.01" min="0.01" value="${esc(p.mrp)}" placeholder="Same as price if empty"></div>
          <div class="field"><label for="pStock">Stock</label><input id="pStock" name="stock" type="number" step="1" min="0" required value="${esc(p.stock)}"></div>
          <div class="field full"><label for="pNote">Short note (one line, shown on the product)</label><input id="pNote" name="note" maxlength="150" value="${esc(p.note || "")}" placeholder="e.g. Freshly milled, no preservatives"></div>
        </div>
        <label class="switch" style="margin-bottom:14px"><input type="checkbox" name="active" ${p.active ? "checked" : ""}><i></i><span>Show in shop</span></label>
        <div id="prodErr"></div>
        <button class="btn block" type="submit">${isNew ? "Add product" : "Save changes"}</button>
        ${isNew ? "" : p.can_delete
          ? `<button class="btn ghost block danger-text" type="button" id="prodDel" style="margin-top:8px">Delete product</button>`
          : `<p class="muted" style="font-size:12px;margin:10px 0 0">This product has been ordered, so it can't be deleted. Turn off "Show in shop" to hide it.</p>`}
      </form>`;
  }
  function bindProductForm(p) {
    const pendingPhoto = bindPhotoPicker({
      id: p ? p.id : null,
      uploadPath: (id) => `admin/products/${id}/image`,
      deletePath: (id) => `admin/products/${id}/image`,
      onDone: async () => { await loadProducts(); editProduct(p.id); render(); },
      errBox: () => $("#prodErr")
    });
    $("#prodForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      const body = {
        name: f.get("name"), sku: f.get("sku"), category_id: Number(f.get("category_id")), brand: f.get("brand"), size: f.get("size"),
        price: f.get("price"), mrp: f.get("mrp") || null, stock: f.get("stock"), note: f.get("note"), active: !!f.get("active")
      };
      const btn = e.target.querySelector("button[type=submit]");
      btn.disabled = true;
      try {
        const saved = await api(p ? "PATCH" : "POST", "admin/products" + (p ? "/" + p.id : ""), body);
        try { await uploadPending(pendingPhoto(), `admin/products/${saved.id}/image`); }
        catch (err) { toast("Product added, but the photo failed: " + err.message); }
        toast(p ? "Product saved" : "Product added");
        closeModal();
        render();
      } catch (err) { btn.disabled = false; formError($("#prodErr"), err.message); }
    });
    const prodDel = $("#prodDel");
    if (prodDel) prodDel.addEventListener("click", async () => {
      if (!confirm(`Delete "${p.name}"? This cannot be undone.`)) return;
      try { await api("DELETE", "admin/products/" + p.id); closeModal(); toast("Product deleted"); render(); }
      catch (err) { formError($("#prodErr"), err.message); }
    });
  }
  async function editProduct(id) {
    if (!state.products) await loadProducts();
    const p = state.products.find((x) => x.id === id);
    if (!p) return;
    openModal(productForm(p));
    bindProductForm(p);
  }
  async function newProduct() {
    if (!state.categories) await loadProducts();
    openModal(productForm(null));
    if ($("#prodForm")) bindProductForm(null);
  }

  // ---------- photos ----------
  // Shrinks big photos (phone cameras give 3-10 MB) to max 1200 px JPEG before upload.
  async function prepareImage(file) {
    const ok = /^image\/(jpeg|png|webp)$/.test(file.type);
    if (/\.(heic|heif)$/i.test(file.name) || /hei[cf]/i.test(file.type)) {
      // Safari can read HEIC; other browsers can't, and the server only accepts JPG/PNG/WebP.
      try { return await toJpeg(file, file.name); } catch (e) { throw new Error(`${file.name}: HEIC photos aren't supported. Save it as JPG first.`); }
    }
    if (!ok) throw new Error(`${file.name}: use a JPG, PNG or WebP photo.`);
    if (file.size <= 1.5 * 1024 * 1024) {
      try { const bmp = await createImageBitmap(file); const big = Math.max(bmp.width, bmp.height) > 1600; bmp.close && bmp.close(); if (!big) return file; } catch (e) { return file; }
    }
    try { return await toJpeg(file, file.name); } catch (e) { return file; }
  }
  async function toJpeg(file, name) {
    const bmp = await createImageBitmap(file);
    const scale = Math.min(1, 1200 / Math.max(bmp.width, bmp.height));
    const c = document.createElement("canvas");
    c.width = Math.round(bmp.width * scale); c.height = Math.round(bmp.height * scale);
    const ctx = c.getContext("2d");
    ctx.fillStyle = "#fff"; ctx.fillRect(0, 0, c.width, c.height);
    ctx.drawImage(bmp, 0, 0, c.width, c.height);
    const blob = await new Promise((res, rej) => c.toBlob((b) => b ? res(b) : rej(new Error("convert")), "image/jpeg", 0.85));
    return new File([blob], name.replace(/\.[^.]+$/, "") + ".jpg", { type: "image/jpeg" });
  }

  function bulkPhotos() {
    openModal(`<h2>Bulk photo upload</h2>
      <p class="muted" style="margin-top:0">Name each photo with the product's code, for example <b>DAIR-0004.jpg</b>, then select them all at once. Each photo is matched to its product automatically. Photos replace any existing photo.</p>
      <label class="drop" id="dropZone">
        <input type="file" id="bulkIn" accept="image/jpeg,image/png,image/webp,.heic,.heif" multiple hidden>
        <span>📷 <b>Choose photos</b> or drag them here</span>
        <small class="muted">JPG, PNG or WebP. Large photos are made smaller automatically.</small>
      </label>
      <div id="bulkOut"></div>`);
    const input = $("#bulkIn");
    const zone = $("#dropZone");
    input.addEventListener("change", () => matchPhotos(Array.from(input.files)));
    ["dragenter", "dragover"].forEach((ev) => zone.addEventListener(ev, (e) => { e.preventDefault(); zone.classList.add("over"); }));
    ["dragleave", "drop"].forEach((ev) => zone.addEventListener(ev, (e) => { e.preventDefault(); zone.classList.remove("over"); }));
    zone.addEventListener("drop", (e) => matchPhotos(Array.from(e.dataTransfer.files).filter((f) => /^image\//.test(f.type) || /\.(heic|heif)$/i.test(f.name))));
  }
  async function matchPhotos(files) {
    if (!files.length) return;
    if (!state.products) await loadProducts();
    const bySku = new Map(state.products.map((p) => [p.sku.toUpperCase(), p]));
    const matched = new Map();
    const unmatched = [];
    for (const f of files) {
      const stem = f.name.replace(/\.[^.]+$/, "").replace(/\s*\(\d+\)$/, "").trim().toUpperCase();
      const p = bySku.get(stem);
      if (p) matched.set(p.id, { p, f }); else unmatched.push(f.name);
    }
    const jobs = Array.from(matched.values());
    const out = $("#bulkOut");
    out.innerHTML = `
      ${jobs.length ? `<div class="notice">✅ ${jobs.length} photo${jobs.length > 1 ? "s" : ""} matched to products.</div>` : ""}
      ${unmatched.length ? `<div class="notice warn"><b>${unmatched.length} not matched</b> (no product with that code):<br>${unmatched.slice(0, 30).map(esc).join(", ")}${unmatched.length > 30 ? "…" : ""}</div>` : ""}
      ${jobs.length ? `<div class="bulk-list">${jobs.map((j) => `<div class="kv"><span>${esc(j.f.name)} → <b>${esc(j.p.name)}</b>${j.p.image_url ? ' <span class="muted">(replaces photo)</span>' : ""}</span><span data-job="${j.p.id}" class="muted">waiting</span></div>`).join("")}</div>
        <div class="progress" style="margin:12px 0"><i id="bulkProg" style="width:0%"></i></div>
        <button class="btn block" type="button" id="bulkGo">Upload ${jobs.length} photo${jobs.length > 1 ? "s" : ""}</button>` : ""}`;
    const go = $("#bulkGo");
    if (!go) return;
    go.addEventListener("click", async () => {
      go.disabled = true;
      let done = 0, failed = 0;
      for (const j of jobs) {
        const cell = $(`[data-job="${j.p.id}"]`);
        cell.textContent = "uploading…";
        try {
          const fd = new FormData();
          fd.append("image", await prepareImage(j.f));
          await api("POST", `admin/products/${j.p.id}/image`, fd, true);
          cell.textContent = "✅ done"; cell.className = "ok-text";
          done++;
        } catch (e) {
          cell.textContent = "❌ " + e.message; cell.className = "danger-text";
          failed++;
        }
        $("#bulkProg").style.width = Math.round(((done + failed) / jobs.length) * 100) + "%";
      }
      // Swap in a plain "close" button so a second click can't start the upload again.
      const fin = document.createElement("button");
      fin.type = "button"; fin.className = "btn block"; fin.setAttribute("data-close-modal", "");
      fin.textContent = (failed ? `${done} uploaded, ${failed} failed` : `All ${done} photos uploaded`) + " · Close";
      go.replaceWith(fin);
      await loadProducts();
      if (route().page === "products") render();
    });
  }

  // CSV
  function csvCell(v) { v = String(v == null ? "" : v); return /[",\n\r]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; }
  function exportCsv() {
    const catName = new Map(state.categories.map((c) => [c.id, c.name]));
    const rows = [["sku", "name", "category", "brand", "size", "price", "mrp", "stock", "note", "active"]]
      .concat(state.products.map((p) => [p.sku, p.name, catName.get(p.category_id) || "", p.brand, p.size, p.price, p.mrp, p.stock, p.note || "", p.active ? "yes" : "no"]));
    const blob = new Blob(["﻿" + rows.map((r) => r.map(csvCell).join(",")).join("\r\n")], { type: "text/csv" });
    const a = document.createElement("a");
    a.href = URL.createObjectURL(blob);
    a.download = "products-" + today() + ".csv";
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  }
  function parseCsv(text) {
    const rows = []; let row = []; let cell = ""; let quoted = false;
    for (let i = 0; i < text.length; i++) {
      const c = text[i];
      if (quoted) {
        if (c === '"' && text[i + 1] === '"') { cell += '"'; i++; } else if (c === '"') quoted = false; else cell += c;
      } else if (c === '"') quoted = true;
      else if (c === ",") { row.push(cell); cell = ""; }
      else if (c === "\n" || c === "\r") {
        if (c === "\r" && text[i + 1] === "\n") i++;
        row.push(cell); cell = "";
        if (row.some((x) => x.trim() !== "")) rows.push(row);
        row = [];
      } else cell += c;
    }
    row.push(cell);
    if (row.some((x) => x.trim() !== "")) rows.push(row);
    return rows;
  }
  function importCsv() {
    openModal(`<h2>Import products from CSV</h2>
      <p class="muted" style="margin-top:0">Columns: <b>sku, name, category, price</b>, and optionally <b>brand, size, mrp, stock, note, active</b>. Add photos afterwards with <b>📷 Bulk photos</b>. Products with an existing code are updated; new codes are added. New category names are created automatically.</p>
      <p class="muted">Tip: click <b>Export CSV</b> first to get a file in the right format, edit it in Excel or Google Sheets, then import it here.</p>
      <div class="field"><label for="csvIn">CSV file</label><input id="csvIn" type="file" accept=".csv,text/csv"></div>
      <div id="csvOut"></div>`);
    $("#csvIn").addEventListener("change", async () => {
      const file = $("#csvIn").files[0];
      if (!file) return;
      const out = $("#csvOut");
      const rows = parseCsv((await file.text()).replace(/^﻿/, ""));
      if (rows.length < 2) { formError(out, "The file has no product rows."); return; }
      const head = rows.shift().map((h) => h.trim().toLowerCase());
      for (const need of ["sku", "name", "category", "price"]) if (!head.includes(need)) { formError(out, `Missing column "${need}". Found: ${head.join(", ")}`); return; }
      const objs = rows.map((r) => {
        const o = {};
        head.forEach((h, i) => { o[h] = (r[i] || "").trim(); });
        if ("active" in o) o.active = !/^(no|false|0|hidden)$/i.test(o.active);
        return o;
      });
      out.innerHTML = `<div class="notice">Importing ${objs.length} rows…</div>`;
      try {
        const res = await api("POST", "admin/products/import", { rows: objs });
        out.innerHTML = `<div class="notice">✅ ${res.created} added, ${res.updated} updated${res.error_count ? `, <b>${res.error_count} skipped</b>` : ""}.</div>
          ${res.errors.length ? `<div class="notice warn" style="max-height:200px;overflow:auto">${res.errors.map(esc).join("<br>")}</div>` : ""}
          <button class="btn block" type="button" data-close-modal>Done</button>`;
        render();
      } catch (e) { formError(out, e.message); }
    });
  }

  // ---------- categories ----------
  async function pageCategories() {
    const d = await api("GET", "admin/categories");
    state.categories = d.categories;
    return `
      <div class="page-head"><h1>Categories</h1><div class="actions"><button class="btn sm" type="button" data-new-cat>+ Add category</button></div></div>
      <div class="table-wrap"><table class="t">
        <thead><tr><th></th><th>Name</th><th class="num">Products</th><th class="num hide-sm">Order</th><th>In shop</th><th></th></tr></thead>
        <tbody>${d.categories.length ? d.categories.map((c) => `
          <tr>
            <td><div class="thumbcell" style="background:${esc(c.tint)}">${pic(c)}</div></td>
            <td><b>${esc(c.name)}</b></td>
            <td class="num"><a href="#/products?cat=${c.id}">${c.product_count}</a></td>
            <td class="num hide-sm">${c.sort_order}</td>
            <td><label class="switch"><input type="checkbox" data-cat-active="${c.id}" ${c.active ? "checked" : ""}><i></i></label></td>
            <td class="num"><button class="btn sm ghost" type="button" data-edit-cat="${c.id}">Edit</button></td>
          </tr>`).join("") : `<tr><td colspan="6" class="empty-row">No categories yet.</td></tr>`}</tbody>
      </table></div>
      <p class="muted">Lower "order" numbers show first in the shop. Turning a category off hides all its products.</p>`;
  }
  pageCategories.after = () => {
    $$("[data-cat-active]").forEach((el) => el.addEventListener("change", async () => {
      try { await api("PATCH", "admin/categories/" + el.dataset.catActive, { active: el.checked }); toast(el.checked ? "Category shown" : "Category hidden"); }
      catch (e) { el.checked = !el.checked; toast(e.message); }
    }));
  };
  function editCategory(c) {
    const isNew = !c;
    c = c || { name: "", emoji: "📦", tint: "#eef3fc", sort_order: 100, active: true };
    openModal(`<h2>${isNew ? "Add category" : "Edit category"}</h2>
      <form id="catForm">
        ${photoPicker(isNew ? null : c, c.tint)}
        <div class="field"><label for="cName">Name</label><input id="cName" name="name" required maxlength="80" value="${esc(c.name)}"></div>
        <div class="form-grid">
          <div class="field"><label for="cTint">Tile colour (behind the photo)</label><input id="cTint" name="tint" type="color" value="${esc(c.tint)}" style="height:46px;padding:4px"></div>
          <div class="field"><label for="cSort">Order</label><input id="cSort" name="sort_order" type="number" step="1" value="${esc(c.sort_order)}"></div>
        </div>
        <div id="catErr"></div>
        <div class="od-actions"><button class="btn" type="submit">${isNew ? "Add category" : "Save"}</button>
        ${isNew ? "" : `<button class="btn ghost" type="button" id="catDel">Delete</button>`}</div>
      </form>`);
    const pendingPhoto = bindPhotoPicker({
      id: isNew ? null : c.id,
      uploadPath: (id) => `admin/categories/${id}/image`,
      deletePath: (id) => `admin/categories/${id}/image`,
      onDone: async () => { const d = await api("GET", "admin/categories"); state.categories = d.categories; editCategory(d.categories.find((x) => x.id === c.id)); render(); },
      errBox: () => $("#catErr")
    });
    $("#catForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      try {
        const saved = await api(isNew ? "POST" : "PATCH", "admin/categories" + (isNew ? "" : "/" + c.id), { name: f.get("name"), tint: f.get("tint"), sort_order: Number(f.get("sort_order") || 0) });
        try { await uploadPending(pendingPhoto(), `admin/categories/${saved.id}/image`); }
        catch (err) { toast("Category saved, but the photo failed: " + err.message); }
        closeModal(); toast("Saved"); render();
      } catch (err) { formError($("#catErr"), err.message); }
    });
    const del = $("#catDel");
    if (del) del.addEventListener("click", async () => {
      if (!confirm(`Delete "${c.name}"?`)) return;
      try { await api("DELETE", "admin/categories/" + c.id); closeModal(); toast("Deleted"); render(); }
      catch (err) { formError($("#catErr"), err.message); }
    });
  }

  // ---------- customers ----------
  async function pageCustomers(r) {
    const q = r.params.get("q") || "";
    const d = await api("GET", "admin/customers" + (q ? "?q=" + encodeURIComponent(q) : ""));
    return `
      <div class="page-head"><h1>Customers <span class="muted">(${d.customers.length})</span></h1></div>
      <form class="filters" id="custFilters"><input class="search-box" name="q" value="${esc(q)}" placeholder="Search phone or name"><button class="btn sm" type="submit">Search</button></form>
      <div class="table-wrap"><table class="t">
        <thead><tr><th>Customer</th><th class="num">Orders</th><th class="num">Spent</th><th class="hide-sm">Last order</th><th class="hide-sm">Joined</th><th></th></tr></thead>
        <tbody>${d.customers.length ? d.customers.map((c) => `
          <tr>
            <td><b>${esc(c.name || "—")}</b><div class="sub"><a href="tel:+91${esc(c.phone)}">${esc(c.phone)}</a></div></td>
            <td class="num"><a href="#/orders?status=&q=${esc(c.phone)}">${c.order_count}</a></td>
            <td class="num">${rupee(c.spent)}</td>
            <td class="hide-sm">${when(c.last_order_at)}</td>
            <td class="hide-sm">${when(c.joined_at)}</td>
            <td class="num"><button class="btn sm ${c.blocked ? "" : "ghost"}" type="button" data-block="${c.id}" data-blocked="${c.blocked ? 1 : 0}">${c.blocked ? "Unblock" : "Block"}</button></td>
          </tr>`).join("") : `<tr><td colspan="6" class="empty-row">No customers yet.</td></tr>`}</tbody>
      </table></div>`;
  }
  pageCustomers.after = () => {
    $("#custFilters").addEventListener("submit", (e) => {
      e.preventDefault();
      const q = new FormData(e.target).get("q").trim();
      location.hash = "#/customers" + (q ? "?q=" + encodeURIComponent(q) : "");
    });
  };

  // ---------- settings ----------
  async function pageSettings() {
    const d = await api("GET", "admin/settings");
    state.settings = d.settings;
    const s = d.settings;
    const spec = d.spec;
    const field = (k, extra = "") => {
      const sp = spec[k];
      const v = s[k];
      if (sp.type === "bool") return `<label class="switch" style="margin-bottom:12px"><input type="checkbox" name="${k}" ${v ? "checked" : ""}><i></i><span>${esc(sp.label)}</span></label>`;
      if (sp.type === "tips") return `<div class="field"><label for="s_${k}">${esc(sp.label)} (₹, comma separated)</label><input id="s_${k}" name="${k}" value="${esc(v.join(", "))}" placeholder="20, 30, 50"><span class="hint">Leave empty to turn tips off.</span></div>`;
      if (sp.type === "str" || sp.type === "upi") return `<div class="field"><label for="s_${k}">${esc(sp.label)}</label><input id="s_${k}" name="${k}" maxlength="${sp.max}" value="${esc(v)}" ${extra}></div>`;
      const step = sp.type === "money" ? "0.01" : "1";
      return `<div class="field"><label for="s_${k}">${esc(sp.label)}${sp.type === "money" ? " (₹)" : ""}</label><input id="s_${k}" name="${k}" type="number" step="${step}" min="${sp.min || 0}" max="${sp.max}" value="${esc(v)}" required ${extra}></div>`;
    };
    return `
      <div class="page-head"><h1>Settings</h1></div>
      <form id="settingsForm">
        <div class="settings-grid">
          <div class="panel"><h3>Shop</h3>
            ${field("company_name")}${field("tagline")}${field("support_phone", 'placeholder="Shown to customers for help"')}
            ${field("accepting_orders")}
            ${field("store_message", 'placeholder="e.g. Closed on 1 Jan. Shown at the top of the shop."')}
          </div>
          <div class="panel"><h3>Charges</h3>
            <div class="form-grid">${field("free_delivery_at")}${field("delivery_fee")}${field("handling_fee")}${field("min_order")}${field("small_cart_below")}${field("small_cart_fee")}</div>
            ${field("tips")}
          </div>
          <div class="panel"><h3>Delivery times</h3>
            <div class="form-grid">${field("open_hour")}${field("close_hour")}${field("slot_hours")}${field("notice_hours")}${field("days_ahead")}${field("slot_capacity")}</div>
            <p class="muted" style="margin:0">Hours use the 24-hour clock: 8 = 8 AM, 22 = 10 PM. With the current values customers see slots from ${s.open_hour}:00 to ${s.close_hour}:00 in ${s.slot_hours}-hour steps.</p>
          </div>
          <div class="panel"><h3>Payment</h3>
            ${field("cod_enabled")}${field("upi_on_delivery_enabled")}
            <hr style="border:0;border-top:1px solid var(--line);margin:6px 0 14px">
            ${field("upi_online_enabled")}
            ${field("upi_id", 'placeholder="e.g. parshwatrading@okicici" autocomplete="off"')}
            ${field("upi_name", 'placeholder="e.g. Parshwa Trading Company"')}
            <p class="muted" style="margin:0">With this on, customers can pick <b>Pay now with UPI</b>. After ordering they see a QR code for the exact amount, pay in any UPI app, and send you the UPI reference (UTR). Check it in your bank app, then tick <b>Payment received</b> on the order. Automatic confirmation needs a payment gateway such as Razorpay.</p>
          </div>
        </div>
        <div class="save-bar"><button class="btn" type="submit">Save settings</button><div id="setErr" style="flex:1"></div></div>
      </form>
      <form class="panel" id="pwForm" style="max-width:520px;margin-top:20px">
        <h3>Change your password</h3>
        <div class="field"><label for="pwCur">Current password</label><input id="pwCur" type="password" required autocomplete="current-password"></div>
        <div class="field"><label for="pwNew">New password (at least 8 characters)</label><input id="pwNew" type="password" required minlength="8" autocomplete="new-password"></div>
        <div id="pwErr"></div>
        <button class="btn sm" type="submit">Change password</button>
      </form>`;
  }
  pageSettings.after = () => {
    $("#settingsForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const body = {};
      $$("#settingsForm [name]").forEach((el) => {
        const k = el.name;
        if (el.type === "checkbox") body[k] = el.checked;
        else if (k === "tips") body[k] = el.value.split(/[,\s]+/).filter(Boolean).map(Number);
        else if (el.type === "number") body[k] = Number(el.value);
        else body[k] = el.value;
      });
      try { await api("PUT", "admin/settings", body); formError($("#setErr"), ""); toast("Settings saved"); }
      catch (err) { formError($("#setErr"), err.message); }
    });
    $("#pwForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      try { await api("POST", "admin/password", { current: $("#pwCur").value, new: $("#pwNew").value }); e.target.reset(); formError($("#pwErr"), ""); toast("Password changed"); }
      catch (err) { formError($("#pwErr"), err.message); }
    });
  };

  // ---------- global clicks ----------
  document.addEventListener("click", (e) => {
    const t = e.target.closest("[data-close-modal],[data-close-drawer],[data-order],[data-status],[data-edit-product],[data-new-product],[data-new-cat],[data-edit-cat],[data-block]");
    if (!t) return;
    const d = t.dataset;
    if ("closeModal" in d) { closeModal(); if (t.tagName === "A") return; }
    else if ("closeDrawer" in d) closeDrawer();
    else if (d.order) openOrder(Number(d.order));
    else if (d.status) setStatus(Number(d.id), d.status, t);
    else if (d.editProduct) { e.preventDefault(); editProduct(Number(d.editProduct)); }
    else if ("newProduct" in d) newProduct();
    else if ("newCat" in d) editCategory(null);
    else if (d.editCat) editCategory(state.categories.find((c) => c.id === Number(d.editCat)));
    else if (d.block) {
      const blocking = d.blocked !== "1";
      if (blocking && !confirm("Block this customer? They will be logged out and can't order.")) return;
      api("PATCH", "admin/customers/" + d.block, { blocked: blocking }).then(() => { toast(blocking ? "Customer blocked" : "Customer unblocked"); render(); }).catch((err) => toast(err.message));
    }
  });
  $("#scrim").addEventListener("click", closeDrawer);
  $("#modal").addEventListener("click", (e) => { if (e.target.id === "modal") closeModal(); });
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") { closeModal(); closeDrawer(); } });

  // ---------- new-order alerts ----------
  function updateBadge(n) {
    const b = $("#openBadge");
    b.hidden = !n;
    b.textContent = n;
    document.title = (n ? `(${n}) ` : "") + "Admin · Parshwa Trading Company";
  }
  function beep() {
    try {
      const ctx = new (window.AudioContext || window.webkitAudioContext)();
      [0, 0.25].forEach((t) => {
        const o = ctx.createOscillator(); const g = ctx.createGain();
        o.frequency.value = 880; o.connect(g); g.connect(ctx.destination);
        g.gain.setValueAtTime(0.2, ctx.currentTime + t); g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + t + 0.2);
        o.start(ctx.currentTime + t); o.stop(ctx.currentTime + t + 0.2);
      });
    } catch (e) { /* no sound available */ }
  }
  async function poll() {
    if (!state.token || document.hidden) return;
    try {
      const d = await api("GET", "admin/dashboard");
      updateBadge(d.open_total);
      if (state.lastOrderId !== null && d.latest_order_id > state.lastOrderId) {
        beep();
        toast("🔔 New order received");
        if (["orders", "dashboard"].includes(route().page) && !$("#drawer").classList.contains("open") && $("#modal").hidden) render();
      }
      state.lastOrderId = d.latest_order_id;
    } catch (e) { /* try again next time */ }
  }

  // ---------- start ----------
  async function boot() {
    if (!state.token) return showLogin();
    try {
      state.admin = await api("GET", "admin/me");
    } catch (e) { return; }
    $("#login").hidden = true;
    $("#shell").hidden = false;
    state.lastOrderId = null;
    await poll();
    render();
  }
  setInterval(poll, 20000);
  boot();
})();
