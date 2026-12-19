// SecureCore frontend testleri — sadece Node yerleşik modülleri (npm paketi yok).
//
//   node --test tests/frontend/
//
// app.js, sahte (minimal) bir DOM ve sahte fetch() ile izole bir vm bağlamında çalıştırılır.
// Amaç: API yanıtının şekli değiştiğinde/eksik alan geldiğinde panelin çökmediğini ve
// kartların doğru değeri ya da "--" gösterdiğini doğrulamak. Görsel düzen test edilmez.

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";

const ROOT = new URL("../../", import.meta.url);
const APP_SRC = readFileSync(new URL("rootfs/var/www/securecore/js/app.js", ROOT), "utf8");
const FIXTURE = JSON.parse(readFileSync(new URL("tests/frontend/fixtures/status.json", import.meta.url), "utf8"));
const fixture = () => structuredClone(FIXTURE);

// index.html'deki eleman sayıları (querySelectorAll için)
const COUNTS = {
    ".metric-card": 4, ".mini-stat": 3, ".service-item": 4, ".service-item .badge": 4,
    ".nav-menu a": 8, ".quick-actions button": 4, ".topology-state": 4, ".topology-node": 8
};
// JS'in kendisinin oluşturduğu paneller: oluşturulana kadar getElementById null döner
const PANEL_IDS = new Set(["liveAnalytics", "networkTopology", "securityCenter", "userManagement"]);

function makeDom() {
    const byId = new Map();

    function makeEl(tag = "div") {
        const el = {
            tagName: tag.toUpperCase(), className: "", textContent: "", title: "", hidden: false,
            style: {}, dataset: {}, children: [], attrs: {}, parentElement: { style: {} },
            _q: new Map(), _qa: new Map(), _id: "",
            get id() { return this._id; },
            set id(v) { this._id = v; byId.set(v, this); },
            set innerHTML(v) { this._html = String(v); },
            get innerHTML() { return this._html ?? ""; },
            querySelector(sel) {
                if (!this._q.has(sel)) this._q.set(sel, makeEl());
                return this._q.get(sel);
            },
            querySelectorAll(sel) {
                if (!this._qa.has(sel)) this._qa.set(sel, Array.from({ length: COUNTS[sel] ?? 0 }, () => makeEl()));
                return this._qa.get(sel);
            },
            append(...c) { this.children.push(...c); },
            replaceChildren(...c) { this.children = c; },
            after() {}, addEventListener() {}, removeAttribute() {},
            setAttribute(k, v) { this.attrs[k] = String(v); },
            getAttribute(k) { return this.attrs[k]; },
            closest() { return (this._closest ??= makeEl()); },
            classList: { add() {}, remove() {}, contains: () => false, toggle() {} }
        };
        return el;
    }

    const document = makeEl("document");
    document.createElement = tag => makeEl(tag);
    document.getElementById = id => {
        if (byId.has(id)) return byId.get(id);
        if (PANEL_IDS.has(id)) return null;
        const el = makeEl();
        byId.set(id, el);
        return el;
    };
    return document;
}

/** app.js'i yeni bir bağlamda yükler. respond(): fetch'in döndüreceği Response benzeri nesne. */
async function loadApp(respond) {
    const document = makeDom();
    const logs = { error: [], warn: [] };
    const ctx = vm.createContext({
        document,
        window: { open() {} },
        alert() {},
        console: {
            log() {}, info() {},
            warn: (...a) => logs.warn.push(a.map(String).join(" ")),
            error: (...a) => logs.error.push(a.map(String).join(" "))
        },
        fetch: async () => respond(),
        AbortSignal: { timeout: () => undefined },
        setTimeout: () => 0,            // 3 sn'lik döngüyü testte çalıştırma
        setInterval: () => 0,
        Date, Math, JSON, Number, String, Array, Object, Promise, Error, Map, Set
    });
    vm.runInContext(APP_SRC, ctx, { filename: "app.js" });
    await new Promise(r => setImmediate(r));      // yüklemedeki ilk updateDashboard() bitsin
    logs.error.length = 0;
    logs.warn.length = 0;
    return { ctx, document, logs };
}

const ok = data => () => ({ ok: true, status: 200, json: async () => data });

function view(document) {
    const pill = document.querySelector(".status-pill").children;
    const cards = document.querySelectorAll(".metric-card");
    const stats = document.querySelectorAll(".mini-stat");
    return {
        status: String(pill[1] ?? ""),
        metric: i => cards[i].querySelector(".metric-value").textContent,
        stat: i => String(stats[i].querySelector("h3").textContent),
        alerts: document.querySelector(".alerts").children.length,
        depts: document.querySelector(".dept-list").children.length,
        users: document.getElementById("userList").children.length
    };
}

