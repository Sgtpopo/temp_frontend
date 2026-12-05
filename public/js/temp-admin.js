(() => {
  const API = window.location.origin + "/api/admin";
  const ROLE_LABELS = {
    super_admin: "Super Admin",
    admin: "Administrator",
    ac_reviewer: "Account Reviewer",
  };
  const MAX_FILES = 5;
  const MAX_BYTES = 5 * 1024 * 1024;
  const ALLOWED_MIMES = new Set(["image/jpeg", "image/png", "image/webp"]);

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  const state = {
    admin: null,
    csrfToken: null,
    categories: [],
    locations: [],
    allItems: [],
    allClaims: [],
    allReports: [],
    activeTab: "dashboard",
    editorItemImages: [],
    newItemFiles: [],
    confirmResolver: null,
  };

  function esc(value) {
    return String(value ?? "").replace(/[&<>"']/g, (ch) => ({
      "&": "&amp;",
      "<": "&lt;",
      ">": "&gt;",
      '"': "&quot;",
      "'": "&#39;",
    })[ch]);
  }

  function formatRole(role) {
    return ROLE_LABELS[role] || role || "Staff";
  }

  function manilaNowParts() {
    const now = new Date();
    const dateFmt = new Intl.DateTimeFormat("en-CA", {
      timeZone: "Asia/Manila",
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
    });
    const timeFmt = new Intl.DateTimeFormat("en-GB", {
      timeZone: "Asia/Manila",
      hour: "2-digit",
      minute: "2-digit",
      hour12: false,
    });
    return {
      date: dateFmt.format(now),
      time: timeFmt.format(now),
    };
  }

  function formatHumanDate(dateStr, timeStr) {
    if (!dateStr && !timeStr) return "Date not specified";
    let formattedDate = "";
    if (dateStr) {
      const parsed = new Date(`${String(dateStr).slice(0, 10)}T00:00:00`);
      formattedDate = Number.isNaN(parsed.getTime())
        ? String(dateStr)
        : parsed.toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric" });
    }
    let formattedTime = "";
    if (timeStr) {
      const m = String(timeStr).match(/^(\d{1,2}):(\d{2})/);
      if (m) {
        let hour = Number(m[1]);
        const min = m[2];
        const ampm = hour >= 12 ? "PM" : "AM";
        hour = hour % 12 || 12;
        formattedTime = `${hour}:${min} ${ampm}`;
      }
    }
    return [formattedDate, formattedTime].filter(Boolean).join(" · ");
  }

  function formatHumanTimestamp(tsStr) {
    if (!tsStr) return "—";
    const d = new Date(String(tsStr).trim().replace(" ", "T"));
    if (Number.isNaN(d.getTime())) return String(tsStr).slice(0, 16);
    return d.toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric" })
      + " · "
      + d.toLocaleTimeString("en-US", { hour: "numeric", minute: "2-digit" });
  }

  function classifyLocationZone(name) {
    const n = String(name || "").toLowerCase();
    if (n.includes("washroom")) return "Washrooms";
    if (n.includes("library") || n.includes("laboratory") || n.includes("lab")) return "Library & Labs";
    if (n.includes("avr")) return "AVR Rooms";
    if (n.includes("room ")) return "Classrooms";
    if (n.includes("lounge") || n.includes("canteen")) return "Lounges & Canteen";
    if (n.includes("gate") || n.includes("court") || n.includes("eco-park")) return "Gates, Court & Eco-Park";
    return "Other Campus Areas";
  }

  function groupLocationsHtml(locations) {
    const zoneOrder = [
      "Library & Labs",
      "Lounges & Canteen",
      "Gates, Court & Eco-Park",
      "Classrooms",
      "AVR Rooms",
      "Washrooms",
      "Other Campus Areas",
    ];
    const buckets = new Map(zoneOrder.map((z) => [z, []]));
    for (const loc of locations) {
      buckets.get(classifyLocationZone(loc.name)).push(loc);
    }
    let html = "";
    for (const zone of zoneOrder) {
      const rows = buckets.get(zone);
      if (!rows.length) continue;
      html += `<optgroup label="${esc(zone)}">`;
      html += rows.map((l) => `<option value="${esc(l.location_id)}">${esc(l.name)}</option>`).join("");
      html += `</optgroup>`;
    }
    return html;
  }

  function showToast(msg, isError = false) {
    const toast = $("#toast");
    $("#toast-message").textContent = msg;
    toast.classList.toggle("error", isError);
    toast.classList.add("show");
    clearTimeout(showToast.timer);
    showToast.timer = setTimeout(() => toast.classList.remove("show"), 3400);
  }

  function setAlert(el, text, type = "info") {
    if (!el) return;
    if (!text) {
      el.className = "alert hidden";
      el.textContent = "";
      return;
    }
    el.className = `alert alert-${type}`;
    el.textContent = text;
  }

  function setButtonLoading(btn, loading, busyText) {
    if (!btn) return;
    if (loading) {
      btn.dataset.origText = btn.textContent;
      if (busyText) btn.textContent = busyText;
      btn.disabled = true;
    } else {
      if (btn.dataset.origText) btn.textContent = btn.dataset.origText;
      btn.disabled = false;
    }
  }

  function confirmAction({ title, message, confirmText = "Confirm", danger = true }) {
    return new Promise((resolve) => {
      state.confirmResolver = resolve;
      $("#confirm-modal-title").textContent = title;
      $("#confirm-modal-message").textContent = message;
      const okBtn = $("#confirm-ok-btn");
      okBtn.textContent = confirmText;
      okBtn.className = danger ? "btn btn-danger" : "btn btn-primary";
      $("#confirm-modal").showModal();
    });
  }

  async function ensureCsrfToken(forceRefresh = false) {
    if (state.csrfToken && !forceRefresh) return state.csrfToken;
    const res = await fetch(API + "/auth/csrf", { credentials: "same-origin" });
    const data = await res.json().catch(() => ({}));
    state.csrfToken = data.csrf_token || "";
    return state.csrfToken;
  }

  async function apiFetch(path, options = {}, authSensitive = true, retriedCsrf = false) {
    const method = String(options.method || "GET").toUpperCase();
    const headers = new Headers(options.headers || {});
    headers.set("X-Requested-With", "fetch");
    if (["POST", "PATCH", "PUT", "DELETE"].includes(method)) {
      const token = await ensureCsrfToken(false);
      if (token) headers.set("X-CSRF-Token", token);
    }

    const res = await fetch(API + path, {
      credentials: "same-origin",
      ...options,
      method,
      headers,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      if (res.status === 403 && data.csrf_invalid && !retriedCsrf) {
        await ensureCsrfToken(true);
        return apiFetch(path, options, authSensitive, true);
      }
      if (authSensitive && res.status === 401 && state.admin) {
        state.admin = null;
        renderAuthState();
        showToast(data.message || "Admin session expired. Please sign in again.", true);
      }
      const message = res.status >= 500
        ? "Something went wrong on the server. Please try again shortly."
        : (data.message || data.error || `Request failed (${res.status})`);
      const err = new Error(message);
      err.status = res.status;
      throw err;
    }
    return data;
  }

  function renderFooterInfo() {
  }

  function allowedTabsForRole(role) {
    return $$(".nav-tab")
      .filter((btn) => (btn.dataset.roles || "").split(",").includes(role))
      .map((btn) => btn.dataset.tab);
  }

  function renderAuthState() {
    const loggedIn = Boolean(state.admin);
    $("#admin-auth-view").classList.toggle("hidden", loggedIn);
    $("#admin-app-view").classList.toggle("hidden", !loggedIn);
    $("#admin-nav").classList.toggle("hidden", !loggedIn);
    $("#admin-user-bar").classList.toggle("hidden", !loggedIn);

    if (loggedIn) {
      const role = state.admin.role || "admin";
      $("#header-admin-name").textContent = state.admin.name || "Staff";
      $("#header-admin-role").textContent = formatRole(role);

      $$(".nav-tab").forEach((btn) => {
        const roles = (btn.dataset.roles || "").split(",");
        btn.classList.toggle("hidden", !roles.includes(role));
      });
    }
  }

  function switchTab(tab) {
    state.activeTab = tab;
    $$(".nav-tab").forEach((btn) => {
      const active = btn.dataset.tab === tab;
      btn.classList.toggle("active", active);
      btn.setAttribute("aria-selected", active ? "true" : "false");
    });
    $$(".tab-panel").forEach((panel) => {
      panel.classList.toggle("hidden", panel.id !== `tab-${tab}`);
    });

    if (tab === "dashboard") loadDashboard();
    if (tab === "items") loadItems();
    if (tab === "claims") loadClaims();
    if (tab === "reports") loadReports();
    if (tab === "users") loadUsersAndRegistrations();
    if (tab === "admins") loadAdmins();
    if (tab === "settings") loadSettings();
  }

  async function loadDashboard() {
    const kpiEl = $("#dashboard-kpis");
    const queuesEl = $("#dashboard-queues");
    kpiEl.innerHTML = Array.from({ length: 4 }).map(() => `<div class="skeleton-card"><div class="skeleton-line w-40"></div><div class="skeleton-line h-lg w-75"></div></div>`).join("");
    queuesEl.innerHTML = "";

    try {
      const [d, claims, regs] = await Promise.all([
        apiFetch("/dashboard"),
        apiFetch("/claims").catch(() => []),
        apiFetch("/registration-requests").catch(() => []),
      ]);

      const cards = [
        { label: "Pending Claims", value: d.pending_claims, sub: `${d.total_claims} total claims`, tab: "claims", filter: "pending" },
        { label: "Pending Registrations", value: d.pending_registrations, sub: `${d.total_users} total students`, tab: "users", filter: "" },
        { label: "Unclaimed Found Items", value: d.unclaimed_items, sub: "Available for claim", tab: "items", filter: "unclaimed" },
        { label: "Active Lost Reports", value: d.active_lost_reports, sub: `${d.total_lost_reports} total reports`, tab: "reports", filter: "active" },
      ];

      kpiEl.innerHTML = cards.map((c) => `
        <button class="kpi-box kpi-action" type="button" data-kpi-tab="${esc(c.tab)}" data-kpi-filter="${esc(c.filter)}">
          <div class="kpi-label">
            <span>${esc(c.label)}</span>
            <span aria-hidden="true">→</span>
          </div>
          <div class="kpi-value">${esc(c.value ?? 0)}</div>
          <div class="kpi-sub tabular">${esc(c.sub)}</div>
        </button>
      `).join("");

      const pendingClaims = (Array.isArray(claims) ? claims : []).filter((c) => c.status === "pending");
      const pendingRegs = Array.isArray(regs) ? regs : [];

      const regBadge = $("#pending-reg-badge");
      regBadge.textContent = String(pendingRegs.length);
      regBadge.classList.toggle("hidden", pendingRegs.length === 0);

      const claimsBadge = $("#pending-claims-badge");
      claimsBadge.textContent = String(pendingClaims.length);
      claimsBadge.classList.toggle("hidden", pendingClaims.length === 0);

      queuesEl.innerHTML = `
        <div class="queue-panel">
          <div class="queue-head">
            <h2>Claims Awaiting Review</h2>
            <button class="btn-link" type="button" data-kpi-tab="claims" data-kpi-filter="pending">View all</button>
          </div>
          ${pendingClaims.length
            ? `<div class="queue-list">${pendingClaims.slice(0, 5).map((c) => `
                <div class="queue-row">
                  <div style="min-width:0">
                    <div><span class="code-text">${esc(c.claim_code)}</span> · <strong>${esc(c.item_title || `Item #${c.item_id}`)}</strong></div>
                    <div class="field-hint">${esc(c.full_name)} (${esc(c.student_number || "")})</div>
                  </div>
                  <button class="btn btn-primary btn-sm" type="button" data-inspect-claim="${esc(c.claim_id)}">Review</button>
                </div>`).join("")}</div>`
            : `<div class="state-box" style="padding:20px"><h3>No pending claims</h3><p>All ownership claims have been reviewed.</p></div>`}
        </div>

        <div class="queue-panel">
          <div class="queue-head">
            <h2>Pending Student Registrations</h2>
            <button class="btn-link" type="button" data-kpi-tab="users" data-kpi-filter="">View all</button>
          </div>
          ${pendingRegs.length
            ? `<div class="queue-list">${pendingRegs.slice(0, 5).map((u) => `
                <div class="queue-row">
                  <div style="min-width:0">
                    <div><strong>${esc(u.full_name)}</strong></div>
                    <div class="field-hint tabular">${esc(u.student_number)} · ${esc(u.email || u.phone_number || "")}</div>
                  </div>
                  <button class="btn btn-secondary btn-sm" type="button" data-inspect-user="${esc(u.user_id)}">Inspect ID</button>
                </div>`).join("")}</div>`
            : `<div class="state-box" style="padding:20px"><h3>No pending registrations</h3><p>All student ID requests are up to date.</p></div>`}
        </div>
      `;
    } catch (err) {
      kpiEl.innerHTML = `<div class="alert alert-error" style="grid-column:1/-1">${esc(err.message)}</div>`;
    }
  }

  async function loadLookups() {
    const [categories, locations] = await Promise.all([
      apiFetch("/categories"),
      apiFetch("/locations"),
    ]);
    state.categories = Array.isArray(categories) ? categories : [];
    state.locations = Array.isArray(locations) ? locations : [];

    const catOpts = state.categories.map((c) => `<option value="${esc(c.category_id)}">${esc(c.name)}</option>`).join("");
    $("#item-category").innerHTML = catOpts;
    $("#admin-item-filter-cat").innerHTML = '<option value="">All categories</option>' + catOpts;
    $("#item-location").innerHTML = groupLocationsHtml(state.locations);
  }

  function renderFilteredItems() {
    const container = $("#admin-items-container");
    const q = $("#admin-item-search").value.trim().toLowerCase();
    const catId = $("#admin-item-filter-cat").value;
    const status = $("#admin-item-filter-status").value;

    const rows = state.allItems.filter((i) =>
      (!q || `${i.title} ${i.description || ""} ${i.location_found || ""}`.toLowerCase().includes(q))
      && (!catId || String(i.category_id) === String(catId))
      && (!status || i.status === status));

    if (!rows.length) {
      container.innerHTML = `<div class="state-box"><h2>No matching found items</h2><p>Adjust your search filters or log a new found item.</p></div>`;
      return;
    }

    container.innerHTML = `
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Photo</th>
              <th>Item</th>
              <th>Category &amp; Location</th>
              <th>Date Found</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            ${rows.map((i) => {
              const thumb = Array.isArray(i.images) && i.images[0]?.url
                ? `<img class="thumb-mini" src="${esc(i.images[0].url)}" alt="${esc(i.title)}">`
                : `<div class="thumb-mini-placeholder" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg></div>`;
              return `
                <tr>
                  <td>${thumb}</td>
                  <td>
                    <strong>${esc(i.title)}</strong>
                    <div class="field-hint">${esc(i.description || "No description")}</div>
                  </td>
                  <td>${esc(i.category_name || "—")}<div class="field-hint">${esc(i.location_found || "—")}</div></td>
                  <td class="tabular">${esc(formatHumanDate(i.date_found, i.time_found))}</td>
                  <td><span class="status-pill status-${esc(i.status)}">${esc(i.status)}</span></td>
                  <td>
                    <div class="row-actions">
                      <button class="btn btn-secondary btn-sm" type="button" data-edit-item="${esc(i.item_id)}">Edit</button>
                      ${i.status !== "unclaimed" ? `<button class="btn btn-secondary btn-sm" type="button" data-item-status="unclaimed" data-item-id="${esc(i.item_id)}">Unclaimed</button>` : ""}
                      ${i.status !== "claimed" ? `<button class="btn btn-success btn-sm" type="button" data-item-status="claimed" data-item-id="${esc(i.item_id)}">Claimed</button>` : ""}
                      ${i.status !== "archived" ? `<button class="btn btn-ghost btn-sm" type="button" data-item-status="archived" data-item-id="${esc(i.item_id)}" data-item-title="${esc(i.title)}">Archive</button>` : ""}
                    </div>
                  </td>
                </tr>`;
            }).join("")}
          </tbody>
        </table>
      </div>`;
  }

  async function loadItems() {
    const container = $("#admin-items-container");
    container.innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div><div class="skeleton-line w-100"></div></div>`;
    try {
      const rows = await apiFetch("/items");
      state.allItems = Array.isArray(rows) ? rows : [];
      renderFilteredItems();
    } catch (err) {
      container.innerHTML = `<div class="state-box"><h2>Unable to load items</h2><p>${esc(err.message)}</p></div>`;
    }
  }

  function renderFilteredClaims() {
    const container = $("#admin-claims-container");
    const q = $("#admin-claim-search").value.trim().toLowerCase();
    const status = $("#admin-claim-filter-status").value;

    const rows = state.allClaims.filter((c) =>
      (!q || `${c.claim_code} ${c.full_name} ${c.student_number || ""} ${c.item_title || ""}`.toLowerCase().includes(q))
      && (!status || c.status === status));

    if (!rows.length) {
      container.innerHTML = `<div class="state-box"><h2>No matching claims</h2><p>Adjust your search filters to view other claim records.</p></div>`;
      return;
    }

    container.innerHTML = `
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Claim Code</th>
              <th>Claimant</th>
              <th>Found Item</th>
              <th>Submitted</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            ${rows.map((c) => `
              <tr>
                <td><span class="code-text">${esc(c.claim_code)}</span></td>
                <td>
                  <strong>${esc(c.full_name)}</strong>
                  <div class="field-hint tabular">${esc(c.student_number || "")}</div>
                </td>
                <td>
                  <strong>${esc(c.item_title || `Item #${c.item_id}`)}</strong>
                  <div class="field-hint">${esc(c.item_location || "")}</div>
                </td>
                <td class="tabular">${esc(formatHumanTimestamp(c.created_at))}</td>
                <td><span class="status-pill status-${esc(c.status)}">${esc(c.status)}</span></td>
                <td>
                  <button class="btn ${c.status === "pending" ? "btn-primary" : "btn-secondary"} btn-sm" type="button" data-inspect-claim="${esc(c.claim_id)}">
                    ${c.status === "pending" ? "Review Evidence" : "View Decision"}
                  </button>
                </td>
              </tr>
            `).join("")}
          </tbody>
        </table>
      </div>`;
  }

  async function loadClaims() {
    const container = $("#admin-claims-container");
    container.innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div><div class="skeleton-line w-100"></div></div>`;
    try {
      const rows = await apiFetch("/claims");
      state.allClaims = Array.isArray(rows) ? rows : [];
      const pendingCount = state.allClaims.filter((c) => c.status === "pending").length;
      const badge = $("#pending-claims-badge");
      badge.textContent = String(pendingCount);
      badge.classList.toggle("hidden", pendingCount === 0);
      renderFilteredClaims();
    } catch (err) {
      container.innerHTML = `<div class="state-box"><h2>Unable to load claims</h2><p>${esc(err.message)}</p></div>`;
    }
  }

  async function inspectClaim(claimId) {
    const modal = $("#admin-detail-modal");
    modal.classList.add("modal-lg");
    $("#admin-detail-title").textContent = "Review Claim Evidence";
    $("#admin-detail-sub").textContent = "";
    $("#admin-detail-body").innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div><div class="skeleton-line w-100"></div></div>`;
    $("#admin-detail-foot").innerHTML = `<button class="btn btn-secondary" type="button" data-close-modal>Close</button>`;
    modal.showModal();

    try {
      const claim = await apiFetch(`/claims/${claimId}`);
      let foundItem = null;
      if (claim.item_id) {
        try {
          foundItem = await apiFetch(`/items/${claim.item_id}`);
        } catch {
          foundItem = null;
        }
      }

      $("#admin-detail-title").textContent = `Claim ${claim.claim_code}`;
      $("#admin-detail-sub").textContent = `${claim.full_name} (${claim.student_number}) · ${claim.item_title}`;

      const itemPhotosHtml = foundItem && Array.isArray(foundItem.images) && foundItem.images.length
        ? `<h4 style="font-size:13px;margin:12px 0 4px">Staff Photos</h4><div class="gallery">${foundItem.images.map((img) => `<img src="${esc(img.url)}" alt="${esc(foundItem.title)}">`).join("")}</div>`
        : `<p class="field-hint" style="margin-top:8px">No staff photos uploaded for this item.</p>`;

      const leftColHtml = foundItem
        ? `<div class="split-col">
             <h3>Found Item On File</h3>
             <dl class="detail-list">
               <div><dt>Title</dt><dd>${esc(foundItem.title)}</dd></div>
               <div><dt>Status</dt><dd><span class="status-pill status-${esc(foundItem.status)}">${esc(foundItem.status)}</span></dd></div>
               <div><dt>Category</dt><dd>${esc(foundItem.category_name || "—")}</dd></div>
               <div><dt>Location Found</dt><dd>${esc(foundItem.location_found || "—")}</dd></div>
               <div><dt>Date Found</dt><dd class="tabular">${esc(formatHumanDate(foundItem.date_found, foundItem.time_found))}</dd></div>
               <div><dt>Surrendered By</dt><dd>${esc(foundItem.submitted_by || "—")}</dd></div>
             </dl>
             <p style="font-size:14px">${esc(foundItem.description || "No description recorded.")}</p>
             ${itemPhotosHtml}
           </div>`
        : `<div class="split-col"><h3>Found Item On File</h3><p class="field-hint">Item details unavailable.</p></div>`;

      const evidenceHtml = Array.isArray(claim.evidence) && claim.evidence.length
        ? claim.evidence.map((ev) => `
          <div class="evidence-item">
            <div class="evidence-q">${esc(ev.question || `Question ${ev.question_id}`)}</div>
            ${ev.answer ? `<div class="evidence-a">${esc(ev.answer)}</div>` : ""}
            ${Array.isArray(ev.images) && ev.images.length
              ? `<div class="gallery">${ev.images.map((img) => `<img src="${esc(img.url)}" alt="Evidence photo">`).join("")}</div>`
              : ""}
          </div>`).join("")
        : `<p class="field-hint">No written or photo evidence submitted.</p>`;

      const claimPhotosHtml = Array.isArray(claim.images) && claim.images.length
        ? `<h4 style="font-size:13px;margin:12px 0 4px">Additional Claim Photos</h4><div class="gallery">${claim.images.map((img) => `<img src="${esc(img.url)}" alt="Claim photo">`).join("")}</div>`
        : "";

      const rightColHtml = `
        <div class="split-col">
          <h3>Claimant &amp; Ownership Proof</h3>
          <dl class="detail-list">
            <div><dt>Claim Status</dt><dd><span class="status-pill status-${esc(claim.status)}">${esc(claim.status)}</span></dd></div>
            <div><dt>Submitted</dt><dd class="tabular">${esc(formatHumanTimestamp(claim.created_at))}</dd></div>
            <div><dt>Contact</dt><dd>${esc(claim.email || claim.phone_number || "—")}</dd></div>
            <div><dt>Preferred Channel</dt><dd>${esc(claim.contact_preference || "—")}</dd></div>
          </dl>
          ${evidenceHtml}
          ${claimPhotosHtml}
        </div>`;

      $("#admin-detail-body").innerHTML = `<div class="split-review">${leftColHtml}${rightColHtml}</div>`;
      $("#admin-detail-foot").innerHTML = `
        <button class="btn btn-secondary" type="button" data-close-modal>Close</button>
        ${claim.status !== "pending" ? `<button class="btn btn-secondary" type="button" data-claim-decision="pending" data-claim-id="${esc(claim.claim_id)}" data-claim-code="${esc(claim.claim_code)}">Reset to Pending</button>` : ""}
        ${claim.status !== "rejected" ? `<button class="btn btn-danger" type="button" data-claim-decision="rejected" data-claim-id="${esc(claim.claim_id)}" data-claim-code="${esc(claim.claim_code)}">Reject Claim</button>` : ""}
        ${claim.status !== "approved" ? `<button class="btn btn-success" type="button" data-claim-decision="approved" data-claim-id="${esc(claim.claim_id)}" data-claim-code="${esc(claim.claim_code)}">Approve Claim</button>` : ""}
      `;
    } catch (err) {
      $("#admin-detail-body").innerHTML = `<div class="alert alert-error">${esc(err.message)}</div>`;
    }
  }

  function renderFilteredReports() {
    const container = $("#admin-reports-container");
    const q = $("#admin-report-search").value.trim().toLowerCase();
    const status = $("#admin-report-filter-status").value;

    const rows = state.allReports.filter((r) =>
      (!q || `${r.report_code} ${r.full_name} ${r.title} ${r.description || ""}`.toLowerCase().includes(q))
      && (!status || r.status === status));

    if (!rows.length) {
      container.innerHTML = `<div class="state-box"><h2>No matching lost reports</h2><p>Adjust your search filters to view other reports.</p></div>`;
      return;
    }

    container.innerHTML = `
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Code</th>
              <th>Student</th>
              <th>Report</th>
              <th>Category &amp; Location</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            ${rows.map((r) => `
              <tr>
                <td><span class="code-text">${esc(r.report_code)}</span></td>
                <td><strong>${esc(r.full_name)}</strong><div class="field-hint">${esc(r.email || r.phone_number || "")}</div></td>
                <td><strong>${esc(r.title)}</strong><div class="field-hint">${esc(r.description || "No description")}</div></td>
                <td>${esc(r.category_name || "—")}<div class="field-hint">${esc(r.location_lost || "—")}</div></td>
                <td><span class="status-pill status-${esc(r.status)}">${esc(r.status)}</span></td>
                <td>
                  <div class="row-actions">
                    ${r.status === "active" ? `<button class="btn btn-secondary btn-sm" type="button" data-admin-matches="${esc(r.report_code)}">Matches</button>` : ""}
                    ${r.status !== "resolved" ? `<button class="btn btn-success btn-sm" type="button" data-report-status="resolved" data-report-id="${esc(r.lost_report_id)}" data-report-code="${esc(r.report_code)}">Resolve</button>` : ""}
                    ${r.status !== "cancelled" ? `<button class="btn btn-danger btn-sm" type="button" data-report-status="cancelled" data-report-id="${esc(r.lost_report_id)}" data-report-code="${esc(r.report_code)}">Cancel</button>` : ""}
                  </div>
                </td>
              </tr>
            `).join("")}
          </tbody>
        </table>
      </div>`;
  }

  async function loadReports() {
    const container = $("#admin-reports-container");
    container.innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div><div class="skeleton-line w-100"></div></div>`;
    try {
      const rows = await apiFetch("/lost-reports");
      state.allReports = Array.isArray(rows) ? rows : [];
      renderFilteredReports();
    } catch (err) {
      container.innerHTML = `<div class="state-box"><h2>Unable to load lost reports</h2><p>${esc(err.message)}</p></div>`;
    }
  }

  async function inspectReportMatches(reportCode) {
    const modal = $("#admin-detail-modal");
    modal.classList.remove("modal-lg");
    $("#admin-detail-title").textContent = `Matches for ${reportCode}`;
    $("#admin-detail-sub").textContent = "Unclaimed items resembling this student lost report";
    $("#admin-detail-body").innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div></div>`;
    $("#admin-detail-foot").innerHTML = `<button class="btn btn-secondary" type="button" data-close-modal>Close</button>`;
    modal.showModal();

    try {
      const rows = await apiFetch(`/lost-reports/matches/${encodeURIComponent(reportCode)}`);
      if (!Array.isArray(rows) || !rows.length) {
        $("#admin-detail-body").innerHTML = `<div class="state-box"><h3>No qualifying matches</h3><p>No unclaimed items scored above threshold for this report.</p></div>`;
        return;
      }
      $("#admin-detail-body").innerHTML = rows.map((m) => `
        <div class="panel" style="margin-bottom:10px">
          <div class="item-meta" style="margin-bottom:6px">
            <strong>${esc(m.title)}</strong>
            <span class="status-pill status-approved tabular">Match: ${Math.round(Number(m.semantic_score || 0))}%</span>
          </div>
          <p class="field-hint">${esc(m.description || "No description")}</p>
          <p class="field-hint tabular" style="margin-top:4px">${esc(m.category_name || "—")} · ${esc(m.location_found || "—")}</p>
        </div>
      `).join("");
    } catch (err) {
      $("#admin-detail-body").innerHTML = `<div class="alert alert-error">${esc(err.message)}</div>`;
    }
  }

  async function loadUsersAndRegistrations() {
    const pendingEl = $("#pending-regs-container");
    const usersEl = $("#all-users-container");
    pendingEl.innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div></div>`;
    usersEl.innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div></div>`;

    try {
      const [pending, allUsers] = await Promise.all([
        apiFetch("/registration-requests"),
        apiFetch("/users"),
      ]);

      const badge = $("#pending-reg-badge");
      const count = Array.isArray(pending) ? pending.length : 0;
      badge.textContent = String(count);
      badge.classList.toggle("hidden", count === 0);

      if (!count) {
        pendingEl.innerHTML = `<div class="state-box"><h3>No pending registrations</h3><p>All student ID verification requests have been reviewed.</p></div>`;
      } else {
        pendingEl.innerHTML = `
          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>Student</th>
                  <th>Student Number</th>
                  <th>Contact</th>
                  <th>Submitted</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                ${pending.map((u) => `
                  <tr>
                    <td><strong>${esc(u.full_name)}</strong></td>
                    <td><span class="code-text">${esc(u.student_number)}</span></td>
                    <td>${esc(u.email || u.phone_number || "—")}<div class="field-hint">Pref: ${esc(u.default_contact_pref)}</div></td>
                    <td class="tabular">${esc(formatHumanTimestamp(u.created_at))}</td>
                    <td>
                      <div class="row-actions">
                        <button class="btn btn-secondary btn-sm" type="button" data-inspect-user="${esc(u.user_id)}">Inspect ID</button>
                        <button class="btn btn-success btn-sm" type="button" data-review-user="approve" data-user-id="${esc(u.user_id)}" data-user-name="${esc(u.full_name)}">Approve</button>
                        <button class="btn btn-danger btn-sm" type="button" data-review-user="reject" data-user-id="${esc(u.user_id)}" data-user-name="${esc(u.full_name)}">Reject</button>
                      </div>
                    </td>
                  </tr>
                `).join("")}
              </tbody>
            </table>
          </div>`;
      }

      if (!Array.isArray(allUsers) || !allUsers.length) {
        usersEl.innerHTML = `<div class="state-box"><h3>No student accounts</h3></div>`;
      } else {
        usersEl.innerHTML = `
          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>ID</th>
                  <th>Full Name</th>
                  <th>Student Number</th>
                  <th>Contact</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                ${allUsers.map((u) => `
                  <tr>
                    <td class="tabular">#${esc(u.user_id)}</td>
                    <td><strong>${esc(u.full_name)}</strong></td>
                    <td><span class="code-text">${esc(u.student_number)}</span></td>
                    <td>${esc(u.email || u.phone_number || "—")}<div class="field-hint">${esc(u.default_contact_pref)}</div></td>
                    <td><span class="status-pill status-${esc(u.registration_status)}">${esc(u.registration_status)}</span></td>
                  </tr>
                `).join("")}
              </tbody>
            </table>
          </div>`;
      }
    } catch (err) {
      pendingEl.innerHTML = `<div class="alert alert-error">${esc(err.message)}</div>`;
      usersEl.innerHTML = "";
    }
  }

  async function inspectStudentRegistration(userId) {
    const modal = $("#admin-detail-modal");
    modal.classList.remove("modal-lg");
    $("#admin-detail-title").textContent = "Inspect Student Registration";
    $("#admin-detail-sub").textContent = "";
    $("#admin-detail-body").innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div></div>`;
    $("#admin-detail-foot").innerHTML = `<button class="btn btn-secondary" type="button" data-close-modal>Close</button>`;
    modal.showModal();

    try {
      const u = await apiFetch(`/users/${userId}`);
      $("#admin-detail-title").textContent = u.full_name || "Student Registration";
      $("#admin-detail-sub").textContent = u.student_number || "";
      const idImgHtml = u.student_id_image?.url
        ? `<div class="gallery"><img src="${esc(u.student_id_image.url)}" alt="Student ID" style="width:280px;height:auto;max-height:240px"></div>`
        : `<p class="field-hint">No Student ID image stored (automatically purged after review or claim handling).</p>`;

      $("#admin-detail-body").innerHTML = `
        <dl class="detail-list">
          <div><dt>Status</dt><dd><span class="status-pill status-${esc(u.registration_status)}">${esc(u.registration_status)}</span></dd></div>
          <div><dt>Preferred Channel</dt><dd>${esc(u.default_contact_pref)}</dd></div>
          <div><dt>Email</dt><dd>${esc(u.email || "—")}</dd></div>
          <div><dt>Phone</dt><dd>${esc(u.phone_number || "—")}</dd></div>
        </dl>
        <h3 style="font-size:14px;margin-bottom:6px">Uploaded Student ID</h3>
        ${idImgHtml}
      `;

      $("#admin-detail-foot").innerHTML = `
        <button class="btn btn-secondary" type="button" data-close-modal>Close</button>
        ${u.registration_status === "pending"
          ? `<button class="btn btn-danger" type="button" data-review-user="reject" data-user-id="${esc(u.user_id)}" data-user-name="${esc(u.full_name)}">Reject Registration</button>
             <button class="btn btn-success" type="button" data-review-user="approve" data-user-id="${esc(u.user_id)}" data-user-name="${esc(u.full_name)}">Approve Registration</button>`
          : ""}
      `;
    } catch (err) {
      $("#admin-detail-body").innerHTML = `<div class="alert alert-error">${esc(err.message)}</div>`;
    }
  }

  async function loadAdmins() {
    const container = $("#admins-list-container");
    container.innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div></div>`;
    try {
      const admins = await apiFetch("/admins");
      container.innerHTML = `
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>ID</th>
                <th>Name</th>
                <th>Role</th>
                <th>Created</th>
              </tr>
            </thead>
            <tbody>
              ${admins.map((a) => `
                <tr>
                  <td class="tabular">#${esc(a.admin_id)}</td>
                  <td><strong>${esc(a.name)}</strong></td>
                  <td><span class="category-tag">${esc(formatRole(a.role))}</span></td>
                  <td class="tabular">${esc(formatHumanTimestamp(a.created_at))}</td>
                </tr>
              `).join("")}
            </tbody>
          </table>
        </div>`;
    } catch (err) {
      container.innerHTML = `<div class="alert alert-error">${esc(err.message)}</div>`;
    }
  }

  async function loadSettings() {
    const summaryEl = $("#settings-status-summary");
    summaryEl.innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div></div>`;

    try {
      const settings = await apiFetch("/settings");
      const byKey = new Map(settings.map((s) => [s.key, s]));
      const emailReady = Boolean(byKey.get("emailjs_service_id")?.is_set && byKey.get("emailjs_public_key")?.is_set);
      const smsReady = Boolean(byKey.get("textbee_api_key")?.is_set);

      summaryEl.innerHTML = `
        <div class="kpi-box">
          <div class="kpi-label"><span>Email Delivery (EmailJS)</span><span class="status-pill ${emailReady ? "status-approved" : "status-pending"}">${emailReady ? "Configured" : "Not Set"}</span></div>
          <p class="field-hint" style="margin-top:8px">Sends registration, match, and claim alerts when students choose Email.</p>
        </div>
        <div class="kpi-box">
          <div class="kpi-label"><span>SMS Gateway (TextBee)</span><span class="status-pill ${smsReady ? "status-approved" : "status-pending"}">${smsReady ? "Configured" : "Not Set"}</span></div>
          <p class="field-hint" style="margin-top:8px">Sends text alerts when students choose SMS · Manage provider secrets on the server host.</p>
        </div>
      `;
    } catch (err) {
      summaryEl.innerHTML = `<div class="alert alert-error" style="grid-column:1/-1">${esc(err.message)}</div>`;
    }
  }

  function renderNewItemFilePreviews() {
    const el = $("#item-images-preview");
    el.innerHTML = state.newItemFiles.map((file, idx) => {
      const url = URL.createObjectURL(file);
      return `
        <span class="preview-chip">
          <img src="${url}" alt="${esc(file.name)}">
          <span>${esc(file.name)}</span>
          <button class="preview-remove" type="button" data-remove-new-item-file="${idx}" aria-label="Remove ${esc(file.name)}">×</button>
        </span>`;
    }).join("");
    $$("img", el).forEach((img) => {
      img.addEventListener("load", () => URL.revokeObjectURL(img.src), { once: true });
    });
  }

  function renderExistingItemPhotos(itemId) {
    const wrap = $("#edit-existing-photos-wrap");
    const container = $("#edit-existing-images");
    if (!itemId || !state.editorItemImages.length) {
      wrap.classList.add("hidden");
      container.innerHTML = "";
      return;
    }
    wrap.classList.remove("hidden");
    container.innerHTML = state.editorItemImages.map((img) => `
      <span class="preview-chip">
        <img src="${esc(img.url)}" alt="Item photo">
        <span>Photo #${esc(img.image_id)}</span>
        <button class="preview-remove" type="button" data-delete-item-image="${esc(img.image_id)}" data-parent-item-id="${esc(itemId)}" aria-label="Delete photo ${esc(img.image_id)}">×</button>
      </span>
    `).join("");
  }

  async function openItemEditor(item = null) {
    const form = $("#item-editor-form");
    form.reset();
    state.newItemFiles = [];
    renderNewItemFilePreviews();
    setAlert($("#item-editor-alert"), "");
    const { date, time } = manilaNowParts();
    $("#item-date").max = date;

    if (item) {
      $("#edit-item-id").value = item.item_id;
      $("#item-editor-title").textContent = `Edit Found Item #${item.item_id}`;
      $("#item-editor-sub").textContent = "Update item details, status, or photos.";
      $("#item-editor-submit").textContent = "Save Changes";
      $("#item-status-field").classList.remove("hidden");

      $("#item-title").value = item.title || "";
      $("#item-category").value = String(item.category_id || "");
      $("#item-location").value = String(item.location_id || "");
      $("#item-date").value = item.date_found ? String(item.date_found).slice(0, 10) : "";
      $("#item-time").value = item.time_found ? String(item.time_found).slice(0, 5) : "";
      $("#item-submitted-by").value = item.submitted_by || "";
      $("#item-description").value = item.description || "";
      $("#item-status-select").value = item.status || "unclaimed";

      state.editorItemImages = Array.isArray(item.images) ? [...item.images] : [];
      renderExistingItemPhotos(item.item_id);
      $("#item-images-label").textContent = "Upload Additional Photos (up to 5 total)";
    } else {
      $("#edit-item-id").value = "";
      $("#item-editor-title").textContent = "Log New Found Item";
      $("#item-editor-sub").textContent = "Saving automatically checks active student lost reports for matches.";
      $("#item-editor-submit").textContent = "Save Found Item";
      $("#item-status-field").classList.add("hidden");
      $("#item-date").value = date;
      $("#item-time").value = time;
      state.editorItemImages = [];
      renderExistingItemPhotos(null);
      $("#item-images-label").textContent = "Photos (Optional · up to 5 images, max 5 MB each)";
    }

    $("#item-editor-modal").showModal();
  }

  async function enterConsole(admin) {
    state.admin = admin;
    renderAuthState();
    const role = admin.role || "admin";
    const allowed = allowedTabsForRole(role);
    const startTab = allowed[0] || "users";
    if (role !== "ac_reviewer") {
      try {
        await loadLookups();
      } catch (err) {
        showToast(err.message, true);
      }
    }
    switchTab(startTab);
  }

  async function bootstrap() {
    renderFooterInfo();
    try {
      const me = await apiFetch("/auth/me", {}, false);
      await enterConsole(me);
    } catch {
      state.admin = null;
      renderAuthState();
    }
  }

  // Event wiring
  $("#admin-login-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    const btn = e.submitter || $("button[type=submit]", form);
    setAlert($("#admin-login-alert"), "");
    setButtonLoading(btn, true, "Signing in…");
    try {
      const data = await apiFetch("/auth/login", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          name: $("#admin-name").value.trim(),
          password: $("#admin-password").value,
        }),
      }, false);
      await ensureCsrfToken(true);
      await enterConsole(data.admin);
      showToast(`Signed in as ${data.admin.name}.`);
    } catch (err) {
      setAlert($("#admin-login-alert"), err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  $("#admin-logout-btn").addEventListener("click", async () => {
    try {
      await apiFetch("/auth/logout", { method: "POST" }, false);
    } finally {
      await ensureCsrfToken(true).catch(() => { state.csrfToken = null; });
      state.admin = null;
      renderAuthState();
      showToast("Signed out.");
    }
  });

  $$(".nav-tab").forEach((btn) => {
    btn.addEventListener("click", () => switchTab(btn.dataset.tab));
  });

  $("#open-add-item-btn").addEventListener("click", () => openItemEditor(null));
  $("#open-add-item-quick-btn").addEventListener("click", () => openItemEditor(null));

  $("#item-images").addEventListener("change", () => {
    const input = $("#item-images");
    const maxExtra = Math.max(0, MAX_FILES - state.editorItemImages.length);
    for (const file of Array.from(input.files || [])) {
      if (!ALLOWED_MIMES.has(file.type)) {
        showToast("Only JPEG, PNG, or WebP images are allowed.", true);
        continue;
      }
      if (file.size > MAX_BYTES) {
        showToast(`${file.name} exceeds 5 MB limit.`, true);
        continue;
      }
      if (state.newItemFiles.length >= maxExtra) {
        showToast(`Maximum of ${MAX_FILES} photos per item.`, true);
        break;
      }
      state.newItemFiles.push(file);
    }
    input.value = "";
    renderNewItemFilePreviews();
  });

  $("#item-editor-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const alertEl = $("#item-editor-alert");
    setAlert(alertEl, "");

    const editId = $("#edit-item-id").value;
    const title = $("#item-title").value.trim();
    const dateVal = $("#item-date").value;
    const timeVal = $("#item-time").value;
    const { date: today, time: nowTime } = manilaNowParts();

    if (!title) { setAlert(alertEl, "Item title is required.", "error"); return; }
    if (dateVal && dateVal > today) { setAlert(alertEl, "Date found cannot be in the future.", "error"); return; }
    if (dateVal === today && timeVal && timeVal.slice(0, 5) > nowTime) {
      setAlert(alertEl, "Time found cannot be later than current Philippine time.", "error");
      return;
    }

    const btn = $("#item-editor-submit");
    setButtonLoading(btn, true, "Saving…");

    try {
      if (editId) {
        const payload = {
          title,
          category_id: Number($("#item-category").value),
          location_id: Number($("#item-location").value),
          date_found: dateVal || null,
          time_found: timeVal || null,
          submitted_by: $("#item-submitted-by").value.trim() || null,
          description: $("#item-description").value.trim() || null,
          status: $("#item-status-select").value,
        };
        const data = await apiFetch(`/items/update/${editId}`, {
          method: "PATCH",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payload),
        });
        if (state.newItemFiles.length) {
          const imgFd = new FormData();
          for (const file of state.newItemFiles) imgFd.append("images[]", file);
          await apiFetch(`/items/${editId}/images`, { method: "POST", body: imgFd });
        }
        $("#item-editor-modal").close();
        showToast(data.message || `Item #${editId} updated.`);
      } else {
        const fd = new FormData();
        fd.append("title", title);
        fd.append("category_id", $("#item-category").value);
        fd.append("location_id", $("#item-location").value);
        if (dateVal) fd.append("date_found", dateVal);
        if (timeVal) fd.append("time_found", timeVal);
        const sub = $("#item-submitted-by").value.trim();
        if (sub) fd.append("submitted_by", sub);
        const desc = $("#item-description").value.trim();
        if (desc) fd.append("description", desc);
        for (const file of state.newItemFiles) fd.append("images[]", file);

        const data = await apiFetch("/items/add", { method: "POST", body: fd });
        $("#item-editor-modal").close();
        showToast(data.message || "Found item logged.");
      }
      if (state.activeTab === "items") loadItems();
      if (state.activeTab === "dashboard") loadDashboard();
    } catch (err) {
      setAlert(alertEl, err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  // Table filter listeners
  $("#admin-item-search").addEventListener("input", renderFilteredItems);
  $("#admin-item-filter-cat").addEventListener("change", renderFilteredItems);
  $("#admin-item-filter-status").addEventListener("change", renderFilteredItems);
  $("#admin-item-filter-reset").addEventListener("click", () => {
    $("#admin-item-search").value = "";
    $("#admin-item-filter-cat").value = "";
    $("#admin-item-filter-status").value = "";
    renderFilteredItems();
  });

  $("#admin-claim-search").addEventListener("input", renderFilteredClaims);
  $("#admin-claim-filter-status").addEventListener("change", renderFilteredClaims);
  $("#admin-claim-filter-reset").addEventListener("click", () => {
    $("#admin-claim-search").value = "";
    $("#admin-claim-filter-status").value = "";
    renderFilteredClaims();
  });

  $("#admin-report-search").addEventListener("input", renderFilteredReports);
  $("#admin-report-filter-status").addEventListener("change", renderFilteredReports);
  $("#admin-report-filter-reset").addEventListener("click", () => {
    $("#admin-report-search").value = "";
    $("#admin-report-filter-status").value = "";
    renderFilteredReports();
  });

  $("#add-admin-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    const btn = e.submitter || $("button[type=submit]", form);
    const alertEl = $("#add-admin-alert");
    setAlert(alertEl, "");
    setButtonLoading(btn, true, "Creating…");
    try {
      const data = await apiFetch("/admins/add", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          name: $("#new-admin-name").value.trim(),
          role: $("#new-admin-role").value,
          password: $("#new-admin-password").value,
        }),
      });
      setAlert(alertEl, data.message || "Staff account created.", "success");
      form.reset();
      loadAdmins();
    } catch (err) {
      setAlert(alertEl, err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  $("#confirm-ok-btn").addEventListener("click", () => {
    $("#confirm-modal").close();
    if (state.confirmResolver) {
      const r = state.confirmResolver;
      state.confirmResolver = null;
      r(true);
    }
  });

  $("#confirm-modal").addEventListener("close", () => {
    if (state.confirmResolver) {
      const r = state.confirmResolver;
      state.confirmResolver = null;
      r(false);
    }
  });

  // Delegated interactions + backdrop dismiss
  document.addEventListener("click", async (e) => {
    if (e.target.tagName === "DIALOG" && e.target.open) {
      e.target.close();
      return;
    }

    const closeBtn = e.target.closest("[data-close-modal]");
    if (closeBtn) {
      closeBtn.closest("dialog")?.close();
      return;
    }

    const togglePassBtn = e.target.closest("[data-toggle-pass]");
    if (togglePassBtn) {
      const target = document.getElementById(togglePassBtn.dataset.togglePass);
      if (target) {
        const show = target.type === "password";
        target.type = show ? "text" : "password";
        togglePassBtn.setAttribute("aria-label", show ? "Hide password" : "Show password");
      }
      return;
    }

    const kpiBtn = e.target.closest("[data-kpi-tab]");
    if (kpiBtn) {
      const tab = kpiBtn.dataset.kpiTab;
      const filter = kpiBtn.dataset.kpiFilter || "";
      if (tab === "claims") $("#admin-claim-filter-status").value = filter;
      if (tab === "items") $("#admin-item-filter-status").value = filter;
      if (tab === "reports") $("#admin-report-filter-status").value = filter;
      switchTab(tab);
      return;
    }

    const removeNewBtn = e.target.closest("[data-remove-new-item-file]");
    if (removeNewBtn) {
      state.newItemFiles.splice(Number(removeNewBtn.dataset.removeNewItemFile), 1);
      renderNewItemFilePreviews();
      return;
    }

    const deleteImgBtn = e.target.closest("[data-delete-item-image]");
    if (deleteImgBtn) {
      const itemId = deleteImgBtn.dataset.parentItemId;
      const imgId = deleteImgBtn.dataset.deleteItemImage;
      const ok = await confirmAction({
        title: "Delete Item Photo?",
        message: "This permanently removes the photo from this found item record.",
        confirmText: "Delete Photo",
      });
      if (!ok) return;
      try {
        await apiFetch(`/items/${itemId}/images/${imgId}`, { method: "DELETE" });
        state.editorItemImages = state.editorItemImages.filter((im) => String(im.image_id) !== String(imgId));
        renderExistingItemPhotos(itemId);
        showToast("Photo removed.");
        loadItems();
      } catch (err) {
        showToast(err.message, true);
      }
      return;
    }

    const editItemBtn = e.target.closest("[data-edit-item]");
    if (editItemBtn) {
      const item = state.allItems.find((i) => Number(i.item_id) === Number(editItemBtn.dataset.editItem));
      if (item) openItemEditor(item);
      return;
    }

    const itemStatusBtn = e.target.closest("[data-item-status]");
    if (itemStatusBtn) {
      const id = itemStatusBtn.dataset.itemId;
      const status = itemStatusBtn.dataset.itemStatus;
      if (status === "archived") {
        const ok = await confirmAction({
          title: `Archive Found Item #${id}?`,
          message: `Archiving "${itemStatusBtn.dataset.itemTitle || "this item"}" removes it from public search and clears potential matches.`,
          confirmText: "Archive Item",
        });
        if (!ok) return;
      }
      setButtonLoading(itemStatusBtn, true, "Updating…");
      try {
        await apiFetch(`/items/update/${id}`, {
          method: "PATCH",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ status }),
        });
        showToast(`Item #${id} marked ${status}.`);
        loadItems();
      } catch (err) {
        showToast(err.message, true);
        setButtonLoading(itemStatusBtn, false);
      }
      return;
    }

    const inspectClaimBtn = e.target.closest("[data-inspect-claim]");
    if (inspectClaimBtn) {
      inspectClaim(inspectClaimBtn.dataset.inspectClaim);
      return;
    }

    const claimDecisionBtn = e.target.closest("[data-claim-decision]");
    if (claimDecisionBtn) {
      const id = claimDecisionBtn.dataset.claimId;
      const status = claimDecisionBtn.dataset.claimDecision;
      const code = claimDecisionBtn.dataset.claimCode || `#${id}`;
      if (status === "rejected") {
        const ok = await confirmAction({
          title: `Reject Claim ${code}?`,
          message: "The student will be notified that their claim was not approved.",
          confirmText: "Reject Claim",
        });
        if (!ok) return;
      }
      setButtonLoading(claimDecisionBtn, true, "Updating…");
      try {
        await apiFetch(`/claims/update/${id}`, {
          method: "PATCH",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ status }),
        });
        $("#admin-detail-modal").close();
        showToast(`Claim ${code} marked ${status}.`);
        if (state.activeTab === "claims") loadClaims();
        if (state.activeTab === "dashboard") loadDashboard();
      } catch (err) {
        showToast(err.message, true);
        setButtonLoading(claimDecisionBtn, false);
      }
      return;
    }

    const reportMatchesBtn = e.target.closest("[data-admin-matches]");
    if (reportMatchesBtn) {
      inspectReportMatches(reportMatchesBtn.dataset.adminMatches);
      return;
    }

    const reportStatusBtn = e.target.closest("[data-report-status]");
    if (reportStatusBtn) {
      const id = reportStatusBtn.dataset.reportId;
      const status = reportStatusBtn.dataset.reportStatus;
      const code = reportStatusBtn.dataset.reportCode || `#${id}`;
      if (status === "cancelled") {
        const ok = await confirmAction({
          title: `Cancel Lost Report ${code}?`,
          message: "This stops matching and alerts for this student lost report.",
          confirmText: "Cancel Report",
        });
        if (!ok) return;
      }
      setButtonLoading(reportStatusBtn, true, "Updating…");
      try {
        await apiFetch(`/lost-reports/update/${id}`, {
          method: "PATCH",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ status }),
        });
        showToast(`Lost report ${code} marked ${status}.`);
        loadReports();
      } catch (err) {
        showToast(err.message, true);
        setButtonLoading(reportStatusBtn, false);
      }
      return;
    }

    const inspectUserBtn = e.target.closest("[data-inspect-user]");
    if (inspectUserBtn) {
      inspectStudentRegistration(inspectUserBtn.dataset.inspectUser);
      return;
    }

    const reviewUserBtn = e.target.closest("[data-review-user]");
    if (reviewUserBtn) {
      const action = reviewUserBtn.dataset.reviewUser;
      const userId = reviewUserBtn.dataset.userId;
      const userName = reviewUserBtn.dataset.userName || `User #${userId}`;
      if (action === "reject") {
        const ok = await confirmAction({
          title: `Reject Registration for ${userName}?`,
          message: "Their uploaded Student ID image will be purged and they will be notified to resubmit.",
          confirmText: "Reject Registration",
        });
        if (!ok) return;
      }
      setButtonLoading(reviewUserBtn, true, action === "approve" ? "Approving…" : "Rejecting…");
      try {
        const res = await apiFetch(`/registration-requests/${action}/${userId}`, { method: "PATCH" });
        $("#admin-detail-modal").close();
        showToast(res.message || `Registration ${action}d.`);
        if (state.activeTab === "users") loadUsersAndRegistrations();
        if (state.activeTab === "dashboard") loadDashboard();
      } catch (err) {
        showToast(err.message, true);
        setButtonLoading(reviewUserBtn, false);
      }
    }
  });

  bootstrap();
})();
