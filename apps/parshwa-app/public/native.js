/* Parshwa shop: phone app bridge (Capacitor). Does nothing in a normal browser. */
(function () {
  "use strict";
  const Cap = window.Capacitor;
  if (!Cap || !Cap.isNativePlatform || !Cap.isNativePlatform()) { window.PTCNative = null; return; }
  const P = Cap.Plugins || {};
  const platform = Cap.getPlatform();
  const ORIGIN = (window.PTC_APP && window.PTC_APP.origin) || "";
  document.documentElement.classList.add("is-app", "is-" + platform);
  let pushToken = null;

  // ---------- push notifications (order status) ----------
  async function registerPush() {
    const Push = P.PushNotifications;
    if (!Push || !window.PTCShop || !window.PTCShop.loggedIn()) return;
    try {
      let perm = await Push.checkPermissions();
      if (perm.receive === "prompt" || perm.receive === "prompt-with-rationale") perm = await Push.requestPermissions();
      if (perm.receive !== "granted") return;
      if (platform === "android" && Push.createChannel) {
        await Push.createChannel({ id: "orders", name: "Order updates", description: "Order confirmed, out for delivery, delivered", importance: 5, sound: "default", vibration: true }).catch(() => {});
      }
      await Push.register();
    } catch (e) { /* push is optional */ }
  }
  if (P.PushNotifications) {
    P.PushNotifications.addListener("registration", async (t) => {
      pushToken = t.value;
      try { await window.PTCShop.api("POST", "me/push-token", { token: t.value, platform }); } catch (e) { /* retry next launch */ }
    });
    // Tapped a notification: open that order.
    P.PushNotifications.addListener("pushNotificationActionPerformed", (a) => {
      const d = (a.notification && a.notification.data) || {};
      if (d.url && /^#\//.test(d.url)) window.PTCShop.go(d.url);
    });
    // Arrived while the app is open: show it inside the app.
    P.PushNotifications.addListener("pushNotificationReceived", (n) => {
      if (n && (n.title || n.body)) window.PTCShop.toast((n.title ? n.title + " · " : "") + (n.body || ""));
    });
  }
  document.addEventListener("ptc:user", registerPush);

  // ---------- links: phone, UPI and maps open outside the app; our pages open in an in-app browser ----------
  document.addEventListener("click", (e) => {
    const a = e.target.closest("a[href]");
    if (!a) return;
    const href = a.getAttribute("href");
    if (!href || href.charAt(0) === "#") return;
    if (/^(tel|mailto|upi|sms|whatsapp|intent):/i.test(href)) {
      e.preventDefault();
      if (P.AppLauncher) P.AppLauncher.openUrl({ url: href }).catch(() => { window.location.href = href; });
      else window.location.href = href;
      return;
    }
    if (/^https?:/i.test(href) || a.target === "_blank") {
      e.preventDefault();
      const url = /^https?:/i.test(href) ? href : (ORIGIN ? ORIGIN + "/" + href.replace(/^\//, "") : href);
      if (P.Browser) P.Browser.open({ url, presentationStyle: "popover" }).catch(() => window.open(url, "_system"));
      else window.open(url, "_system");
    }
  }, true);

  // ---------- small native touches ----------
  // A light tap feel when adding to the cart.
  document.addEventListener("click", (e) => {
    if (P.Haptics && e.target.closest("[data-add],[data-inc],#placeOrder")) P.Haptics.impact({ style: "LIGHT" }).catch(() => {});
  }, true);
  // Android back button: go back in the shop, leave the app from the home page.
  if (P.App) {
    P.App.addListener("backButton", () => {
      const modal = document.getElementById("modal");
      if (modal && !modal.hidden) { modal.hidden = true; return; }
      const cart = document.getElementById("cartDrawer");
      if (cart && cart.classList.contains("open")) { document.getElementById("closeCart").click(); return; }
      if (location.hash && location.hash !== "#/" && location.hash !== "#") history.back(); else P.App.exitApp();
    });
    P.App.addListener("appUrlOpen", (ev) => { const m = /#\/.*$/.exec(ev.url || ""); if (m) window.PTCShop.go(m[0]); });
  }
  // No internet: say so plainly instead of failing quietly.
  function offline(on) {
    let bar = document.getElementById("offlineBar");
    if (on && !bar) {
      bar = document.createElement("div");
      bar.id = "offlineBar";
      bar.className = "offline-bar";
      bar.textContent = "You are offline. Check your internet connection.";
      document.body.appendChild(bar);
    } else if (!on && bar) bar.remove();
  }
  if (P.Network) {
    P.Network.getStatus().then((s) => offline(!s.connected)).catch(() => {});
    P.Network.addListener("networkStatusChange", (s) => offline(!s.connected));
  } else {
    window.addEventListener("offline", () => offline(true));
    window.addEventListener("online", () => offline(false));
  }
  // Status bar matches the shop, and the splash screen goes once the shop is drawn.
  if (P.StatusBar) {
    P.StatusBar.setStyle({ style: matchMedia("(prefers-color-scheme: dark)").matches ? "DARK" : "LIGHT" }).catch(() => {});
    if (platform === "android") P.StatusBar.setBackgroundColor({ color: "#ffffff" }).catch(() => {});
  }
  const hideSplash = () => { if (P.SplashScreen) P.SplashScreen.hide({ fadeOutDuration: 250 }).catch(() => {}); };
  const app = document.getElementById("app");
  if (app && "MutationObserver" in window) {
    const mo = new MutationObserver(() => { if (app.querySelector(".card, .empty, .panel")) { hideSplash(); mo.disconnect(); } });
    mo.observe(app, { childList: true, subtree: true });
  }
  setTimeout(hideSplash, 6000);

  window.PTCNative = {
    platform,
    // Before logging out or deleting the account: stop notifications to this phone.
    async beforeLogout() {
      if (pushToken && window.PTCShop) { try { await window.PTCShop.api("DELETE", "me/push-token", { token: pushToken }); } catch (e) { /* ignore */ } }
      if (P.PushNotifications) { try { await P.PushNotifications.unregister(); } catch (e) { /* ignore */ } }
      pushToken = null;
    }
  };
})();
