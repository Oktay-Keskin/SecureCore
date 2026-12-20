"use strict";
/*
 * SecureCore panel — istemci tarafı.
 *
 * Kurallar (CLAUDE.md):
 *  - Sunucudan gelen her değer DOM'a textContent ile yazılır; innerHTML kullanılmaz.
 *  - Stil yok: sadece class / data-state / CSSOM (style.width) değişir → CSP 'unsafe-inline' gerekmez.
 *  - Her kart kendi try/catch'iyle çizilir; eksik/bozuk alan = o kartta "--", panel çökmez.
 *  - 401 = oturum bitti → yoklama durur, kullanıcı login'e yönlendirilir (API Offline'da beklemez).
 *  - Test: node --test tests/frontend/*.test.mjs
 */

const API = { status: "/api/status.php", logs: "/api/logs.php", scan: "/api/scan.php" };
const REFRESH_MS = 3000;
const REQUEST_TIMEOUT_MS = 8000;
const EXPIRED_REDIRECT_MS = 1500;
const LOGIN_EXPIRED_URL = "/login.php?expired=1";
const EXPIRED_MESSAGE = "Oturumunuz sona erdi, lütfen tekrar giriş yapın";
// Cockpit sadece VM'de 127.0.0.1:9090'da dinler (Aşama 2D); host'ta SSH tüneliyle açılır:
// ssh -p 2222 -L 9090:127.0.0.1:9090 ... → https://127.0.0.1:9090 (NAT'ta 9090 yönlendirmesi yok).
const COCKPIT_URL = "https://127.0.0.1:9090/";
const CHART_POINTS = 30;
const VIEWS = ["dashboard", "users", "departments", "security", "logs"];

const state = {
    expired: false,
    timer: 0,
    history: { cpu: [], ram: [] },
    logs: { page: 1, pages: 1, filters: {} },
    lastData: null
};

/* ------------------------------------------------------------------ yardımcılar */

const $ = id => document.getElementById(id);

function num(v) {
    return typeof v === "number" && Number.isFinite(v) ? v : null;
}

function fmt(v, suffix = "", digits = 1) {
    const n = num(v);
    return n === null ? "--" : n.toFixed(digits) + suffix;
}

function count(v) {
    const n = num(v);
    return n === null ? "--" : String(n);
}

function list(v) {
    return Array.isArray(v) ? v : [];
}

function obj(v) {
    return v !== null && typeof v === "object" && !Array.isArray(v) ? v : {};
}

function str(v, fallback = "--") {
    if (typeof v === "string" && v !== "") return v;
    if (typeof v === "number" && Number.isFinite(v)) return String(v);
    return fallback;
}

function setText(id, text) {
    const e = $(id);
    if (e) e.textContent = text;
    return e;
}

function setState(e, s) {
    if (e) e.dataset.state = s;
    return e;
}

function el(tag, text, cls) {
    const e = document.createElement(tag);
    if (text !== undefined && text !== null) e.textContent = text;
    if (cls) e.className = cls;
    return e;
}

function emptyRow(tbody, cols, text) {
    const tr = el("tr");
    const td = el("td", text, "empty");
    td.setAttribute("colspan", String(cols));
    tr.append(td);
    tbody.replaceChildren(tr);
}

function formatUptime(seconds) {
    const s = num(seconds);
    if (s === null) return "--";
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    return d > 0 ? `${d}d ${h}h ${m}m` : `${h}h ${m}m`;
}

const SEVERITY_STATE = { critical: "crit", warning: "warn", info: "muted", ok: "ok" };

/* ------------------------------------------------------------------ oturum / API */

class SessionExpired extends Error {}

