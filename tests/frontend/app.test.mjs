// SecureCore frontend testleri — sadece Node yerleşik modülleri (npm paketi yok).
//
//   node --test tests/frontend/*.test.mjs
//
// app.js, gerçek index.html'deki id'lerden kurulan minimal bir sahte DOM ve sahte fetch() ile
// izole bir vm bağlamında çalıştırılır. Böylece:
//   - API yanıtı eksik/bozuk olduğunda panelin çökmediği ve kartın "--" gösterdiği,
//   - app.js'in kullandığı her id'nin index.html'de gerçekten var olduğu,
//   - 401'de yoklamanın durup login'e yönlendirildiği
// doğrulanır. Görsel düzen test edilmez.

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";

const ROOT = new URL("../../", import.meta.url);
const read = p => readFileSync(new URL(p, ROOT), "utf8");
const APP_SRC = read("rootfs/var/www/securecore/js/app.js");
const INDEX = read("rootfs/var/www/securecore/index.html");
const FIXTURE = JSON.parse(readFileSync(new URL("fixtures/status.json", import.meta.url), "utf8"));
const LOGS_FIXTURE = JSON.parse(readFileSync(new URL("fixtures/logs.json", import.meta.url), "utf8"));
const fixture = () => structuredClone(FIXTURE);

