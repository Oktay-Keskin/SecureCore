function updateClock() {
    const now = new Date();

    document.getElementById("dateText").textContent =
        now.toLocaleDateString("tr-TR");

    document.getElementById("timeText").textContent =
        now.toLocaleTimeString("tr-TR");
}

updateClock();
setInterval(updateClock, 1000);

const cards = document.querySelectorAll(".metric-card");
const stats = document.querySelectorAll(".mini-stat");
const status = document.querySelector(".status-pill");

// --- Güvenli veri yardımcıları: API'de bir alan eksik/bozuksa hata atmak yerine null döner
function num(value) {
    return typeof value === "number" && Number.isFinite(value) ? value : null;
}

function fmt(value, suffix = "", digits = null) {
    const n = num(value);
    if (n === null) return "--";
    return (digits === null ? String(n) : n.toFixed(digits)) + suffix;
}

function list(value) {
    return Array.isArray(value) ? value : [];
}

// showBar=false: bu kartta ilerleme çubuğu yok (ağ). percent null ise çubuk 0'a iner.
function updateMetric(index, value, detail, percent, showBar = true) {
    const card = cards[index];

    card.querySelector(".metric-value").textContent = value;
    card.querySelector(".card-head span").textContent = detail;

    const bar = card.querySelector(".progress-fill");

    if (!showBar) {
        bar.parentElement.style.display = "none";
        return;
    }
    const p = num(percent);
    bar.style.transition = "width 0.7s ease";
    bar.style.width = (p === null ? 0 : Math.max(0, Math.min(100, p))) + "%";
}

function formatUptime(seconds) {
    if (num(seconds) === null) return "--";
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor(seconds % 86400 / 3600);
    const minutes = Math.floor(seconds % 3600 / 60);

    return `${days}d ${hours}h ${minutes}m`;
}

function setStatus(message, color) {
    const dot = document.createElement("span");
    dot.className = "dot";
    dot.style.background = color;
    dot.style.boxShadow = `0 0 12px ${color}`;

    status.replaceChildren(dot, message);
}

stats[2].querySelector("p").textContent = "Failed Logins (24h)";
stats[1].querySelector("p").textContent = "Active Service Units";

document.querySelector(".large-card .card-head span")
    .textContent = "Last verified";

document.querySelectorAll(".service-item .badge")
    .forEach(el => {
        el.textContent = "Configured";
    });
function updateServices(services) {
    if (!services || typeof services !== "object") services = {};
    updateTopology(services);
    const keys = ["nginx", "cockpit", "ssh", "ufw"];
    const rows = document.querySelectorAll(".service-item");

    rows.forEach((row, index) => {
        const service = services[keys[index]];
        const badge = row.querySelector(".badge");
        const active = service?.active === "active";
        const unknown = !service || service.active === "unknown";

        badge.textContent = unknown
            ? "Unknown"
            : active
                ? (keys[index] === "ufw" ? "Unit Active" : "Active")
                : service.active;

        const color = unknown
            ? "#94a3b8"
            : active ? "#34d399" : "#ff4757";

        badge.style.color = color;
        badge.style.borderColor = color;
        badge.style.background = color + "18";
    });

    const values = Object.values(services);
    const activeCount = values.filter(
        service => service?.active === "active"
    ).length;

    stats[1].querySelector("h3").textContent =
        values.length ? `${activeCount}/${values.length}` : "--";

    stats[1].querySelector("p").textContent = "Active Service Units";

    document.querySelector(".large-card .card-head span")
        .textContent = values.length
            ? "Live Monitoring"
            : "Unavailable";
}
const cpuHistory = [];
const ramHistory = [];