/** fetch + oturum kontrolü. 401 → oturum bitti akışı + SessionExpired fırlatılır. */
async function api(url, options = {}) {
    let res;
    try {
        res = await fetch(url, {
            credentials: "same-origin",
            cache: "no-store",
            signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
            ...options,
            headers: { Accept: "application/json", ...(options.headers || {}) }
        });
    } catch (e) {
        throw new Error("network: " + (e && e.message ? e.message : e));
    }
    // Bu istek yoldayken başka bir istek oturumun bittiğini gördüyse, geç gelen yanıt
    // "Oturumunuz sona erdi" mesajının üzerine yazmasın.
    if (state.expired) throw new SessionExpired("session expired");
    if (res.status === 401) {
        sessionExpired();
        throw new SessionExpired("session expired");
    }
    let body = null;
    try {
        body = await res.json();
    } catch (e) {
        if (res.ok) throw new Error("invalid JSON");
    }
    return { status: res.status, ok: res.ok, body: obj(body) };
}

/** Oturum bitti: tüm yoklamayı durdur, mesajı göster, login'e git (replace → geri tuşu paneli açmaz). */
function sessionExpired() {
    if (state.expired) return;
    state.expired = true;
    clearTimeout(state.timer);
    setText("apiStatusText", EXPIRED_MESSAGE);
    setState($("apiStatus"), "warn");
    setTimeout(() => window.location.replace(LOGIN_EXPIRED_URL), EXPIRED_REDIRECT_MS);
}

function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute("content") || "" : "";
}

/* ------------------------------------------------------------------ kartlar */

function updateMetric(key, value, detail, percent) {
    setText(key + "Value", value);
    setText(key + "Detail", detail);
    const bar = $(key + "Bar");
    if (bar) {
        const p = num(percent);
        bar.style.width = p === null ? "0%" : Math.min(100, Math.max(0, p)) + "%";
    }
}

function renderHost(d) {
    const host = str(d.hostname, "unknown host");
    const ip = str(obj(d.network).ip, "no IP");
    setText("hostInfo", `${host} · ${ip} · up ${formatUptime(d.uptime)}`);
}

function renderStats(d) {
    const s = obj(d.stats);
    setText("statDepartments", count(s.departments));
    const a = num(s.services_active), t = num(s.services_total);
    setText("statServices", a === null || t === null ? "--" : `${a}/${t}`);
    setText("statFailed", count(s.failed_logins));
}

function renderMetrics(d) {
    updateMetric("cpu", fmt(d.cpu, "%"), "2 vCPU", d.cpu);
    const ramDetail = num(d.ram_used_gb) === null ? "--" : `${fmt(d.ram_used_gb, "", 2)} / ${fmt(d.ram_total_gb, " GB")}`;
    updateMetric("ram", fmt(d.ram, "%"), ramDetail, d.ram);
    const diskDetail = num(d.disk_used_gb) === null ? "--" : `${fmt(d.disk_used_gb)} / ${fmt(d.disk_total_gb, " GB")}`;
    updateMetric("disk", fmt(d.disk, "%"), diskDetail, d.disk);
}

function renderNetwork(d) {
    const n = obj(d.network);
    setText("netDetail", str(n.interface));
    const rx = num(n.rx_mbps), tx = num(n.tx_mbps);
    setText("netValue", rx === null ? "--" : `${fmt(rx, "", 3)} Mbps`);
    setText("netSub", rx === null || tx === null ? "RX · TX --" : `RX ${fmt(rx, "", 3)} · TX ${fmt(tx, "", 3)} Mbps`);
}

function renderChart(d) {
    const h = state.history;
    for (const k of ["cpu", "ram"]) {
        h[k].push(num(d[k]));
        if (h[k].length > CHART_POINTS) h[k].shift();
    }
    const toPoints = arr => arr
        .map((v, i) => v === null ? null
            : `${(45 + i * (845 / (CHART_POINTS - 1))).toFixed(1)},${(160 - Math.min(100, Math.max(0, v)) * 1.45).toFixed(1)}`)
        .filter(Boolean)
        .join(" ");
    $("cpuLine").setAttribute("points", toPoints(h.cpu));
    $("ramLine").setAttribute("points", toPoints(h.ram));
    const partial = num(d.cpu) === null || num(d.ram) === null;
    setText("chartStatus", partial ? "Partial data" : `Last ${h.cpu.length} samples · every ${REFRESH_MS / 1000}s`);
}