const HTML_IDS = new Set([...INDEX.matchAll(/\sid="([^"]+)"/g)].map(m => m[1]));
const NAV_VIEWS = [...INDEX.matchAll(/data-view="([^"]+)"/g)].map(m => m[1]);

/* ------------------------------------------------------------------ sahte DOM */

function makeEl(tag = "div") {
    const classes = new Set();
    const listeners = {};
    return {
        tagName: tag.toUpperCase(), className: "", textContent: "", hidden: false, disabled: false,
        value: "", type: "", style: {}, dataset: {}, children: [], attrs: {},
        classList: {
            add: c => classes.add(c), remove: c => classes.delete(c), contains: c => classes.has(c),
            toggle: (c, on) => (on ?? !classes.has(c)) ? (classes.add(c), true) : (classes.delete(c), false)
        },
        set innerHTML(v) { throw new Error("innerHTML kullanıldı: " + String(v).slice(0, 40)); },
        append(...c) { this.children.push(...c); },
        replaceChildren(...c) { this.children = c; },
        setAttribute(k, v) { this.attrs[k] = String(v); },
        getAttribute(k) { return this.attrs[k] ?? null; },
        removeAttribute(k) { delete this.attrs[k]; },
        addEventListener(evt, fn) { (listeners[evt] ??= []).push(fn); },
        closest() { return null; },
        fire(evt, extra = {}) {
            const ev = { currentTarget: this, target: this, preventDefault() {}, ...extra };
            return Promise.all((listeners[evt] ?? []).map(fn => fn(ev)));
        }
    };
}

function makeDom() {
    const byId = new Map([...HTML_IDS].map(id => [id, makeEl()]));
    const navLinks = NAV_VIEWS.map(v => Object.assign(makeEl("a"), { dataset: { view: v } }));
    const meta = makeEl("meta");
    meta.setAttribute("content", "test-csrf-token");
    return {
        byId, navLinks,
        getElementById: id => byId.get(id) ?? null,      // index.html'de olmayan id → null (gerçek tarayıcı gibi)
        createElement: tag => makeEl(tag),
        querySelector: sel => sel === 'meta[name="csrf-token"]' ? meta : null,
        querySelectorAll: sel => sel === "#navMenu a[data-view]" ? navLinks : []
    };
}

/* ------------------------------------------------------------------ yükleyici */

/**
 * app.js'i yeni bir bağlamda yükler.
 * routes: { "/api/status.php": () => yanıt } — yanıt {status, body, badJson?} ya da Error (ağ hatası)
 */
async function loadApp(routes = {}, { hash = "" } = {}) {
    const document = makeDom();
    const logs = { error: [], warn: [] };
    const timers = [];
    const requests = [];
    const nav = { replaced: null, opened: null };

    const fetch = async (url, options = {}) => {
        requests.push({ url, options });
        const handler = routes[url.split("?")[0]];
        if (!handler) return { ok: false, status: 404, json: async () => ({ error: "not found" }) };
        const r = await handler(url, options);
        if (r instanceof Error) throw r;
        return {
            ok: r.status >= 200 && r.status < 300, status: r.status,
            json: async () => { if (r.badJson) throw new SyntaxError("bad json"); return r.body; }
        };
    };

    const ctx = vm.createContext({
        document,
        window: {
            location: { hash, replace: url => { nav.replaced = url; } },
            open: (...a) => { nav.opened = a; },
            addEventListener() {}
        },
        console: {
            log() {}, info() {},
            warn: (...a) => logs.warn.push(a.map(String).join(" ")),
            error: (...a) => logs.error.push(a.map(String).join(" "))
        },
        fetch,
        AbortSignal: { timeout: () => undefined },
        URLSearchParams,
        setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
        clearTimeout: () => {},
        setInterval: () => 0,
        Date, Math, JSON, Number, String, Array, Object, Promise, Error, Map, Set, RegExp
    });
    vm.runInContext(APP_SRC, ctx, { filename: "app.js" });
    await settle();
    return {
        ctx, document, logs, timers, requests, nav,
        reset() { logs.error.length = 0; logs.warn.length = 0; timers.length = 0; requests.length = 0; },
        text: id => document.byId.get(id)?.textContent,
        st: id => document.byId.get(id)?.dataset.state,
        rows: id => document.byId.get(id)?.children ?? []
    };
}

const settle = () => new Promise(r => setTimeout(r, 0));
const ok = body => () => ({ status: 200, body });

async function render(data, opts) {
    const app = await loadApp({ "/api/status.php": ok(data) }, opts);
    assert.deepEqual(app.logs.error, [], "yüklemede hata");
    assert.deepEqual(app.logs.warn, [], "yüklemede uyarı");
    return app;
}

/* ------------------------------------------------------------------ statik kontroller */

test("app.js sözdizimi geçerli, innerHTML ve inline stil kullanmıyor", () => {
    assert.doesNotThrow(() => new vm.Script(APP_SRC, { filename: "app.js" }));
    assert.doesNotMatch(APP_SRC, /\.innerHTML\s*=/);
    assert.doesNotMatch(APP_SRC, /\.style\.cssText|setAttribute\(\s*["']style/);
});

test("app.js'in kullandığı her id index.html'de var", () => {
    const literal = [...APP_SRC.matchAll(/(?:\$|setText|tile)\(\s*"([A-Za-z][\w-]*)"\s*[,)]/g)].map(m => m[1]);
    const fallbackBlock = APP_SRC.slice(APP_SRC.indexOf("const CARD_FALLBACKS"), APP_SRC.indexOf("function renderCards"));
    const fallback = [...fallbackBlock.matchAll(/"([A-Za-z][\w-]*)"/g)].map(m => m[1]);
    const derived = ["cpu", "ram", "disk"].flatMap(k => [k + "Value", k + "Detail", k + "Bar"]);
    const views = NAV_VIEWS.map(v => "view-" + v);
    const missing = [...new Set([...literal, ...fallback, ...derived, ...views])].filter(id => !HTML_IDS.has(id));
    assert.ok(literal.length > 40, "id çıkarımı çalışmıyor");
    assert.deepEqual(missing, []);
});

test("CSP uyumu: HTML sayfalarında inline stil/script yok", () => {
    for (const p of ["rootfs/var/www/securecore/index.html", "rootfs/var/www/securecore/login.php",
                     "rootfs/var/www/securecore/errors/429.html"]) {
        const src = read(p);
        assert.doesNotMatch(src, /<style[\s>]/i, `${p}: <style>`);
        assert.doesNotMatch(src, /\sstyle\s*=/i, `${p}: style=""`);
        assert.doesNotMatch(src, /\son[a-z]+\s*=/i, `${p}: inline event handler`);
        assert.doesNotMatch(src, /<script(?![^>]*\ssrc=)[^>]*>/i, `${p}: inline <script>`);
    }
});

/* ------------------------------------------------------------------ dashboard */

test("tam API yanıtı: kartlar doğru değerleri gösterir", async () => {
    const app = await render(fixture());
    assert.equal(app.text("apiStatusText"), "API Connected");
    assert.equal(app.st("apiStatus"), "ok");
    assert.equal(app.text("cpuValue"), "4.1%");
    assert.equal(app.text("ramValue"), "18.4%");
    assert.equal(app.text("ramDetail"), "0.98 / 5.3 GB");
    assert.equal(app.text("diskValue"), "27.8%");
    assert.equal(app.document.byId.get("cpuBar").style.width, "4.1%");
    assert.equal(app.text("netValue"), "0.005 Mbps");
    assert.equal(app.text("netDetail"), "enp0s3");
    assert.equal(app.text("statDepartments"), "4");
    assert.equal(app.text("statServices"), "9/9");
    assert.equal(app.text("statFailed"), "2");
    assert.equal(app.text("hostInfo"), "secorecore-srv01 · 10.0.2.15 · up 1d 2h 3m");
    assert.equal(app.rows("serviceList").length, 9);
    assert.equal(app.text("servicesHead"), "9/9 active");
    assert.equal(app.rows("alertSummary").length, 4);         // özet: ilk 4
    assert.equal(app.rows("alertsFull").length, 7);
    assert.equal(app.rows("deptSummary").length, 4);
    assert.equal(app.text("deptHead"), "4/4 compliant");
    assert.equal(app.rows("foldersBody").length, 4);
    assert.equal(app.rows("panelUsersBody").length, 1);
    assert.equal(app.rows("linuxMembersBody").length, 4);
    assert.equal(app.text("idPanelUsers"), "1/1");
    assert.equal(app.text("secFirewall"), "Active");
    assert.equal(app.st("secFirewall"), "ok");
    assert.equal(app.text("secPassword"), "Disabled");
    assert.equal(app.text("secPorts"), "tcp/22, tcp/9090");
    assert.equal(app.text("loginSuccess"), "3");
    assert.equal(app.text("topoIp"), "enp0s3 · 10.0.2.15");
    assert.equal(app.rows("topologyServices").length, 5);
    assert.notEqual(app.document.byId.get("cpuLine").getAttribute("points"), "");
    assert.ok(app.timers.some(t => t.ms === 3000), "sonraki yoklama planlanmadı");
});

test("sunucu verisi textContent ile yazılır (HTML yorumlanmaz)", async () => {
    const data = fixture();
    data.alerts = [{ severity: "warning", code: "x", message: "<img src=x onerror=alert(1)>" }];
    const app = await render(data);
    assert.equal(app.rows("alertsFull")[0].textContent, "<img src=x onerror=alert(1)>");
});

for (const key of Object.keys(FIXTURE)) {
    test(`"${key}" alanı eksik: panel çökmez, API Offline olmaz`, async () => {
        const data = fixture();
        delete data[key];
        const app = await render(data);
        assert.equal(app.text("apiStatusText"), "API Connected");
    });
}

test("ağ değerleri null: ağ kartı '--' gösterir", async () => {
    const data = fixture();
    data.network.rx_mbps = null;
    data.network.tx_mbps = null;
    const app = await render(data);
    assert.equal(app.text("netValue"), "--");
    assert.equal(app.text("cpuValue"), "4.1%");
});

test("bozuk iç içe veri: sadece ilgili değerler '--'", async () => {
    const data = fixture();
    data.identity = { summary: {} };
    data.folders = { folders: "bozuk" };
    data.alerts = [null, { severity: "warning" }, 42, { severity: "critical", message: "UFW firewall is inactive" }];
    data.services = { nginx: null, php: "x" };
    data.security = { ssh: "bozuk", external_ports: "tcp/22" };
    data.cpu = "yüksek";
    const app = await render(data);
    assert.equal(app.text("apiStatusText"), "API Connected");
    assert.equal(app.text("cpuValue"), "--");
    assert.equal(app.document.byId.get("cpuBar").style.width, "0%");
    assert.equal(app.text("ramValue"), "18.4%");
    assert.equal(app.text("idPanelUsers"), "--");
    assert.equal(app.text("alertsHead"), "1 critical");
    assert.equal(app.text("servicesHead"), "--");
    assert.equal(app.text("secPorts"), "--");
    assert.equal(app.text("secFirewall"), "--");
});

test("eski (1B öncesi) API biçimi: çökmez, ağ kartı '--'", async () => {
    const data = fixture();
    delete data.network;
    delete data.identity;
    data.network_rx_mbps = 0.5;
    data.users = [{ username: "ituser", exists: true }];
    const app = await render(data);
    assert.equal(app.text("netValue"), "--");
    assert.equal(app.text("apiStatusText"), "API Connected");
});

test("bir kart hata verirse durum 'partial' olur, diğerleri çalışır", async () => {
    const data = fixture();
    Object.defineProperty(data, "services", { get() { throw new Error("boom"); }, enumerable: true });
    const app = await loadApp({ "/api/status.php": ok(data) });
    assert.equal(app.text("apiStatusText"), "API Connected (partial: services, topology)");
    assert.equal(app.st("apiStatus"), "warn");
    assert.equal(app.text("servicesHead"), "--");
    assert.equal(app.text("cpuValue"), "4.1%");
});

test("HTTP 503: API Offline, metrikler '--', yoklama devam eder", async () => {
    const app = await loadApp({ "/api/status.php": () => ({ status: 503, body: { error: "x" } }) });
    assert.equal(app.text("apiStatusText"), "API Offline");
    assert.equal(app.st("apiStatus"), "crit");
    assert.equal(app.text("cpuValue"), "--");
    assert.equal(app.text("statServices"), "--");
    assert.ok(app.timers.some(t => t.ms === 3000));
    assert.equal(app.nav.replaced, null);
});

test("ağ hatası ve geçersiz JSON: API Offline", async () => {
    const a = await loadApp({ "/api/status.php": () => new TypeError("Failed to fetch") });
    assert.equal(a.text("apiStatusText"), "API Offline");
    const b = await loadApp({ "/api/status.php": () => ({ status: 200, badJson: true }) });
    assert.equal(b.text("apiStatusText"), "API Offline");
});

test("API kapanıp geri gelince panel kendini toparlar", async () => {
    let up = false;
    const app = await loadApp({ "/api/status.php": () => up ? { status: 200, body: fixture() } : { status: 502, body: {} } });
    assert.equal(app.text("apiStatusText"), "API Offline");
    up = true;
    await app.ctx.updateDashboard();
    assert.equal(app.text("apiStatusText"), "API Connected");
    assert.equal(app.text("cpuValue"), "4.1%");
});

/* ------------------------------------------------------------------ oturum sonu (401) */

test("401: yoklama durur, mesaj gösterilir, login'e yönlendirilir", async () => {
    const app = await loadApp({ "/api/status.php": () => ({ status: 401, body: { error: "Unauthorized" } }) });
    assert.equal(app.text("apiStatusText"), "Oturumunuz sona erdi, lütfen tekrar giriş yapın");
    assert.equal(app.st("apiStatus"), "warn");
    assert.ok(!app.timers.some(t => t.ms === 3000), "401 sonrası yoklama devam ediyor");
    const redirect = app.timers.find(t => t.ms === 1500);
    assert.ok(redirect, "yönlendirme planlanmadı");
    redirect.fn();
    assert.equal(app.nav.replaced, "/login.php?expired=1");
    assert.deepEqual(app.logs.error, []);
});

test("oturum çalışırken düşerse: yönlendirme, sonrasında hiç istek gitmez", async () => {
    let alive = true;
    const app = await loadApp({ "/api/status.php": () => alive ? { status: 200, body: fixture() } : { status: 401, body: {} } });
    assert.equal(app.text("apiStatusText"), "API Connected");
    alive = false;
    app.reset();
    await app.ctx.updateDashboard();
    assert.match(app.text("apiStatusText"), /Oturumunuz sona erdi/);
    assert.equal(app.text("cpuValue"), "4.1%");              // son veri silinmez, sadece yönlendirilir
    app.reset();
    await app.ctx.updateDashboard();
    await app.ctx.loadLogs(1);
    assert.equal(app.requests.length, 0);
});

test("Logs isteğinde 401 de login'e yönlendirir", async () => {
    const app = await loadApp({
        "/api/status.php": ok(fixture()),
        "/api/logs.php": () => ({ status: 401, body: {} })
    }, { hash: "#logs" });
    assert.match(app.text("apiStatusText"), /Oturumunuz sona erdi/);
    app.timers.find(t => t.ms === 1500).fn();
    assert.equal(app.nav.replaced, "/login.php?expired=1");
    assert.equal(app.text("logsError"), "");
});

/* ------------------------------------------------------------------ gezinme */

test("hash gezinmesi: sadece seçili görünüm açık, menü işaretli", async () => {
    const app = await render(fixture(), { hash: "#security" });
    for (const v of NAV_VIEWS) {
        assert.equal(app.document.byId.get("view-" + v).hidden, v !== "security", v);
    }
    const active = app.document.navLinks.filter(a => a.getAttribute("aria-current") === "page").map(a => a.dataset.view);
    assert.deepEqual(active, ["security"]);
});

test("bilinmeyen hash → dashboard", async () => {
    const app = await render(fixture(), { hash: "#<script>" });
    assert.equal(app.document.byId.get("view-dashboard").hidden, false);
    assert.equal(app.document.byId.get("view-logs").hidden, true);
});

/* ------------------------------------------------------------------ Logs */

test("Logs: tablo, sayfalama ve aksiyon listesi dolar", async () => {
    const app = await loadApp({
        "/api/status.php": ok(fixture()),
        "/api/logs.php": ok(structuredClone(LOGS_FIXTURE))
    }, { hash: "#logs" });
    const rows = app.rows("logsBody");
    assert.equal(rows.length, LOGS_FIXTURE.items.length);
    assert.equal(rows[0].children[2].textContent, "LOGIN_FAILED");
    assert.equal(rows[0].children[2].dataset.state, "warn");
    assert.equal(rows[0].children[6].textContent, LOGS_FIXTURE.items[0].details);
    assert.equal(app.text("logsHead"), "57 record(s)");
    assert.equal(app.text("logsPageInfo"), "Page 1 / 3");
    assert.equal(app.document.byId.get("logsPrev").disabled, true);
    assert.equal(app.document.byId.get("logsNext").disabled, false);
    assert.equal(app.rows("logAction").length, LOGS_FIXTURE.actions.length + 1);
});

test("Logs: filtreler sorgu parametresi olarak gider", async () => {
    const app = await loadApp({
        "/api/status.php": ok(fixture()),
        "/api/logs.php": ok(structuredClone(LOGS_FIXTURE))
    }, { hash: "#logs" });
    const by = id => app.document.byId.get(id);
    by("logAction").value = "LOGIN_FAILED";
    by("logQuery").value = "  admin  ";
    by("logFrom").value = "2026-12-01";
    app.reset();
    await by("logFilters").fire("submit");
    const url = new URL(app.requests.at(-1).url, "https://x");
    assert.equal(url.pathname, "/api/logs.php");
    assert.equal(url.searchParams.get("action"), "LOGIN_FAILED");
    assert.equal(url.searchParams.get("q"), "admin");
    assert.equal(url.searchParams.get("from"), "2026-12-01");
    assert.equal(url.searchParams.get("to"), null);
    assert.equal(url.searchParams.get("page"), "1");
});

test("Logs: sunucu hatası mesaj olarak gösterilir, panel etkilenmez", async () => {
    const app = await loadApp({
        "/api/status.php": ok(fixture()),
        "/api/logs.php": () => ({ status: 400, body: { error: "Invalid from date (YYYY-MM-DD)" } })
    }, { hash: "#logs" });
    assert.equal(app.text("logsError"), "Invalid from date (YYYY-MM-DD)");
    assert.equal(app.st("logsError"), "crit");
    assert.equal(app.text("apiStatusText"), "API Connected");
});

test("Logs: bozuk yanıt çökertmez", async () => {
    const app = await loadApp({
        "/api/status.php": ok(fixture()),
        "/api/logs.php": ok({ items: [null, 5, { action: null }], pages: "x" })
    }, { hash: "#logs" });
    assert.equal(app.rows("logsBody").length, 1);
    assert.equal(app.text("logsPageInfo"), "Page 1 / 1");
    assert.deepEqual(app.logs.error, []);
});

/* ------------------------------------------------------------------ Security Scan / Cockpit */

test("Run Security Scan: POST + CSRF başlığı, sonuç mesajı", async () => {
    const app = await loadApp({
        "/api/status.php": ok(fixture()),
        "/api/scan.php": () => ({ status: 202, body: { status: "queued", message: "Security scan queued" } })
    });
    app.reset();
    const btn = app.document.byId.get("btnScan");
    await btn.fire("click");
    const req = app.requests.find(r => r.url === "/api/scan.php");
    assert.equal(req.options.method, "POST");
    assert.equal(req.options.headers["X-CSRF-Token"], "test-csrf-token");
    assert.match(app.text("scanResult"), /^Security scan queued\./);
    assert.equal(app.st("scanResult"), "ok");
    assert.equal(btn.disabled, true);                         // çift tıklamaya karşı kısa süre kilitli
    app.timers.find(t => t.ms === 5000).fn();
    assert.equal(btn.disabled, false);
});

test("Run Security Scan: 429 uyarı olarak gösterilir", async () => {
    const app = await loadApp({
        "/api/status.php": ok(fixture()),
        "/api/scan.php": () => ({ status: 429, body: { status: "recent", message: "Security data is only 5s old; try again shortly" } })
    });
    await app.document.byId.get("qaScan").fire("click");
    assert.equal(app.text("scanResult"), "Security data is only 5s old; try again shortly");
    assert.equal(app.st("scanResult"), "warn");
});

test("Open Cockpit: yeni sekme, noopener", async () => {
    const app = await render(fixture());
    await app.document.byId.get("qaCockpit").fire("click");
    assert.equal(app.nav.opened[0], "https://127.0.0.1:9090/");
    assert.match(app.nav.opened[2], /noopener/);
});