async function render(data) {
    const app = await loadApp(ok(data));
    await app.ctx.updateDashboard();             // hata fırlatırsa test düşer
    return { ...app, v: view(app.document) };
}

// ---------------------------------------------------------------------------

test("app.js sözdizimi geçerli", () => {
    assert.doesNotThrow(() => new vm.Script(APP_SRC, { filename: "app.js" }));
});

test("tam API yanıtı: tüm kartlar doğru değerleri gösterir", async () => {
    const { v, logs } = await render(fixture());
    assert.equal(v.status, "API Connected");
    assert.deepEqual(logs.error, []);
    assert.deepEqual(logs.warn, []);
    assert.equal(v.metric(0), "4.1%");
    assert.equal(v.metric(1), "18.4%");
    assert.equal(v.metric(2), "27.8%");
    assert.equal(v.metric(3), "0.005 Mbps");
    assert.equal(v.stat(0), "4");
    assert.equal(v.stat(1), "7/7");
    assert.equal(v.stat(2), "2");
    assert.equal(v.alerts, 5);
    assert.equal(v.depts, 4);
    assert.equal(v.users, 5);                     // 1 panel + 4 Linux hesabı
});

for (const key of Object.keys(FIXTURE)) {
    test(`"${key}" alanı eksik: panel çökmez, API Offline olmaz`, async () => {
        const data = fixture();
        delete data[key];
        const { v, logs } = await render(data);
        assert.ok(v.status.startsWith("API Connected"), `durum: ${v.status}`);
        assert.deepEqual(logs.error, []);
    });
}

test("ağ değerleri null: ağ kartı '--' gösterir", async () => {
    const data = fixture();
    data.network.rx_mbps = null;
    data.network.tx_mbps = null;
    const { v } = await render(data);
    assert.equal(v.metric(3), "--");
    assert.equal(v.status, "API Connected");
});

test("network alanı yok: ağ kartı '--', diğer kartlar çalışır", async () => {
    const data = fixture();
    delete data.network;
    const { v } = await render(data);
    assert.equal(v.metric(3), "--");
    assert.equal(v.metric(0), "4.1%");
});

test("bozuk iç içe veri: sadece ilgili kart etkilenir", async () => {
    const data = fixture();
    data.identity = { summary: {} };               // listeler yok
    data.folders = { folders: "bozuk" };
    data.alerts = [null, { severity: "warning" }, 42];
    data.cpu = "yüksek";                          // sayı değil
    const { v, logs } = await render(data);
    assert.ok(v.status.startsWith("API Connected"), v.status);
    assert.equal(v.metric(0), "--");
    assert.equal(v.metric(1), "18.4%");
    assert.deepEqual(logs.error, []);
});

test("eski (1B öncesi) API biçimi: çökmez, ağ kartı '--'", async () => {
    const data = fixture();
    delete data.network;
    data.network_rx_mbps = 0.5;                   // eski alan adları
    data.users = [{ username: "ituser", exists: true }];
    delete data.identity;
    const { v } = await render(data);
    assert.equal(v.metric(3), "--");
    assert.ok(v.status.startsWith("API Connected"), v.status);
});

test("HTTP 503: API Offline, metrikler '--'", async () => {
    const app = await loadApp(() => ({ ok: false, status: 503, json: async () => ({ error: "x" }) }));
    await app.ctx.updateDashboard();
    const v = view(app.document);
    assert.equal(v.status, "API Offline");
    assert.equal(v.metric(0), "--");
    assert.equal(v.stat(1), "--");
});

test("geçersiz JSON: API Offline", async () => {
    const app = await loadApp(() => ({ ok: true, status: 200, json: async () => { throw new SyntaxError("bad json"); } }));
    await app.ctx.updateDashboard();
    assert.equal(view(app.document).status, "API Offline");
});

test("bir kart hata verirse durum 'partial' olarak raporlanır", async () => {
    const data = fixture();
    // services'i hata fırlatan bir getter ile boz → sadece "services" kartı düşmeli
    Object.defineProperty(data, "services", { get() { throw new Error("boom"); }, enumerable: true });
    const { v, logs } = await render(data);
    assert.match(v.status, /^API Connected \(partial: services\)$/);
    assert.equal(v.metric(0), "4.1%");
    assert.equal(logs.warn.length, 1);
});