function renderServices(d) {
    const ul = $("serviceList");
    const items = Object.values(obj(d.services)).filter(s => s && typeof s === "object");
    if (items.length === 0) {
        ul.replaceChildren(el("li", "No service data", "empty"));
        setText("servicesHead", "--");
        return;
    }
    let active = 0;
    ul.replaceChildren(...items.map(s => {
        const isActive = s.active === "active";
        if (isActive) active++;
        const li = el("li", null, "service-item");
        const info = el("div");
        info.append(el("strong", str(s.description, str(s.unit))), el("p", `${str(s.unit)} · ${str(s.substate, "")}`));
        const badge = el("span", isActive ? "ACTIVE" : str(s.active, "unknown").toUpperCase(), "badge");
        setState(badge, isActive ? "ok" : s.active === "failed" ? "crit" : "warn");
        li.append(info, badge);
        return li;
    }));
    setText("servicesHead", `${active}/${items.length} active`);
}

function fillAlerts(ul, alerts, limit) {
    const valid = list(alerts).filter(a => a && typeof a === "object" && typeof a.message === "string");
    const shown = limit ? valid.slice(0, limit) : valid;
    if (shown.length === 0) {
        ul.replaceChildren(el("li", "No alerts", "empty"));
        return valid;
    }
    ul.replaceChildren(...shown.map(a => setState(el("li", a.message), SEVERITY_STATE[a.severity] || "muted")));
    return valid;
}

function alertHead(valid) {
    const crit = valid.filter(a => a.severity === "critical").length;
    const warn = valid.filter(a => a.severity === "warning").length;
    return crit ? `${crit} critical` : warn ? `${warn} warning` : `${valid.length} checks`;
}

function renderAlerts(d) {
    const valid = fillAlerts($("alertSummary"), d.alerts, 4);
    setText("alertsHead", alertHead(valid));
    fillAlerts($("alertsFull"), d.alerts, 0);
    setText("alertsFullHead", alertHead(valid));
}

function folderState(f) {
    if (f.exists === false) return "crit";
    return list(f.issues).length === 0 ? "ok" : "warn";
}

function folderText(f) {
    if (f.exists === false) return "missing";
    const issues = list(f.issues);
    return issues.length ? issues.join(", ") : "compliant";
}

function folderHead(folders) {
    const c = num(folders.compliant), t = num(folders.total);
    return c === null || t === null ? "--" : `${c}/${t} compliant`;
}

function renderDepartments(d) {
    const folders = obj(d.folders);
    const items = list(folders.folders).filter(f => f && typeof f === "object");
    const box = $("deptSummary");
    if (items.length === 0) {
        box.replaceChildren(el("div", "No department data", "empty"));
    } else {
        box.replaceChildren(...items.map(f => {
            const div = el("div", str(f.department), "dept");
            div.append(el("small", folderText(f)));
            return setState(div, folderState(f));
        }));
    }
    setText("deptHead", folderHead(folders));
}

function renderFolders(d) {
    const folders = obj(d.folders);
    const items = list(folders.folders).filter(f => f && typeof f === "object");
    setText("foldersHead", folderHead(folders));
    const tbody = $("foldersBody");
    if (items.length === 0) return emptyRow(tbody, 7, "No folder data");
    tbody.replaceChildren(...items.map(f => {
        const tr = el("tr");
        tr.append(
            el("td", str(f.department)),
            el("td", str(f.path), "mono"),
            el("td", f.owner && f.group ? `${f.owner}:${f.group}` : "--", "mono"),
            el("td", str(f.mode), "mono"),
            el("td", f.setgid === true ? "yes" : f.setgid === false ? "no" : "--"),
            el("td", str(f.expected), "mono"),
            setState(el("td", folderText(f)), folderState(f))
        );
        return tr;
    }));
}

