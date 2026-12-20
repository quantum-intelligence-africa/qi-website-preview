// Training10x analytics dashboard (Quantum Intelligence team).
(() => {
  const $ = (s, el = document) => el.querySelector(s);
  const esc = (s) => String(s ?? "").replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
  const fmt = (n) => (n == null ? "–" : Number(n).toLocaleString("en-GB"));
  const dur = (s) => { s = Math.round(+s || 0); return s < 60 ? `${s}s` : `${Math.floor(s / 60)}m ${String(s % 60).padStart(2, "0")}s`; };
  const ymd = (d) => d.toISOString().slice(0, 10);
  const today = () => { const d = new Date(Date.now() + 3 * 3600e3); return ymd(d); };
  const minus = (n) => ymd(new Date(Date.now() + 3 * 3600e3 - n * 86400e3));

  const state = { dev: "desktop", tab: "live", from: minus(6), to: today(), preset: "7", path: "/", data: null, live: null };
  const charts = {};
  const app = $("#app");
  app.innerHTML = `
  <div class="top"><div class="in">
    <img src="/uploads/logo.png" alt="" style="height:26px" onerror="this.remove()"><h1>Website analytics</h1>
    <span class="muted" id="stamp"></span><span class="sp"></span>
    <div class="range">
      ${[["0", "Today"], ["7", "7 days"], ["30", "30 days"], ["90", "90 days"]].map(([k, l]) => `<button data-p="${k}">${l}</button>`).join("")}
      <input type="date" id="from"><input type="date" id="to">
    </div>
    <a href="https://analytics.google.com/analytics/web/#/p571065990/reports/intelligenthome" target="_blank" rel="noopener">Google Analytics ↗</a>
    <a href="?logout=1">Sign out</a>
  </div>
  <div class="tabs">${["Live", "Overview", "Map", "Pages", "Acquisition", "Audience", "Behaviour", "Heatmap", "Conversions", "Content", "Quality", "Sessions"].map((t) => `<button data-t="${t.toLowerCase()}">${t}</button>`).join("")}</div></div>
  <main class="dash" id="view"></main>`;

  const setActive = () => {
    app.querySelectorAll(".tabs button").forEach((b) => b.classList.toggle("on", b.dataset.t === state.tab));
    app.querySelectorAll(".range button").forEach((b) => b.classList.toggle("on", b.dataset.p === state.preset));
    $("#from").value = state.from; $("#to").value = state.to;
    $(".range").style.visibility = state.tab === "live" ? "hidden" : "visible";
  };
  app.querySelectorAll(".tabs button").forEach((b) => b.onclick = () => { state.tab = b.dataset.t; location.hash = state.tab; render(); });
  app.querySelectorAll(".range button").forEach((b) => b.onclick = () => { state.preset = b.dataset.p; state.from = b.dataset.p === "0" ? today() : minus(+b.dataset.p - 1); state.to = today(); load(); });
  $("#from").onchange = (e) => { state.from = e.target.value; state.preset = ""; load(); };
  $("#to").onchange = (e) => { state.to = e.target.value; state.preset = ""; load(); };

  async function get(params) {
    const r = await fetch(`/analytics/api.php?${new URLSearchParams(params)}`, { credentials: "same-origin" });
    if (r.status === 401) { location.reload(); return null; }
    return r.json();
  }
  async function load() {
    setActive();
    state.data = await get({ r: "all", from: state.from, to: state.to, path: state.path, dev: state.dev });
    if (state.tab !== "live") render();
  }
  async function loadLive() {
    state.live = await get({ r: "live" });
    $("#stamp").textContent = state.live ? `Updated ${state.live.now.slice(11)} EAT` : "";
    if (state.tab === "live") render();
  }

  const table = (rows, cols, opt = {}) => {
    if (!rows || !rows.length) return `<div class="empty">No data yet for this period.</div>`;
    const max = opt.bar ? Math.max(...rows.map((r) => +r[opt.bar] || 0), 1) : 0;
    return `<div class="scroll"><table><thead><tr>${cols.map((c) => `<th class="${c.n ? "n" : ""}">${c.h}</th>`).join("")}</tr></thead><tbody>${rows.map((r) => `<tr>${cols.map((c, i) => {
      let v = c.f ? c.f(r[c.k], r) : esc(r[c.k] === "" ? "(none)" : r[c.k]);
      if (i === 0 && opt.bar) v += `<div class="bar"><i style="width:${(100 * (+r[opt.bar] || 0)) / max}%"></i></div>`;
      return `<td class="${c.n ? "n" : ""}">${v}</td>`;
    }).join("")}</tr>`).join("")}</tbody></table></div>`;
  };
  const card = (title, body, sub = "") => `<div class="card"><h3>${title}</h3>${sub ? `<div class="sub">${sub}</div>` : ""}${body}</div>`;
  const pct = (v) => (v == null ? "–" : `${v}%`);
  const N = (k, h, f) => ({ k, h, n: 1, f: f || ((v) => fmt(v)) });
  const delta = (k, invert) => {
    const a = state.data.kpi[k], b = state.data.kpi_prev[k];
    if (!b) return "";
    const d = ((a - b) / b) * 100;
    const good = invert ? d < 0 : d > 0;
    return `<span class="d ${good ? "up" : "down"}">${d > 0 ? "▲" : "▼"} ${Math.abs(d).toFixed(0)}%</span>`;
  };
  const chart = (id, cfg) => { if (charts[id]) charts[id].destroy(); const el = document.getElementById(id); if (el && window.Chart) charts[id] = new Chart(el, cfg); };
  const line = (id, labels, sets) => chart(id, { type: "line", data: { labels, datasets: sets.map((s, i) => ({ label: s.l, data: s.d, borderColor: ["#0B1220", "#C8320E", "#0F766E", "#9aa3b2"][i], backgroundColor: "transparent", tension: .3, pointRadius: 2, borderWidth: 2 })) }, options: { maintainAspectRatio: false, plugins: { legend: { position: "bottom", labels: { boxWidth: 10 } } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } } });
  const doughnut = (id, rows, k = "k", v = "sessions") => chart(id, { type: "doughnut", data: { labels: rows.map((r) => r[k] || "(none)"), datasets: [{ data: rows.map((r) => +r[v]), backgroundColor: ["#0B1220", "#C8320E", "#0F766E", "#9aa3b2", "#d6a64f", "#5b6474", "#e6e8ec"] }] }, options: { maintainAspectRatio: false, plugins: { legend: { position: "right", labels: { boxWidth: 10 } } } } });

  const views = {
    live() {
      const L = state.live;
      if (!L) return `<div class="empty">Loading…</div>`;
      return `<div class="grid g3">
        ${card("Right now", `<div class="live-n"><span class="dot"></span>${fmt(L.active)}</div><div class="muted" style="margin-top:6px">people on the site in the last 5 minutes · ${fmt(L.active30)} in the last 30</div>`)}
        ${card("Where they are", table(L.where, [{ k: "country", h: "Country" }, { k: "device", h: "Device" }, N("users", "People")]))}
        ${card("Pages being viewed", table(L.pages, [{ k: "path", h: "Page" }, N("users", "People")]))}
      </div>
      <div class="grid" style="margin-top:14px">${card("Last 30 minutes", `<div style="height:200px"><canvas id="c-live"></canvas></div>`, "Page views and people per minute")}</div>
      <div class="grid" style="margin-top:14px">${card("Live activity", `<div class="feed">${table(L.feed, [{ k: "t", h: "Time" }, { k: "v", h: "Visitor" }, { k: "type", h: "Action", f: (v) => `<span class="pill ${esc(v)}">${esc(v.replace("_", " "))}</span>` }, { k: "path", h: "Page" }, { k: "txt", h: "Detail", f: (v, r) => esc(v || (r.type === "scroll" ? `${r.val}% of page` : r.label || "")) }, { k: "country", h: "Country" }, { k: "device", h: "Device" }, { k: "channel", h: "Came from" }])}</div>`, "Every view, click, scroll and form action in the last hour, newest first. Updates every 5 seconds.")}</div>`;
    },
    overview() {
      const D = state.data, K = D.kpi;
      const k = (key, label, f = fmt, inv) => `<div class="card kpi"><div class="l">${label}</div><div class="v">${f(K[key])}${delta(key, inv)}</div></div>`;
      return `<div class="grid g4">
        ${k("visitors", "Visitors")}${k("new_visitors", "New visitors")}${k("sessions", "Sessions")}${k("pageviews", "Page views")}
        ${k("pages_per_session", "Pages per session", (v) => v)}${k("avg_engaged_s", "Avg engaged time", dur)}${k("engagement_rate", "Engagement rate", pct)}${k("bounce_rate", "Bounce rate", pct, true)}
        ${k("avg_scroll", "Avg scroll depth", pct)}${k("conversions", "Leads (sessions)")}${k("conversion_rate", "Lead rate", pct)}
      </div>
      <p class="note">Change is against the previous ${D.range.days} day(s). Engaged session = 10+ seconds of active time, 2+ pages, or a lead action. Lead = contact form sent, WhatsApp, call, email or a "Book a call" type button.</p>
      <div class="grid g2" style="margin-top:14px">
        ${card("Traffic over time", `<div style="height:260px"><canvas id="c-trend"></canvas></div>`)}
        ${card("When people visit (EAT)", heat(D.heatmap), "Page views by weekday and hour")}
      </div>
      <div class="grid g3" style="margin-top:14px">
        ${card("Top pages", table(D.pages.slice(0, 8), [{ k: "path", h: "Page" }, N("views", "Views"), N("avg_engaged_s", "Avg time", dur)], { bar: "views" }))}
        ${card("Channels", table(D.channels, [{ k: "k", h: "Channel" }, N("sessions", "Sessions"), N("conversions", "Leads")], { bar: "sessions" }))}
        ${card("Countries", table(D.countries.slice(0, 8), [{ k: "k", h: "Country" }, N("sessions", "Sessions")], { bar: "sessions" }))}
      </div>`;
    },
    map() {
      const D = state.data, C = D.consent || [];
      const acc = +(C.find((r) => r.k === "granted") || {}).visitors || 0, dec = +(C.find((r) => r.k === "denied") || {}).visitors || 0;
      return `<div class="grid g2">
        ${card("Where visitors are", `<div id="map"></div>`, "City-level location for visitors who accepted cookies. Circle size = sessions.")}
        ${card("Cities", table(D.cities, [{ k: "city", h: "City", f: (v, r) => `${esc(v || "(unknown)")}<div class="muted" style="font-size:12px">${esc([r.region, r.country].filter(Boolean).join(", "))}</div>` }, N("sessions", "Sessions"), N("visitors", "Visitors"), N("avg_engaged_s", "Avg time", dur), N("conversions", "Leads")], { bar: "sessions" }), `Cookie choice: ${fmt(acc)} accepted, ${fmt(dec)} declined${acc + dec ? ` (${Math.round((100 * acc) / (acc + dec))}% accept)` : ""}. Age and gender are in Google Analytics, under Demographics.`)}
      </div>`;
    },
    heatmap() {
      const paths = state.data.pages.map((p) => p.path);
      if (!paths.includes(state.path)) paths.unshift(state.path);
      return `<div class="grid">${card("Click heatmap", `<div class="hm-bar"><select id="hm-path">${paths.map((p) => `<option ${p === state.path ? "selected" : ""}>${esc(p)}</option>`).join("")}</select><select id="hm-dev">${["desktop", "mobile", "tablet"].map((d) => `<option ${d === state.dev ? "selected" : ""}>${d}</option>`).join("")}</select><span class="muted" style="align-self:center">${fmt((state.data.click_map || []).length)} clicks</span></div><div class="hm-wrap" id="hm"></div>`, "The live page with every click drawn on it. Red = most clicks. Pick a page and a device type.")}</div>`;
    },
    pages() {
      const D = state.data;
      return `<div class="grid">${card("All pages", table(D.pages, [{ k: "path", h: "Page", f: (v, r) => `${esc(v)}<div class="muted" style="font-size:12px">${esc((r.title || "").replace(" | Quantum Intelligence", ""))}</div>` }, N("views", "Views"), N("visitors", "Visitors"), N("avg_engaged_s", "Avg engaged time", dur), N("reached75", "Reached 75%"), N("entrances", "Entrances"), N("exits", "Exits"), N("exits", "Exit rate", (v, r) => pct(Math.round((100 * v) / Math.max(1, r.views))))], { bar: "views" }), "Engaged time counts only while the tab is open and in focus.")}</div>
      <div class="grid g2" style="margin-top:14px">
        ${card("Landing pages", table(D.landing, [{ k: "path", h: "First page" }, N("sessions", "Sessions"), N("engagement_rate", "Engaged", pct), N("avg_engaged_s", "Avg time", dur), N("conversions", "Leads")], { bar: "sessions" }))}
        ${card("Exit pages", table(D.exits, [{ k: "path", h: "Last page" }, N("sessions", "Sessions")], { bar: "sessions" }))}
      </div>`;
    },
    acquisition() {
      const D = state.data;
      return `<div class="grid g2">
        ${card("Channels", `<div style="height:220px"><canvas id="c-ch"></canvas></div>` + table(D.channels, [{ k: "k", h: "Channel" }, N("sessions", "Sessions"), N("visitors", "Visitors"), N("engagement_rate", "Engaged", pct), N("avg_engaged_s", "Avg time", dur), N("conversions", "Leads")]))}
        ${card("Referring sites", table(D.referrers, [{ k: "k", h: "Site" }, N("sessions", "Sessions"), N("conversions", "Leads")], { bar: "sessions" }))}
      </div>
      <div class="grid" style="margin-top:14px">${card("Campaigns (UTM)", table(D.campaigns, [{ k: "k", h: "Source / medium / campaign" }, N("sessions", "Sessions"), N("conversions", "Leads")], { bar: "sessions" }), "Add ?utm_source=linkedin&utm_medium=social&utm_campaign=name to links you share to see them here.")}</div>`;
    },
    audience() {
      const D = state.data;
      const t = (rows, h) => table(rows, [{ k: "k", h }, N("sessions", "Sessions"), N("avg_engaged_s", "Avg time", dur), N("conversions", "Leads")], { bar: "sessions" });
      return `<div class="grid g3">
        ${card("Countries", t(D.countries, "Country"), "From the visitor's device time zone")}
        ${card("Devices", `<div style="height:180px"><canvas id="c-dev"></canvas></div>` + t(D.devices, "Device"))}
        ${card("New and returning", table(D.loyalty, [{ k: "k", h: "" }, N("visitors", "Visitors"), N("sessions", "Sessions"), N("pages", "Pages", (v) => v), N("avg_engaged_s", "Avg time", dur), N("conversions", "Leads")]))}
        ${card("Operating system", t(D.os, "OS"))}${card("Browser", t(D.browsers, "Browser"))}${card("Screen size", t(D.screens, "Screen"))}
        ${card("Language", t(D.languages, "Language"))}${card("Network", t(D.connections, "Connection"), "Effective connection type reported by the browser")}
      </div>`;
    },
    behaviour() {
      const D = state.data;
      const paths = D.pages.map((p) => p.path);
      return `<div class="grid g2">
        ${card("What people click", table(D.clicks, [{ k: "txt", h: "Element", f: (v, r) => `${esc(v || "(no text)")}<div class="muted" style="font-size:12px">${esc(r.path)}${r.href ? " → " + esc(r.href.replace(location.origin, "")) : ""}</div>` }, { k: "type", h: "Kind", f: (v) => `<span class="pill ${esc(v)}">${esc(v)}</span>` }, N("n", "Clicks"), N("users", "People")], { bar: "n" }))}
        ${card("How people move", table(D.flows, [{ k: "src", h: "From" }, { k: "dst", h: "To" }, N("n", "Times")], { bar: "n" }), "Most common page-to-page steps")}
      </div>
      <div class="grid g2" style="margin-top:14px">
        ${card("Scroll depth", table(D.scroll, [{ k: "path", h: "Page" }, N("s25", "25%"), N("s50", "50%"), N("s75", "75%"), N("s90", "90%"), N("s100", "100%")]), "Visits reaching each depth")}
        ${card("Click map", `<select id="cm-path" style="height:32px;border:1px solid #e6e8ec;border-radius:7px;margin-bottom:10px">${paths.map((p) => `<option ${p === state.path ? "selected" : ""}>${esc(p)}</option>`).join("")}</select><div class="cmap" id="cmap"></div>`, "Where clicks land on the page (width scaled, first 520px of height × scale)")}
      </div>`;
    },
    conversions() {
      const D = state.data, F = D.funnel, s = +F.s || 0;
      const step = (l, v) => `<div class="row"><div class="lbl">${l}</div><div class="b"><i style="width:${s ? (100 * v) / s : 0}%"></i></div><div class="n">${fmt(v)} · ${s ? Math.round((100 * v) / s) : 0}%</div></div>`;
      return `<div class="grid g2">
        ${card("Lead funnel", `<div class="funnel">${step("All sessions", s)}${step("Viewed 2+ pages", +F.two_pages)}${step("30s+ engaged", +F.engaged30)}${step("Opened contact page", +F.contact_view)}${step("Started a form", +F.form_start)}${step("Lead action", +F.converted)}</div>`)}
        ${card("Lead actions", table(D.actions, [{ k: "k", h: "Action", f: (v) => `<span class="pill ${esc(v)}">${esc(v.replace("_", " "))}</span>` }, N("n", "Times"), N("users", "People")]))}
      </div>
      <div class="grid g2" style="margin-top:14px">
        ${card("Forms", table(D.forms, [{ k: "path", h: "Page" }, N("starts", "Started"), N("submits", "Sent"), N("submits", "Completion", (v, r) => pct(Math.round((100 * v) / Math.max(1, r.starts))))]))}
        ${card("Leads by landing page", table(D.landing.filter((r) => +r.conversions > 0), [{ k: "path", h: "First page" }, N("conversions", "Leads"), N("sessions", "Sessions")]))}
      </div>`;
    },
    content() {
      const D = state.data;
      return `<div class="grid">${card("Articles", table(D.articles, [{ k: "path", h: "Article", f: (v) => esc(v.replace("/blog/", "")) }, N("views", "Views"), N("visitors", "Readers"), N("avg_engaged_s", "Avg reading time", dur), N("read_75_pct", "Read 75%+", pct)], { bar: "views" }), "Reading time counts only while the article is open and in focus.")}</div>`;
    },
    quality() {
      const Q = state.data.quality;
      return `<div class="grid g2">
        ${card("Rage clicks", table(Q.rage, [{ k: "txt", h: "Element", f: (v, r) => `${esc(v || r.tag)}<div class="muted" style="font-size:12px">${esc(r.path)}</div>` }, N("n", "Times")]), "Three fast clicks in one spot: a sign of frustration")}
        ${card("Clicks on things that do nothing", table(Q.dead, [{ k: "txt", h: "Element", f: (v, r) => `${esc(v)}<div class="muted" style="font-size:12px">${esc(r.path)} · ${esc(r.tag)}</div>` }, N("n", "Times")]), "People expect these to be links")}
        ${card("Broken pages (404)", table(Q.not_found, [{ k: "path", h: "Address" }, { k: "referrer", h: "Came from" }, N("n", "Times")]))}
        ${card("JavaScript errors", table(Q.errors, [{ k: "txt", h: "Error", f: (v, r) => `${esc(v)}<div class="muted" style="font-size:12px">${esc(r.path)}</div>` }, N("n", "Times"), N("users", "People")]))}
      </div>
      <div class="grid" style="margin-top:14px">${card("Speed (Core Web Vitals, 75th percentile)", table(state.data.vitals, [{ k: "path", h: "Page" }, N("n", "Samples"), N("lcp", "LCP", (v) => `${(v / 1000).toFixed(1)}s ${v <= 2500 ? "✓" : v <= 4000 ? "·" : "✗"}`), N("inp", "INP", (v) => `${v}ms ${v <= 200 ? "✓" : v <= 500 ? "·" : "✗"}`), N("cls", "CLS", (v) => `${v} ${v <= 0.1 ? "✓" : v <= 0.25 ? "·" : "✗"}`)]), "Good: LCP ≤ 2.5s, INP ≤ 200ms, CLS ≤ 0.1. Measured on real visitors' devices.")}</div>`;
    },
    sessions() {
      return `<div class="grid">${card("Recent visits", table(state.data.sessions, [{ k: "started", h: "Started" }, { k: "country", h: "Country" }, { k: "device", h: "Device", f: (v, r) => `${esc(v)}<div class="muted" style="font-size:12px">${esc(r.os)} · ${esc(r.browser)}</div>` }, { k: "channel", h: "From", f: (v, r) => `${esc(v)}<div class="muted" style="font-size:12px">${esc(r.ref_host)}</div>` }, { k: "journey", h: "Journey", f: (v) => `<span style="font-size:12px">${esc(v || "")}</span>` }, N("engaged_s", "Time", dur), { k: "converted", h: "Lead", f: (v) => (+v ? "✓" : "") }]), "Each visitor is a random id. No names, emails or IP addresses are stored.")}</div>`;
    },
  };

  function heat(rows) {
    const g = {}; let max = 1;
    rows.forEach((r) => { g[`${r.d}-${r.h}`] = +r.n; max = Math.max(max, +r.n); });
    const days = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
    let h = `<div class="heat"><span></span>${Array.from({ length: 24 }, (_, i) => `<span>${i % 3 ? "" : i}</span>`).join("")}`;
    days.forEach((d, di) => { h += `<span>${d}</span>`; for (let i = 0; i < 24; i++) { const v = g[`${di}-${i}`] || 0; h += `<div title="${d} ${i}:00 · ${v}" style="background:rgba(11,18,32,${v ? 0.08 + 0.9 * (v / max) : 0.04})"></div>`; } });
    return h + "</div>";
  }

  let map;
  function drawMap(D) {
    const el = document.getElementById("map");
    if (!el || !window.L) return;
    if (map) { map.remove(); map = null; }
    map = L.map(el, { scrollWheelZoom: false }).setView([-6.8, 37.5], 3);
    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", { maxZoom: 12, attribution: "© OpenStreetMap · IP location by DB-IP" }).addTo(map);
    const max = Math.max(1, ...D.cities.map((c) => +c.sessions));
    const pts = [];
    D.cities.forEach((c) => {
      if (c.lat == null) return;
      pts.push([+c.lat, +c.lon]);
      L.circleMarker([+c.lat, +c.lon], { radius: 5 + 20 * Math.sqrt(+c.sessions / max), color: "#C8320E", weight: 1, fillOpacity: 0.45 })
        .bindTooltip(`${esc(c.city || "?")}, ${esc(c.country)}: ${c.sessions} sessions, ${c.conversions} leads`).addTo(map);
    });
    if (pts.length) map.fitBounds(pts, { padding: [30, 30], maxZoom: 7 });
  }
  function drawHeat(D) {
    const box = document.getElementById("hm"); if (!box) return;
    const W = { desktop: 1280, tablet: 820, mobile: 390 }[state.dev];
    const scale = Math.min(1, (box.clientWidth - 2) / W);
    const fr = document.createElement("iframe");
    fr.src = state.path + (state.path.includes("?") ? "&" : "?") + "qi_heat=1";
    fr.style.width = W + "px"; fr.style.height = "800px"; fr.style.transform = `scale(${scale})`;
    box.innerHTML = ""; box.appendChild(fr);
    fr.onload = () => setTimeout(() => {
      let H = 3000;
      try { H = Math.min(15000, fr.contentDocument.documentElement.scrollHeight); fr.contentDocument.querySelectorAll("#qi-consent").forEach((n) => n.remove()); } catch (e) {}
      fr.style.height = H + "px";
      const holder = document.createElement("div"); holder.style.cssText = `position:relative;width:${W * scale}px;height:${H * scale}px`;
      box.innerHTML = ""; holder.appendChild(fr); box.appendChild(holder);
      const cv = document.createElement("canvas"); cv.width = W; cv.height = H; cv.style.width = W * scale + "px"; cv.style.height = H * scale + "px"; holder.appendChild(cv);
      const g = cv.getContext("2d"), pts = D.click_map || [];
      // density pass
      const dens = document.createElement("canvas"); dens.width = W; dens.height = H; const d = dens.getContext("2d");
      pts.forEach((p) => { const x = (p.x / 1000) * W, y = +p.y; const r = 28; const gr = d.createRadialGradient(x, y, 0, x, y, r); gr.addColorStop(0, "rgba(0,0,0,0.25)"); gr.addColorStop(1, "rgba(0,0,0,0)"); d.fillStyle = gr; d.fillRect(x - r, y - r, 2 * r, 2 * r); });
      if (!pts.length) return;
      const img = d.getImageData(0, 0, W, H), px = img.data;
      for (let i = 0; i < px.length; i += 4) {
        const a = px[i + 3] / 255; if (!a) continue;
        const t = Math.min(1, a * 1.6);
        px[i] = 255; px[i + 1] = Math.round(220 * (1 - t)); px[i + 2] = Math.round(60 * (1 - t)); px[i + 3] = Math.round(70 + 150 * t);
      }
      g.putImageData(img, 0, 0);
    }, 1500);
  }

  function after() {
    const D = state.data;
    if (state.tab === "map" && D) drawMap(D);
    if (state.tab === "heatmap" && D) {
      drawHeat(D);
      const ps = $("#hm-path"), ds = $("#hm-dev");
      if (ps) ps.onchange = () => { state.path = ps.value; load(); };
      if (ds) ds.onchange = () => { state.dev = ds.value; load(); };
    }
    if (state.tab === "live" && state.live) line("c-live", state.live.perMinute.map((r) => r.m), [{ l: "Page views", d: state.live.perMinute.map((r) => +r.pv) }, { l: "People", d: state.live.perMinute.map((r) => +r.users) }]);
    if (!D) return;
    if (state.tab === "overview") line("c-trend", D.trend.map((r) => r.k), [{ l: "Visitors", d: D.trend.map((r) => +r.visitors) }, { l: "Page views", d: D.trend.map((r) => +r.pageviews) }, { l: "Leads", d: D.trend.map((r) => +r.conversions) }]);
    if (state.tab === "acquisition") doughnut("c-ch", D.channels);
    if (state.tab === "audience") doughnut("c-dev", D.devices);
    if (state.tab === "behaviour") {
      const sel = $("#cm-path");
      if (sel) sel.onchange = async () => { state.path = sel.value; await load(); };
      const box = $("#cmap");
      if (box) { const w = box.clientWidth; const pts = D.click_map || []; const maxY = Math.max(520, ...pts.map((p) => +p.y)); box.innerHTML = pts.map((p) => `<i style="left:${(p.x / 1000) * w}px;top:${(p.y / maxY) * 520}px"></i>`).join("") || `<div class="empty">No clicks recorded on this page yet.</div>`; }
    }
  }

  function render() {
    setActive();
    const v = $("#view");
    if (state.tab !== "live" && !state.data) { v.innerHTML = `<div class="empty">Loading…</div>`; return; }
    v.innerHTML = views[state.tab]();
    after();
  }

  state.tab = (location.hash.slice(1) || "live");
  if (!views[state.tab]) state.tab = "live";
  render(); loadLive(); load();
  setInterval(loadLive, 5000);
  setInterval(() => { if (!["live", "heatmap", "map"].includes(state.tab) && document.visibilityState === "visible") load(); }, 60000);
})();
