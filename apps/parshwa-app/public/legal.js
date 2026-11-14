/* Fills company details on the policy pages from the shop's settings. */
(function () {
  const base = (window.PTC_APP && window.PTC_APP.apiBase) || "api";
  fetch(base + "/config?_=" + Date.now(), { cache: "no-store" }).then((r) => r.json()).then((j) => {
    const c = j.data || {};
    const val = {
      company: c.company_name || "Parshwa Trading Company",
      address: c.company_address || "",
      gstin: c.company_gstin || "",
      phone: c.support_phone || "",
      email: c.support_email || "",
      days: String(c.return_days || 2)
    };
    document.querySelectorAll("[data-k]").forEach((el) => {
      const v = val[el.dataset.k];
      if (v) el.textContent = v; else if (el.dataset.hideEmpty !== undefined) el.closest("[data-row]")?.remove();
    });
    document.querySelectorAll("a[data-mail]").forEach((a) => { if (val.email) a.href = "mailto:" + val.email; });
    document.querySelectorAll("a[data-tel]").forEach((a) => { if (val.phone) a.href = "tel:" + val.phone; });
    document.title = document.title.replace("Parshwa Trading Company", val.company);
  }).catch(() => {});
})();