function renderIdentity(d) {
    const id = obj(d.identity);
    const s = obj(id.summary);
    const pa = num(s.panel_active), pu = num(s.panel_users);
    setText("idPanelUsers", pa === null || pu === null ? "--" : `${pa}/${pu}`);
    setText("idLinuxMembers", count(s.linux_members));
    const issues = num(s.issues);
    setState(setText("idIssues", count(issues)), issues === null ? "muted" : issues ? "warn" : "ok");
    setText("identityHead", issues === null ? "--" : issues ? `${issues} issue(s)` : "All mappings OK");

    const users = list(id.panel_users).filter(u => u && typeof u === "object");
    const ub = $("panelUsersBody");
    if (users.length === 0) {
        emptyRow(ub, 6, "No panel accounts");
    } else {
        ub.replaceChildren(...users.map(u => {
            const ui = list(u.issues);
            const tr = el("tr");
            tr.append(
                el("td", str(u.username)), el("td", str(u.role)), el("td", str(u.department)),
                el("td", str(u.linux_username, "—"), "mono"), el("td", str(u.last_login, "never")),
                setState(el("td", u.active === false ? "inactive" : ui.length ? ui.join(", ") : "active"),
                    u.active === false ? "muted" : ui.length ? "warn" : "ok")
            );
            return tr;
        }));
    }

    const members = list(id.linux_members).filter(m => m && typeof m === "object");
    const mb = $("linuxMembersBody");
    if (members.length === 0) {
        emptyRow(mb, 5, "No Linux department accounts");
    } else {
        mb.replaceChildren(...members.map(m => {
            const tr = el("tr");
            tr.append(
                el("td", str(m.username), "mono"), el("td", str(m.department)), el("td", str(m.group), "mono"),
                el("td", m.login_shell === true ? "yes" : m.login_shell === false ? "no" : "--"),
                el("td", str(m.panel_account, "—"))
            );
            return tr;
        }));
    }
}

function renderSecurity(d) {
    const s = obj(d.security);
    const ssh = obj(s.ssh);
    const status = str(s.status, "unavailable");
    const tile = (id, text, st) => setState(setText(id, text), st);

    tile("securityStatus",
        status === "fresh" ? "Live" : status === "stale" ? "Stale data" : "Collector unavailable",
        status === "fresh" ? "ok" : status === "stale" ? "warn" : "crit");

    const fw = s.firewall_active;
    tile("secFirewall", fw === true ? "Active" : fw === false ? "Inactive" : "--",
        fw === true ? "ok" : fw === false ? "crit" : "muted");

    const key = str(ssh.pubkeyauthentication, "");
    tile("secKey", key === "yes" ? "Enabled" : key ? "Disabled" : "--", key === "yes" ? "ok" : key ? "warn" : "muted");

    const pw = str(ssh.passwordauthentication, "");
    tile("secPassword", pw === "no" ? "Disabled" : pw ? "Enabled" : "--", pw === "no" ? "ok" : pw ? "crit" : "muted");

    const root = str(ssh.permitrootlogin, "");
    tile("secRoot", root === "no" ? "Blocked" : root || "--", root === "no" ? "ok" : root ? "warn" : "muted");

    const ports = Array.isArray(s.external_ports) ? s.external_ports.filter(p => typeof p === "string") : null;
    tile("secPorts", ports === null ? "--" : ports.join(", ") || "none", "muted");

    const failed = num(s.failed_count);
    tile("secFailed", count(failed), failed === null ? "muted" : failed ? "crit" : "ok");

    const age = num(s.age_seconds);
    setText("securityTimestamp", typeof s.timestamp === "string"
        ? `Collector snapshot: ${s.timestamp}` + (age === null ? "" : ` (${age}s ago)`)
        : "Waiting for security collector…");

    const l = obj(d.logins);
    setText("loginSuccess", count(l.success_24h));
    setText("loginFailed", count(l.failed_24h));
    setText("loginThrottled", count(l.throttled_24h));
    setText("loginRevoked", count(l.revoked_24h));
}