function updateChart(data) {
    let panel = document.getElementById("liveAnalytics");

    if (!panel) {
        panel = document.createElement("section");
        panel.id = "liveAnalytics";
        panel.className = "card";
        panel.style.marginBottom = "24px";

        panel.innerHTML = `
            <div class="card-head">
                <h3>Resource Analytics</h3>
                <span id="chartStatus">Collecting data</span>
            </div>

            <svg viewBox="0 0 900 180"
                 style="width:100%;height:220px;margin-top:20px">

                <g id="chartGrid"></g>

                <polyline id="cpuLine"
                    fill="none" stroke="#22d3ee"
                    stroke-width="3" stroke-linejoin="round"/>

                <polyline id="ramLine"
                    fill="none" stroke="#c084fc"
                    stroke-width="3" stroke-linejoin="round"/>

            </svg>

            <div style="display:flex;gap:25px">
                <span style="color:#22d3ee">● CPU Usage</span>
                <span style="color:#c084fc">● Memory Usage</span>
            </div>
        `;

        document.querySelector(".cards-grid").after(panel);

        document.getElementById("chartGrid").innerHTML =
            [0, 25, 50, 75, 100].map(value => {
                const y = 160 - value * 1.45;

                return `
                    <text x="0" y="${y + 4}"
                        fill="#94a3b8" font-size="12">
                        ${value}%
                    </text>

                    <line x1="45" y1="${y}"
                        x2="890" y2="${y}"
                        stroke="#334155"
                        stroke-dasharray="5 5"/>
                `;
            }).join("");
    }

    if (!data) {
        cpuHistory.length = 0;
        ramHistory.length = 0;
        document.getElementById("cpuLine").setAttribute("points", "");
        document.getElementById("ramLine").setAttribute("points", "");
        document.getElementById("chartStatus").textContent =
            "Connection lost";
        return;
    }

    if (num(data.cpu) === null || num(data.ram) === null) {
        document.getElementById("chartStatus").textContent = "Partial data";
        return;
    }
    cpuHistory.push(data.cpu);
    ramHistory.push(data.ram);

    if (cpuHistory.length > 40) cpuHistory.shift();
    if (ramHistory.length > 40) ramHistory.shift();

    function points(values) {
        return values.map((value, index) => {
            const x = 890 - (values.length - 1 - index) * 845 / 39;
            const y = 160 - Math.max(0, Math.min(100, value)) * 1.45;
            return `${x},${y}`;
        }).join(" ");
    }

    document.getElementById("cpuLine")
        .setAttribute("points", points(cpuHistory));

    document.getElementById("ramLine")
        .setAttribute("points", points(ramHistory));

    document.getElementById("chartStatus").textContent =
        `LIVE • ${cpuHistory.length}/40 samples`;
}
// Her kart kendi try/catch'i içinde güncellenir: bir alan eksik/bozuksa sadece o kart
// "--" gösterir, panelin geri kalanı çalışmaya devam eder.
const CARD_FALLBACKS = {
    services:    () => updateServices(null),
    chart:       () => updateChart(null),
    security:    () => updateSecurity(null),
    users:       () => updateUsers(null),
    alerts:      () => updateAlerts(null),
    departments: () => updateDepartments(null),
    stats:       () => updateStats(null),
    cpu:         () => updateMetric(0, "--", "Unavailable", null),
    ram:         () => updateMetric(1, "--", "Unavailable", null),
    disk:        () => updateMetric(2, "--", "Unavailable", null),
    network:     () => updateMetric(3, "--", "Unavailable", null, false)
};

function renderCards(data) {
    const renderers = {
        services:    () => updateServices(data.services),
        chart:       () => updateChart(data),
        security:    () => updateSecurity(data.security),
        users:       () => updateUsers(data.identity),
        alerts:      () => updateAlerts(data.alerts),
        departments: () => updateDepartments(data.folders),
        stats:       () => updateStats(data),
        cpu:  () => updateMetric(0, fmt(data.cpu, "%"), "Live", data.cpu),
        ram:  () => updateMetric(1, fmt(data.ram, "%"),
                  `${fmt(data.ram_used_gb)}/${fmt(data.ram_total_gb)} GiB`, data.ram),
        disk: () => updateMetric(2, fmt(data.disk, "%"),
                  `${fmt(data.disk_used_gb)}/${fmt(data.disk_total_gb)} GiB`, data.disk),
        network: () => {
            const net = data.network && typeof data.network === "object" ? data.network : {};
            updateMetric(3, fmt(net.rx_mbps, " Mbps", 3),
                `${net.interface || "?"} · RX | TX: ${fmt(net.tx_mbps, " Mbps")}`, null, false);
        }
    };

    const failed = [];
    for (const [name, render] of Object.entries(renderers)) {
        try {
            render();
        } catch (error) {
            failed.push(name);
            console.warn(`SecureCore: "${name}" card could not be rendered`, error);
            try { CARD_FALLBACKS[name](); } catch (_) { /* yedek de başarısızsa kartı olduğu gibi bırak */ }
        }
    }
    return failed;
}

