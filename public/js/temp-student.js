(() => {
  const API = window.location.origin + "/api/public";
  const CAMPUS_OFFICE = {
    desk: "Office of Student Services — Lost & Found Desk",
    building: "Charlie del Rosario Bldg., PUP Sta. Mesa, Manila",
    hours: "Mon–Fri, 8:00 AM – 5:00 PM",
    pickupRule: "Bring your physical PUP Student ID and Claim Code when collecting an approved item.",
  };

  const DRAFT_KEY = "pupspot_lost_report_draft_v1";
  const MAX_FILES = 5;
  const MAX_BYTES = 5 * 1024 * 1024;
  const ALLOWED_MIMES = new Set(["image/jpeg", "image/png", "image/webp"]);
  const PH_PHONE_RE = /^(09|\+639)\d{9}$/;

  const QUESTION_HINTS = {
    1: "State color, brand, model, size, or material.",
    2: "Describe scratches, stickers, keychains, patches, or wear.",
    3: "List items, cards, notes, or pockets inside (skip if not applicable).",
    4: "Mention initials, serial number, lockscreen photo, or distinctive marks.",
    5: "Note if you have a store receipt, box, or proof of purchase.",
  };

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  const state = {
    user: null,
    csrfToken: null,
    categories: [],
    locations: [],
    items: [],
    reports: [],
    reportMatchesCount: new Map(),
    claims: [],
    claimsByItemId: new Map(),
    notifications: [],
    questions: [],
    activeTab: "catalog",
    activeReportIdForMatches: null,
    pendingMatchDeletes: new Map(),
    files: {
      regId: [],
      report: [],
      claimEv: [],
      claimGen: [],
    },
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
    const iso = String(tsStr).trim().replace(" ", "T");
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return String(tsStr).slice(0, 16);
    return d.toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric" })
      + " · "
      + d.toLocaleTimeString("en-US", { hour: "numeric", minute: "2-digit" });
  }

  function formatRelativeTime(tsStr) {
    if (!tsStr) return "";
    const d = new Date(String(tsStr).trim().replace(" ", "T"));
    if (Number.isNaN(d.getTime())) return "";
    const diffSec = Math.round((Date.now() - d.getTime()) / 1000);
    if (diffSec < 60) return "Just now";
    const diffMin = Math.round(diffSec / 60);
    if (diffMin < 60) return `${diffMin}m ago`;
    const diffHr = Math.round(diffMin / 60);
    if (diffHr < 24) return `${diffHr}h ago`;
    const diffDays = Math.round(diffHr / 24);
    if (diffDays < 7) return `${diffDays}d ago`;
    return formatHumanTimestamp(tsStr);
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

  function groupLocationsHtml(locations, placeholder) {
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
      const zone = classifyLocationZone(loc.name);
      buckets.get(zone).push(loc);
    }
    let html = `<option value="">${esc(placeholder)}</option>`;
    for (const zone of zoneOrder) {
      const rows = buckets.get(zone);
      if (!rows.length) continue;
      html += `<optgroup label="${esc(zone)}">`;
      html += rows.map((l) => `<option value="${esc(l.location_id)}">${esc(l.name)}</option>`).join("");
      html += `</optgroup>`;
    }
    return html;
  }

  function formatConfidence(score) {
    const num = Math.round(Number(score || 0));
    if (num >= 85) return { label: `Strong Match · ${num}%`, cls: "status-approved" };
    if (num >= 70) return { label: `Likely Match · ${num}%`, cls: "status-gold" };
    return { label: `Possible Match · ${num}%`, cls: "status-pending" };
  }

  function showToast(msg, { isError = false, undoLabel = "", onUndo = null, duration = 3600 } = {}) {
    const toast = $("#toast");
    const msgEl = $("#toast-message");
    const undoBtn = $("#toast-undo-btn");

    msgEl.textContent = msg;
    toast.classList.toggle("error", isError);
    if (undoLabel && typeof onUndo === "function") {
      undoBtn.textContent = undoLabel;
      undoBtn.classList.remove("hidden");
      undoBtn.onclick = () => {
        clearTimeout(showToast.timer);
        toast.classList.remove("show");
        undoBtn.classList.add("hidden");
        onUndo();
      };
    } else {
      undoBtn.classList.add("hidden");
      undoBtn.onclick = null;
    }

    toast.classList.add("show");
    clearTimeout(showToast.timer);
    showToast.timer = setTimeout(() => {
      toast.classList.remove("show");
      undoBtn.classList.add("hidden");
    }, duration);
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

  function setFieldError(inputId, message) {
    const input = document.getElementById(inputId);
    const errEl = document.getElementById(`err-${inputId}`);
    if (input) {
      if (message) {
        input.setAttribute("aria-invalid", "true");
        if (errEl) input.setAttribute("aria-describedby", errEl.id);
      } else {
        input.removeAttribute("aria-invalid");
        input.removeAttribute("aria-describedby");
      }
    }
    if (errEl) {
      errEl.textContent = message || "";
      errEl.classList.toggle("hidden", !message);
    }
  }

  function clearFormErrors(form) {
    if (!form) return;
    $$("[aria-invalid]", form).forEach((el) => {
      el.removeAttribute("aria-invalid");
      el.removeAttribute("aria-describedby");
    });
    $$(".field-error", form).forEach((el) => {
      el.textContent = "";
      el.classList.add("hidden");
    });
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

  function confirmAction({ title, message, confirmText = "Confirm", cancelText = "Keep Active", danger = true }) {
    return new Promise((resolve) => {
      state.confirmResolver = resolve;
      $("#confirm-modal-title").textContent = title;
      $("#confirm-modal-message").textContent = message;
      const okBtn = $("#confirm-ok-btn");
      const cancelBtn = $("#confirm-cancel-btn");
      okBtn.textContent = confirmText;
      cancelBtn.textContent = cancelText;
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
      if (authSensitive && (res.status === 401 || res.status === 403) && state.user) {
        state.user = null;
        renderAuthState();
        showToast(data.message || "Your session expired. Please sign in again.", { isError: true });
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
    $("#footer-office-line").textContent = `${CAMPUS_OFFICE.desk} · ${CAMPUS_OFFICE.building} · ${CAMPUS_OFFICE.hours}`;
  }

  function renderAuthState() {
    const loggedIn = Boolean(state.user);
    $("#auth-view").classList.toggle("hidden", loggedIn);
    $("#app-view").classList.toggle("hidden", !loggedIn);
    $("#student-nav").classList.toggle("hidden", !loggedIn);
    $("#student-user-bar").classList.toggle("hidden", !loggedIn);

    if (loggedIn) {
      $("#header-student-name").textContent = state.user.full_name || "Student";
      $("#header-student-number").textContent = state.user.student_number || "";
      fillProfileForms(state.user);
      updateReportContactBanner();
    }
  }

  function updateReportContactBanner() {
    if (!state.user) return;
    const pref = state.user.default_contact_pref || "email";
    const dest = pref === "sms"
      ? `SMS · ${state.user.phone_number || "No phone on file"}`
      : `Email · ${state.user.email || "No email on file"}`;
    const strip = $("#report-contact-banner span");
    if (strip) {
      strip.innerHTML = `Match alerts will be sent via <strong>${esc(dest)}</strong>.`;
    }
  }

  function fillProfileForms(user) {
    $("#prof-name").value = user.full_name || "";
    $("#prof-number").value = user.student_number || "";
    $("#prof-email").value = user.email || "";
    $("#prof-phone").value = user.phone_number || "";
    $("#prof-pref").value = user.default_contact_pref || "email";
    syncContactPrefHints("prof");
    $("#prof-current-pass").value = "";
    $("#prof-new-pass").value = "";
    $("#prof-confirm-pass").value = "";
  }

  function syncContactPrefHints(prefix) {
    const pref = $(`#${prefix}-pref`).value;
    const emailReq = $(`#${prefix}-email-req`);
    const phoneReq = $(`#${prefix}-phone-req`);
    if (emailReq) emailReq.textContent = pref === "email" ? "(Required)" : "(Optional)";
    if (phoneReq) phoneReq.textContent = pref === "sms" ? "(Required)" : "(Optional)";
  }

  function switchAuthPanel(mode) {
    const isReset = mode === "reset";
    $("#auth-segmented").classList.toggle("hidden", isReset);
    $("#login-form").classList.toggle("hidden", mode !== "login");
    $("#register-form").classList.toggle("hidden", mode !== "register");
    $("#reset-panel").classList.toggle("hidden", !isReset);

    if (!isReset) {
      $("#auth-tab-login").classList.toggle("active", mode === "login");
      $("#auth-tab-login").setAttribute("aria-selected", mode === "login" ? "true" : "false");
      $("#auth-tab-register").classList.toggle("active", mode === "register");
      $("#auth-tab-register").setAttribute("aria-selected", mode === "register" ? "true" : "false");
    }
  }

  function switchTab(tab, updateHash = true) {
    const validTabs = ["catalog", "report", "reports", "claims", "notifications", "profile"];
    const target = validTabs.includes(tab) ? tab : "catalog";
    state.activeTab = target;

    $$(".nav-tab").forEach((btn) => {
      const active = btn.dataset.tab === target;
      btn.classList.toggle("active", active);
      btn.setAttribute("aria-selected", active ? "true" : "false");
    });
    $("#open-notifications-btn").classList.toggle("active", target === "notifications");
    $("#open-profile-btn").classList.toggle("active", target === "profile");

    $$(".tab-panel").forEach((panel) => {
      panel.classList.toggle("hidden", panel.id !== `tab-${target}`);
    });

    if (updateHash && window.location.hash !== `#${target}`) {
      history.replaceState(null, "", `#${target}`);
    }

    if (target === "catalog") loadItems(true);
    if (target === "report") {
      $("#report-form-layout").classList.remove("hidden");
      $("#report-confirmation-view").classList.add("hidden");
    }
    if (target === "reports") loadReports();
    if (target === "claims") loadClaims();
    if (target === "notifications") loadNotifications();
  }

  function renderCategoryChips() {
    const container = $("#category-chips");
    if (!container) return;
    const current = $("#filter-category").value;
    const topCats = state.categories.slice(0, 6);
    container.innerHTML = [
      `<button class="filter-chip ${current === "" ? "active" : ""}" type="button" data-chip-cat="">All Items</button>`,
      ...topCats.map((c) => `
        <button class="filter-chip ${String(current) === String(c.category_id) ? "active" : ""}" type="button" data-chip-cat="${esc(c.category_id)}">
          ${esc(c.name)}
        </button>`),
    ].join("");
  }

  function populateLookups() {
    const catOpts = state.categories
      .map((c) => `<option value="${esc(c.category_id)}">${esc(c.name)}</option>`)
      .join("");
    $("#filter-category").innerHTML = '<option value="">All categories</option>' + catOpts;
    $("#report-category").innerHTML = '<option value="">Select category</option>' + catOpts;
    $("#filter-location").innerHTML = groupLocationsHtml(state.locations, "All locations");
    $("#report-location").innerHTML = groupLocationsHtml(state.locations, "Select location");
    renderCategoryChips();
  }

  async function loadLookups() {
    const [categories, locations] = await Promise.all([
      apiFetch("/categories"),
      apiFetch("/locations"),
    ]);
    state.categories = Array.isArray(categories) ? categories : [];
    state.locations = Array.isArray(locations) ? locations : [];
    populateLookups();
  }

  function indexClaims(claims) {
    state.claims = Array.isArray(claims) ? claims : [];
    const map = new Map();
    const priority = { approved: 3, pending: 2, rejected: 1 };
    for (const c of state.claims) {
      const id = Number(c.item_id);
      const prev = map.get(id);
      if (!prev || (priority[c.status] || 0) >= (priority[prev.status] || 0)) {
        map.set(id, c);
      }
    }
    state.claimsByItemId = map;
  }

  async function refreshClaimsIndex() {
    try {
      const claims = await apiFetch("/claims");
      indexClaims(claims);
    } catch {
      // Ignore silent preload failure
    }
  }

  function updateCatalogSummary(count) {
    const title = $("#filter-title").value.trim();
    const catId = $("#filter-category").value;
    const locId = $("#filter-location").value;
    const dateVal = $("#filter-date").value;

    const chips = [];
    if (title) chips.push({ key: "title", label: `Search: "${title}"` });
    if (catId) {
      const cat = state.categories.find((c) => String(c.category_id) === String(catId));
      chips.push({ key: "category", label: cat ? cat.name : "Category" });
    }
    if (locId) {
      const loc = state.locations.find((l) => String(l.location_id) === String(locId));
      chips.push({ key: "location", label: loc ? loc.name : "Location" });
    }
    if (dateVal) chips.push({ key: "date", label: formatHumanDate(dateVal) });

    const countBadge = $("#active-filter-count");
    const nonSearchCount = (catId ? 1 : 0) + (locId ? 1 : 0) + (dateVal ? 1 : 0);
    countBadge.textContent = String(nonSearchCount);
    countBadge.classList.toggle("hidden", nonSearchCount === 0);

    $("#catalog-summary").textContent = `${count} unclaimed ${count === 1 ? "item" : "items"} shown`;
    $("#active-filters-chips").innerHTML = chips.map((ch) => `
      <button class="active-chip" type="button" data-clear-filter="${esc(ch.key)}">
        <span>${esc(ch.label)}</span>
        <span aria-hidden="true">×</span>
      </button>
    `).join("");
  }

  function renderCatalogSkeletons() {
    const container = $("#catalog-container");
    container.className = "items-grid";
    container.innerHTML = Array.from({ length: 4 }).map(() => `
      <div class="skeleton-card" aria-hidden="true">
        <div class="skeleton-line w-40"></div>
        <div class="skeleton-line h-lg w-75"></div>
        <div class="skeleton-line w-100"></div>
        <div class="skeleton-line w-75"></div>
      </div>
    `).join("");
  }

  function renderItems(items) {
    const container = $("#catalog-container");
    updateCatalogSummary(items.length);

    if (!items.length) {
      const q = $("#filter-title").value.trim();
      container.className = "";
      container.innerHTML = `
        <div class="state-box">
          <h2>${q ? `No found items match "${esc(q)}"` : "No unclaimed items found"}</h2>
          <p>File a lost report so PUP-SPOT watches incoming campus turn-ins and notifies you if a match arrives.</p>
          <div class="state-actions">
            <button class="btn btn-primary" type="button" data-pivot-report="${esc(q)}">
              ${q ? `Report "${esc(q)}" as Lost` : "Report a Lost Item"}
            </button>
            <button class="btn btn-secondary" type="button" id="empty-reset-filters-btn">Clear Filters</button>
          </div>
        </div>`;
      return;
    }

    container.className = "items-grid";
    container.innerHTML = items.map((item) => {
      const hasImages = Array.isArray(item.images) && item.images.length > 0;
      const existingClaim = state.claimsByItemId.get(Number(item.item_id));
      const hasActiveClaim = existingClaim && (existingClaim.status === "pending" || existingClaim.status === "approved");

      const topBlock = hasImages
        ? `<div class="item-photo">
             <img src="${esc(item.images[0].url)}" alt="${esc(item.title)}">
             ${item.images.length > 1 ? `<span class="photo-count tabular">${item.images.length} photos</span>` : ""}
           </div>`
        : `<div class="item-category-band">
             <span class="item-category-label">
               <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
               <span>${esc(item.category_name || "Found Item")}</span>
             </span>
             <span>Verify by description</span>
           </div>`;

      const claimBadge = hasActiveClaim
        ? `<div class="item-meta">
             <span class="status-pill status-${esc(existingClaim.status)}">Your Claim: ${esc(existingClaim.status)}</span>
           </div>`
        : "";

      const actionBtn = hasActiveClaim
        ? `<button class="btn btn-secondary btn-sm" type="button" data-view-claim="${esc(existingClaim.claim_id)}">View Your Claim</button>`
        : `<button class="btn btn-secondary btn-sm" type="button" data-view-item="${esc(item.item_id)}">View &amp; Claim</button>`;

      return `
        <article class="item-card">
          ${topBlock}
          <div class="item-body">
            ${hasImages ? `<div class="item-meta"><span class="category-tag">${esc(item.category_name || "Uncategorized")}</span></div>` : ""}
            ${claimBadge}
            <h2 class="item-title">${esc(item.title)}</h2>
            <p class="item-desc">${esc(item.description || "No description provided.")}</p>
            <div class="item-facts tabular">
              <div>Found at <strong>${esc(item.location_found || "Campus")}</strong></div>
              <div>${esc(formatHumanDate(item.date_found, item.time_found))}</div>
            </div>
          </div>
          <div class="item-actions">
            ${actionBtn}
          </div>
        </article>`;
    }).join("");
  }

  async function loadItems(useFilters = false) {
    renderCatalogSkeletons();
    try {
      let path = "/items";
      if (useFilters) {
        const params = new URLSearchParams();
        const title = $("#filter-title").value.trim();
        const categoryId = $("#filter-category").value;
        const locationId = $("#filter-location").value;
        const dateFound = $("#filter-date").value;
        if (title) params.set("title", title);
        if (categoryId) params.set("category_id", categoryId);
        if (locationId) params.set("location_id", locationId);
        if (dateFound) params.set("date_found", dateFound);
        const qs = params.toString();
        if (qs) path = `/items/search?${qs}`;
      }
      const items = await apiFetch(path);
      state.items = Array.isArray(items) ? items : [];
      renderItems(state.items);
    } catch (err) {
      const container = $("#catalog-container");
      container.className = "";
      container.innerHTML = `<div class="state-box"><h2>Unable to load found items</h2><p>${esc(err.message)}</p></div>`;
    }
  }

  function openItemModal(item) {
    const existingClaim = state.claimsByItemId.get(Number(item.item_id));
    const hasActiveClaim = existingClaim && (existingClaim.status === "pending" || existingClaim.status === "approved");

    $("#item-modal-title").textContent = item.title || "Found Item";
    $("#item-modal-sub").textContent = `${item.category_name || "Item"} · Found at ${item.location_found || "campus"}`;

    const imagesHtml = Array.isArray(item.images) && item.images.length
      ? `<h3 style="font-size:14px;margin-top:14px">Photos</h3>
         <div class="gallery">${item.images.map((img) => `<img src="${esc(img.url)}" alt="${esc(item.title)}">`).join("")}</div>`
      : "";

    $("#item-modal-body").innerHTML = `
      <dl class="detail-list">
        <div><dt>Category</dt><dd>${esc(item.category_name || "—")}</dd></div>
        <div><dt>Location Found</dt><dd>${esc(item.location_found || "—")}</dd></div>
        <div><dt>Date &amp; Time Found</dt><dd class="tabular">${esc(formatHumanDate(item.date_found, item.time_found))}</dd></div>
        <div><dt>Status</dt><dd><span class="status-pill status-${esc(item.status || "unclaimed")}">${esc(item.status || "unclaimed")}</span></dd></div>
      </dl>
      <h3 style="font-size:14px;margin-bottom:4px">Item Description</h3>
      <p style="margin-bottom:14px">${esc(item.description || "No description provided.")}</p>
      <div class="privacy-note">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
        <span>To claim this item, answer a few ownership questions so the PUP Lost &amp; Found desk can confirm it belongs to you.</span>
      </div>
      ${imagesHtml}
    `;

    $("#item-modal-foot").innerHTML = `
      <button class="btn btn-secondary" type="button" data-close-modal>Close</button>
      ${hasActiveClaim
        ? `<button class="btn btn-primary" type="button" id="modal-view-existing-claim-btn">View Your Claim (${esc(existingClaim.status)})</button>`
        : `<button class="btn btn-primary" type="button" id="modal-claim-btn">Submit Ownership Claim</button>`}
    `;

    if (hasActiveClaim) {
      $("#modal-view-existing-claim-btn").addEventListener("click", () => {
        $("#item-modal").close();
        openClaimDetailModal(existingClaim.claim_id);
      });
    } else {
      $("#modal-claim-btn").addEventListener("click", () => {
        $("#item-modal").close();
        openClaimModal(item);
      });
    }
    $("#item-modal").showModal();
  }

  async function openClaimModal(item) {
    $("#claim-item-id").value = item.item_id;
    $("#claim-modal-title").textContent = `Claim: ${item.title}`;
    $("#claim-form").reset();
    $("#claim-item-id").value = item.item_id;
    state.files.claimEv = [];
    state.files.claimGen = [];
    renderPreviewList("claimEv", "claim-evidence-preview");
    renderPreviewList("claimGen", "claim-general-preview");
    setAlert($("#claim-alert"), "");

    $("#claim-item-context").innerHTML = `
      <dl class="detail-list">
        <div><dt>Found Item</dt><dd>${esc(item.title)}</dd></div>
        <div><dt>Location Found</dt><dd>${esc(item.location_found || "Campus")}</dd></div>
        <div><dt>Category</dt><dd>${esc(item.category_name || "—")}</dd></div>
        <div><dt>Date Found</dt><dd class="tabular">${esc(formatHumanDate(item.date_found, item.time_found))}</dd></div>
      </dl>
    `;

    if (!state.questions.length) {
      try {
        const qs = await apiFetch("/claims/evidence-questions");
        state.questions = Array.isArray(qs) ? qs : [];
      } catch (err) {
        showToast(err.message, { isError: true });
        return;
      }
    }

    const textQuestions = state.questions.filter((q) => Number(q.question_id) !== 6);
    const q6 = state.questions.find((q) => Number(q.question_id) === 6);
    if (q6) {
      $("#claim-q6-label").textContent = `6. ${q6.label} of Ownership (Optional · up to 5 images, max 5 MB each)`;
    }

    $("#claim-questions-container").innerHTML = textQuestions.map((q) => `
      <div class="field span-2">
        <label for="q-${esc(q.question_id)}">${esc(q.question_id)}. ${esc(q.label)}</label>
        <textarea id="q-${esc(q.question_id)}" class="textarea" data-question-id="${esc(q.question_id)}" maxlength="2000"
          placeholder="${esc(QUESTION_HINTS[Number(q.question_id)] || "Provide identifying details if applicable")}"></textarea>
      </div>
    `).join("");

    $("#claim-modal").showModal();
  }

  async function refreshActiveReportMatchCounts() {
    const active = state.reports.filter((r) => r.status === "active");
    const counts = new Map();
    await Promise.all(active.map(async (r) => {
      try {
        const matches = await apiFetch(`/lost-reports/${r.lost_report_id}/matches`);
        counts.set(Number(r.lost_report_id), Array.isArray(matches) ? matches.length : 0);
      } catch {
        counts.set(Number(r.lost_report_id), 0);
      }
    }));
    state.reportMatchesCount = counts;
    let totalMatches = 0;
    for (const c of counts.values()) totalMatches += c;
    const navBadge = $("#matches-nav-badge");
    navBadge.textContent = String(totalMatches);
    navBadge.classList.toggle("hidden", totalMatches === 0);
  }

  async function loadReports() {
    const container = $("#reports-container");
    container.innerHTML = `<div class="case-list">${Array.from({ length: 2 }).map(() => `<div class="skeleton-card"><div class="skeleton-line w-40"></div><div class="skeleton-line h-lg w-75"></div><div class="skeleton-line w-100"></div></div>`).join("")}</div>`;

    try {
      const reports = await apiFetch("/lost-reports");
      state.reports = Array.isArray(reports) ? reports : [];
      if (!state.reports.length) {
        container.innerHTML = `
          <div class="state-box">
            <h2>No lost reports yet</h2>
            <p>Submit a lost report whenever you misplace an item so PUP-SPOT can watch incoming turn-ins for you.</p>
            <div class="state-actions">
              <button class="btn btn-primary" type="button" data-jump-tab="report">Report a Lost Item</button>
            </div>
          </div>`;
        return;
      }

      await refreshActiveReportMatchCounts();

      container.innerHTML = `<div class="case-list">${state.reports.map((r) => {
        const matchCount = state.reportMatchesCount.get(Number(r.lost_report_id)) || 0;
        const matchBanner = r.status === "active" && matchCount > 0
          ? `<div class="match-banner">
               <span>${matchCount} ${matchCount === 1 ? "Possible Match Found" : "Possible Matches Found"}</span>
               <button class="btn btn-primary btn-sm" type="button" data-view-matches="${esc(r.lost_report_id)}">Inspect</button>
             </div>`
          : "";

        return `
          <article class="case-card">
            <div class="case-head">
              <span class="code-text">${esc(r.report_code)}</span>
              <span class="status-pill status-${esc(r.status)}">${esc(r.status)}</span>
            </div>
            <h2 class="case-title">${esc(r.title)}</h2>
            <p class="item-desc">${esc(r.description || "No description provided.")}</p>
            <div class="case-meta tabular">
              <span>${esc(r.category_name || "Uncategorized")}</span>
              <span>${esc(r.location_lost || "Campus")}</span>
              <span>${esc(formatHumanDate(r.date_lost, r.time_lost))}</span>
            </div>
            ${matchBanner}
            <div class="case-foot">
              ${r.status === "active"
                ? `<button class="btn btn-secondary btn-sm" type="button" data-view-matches="${esc(r.lost_report_id)}">
                     ${matchCount > 0 ? `View Matches (${matchCount})` : "Check Matches"}
                   </button>`
                : `<span class="field-hint">No longer matching</span>`}
              ${r.status === "active"
                ? `<button class="btn btn-danger btn-sm" type="button" data-cancel-report="${esc(r.lost_report_id)}" data-report-code="${esc(r.report_code)}">Cancel Report</button>`
                : ""}
            </div>
          </article>`;
      }).join("")}</div>`;
    } catch (err) {
      container.innerHTML = `<div class="state-box"><h2>Unable to load reports</h2><p>${esc(err.message)}</p></div>`;
    }
  }

  function renderMatchCardHtml(m, reportId) {
    const conf = formatConfidence(m.semantic_score);
    const existingClaim = state.claimsByItemId.get(Number(m.item_id));
    const hasActiveClaim = existingClaim && (existingClaim.status === "pending" || existingClaim.status === "approved");
    const thumb = Array.isArray(m.images) && m.images[0]?.url
      ? `<img src="${esc(m.images[0].url)}" alt="${esc(m.title)}">`
      : `<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>`;

    const claimBtn = hasActiveClaim
      ? `<button class="btn btn-secondary btn-sm" type="button" data-view-claim="${esc(existingClaim.claim_id)}">Your Claim: ${esc(existingClaim.status)}</button>`
      : `<button class="btn btn-primary btn-sm" type="button" data-match-claim="${esc(m.item_id)}" data-match-title="${esc(m.title)}" data-match-loc="${esc(m.location_found || "")}" data-match-cat="${esc(m.category_name || "")}" data-match-date="${esc(m.date_found || "")}" data-match-time="${esc(m.time_found || "")}">Claim This Item</button>`;

    return `
      <div class="match-card" data-match-card="${esc(m.match_id)}">
        <div class="match-thumb">${thumb}</div>
        <div style="flex:1;min-width:0">
          <div class="item-meta" style="margin-bottom:6px">
            <h3 style="font-size:15.5px">${esc(m.title)}</h3>
            <span class="status-pill ${esc(conf.cls)} tabular">${esc(conf.label)}</span>
          </div>
          <p class="field-hint" style="margin-bottom:6px">${esc(m.description || "No description provided.")}</p>
          <p class="field-hint tabular" style="margin-bottom:10px">
            ${esc(m.category_name || "—")} · Found at ${esc(m.location_found || "—")} · ${esc(formatHumanDate(m.date_found, m.time_found))}
          </p>
          <div class="row-actions">
            ${claimBtn}
            <button class="btn btn-secondary btn-sm" type="button" data-match-detail="${esc(m.item_id)}">View Details</button>
            <button class="btn btn-ghost btn-sm" type="button" data-dismiss-match="${esc(m.match_id)}" data-dismiss-report="${esc(reportId)}">Not My Item</button>
          </div>
        </div>
      </div>`;
  }

  async function openMatchesModal(reportId) {
    state.activeReportIdForMatches = reportId;
    const report = state.reports.find((r) => Number(r.lost_report_id) === Number(reportId));
    $("#detail-modal-title").textContent = `Possible Matches (${report?.report_code || `#${reportId}`})`;
    $("#detail-modal-sub").textContent = report ? report.title : "Found items resembling your lost report";
    $("#detail-modal-body").innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div><div class="skeleton-line w-100"></div></div>`;
    $("#detail-modal-foot").innerHTML = `<button class="btn btn-secondary" type="button" data-close-modal>Close</button>`;
    $("#detail-modal").showModal();

    try {
      const matches = await apiFetch(`/lost-reports/${reportId}/matches`);
      const visible = (Array.isArray(matches) ? matches : [])
        .filter((m) => !state.pendingMatchDeletes.has(String(m.match_id)));

      if (!visible.length) {
        $("#detail-modal-body").innerHTML = `
          <div class="state-box">
            <h2>No matches right now</h2>
            <p>Whenever a newly turned-in item resembles your report, it will appear here and trigger an alert.</p>
          </div>`;
        return;
      }
      $("#detail-modal-body").innerHTML = visible.map((m) => renderMatchCardHtml(m, reportId)).join("");
    } catch (err) {
      $("#detail-modal-body").innerHTML = `<div class="alert alert-error">${esc(err.message)}</div>`;
    }
  }

  async function loadClaims() {
    const container = $("#claims-container");
    container.innerHTML = `<div class="case-list">${Array.from({ length: 2 }).map(() => `<div class="skeleton-card"><div class="skeleton-line w-40"></div><div class="skeleton-line h-lg w-75"></div></div>`).join("")}</div>`;

    try {
      const claims = await apiFetch("/claims");
      indexClaims(claims);
      if (!state.claims.length) {
        container.innerHTML = `
          <div class="state-box">
            <h2>No claims submitted yet</h2>
            <p>Browse unclaimed found items and submit ownership details when you spot your property.</p>
            <div class="state-actions">
              <button class="btn btn-primary" type="button" data-jump-tab="catalog">Browse Found Items</button>
            </div>
          </div>`;
        return;
      }

      container.innerHTML = `<div class="case-list">${state.claims.map((c) => `
        <article class="case-card">
          <div class="case-head">
            <span class="code-text">${esc(c.claim_code)}</span>
            <span class="status-pill status-${esc(c.status)}">${esc(c.status)}</span>
          </div>
          <h2 class="case-title">${esc(c.item_title || `Item #${c.item_id}`)}</h2>
          <div class="case-meta tabular">
            <span>Location: ${esc(c.item_location || "Campus")}</span>
            <span>Submitted ${esc(formatHumanTimestamp(c.created_at))}</span>
          </div>
          <div class="case-foot">
            <span class="field-hint">${c.status === "approved" ? "Ready for office pickup" : c.status === "pending" ? "Awaiting office review" : "Closed"}</span>
            <button class="btn btn-secondary btn-sm" type="button" data-view-claim="${esc(c.claim_id)}">View Progress &amp; Evidence</button>
          </div>
        </article>
      `).join("")}</div>`;
    } catch (err) {
      container.innerHTML = `<div class="state-box"><h2>Unable to load claims</h2><p>${esc(err.message)}</p></div>`;
    }
  }

  async function openClaimDetailModal(claimId) {
    $("#detail-modal-title").textContent = "Claim Evidence & Status";
    $("#detail-modal-sub").textContent = "";
    $("#detail-modal-body").innerHTML = `<div class="skeleton-card"><div class="skeleton-line w-75"></div><div class="skeleton-line w-100"></div></div>`;
    $("#detail-modal-foot").innerHTML = `<button class="btn btn-secondary" type="button" data-close-modal>Close</button>`;
    $("#detail-modal").showModal();

    try {
      const claim = await apiFetch(`/claims/${claimId}`);
      $("#detail-modal-title").textContent = `Claim ${claim.claim_code}`;
      $("#detail-modal-sub").textContent = claim.item_title || "";

      const step1Cls = "done";
      const step2Cls = claim.status === "pending" ? "current" : "done";
      const step3Cls = claim.status === "approved" ? "done" : claim.status === "rejected" ? "rejected" : "";
      const step3Label = claim.status === "approved"
        ? "Approved · Ready for Pickup"
        : claim.status === "rejected"
          ? "Claim Not Approved"
          : "Campus Pickup";

      const pickupHtml = claim.status === "approved"
        ? `<div class="pickup-callout">
             <strong>Ready for In-Person Pickup</strong>
             <div>${esc(CAMPUS_OFFICE.desk)} · ${esc(CAMPUS_OFFICE.building)} (${esc(CAMPUS_OFFICE.hours)}).</div>
             <div style="margin-top:4px">${esc(CAMPUS_OFFICE.pickupRule)} Reference: <span class="code-text">${esc(claim.claim_code)}</span></div>
           </div>`
        : claim.status === "pending"
          ? `<div class="pickup-callout">
               <strong>Under Lost &amp; Found Verification</strong>
               <div>${esc(CAMPUS_OFFICE.pickupRule)} We will notify you as soon as review finishes.</div>
             </div>`
          : "";

      const evidenceHtml = Array.isArray(claim.evidence) && claim.evidence.length
        ? claim.evidence.map((ev) => `
          <div class="evidence-item">
            <div class="evidence-q">${esc(ev.question || `Question ${ev.question_id}`)}</div>
            ${ev.answer ? `<div class="evidence-a">${esc(ev.answer)}</div>` : ""}
            ${Array.isArray(ev.images) && ev.images.length
              ? `<div class="gallery">${ev.images.map((img) => `<img src="${esc(img.url)}" alt="Evidence photo">`).join("")}</div>`
              : ""}
          </div>`).join("")
        : `<p class="field-hint">No evidence entries recorded.</p>`;

      const claimPhotosHtml = Array.isArray(claim.images) && claim.images.length
        ? `<h3 style="font-size:14px;margin:14px 0 6px">Additional Claim Photos</h3><div class="gallery">${claim.images.map((img) => `<img src="${esc(img.url)}" alt="Claim photo">`).join("")}</div>`
        : "";

      $("#detail-modal-body").innerHTML = `
        <div class="claim-steps">
          <div class="claim-step ${step1Cls}"><strong>1. Submitted</strong><span class="tabular">${esc(formatHumanTimestamp(claim.created_at))}</span></div>
          <div class="claim-step ${step2Cls}"><strong>2. Verification</strong><span>${claim.status === "pending" ? "In review" : "Completed"}</span></div>
          <div class="claim-step ${step3Cls}"><strong>3. ${esc(step3Label)}</strong><span>${claim.status === "approved" ? "Visit desk" : claim.status === "rejected" ? "See desk if needed" : "Pending review"}</span></div>
        </div>
        ${pickupHtml}
        <dl class="detail-list">
          <div><dt>Status</dt><dd><span class="status-pill status-${esc(claim.status)}">${esc(claim.status)}</span></dd></div>
          <div><dt>Item</dt><dd>${esc(claim.item_title || "—")}</dd></div>
          <div><dt>Location Found</dt><dd>${esc(claim.item_location || "—")}</dd></div>
          <div><dt>Submitted</dt><dd class="tabular">${esc(formatHumanTimestamp(claim.created_at))}</dd></div>
        </dl>
        <h3 style="font-size:14px;margin-bottom:8px">Submitted Ownership Proof</h3>
        ${evidenceHtml}
        ${claimPhotosHtml}
      `;
    } catch (err) {
      $("#detail-modal-body").innerHTML = `<div class="alert alert-error">${esc(err.message)}</div>`;
    }
  }

  async function refreshUnreadCount() {
    try {
      const res = await apiFetch("/notifications/unread-count");
      const count = Number(res.unread || 0);
      const badge = $("#notif-badge");
      badge.textContent = String(count);
      badge.classList.toggle("hidden", count === 0);
      $("#notif-sr-label").textContent = `${count} unread notifications`;
      $("#mark-all-read-btn").disabled = count === 0;
    } catch {
      // Ignore badge error if logged out
    }
  }

  async function loadNotifications() {
    const container = $("#notifications-container");
    container.innerHTML = `<div class="notif-list"><div class="skeleton-card"><div class="skeleton-line w-75"></div><div class="skeleton-line w-40"></div></div></div>`;

    try {
      const rows = await apiFetch("/notifications");
      state.notifications = Array.isArray(rows) ? rows : [];
      if (!state.notifications.length) {
        const pref = state.user?.default_contact_pref === "sms"
          ? `SMS (${state.user.phone_number || "not set"})`
          : `Email (${state.user?.email || "not set"})`;
        container.innerHTML = `
          <div class="state-box">
            <h2>All caught up</h2>
            <p>We'll notify you here and via <strong>${esc(pref)}</strong> when a match or claim update arrives.</p>
            <div class="state-actions">
              <button class="btn btn-secondary" type="button" data-jump-tab="profile">Update Alert Preference</button>
            </div>
          </div>`;
        $("#mark-all-read-btn").disabled = true;
        return;
      }

      const unreadCount = state.notifications.filter((n) => n.status === "unread").length;
      $("#mark-all-read-btn").disabled = unreadCount === 0;

      container.innerHTML = `<div class="notif-list">${state.notifications.map((n) => `
        <div class="notif-item ${n.status === "unread" ? "unread" : ""}">
          <div>
            <div>${n.status === "unread" ? '<span class="unread-dot" aria-hidden="true"></span>' : ""}${esc(n.description)}</div>
            <div class="field-hint tabular" style="margin-top:3px">${esc(formatRelativeTime(n.created_at) || formatHumanTimestamp(n.created_at))}</div>
          </div>
          ${n.status === "unread" ? `<button class="btn btn-secondary btn-sm" type="button" data-read-notif="${esc(n.notification_id)}">Mark read</button>` : ""}
        </div>`).join("")}</div>`;
      refreshUnreadCount();
    } catch (err) {
      container.innerHTML = `<div class="state-box"><h2>Unable to load notifications</h2><p>${esc(err.message)}</p></div>`;
    }
  }

  function renderPreviewList(fileKey, containerId, summaryLabelId) {
    const files = state.files[fileKey] || [];
    const container = document.getElementById(containerId);
    if (!container) return;
    if (summaryLabelId) {
      const labelEl = document.getElementById(summaryLabelId);
      if (labelEl) {
        labelEl.textContent = files.length ? `${files[0].name}` : "Upload a clear photo of your student ID";
      }
    }
    container.innerHTML = files.map((file, idx) => {
      const url = URL.createObjectURL(file);
      return `
        <span class="preview-chip">
          <img src="${url}" alt="${esc(file.name)}">
          <span>${esc(file.name)}</span>
          <button class="preview-remove" type="button" data-remove-file="${esc(fileKey)}" data-file-index="${idx}" aria-label="Remove ${esc(file.name)}">×</button>
        </span>`;
    }).join("");
    $$("img", container).forEach((img) => {
      img.addEventListener("load", () => URL.revokeObjectURL(img.src), { once: true });
    });
  }

  function bindFilePicker(inputId, fileKey, previewId, maxAllowed, errorId, summaryLabelId) {
    const input = document.getElementById(inputId);
    if (!input) return;
    input.addEventListener("change", () => {
      if (errorId) setFieldError(errorId.replace(/^err-/, ""), "");
      const incoming = Array.from(input.files || []);
      const accepted = maxAllowed === 1 ? [] : [...state.files[fileKey]];
      for (const file of incoming) {
        if (!ALLOWED_MIMES.has(file.type)) {
          showToast("Only JPEG, PNG, or WebP images are allowed.", { isError: true });
          continue;
        }
        if (file.size > MAX_BYTES) {
          showToast(`${file.name} exceeds the 5 MB file size limit.`, { isError: true });
          continue;
        }
        if (accepted.length >= maxAllowed) {
          showToast(`Maximum of ${maxAllowed} ${maxAllowed === 1 ? "image" : "images"} allowed.`, { isError: true });
          break;
        }
        accepted.push(file);
      }
      state.files[fileKey] = accepted;
      input.value = "";
      renderPreviewList(fileKey, previewId, summaryLabelId);
    });
  }

  function openHelpModal() {
    $("#help-modal-body").innerHTML = `
      <ol class="auth-steps" style="margin-top:0;padding-top:0;border-top:0">
        <li style="color:var(--ink)">
          <span class="auth-step-dot" style="background:var(--maroon-tint);color:var(--maroon);border-color:#e6b8c1" aria-hidden="true">1</span>
          <span><strong>Check Found Items or Report Missing Property:</strong> Filter items turned in across campus, or submit a Lost Report for automatic match alerts.</span>
        </li>
        <li style="color:var(--ink)">
          <span class="auth-step-dot" style="background:var(--maroon-tint);color:var(--maroon);border-color:#e6b8c1" aria-hidden="true">2</span>
          <span><strong>Prove Ownership:</strong> Answer descriptive questions or attach old photos/receipts so staff can verify the item is yours.</span>
        </li>
        <li style="color:var(--ink)">
          <span class="auth-step-dot" style="background:var(--maroon-tint);color:var(--maroon);border-color:#e6b8c1" aria-hidden="true">3</span>
          <span><strong>Collect on Campus:</strong> Once approved, visit ${esc(CAMPUS_OFFICE.desk)} (${esc(CAMPUS_OFFICE.building)}, ${esc(CAMPUS_OFFICE.hours)}). ${esc(CAMPUS_OFFICE.pickupRule)}</span>
        </li>
      </ol>
      <div class="privacy-note" style="margin-top:16px">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
        <span>Student ID images uploaded during registration are automatically deleted from storage once your account or claim is reviewed.</span>
      </div>
    `;
    $("#help-modal").showModal();
  }

  function saveDraft() {
    try {
      sessionStorage.setItem(DRAFT_KEY, JSON.stringify({
        title: $("#report-title").value,
        category_id: $("#report-category").value,
        location_id: $("#report-location").value,
        description: $("#report-description").value,
      }));
    } catch {
      // Ignore storage quota errors
    }
  }

  function restoreDraft() {
    try {
      const raw = sessionStorage.getItem(DRAFT_KEY);
      if (!raw) return;
      const d = JSON.parse(raw);
      if (d.title) $("#report-title").value = d.title;
      if (d.category_id) $("#report-category").value = d.category_id;
      if (d.location_id) $("#report-location").value = d.location_id;
      if (d.description) $("#report-description").value = d.description;
    } catch {
      // Ignore corrupt draft
    }
  }

  function setManilaDateLimits() {
    const { date, time } = manilaNowParts();
    $("#filter-date").max = date;
    $("#report-date").max = date;
    if (!$("#report-date").value) $("#report-date").value = date;
    if (!$("#report-time").value) $("#report-time").value = time;
  }

  async function flushPendingMatchDeletes() {
    const entries = Array.from(state.pendingMatchDeletes.entries());
    state.pendingMatchDeletes.clear();
    for (const [matchId, pending] of entries) {
      clearTimeout(pending.timer);
      try {
        await apiFetch(`/lost-reports/${pending.reportId}/matches/${matchId}`, { method: "DELETE" });
      } catch {
        // Ignore cleanup errors
      }
    }
  }

  function scheduleMatchDismissal(reportId, matchId) {
    const card = document.querySelector(`[data-match-card="${matchId}"]`);
    if (card) card.classList.add("hidden");

    const timer = setTimeout(async () => {
      state.pendingMatchDeletes.delete(String(matchId));
      try {
        await apiFetch(`/lost-reports/${reportId}/matches/${matchId}`, { method: "DELETE" });
        await refreshActiveReportMatchCounts();
        if (state.activeTab === "reports") loadReports();
      } catch (err) {
        if (card) card.classList.remove("hidden");
        showToast(err.message, { isError: true });
      }
    }, 6000);

    state.pendingMatchDeletes.set(String(matchId), { reportId, timer });

    showToast("Match hidden from your list.", {
      duration: 6000,
      undoLabel: "Undo",
      onUndo: () => {
        const item = state.pendingMatchDeletes.get(String(matchId));
        if (item) {
          clearTimeout(item.timer);
          state.pendingMatchDeletes.delete(String(matchId));
        }
        if (card) card.classList.remove("hidden");
      },
    });
  }

  async function enterApp(user) {
    state.user = user;
    renderAuthState();
    setManilaDateLimits();
    try {
      await Promise.all([
        loadLookups(),
        refreshClaimsIndex(),
        apiFetch("/lost-reports").then((r) => { state.reports = Array.isArray(r) ? r : []; }).catch(() => {}),
      ]);
      await refreshActiveReportMatchCounts();
    } catch (err) {
      showToast(err.message, { isError: true });
    }
    restoreDraft();
    const initialTab = window.location.hash.replace("#", "") || "catalog";
    switchTab(initialTab, false);
    await refreshUnreadCount();
  }

  async function bootstrap() {
    renderFooterInfo();
    setManilaDateLimits();
    try {
      const me = await apiFetch("/auth/me", {}, false);
      await enterApp(me);
    } catch {
      state.user = null;
      renderAuthState();
    }
  }

  // Event wiring
  $$("[data-auth-mode]").forEach((btn) => {
    btn.addEventListener("click", () => switchAuthPanel(btn.dataset.authMode));
  });

  $("#open-forgot-btn").addEventListener("click", () => {
    $("#reset-password-form").classList.add("hidden");
    setAlert($("#forgot-alert"), "");
    setAlert($("#reset-alert"), "");
    switchAuthPanel("reset");
  });

  $("#back-to-login-btn").addEventListener("click", () => switchAuthPanel("login"));
  $("#show-reset-step2-btn").addEventListener("click", () => {
    $("#reset-password-form").classList.remove("hidden");
  });

  $("#reg-pref").addEventListener("change", () => syncContactPrefHints("reg"));
  $("#prof-pref").addEventListener("change", () => syncContactPrefHints("prof"));

  bindFilePicker("reg-id", "regId", "reg-id-preview", 1, "err-reg-id", "reg-id-label");
  bindFilePicker("report-images", "report", "report-images-preview", MAX_FILES, "err-report-images");
  bindFilePicker("claim-evidence-images", "claimEv", "claim-evidence-preview", MAX_FILES);
  bindFilePicker("claim-general-images", "claimGen", "claim-general-preview", MAX_FILES);

  $("#login-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    clearFormErrors(form);
    setAlert($("#login-alert"), "");
    const identifier = $("#login-identifier").value.trim();
    const password = $("#login-password").value;
    let invalid = false;
    if (!identifier) { setFieldError("login-identifier", "Enter your email or student number."); invalid = true; }
    if (!password) { setFieldError("login-password", "Enter your password."); invalid = true; }
    if (invalid) return;

    const btn = e.submitter || $("button[type=submit]", form);
    setButtonLoading(btn, true, "Signing in…");
    try {
      const data = await apiFetch("/auth/login", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ identifier, password }),
      }, false);
      await ensureCsrfToken(true);
      await enterApp(data.user);
      showToast(`Signed in as ${data.user.full_name}.`);
    } catch (err) {
      setAlert($("#login-alert"), err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  $("#register-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    clearFormErrors(form);
    setAlert($("#register-alert"), "");

    const fullName = $("#reg-name").value.trim();
    const studentNum = $("#reg-number").value.trim();
    const pref = $("#reg-pref").value;
    const email = $("#reg-email").value.trim();
    const phone = $("#reg-phone").value.trim();
    const pass = $("#reg-pass").value;
    const confirm = $("#reg-confirm").value;
    let invalid = false;

    if (!fullName) { setFieldError("reg-name", "Full name is required."); invalid = true; }
    if (!studentNum) { setFieldError("reg-number", "Student number is required."); invalid = true; }
    if (pref === "email" && !email) { setFieldError("reg-email", "Email is required when Email alerts are selected."); invalid = true; }
    if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { setFieldError("reg-email", "Enter a valid email address."); invalid = true; }
    if (pref === "sms" && !phone) { setFieldError("reg-phone", "Phone number is required when SMS alerts are selected."); invalid = true; }
    if (phone && !PH_PHONE_RE.test(phone)) { setFieldError("reg-phone", "Use 09XXXXXXXXX or +639XXXXXXXXX."); invalid = true; }
    if (pass.length < 8) { setFieldError("reg-pass", "Password must be at least 8 characters."); invalid = true; }
    if (confirm !== pass) { setFieldError("reg-confirm", "Passwords do not match."); invalid = true; }
    if (!state.files.regId.length) { setFieldError("reg-id", "Upload one clear photo of your student ID."); invalid = true; }
    if (invalid) return;

    const btn = e.submitter || $("button[type=submit]", form);
    setButtonLoading(btn, true, "Submitting…");
    try {
      const fd = new FormData();
      fd.append("full_name", fullName);
      fd.append("student_number", studentNum);
      fd.append("default_contact_pref", pref);
      if (email) fd.append("email", email);
      if (phone) fd.append("phone_number", phone);
      fd.append("password", pass);
      fd.append("confirm_password", confirm);
      fd.append("student_id", state.files.regId[0]);

      const data = await apiFetch("/auth/register", { method: "POST", body: fd }, false);
      setAlert($("#register-alert"), data.message || "Registration submitted. Once reviewed by the Lost & Found office, we will notify you so you can sign in.", "success");
      form.reset();
      state.files.regId = [];
      renderPreviewList("regId", "reg-id-preview", "reg-id-label");
    } catch (err) {
      setAlert($("#register-alert"), err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  $("#forgot-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    clearFormErrors(form);
    setAlert($("#forgot-alert"), "");
    const identifier = $("#forgot-identifier").value.trim();
    if (!identifier) {
      setFieldError("forgot-identifier", "Enter your email or student number.");
      return;
    }
    const btn = e.submitter || $("button[type=submit]", form);
    setButtonLoading(btn, true, "Sending…");
    try {
      const data = await apiFetch("/auth/forgot-password", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ identifier }),
      }, false);
      setAlert($("#forgot-alert"), data.message || "If the account is eligible, a 6-digit code has been sent.", "info");
      $("#reset-password-form").classList.remove("hidden");
    } catch (err) {
      setAlert($("#forgot-alert"), err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  $("#reset-password-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    setAlert($("#reset-alert"), "");
    const btn = e.submitter || $("button[type=submit]", form);
    setButtonLoading(btn, true, "Updating…");
    try {
      const data = await apiFetch("/auth/reset-password", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          token: $("#reset-token").value.trim(),
          password: $("#reset-pass").value,
          confirm_password: $("#reset-confirm").value,
        }),
      }, false);
      setAlert($("#reset-alert"), data.message || "Password updated. You can now sign in.", "success");
      form.reset();
    } catch (err) {
      setAlert($("#reset-alert"), err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  $("#logout-btn").addEventListener("click", async () => {
    try {
      await apiFetch("/auth/logout", { method: "POST" }, false);
    } finally {
      await ensureCsrfToken(true).catch(() => { state.csrfToken = null; });
      state.user = null;
      renderAuthState();
      showToast("Signed out.");
    }
  });

  $$(".nav-tab").forEach((btn) => {
    btn.addEventListener("click", () => switchTab(btn.dataset.tab));
  });

  $("#open-report-tab-btn").addEventListener("click", () => switchTab("report"));
  $("#open-notifications-btn").addEventListener("click", () => switchTab("notifications"));
  $("#open-profile-btn").addEventListener("click", () => switchTab("profile"));
  $("#report-edit-contact-btn").addEventListener("click", () => switchTab("profile"));
  $("#open-help-btn").addEventListener("click", openHelpModal);
  $("#footer-help-btn").addEventListener("click", openHelpModal);

  $("#toggle-filters-btn").addEventListener("click", () => {
    const drawer = $("#catalog-filter-drawer");
    const open = drawer.classList.toggle("open");
    $("#toggle-filters-btn").setAttribute("aria-expanded", open ? "true" : "false");
  });

  let searchTimer = null;
  $("#filter-title").addEventListener("input", () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => loadItems(true), 250);
  });

  $("#filter-category").addEventListener("change", () => {
    renderCategoryChips();
    loadItems(true);
  });

  $("#filter-location").addEventListener("change", () => loadItems(true));
  $("#filter-date").addEventListener("change", () => loadItems(true));

  $("#filter-reset-btn").addEventListener("click", () => {
    $("#filter-title").value = "";
    $("#filter-category").value = "";
    $("#filter-location").value = "";
    $("#filter-date").value = "";
    renderCategoryChips();
    loadItems(false);
  });

  $("#mark-all-read-btn").addEventListener("click", async () => {
    try {
      await apiFetch("/notifications/read-all", { method: "PATCH" });
      await loadNotifications();
      showToast("All notifications marked as read.");
    } catch (err) {
      showToast(err.message, { isError: true });
    }
  });

  ["report-title", "report-category", "report-location", "report-description"].forEach((id) => {
    document.getElementById(id)?.addEventListener("input", saveDraft);
    document.getElementById(id)?.addEventListener("change", saveDraft);
  });

  $("#lost-report-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    clearFormErrors(form);
    setAlert($("#report-alert"), "");

    const title = $("#report-title").value.trim();
    const catId = $("#report-category").value;
    const locId = $("#report-location").value;
    const dateVal = $("#report-date").value;
    const timeVal = $("#report-time").value;
    const { date: today, time: nowTime } = manilaNowParts();
    let invalid = false;

    if (!title) { setFieldError("report-title", "Enter what you lost."); invalid = true; }
    if (!catId) { setFieldError("report-category", "Select a category."); invalid = true; }
    if (!locId) { setFieldError("report-location", "Select where you last saw it."); invalid = true; }
    if (dateVal && dateVal > today) { setFieldError("report-date", "Date lost cannot be in the future."); invalid = true; }
    if (dateVal === today && timeVal && timeVal.slice(0, 5) > nowTime) {
      setFieldError("report-time", "Time lost cannot be later than the current time.");
      invalid = true;
    }
    if (invalid) return;

    const btn = e.submitter || $("button[type=submit]", form);
    setButtonLoading(btn, true, "Submitting & checking matches…");

    try {
      const fd = new FormData();
      fd.append("title", title);
      fd.append("category_id", catId);
      fd.append("location_id", locId);
      if (dateVal) fd.append("date_lost", dateVal);
      if (timeVal) fd.append("time_lost", timeVal);
      const desc = $("#report-description").value.trim();
      if (desc) fd.append("description", desc);
      for (const file of state.files.report) fd.append("images[]", file);

      const data = await apiFetch("/lost-reports/add", { method: "POST", body: fd });
      try { sessionStorage.removeItem(DRAFT_KEY); } catch {}
      form.reset();
      state.files.report = [];
      renderPreviewList("report", "report-images-preview");
      setManilaDateLimits();

      const report = data.lost_report || {};
      const reportId = report.lost_report_id;
      const prefText = state.user?.default_contact_pref === "sms"
        ? `SMS (${state.user.phone_number || "on file"})`
        : `Email (${state.user?.email || "on file"})`;

      $("#confirm-report-code").textContent = data.report_code || report.report_code || "";
      $("#confirm-report-summary").textContent = `Your report for "${title}" is active. We'll alert you via ${prefText} whenever a new turn-in resembles your item.`;

      let matches = [];
      if (reportId) {
        try {
          const m = await apiFetch(`/lost-reports/${reportId}/matches`);
          matches = Array.isArray(m) ? m : [];
        } catch {
          matches = [];
        }
      }

      const listEl = $("#instant-matches-list");
      if (matches.length) {
        $("#instant-matches-heading").textContent = `${matches.length} ${matches.length === 1 ? "Possible Match Found" : "Possible Matches Found"}`;
        listEl.innerHTML = matches.map((m) => renderMatchCardHtml(m, reportId)).join("");
      } else {
        $("#instant-matches-heading").textContent = "Monitoring Campus Turn-Ins";
        listEl.innerHTML = `
          <div class="state-box">
            <h3>No immediate matches yet</h3>
            <p>Nothing turned in so far closely matches your description. We'll notify you as soon as a matching item arrives at the Lost &amp; Found office.</p>
          </div>`;
      }

      $("#report-form-layout").classList.add("hidden");
      $("#report-confirmation-view").classList.remove("hidden");
      refreshUnreadCount();
    } catch (err) {
      setAlert($("#report-alert"), err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  $("#copy-report-code-btn").addEventListener("click", async () => {
    const code = $("#confirm-report-code").textContent.trim();
    if (!code) return;
    try {
      await navigator.clipboard.writeText(code);
      showToast(`Copied ${code}`);
    } catch {
      showToast(code);
    }
  });

  $("#submit-another-report-btn").addEventListener("click", () => {
    $("#report-confirmation-view").classList.add("hidden");
    $("#report-form-layout").classList.remove("hidden");
    $("#report-title").focus();
  });

  $("#claim-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    const btn = $("#claim-submit-btn");
    const alertEl = $("#claim-alert");
    setAlert(alertEl, "");

    const evidence = [];
    $$("[data-question-id]", form).forEach((ta) => {
      const answer = ta.value.trim();
      if (answer) {
        evidence.push({ question_id: Number(ta.dataset.questionId), answer });
      }
    });

    if (!evidence.length && !state.files.claimEv.length) {
      setAlert(alertEl, "Answer at least one ownership question or attach a proof photo in Question 6.", "error");
      return;
    }

    const fd = new FormData();
    fd.append("item_id", $("#claim-item-id").value);
    if (evidence.length) fd.append("evidence", JSON.stringify(evidence));
    for (const file of state.files.claimEv) fd.append("evidence_images[]", file);
    for (const file of state.files.claimGen) fd.append("images[]", file);

    setButtonLoading(btn, true, "Submitting…");
    try {
      const data = await apiFetch("/claims/add", { method: "POST", body: fd });
      $("#claim-modal").close();
      await Promise.all([refreshClaimsIndex(), refreshUnreadCount()]);
      showToast(`Claim ${data.claim_code || ""} submitted for review.`);
      if (state.activeTab === "catalog") renderItems(state.items);
      if (state.activeTab === "claims") loadClaims();
    } catch (err) {
      setAlert(alertEl, err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  $("#profile-contact-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    clearFormErrors(form);
    setAlert($("#profile-contact-alert"), "");

    const fullName = $("#prof-name").value.trim();
    const studentNum = $("#prof-number").value.trim();
    const pref = $("#prof-pref").value;
    const email = $("#prof-email").value.trim();
    const phone = $("#prof-phone").value.trim();
    let invalid = false;

    if (!fullName) { setFieldError("prof-name", "Full name is required."); invalid = true; }
    if (!studentNum) { setFieldError("prof-number", "Student number is required."); invalid = true; }
    if (pref === "email" && !email) { setFieldError("prof-email", "Email is required for Email alerts."); invalid = true; }
    if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { setFieldError("prof-email", "Enter a valid email address."); invalid = true; }
    if (pref === "sms" && !phone) { setFieldError("prof-phone", "Phone number is required for SMS alerts."); invalid = true; }
    if (phone && !PH_PHONE_RE.test(phone)) { setFieldError("prof-phone", "Use 09XXXXXXXXX or +639XXXXXXXXX."); invalid = true; }
    if (invalid) return;

    const btn = e.submitter || $("button[type=submit]", form);
    setButtonLoading(btn, true, "Saving…");
    try {
      const data = await apiFetch("/auth/profile", {
        method: "PATCH",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          full_name: fullName,
          student_number: studentNum,
          email,
          phone_number: phone,
          default_contact_pref: pref,
        }),
      });
      state.user = data.user || state.user;
      renderAuthState();
      setAlert($("#profile-contact-alert"), data.message || "Contact details updated.", "success");
    } catch (err) {
      setAlert($("#profile-contact-alert"), err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  $("#profile-password-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    clearFormErrors(form);
    setAlert($("#profile-password-alert"), "");

    const currentPassword = $("#prof-current-pass").value;
    const newPassword = $("#prof-new-pass").value;
    const confirmPassword = $("#prof-confirm-pass").value;
    let invalid = false;

    if (!currentPassword) { setFieldError("prof-current-pass", "Enter your current password."); invalid = true; }
    if (newPassword.length < 8) { setFieldError("prof-new-pass", "New password must be at least 8 characters."); invalid = true; }
    if (confirmPassword !== newPassword) { setFieldError("prof-confirm-pass", "Passwords do not match."); invalid = true; }
    if (invalid) return;

    const btn = e.submitter || $("button[type=submit]", form);
    setButtonLoading(btn, true, "Updating…");
    try {
      const data = await apiFetch("/auth/profile", {
        method: "PATCH",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          current_password: currentPassword,
          password: newPassword,
          confirm_password: confirmPassword,
        }),
      });
      form.reset();
      setAlert($("#profile-password-alert"), data.message || "Password updated.", "success");
    } catch (err) {
      setAlert($("#profile-password-alert"), err.message, "error");
    } finally {
      setButtonLoading(btn, false);
    }
  });

  // Confirmation modal resolution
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

  $("#detail-modal").addEventListener("close", () => {
    flushPendingMatchDeletes();
  });

  window.addEventListener("hashchange", () => {
    if (!state.user) return;
    const tab = window.location.hash.replace("#", "") || "catalog";
    if (tab !== state.activeTab) switchTab(tab, false);
  });

  window.addEventListener("keydown", (e) => {
    if (
      e.key === "/"
      && state.user
      && state.activeTab === "catalog"
      && !e.ctrlKey
      && !e.metaKey
      && !["INPUT", "TEXTAREA", "SELECT"].includes(document.activeElement?.tagName)
    ) {
      e.preventDefault();
      $("#filter-title").focus();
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

    const removeFileBtn = e.target.closest("[data-remove-file]");
    if (removeFileBtn) {
      const key = removeFileBtn.dataset.removeFile;
      const idx = Number(removeFileBtn.dataset.fileIndex);
      if (Array.isArray(state.files[key])) {
        state.files[key].splice(idx, 1);
        const map = {
          regId: ["reg-id-preview", "reg-id-label"],
          report: ["report-images-preview"],
          claimEv: ["claim-evidence-preview"],
          claimGen: ["claim-general-preview"],
        };
        if (map[key]) renderPreviewList(key, ...map[key]);
      }
      return;
    }

    const jumpBtn = e.target.closest("[data-jump-tab]");
    if (jumpBtn) {
      switchTab(jumpBtn.dataset.jumpTab);
      return;
    }

    const chipCatBtn = e.target.closest("[data-chip-cat]");
    if (chipCatBtn) {
      $("#filter-category").value = chipCatBtn.dataset.chipCat;
      renderCategoryChips();
      loadItems(true);
      return;
    }

    const clearChipBtn = e.target.closest("[data-clear-filter]");
    if (clearChipBtn) {
      const k = clearChipBtn.dataset.clearFilter;
      if (k === "title") $("#filter-title").value = "";
      if (k === "category") { $("#filter-category").value = ""; renderCategoryChips(); }
      if (k === "location") $("#filter-location").value = "";
      if (k === "date") $("#filter-date").value = "";
      loadItems(true);
      return;
    }

    if (e.target.id === "empty-reset-filters-btn") {
      $("#filter-reset-btn").click();
      return;
    }

    const pivotBtn = e.target.closest("[data-pivot-report]");
    if (pivotBtn) {
      const term = pivotBtn.dataset.pivotReport || "";
      const cat = $("#filter-category").value;
      const loc = $("#filter-location").value;
      switchTab("report");
      if (term) $("#report-title").value = term;
      if (cat) $("#report-category").value = cat;
      if (loc) $("#report-location").value = loc;
      saveDraft();
      $("#report-title").focus();
      return;
    }

    const viewItemBtn = e.target.closest("[data-view-item]");
    if (viewItemBtn) {
      const item = state.items.find((i) => Number(i.item_id) === Number(viewItemBtn.dataset.viewItem));
      if (item) openItemModal(item);
      return;
    }

    const matchDetailBtn = e.target.closest("[data-match-detail]");
    if (matchDetailBtn) {
      const item = state.items.find((i) => Number(i.item_id) === Number(matchDetailBtn.dataset.matchDetail));
      if (item) {
        $("#detail-modal").close();
        openItemModal(item);
      }
      return;
    }

    const matchesBtn = e.target.closest("[data-view-matches]");
    if (matchesBtn) {
      openMatchesModal(matchesBtn.dataset.viewMatches);
      return;
    }

    const cancelReportBtn = e.target.closest("[data-cancel-report]");
    if (cancelReportBtn) {
      const id = cancelReportBtn.dataset.cancelReport;
      const code = cancelReportBtn.dataset.reportCode || `#${id}`;
      const ok = await confirmAction({
        title: `Cancel Lost Report ${code}?`,
        message: "You will stop receiving match alerts for this report. This action cannot be undone.",
        confirmText: "Yes, Cancel Report",
        cancelText: "Keep Active",
        danger: true,
      });
      if (!ok) return;

      setButtonLoading(cancelReportBtn, true, "Cancelling…");
      try {
        await apiFetch(`/lost-reports/${id}/cancel`, { method: "PATCH" });
        showToast(`Lost report ${code} cancelled.`);
        await Promise.all([loadReports(), refreshUnreadCount()]);
      } catch (err) {
        showToast(err.message, { isError: true });
        setButtonLoading(cancelReportBtn, false);
      }
      return;
    }

    const dismissMatchBtn = e.target.closest("[data-dismiss-match]");
    if (dismissMatchBtn) {
      const matchId = dismissMatchBtn.dataset.dismissMatch;
      const reportId = dismissMatchBtn.dataset.dismissReport || state.activeReportIdForMatches;
      if (reportId) scheduleMatchDismissal(reportId, matchId);
      return;
    }

    const matchClaimBtn = e.target.closest("[data-match-claim]");
    if (matchClaimBtn) {
      $("#detail-modal").close();
      openClaimModal({
        item_id: Number(matchClaimBtn.dataset.matchClaim),
        title: matchClaimBtn.dataset.matchTitle || `Item #${matchClaimBtn.dataset.matchClaim}`,
        location_found: matchClaimBtn.dataset.matchLoc || "",
        category_name: matchClaimBtn.dataset.matchCat || "",
        date_found: matchClaimBtn.dataset.matchDate || "",
        time_found: matchClaimBtn.dataset.matchTime || "",
      });
      return;
    }

    const viewClaimBtn = e.target.closest("[data-view-claim]");
    if (viewClaimBtn) {
      openClaimDetailModal(viewClaimBtn.dataset.viewClaim);
      return;
    }

    const readNotifBtn = e.target.closest("[data-read-notif]");
    if (readNotifBtn) {
      const id = readNotifBtn.dataset.readNotif;
      try {
        await apiFetch(`/notifications/read/${id}`, { method: "PATCH" });
        await loadNotifications();
      } catch (err) {
        showToast(err.message, { isError: true });
      }
    }
  });

  bootstrap();
})();