function renderTopology(d) {
    const n = obj(d.network);
    const services = obj(d.services);
    setText("topoHost", str(d.hostname, "Server"));
    setText("topoIp", `${str(n.interface)} · ${str(n.ip)}`);
    setText("topoGateway", `gateway ${str(n.gateway)}`);

    const fw = obj(d.security).firewall_active;
    setState(setText("topoUfw", fw === true ? "active" : fw === false ? "inactive" : "unknown"),
        fw === true ? "ok" : fw === false ? "crit" : "muted");

    const shown = ["nginx", "php", "mariadb", "ssh", "cockpit"].filter(k => services[k] && typeof services[k] === "object");
    $("topologyServices").replaceChildren(...shown.map(k => {
        const s = services[k];
        const b = el("button", null, "topology-node");
        b.type = "button";
        b.dataset.node = k;
        b.append(
            el("strong", k),
            el("small", str(s.unit)),
            setState(el("span", str(s.active, "unknown"), "topology-state"),
                s.active === "active" ? "ok" : s.active === "failed" ? "crit" : "warn")
        );
        return b;
    }));
}

// Topoloji açıklamaları sabit metindir; canlı değerler tıklama anındaki son API verisinden eklenir.
const TOPOLOGY_INFO = {
    client: () => "Admin workstation — panel via ssh -p 2222 -L 8443:127.0.0.1:443 → https://127.0.0.1:8443. "
        + "Every panel request therefore reaches nginx from 127.0.0.1.",
    nat: d => "VirtualBox NAT — host 2222 → guest 22 (SSH) is the only port forward; panel and Cockpit go through SSH tunnels. "
        + `Gateway ${str(obj(d.network).gateway)}; SSH connections arrive from 10.0.2.2.`,
    ufw: d => "UFW — default deny incoming. External listeners: "
        + `${list(obj(d.security).external_ports).join(", ") || "none"}. Port 80 is closed; nginx listens on 127.0.0.1:443 only.`,
    server: d => `${str(d.hostname)} — ${str(obj(d.network).interface)} ${str(obj(d.network).ip)}, uptime ${formatUptime(d.uptime)}.`,
    nginx: () => "nginx — HTTPS on 127.0.0.1:443 only (reachable through the SSH tunnel). Serves an explicit allow-list of paths; everything else is 404.",
    php: () => "PHP-FPM — runs as www-data; panel code lives outside the web root (/etc/securecore). No root privileges, no sudo.",
    mariadb: () => "MariaDB — www-data authenticates via unix_socket (no password); least-privilege grants, audit log is append-only.",
    ssh: () => "OpenSSH — key-only authentication, root login disabled. Deploy scripts never restart it (reload only).",
    cockpit: () => `Cockpit — management console on 127.0.0.1:9090 only, reached via ssh -p 2222 -L 9090:127.0.0.1:9090 → ${COCKPIT_URL}`
};

function showTopologyInfo(node) {
    const fn = TOPOLOGY_INFO[node];
    if (!fn) return;
    let text;
    try {
        text = fn(obj(state.lastData));
    } catch (e) {
        text = "--";
    }
    setText("topologyDetails", text);
}

/* ------------------------------------------------------------------ çizim döngüsü */

const CARDS = {
    host: renderHost,
    stats: renderStats,
    metrics: renderMetrics,
    network: renderNetwork,
    chart: renderChart,
    services: renderServices,
    alerts: renderAlerts,
    departments: renderDepartments,
    folders: renderFolders,
    identity: renderIdentity,
    security: renderSecurity,
    topology: renderTopology
};