function renderOffline() {
    for (const fallback of Object.values(CARD_FALLBACKS)) {
        try { fallback(); } catch (_) { /* yoksay */ }
    }
}

async function updateDashboard() {
    try {
        let data;
        try {
            const response = await fetch("/api/status.php", {
                cache: "no-store",
                signal: AbortSignal.timeout(5000)
            });
            if (!response.ok) {
                throw new Error(`API unavailable (HTTP ${response.status})`);
            }
            data = await response.json();
            if (!data || typeof data !== "object") {
                throw new Error("API returned invalid data");
            }
        } catch (error) {
            renderOffline();
            setStatus("API Offline", "#ff4757");
            console.error(error);
            return;
        }

        const failed = renderCards(data);
        if (failed.length) {
            setStatus(`API Connected (partial: ${failed.join(", ")})`, "#fbbf24");
        } else {
            setStatus("API Connected", "#2bff88");
        }
    } finally {
        setTimeout(updateDashboard, 3000);
    }
}

updateDashboard();



// SecureCore Navigation System

const navigation = {
    "Dashboard": ".topbar",
    "Systems": ".cards-grid",
    "Departments": ".dept-list",
    "Services": ".service-list",
    "Security": ".alerts"
};

const menuLinks = document.querySelectorAll(".nav-menu a");

menuLinks.forEach(link => {
    link.addEventListener("click", event => {
        event.preventDefault();

        const name = link.textContent.trim();
        const selector = navigation[name];

        if (!selector) {
            alert(name + " module is under development.");
            return;
        }

        const target = document.querySelector(selector);

        if (!target) return;

        menuLinks.forEach(item => {
            item.classList.remove("active");
        });

        link.classList.add("active");

        const section = target.closest(".card") || target;

        section.scrollIntoView({
            behavior: "smooth",
            block: "start"
        });
    });
});

// Cockpit Integration

document.querySelectorAll(".quick-actions button")
    .forEach(button => {
        if (button.textContent.trim() === "Open Cockpit") {
            button.addEventListener("click", () => {
                window.open(
                    "https://127.0.0.1:9090",
                    "_blank",
                    "noopener,noreferrer"
                );
            });
        }
    });

// SecureCore Network Topology

function createTopology() {
    if (document.getElementById("networkTopology")) return;

    const panel = document.createElement("section");
    panel.id = "networkTopology";
    panel.className = "card";
    panel.style.marginBottom = "24px";

    panel.innerHTML = `
        <div class="card-head">
            <h3>Network Topology</h3>
            <span>Infrastructure Map</span>
        </div>

        <div class="topology-map">

            <button class="topology-node" data-node="windows">
                <strong>💻 Windows Client</strong>
                <small>127.0.0.1</small>
            </button>

            <div class="topology-link"></div>

            <button class="topology-node" data-node="nat">
                <strong>🌐 VirtualBox NAT</strong>
                <small>Port Forwarding</small>
            </button>

            <div class="topology-link"></div>

            <button class="topology-node" data-node="ufw">
                <strong>🛡 UFW Firewall</strong>
                <small>Access Control</small>
                <span class="topology-state" data-unit="ufw">Unknown</span>
            </button>

            <div class="topology-link"></div>

            <button class="topology-node" data-node="server">
                <strong>🖥 Ubuntu Server</strong>
                <small>10.0.2.15</small>
            </button>

            <div class="topology-link"></div>

            <div class="topology-services">

                <button class="topology-node" data-node="ssh">
                    <strong>SSH</strong>
                    <small>TCP 22</small>
                    <span class="topology-state" data-unit="ssh">Unknown</span>
                </button>

                <button class="topology-node" data-node="nginx">
                    <strong>Nginx</strong>
                    <small>TCP 80</small>
                    <span class="topology-state" data-unit="nginx">Unknown</span>
                </button>

                <button class="topology-node" data-node="cockpit">
                    <strong>Cockpit</strong>
                    <small>TCP 9090</small>
                    <span class="topology-state" data-unit="cockpit">Unknown</span>
                </button>

                <button class="topology-node" data-node="php">
                    <strong>PHP-FPM</strong>
                    <small>Internal Unix Socket</small>
                    <span class="topology-state" data-unit="php">Unknown</span>
                </button>

            </div>

        </div>

        <div class="topology-details" id="topologyDetails">
            Select a device to view connection details.
        </div>
    `;

    document.querySelector(".cards-grid").after(panel);

    const details = {
        windows: "Windows Client | Host management computer | Local access: 127.0.0.1",

        nat: "VirtualBox NAT | SSH: 2222 → 22 | HTTP: 8080 → 80 | Cockpit: 9090 → 9090",

        ufw: "UFW Firewall | Configured allowed ports: 22, 80 and 9090 TCP | Default incoming policy: deny",

        server: "Ubuntu Server 26.04.1 LTS | SecureCore-SRV01 | IP: 10.0.2.15",

        ssh: "OpenSSH | Guest port 22 | Host port 2222 | ED25519 authentication configured",

        nginx: "Nginx Web Server | Guest port 80 | Host port 8080 | SecureCore Portal",

        cockpit: "Cockpit Management Console | HTTPS | Port 9090",

        php: "PHP 8.5 FPM | Internal backend | /run/php/php8.5-fpm.sock | Connected through Nginx"
    };

    panel.querySelectorAll(".topology-node").forEach(node => {
        node.addEventListener("click", () => {
            panel.querySelectorAll(".topology-node").forEach(item => {
                item.classList.remove("selected");
            });

            node.classList.add("selected");

            document.getElementById("topologyDetails")
                .textContent = details[node.dataset.node];
        });
    });
}

