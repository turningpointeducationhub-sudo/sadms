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
  const rupee = (n) => {
    const v = Math.round(Number(n || 0) * 100) / 100;
    return (v < 0 ? "−₹" : "₹") + Math.abs(v).toLocaleString("en-IN", Number.isInteger(v) ? { maximumFractionDigits: 0 } : { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  };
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
      const url = `${API}/${path}` + (method === "GET" ? (path.includes("?") ? "&" : "?") + "_=" + Date.now() : "");
      res = await fetch(url, { method, headers, cache: "no-store", body: isForm ? body : body ? JSON.stringify(body) : undefined });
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
    document.body.classList.add("drawer-open");
    $("#drawer").setAttribute("aria-hidden", "false");
  }
  function closeDrawer() {
    $("#scrim").hidden = true;
    $("#drawer").classList.remove("open");
    document.body.classList.remove("drawer-open");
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
    const cur = document.querySelector('[data-nav="' + r.page + '"]');
    // Only the link's words: not its icon or the open-orders badge.
    $("#pageTitleSm").textContent = cur ? Array.from(cur.childNodes).filter((n) => n.nodeType === 3).map((n) => n.textContent).join("").trim() : "";
    setMenu(false);
    const pages = { dashboard: pageDashboard, orders: pageOrders, products: pageProducts, categories: pageCategories, customers: pageCustomers, settings: pageSettings,
      staff: pageStaff, activity: pageActivity, picking: pagePicking, collections: pageCollections, deliveries: pageDeliveries, invoice: pageInvoice, me: pageMe,
      stock: pageStock, brands: pageBrands, areas: pageAreas, reports: pageReports, coupons: pageCoupons, banners: pageBanners, routes: pageRoutes, returns: pageReturns, "credit-note": pageCreditNote };
    const role = state.admin ? state.admin.role : "owner";
    const allowed = { delivery: ["deliveries", "me"], packer: ["dashboard", "orders", "picking", "invoice", "me"] }[role];
    if (allowed && !allowed.includes(r.page)) { location.hash = "#/" + allowed[0]; return; }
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
  // Phones: the menu opens as a panel under the top bar.
  function setMenu(open) {
    document.body.classList.toggle("menu-open", open);
    $("#menuBtn").setAttribute("aria-expanded", open ? "true" : "false");
    $("#menuScrim").hidden = !open;
  }
  $("#menuBtn").addEventListener("click", () => setMenu(!document.body.classList.contains("menu-open")));
  $("#menuScrim").addEventListener("click", () => setMenu(false));
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") setMenu(false); });

  // ---------- dashboard ----------
  async function pageDashboard() {
    const canSee = ["owner", "manager"].includes(state.admin.role);
    const [d, ch] = await Promise.all([api("GET", "admin/dashboard"), canSee ? api("GET", "admin/dashboard/charts").catch(() => null) : null]);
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
      ${ch ? dashCharts(ch) : ""}
      <div class="two-col">
        <div class="panel"><h3>Orders to handle</h3>
          ${order.map((s) => `<a class="kv" href="#/orders?status=${s}"><span>${pill(s)}</span><b>${d.open_by_status[s] || 0}</b></a>`).join("")}
          ${d.returns_open ? `<a class="kv" href="#/returns?status=open"><span>${pill("placed", "Returns")}</span><b>${d.returns_open}</b></a>` : ""}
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
  function dashCharts(ch) {
    return `
      <div class="panel rep"><div class="rep-head"><h3>Sales, last 30 days <span class="muted">${rupee(ch.total)} · ${ch.orders} order${ch.orders === 1 ? "" : "s"}</span></h3><a class="btn sm ghost" href="#/reports?${new URLSearchParams({ from: ch.from, to: ch.to })}">Full report →</a></div>
        ${salesChartHtml("chDash", ch.days, false)}</div>
      <div class="two-col dash-charts">
        <div class="panel"><h3>Orders by hour of the day <span class="muted">last 30 days</span></h3>${ch.orders ? hoursChartHtml("chHours", ch.hours) : `<p class="muted">No orders yet.</p>`}</div>
        <div class="panel"><h3>Top products <span class="muted">last 30 days, by sales</span></h3>${hbars(ch.top_products.map((p) => ({ label: p.name, sub: p.size, value: p.sales, title: p.qty + " sold" })))}</div>
      </div>`;
  }
  pageDashboard.after = () => {
    drawCharts();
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
      <div class="bulk-bar" id="obBar" hidden>
        <b id="obCount"></b>
        <button class="btn sm ghost" type="button" data-obulk="confirmed">Accept</button>
        <button class="btn sm ghost" type="button" data-obulk="packed">Mark packed</button>
        ${["owner", "manager"].includes(state.admin.role) ? `<button class="btn sm" type="button" data-obulk="out_for_delivery">Send out…</button>` : ""}
      </div>
      <div class="table-wrap"><table class="t">
        <thead><tr><th class="chk"><input type="checkbox" id="obAll" aria-label="Select all"></th><th>Order</th><th>Customer</th><th class="hide-sm">Delivery time</th><th class="num">Total</th><th class="hide-sm">Payment</th><th>Status</th></tr></thead>
        <tbody>${data.orders.length ? data.orders.map((o) => `
          <tr class="click" data-order="${o.id}">
            <td class="chk" data-stop><input type="checkbox" data-osel="${o.id}" aria-label="Select ${esc(o.number)}"></td>
            <td><b>${esc(o.number)}</b><div class="sub">${when(o.created_at)}</div></td>
            <td>${esc(o.customer.name || "—")}<div class="sub">${esc(o.customer.phone)}</div></td>
            <td class="hide-sm">${esc(o.slot)}</td>
            <td class="num">${rupee(o.total)}</td>
            <td class="hide-sm">${esc(o.payment_label)}<div>${o.payment_status === "paid" ? pill("paid", "Paid") : o.payment_ref ? pill("pending", "To verify") : pill("pending", o.payment_label.startsWith("UPI (paid") ? "Awaiting payment" : "To collect")}</div></td>
            <td>${pill(o.status)}</td>
          </tr>`).join("") : `<tr><td colspan="7" class="empty-row">No orders here.</td></tr>`}</tbody>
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
    const boxes = $$("[data-osel]");
    const sync = () => {
      const n = boxes.filter((b) => b.checked).length;
      $("#obBar").hidden = !n; $("#obCount").textContent = `${n} selected`;
      $("#obAll").checked = n > 0 && n === boxes.length; $("#obAll").indeterminate = n > 0 && n < boxes.length;
    };
    boxes.forEach((b) => b.addEventListener("change", sync));
    $("#obAll").addEventListener("change", (e) => { boxes.forEach((b) => { b.checked = e.target.checked; }); sync(); });
    $$("[data-obulk]").forEach((btn) => btn.addEventListener("click", async () => {
      const ids = boxes.filter((b) => b.checked).map((b) => Number(b.dataset.osel));
      const status = btn.dataset.obulk;
      let partner = 0;
      if (status === "out_for_delivery") { partner = await pickPartner(`Send ${ids.length} order(s) out with:`); if (partner === null) return; }
      try {
        const res = await api("POST", "admin/orders/bulk", { ids, status, partner_id: partner || undefined });
        if (res.skipped.length) openModal(`<h2>${res.done} order(s) updated</h2><p class="muted">These were skipped:</p><div class="notice warn">${res.skipped.map(esc).join("<br>")}</div><button class="btn block" type="button" data-close-modal>OK</button>`);
        else toast(`${res.done} order(s): ${STATUS[status]}`);
        render();
      } catch (e) { toast(e.message); }
    }));
  };
  // Asks which delivery partner. Resolves to an id, 0 for none, or null if closed.
  async function pickPartner(title) {
    let list = [];
    try { list = (await api("GET", "admin/partners")).partners; } catch (e) { toast(e.message); return null; }
    return new Promise((resolve) => {
      openModal(`<h2>${esc(title)}</h2>
        ${list.length ? `<div class="sheet-opts">${list.map((p) => `<button type="button" class="opt" data-pp="${p.id}" style="width:100%;text-align:left"><span><div class="t">${esc(p.name)}</div><div class="d">${esc([p.phone, p.vehicle].filter(Boolean).join(" · "))} · ${p.open_orders} open order(s)</div></span></button>`).join("")}</div>`
          : `<p class="muted">No delivery partners yet. Add them under <b>Staff</b> with the role "Delivery partner".</p>`}
        <button class="btn ghost block" type="button" data-pp="0">Continue without a partner</button>`);
      const done = (v) => { $("#modalCard").removeEventListener("click", onClick); resolve(v); };
      const onClick = (e) => { const b = e.target.closest("[data-pp]"); if (b) { closeModal(); done(Number(b.dataset.pp)); } else if (e.target.closest("[data-close-modal]")) done(null); };
      $("#modalCard").addEventListener("click", onClick);
    });
  }

  async function openOrder(id) {
    const qs = location.hash.includes("?") ? "?" + location.hash.split("?")[1] : "";
    closeDrawer.back = qs;
    history.replaceState(null, "", "#/orders/" + id + qs);
    openDrawer(`<div class="drawer-head"><h2>Order</h2><button class="icon-btn" type="button" data-close-drawer aria-label="Close">✕</button></div><div class="drawer-body"><div class="empty"><div class="spinner"></div></div></div>`);
    try { renderOrder(await api("GET", "admin/orders/" + id)); }
    catch (e) { $("#drawerInner .drawer-body").innerHTML = `<div class="notice warn">${esc(e.message)}</div>`; }
  }
  function renderOrder(o) {
    const may = ROLE_STATUS[state.admin.role] || [];
    const next = o.next_statuses.filter((s) => s !== "cancelled" && may.includes(s));
    const canCancel = o.next_statuses.includes("cancelled") && may.includes("cancelled");
    const canEdit = ["owner", "manager"].includes(state.admin.role);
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
          ${o.bill.discount ? `<div class="bill-row"><span>Coupon <b>${esc(o.bill.coupon)}</b>${o.bill.coupon_kind === "free_delivery" ? " (free delivery)" : ""}</span><span>−${rupee(o.bill.discount)}</span></div>` : ""}
          <div class="bill-row total"><span>Total</span><span>${rupee(o.bill.total)}</span></div>
        </div>
        ${(o.returns || []).length || (canEdit && o.status === "delivered") ? `<div class="panel no-print"><h3>Returns</h3>
          ${(o.returns || []).map((x) => `<a class="kv" href="#/returns?status=" data-ret="${x.id}"><span><b>${esc(x.number)}</b> · ${x.items.map((i) => `${esc(i.name)} × ${i.qty}`).join(", ")}</span><span>${esc(x.status_label)}</span></a>`).join("")}
          ${canEdit && o.status === "delivered" ? `<button class="btn sm ghost block" type="button" data-mkret="${o.id}" style="margin-top:8px">↩ Create return</button>` : ""}</div>` : ""}
        ${canEdit && !["delivered", "cancelled"].includes(o.status) ? `<div class="panel no-print"><h3>Delivery partner</h3>
          <div class="kv"><span>${o.delivery_partner ? esc(o.delivery_partner) : '<span class="muted">Not assigned</span>'}</span><button class="btn sm ghost" type="button" data-assign="${o.id}">${o.partner_id ? "Change" : "Assign"}</button></div></div>` : ""}
        ${o.collected_method ? `<div class="panel"><div class="kv"><span>Collected at delivery</span><b>${o.collected_method === "online" ? "Paid online" : esc(o.collected_method.toUpperCase()) + " · " + rupee(o.to_collect)}${o.collected_method === "cash" ? (o.cash_settled ? " · handed over ✓" : " · with partner") : ""}</b></div></div>` : ""}
        ${canEdit ? `<form class="panel no-print" id="orderMeta">
          <h3>Notes & payment</h3>
          <div class="field"><label for="omNote">Private note (only admins see this)</label><textarea id="omNote" rows="2" maxlength="500">${esc(o.admin_note)}</textarea></div>
          ${o.status !== "cancelled" ? `<label class="switch" style="margin-bottom:12px"><input type="checkbox" id="omPaid" ${o.payment_status === "paid" ? "checked" : ""}><i></i><span>Payment received</span></label>` : ""}
          <div id="omErr"></div>
          <button class="btn sm" type="submit">Save</button>
        </form>` : ""}
        <div class="panel"><h3>History</h3><ul class="timeline">${o.events.map((e) => `<li><span>${esc(e.label)}${e.note ? " — " + esc(e.note) : ""}</span><span class="muted">${when(e.at)} · ${esc(e.actor)}</span></li>`).join("")}</ul></div>
        <div class="od-actions no-print"><button class="btn ghost" type="button" onclick="window.print()">🖨 Packing slip</button>
          ${state.admin.role !== "delivery" ? `<a class="btn ghost" href="#/invoice/${o.id}" target="_blank" rel="noopener">🧾 GST invoice</a>` : ""}</div>
      </div>`;
    if ($("#orderMeta")) $("#orderMeta").addEventListener("submit", async (e) => {
      e.preventDefault();
      const body = { admin_note: $("#omNote").value };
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
    let collected;
    if (status === "delivered") {
      const cur = await api("GET", "admin/orders/" + id);
      if (cur.payment_status !== "paid") { collected = await askCollected(cur); if (!collected) return; }
    }
    if (btn) btn.disabled = true;
    try {
      const o = await api("POST", `admin/orders/${id}/status`, { status, note, collected });
      renderOrder(o);
      toast(`${o.number}: ${STATUS[o.status]}`);
      refreshOrdersPage();
    } catch (e) { if (btn) btn.disabled = false; toast(e.message); }
  }
  function askCollected(o) {
    return new Promise((resolve) => {
      openModal(`<h2>How did the customer pay ${rupee(o.bill.total)}?</h2>
        <div class="od-actions" style="margin-top:6px"><button class="btn ok" type="button" data-col="cash">💵 Cash</button><button class="btn" type="button" data-col="upi">📱 UPI</button></div>`);
      const onClick = (e) => { const b = e.target.closest("[data-col]"); if (b) { closeModal(); $("#modalCard").removeEventListener("click", onClick); resolve(b.dataset.col); } else if (e.target.closest("[data-close-modal]")) { $("#modalCard").removeEventListener("click", onClick); resolve(null); } };
      $("#modalCard").addEventListener("click", onClick);
    });
  }
  // Refresh the list behind the open order so its status pill is current.
  function refreshOrdersPage() { if (["orders", "dashboard"].includes(route().page)) render(); }

  // ---------- products ----------
  async function loadProducts() {
    api("GET", "admin/brands").then((b) => { state.brandNames = b.brands.map((x) => x.name); state.unitCodes = b.units.map((x) => x.code); }).catch(() => {});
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
          <div class="field"><label for="pBrand">Brand</label><input id="pBrand" name="brand" maxlength="80" value="${esc(p.brand)}" list="brandList" autocomplete="off" placeholder="Pick or type">
            <datalist id="brandList">${(state.brandNames || []).map((b) => `<option value="${esc(b)}">`).join("")}</datalist></div>
          ${(() => { const m = /^\s*(\d+(?:\.\d+)?)\s*([A-Za-z]+)\s*$/.exec(p.size || ""); const units = state.unitCodes || ["kg", "g", "L", "ml", "pcs", "pack"]; const u = m ? m[2] : ""; const unitList = u && !units.includes(u) ? units.concat([u]) : units;
            return `<div class="field"><label for="pSizeQ">Pack size</label><div class="size-pair"><input id="pSizeQ" name="size_qty" type="number" min="0" step="any" value="${m ? esc(m[1]) : ""}" placeholder="e.g. 500">
              <select name="size_unit" aria-label="Unit">${unitList.map((x) => `<option ${x === u ? "selected" : ""}>${esc(x)}</option>`).join("")}</select></div>
              ${!m && p.size ? `<input type="hidden" name="size_raw" value="${esc(p.size)}"><span class="hint muted" style="font-size:12px">Now: "${esc(p.size)}". Enter a number to change it.</span>` : ""}</div>`; })()}
          <div class="field"><label for="pPrice">Selling price (₹)</label><input id="pPrice" name="price" type="number" step="0.01" min="0.01" required value="${esc(p.price)}"></div>
          <div class="field"><label for="pMrp">MRP (₹)</label><input id="pMrp" name="mrp" type="number" step="0.01" min="0.01" value="${esc(p.mrp)}" placeholder="Same as price if empty"></div>
          <div class="field"><label for="pStock">Stock</label><input id="pStock" name="stock" type="number" step="1" min="0" required value="${esc(p.stock)}"></div>
          <div class="field"><label for="pHsn">HSN code</label><input id="pHsn" name="hsn" inputmode="numeric" maxlength="8" value="${esc(p.hsn || "")}" placeholder="e.g. 0713"></div>
          <div class="field"><label for="pGst">GST rate (price includes GST)</label><select id="pGst" name="gst_rate">${[0, 0.25, 3, 5, 12, 18, 28].map((g) => `<option value="${g}" ${Number(p.gst_rate || 0) === g ? "selected" : ""}>${g}%</option>`).join("")}</select></div>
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
        name: f.get("name"), sku: f.get("sku"), category_id: Number(f.get("category_id")), brand: f.get("brand"), size: f.get("size_qty") ? `${f.get("size_qty")} ${f.get("size_unit")}` : (f.get("size_raw") || ""),
        price: f.get("price"), mrp: f.get("mrp") || null, stock: f.get("stock"), note: f.get("note"), hsn: f.get("hsn"), gst_rate: Number(f.get("gst_rate")), active: !!f.get("active")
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
    if (r.id) return pageCustomer(r);
    const q = r.params.get("q") || "";
    const d = await api("GET", "admin/customers" + (q ? "?q=" + encodeURIComponent(q) : ""));
    return `
      <div class="page-head"><h1>Customers <span class="muted">(${d.customers.length})</span></h1></div>
      <form class="filters" id="custFilters"><input class="search-box" name="q" value="${esc(q)}" placeholder="Search phone or name"><button class="btn sm" type="submit">Search</button></form>
      <div class="table-wrap"><table class="t">
        <thead><tr><th>Customer</th><th class="num">Orders</th><th class="num">Spent</th><th class="hide-sm">Last order</th><th class="hide-sm">Joined</th><th></th></tr></thead>
        <tbody>${d.customers.length ? d.customers.map((c) => `
          <tr>
            <td><a href="#/customers/${c.id}"><b>${esc(c.name || "—")}</b></a><div class="sub"><a href="tel:+91${esc(c.phone)}">${esc(c.phone)}</a></div></td>
            <td class="num"><a href="#/orders?status=&q=${esc(c.phone)}">${c.order_count}</a></td>
            <td class="num">${rupee(c.spent)}</td>
            <td class="hide-sm">${when(c.last_order_at)}</td>
            <td class="hide-sm">${when(c.joined_at)}</td>
            <td class="num"><a class="btn sm ghost" href="#/customers/${c.id}">View</a> <button class="btn sm ${c.blocked ? "" : "ghost"}" type="button" data-block="${c.id}" data-blocked="${c.blocked ? 1 : 0}">${c.blocked ? "Unblock" : "Block"}</button></td>
          </tr>`).join("") : `<tr><td colspan="6" class="empty-row">No customers yet.</td></tr>`}</tbody>
      </table></div>`;
  }
  pageCustomers.after = (r) => {
    if (r.id) return pageCustomer.after(r);
    $("#custFilters").addEventListener("submit", (e) => {
      e.preventDefault();
      const q = new FormData(e.target).get("q").trim();
      location.hash = "#/customers" + (q ? "?q=" + encodeURIComponent(q) : "");
    });
  };

  // ---------- charts (inline SVG, one series, hover tooltip, table view) ----------
  const charts = {};
  const compact = (v) => v >= 100000 ? "₹" + +(v / 100000).toFixed(1) + "L" : v >= 10000 ? "₹" + +(v / 1000).toFixed(1) + "K" : "₹" + Math.round(v).toLocaleString("en-IN");
  const niceStep = (raw) => { const p = Math.pow(10, Math.floor(Math.log10(raw))); for (const m of [1, 2, 2.5, 5, 10]) if (m * p >= raw) return m * p; return 10 * p; };
  const dayShort = (d) => new Date(d + "T00:00:00").toLocaleDateString("en-IN", { day: "numeric", month: "short" });
  const dayLong = (d) => new Date(d + "T00:00:00").toLocaleDateString("en-IN", { weekday: "short", day: "numeric", month: "short", year: "numeric" });
  const monthName = (m) => new Date(m + "-01T00:00:00").toLocaleDateString("en-IN", { month: "short", year: "numeric" });
  const hourName = (h) => (h % 12 || 12) + (h < 12 ? "am" : "pm");

  // points: [{label (axis), value, tip (html)}]; opts: {money, height, desc}
  function chartBox(id, points, opts = {}) {
    charts[id] = { points, opts };
    return `<div class="chart" id="${id}" data-chart role="img" aria-label="${esc(opts.desc || "Chart")}"></div>`;
  }
  function drawChart(el) {
    const c = charts[el.id];
    if (!c || !el.isConnected) return;
    const { points, opts } = c;
    const W = Math.max(260, el.clientWidth), H = opts.height || 220;
    const fmt = opts.money ? compact : (v) => Math.round(v).toLocaleString("en-IN");
    const padL = opts.money ? 56 : 36, padR = 8, padT = 22, padB = 26;
    const iw = W - padL - padR, ih = H - padT - padB, n = points.length;
    const max = Math.max(0, ...points.map((p) => p.value));
    const ticks = opts.money ? 4 : Math.min(4, Math.max(1, max));
    const step = niceStep((max || 1) / ticks);
    const top = Math.max(step, Math.ceil(max / step) * step);
    const y = (v) => padT + ih - (v / top) * ih;
    const band = iw / n, bw = Math.max(2, Math.min(24, band - 2));
    let svg = `<svg width="${W}" height="${H}" viewBox="0 0 ${W} ${H}" aria-hidden="true">`;
    for (let t = 0; t <= top + 1e-9; t += step) {
      svg += `<line class="grid" x1="${padL}" x2="${W - padR}" y1="${y(t) + .5}" y2="${y(t) + .5}"/><text class="ax" x="${padL - 8}" y="${y(t) + 4}" text-anchor="end">${fmt(t)}</text>`;
    }
    svg += `<rect class="hov" x="0" y="${padT}" width="0" height="${ih}" rx="4"/>`;
    const every = Math.ceil(n / Math.max(1, Math.floor(iw / 58)));
    let peak = -1;
    points.forEach((p, i) => { if (p.value > 0 && (peak < 0 || p.value > points[peak].value)) peak = i; });
    points.forEach((p, i) => {
      const x = padL + band * i + (band - bw) / 2;
      if (p.value > 0) {
        const y0 = padT + ih, yt = y(p.value), r = Math.min(4, bw / 2, y0 - yt);
        svg += `<path class="bar" d="M${x},${y0}V${yt + r}Q${x},${yt} ${x + r},${yt}H${x + bw - r}Q${x + bw},${yt} ${x + bw},${yt + r}V${y0}Z"/>`;
      }
      if (i % every === 0) svg += `<text class="ax" x="${padL + band * i + band / 2}" y="${H - 8}" text-anchor="middle">${esc(p.label)}</text>`;
    });
    if (peak >= 0) {
      const px = Math.min(Math.max(padL + band * peak + band / 2, padL + 24), W - padR - 24);
      svg += `<text class="peak" x="${px}" y="${y(points[peak].value) - 6}" text-anchor="middle">${fmt(points[peak].value)}</text>`;
    }
    points.forEach((p, i) => { svg += `<rect class="hit" data-i="${i}" x="${padL + band * i}" y="${padT}" width="${band}" height="${ih + padB}"/>`; });
    svg += `</svg><div class="chart-tip" hidden></div>`;
    el.innerHTML = svg;
    const tip = el.querySelector(".chart-tip"), hov = el.querySelector(".hov");
    const show = (i) => {
      const p = points[i];
      tip.innerHTML = p.tip; tip.hidden = false;
      hov.setAttribute("x", padL + band * i + (band - Math.min(band, bw + 8)) / 2); hov.setAttribute("width", Math.min(band, bw + 8));
      const cx = padL + band * i + band / 2;
      tip.style.left = Math.min(Math.max(cx - tip.offsetWidth / 2, 0), W - tip.offsetWidth) + "px";
      tip.style.top = Math.max(0, y(p.value) - tip.offsetHeight - 10) + "px";
    };
    const hide = () => { tip.hidden = true; hov.setAttribute("width", 0); };
    el.querySelectorAll(".hit").forEach((h) => {
      h.addEventListener("pointerenter", () => show(Number(h.dataset.i)));
      h.addEventListener("pointerdown", () => show(Number(h.dataset.i)));
    });
    el.querySelector("svg").addEventListener("pointerleave", hide);
  }
  function drawCharts() { $$(".chart[data-chart]").forEach(drawChart); }
  let chartResize;
  window.addEventListener("resize", () => { clearTimeout(chartResize); chartResize = setTimeout(drawCharts, 150); });

  // Ranked horizontal bars (HTML), value at the bar tip.
  function hbars(rows, money = true) {
    if (!rows.length) return `<p class="muted">Nothing sold in this period yet.</p>`;
    const max = Math.max(...rows.map((r) => r.value)) || 1;
    return `<div class="hbars">${rows.map((r) => `
      <div class="hbar" title="${esc(r.title || "")}"><span class="hb-name">${esc(r.label)}${r.sub ? ` <small>${esc(r.sub)}</small>` : ""}</span>
        <span class="hb-track"><i style="width:calc((100% - 76px) * ${(r.value / max).toFixed(4)})"></i><b>${money ? rupee(r.value) : r.value.toLocaleString("en-IN")}</b></span></div>`).join("")}</div>`;
  }
  const tableView = (head, rows) => `<details class="chart-table"><summary>Show as table</summary><div class="table-wrap"><table class="t"><thead><tr>${head.map((h, i) => `<th class="${i ? "num" : ""}">${esc(h)}</th>`).join("")}</tr></thead><tbody>${rows.map((r) => `<tr>${r.map((v, i) => `<td class="${i ? "num" : ""}">${esc(v)}</td>`).join("")}</tr>`).join("")}</tbody></table></div></details>`;

  function salesChartHtml(id, rows, monthly) {
    const pts = rows.map((r) => ({
      label: monthly ? monthName(r.month) : dayShort(r.date), value: r.total,
      tip: `<b>${esc(monthly ? monthName(r.month) : dayLong(r.date))}</b><br>${rupee(r.total)} · ${r.orders} order${r.orders === 1 ? "" : "s"}`
    }));
    return chartBox(id, pts, { money: true, desc: "Sales by " + (monthly ? "month" : "day") }) +
      tableView([monthly ? "Month" : "Date", "Orders", "Sales"], rows.map((r) => [monthly ? monthName(r.month) : dayLong(r.date), r.orders, rupee(r.total)]));
  }
  function hoursChartHtml(id, hours) {
    const pts = hours.map((h) => ({ label: hourName(h.hour), value: h.orders, tip: `<b>${hourName(h.hour)} – ${hourName((h.hour + 1) % 24)}</b><br>${h.orders} order${h.orders === 1 ? "" : "s"} · ${rupee(h.total)}` }));
    return chartBox(id, pts, { height: 190, desc: "Orders by hour of the day" }) +
      tableView(["Hour", "Orders", "Sales"], hours.filter((h) => h.orders).map((h) => [hourName(h.hour) + " – " + hourName((h.hour + 1) % 24), h.orders, rupee(h.total)]));
  }

  // ---------- reports ----------
  const isoDate = (d) => d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
  function presetRange(k) {
    const now = new Date(); const t = isoDate(now);
    const back = (n) => { const d = new Date(); d.setDate(d.getDate() - n); return isoDate(d); };
    if (k === "today") return [t, t];
    if (k === "yesterday") return [back(1), back(1)];
    if (k === "7") return [back(6), t];
    if (k === "30") return [back(29), t];
    if (k === "month") return [t.slice(0, 8) + "01", t];
    if (k === "lastmonth") { const a = new Date(now.getFullYear(), now.getMonth() - 1, 1), b = new Date(now.getFullYear(), now.getMonth(), 0); return [isoDate(a), isoDate(b)]; }
    if (k === "fy") { const y = now.getMonth() >= 3 ? now.getFullYear() : now.getFullYear() - 1; return [y + "-04-01", t]; }
    return null;
  }
  const PRESETS = [["today", "Today"], ["yesterday", "Yesterday"], ["7", "Last 7 days"], ["30", "Last 30 days"], ["month", "This month"], ["lastmonth", "Last month"], ["fy", "This financial year"]];
  function downloadCsv(name, rows) {
    const blob = new Blob(["﻿" + rows.map((r) => r.map(csvCell).join(",")).join("\r\n")], { type: "text/csv" });
    const a = document.createElement("a");
    a.href = URL.createObjectURL(blob); a.download = name; a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  }
  const pct = (a, b) => b ? (Math.round((a / b) * 1000) / 10) + "%" : "0%";

  async function pageReports(r) {
    const def = presetRange("month");
    const from = r.params.get("from") || def[0], to = r.params.get("to") || def[1];
    const basis = r.params.get("basis") === "delivered" ? "delivered" : "placed";
    const d = await api("GET", `admin/reports?from=${from}&to=${to}&basis=${basis}`);
    const s = d.summary;
    const monthly = d.by_day.length > 62;
    const timeRows = monthly ? d.by_month : d.by_day;
    const sumCat = d.categories.reduce((a, c) => a + c.sales, 0);
    const gstTot = d.gst.reduce((a, g) => ({ taxable: a.taxable + g.taxable, cgst: a.cgst + g.cgst, sgst: a.sgst + g.sgst, tax: a.tax + g.tax, total: a.total + g.total }), { taxable: 0, cgst: 0, sgst: 0, tax: 0, total: 0 });
    const r2 = (v) => Math.round(v * 100) / 100;
    const csv = {
      sales: [[monthly ? "Month" : "Date", "Orders", "Items (₹)", "Delivery & fees (₹)", "Tips (₹)", "Total (₹)"]].concat(timeRows.map((x) => [monthly ? x.month : x.date, x.orders, x.items, x.fees, x.tips, x.total])),
      products: [["Product", "Size", "Qty sold", "Orders", "Sales (₹)"]].concat(d.products.map((p) => [p.name, p.size, p.qty, p.orders, p.sales])),
      categories: [["Category", "Qty sold", "Sales (₹)", "Share"]].concat(d.categories.map((c) => [c.category, c.qty, c.sales, pct(c.sales, sumCat)])),
      payments: [["Payment", "Orders", "Total (₹)"]].concat(d.payments.map((p) => [p.method, p.orders, p.total])),
      gst: [["GST rate %", "Taxable value (₹)", "CGST (₹)", "SGST (₹)", "Total tax (₹)", "Sales incl. GST (₹)"]].concat(d.gst.map((g) => [g.rate, g.taxable, g.cgst, g.sgst, g.tax, g.total]), [["Total", r2(gstTot.taxable), r2(gstTot.cgst), r2(gstTot.sgst), r2(gstTot.tax), r2(gstTot.total)]]),
      returns: [["Return", "Order", "Date", "Reason", "Refund (₹)", "Refunded by"]].concat(d.returns.map((x) => [x.number, x.order_number, x.date, x.reason, x.refund, x.method])),
      coupons: [["Coupon", "Orders", "Discount (₹)", "Order value (₹)"]].concat(d.coupons.map((c) => [c.code, c.orders, c.discount, c.total])),
      hsn: [["HSN", "GST rate %", "Qty", "Taxable value (₹)", "CGST (₹)", "SGST (₹)", "Sales incl. GST (₹)"]].concat(d.hsn.map((h) => [h.hsn || "Not set", h.rate, h.qty, h.taxable, h.cgst, h.sgst, h.total]))
    };
    pageReports.csv = csv; pageReports.range = `${d.from}_to_${d.to}`;
    pageReports.summaryRows = [["Report", `${d.from} to ${d.to}`], ["Counting", basis === "delivered" ? "Delivered orders" : "All orders except cancelled"],
      ["Sales (₹)", s.total], ["Orders", s.orders], ["Average order (₹)", s.avg_order], ["Items value (₹)", s.items], ["Delivery & fees (₹)", s.fees], ["Tips (₹)", s.tips], ["Coupon discounts (₹)", s.discounts], ["Returns", s.returns], ["Refunds (₹)", s.refunds], ["Net sales after refunds (₹)", s.net_total],
      ["Units sold", s.units], ["Customers who ordered", s.customers], ["New sign-ups", s.new_customers], ["Cancelled orders", s.cancelled_orders], ["Cancelled value (₹)", s.cancelled_total]];
    const active = PRESETS.find(([k]) => { const p = presetRange(k); return p[0] === d.from && p[1] === d.to; });
    const dl = (k) => `<button class="btn sm ghost" type="button" data-csv="${k}">⬇ CSV</button>`;
    const sec = (title, k, body, sub = "") => `<div class="panel rep"><div class="rep-head"><h3>${title}${sub ? ` <span class="muted">${sub}</span>` : ""}</h3>${dl(k)}</div>${body}</div>`;
    const tbl = (head, rows, foot) => `<div class="table-wrap"><table class="t"><thead><tr>${head.map((h, i) => `<th class="${i && !h.startsWith("!") ? "num" : ""}">${esc(h.replace(/^!/, ""))}</th>`).join("")}</tr></thead><tbody>${rows.length ? rows.join("") : `<tr><td colspan="${head.length}" class="empty-row">Nothing in this period.</td></tr>`}</tbody>${foot || ""}</table></div>`;
    return `
      <div class="page-head"><h1>Reports</h1><div class="actions"><button class="btn sm" type="button" id="csvAll">⬇ Download full report</button></div></div>
      <div class="tabs">${PRESETS.map(([k, t]) => `<a class="chip ${active && active[0] === k ? "on" : ""}" href="#/reports?${new URLSearchParams({ from: presetRange(k)[0], to: presetRange(k)[1], basis })}">${t}</a>`).join("")}</div>
      <form class="filters" id="repFilters">
        <label class="inline">From <input type="date" name="from" value="${esc(d.from)}" required></label>
        <label class="inline">To <input type="date" name="to" value="${esc(d.to)}" required></label>
        <select name="basis" aria-label="Which orders to count"><option value="placed" ${basis === "placed" ? "selected" : ""}>All orders except cancelled</option><option value="delivered" ${basis === "delivered" ? "selected" : ""}>Delivered orders only</option></select>
        <button class="btn sm" type="submit">Show</button>
      </form>
      <div class="stats">
        <div class="stat"><div class="k">Sales</div><div class="v">${rupee(s.total)}</div><div class="d">${s.orders} order${s.orders === 1 ? "" : "s"}</div></div>
        <div class="stat"><div class="k">Average order</div><div class="v">${rupee(s.avg_order)}</div><div class="d">${s.units.toLocaleString("en-IN")} items sold</div></div>
        <div class="stat"><div class="k">Customers who ordered</div><div class="v">${s.customers}</div><div class="d">${s.new_customers} new sign-up${s.new_customers === 1 ? "" : "s"}</div></div>
        <div class="stat"><div class="k">Cancelled</div><div class="v">${s.cancelled_orders}</div><div class="d">${rupee(s.cancelled_total)} not sold</div></div>
      </div>
      <div class="panel rep"><div class="rep-head"><h3>Sales by ${monthly ? "month" : "day"} <span class="muted">${esc(dayShort(d.from))} – ${esc(dayShort(d.to))}</span></h3>${dl("sales")}</div>
        ${s.orders ? salesChartHtml("chSales", timeRows, monthly) : `<p class="muted">No orders in this period.</p>`}
        <div class="rep-split"><div class="kv"><span>Items</span><b>${rupee(s.items)}</b></div><div class="kv"><span>Delivery, handling & small-cart fees</span><b>${rupee(s.fees)}</b></div><div class="kv"><span>Tips for partners</span><b>${rupee(s.tips)}</b></div><div class="kv"><span>Customers saved vs MRP</span><b>${rupee(s.savings)}</b></div><div class="kv"><span>Coupon discounts</span><b>${s.discounts ? "−" + rupee(s.discounts) : rupee(0)}</b></div><div class="kv"><span>Refunds for returns (${s.returns})</span><b>${s.refunds ? "−" + rupee(s.refunds) : rupee(0)}</b></div><div class="kv"><span><b>Net sales after refunds</b></span><b>${rupee(s.net_total)}</b></div></div>
      </div>
      <div class="two-col">
        ${sec("Best-selling products", "products", hbars(d.products.slice(0, 10).map((p) => ({ label: p.name, sub: p.size, value: p.sales, title: `${p.qty} sold in ${p.orders} order(s)` }))) +
          (d.products.length ? tableView(["Product", "Qty", "Orders", "Sales"], d.products.map((p) => [p.name + (p.size ? " · " + p.size : ""), p.qty, p.orders, rupee(p.sales)])) : ""), "by sales")}
        ${sec("Categories", "categories", tbl(["Category", "Qty", "Sales", "Share"], d.categories.map((c) => `<tr><td>${esc(c.category)}</td><td class="num">${c.qty}</td><td class="num">${rupee(c.sales)}</td><td class="num">${pct(c.sales, sumCat)}</td></tr>`)))}
      </div>
      <div class="two-col">
        ${sec("Payments", "payments", tbl(["Payment", "Orders", "Total"], d.payments.map((p) => `<tr><td>${esc(p.method)}</td><td class="num">${p.orders}</td><td class="num">${rupee(p.total)}</td></tr>`)))}
        ${sec("GST summary", "gst", tbl(["Rate", "Taxable", "CGST", "SGST", "Total"], d.gst.map((g) => `<tr><td>${g.rate}%</td><td class="num">${rupee(g.taxable)}</td><td class="num">${rupee(g.cgst)}</td><td class="num">${rupee(g.sgst)}</td><td class="num">${rupee(g.total)}</td></tr>`),
          d.gst.length ? `<tfoot><tr><th>Total</th><th class="num">${rupee(gstTot.taxable)}</th><th class="num">${rupee(gstTot.cgst)}</th><th class="num">${rupee(gstTot.sgst)}</th><th class="num">${rupee(gstTot.total)}</th></tr></tfoot>` : "") +
          `<p class="hint">Item prices include GST, worked out the same way as on invoices (coupon discounts lower the taxable value; credit notes for returns are taken off). Delivery fees and tips are not included.</p>`, "on items")}
      </div>
      ${d.returns.length ? sec("Returns", "returns", tbl(["!Return", "!Order", "!Date", "!Reason", "Refund"], d.returns.map((x) => `<tr class="click" data-ret="${x.id}"><td><b>${esc(x.number)}</b></td><td>${esc(x.order_number)}</td><td>${esc(x.date)}</td><td>${esc(x.reason)}</td><td class="num">${rupee(x.refund)}<div class="sub">${esc(x.method)}</div></td></tr>`)), "completed in this period") : ""}
      ${d.coupons.length ? sec("Coupons used", "coupons", tbl(["!Code", "Orders", "Discount", "Order value"], d.coupons.map((c) => `<tr><td><b class="code-tag">${esc(c.code)}</b></td><td class="num">${c.orders}</td><td class="num">${rupee(c.discount)}</td><td class="num">${rupee(c.total)}</td></tr>`))) : ""}
      ${sec("HSN summary", "hsn", tbl(["!HSN", "Rate", "Qty", "Taxable", "CGST", "SGST", "Total"], d.hsn.map((h) => `<tr><td>${h.hsn ? esc(h.hsn) : `<span class="muted">Not set</span>`}</td><td class="num">${h.rate}%</td><td class="num">${h.qty}</td><td class="num">${rupee(h.taxable)}</td><td class="num">${rupee(h.cgst)}</td><td class="num">${rupee(h.sgst)}</td><td class="num">${rupee(h.total)}</td></tr>`)), "for GST returns")}`;
  }
  pageReports.after = () => {
    drawCharts();
    $("#repFilters").addEventListener("submit", (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      location.hash = "#/reports?" + new URLSearchParams({ from: f.get("from"), to: f.get("to"), basis: f.get("basis") });
    });
    $$("[data-csv]").forEach((b) => b.addEventListener("click", () => downloadCsv(`${b.dataset.csv}-${pageReports.range}.csv`, pageReports.csv[b.dataset.csv])));
    $("#csvAll").addEventListener("click", () => {
      const c = pageReports.csv; let rows = [["Summary"]].concat(pageReports.summaryRows);
      [["Sales", "sales"], ["Best-selling products", "products"], ["Categories", "categories"], ["Payments", "payments"], ["GST summary", "gst"], ["Coupons used", "coupons"], ["Returns", "returns"], ["HSN summary", "hsn"]].forEach(([t, k]) => { rows = rows.concat([[], [t]], c[k]); });
      downloadCsv(`report-${pageReports.range}.csv`, rows);
    });
  };

  // ---------- customer details ----------
  async function pageCustomer(r) {
    const d = await api("GET", "admin/customers/" + r.id);
    const c = d.customer, s = d.stats;
    const open = d.orders.filter((o) => !["delivered", "cancelled"].includes(o.status)).length;
    return `
      <div class="page-head"><h1><a class="back" href="#/customers" aria-label="Back to customers">←</a> ${esc(c.name || "Customer")} ${c.blocked ? pill("cancelled", "Blocked") : ""}</h1>
        <div class="actions">
          <a class="btn sm ghost" href="tel:+91${esc(c.phone)}">📞 Call</a>
          <a class="btn sm ghost" href="https://wa.me/91${esc(c.phone)}" target="_blank" rel="noopener">WhatsApp</a>
          <button class="btn sm ${c.blocked ? "" : "ghost"}" type="button" data-block="${c.id}" data-blocked="${c.blocked ? 1 : 0}">${c.blocked ? "Unblock" : "Block"}</button>
        </div></div>
      <div class="stats">
        <div class="stat"><div class="k">Orders</div><div class="v">${s.orders}</div><div class="d">${s.delivered} delivered${s.cancelled ? ` · ${s.cancelled} cancelled` : ""}</div></div>
        <div class="stat"><div class="k">Total spent</div><div class="v">${rupee(s.spent)}</div><div class="d">on delivered orders</div></div>
        <div class="stat"><div class="k">Average order</div><div class="v">${rupee(s.avg_order)}</div><div class="d">delivered orders</div></div>
        <div class="stat"><div class="k">Open orders</div><div class="v">${open}</div><div class="d">${rupee(s.open_value)} on the way</div></div>
      </div>
      <div class="two-col">
        <div class="panel"><h3>Details</h3>
          <div class="kv"><span>Phone</span><b><a href="tel:+91${esc(c.phone)}">${esc(c.phone)}</a></b></div>
          <div class="kv"><span>Joined</span><b>${when(c.joined_at)}</b></div>
          <div class="kv"><span>Last login</span><b>${when(c.last_login_at)}</b></div>
          <div class="kv"><span>First order</span><b>${when(s.first_order_at)}</b></div>
          <div class="kv"><span>Last order</span><b>${when(s.last_order_at)}</b></div>
          <form id="custNote" style="margin-top:12px">
            <div class="field"><label for="cNote">Private note <span class="muted">(only staff see this)</span></label>
              <textarea id="cNote" name="note" rows="3" maxlength="500" placeholder="e.g. Prefers evening delivery. Ring the bell twice.">${esc(c.note)}</textarea></div>
            <button class="btn sm" type="submit">Save note</button>
          </form>
        </div>
        <div class="panel"><h3>Addresses</h3>
          ${d.addresses.length ? d.addresses.map((a) => `<div class="kv"><span><b>${esc(a.label)}</b><br><span class="muted">${esc(a.line)}${a.pincode && !a.line.includes(a.pincode) ? " · " + esc(a.pincode) : ""}</span></span>${a.has_location ? `<a class="btn sm ghost" href="https://maps.google.com/?q=${a.lat},${a.lng}" target="_blank" rel="noopener">Map</a>` : ""}</div>`).join("") : `<p class="muted">No saved addresses.</p>`}
          <h3 style="margin-top:16px">Usually buys</h3>
          ${d.top_products.length ? d.top_products.map((p) => `<div class="kv"><span>${esc(p.name)} <span class="muted">${esc(p.size)}</span></span><b>${p.times}× · ${p.qty} pcs</b></div>`).join("") : `<p class="muted">Nothing bought yet.</p>`}
        </div>
      </div>
      <div class="panel rep"><h3>Orders <span class="muted">(${d.orders.length})</span></h3>
        <div class="table-wrap"><table class="t">
          <thead><tr><th>Order</th><th class="hide-sm">Placed</th><th class="hide-sm">Delivery</th><th class="num">Total</th><th class="hide-sm">Payment</th><th>Status</th></tr></thead>
          <tbody>${d.orders.length ? d.orders.map((o) => `<tr class="click" data-order="${o.id}"><td><b>${esc(o.number)}</b></td><td class="hide-sm">${when(o.created_at)}</td><td class="hide-sm">${esc(o.slot)}</td><td class="num">${rupee(o.total)}</td><td class="hide-sm">${esc(o.payment)}${o.paid ? " · Paid" : ""}</td><td>${pill(o.status)}</td></tr>`).join("") : `<tr><td colspan="6" class="empty-row">No orders yet.</td></tr>`}</tbody>
        </table></div></div>`;
  }
  pageCustomer.after = (r) => {
    $("#custNote").addEventListener("submit", async (e) => {
      e.preventDefault();
      const btn = e.target.querySelector("button"); btn.disabled = true;
      try { await api("PATCH", "admin/customers/" + r.id, { note: $("#cNote").value }); toast("Note saved"); }
      catch (err) { toast(err.message); } finally { btn.disabled = false; }
    });
  };

  // ---------- coupons & offers ----------
  const CP_STATE = { live: ["paid", "Live"], scheduled: ["confirmed", "Starts later"], expired: ["cancelled", "Expired"], used_up: ["cancelled", "Used up"], off: ["cancelled", "Off"] };
  const shortDate = (d) => d ? new Date(d + "T00:00:00").toLocaleDateString("en-IN", { day: "numeric", month: "short", year: "numeric" }) : "";
  const validity = (x) => x.starts_on && x.ends_on ? `${shortDate(x.starts_on)} – ${shortDate(x.ends_on)}` : x.ends_on ? `Till ${shortDate(x.ends_on)}` : x.starts_on ? `From ${shortDate(x.starts_on)}` : "Always";
  async function pageCoupons() {
    const d = await api("GET", "admin/coupons");
    state.coupons = d.coupons;
    return `<div class="page-head"><h1>Coupons & offers</h1><div class="actions"><button class="btn sm" type="button" data-coupon-new>+ New coupon</button></div></div>
      <p class="muted" style="margin-top:-6px">Customers type the code at checkout, or tap a coupon from the list shown in the app. One coupon per order. Cancelled orders give the coupon back.</p>
      ${d.coupons.length ? `<div class="table-wrap"><table class="t"><thead><tr><th>Code</th><th>Offer</th><th class="hide-sm">Valid</th><th class="num">Used</th><th class="num hide-sm">Discount given</th><th>Status</th><th></th></tr></thead><tbody>
        ${d.coupons.map((c) => `<tr><td><b class="code-tag">${esc(c.code)}</b>${c.show_in_app ? "" : `<div class="sub">hidden from list</div>`}</td>
          <td><b>${esc(c.title)}</b>${c.raw_title ? `<div class="sub">${esc(c.text)}</div>` : ""}</td>
          <td class="hide-sm">${esc(validity(c))}</td>
          <td class="num">${c.used}${c.usage_limit ? ` / ${c.usage_limit}` : ""}</td>
          <td class="num hide-sm">${rupee(c.discount_given)}</td>
          <td>${pill(CP_STATE[c.state][0], CP_STATE[c.state][1])}</td>
          <td class="num"><button class="btn sm ghost" type="button" data-coupon-edit="${c.id}">Edit</button></td></tr>`).join("")}
      </tbody></table></div>` : `<div class="empty"><div class="big">🎟️</div><h2>No coupons yet</h2><p>Make one, e.g. WELCOME50 for ₹50 off a first order.</p><button class="btn" type="button" data-coupon-new>+ New coupon</button></div>`}`;
  }
  function editCoupon(c) {
    const isNew = !c;
    c = c || { code: "", raw_title: "", kind: "percent", value: 10, max_discount: 100, min_order: 199, starts_on: null, ends_on: null, usage_limit: 0, per_customer: 1, first_order_only: false, show_in_app: true, active: true, used: 0 };
    openModal(`<h2>${isNew ? "New coupon" : "Edit " + esc(c.code)}</h2>
      <form id="cpForm">
        <div class="form-grid">
          <div class="field"><label for="cpCode">Code</label><input id="cpCode" required maxlength="20" value="${esc(c.code)}" placeholder="WELCOME50" style="text-transform:uppercase" ${c.used ? "readonly" : ""}>${c.used ? `<span class="hint">Used on orders, so the code can't change.</span>` : ""}</div>
          <div class="field"><label for="cpKind">Type</label><select id="cpKind"><option value="percent">Percent off</option><option value="flat">Flat ₹ off</option><option value="free_delivery">Free delivery</option></select></div>
          <div class="field" id="cpValBox"><label for="cpVal" id="cpValLbl">Percent off</label><input id="cpVal" type="number" min="1" step="1" value="${esc(c.value)}"></div>
          <div class="field" id="cpMaxBox"><label for="cpMax">Max discount ₹ (0 = no limit)</label><input id="cpMax" type="number" min="0" step="1" value="${esc(c.max_discount)}"></div>
          <div class="field"><label for="cpMin">Minimum order ₹ (items)</label><input id="cpMin" type="number" min="0" step="1" value="${esc(c.min_order)}"></div>
          <div class="field full"><label for="cpTitle">Title shown to customers (optional)</label><input id="cpTitle" maxlength="100" value="${esc(c.raw_title)}" placeholder="e.g. Diwali special"><span class="hint" id="cpPreview"></span></div>
          <div class="field"><label for="cpFrom">Starts on (optional)</label><input id="cpFrom" type="date" value="${esc(c.starts_on || "")}"></div>
          <div class="field"><label for="cpTo">Ends on (optional)</label><input id="cpTo" type="date" value="${esc(c.ends_on || "")}"></div>
          <div class="field"><label for="cpLimit">Total uses (0 = no limit)</label><input id="cpLimit" type="number" min="0" step="1" value="${esc(c.usage_limit)}"></div>
          <div class="field"><label for="cpPer">Uses per customer (0 = no limit)</label><input id="cpPer" type="number" min="0" step="1" value="${esc(c.per_customer)}"></div>
        </div>
        <label class="switch" style="margin-bottom:10px"><input type="checkbox" id="cpFirst" ${c.first_order_only ? "checked" : ""}><i></i><span>Only for a customer's first order</span></label>
        <label class="switch" style="margin-bottom:10px"><input type="checkbox" id="cpShow" ${c.show_in_app ? "checked" : ""}><i></i><span>Show in the app's offer list (off = secret code)</span></label>
        <label class="switch" style="margin-bottom:12px"><input type="checkbox" id="cpActive" ${c.active ? "checked" : ""}><i></i><span>Coupon is on</span></label>
        <div id="cpErr"></div>
        <div class="od-actions"><button class="btn" type="submit">${isNew ? "Create coupon" : "Save"}</button>${!isNew && !c.used ? `<button class="btn ghost" type="button" id="cpDel">Delete</button>` : ""}</div>
      </form>`);
    const kind = $("#cpKind");
    kind.value = c.kind;
    const sync = () => {
      const k = kind.value;
      $("#cpValBox").hidden = k === "free_delivery";
      $("#cpMaxBox").hidden = k !== "percent";
      $("#cpValLbl").textContent = k === "percent" ? "Percent off (1–90)" : "Amount off ₹";
      $("#cpVal").max = k === "percent" ? 90 : 100000;
      const v = Number($("#cpVal").value) || 0, mx = Number($("#cpMax").value) || 0, mn = Number($("#cpMin").value) || 0;
      const txt = (k === "percent" ? `${v}% off${mx ? " up to " + rupee(mx) : ""}` : k === "flat" ? `${rupee(v)} off` : "Free delivery") + (mn ? ` on orders above ${rupee(mn)}` : "") + ($("#cpFirst").checked ? " · first order only" : "");
      $("#cpPreview").textContent = "Customers see: " + txt;
    };
    ["change", "input"].forEach((ev) => $("#cpForm").addEventListener(ev, sync));
    sync();
    $("#cpForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const k = kind.value;
      const body = { kind: k, title: $("#cpTitle").value, min_order: $("#cpMin").value || 0, max_discount: k === "percent" ? $("#cpMax").value || 0 : 0,
        starts_on: $("#cpFrom").value, ends_on: $("#cpTo").value, usage_limit: $("#cpLimit").value || 0, per_customer: $("#cpPer").value || 0,
        first_order_only: $("#cpFirst").checked, show_in_app: $("#cpShow").checked, active: $("#cpActive").checked };
      if (!c.used || isNew) body.code = $("#cpCode").value;
      if (k !== "free_delivery") body.value = $("#cpVal").value;
      try { await api(isNew ? "POST" : "PATCH", "admin/coupons" + (isNew ? "" : "/" + c.id), body); closeModal(); toast(isNew ? "Coupon created" : "Saved"); render(); }
      catch (err) { formError($("#cpErr"), err.message); }
    });
    const del = $("#cpDel");
    if (del) del.addEventListener("click", async () => { if (!confirm(`Delete coupon ${c.code}?`)) return; try { await api("DELETE", "admin/coupons/" + c.id); closeModal(); toast("Deleted"); render(); } catch (err) { formError($("#cpErr"), err.message); } });
  }

  // ---------- home banners ----------
  const BN_LINKS = [["none", "Nothing (just a picture)"], ["category", "A category"], ["product", "A product"], ["search", "Search results"], ["offers", "Offers & coupons page"]];
  function bannerTarget(b) {
    if (b.link_type === "category") { const c = (state.categories || []).find((x) => String(x.id) === b.link_value); return "Category: " + (c ? c.name : "#" + b.link_value); }
    if (b.link_type === "product") { const p = (state.products || []).find((x) => String(x.id) === b.link_value); return "Product: " + (p ? p.name : "#" + b.link_value); }
    if (b.link_type === "search") return `Search: "${b.link_value}"`;
    if (b.link_type === "offers") return "Offers page";
    return "No link";
  }
  async function pageBanners() {
    const [d] = await Promise.all([api("GET", "admin/banners"), state.products ? null : loadProducts()]);
    state.banners = d.banners;
    return `<div class="page-head"><h1>Home banners</h1><div class="actions"><button class="btn sm" type="button" data-banner-new>+ New banner</button></div></div>
      <p class="muted" style="margin-top:-6px">Banners slide across the top of the shop's home page. Best size: a wide photo, about 1200 × 500 pixels. Lower "order" numbers show first.</p>
      ${d.banners.length ? `<div class="banner-grid">${d.banners.map((b) => `
        <div class="banner-admin">
          <div class="banner-prev" style="background:${esc(b.tint)}">${b.image_url ? `<img src="${esc(b.image_url)}" alt="">` : ""}${b.title || b.subtitle ? `<div class="bn-text ${b.image_url ? "over" : ""}">${b.title ? `<b>${esc(b.title)}</b>` : ""}${b.subtitle ? `<span>${esc(b.subtitle)}</span>` : ""}</div>` : ""}${!b.image_url && !b.title ? `<span class="muted">No photo or title yet</span>` : ""}</div>
          <div class="banner-meta"><div><b>${esc(b.title || "Untitled banner")}</b><div class="sub">${esc(bannerTarget(b))} · ${esc(validity(b))} · order ${b.sort_order}</div></div>
            <div class="row-actions">${pill(CP_STATE[b.state][0], CP_STATE[b.state][1])}<button class="btn sm ghost" type="button" data-banner-edit="${b.id}">Edit</button></div></div>
        </div>`).join("")}</div>`
      : `<div class="empty"><div class="big">🖼️</div><h2>No banners yet</h2><p>Add a banner to promote an offer, a category or a product.</p><button class="btn" type="button" data-banner-new>+ New banner</button></div>`}`;
  }
  function editBanner(b) {
    const isNew = !b;
    b = b || { title: "", subtitle: "", tint: "#efeafd", link_type: "none", link_value: "", starts_on: null, ends_on: null, sort_order: 0, active: true };
    const cats = state.categories || [], prods = (state.products || []).slice().sort((x, y) => x.name.localeCompare(y.name));
    openModal(`<h2>${isNew ? "New banner" : "Edit banner"}</h2>
      <form id="bnForm">
        ${photoPicker(isNew ? null : b, b.tint).replace("Square photos look best.", "Wide photos (about 1200 × 500) look best.")}
        <div class="form-grid">
          <div class="field full"><label for="bnTitle">Title (optional, shown on the banner)</label><input id="bnTitle" maxlength="80" value="${esc(b.title)}" placeholder="e.g. Diwali dry-fruit sale"></div>
          <div class="field full"><label for="bnSub">Small text (optional)</label><input id="bnSub" maxlength="120" value="${esc(b.subtitle)}" placeholder="e.g. Up to 20% off · use code DIWALI20"></div>
          <div class="field"><label for="bnLink">When tapped, open</label><select id="bnLink">${BN_LINKS.map(([v, l]) => `<option value="${v}">${l}</option>`).join("")}</select></div>
          <div class="field" id="bnValBox"><label for="bnVal" id="bnValLbl">Choose</label>
            <select id="bnCat">${cats.map((c) => `<option value="${c.id}">${esc(c.name)}</option>`).join("")}</select>
            <select id="bnProd">${prods.map((p) => `<option value="${p.id}">${esc(p.name)}${p.size ? " · " + esc(p.size) : ""}</option>`).join("")}</select>
            <input id="bnQ" maxlength="60" placeholder="e.g. kaju"></div>
          <div class="field"><label for="bnFrom">Show from (optional)</label><input id="bnFrom" type="date" value="${esc(b.starts_on || "")}"></div>
          <div class="field"><label for="bnTo">Show until (optional)</label><input id="bnTo" type="date" value="${esc(b.ends_on || "")}"></div>
          <div class="field"><label for="bnOrder">Order</label><input id="bnOrder" type="number" step="1" min="-1000" max="1000" value="${esc(b.sort_order)}"></div>
          <div class="field"><label for="bnTint">Background colour (when there is no photo)</label><input id="bnTint" type="color" value="${esc(b.tint)}"></div>
        </div>
        <label class="switch" style="margin-bottom:12px"><input type="checkbox" id="bnActive" ${b.active ? "checked" : ""}><i></i><span>Show this banner</span></label>
        <div id="bnErr"></div>
        <div class="od-actions"><button class="btn" type="submit">${isNew ? "Create banner" : "Save"}</button>${isNew ? "" : `<button class="btn ghost" type="button" id="bnDel">Delete</button>`}</div>
      </form>`);
    const link = $("#bnLink");
    link.value = b.link_type;
    if (b.link_type === "category") $("#bnCat").value = b.link_value;
    if (b.link_type === "product") $("#bnProd").value = b.link_value;
    if (b.link_type === "search") $("#bnQ").value = b.link_value;
    const sync = () => {
      const t = link.value;
      $("#bnValBox").hidden = !["category", "product", "search"].includes(t);
      $("#bnCat").hidden = t !== "category"; $("#bnProd").hidden = t !== "product"; $("#bnQ").hidden = t !== "search";
      $("#bnValLbl").textContent = t === "category" ? "Category" : t === "product" ? "Product" : "Search for";
    };
    link.addEventListener("change", sync); sync();
    const pending = bindPhotoPicker({ id: isNew ? null : b.id, uploadPath: (id) => `admin/banners/${id}/image`, deletePath: (id) => `admin/banners/${id}/image`,
      onDone: async () => { closeModal(); await render(); editBanner(state.banners.find((x) => x.id === b.id)); }, errBox: () => $("#bnErr") });
    $("#bnForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const t = link.value;
      const body = { title: $("#bnTitle").value, subtitle: $("#bnSub").value, link_type: t, link_value: t === "category" ? $("#bnCat").value : t === "product" ? $("#bnProd").value : t === "search" ? $("#bnQ").value : "",
        starts_on: $("#bnFrom").value, ends_on: $("#bnTo").value, sort_order: $("#bnOrder").value || 0, tint: $("#bnTint").value, active: $("#bnActive").checked };
      try {
        const saved = await api(isNew ? "POST" : "PATCH", "admin/banners" + (isNew ? "" : "/" + b.id), body);
        if (isNew) await uploadPending(pending(), `admin/banners/${saved.id}/image`);
        closeModal(); toast(isNew ? "Banner created" : "Saved"); render();
      } catch (err) { formError($("#bnErr"), err.message); }
    });
    const del = $("#bnDel");
    if (del) del.addEventListener("click", async () => { if (!confirm("Delete this banner?")) return; try { await api("DELETE", "admin/banners/" + b.id); closeModal(); toast("Deleted"); render(); } catch (err) { formError($("#bnErr"), err.message); } });
  }
  document.addEventListener("click", (e) => {
    const rr = e.target.closest("[data-ret],[data-mkret]");
    if (rr) { if (rr.dataset.ret) openReturn(Number(rr.dataset.ret)); else createReturn(Number(rr.dataset.mkret)); return; }
    const t = e.target.closest("[data-coupon-new],[data-coupon-edit],[data-banner-new],[data-banner-edit]");
    if (!t) return;
    const d = t.dataset;
    if ("couponNew" in d) editCoupon(null);
    else if (d.couponEdit) editCoupon(state.coupons.find((c) => c.id === Number(d.couponEdit)));
    else if ("bannerNew" in d) editBanner(null);
    else if (d.bannerEdit) editBanner(state.banners.find((b) => b.id === Number(d.bannerEdit)));
  });

  // ---------- delivery routes (owner / manager) ----------
  async function pageRoutes(r) {
    const date = r.params.get("date") || today();
    const d = await api("GET", "admin/routes?date=" + date);
    state.routes = d.routes;
    const plus = (n) => { const x = new Date(date + "T00:00:00"); x.setDate(x.getDate() + n); return isoDate(x); };
    return `<div class="page-head"><h1>Delivery routes</h1>
        <div class="actions"><a class="btn sm ghost" href="#/routes?date=${plus(-1)}">‹</a><input type="date" id="rtDate" value="${esc(date)}"><a class="btn sm ghost" href="#/routes?date=${plus(1)}">›</a></div></div>
      <p class="muted" style="margin-top:-6px">Each partner's stops in the order to deliver: earlier time slots first, and within a slot the shortest way from the shop. Use ↑ ↓ to change it; the partner's phone shows the same order with a Google Maps route.</p>
      ${!d.has_start ? `<div class="notice warn">Set the <b>shop location</b> in <a href="#/settings">Settings</a> so routes start from the shop.</div>` : ""}
      ${d.unassigned ? `<div class="notice">${d.unassigned} order${d.unassigned > 1 ? "s" : ""} on this day ${d.unassigned > 1 ? "have" : "has"} no delivery partner yet. <a href="#/orders?status=open&date=${esc(date)}">Assign them</a>.</div>` : ""}
      ${d.routes.length ? d.routes.map((rt, ri) => `<div class="panel rep">
        <div class="rep-head"><h3>${esc(rt.partner.name)} <span class="muted">${rt.stops.length} stop${rt.stops.length === 1 ? "" : "s"}${rt.total_km ? ` · about ${rt.total_km} km` : ""}${rt.manual ? " · order set by hand" : ""}</span></h3>
          <div class="actions">${rt.manual ? `<button class="btn sm ghost" type="button" data-rt-reset="${rt.partner.id}">Back to shortest</button>` : ""}${rt.maps.length ? `<a class="btn sm ghost" href="${esc(rt.maps[0].url)}" target="_blank" rel="noopener">🧭 Google Maps</a>` : ""}</div></div>
        ${rt.stops.length ? `<div class="route-list">${rt.stops.map((st, i) => `<div class="route-row">
            <span class="stop-no">${st.stop}</span>
            <div class="rwho"><b>${esc(st.name || "Customer")}</b> · ${esc(st.number)} ${st.type === "pickup" ? pill("confirmed", "Return pickup") : pill(st.status)}
              <small>${esc(st.slot)} · ${esc(st.address)}${st.leg_km != null ? ` · ${st.leg_km} km` : st.has_pin ? "" : " · no map pin"}</small></div>
            ${st.type === "delivery" ? `<div class="mv"><button type="button" data-mv="${ri}:${i}:-1" ${i === 0 || rt.stops[i - 1].type !== "delivery" ? "disabled" : ""} aria-label="Move up">↑</button><button type="button" data-mv="${ri}:${i}:1" ${i === rt.stops.length - 1 || rt.stops[i + 1].type !== "delivery" ? "disabled" : ""} aria-label="Move down">↓</button></div>` : "<span></span>"}
          </div>`).join("")}</div>` : `<p class="muted">No deliveries for this day.</p>`}
      </div>`).join("") : `<div class="empty"><div class="big">🛵</div><h2>No delivery partners</h2><p>Add a login with the role "Delivery partner" under Staff.</p></div>`}`;
  }
  pageRoutes.after = (r) => {
    const date = r.params.get("date") || today();
    $("#rtDate").addEventListener("change", (e) => { location.hash = "#/routes?date=" + e.target.value; });
    $$("[data-mv]").forEach((b) => b.addEventListener("click", async () => {
      const [ri, i, dir] = b.dataset.mv.split(":").map(Number);
      const ids = state.routes[ri].stops.filter((s) => s.type === "delivery").map((s) => s.id);
      const at = ids.indexOf(state.routes[ri].stops[i].id);
      [ids[at], ids[at + dir]] = [ids[at + dir], ids[at]];
      try { await api("POST", "admin/routes/order", { order_ids: ids }); render(); } catch (err) { toast(err.message); }
    }));
    $$("[data-rt-reset]").forEach((b) => b.addEventListener("click", async () => {
      try { await api("POST", "admin/routes/order", { reset: true, partner_id: Number(b.dataset.rtReset), date }); toast("Back to the shortest route"); render(); } catch (err) { toast(err.message); }
    }));
  };

  // ---------- returns ----------
  const RET_PILL = { requested: "placed", approved: "confirmed", picked_up: "packed", completed: "delivered", rejected: "cancelled" };
  async function pageReturns(r) {
    const status = r.params.has("status") ? r.params.get("status") : "open";
    const d = await api("GET", "admin/returns?status=" + encodeURIComponent(status));
    state.returns = d.returns;
    if (r.id && $("#modal").hidden) setTimeout(() => openReturn(r.id), 0);
    const c = d.counts;
    const tabs = [["open", "To handle", (c.requested || 0) + (c.approved || 0) + (c.picked_up || 0)], ["requested", "New", c.requested], ["approved", "Pickup", c.approved], ["picked_up", "To receive", c.picked_up], ["completed", "Completed", c.completed], ["rejected", "Rejected", c.rejected], ["", "All"]];
    return `<div class="page-head"><h1>Returns</h1></div>
      <p class="muted" style="margin-top:-6px">Customers ask from their order page within the return window (Settings). Partners can also take items back at the door. Open an order and use <b>Create return</b> when a customer calls.</p>
      <div class="tabs">${tabs.map(([k, t, n]) => `<a class="chip ${k === status ? "on" : ""}" href="#/returns?status=${k}">${t}${n ? ` · ${n}` : ""}</a>`).join("")}</div>
      <div class="table-wrap"><table class="t">
        <thead><tr><th>Return</th><th>Customer</th><th class="hide-sm">Items</th><th class="hide-sm">Reason</th><th class="num">Refund</th><th>Status</th></tr></thead>
        <tbody>${d.returns.length ? d.returns.map((x) => `<tr class="click" data-ret="${x.id}">
          <td><b>${esc(x.number)}</b><div class="sub">${esc(x.order_number)} · ${x.kind === "door" ? "at the door" : "after delivery"} · ${when(x.created_at)}</div></td>
          <td>${esc(x.customer.name || "—")}<div class="sub">${esc(x.customer.phone)}</div></td>
          <td class="hide-sm">${x.items.map((i) => `${esc(i.name)} × ${i.qty}`).join(", ")}</td>
          <td class="hide-sm">${esc(x.reason_label)}</td>
          <td class="num">${rupee(x.refund)}</td>
          <td>${pill(RET_PILL[x.status], x.status === "completed" ? "Completed" : x.status_label)}</td></tr>`).join("") : `<tr><td colspan="6" class="empty-row">No returns here.</td></tr>`}</tbody>
      </table></div>`;
  }
  async function openReturn(id) {
    let x;
    try { x = await api("GET", "admin/returns/" + id); } catch (err) { toast(err.message); return; }
    const can = (s) => s.includes(x.status);
    openModal(`<h2>${esc(x.number)} ${pill(RET_PILL[x.status], x.status_label)}</h2>
      <div class="kv"><span>Order</span><a href="#/orders/${x.order_id}" data-close-modal>${esc(x.order_number)}</a></div>
      <div class="kv"><span>Customer</span><span>${esc(x.customer.name || "—")} · <a href="tel:+91${esc(x.customer.phone)}">${esc(x.customer.phone)}</a></span></div>
      <div class="kv"><span>Address</span><span style="text-align:right">${esc(x.customer.address)}</span></div>
      <div class="kv"><span>Type</span><span>${x.kind === "door" ? "Handed back at the door" : "After delivery"} · asked by ${esc(x.requested_by.replace(/^(admin|delivery):/, ""))}</span></div>
      <div class="kv"><span>Reason</span><span>${esc(x.reason_label)}${x.note ? " · " + esc(x.note) : ""}</span></div>
      ${x.partner ? `<div class="kv"><span>Pickup by</span><span>${esc(x.partner)}</span></div>` : ""}
      ${x.reject_reason ? `<div class="notice warn">Rejected: ${esc(x.reject_reason)}</div>` : ""}
      <h3 style="margin:14px 0 6px">Items</h3>
      ${x.items.map((i) => `<div class="ret-line"><div class="nm">${esc(i.name)} × ${i.qty}<small>${esc(i.size)} · refund ${rupee(i.amount)}${i.condition ? " · " + (i.condition === "good" ? "back to stock" : "damaged") : ""}</small></div>
        ${can(["approved", "picked_up"]) ? `<select class="ret-cond-sel" data-item="${i.item_id}" aria-label="Condition"><option value="good">Back to stock</option><option value="damaged">Damaged (not sellable)</option></select>` : ""}</div>`).join("")}
      <div class="kv" style="margin-top:8px"><b>Refund</b><b>${rupee(x.refund)}${x.status === "completed" && x.refund_method ? ` · ${esc({ cash: "Cash", upi: "UPI", adjusted: "Deducted at the door", none: "No refund" }[x.refund_method])}${x.refund_ref ? " · " + esc(x.refund_ref) : ""}` : ""}</b></div>
      <div id="rtErr"></div>
      ${can(["requested"]) ? `<div class="od-actions"><button class="btn" type="button" id="rtPickup">Approve · send partner to pick up</button><button class="btn ghost" type="button" id="rtBring">Approve · customer brings it</button><button class="btn ghost" type="button" id="rtReject">Reject</button></div>` : ""}
      ${can(["approved"]) ? `<div class="od-actions"><button class="btn ghost" type="button" id="rtPickup">${x.partner ? "Change pickup partner" : "Send partner to pick up"}</button>${x.partner ? `<button class="btn ghost" type="button" id="rtPicked">Mark picked up</button>` : ""}<button class="btn ghost" type="button" id="rtReject">Reject</button></div>` : ""}
      ${can(["approved", "picked_up"]) ? `<form id="rtDone" class="panel" style="margin-top:12px"><h3>Items received · give the refund</h3>
          <div class="form-grid">
            <div class="field"><label for="rtAmt">Refund ₹ (max ${rupee(x.max_refund)})</label><input id="rtAmt" type="number" min="0" step="0.01" value="${x.refund}"></div>
            <div class="field"><label for="rtHow">Refunded by</label><select id="rtHow">${x.kind === "door" && !x.order_paid ? `<option value="adjusted">Deducted from the bill at the door</option>` : ""}<option value="upi">UPI</option><option value="cash">Cash</option><option value="none">No refund</option></select></div>
            <div class="field full"><label for="rtRef">UPI reference (optional)</label><input id="rtRef" maxlength="40" placeholder="UTR of the refund you sent"></div>
          </div>
          <button class="btn block" type="submit">Complete return</button></form>` : ""}
      ${x.status === "completed" ? `<a class="btn ghost block" href="#/credit-note/${x.id}" data-close-modal style="margin-top:12px">🧾 GST credit note</a>` : ""}`);
    const err = (m) => formError($("#rtErr"), m);
    const act = async (path, body, msg) => { try { await api("POST", `admin/returns/${x.id}/${path}`, body); closeModal(); toast(msg); render(); } catch (e) { err(e.message); } };
    const pu = $("#rtPickup"); if (pu) pu.addEventListener("click", async () => { const pid = await pickPartner("Who picks up the items?"); if (pid) act("approve", { partner_id: pid }, "Pickup assigned"); else if (pid === 0) openReturn(x.id); });
    const br = $("#rtBring"); if (br) br.addEventListener("click", () => act("approve", { partner_id: 0 }, "Approved · customer brings it"));
    const pk = $("#rtPicked"); if (pk) pk.addEventListener("click", () => act("picked-up", {}, "Marked picked up"));
    const rj = $("#rtReject"); if (rj) rj.addEventListener("click", () => { const why = prompt("Why is this return rejected? The customer sees this."); if (why && why.trim()) act("reject", { reason: why.trim() }, "Return rejected"); });
    const dn = $("#rtDone"); if (dn) dn.addEventListener("submit", (e) => {
      e.preventDefault();
      const conditions = {}; $$(".ret-cond-sel").forEach((s) => { conditions[s.dataset.item] = s.value; });
      act("complete", { refund: $("#rtAmt").value, refund_method: $("#rtHow").value, refund_ref: $("#rtRef").value, conditions }, "Return completed");
    });
  }
  async function createReturn(orderId) {
    let d;
    try { d = await api("GET", `admin/orders/${orderId}/returnable`); } catch (err) { toast(err.message); return; }
    const lines = d.lines.map((l) => ({ ...l, max: l.returnable }));
    if (!lines.some((l) => l.max > 0)) { toast("Everything in this order has already been returned."); return; }
    openModal(`<h2>Create return</h2><p class="muted" style="margin-top:0">For a customer who called about this order. You approve and refund it on the Returns page.</p>
      ${returnPicker(lines)}<div id="retErr"></div><button class="btn block" type="button" id="retGo">Create return</button>`);
    const read = bindReturnPicker($("#modalCard"));
    $("#retGo").addEventListener("click", async (e) => {
      const b = read();
      if (!b.items.length) return formError($("#retErr"), "Tap + on the items being returned.");
      e.target.disabled = true;
      try { const x = await api("POST", `admin/orders/${orderId}/returns`, b); closeModal(); closeDrawer(); toast(`${x.number} created`); location.hash = "#/returns?status=open"; setTimeout(() => openReturn(x.id), 300); }
      catch (err) { e.target.disabled = false; formError($("#retErr"), err.message); }
    });
  }
  async function pageCreditNote(r) {
    const v = await api("GET", `admin/returns/${r.id}/credit-note`);
    const t = v.totals;
    return `<div class="invoice">
      <div class="no-print od-actions" style="margin-bottom:14px"><button class="btn" type="button" onclick="window.print()">🖨 Print / Save as PDF</button><a class="btn ghost" href="#/returns?status=completed">Back to returns</a></div>
      <div class="inv-head"><div><h1>${esc(v.company.name)}</h1><div class="muted">${esc(v.company.address || "")}</div>
        ${v.company.gstin ? `<div>GSTIN: <b>${esc(v.company.gstin)}</b></div>` : ""}${v.company.phone ? `<div>Phone: ${esc(v.company.phone)}</div>` : ""}</div>
        <div style="text-align:right"><h2>CREDIT NOTE</h2><div>Credit note no: <b>${esc(v.credit_note_no)}</b></div><div>Date: ${esc(v.date)}</div>
        <div>Against invoice: <b>${esc(v.invoice_no)}</b> (${esc(v.invoice_date)})</div><div>Return: ${esc(v.return_no)}</div></div></div>
      <div class="inv-to"><small>Customer</small><b>${esc(v.customer.name || "Customer")}</b><div>${esc(v.customer.phone)}</div><div>${esc(v.customer.address)}</div><div>Reason: ${esc(v.reason)}</div></div>
      <table class="t inv-table"><thead><tr><th>#</th><th>Item returned</th><th>HSN</th><th class="num">Qty</th><th class="num">Rate</th><th class="num">Taxable</th><th class="num">GST</th><th class="num">CGST</th><th class="num">SGST</th><th class="num">Amount</th></tr></thead>
      <tbody>${v.lines.map((l, i) => `<tr><td>${i + 1}</td><td>${esc(l.name)}<div class="sub">${esc(l.size)}</div></td><td>${esc(l.hsn || "—")}</td><td class="num">${l.qty}</td><td class="num">${rupee(l.rate)}</td><td class="num">${rupee(l.taxable)}</td><td class="num">${l.gst_rate}%</td><td class="num">${rupee(l.cgst)}</td><td class="num">${rupee(l.sgst)}</td><td class="num">${rupee(l.amount)}</td></tr>`).join("")}</tbody></table>
      <div class="inv-sum">
        <div class="kv"><span>Taxable value</span><span>${rupee(t.taxable)}</span></div>
        <div class="kv"><span>CGST</span><span>${rupee(t.cgst)}</span></div>
        <div class="kv"><span>SGST</span><span>${rupee(t.sgst)}</span></div>
        <div class="kv total"><b>Credit value</b><b>${rupee(t.goods)}</b></div>
        <div class="muted" style="margin-top:6px">Refunded ${rupee(t.refund)} · ${esc(t.refund_method)}</div>
      </div>
      <p class="muted" style="font-size:11px">Issued for goods returned against the invoice above. This is a computer-generated credit note.</p>
    </div>`;
  }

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
      if (sp.type === "str" || sp.type === "upi" || sp.type === "latlng") return `<div class="field"><label for="s_${k}">${esc(sp.label)}</label><input id="s_${k}" name="${k}" maxlength="${sp.max}" value="${esc(v)}" ${extra}></div>`;
      const step = sp.type === "money" ? "0.01" : "1";
      return `<div class="field"><label for="s_${k}">${esc(sp.label)}${sp.type === "money" ? " (₹)" : ""}</label><input id="s_${k}" name="${k}" type="number" step="${step}" min="${sp.min || 0}" max="${sp.max}" value="${esc(v)}" required ${extra}></div>`;
    };
    return `
      <div class="page-head"><h1>Settings</h1></div>
      <form id="settingsForm">
        <div class="settings-grid">
          <div class="panel"><h3>Shop</h3>
            ${field("company_name")}${field("tagline")}${field("support_phone", 'placeholder="Shown to customers for help"')}${field("support_email", 'placeholder="e.g. help@yourshop.in" type="email"')}
            ${field("company_address", 'placeholder="Shop address printed on invoices"')}${field("company_gstin", 'placeholder="e.g. 27ABCDE1234F1Z5"')}${field("invoice_note")}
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
          <div class="panel"><h3>Phone apps (Play Store & App Store)</h3>
            <div class="form-grid">${field("review_phone", 'inputmode="numeric" placeholder="e.g. 9999900001" autocomplete="off"')}${field("review_code", 'inputmode="numeric" placeholder="6 digits" autocomplete="off"')}</div>
            <p class="muted" style="margin:0 0 10px">Apple and Google reviewers cannot receive your SMS. Give them this test number and code in the store's review notes. It logs in to one test account only; never use a real customer's number.</p>
            <div class="kv" id="pushStatus"><span>App notifications</span><span class="muted">Checking…</span></div>
            <p class="muted" style="margin:6px 0 0">Policy pages for the stores: <a href="../privacy.html" target="_blank" rel="noopener">Privacy</a> · <a href="../terms.html" target="_blank" rel="noopener">Terms</a> · <a href="../delete-account.html" target="_blank" rel="noopener">Delete account</a></p>
          </div>
          <div class="panel"><h3>Routes & returns</h3>
            ${field("shop_location", 'placeholder="e.g. 18.520430, 73.856744" inputmode="decimal"')}
            <button class="btn sm ghost" type="button" id="useLoc" style="margin:-6px 0 14px">📍 Use my current location (stand in the shop)</button>
            ${field("returns_enabled")}
            ${field("return_days")}
            <p class="muted" style="margin:0">Delivery routes start from the shop location. Customers can ask for a return from their order page for this many days after delivery; you approve each one.</p>
          </div>
          <div class="panel"><h3>Payment</h3>
            ${field("cod_enabled")}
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
      </form>
      ${syncPanel()}`;
  }
  pageSettings.after = () => {
    bindSync();
    api("GET", "admin/push-status").then((p) => {
      const el = $("#pushStatus span:last-child");
      if (el) el.innerHTML = p.configured ? `${pill("paid", "Connected")} ${p.devices} phone${p.devices === 1 ? "" : "s"}` : pill("cancelled", "Not set up yet");
    }).catch(() => {});
    $("#useLoc").addEventListener("click", () => {
      if (!navigator.geolocation) return toast("This browser can't share its location.");
      navigator.geolocation.getCurrentPosition((p) => { $("#s_shop_location").value = p.coords.latitude.toFixed(6) + ", " + p.coords.longitude.toFixed(6); toast("Location filled in. Press Save settings."); },
        () => toast("Location permission was refused."), { enableHighAccuracy: true, timeout: 15000 });
    });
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

  // ---------- roles (mirrors the server) ----------
  const ROLE_STATUS = {
    owner: ["confirmed", "packed", "out_for_delivery", "delivered", "cancelled"],
    manager: ["confirmed", "packed", "out_for_delivery", "delivered", "cancelled"],
    packer: ["confirmed", "packed"],
    delivery: ["out_for_delivery", "delivered"]
  };
  const ROLE_HELP = {
    owner: "Everything, including staff and settings",
    manager: "Orders, products, customers, collections, activity",
    packer: "Accept and pack orders, picking list",
    delivery: "Only their own deliveries, on their phone"
  };

  // ---------- staff ----------
  async function pageStaff() {
    const d = await api("GET", "admin/staff");
    state.staff = d.staff;
    return `<div class="page-head"><h1>Staff</h1><div class="actions"><button class="btn sm" type="button" data-new-staff>+ Add staff</button></div></div>
      <div class="table-wrap"><table class="t">
        <thead><tr><th>Name</th><th>Role</th><th class="hide-sm">Phone · vehicle</th><th>Login</th><th></th></tr></thead>
        <tbody>${d.staff.map((a) => `<tr>
          <td><b>${esc(a.name)}</b><div class="sub">${esc(a.username)}</div></td>
          <td>${pill(a.role === "owner" ? "packed" : a.role === "delivery" ? "out_for_delivery" : "confirmed", a.role_label)}</td>
          <td class="hide-sm">${esc([a.phone, a.vehicle].filter(Boolean).join(" · ") || "—")}</td>
          <td>${a.active ? pill("paid", "Active") : pill("cancelled", "Switched off")}</td>
          <td class="num"><button class="btn sm ghost" type="button" data-edit-staff="${a.id}">Edit</button></td>
        </tr>`).join("")}</tbody></table></div>
      <div class="panel" style="margin-top:14px"><h3>What each role can do</h3>
        ${Object.entries(d.roles).map(([k, v]) => `<div class="kv"><b>${esc(v)}</b><span class="muted">${esc(ROLE_HELP[k] || "")}</span></div>`).join("")}
        <p class="muted" style="margin:10px 0 0">Delivery partners log in at this same address (<b>${esc(location.origin + location.pathname)}</b>) on their phone and only see their own deliveries.</p></div>`;
  }
  function editStaff(a) {
    const isNew = !a;
    a = a || { username: "", name: "", role: "packer", phone: "", vehicle: "", active: true };
    openModal(`<h2>${isNew ? "Add staff" : "Edit " + esc(a.name)}</h2>
      <form id="staffForm">
        <div class="form-grid">
          <div class="field"><label for="sfName">Name</label><input id="sfName" required maxlength="100" value="${esc(a.name)}"></div>
          <div class="field"><label for="sfUser">Username (for login)</label><input id="sfUser" ${isNew ? "required" : "disabled"} maxlength="60" value="${esc(a.username)}" autocomplete="off"></div>
          <div class="field"><label for="sfRole">Role</label><select id="sfRole">${["owner", "manager", "packer", "delivery"].map((r) => `<option value="${r}" ${a.role === r ? "selected" : ""}>${{ owner: "Owner", manager: "Manager", packer: "Packer", delivery: "Delivery partner" }[r]}</option>`).join("")}</select></div>
          <div class="field"><label for="sfPhone">Phone</label><input id="sfPhone" inputmode="tel" maxlength="15" value="${esc(a.phone)}"></div>
          <div class="field full"><label for="sfVeh">Vehicle (delivery partners)</label><input id="sfVeh" maxlength="60" value="${esc(a.vehicle)}" placeholder="e.g. Activa · MH12 AB 1234"></div>
          <div class="field full"><label for="sfPass">${isNew ? "Password (at least 8 characters)" : "New password (leave empty to keep)"}</label><input id="sfPass" type="password" ${isNew ? "required" : ""} minlength="8" autocomplete="new-password"></div>
        </div>
        ${isNew ? "" : `<label class="switch" style="margin-bottom:14px"><input type="checkbox" id="sfActive" ${a.active ? "checked" : ""}><i></i><span>Can log in</span></label>`}
        <div id="sfErr"></div>
        <button class="btn block" type="submit">${isNew ? "Add staff" : "Save"}</button>
      </form>`);
    $("#staffForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const body = { name: $("#sfName").value, role: $("#sfRole").value, phone: $("#sfPhone").value, vehicle: $("#sfVeh").value, password: $("#sfPass").value };
      if (isNew) body.username = $("#sfUser").value; else body.active = $("#sfActive").checked;
      try { await api(isNew ? "POST" : "PATCH", "admin/staff" + (isNew ? "" : "/" + a.id), body); closeModal(); toast("Saved"); render(); }
      catch (err) { formError($("#sfErr"), err.message); }
    });
  }

  // ---------- activity log ----------
  async function pageActivity(r) {
    const q = r.params.get("q") || "";
    const entity = r.params.get("entity") || "";
    const d = await api("GET", "admin/activity?" + new URLSearchParams({ q, entity }));
    const kinds = [["", "Everything"], ["order", "Orders"], ["product", "Products"], ["collection", "Cash"], ["staff", "Staff"], ["settings", "Settings"], ["customer", "Customers"]];
    return `<div class="page-head"><h1>Activity log</h1></div>
      <div class="tabs">${kinds.map(([k, t]) => `<a class="chip ${k === entity ? "on" : ""}" href="#/activity?entity=${k}${q ? "&q=" + encodeURIComponent(q) : ""}">${t}</a>`).join("")}</div>
      <form class="filters" id="actFilters"><input class="search-box" name="q" value="${esc(q)}" placeholder="Search: order number, product, staff name"><button class="btn sm" type="submit">Search</button></form>
      <div class="table-wrap"><table class="t"><thead><tr><th>When</th><th>Who</th><th>What</th></tr></thead>
      <tbody>${d.entries.length ? d.entries.map((x) => `<tr><td style="white-space:nowrap">${when(x.at)}</td><td>${esc(x.who)}</td><td>${esc(x.summary)}</td></tr>`).join("") : `<tr><td colspan="3" class="empty-row">Nothing yet.</td></tr>`}</tbody></table></div>`;
  }
  pageActivity.after = (r) => {
    $("#actFilters").addEventListener("submit", (e) => {
      e.preventDefault();
      location.hash = "#/activity?" + new URLSearchParams({ entity: r.params.get("entity") || "", q: new FormData(e.target).get("q").trim() });
    });
  };

  // ---------- picking list ----------
  async function pagePicking(r) {
    const date = r.params.get("date") || today();
    const slot = r.params.get("slot") || "";
    const d = await api("GET", "admin/picking?" + new URLSearchParams({ date, slot }));
    const slots = [...new Set(d.orders.map((o) => o.slot))];
    return `<div class="page-head"><h1>Picking list</h1><div class="actions"><button class="btn sm ghost no-print" type="button" onclick="window.print()">🖨 Print</button></div></div>
      <form class="filters no-print" id="pickFilters">
        <input type="date" name="date" value="${esc(date)}" aria-label="Delivery date">
        <select name="slot" aria-label="Delivery time"><option value="">All delivery times</option>${[8, 10, 12, 14, 16, 18, 20].map((h) => `<option value="${h}" ${String(h) === slot ? "selected" : ""}>${(h % 12 || 12) + (h < 12 ? " AM" : " PM")} slot</option>`).join("")}</select>
        <button class="btn sm" type="submit">Show</button>
      </form>
      <p class="muted">Everything to pack for new and accepted orders delivering on <b>${esc(date)}</b>${slot ? "" : (slots.length ? " (" + slots.map(esc).join(", ") + ")" : "")}. ${d.orders.length} order(s).</p>
      <div class="table-wrap"><table class="t"><thead><tr><th>✓</th><th>Product</th><th class="hide-sm">Code</th><th class="num">Quantity</th><th class="num">In orders</th></tr></thead>
      <tbody>${d.items.length ? d.items.map((i) => `<tr><td><span class="tickbox"></span></td><td><b>${esc(i.name)}</b><div class="sub">${esc(i.size)}</div></td><td class="hide-sm">${esc(i.sku)}</td><td class="num"><b style="font-size:16px">${i.qty}</b></td><td class="num">${i.orders}</td></tr>`).join("") : `<tr><td colspan="5" class="empty-row">Nothing to pack for this date.</td></tr>`}</tbody></table></div>
      ${d.orders.length ? `<div class="panel" style="margin-top:14px"><h3>Orders in this list</h3>${d.orders.map((o) => `<a class="kv" href="#/orders/${o.id}?status=open"><span><b>${esc(o.number)}</b> · ${esc(o.customer || "—")}</span><span>${esc(o.slot)} ${pill(o.status)}</span></a>`).join("")}</div>` : ""}`;
  }
  pagePicking.after = () => {
    $("#pickFilters").addEventListener("submit", (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      location.hash = "#/picking?" + new URLSearchParams({ date: f.get("date") || today(), slot: f.get("slot") || "" });
    });
  };

  // ---------- collections ----------
  async function pageCollections(r) {
    const date = r.params.get("date") || today();
    const d = await api("GET", "admin/collections?date=" + date);
    const row = (o, extra) => `<a class="kv" href="#/orders/${o.id}?status="><span><b>${esc(o.number)}</b> · ${esc(o.customer || o.phone)}</span><span>${rupee(o.total)}${extra ? " · " + extra : ""}</span></a>`;
    return `<div class="page-head"><h1>Collections</h1>
        <form class="filters" id="colFilters" style="margin:0"><input type="date" name="date" value="${esc(date)}" aria-label="Date"><button class="btn sm" type="submit">Show</button></form></div>
      <div class="stats">
        <div class="stat"><div class="k">Cash collected</div><div class="v">${rupee(d.totals.cash)}</div></div>
        <div class="stat"><div class="k">UPI at the door</div><div class="v">${rupee(d.totals.upi_at_door)}</div></div>
        <div class="stat"><div class="k">Paid online (UPI)</div><div class="v">${rupee(d.totals.upi_online)}</div></div>
        <div class="stat"><div class="k">UPI to verify</div><div class="v">${d.to_verify.length}</div></div>
      </div>
      <div class="panel"><h3>By delivery partner · ${esc(date)}</h3>
        ${d.partners.length ? `<div class="table-wrap" style="border:0"><table class="t"><thead><tr><th>Partner</th><th class="num">Orders</th><th class="num">Cash</th><th class="num">UPI</th><th class="num">Cash still with partner</th><th></th></tr></thead><tbody>
          ${d.partners.map((p) => `<tr><td><b>${esc(p.name)}</b><div class="sub">${esc(p.phone || "")}</div></td><td class="num">${p.orders}</td><td class="num">${rupee(p.cash)}</td><td class="num">${rupee(p.upi)}</td>
            <td class="num"><b style="color:${p.cash_to_settle > 0 ? "var(--accent)" : "var(--ok)"}">${rupee(p.cash_to_settle)}</b></td>
            <td class="num">${p.cash_to_settle > 0 && p.partner_id ? `<button class="btn sm" type="button" data-settle="${p.partner_id}" data-date="${esc(date)}" data-amt="${p.cash_to_settle}">Cash received</button>` : '<span class="muted">✓</span>'}</td></tr>`).join("")}
        </tbody></table></div>` : `<p class="muted">No deliveries collected on this date.</p>`}</div>
      <div class="two-col" style="margin-top:14px">
        <div class="panel"><h3>UPI payments to verify</h3>${d.to_verify.length ? d.to_verify.map((o) => row(o, o.ref ? "UTR " + esc(o.ref) : "no UTR yet")).join("") : `<p class="muted">Nothing to verify.</p>`}</div>
        <div class="panel"><h3>Refunds to give</h3>${d.refunds.length ? d.refunds.map((o) => row(o, o.ref ? "UTR " + esc(o.ref) : "")).join("") : `<p class="muted">No refunds due.</p>`}</div>
      </div>`;
  }
  pageCollections.after = () => {
    $("#colFilters").addEventListener("submit", (e) => { e.preventDefault(); location.hash = "#/collections?date=" + (new FormData(e.target).get("date") || today()); });
  };

  // ---------- delivery partner app ----------
  async function pageDeliveries() {
    const [d, rt] = await Promise.all([api("GET", "admin/my-deliveries"), api("GET", "admin/my-route").catch(() => null)]);
    state.myUpi = d.upi;
    state.myOrders = d.orders;
    state.myPickups = rt ? rt.pickups : [];
    const stopOf = new Map((rt ? rt.stops : []).map((st) => [st.type + st.id, st]));
    const byStop = (a, b) => ((stopOf.get("delivery" + a.id) || {}).stop || 999) - ((stopOf.get("delivery" + b.id) || {}).stop || 999);
    const open = d.orders.filter((o) => !["delivered", "cancelled"].includes(o.status)).sort(byStop);
    const done = d.orders.filter((o) => o.status === "delivered");
    const cash = done.filter((o) => o.collected_method === "cash").reduce((s, o) => s + Number(o.collected), 0);
    const upi = done.filter((o) => o.collected_method === "upi").reduce((s, o) => s + Number(o.collected), 0);
    const pickups = (rt ? rt.pickups : []).slice().sort((a, b) => ((stopOf.get("pickup" + a.id) || {}).stop || 999) - ((stopOf.get("pickup" + b.id) || {}).stop || 999));
    const badge = (st) => st ? `<span class="stop-no">${st.stop}</span>${st.leg_km != null ? `<span class="leg">${st.leg_km} km</span>` : st.has_pin ? "" : `<span class="leg">no map pin</span>`}` : "";
    const mapUrl = (lat, lng, line) => "https://www.google.com/maps/search/?api=1&query=" + (lat != null ? `${lat},${lng}` : encodeURIComponent(line));
    const card = (o) => {
      const st = stopOf.get("delivery" + o.id);
      const unpaid = o.payment_status !== "paid";
      const due = Number(o.to_collect);
      const back = (o.returns || []).filter((r) => r.kind === "door" && r.status !== "rejected");
      const toCollect = unpaid ? `<b class="collect">Collect ${rupee(due)}</b>` : `<span class="pill paid">Paid online</span>`;
      return `<div class="panel dcard">
        <div class="kv" style="border:0;padding-top:0"><span class="dstop">${o.status !== "delivered" ? badge(st) : ""}<b>${esc(o.number)}</b><span class="nowrap">· ${esc(o.slot.label.replace(/^[^,]*, /, ""))}</span></span>${pill(o.status)}</div>
        <div style="font-weight:700;font-size:16px">${esc(o.customer.name || "Customer")}</div>
        <div class="muted" style="margin:2px 0 8px">${esc(o.address.label)}, ${esc(o.address.line)}</div>
        ${o.status !== "delivered" ? (unpaid
          ? `<div class="pay-banner due">💰 <b>Payment pending</b> · collect <b>${rupee(due)}</b><small>Customer pays on delivery: cash or UPI${back.length ? ` · ${rupee(o.bill.total - due)} less for items handed back` : ""}</small></div>`
          : `<div class="pay-banner ok">✅ <b>Already paid online</b><small>Nothing to collect</small></div>`) : ""}
        ${o.note ? `<div class="notice" style="margin:0 0 8px">📝 ${esc(o.note)}</div>` : ""}
        <div class="ditems">${o.items.map((i) => `<div class="ditem"><div class="pic">${pic(i)}</div><div class="nm">${esc(i.name)}<small>${esc(i.size)}</small></div><div class="q">× ${i.qty}</div></div>`).join("")}</div>
        ${back.length ? `<div class="notice warn" style="margin:8px 0 0">↩ Handed back: ${back.map((r) => r.items.map((i) => `${esc(i.name)} × ${i.qty}`).join(", ")).join("; ")}</div>` : ""}
        <div class="kv"><span>${o.item_count} item(s)</span>${o.status === "delivered" ? `<span>${o.collected_method === "online" ? "Paid online" : esc(o.collected_method.toUpperCase()) + " " + rupee(o.collected)}</span>` : toCollect}</div>
        ${o.status !== "delivered" ? `<div class="dacts">
          <a class="btn ghost" href="tel:+91${esc(o.customer.phone)}">📞 Call</a>
          <a class="btn ghost" href="${mapUrl(o.address.lat, o.address.lng, o.address.line)}" target="_blank" rel="noopener">🗺 Map</a>
          ${o.status === "packed" || o.status === "confirmed" ? `<button class="btn" type="button" data-dstart="${o.id}" ${o.status === "confirmed" ? "disabled title=\"Not packed yet\"" : ""}>Start delivery</button>`
            : unpaid ? `<button class="btn" type="button" data-dqr="${o.id}">📱 Show UPI QR</button>`
            : `<button class="btn ok" type="button" data-ddone="${o.id}" data-paid="1" data-total="${o.bill.total}">Delivered</button>`}
        </div>
        ${o.status === "out_for_delivery" && unpaid ? `<button class="btn ok block" type="button" data-dcash="${o.id}" style="margin-top:8px">💵 Cash received ${rupee(due)} · Delivered</button>` : ""}
        ${o.status === "out_for_delivery" ? `<div class="dacts small"><button class="btn sm ghost" type="button" data-dret="${o.id}">↩ Items handed back</button><button class="btn sm ghost" type="button" data-drefuse="${o.id}">✖ Customer refused</button></div>` : ""}` : ""}
      </div>`;
    };
    const pickupCard = (r) => {
      const st = stopOf.get("pickup" + r.id);
      return `<div class="panel dcard pickup">
        <div class="kv" style="border:0;padding-top:0"><span class="dstop">${badge(st)}<b>${esc(r.number)}</b> · Return pickup</span>${pill("confirmed", "Pickup")}</div>
        <div style="font-weight:700;font-size:16px">${esc(r.customer.name || "Customer")}</div>
        <div class="muted" style="margin:2px 0 8px">${esc(r.customer.address)}</div>
        <div class="notice" style="margin:0 0 8px">Reason: ${esc(r.reason_label)}${r.note ? " · " + esc(r.note) : ""}</div>
        <div class="ditems">${r.items.map((i) => `<div class="ditem"><div class="pic">${pic(i)}</div><div class="nm">${esc(i.name)}<small>${esc(i.size)}</small></div><div class="q">× ${i.qty}</div></div>`).join("")}</div>
        <p class="muted" style="font-size:13px;margin:8px 0 0">Collect these items and bring them to the shop. The shop gives the refund.</p>
        <div class="dacts">
          <a class="btn ghost" href="tel:+91${esc(r.customer.phone)}">📞 Call</a>
          <a class="btn ghost" href="${mapUrl(null, null, r.customer.address)}" target="_blank" rel="noopener">🗺 Map</a>
          <button class="btn ok" type="button" data-dpick="${r.id}">✅ Picked up</button>
        </div></div>`;
    };
    const km = rt ? rt.stops.filter((st) => st.status !== "delivered").reduce((s, st) => s + (st.leg_km || 0), 0) : 0;
    const noPin = rt ? rt.stops.filter((st) => !st.has_pin).length : 0;
    const routePanel = rt && rt.stops.length ? `<div class="panel route-panel">
        <div class="kv" style="border:0;padding:0 0 8px"><b>Your route · ${rt.stops.length} stop${rt.stops.length > 1 ? "s" : ""}${km ? ` · about ${Math.round(km * 10) / 10} km` : ""}</b><span class="muted" style="font-size:12px">shortest first</span></div>
        <div class="route-btns">${rt.maps.map((m) => `<a class="btn block" href="${esc(m.url)}" target="_blank" rel="noopener">🧭 Open ${esc(m.label.toLowerCase())} in Google Maps</a>`).join("")}</div>
        ${!rt.has_start ? `<p class="muted" style="font-size:12px;margin:8px 0 0">Tip: ask the owner to set the shop location in Settings for a better route.</p>` : ""}
        ${noPin ? `<p class="muted" style="font-size:12px;margin:6px 0 0">${noPin} stop${noPin > 1 ? "s have" : " has"} no map pin; they are at the end. Use the address or call the customer.</p>` : ""}
      </div>` : "";
    return `<div class="page-head"><h1>My deliveries</h1><button class="btn sm ghost" type="button" onclick="location.reload()">↻</button></div>
      <div class="stats" style="grid-template-columns:repeat(3,1fr)">
        <div class="stat"><div class="k">To deliver</div><div class="v">${open.length}</div></div>
        <div class="stat"><div class="k">Cash today</div><div class="v">${rupee(cash)}</div></div>
        <div class="stat"><div class="k">UPI today</div><div class="v">${rupee(upi)}</div></div>
      </div>
      ${routePanel}
      ${open.length ? open.map(card).join("") : `<div class="empty"><div class="big">🛵</div><h2>No deliveries right now</h2><p>New deliveries appear here when the shop assigns them to you.</p></div>`}
      ${pickups.length ? `<h3 style="margin:18px 0 10px">Return pickups</h3>${pickups.map(pickupCard).join("")}` : ""}
      ${done.length ? `<h3 style="margin:18px 0 10px">Delivered today</h3>${done.map(card).join("")}` : ""}`;
  }

  const REASONS = { damaged: "Damaged or leaking", wrong_item: "Wrong item sent", quality: "Expired or bad quality", not_needed: "Not needed any more", other: "Other" };
  // Pick items and quantities to give back (used at the door and by the shop).
  function returnPicker(lines) {
    return `<div class="ret-lines">${lines.map((l) => `<div class="ret-line" data-line="${l.line_id}" data-max="${l.max}">
        <div class="nm">${esc(l.name)}<small>${esc(l.size || "")} · ${rupee(l.price)} each${l.max < l.qty ? ` · ${l.qty - l.max} already returned` : ""}</small></div>
        <div class="stepper"><button type="button" data-rq="-1" aria-label="One less">−</button><span>0</span><button type="button" data-rq="1" aria-label="One more" ${l.max ? "" : "disabled"}>+</button></div></div>`).join("")}</div>
      <div class="field"><label for="retReason">Reason</label><select id="retReason">${Object.entries(REASONS).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join("")}</select></div>
      <div class="field"><label for="retNote">Note (optional)</label><input id="retNote" maxlength="300" placeholder="e.g. Oil pouch leaking"></div>`;
  }
  function bindReturnPicker(root) {
    root.querySelectorAll(".ret-line").forEach((row) => row.querySelectorAll("[data-rq]").forEach((b) => b.addEventListener("click", () => {
      const sp = row.querySelector("span"); const max = Number(row.dataset.max);
      sp.textContent = Math.max(0, Math.min(max, Number(sp.textContent) + Number(b.dataset.rq)));
    })));
    return () => ({
      items: Array.from(root.querySelectorAll(".ret-line")).map((row) => ({ line_id: Number(row.dataset.line), qty: Number(row.querySelector("span").textContent) })).filter((x) => x.qty > 0),
      reason: $("#retReason").value, note: $("#retNote").value
    });
  }
  function doorReturn(o) {
    const lines = o.items.map((i) => {
      const back = (o.returns || []).filter((r) => r.status !== "rejected").flatMap((r) => r.items).filter((x) => x.line_id === i.line_id).reduce((s, x) => s + x.qty, 0);
      return { line_id: i.line_id, name: i.name, size: i.size, price: i.price, qty: i.qty, max: i.qty - back };
    });
    openModal(`<h2>Items handed back</h2><p class="muted" style="margin-top:0">Choose what the customer is giving back now. Their bill goes down by that amount; bring the items to the shop.</p>
      ${returnPicker(lines)}<div id="retErr"></div>
      <button class="btn block" type="button" id="retGo">Take these back</button>`);
    const read = bindReturnPicker($("#modalCard"));
    $("#retGo").addEventListener("click", async (e) => {
      const b = read();
      if (!b.items.length) return formError($("#retErr"), "Tap + on the items the customer is giving back.");
      e.target.disabled = true;
      try { const r = await api("POST", `admin/my-deliveries/${o.id}/door-return`, b); closeModal(); toast(`Taken back. Now collect ${rupee(r.to_collect)}`); render(); }
      catch (err) { e.target.disabled = false; formError($("#retErr"), err.message); }
    });
  }
  function refuseOrder(o) {
    const why = ["Customer refused the order", "Nobody at home / not answering", "Wrong address", "Customer asked to cancel"];
    openModal(`<h2>Customer refused ${esc(o.number)}?</h2><p class="muted" style="margin-top:0">The whole order is cancelled and its items go back into stock. Bring everything back to the shop.</p>
      <div class="field"><label for="rfWhy">Reason</label><select id="rfWhy">${why.map((w) => `<option>${esc(w)}</option>`).join("")}</select></div>
      <div id="rfErr"></div><button class="btn block" type="button" id="rfGo">Cancel order · bring items back</button>`);
    $("#rfGo").addEventListener("click", async (e) => {
      e.target.disabled = true;
      try { await api("POST", `admin/my-deliveries/${o.id}/refused`, { reason: $("#rfWhy").value }); closeModal(); toast("Order cancelled"); render(); }
      catch (err) { e.target.disabled = false; formError($("#rfErr"), err.message); }
    });
  }

  // UPI QR at the door: the company UPI with the exact amount.
  function showDoorQr(o) {
    const u = state.myUpi;
    if (!u) {
      openModal(`<h2>No UPI ID set</h2><p class="muted">Ask the shop owner to add the company UPI ID in Settings → Payment. Until then, collect cash.</p><button class="btn block" type="button" data-close-modal>OK</button>`);
      return;
    }
    const enc = (v) => encodeURIComponent(v).replace(/%40/g, "@");
    const link = `upi://pay?pa=${enc(u.id)}&pn=${enc(u.name)}&am=${Number(o.to_collect).toFixed(2)}&cu=INR&tn=${enc("Order " + o.number)}`;
    let svg = "";
    try { const q = qrcode(0, "M"); q.addData(link); q.make(); svg = q.createSvgTag({ cellSize: 6, margin: 3, scalable: true }); } catch (e) { svg = ""; }
    openModal(`<div class="door-qr">
      <h2 style="padding:0">Scan to pay ${rupee(o.to_collect)}</h2>
      <div class="muted">Order ${esc(o.number)} · ${esc(o.customer.name || "")}</div>
      <div class="qr-box">${svg}</div>
      <div><b>${esc(u.name)}</b><div class="muted" style="font-family:ui-monospace,monospace">${esc(u.id)}</div></div>
      <p class="muted" style="font-size:13px">Ask the customer to scan with any UPI app. Wait until they show you the "Payment successful" screen.</p>
      <button class="btn ok block" type="button" data-dpaid="${o.id}">✅ Payment received by UPI · Delivered</button>
      <button class="btn ghost block" type="button" data-close-modal style="margin-top:8px">Back</button></div>`);
  }
  function finishDelivery(id, collected) {
    return api("POST", `admin/my-deliveries/${id}/delivered`, collected ? { collected } : {})
      .then(() => { closeModal(); toast("Marked delivered ✓"); render(); })
      .catch((err) => toast(err.message));
  }

  // ---------- my profile (every staff login) ----------
  const ADMIN_THEMES = [["light", "☀️ Light"], ["dark", "🌙 Dark"], ["system", "📱 Same as phone"]];
  function adminTheme() { try { return JSON.parse(localStorage.getItem("ptc.adminTheme")) || "system"; } catch (e) { return "system"; } }
  function setAdminTheme(t) {
    try { localStorage.setItem("ptc.adminTheme", JSON.stringify(t)); } catch (e) { /* storage unavailable */ }
    document.documentElement.setAttribute("data-theme", t);
  }
  async function pageMe() {
    const a = state.admin;
    const t = adminTheme();
    return `<div class="page-head"><h1>My profile</h1></div>
      <div class="stack" style="max-width:560px">
        <div class="panel profile-card">
          <div class="profile-head" style="margin-bottom:10px"><div class="avatar">${esc((a.name || "?").split(/\s+/).slice(0, 2).map((w) => w[0]).join("").toUpperCase())}</div>
            <div><b style="font-size:18px">${esc(a.name)}</b><div class="muted">${esc(a.role_label || a.role)}</div></div></div>
          <div class="kv"><span>Username</span><b>${esc(a.username)}</b></div>
          ${a.phone ? `<div class="kv"><span>Phone</span><b>${esc(a.phone)}</b></div>` : ""}
          ${a.vehicle ? `<div class="kv"><span>Vehicle</span><b>${esc(a.vehicle)}</b></div>` : ""}
          <p class="muted" style="margin:10px 0 0;font-size:13px">To change your name, phone or vehicle, ask the shop owner.</p>
        </div>
        <div class="panel"><h3>Theme</h3>
          <div class="theme-pick">${ADMIN_THEMES.map(([v, l]) => `<button type="button" class="${v === t ? "on" : ""}" data-admin-theme="${v}">${l}</button>`).join("")}</div>
        </div>
        <form class="panel" id="mePw"><h3>Change password</h3>
          <div class="field"><label for="meCur">Current password</label><input id="meCur" type="password" required autocomplete="current-password"></div>
          <div class="field"><label for="meNew">New password (at least 8 characters)</label><input id="meNew" type="password" required minlength="8" autocomplete="new-password"></div>
          <div id="meErr"></div><button class="btn" type="submit">Change password</button>
        </form>
        <button class="btn ghost block" type="button" id="meLogout">Log out</button>
      </div>`;
  }
  pageMe.after = () => {
    $("#mePw").addEventListener("submit", async (e) => {
      e.preventDefault();
      try { await api("POST", "admin/password", { current: $("#meCur").value, new: $("#meNew").value }); e.target.reset(); formError($("#meErr"), ""); toast("Password changed"); }
      catch (err) { formError($("#meErr"), err.message); }
    });
    $("#meLogout").addEventListener("click", () => $("#logoutBtn").click());
  };

  // ---------- GST invoice (printable) ----------
  async function pageInvoice(r) {
    const v = await api("GET", `admin/orders/${r.id}/invoice`);
    const t = v.totals;
    const extra = [["Delivery charge", t.delivery], ["Handling charge", t.handling], ["Small cart charge", t.small_cart], ["Tip for delivery partner", t.tip]].filter((x) => Number(x[1]) > 0);
    const disc = Number(t.goods_discount) > 0;
    return `<div class="invoice">
      <div class="no-print od-actions" style="margin-bottom:14px"><button class="btn" type="button" onclick="window.print()">🖨 Print / Save as PDF</button><a class="btn ghost" href="#/orders/${r.id}">Back to order</a></div>
      <div class="inv-head"><div><h1>${esc(v.company.name)}</h1><div class="muted">${esc(v.company.address || "")}</div>
        ${v.company.gstin ? `<div>GSTIN: <b>${esc(v.company.gstin)}</b></div>` : ""}${v.company.phone ? `<div>Phone: ${esc(v.company.phone)}</div>` : ""}</div>
        <div style="text-align:right"><h2>TAX INVOICE</h2><div>Invoice no: <b>${esc(v.invoice_no)}</b></div><div>Date: ${esc(v.date)}</div>${v.status === "cancelled" ? '<div class="pill cancelled">CANCELLED</div>' : ""}</div></div>
      <div class="inv-to"><small>Bill to</small><b>${esc(v.customer.name || "Customer")}</b><div>${esc(v.customer.phone)}</div><div>${esc(v.customer.address)}</div></div>
      <table class="t inv-table"><thead><tr><th>#</th><th>Item</th><th>HSN</th><th class="num">Qty</th><th class="num">Rate</th>${disc ? `<th class="num">Disc.</th>` : ""}<th class="num">Taxable</th><th class="num">GST</th><th class="num">CGST</th><th class="num">SGST</th><th class="num">Amount</th></tr></thead>
      <tbody>${v.lines.map((l, i) => `<tr><td>${i + 1}</td><td>${esc(l.name)}<div class="sub">${esc(l.size)}</div></td><td>${esc(l.hsn || "—")}</td><td class="num">${l.qty}</td><td class="num">${rupee(l.rate)}</td>${disc ? `<td class="num">${Number(l.discount) ? "−" + rupee(l.discount) : "—"}</td>` : ""}<td class="num">${rupee(l.taxable)}</td><td class="num">${l.gst_rate}%</td><td class="num">${rupee(l.cgst)}</td><td class="num">${rupee(l.sgst)}</td><td class="num">${rupee(l.amount)}</td></tr>`).join("")}</tbody></table>
      <div class="inv-sum">
        <div class="kv"><span>Taxable value</span><span>${rupee(t.taxable)}</span></div>
        <div class="kv"><span>CGST</span><span>${rupee(t.cgst)}</span></div>
        <div class="kv"><span>SGST</span><span>${rupee(t.sgst)}</span></div>
        <div class="kv"><span>Items total (incl. GST${disc ? ", before coupon" : ""})</span><span>${rupee(t.items)}</span></div>
        ${extra.map(([k, a]) => `<div class="kv"><span>${k}</span><span>${rupee(a)}</span></div>`).join("")}
        ${Number(t.discount) > 0 ? `<div class="kv"><span>Coupon ${esc(t.coupon)}${t.coupon_kind === "free_delivery" ? " (free delivery)" : ""}</span><span>−${rupee(t.discount)}</span></div>` : ""}
        <div class="kv total"><b>Total</b><b>${rupee(t.total)}</b></div>
        <div class="muted" style="margin-top:6px">${esc(v.payment)}</div>
      </div>
      ${v.note ? `<p class="inv-note">${esc(v.note)}</p>` : ""}
      <p class="muted" style="font-size:11px">Prices include GST. This is a computer-generated invoice.</p>
    </div>`;
  }

  // ---------- stock register ----------
  async function pageStock(r) {
    const tab = r.params.get("tab") || "levels";
    const q = (r.params.get("q") || "").toLowerCase();
    const d = await api("GET", "admin/stock");
    state.stock = d.products;
    const tabs = `<div class="tabs"><a class="chip ${tab === "levels" ? "on" : ""}" href="#/stock">Stock levels</a><a class="chip ${tab === "history" ? "on" : ""}" href="#/stock?tab=history">History</a></div>`;
    const head = `<div class="page-head"><h1>Stock</h1></div>
      <div class="stats" style="grid-template-columns:repeat(3,1fr)">
        <div class="stat"><div class="k">Stock value (at selling price)</div><div class="v">${rupee(d.total_value)}</div></div>
        <div class="stat"><div class="k">Products</div><div class="v">${d.products.length}</div></div>
        <div class="stat"><div class="k">Low stock (5 or fewer)</div><div class="v" style="color:${d.low ? "var(--accent)" : "inherit"}">${d.low}</div></div>
      </div>${tabs}`;
    if (tab === "history") {
      const reason = r.params.get("reason") || "";
      const from = r.params.get("from") || "";
      const to = r.params.get("to") || "";
      const pid = r.params.get("product") || "";
      const mv = await api("GET", "admin/stock/moves?" + new URLSearchParams({ reason, from, to, product_id: pid }));
      return head + `<form class="filters" id="mvFilters">
          <select name="reason" aria-label="Type"><option value="">All changes</option>${Object.entries(d.reasons).map(([k, v]) => `<option value="${k}" ${k === reason ? "selected" : ""}>${esc(v)}</option>`).join("")}</select>
          <select name="product" aria-label="Product"><option value="">All products</option>${d.products.map((p) => `<option value="${p.id}" ${String(p.id) === pid ? "selected" : ""}>${esc(p.name)} ${esc(p.size)}</option>`).join("")}</select>
          <input type="date" name="from" value="${esc(from)}" aria-label="From"><input type="date" name="to" value="${esc(to)}" aria-label="To">
          <button class="btn sm" type="submit">Show</button></form>
        <div class="table-wrap"><table class="t"><thead><tr><th>When</th><th>Product</th><th>Change</th><th class="num">Qty</th><th class="num">Stock after</th><th class="hide-sm">Ref · note</th><th class="hide-sm">By</th></tr></thead>
        <tbody>${mv.moves.length ? mv.moves.map((m) => `<tr><td style="white-space:nowrap">${when(m.at)}</td><td><b>${esc(m.name)}</b><div class="sub">${esc(m.size)}</div></td><td>${esc(m.reason_label)}</td>
          <td class="num"><b style="color:${m.change < 0 ? "var(--accent)" : "var(--ok)"}">${m.change > 0 ? "+" : ""}${m.change}</b></td><td class="num">${m.balance}</td>
          <td class="hide-sm">${esc([m.ref, m.note].filter(Boolean).join(" · ") || "—")}</td><td class="hide-sm">${esc(m.who)}</td></tr>`).join("") : `<tr><td colspan="7" class="empty-row">No stock changes found.</td></tr>`}</tbody></table></div>`;
    }
    const list = d.products.filter((p) => !q || (p.name + " " + p.sku).toLowerCase().includes(q));
    return head + `<form class="filters" id="stFilters"><input class="search-box" name="q" value="${esc(r.params.get("q") || "")}" placeholder="Search product"><button class="btn sm" type="submit">Search</button></form>
      <div class="table-wrap"><table class="t"><thead><tr><th>Product</th><th class="num">In stock</th><th class="num hide-sm">Value</th><th></th></tr></thead>
      <tbody>${list.map((p) => `<tr><td><b>${esc(p.name)}</b><div class="sub">${esc([p.size, p.sku].filter(Boolean).join(" · "))}${p.active ? "" : " · hidden"}</div></td>
        <td class="num"><b style="font-size:16px;color:${p.stock <= 5 ? "var(--accent)" : "inherit"}">${p.stock}</b></td><td class="num hide-sm">${rupee(p.value)}</td>
        <td class="num"><div class="od-actions" style="justify-content:flex-end">
          <button class="btn sm" type="button" data-stk="purchase" data-pid="${p.id}">+ Receive</button>
          <button class="btn sm ghost" type="button" data-stk="damage" data-pid="${p.id}">− Damage</button>
          <button class="btn sm ghost hide-sm" type="button" data-stk="count" data-pid="${p.id}">Count</button>
          <a class="btn sm ghost hide-sm" href="#/stock?tab=history&product=${p.id}">History</a></div></td></tr>`).join("")}</tbody></table></div>`;
  }
  pageStock.after = (r) => {
    const f1 = $("#stFilters");
    if (f1) f1.addEventListener("submit", (e) => { e.preventDefault(); location.hash = "#/stock?q=" + encodeURIComponent(new FormData(e.target).get("q").trim()); });
    const f2 = $("#mvFilters");
    if (f2) f2.addEventListener("submit", (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      location.hash = "#/stock?" + new URLSearchParams({ tab: "history", reason: f.get("reason"), product: f.get("product"), from: f.get("from"), to: f.get("to") });
    });
  };
  function stockEntry(reason, pid) {
    const p = (state.stock || []).find((x) => x.id === pid);
    if (!p) return;
    const titles = { purchase: "Receive stock", damage: "Damage / loss", count: "Stock count", return: "Customer return" };
    const qLabel = { purchase: "Quantity received", damage: "Quantity damaged or lost", count: "Exact quantity on the shelf now", return: "Quantity returned" };
    openModal(`<h2>${titles[reason]}</h2>
      <p class="muted" style="margin-top:0"><b>${esc(p.name)}</b> ${esc(p.size)} · now <b>${p.stock}</b> in stock</p>
      <form id="stkForm">
        <div class="field"><label for="skQty">${qLabel[reason]}</label><input id="skQty" type="number" min="0" step="1" required inputmode="numeric" ${reason === "count" ? `value="${p.stock}"` : ""}></div>
        ${reason === "purchase" ? `<div class="field"><label for="skRef">Supplier invoice / bill no. (optional)</label><input id="skRef" maxlength="40"></div>` : ""}
        <div class="field"><label for="skNote">Note (optional)</label><input id="skNote" maxlength="200" placeholder="${reason === "damage" ? "e.g. Torn bags, expired" : ""}"></div>
        <div id="skErr"></div><button class="btn block" type="submit">Save</button>
      </form>`);
    $("#stkForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      try {
        const res = await api("POST", "admin/stock", { product_id: pid, reason, qty: Number($("#skQty").value), ref: $("#skRef") ? $("#skRef").value : "", note: $("#skNote").value });
        closeModal(); toast(`${p.name}: now ${res.stock} in stock`); render();
      } catch (err) { formError($("#skErr"), err.message); }
    });
  }

  // ---------- brands & units ----------
  async function pageBrands() {
    const d = await api("GET", "admin/brands");
    state.brands = d.brands;
    return `<div class="page-head"><h1>Brands & units</h1></div>
      <div class="two-col">
        <div class="panel"><h3>Brands</h3>
          <form class="filters" id="brandAdd" style="margin-bottom:10px"><input class="search-box" name="name" maxlength="80" placeholder="New brand, e.g. Fortune" required><button class="btn sm" type="submit">Add</button></form>
          ${d.brands.length ? d.brands.map((b) => `<div class="kv"><span><b>${esc(b.name)}</b> <span class="muted">· ${b.products} product(s)</span></span>
            <span class="od-actions"><button class="btn sm ghost" type="button" data-brand-rename="${b.id}">Rename</button>${b.products ? "" : `<button class="btn sm ghost" type="button" data-brand-del="${b.id}">Delete</button>`}</span></div>`).join("") : `<p class="muted">No brands yet.</p>`}
          <p class="muted" style="margin:10px 0 0;font-size:13px">Renaming a brand also renames it on all its products.</p></div>
        <div class="panel"><h3>Units</h3>
          <form class="filters" id="unitAdd" style="margin-bottom:10px"><input name="code" maxlength="10" placeholder="e.g. dozen" required style="width:120px"><input class="search-box" name="name" maxlength="40" placeholder="Name (optional)"><button class="btn sm" type="submit">Add</button></form>
          ${d.units.map((u) => `<div class="kv"><span><b>${esc(u.code)}</b> <span class="muted">· ${esc(u.name)}</span></span><button class="btn sm ghost" type="button" data-unit-del="${u.id}">Remove</button></div>`).join("")}
          <p class="muted" style="margin:10px 0 0;font-size:13px">Units are offered for the pack size in the product form, e.g. 500 g, 1 kg, 6 pcs.</p></div>
      </div>`;
  }
  pageBrands.after = () => {
    $("#brandAdd").addEventListener("submit", async (e) => { e.preventDefault(); try { await api("POST", "admin/brands", { name: new FormData(e.target).get("name") }); toast("Brand added"); render(); } catch (err) { toast(err.message); } });
    $("#unitAdd").addEventListener("submit", async (e) => { e.preventDefault(); const f = new FormData(e.target); try { await api("POST", "admin/units", { code: f.get("code"), name: f.get("name") }); toast("Unit added"); render(); } catch (err) { toast(err.message); } });
  };

  // ---------- delivery areas ----------
  async function pageAreas() {
    const d = await api("GET", "admin/areas");
    state.areas = d.areas;
    return `<div class="page-head"><h1>Delivery areas</h1><div class="actions"><button class="btn sm" type="button" data-area-new>+ Add area</button></div></div>
      <div class="panel" style="margin-bottom:14px"><label class="switch"><input type="checkbox" id="areasOn" ${d.enabled ? "checked" : ""}><i></i><span>${d.enabled ? "Delivering only to the PIN codes below" : "Delivering everywhere (areas switched off)"}</span></label>
        <p class="muted" style="margin:8px 0 0">When this is on, customers must enter a PIN code with their address, and orders from other PIN codes are refused politely. An area can have its own delivery charge and minimum order; otherwise the normal ones from Settings apply.</p></div>
      ${d.areas.length ? `<div class="table-wrap"><table class="t"><thead><tr><th>Area</th><th>PIN codes</th><th class="num">Delivery charge</th><th class="num">Min. order</th><th>Status</th><th></th></tr></thead><tbody>
        ${d.areas.map((a) => `<tr><td><b>${esc(a.name)}</b></td><td style="max-width:320px">${a.pincodes.map(esc).join(", ")}</td>
          <td class="num">${a.delivery_fee !== null ? rupee(a.delivery_fee) : '<span class="muted">normal</span>'}</td><td class="num">${a.min_order !== null ? rupee(a.min_order) : '<span class="muted">normal</span>'}</td>
          <td>${a.active ? pill("paid", "On") : pill("cancelled", "Off")}</td><td class="num"><button class="btn sm ghost" type="button" data-area-edit="${a.id}">Edit</button></td></tr>`).join("")}
      </tbody></table></div>` : `<div class="empty"><div class="big">📍</div><h2>No delivery areas yet</h2><p>Add an area with the PIN codes you deliver to.</p></div>`}`;
  }
  pageAreas.after = () => {
    $("#areasOn").addEventListener("change", async (e) => {
      if (e.target.checked && !state.areas.length) { e.target.checked = false; toast("Add an area first"); return; }
      try { await api("PUT", "admin/settings", { areas_enabled: e.target.checked }); toast(e.target.checked ? "Delivering only to your areas" : "Delivering everywhere"); render(); }
      catch (err) { e.target.checked = !e.target.checked; toast(err.message); }
    });
  };
  function editArea(a) {
    const isNew = !a;
    a = a || { name: "", pincodes: [], delivery_fee: null, min_order: null, active: true };
    openModal(`<h2>${isNew ? "Add delivery area" : "Edit " + esc(a.name)}</h2>
      <form id="areaForm">
        <div class="field"><label for="arName">Area name</label><input id="arName" required maxlength="80" value="${esc(a.name)}" placeholder="e.g. Pune City"></div>
        <div class="field"><label for="arPins">PIN codes (separate with commas or spaces)</label><textarea id="arPins" rows="3" required placeholder="411001, 411002, 411003">${esc(a.pincodes.join(", "))}</textarea></div>
        <div class="form-grid">
          <div class="field"><label for="arFee">Delivery charge ₹ (empty = normal)</label><input id="arFee" type="number" min="0" step="0.01" value="${a.delivery_fee ?? ""}"></div>
          <div class="field"><label for="arMin">Minimum order ₹ (empty = normal)</label><input id="arMin" type="number" min="0" step="0.01" value="${a.min_order ?? ""}"></div>
        </div>
        ${isNew ? "" : `<label class="switch" style="margin-bottom:12px"><input type="checkbox" id="arActive" ${a.active ? "checked" : ""}><i></i><span>Delivering to this area</span></label>`}
        <div id="arErr"></div>
        <div class="od-actions"><button class="btn" type="submit">${isNew ? "Add area" : "Save"}</button>${isNew ? "" : `<button class="btn ghost" type="button" id="arDel">Delete</button>`}</div>
      </form>`);
    $("#areaForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const body = { name: $("#arName").value, pincodes: $("#arPins").value, delivery_fee: $("#arFee").value, min_order: $("#arMin").value };
      if (!isNew) body.active = $("#arActive").checked;
      try { await api(isNew ? "POST" : "PATCH", "admin/areas" + (isNew ? "" : "/" + a.id), body); closeModal(); toast("Saved"); render(); }
      catch (err) { formError($("#arErr"), err.message); }
    });
    const del = $("#arDel");
    if (del) del.addEventListener("click", async () => { if (!confirm(`Delete "${a.name}"?`)) return; try { await api("DELETE", "admin/areas/" + a.id); closeModal(); toast("Deleted"); render(); } catch (err) { formError($("#arErr"), err.message); } });
  }

  // ---------- SADMS re-sync (Settings) ----------
  const SYNC_FIELDS = [["stock", "Stock", true], ["hsn", "HSN code", true], ["gst_rate", "GST rate", true], ["price", "Selling price", false], ["mrp", "MRP", false],
    ["name", "Name", false], ["size", "Pack size", false], ["brand", "Brand", false], ["note", "Note", false], ["category", "Category", false]];
  function syncPanel() {
    return `<div class="panel" id="syncPanel" style="max-width:820px;margin-top:20px"><h3>Re-sync from SADMS</h3>
      <p class="muted" style="margin-top:0">Brings new SADMS products (with photos) into the shop and updates the fields you tick. Products that are missing a photo get the SADMS photo. Nothing is removed, and SADMS itself is only read.</p>
      <div class="sync-fields">${SYNC_FIELDS.map(([k, l, on]) => `<label class="switch"><input type="checkbox" name="sf" value="${k}" ${on ? "checked" : ""}><i></i><span>${l}</span></label>`).join("")}</div>
      <p class="muted" style="font-size:13px"><b>Stock</b> sets the shop's stock to the SADMS stock (right when the shop and SADMS share one godown; it replaces stock received here). Tick <b>Selling price</b> or <b>MRP</b> only if the shop should use SADMS prices; that overwrites prices changed here.</p>
      <div class="od-actions"><button class="btn ghost" type="button" id="syncPreview">1. Preview changes</button><button class="btn" type="button" id="syncApply" disabled>2. Apply</button></div>
      <div id="syncOut" style="margin-top:12px"></div></div>`;
  }
  function bindSync() {
    const fields = () => $$('#syncPanel input[name="sf"]:checked').map((x) => x.value);
    $$('#syncPanel input[name="sf"]').forEach((x) => x.addEventListener("change", () => { $("#syncApply").disabled = true; }));
    $("#syncPreview").addEventListener("click", async (e) => {
      const btn = e.target; btn.disabled = true; $("#syncOut").innerHTML = `<div class="notice">Reading SADMS…</div>`;
      try {
        const r = await api("POST", "admin/sadms-sync", { dry_run: true, fields: fields() });
        const pv = r.preview;
        const fmt = (v) => esc(String(v === "" ? "—" : v));
        $("#syncOut").innerHTML = `<div class="notice">SADMS has <b>${pv.total}</b> products · <b>${pv.new.length}</b> new · <b>${pv.changes.length}</b> with changes · ${pv.products_without_photo} shop products without a photo.</div>
          ${pv.new.length ? `<h4 style="margin:10px 0 6px">New products</h4>${pv.new.slice(0, 50).map((n) => `<div class="kv"><span>${esc(n.name)} <span class="muted">${esc(n.size)}</span></span><span>${rupee(n.price)} · stock ${n.stock}${n.photo ? " · 📷" : ""}</span></div>`).join("")}` : ""}
          ${pv.changes.length ? `<h4 style="margin:10px 0 6px">Changes</h4>${pv.changes.slice(0, 80).map((c) => `<div class="kv"><span>${esc(c.name)}</span><span style="text-align:right">${c.changes.map((x) => `${esc(x.field)}: ${fmt(x.from)} → <b>${fmt(x.to)}</b>`).join("<br>")}</span></div>`).join("")}` : ""}
          ${!pv.new.length && !pv.changes.length ? `<p class="muted">Everything is already up to date${pv.products_without_photo ? " (photos will still be added where missing)" : ""}.</p>` : ""}`;
        $("#syncApply").disabled = false;
      } catch (err) { formError($("#syncOut"), err.message); }
      btn.disabled = false;
    });
    $("#syncApply").addEventListener("click", async (e) => {
      if (!confirm("Apply these changes from SADMS to the shop?")) return;
      e.target.disabled = true; $("#syncOut").innerHTML = `<div class="notice">Syncing…</div>`;
      try {
        const r = await api("POST", "admin/sadms-sync", { fields: fields() });
        const s = r.stats;
        $("#syncOut").innerHTML = `<div class="saving">✅ Done: ${s.created} new product(s), ${s.updated} checked, ${s.stock_changes} stock change(s), ${s.photos} photo(s) added.</div>`;
      } catch (err) { formError($("#syncOut"), err.message); e.target.disabled = false; }
    });
  }

  // ---------- global clicks ----------
  document.addEventListener("click", (e) => {
    if (e.target.closest("[data-stop]")) return;
    const th = e.target.closest("[data-admin-theme]");
    if (th) { setAdminTheme(th.dataset.adminTheme); render(); return; }
    const sk = e.target.closest("[data-stk]");
    if (sk) { stockEntry(sk.dataset.stk, Number(sk.dataset.pid)); return; }
    const ae = e.target.closest("[data-area-new],[data-area-edit]");
    if (ae) { editArea(ae.dataset.areaEdit ? state.areas.find((x) => x.id === Number(ae.dataset.areaEdit)) : null); return; }
    const br = e.target.closest("[data-brand-rename]");
    if (br) {
      const b = state.brands.find((x) => x.id === Number(br.dataset.brandRename));
      const name = prompt(`New name for "${b.name}" (its products are renamed too):`, b.name);
      if (name && name.trim() && name.trim() !== b.name) api("PATCH", "admin/brands/" + b.id, { name: name.trim() }).then(() => { toast("Brand renamed"); render(); }).catch((err) => toast(err.message));
      return;
    }
    const bd = e.target.closest("[data-brand-del]");
    if (bd) { if (confirm("Delete this brand?")) api("DELETE", "admin/brands/" + bd.dataset.brandDel).then(() => { toast("Deleted"); render(); }).catch((err) => toast(err.message)); return; }
    const ud = e.target.closest("[data-unit-del]");
    if (ud) { api("DELETE", "admin/units/" + ud.dataset.unitDel).then(() => { toast("Removed"); render(); }).catch((err) => toast(err.message)); return; }
    const ns = e.target.closest("[data-new-staff],[data-edit-staff]");
    if (ns) { editStaff(ns.dataset.editStaff ? state.staff.find((x) => x.id === Number(ns.dataset.editStaff)) : null); return; }
    const st = e.target.closest("[data-settle]");
    if (st) {
      if (!confirm(`Mark ${rupee(Number(st.dataset.amt))} cash as received from this partner?`)) return;
      api("POST", "admin/collections/settle", { partner_id: Number(st.dataset.settle), date: st.dataset.date }).then((r) => { toast(`Received ${rupee(r.settled)}`); render(); }).catch((err) => toast(err.message));
      return;
    }
    const dr = e.target.closest("[data-dret],[data-drefuse],[data-dpick]");
    if (dr) {
      const o = (state.myOrders || []).find((x) => x.id === Number(dr.dataset.dret || dr.dataset.drefuse));
      if (dr.dataset.dret && o) doorReturn(o);
      else if (dr.dataset.drefuse && o) refuseOrder(o);
      else if (dr.dataset.dpick && confirm("Collected all the items for this return?")) {
        dr.disabled = true;
        api("POST", `admin/my-pickups/${dr.dataset.dpick}/picked-up`).then(() => { toast("Picked up. Bring the items to the shop."); render(); }).catch((err) => { dr.disabled = false; toast(err.message); });
      }
      return;
    }
    const ds = e.target.closest("[data-dstart]");
    if (ds) { ds.disabled = true; api("POST", `admin/my-deliveries/${ds.dataset.dstart}/start`).then(() => { toast("Delivery started"); render(); }).catch((err) => { ds.disabled = false; toast(err.message); }); return; }
    const dq = e.target.closest("[data-dqr]");
    if (dq) { const o = (state.myOrders || []).find((x) => x.id === Number(dq.dataset.dqr)); if (o) showDoorQr(o); return; }
    const dp = e.target.closest("[data-dpaid]");
    if (dp) { dp.disabled = true; finishDelivery(dp.dataset.dpaid, "upi"); return; }
    const dc = e.target.closest("[data-dcash]");
    if (dc) {
      const o = (state.myOrders || []).find((x) => x.id === Number(dc.dataset.dcash));
      if (confirm(`Received ${rupee(o ? o.to_collect : 0)} in cash from the customer?`)) { dc.disabled = true; finishDelivery(dc.dataset.dcash, "cash"); }
      return;
    }
    const dd = e.target.closest("[data-ddone]");
    if (dd) {
      const finish = (collected) => api("POST", `admin/my-deliveries/${dd.dataset.ddone}/delivered`, collected ? { collected } : {}).then(() => { toast("Marked delivered ✓"); render(); }).catch((err) => toast(err.message));
      if (dd.dataset.paid === "1") { if (confirm("Mark this order as delivered?")) finish(null); }
      else askCollected({ bill: { total: Number(dd.dataset.total) } }).then((c) => { if (c) finish(c); });
      return;
    }
    const asg = e.target.closest("[data-assign]");
    if (asg) {
      pickPartner("Assign a delivery partner").then(async (pid) => {
        if (pid === null) return;
        try { renderOrder(await api("POST", `admin/orders/${asg.dataset.assign}/assign`, { partner_id: pid })); toast(pid ? "Partner assigned" : "Partner removed"); refreshOrdersPage(); }
        catch (err) { toast(err.message); }
      });
      return;
    }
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
    if (!state.token || document.hidden || !state.admin || state.admin.role === "delivery") return;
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
    document.body.classList.toggle("role-delivery", state.admin.role === "delivery");
    $$("[data-nav], [data-nav-h]").forEach((a) => { a.hidden = !(a.dataset.roles || "").split(" ").includes(state.admin.role); });
    $("#whoAmI").innerHTML = `${esc(state.admin.name)}<small>${esc(state.admin.role_label || "")}</small>`;
    if (state.admin.role === "delivery" && !/^#\/deliveries/.test(location.hash)) location.hash = "#/deliveries";
    state.lastOrderId = null;
    await poll();
    render();
  }
  setInterval(poll, 20000);
  boot();
})();