// Bir kart hata verirse "--" yazılacak alanlar
const CARD_FALLBACKS = {
    host: ["hostInfo"],
    stats: ["statDepartments", "statServices", "statFailed"],
    metrics: ["cpuValue", "cpuDetail", "ramValue", "ramDetail", "diskValue", "diskDetail"],
    network: ["netValue", "netDetail", "netSub"],
    chart: ["chartStatus"],
    services: ["servicesHead"],
    alerts: ["alertsHead", "alertsFullHead"],
    departments: ["deptHead"],
    folders: ["foldersHead"],
    identity: ["idPanelUsers", "idLinuxMembers", "idIssues", "identityHead"],
    security: ["securityStatus", "secFirewall", "secKey", "secPassword", "secRoot", "secPorts", "secFailed",
        "loginSuccess", "loginFailed", "loginThrottled", "loginRevoked"],
    topology: ["topoIp", "topoGateway", "topoUfw"]
};

/** Her kart bağımsız çizilir. Dönen dizi: hata veren kartların adları. */
function renderCards(data) {
    const failed = [];
    for (const [name, fn] of Object.entries(CARDS)) {
        try {
            fn(data);
        } catch (e) {
            failed.push(name);
            console.warn(`SecureCore: "${name}" card failed:`, e && e.message ? e.message : e);
            for (const id of CARD_FALLBACKS[name] || []) setText(id, "--");
        }
    }
    return failed;
}

function setApiStatus(text, s) {
    setText("apiStatusText", text);
    setState($("apiStatus"), s);
}

function renderOffline() {
    setApiStatus("API Offline", "crit");
    for (const name of Object.keys(CARD_FALLBACKS)) {
        if (name === "host") continue;          // son bilinen host bilgisi kalsın
        for (const id of CARD_FALLBACKS[name]) setText(id, "--");
    }
    for (const k of ["cpu", "ram", "disk"]) {
        const bar = $(k + "Bar");
        if (bar) bar.style.width = "0%";
    }
}

async function updateDashboard() {
    if (state.expired) return;
    try {
        const res = await api(API.status);
        if (!res.ok) throw new Error("HTTP " + res.status);
        state.lastData = res.body;
        const failed = renderCards(res.body);
        if (failed.length) setApiStatus(`API Connected (partial: ${failed.join(", ")})`, "warn");
        else setApiStatus("API Connected", "ok");
    } catch (e) {
        if (e instanceof SessionExpired) return;
        console.error("SecureCore: status request failed:", e && e.message ? e.message : e);
        renderOffline();
    } finally {
        if (!state.expired) state.timer = setTimeout(updateDashboard, REFRESH_MS);
    }
}

/* ------------------------------------------------------------------ Logs */

function readLogFilters() {
    return {
        action: $("logAction").value || "",
        q: ($("logQuery").value || "").trim(),
        from: $("logFrom").value || "",
        to: $("logTo").value || ""
    };
}

async function loadLogs(page = state.logs.page) {
    if (state.expired) return;
    const params = new URLSearchParams({ page: String(page), per_page: "25" });
    for (const [k, v] of Object.entries(state.logs.filters)) if (v) params.set(k, v);

    const err = $("logsError");
    err.textContent = "";
    try {
        const res = await api(`${API.logs}?${params}`);
        if (!res.ok) {
            err.textContent = str(res.body.error, `Logs unavailable (HTTP ${res.status})`);
            setState(err, "crit");
            return;
        }
        renderLogs(res.body);
    } catch (e) {
        if (e instanceof SessionExpired) return;
        err.textContent = "Logs unavailable (network error)";
        setState(err, "crit");
    }
}

function logState(action) {
    if (/FAILED|THROTTLED|REVOKED/.test(action)) return "warn";
    if (/SUCCESS/.test(action)) return "ok";
    return "muted";
}