function updateTopology(services = {}) {
    document.querySelectorAll(".topology-state").forEach(node => {
        const unit = node.dataset.unit;
        const state = services[unit]?.active || "unknown";

        node.textContent = state === "active"
            ? (unit === "ufw" ? "● Unit Active" : "● Active")
            : state === "unknown" ? "● Unknown" : "● " + state;

        node.style.color = state === "active"
            ? "#34d399"
            : state === "unknown" ? "#94a3b8" : "#ff4757";
    });
}

createTopology();


// SecureCore Security Center

function createSecurityCenter() {
    if (document.getElementById("securityCenter")) return;

    const panel = document.createElement("section");
    panel.id = "securityCenter";
    panel.className = "card";
    panel.style.marginBottom = "24px";

    panel.innerHTML = `
        <div class="card-head">
            <h3>Security Center</h3>
            <span id="securityStatus">Waiting for data</span>
        </div>

        <div class="security-grid">

            <div class="security-tile">
                <span class="security-icon">🛡️</span>
                <p>Firewall Protection</p>
                <strong id="secFirewall">--</strong>
            </div>

            <div class="security-tile">
                <span class="security-icon">🔑</span>
                <p>SSH Public Key</p>
                <strong id="secKey">--</strong>
            </div>

            <div class="security-tile">
                <span class="security-icon">🔒</span>
                <p>Password Login</p>
                <strong id="secPassword">--</strong>
            </div>

            <div class="security-tile">
                <span class="security-icon">👤</span>
                <p>Root SSH Login</p>
                <strong id="secRoot">--</strong>
            </div>

            <div class="security-tile">
                <span class="security-icon">🌐</span>
                <p>Listening Sockets</p>
                <strong id="secPorts">--</strong>
            </div>

            <div class="security-tile">
                <span class="security-icon">⚡</span>
                <p>Failed Services</p>
                <strong id="secFailed">--</strong>
            </div>

        </div>

        <div class="security-footer" id="securityTimestamp">
            Waiting for security collector...
        </div>
    `;

    document.getElementById("networkTopology").after(panel);

    navigation["Security"] = "#securityCenter";
}

function setSecurityValue(id, value, state) {
    const element = document.getElementById(id);

    const colors = {
        good: "#34d399",
        bad: "#ff4757",
        info: "#38bdf8",
        unknown: "#94a3b8"
    };

    element.textContent = value;
    element.style.color = colors[state];
}

function updateSecurity(security) {
    createSecurityCenter();

    const status = document.getElementById("securityStatus");
    const timestamp = document.getElementById("securityTimestamp");

    if (!security || security.status !== "fresh") {
        status.textContent = security?.status === "stale"
            ? "DATA STALE" : "UNAVAILABLE";

        status.style.color = "#fbbf24";

        [
            "secFirewall", "secKey", "secPassword",
            "secRoot", "secPorts", "secFailed"
        ].forEach(id => {
            setSecurityValue(id, "UNKNOWN", "unknown");
        });

        timestamp.textContent = "Security data unavailable or outdated.";
        return;
    }

    status.textContent = "LIVE SECURITY AUDIT";
    status.style.color = "#34d399";

    const fw = security.firewall_active;
    const ssh = security.ssh || {};

    setSecurityValue(
        "secFirewall",
        fw === true ? "ACTIVE" : fw === false ? "INACTIVE" : "UNKNOWN",
        fw === true ? "good" : fw === false ? "bad" : "unknown"
    );

    function sshPolicy(id, value, expected) {
        setSecurityValue(
            id,
            value === "yes" ? "ENABLED" :
            value === "no" ? "DISABLED" :
            value || "UNKNOWN",
            !value ? "unknown" : value === expected ? "good" : "bad"
        );
    }

    sshPolicy("secKey", ssh.pubkeyauthentication, "yes");
    sshPolicy("secPassword", ssh.passwordauthentication, "no");
    sshPolicy("secRoot", ssh.permitrootlogin, "no");

    setSecurityValue(
        "secPorts",
        security.listening_count ?? "--",
        "info"
    );

    setSecurityValue(
        "secFailed",
        security.failed_count ?? "--",
        security.failed_count === 0 ? "good" :
        security.failed_count > 0 ? "bad" : "unknown"
    );

    const time = new Date(security.timestamp);

    timestamp.textContent =
        "Last security audit: " +
        time.toLocaleString("tr-TR") +
        " | Automatic collection: 30s";
}

createSecurityCenter();


// SecureCore Identity & Access Management

function createUserManagement() {
    if (document.getElementById("userManagement")) return;

    const panel = document.createElement("section");
    panel.id = "userManagement";
    panel.className = "card";
    panel.style.marginBottom = "24px";

    panel.innerHTML = `
        <div class="card-head">
            <h3>User Management</h3>
            <span id="userStatus">Waiting for data</span>
        </div>

        <div class="security-grid">
            <div class="security-tile">
                <span class="security-icon">👥</span>
                <p>Panel Accounts</p>
                <strong id="userCount">--</strong>
            </div>

            <div class="security-tile">
                <span class="security-icon">🏢</span>
                <p>Linux Dept. Accounts</p>
                <strong id="groupCount">--</strong>
            </div>

            <div class="security-tile">
                <span class="security-icon">⚠️</span>
                <p>Access Issues</p>
                <strong id="accessIssues">--</strong>
            </div>
        </div>

        <div class="user-list" id="userList"></div>

        <div class="security-footer">
            Linux identity monitoring |
            Read-only access |
            Department membership verification
        </div>
    `;

    document.getElementById("securityCenter").after(panel);

    navigation["Users"] = "#userManagement";
}

function userRow(initials, title, subtitle, badgeText, color) {
    const row = document.createElement("div");
    row.className = "user-row";

    const avatar = document.createElement("div");
    avatar.className = "user-avatar";
    avatar.textContent = initials;

    const info = document.createElement("div");
    info.className = "user-info";
    const name = document.createElement("strong");
    name.textContent = title;
    const sub = document.createElement("p");
    sub.textContent = subtitle;
    info.append(name, sub);

    const badge = document.createElement("span");
    badge.className = "user-state";
    badge.textContent = badgeText;
    badge.style.color = color;

    row.append(avatar, info, badge);
    return row;
}

const ISSUE_TEXT = {
    linux_account_missing: "Linux account missing",
    not_in_department_group: "Not in department group",
    department_group_missing: "Department group missing"
};