function renderLogs(d) {
    const items = list(d.items).filter(r => r && typeof r === "object");
    state.logs.page = num(d.page) || 1;
    state.logs.pages = num(d.pages) || 1;

    const sel = $("logAction");
    const actions = list(d.actions).filter(a => typeof a === "string");
    if (actions.length) {
        const current = state.logs.filters.action || "";
        const all = el("option", "All actions");
        all.value = "";
        sel.replaceChildren(all, ...actions.map(a => {
            const o = el("option", a);
            o.value = a;
            return o;
        }));
        sel.value = actions.includes(current) ? current : "";
    }

    const tbody = $("logsBody");
    if (items.length === 0) {
        emptyRow(tbody, 7, "No matching audit records");
    } else {
        tbody.replaceChildren(...items.map(r => {
            const action = str(r.action);
            const tr = el("tr");
            tr.append(
                el("td", str(r.id), "mono"),
                el("td", str(r.created_at), "mono"),
                setState(el("td", action, "mono"), logState(action)),
                el("td", str(r.username, "—")),
                el("td", str(r.username_attempted, "—")),
                el("td", str(r.ip_address, "—"), "mono"),
                el("td", str(r.details, ""))
            );
            return tr;
        }));
    }
    const total = num(d.total);
    setText("logsHead", total === null ? "--" : `${total} record(s)`);
    setText("logsPageInfo", `Page ${state.logs.page} / ${state.logs.pages}`);
    $("logsPrev").disabled = state.logs.page <= 1;
    $("logsNext").disabled = state.logs.page >= state.logs.pages;
}

/* ------------------------------------------------------------------ eylemler */

async function runScan(button) {
    const out = $("scanResult");
    if (button) button.disabled = true;
    try {
        const res = await api(API.scan, { method: "POST", headers: { "X-CSRF-Token": csrfToken() } });
        const msg = str(res.body.message, str(res.body.error, `HTTP ${res.status}`));
        out.textContent = res.status === 202 ? `${msg}. Results appear under Security within ~30s.` : msg;
        setState(out, res.status === 202 ? "ok" : res.status === 429 ? "warn" : "crit");
    } catch (e) {
        if (e instanceof SessionExpired) return;
        out.textContent = "Scan request failed (network error)";
        setState(out, "crit");
    } finally {
        if (button) setTimeout(() => { button.disabled = false; }, 5000);
    }
}

/* ------------------------------------------------------------------ gezinme */

function currentView() {
    const v = (window.location.hash || "").replace(/^#/, "");
    return VIEWS.includes(v) ? v : "dashboard";
}

function showView() {
    const view = currentView();
    for (const v of VIEWS) {
        const section = $("view-" + v);
        if (section) section.hidden = v !== view;
    }
    for (const a of document.querySelectorAll("#navMenu a[data-view]")) {
        const active = a.dataset.view === view;
        a.classList.toggle("active", active);
        if (active) a.setAttribute("aria-current", "page");
        else a.removeAttribute("aria-current");
    }
    if (view === "logs") loadLogs(1);
}

function updateClock() {
    const now = new Date();
    setText("dateText", now.toLocaleDateString("tr-TR", { weekday: "long", day: "numeric", month: "long", year: "numeric" }));
    setText("timeText", now.toLocaleTimeString("tr-TR"));
}

function init() {
    const on = (id, evt, fn) => {
        const e = $(id);
        if (e) e.addEventListener(evt, fn);
    };
    on("btnScan", "click", e => runScan(e.currentTarget));
    on("qaScan", "click", e => runScan(e.currentTarget));
    on("qaCockpit", "click", () => window.open(COCKPIT_URL, "_blank", "noopener,noreferrer"));
    on("topologyMap", "click", e => {
        const node = e.target && e.target.closest ? e.target.closest(".topology-node") : null;
        if (node && node.dataset.node) showTopologyInfo(node.dataset.node);
    });
    on("logFilters", "submit", e => {
        e.preventDefault();
        state.logs.filters = readLogFilters();
        loadLogs(1);
    });
    on("logReset", "click", () => {
        for (const id of ["logAction", "logQuery", "logFrom", "logTo"]) $(id).value = "";
        state.logs.filters = {};
        loadLogs(1);
    });
    on("logsPrev", "click", () => loadLogs(Math.max(1, state.logs.page - 1)));
    on("logsNext", "click", () => loadLogs(Math.min(state.logs.pages, state.logs.page + 1)));

    window.addEventListener("hashchange", showView);
    showView();
    updateClock();
    setInterval(updateClock, 1000);
    updateDashboard();
}

init();