// Panel hesapları (MariaDB) + departman gruplarındaki Linux hesapları
function updateUsers(identity) {
    createUserManagement();

    const rows = document.getElementById("userList");
    const status = document.getElementById("userStatus");
    rows.replaceChildren();

    if (!identity || !identity.summary) {
        ["userCount", "groupCount", "accessIssues"].forEach(id => {
            document.getElementById(id).textContent = "--";
        });
        status.textContent = "Data unavailable";
        status.style.color = "#fbbf24";
        return;
    }

    const sum = identity.summary;
    setSecurityValue("userCount", `${fmt(sum.panel_active)}/${fmt(sum.panel_users)}`, "info");
    setSecurityValue("groupCount", fmt(sum.linux_members), "info");
    setSecurityValue("accessIssues", fmt(sum.issues),
        num(sum.issues) === null ? "unknown" : sum.issues === 0 ? "good" : "bad");

    status.textContent = "LIVE IDENTITY MONITORING";
    status.style.color = "#34d399";

    list(identity.panel_users).forEach(u => {
        const username = String(u.username ?? "?");
        const issues = list(u.issues).map(i => ISSUE_TEXT[i] || String(i));
        const linux = u.linux_username ? `Linux: ${u.linux_username}` : "Web-only account";
        const badge = !u.active ? "Inactive"
            : issues.length ? issues.join(", ")
            : "✓ Active";
        const color = !u.active ? "#94a3b8" : issues.length ? "#ff4757" : "#34d399";
        rows.append(userRow(
            username.slice(0, 2).toUpperCase(),
            username,
            `Panel · ${u.role} · ${u.department || "no department"} · ${linux}`,
            badge, color
        ));
    });

    list(identity.linux_members).forEach(m => {
        const username = String(m.username ?? "?");
        rows.append(userRow(
            username.slice(0, 2).toUpperCase(),
            username,
            `Linux · ${m.department} (${m.group})${m.login_shell ? "" : " · no login shell"}`,
            m.panel_account ? `Panel: ${m.panel_account}` : "No panel account",
            m.panel_account ? "#34d399" : "#94a3b8"
        ));
    });

    list(identity.group_issues).forEach(g => {
        rows.append(userRow("!", String(g.group ?? "?"), `${g.department} · Linux group missing`, "Issue", "#ff4757"));
    });
}

const SEVERITY_COLOR = {
    critical: "#ff4757",
    warning: "#fbbf24",
    info: "#38bdf8",
    ok: "#34d399"
};

// Canlı güvenlik uyarıları (sunucuda kural tabanlı üretilir)
function updateAlerts(alerts) {
    const ul = document.querySelector(".alerts");
    if (!ul) return;
    ul.replaceChildren();

    const head = ul.closest(".card").querySelector(".card-head span");

    if (!Array.isArray(alerts)) {
        const li = document.createElement("li");
        li.textContent = "Security data unavailable";
        ul.append(li);
        head.textContent = "Unavailable";
        head.style.color = "#94a3b8";
        return;
    }

    alerts = alerts.filter(a => a && typeof a === "object");
    const problems = alerts.filter(a => a.severity === "critical" || a.severity === "warning").length;
    head.textContent = problems ? `${problems} issue(s)` : "All clear";
    head.style.color = problems ? "#fbbf24" : "#34d399";

    alerts.forEach(a => {
        const li = document.createElement("li");
        li.textContent = String(a.message ?? "");
        li.style.color = SEVERITY_COLOR[a.severity] || "";
        li.title = String(a.severity ?? "").toUpperCase();
        ul.append(li);
    });
}

// Departman klasörleri: /srv/securecore/<grup> izin/setgid uyumu
function updateDepartments(folders) {
    const box = document.querySelector(".dept-list");
    if (!box) return;
    box.replaceChildren();

    const head = box.closest(".card").querySelector(".card-head span");

    if (!folders || !Array.isArray(folders.folders)) {
        head.textContent = "Unavailable";
        head.style.color = "#94a3b8";
        return;
    }

    head.textContent = `${fmt(folders.compliant)}/${fmt(folders.total)} folders compliant`;
    head.style.color = folders.issues ? "#fbbf24" : "#34d399";

    folders.folders.filter(f => f && typeof f === "object").forEach(f => {
        const item = document.createElement("div");
        item.className = "dept";
        const issues = list(f.issues);
        const ok = f.exists === true && issues.length === 0;
        item.textContent = `${f.department ?? "?"} — ${f.exists ? `${f.owner}:${f.group} ${f.mode}` : "missing"}`
            + (ok ? " ✓" : ` ⚠ ${issues.join(", ") || "unknown"}`);
        item.title = `${f.path ?? ""} (expected ${f.expected || "root:<group> 2770"})`;
        item.style.color = ok ? "" : "#fbbf24";
        box.append(item);
    });
}

function updateStats(data) {
    const st = data && data.stats && typeof data.stats === "object" ? data.stats : {};
    stats[0].querySelector("h3").textContent = fmt(st.departments);
    stats[2].querySelector("h3").textContent = fmt(st.failed_logins);
    stats[2].querySelector("h3").style.color = num(st.failed_logins) > 0 ? "#fbbf24" : "";

    const sub = document.querySelector(".topbar p");
    sub.textContent = data
        ? `${data.hostname || "?"} · ${data.network?.ip || "no IP"} · uptime ${formatUptime(data.uptime)}`
        : "Monitoring unavailable";
}

createUserManagement();

