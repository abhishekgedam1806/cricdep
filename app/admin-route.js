// Super Admin Panel SPA Routing Controller

let currentAdminView = "";
const ADMIN_DEFAULT_USER_AVATAR = "assets/images/avatars/player-default.webp";
const ADMIN_LEGACY_USER_AVATAR_RE = /assets\/images\/(?:avatars\/avatar_(?:bowler|batsman\.(?:jpg|png)|allrounder|keeper|spinner|striker)|default_player\.png|logo\.png)/i;

function adminResolveUserAvatar(src, fallback = ADMIN_DEFAULT_USER_AVATAR) {
    let clean = String(src || "").trim();
    if (!clean || clean === "null" || clean === "undefined" || clean.includes("placeholder") || ADMIN_LEGACY_USER_AVATAR_RE.test(clean)) {
        return fallback;
    }
    if (/^\/(?:assets|uploads)\//i.test(clean)) {
        clean = clean.replace(/^\/+/, "");
    }
    return clean;
}

function adminResolveEntityLogo(src, fallback = "assets/images/logo.png") {
    let clean = String(src || "").trim();
    if (!clean || clean === "null" || clean === "undefined" || clean.includes("placeholder") || /unsplash\.com\/photo-1540747737956/i.test(clean)) {
        return fallback;
    }
    if (/^\/(?:assets|uploads)\//i.test(clean)) {
        clean = clean.replace(/^\/+/, "");
    }
    return clean;
}

function adminCompressImageFile(file, maxDim, onDone) {
    if (!file) return;
    if (file.size > 5 * 1024 * 1024) {
        alert("Please select an image smaller than 5MB.");
        return;
    }
    const reader = new FileReader();
    reader.onload = (ev) => {
        const img = new Image();
        img.onload = () => {
            let w = img.width || maxDim;
            let h = img.height || maxDim;
            if (w > maxDim || h > maxDim) {
                if (w > h) { h = Math.round((h * maxDim) / w); w = maxDim; }
                else { w = Math.round((w * maxDim) / h); h = maxDim; }
            }
            const canvas = document.createElement("canvas");
            canvas.width = w;
            canvas.height = h;
            canvas.getContext("2d").drawImage(img, 0, 0, w, h);
            let encoded = canvas.toDataURL("image/webp", 0.76);
            if (!/^data:image\/webp;/i.test(encoded)) encoded = canvas.toDataURL("image/jpeg", 0.76);
            onDone(encoded);
        };
        img.onerror = () => alert("Could not read this image file.");
        img.src = ev.target.result;
    };
    reader.readAsDataURL(file);
}

let isValidAdminAccount = (user) => Boolean(
    user && ["admin", "super_admin"].includes(String(user.role || "").toLowerCase())
);

let parseStoredAdminUser = () => {
    try {
        const raw = localStorage.getItem("admin_user");
        if (!raw) return null;
        const parsed = JSON.parse(raw);
        return isValidAdminAccount(parsed) ? parsed : null;
    } catch (_) {
        return null;
    }
};

let applyAdminHeaderUI = (user) => {
    let nameEl = document.querySelector("#admin-profile-name");
    if (nameEl) nameEl.innerText = user.name || "Admin";

    let roleEl = document.querySelector("#admin-role-breadcrumbs");
    if (roleEl) {
        roleEl.innerText = user.role === "super_admin" ? "Super Admin" : "Administrator";
    }

    let avatarEl = document.querySelector("#admin-header-avatar");
    if (avatarEl) {
        avatarEl.onerror = function () { this.onerror = null; this.src = ADMIN_DEFAULT_USER_AVATAR; };
        avatarEl.src = adminResolveUserAvatar(user.profile_image);
    }

    if (user.role !== "super_admin") {
        let excl = ["#menu-roles", "#menu-logs", "#menu-settings"];
        excl.forEach(id => {
            let el = document.querySelector(id);
            if (el) el.classList.add("d-none");
        });
    }
};

let verifyServerAdminSession = () => {
    return fetch("app/auth.php?action=current_user", { credentials: "same-origin", cache: "no-store" })
        .then(r => r.json())
        .then(res => {
            if (res && res.status === "success" && isValidAdminAccount(res.user)) {
                localStorage.setItem("admin_user", JSON.stringify(res.user));
                localStorage.setItem("user", JSON.stringify(res.user));
                return { ok: true, user: res.user };
            }
            return { ok: false };
        });
};

let adminView = (url, initFunc, params) => {
    // Check administrative authorization
    let adminUser = parseStoredAdminUser();
    if (!adminUser) {
        localStorage.removeItem("admin_user");
        window.location.href = "admin-login.html";
        return;
    }

    // Update active state in sidebar
    updateAdminSidebarActive(url);

    // Fetch view template
    const xhr = new XMLHttpRequest();
    xhr.open("GET", url);
    xhr.send();
    xhr.addEventListener("readystatechange", () => {
        if (xhr.readyState == 4) {
            if (xhr.status == 200) {
                document.querySelector("#admin-viewport").innerHTML = xhr.responseText;
                if (initFunc) initFunc(params);
            } else {
                document.querySelector("#admin-viewport").innerHTML = `
                    <div class="alert alert-danger m-4">
                        <h4><i class="fas fa-exclamation-circle"></i> View Load Error</h4>
                        <p class="mb-0">Failed to load administrative module template: ${url}</p>
                    </div>`;
            }
        }
    });
};

let updateAdminSidebarActive = (url) => {
    document.querySelectorAll(".admin-menu-item").forEach(item => item.classList.remove("active"));
    
    let map = {
        "admin_dashboard.html": "#menu-dashboard",
        "admin_users.html": "#menu-users",
        "admin_teams.html": "#menu-teams",
        "admin_matches.html": "#menu-matches",
        "admin_tournaments.html": "#menu-tournaments",
        "admin_series.html": "#menu-series",
        "admin_venues.html": "#menu-venues",
        "admin_officials.html": "#menu-officials",
        "admin_community.html": "#menu-community",
        "admin_announcements.html": "#menu-announcements",
        "admin_banners.html": "#menu-banners",
        "admin_posters.html": "#menu-posters",
        "admin_reports.html": "#menu-reports",
        "admin_roles.html": "#menu-roles",
        "admin_settings.html": "#menu-settings",
        "admin_broadcast.html": "#menu-broadcast",
        "admin_logs.html": "#menu-logs",
        "admin_approvals.html": "#menu-approvals",
        "admin_errors.html": "#menu-errors"
    };

    let selector = map[url];
    if (selector) {
        let el = document.querySelector(selector);
        if (el) el.classList.add("active");
    }
};

let _adminSessionValidated = false;

let checkAdminSession = () => {
    let user = parseStoredAdminUser();
    if (!user) {
        localStorage.removeItem("admin_user");
        verifyServerAdminSession()
            .then(result => {
                if (result.ok) {
                    applyAdminHeaderUI(result.user);
                    initAdminNotifications();
                    loadAdminDashboard();
                } else {
                    window.location.href = "admin-login.html";
                }
            })
            .catch(() => {
                window.location.href = "admin-login.html";
            });
        return false;
    }

    applyAdminHeaderUI(user);
    initAdminNotifications();

    if (!_adminSessionValidated) {
        _adminSessionValidated = true;
        verifyServerAdminSession()
            .then(result => {
                if (result.ok) {
                    applyAdminHeaderUI(result.user);
                } else {
                    localStorage.removeItem("admin_user");
                    window.location.href = "admin-login.html";
                }
            })
            .catch(() => {});
    }
    return true;
};

let _adminNotifTimer = null;
let _adminNotifBound = false;

function initAdminNotifications() {
    refreshAdminNotifications();
    if (!_adminNotifTimer) {
        _adminNotifTimer = setInterval(refreshAdminNotifications, 25000);
    }
    if (!_adminNotifBound) {
        _adminNotifBound = true;
        document.addEventListener("click", (ev) => {
            const dd = document.getElementById("admin-notif-dropdown");
            const btn = document.getElementById("admin-notif-btn");
            if (dd && !dd.classList.contains("d-none") && !dd.contains(ev.target) && (!btn || !btn.contains(ev.target))) {
                dd.classList.add("d-none");
            }
        });
    }
}

const ADMIN_NOTIF_CATEGORIES = [
    { key: 'all', label: 'All Alerts' },
    { key: 'players', label: 'Players' },
    { key: 'teams', label: 'Teams' },
    { key: 'tournaments', label: 'Tournaments' },
    { key: 'matches', label: 'Matches & Series' },
    { key: 'venues_officials', label: 'Grounds & Officials' },
    { key: 'community', label: 'Community' },
    { key: 'system', label: 'System & Errors' }
];

const ADMIN_NOTIF_META = {
    player_added:         { icon: 'fa-user-plus',             bg: '#EFF6FF', fg: '#2563EB', tag: 'Player Added' },
    player_joined_team:   { icon: 'fa-user-check',            bg: '#EEF2FF', fg: '#4F46E5', tag: 'Squad Join' },
    team_created:         { icon: 'fa-users-rectangle',       bg: '#ECFDF5', fg: '#059669', tag: 'New Team' },
    tournament_added:     { icon: 'fa-trophy',                bg: '#FEF3C7', fg: '#D97706', tag: 'Tournament' },
    tournament_team:      { icon: 'fa-shield-halved',         bg: '#FFFBEB', fg: '#B45309', tag: 'Tourn Entry' },
    match_created:        { icon: 'fa-baseball-bat-ball',     bg: '#FEE2E2', fg: '#DC2626', tag: 'New Match' },
    match_completed:      { icon: 'fa-flag-checkered',        bg: '#DCFCE7', fg: '#15803D', tag: 'Match Result' },
    match_deleted:        { icon: 'fa-rotate-left',           bg: '#FEF2F2', fg: '#B91C1C', tag: 'Match Deleted' },
    series_created:       { icon: 'fa-layer-group',           bg: '#CCFBF1', fg: '#0F766E', tag: 'Series' },
    ground_added:         { icon: 'fa-map-location-dot',      bg: '#DCFCE7', fg: '#16A34A', tag: 'Ground' },
    ground_booking:       { icon: 'fa-calendar-check',        bg: '#E0F2FE', fg: '#0284C7', tag: 'Booking' },
    ground_review:        { icon: 'fa-star',                  bg: '#FEF9C3', fg: '#CA8A04', tag: 'Ground Review' },
    official_role:        { icon: 'fa-user-tie',              bg: '#F3E8FF', fg: '#7C3AED', tag: 'Official' },
    official_opportunity: { icon: 'fa-briefcase',             bg: '#E0E7FF', fg: '#4338CA', tag: 'Official Gig' },
    official_review:      { icon: 'fa-star-half-stroke',      bg: '#FDF4FF', fg: '#A21CAF', tag: 'Official Review' },
    community_post:       { icon: 'fa-comments',              bg: '#FCE7F3', fg: '#DB2777', tag: 'Community' },
    opponent_challenge:   { icon: 'fa-handshake',             bg: '#FFEDD5', fg: '#EA580C', tag: 'Challenge' },
    client_error:         { icon: 'fa-bug',                   bg: '#FEE2E2', fg: '#DC2626', tag: 'App Error' },
    system_error:         { icon: 'fa-triangle-exclamation',  bg: '#FEF2F2', fg: '#991B1B', tag: 'System Error' },
    entity_deleted:       { icon: 'fa-trash-arrow-up',        bg: '#F1F5F9', fg: '#475569', tag: 'Recovery' },
    report_filed:         { icon: 'fa-circle-exclamation',    bg: '#FEF2F2', fg: '#E11D48', tag: 'Report' }
};

let dashboardNotifCategory = 'all';
let dashboardNotifUnreadOnly = false;

function getAdminNotifMeta(kind) {
    return ADMIN_NOTIF_META[kind] || { icon: 'fa-bell', bg: '#F1F5F9', fg: '#334155', tag: kind || 'Alert' };
}

function updateAdminBellBadgeCount(unread) {
    const num = Number(unread || 0);
    const label = num > 99 ? '99+' : String(num);
    ['admin-notif-badge', 'dash-notif-unread-badge'].forEach(id => {
        const el = document.getElementById(id);
        if (!el) return;
        el.textContent = label;
        el.classList.toggle('d-none', num < 1);
    });
}

function refreshAdminNotifications() {
    const listEl = document.getElementById("admin-notif-list");
    fetch("app/admin-api.php?action=list_admin_notifications&limit=25&_t=" + Date.now(), { cache: "no-store" })
        .then(r => r.json())
        .then(res => {
            if (!res || res.status !== "success") return;
            updateAdminBellBadgeCount(res.unread);
            if (listEl) {
                const items = Array.isArray(res.data) ? res.data : [];
                if (!items.length) {
                    listEl.innerHTML = '<div style="padding:20px 14px;text-align:center;color:#64748B;font-size:12.5px;">No notifications yet.</div>';
                } else {
                    listEl.innerHTML = items.map(n => {
                        const isUnread = !Number(n.is_read);
                        const meta = getAdminNotifMeta(n.kind);
                        const bg = isUnread ? '#F0FDF4' : '#FFFFFF';
                        const dt = String(n.created_at || '').slice(0, 16).replace('T', ' ');
                        return `<div onclick="openAdminNotification(${Number(n.id)}, '${adminEsc(n.kind)}', ${Number(n.ref_id || 0)})" style="padding:10px 14px;border-bottom:1px solid #F1F5F9;background:${bg};cursor:pointer;display:flex;gap:10px;align-items:flex-start;">
                            <span style="width:28px;height:28px;border-radius:8px;background:${meta.bg};color:${meta.fg};display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;font-size:12px;margin-top:2px;"><i class="fas ${meta.icon}"></i></span>
                            <div style="flex:1;min-width:0;">
                                <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:2px;">
                                    <strong style="font-size:12.5px;color:#0F172A;">${isUnread ? '<span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#006837;margin-right:5px;"></span>' : ''}${adminEsc(n.title)}</strong>
                                    <span style="font-size:10.5px;color:#64748B;flex-shrink:0;">${adminEsc(dt)}</span>
                                </div>
                                <div style="font-size:12px;color:#334155;line-height:1.35;">${adminEsc(n.message)}</div>
                            </div>
                        </div>`;
                    }).join("");
                }
            }
            if (document.getElementById("admin-dashboard-notif-list")) {
                loadDashboardNotifications();
            }
        })
        .catch(() => {});
}

function setDashboardNotifCategory(cat) {
    dashboardNotifCategory = cat || 'all';
    loadDashboardNotifications();
}

function toggleDashboardNotifUnread() {
    dashboardNotifUnreadOnly = !dashboardNotifUnreadOnly;
    const btn = document.getElementById('dash-notif-unread-btn');
    if (btn) btn.classList.toggle('btn-admin-action-primary', dashboardNotifUnreadOnly);
    loadDashboardNotifications();
}

function loadDashboardNotifications() {
    const listEl = document.getElementById('admin-dashboard-notif-list');
    if (!listEl) return;
    const q = (document.getElementById('dash-notif-search')?.value || '').trim();
    const qs = new URLSearchParams({
        action: 'list_admin_notifications',
        limit: '60',
        category: dashboardNotifCategory,
        unread_only: dashboardNotifUnreadOnly ? '1' : '0',
        q,
        _t: String(Date.now())
    });
    fetch('app/admin-api.php?' + qs.toString(), { cache: 'no-store' })
        .then(r => r.json())
        .then(res => {
            if (!res || res.status !== 'success') return;
            updateAdminBellBadgeCount(res.unread);
            const counts = res.counts || {};
            const catsHost = document.getElementById('dash-notif-cats');
            if (catsHost) {
                catsHost.innerHTML = ADMIN_NOTIF_CATEGORIES.map(c => {
                    const active = dashboardNotifCategory === c.key;
                    const cUnread = c.key === 'all' ? Number(counts.unread || res.unread || 0) : Number(counts[c.key] || 0);
                    const badge = cUnread > 0
                        ? `<span class="badge ms-1 ${active ? 'bg-white text-dark' : 'bg-danger'}">${cUnread}</span>`
                        : '';
                    return `<button type="button" onclick="setDashboardNotifCategory('${c.key}')" class="${active ? 'btn-admin-action-primary' : 'btn-admin-action'} btn-sm px-2 py-1" style="font-size:12px;">${adminEsc(c.label)}${badge}</button>`;
                }).join('');
            }
            const items = Array.isArray(res.data) ? res.data : [];
            if (!items.length) {
                listEl.innerHTML = '<div class="text-center text-muted py-4 small">No matching notifications in this category yet.</div>';
                return;
            }
            listEl.innerHTML = items.map(n => {
                const isUnread = !Number(n.is_read);
                const meta = getAdminNotifMeta(n.kind);
                const dt = String(n.created_at || '').slice(0, 16).replace('T', ' ');
                const rowBg = isUnread ? '#F0FDF4' : '#FFFFFF';
                const unreadDot = isUnread ? '<span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#16A34A;margin-right:6px;"></span>' : '';
                return `<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:11px 12px;border-bottom:1px solid #F1F5F9;background:${rowBg};border-radius:10px;margin-bottom:4px;">
                    <div onclick="openAdminNotification(${Number(n.id)}, '${adminEsc(n.kind)}', ${Number(n.ref_id || 0)})" style="display:flex;align-items:flex-start;gap:10px;flex:1;min-width:0;cursor:pointer;">
                        <span style="width:34px;height:34px;border-radius:10px;background:${meta.bg};color:${meta.fg};display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;font-size:13px;"><i class="fas ${meta.icon}"></i></span>
                        <div style="min-width:0;flex:1;">
                            <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                                <strong style="font-size:13px;color:#0F172A;">${unreadDot}${adminEsc(n.title)}</strong>
                                <span class="badge" style="background:${meta.bg};color:${meta.fg};font-size:10.5px;font-weight:700;">${adminEsc(meta.tag)}</span>
                                <span class="small text-muted" style="font-size:11px;">${adminEsc(dt)}</span>
                            </div>
                            <div class="small text-secondary" style="font-size:12.5px;line-height:1.4;">${adminEsc(n.message)}</div>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-1 flex-shrink-0">
                        <button type="button" class="btn-admin-action btn-sm px-2 py-1" onclick="openAdminNotification(${Number(n.id)}, '${adminEsc(n.kind)}', ${Number(n.ref_id || 0)})" title="Inspect details">Open</button>
                        ${isUnread ? `<button type="button" class="btn-admin-action btn-sm px-2 py-1" onclick="markSingleAdminNotifRead(${Number(n.id)}, event)" title="Mark read"><i class="fas fa-check"></i></button>` : ''}
                        <button type="button" class="btn-admin-action ban btn-sm px-2 py-1" onclick="deleteSingleAdminNotif(${Number(n.id)}, event)" title="Remove notification"><i class="fas fa-times"></i></button>
                    </div>
                </div>`;
            }).join('');
        })
        .catch(() => {});
}

function toggleAdminNotifications(ev) {
    if (ev) ev.stopPropagation();
    const dd = document.getElementById("admin-notif-dropdown");
    if (!dd) return;
    dd.classList.toggle("d-none");
    if (!dd.classList.contains("d-none")) refreshAdminNotifications();
}

function markSingleAdminNotifRead(notifId, ev) {
    if (ev) ev.stopPropagation();
    fetch("app/admin-api.php?action=mark_admin_notifications_read", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ id: Number(notifId) })
    }).then(() => refreshAdminNotifications()).catch(() => {});
}

function markAllAdminNotificationsRead(category = 'all') {
    fetch("app/admin-api.php?action=mark_admin_notifications_read", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ category: category || 'all' })
    }).then(() => refreshAdminNotifications()).catch(() => {});
}

function clearReadAdminNotifications() {
    fetch("app/admin-api.php?action=clear_admin_notifications", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ mode: 'read' })
    }).then(() => refreshAdminNotifications()).catch(() => {});
}

function deleteSingleAdminNotif(notifId, ev) {
    if (ev) ev.stopPropagation();
    fetch("app/admin-api.php?action=clear_admin_notifications", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ id: Number(notifId) })
    }).then(() => refreshAdminNotifications()).catch(() => {});
}

function openAdminNotification(notifId, kind, refId) {
    document.getElementById("admin-notif-dropdown")?.classList.add("d-none");
    markSingleAdminNotifRead(notifId);
    const id = Number(refId || 0);
    const routes = {
        player_added:         () => adminView("admin_users.html", () => { initAdminUsers(); if (id > 0) openUser360Modal(id); }),
        player_joined_team:   () => adminView("admin_teams.html", () => { initAdminTeams(); if (id > 0) openTeam360Modal(id); }),
        team_created:         () => adminView("admin_teams.html", () => { initAdminTeams(); if (id > 0) openTeam360Modal(id); }),
        tournament_added:     () => adminView("admin_tournaments.html", () => { initAdminTournaments(); if (id > 0) openTournament360Modal(id); }),
        tournament_team:      () => adminView("admin_tournaments.html", () => { initAdminTournaments(); if (id > 0) openTournament360Modal(id); }),
        match_created:        () => adminView("admin_matches.html", () => { initAdminMatches(); if (id > 0) openMatch360Modal(id); }),
        match_completed:      () => adminView("admin_matches.html", () => { initAdminMatches(); if (id > 0) openMatch360Modal(id); }),
        match_deleted:        () => openRecoveryVaultQuick('match'),
        entity_deleted:       () => openRecoveryVaultQuick('all'),
        series_created:       () => adminView("admin_series.html", () => { initAdminSeries(); if (id > 0) openSeries360Modal(id); }),
        ground_added:         () => adminView("admin_venues.html", () => { initAdminVenues(); if (id > 0) openGround360Modal(id); }),
        ground_review:        () => adminView("admin_venues.html", () => { initAdminVenues(); if (id > 0) openGround360Modal(id); }),
        ground_booking:       () => adminView("admin_venues.html", () => { initAdminVenues(); setTimeout(() => { document.querySelector('[data-bs-target="#venues-bookings-pane"]')?.click(); }, 100); }),
        official_opportunity: () => adminView("admin_officials.html", initAdminOfficials),
        official_role:        () => adminView("admin_officials.html", initAdminOfficials),
        official_review:      () => adminView("admin_officials.html", initAdminOfficials),
        community_post:       () => adminView("admin_community.html", initAdminCommunity),
        opponent_challenge:   () => adminView("admin_community.html", initAdminCommunity),
        client_error:         () => adminView("admin_errors.html", initAdminErrors),
        system_error:         () => adminView("admin_errors.html", initAdminErrors),
        report_filed:         () => adminView("admin_reports.html", initAdminReports)
    };
    const handler = routes[kind];
    if (handler) handler();
}

// Initial View Loaders

let loadAdminDashboard = () => {
    adminView("admin_dashboard.html", initAdminDashboard);
};

let loadAdminUsers = () => {
    adminView("admin_users.html", initAdminUsers);
};

let loadAdminTeams = () => {
    adminView("admin_teams.html", initAdminTeams);
};

let loadAdminMatches = () => {
    adminView("admin_matches.html", initAdminMatches);
};

let loadAdminTournaments = () => {
    adminView("admin_tournaments.html", initAdminTournaments);
};

let loadAdminSeries = () => {
    adminView("admin_series.html", initAdminSeries);
};

let loadAdminVenues = () => {
    adminView("admin_venues.html", initAdminVenues);
};

let loadAdminOfficials = () => {
    adminView("admin_officials.html", initAdminOfficials);
};

let loadAdminCommunity = () => {
    adminView("admin_community.html", initAdminCommunity);
};

let loadAdminAnnouncements = () => {
    adminView("admin_announcements.html", initAdminAnnouncements);
};

let loadAdminBanners = () => {
    adminView("admin_banners.html", initAdminBanners);
};

let loadAdminModule = (moduleKey) => {
    const key = String(moduleKey || '').toLowerCase().trim();
    const map = {
        banners: loadAdminBanners,
        announcements: loadAdminAnnouncements,
        posters: loadAdminPosters,
        settings: loadAdminSettings,
        broadcast: loadAdminBroadcast,
        series: loadAdminSeries,
        venues: loadAdminVenues,
        officials: loadAdminOfficials,
        community: loadAdminCommunity,
        reports: loadAdminReports,
        roles: loadAdminRoles
    };
    if (typeof map[key] === 'function') map[key]();
};
window.loadAdminModule = loadAdminModule;

let loadAdminPosters = () => {
    adminView("admin_posters.html", initAdminPosters);
};

let loadAdminReports = () => {
    adminView("admin_reports.html", initAdminReports);
};

let loadAdminRoles = () => {
    adminView("admin_roles.html", initAdminRoles);
};

let loadAdminSettings = () => {
    adminView("admin_settings.html", initAdminSettings);
};

let loadAdminBroadcast = () => {
    adminView("admin_broadcast.html", initAdminBroadcast);
};

let loadAdminLogs = () => {
    adminView("admin_logs.html", initAdminLogs);
};

let loadAdminApprovals = () => {
    adminView("admin_approvals.html", initAdminApprovals);
};

let loadAdminErrors = () => {
    adminView("admin_errors.html", initAdminErrors);
};

let logoutAdmin = async () => {
    const button = document.querySelector('.btn-admin-logout');
    const status = document.getElementById('admin-logout-status');
    button.disabled = true;
    status.textContent = '';
    try {
        const response = await fetch('app/api.php?action=logout', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}'
        });
        if (!response.ok) throw new Error('Logout failed');
        localStorage.removeItem('admin_user');
        localStorage.removeItem('user');
        try { sessionStorage.setItem('cric_admin_logged_out', '1'); } catch (_) {}
        window.location.href = 'admin-login.html';
    } catch {
        status.textContent = 'Could not sign out. Try again.';
        button.disabled = false;
    }
};

// Module Visual Initialization Logic

function initAdminDashboard() {
    loadDashboardNotifications();
    let xhr = new XMLHttpRequest();
    xhr.open("GET", "app/admin-api.php?action=dashboard_stats", true);
    xhr.send();
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                // Populate TOP CARDS
                document.querySelector("#val-total-users").innerText = res.stats.total_users;
                document.querySelector("#val-total-teams").innerText = res.stats.total_teams;
                document.querySelector("#val-live-matches").innerText = res.stats.live_matches;
                document.querySelector("#val-tournaments").innerText = res.stats.tournaments;
                document.querySelector("#val-total-matches").innerText = res.stats.total_matches;
                document.querySelector("#val-reports").innerText = res.stats.reports;

                // Live Ecosystem Moderation Cards & User Health
                const eco = res.ecosystem || {};
                const ecoGrid = document.querySelector("#admin-ecosystem-grid");
                if (ecoGrid) {
                    const ecoCards = [
                        { label: 'Community Posts', count: eco.community_posts ?? 0, icon: 'fa-comments', color: '#E53935', fn: 'loadAdminCommunity()' },
                        { label: 'Highlight Comments', count: eco.highlight_comments ?? 0, icon: 'fa-film', color: '#7C3AED', fn: 'loadAdminCommunity()' },
                        { label: 'Opponent Challenges', count: eco.opponent_challenges ?? 0, icon: 'fa-handshake', color: '#EA580C', fn: 'loadAdminCommunity()' },
                        { label: 'Direct Messages', count: eco.community_messages ?? 0, icon: 'fa-paper-plane', color: '#2563EB', fn: 'loadAdminCommunity()' },
                        { label: 'Series Hub', count: eco.series_count ?? 0, icon: 'fa-layer-group', color: '#0D9488', fn: 'loadAdminSeries()' },
                        { label: 'Grounds', count: eco.grounds_count ?? 0, icon: 'fa-map-location-dot', color: '#16A34A', fn: 'loadAdminVenues()' },
                        { label: 'Ground Bookings', count: eco.ground_bookings ?? 0, icon: 'fa-calendar-check', color: '#2563EB', fn: 'loadAdminVenues()' },
                        { label: 'Ground Reviews', count: eco.ground_reviews ?? 0, icon: 'fa-star', color: '#D97706', fn: 'loadAdminVenues()' },
                        { label: 'Cricket Officials', count: eco.official_profiles ?? 0, icon: 'fa-user-tie', color: '#4F46E5', fn: 'loadAdminOfficials()' },
                        { label: 'Official Gigs', count: eco.official_gigs ?? 0, icon: 'fa-briefcase', color: '#0284C7', fn: 'loadAdminOfficials()' },
                        { label: 'Official Reviews', count: eco.official_reviews ?? 0, icon: 'fa-star-half-stroke', color: '#B45309', fn: 'loadAdminOfficials()' },
                        { label: 'Pending Approvals', count: eco.pending_approvals ?? 0, icon: 'fa-square-check', color: '#DC2626', fn: 'loadAdminApprovals()' }
                    ];
                    ecoGrid.innerHTML = ecoCards.map(c => `
                        <div class="col-6 col-md-4">
                            <button type="button" onclick="${c.fn}" class="w-100 text-start border rounded-3 p-2 bg-light-subtle" style="background:#F9FAFB;cursor:pointer;">
                                <div class="d-flex align-items-center justify-content-between mb-1">
                                    <i class="fas ${c.icon}" style="color:${c.color};font-size:13px;"></i>
                                    <strong style="font-size:16px;color:#0F172A;">${Number(c.count)}</strong>
                                </div>
                                <div class="small fw-semibold text-secondary text-truncate" style="font-size:11.5px;">${c.label}</div>
                            </button>
                        </div>
                    `).join('');
                }
                const setTxt = (sel, val) => { const el = document.querySelector(sel); if (el) el.textContent = String(val); };
                setTxt('#dash-donut-total-users', res.stats.total_users ?? 0);
                setTxt('#dash-users-active-count', eco.active_users ?? 0);
                setTxt('#dash-users-inactive-count', eco.inactive_users ?? 0);
                setTxt('#dash-users-banned-count', eco.banned_users ?? 0);
                setTxt('#dash-pending-approvals-count', eco.pending_approvals ?? 0);
                setTxt('#dash-grounds-count', eco.grounds_count ?? 0);
                setTxt('#dash-community-posts-count', eco.community_posts ?? 0);

                // Render Live Matches
                let liveList = document.querySelector("#live-matches-ticker");
                if (liveList) {
                    liveList.innerHTML = "";
                    if (res.live_matches.length === 0) {
                        liveList.innerHTML = `<p class="text-muted small text-center p-3">No active live matches</p>`;
                    } else {
                        res.live_matches.forEach(m => {
                            let matchData = JSON.parse(m.match_data);
                            let score1 = matchData.teamScoreboard ? matchData.teamScoreboard[0].totalRunScored + '/' + matchData.teamScoreboard[0].wicketFall : '0/0';
                            let score2 = matchData.teamScoreboard ? matchData.teamScoreboard[1].totalRunScored + '/' + matchData.teamScoreboard[1].wicketFall : '0/0';
                            let currentOvers = matchData.teamScoreboard ? (matchData.teamScoreboard[matchData.runningInnings].ballsPlayed / 6).toFixed(1) : '0.0';
                            
                            let card = `
                                <div class="live-match-ticker-card">
                                    <div class="live-ticker-teams">
                                        <div class="live-ticker-team-row">
                                            <span class="live-ticker-team-name">
                                                <img src="https://images.unsplash.com/photo-1540747737956-37872404f802?auto=format&fit=crop&w=30&h=30&q=80" alt="team">
                                                ${m.team1}
                                            </span>
                                            <span class="live-ticker-score">${score1}</span>
                                        </div>
                                        <div class="live-ticker-team-row">
                                            <span class="live-ticker-team-name">
                                                <img src="https://images.unsplash.com/photo-1508098682722-e99c43a406b2?auto=format&fit=crop&w=30&h=30&q=80" alt="team">
                                                ${m.team2}
                                            </span>
                                            <span class="live-ticker-score">${score2}</span>
                                        </div>
                                    </div>
                                    <div class="live-ticker-info">
                                        <span class="live-ticker-type">Overs: ${currentOvers}</span>
                                        <span class="badge-live-pulse">LIVE</span>
                                    </div>
                                </div>`;
                            liveList.innerHTML += card;
                        });
                    }
                }

                // Render Recent Activities
                let activityList = document.querySelector("#recent-activity-list");
                if (activityList) {
                    activityList.innerHTML = "";
                    res.activities.forEach(act => {
                        let bulletClass = "register";
                        let bulletIcon = "fa-user-plus";
                        if (act.action.includes("team")) { bulletClass = "team"; bulletIcon = "fa-users"; }
                        else if (act.action.includes("match")) { bulletClass = "match"; bulletIcon = "fa-baseball-bat-ball"; }
                        else if (act.action.includes("tournament")) { bulletClass = "tournament"; bulletIcon = "fa-trophy"; }
                        else if (act.action.includes("Settings") || act.action.includes("permissions")) { bulletClass = "report"; bulletIcon = "fa-shield-halved"; }

                        let item = `
                            <div class="activity-feed-item">
                                <div class="activity-icon-bullet ${bulletClass}">
                                    <i class="fas ${bulletIcon}"></i>
                                </div>
                                <div class="activity-feed-details">
                                    <p class="activity-feed-text">${act.action}</p>
                                    <p class="activity-feed-time">${act.created_at}</p>
                                </div>
                            </div>`;
                        activityList.innerHTML += item;
                    });
                }

                // Render Top Tournaments
                let tournamentList = document.querySelector("#tournaments-table-tbody");
                if (tournamentList) {
                    tournamentList.innerHTML = "";
                    res.tournaments_list.forEach((t, index) => {
                        let tCode = t.tournament_code || (t.id ? adminFormatCode('CD-T', t.id, 4) : `#${index + 1}`);
                        let row = `
                            <tr>
                                <td>${adminCopyIdPill(tCode)}</td>
                                <td class="fw-bold">${adminEsc(t.name)}</td>
                                <td>${t.teams_count}</td>
                                <td>${t.matches_count}</td>
                                <td><span class="admin-badge ${t.status}">${t.status}</span></td>
                            </tr>`;
                        tournamentList.innerHTML += row;
                    });
                }

                // Render Top Teams
                let teamsList = document.querySelector("#teams-table-tbody");
                if (teamsList) {
                    teamsList.innerHTML = "";
                    res.teams_list.forEach((team, index) => {
                        let tmCode = team.team_code || (team.id ? adminFormatCode('CD-TM', team.id, 4) : `#${index + 1}`);
                        let row = `
                            <tr>
                                <td>${adminCopyIdPill(tmCode)}</td>
                                <td class="fw-bold">${adminEsc(team.name)}</td>
                                <td>${team.matches_played}</td>
                                <td>${team.win_percentage}%</td>
                            </tr>`;
                        teamsList.innerHTML += row;
                    });
                }
            }
        }
    };
}

function adminEsc(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function adminFormatCode(prefix, id, pad = 4) {
    const n = parseInt(id || 0, 10);
    return n > 0 ? `${prefix}${String(n).padStart(pad, '0')}` : '—';
}

function adminCopyIdPill(code, extraStyle = '') {
    if (!code || code === '—') return '<span class="text-muted small">—</span>';
    const safe = adminEsc(code);
    return `<button type="button" onclick="event.stopPropagation();navigator.clipboard?.writeText('${safe}').then(()=>{const s=this.querySelector('span');const o=s.textContent;s.textContent='Copied!';setTimeout(()=>s.textContent=o,900);}).catch(()=>{})" title="Copy Unique ID ${safe}" style="display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;background:#F1F5F9;border:1px solid #CBD5E1;color:#0F172A;font-size:11px;font-weight:800;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;cursor:pointer;white-space:nowrap;${extraStyle}"><span>${safe}</span><i class="far fa-copy" style="font-size:10px;opacity:.65;"></i></button>`;
}

window._adminUsersCache = [];
window._adminTeamsCache = [];
window._adminMatchesCache = [];
window._adminTournsCache = [];
window._adminVenuesCache = [];
window._adminPendingFilter = null;

function initAdminUsers() {
    let xhr = new XMLHttpRequest();
    xhr.open("GET", `app/admin-api.php?action=list_users&_t=${Date.now()}`, true);
    xhr.send();
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                window._adminUsersCache = res.data || [];
                const inp = document.getElementById("users-search-input");
                if (inp && window._adminPendingFilter) {
                    inp.value = window._adminPendingFilter;
                    window._adminPendingFilter = null;
                }
                filterAdminUsers(inp ? inp.value : '');
            }
        }
    };
}

function filterAdminUsers(rawQ = '') {
    const tbody = document.querySelector("#users-table-tbody");
    if (!tbody) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const list = (window._adminUsersCache || []).filter(u => {
        if (!q) return true;
        const cid = (u.cricket_id || adminFormatCode('CD-P', u.id, 4)).toLowerCase();
        const offCodes = (u.official_ids || []).map(o => String(o.code || '').toLowerCase()).join(' ');
        return cid.includes(q) || String(u.id) === q || offCodes.includes(q)
            || String(u.name || '').toLowerCase().includes(q)
            || String(u.mobile || '').toLowerCase().includes(q)
            || String(u.email || '').toLowerCase().includes(q)
            || String(u.city || '').toLowerCase().includes(q)
            || String(u.cricket_role || '').toLowerCase().includes(q)
            || String(u.role || '').toLowerCase().includes(q);
    });
    tbody.innerHTML = "";
    if (!list.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No matching users found.</td></tr>';
        return;
    }
    list.forEach(user => {
        if (!window._adminUsersMap) window._adminUsersMap = {};
        window._adminUsersMap[user.id] = user;
        let avatar = adminResolveUserAvatar(user.profile_image);
        let cid = user.cricket_id || adminFormatCode('CD-P', user.id, 4);
        let offHtml = (user.official_ids || []).map(o => {
            const clr = o.status === 'approved' ? 'background:#ECFDF5;border-color:#A7F3D0;color:#047857;' : 'background:#FEF3C7;border-color:#FDE68A;color:#92400E;';
            return adminCopyIdPill(o.code, clr + 'font-size:10px;padding:1px 6px;margin-left:4px;');
        }).join('');
        let subMeta = [user.cricket_role, user.city].filter(Boolean).join(' · ');
        let activityLine = [
            `Teams: <b>${Number(user.owned_teams_count || 0)}</b>`,
            `Matches: <b>${Number(user.matches_count || 0)}</b>`,
            `Tourns: <b>${Number(user.tournaments_count || 0)}</b>`,
            `Series: <b>${Number(user.series_count || 0)}</b>`,
            `Grounds: <b>${Number(user.grounds_count || 0)}</b>`,
            `Posts: <b>${Number(user.posts_count || 0)}</b>`
        ].join(' · ');
        let row = `
            <tr>
                <td>
                    <div class="admin-table-avatar-info">
                        <img src="${adminEsc(avatar)}" alt="user" onerror="this.onerror=null;this.src='${ADMIN_DEFAULT_USER_AVATAR}';">
                        <div>
                            <div class="fw-bold"><a href="javascript:void(0)" class="text-dark text-decoration-none" onclick="openUser360Modal(${Number(user.id)})">${adminEsc(user.name)}</a></div>
                            ${subMeta ? `<div class="small text-muted">${adminEsc(subMeta)}</div>` : ''}
                            <div class="mt-1 d-flex flex-wrap align-items-center">${adminCopyIdPill(cid)}${offHtml}</div>
                        </div>
                    </div>
                </td>
                <td><div>${adminEsc(user.mobile)}</div>${user.email ? `<div class="small text-muted">${adminEsc(user.email)}</div>` : ''}</td>
                <td>
                    <span class="admin-badge ${user.role === 'super_admin'?'banned':(user.role==='admin'?'upcoming':'active')} me-1" style="font-weight:700;">${adminEsc(user.role)}</span>
                    <span class="admin-badge ${user.status === 'banned' ? 'banned' : 'active'}">${adminEsc(user.status)}</span>
                </td>
                <td class="small text-muted" style="max-width:240px;white-space:normal;line-height:1.45;">${activityLine}</td>
                <td>
                    <button class="btn-admin-action verify me-1" onclick="openUser360Modal(${Number(user.id)})">View All</button>
                    <button class="btn-admin-action me-1" onclick="editUserModalOpen(${user.id}, '${String(user.name || '').replace(/'/g, "\\'")}', '${String(user.mobile || '').replace(/'/g, "\\'")}', '${user.email ? String(user.email).replace(/'/g, "\\'") : ''}', '${user.role}', '${user.status}')">Edit</button>
                    <button class="btn-admin-action ban" onclick="deleteUser(${user.id})" ${user.role === 'super_admin' ? 'disabled' : ''}>Delete</button>
                </td>
            </tr>`;
        tbody.innerHTML += row;
    });
}

function changeUserRole(userId, role) {
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=update_user", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: userId, role: role }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            initAdminUsers();
        }
    };
}

function toggleUserBan(userId, currentStatus) {
    let newStatus = currentStatus === 'banned' ? 'active' : 'banned';
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=update_user", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: userId, status: newStatus }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            initAdminUsers();
        }
    };
}

function initAdminTeams() {
    let xhr = new XMLHttpRequest();
    xhr.open("GET", `app/admin-api.php?action=list_teams&_t=${Date.now()}`, true);
    xhr.send();
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                window._adminTeamsCache = res.data || [];
                const inp = document.getElementById("teams-search-input");
                if (inp && window._adminPendingFilter) {
                    inp.value = window._adminPendingFilter;
                    window._adminPendingFilter = null;
                }
                filterAdminTeams(inp ? inp.value : '');
            }
        }
    };
}

function filterAdminTeams(rawQ = '') {
    let tbody = document.querySelector("#teams-table-tbody");
    if (!tbody) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const list = (window._adminTeamsCache || []).filter(t => {
        if (!q) return true;
        const tmCode = (t.team_code || adminFormatCode('CD-TM', t.id, 4)).toLowerCase();
        const ownCode = String(t.owner_code || '').toLowerCase();
        return tmCode.includes(q) || ownCode.includes(q) || String(t.id) === q
            || String(t.name || '').toLowerCase().includes(q)
            || String(t.captain || '').toLowerCase().includes(q)
            || String(t.city || '').toLowerCase().includes(q)
            || String(t.owner_name || '').toLowerCase().includes(q);
    });
    tbody.innerHTML = "";
    if (!list.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No matching teams found.</td></tr>';
        return;
    }
    list.forEach(team => {
        if (!window._adminTeamsMap) window._adminTeamsMap = {};
        window._adminTeamsMap[team.id] = team;
        let logo = adminResolveEntityLogo(team.logo);
        let verifiedBadge = team.is_verified == 1 ? '<i class="fas fa-circle-check text-primary ms-1"></i>' : '';
        let verifyBtnText = team.is_verified == 1 ? 'Unverify' : 'Verify';
        let tmCode = team.team_code || adminFormatCode('CD-TM', team.id, 4);
        let ownerSub = team.owner_name ? `<span class="text-muted small ms-1">Owner: ${adminEsc(team.owner_name)} (${adminEsc(team.owner_code || '')})</span>` : '';
        let locSub = [team.city, team.home_ground].filter(Boolean).join(' · ');
        let activityLine = `Squad: <b>${Number(team.squad_count || 0)}</b> · Matches: <b>${Number(team.actual_matches_count || 0)}</b> · Tourns: <b>${Number(team.tournaments_count || 0)}</b>`;

        let row = `
            <tr>
                <td>
                    <div class="admin-table-avatar-info">
                        <img src="${adminEsc(logo)}" alt="logo" onerror="this.onerror=null;this.src='assets/images/logo.png';">
                        <div>
                            <div class="fw-bold"><a href="javascript:void(0)" class="text-dark text-decoration-none" onclick="openTeam360Modal(${Number(team.id)})">${adminEsc(team.name)}</a> ${verifiedBadge}</div>
                            <div class="mt-1 d-flex flex-wrap align-items-center">${adminCopyIdPill(tmCode)}${ownerSub}</div>
                        </div>
                    </div>
                </td>
                <td><div>${adminEsc(team.captain || '—')}</div>${locSub ? `<div class="small text-muted">${adminEsc(locSub)}</div>` : ''}</td>
                <td class="small text-muted">${activityLine}</td>
                <td><div class="fw-semibold">${Number(team.matches_played || 0)}P · ${Number(team.wins || 0)}W (${Number(team.win_percentage || 0).toFixed(0)}%)</div><div class="small text-muted">NRR: ${Number(team.nrr || 0).toFixed(2)}</div></td>
                <td>
                    <button class="btn-admin-action verify me-1" onclick="openTeam360Modal(${Number(team.id)})">View All</button>
                    <button class="btn-admin-action verify me-1" onclick="toggleTeamVerify(${team.id}, ${team.is_verified})">${verifyBtnText}</button>
                    <button class="btn-admin-action me-1" onclick="editTeamModalOpen(${team.id}, '${String(team.name || '').replace(/'/g, "\\'")}', '${String(team.captain || '').replace(/'/g, "\\'")}', '${team.logo ? team.logo.replace(/'/g, "\\'") : ''}', ${team.matches_played}, ${team.wins}, ${team.win_percentage})">Edit</button>
                    <button class="btn-admin-action ban" onclick="deleteTeam(${team.id})">Delete</button>
                </td>
            </tr>`;
        tbody.innerHTML += row;
    });
}

function toggleTeamVerify(teamId, currentVal) {
    let newVal = currentVal == 1 ? 0 : 1;
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=update_team", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: teamId, is_verified: newVal }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            initAdminTeams();
        }
    };
}

function deleteTeam(teamId) {
    if (!confirm("Are you sure you want to delete this team?")) return;
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=delete_team", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: teamId }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            initAdminTeams();
        }
    };
}

function initAdminMatches() {
    let xhr = new XMLHttpRequest();
    xhr.open("GET", `app/admin-api.php?action=list_matches&_t=${Date.now()}`, true);
    xhr.send();
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                window._adminMatchesCache = res.data || [];
                const inp = document.getElementById("matches-search-input");
                if (inp && window._adminPendingFilter) {
                    inp.value = window._adminPendingFilter;
                    window._adminPendingFilter = null;
                }
                filterAdminMatches(inp ? inp.value : '');
            }
        }
    };
}

function filterAdminMatches(rawQ) {
    let tbody = document.querySelector("#matches-table-tbody");
    if (!tbody) return;
    const inp = document.getElementById("matches-search-input");
    const q = String((rawQ !== undefined ? rawQ : (inp ? inp.value : '')) || '').trim().toLowerCase();
    const stFilter = (document.getElementById("matches-status-filter")?.value || 'all').toLowerCase();
    const techFilter = (document.getElementById("matches-tech-filter")?.value || 'all').toLowerCase();

    const list = (window._adminMatchesCache || []).filter(m => {
        if (stFilter !== 'all' && String(m.status || '').toLowerCase() !== stFilter) return false;
        if (techFilter === 'locked' && Number(m.is_finalized || 0) !== 1) return false;
        if (techFilter === 'unlocked' && Number(m.is_finalized || 0) === 1) return false;
        if (techFilter === 'glitch' && Number(m.json_valid ?? 1) === 1) return false;
        if (techFilter === 'stream' && !m.stream_url) return false;
        if (!q) return true;

        const mCode = (m.match_code || adminFormatCode('CD-M', m.id, 5)).toLowerCase();
        return [
            mCode, String(m.id), m.match_uuid, m.title, m.team1, m.team2, m.venue, m.ground_city, m.ground_code,
            m.organizer_name, m.organizer_code, m.scorer_name, m.scorer_code, m.umpire_name, m.umpire_code,
            m.tournament_name, m.tournament_code, m.series_name, m.series_code,
            m.ball_type, m.pitch_type, m.toss_summary, m.winner, m.status, m.stage, m.round_name, m.group_name,
            m.inn1_score, m.inn2_score, m.start_time
        ].some(v => String(v || '').toLowerCase().includes(q));
    });
    tbody.innerHTML = "";
    if (!list.length) {
        tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">No matching matches found.</td></tr>';
        return;
    }
    list.forEach(m => {
        if (!window._adminMatchesMap) window._adminMatchesMap = {};
        window._adminMatchesMap[m.id] = m;
        let badgeClass = m.status === 'completed' ? 'active' : (m.status === 'running' ? 'upcoming' : 'banned');
        let mCode = m.match_code || adminFormatCode('CD-M', m.id, 5);
        let orgCode = m.organizer_code || (m.created_by ? adminFormatCode('CD-P', m.created_by, 4) : '');
        let scCode = m.scorer_code || (m.primary_scorer_id ? adminFormatCode('CD-P', m.primary_scorer_id, 4) : orgCode);
        let orgLabel = (m.organizer_name || 'Guest') + (orgCode ? ` <span class="text-muted">(${adminEsc(orgCode)})</span>` : '');
        let scLabel = (m.scorer_name || m.organizer_name || 'Guest') + (scCode ? ` <span class="text-muted">(${adminEsc(scCode)})</span>` : '');
        let umLabel = m.umpire_name ? `<div class="text-muted" style="font-size:11px;">Umpire: ${adminEsc(m.umpire_name)} (${adminEsc(m.umpire_code || '')})</div>` : '';
        let tourSub = m.tournament_name ? `<div class="text-muted" style="font-size:11px;">🏆 ${adminEsc(m.tournament_name)}${m.tournament_code ? ` · ${adminEsc(m.tournament_code)}` : ''}</div>` : '';
        let srSub = m.series_name ? `<div class="text-muted" style="font-size:11px;">📚 ${adminEsc(m.series_name)}</div>` : '';
        let specsLine = [m.no_of_overs ? `${m.no_of_overs} ov` : '', m.ball_type, m.pitch_type, m.stage].filter(Boolean).join(' · ');
        let scoresLine = [m.inn1_score, m.inn2_score].filter(Boolean).join(' | ');
        let streamBadge = m.stream_url ? ` <span class="badge bg-danger-subtle text-danger border border-danger-subtle" style="font-size:10px;">STREAM</span>` : '';
        let lockBadge = Number(m.is_finalized || 0) === 1 ? ` <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size:10px;">LOCKED</span>` : '';
        let glitchBadge = Number(m.json_valid ?? 1) === 0 ? ` <span class="badge bg-danger text-white" style="font-size:10px;">GLITCH</span>` : '';
        let row = `
            <tr>
                <td>${adminCopyIdPill(mCode)}</td>
                <td>
                    <div class="fw-bold"><a href="javascript:void(0)" class="text-dark text-decoration-none" onclick="openMatch360Modal(${Number(m.id)})">${adminEsc(m.title || (m.team1 + ' vs ' + m.team2))}</a>${streamBadge}${lockBadge}${glitchBadge}</div>
                    ${specsLine ? `<div class="small text-muted">${adminEsc(specsLine)}</div>` : ''}
                    ${m.toss_summary ? `<div class="text-muted" style="font-size:11px;">Toss: ${adminEsc(m.toss_summary)}</div>` : ''}
                </td>
                <td>
                    <div class="fw-semibold">${adminEsc(m.team1)} vs ${adminEsc(m.team2)}</div>
                    ${scoresLine ? `<div class="small text-primary fw-semibold">${adminEsc(scoresLine)}</div>` : ''}
                    ${m.start_time ? `<div class="text-muted" style="font-size:11px;">${adminEsc(String(m.start_time).slice(0, 16))}</div>` : ''}
                </td>
                <td><div class="fw-semibold" style="font-size:12px;">Org: ${orgLabel}</div><div class="text-muted" style="font-size:11px;">Scorer: ${scLabel}</div>${umLabel}</td>
                <td><div>${m.ground_id ? `<a href="javascript:void(0)" onclick="loadAdminVenues(); setTimeout(()=>openGround360Modal(${Number(m.ground_id)}),350);">${adminEsc(m.venue || m.ground_code)}</a>` : adminEsc(m.venue)}</div>${tourSub}${srSub}</td>
                <td><span class="admin-badge ${badgeClass}">${adminEsc(m.status)}</span></td>
                <td>${m.winner ? adminEsc(m.winner) : '-'}</td>
                <td>
                    <button class="btn-admin-action verify me-1" onclick="openMatch360Modal(${Number(m.id)})">View All</button>
                    <button class="btn-admin-action verify me-1" onclick="openMatchRepairModal(${Number(m.id)})" title="Fix match glitches, scores, lock or backup"><i class="fas fa-wrench"></i> Repair</button>
                    <button class="btn-admin-action me-1" onclick="editMatchModalOpen(${m.id}, '${String(m.title || '').replace(/'/g, "\\'")}', '${String(m.team1 || '').replace(/'/g, "\\'")}', '${String(m.team2 || '').replace(/'/g, "\\'")}', '${String(m.venue || '').replace(/'/g, "\\'")}', '${m.status}', '${m.winner ? String(m.winner).replace(/'/g, "\\'") : ''}', '${m.start_time}')">Edit</button>
                    <button class="btn-admin-action me-1" onclick="editMatchScoreModal(${m.id})">Score</button>
                    <button class="btn-admin-action ban me-1" onclick="forceStopMatch(${m.id})">Cancel</button>
                    <button class="btn-admin-action ban" onclick="deleteMatch(${m.id})">Delete</button>
                </td>
            </tr>`;
        tbody.innerHTML += row;
    });
}

function forceStopMatch(matchId) {
    if (!confirm("Are you sure you want to force cancel this match?")) return;
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=update_match", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: matchId, status: 'cancelled' }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            initAdminMatches();
        }
    };
}

function editMatchScoreModal(matchId) {
    window.open(`./?v=scorecard&id=${encodeURIComponent(matchId)}`, '_blank', 'noopener');
}

function initAdminTournaments() {
    let xhr = new XMLHttpRequest();
    xhr.open("GET", `app/admin-api.php?action=list_tournaments&_t=${Date.now()}`, true);
    xhr.send();
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                window._adminTournsCache = res.data || [];
                const inp = document.getElementById("tournaments-search-input");
                if (inp && window._adminPendingFilter) {
                    inp.value = window._adminPendingFilter;
                    window._adminPendingFilter = null;
                }
                filterAdminTournaments(inp ? inp.value : '');
            }
        }
    };
}

function filterAdminTournaments(rawQ = '') {
    let tbody = document.querySelector("#tournaments-table-tbody");
    if (!tbody) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const list = (window._adminTournsCache || []).filter(t => {
        if (!q) return true;
        const tCode = (t.tournament_code || adminFormatCode('CD-T', t.id, 4)).toLowerCase();
        const orgCode = String(t.organizer_code || '').toLowerCase();
        return tCode.includes(q) || orgCode.includes(q) || String(t.id) === q
            || String(t.name || '').toLowerCase().includes(q)
            || String(t.city || '').toLowerCase().includes(q)
            || String(t.organizer_name || '').toLowerCase().includes(q)
            || String(t.status || '').toLowerCase().includes(q);
    });
    tbody.innerHTML = "";
    if (!list.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No matching tournaments found.</td></tr>';
        return;
    }
    list.forEach(t => {
        if (!window._adminTournsMap) window._adminTournsMap = {};
        window._adminTournsMap[t.id] = t;
        let tCode = t.tournament_code || adminFormatCode('CD-T', t.id, 4);
        let logo = adminResolveEntityLogo(t.logo_url);
        let orgSub = t.organizer_name ? `<div class="small text-muted fw-normal">Org: ${adminEsc(t.organizer_name)} (${adminEsc(t.organizer_code || '')})</div>` : '';
        let privLabel = (t.privacy || 'public').toLowerCase() === 'private' ? '<span class="badge bg-secondary-subtle text-dark border me-1">private</span>' : '';
        let fmtLine = [t.format || 'League', t.type || 'T20', t.overs ? (t.overs + ' ov') : ''].filter(Boolean).join(' · ');
        let locLine = [t.city, t.venue].filter(Boolean).join(' · ');
        let countsLine = `Teams: <b>${Number(t.enrolled_teams_count || 0)}</b>/${Number(t.teams_count || 0)} · Matches: <b>${Number(t.actual_matches_count || 0)}</b>`;
        let row = `
            <tr>
                <td>
                    <div class="admin-table-avatar-info">
                        <img src="${adminEsc(logo)}" alt="tourn" onerror="this.onerror=null;this.src='assets/images/logo.png';">
                        <div>
                            <div class="fw-bold"><a href="javascript:void(0)" class="text-dark text-decoration-none" onclick="openTournament360Modal(${Number(t.id)})">${adminEsc(t.name)}</a></div>
                            <div class="mt-1 d-flex flex-wrap align-items-center gap-1">${adminCopyIdPill(tCode)}</div>
                            ${orgSub}
                        </div>
                    </div>
                </td>
                <td><div class="small fw-semibold">${adminEsc(fmtLine)}</div>${locLine ? `<div class="small text-muted">${adminEsc(locLine)}</div>` : ''}</td>
                <td class="small text-muted">${countsLine}</td>
                <td>${privLabel}<span class="admin-badge ${t.status}">${adminEsc(t.status)}</span></td>
                <td>
                    <button class="btn-admin-action verify me-1" onclick="openTournament360Modal(${Number(t.id)})">View All</button>
                    <a class="btn-admin-action me-1 text-decoration-none" href="./?v=tournament_view&id=${Number(t.id)}" target="_blank" rel="noopener">Open</a>
                    <button class="btn-admin-action me-1" onclick="editTournamentModalOpen(${t.id}, '${String(t.name || '').replace(/'/g, "\\'")}', ${t.teams_count}, ${t.matches_count}, '${t.status}')">Edit</button>
                    <button class="btn-admin-action me-1" onclick="changeTournamentStatus(${t.id}, 'live')">Start</button>
                    <button class="btn-admin-action me-1" onclick="changeTournamentStatus(${t.id}, 'completed')">Close</button>
                    <button class="btn-admin-action ban" onclick="deleteTournament(${t.id})">Delete</button>
                </td>
            </tr>`;
        tbody.innerHTML += row;
    });
}

function changeTournamentStatus(tournamentId, status) {
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=update_tournament", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: tournamentId, status: status }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            initAdminTournaments();
        }
    };
}

function createTournamentSubmit() {
    let name = document.querySelector("#new-tourn-name").value.trim();
    let teams = document.querySelector("#new-tourn-teams").value.trim();
    if (!name) return alert("Tournament name required");
    
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=create_tournament", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ name: name, teams_count: teams }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                document.querySelector("#new-tourn-name").value = "";
                initAdminTournaments();
            }
        }
    };
}

window._adminVenuesMap = {};

function initAdminVenues() {
    let xhr = new XMLHttpRequest();
    xhr.open("GET", "app/admin-api.php?action=list_venues&_t=" + Date.now(), true);
    xhr.send();
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                window._adminVenuesCache = res.data || [];
                window._adminVenuesMap = {};
                window._adminVenuesCache.forEach(v => { window._adminVenuesMap[v.id] = v; });
                const inp = document.getElementById("venues-search-input");
                if (inp && window._adminPendingFilter) {
                    inp.value = window._adminPendingFilter;
                    window._adminPendingFilter = null;
                }
                filterAdminVenues(inp ? inp.value : '');
            }
        }
    };
}

function filterAdminVenues(rawQ = '') {
    const q = String(rawQ || '').trim().toLowerCase();
    if (window._adminGroundBookingsCache) renderAdminGroundBookings(q);
    if (window._adminGroundReviewsCache) renderAdminGroundReviews(q);
    let tbody = document.querySelector("#venues-table-tbody");
    if (!tbody) return;
    const list = (window._adminVenuesCache || []).filter(v => {
        if (!q) return true;
        const gCode = (v.ground_code || adminFormatCode('CD-G', v.id, 4)).toLowerCase();
        const oCode = String(v.owner_code || '').toLowerCase();
        return gCode.includes(q) || oCode.includes(q) || String(v.id) === q
            || String(v.name || '').toLowerCase().includes(q)
            || String(v.location || '').toLowerCase().includes(q)
            || String(v.city || '').toLowerCase().includes(q)
            || String(v.listed_by_name || '').toLowerCase().includes(q);
    });
    tbody.innerHTML = "";
    if (!list.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No matching venues found.</td></tr>';
        return;
    }
    list.forEach(v => {
        const isLive = (v.status === 'approved' || v.status === 'active');
        const gCode = v.ground_code || adminFormatCode('CD-G', v.id, 4);
        const ratesTxt = [
            v.fee_per_hour != null ? `₹${v.fee_per_hour}/hr` : '',
            v.fee_per_match != null ? `₹${v.fee_per_match}/match` : '',
            v.fee_per_day != null ? `₹${v.fee_per_day}/day` : ''
        ].filter(Boolean).join(' · ');
        const newBadge = Number(v.match_count || 0) < 5
            ? ` <span style="display:inline-flex;align-items:center;padding:2px 7px;border-radius:999px;background:#006837;color:#fff;font-size:10px;font-weight:800;letter-spacing:0.4px;vertical-align:middle;margin-left:4px;">NEW</span>`
            : '';
        const gPhoto = adminResolveEntityLogo(v.photo);
        const metaLine = [v.pitch_type, `Photos: ${Number(v.media_count || 0)}`, `Bookings: ${Number(v.bookings_count || 0)}`, `Reviews: ${Number(v.reviews_count || 0)}`].filter(Boolean).join(' · ');
        let row = `
            <tr>
                <td>${adminCopyIdPill(gCode)}</td>
                <td>
                    <div class="admin-table-avatar-info">
                        <img src="${adminEsc(gPhoto)}" alt="ground" onerror="this.onerror=null;this.src='assets/images/logo.png';">
                        <div>
                            <div class="fw-bold"><a href="javascript:void(0)" class="text-dark text-decoration-none" onclick="openGround360Modal(${Number(v.id)})">${adminEsc(v.name)}</a>${newBadge}</div>
                            ${v.listed_by_name ? `<div class="small text-muted fw-normal">Owner: ${adminEsc(v.listed_by_name)}${v.owner_code ? ` (${adminEsc(v.owner_code)})` : ''}</div>` : ''}
                        </div>
                    </div>
                </td>
                <td>${adminEsc(v.location || '—')}${ratesTxt ? `<div class="small text-success fw-bold">${adminEsc(ratesTxt)}</div>` : ''}<div class="small text-muted">${adminEsc(metaLine)}</div></td>
                <td><span class="badge rounded-pill bg-light text-success border fw-bold">${Number(v.match_count || 0)} Matches</span></td>
                <td><span class="admin-badge ${isLive ? 'active' : 'banned'}">${adminEsc(v.status)}</span></td>
                <td>
                    <button class="btn-admin-action verify me-1" onclick="openGround360Modal(${Number(v.id)})">View All</button>
                    <button class="btn-admin-action me-1" onclick="editVenueModalOpen(${Number(v.id)})">Edit</button>
                    <button class="btn-admin-action ban" onclick="deleteVenue(${Number(v.id)})">Delete</button>
                </td>
            </tr>`;
        tbody.innerHTML += row;
    });
}

function deleteVenue(venueId) {
    if (!confirm("Delete this venue?")) return;
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=delete_venue", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: venueId }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            initAdminVenues();
        }
    };
}

function createVenueSubmit() {
    let name = document.querySelector("#new-venue-name").value.trim();
    let location = document.querySelector("#new-venue-loc").value.trim();
    if (!name) return alert("Venue name required");
    
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=create_venue", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ name: name, location: location }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            document.querySelector("#new-venue-name").value = "";
            document.querySelector("#new-venue-loc").value = "";
            initAdminVenues();
        }
    };
}

const ADMIN_BOOL_SETTING_KEYS = new Set([
    'banners_enabled', 'banners_show_arrows', 'banners_track_clicks',
    'announcements_enabled', 'announcements_show_home', 'announcements_dismissible', 'announcements_push_inbox',
    'gemini_ocr_enabled', 'gemini_ocr_fallback_browser'
]);

function adminApplySettingMap(cfg = {}) {
    Object.entries(cfg).forEach(([key, val]) => {
        if (key === 'gemini_api_key') return;
        const el = document.querySelector(`#setting-${key}`);
        if (!el) return;
        if (el.type === 'checkbox') el.checked = val === 'true';
        else if (ADMIN_BOOL_SETTING_KEYS.has(key) && el.tagName === 'SELECT') el.value = (val === 'false' || val === '0') ? '0' : '1';
        else el.value = val;
    });
    const badge = document.getElementById('gemini-key-status-badge');
    if (badge) {
        const hasKey = cfg.gemini_api_key_configured === 'true';
        if (hasKey) {
            badge.textContent = `Key Ready (${cfg.gemini_api_key_masked || 'Configured'})`;
            badge.style.background = '#DCFCE7';
            badge.style.color = '#166534';
        } else {
            badge.textContent = 'Not Connected (Free Mode Active)';
            badge.style.background = '#F1F5F9';
            badge.style.color = '#475569';
        }
    }
    const clrEl = document.getElementById('setting-clear_gemini_api_key');
    if (clrEl) clrEl.value = '0';
}

let adminAnnouncementsCache = [];

function populateAnnouncementSettingsForm(cfg = {}) {
    const map = {
        'ann-setting-enabled': (cfg.announcements_enabled ?? 'true') !== 'false' ? '1' : '0',
        'ann-setting-show-home': (cfg.announcements_show_home ?? 'true') !== 'false' ? '1' : '0',
        'ann-setting-style': ['banner', 'card', 'ticker'].includes(cfg.announcements_display_style) ? cfg.announcements_display_style : 'banner',
        'ann-setting-dismissible': (cfg.announcements_dismissible ?? 'true') !== 'false' ? '1' : '0',
        'ann-setting-push-inbox': (cfg.announcements_push_inbox ?? 'true') !== 'false' ? '1' : '0'
    };
    Object.entries(map).forEach(([id, value]) => {
        const el = document.getElementById(id);
        if (el) el.value = value;
    });
}

async function saveAnnouncementSettingsSubmit() {
    const settings = [
        { key: 'announcements_enabled', val: (document.getElementById('ann-setting-enabled')?.value ?? '1') === '1' ? 'true' : 'false' },
        { key: 'announcements_show_home', val: (document.getElementById('ann-setting-show-home')?.value ?? '1') === '1' ? 'true' : 'false' },
        { key: 'announcements_display_style', val: document.getElementById('ann-setting-style')?.value || 'banner' },
        { key: 'announcements_dismissible', val: (document.getElementById('ann-setting-dismissible')?.value ?? '1') === '1' ? 'true' : 'false' },
        { key: 'announcements_push_inbox', val: (document.getElementById('ann-setting-push-inbox')?.value ?? '1') === '1' ? 'true' : 'false' }
    ];
    try {
        await adminApiPost('save_settings', { settings });
        alert('Announcement settings saved!');
    } catch (e) { alert(e.message || 'Failed to save announcement settings'); }
}

function initAdminAnnouncements() {
    fetch('app/admin-api.php?action=list_announcements', { cache: 'no-store' })
        .then(r => r.json())
        .then(res => {
            if (res.status !== 'success') throw new Error(res.message || 'Failed to load announcements');
            adminAnnouncementsCache = Array.isArray(res.data) ? res.data : [];
            populateAnnouncementSettingsForm(res.settings || {});
            renderAdminAnnouncements();
        })
        .catch(e => {
            const tbody = document.querySelector('#ann-table-tbody');
            if (tbody) tbody.innerHTML = `<tr><td colspan="5" class="text-center text-danger py-4">${adminEsc(e.message)}</td></tr>`;
        });
}

function filterAdminAnnouncements() {
    renderAdminAnnouncements();
}

function renderAdminAnnouncements() {
    const tbody = document.querySelector('#ann-table-tbody');
    if (!tbody) return;
    const q = (document.getElementById('ann-search-input')?.value || '').trim().toLowerCase();
    const statusFilter = (document.getElementById('ann-status-filter')?.value || 'all').toLowerCase();
    const list = adminAnnouncementsCache.filter(a => {
        const st = String(a.status || 'active').toLowerCase();
        if (statusFilter === 'active' && st !== 'active') return false;
        if (statusFilter === 'inactive' && st !== 'inactive') return false;
        if (statusFilter === 'pinned' && !Number(a.pinned)) return false;
        if (q) {
            const hay = `${a.title || ''} ${a.content || ''} ${a.cta_link || ''} ${a.target_role || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
    tbody.innerHTML = '';
    if (!list.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No matching announcements found.</td></tr>';
        return;
    }
    const toneClass = { info: 'text-primary', success: 'text-success', warning: 'text-warning', urgent: 'text-danger' };
    list.forEach(a => {
        const isActive = String(a.status || 'active').toLowerCase() === 'active';
        const nextStatus = isActive ? 'inactive' : 'active';
        const tone = String(a.tone || 'info').toLowerCase();
        const pinTag = Number(a.pinned) ? '<span class="badge bg-dark me-1">Pinned</span>' : '';
        const ctaTag = a.cta_link ? `<div class="small text-muted text-truncate" style="max-width:240px"><i class="fas fa-link me-1"></i>${adminEsc(a.cta_link)}</div>` : '';
        const sched = `${a.start_date || 'Any'} – ${a.end_date || 'Any'}`;
        tbody.innerHTML += `
            <tr>
                <td style="max-width:270px;white-space:normal;">
                    <div class="fw-bold">${pinTag}${adminEsc(a.title)}</div>
                    <div class="small text-muted">${adminEsc(a.content)}</div>
                    ${ctaTag}
                </td>
                <td>
                    <div>${adminEsc(a.target_role || 'all')}</div>
                    <div class="small fw-semibold ${toneClass[tone] || 'text-primary'} text-uppercase">${adminEsc(tone)}</div>
                </td>
                <td class="small text-muted">${adminEsc(sched)}</td>
                <td><span class="admin-badge ${isActive ? 'active' : 'banned'}">${adminEsc(a.status)}</span></td>
                <td class="text-nowrap">
                    <button class="btn-admin-action me-1" onclick="openEditAnnouncementModal(${Number(a.id)})">Edit</button>
                    <button class="btn-admin-action me-1" onclick="toggleAdminAnnouncement(${Number(a.id)}, '${nextStatus}')">${isActive ? 'Disable' : 'Enable'}</button>
                    <button class="btn-admin-action me-1" title="Re-push Bell Notification" onclick="resendAnnouncementBell(${Number(a.id)})"><i class="fas fa-bell"></i></button>
                    <button class="btn-admin-action ban" onclick="deleteAdminAnnouncement(${Number(a.id)})">Delete</button>
                </td>
            </tr>`;
    });
}

function openEditAnnouncementModal(id) {
    const a = adminAnnouncementsCache.find(item => Number(item.id) === Number(id));
    if (!a) return;
    document.getElementById('edit-ann-id').value = Number(a.id);
    document.getElementById('edit-ann-title').value = a.title || '';
    document.getElementById('edit-ann-content').value = a.content || '';
    document.getElementById('edit-ann-role').value = (a.target_role || 'all').toLowerCase();
    document.getElementById('edit-ann-tone').value = (a.tone || 'info').toLowerCase();
    document.getElementById('edit-ann-status').value = (a.status || 'active').toLowerCase();
    document.getElementById('edit-ann-cta').value = a.cta_link || '';
    document.getElementById('edit-ann-start').value = a.start_date || '';
    document.getElementById('edit-ann-end').value = a.end_date || '';
    document.getElementById('edit-ann-pinned').checked = Boolean(Number(a.pinned));
    bootstrap.Modal.getOrCreateInstance(document.getElementById('editAnnouncementModal')).show();
}

async function submitEditAnnouncement() {
    const payload = {
        id: Number(document.getElementById('edit-ann-id')?.value || 0),
        title: (document.getElementById('edit-ann-title')?.value || '').trim(),
        content: (document.getElementById('edit-ann-content')?.value || '').trim(),
        target_role: document.getElementById('edit-ann-role')?.value || 'all',
        tone: document.getElementById('edit-ann-tone')?.value || 'info',
        status: document.getElementById('edit-ann-status')?.value || 'active',
        cta_link: (document.getElementById('edit-ann-cta')?.value || '').trim(),
        start_date: document.getElementById('edit-ann-start')?.value || '',
        end_date: document.getElementById('edit-ann-end')?.value || '',
        pinned: document.getElementById('edit-ann-pinned')?.checked ? 1 : 0
    };
    if (!payload.title || !payload.content) return alert('Title and content are required.');
    try {
        await adminApiPost('edit_announcement', payload);
        bootstrap.Modal.getInstance(document.getElementById('editAnnouncementModal'))?.hide();
        initAdminAnnouncements();
    } catch (e) { alert(e.message); }
}

async function resendAnnouncementBell(id) {
    if (!confirm('Send this announcement again to active users\' notification bells?')) return;
    try {
        const res = await adminApiPost('resend_announcement_notification', { id });
        alert(`Bell notification pushed to ${Number(res.sent || 0)} active users.`);
    } catch (e) { alert(e.message); }
}

async function toggleAdminAnnouncement(id, status) {
    try {
        await adminApiPost('update_announcement_status', { id, status });
        initAdminAnnouncements();
    } catch (e) { alert(e.message); }
}

async function deleteAdminAnnouncement(id) {
    if (!confirm('Delete this announcement?')) return;
    try {
        await adminApiPost('delete_announcement', { id });
        initAdminAnnouncements();
    } catch (e) { alert(e.message); }
}

async function createAnnSubmit() {
    const titleEl = document.querySelector('#new-ann-title');
    const contentEl = document.querySelector('#new-ann-content');
    const title = titleEl.value.trim();
    const content = contentEl.value.trim();
    if (!title || !content) return alert('Title and content are required');
    const payload = {
        title,
        content,
        target_role: document.querySelector('#new-ann-role')?.value || 'all',
        tone: document.querySelector('#new-ann-tone')?.value || 'info',
        cta_link: (document.querySelector('#new-ann-cta')?.value || '').trim(),
        start_date: document.querySelector('#new-ann-start')?.value || '',
        end_date: document.querySelector('#new-ann-end')?.value || '',
        pinned: document.querySelector('#new-ann-pinned')?.checked ? 1 : 0
    };
    try {
        await adminApiPost('create_announcement', payload);
        titleEl.value = '';
        contentEl.value = '';
        if (document.querySelector('#new-ann-cta')) document.querySelector('#new-ann-cta').value = '';
        if (document.querySelector('#new-ann-start')) document.querySelector('#new-ann-start').value = '';
        if (document.querySelector('#new-ann-end')) document.querySelector('#new-ann-end').value = '';
        if (document.querySelector('#new-ann-pinned')) document.querySelector('#new-ann-pinned').checked = false;
        initAdminAnnouncements();
    } catch (e) { alert(e.message || 'Failed to publish announcement'); }
}

let promoRows = [], promoImage = '', promoRevision = 0;
async function bannerRequest(action, body) {
    const response = await fetch('app/admin-api.php?action='+action, body ? {
        method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)
    } : {cache:'no-store'});
    const result = await response.json();
    if (result.status !== 'success') throw new Error(result.message || 'Banner request failed');
    return result.data;
}
function populateBannerSettingsForm(cfg = {}) {
    const map = {
        'banner-setting-enabled': (cfg.banners_enabled ?? 'true') !== 'false' ? '1' : '0',
        'banner-setting-max-count': String(cfg.banners_max_count ?? '10'),
        'banner-setting-autoplay': String(cfg.banners_autoplay_seconds ?? '5'),
        'banner-setting-arrows': (cfg.banners_show_arrows ?? 'true') !== 'false' ? '1' : '0',
        'banner-setting-track-clicks': (cfg.banners_track_clicks ?? 'true') !== 'false' ? '1' : '0'
    };
    Object.entries(map).forEach(([id, value]) => {
        const el = document.getElementById(id);
        if (el) el.value = value;
    });
}
async function saveBannerSettingsSubmit() {
    const maxCount = Math.max(1, Math.min(20, parseInt(document.getElementById('banner-setting-max-count')?.value || '10', 10) || 10));
    const autoplay = Math.max(0, Math.min(60, parseInt(document.getElementById('banner-setting-autoplay')?.value || '5', 10) || 0));
    const settings = [
        { key: 'banners_enabled', val: (document.getElementById('banner-setting-enabled')?.value ?? '1') === '1' ? 'true' : 'false' },
        { key: 'banners_max_count', val: String(maxCount) },
        { key: 'banners_autoplay_seconds', val: String(autoplay) },
        { key: 'banners_show_arrows', val: (document.getElementById('banner-setting-arrows')?.value ?? '1') === '1' ? 'true' : 'false' },
        { key: 'banners_track_clicks', val: (document.getElementById('banner-setting-track-clicks')?.value ?? '1') === '1' ? 'true' : 'false' }
    ];
    try {
        await adminApiPost('save_settings', { settings });
        alert('Banner settings saved!');
    } catch (e) { alert(e.message || 'Failed to save banner settings'); }
}
function filterAdminBanners() {
    renderAdminBanners();
}
function renderAdminBanners() {
    const tbody = document.getElementById('banners-table-tbody');
    if (!tbody) return;
    const q = (document.getElementById('banners-search-input')?.value || '').trim().toLowerCase();
    const filter = (document.getElementById('banners-status-filter')?.value || 'all').toLowerCase();
    const todayIst = new Date(Date.now() + 330 * 60000).toISOString().slice(0, 10);
    const filtered = promoRows.filter(b => {
        const st = String(b.status || 'active').toLowerCase();
        if (filter === 'active' && st !== 'active') return false;
        if (filter === 'inactive' && st !== 'inactive') return false;
        if (filter === 'live') {
            if (st !== 'active') return false;
            if (b.start_date && b.start_date > todayIst) return false;
            if (b.end_date && b.end_date < todayIst) return false;
        }
        if (q) {
            const hay = `${b.title || ''} ${b.link || ''} ${b.start_date || ''} ${b.end_date || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
    tbody.replaceChildren();
    if (!filtered.length) {
        const r = tbody.insertRow(), c = r.insertCell();
        c.colSpan = 6;
        c.className = 'text-center text-muted py-4';
        c.textContent = promoRows.length ? 'No banners match your filter.' : 'No promotions yet.';
        return;
    }
    for (const b of filtered) {
        const row = tbody.insertRow(), cell = row.insertCell(), img = new Image();
        img.width = 104;
        img.style.cssText = 'border-radius:8px;max-height:52px;object-fit:cover;';
        img.loading = 'lazy';
        img.src = b.image_url;
        img.alt = '';
        const titleEl = document.createElement('div');
        titleEl.className = 'fw-bold mt-1';
        titleEl.textContent = b.title || 'Untitled';
        cell.append(img, titleEl);
        if (b.link && b.link !== '#') {
            const urlEl = document.createElement('div');
            urlEl.className = 'small text-muted text-truncate';
            urlEl.style.maxWidth = '200px';
            urlEl.textContent = b.link;
            cell.append(urlEl);
        }
        cell.title = b.link || '';
        row.insertCell().textContent = (b.start_date || 'Any')+' – '+(b.end_date || 'Any');
        row.insertCell().textContent = b.priority;
        const statusCell = row.insertCell();
        const isActive = String(b.status || 'active').toLowerCase() === 'active';
        const stBadge = document.createElement('span');
        stBadge.className = 'admin-badge ' + (isActive ? 'active' : 'banned');
        stBadge.textContent = b.status;
        statusCell.append(stBadge);
        row.insertCell().textContent = b.clicks;
        const actions = row.insertCell();
        actions.className = 'text-nowrap';
        const mkBtn = (label, cls, fn) => {
            const button = document.createElement('button');
            button.className = cls;
            button.textContent = label;
            button.onclick = fn;
            actions.append(button);
        };
        mkBtn('Edit', 'btn-admin-action me-1', () => editHomeBanner(b));
        mkBtn(isActive ? 'Disable' : 'Enable', 'btn-admin-action me-1', () => toggleBannerStatus(b.id, isActive ? 'inactive' : 'active'));
        if (Number(b.clicks) > 0) mkBtn('Reset Clicks', 'btn-admin-action me-1', () => resetBannerClicks(b.id));
        mkBtn('Delete', 'btn-admin-action ban', () => deleteBanner(b.id));
    }
}
async function initAdminBanners() {
    const tbody = document.getElementById('banners-table-tbody');
    if (!tbody) return;
    document.getElementById('admin-current-module').textContent = 'Marketing Banners';
    tbody.textContent = 'Loading…';
    try {
        const res = await fetch('app/admin-api.php?action=list_banners', { cache: 'no-store' }).then(r => r.json());
        if (res.status !== 'success') throw new Error(res.message || 'Banner request failed');
        promoRows = Array.isArray(res.data) ? res.data : [];
        populateBannerSettingsForm(res.settings || {});
        renderAdminBanners();
    } catch (e) { tbody.textContent = e.message; }
}
async function toggleBannerStatus(id, status) {
    try { await bannerRequest('toggle_banner_status', { id, status }); initAdminBanners(); }
    catch (e) { alert(e.message); }
}
async function resetBannerClicks(id) {
    if (!confirm('Reset click counter to 0 for this banner?')) return;
    try { await bannerRequest('reset_banner_clicks', { id }); initAdminBanners(); }
    catch (e) { alert(e.message); }
}
function setPromoPreview(src) {
    const img = document.getElementById('promo-preview');
    promoImage = src;
    img.hidden = !src;
    if (src) img.src = src;
    else img.removeAttribute('src');
}
function editHomeBanner(b={}) {
    promoRevision++;
    const f = document.getElementById('banner-editor');
    f.reset();
    f.dataset.id = b.id || '';
    f.querySelector('[type=submit]').disabled = false;
    document.getElementById('banner-error').textContent = '';
    document.getElementById('banner-heading').textContent = b.id ? 'Edit promotion' : 'New promotion';
    for (const key of ['title','link','start_date','end_date','priority','status']) {
        if (b[key] != null && b[key] !== '#') f.elements.namedItem(key).value = b[key];
    }
    if (/^https?:/i.test(b.image_url)) f.elements.image_url.value = b.image_url;
    setPromoPreview(b.image_url || '');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('add-banner-modal')).show();
}
function previewBannerUrl(input) {
    promoRevision++;
    input.form.querySelector('[type=file]').value = '';
    input.form.querySelector('[type=submit]').disabled = false;
    setPromoPreview(/^https?:\/\//i.test(input.value) ? input.value : '');
}
async function previewUpload(input) {
    const file = input.files[0];
    if (!file) return;
    const revision = ++promoRevision, save = input.form.querySelector('[type=submit]');
    const error = document.getElementById('banner-error');
    save.disabled = true;
    error.textContent = '';
    input.form.elements.image_url.value = '';
    setPromoPreview('');
    try {
        if (file.size > 8*1024*1024 || !['image/jpeg','image/png','image/webp'].includes(file.type)) throw new Error();
        const src = await createImageBitmap(file);
        const canvas = document.createElement('canvas'), scale = Math.min(1,960/src.width,960/src.height);
        canvas.width = Math.round(src.width*scale);
        canvas.height = Math.round(src.height*scale);
        canvas.getContext('2d').drawImage(src,0,0,canvas.width,canvas.height);
        src.close();
        let encoded = canvas.toDataURL('image/webp',0.76);
        if (!/^data:image\/webp;/i.test(encoded)) encoded = canvas.toDataURL('image/jpeg',0.76);
        if (!/^data:image\/(?:webp|jpeg|png);/i.test(encoded) || encoded.length > 1950000) throw new Error();
        if (revision === promoRevision) setPromoPreview(encoded);
    } catch {
        if (revision === promoRevision) error.textContent = 'Choose a valid JPG, PNG or WebP under 8 MB.';
    } finally { if (revision === promoRevision) save.disabled = false; }
}
async function createBannerSubmit() {
    const f = document.getElementById('banner-editor'), save = f.querySelector('[type=submit]');
    save.disabled = true;
    try {
        const data = Object.fromEntries(new FormData(f));
        await bannerRequest(f.dataset.id ? 'update_banner' : 'create_banner',{...data,id:f.dataset.id,image_url:promoImage});
        bootstrap.Modal.getInstance(document.getElementById('add-banner-modal')).hide();
        initAdminBanners();
    } catch (e) { document.getElementById('banner-error').textContent = e.message; }
    finally { save.disabled = false; }
}
async function deleteBanner(id) {
    if (!confirm('Delete this promotion?')) return;
    try { await bannerRequest('delete_banner',{id}); initAdminBanners(); }
    catch (e) { alert(e.message); }
}

let reportsCache = [];
let reportsActiveTab = 'all';

function initAdminReports() {
    let xhr = new XMLHttpRequest();
    xhr.open("GET", "app/admin-api.php?action=list_reports", true);
    xhr.send();
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                reportsCache = res.data || [];
                
                // Update KPI Cards
                let total = reportsCache.length;
                let pending = reportsCache.filter(r => r.status === 'pending').length;
                let resolved = reportsCache.filter(r => r.status === 'resolved').length;
                let abuse = reportsCache.filter(r => r.type === 'abuse').length;
                let fake = reportsCache.filter(r => r.type === 'fake').length;
                let score = reportsCache.filter(r => r.type === 'score_error').length;
                
                let elTotal = document.getElementById("reports-kpi-total");
                let elPending = document.getElementById("reports-kpi-pending");
                let elResolved = document.getElementById("reports-kpi-resolved");
                let elAbuse = document.getElementById("reports-kpi-abuse");
                let elFake = document.getElementById("reports-kpi-fake");
                let elScore = document.getElementById("reports-kpi-score");
                
                if (elTotal) elTotal.innerText = total;
                if (elPending) elPending.innerText = pending;
                if (elResolved) elResolved.innerText = resolved;
                if (elAbuse) elAbuse.innerText = abuse;
                if (elFake) elFake.innerText = fake;
                if (elScore) elScore.innerText = score;
                
                // Render table
                filterReportsData();
            }
        }
    };
}

function filterReportsTab(tab, btn) {
    reportsActiveTab = tab;
    // Remove active class from all tab buttons
    document.querySelectorAll("#reports-tabs .nav-link").forEach(el => el.classList.remove("active"));
    // Add active class to clicked button
    if (btn) btn.classList.add("active");
    filterReportsData();
}

function filterReportsData() {
    let typeFilterEl = document.getElementById("reports-type-filter");
    let searchInputEl = document.getElementById("reports-search-input");
    let tbody = document.querySelector("#reports-table-tbody");
    
    if (!tbody) return;
    
    let typeFilter = typeFilterEl ? typeFilterEl.value : 'all';
    let searchQuery = searchInputEl ? searchInputEl.value.toLowerCase().trim() : '';
    
    tbody.innerHTML = "";
    
    let filtered = reportsCache.filter(r => {
        // Filter by tab status
        if (reportsActiveTab !== 'all' && r.status !== reportsActiveTab) return false;
        
        // Filter by type
        if (typeFilter !== 'all' && r.type !== typeFilter) return false;
        
        // Filter by search query
        if (searchQuery !== '') {
            let matchesId = r.id.toString().includes(searchQuery);
            let matchesDesc = r.description.toLowerCase().includes(searchQuery);
            let matchesReporter = r.reported_by.toLowerCase().includes(searchQuery);
            let matchesTarget = r.target_name && r.target_name.toLowerCase().includes(searchQuery);
            return matchesId || matchesDesc || matchesReporter || matchesTarget;
        }
        
        return true;
    });
    
    if (filtered.length === 0) {
        tbody.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4"><i class="fas fa-circle-info me-2"></i>No matching complaints found</td></tr>`;
        return;
    }
    
    filtered.forEach(r => {
        let typeText = "Unknown";
        let typeIcon = "fa-question-circle";
        let typeColor = "var(--admin-text-muted)";
        
        if (r.type === 'abuse') {
            typeText = "Abuse (Team)";
            typeIcon = "fa-users-rectangle";
            typeColor = "var(--admin-primary)";
        } else if (r.type === 'fake') {
            typeText = "Fake Stats (User)";
            typeIcon = "fa-users-gear";
            typeColor = "var(--admin-purple)";
        } else if (r.type === 'score_error') {
            typeText = "Score Error (Match)";
            typeIcon = "fa-baseball-bat-ball";
            typeColor = "var(--admin-blue)";
        }
        
        let targetHtml = `<span class="text-muted small">None (ID #${r.item_id})</span>`;
        if (r.target_details) {
            let details = r.target_details;
            if (r.type === 'abuse') {
                let logo = details.logo ? details.logo : 'https://images.unsplash.com/photo-1540747737956-37872404f802?auto=format&fit=crop&w=50&h=50&q=80';
                targetHtml = `
                    <div class="admin-table-avatar-info">
                        <img src="${logo}" alt="team" style="border-radius: 4px; border: 1px solid var(--admin-border);">
                        <div>
                            <div class="fw-bold text-dark">${details.name}</div>
                            <div class="text-muted small" style="font-size: 10px;">Captain: ${details.captain}</div>
                        </div>
                    </div>`;
            } else if (r.type === 'fake') {
                let avatar = adminResolveUserAvatar(details.profile_image);
                targetHtml = `
                    <div class="admin-table-avatar-info">
                        <img src="${adminEsc(avatar)}" alt="user" style="border-radius: 50%;" onerror="this.onerror=null;this.src='${ADMIN_DEFAULT_USER_AVATAR}';">
                        <div>
                            <div class="fw-bold text-dark">${details.name}</div>
                            <div class="text-muted small" style="font-size: 10px;">Role: ${details.role} | ${details.status}</div>
                        </div>
                    </div>`;
            } else if (r.type === 'score_error') {
                targetHtml = `
                    <div class="admin-table-avatar-info">
                        <div class="d-flex align-items-center justify-content-center bg-light border text-primary rounded-circle" style="width: 32px; height: 32px;">
                            <i class="fa-solid fa-baseball-bat-ball"></i>
                        </div>
                        <div>
                            <div class="fw-bold text-dark">${details.title}</div>
                            <div class="text-muted small" style="font-size: 10px;">${details.team1} vs ${details.team2}</div>
                        </div>
                    </div>`;
            }
        }
        
        let dateStr = r.created_at ? r.created_at : '-';
        let actionButtons = "";
        
        if (r.status === 'pending') {
            actionButtons = `
                <button class="btn-admin-action me-1" onclick="moderateEntityOpen(${r.id})" title="Moderate Entity"><i class="fas fa-screwdriver-wrench me-1"></i>Moderate</button>
                <button class="btn-admin-action verify" onclick="resolveReport(${r.id})" title="Resolve/Dismiss Complaint"><i class="fas fa-check me-1"></i>Dismiss</button>
            `;
        } else {
            actionButtons = `
                <button class="btn-admin-action me-1" onclick="moderateEntityOpen(${r.id})" title="View Entity"><i class="fas fa-eye me-1"></i>View Target</button>
                <span class="text-success small fw-bold ms-2"><i class="fas fa-circle-check"></i> Resolved</span>
            `;
        }
        
        let row = `
            <tr>
                <td>#${r.id}</td>
                <td>${targetHtml}</td>
                <td>
                    <span class="fw-bold small d-flex align-items-center gap-1" style="color: ${typeColor};">
                        <i class="fas ${typeIcon}" style="width: 14px;"></i> ${typeText}
                    </span>
                </td>
                <td style="max-width: 320px; white-space: normal; word-wrap: break-word;" class="small">${r.description}</td>
                <td>${r.reported_by}</td>
                <td class="text-muted small">${dateStr}</td>
                <td><span class="admin-badge ${r.status}">${r.status}</span></td>
                <td style="text-align: right;">
                    <div class="d-flex justify-content-end gap-1">
                        ${actionButtons}
                    </div>
                </td>
            </tr>`;
        tbody.innerHTML += row;
    });
}

function resolveReport(reportId) {
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=update_report", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: reportId, status: 'resolved' }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            initAdminReports();
        }
    };
}

function moderateEntityOpen(reportId) {
    let report = reportsCache.find(r => r.id === reportId);
    if (!report) return;
    
    document.getElementById("mod-report-id").value = report.id;
    document.getElementById("mod-target-id").value = report.item_id;
    document.getElementById("mod-target-type").value = report.type;
    
    // Quick resolve button state
    let qrBtn = document.getElementById("btn-mod-quick-resolve");
    if (qrBtn) {
        if (report.status === 'resolved') {
            qrBtn.style.display = 'none';
        } else {
            qrBtn.style.display = 'block';
        }
    }
    
    let previewEl = document.getElementById("mod-target-preview");
    let fieldsEl = document.getElementById("moderation-form-fields");
    
    if (!previewEl || !fieldsEl) return;
    
    previewEl.innerHTML = "";
    fieldsEl.innerHTML = "";
    
    if (!report.target_details) {
        previewEl.innerHTML = `
            <div class="text-danger fw-bold w-100 text-center py-2">
                <i class="fas fa-exclamation-triangle me-2"></i>Target entity (ID #${report.item_id}) could not be retrieved. It may have been deleted.
            </div>`;
        fieldsEl.innerHTML = `<p class="text-muted text-center py-3">No moderation updates available for deleted entities.</p>`;
        
        let modal = new bootstrap.Modal(document.getElementById('moderateReportModal'));
        modal.show();
        return;
    }
    
    let target = report.target_details;
    
    if (report.type === 'abuse') {
        // Team Moderation
        let logo = target.logo ? target.logo : 'https://images.unsplash.com/photo-1540747737956-37872404f802?auto=format&fit=crop&w=80&h=80&q=80';
        previewEl.innerHTML = `
            <img src="${logo}" alt="Team Logo" class="rounded border" style="width: 60px; height: 60px; object-fit: cover; flex-shrink: 0;">
            <div>
                <h6 class="fw-bold mb-1 text-dark">${target.name}</h6>
                <p class="mb-0 text-muted small">Captain: ${target.captain} | Verified: ${target.is_verified == 1 ? 'Yes' : 'No'}</p>
                <p class="mb-0 text-muted small">Matches: ${target.matches_played} | Wins: ${target.wins}</p>
            </div>`;
            
        fieldsEl.innerHTML = `
            <div class="mb-3 text-start">
                <label class="form-label text-muted small fw-bold mb-1">Team Name</label>
                <input type="text" id="mod-team-name" class="form-control rounded-3" style="font-size: 14px;" value="${target.name.replace(/"/g, '&quot;')}" required>
            </div>
            <div class="mb-3 text-start">
                <label class="form-label text-muted small fw-bold mb-1">Captain Name</label>
                <input type="text" id="mod-team-captain" class="form-control rounded-3" style="font-size: 14px;" value="${target.captain.replace(/"/g, '&quot;')}" required>
            </div>
            <div class="mb-3 text-start">
                <label class="form-label text-muted small fw-bold mb-1">Logo Image URL</label>
                <input type="url" id="mod-team-logo" class="form-control rounded-3" style="font-size: 14px;" value="${target.logo ? target.logo.replace(/"/g, '&quot;') : ''}">
            </div>
            <div class="row">
                <div class="col-4 mb-3 text-start">
                    <label class="form-label text-muted small fw-bold mb-1">Played</label>
                    <input type="number" id="mod-team-played" class="form-control rounded-3" style="font-size: 14px;" value="${target.matches_played}" required min="0">
                </div>
                <div class="col-4 mb-3 text-start">
                    <label class="form-label text-muted small fw-bold mb-1">Wins</label>
                    <input type="number" id="mod-team-wins" class="form-control rounded-3" style="font-size: 14px;" value="${target.wins}" required min="0">
                </div>
                <div class="col-4 mb-3 text-start">
                    <label class="form-label text-muted small fw-bold mb-1">Win Ratio %</label>
                    <input type="number" id="mod-team-percentage" class="form-control rounded-3" style="font-size: 14px;" value="${target.win_percentage}" required min="0" max="100" step="0.01">
                </div>
            </div>`;
            
    } else if (report.type === 'fake') {
        // User Moderation
        let avatar = adminResolveUserAvatar(target.profile_image);
        previewEl.innerHTML = `
            <img src="${adminEsc(avatar)}" alt="User Avatar" class="rounded-circle" style="width: 60px; height: 60px; object-fit: cover; flex-shrink: 0;" onerror="this.onerror=null;this.src='${ADMIN_DEFAULT_USER_AVATAR}';">
            <div>
                <h6 class="fw-bold mb-1 text-dark">${target.name}</h6>
                <p class="mb-0 text-muted small">Mobile: ${target.mobile} | Role: ${target.role}</p>
                <p class="mb-0 text-muted small">Status: <span class="badge ${target.status === 'banned' ? 'bg-danger':'bg-success'}">${target.status}</span></p>
            </div>`;
            
        fieldsEl.innerHTML = `
            <div class="mb-3 text-start">
                <label class="form-label text-muted small fw-bold mb-1">Full Name</label>
                <input type="text" id="mod-user-name" class="form-control rounded-3" style="font-size: 14px;" value="${target.name.replace(/"/g, '&quot;')}" required>
            </div>
            <div class="mb-3 text-start">
                <label class="form-label text-muted small fw-bold mb-1">Mobile Number</label>
                <input type="tel" id="mod-user-mobile" class="form-control rounded-3" style="font-size: 14px;" value="${target.mobile}" required maxlength="10">
            </div>
            <div class="mb-3 text-start">
                <label class="form-label text-muted small fw-bold mb-1">Email Address</label>
                <input type="email" id="mod-user-email" class="form-control rounded-3" style="font-size: 14px;" value="${target.email ? target.email.replace(/"/g, '&quot;') : ''}">
            </div>
            <div class="row">
                <div class="col-6 mb-3 text-start">
                    <label class="form-label text-muted small fw-bold mb-1">System Role</label>
                    <select id="mod-user-role" class="form-select rounded-3" style="font-size: 14px;">
                        <option value="player" ${target.role === 'player'?'selected':''}>Player</option>
                        <option value="scorer" ${target.role === 'scorer'?'selected':''}>Scorer</option>
                        <option value="organizer" ${target.role === 'organizer'?'selected':''}>Organizer</option>
                        <option value="admin" ${target.role === 'admin'?'selected':''}>Admin</option>
                        <option value="super_admin" ${target.role === 'super_admin'?'selected':''} ${target.role !== 'super_admin' ? 'disabled' : ''}>Super Admin</option>
                    </select>
                </div>
                <div class="col-6 mb-3 text-start">
                    <label class="form-label text-muted small fw-bold mb-1">Status</label>
                    <select id="mod-user-status" class="form-select rounded-3" style="font-size: 14px;">
                        <option value="active" ${target.status === 'active'?'selected':''}>Active</option>
                        <option value="banned" ${target.status === 'banned'?'selected':''}>Banned</option>
                    </select>
                </div>
            </div>`;
            
    } else if (report.type === 'score_error') {
        // Match Moderation
        previewEl.innerHTML = `
            <div class="d-flex align-items-center justify-content-center bg-light border text-primary rounded-circle shadow-sm" style="width: 50px; height: 50px; flex-shrink: 0;">
                <i class="fa-solid fa-baseball-bat-ball fa-lg"></i>
            </div>
            <div>
                <h6 class="fw-bold mb-1 text-dark">${target.title}</h6>
                <p class="mb-0 text-muted small">${target.team1} vs ${target.team2}</p>
                <p class="mb-0 text-muted small">Venue: ${target.venue} | Winner: ${target.winner ? target.winner : '-'}</p>
            </div>`;
            
        fieldsEl.innerHTML = `
            <div class="mb-3 text-start">
                <label class="form-label text-muted small fw-bold mb-1">Match Title</label>
                <input type="text" id="mod-match-title" class="form-control rounded-3" style="font-size: 14px;" value="${target.title.replace(/"/g, '&quot;')}" required>
            </div>
            <div class="row">
                <div class="col-6 mb-3 text-start">
                    <label class="form-label text-muted small fw-bold mb-1">Team 1</label>
                    <input type="text" id="mod-match-team1" class="form-control rounded-3" style="font-size: 14px;" value="${target.team1.replace(/"/g, '&quot;')}" required>
                </div>
                <div class="col-6 mb-3 text-start">
                    <label class="form-label text-muted small fw-bold mb-1">Team 2</label>
                    <input type="text" id="mod-match-team2" class="form-control rounded-3" style="font-size: 14px;" value="${target.team2.replace(/"/g, '&quot;')}" required>
                </div>
            </div>
            <div class="mb-3 text-start">
                <label class="form-label text-muted small fw-bold mb-1">Venue</label>
                <input type="text" id="mod-match-venue" class="form-control rounded-3" style="font-size: 14px;" value="${target.venue.replace(/"/g, '&quot;')}" required>
            </div>
            <div class="row">
                <div class="col-6 mb-3 text-start">
                    <label class="form-label text-muted small fw-bold mb-1">Winner</label>
                    <input type="text" id="mod-match-winner" class="form-control rounded-3" style="font-size: 14px;" value="${target.winner ? target.winner.replace(/"/g, '&quot;') : ''}">
                </div>
                <div class="col-6 mb-3 text-start">
                    <label class="form-label text-muted small fw-bold mb-1">Status</label>
                    <select id="mod-match-status" class="form-select rounded-3" style="font-size: 14px;">
                        <option value="running" ${target.status === 'running'?'selected':''}>Running</option>
                        <option value="completed" ${target.status === 'completed'?'selected':''}>Completed</option>
                        <option value="cancelled" ${target.status === 'cancelled'?'selected':''}>Cancelled</option>
                    </select>
                </div>
            </div>
            <div class="mb-3 text-start">
                <label class="form-label text-muted small fw-bold mb-1">Start Time</label>
                <input type="text" id="mod-match-time" class="form-control rounded-3" style="font-size: 14px;" value="${target.start_time.replace(/"/g, '&quot;')}" required>
            </div>`;
    }
    
    let modal = new bootstrap.Modal(document.getElementById('moderateReportModal'));
    modal.show();
}

function submitReportModeration() {
    let reportId = parseInt(document.getElementById("mod-report-id").value);
    let targetId = parseInt(document.getElementById("mod-target-id").value);
    let type = document.getElementById("mod-target-type").value;
    
    let xhr = new XMLHttpRequest();
    let payload = {};
    let url = "";
    
    if (type === 'abuse') {
        url = "app/admin-api.php?action=edit_team";
        payload = {
            id: targetId,
            name: document.getElementById("mod-team-name").value.trim(),
            captain: document.getElementById("mod-team-captain").value.trim(),
            logo: document.getElementById("mod-team-logo").value.trim(),
            matches_played: parseInt(document.getElementById("mod-team-played").value),
            wins: parseInt(document.getElementById("mod-team-wins").value),
            win_percentage: parseFloat(document.getElementById("mod-team-percentage").value)
        };
    } else if (type === 'fake') {
        url = "app/admin-api.php?action=edit_user_full";
        payload = {
            id: targetId,
            name: document.getElementById("mod-user-name").value.trim(),
            mobile: document.getElementById("mod-user-mobile").value.trim(),
            email: document.getElementById("mod-user-email").value.trim(),
            role: document.getElementById("mod-user-role").value,
            status: document.getElementById("mod-user-status").value
        };
    } else if (type === 'score_error') {
        url = "app/admin-api.php?action=edit_match_full";
        payload = {
            id: targetId,
            title: document.getElementById("mod-match-title").value.trim(),
            team1: document.getElementById("mod-match-team1").value.trim(),
            team2: document.getElementById("mod-match-team2").value.trim(),
            venue: document.getElementById("mod-match-venue").value.trim(),
            status: document.getElementById("mod-match-status").value,
            winner: document.getElementById("mod-match-winner").value.trim(),
            start_time: document.getElementById("mod-match-time").value.trim()
        };
    }
    
    xhr.open("POST", url, true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify(payload));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                // Auto resolve/dismiss report if it's currently pending
                let report = reportsCache.find(r => r.id === reportId);
                if (report && report.status === 'pending') {
                    // Let's resolve the complaint as well since we successfully updated it!
                    let resXhr = new XMLHttpRequest();
                    resXhr.open("POST", "app/admin-api.php?action=update_report", true);
                    resXhr.setRequestHeader("Content-Type", "application/json");
                    resXhr.send(JSON.stringify({ id: reportId, status: 'resolved' }));
                    resXhr.onreadystatechange = function() {
                        if (resXhr.readyState == 4) {
                            closeModerationModal();
                            initAdminReports();
                        }
                    };
                } else {
                    closeModerationModal();
                    initAdminReports();
                }
            } else {
                alert("Error updating entity: " + res.message);
            }
        }
    };
}

function quickResolveCurrentReport() {
    let reportId = parseInt(document.getElementById("mod-report-id").value);
    if (!reportId) return;
    
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=update_report", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: reportId, status: 'resolved' }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            closeModerationModal();
            initAdminReports();
        }
    };
}

function closeModerationModal() {
    let modalEl = document.getElementById('moderateReportModal');
    if (modalEl) {
        let modal = bootstrap.Modal.getInstance(modalEl);
        if (modal) {
            modal.hide();
        }
    }
}

function initAdminRoles() {
    let table = document.getElementById("admin-roles-matrix-table");
    if (!table) return;
    let statusEl = document.getElementById("admin-roles-sync-status");
    fetch("app/admin-api.php?action=list_settings")
        .then(r => r.json())
        .then(res => {
            if (!res || res.status !== "success" || !Array.isArray(res.data)) return;
            let row = res.data.find(s => s.setting_key === "role_permissions_matrix");
            if (!row || !row.setting_value) return;
            let matrix = null;
            try { matrix = JSON.parse(row.setting_value); } catch (e) {}
            if (!matrix || typeof matrix !== "object") return;
            table.querySelectorAll("tbody tr[data-perm-key]").forEach(tr => {
                let perm = tr.dataset.permKey;
                let cfg = matrix[perm];
                if (!cfg || typeof cfg !== "object") return;
                tr.querySelectorAll("input[type='checkbox'][data-role]").forEach(cb => {
                    let role = cb.dataset.role;
                    if (role === "super_admin") { cb.checked = true; return; }
                    if (Object.prototype.hasOwnProperty.call(cfg, role)) {
                        cb.checked = Boolean(cfg[role]);
                    }
                });
            });
            if (statusEl) statusEl.innerText = "Loaded from database";
        })
        .catch(() => {
            if (statusEl) statusEl.innerText = "Offline default";
        });
}

function saveAdminRolesMatrix() {
    let table = document.getElementById("admin-roles-matrix-table");
    if (!table) return;
    let matrix = {};
    table.querySelectorAll("tbody tr[data-perm-key]").forEach(tr => {
        let perm = tr.dataset.permKey;
        let rowMap = {};
        tr.querySelectorAll("input[type='checkbox'][data-role]").forEach(cb => {
            rowMap[cb.dataset.role] = cb.dataset.role === "super_admin" ? true : Boolean(cb.checked);
        });
        matrix[perm] = rowMap;
    });
    let btn = document.getElementById("btn-save-roles-matrix");
    let msg = document.getElementById("admin-roles-save-msg");
    if (btn) btn.disabled = true;
    fetch("app/admin-api.php?action=save_settings", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
            settings: [{ key: "role_permissions_matrix", val: JSON.stringify(matrix) }]
        })
    })
        .then(r => r.json())
        .then(res => {
            if (res && res.status === "success") {
                if (msg) {
                    msg.innerText = "Permissions matrix saved to database.";
                    msg.className = "small text-success fw-semibold";
                }
                let statusEl = document.getElementById("admin-roles-sync-status");
                if (statusEl) statusEl.innerText = "Saved cleanly";
            } else {
                alert((res && res.message) || "Could not save permissions matrix.");
            }
        })
        .catch(() => alert("Network error saving permissions matrix."))
        .finally(() => { if (btn) btn.disabled = false; });
}

function initAdminSettings() {
    let xhr = new XMLHttpRequest();
    xhr.open("GET", "app/admin-api.php?action=list_settings", true);
    xhr.send();
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                const cfg = {};
                res.data.forEach(s => { cfg[s.setting_key] = s.setting_value; });
                adminApplySettingMap(cfg);
            }
        }
    };
}

function saveSettingsSubmit() {
    let settings = [
        { key: 'wide_ball_runs', val: document.querySelector('#setting-wide_ball_runs').value },
        { key: 'no_ball_runs', val: document.querySelector('#setting-no_ball_runs').value },
        { key: 'free_hit_enabled', val: document.querySelector('#setting-free_hit_enabled').checked ? 'true' : 'false' },
        { key: 'powerplay_overs', val: document.querySelector('#setting-powerplay_overs').value },
        { key: 'super_over_enabled', val: document.querySelector('#setting-super_over_enabled').checked ? 'true' : 'false' },
        { key: 'support_email', val: document.querySelector('#setting-support_email')?.value.trim() || '' },
        { key: 'support_whatsapp', val: document.querySelector('#setting-support_whatsapp')?.value.trim() || '' }
    ];
    const optionalKeys = [
        'banners_enabled', 'banners_max_count', 'banners_autoplay_seconds',
        'banners_show_arrows', 'banners_track_clicks',
        'announcements_enabled', 'announcements_show_home', 'announcements_display_style',
        'announcements_dismissible', 'announcements_push_inbox',
        'gemini_ocr_enabled', 'gemini_ocr_model', 'gemini_ocr_fallback_browser',
        'gemini_api_key', 'clear_gemini_api_key'
    ];
    for (const key of optionalKeys) {
        const el = document.querySelector(`#setting-${key}`);
        if (!el) continue;
        let val = el.type === 'checkbox' ? (el.checked ? 'true' : 'false') : String(el.value ?? '').trim();
        if (ADMIN_BOOL_SETTING_KEYS.has(key) && el.tagName === 'SELECT') {
            val = (val === '0' || val === 'false') ? 'false' : 'true';
        }
        settings.push({ key, val });
    }

    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=save_settings", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ settings: settings }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            const keyEl = document.querySelector('#setting-gemini_api_key');
            if (keyEl) keyEl.value = '';
            initAdminSettings();
            alert("Platform settings updated successfully!");
        }
    };
}

function clearGeminiOcrKey() {
    const keyEl = document.querySelector('#setting-gemini_api_key');
    const clrEl = document.querySelector('#setting-clear_gemini_api_key');
    if (keyEl) keyEl.value = '';
    if (clrEl) clrEl.value = '1';
    const badge = document.getElementById('gemini-key-status-badge');
    if (badge) {
        badge.textContent = 'Key Will Clear on Save';
        badge.style.background = '#FEF3C7';
        badge.style.color = '#92400E';
    }
}

async function testGeminiOcrConnection(btn) {
    const msgEl = document.getElementById('gemini-ocr-test-result');
    const apiKey = document.getElementById('setting-gemini_api_key')?.value.trim() || '';
    const model = document.getElementById('setting-gemini_ocr_model')?.value || 'gemini-3.5-flash-lite';
    const orig = btn ? btn.textContent : '';
    if (btn) { btn.disabled = true; btn.textContent = 'Testing...'; }
    if (msgEl) { msgEl.className = 'small mt-2 text-muted'; msgEl.textContent = 'Checking Gemini API...'; msgEl.classList.remove('d-none'); }
    try {
        const res = await fetch('app/admin-api.php?action=test_gemini_ocr', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ api_key: apiKey, model })
        }).then(r => r.json());
        if (msgEl) {
            msgEl.className = res.status === 'success' ? 'small mt-2 fw-bold text-success' : 'small mt-2 fw-bold text-danger';
            msgEl.textContent = res.message || 'Unable to verify API key.';
        }
    } catch (e) {
        if (msgEl) { msgEl.className = 'small mt-2 fw-bold text-danger'; msgEl.textContent = 'Network error testing Gemini API.'; }
    } finally {
        if (btn) { btn.disabled = false; btn.textContent = orig; }
    }
}

function initAdminLogs() {
    let xhr = new XMLHttpRequest();
    xhr.open("GET", "app/admin-api.php?action=list_logs", true);
    xhr.send();
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                let tbody = document.querySelector("#logs-table-tbody");
                tbody.innerHTML = "";
                res.data.forEach(l => {
                    let row = `
                        <tr>
                            <td>#${l.id}</td>
                            <td>${l.created_at}</td>
                            <td class="fw-bold">${l.action}</td>
                            <td><code>${l.ip_address}</code></td>
                        </tr>`;
                    tbody.innerHTML += row;
                });
            }
        }
    };
}

function initAdminBroadcast() {
    // Set up broadcast handlers
}

function sendBroadcastSubmit() {
    let targetRole = document.querySelector("#broadcast-type").value;
    let message = document.querySelector("#broadcast-msg").value.trim();
    if (!message) return alert("Broadcast message cannot be empty");

    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=broadcast", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ type: 'in_app', target_role: targetRole, message: message }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                alert("In-app notification broadcast sent to: " + targetRole.toUpperCase());
                document.querySelector("#broadcast-msg").value = "";
            } else {
                alert(res.message || "Broadcast failed.");
            }
        }
    };
}

async function loadCricketRoleApprovals() {
    const panel = document.getElementById('cricket-role-approval');
    if (!panel) return;
    const status = panel.querySelector('[data-role-approval-status]');
    const list = panel.querySelector('[data-role-approval-list]');
    status.textContent = 'Loading cricket role applications…';
    list.replaceChildren();
    try {
        const response = await fetch('app/api.php?action=pending_cricket_roles', { cache: 'no-store' });
        const result = await response.json();
        if (!response.ok || result.status !== 'success') throw new Error(result.message || 'Could not load applications.');
        if (!panel.isConnected) return;
        status.textContent = result.data.length ? '' : 'No pending Scorer or Umpire applications.';
        for (const request of result.data) {
            const card = document.createElement('article');
            card.className = 'border rounded-3 p-3';
            const title = document.createElement('h6');
            title.className = 'fw-bold d-flex flex-wrap align-items-center gap-2';
            const roleLbl = request.role === 'scorer' ? 'Scorer' : (request.role === 'commentator' ? 'Commentator' : 'Umpire');
            const oCode = request.official_code || adminFormatCode('CD-OF', request.user_id, 4);
            const pCode = request.cricket_id || adminFormatCode('CD-P', request.user_id, 4);
            title.innerHTML = `<span>${adminEsc(request.name)} · ${roleLbl}</span> ${adminCopyIdPill(oCode)} ${adminCopyIdPill(pCode, 'background:#EFF6FF;border-color:#BFDBFE;color:#1D4ED8;')}`;
            card.append(title);
            for (const [name, value] of Object.entries({
                'Service area': request.service_location, Experience: request.experience, Availability: request.availability,
                'Experience in years': request.experience_years == null ? '' : String(request.experience_years),
                'Fees per match': request.fees_per_match == null ? '' : `₹${request.fees_per_match}`,
                'Fees per day': request.fees_per_day == null ? '' : `₹${request.fees_per_day}`,
                Fees: request.fees_per_match == null && request.fees_per_day == null ? request.fees : '',
                'Stated qualification': request.qualification
            })) {
                if (!value) continue;
                const line = document.createElement('p');
                line.className = 'small mb-1 text-break';
                line.textContent = `${name} · ${value}`;
                card.append(line);
            }
            const form = document.createElement('form');
            form.className = 'mt-2';
            form.innerHTML = `<label class="d-block small">Feedback to applicant
                <textarea name="note" rows="2" maxlength="400" class="form-control mt-1" placeholder="Required when requesting changes"></textarea>
                </label><div class="d-flex gap-2 flex-wrap mt-2">
                <button type="submit" name="decision" value="approved" class="btn btn-sm btn-success">Approve</button>
                <button type="submit" name="decision" value="changes_requested" class="btn btn-sm btn-outline-secondary">Request changes</button>
                </div><p class="small mt-2 mb-0" role="status"></p>`;
            form.addEventListener('submit', async event => {
                event.preventDefault();
                const decision = event.submitter?.value;
                if (!decision) return;
                const buttons = form.querySelectorAll('button');
                const feedback = form.querySelector('[role="status"]');
                const note = form.elements.note.value.trim();
                if (decision === 'changes_requested' && !note) {
                    feedback.textContent = 'Enter feedback so the applicant knows what to update.';
                    form.elements.note.focus();
                    return;
                }
                buttons.forEach(button => { button.disabled = true; });
                feedback.textContent = 'Saving…';
                try {
                    const review = await fetch('app/api.php?action=review_cricket_role', {
                        method: 'POST', headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ user_id: request.user_id, role: request.role, decision, note })
                    });
                    const result = await review.json();
                    if (!review.ok || result.status !== 'success') throw new Error(result.message || 'Could not save review.');
                    card.remove();
                    status.textContent = `${request.name} · ${decision === 'approved' ? 'Approved' : 'Changes requested'}.`;
                } catch (error) {
                    feedback.textContent = error.message || 'Could not save review. Try again.';
                    buttons.forEach(button => { button.disabled = false; });
                }
            });
            card.append(form);
            list.append(card);
        }
    } catch (error) {
        status.textContent = error.message || 'Could not load applications.';
    }
}

function initAdminApprovals() {
    document.getElementById('cricket-role-approval-tab')?.addEventListener('shown.bs.tab', loadCricketRoleApprovals);
    let xhr = new XMLHttpRequest();
    xhr.open("GET", "app/admin-api.php?action=list_pending_approvals", true);
    xhr.send();
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                // Render Pending Teams
                let teamsTbody = document.querySelector("#pending-teams-tbody");
                if (teamsTbody) {
                    teamsTbody.innerHTML = "";
                    if (res.teams.length === 0) {
                        teamsTbody.innerHTML = `<tr><td colspan="4" class="text-center text-muted py-3">No pending team approvals</td></tr>`;
                    } else {
                        res.teams.forEach(team => {
                            let logo = team.logo ? team.logo : 'https://images.unsplash.com/photo-1540747737956-37872404f802?auto=format&fit=crop&w=50&h=50&q=80';
                            let tmCode = team.team_code || adminFormatCode('CD-TM', team.id, 4);
                            let row = `
                                <tr>
                                    <td>
                                        <div class="admin-table-avatar-info">
                                            <img src="${logo}" alt="logo">
                                            <div>
                                                <div class="fw-bold">${adminEsc(team.name)}</div>
                                                <div class="mt-1">${adminCopyIdPill(tmCode)}</div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>${adminEsc(team.captain)}</td>
                                    <td><span class="admin-badge pending">${adminEsc(team.status)}</span></td>
                                    <td>
                                        <button class="btn-admin-action verify me-2" onclick="approveTeam(${team.id})"><i class="fas fa-check me-1"></i> Approve</button>
                                        <button class="btn-admin-action ban" onclick="rejectTeam(${team.id})"><i class="fas fa-times me-1"></i> Reject</button>
                                    </td>
                                </tr>`;
                            teamsTbody.innerHTML += row;
                        });
                    }
                }

                // Render Pending Tournaments
                let tournTbody = document.querySelector("#pending-tournaments-tbody");
                if (tournTbody) {
                    tournTbody.innerHTML = "";
                    if (res.tournaments.length === 0) {
                        tournTbody.innerHTML = `<tr><td colspan="5" class="text-center text-muted py-3">No pending tournament approvals</td></tr>`;
                    } else {
                        res.tournaments.forEach(tourn => {
                            let trCode = tourn.tournament_code || adminFormatCode('CD-T', tourn.id, 4);
                            let row = `
                                <tr>
                                    <td class="fw-bold">${adminEsc(tourn.name)} <div class="mt-1">${adminCopyIdPill(trCode)}</div></td>
                                    <td>${tourn.teams_count} Teams</td>
                                    <td>${tourn.matches_count} Matches</td>
                                    <td><span class="admin-badge pending">${adminEsc(tourn.status)}</span></td>
                                    <td>
                                        <button class="btn-admin-action verify me-2" onclick="approveTournament(${tourn.id})"><i class="fas fa-check me-1"></i> Approve</button>
                                        <button class="btn-admin-action ban" onclick="rejectTournament(${tourn.id})"><i class="fas fa-times me-1"></i> Reject</button>
                                    </td>
                                </tr>`;
                            tournTbody.innerHTML += row;
                        });
                    }
                }
            }
        }
    };
}

function approveTeam(id) {
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=approve_item", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: id, type: 'team' }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === 'success') {
                initAdminApprovals();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

function rejectTeam(id) {
    if (!confirm("Are you sure you want to reject and delete this team?")) return;
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=reject_item", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: id, type: 'team' }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === 'success') {
                initAdminApprovals();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

function approveTournament(id) {
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=approve_item", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: id, type: 'tournament' }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === 'success') {
                initAdminApprovals();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

function rejectTournament(id) {
    if (!confirm("Are you sure you want to reject and delete this tournament?")) return;
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=reject_item", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: id, type: 'tournament' }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === 'success') {
                initAdminApprovals();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

window._adminErrorFilter = 'pending';
window._adminErrorsCache = [];

function initAdminErrors(statusFilter) {
    if (statusFilter) window._adminErrorFilter = statusFilter;
    const status = window._adminErrorFilter || 'pending';
    ['pending', 'resolved', 'all'].forEach(s => {
        const b = document.getElementById(`err-filter-${s}`);
        if (b) b.classList.toggle('active', s === status);
    });

    fetch(`app/admin-api.php?action=list_errors&status=${encodeURIComponent(status)}&_t=${Date.now()}`, { cache: 'no-store' })
        .then(r => r.json())
        .then(res => {
            if (!res || res.status !== 'success') return;
            window._adminErrorsCache = res.data || [];
            if (res.counts) {
                const p = document.getElementById('err-summary-pending');
                const rv = document.getElementById('err-summary-resolved');
                const v = document.getElementById('err-summary-vault');
                if (p) p.innerText = Number(res.counts.pending || 0);
                if (rv) rv.innerText = Number(res.counts.resolved || 0);
                if (v) v.innerText = Number(res.counts.vault_recoverable || 0);
            }
            filterAdminErrorRows(document.getElementById('errors-search-input')?.value || '');
        })
        .catch(() => {});
}

function filterAdminErrorRows(rawQ = '') {
    const tbody = document.querySelector("#errors-table-tbody");
    if (!tbody) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = (window._adminErrorsCache || []).filter(err => !q
        || String(err.message || '').toLowerCase().includes(q)
        || String(err.source || '').toLowerCase().includes(q)
        || String(err.user_id || '').includes(q));
    if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="6" class="text-center text-muted py-4">No system exceptions in this view</td></tr>`;
        return;
    }
    tbody.innerHTML = rows.map(err => {
        const userId = err.user_id ? `<a href="javascript:void(0)" onclick="openUser360Modal(${Number(err.user_id)})">User #${Number(err.user_id)}</a>` : '<span class="text-muted">Anonymous</span>';
        const stackTraceContent = err.stack_trace ? `
            <button class="btn btn-sm btn-outline-secondary py-0 px-2 font-monospace" style="font-size: 11px;" onclick="toggleStackTraceView(${Number(err.id)})">
                Stack
            </button>
            <pre id="stack-${Number(err.id)}" class="d-none bg-dark text-white p-2 rounded-2 mt-2 text-start font-monospace small" style="max-height: 150px; overflow: auto; white-space: pre-wrap; font-size: 10px;">${adminEsc(err.stack_trace)}</pre>
        ` : '<span class="text-muted small">No Trace</span>';
        const isPending = String(err.status || '').toLowerCase() !== 'resolved';
        return `
            <tr>
                <td><strong>#${Number(err.id)}</strong></td>
                <td class="text-danger small fw-bold" style="max-width: 260px; word-wrap: break-word; white-space: normal;">${adminEsc(err.message)}</td>
                <td class="small text-muted font-monospace" style="max-width: 210px; word-wrap: break-word; white-space: normal;">
                    ${adminEsc(err.source || 'app')}<br>
                    <span class="badge bg-light text-dark font-monospace border">Line ${Number(err.lineno || 0)}:${Number(err.colno || 0)}</span>
                </td>
                <td>${userId}</td>
                <td class="small">
                    <span class="admin-badge ${isPending ? 'banned' : 'active'}">${adminEsc(err.status || 'pending')}</span>
                    <div class="text-muted mt-1">${adminEsc(String(err.created_at || '').slice(0, 16))}</div>
                </td>
                <td>
                    <div class="d-flex flex-wrap align-items-center gap-1">
                        ${stackTraceContent}
                        ${isPending
                            ? `<button class="btn-admin-action verify" onclick="resolveSystemError(${Number(err.id)})"><i class="fas fa-check-double me-1"></i>Resolve</button>`
                            : `<button class="btn-admin-action" onclick="reopenSystemError(${Number(err.id)})">Reopen</button>`}
                        <button class="btn-admin-action ban" onclick="deleteSystemError(${Number(err.id)})">Delete</button>
                    </div>
                </td>
            </tr>`;
    }).join('');
}

function toggleStackTraceView(id) {
    let el = document.getElementById(`stack-${id}`);
    if (el) el.classList.toggle("d-none");
}

async function resolveSystemError(id) {
    try { await adminApiPost('resolve_error', { id }); initAdminErrors(); }
    catch (e) { alert(e.message); }
}

async function reopenSystemError(id) {
    try { await adminApiPost('reopen_error', { id }); initAdminErrors(); }
    catch (e) { alert(e.message); }
}

async function deleteSystemError(id) {
    if (!confirm('Delete this error log entry?')) return;
    try { await adminApiPost('delete_error', { id }); initAdminErrors(); }
    catch (e) { alert(e.message); }
}

async function resolveAllSystemErrors() {
    if (!confirm('Mark all pending technical errors as resolved?')) return;
    try { await adminApiPost('resolve_all_errors', {}); initAdminErrors(); }
    catch (e) { alert(e.message); }
}

async function clearResolvedSystemErrors() {
    if (!confirm('Delete all resolved error logs from database?')) return;
    try { await adminApiPost('clear_resolved_errors', {}); initAdminErrors(); }
    catch (e) { alert(e.message); }
}

async function loadSystemHealthCheck() {
    const box = document.getElementById('system-health-container');
    if (!box) return;
    box.innerHTML = '<div class="text-center py-4 text-muted"><i class="fas fa-spinner fa-spin me-2"></i>Scanning database, matches &amp; server environment...</div>';
    try {
        const d = await adminApiGet('run_system_health_check');
        const env = d.environment || {};
        const cnt = d.counts || {};
        const badge = (ok, yes = 'OK', no = 'ISSUE') => ok ? `<span class="admin-badge active">${yes}</span>` : `<span class="admin-badge banned">${no}</span>`;

        box.innerHTML = `
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <div class="border rounded-3 p-3 h-100">
                        <h6 class="fw-bold mb-2"><i class="fas fa-server text-primary me-2"></i>Server &amp; Storage Diagnostics</h6>
                        <div class="small d-flex justify-content-between py-1 border-bottom"><span>PHP Version</span><strong>${adminEsc(env.php_version || '')}</strong></div>
                        <div class="small d-flex justify-content-between py-1 border-bottom"><span>PDO MySQL</span>${badge(env.pdo_mysql)}</div>
                        <div class="small d-flex justify-content-between py-1 border-bottom"><span>GD Image Library</span>${badge(env.gd_loaded)}</div>
                        <div class="small d-flex justify-content-between py-1 border-bottom"><span>WebP Compression</span>${badge(env.webp_supported, 'Enabled', 'Fallback JPEG')}</div>
                        <div class="small d-flex justify-content-between py-1 border-bottom"><span>Sessions Dir Writable</span>${badge(env.sessions_writable)}</div>
                        <div class="small d-flex justify-content-between py-1 border-bottom"><span>Uploads Dir Writable</span>${badge(env.uploads_writable)}</div>
                        <div class="small d-flex justify-content-between py-1"><span>MySQL Max Packet</span><strong>${env.max_allowed_packet_mb ?? 'N/A'} MB</strong></div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="border rounded-3 p-3 h-100">
                        <h6 class="fw-bold mb-2"><i class="fas fa-shield-virus text-danger me-2"></i>Detected Technical Glitches</h6>
                        <div class="small d-flex justify-content-between align-items-center py-1 border-bottom">
                            <span>Corrupted Match JSONs</span>
                            <div><strong>${Number(cnt.corrupted_matches || 0)}</strong> ${cnt.corrupted_matches > 0 ? `<button class="btn btn-sm btn-danger py-0 ms-2" onclick="autoRepairSystemTask('corrupted_matches')">Auto-Heal</button>` : ''}</div>
                        </div>
                        <div class="small d-flex justify-content-between align-items-center py-1 border-bottom">
                            <span>Stuck Live Matches (&gt;48h)</span>
                            <div><strong>${Number(cnt.stuck_live_matches || 0)}</strong> ${cnt.stuck_live_matches > 0 ? `<button class="btn btn-sm btn-warning py-0 ms-2" onclick="autoRepairSystemTask('stuck_matches')">Cancel Stuck</button>` : ''}</div>
                        </div>
                        <div class="small d-flex justify-content-between align-items-center py-1 border-bottom">
                            <span>Orphaned Squad / Tournament Links</span>
                            <div><strong>${Number(cnt.orphan_squad_links || 0) + Number(cnt.orphan_tournament_teams || 0) + Number(cnt.orphan_match_tournaments || 0)}</strong> ${(cnt.orphan_squad_links + cnt.orphan_tournament_teams + cnt.orphan_match_tournaments) > 0 ? `<button class="btn btn-sm btn-outline-danger py-0 ms-2" onclick="autoRepairSystemTask('orphan_links')">Clean</button>` : ''}</div>
                        </div>
                        <div class="small d-flex justify-content-between align-items-center py-1">
                            <span>Broken Legacy Cartoon Avatars in DB</span>
                            <div><strong>${Number(cnt.legacy_avatar_users || 0)}</strong> ${cnt.legacy_avatar_users > 0 ? `<button class="btn btn-sm btn-outline-primary py-0 ms-2" onclick="autoRepairSystemTask('legacy_avatars')">Reset Default</button>` : ''}</div>
                        </div>
                    </div>
                </div>
            </div>
            ${(d.corrupted_matches && d.corrupted_matches.length) ? `
                <div class="alert alert-danger py-2 px-3 small">
                    <strong>Corrupted Match Data Found:</strong>
                    ${d.corrupted_matches.map(m => `<span class="badge bg-white text-dark border me-1">${adminEsc(m.match_code)}: ${adminEsc(m.title)} (${adminEsc(m.reason)})</span>`).join('')}
                </div>` : ''}
            ${(d.stuck_live_matches && d.stuck_live_matches.length) ? `
                <div class="alert alert-warning py-2 px-3 small">
                    <strong>Stuck Live Matches (&gt;48h):</strong>
                    ${d.stuck_live_matches.map(m => `<span class="badge bg-white text-dark border me-1">${adminEsc(m.match_code)}: ${adminEsc(m.title)}</span>`).join('')}
                </div>` : ''}
        `;
    } catch (e) {
        box.innerHTML = `<div class="alert alert-danger">${adminEsc(e.message)}</div>`;
    }
}

async function autoRepairSystemTask(task) {
    const label = task === 'all' ? 'auto-heal corrupted matches, clean orphan links, and reset broken legacy avatars' : `run repair task: ${task}`;
    if (!confirm(`Are you sure you want to ${label}? (Match snapshots are backed up automatically before repair.)`)) return;
    try {
        const res = await adminApiPost('auto_repair_system_issues', { task });
        alert('Repair complete: ' + JSON.stringify(res.fixed || {}));
        loadSystemHealthCheck();
        initAdminErrors();
    } catch (e) {
        alert(e.message);
    }
}

async function loadRecoveryVault() {
    const tbody = document.getElementById('recovery-vault-tbody');
    if (!tbody) return;
    const type = document.getElementById('vault-type-filter')?.value || 'all';
    const status = document.getElementById('vault-status-filter')?.value || 'recoverable';
    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">Loading recovery vault...</td></tr>';
    try {
        const r = await fetch(`app/admin-api.php?action=list_recovery_vault&entity_type=${encodeURIComponent(type)}&status=${encodeURIComponent(status)}&_t=${Date.now()}`, { cache: 'no-store' });
        const res = await r.json();
        if (!r.ok || !res || res.status !== 'success') throw new Error((res && res.message) || 'Could not load vault.');
        const rows = res.data || [];
        if (!rows.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No snapshots found in recovery vault.</td></tr>';
            return;
        }
        tbody.innerHTML = rows.map(v => `
            <tr>
                <td><strong>#${Number(v.id)}</strong></td>
                <td><span class="badge bg-light text-dark border text-uppercase">${adminEsc(v.entity_type)}</span> ${v.entity_code ? adminCopyIdPill(v.entity_code) : `<span class="small text-muted">#${Number(v.entity_id)}</span>`}</td>
                <td><div class="fw-bold">${adminEsc(v.title || 'Untitled')}</div><div class="small text-muted">Source: ${adminEsc(v.source || 'admin')}${v.deleted_by_name ? ' · By ' + adminEsc(v.deleted_by_name) : ''}</div></td>
                <td><span class="admin-badge ${v.snapshot_kind === 'backup' ? 'upcoming' : 'banned'}">${adminEsc(v.snapshot_kind)}</span> <span class="admin-badge ${v.status === 'restored' ? 'active' : 'pending'}">${adminEsc(v.status)}</span></td>
                <td class="small text-muted">${adminEsc(String(v.created_at || '').slice(0, 16))}</td>
                <td>
                    <button type="button" class="btn-admin-action verify me-1" onclick="restoreVaultEntity(${Number(v.id)})"><i class="fas fa-rotate-left me-1"></i>Restore</button>
                    <button type="button" class="btn-admin-action ban" onclick="purgeVaultEntity(${Number(v.id)})">Purge</button>
                </td>
            </tr>
        `).join('');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="6" class="text-center text-danger py-4">${adminEsc(e.message)}</td></tr>`;
    }
}

async function restoreVaultEntity(vaultId) {
    if (!confirm('Restore this item (including full match data / team squad / tournament fixtures) back to live database?')) return;
    try {
        const res = await adminApiPost('restore_deleted_entity', { id: vaultId });
        alert(`Restored ${res.entity_type || 'record'} successfully as #${res.restored_id || ''}!`);
        loadRecoveryVault();
        initAdminErrors();
    } catch (e) {
        alert(e.message);
    }
}

async function purgeVaultEntity(vaultId) {
    if (!confirm('Permanently purge this backup snapshot? After this it cannot be restored.')) return;
    try { await adminApiPost('purge_recovery_item', { id: vaultId }); loadRecoveryVault(); }
    catch (e) { alert(e.message); }
}

function openRecoveryVaultQuick(entityType = 'all') {
    adminView("admin_errors.html", () => {
        initAdminErrors('pending');
        setTimeout(() => {
            const btn = document.getElementById('tab-btn-err-vault');
            const sel = document.getElementById('vault-type-filter');
            if (sel && entityType) sel.value = entityType;
            if (btn && window.bootstrap?.Tab) {
                bootstrap.Tab.getOrCreateInstance(btn).show();
            } else if (btn) {
                btn.click();
            }
            loadRecoveryVault();
        }, 80);
    });
}

// Full Edit/Delete Client Side Controllers

function populateEditUserFields(u) {
    if (!u) return;
    document.getElementById("edit-user-id").value = u.id;
    document.getElementById("edit-user-name").value = u.name || '';
    document.getElementById("edit-user-mobile").value = u.mobile || '';
    document.getElementById("edit-user-email").value = (!u.email || u.email === 'null' || u.email === 'undefined') ? '' : u.email;

    const roleSel = document.getElementById("edit-user-role");
    const roleVal = String(u.role || 'user').trim().toLowerCase() || 'user';
    if (roleSel) {
        if (!Array.from(roleSel.options).some(o => o.value === roleVal)) {
            roleSel.add(new Option(roleVal, roleVal));
        }
        roleSel.value = roleVal;
    }
    const stSel = document.getElementById("edit-user-status");
    if (stSel) stSel.value = (String(u.status || 'active').toLowerCase() === 'banned') ? 'banned' : 'active';

    const setVal = (id, v) => { const el = document.getElementById(id); if (el) el.value = v ?? ''; };
    const setChk = (id, v) => { const el = document.getElementById(id); if (el) el.checked = Boolean(v); };

    const resolvedAv = adminResolveUserAvatar(u.profile_image);
    const avPrev = document.getElementById("edit-user-avatar-preview");
    if (avPrev) {
        avPrev.onerror = function () { this.onerror = null; this.src = ADMIN_DEFAULT_USER_AVATAR; };
        avPrev.src = resolvedAv;
    }
    setVal("edit-user-profile-image", "");
    const avFile = document.getElementById("edit-user-avatar-file");
    if (avFile) avFile.value = "";
    const avPreset = document.getElementById("edit-user-avatar-preset");
    if (avPreset) {
        const cleanRaw = adminResolveUserAvatar(u.profile_image, "");
        const hasOpt = cleanRaw && Array.from(avPreset.options).some(o => o.value === cleanRaw);
        avPreset.value = hasOpt ? cleanRaw : "";
    }
    setChk("edit-user-clear-avatar", false);
    setChk("edit-user-clear-cover", false);

    setVal("edit-user-city", u.city || '');
    setVal("edit-user-state", u.state || '');
    setVal("edit-user-country", u.country || '');
    setVal("edit-user-cricket-role", u.cricket_role || '');
    setVal("edit-user-batting-style", u.batting_style || '');
    setVal("edit-user-bowling-style", u.bowling_style || '');
    setVal("edit-user-jersey", u.jersey_number || '');
    setVal("edit-user-dob", u.dob || '');
    setVal("edit-user-fav-shot", u.favorite_shot || '');
    setVal("edit-user-privacy-profile", (u.privacy_profile === 'private') ? 'private' : 'public');
    setVal("edit-user-privacy-stats", (u.privacy_stats === 'private') ? 'private' : 'public');
    setChk("edit-user-available", Number(u.is_available || 0) === 1);
    setVal("edit-user-bat-matches", u.bat_matches ?? 0);
    setVal("edit-user-bat-innings", u.bat_innings ?? 0);
    setVal("edit-user-bat-runs", u.bat_runs ?? 0);
    setVal("edit-user-bat-highest", u.bat_highest ?? 0);
    setVal("edit-user-bowl-wickets", u.bowl_wickets ?? 0);
    setVal("edit-user-bowl-runs", u.bowl_runs ?? 0);
    setVal("edit-user-mvp", u.mvp_points ?? 0);
    setVal("edit-user-wins", u.wins ?? 0);
}

function editUserModalOpen(id, name, mobile, email, role, status) {
    const cached = (window._adminUsersMap && window._adminUsersMap[id]) ? window._adminUsersMap[id] : {};
    populateEditUserFields({
        ...cached,
        id,
        name: name ?? cached.name ?? '',
        mobile: mobile ?? cached.mobile ?? '',
        email: email ?? cached.email ?? '',
        role: role ?? cached.role ?? 'user',
        status: status ?? cached.status ?? 'active'
    });

    bootstrap.Modal.getOrCreateInstance(document.getElementById('editUserModal')).show();

    fetch(`app/admin-api.php?action=get_user_full_overview&id=${encodeURIComponent(id)}&_t=${Date.now()}`, { cache: 'no-store' })
        .then(r => r.json())
        .then(res => {
            if (res && res.status === 'success' && res.data?.user && String(document.getElementById("edit-user-id")?.value) === String(id)) {
                const pendingImg = document.getElementById("edit-user-profile-image")?.value || '';
                const clearChecked = Boolean(document.getElementById("edit-user-clear-avatar")?.checked);
                populateEditUserFields(res.data.user);
                if (pendingImg) {
                    const hid = document.getElementById("edit-user-profile-image");
                    const prev = document.getElementById("edit-user-avatar-preview");
                    if (hid) hid.value = pendingImg;
                    if (prev) prev.src = pendingImg;
                } else if (clearChecked) {
                    resetAdminEditUserAvatarToDefault();
                }
            }
        })
        .catch(() => {});
}

function handleAdminEditUserAvatarFile(input) {
    const file = input?.files?.[0];
    if (!file) return;
    adminCompressImageFile(file, 256, (dataUrl) => {
        const hid = document.getElementById("edit-user-profile-image");
        const prev = document.getElementById("edit-user-avatar-preview");
        const chk = document.getElementById("edit-user-clear-avatar");
        const preset = document.getElementById("edit-user-avatar-preset");
        if (hid) hid.value = dataUrl;
        if (prev) prev.src = dataUrl;
        if (chk) chk.checked = false;
        if (preset) preset.value = "";
    });
}

function selectAdminEditUserAvatarPreset(val) {
    if (!val) return;
    if (val === "__default__") {
        resetAdminEditUserAvatarToDefault();
        return;
    }
    const hid = document.getElementById("edit-user-profile-image");
    const prev = document.getElementById("edit-user-avatar-preview");
    const chk = document.getElementById("edit-user-clear-avatar");
    const fileEl = document.getElementById("edit-user-avatar-file");
    if (hid) hid.value = val;
    if (prev) prev.src = val;
    if (chk) chk.checked = false;
    if (fileEl) fileEl.value = "";
}

function resetAdminEditUserAvatarToDefault() {
    const hid = document.getElementById("edit-user-profile-image");
    const prev = document.getElementById("edit-user-avatar-preview");
    const chk = document.getElementById("edit-user-clear-avatar");
    const fileEl = document.getElementById("edit-user-avatar-file");
    const preset = document.getElementById("edit-user-avatar-preset");
    if (hid) hid.value = "";
    if (prev) prev.src = ADMIN_DEFAULT_USER_AVATAR;
    if (chk) chk.checked = true;
    if (fileEl) fileEl.value = "";
    if (preset) preset.value = "__default__";
}

function submitEditUser() {
    const getVal = (id) => document.getElementById(id)?.value.trim() ?? '';
    const getChk = (id) => Boolean(document.getElementById(id)?.checked);
    const payload = {
        id: getVal("edit-user-id"),
        name: getVal("edit-user-name"),
        mobile: getVal("edit-user-mobile"),
        email: getVal("edit-user-email"),
        role: getVal("edit-user-role"),
        status: getVal("edit-user-status"),
        city: getVal("edit-user-city"),
        state: getVal("edit-user-state"),
        country: getVal("edit-user-country"),
        cricket_role: getVal("edit-user-cricket-role"),
        batting_style: getVal("edit-user-batting-style"),
        bowling_style: getVal("edit-user-bowling-style"),
        jersey_number: getVal("edit-user-jersey"),
        dob: getVal("edit-user-dob"),
        favorite_shot: getVal("edit-user-fav-shot"),
        privacy_profile: getVal("edit-user-privacy-profile") || 'public',
        privacy_stats: getVal("edit-user-privacy-stats") || 'public',
        is_available: getChk("edit-user-available") ? 1 : 0,
        bat_matches: getVal("edit-user-bat-matches"),
        bat_innings: getVal("edit-user-bat-innings"),
        bat_runs: getVal("edit-user-bat-runs"),
        bat_highest: getVal("edit-user-bat-highest"),
        bowl_wickets: getVal("edit-user-bowl-wickets"),
        bowl_runs: getVal("edit-user-bowl-runs"),
        mvp_points: getVal("edit-user-mvp"),
        wins: getVal("edit-user-wins"),
        clear_profile_image: getChk("edit-user-clear-avatar") ? 1 : 0,
        clear_cover_image: getChk("edit-user-clear-cover") ? 1 : 0
    };
    const pendingAvatar = getVal("edit-user-profile-image");
    if (pendingAvatar && !payload.clear_profile_image) {
        payload.profile_image = pendingAvatar;
    }

    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=edit_user_full", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify(payload));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                let modalEl = document.getElementById('editUserModal');
                let modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
                initAdminUsers();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

async function openUser360Modal(userId) {
    const uid = parseInt(userId || 0, 10);
    if (!uid) return;
    window._activeUser360Id = uid;
    const bodyEl = document.getElementById('user-360-body');
    const modalEl = document.getElementById('user360Modal');
    if (!bodyEl || !modalEl) return;
    bodyEl.innerHTML = '<div class="text-center py-5 text-muted"><i class="fas fa-spinner fa-spin me-2"></i>Loading complete user data...</div>';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();

    try {
        const r = await fetch(`app/admin-api.php?action=get_user_full_overview&id=${encodeURIComponent(uid)}&_t=${Date.now()}`, { cache: 'no-store' });
        const res = await r.json();
        if (!r.ok || !res || res.status !== 'success') throw new Error((res && res.message) || 'Could not load user details.');
        renderUser360ModalContent(res.data);
    } catch (e) {
        bodyEl.innerHTML = `<div class="alert alert-danger m-3">${adminEsc(e.message)}</div>`;
    }
}

async function user360Action(action, payload, confirmText = '') {
    if (confirmText && !confirm(confirmText)) return;
    try {
        await adminApiPost(action, payload);
        if (window._activeUser360Id) await openUser360Modal(window._activeUser360Id);
        if (document.getElementById('users-table-tbody')) initAdminUsers();
    } catch (e) {
        alert(e.message);
    }
}

function renderUser360ModalContent(d) {
    const bodyEl = document.getElementById('user-360-body');
    if (!bodyEl || !d || !d.user) return;
    const u = d.user;
    const matches = d.matches || [];
    const tourns = d.tournaments || [];
    const series = d.series || [];
    const teams = d.teams || [];
    const grounds = d.grounds || [];
    const bookings = d.ground_bookings || [];
    const gReviews = d.ground_reviews || [];
    const offProfiles = d.official_profiles || [];
    const offGigs = d.official_gigs || [];
    const offReviews = d.official_reviews || [];
    const posts = d.community_posts || [];
    const comments = d.community_comments || [];
    const hlComments = d.highlight_comments || [];
    const challenges = d.opponent_challenges || [];
    const dms = d.community_messages || [];

    const hasCustomAvatar = Boolean(adminResolveUserAvatar(u.profile_image, ''));
    const avatar = adminResolveUserAvatar(u.profile_image);
    const isBanned = String(u.status || '').toLowerCase() === 'banned';
    const escAttr = (v) => String(v ?? '').replace(/'/g, "\\'");

    const emptyRow = (cols, msg) => `<tr><td colspan="${cols}" class="text-center text-muted py-3">${msg}</td></tr>`;

    bodyEl.innerHTML = `
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 p-3 rounded-4 border bg-light mb-3">
            <div class="d-flex align-items-center gap-3">
                <img src="${adminEsc(avatar)}" alt="" class="rounded-circle border" style="width:64px;height:64px;object-fit:cover;" onerror="this.onerror=null;this.src='${ADMIN_DEFAULT_USER_AVATAR}';">
                <div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <h5 class="fw-bold mb-0">${adminEsc(u.name)}</h5>
                        ${adminCopyIdPill(u.cricket_id)}
                        <span class="admin-badge ${u.role === 'super_admin' ? 'banned' : (u.role === 'admin' ? 'upcoming' : 'active')}">${adminEsc(u.role)}</span>
                        <span class="admin-badge ${isBanned ? 'banned' : 'active'}">${adminEsc(u.status)}</span>
                    </div>
                    <div class="small text-muted mt-1">
                        Mobile: <strong>${adminEsc(u.mobile)}</strong>
                        ${u.email ? ` · Email: <strong>${adminEsc(u.email)}</strong>` : ''}
                        ${u.city ? ` · ${adminEsc([u.city, u.state, u.country].filter(Boolean).join(', '))}` : ''}
                    </div>
                    <div class="small text-secondary mt-1">
                        ${[u.cricket_role, u.batting_style, u.bowling_style, u.jersey_number ? `#${u.jersey_number}` : ''].filter(Boolean).map(adminEsc).join(' · ') || 'No cricket style set'}
                    </div>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="./?v=profile&id=${Number(u.id)}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary rounded-pill px-3">Public Profile</a>
                <button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" onclick="bootstrap.Modal.getInstance(document.getElementById('user360Modal'))?.hide(); editUserModalOpen(${Number(u.id)}, '${escAttr(u.name)}', '${escAttr(u.mobile)}', '${escAttr(u.email || '')}', '${escAttr(u.role)}', '${escAttr(u.status)}');">Edit Profile &amp; Stats</button>
                <button type="button" class="btn btn-sm ${isBanned ? 'btn-success' : 'btn-warning'} rounded-pill px-3" onclick="user360Action('update_user', { id: ${Number(u.id)}, status: '${isBanned ? 'active' : 'banned'}' })">${isBanned ? 'Unban User' : 'Ban User'}</button>
                ${u.role !== 'super_admin' ? `<button type="button" class="btn btn-sm btn-danger rounded-pill px-3" onclick="if(confirm('Permanently delete this user?')){adminApiPost('delete_user',{id:${Number(u.id)}}).then(()=>{bootstrap.Modal.getInstance(document.getElementById('user360Modal'))?.hide();initAdminUsers();}).catch(e=>alert(e.message));}">Delete User</button>` : ''}
            </div>
        </div>

        <ul class="nav nav-pills mb-3 gap-2 flex-wrap" role="tablist">
            <li class="nav-item"><button class="nav-link active small py-1.5 px-3 rounded-pill" data-bs-toggle="pill" data-bs-target="#u360-profile" type="button">Profile &amp; Stats</button></li>
            <li class="nav-item"><button class="nav-link small py-1.5 px-3 rounded-pill" data-bs-toggle="pill" data-bs-target="#u360-matches" type="button">Matches (${matches.length})</button></li>
            <li class="nav-item"><button class="nav-link small py-1.5 px-3 rounded-pill" data-bs-toggle="pill" data-bs-target="#u360-tourns" type="button">Tournaments &amp; Series (${tourns.length + series.length})</button></li>
            <li class="nav-item"><button class="nav-link small py-1.5 px-3 rounded-pill" data-bs-toggle="pill" data-bs-target="#u360-teams" type="button">Teams (${teams.length})</button></li>
            <li class="nav-item"><button class="nav-link small py-1.5 px-3 rounded-pill" data-bs-toggle="pill" data-bs-target="#u360-grounds" type="button">Grounds &amp; Bookings (${grounds.length + bookings.length + gReviews.length})</button></li>
            <li class="nav-item"><button class="nav-link small py-1.5 px-3 rounded-pill" data-bs-toggle="pill" data-bs-target="#u360-officials" type="button">Officials &amp; Gigs (${offProfiles.length + offGigs.length + offReviews.length})</button></li>
            <li class="nav-item"><button class="nav-link small py-1.5 px-3 rounded-pill" data-bs-toggle="pill" data-bs-target="#u360-community" type="button">Community &amp; Chat (${posts.length + comments.length + hlComments.length + challenges.length + dms.length})</button></li>
        </ul>

        <div class="tab-content">
            <!-- Profile & Stats -->
            <div class="tab-pane fade show active" id="u360-profile">
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="border rounded-3 p-3 h-100">
                            <h6 class="fw-bold mb-2">Full Profile Fields</h6>
                            <div class="small lh-lg">
                                <div><span class="text-muted">Joined:</span> ${adminEsc(u.created_at || '—')}</div>
                                <div><span class="text-muted">Location:</span> ${adminEsc([u.city, u.state, u.country].filter(Boolean).join(', ') || '—')}</div>
                                <div><span class="text-muted">DOB / Jersey / Shot:</span> ${adminEsc([u.dob || '—', u.jersey_number ? '#' + u.jersey_number : '—', u.favorite_shot || '—'].join(' · '))}</div>
                                <div><span class="text-muted">Privacy:</span> Profile = <strong>${adminEsc(u.privacy_profile || 'public')}</strong>, Stats = <strong>${adminEsc(u.privacy_stats || 'public')}</strong></div>
                                <div><span class="text-muted">Match Availability:</span> ${Number(u.is_available) ? '<span class="text-success fw-bold">Available</span>' : 'Off'} ${u.availability_days ? `(${adminEsc(u.availability_days)} · ${adminEsc(u.availability_formats || '')})` : ''}</div>
                                ${u.availability_note ? `<div><span class="text-muted">Note:</span> ${adminEsc(u.availability_note)}</div>` : ''}
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="border rounded-3 p-3 h-100">
                            <h6 class="fw-bold mb-2">Career Statistics</h6>
                            <div class="row g-2 text-center">
                                <div class="col-4"><div class="border rounded p-2"><div class="fw-bold">${Number(u.bat_matches || 0)}</div><div class="small text-muted">Matches</div></div></div>
                                <div class="col-4"><div class="border rounded p-2"><div class="fw-bold">${Number(u.bat_runs || 0)}</div><div class="small text-muted">Runs</div></div></div>
                                <div class="col-4"><div class="border rounded p-2"><div class="fw-bold">${Number(u.bat_highest || 0)}</div><div class="small text-muted">Highest</div></div></div>
                                <div class="col-4"><div class="border rounded p-2"><div class="fw-bold">${Number(u.bowl_wickets || 0)}</div><div class="small text-muted">Wickets</div></div></div>
                                <div class="col-4"><div class="border rounded p-2"><div class="fw-bold">${Number(u.mvp_points || 0)}</div><div class="small text-muted">MVP</div></div></div>
                                <div class="col-4"><div class="border rounded p-2"><div class="fw-bold">${Number(u.wins || 0)}</div><div class="small text-muted">Wins</div></div></div>
                            </div>
                            ${u.cover_image ? `<div class="mt-2 small text-muted">Cover photo uploaded <button type="button" class="btn btn-link btn-sm text-danger p-0 ms-2" onclick="user360Action('edit_user_full',{id:${Number(u.id)},name:'${escAttr(u.name)}',mobile:'${escAttr(u.mobile)}',email:'${escAttr(u.email || '')}',role:'${escAttr(u.role)}',status:'${escAttr(u.status)}',clear_cover_image:1},'Remove cover photo?')">Remove Cover</button></div>` : ''}
                            ${hasCustomAvatar ? `<div class="mt-1 small text-muted">Custom profile photo active <button type="button" class="btn btn-link btn-sm text-danger p-0 ms-2" onclick="user360Action('edit_user_full',{id:${Number(u.id)},name:'${escAttr(u.name)}',mobile:'${escAttr(u.mobile)}',email:'${escAttr(u.email || '')}',role:'${escAttr(u.role)}',status:'${escAttr(u.status)}',clear_profile_image:1},'Reset profile photo to default?')">Use Default</button></div>` : ''}
                        </div>
                    </div>
                </div>
            </div>

            <!-- Matches -->
            <div class="tab-pane fade" id="u360-matches">
                <div class="admin-table-wrapper">
                    <table class="admin-table">
                        <thead><tr><th>ID</th><th>Match &amp; Role</th><th>Venue &amp; Date</th><th>Status / Winner</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${matches.length ? matches.map(m => `
                                <tr>
                                    <td>${adminCopyIdPill(m.match_code)}</td>
                                    <td><div class="fw-bold">${adminEsc(m.title || (m.team1 + ' vs ' + m.team2))}</div><div class="small text-muted">${adminEsc(m.team1)} vs ${adminEsc(m.team2)} · <span class="text-primary fw-semibold">${adminEsc(m.user_roles)}</span></div>${m.tournament_name ? `<div class="small text-muted">🏆 ${adminEsc(m.tournament_name)}</div>` : ''}</td>
                                    <td class="small"><div>${adminEsc(m.venue || '—')}</div><div class="text-muted">${adminEsc(m.start_time || '')}</div></td>
                                    <td><span class="admin-badge ${m.status === 'completed' ? 'active' : (m.status === 'running' ? 'upcoming' : 'banned')}">${adminEsc(m.status)}</span>${m.winner ? `<div class="small text-muted mt-1">${adminEsc(m.winner)}</div>` : ''}</td>
                                    <td>
                                        <a href="./?v=scorecard&id=${Number(m.id)}" target="_blank" rel="noopener" class="btn-admin-action me-1 text-decoration-none">Open</a>
                                        <button type="button" class="btn-admin-action me-1" onclick="bootstrap.Modal.getInstance(document.getElementById('user360Modal'))?.hide(); jumpToAdminEntity('match','${escAttr(m.match_code)}')">Manage</button>
                                        ${m.status === 'running' ? `<button type="button" class="btn-admin-action ban me-1" onclick="user360Action('update_match',{id:${Number(m.id)},status:'cancelled'},'Force cancel this match?')">Cancel</button>` : ''}
                                        <button type="button" class="btn-admin-action ban" onclick="user360Action('delete_match',{id:${Number(m.id)}},'Delete this match permanently?')">Delete</button>
                                    </td>
                                </tr>
                            `).join('') : emptyRow(5, 'No matches created, scored, or umpired by this user.')}
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Tournaments & Series -->
            <div class="tab-pane fade" id="u360-tourns">
                <h6 class="fw-bold mb-2">Tournaments Created (${tourns.length})</h6>
                <div class="admin-table-wrapper mb-4">
                    <table class="admin-table">
                        <thead><tr><th>ID</th><th>Title</th><th>Teams / Matches</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${tourns.length ? tourns.map(t => `
                                <tr>
                                    <td>${adminCopyIdPill(t.tournament_code)}</td>
                                    <td class="fw-bold">${adminEsc(t.name)} <span class="badge bg-light text-dark border">${adminEsc(t.privacy || 'public')}</span></td>
                                    <td class="small">${Number(t.teams_count || 0)} teams · ${Number(t.matches_count || 0)} matches</td>
                                    <td><span class="admin-badge ${t.status}">${adminEsc(t.status)}</span></td>
                                    <td>
                                        <a href="./?v=tournament_view&id=${Number(t.id)}" target="_blank" rel="noopener" class="btn-admin-action me-1 text-decoration-none">Open</a>
                                        <button type="button" class="btn-admin-action me-1" onclick="bootstrap.Modal.getInstance(document.getElementById('user360Modal'))?.hide(); jumpToAdminEntity('tournament','${escAttr(t.tournament_code)}')">Manage</button>
                                        <button type="button" class="btn-admin-action ban" onclick="user360Action('delete_tournament',{id:${Number(t.id)}},'Delete this tournament permanently?')">Delete</button>
                                    </td>
                                </tr>
                            `).join('') : emptyRow(5, 'No tournaments created by this user.')}
                        </tbody>
                    </table>
                </div>
                <h6 class="fw-bold mb-2">Series Created (${series.length})</h6>
                <div class="admin-table-wrapper">
                    <table class="admin-table">
                        <thead><tr><th>ID</th><th>Series</th><th>Format / Overs</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${series.length ? series.map(s => `
                                <tr>
                                    <td>${adminCopyIdPill(s.series_code)}</td>
                                    <td class="fw-bold">${adminEsc(s.name)}</td>
                                    <td class="small">${adminEsc([s.team1, s.team2].filter(Boolean).join(' vs ') || s.format)} · ${Number(s.overs || 20)} ov</td>
                                    <td><span class="admin-badge ${s.status === 'active' ? 'active' : 'upcoming'}">${adminEsc(s.status)}</span></td>
                                    <td>
                                        <a href="./?v=series_view&id=${Number(s.id)}" target="_blank" rel="noopener" class="btn-admin-action me-1 text-decoration-none">Open</a>
                                        <button type="button" class="btn-admin-action me-1" onclick="bootstrap.Modal.getInstance(document.getElementById('user360Modal'))?.hide(); jumpToAdminEntity('series','${escAttr(s.series_code)}')">Manage</button>
                                        <button type="button" class="btn-admin-action ban" onclick="user360Action('delete_series',{id:${Number(s.id)}},'Delete this series?')">Delete</button>
                                    </td>
                                </tr>
                            `).join('') : emptyRow(5, 'No series created by this user.')}
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Teams -->
            <div class="tab-pane fade" id="u360-teams">
                <div class="admin-table-wrapper">
                    <table class="admin-table">
                        <thead><tr><th>ID</th><th>Team Name</th><th>Relation</th><th>Stats &amp; Status</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${teams.length ? teams.map(tm => `
                                <tr>
                                    <td>${adminCopyIdPill(tm.team_code)}</td>
                                    <td class="fw-bold">${adminEsc(tm.name)} ${tm.is_verified == 1 ? '<i class="fas fa-circle-check text-primary"></i>' : ''}</td>
                                    <td class="small">${Number(tm.is_owner) ? '<span class="badge bg-primary-subtle text-primary border">Owner</span>' : adminEsc(tm.member_role || 'Member')}</td>
                                    <td class="small">${Number(tm.matches_played || 0)}m · ${Number(tm.wins || 0)}w · <span class="admin-badge ${tm.status === 'active' ? 'active' : 'banned'}">${adminEsc(tm.status)}</span></td>
                                    <td>
                                        <button type="button" class="btn-admin-action verify me-1" onclick="user360Action('update_team',{id:${Number(tm.id)},is_verified:${tm.is_verified == 1 ? 0 : 1}})">${tm.is_verified == 1 ? 'Unverify' : 'Verify'}</button>
                                        <button type="button" class="btn-admin-action me-1" onclick="bootstrap.Modal.getInstance(document.getElementById('user360Modal'))?.hide(); jumpToAdminEntity('team','${escAttr(tm.team_code)}')">Manage</button>
                                        <button type="button" class="btn-admin-action ban" onclick="user360Action('delete_team',{id:${Number(tm.id)}},'Delete this team?')">Delete</button>
                                    </td>
                                </tr>
                            `).join('') : emptyRow(5, 'No teams owned or joined by this user.')}
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Grounds, Bookings & Reviews -->
            <div class="tab-pane fade" id="u360-grounds">
                <h6 class="fw-bold mb-2">Grounds Listed / Owned (${grounds.length})</h6>
                <div class="admin-table-wrapper mb-3">
                    <table class="admin-table">
                        <thead><tr><th>ID</th><th>Ground</th><th>City</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${grounds.length ? grounds.map(g => `
                                <tr>
                                    <td>${adminCopyIdPill(g.ground_code)}</td>
                                    <td class="fw-bold">${adminEsc(g.name)}</td>
                                    <td class="small">${adminEsc([g.area, g.city].filter(Boolean).join(', ') || '—')}</td>
                                    <td><span class="admin-badge ${g.status === 'approved' ? 'active' : 'banned'}">${adminEsc(g.status)}</span></td>
                                    <td>
                                        <button type="button" class="btn-admin-action me-1" onclick="bootstrap.Modal.getInstance(document.getElementById('user360Modal'))?.hide(); jumpToAdminEntity('venue','${escAttr(g.ground_code)}')">Manage</button>
                                        <button type="button" class="btn-admin-action ban" onclick="user360Action('delete_venue',{id:${Number(g.id)}},'Suspend/delete this ground?')">Delete</button>
                                    </td>
                                </tr>
                            `).join('') : emptyRow(5, 'No grounds listed by this user.')}
                        </tbody>
                    </table>
                </div>
                <h6 class="fw-bold mb-2">Ground Bookings (${bookings.length})</h6>
                <div class="admin-table-wrapper mb-3">
                    <table class="admin-table">
                        <thead><tr><th>Ground</th><th>Date &amp; Slot</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${bookings.length ? bookings.map(b => `
                                <tr>
                                    <td class="fw-semibold">${adminEsc(b.ground_name || 'Ground #' + b.ground_id)}</td>
                                    <td class="small">${adminEsc(b.booking_date)} · ${adminEsc(b.slot)}</td>
                                    <td><span class="admin-badge ${b.status === 'approved' ? 'active' : 'banned'}">${adminEsc(b.status)}</span></td>
                                    <td>
                                        <button type="button" class="btn-admin-action verify me-1" onclick="user360Action('update_ground_booking',{id:${Number(b.id)},status:'approved'})">Approve</button>
                                        <button type="button" class="btn-admin-action me-1" onclick="user360Action('update_ground_booking',{id:${Number(b.id)},status:'cancelled'})">Cancel</button>
                                        <button type="button" class="btn-admin-action ban" onclick="user360Action('delete_ground_booking',{id:${Number(b.id)}},'Delete booking?')">Delete</button>
                                    </td>
                                </tr>
                            `).join('') : emptyRow(4, 'No ground bookings by this user.')}
                        </tbody>
                    </table>
                </div>
                <h6 class="fw-bold mb-2">Ground Reviews (${gReviews.length})</h6>
                <div class="admin-table-wrapper">
                    <table class="admin-table">
                        <thead><tr><th>Ground</th><th>Rating</th><th>Comment</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${gReviews.length ? gReviews.map(gr => `
                                <tr>
                                    <td class="fw-semibold">${adminEsc(gr.ground_name || 'Ground #' + gr.ground_id)}</td>
                                    <td>${Number(gr.rating)} ★</td>
                                    <td class="small" style="white-space:normal;">${adminEsc(gr.comment || '—')}</td>
                                    <td><button type="button" class="btn-admin-action ban" onclick="user360Action('delete_ground_review',{id:${Number(gr.id)}},'Delete this ground review?')">Delete</button></td>
                                </tr>
                            `).join('') : emptyRow(4, 'No ground reviews by this user.')}
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Officials & Gigs -->
            <div class="tab-pane fade" id="u360-officials">
                <h6 class="fw-bold mb-2">Official Role Profiles (${offProfiles.length})</h6>
                <div class="admin-table-wrapper mb-3">
                    <table class="admin-table">
                        <thead><tr><th>ID</th><th>Role</th><th>Area / Fees</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${offProfiles.length ? offProfiles.map(op => `
                                <tr>
                                    <td>${adminCopyIdPill(op.official_code)}</td>
                                    <td class="fw-bold text-capitalize">${adminEsc(op.role)}</td>
                                    <td class="small">${adminEsc(op.service_location || '—')}</td>
                                    <td><span class="admin-badge ${op.status === 'approved' ? 'active' : 'banned'}">${adminEsc(op.status)}</span></td>
                                    <td>
                                        ${op.status !== 'approved' ? `<button type="button" class="btn-admin-action verify me-1" onclick="user360Action('update_cricket_official',{user_id:${Number(op.user_id)},role:'${escAttr(op.role)}',status:'approved'})">Approve</button>` : `<button type="button" class="btn-admin-action me-1" onclick="user360Action('update_cricket_official',{user_id:${Number(op.user_id)},role:'${escAttr(op.role)}',status:'changes_requested',review_note:'Suspended by Admin'})">Suspend</button>`}
                                        <button type="button" class="btn-admin-action ban" onclick="user360Action('delete_cricket_official',{user_id:${Number(op.user_id)},role:'${escAttr(op.role)}'},'Remove this official profile?')">Remove</button>
                                    </td>
                                </tr>
                            `).join('') : emptyRow(5, 'No official profiles registered.')}
                        </tbody>
                    </table>
                </div>
                <h6 class="fw-bold mb-2">Posted Official Gigs (${offGigs.length})</h6>
                <div class="admin-table-wrapper mb-3">
                    <table class="admin-table">
                        <thead><tr><th>Title</th><th>Role / City</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${offGigs.length ? offGigs.map(og => `
                                <tr>
                                    <td class="fw-bold">${adminEsc(og.title)}</td>
                                    <td class="small">${adminEsc(og.role)} · ${adminEsc(og.city)} (${adminEsc(og.match_date)})</td>
                                    <td><span class="admin-badge ${og.status === 'open' ? 'active' : 'banned'}">${adminEsc(og.status)}</span></td>
                                    <td>
                                        <button type="button" class="btn-admin-action me-1" onclick="user360Action('update_official_opportunity',{id:${Number(og.id)},status:'${og.status === 'open' ? 'closed' : 'open'}'})">${og.status === 'open' ? 'Close' : 'Reopen'}</button>
                                        <button type="button" class="btn-admin-action ban" onclick="user360Action('delete_official_opportunity',{id:${Number(og.id)}},'Delete this gig?')">Delete</button>
                                    </td>
                                </tr>
                            `).join('') : emptyRow(4, 'No gigs posted by this user.')}
                        </tbody>
                    </table>
                </div>
                <h6 class="fw-bold mb-2">Official Reviews (${offReviews.length})</h6>
                <div class="admin-table-wrapper">
                    <table class="admin-table">
                        <thead><tr><th>Official</th><th>Reviewer</th><th>Rating</th><th>Comment</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${offReviews.length ? offReviews.map(or => `
                                <tr>
                                    <td class="small">${adminEsc(or.official_name || '#' + or.official_user_id)}</td>
                                    <td class="small">${adminEsc(or.reviewer_display || or.reviewer_name)}</td>
                                    <td>${Number(or.rating)} ★</td>
                                    <td class="small" style="white-space:normal;">${adminEsc(or.comment || '—')}</td>
                                    <td><button type="button" class="btn-admin-action ban" onclick="user360Action('delete_official_review',{id:${Number(or.id)}},'Delete official review?')">Delete</button></td>
                                </tr>
                            `).join('') : emptyRow(5, 'No official reviews found.')}
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Community & Chat -->
            <div class="tab-pane fade" id="u360-community">
                <h6 class="fw-bold mb-2">Feed Posts &amp; Polls (${posts.length})</h6>
                <div class="admin-table-wrapper mb-3">
                    <table class="admin-table">
                        <thead><tr><th>Kind</th><th>Content</th><th>Date</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${posts.length ? posts.map(p => `
                                <tr>
                                    <td><span class="badge bg-light text-dark border">${adminEsc(p.kind)}</span></td>
                                    <td class="small" style="white-space:normal;"><strong>${adminEsc(p.title || '')}</strong> ${adminEsc(p.body)}</td>
                                    <td class="small text-muted">${adminEsc(String(p.created_at || '').slice(0, 16))}</td>
                                    <td><button type="button" class="btn-admin-action ban" onclick="user360Action('delete_community_post',{id:${Number(p.id)}},'Delete this post?')">Delete</button></td>
                                </tr>
                            `).join('') : emptyRow(4, 'No community posts.')}
                        </tbody>
                    </table>
                </div>
                <h6 class="fw-bold mb-2">Post &amp; Highlight Comments (${comments.length + hlComments.length})</h6>
                <div class="admin-table-wrapper mb-3">
                    <table class="admin-table">
                        <thead><tr><th>Type</th><th>Comment</th><th>Date</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${(comments.length || hlComments.length) ? [
                                ...comments.map(c => `<tr><td class="small">Post #${Number(c.post_id)}</td><td class="small" style="white-space:normal;">${adminEsc(c.body)}</td><td class="small text-muted">${adminEsc(String(c.created_at || '').slice(0, 16))}</td><td><button type="button" class="btn-admin-action ban" onclick="user360Action('delete_community_comment',{id:${Number(c.id)}},'Delete comment?')">Delete</button></td></tr>`),
                                ...hlComments.map(hc => `<tr><td class="small">Highlight: ${adminEsc(hc.highlight_key)}</td><td class="small" style="white-space:normal;">${adminEsc(hc.body)}</td><td class="small text-muted">${adminEsc(String(hc.created_at || '').slice(0, 16))}</td><td><button type="button" class="btn-admin-action ban" onclick="user360Action('delete_highlight_comment',{id:${Number(hc.id)}},'Delete highlight comment?')">Delete</button></td></tr>`)
                            ].join('') : emptyRow(4, 'No comments posted.')}
                        </tbody>
                    </table>
                </div>
                <h6 class="fw-bold mb-2">Opponent Challenges (${challenges.length}) &amp; Direct Messages (${dms.length})</h6>
                <div class="admin-table-wrapper">
                    <table class="admin-table">
                        <thead><tr><th>Type</th><th>Details</th><th>Date / Status</th><th>Actions</th></tr></thead>
                        <tbody>
                            ${(challenges.length || dms.length) ? [
                                ...challenges.map(ch => `<tr><td class="small fw-semibold">Challenge (${adminEsc(ch.team_name)})</td><td class="small" style="white-space:normal;">${adminEsc(ch.match_date)} · ${adminEsc(ch.overs)} · ${adminEsc([ch.ground_name, ch.city].filter(Boolean).join(', '))} ${ch.notes ? '— ' + adminEsc(ch.notes) : ''}</td><td><span class="admin-badge ${ch.status === 'open' ? 'active' : 'banned'}">${adminEsc(ch.status)}</span></td><td>${ch.status === 'open' ? `<button type="button" class="btn-admin-action me-1" onclick="user360Action('update_opponent_challenge_status',{id:${Number(ch.id)},status:'closed'})">Close</button>` : ''}<button type="button" class="btn-admin-action ban" onclick="user360Action('delete_opponent_challenge',{id:${Number(ch.id)}},'Delete challenge?')">Delete</button></td></tr>`),
                                ...dms.map(dm => `<tr><td class="small fw-semibold">DM (${adminEsc(dm.sender_name || dm.sender_id)} → ${adminEsc(dm.recipient_name || dm.recipient_id)})</td><td class="small" style="white-space:normal;">${adminEsc(dm.body)}</td><td class="small text-muted">${adminEsc(String(dm.created_at || '').slice(0, 16))}</td><td><button type="button" class="btn-admin-action ban" onclick="user360Action('delete_community_message',{id:${Number(dm.id)}},'Delete message?')">Delete</button></td></tr>`)
                            ].join('') : emptyRow(4, 'No challenges or messages.')}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    `;
}

function deleteUser(userId) {
    if (!confirm("Are you sure you want to permanently delete this user? This will revoke all platform access.")) return;
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=delete_user", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: userId }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                initAdminUsers();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

function editTeamModalOpen(id, name, captain, logo, played, wins, percentage) {
    const t = (window._adminTeamsMap && window._adminTeamsMap[id]) ? window._adminTeamsMap[id] : {};
    const setVal = (eid, val) => { const el = document.getElementById(eid); if (el) el.value = val ?? ''; };
    const cleanLogo = (logo && logo !== 'null' && logo !== 'undefined') ? logo : (t.logo || '');

    setVal("edit-team-id", id);
    setVal("edit-team-name", name ?? t.name ?? '');
    setVal("edit-team-abbr", t.abbreviation || '');
    setVal("edit-team-color", (t.color && /^#[0-9a-f]{6}$/i.test(t.color)) ? t.color : '#dc2626');
    setVal("edit-team-captain", captain ?? t.captain ?? '');
    setVal("edit-team-verified", String(Number(t.is_verified || 0) === 1 ? 1 : 0));
    setVal("edit-team-status", t.status || 'active');
    setVal("edit-team-city", t.city || '');
    setVal("edit-team-district", t.district || '');
    setVal("edit-team-home-ground", t.home_ground || '');
    setVal("edit-team-logo", cleanLogo);
    setVal("edit-team-played", played ?? t.matches_played ?? 0);
    setVal("edit-team-wins", wins ?? t.wins ?? 0);
    setVal("edit-team-losses", t.losses ?? 0);
    setVal("edit-team-draws", t.draws ?? 0);
    setVal("edit-team-percentage", percentage ?? t.win_percentage ?? 0);
    setVal("edit-team-nrr", t.nrr ?? 0);
    setVal("edit-team-description", t.description || '');

    const prev = document.getElementById("edit-team-logo-preview");
    if (prev) {
        prev.onerror = function () { this.onerror = null; this.src = "assets/images/logo.png"; };
        prev.src = adminResolveEntityLogo(cleanLogo);
    }
    const clr = document.getElementById("edit-team-clear-logo");
    if (clr) clr.checked = false;
    const fEl = document.getElementById("edit-team-logo-file");
    if (fEl) fEl.value = "";

    bootstrap.Modal.getOrCreateInstance(document.getElementById('editTeamModal')).show();
}

function handleAdminEditTeamLogoFile(input) {
    const file = input?.files?.[0];
    if (!file) return;
    adminCompressImageFile(file, 256, (dataUrl) => {
        const inp = document.getElementById("edit-team-logo");
        const prev = document.getElementById("edit-team-logo-preview");
        const clr = document.getElementById("edit-team-clear-logo");
        if (inp) inp.value = dataUrl;
        if (prev) prev.src = dataUrl;
        if (clr) clr.checked = false;
    });
}

function submitEditTeam() {
    const g = (eid) => document.getElementById(eid)?.value.trim() ?? '';
    const payload = {
        id: g("edit-team-id"),
        name: g("edit-team-name"),
        abbreviation: g("edit-team-abbr"),
        color: g("edit-team-color") || '#dc2626',
        captain: g("edit-team-captain"),
        is_verified: Number(g("edit-team-verified") || 0),
        status: g("edit-team-status") || 'active',
        city: g("edit-team-city"),
        district: g("edit-team-district"),
        home_ground: g("edit-team-home-ground"),
        logo: g("edit-team-logo"),
        clear_logo: Boolean(document.getElementById("edit-team-clear-logo")?.checked) ? 1 : 0,
        matches_played: g("edit-team-played"),
        wins: g("edit-team-wins"),
        losses: g("edit-team-losses") || 0,
        draws: g("edit-team-draws") || 0,
        win_percentage: g("edit-team-percentage"),
        nrr: g("edit-team-nrr") || 0,
        description: g("edit-team-description")
    };

    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=edit_team", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify(payload));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                bootstrap.Modal.getInstance(document.getElementById('editTeamModal'))?.hide();
                initAdminTeams();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

async function openTeam360Modal(teamId) {
    const tid = parseInt(teamId || 0, 10);
    if (!tid) return;
    window._activeTeam360Id = tid;
    const bodyEl = document.getElementById('team-360-body');
    const modalEl = document.getElementById('team360Modal');
    if (!bodyEl || !modalEl) return;
    bodyEl.innerHTML = '<div class="text-center py-5 text-muted"><i class="fas fa-spinner fa-spin me-2"></i>Loading complete team details...</div>';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
    try {
        const r = await fetch(`app/admin-api.php?action=get_team_full_overview&id=${encodeURIComponent(tid)}&_t=${Date.now()}`, { cache: 'no-store' });
        const res = await r.json();
        if (!r.ok || !res || res.status !== 'success') throw new Error((res && res.message) || 'Could not load team details.');
        renderTeam360ModalContent(res.data);
    } catch (e) {
        bodyEl.innerHTML = `<div class="alert alert-danger m-3">${adminEsc(e.message)}</div>`;
    }
}

async function team360Action(action, payload, confirmText = '') {
    if (confirmText && !confirm(confirmText)) return;
    try {
        await adminApiPost(action, payload);
        if (window._activeTeam360Id) await openTeam360Modal(window._activeTeam360Id);
        if (document.getElementById('teams-table-tbody')) initAdminTeams();
    } catch (e) {
        alert(e.message);
    }
}

function renderTeam360ModalContent(d) {
    const bodyEl = document.getElementById('team-360-body');
    if (!bodyEl || !d || !d.team) return;
    const t = d.team;
    const squad = d.squad || [];
    const reqs = d.join_requests || [];
    const matches = d.matches || [];
    const tourns = d.tournaments || [];
    const logo = adminResolveEntityLogo(t.logo);
    const escAttr = (v) => String(v ?? '').replace(/'/g, "\\'");

    bodyEl.innerHTML = `
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 p-3 rounded-4 border bg-light mb-3">
            <div class="d-flex align-items-center gap-3">
                <img src="${adminEsc(logo)}" alt="" class="rounded-circle border" style="width:64px;height:64px;object-fit:cover;" onerror="this.onerror=null;this.src='assets/images/logo.png';">
                <div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <h5 class="fw-bold mb-0">${adminEsc(t.name)}</h5>
                        ${adminCopyIdPill(t.team_code)}
                        ${t.is_verified == 1 ? '<span class="admin-badge active">Verified</span>' : '<span class="admin-badge pending">Unverified</span>'}
                        <span class="admin-badge ${t.status === 'active' ? 'active' : 'banned'}">${adminEsc(t.status || 'active')}</span>
                    </div>
                    <div class="small text-muted mt-1">
                        Captain: <b>${adminEsc(t.captain || '—')}</b>
                        ${t.owner_name ? ` · Owner: <a href="javascript:void(0)" onclick="openUser360Modal(${Number(t.owner_id)})">${adminEsc(t.owner_name)}</a>` : ''}
                        ${[t.city, t.district, t.home_ground].filter(Boolean).length ? ' · ' + adminEsc([t.city, t.district, t.home_ground].filter(Boolean).join(', ')) : ''}
                    </div>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" onclick="bootstrap.Modal.getInstance(document.getElementById('team360Modal'))?.hide(); editTeamModalOpen(${Number(t.id)}, '${escAttr(t.name)}', '${escAttr(t.captain || '')}', '${escAttr(t.logo || '')}', ${Number(t.matches_played || 0)}, ${Number(t.wins || 0)}, ${Number(t.win_percentage || 0)});">Edit Full Team</button>
                <button type="button" class="btn btn-sm ${t.is_verified == 1 ? 'btn-outline-secondary' : 'btn-primary'} rounded-pill px-3" onclick="team360Action('update_team', { id: ${Number(t.id)}, is_verified: ${t.is_verified == 1 ? 0 : 1} })">${t.is_verified == 1 ? 'Unverify' : 'Verify'}</button>
                <button type="button" class="btn btn-sm btn-danger rounded-pill px-3" onclick="if(confirm('Delete this team? (Saved to Recovery Vault)')){adminApiPost('delete_team',{id:${Number(t.id)}}).then(()=>{bootstrap.Modal.getInstance(document.getElementById('team360Modal'))?.hide();initAdminTeams();}).catch(e=>alert(e.message));}">Delete Team</button>
            </div>
        </div>

        <ul class="nav nav-pills mb-3 gap-1" role="tablist">
            <li class="nav-item"><button type="button" class="nav-link active py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#t360-squad">Squad (${squad.length}) &amp; Requests (${reqs.filter(r => r.status === 'pending').length})</button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#t360-matches">Matches (${matches.length})</button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#t360-tourns">Tournaments (${tourns.length})</button></li>
        </ul>

        <div class="tab-content">
            <div class="tab-pane fade show active" id="t360-squad">
                ${reqs.length ? `
                    <h6 class="fw-bold mb-2">Join Requests</h6>
                    <div class="admin-table-wrapper mb-3"><table class="admin-table"><thead><tr><th>Player</th><th>Role</th><th>Status</th><th>Requested</th><th>Action</th></tr></thead><tbody>
                        ${reqs.map(r => `<tr>
                            <td><div class="fw-bold">${adminEsc(r.name || ('User #' + r.player_id))}</div><div class="small text-muted">${adminEsc(r.mobile || '')}</div></td>
                            <td class="small">${adminEsc(r.cricket_role || 'Player')}</td>
                            <td><span class="admin-badge ${r.status === 'approved' ? 'active' : (r.status === 'pending' ? 'pending' : 'banned')}">${adminEsc(r.status)}</span></td>
                            <td class="small text-muted">${adminEsc(String(r.requested_at || '').slice(0, 16))}</td>
                            <td>${r.status === 'pending' ? `<button class="btn-admin-action verify me-1" onclick="team360Action('admin_team_member_action',{team_id:${Number(t.id)},request_id:${Number(r.id)},sub_action:'approve_request'})">Approve</button><button class="btn-admin-action ban" onclick="team360Action('admin_team_member_action',{team_id:${Number(t.id)},request_id:${Number(r.id)},sub_action:'reject_request'})">Reject</button>` : '—'}</td>
                        </tr>`).join('')}
                    </tbody></table></div>
                ` : ''}
                <h6 class="fw-bold mb-2">Team Squad</h6>
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>Player</th><th>Cricket Role</th><th>Badges</th><th>Squad Controls</th></tr></thead><tbody>
                    ${squad.length ? squad.map(sp => {
                        const av = adminResolveUserAvatar(sp.profile_image);
                        return `<tr>
                            <td><div class="admin-table-avatar-info"><img src="${adminEsc(av)}" alt="" onerror="this.onerror=null;this.src='${ADMIN_DEFAULT_USER_AVATAR}';"><div><div class="fw-bold">${adminEsc(sp.name || ('Player #' + sp.player_id))}</div><div class="small text-muted">${adminEsc(sp.player_code)} · ${adminEsc(sp.mobile || '')}</div></div></div></td>
                            <td class="small">${adminEsc([sp.cricket_role, sp.batting_style, sp.bowling_style].filter(Boolean).join(' · ') || 'Player')}</td>
                            <td>${sp.is_captain == 1 ? '<span class="admin-badge active me-1">Captain</span>' : ''}${sp.is_vice_captain == 1 ? '<span class="admin-badge upcoming me-1">VC</span>' : ''}${sp.is_bench == 1 ? '<span class="admin-badge pending">Bench</span>' : ''}</td>
                            <td>
                                ${sp.is_captain != 1 ? `<button class="btn-admin-action verify me-1" onclick="team360Action('admin_team_member_action',{team_id:${Number(t.id)},player_id:${Number(sp.player_id)},sub_action:'set_captain'})">Make Captain</button>` : ''}
                                <button class="btn-admin-action me-1" onclick="team360Action('admin_team_member_action',{team_id:${Number(t.id)},player_id:${Number(sp.player_id)},sub_action:'toggle_vc',value:${sp.is_vice_captain == 1 ? 0 : 1}})">${sp.is_vice_captain == 1 ? 'Unset VC' : 'Make VC'}</button>
                                <button class="btn-admin-action me-1" onclick="team360Action('admin_team_member_action',{team_id:${Number(t.id)},player_id:${Number(sp.player_id)},sub_action:'toggle_bench',value:${sp.is_bench == 1 ? 0 : 1}})">${sp.is_bench == 1 ? 'Activate' : 'Bench'}</button>
                                <button class="btn-admin-action ban" onclick="team360Action('admin_team_member_action',{team_id:${Number(t.id)},player_id:${Number(sp.player_id)},sub_action:'remove_member'},'Remove this player from squad?')">Remove</button>
                            </td>
                        </tr>`;
                    }).join('') : '<tr><td colspan="4" class="text-center text-muted py-3">No squad players found.</td></tr>'}
                </tbody></table></div>
            </div>
            <div class="tab-pane fade" id="t360-matches">
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>ID</th><th>Match</th><th>Venue</th><th>Status / Winner</th><th>Actions</th></tr></thead><tbody>
                    ${matches.length ? matches.map(m => `<tr>
                        <td>${adminCopyIdPill(m.match_code)}</td>
                        <td><div class="fw-bold">${adminEsc(m.title || (m.team1 + ' vs ' + m.team2))}</div><div class="small text-muted">${adminEsc(m.team1)} vs ${adminEsc(m.team2)}${m.tournament_name ? ' · 🏆 ' + adminEsc(m.tournament_name) : ''}</div></td>
                        <td class="small">${adminEsc(m.venue || '—')}</td>
                        <td><span class="admin-badge ${m.status === 'completed' ? 'active' : (m.status === 'running' ? 'upcoming' : 'banned')}">${adminEsc(m.status)}</span>${m.winner ? `<div class="small fw-semibold">${adminEsc(m.winner)}</div>` : ''}</td>
                        <td><a class="btn-admin-action me-1 text-decoration-none" href="./?v=scorecard&id=${Number(m.id)}" target="_blank">Scorecard</a><button class="btn-admin-action ban" onclick="team360Action('delete_match',{id:${Number(m.id)}},'Delete match? (Saved to Recovery Vault)')">Delete</button></td>
                    </tr>`).join('') : '<tr><td colspan="5" class="text-center text-muted py-3">No matches found for this team.</td></tr>'}
                </tbody></table></div>
            </div>
            <div class="tab-pane fade" id="t360-tourns">
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>ID</th><th>Tournament</th><th>Group / Points</th><th>Status</th><th>Actions</th></tr></thead><tbody>
                    ${tourns.length ? tourns.map(tr => `<tr>
                        <td>${adminCopyIdPill(tr.tournament_code)}</td>
                        <td class="fw-bold">${adminEsc(tr.name)}<div class="small text-muted fw-normal">${adminEsc(tr.format || 'League')} · ${Number(tr.overs || 20)} ov</div></td>
                        <td class="small">${adminEsc(tr.group_name || 'Group A')} · Adj Pts: <b>${Number(tr.manual_points || 0)}</b> · NRR: <b>${Number(tr.manual_nrr || 0).toFixed(2)}</b></td>
                        <td><span class="admin-badge ${tr.entry_status === 'approved' ? 'active' : 'pending'}">${adminEsc(tr.entry_status)}</span></td>
                        <td><a class="btn-admin-action me-1 text-decoration-none" href="./?v=tournament_view&id=${Number(tr.tournament_id)}" target="_blank">Open</a></td>
                    </tr>`).join('') : '<tr><td colspan="5" class="text-center text-muted py-3">Not enrolled in any tournament.</td></tr>'}
                </tbody></table></div>
            </div>
        </div>`;
}

function editMatchModalOpen(id, title, team1, team2, venue, status, winner, startTime) {
    document.getElementById("edit-match-id").value = id;
    document.getElementById("edit-match-title").value = title;
    document.getElementById("edit-match-team1").value = team1;
    document.getElementById("edit-match-team2").value = team2;
    document.getElementById("edit-match-venue").value = venue;
    document.getElementById("edit-match-status").value = status;
    document.getElementById("edit-match-winner").value = (winner === 'null' || winner === 'undefined') ? '' : winner;
    
    let formattedTime = "";
    if (startTime && startTime !== 'null' && startTime !== 'undefined') {
        let d = new Date(startTime);
        if (!isNaN(d.getTime())) {
            d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
            formattedTime = d.toISOString().slice(0, 16);
        } else {
            formattedTime = startTime.slice(0, 16);
        }
    }
    document.getElementById("edit-match-start-time").value = formattedTime;
    
    const streamInp = document.getElementById("edit-match-stream-url");
    if (streamInp) {
        const mObj = (window._adminMatchesMap && window._adminMatchesMap[id]) ? window._adminMatchesMap[id] : null;
        streamInp.value = (mObj && mObj.stream_url) ? mObj.stream_url : '';
    }

    let modal = new bootstrap.Modal(document.getElementById('editMatchModal'));
    modal.show();
}

function submitEditMatch() {
    let id = document.getElementById("edit-match-id").value;
    let title = document.getElementById("edit-match-title").value.trim();
    let team1 = document.getElementById("edit-match-team1").value.trim();
    let team2 = document.getElementById("edit-match-team2").value.trim();
    let venue = document.getElementById("edit-match-venue").value.trim();
    let status = document.getElementById("edit-match-status").value;
    let winner = document.getElementById("edit-match-winner").value.trim();
    let start_time = document.getElementById("edit-match-start-time").value;
    let stream_url = document.getElementById("edit-match-stream-url") ? document.getElementById("edit-match-stream-url").value.trim() : '';

    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=edit_match_full", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id, title, team1, team2, venue, status, winner, start_time, stream_url }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                let modalEl = document.getElementById('editMatchModal');
                let modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
                initAdminMatches();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

function deleteMatch(matchId) {
    if (!confirm("Delete this match? (A backup snapshot is automatically saved in Errors & Recovery Vault.)")) return;
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=delete_match", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: matchId }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                initAdminMatches();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

async function openMatchRepairModal(matchId) {
    const mid = parseInt(matchId || 0, 10);
    if (!mid) return;
    window._activeMatchRepairId = mid;
    const bodyEl = document.getElementById('match-repair-body');
    const modalEl = document.getElementById('matchRepairModal');
    if (!bodyEl || !modalEl) return;
    bodyEl.innerHTML = '<div class="text-center py-5 text-muted"><i class="fas fa-spinner fa-spin me-2"></i>Loading technical match diagnostics...</div>';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();

    try {
        const r = await fetch(`app/admin-api.php?action=get_match_technical_details&id=${encodeURIComponent(mid)}&_t=${Date.now()}`, { cache: 'no-store' });
        const res = await r.json();
        if (!r.ok || !res || res.status !== 'success') throw new Error((res && res.message) || 'Could not load match technical state.');
        renderMatchRepairModalContent(res.data);
    } catch (e) {
        bodyEl.innerHTML = `<div class="alert alert-danger m-3">${adminEsc(e.message)}</div>`;
    }
}

function renderMatchRepairModalContent(d) {
    const bodyEl = document.getElementById('match-repair-body');
    if (!bodyEl || !d || !d.match) return;
    const m = d.match;
    const ps = d.parsed_summary || {};
    const i1 = ps.inn1 || {};
    const i2 = ps.inn2 || {};
    const backups = d.backups || [];

    bodyEl.innerHTML = `
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 p-3 rounded-4 border bg-light mb-3">
            <div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <h5 class="fw-bold mb-0">${adminEsc(m.title || (m.team1 + ' vs ' + m.team2))}</h5>
                    ${adminCopyIdPill(m.match_code)}
                    ${d.json_valid ? '<span class="admin-badge active">JSON Valid</span>' : `<span class="admin-badge banned">JSON Glitch: ${adminEsc(d.json_error)}</span>`}
                    ${Number(m.is_finalized || 0) === 1 ? '<span class="admin-badge pending">Finalized / Locked</span>' : '<span class="admin-badge upcoming">Unlocked</span>'}
                </div>
                <div class="small text-muted mt-1">${adminEsc(m.team1)} vs ${adminEsc(m.team2)} · Venue: ${adminEsc(m.venue || '—')} · Scorer: ${adminEsc(m.scorer_name || 'Unassigned')} (#${Number(m.primary_scorer_id || 0)})</div>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="createMatchManualBackup(${Number(m.id)})"><i class="fas fa-floppy-disk me-1"></i>Save Backup Snapshot</button>
                <a class="btn btn-sm btn-outline-dark rounded-pill px-3" href="./?v=scorecard&id=${Number(m.id)}" target="_blank">Open Scorecard</a>
            </div>
        </div>

        <form onsubmit="event.preventDefault(); submitMatchTechnicalRepair(${Number(m.id)});">
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted">Match Status</label>
                    <select id="rep-match-status" class="form-select rounded-3">
                        <option value="upcoming" ${m.status === 'upcoming' ? 'selected' : ''}>Upcoming</option>
                        <option value="running" ${m.status === 'running' ? 'selected' : ''}>Running (Live)</option>
                        <option value="completed" ${m.status === 'completed' ? 'selected' : ''}>Completed</option>
                        <option value="abandoned" ${m.status === 'abandoned' ? 'selected' : ''}>Abandoned</option>
                        <option value="cancelled" ${m.status === 'cancelled' ? 'selected' : ''}>Cancelled</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted">Scoring Lock (is_finalized)</label>
                    <select id="rep-match-finalized" class="form-select rounded-3">
                        <option value="0" ${Number(m.is_finalized || 0) === 0 ? 'selected' : ''}>Unlocked (Allow Scoring/Edit)</option>
                        <option value="1" ${Number(m.is_finalized || 0) === 1 ? 'selected' : ''}>Finalized (Locked)</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted">Winner / Result</label>
                    <input type="text" id="rep-match-winner" class="form-control rounded-3" value="${adminEsc(m.winner || '')}" placeholder="Team Name / Tied">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted">Primary Scorer User ID</label>
                    <input type="number" id="rep-match-scorer-id" class="form-control rounded-3" value="${Number(m.primary_scorer_id || 0) || ''}" placeholder="User ID">
                </div>

                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted">Umpire User ID</label>
                    <input type="number" id="rep-match-umpire-id" class="form-control rounded-3" value="${Number(m.umpire_user_id || 0) || ''}" placeholder="User ID">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted">Overs Limit (noOfOvers)</label>
                    <input type="number" id="rep-match-overs" class="form-control rounded-3" min="1" value="${Number(ps.noOfOvers || 20)}">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted">Current Inning (1 or 2)</label>
                    <select id="rep-match-inning" class="form-select rounded-3">
                        <option value="1" ${Number(ps.currentInning || 1) === 1 ? 'selected' : ''}>1st Inning</option>
                        <option value="2" ${Number(ps.currentInning || 1) === 2 ? 'selected' : ''}>2nd Inning</option>
                    </select>
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="rep-match-rollback">
                        <label class="form-check-label small fw-semibold text-warning" for="rep-match-rollback">Rollback Stats if Unlocking</label>
                    </div>
                </div>

                <div class="col-12 mt-2"><div class="fw-bold small text-uppercase text-muted border-bottom pb-1">Innings Score Glitch Fix (Leave or Adjust Directly)</div></div>
                <div class="col-md-2"><label class="form-label small text-muted">Inn 1 Runs</label><input type="number" id="rep-inn1-runs" class="form-control form-control-sm" min="0" value="${Number(i1.totalRunScored || 0)}"></div>
                <div class="col-md-2"><label class="form-label small text-muted">Inn 1 Wkts</label><input type="number" id="rep-inn1-wkts" class="form-control form-control-sm" min="0" max="10" value="${Number(i1.wicketFall ?? i1.totalWicket ?? 0)}"></div>
                <div class="col-md-2"><label class="form-label small text-muted">Inn 1 Legal Balls</label><input type="number" id="rep-inn1-balls" class="form-control form-control-sm" min="0" value="${Number(i1.ballsPlayed || 0)}"></div>
                <div class="col-md-2"><label class="form-label small text-muted">Inn 2 Runs</label><input type="number" id="rep-inn2-runs" class="form-control form-control-sm" min="0" value="${Number(i2.totalRunScored || 0)}"></div>
                <div class="col-md-2"><label class="form-label small text-muted">Inn 2 Wkts</label><input type="number" id="rep-inn2-wkts" class="form-control form-control-sm" min="0" max="10" value="${Number(i2.wicketFall ?? i2.totalWicket ?? 0)}"></div>
                <div class="col-md-2"><label class="form-label small text-muted">Inn 2 Legal Balls</label><input type="number" id="rep-inn2-balls" class="form-control form-control-sm" min="0" value="${Number(i2.ballsPlayed || 0)}"></div>

                <div class="col-12">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label small fw-bold text-muted mb-0">Raw match_data JSON (Optional Expert Edit / Auto-Healed on Save)</label>
                        <div class="form-check small mb-0"><input class="form-check-input" type="checkbox" id="rep-apply-raw-json"><label class="form-check-label fw-semibold" for="rep-apply-raw-json">Apply Raw JSON Edits Below</label></div>
                    </div>
                    <textarea id="rep-raw-json" class="form-control font-monospace" rows="6" style="font-size:11px;">${adminEsc(m.match_data || '')}</textarea>
                </div>
            </div>

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
                <span class="small text-muted"><i class="fas fa-shield-halved text-success me-1"></i>A pre-repair snapshot is automatically saved before applying fixes.</span>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-light rounded-pill px-4" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-danger rounded-pill px-4"><i class="fas fa-wrench me-1"></i>Repair &amp; Save Match</button>
                </div>
            </div>
        </form>

        ${backups.length ? `
            <hr class="my-3">
            <h6 class="fw-bold mb-2"><i class="fas fa-history me-1 text-primary"></i>Saved Match Snapshots (1-Click Rollback)</h6>
            <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>Snapshot #</th><th>Kind</th><th>Source</th><th>Saved At</th><th>Action</th></tr></thead><tbody>
                ${backups.map(b => `<tr>
                    <td>#${Number(b.id)}</td>
                    <td><span class="admin-badge upcoming">${adminEsc(b.snapshot_kind)}</span></td>
                    <td class="small">${adminEsc(b.source)}</td>
                    <td class="small text-muted">${adminEsc(String(b.created_at || '').slice(0, 16))}</td>
                    <td><button type="button" class="btn-admin-action verify" onclick="restoreMatchFromRepairBackup(${Number(b.id)})">Restore Snapshot</button></td>
                </tr>`).join('')}
            </tbody></table></div>
        ` : ''}
    `;
}

async function createMatchManualBackup(matchId) {
    try {
        const res = await adminApiPost('create_match_backup', { id: matchId });
        alert(`Match backup #${res.vault_id || ''} saved to Recovery Vault!`);
        openMatchRepairModal(matchId);
    } catch (e) {
        alert(e.message);
    }
}

async function restoreMatchFromRepairBackup(vaultId) {
    if (!confirm('Restore this saved snapshot over the current match?')) return;
    try {
        await adminApiPost('restore_deleted_entity', { id: vaultId });
        alert('Match snapshot restored!');
        if (window._activeMatchRepairId) await openMatchRepairModal(window._activeMatchRepairId);
        if (document.getElementById('matches-table-tbody')) initAdminMatches();
    } catch (e) {
        alert(e.message);
    }
}

async function submitMatchTechnicalRepair(matchId) {
    const g = (eid) => document.getElementById(eid)?.value.trim() ?? '';
    const payload = {
        id: matchId,
        status: g('rep-match-status'),
        is_finalized: Number(g('rep-match-finalized') || 0),
        winner: g('rep-match-winner'),
        primary_scorer_id: g('rep-match-scorer-id'),
        umpire_user_id: g('rep-match-umpire-id'),
        noOfOvers: g('rep-match-overs'),
        currentInning: g('rep-match-inning'),
        rollback_stats: Boolean(document.getElementById('rep-match-rollback')?.checked) ? 1 : 0,
        inn1_runs: g('rep-inn1-runs'),
        inn1_wickets: g('rep-inn1-wkts'),
        inn1_balls: g('rep-inn1-balls'),
        inn2_runs: g('rep-inn2-runs'),
        inn2_wickets: g('rep-inn2-wkts'),
        inn2_balls: g('rep-inn2-balls')
    };
    if (document.getElementById('rep-apply-raw-json')?.checked) {
        payload.raw_match_data = document.getElementById('rep-raw-json')?.value ?? '';
    }
    try {
        const res = await adminApiPost('repair_match_technical', payload);
        alert(res.message || 'Match repaired cleanly!');
        await openMatchRepairModal(matchId);
        if (document.getElementById('matches-table-tbody')) initAdminMatches();
    } catch (e) {
        alert(e.message);
    }
}

function editTournamentModalOpen(id, name, teamsCount, matchesCount, status) {
    const t = (window._adminTournsMap && window._adminTournsMap[id]) ? window._adminTournsMap[id] : {};
    const setVal = (eid, v) => { const el = document.getElementById(eid); if (el) el.value = v ?? ''; };
    const setChk = (eid, v) => { const el = document.getElementById(eid); if (el) el.checked = Boolean(v); };

    setVal("edit-tourn-id", id);
    setVal("edit-tourn-name", name ?? t.name ?? '');
    setVal("edit-tourn-teams", teamsCount ?? t.teams_count ?? 8);
    setVal("edit-tourn-matches", matchesCount ?? t.matches_count ?? 0);
    setVal("edit-tourn-status", status ?? t.status ?? 'upcoming');
    setVal("edit-tourn-privacy", (String(t.privacy || 'public').toLowerCase() === 'private') ? 'private' : 'public');
    setVal("edit-tourn-format", t.format || 'League');
    setVal("edit-tourn-type", t.type || 'T20');
    setVal("edit-tourn-overs", t.overs ?? 20);
    setVal("edit-tourn-ball-type", t.ball_type || 'Leather');
    setVal("edit-tourn-city", t.city || '');
    setVal("edit-tourn-venue", t.venue || '');
    setVal("edit-tourn-start-date", t.start_date || '');
    setVal("edit-tourn-end-date", t.end_date || '');
    setVal("edit-tourn-stage", t.current_stage || 'Registration');
    setVal("edit-tourn-squad-size", t.squad_size ?? 15);
    setVal("edit-tourn-xi-count", t.playing_xi_count ?? 11);
    setVal("edit-tourn-win-pts", t.win_points ?? 2);
    setVal("edit-tourn-tie-pts", t.tie_points ?? 1);
    setVal("edit-tourn-nr-pts", t.nr_points ?? 1);
    setVal("edit-tourn-loss-pts", t.loss_points ?? 0);
    setVal("edit-tourn-tie-breaker", t.tie_breaker || 'NRR');
    setChk("edit-tourn-super-over", Number(t.super_over_enabled ?? 1) === 1);
    setChk("edit-tourn-archived", Number(t.is_archived || 0) === 1);
    setVal("edit-tourn-description", t.description || '');
    setVal("edit-tourn-logo-url", t.logo_url || '');
    setVal("edit-tourn-banner-url", t.banner_url || '');
    setChk("edit-tourn-clear-logo", false);
    setChk("edit-tourn-clear-banner", false);

    const prev = document.getElementById("edit-tourn-logo-preview");
    if (prev) {
        prev.onerror = function () { this.onerror = null; this.src = "assets/images/logo.png"; };
        prev.src = adminResolveEntityLogo(t.logo_url);
    }

    bootstrap.Modal.getOrCreateInstance(document.getElementById('editTournamentModal')).show();

    fetch(`app/admin-api.php?action=get_tournament_full_overview&id=${encodeURIComponent(id)}&_t=${Date.now()}`, { cache: 'no-store' })
        .then(r => r.json())
        .then(res => {
            if (res && res.status === 'success' && res.data?.tournament && String(document.getElementById("edit-tourn-id")?.value) === String(id)) {
                window._adminTournsMap[id] = res.data.tournament;
                const ft = res.data.tournament;
                setVal("edit-tourn-squad-size", ft.squad_size ?? 15);
                setVal("edit-tourn-xi-count", ft.playing_xi_count ?? 11);
                setVal("edit-tourn-win-pts", ft.win_points ?? 2);
                setVal("edit-tourn-tie-pts", ft.tie_points ?? 1);
                setVal("edit-tourn-nr-pts", ft.nr_points ?? 1);
                setVal("edit-tourn-loss-pts", ft.loss_points ?? 0);
                setVal("edit-tourn-tie-breaker", ft.tie_breaker || 'NRR');
                setVal("edit-tourn-description", ft.description || '');
                setChk("edit-tourn-super-over", Number(ft.super_over_enabled ?? 1) === 1);
                setChk("edit-tourn-archived", Number(ft.is_archived || 0) === 1);
            }
        })
        .catch(() => {});
}

function handleAdminEditTournMediaFile(input, kind) {
    const file = input?.files?.[0];
    if (!file) return;
    adminCompressImageFile(file, kind === 'banner' ? 720 : 256, (dataUrl) => {
        if (kind === 'banner') {
            const b = document.getElementById("edit-tourn-banner-url");
            const cb = document.getElementById("edit-tourn-clear-banner");
            if (b) b.value = dataUrl;
            if (cb) cb.checked = false;
        } else {
            const l = document.getElementById("edit-tourn-logo-url");
            const p = document.getElementById("edit-tourn-logo-preview");
            const cl = document.getElementById("edit-tourn-clear-logo");
            if (l) l.value = dataUrl;
            if (p) p.src = dataUrl;
            if (cl) cl.checked = false;
        }
    });
}

function submitEditTournament() {
    const g = (eid) => document.getElementById(eid)?.value.trim() ?? '';
    const c = (eid) => Boolean(document.getElementById(eid)?.checked) ? 1 : 0;
    const payload = {
        id: g("edit-tourn-id"),
        name: g("edit-tourn-name"),
        teams_count: g("edit-tourn-teams"),
        matches_count: g("edit-tourn-matches"),
        status: g("edit-tourn-status"),
        privacy: g("edit-tourn-privacy") || 'public',
        format: g("edit-tourn-format"),
        type: g("edit-tourn-type"),
        overs: g("edit-tourn-overs"),
        ball_type: g("edit-tourn-ball-type"),
        city: g("edit-tourn-city"),
        venue: g("edit-tourn-venue"),
        start_date: g("edit-tourn-start-date"),
        end_date: g("edit-tourn-end-date"),
        current_stage: g("edit-tourn-stage"),
        squad_size: g("edit-tourn-squad-size"),
        playing_xi_count: g("edit-tourn-xi-count"),
        win_points: g("edit-tourn-win-pts"),
        tie_points: g("edit-tourn-tie-pts"),
        nr_points: g("edit-tourn-nr-pts"),
        loss_points: g("edit-tourn-loss-pts"),
        tie_breaker: g("edit-tourn-tie-breaker"),
        super_over_enabled: c("edit-tourn-super-over"),
        is_archived: c("edit-tourn-archived"),
        description: g("edit-tourn-description"),
        logo_url: g("edit-tourn-logo-url"),
        banner_url: g("edit-tourn-banner-url"),
        clear_logo: c("edit-tourn-clear-logo"),
        clear_banner: c("edit-tourn-clear-banner")
    };

    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=edit_tournament", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify(payload));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                bootstrap.Modal.getInstance(document.getElementById('editTournamentModal'))?.hide();
                initAdminTournaments();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

function deleteTournament(tournId) {
    if (!confirm("Delete this tournament and its fixtures? (Full backup is automatically saved in Errors & Recovery Vault.)")) return;
    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=delete_tournament", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify({ id: tournId }));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                initAdminTournaments();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

async function openTournament360Modal(tournId) {
    const tid = parseInt(tournId || 0, 10);
    if (!tid) return;
    window._activeTournament360Id = tid;
    const bodyEl = document.getElementById('tournament-360-body');
    const modalEl = document.getElementById('tournament360Modal');
    if (!bodyEl || !modalEl) return;
    bodyEl.innerHTML = '<div class="text-center py-5 text-muted"><i class="fas fa-spinner fa-spin me-2"></i>Loading complete tournament details...</div>';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();

    try {
        const r = await fetch(`app/admin-api.php?action=get_tournament_full_overview&id=${encodeURIComponent(tid)}&_t=${Date.now()}`, { cache: 'no-store' });
        const res = await r.json();
        if (!r.ok || !res || res.status !== 'success') throw new Error((res && res.message) || 'Could not load tournament details.');
        renderTournament360ModalContent(res.data);
    } catch (e) {
        bodyEl.innerHTML = `<div class="alert alert-danger m-3">${adminEsc(e.message)}</div>`;
    }
}

async function tournament360Action(action, payload, confirmText = '') {
    if (confirmText && !confirm(confirmText)) return;
    try {
        await adminApiPost(action, payload);
        if (window._activeTournament360Id) await openTournament360Modal(window._activeTournament360Id);
        if (document.getElementById('tournaments-table-tbody')) initAdminTournaments();
    } catch (e) {
        alert(e.message);
    }
}

function adjustTournamentTeamPointsPrompt(tournId, teamId, curGroup, curPts, curNrr) {
    const grp = prompt('Group name (e.g. Group A):', curGroup || 'Group A');
    if (grp === null) return;
    const pts = prompt('Manual Points Adjustment (integer, e.g. +2 or -1 or 0):', String(curPts || 0));
    if (pts === null) return;
    const nrr = prompt('Manual NRR Adjustment (decimal, e.g. 0.250 or 0):', String(curNrr || 0));
    if (nrr === null) return;
    const note = prompt('Adjustment Note:', 'Admin technical adjustment') || '';
    tournament360Action('admin_tournament_team_action', {
        tournament_id: tournId,
        team_id: teamId,
        sub_action: 'update',
        group_name: grp,
        manual_points: parseInt(pts || 0, 10),
        manual_nrr: parseFloat(nrr || 0),
        adjustment_note: note
    });
}

function renderTournament360ModalContent(d) {
    const bodyEl = document.getElementById('tournament-360-body');
    if (!bodyEl || !d || !d.tournament) return;
    const t = d.tournament;
    const teams = d.teams || [];
    const matches = d.matches || [];
    const roles = d.roles || [];
    const awards = d.awards || [];
    const logo = adminResolveEntityLogo(t.logo_url);
    const escAttr = (v) => String(v ?? '').replace(/'/g, "\\'");

    bodyEl.innerHTML = `
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 p-3 rounded-4 border bg-light mb-3">
            <div class="d-flex align-items-center gap-3">
                <img src="${adminEsc(logo)}" alt="" class="rounded border" style="width:64px;height:64px;object-fit:cover;" onerror="this.onerror=null;this.src='assets/images/logo.png';">
                <div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <h5 class="fw-bold mb-0">${adminEsc(t.name)}</h5>
                        ${adminCopyIdPill(t.tournament_code)}
                        <span class="admin-badge ${t.status}">${adminEsc(t.status)}</span>
                        <span class="badge bg-secondary-subtle text-dark border">${adminEsc(t.privacy || 'public')}</span>
                    </div>
                    <div class="small text-muted mt-1">
                        ${adminEsc([t.format, t.type, t.overs ? (t.overs + ' overs') : '', t.ball_type, t.city, t.venue].filter(Boolean).join(' · '))}
                        ${t.organizer_user_name ? ` · Org: <a href="javascript:void(0)" onclick="openUser360Modal(${Number(t.created_by)})">${adminEsc(t.organizer_user_name)}</a>` : ''}
                    </div>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-sm btn-outline-primary rounded-pill px-3" href="./?v=tournament_view&id=${Number(t.id)}" target="_blank">Open Live View</a>
                <button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" onclick="bootstrap.Modal.getInstance(document.getElementById('tournament360Modal'))?.hide(); editTournamentModalOpen(${Number(t.id)}, '${escAttr(t.name)}', ${Number(t.teams_count || 8)}, ${Number(t.matches_count || 0)}, '${escAttr(t.status)}');">Edit Rules &amp; Media</button>
                <button type="button" class="btn btn-sm btn-danger rounded-pill px-3" onclick="if(confirm('Delete tournament? (Saved to Recovery Vault)')){adminApiPost('delete_tournament',{id:${Number(t.id)}}).then(()=>{bootstrap.Modal.getInstance(document.getElementById('tournament360Modal'))?.hide();initAdminTournaments();}).catch(e=>alert(e.message));}">Delete Tournament</button>
            </div>
        </div>

        <ul class="nav nav-pills mb-3 gap-1" role="tablist">
            <li class="nav-item"><button type="button" class="nav-link active py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#tr360-teams">Teams &amp; Points (${teams.length})</button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#tr360-matches">Fixtures &amp; Matches (${matches.length})</button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#tr360-roles">Roles (${roles.length}) &amp; Awards (${awards.length})</button></li>
        </ul>

        <div class="tab-content">
            <div class="tab-pane fade show active" id="tr360-teams">
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>Team</th><th>Group &amp; Lock</th><th>Manual Adjust</th><th>Status</th><th>Controls</th></tr></thead><tbody>
                    ${teams.length ? teams.map(tm => `<tr>
                        <td><div class="fw-bold"><a href="javascript:void(0)" onclick="bootstrap.Modal.getInstance(document.getElementById('tournament360Modal'))?.hide(); openTeam360Modal(${Number(tm.team_id)});">${adminEsc(tm.name || ('Team #' + tm.team_id))}</a></div><div class="small text-muted">${adminEsc(tm.team_code)} · Cap: ${adminEsc(tm.captain || '—')}</div></td>
                        <td class="small">${adminEsc(tm.group_name || 'Group A')} · ${tm.squad_locked == 1 ? '<span class="badge bg-warning-subtle text-dark">Locked</span>' : '<span class="badge bg-light text-muted">Open</span>'}</td>
                        <td class="small">Pts: <b>${Number(tm.manual_points || 0)}</b> · NRR: <b>${Number(tm.manual_nrr || 0).toFixed(2)}</b>${tm.adjustment_note ? `<div class="text-muted">${adminEsc(tm.adjustment_note)}</div>` : ''}</td>
                        <td><span class="admin-badge ${tm.status === 'approved' ? 'active' : (tm.status === 'pending' ? 'pending' : 'banned')}">${adminEsc(tm.status)}</span></td>
                        <td>
                            ${tm.status !== 'approved' ? `<button class="btn-admin-action verify me-1" onclick="tournament360Action('admin_tournament_team_action',{tournament_id:${Number(t.id)},team_id:${Number(tm.team_id)},sub_action:'approve'})">Approve</button>` : ''}
                            <button class="btn-admin-action me-1" onclick="adjustTournamentTeamPointsPrompt(${Number(t.id)}, ${Number(tm.team_id)}, '${escAttr(tm.group_name || 'Group A')}', ${Number(tm.manual_points || 0)}, ${Number(tm.manual_nrr || 0)})">Adjust Pts/Grp</button>
                            <button class="btn-admin-action me-1" onclick="tournament360Action('admin_tournament_team_action',{tournament_id:${Number(t.id)},team_id:${Number(tm.team_id)},sub_action:'update',squad_locked:${tm.squad_locked == 1 ? 0 : 1}})">${tm.squad_locked == 1 ? 'Unlock' : 'Lock'}</button>
                            <button class="btn-admin-action ban" onclick="tournament360Action('admin_tournament_team_action',{tournament_id:${Number(t.id)},team_id:${Number(tm.team_id)},sub_action:'remove'},'Remove team from tournament?')">Remove</button>
                        </td>
                    </tr>`).join('') : '<tr><td colspan="5" class="text-center text-muted py-3">No teams enrolled yet.</td></tr>'}
                </tbody></table></div>
            </div>
            <div class="tab-pane fade" id="tr360-matches">
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>ID</th><th>Fixture &amp; Stage</th><th>Venue / Date</th><th>Status / Winner</th><th>Actions</th></tr></thead><tbody>
                    ${matches.length ? matches.map(m => `<tr>
                        <td>${adminCopyIdPill(m.match_code)}</td>
                        <td><div class="fw-bold">${adminEsc(m.team1)} vs ${adminEsc(m.team2)}</div><div class="small text-muted">${adminEsc([m.stage, m.round_name, m.group_name].filter(Boolean).join(' · '))}${m.scorer_name ? ' · Scorer: ' + adminEsc(m.scorer_name) : ''}</div></td>
                        <td class="small">${adminEsc(m.venue || '—')}<div class="text-muted">${adminEsc(m.start_time || '')}</div></td>
                        <td><span class="admin-badge ${m.status === 'completed' ? 'active' : (m.status === 'running' ? 'upcoming' : 'banned')}">${adminEsc(m.status)}</span>${m.winner ? `<div class="small fw-semibold">${adminEsc(m.winner)}</div>` : ''}</td>
                        <td>
                            <button class="btn-admin-action verify me-1" onclick="bootstrap.Modal.getInstance(document.getElementById('tournament360Modal'))?.hide(); loadAdminMatches(); setTimeout(()=>openMatchRepairModal(${Number(m.id)}),350);">Repair</button>
                            <a class="btn-admin-action me-1 text-decoration-none" href="./?v=scorecard&id=${Number(m.id)}" target="_blank">Score</a>
                            <button class="btn-admin-action ban" onclick="tournament360Action('delete_match',{id:${Number(m.id)}},'Delete fixture? (Saved to Recovery Vault)')">Delete</button>
                        </td>
                    </tr>`).join('') : '<tr><td colspan="5" class="text-center text-muted py-3">No fixtures scheduled yet.</td></tr>'}
                </tbody></table></div>
            </div>
            <div class="tab-pane fade" id="tr360-roles">
                <div class="row g-3">
                    <div class="col-md-6">
                        <h6 class="fw-bold">Assigned Roles &amp; Scorers</h6>
                        <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>User</th><th>Roles</th></tr></thead><tbody>
                            ${roles.length ? roles.map(r => `<tr><td><div class="fw-bold">${adminEsc(r.name || ('User #' + r.user_id))}</div><div class="small text-muted">${adminEsc(r.mobile || '')}</div></td><td><span class="badge bg-light text-dark border">${adminEsc(r.roles || 'scorer')}</span></td></tr>`).join('') : '<tr><td colspan="2" class="text-center text-muted py-3">No custom roles assigned.</td></tr>'}
                        </tbody></table></div>
                    </div>
                    <div class="col-md-6">
                        <h6 class="fw-bold">Awards</h6>
                        <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>Award</th><th>Winner</th></tr></thead><tbody>
                            ${awards.length ? awards.map(a => `<tr><td class="fw-bold">${adminEsc(a.award_name)}</td><td>${adminEsc(a.winner_name || '—')} <span class="small text-muted">${adminEsc(a.winner_team || '')}</span></td></tr>`).join('') : '<tr><td colspan="2" class="text-center text-muted py-3">No awards recorded.</td></tr>'}
                        </tbody></table></div>
                    </div>
                </div>
            </div>
        </div>`;
}

function editVenueModalOpen(id) {
    const v = (window._adminVenuesMap && window._adminVenuesMap[id]) ? window._adminVenuesMap[id] : {};
    const statusMap = { active: 'approved' };
    const statusVal = statusMap[v.status] || (['approved', 'pending', 'hidden', 'suspended'].includes(v.status) ? v.status : 'approved');

    document.getElementById("edit-venue-id").value = id;
    document.getElementById("edit-venue-name-input").value = v.name || '';
    document.getElementById("edit-venue-status-input").value = statusVal;
    const vPhotoInp = document.getElementById("edit-venue-photo-input");
    const vPhotoPrev = document.getElementById("edit-venue-photo-preview");
    const vPhotoClr = document.getElementById("edit-venue-clear-photo");
    const vPhotoFile = document.getElementById("edit-venue-photo-file");
    if (vPhotoInp) vPhotoInp.value = v.photo || '';
    if (vPhotoPrev) {
        vPhotoPrev.onerror = function () { this.onerror = null; this.src = "assets/images/logo.png"; };
        vPhotoPrev.src = adminResolveEntityLogo(v.photo);
    }
    if (vPhotoClr) vPhotoClr.checked = false;
    if (vPhotoFile) vPhotoFile.value = "";
    document.getElementById("edit-venue-area-input").value = v.area || '';
    document.getElementById("edit-venue-city-input").value = v.city || 'Nagpur';
    document.getElementById("edit-venue-address-input").value = v.address || '';

    const pitchSel = document.getElementById("edit-venue-pitch-input");
    const targetPitch = String(v.pitch_type || 'Turf').trim() || 'Turf';
    let pOpt = Array.from(pitchSel.options).find(o => o.value.toLowerCase() === targetPitch.toLowerCase());
    if (!pOpt) { pOpt = new Option(targetPitch, targetPitch); pitchSel.add(pOpt); }
    pitchSel.value = pOpt.value;

    document.getElementById("edit-venue-size-input").value = v.ground_size || '';
    document.getElementById("edit-venue-fee-hour").value = v.fee_per_hour ?? '';
    document.getElementById("edit-venue-fee-match").value = v.fee_per_match ?? '';
    document.getElementById("edit-venue-fee-day").value = v.fee_per_day ?? '';
    document.getElementById("edit-venue-facilities-input").value = v.facilities || '';
    document.getElementById("edit-venue-services-input").value = v.services || '';
    document.getElementById("edit-venue-availability-input").value = v.availability || '';
    document.getElementById("edit-venue-contact-name").value = v.contact_name || '';
    document.getElementById("edit-venue-contact-phone").value = v.contact_phone || v.contact_details || '';
    document.getElementById("edit-venue-map-link").value = v.map_link || '';
    document.getElementById("edit-venue-lat").value = v.latitude ?? '';
    document.getElementById("edit-venue-lng").value = v.longitude ?? '';
    document.getElementById("edit-venue-desc-input").value = v.description || '';

    const ownerSel = document.getElementById("edit-venue-owner-input");
    const curOwnerId = Number(v.owner_user_id || 0);
    ownerSel.length = 1;
    if (curOwnerId > 0 && v.listed_by_name) {
        ownerSel.add(new Option(v.listed_by_name, String(curOwnerId)));
        ownerSel.value = String(curOwnerId);
    } else {
        ownerSel.value = '';
    }
    fetch("app/admin-api.php?action=list_venue_owners&_t=" + Date.now())
        .then(r => r.json())
        .then(res => {
            if (!res || res.status !== 'success' || !Array.isArray(res.data)) return;
            ownerSel.length = 1;
            res.data.forEach(u => {
                const lbl = `${u.name}${u.city ? ` (${u.city})` : ''}${['admin', 'super_admin'].includes(u.role) ? ' · Admin' : ''}`;
                ownerSel.add(new Option(lbl, String(u.id)));
            });
            ownerSel.value = curOwnerId > 0 ? String(curOwnerId) : '';
        })
        .catch(() => {});

    let modal = new bootstrap.Modal(document.getElementById('editVenueModal'));
    modal.show();
}

function handleAdminEditVenuePhotoFile(input) {
    const file = input?.files?.[0];
    if (!file) return;
    adminCompressImageFile(file, 720, (dataUrl) => {
        const inp = document.getElementById("edit-venue-photo-input");
        const prev = document.getElementById("edit-venue-photo-preview");
        const clr = document.getElementById("edit-venue-clear-photo");
        if (inp) inp.value = dataUrl;
        if (prev) prev.src = dataUrl;
        if (clr) clr.checked = false;
    });
}

function submitEditVenue() {
    const payload = {
        id: document.getElementById("edit-venue-id").value,
        name: document.getElementById("edit-venue-name-input").value.trim(),
        status: document.getElementById("edit-venue-status-input").value,
        photo: document.getElementById("edit-venue-photo-input")?.value.trim() || '',
        clear_photo: Boolean(document.getElementById("edit-venue-clear-photo")?.checked) ? 1 : 0,
        area: document.getElementById("edit-venue-area-input").value.trim(),
        city: document.getElementById("edit-venue-city-input").value.trim(),
        address: document.getElementById("edit-venue-address-input").value.trim(),
        pitch_type: document.getElementById("edit-venue-pitch-input").value,
        ground_size: document.getElementById("edit-venue-size-input").value.trim(),
        fee_per_hour: document.getElementById("edit-venue-fee-hour").value.trim(),
        fee_per_match: document.getElementById("edit-venue-fee-match").value.trim(),
        fee_per_day: document.getElementById("edit-venue-fee-day").value.trim(),
        facilities: document.getElementById("edit-venue-facilities-input").value.trim(),
        services: document.getElementById("edit-venue-services-input").value.trim(),
        availability: document.getElementById("edit-venue-availability-input").value.trim(),
        owner_user_id: document.getElementById("edit-venue-owner-input").value,
        contact_name: document.getElementById("edit-venue-contact-name").value.trim(),
        contact_phone: document.getElementById("edit-venue-contact-phone").value.trim(),
        map_link: document.getElementById("edit-venue-map-link").value.trim(),
        latitude: document.getElementById("edit-venue-lat").value.trim(),
        longitude: document.getElementById("edit-venue-lng").value.trim(),
        description: document.getElementById("edit-venue-desc-input").value.trim()
    };

    let xhr = new XMLHttpRequest();
    xhr.open("POST", "app/admin-api.php?action=edit_venue", true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.send(JSON.stringify(payload));
    xhr.onreadystatechange = function() {
        if (xhr.readyState == 4 && xhr.status == 200) {
            let res = JSON.parse(xhr.responseText);
            if (res.status === "success") {
                let modalEl = document.getElementById('editVenueModal');
                let modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
                initAdminVenues();
            } else {
                alert("Error: " + res.message);
            }
        }
    };
}

/* ── Global Unified ID Search in Super Admin Topbar ── */
(function initAdminGlobalSearch() {
    let timer = null;
    const typeLabels = {
        user: ['User', '#EFF6FF', '#1D4ED8'],
        team: ['Team', '#ECFDF5', '#047857'],
        match: ['Match', '#FFF7ED', '#C2410C'],
        tournament: ['Tournament', '#F5F3FF', '#6D28D9'],
        series: ['Series', '#FEF3C7', '#B45309'],
        venue: ['Venue', '#FEF2F2', '#B91C1C']
    };

    window.jumpToAdminEntity = (type, uniqueId) => {
        const dd = document.getElementById('admin-global-search-dropdown');
        if (dd) dd.classList.add('d-none');
        window._adminPendingFilter = uniqueId || '';
        if (type === 'user') loadAdminUsers();
        else if (type === 'team') loadAdminTeams();
        else if (type === 'match') loadAdminMatches();
        else if (type === 'tournament') loadAdminTournaments();
        else if (type === 'series') loadAdminSeries();
        else if (type === 'venue') loadAdminVenues();
    };

    document.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && e.key === '/') {
            const inp = document.getElementById('admin-global-search-input');
            if (inp) { e.preventDefault(); inp.focus(); inp.select(); }
        }
    });

    document.addEventListener('input', e => {
        const inp = e.target;
        if (!inp || inp.id !== 'admin-global-search-input') return;
        const dd = document.getElementById('admin-global-search-dropdown');
        if (!dd) return;
        const q = inp.value.trim();
        clearTimeout(timer);
        if (!q) {
            dd.classList.add('d-none');
            dd.innerHTML = '';
            return;
        }
        timer = setTimeout(async () => {
            dd.classList.remove('d-none');
            dd.innerHTML = '<div class="p-3 small text-muted text-center"><i class="fas fa-spinner fa-spin me-1"></i> Searching IDs...</div>';
            try {
                const r = await fetch(`app/admin-api.php?action=global_search&q=${encodeURIComponent(q)}&_t=${Date.now()}`, { cache: 'no-store' });
                const j = await r.json();
                const rows = (j && j.status === 'success' && Array.isArray(j.data)) ? j.data : [];
                if (!rows.length) {
                    dd.innerHTML = '<div class="p-3 small text-muted text-center">No entity matched that ID or name.</div>';
                    return;
                }
                dd.innerHTML = rows.map(row => {
                    const [lbl, bg, clr] = typeLabels[row.type] || ['ID', '#F1F5F9', '#0F172A'];
                    return `<button type="button" onclick="jumpToAdminEntity('${adminEsc(row.type)}','${adminEsc(row.unique_id)}')" style="width:100%;display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 14px;border:0;border-bottom:1px solid #F1F5F9;background:#fff;text-align:left;cursor:pointer;">
                        <div style="min-width:0;flex:1;">
                            <div style="font-size:13px;font-weight:700;color:#0F172A;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${adminEsc(row.title)}</div>
                            <div style="font-size:11px;color:#64748B;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${adminEsc(row.subtitle || '')}</div>
                        </div>
                        <div style="display:flex;align-items:center;gap:6px;flex-shrink:0;">
                            <span style="padding:2px 7px;border-radius:999px;background:${bg};color:${clr};font-size:10px;font-weight:800;">${lbl}</span>
                            <span style="padding:2px 8px;border-radius:999px;background:#F1F5F9;border:1px solid #CBD5E1;font-family:monospace;font-size:11px;font-weight:800;color:#0F172A;">${adminEsc(row.unique_id)}</span>
                        </div>
                    </button>`;
                }).join('');
            } catch (err) {
                dd.innerHTML = '<div class="p-3 small text-danger text-center">Search unavailable.</div>';
            }
        }, 200);
    });

    document.addEventListener('click', e => {
        const dd = document.getElementById('admin-global-search-dropdown');
        if (dd && !e.target.closest('.admin-search-wrapper')) dd.classList.add('d-none');
    });
})();

/* ── Shared Admin API Helpers & Ecosystem Moderation Controllers ── */
async function adminApiGet(action) {
    const r = await fetch(`app/admin-api.php?action=${encodeURIComponent(action)}&_t=${Date.now()}`, { cache: 'no-store' });
    const res = await r.json();
    if (!r.ok || !res || res.status !== 'success') throw new Error((res && res.message) || 'Request failed.');
    return res.data || [];
}

async function adminApiPost(action, payload = {}) {
    const r = await fetch(`app/admin-api.php?action=${encodeURIComponent(action)}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    const res = await r.json();
    if (!r.ok || !res || res.status !== 'success') throw new Error((res && res.message) || 'Request failed.');
    return res;
}

// ── Ground Bookings & Ground Reviews (under Venues) ──
async function loadAdminGroundBookings() {
    const tbody = document.getElementById('admin-ground-bookings-tbody');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Loading bookings...</td></tr>';
    try {
        window._adminGroundBookingsCache = await adminApiGet('list_ground_bookings');
        renderAdminGroundBookings(document.getElementById('venues-search-input')?.value || '');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="6" class="text-center text-danger py-3">${adminEsc(e.message)}</td></tr>`;
    }
}

function renderAdminGroundBookings(rawQ = '') {
    const tbody = document.getElementById('admin-ground-bookings-tbody');
    if (!tbody) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = (window._adminGroundBookingsCache || []).filter(b => {
        if (!q) return true;
        return String(b.ground_name || '').toLowerCase().includes(q)
            || String(b.user_name || '').toLowerCase().includes(q)
            || String(b.ground_code || '').toLowerCase().includes(q)
            || String(b.user_code || '').toLowerCase().includes(q)
            || String(b.team_name || '').toLowerCase().includes(q);
    });
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No ground bookings found.</td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(b => `
        <tr>
            <td><div class="fw-bold">${adminEsc(b.ground_name || 'Ground #' + b.ground_id)}</div><div class="mt-1">${adminCopyIdPill(b.ground_code)}</div></td>
            <td><div class="fw-semibold">${adminEsc(b.user_name || 'User #' + b.user_id)}</div><div class="mt-1">${adminCopyIdPill(b.user_code)}</div></td>
            <td><div>${adminEsc(b.booking_date)}</div><div class="small text-muted">${adminEsc(b.slot)} · ${adminEsc(b.rate_type)}${b.estimated_fee != null ? ` (₹${b.estimated_fee})` : ''}</div></td>
            <td><div>${adminEsc(b.team_name || '—')}</div><div class="small text-muted">${adminEsc(b.contact_phone || '')}</div></td>
            <td><span class="admin-badge ${b.status === 'approved' ? 'active' : (b.status === 'pending' ? 'upcoming' : 'banned')}">${adminEsc(b.status)}</span></td>
            <td>
                <button class="btn-admin-action verify me-1" onclick="updateAdminGroundBooking(${Number(b.id)}, 'approved')">Approve</button>
                <button class="btn-admin-action me-1" onclick="updateAdminGroundBooking(${Number(b.id)}, 'cancelled')">Cancel</button>
                <button class="btn-admin-action ban" onclick="deleteAdminGroundBooking(${Number(b.id)})">Delete</button>
            </td>
        </tr>
    `).join('');
}

async function updateAdminGroundBooking(id, status) {
    try { await adminApiPost('update_ground_booking', { id, status }); loadAdminGroundBookings(); }
    catch (e) { alert(e.message); }
}

async function deleteAdminGroundBooking(id) {
    if (!confirm('Delete this booking record?')) return;
    try { await adminApiPost('delete_ground_booking', { id }); loadAdminGroundBookings(); }
    catch (e) { alert(e.message); }
}

async function loadAdminGroundReviews() {
    const tbody = document.getElementById('admin-ground-reviews-tbody');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Loading reviews...</td></tr>';
    try {
        window._adminGroundReviewsCache = await adminApiGet('list_ground_reviews');
        renderAdminGroundReviews(document.getElementById('venues-search-input')?.value || '');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="6" class="text-center text-danger py-3">${adminEsc(e.message)}</td></tr>`;
    }
}

function renderAdminGroundReviews(rawQ = '') {
    const tbody = document.getElementById('admin-ground-reviews-tbody');
    if (!tbody) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = (window._adminGroundReviewsCache || []).filter(r => {
        if (!q) return true;
        return String(r.ground_name || '').toLowerCase().includes(q)
            || String(r.user_name || '').toLowerCase().includes(q)
            || String(r.comment || '').toLowerCase().includes(q)
            || String(r.ground_code || '').toLowerCase().includes(q);
    });
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No ground reviews found.</td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(r => `
        <tr>
            <td><div class="fw-bold">${adminEsc(r.ground_name || 'Ground #' + r.ground_id)}</div><div class="mt-1">${adminCopyIdPill(r.ground_code)}</div></td>
            <td><div>${adminEsc(r.user_name || 'User #' + r.user_id)}</div><div class="mt-1">${adminCopyIdPill(r.user_code)}</div></td>
            <td><span class="badge bg-warning-subtle text-dark border">${Number(r.rating)} ★</span>${Number(r.photo_count) > 0 ? `<div class="small text-muted">${Number(r.photo_count)} photo(s)</div>` : ''}</td>
            <td style="max-width:260px;white-space:normal;">${adminEsc(r.comment || '—')}</td>
            <td class="small text-muted">${adminEsc(String(r.created_at || '').slice(0, 16))}</td>
            <td><button class="btn-admin-action ban" onclick="deleteAdminGroundReview(${Number(r.id)})">Delete</button></td>
        </tr>
    `).join('');
}

async function deleteAdminGroundReview(id) {
    if (!confirm('Delete this ground review?')) return;
    try { await adminApiPost('delete_ground_review', { id }); loadAdminGroundReviews(); }
    catch (e) { alert(e.message); }
}

// ── Series Hub Management ──
async function initAdminSeries() {
    try {
        window._adminSeriesCache = await adminApiGet('list_series');
        window._adminSeriesMap = {};
        window._adminSeriesCache.forEach(s => { window._adminSeriesMap[s.id] = s; });
        const inp = document.getElementById('series-search-input');
        if (inp && window._adminPendingFilter) {
            inp.value = window._adminPendingFilter;
            window._adminPendingFilter = null;
        }
        filterAdminSeries(inp ? inp.value : '');
    } catch (e) {
        const tbody = document.getElementById('series-table-tbody');
        if (tbody) tbody.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4">${adminEsc(e.message)}</td></tr>`;
    }
}

function filterAdminSeries(rawQ = '') {
    const tbody = document.getElementById('series-table-tbody');
    if (!tbody) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const list = (window._adminSeriesCache || []).filter(s => {
        if (!q) return true;
        return String(s.series_code || '').toLowerCase().includes(q)
            || String(s.name || '').toLowerCase().includes(q)
            || String(s.team1 || '').toLowerCase().includes(q)
            || String(s.team2 || '').toLowerCase().includes(q)
            || String(s.city || '').toLowerCase().includes(q)
            || String(s.creator_name || '').toLowerCase().includes(q);
    });
    if (!list.length) {
        tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">No matching series found.</td></tr>';
        return;
    }
    tbody.innerHTML = list.map(s => `
        <tr>
            <td>${adminCopyIdPill(s.series_code || adminFormatCode('CD-SR', s.id, 4))}</td>
            <td><div class="fw-bold">${adminEsc(s.name)}</div>${s.creator_name ? `<div class="small text-muted">By: ${adminEsc(s.creator_name)} (${adminEsc(s.creator_code || '')})</div>` : ''}</td>
            <td><div>${adminEsc([s.team1, s.team2].filter(Boolean).join(' vs ') || 'Open Series')}</div><div class="small text-muted">${adminEsc(s.format || '')} · ${Number(s.overs || 20)} ov</div></td>
            <td>${adminEsc([s.venue, s.city].filter(Boolean).join(', ') || '—')}</td>
            <td>${Number(s.linked_matches || 0)} / ${Number(s.total_matches || 0)}</td>
            <td><span class="badge bg-light text-dark border me-1">${adminEsc(s.visibility || 'public')}</span><span class="admin-badge ${s.status === 'active' ? 'active' : 'upcoming'}">${adminEsc(s.status || 'active')}</span></td>
            <td>
                <button class="btn-admin-action verify me-1" onclick="openSeries360Modal(${Number(s.id)})">View All</button>
                <a class="btn-admin-action me-1 text-decoration-none" href="./?v=series_view&id=${Number(s.id)}" target="_blank" rel="noopener">Open</a>
                <button class="btn-admin-action me-1" onclick="editSeriesModalOpen(${Number(s.id)})">Edit</button>
                <button class="btn-admin-action ban" onclick="deleteAdminSeries(${Number(s.id)})">Delete</button>
            </td>
        </tr>
    `).join('');
}

function editSeriesModalOpen(id) {
    const s = (window._adminSeriesMap && window._adminSeriesMap[id]) ? window._adminSeriesMap[id] : {};
    document.getElementById('edit-series-id').value = id;
    document.getElementById('edit-series-name').value = s.name || '';
    document.getElementById('edit-series-team1').value = s.team1 || '';
    document.getElementById('edit-series-team2').value = s.team2 || '';
    document.getElementById('edit-series-total').value = s.total_matches || 3;
    document.getElementById('edit-series-overs').value = s.overs || 20;
    document.getElementById('edit-series-format').value = s.format || 'Bilateral';
    document.getElementById('edit-series-city').value = s.city || '';
    document.getElementById('edit-series-venue').value = s.venue || '';
    document.getElementById('edit-series-visibility').value = (s.visibility === 'private') ? 'private' : 'public';
    document.getElementById('edit-series-status').value = ['active', 'completed', 'cancelled', 'archived'].includes(s.status) ? s.status : 'active';
    new bootstrap.Modal(document.getElementById('editSeriesModal')).show();
}

async function submitEditSeries() {
    const payload = {
        id: document.getElementById('edit-series-id').value,
        name: document.getElementById('edit-series-name').value.trim(),
        team1: document.getElementById('edit-series-team1').value.trim(),
        team2: document.getElementById('edit-series-team2').value.trim(),
        total_matches: document.getElementById('edit-series-total').value,
        overs: document.getElementById('edit-series-overs').value,
        format: document.getElementById('edit-series-format').value.trim(),
        city: document.getElementById('edit-series-city').value.trim(),
        venue: document.getElementById('edit-series-venue').value.trim(),
        visibility: document.getElementById('edit-series-visibility').value,
        status: document.getElementById('edit-series-status').value
    };
    try {
        await adminApiPost('edit_series', payload);
        bootstrap.Modal.getInstance(document.getElementById('editSeriesModal'))?.hide();
        initAdminSeries();
    } catch (e) { alert(e.message); }
}

async function deleteAdminSeries(id) {
    if (!confirm('Delete this series? Linked matches will remain intact as standalone matches.')) return;
    try { await adminApiPost('delete_series', { id }); initAdminSeries(); }
    catch (e) { alert(e.message); }
}

// ── Community, Highlights, Opponent Challenges & Chat Moderation ──
function initAdminCommunity() {
    loadAdminCommunityPosts();
}

function filterAdminCommunity(rawQ = '') {
    renderAdminCommunityPosts(rawQ);
    renderAdminCommunityComments(rawQ);
    renderAdminHighlightComments(rawQ);
    renderAdminOpponentChallenges(rawQ);
    renderAdminCommunityMessages(rawQ);
}

async function loadAdminCommunityPosts() {
    const tbody = document.getElementById('admin-comm-posts-tbody');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Loading posts...</td></tr>';
    try {
        window._adminCommPostsCache = await adminApiGet('list_community_posts');
        renderAdminCommunityPosts(document.getElementById('community-search-input')?.value || '');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="6" class="text-center text-danger py-3">${adminEsc(e.message)}</td></tr>`;
    }
}

function renderAdminCommunityPosts(rawQ = '') {
    const tbody = document.getElementById('admin-comm-posts-tbody');
    if (!tbody || !window._adminCommPostsCache) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = window._adminCommPostsCache.filter(p => !q
        || String(p.author_name || '').toLowerCase().includes(q)
        || String(p.author_code || '').toLowerCase().includes(q)
        || String(p.title || '').toLowerCase().includes(q)
        || String(p.body || '').toLowerCase().includes(q)
        || String(p.city || '').toLowerCase().includes(q));
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No community posts found.</td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(p => `
        <tr>
            <td><div class="fw-bold">${adminEsc(p.author_name || 'User #' + p.user_id)}</div><div class="mt-1">${adminCopyIdPill(p.author_code)}</div></td>
            <td><span class="badge bg-light text-dark border">${adminEsc(p.kind)}</span>${p.city ? `<div class="small text-muted">${adminEsc(p.city)}</div>` : ''}</td>
            <td style="max-width:300px;white-space:normal;">${p.title ? `<div class="fw-bold">${adminEsc(p.title)}</div>` : ''}<div class="small text-muted">${adminEsc(String(p.body || '').slice(0, 180))}</div></td>
            <td class="small">${Number(p.like_count || 0)} likes · ${Number(p.comment_count || 0)} comments</td>
            <td class="small text-muted">${adminEsc(String(p.created_at || '').slice(0, 16))}</td>
            <td><button class="btn-admin-action ban" onclick="deleteAdminCommunityPost(${Number(p.id)})">Delete</button></td>
        </tr>
    `).join('');
}

async function deleteAdminCommunityPost(id) {
    if (!confirm('Delete this community post and all its comments?')) return;
    try { await adminApiPost('delete_community_post', { id }); loadAdminCommunityPosts(); }
    catch (e) { alert(e.message); }
}

async function loadAdminCommunityComments() {
    const tbody = document.getElementById('admin-comm-comments-tbody');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-3">Loading comments...</td></tr>';
    try {
        window._adminCommCommentsCache = await adminApiGet('list_community_comments');
        renderAdminCommunityComments(document.getElementById('community-search-input')?.value || '');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="5" class="text-center text-danger py-3">${adminEsc(e.message)}</td></tr>`;
    }
}

function renderAdminCommunityComments(rawQ = '') {
    const tbody = document.getElementById('admin-comm-comments-tbody');
    if (!tbody || !window._adminCommCommentsCache) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = window._adminCommCommentsCache.filter(c => !q
        || String(c.author_name || '').toLowerCase().includes(q)
        || String(c.author_code || '').toLowerCase().includes(q)
        || String(c.body || '').toLowerCase().includes(q)
        || String(c.post_title || '').toLowerCase().includes(q));
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No post comments found.</td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(c => `
        <tr>
            <td><div class="fw-bold">${adminEsc(c.author_name || 'User #' + c.user_id)}</div><div class="mt-1">${adminCopyIdPill(c.author_code)}</div></td>
            <td class="small">Post #${Number(c.post_id)}${c.post_title ? ` · ${adminEsc(c.post_title)}` : ''}</td>
            <td style="max-width:300px;white-space:normal;">${adminEsc(c.body)}</td>
            <td class="small text-muted">${adminEsc(String(c.created_at || '').slice(0, 16))}</td>
            <td><button class="btn-admin-action ban" onclick="deleteAdminCommunityComment(${Number(c.id)})">Delete</button></td>
        </tr>
    `).join('');
}

async function deleteAdminCommunityComment(id) {
    if (!confirm('Delete this comment?')) return;
    try { await adminApiPost('delete_community_comment', { id }); loadAdminCommunityComments(); }
    catch (e) { alert(e.message); }
}

async function loadAdminHighlightComments() {
    const tbody = document.getElementById('admin-comm-hl-tbody');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-3">Loading highlight comments...</td></tr>';
    try {
        window._adminHlCommentsCache = await adminApiGet('list_highlight_comments');
        renderAdminHighlightComments(document.getElementById('community-search-input')?.value || '');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="5" class="text-center text-danger py-3">${adminEsc(e.message)}</td></tr>`;
    }
}

function renderAdminHighlightComments(rawQ = '') {
    const tbody = document.getElementById('admin-comm-hl-tbody');
    if (!tbody || !window._adminHlCommentsCache) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = window._adminHlCommentsCache.filter(h => !q
        || String(h.author_name || '').toLowerCase().includes(q)
        || String(h.author_code || '').toLowerCase().includes(q)
        || String(h.highlight_key || '').toLowerCase().includes(q)
        || String(h.body || '').toLowerCase().includes(q));
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No highlight comments found.</td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(h => `
        <tr>
            <td><div class="fw-bold">${adminEsc(h.author_name || 'User #' + h.user_id)}</div><div class="mt-1">${adminCopyIdPill(h.author_code)}</div></td>
            <td><code>${adminEsc(h.highlight_key)}</code></td>
            <td style="max-width:300px;white-space:normal;">${adminEsc(h.body)}</td>
            <td class="small text-muted">${adminEsc(String(h.created_at || '').slice(0, 16))}</td>
            <td><button class="btn-admin-action ban" onclick="deleteAdminHighlightComment(${Number(h.id)})">Delete</button></td>
        </tr>
    `).join('');
}

async function deleteAdminHighlightComment(id) {
    if (!confirm('Delete this highlight comment?')) return;
    try { await adminApiPost('delete_highlight_comment', { id }); loadAdminHighlightComments(); }
    catch (e) { alert(e.message); }
}

async function loadAdminOpponentChallenges() {
    const tbody = document.getElementById('admin-comm-opp-tbody');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-3">Loading challenges...</td></tr>';
    try {
        window._adminOppCache = await adminApiGet('list_opponent_challenges');
        renderAdminOpponentChallenges(document.getElementById('community-search-input')?.value || '');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="5" class="text-center text-danger py-3">${adminEsc(e.message)}</td></tr>`;
    }
}

function renderAdminOpponentChallenges(rawQ = '') {
    const tbody = document.getElementById('admin-comm-opp-tbody');
    if (!tbody || !window._adminOppCache) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = window._adminOppCache.filter(c => !q
        || String(c.host_name || '').toLowerCase().includes(q)
        || String(c.host_code || '').toLowerCase().includes(q)
        || String(c.team_name || '').toLowerCase().includes(q)
        || String(c.city || '').toLowerCase().includes(q)
        || String(c.notes || '').toLowerCase().includes(q));
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No opponent challenges found.</td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(c => `
        <tr>
            <td><div class="fw-bold">${adminEsc(c.team_name || 'Team')}</div><div class="small text-muted">${adminEsc(c.host_name || '')}</div><div class="mt-1">${adminCopyIdPill(c.host_code)}</div></td>
            <td><div>${adminEsc(c.match_date)} · ${adminEsc(c.time_slot)}</div><div class="small text-muted">${adminEsc([c.ground_name, c.city].filter(Boolean).join(', '))}</div></td>
            <td style="max-width:240px;white-space:normal;"><div>${adminEsc(c.overs)} · ${adminEsc(c.ball_type)}</div><div class="small text-muted">${adminEsc(c.notes || '')}</div></td>
            <td><span class="admin-badge ${c.status === 'open' ? 'active' : (c.status === 'matched' ? 'upcoming' : 'banned')}">${adminEsc(c.status)}</span></td>
            <td>
                ${c.status === 'open' ? `<button class="btn-admin-action me-1" onclick="updateAdminOpponentChallenge(${Number(c.id)}, 'closed')">Close</button>` : ''}
                <button class="btn-admin-action ban" onclick="deleteAdminOpponentChallenge(${Number(c.id)})">Delete</button>
            </td>
        </tr>
    `).join('');
}

async function updateAdminOpponentChallenge(id, status) {
    try { await adminApiPost('update_opponent_challenge_status', { id, status }); loadAdminOpponentChallenges(); }
    catch (e) { alert(e.message); }
}

async function deleteAdminOpponentChallenge(id) {
    if (!confirm('Delete this opponent challenge?')) return;
    try { await adminApiPost('delete_opponent_challenge', { id }); loadAdminOpponentChallenges(); }
    catch (e) { alert(e.message); }
}

async function loadAdminCommunityMessages() {
    const tbody = document.getElementById('admin-comm-dm-tbody');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-3">Loading messages...</td></tr>';
    try {
        window._adminDmCache = await adminApiGet('list_community_messages');
        renderAdminCommunityMessages(document.getElementById('community-search-input')?.value || '');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="5" class="text-center text-danger py-3">${adminEsc(e.message)}</td></tr>`;
    }
}

function renderAdminCommunityMessages(rawQ = '') {
    const tbody = document.getElementById('admin-comm-dm-tbody');
    if (!tbody || !window._adminDmCache) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = window._adminDmCache.filter(m => !q
        || String(m.sender_name || '').toLowerCase().includes(q)
        || String(m.recipient_name || '').toLowerCase().includes(q)
        || String(m.sender_code || '').toLowerCase().includes(q)
        || String(m.recipient_code || '').toLowerCase().includes(q)
        || String(m.body || '').toLowerCase().includes(q));
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No direct messages found.</td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(m => `
        <tr>
            <td><div class="fw-semibold">${adminEsc(m.sender_name || 'User #' + m.sender_id)}</div><div class="mt-1">${adminCopyIdPill(m.sender_code)}</div></td>
            <td><div class="fw-semibold">${adminEsc(m.recipient_name || 'User #' + m.recipient_id)}</div><div class="mt-1">${adminCopyIdPill(m.recipient_code)}</div></td>
            <td style="max-width:300px;white-space:normal;">${adminEsc(m.body)}</td>
            <td class="small text-muted">${adminEsc(String(m.created_at || '').slice(0, 16))}</td>
            <td><button class="btn-admin-action ban" onclick="deleteAdminCommunityMessage(${Number(m.id)})">Delete</button></td>
        </tr>
    `).join('');
}

async function deleteAdminCommunityMessage(id) {
    if (!confirm('Delete this direct message?')) return;
    try { await adminApiPost('delete_community_message', { id }); loadAdminCommunityMessages(); }
    catch (e) { alert(e.message); }
}

// ── Cricket Officials, Opportunities (Gigs) & Reviews Moderation ──
function initAdminOfficials() {
    loadAdminOfficialsDirectory();
}

function filterAdminOfficials(rawQ = '') {
    renderAdminOfficialsDirectory(rawQ);
    renderAdminOfficialGigs(rawQ);
    renderAdminOfficialReviews(rawQ);
}

async function loadAdminOfficialsDirectory() {
    const tbody = document.getElementById('admin-officials-dir-tbody');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-3">Loading officials...</td></tr>';
    try {
        window._adminOfficialsCache = await adminApiGet('list_cricket_officials');
        renderAdminOfficialsDirectory(document.getElementById('officials-search-input')?.value || '');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="5" class="text-center text-danger py-3">${adminEsc(e.message)}</td></tr>`;
    }
}

function renderAdminOfficialsDirectory(rawQ = '') {
    const tbody = document.getElementById('admin-officials-dir-tbody');
    if (!tbody || !window._adminOfficialsCache) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = window._adminOfficialsCache.filter(o => !q
        || String(o.name || '').toLowerCase().includes(q)
        || String(o.official_code || '').toLowerCase().includes(q)
        || String(o.cricket_id || '').toLowerCase().includes(q)
        || String(o.role || '').toLowerCase().includes(q)
        || String(o.service_location || '').toLowerCase().includes(q));
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No official profiles found.</td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(o => {
        const rates = [
            o.fees_per_match != null ? `₹${o.fees_per_match}/match` : '',
            o.fees_per_day != null ? `₹${o.fees_per_day}/day` : '',
            (!o.fees_per_match && !o.fees_per_day && o.fees) ? o.fees : ''
        ].filter(Boolean).join(' · ');
        const isAppr = o.status === 'approved';
        const roleEsc = adminEsc(o.role);
        return `
            <tr>
                <td><div class="fw-bold">${adminEsc(o.name)}</div><div class="mt-1 d-flex gap-1 flex-wrap">${adminCopyIdPill(o.official_code)}${adminCopyIdPill(o.cricket_id, 'background:#EFF6FF;border-color:#BFDBFE;color:#1D4ED8;')}</div></td>
                <td><span class="badge bg-light text-dark border text-capitalize">${roleEsc}</span></td>
                <td><div>${adminEsc(o.service_location || '—')}</div><div class="small text-success fw-semibold">${adminEsc(rates || o.availability || '')}</div></td>
                <td><span class="admin-badge ${isAppr ? 'active' : (o.status === 'pending' ? 'upcoming' : 'banned')}">${adminEsc(o.status)}</span></td>
                <td>
                    ${!isAppr ? `<button class="btn-admin-action verify me-1" onclick="updateAdminOfficial(${Number(o.user_id)}, '${roleEsc}', 'approved')">Approve</button>` : `<button class="btn-admin-action me-1" onclick="updateAdminOfficial(${Number(o.user_id)}, '${roleEsc}', 'changes_requested')">Suspend</button>`}
                    <button class="btn-admin-action ban" onclick="deleteAdminOfficial(${Number(o.user_id)}, '${roleEsc}')">Remove</button>
                </td>
            </tr>`;
    }).join('');
}

async function updateAdminOfficial(user_id, role, status) {
    let review_note = '';
    if (status === 'changes_requested') {
        review_note = prompt('Optional reason / note for suspending this official profile:', 'Suspended by Admin') ?? '';
    }
    try { await adminApiPost('update_cricket_official', { user_id, role, status, review_note }); loadAdminOfficialsDirectory(); }
    catch (e) { alert(e.message); }
}

async function deleteAdminOfficial(user_id, role) {
    if (!confirm(`Remove ${role} profile for this user?`)) return;
    try { await adminApiPost('delete_cricket_official', { user_id, role }); loadAdminOfficialsDirectory(); }
    catch (e) { alert(e.message); }
}

async function loadAdminOfficialGigs() {
    const tbody = document.getElementById('admin-officials-gigs-tbody');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Loading gigs...</td></tr>';
    try {
        window._adminOfficialGigsCache = await adminApiGet('list_official_opportunities');
        renderAdminOfficialGigs(document.getElementById('officials-search-input')?.value || '');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="6" class="text-center text-danger py-3">${adminEsc(e.message)}</td></tr>`;
    }
}

function renderAdminOfficialGigs(rawQ = '') {
    const tbody = document.getElementById('admin-officials-gigs-tbody');
    if (!tbody || !window._adminOfficialGigsCache) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = window._adminOfficialGigsCache.filter(g => !q
        || String(g.title || '').toLowerCase().includes(q)
        || String(g.poster_name || '').toLowerCase().includes(q)
        || String(g.poster_code || '').toLowerCase().includes(q)
        || String(g.city || '').toLowerCase().includes(q)
        || String(g.role || '').toLowerCase().includes(q));
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No official gigs found.</td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(g => `
        <tr>
            <td><div class="fw-bold">${adminEsc(g.title)}</div><div class="small text-muted">By: ${adminEsc(g.poster_name || 'User #' + g.posted_by)} (${adminEsc(g.poster_code || '')})</div></td>
            <td><span class="badge bg-light text-dark border text-capitalize">${adminEsc(g.role)}</span></td>
            <td><div>${adminEsc(g.city)}${g.ground_name ? ` · ${adminEsc(g.ground_name)}` : ''}</div><div class="small text-muted">${adminEsc(g.match_date)} ${adminEsc(g.match_time || '')}</div></td>
            <td class="small">${Number(g.app_count || 0)} apps${g.fee_amount != null ? ` · ₹${g.fee_amount}/${adminEsc(g.fee_unit)}` : ''}</td>
            <td><span class="admin-badge ${g.status === 'open' ? 'active' : 'banned'}">${adminEsc(g.status)}</span></td>
            <td>
                <button class="btn-admin-action me-1" onclick="updateAdminOfficialGig(${Number(g.id)}, '${g.status === 'open' ? 'closed' : 'open'}')">${g.status === 'open' ? 'Close' : 'Reopen'}</button>
                <button class="btn-admin-action ban" onclick="deleteAdminOfficialGig(${Number(g.id)})">Delete</button>
            </td>
        </tr>
    `).join('');
}

async function updateAdminOfficialGig(id, status) {
    try { await adminApiPost('update_official_opportunity', { id, status }); loadAdminOfficialGigs(); }
    catch (e) { alert(e.message); }
}

async function deleteAdminOfficialGig(id) {
    if (!confirm('Delete this official opportunity gig?')) return;
    try { await adminApiPost('delete_official_opportunity', { id }); loadAdminOfficialGigs(); }
    catch (e) { alert(e.message); }
}

async function loadAdminOfficialReviews() {
    const tbody = document.getElementById('admin-officials-rev-tbody');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Loading official reviews...</td></tr>';
    try {
        window._adminOfficialReviewsCache = await adminApiGet('list_official_reviews');
        renderAdminOfficialReviews(document.getElementById('officials-search-input')?.value || '');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="6" class="text-center text-danger py-3">${adminEsc(e.message)}</td></tr>`;
    }
}

function renderAdminOfficialReviews(rawQ = '') {
    const tbody = document.getElementById('admin-officials-rev-tbody');
    if (!tbody || !window._adminOfficialReviewsCache) return;
    const q = String(rawQ || '').trim().toLowerCase();
    const rows = window._adminOfficialReviewsCache.filter(r => !q
        || String(r.official_name || '').toLowerCase().includes(q)
        || String(r.reviewer_display || r.reviewer_name || '').toLowerCase().includes(q)
        || String(r.comment || '').toLowerCase().includes(q)
        || String(r.official_code || '').toLowerCase().includes(q));
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No official reviews found.</td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(r => `
        <tr>
            <td><div class="fw-bold">${adminEsc(r.official_name || 'User #' + r.official_user_id)}</div><div class="mt-1">${adminCopyIdPill(r.official_code)}</div></td>
            <td><div>${adminEsc(r.reviewer_display || r.reviewer_name || 'User #' + r.reviewer_user_id)}</div><div class="mt-1">${adminCopyIdPill(r.reviewer_code)}</div></td>
            <td><span class="badge bg-warning-subtle text-dark border">${Number(r.rating)} ★</span></td>
            <td style="max-width:260px;white-space:normal;">${adminEsc(r.comment || '—')}</td>
            <td class="small text-muted">${adminEsc(String(r.created_at || '').slice(0, 16))}</td>
            <td><button class="btn-admin-action ban" onclick="deleteAdminOfficialReview(${Number(r.id)})">Delete</button></td>
        </tr>
    `).join('');
}

async function deleteAdminOfficialReview(id) {
    if (!confirm('Delete this official review?')) return;
    try { await adminApiPost('delete_official_review', { id }); loadAdminOfficialReviews(); }
    catch (e) { alert(e.message); }
}

// ── Match 360° Complete Minor-Details Inspector ──
async function openMatch360Modal(matchId) {
    const mid = parseInt(matchId || 0, 10);
    if (!mid) return;
    window._activeMatch360Id = mid;
    const bodyEl = document.getElementById('match-360-body');
    const modalEl = document.getElementById('match360Modal');
    if (!bodyEl || !modalEl) return;
    bodyEl.innerHTML = '<div class="text-center py-5 text-muted"><i class="fas fa-spinner fa-spin me-2"></i>Loading complete match minor details...</div>';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
    try {
        const r = await fetch(`app/admin-api.php?action=get_match_full_overview&id=${encodeURIComponent(mid)}&_t=${Date.now()}`, { cache: 'no-store' });
        const res = await r.json();
        if (!r.ok || !res || res.status !== 'success') throw new Error((res && res.message) || 'Could not load match details.');
        renderMatch360ModalContent(res.data);
    } catch (e) {
        bodyEl.innerHTML = `<div class="alert alert-danger m-3">${adminEsc(e.message)}</div>`;
    }
}

function renderMatch360ModalContent(d) {
    const bodyEl = document.getElementById('match-360-body');
    if (!bodyEl || !d || !d.match) return;
    const m = d.match;
    const p = d.parsed || {};
    const sb = Array.isArray(p.teamScoreboard) ? p.teamScoreboard : [];
    const lineups = Array.isArray(p.teamLineUp) ? p.teamLineUp : [[], []];
    const fow = Array.isArray(p.fallOfWickets) ? p.fallOfWickets : [];
    const balls = Array.isArray(p.ballHistory) ? p.ballHistory : (Array.isArray(p.recentBalls) ? p.recentBalls : []);
    const hlComments = d.highlight_comments || [];
    const backups = d.backups || [];
    const reports = d.reports || [];
    const escAttr = (v) => String(v ?? '').replace(/'/g, "\\'");

    const fmtToss = () => {
        if (!p.toss) return '—';
        if (typeof p.toss === 'string') return p.toss;
        return [p.toss.wonBy ? `${p.toss.wonBy} won toss` : '', p.toss.decision ? `opted to ${p.toss.decision}` : ''].filter(Boolean).join(' · ') || '—';
    };

    const renderSquadList = (idx, label) => {
        const arr = Array.isArray(lineups[idx]) ? lineups[idx] : [];
        return `
            <div class="col-md-6">
                <h6 class="fw-bold mb-2">${adminEsc(label)} (${arr.length} Players)</h6>
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>Player</th><th>Bat (R/B/4s/6s)</th><th>Bowl (O/R/W)</th><th>Status</th></tr></thead><tbody>
                    ${arr.length ? arr.map(pl => {
                        const bBalls = Number(pl.ballBowled || 0);
                        const bOvers = `${Math.floor(bBalls / 6)}.${bBalls % 6}`;
                        const pid = Number(pl.player_id || 0);
                        return `<tr>
                            <td>${pid > 0 ? `<a href="javascript:void(0)" class="fw-bold" onclick="bootstrap.Modal.getInstance(document.getElementById('match360Modal'))?.hide(); openUser360Modal(${pid});">${adminEsc(pl.name || pl.playerName || 'Player')}</a>` : `<strong>${adminEsc(pl.name || pl.playerName || 'Player')}</strong>`}${pl.isCaptain ? ' <span class="badge bg-warning-subtle text-dark">C</span>' : ''}${pl.isWicketKeeper ? ' <span class="badge bg-info-subtle text-dark">WK</span>' : ''}</td>
                            <td class="small">${Number(pl.runScored || 0)} (${Number(pl.ballFaced || 0)}) · ${Number(pl.fourHitted || 0)}×4 · ${Number(pl.sixHitted || 0)}×6</td>
                            <td class="small">${bOvers} · ${Number(pl.runGiven || 0)} · <b>${Number(pl.wicketTaken || 0)}w</b></td>
                            <td class="small text-muted">${adminEsc(pl.outReason || pl.status || '—')}</td>
                        </tr>`;
                    }).join('') : '<tr><td colspan="4" class="text-center text-muted py-3">Lineup empty</td></tr>'}
                </tbody></table></div>
            </div>`;
    };

    const renderInnSummary = (idx, label) => {
        const inn = sb[idx] || {};
        const r = Number(inn.totalRunScored || 0);
        const w = Number(inn.wicketFall ?? inn.totalWicket ?? 0);
        const b = Number(inn.ballsPlayed || 0);
        const ov = inn.overs || `${Math.floor(b / 6)}.${b % 6}`;
        const ext = inn.extras || {};
        const extStr = `Wd: ${Number(ext.wide || inn.wides || 0)}, NB: ${Number(ext.noball || inn.noBalls || 0)}, B: ${Number(ext.bye || inn.byes || 0)}, LB: ${Number(ext.legbye || inn.legByes || 0)}`;
        return `
            <div class="col-md-6">
                <div class="border rounded-3 p-3 h-100">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <strong>Inning ${idx + 1}: ${adminEsc(label)}</strong>
                        <span class="fs-5 fw-bold text-primary">${r}/${w} <span class="small text-muted">(${adminEsc(String(ov))} ov)</span></span>
                    </div>
                    <div class="small text-muted">Extras: ${adminEsc(extStr)}</div>
                </div>
            </div>`;
    };

    bodyEl.innerHTML = `
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 p-3 rounded-4 border bg-light mb-3">
            <div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <h5 class="fw-bold mb-0">${adminEsc(m.title || (m.team1 + ' vs ' + m.team2))}</h5>
                    ${adminCopyIdPill(m.match_code)}
                    <span class="admin-badge ${m.status === 'completed' ? 'active' : (m.status === 'running' ? 'upcoming' : 'banned')}">${adminEsc(m.status)}</span>
                    ${Number(m.is_finalized || 0) === 1 ? '<span class="admin-badge pending">Finalized/Locked</span>' : '<span class="admin-badge upcoming">Unlocked</span>'}
                    ${d.json_valid ? '<span class="admin-badge active">JSON Valid</span>' : `<span class="admin-badge banned">JSON Glitch: ${adminEsc(d.json_error)}</span>`}
                </div>
                <div class="small text-muted mt-1">
                    ${adminEsc(m.team1)} vs ${adminEsc(m.team2)} · Venue: ${adminEsc(m.venue || m.ground_name || '—')}
                    ${m.winner ? ` · Winner: <b>${adminEsc(m.winner)}</b>` : ''}
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-sm btn-outline-primary rounded-pill px-3" href="./?v=scorecard&id=${Number(m.id)}" target="_blank">Scorecard</a>
                <button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-3" onclick="bootstrap.Modal.getInstance(document.getElementById('match360Modal'))?.hide(); openMatchRepairModal(${Number(m.id)});"><i class="fas fa-wrench me-1"></i>Repair / Unlock</button>
                <button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" onclick="bootstrap.Modal.getInstance(document.getElementById('match360Modal'))?.hide(); editMatchModalOpen(${Number(m.id)}, '${escAttr(m.title || '')}', '${escAttr(m.team1 || '')}', '${escAttr(m.team2 || '')}', '${escAttr(m.venue || '')}', '${escAttr(m.status)}', '${escAttr(m.winner || '')}', '${escAttr(m.start_time || '')}');">Edit</button>
                <button type="button" class="btn btn-sm btn-danger rounded-pill px-3" onclick="if(confirm('Delete this match? (Saved to Recovery Vault)')){adminApiPost('delete_match',{id:${Number(m.id)}}).then(()=>{bootstrap.Modal.getInstance(document.getElementById('match360Modal'))?.hide();initAdminMatches();}).catch(e=>alert(e.message));}">Delete</button>
            </div>
        </div>

        <ul class="nav nav-pills mb-3 gap-1" role="tablist">
            <li class="nav-item"><button type="button" class="nav-link active py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#m360-overview">Minor Specs &amp; Officials</button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#m360-squads">Scorecard &amp; Playing XI</button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#m360-balls">Balls (${balls.length}) &amp; Comments (${hlComments.length})</button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#m360-backups">Backups (${backups.length}) &amp; Reports (${reports.length})</button></li>
        </ul>

        <div class="tab-content">
            <div class="tab-pane fade show active" id="m360-overview">
                <div class="row g-3 mb-3">
                    ${renderInnSummary(0, (p.teams && p.teams[0]) || m.team1)}
                    ${renderInnSummary(1, (p.teams && p.teams[1]) || m.team2)}
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="border rounded-3 p-3 h-100 small">
                            <h6 class="fw-bold mb-2">Technical &amp; Format Specs</h6>
                            <div><strong>UUID:</strong> <span class="font-monospace">${adminEsc(m.match_uuid || '—')}</span></div>
                            <div><strong>Overs / Current Inning:</strong> ${Number(p.noOfOvers || 20)} overs · Inning ${Number(p.currentInning || 1)}</div>
                            <div><strong>Ball &amp; Pitch Type:</strong> ${adminEsc([p.ballType || p.ball_type, p.pitchType || p.pitch_type].filter(Boolean).join(' · ') || '—')}</div>
                            <div><strong>Toss:</strong> ${adminEsc(fmtToss())}</div>
                            <div><strong>Verdict:</strong> ${adminEsc(p.verdict || m.winner || '—')}</div>
                            <div><strong>Tournament Stage:</strong> ${adminEsc([m.stage, m.round_name, m.group_name].filter(Boolean).join(' · ') || 'Standalone Match')}</div>
                            <div><strong>Start Time / Updated:</strong> ${adminEsc(m.start_time || '—')} / ${adminEsc(String(m.updated_at || '').slice(0, 16))}</div>
                            <div><strong>Stream URL:</strong> ${m.stream_url ? `<a href="${adminEsc(m.stream_url)}" target="_blank">${adminEsc(m.stream_url)}</a>` : 'None'}</div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="border rounded-3 p-3 h-100 small">
                            <h6 class="fw-bold mb-2">Linked Officials, Ground &amp; Competitions</h6>
                            <div><strong>Organizer:</strong> ${m.created_by ? `<a href="javascript:void(0)" onclick="bootstrap.Modal.getInstance(document.getElementById('match360Modal'))?.hide(); loadAdminUsers(); setTimeout(()=>openUser360Modal(${Number(m.created_by)}),350);">${adminEsc(m.organizer_name || ('User #' + m.created_by))} (${adminEsc(m.organizer_code)})</a>` : 'Guest'}</div>
                            <div><strong>Primary Scorer:</strong> ${m.primary_scorer_id ? `<a href="javascript:void(0)" onclick="bootstrap.Modal.getInstance(document.getElementById('match360Modal'))?.hide(); loadAdminUsers(); setTimeout(()=>openUser360Modal(${Number(m.primary_scorer_id)}),350);">${adminEsc(m.scorer_name || ('User #' + m.primary_scorer_id))} (${adminEsc(m.scorer_code)})</a>` : 'Unassigned'}</div>
                            <div><strong>Assistant Scorers:</strong> ${adminEsc(m.assistant_scorer_ids || 'None')}</div>
                            <div><strong>Umpire:</strong> ${m.umpire_user_id ? `<a href="javascript:void(0)" onclick="bootstrap.Modal.getInstance(document.getElementById('match360Modal'))?.hide(); loadAdminUsers(); setTimeout(()=>openUser360Modal(${Number(m.umpire_user_id)}),350);">${adminEsc(m.umpire_name || ('User #' + m.umpire_user_id))} (${adminEsc(m.umpire_code)})</a>` : 'None'}</div>
                            <div><strong>Ground / Venue:</strong> ${m.ground_id ? `<a href="javascript:void(0)" onclick="bootstrap.Modal.getInstance(document.getElementById('match360Modal'))?.hide(); loadAdminVenues(); setTimeout(()=>openGround360Modal(${Number(m.ground_id)}),350);">${adminEsc(m.ground_name || m.venue)} (${adminEsc(m.ground_code)})</a>` : adminEsc(m.venue || '—')}</div>
                            <div><strong>Tournament:</strong> ${m.tournament_id ? `<a href="javascript:void(0)" onclick="bootstrap.Modal.getInstance(document.getElementById('match360Modal'))?.hide(); loadAdminTournaments(); setTimeout(()=>openTournament360Modal(${Number(m.tournament_id)}),350);">${adminEsc(m.tournament_name || m.tournament_code)}</a>` : 'None'}</div>
                            <div><strong>Series:</strong> ${m.series_id ? `<a href="javascript:void(0)" onclick="bootstrap.Modal.getInstance(document.getElementById('match360Modal'))?.hide(); loadAdminSeries(); setTimeout(()=>openSeries360Modal(${Number(m.series_id)}),350);">${adminEsc(m.series_name || m.series_code)}</a>` : 'None'}</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="tab-pane fade" id="m360-squads">
                <div class="row g-3">
                    ${renderSquadList(0, (p.teams && p.teams[0]) || m.team1)}
                    ${renderSquadList(1, (p.teams && p.teams[1]) || m.team2)}
                </div>
                ${fow.length ? `<div class="mt-3 small"><strong>Fall of Wickets:</strong> ${adminEsc(JSON.stringify(fow))}</div>` : ''}
            </div>

            <div class="tab-pane fade" id="m360-balls">
                <h6 class="fw-bold mb-2">Recent Ball Events (${balls.length})</h6>
                <div class="p-2 rounded border bg-light font-monospace small mb-3" style="max-height:180px;overflow:auto;">
                    ${balls.length ? adminEsc(JSON.stringify(balls.slice(-40))) : '<span class="text-muted">No ball-by-ball history stored in match_data.</span>'}
                </div>
                <h6 class="fw-bold mb-2">Highlight Comments (${hlComments.length})</h6>
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>Author</th><th>Highlight</th><th>Comment</th><th>Date</th><th>Action</th></tr></thead><tbody>
                    ${hlComments.length ? hlComments.map(hc => `<tr><td class="small fw-bold">${adminEsc(hc.author_name || ('User #' + hc.user_id))}</td><td class="small">${adminEsc(hc.highlight_key)}</td><td class="small">${adminEsc(hc.body)}</td><td class="small text-muted">${adminEsc(String(hc.created_at || '').slice(0, 16))}</td><td><button class="btn-admin-action ban" onclick="adminApiPost('delete_highlight_comment',{id:${Number(hc.id)}}).then(()=>openMatch360Modal(${Number(m.id)}))">Delete</button></td></tr>`).join('') : '<tr><td colspan="5" class="text-center text-muted py-3">No highlight comments on this match.</td></tr>'}
                </tbody></table></div>
            </div>

            <div class="tab-pane fade" id="m360-backups">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="fw-bold mb-0">Match Snapshots (${backups.length})</h6>
                    <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="adminApiPost('create_match_backup',{id:${Number(m.id)}}).then(()=>openMatch360Modal(${Number(m.id)}))"><i class="fas fa-floppy-disk me-1"></i>Create Backup Now</button>
                </div>
                <div class="admin-table-wrapper mb-3"><table class="admin-table"><thead><tr><th>#</th><th>Kind</th><th>Source</th><th>Status</th><th>Date</th><th>Action</th></tr></thead><tbody>
                    ${backups.length ? backups.map(b => `<tr><td>#${Number(b.id)}</td><td>${adminEsc(b.snapshot_kind)}</td><td class="small">${adminEsc(b.source)}</td><td>${adminEsc(b.status)}</td><td class="small text-muted">${adminEsc(String(b.created_at || '').slice(0, 16))}</td><td><button class="btn-admin-action verify" onclick="if(confirm('Restore this snapshot over match?')){adminApiPost('restore_deleted_entity',{id:${Number(b.id)}}).then(()=>openMatch360Modal(${Number(m.id)}))}">Restore</button></td></tr>`).join('') : '<tr><td colspan="6" class="text-center text-muted py-3">No snapshots saved for this match yet.</td></tr>'}
                </tbody></table></div>
                <h6 class="fw-bold mb-2">Score Error Reports (${reports.length})</h6>
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>#</th><th>Reported By</th><th>Description</th><th>Status</th></tr></thead><tbody>
                    ${reports.length ? reports.map(rp => `<tr><td>#${Number(rp.id)}</td><td class="small">${adminEsc(rp.reported_by || 'User')}</td><td class="small">${adminEsc(rp.description)}</td><td>${adminEsc(rp.status)}</td></tr>`).join('') : '<tr><td colspan="4" class="text-center text-muted py-3">No score error reports on this match.</td></tr>'}
                </tbody></table></div>
            </div>
        </div>`;
}

// ── Ground / Venue 360° Complete Inspector ──
async function openGround360Modal(groundId) {
    const gid = parseInt(groundId || 0, 10);
    if (!gid) return;
    window._activeGround360Id = gid;
    const bodyEl = document.getElementById('ground-360-body');
    const modalEl = document.getElementById('ground360Modal');
    if (!bodyEl || !modalEl) return;
    bodyEl.innerHTML = '<div class="text-center py-5 text-muted"><i class="fas fa-spinner fa-spin me-2"></i>Loading complete ground details...</div>';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
    try {
        const r = await fetch(`app/admin-api.php?action=get_ground_full_overview&id=${encodeURIComponent(gid)}&_t=${Date.now()}`, { cache: 'no-store' });
        const res = await r.json();
        if (!r.ok || !res || res.status !== 'success') throw new Error((res && res.message) || 'Could not load ground details.');
        renderGround360ModalContent(res.data);
    } catch (e) {
        bodyEl.innerHTML = `<div class="alert alert-danger m-3">${adminEsc(e.message)}</div>`;
    }
}

async function ground360Action(action, payload, confirmText = '') {
    if (confirmText && !confirm(confirmText)) return;
    try {
        await adminApiPost(action, payload);
        if (window._activeGround360Id) await openGround360Modal(window._activeGround360Id);
        if (document.getElementById('venues-table-tbody')) initAdminVenues();
    } catch (e) {
        alert(e.message);
    }
}

function addAdminGround360Media(groundId) {
    const url = prompt('Paste Ground Image URL (http/https) or leave blank to use Edit Venue Upload Photo:');
    if (!url || !url.trim()) return;
    ground360Action('admin_ground_media_action', { ground_id: groundId, sub_action: 'add_media', image_url: url.trim(), set_primary: 1 });
}

function renderGround360ModalContent(d) {
    const bodyEl = document.getElementById('ground-360-body');
    if (!bodyEl || !d || !d.ground) return;
    const g = d.ground;
    const media = d.media || [];
    const bookings = d.bookings || [];
    const reviews = d.reviews || [];
    const matches = d.matches || [];
    const gPhoto = adminResolveEntityLogo(g.photo);

    bodyEl.innerHTML = `
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 p-3 rounded-4 border bg-light mb-3">
            <div class="d-flex align-items-center gap-3">
                <img src="${adminEsc(gPhoto)}" alt="" class="rounded border" style="width:64px;height:64px;object-fit:cover;" onerror="this.onerror=null;this.src='assets/images/logo.png';">
                <div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <h5 class="fw-bold mb-0">${adminEsc(g.name)}</h5>
                        ${adminCopyIdPill(g.ground_code)}
                        <span class="admin-badge ${(g.status === 'approved' || g.status === 'active') ? 'active' : 'banned'}">${adminEsc(g.status || 'approved')}</span>
                    </div>
                    <div class="small text-muted mt-1">
                        ${adminEsc([g.area, g.city, g.pitch_type, g.ground_size].filter(Boolean).join(' · '))}
                        ${g.owner_name ? ` · Owner: <a href="javascript:void(0)" onclick="bootstrap.Modal.getInstance(document.getElementById('ground360Modal'))?.hide(); loadAdminUsers(); setTimeout(()=>openUser360Modal(${Number(g.owner_user_id || g.created_by)}),350);">${adminEsc(g.owner_name)}</a>` : ''}
                    </div>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="addAdminGround360Media(${Number(g.id)})"><i class="fas fa-image me-1"></i>Add Photo URL</button>
                <button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" onclick="bootstrap.Modal.getInstance(document.getElementById('ground360Modal'))?.hide(); editVenueModalOpen(${Number(g.id)});">Edit Full Venue</button>
                <button type="button" class="btn btn-sm btn-danger rounded-pill px-3" onclick="if(confirm('Delete or suspend this ground?')){adminApiPost('delete_venue',{id:${Number(g.id)}}).then(()=>{bootstrap.Modal.getInstance(document.getElementById('ground360Modal'))?.hide();initAdminVenues();}).catch(e=>alert(e.message));}">Delete / Suspend</button>
            </div>
        </div>

        <ul class="nav nav-pills mb-3 gap-1" role="tablist">
            <li class="nav-item"><button type="button" class="nav-link active py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#g360-profile">Details &amp; Photos (${media.length})</button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#g360-bookings">Bookings (${bookings.length})</button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#g360-reviews">Reviews (${reviews.length})</button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small fw-semibold" data-bs-toggle="pill" data-bs-target="#g360-matches">Matches (${matches.length})</button></li>
        </ul>

        <div class="tab-content">
            <div class="tab-pane fade show active" id="g360-profile">
                <div class="row g-3">
                    <div class="col-md-6 small border rounded-3 p-3">
                        <h6 class="fw-bold mb-2">Venue Specs &amp; Pricing</h6>
                        <div><strong>Address:</strong> ${adminEsc(g.address || '—')}</div>
                        <div><strong>Rates:</strong> ₹${g.fee_per_hour ?? '—'}/hr · ₹${g.fee_per_match ?? '—'}/match · ₹${g.fee_per_day ?? '—'}/day</div>
                        <div><strong>Availability:</strong> ${adminEsc(g.availability || '—')}</div>
                        <div><strong>Facilities:</strong> ${adminEsc(g.facilities || '—')}</div>
                        <div><strong>Services:</strong> ${adminEsc(g.services || '—')}</div>
                        <div><strong>Contact:</strong> ${adminEsc([g.contact_name, g.contact_phone || g.contact_details].filter(Boolean).join(' · ') || '—')}</div>
                        <div><strong>Coordinates / Map:</strong> ${adminEsc([g.latitude, g.longitude].filter(Boolean).join(', ') || '—')} ${g.map_link ? `<a href="${adminEsc(g.map_link)}" target="_blank">Open Map</a>` : ''}</div>
                        ${g.description ? `<div class="mt-2 text-muted">${adminEsc(g.description)}</div>` : ''}
                    </div>
                    <div class="col-md-6">
                        <h6 class="fw-bold mb-2">Gallery Media (${media.length})</h6>
                        <div class="d-flex flex-wrap gap-2">
                            ${media.length ? media.map(pm => `
                                <div class="position-relative border rounded p-1" style="width:110px;">
                                    <img src="${adminEsc(adminResolveEntityLogo(pm.image_url))}" class="rounded" style="width:100%;height:76px;object-fit:cover;" onerror="this.onerror=null;this.src='assets/images/logo.png';">
                                    <button type="button" class="btn btn-sm btn-danger w-100 py-0 mt-1" style="font-size:10px;" onclick="ground360Action('admin_ground_media_action',{sub_action:'delete_media',media_id:${Number(pm.id)}},'Delete this ground photo?')">Delete</button>
                                </div>
                            `).join('') : '<div class="text-muted small">No extra gallery photos uploaded.</div>'}
                        </div>
                    </div>
                </div>
            </div>
            <div class="tab-pane fade" id="g360-bookings">
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>User</th><th>Date &amp; Slot</th><th>Team / Fee</th><th>Status</th><th>Actions</th></tr></thead><tbody>
                    ${bookings.length ? bookings.map(b => `<tr>
                        <td><div class="fw-bold">${adminEsc(b.user_name || ('User #' + b.user_id))}</div><div class="small text-muted">${adminEsc(b.user_mobile || '')}</div></td>
                        <td class="small">${adminEsc(b.booking_date)} · ${adminEsc(b.slot)}</td>
                        <td class="small">${adminEsc(b.team_name || '—')} · ${b.estimated_fee ? '₹' + b.estimated_fee : '—'}</td>
                        <td><span class="admin-badge ${b.status === 'approved' ? 'active' : (b.status === 'pending' ? 'pending' : 'banned')}">${adminEsc(b.status)}</span></td>
                        <td>
                            ${b.status === 'pending' ? `<button class="btn-admin-action verify me-1" onclick="ground360Action('update_ground_booking',{id:${Number(b.id)},status:'approved'})">Approve</button><button class="btn-admin-action ban me-1" onclick="ground360Action('update_ground_booking',{id:${Number(b.id)},status:'rejected'})">Reject</button>` : ''}
                            <button class="btn-admin-action ban" onclick="ground360Action('delete_ground_booking',{id:${Number(b.id)}},'Delete booking?')">Delete</button>
                        </td>
                    </tr>`).join('') : '<tr><td colspan="5" class="text-center text-muted py-3">No bookings found for this ground.</td></tr>'}
                </tbody></table></div>
            </div>
            <div class="tab-pane fade" id="g360-reviews">
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>Reviewer</th><th>Rating</th><th>Comment</th><th>Date</th><th>Action</th></tr></thead><tbody>
                    ${reviews.length ? reviews.map(rv => `<tr><td class="fw-bold">${adminEsc(rv.user_name || ('User #' + rv.user_id))}</td><td>${Number(rv.rating)} ★</td><td class="small">${adminEsc(rv.comment || '—')}</td><td class="small text-muted">${adminEsc(String(rv.created_at || '').slice(0, 16))}</td><td><button class="btn-admin-action ban" onclick="ground360Action('delete_ground_review',{id:${Number(rv.id)}},'Delete review?')">Delete</button></td></tr>`).join('') : '<tr><td colspan="5" class="text-center text-muted py-3">No ground reviews yet.</td></tr>'}
                </tbody></table></div>
            </div>
            <div class="tab-pane fade" id="g360-matches">
                <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>ID</th><th>Match</th><th>Status / Winner</th><th>Actions</th></tr></thead><tbody>
                    ${matches.length ? matches.map(m => `<tr><td>${adminCopyIdPill(m.match_code)}</td><td><div class="fw-bold">${adminEsc(m.title || (m.team1 + ' vs ' + m.team2))}</div><div class="small text-muted">${adminEsc(m.team1)} vs ${adminEsc(m.team2)}${m.tournament_name ? ' · 🏆 ' + adminEsc(m.tournament_name) : ''}</div></td><td><span class="admin-badge ${m.status === 'completed' ? 'active' : 'upcoming'}">${adminEsc(m.status)}</span> ${m.winner ? adminEsc(m.winner) : ''}</td><td><button class="btn-admin-action verify me-1" onclick="bootstrap.Modal.getInstance(document.getElementById('ground360Modal'))?.hide(); loadAdminMatches(); setTimeout(()=>openMatch360Modal(${Number(m.id)}),350);">Match 360°</button></td></tr>`).join('') : '<tr><td colspan="4" class="text-center text-muted py-3">No matches played here yet.</td></tr>'}
                </tbody></table></div>
            </div>
        </div>`;
}

// ── Series 360° Complete Inspector ──
async function openSeries360Modal(seriesId) {
    const sid = parseInt(seriesId || 0, 10);
    if (!sid) return;
    const bodyEl = document.getElementById('series-360-body');
    const modalEl = document.getElementById('series360Modal');
    if (!bodyEl || !modalEl) return;
    bodyEl.innerHTML = '<div class="text-center py-5 text-muted"><i class="fas fa-spinner fa-spin me-2"></i>Loading series details...</div>';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
    try {
        const r = await fetch(`app/admin-api.php?action=get_series_full_overview&id=${encodeURIComponent(sid)}&_t=${Date.now()}`, { cache: 'no-store' });
        const res = await r.json();
        if (!r.ok || !res || res.status !== 'success') throw new Error((res && res.message) || 'Could not load series.');
        renderSeries360ModalContent(res.data);
    } catch (e) {
        bodyEl.innerHTML = `<div class="alert alert-danger m-3">${adminEsc(e.message)}</div>`;
    }
}

function renderSeries360ModalContent(d) {
    const bodyEl = document.getElementById('series-360-body');
    if (!bodyEl || !d || !d.series) return;
    const s = d.series;
    const matches = d.matches || [];
    bodyEl.innerHTML = `
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 p-3 rounded-4 border bg-light mb-3">
            <div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <h5 class="fw-bold mb-0">${adminEsc(s.name)}</h5>
                    ${adminCopyIdPill(s.series_code)}
                    <span class="admin-badge ${s.status === 'active' ? 'active' : 'upcoming'}">${adminEsc(s.status || 'active')}</span>
                </div>
                <div class="small text-muted mt-1">${adminEsc([s.team1 && s.team2 ? `${s.team1} vs ${s.team2}` : '', s.format, `${Number(s.overs || 20)} ov`, s.ball_type, s.pitch_type, s.city, s.venue].filter(Boolean).join(' · '))}</div>
            </div>
            <div class="d-flex gap-2">
                <a class="btn btn-sm btn-outline-primary rounded-pill px-3" href="./?v=series_view&id=${Number(s.id)}" target="_blank">Open Live View</a>
                <button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" onclick="bootstrap.Modal.getInstance(document.getElementById('series360Modal'))?.hide(); editSeriesModalOpen(${Number(s.id)});">Edit Series</button>
            </div>
        </div>
        <div class="small border rounded-3 p-3 mb-3">
            <div><strong>Creator:</strong> ${s.created_by ? `${adminEsc(s.creator_name || ('User #' + s.created_by))} (${adminEsc(s.creator_code)})` : '—'} · <strong>Umpire:</strong> ${adminEsc(s.umpire_name || '—')}</div>
            <div><strong>Organizer Contact:</strong> ${adminEsc([s.organizer_name, s.organizer_contact].filter(Boolean).join(' · ') || '—')} · <strong>Schedule:</strong> ${adminEsc([s.start_date, s.start_time].filter(Boolean).join(' ') || '—')}</div>
            ${s.description ? `<div class="mt-1 text-muted">${adminEsc(s.description)}</div>` : ''}
        </div>
        <h6 class="fw-bold mb-2">Linked Series Matches (${matches.length})</h6>
        <div class="admin-table-wrapper"><table class="admin-table"><thead><tr><th>ID</th><th>Match</th><th>Venue</th><th>Status / Winner</th><th>Action</th></tr></thead><tbody>
            ${matches.length ? matches.map(m => `<tr><td>${adminCopyIdPill(m.match_code)}</td><td class="fw-bold">${adminEsc(m.title || (m.team1 + ' vs ' + m.team2))}</td><td class="small">${adminEsc(m.venue || '—')}</td><td><span class="admin-badge ${m.status === 'completed' ? 'active' : 'upcoming'}">${adminEsc(m.status)}</span> ${m.winner ? adminEsc(m.winner) : ''}</td><td><button class="btn-admin-action verify" onclick="bootstrap.Modal.getInstance(document.getElementById('series360Modal'))?.hide(); loadAdminMatches(); setTimeout(()=>openMatch360Modal(${Number(m.id)}),350);">Match 360°</button></td></tr>`).join('') : '<tr><td colspan="5" class="text-center text-muted py-3">No matches linked to this series.</td></tr>'}
        </tbody></table></div>
    `;
}

// ═════════════════════════════════════════════════════════════════
// ADMIN POSTER STUDIO (Preview-First -> Upload Templates)
// ═════════════════════════════════════════════════════════════════
let posterTplRows = [], ptBgValue = '', ptOvValue = '', ptBgImg = null, ptOvImg = null;
let ptSamplePlayersCount = 7, ptUseDefaultAvatar = true;
const _ptImgCache = new Map();

function ptLoadImgCached(src) {
    if (!src) return Promise.resolve(null);
    if (_ptImgCache.has(src)) return _ptImgCache.get(src);
    const p = new Promise(resolve => {
        const im = new Image();
        im.crossOrigin = 'anonymous';
        im.onload = () => resolve(im);
        im.onerror = () => resolve(null);
        im.src = src;
    });
    _ptImgCache.set(src, p);
    return p;
}

async function posterTplRequest(action, body) {
    const res = await fetch('app/admin-api.php?action=' + action, body ? {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body)
    } : { cache: 'no-store' });
    const json = await res.json();
    if (!res.ok || json.status !== 'success') throw new Error(json.message || 'Poster request failed.');
    return json;
}

async function initAdminPosters() {
    const grid = document.getElementById('poster-templates-grid');
    try {
        const res = await posterTplRequest('list_poster_templates');
        posterTplRows = Array.isArray(res.data) ? res.data : [];
        const sel = document.getElementById('posters-custom-only-select');
        if (sel) sel.value = res.settings?.posters_custom_only ? 'true' : 'false';
        renderAdminPosterCards();
    } catch (e) {
        if (grid) grid.innerHTML = `<div class="col-12"><div class="alert alert-danger">${adminEsc(e.message)}</div></div>`;
    }
}

async function savePosterCustomOnlySetting(val) {
    try {
        await posterTplRequest('save_settings', { settings: [{ key: 'posters_custom_only', val: String(val === 'true') }] });
    } catch (e) {
        alert(e.message);
    }
}

function renderAdminPosterCards() {
    const grid = document.getElementById('poster-templates-grid');
    if (!grid) return;
    const q = String(document.getElementById('posters-search-input')?.value || '').trim().toLowerCase();
    const typeF = document.getElementById('posters-type-filter')?.value || 'all';
    const statF = document.getElementById('posters-status-filter')?.value || 'all';

    const list = posterTplRows.filter(r =>
        (!q || String(r.name || '').toLowerCase().includes(q)) &&
        (typeF === 'all' || r.poster_type === typeF) &&
        (statF === 'all' || r.status === statF)
    );
    if (!list.length) {
        grid.innerHTML = `<div class="col-12 text-center py-5 text-muted">
            <i class="fas fa-layer-group fa-2x mb-2 opacity-50"></i>
            <div class="fw-bold text-dark">No custom poster templates yet</div>
            <div class="small">Click <strong>+ Add Poster Template</strong> to upload a Canva / Photoshop graphic and preview it live.</div>
        </div>`;
        return;
    }
    const typeLabels = { mvp: 'MVP Poster', team: 'Team Squad', match: 'Match Result' };
    grid.innerHTML = list.map(r => {
        const isLive = r.status === 'active';
        return `<div class="col-sm-6 col-md-4 col-lg-3">
            <div class="border rounded-4 overflow-hidden bg-white h-100 d-flex flex-column shadow-sm">
                <div style="position:relative;aspect-ratio:4/5;background:#0F172A;overflow:hidden;">
                    <img src="${adminEsc(r.bg_image_url)}" alt="${adminEsc(r.name)}" style="width:100%;height:100%;object-fit:cover;">
                    <span class="badge position-absolute top-0 start-0 m-2" style="background:rgba(15,23,42,0.85);font-size:10px;">${adminEsc(typeLabels[r.poster_type] || r.poster_type)}</span>
                    <span class="badge position-absolute top-0 end-0 m-2 ${isLive ? 'bg-success' : 'bg-secondary'}" style="font-size:10px;">${isLive ? 'Live' : 'Draft'}</span>
                </div>
                <div class="p-2 flex-grow-1 d-flex flex-column justify-content-between gap-2">
                    <div>
                        <div class="fw-bold text-truncate text-dark" style="font-size:13.5px;">${adminEsc(r.name)}</div>
                        <div class="small text-muted" style="font-size:11px;">Preset: ${adminEsc(r.preset_key)} · Priority ${Number(r.priority || 0)}</div>
                    </div>
                    <div class="d-flex gap-1">
                        <button type="button" class="btn btn-sm btn-outline-primary flex-fill py-1" style="font-size:11.5px;" onclick="openPosterTemplateEditor(${Number(r.id)})"><i class="fas fa-pen me-1"></i>Edit</button>
                        <button type="button" class="btn btn-sm ${isLive ? 'btn-outline-secondary' : 'btn-outline-success'} py-1 px-2" style="font-size:11.5px;" onclick="togglePosterTemplateStatus(${Number(r.id)}, '${isLive ? 'inactive' : 'active'}')">${isLive ? 'Pause' : 'Live'}</button>
                        <button type="button" class="btn btn-sm btn-outline-danger py-1 px-2" style="font-size:11.5px;" onclick="deletePosterTemplate(${Number(r.id)})"><i class="fas fa-trash"></i></button>
                    </div>
                </div>
            </div>
        </div>`;
    }).join('');
}

function populatePosterPresetsSelect(type, selectedKey) {
    const sel = document.getElementById('pt-preset');
    if (!sel) return;
    const opts = (window.CD_POSTER_PRESETS && window.CD_POSTER_PRESETS[type]) || [];
    sel.innerHTML = opts.map(o => `<option value="${adminEsc(o.key)}">${adminEsc(o.label)}</option>`).join('');
    if (selectedKey && opts.some(o => o.key === selectedKey)) sel.value = selectedKey;
}

function onPosterTypeChanged() {
    const type = document.getElementById('pt-type')?.value || 'mvp';
    populatePosterPresetsSelect(type);
    const hint = document.getElementById('pt-dim-hint');
    if (hint) hint.textContent = type === 'team' ? '1440 × 1800 recommended' : '1080 × 1350 recommended';
    renderAdminPosterLivePreview();
}

async function openPosterTemplateEditor(id) {
    const row = id ? posterTplRows.find(r => Number(r.id) === Number(id)) : null;
    const form = document.getElementById('poster-tpl-form');
    if (!form) return;
    form.reset();
    form.dataset.id = row ? String(row.id) : '';
    document.getElementById('poster-tpl-heading').textContent = row ? `Edit Template: ${row.name}` : 'Add Poster Template';
    document.getElementById('poster-tpl-error').textContent = '';

    const type = row?.poster_type || 'mvp';
    document.getElementById('pt-name').value = row?.name || '';
    document.getElementById('pt-type').value = type;
    populatePosterPresetsSelect(type, row?.preset_key);
    document.getElementById('pt-priority').value = row ? Number(row.priority || 0) : 10;
    document.getElementById('pt-status').value = row?.status || 'active';

    let cfg = {};
    try { cfg = row?.layout_json ? (typeof row.layout_json === 'string' ? JSON.parse(row.layout_json) : row.layout_json) : {}; } catch (_) { cfg = {}; }
    document.getElementById('pt-text-col').value = cfg.textColor || '#FFFFFF';
    document.getElementById('pt-accent-col').value = cfg.accentColor || '#FACC15';
    document.getElementById('pt-shape').value = cfg.photoShape || 'circle';
    document.getElementById('pt-dim').value = Math.round((cfg.dimAlpha ?? 0.12) * 100);
    document.getElementById('pt-photo-y').value = Number(cfg.photoY || 0);
    document.getElementById('pt-text-y').value = Number(cfg.textY || 0);
    document.getElementById('pt-show-logo').checked = cfg.showLogo !== false;
    document.getElementById('pt-show-stats').checked = cfg.showStats !== false;
    document.getElementById('pt-show-verdict').checked = cfg.showVerdict !== false;

    ptBgValue = row?.bg_image_url || '';
    ptOvValue = row?.overlay_image_url || '';
    ptBgImg = ptBgValue ? await ptLoadImgCached(ptBgValue) : null;
    ptOvImg = ptOvValue ? await ptLoadImgCached(ptOvValue) : null;

    const st = document.getElementById('pt-bg-status');
    if (st) {
        st.textContent = ptBgValue ? 'Current template image loaded cleanly.' : '';
        st.classList.toggle('d-none', !ptBgValue);
    }
    const badge = document.getElementById('pt-preview-badge');
    if (badge) badge.textContent = row ? 'EDITING SAVED TEMPLATE' : 'LOCAL LIVE PREVIEW (NOT UPLOADED)';

    bootstrap.Modal.getOrCreateInstance(document.getElementById('poster-template-modal')).show();
    renderAdminPosterLivePreview();
}

async function previewPosterImageInput(input, slot) {
    const file = input.files?.[0];
    if (!file) return;
    const err = document.getElementById('poster-tpl-error');
    const save = document.getElementById('pt-submit-btn');
    err.textContent = '';
    save.disabled = true;
    try {
        if (file.size > 10 * 1024 * 1024 || !['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            throw new Error('Choose a JPG, PNG or WebP under 10 MB.');
        }
        const bmp = await createImageBitmap(file);
        const type = document.getElementById('pt-type')?.value || 'mvp';
        const maxW = type === 'team' ? 1440 : 1080;
        const maxH = type === 'team' ? 1800 : 1350;
        const scale = Math.min(1, maxW / bmp.width, maxH / bmp.height);
        const cv = document.createElement('canvas');
        cv.width = Math.round(bmp.width * scale);
        cv.height = Math.round(bmp.height * scale);
        cv.getContext('2d').drawImage(bmp, 0, 0, cv.width, cv.height);
        bmp.close();

        // Keep PNG alpha when uploading transparent overlay PNG
        const usePng = (slot === 'ov' || file.type === 'image/png');
        let encoded = usePng ? cv.toDataURL('image/png') : cv.toDataURL('image/webp', 0.84);
        if (usePng && encoded.length > 2400000) encoded = cv.toDataURL('image/webp', 0.86);
        if (!usePng && !/^data:image\/webp;/i.test(encoded)) encoded = cv.toDataURL('image/jpeg', 0.85);
        if (encoded.length > 2600000) throw new Error('Image exceeds 2.5MB after optimization. Export at 1080×1350.');

        const loaded = await ptLoadImgCached(encoded);
        if (slot === 'ov') {
            ptOvValue = encoded;
            ptOvImg = loaded;
        } else {
            ptBgValue = encoded;
            ptBgImg = loaded;
            const st = document.getElementById('pt-bg-status');
            if (st) { st.textContent = `Ready locally (${cv.width}×${cv.height}) — previewing live below.`; st.classList.remove('d-none'); }
        }
        await renderAdminPosterLivePreview();
    } catch (e) {
        err.textContent = e.message || 'Unable to load image.';
    } finally {
        save.disabled = false;
    }
}

function clearPosterOverlay() {
    ptOvValue = '';
    ptOvImg = null;
    const inp = document.getElementById('pt-ov-file');
    if (inp) inp.value = '';
    renderAdminPosterLivePreview();
}

function toggleAdminPosterSample(kind) {
    if (kind === 'players') {
        ptSamplePlayersCount = ptSamplePlayersCount === 7 ? 11 : 7;
        document.getElementById('pt-sample-pl-lbl').textContent = `${ptSamplePlayersCount} Players`;
    } else {
        ptUseDefaultAvatar = !ptUseDefaultAvatar;
        document.getElementById('pt-sample-av-lbl').textContent = ptUseDefaultAvatar ? 'Default Avatar' : 'Initials Mode';
    }
    renderAdminPosterLivePreview();
}

function collectPosterLayoutJson() {
    const py = Number(document.getElementById('pt-photo-y')?.value || 0);
    const ty = Number(document.getElementById('pt-text-y')?.value || 0);
    const pyL = document.getElementById('pt-py-lbl'); if (pyL) pyL.textContent = String(py);
    const tyL = document.getElementById('pt-ty-lbl'); if (tyL) tyL.textContent = String(ty);
    return {
        textColor: document.getElementById('pt-text-col')?.value || '#FFFFFF',
        accentColor: document.getElementById('pt-accent-col')?.value || '#FACC15',
        photoShape: document.getElementById('pt-shape')?.value || 'circle',
        dimAlpha: Number(document.getElementById('pt-dim')?.value || 12) / 100,
        photoY: py,
        textY: ty,
        showLogo: Boolean(document.getElementById('pt-show-logo')?.checked),
        showStats: Boolean(document.getElementById('pt-show-stats')?.checked),
        showVerdict: Boolean(document.getElementById('pt-show-verdict')?.checked)
    };
}

async function renderAdminPosterLivePreview() {
    const canvas = document.getElementById('poster-admin-canvas');
    if (!canvas || typeof window.cdDrawCustomPosterTemplate !== 'function') return;
    const type = document.getElementById('pt-type')?.value || 'mvp';
    const preset = document.getElementById('pt-preset')?.value || '';
    const layout = collectPosterLayoutJson();
    const sampleImg = ptUseDefaultAvatar ? await ptLoadImgCached(ADMIN_DEFAULT_USER_AVATAR) : null;
    const sampleNames = ['Abhi Gedam', 'Rishabh Gedam', 'Harsh Sharma', 'Param Mahajan', 'Tushar Ingole', 'Sweekar Deshmukh', 'Rocky Patil', 'Josh Nair', 'Aarav Kale', 'Rohan Wankhede', 'Vikram Joshi'];
    const sampleData = {
        kind: type,
        teamName: 'Team Tokry',
        city: 'Nagpur',
        competition: 'GPL Mega · Season 2026',
        playerName: 'Abhi Gedam',
        mvpPoints: 54,
        runs: 58, balls: 26, fours: 5, sixes: 4, sr: '223.1',
        battingStat: '58 (26)', battingSub: '5×4 · 4×6 · SR 223.1',
        bowlingStat: '2/18', bowlingSub: '4.0 OV · ECO 4.50',
        fieldingStat: '2', wkts: 2, runsCon: 18, overs: '4.0', catches: 1, runouts: 1,
        team1Name: 'Team Tokry', team1Score: '148/5', team1Overs: '20.0 OV',
        team2Name: 'World Giants', team2Score: '121/8', team2Overs: '20.0 OV',
        matchLine: 'TEAM TOKRY 148/5 VS WORLD GIANTS 121/8',
        resultLine: 'TEAM TOKRY WON BY 27 RUNS',
        players: sampleNames.slice(0, ptSamplePlayersCount).map((nm, i) => ({
            name: nm,
            role: i === 0 ? 'C' : (i === 1 ? 'VC' : (i === 2 ? 'WK' : '')),
            img: sampleImg
        }))
    };
    window.cdDrawCustomPosterTemplate(canvas, {
        poster_type: type,
        preset_key: preset,
        layout_json: layout
    }, sampleData, {
        bgImg: ptBgImg,
        ovImg: ptOvImg,
        photoImg: sampleImg,
        logoImg: null,
        showGuide: Boolean(document.getElementById('pt-show-guide')?.checked)
    });
}

function downloadPosterSafeZoneGuide() {
    const type = document.getElementById('posters-type-filter')?.value;
    const activeType = (type === 'team' || type === 'match') ? type : 'mvp';
    const cv = document.createElement('canvas');
    window.cdDrawCustomPosterTemplate(cv, { poster_type: activeType, preset_key: '', layout_json: { dimAlpha: 0, showLogo: false, showStats: false, showVerdict: false } }, { players: [] }, { showGuide: true });
    // Export transparent guide only (redrawn cleanly on transparent sheet)
    const cleanCv = document.createElement('canvas');
    cleanCv.width = cv.width; cleanCv.height = cv.height;
    const c = cleanCv.getContext('2d');
    c.strokeStyle = '#16A34A'; c.lineWidth = 4; c.setLineDash([14, 10]);
    c.font = '800 24px Arial, sans-serif'; c.fillStyle = '#16A34A';
    const mark = (x, y, w, h, t) => { c.strokeRect(x, y, w, h); c.fillText(t, x + 14, y + 34); };
    if (activeType === 'team') {
        mark(80, 60, cv.width - 160, 240, 'TEAM HEADER SAFE ZONE');
        mark(64, 330, cv.width - 128, 1280, 'SQUAD GRID SAFE ZONE');
        mark(80, 1650, cv.width - 160, 100, 'FOOTER SAFE ZONE');
    } else {
        mark(60, 48, cv.width - 120, 170, 'HEADER / AWARD TITLE');
        mark(260, 240, 560, 620, 'PLAYER PHOTO & NAME');
        mark(60, 910, cv.width - 120, 170, 'STATS PODS');
        mark(60, 1130, cv.width - 120, 165, 'MATCH RESULT & FOOTER');
    }
    const a = document.createElement('a');
    a.href = cleanCv.toDataURL('image/png');
    a.download = `CricDep_${activeType}_SafeZone_Guide_${cv.width}x${cv.height}.png`;
    a.click();
}

async function savePosterTemplateSubmit() {
    const form = document.getElementById('poster-tpl-form');
    const err = document.getElementById('poster-tpl-error');
    const save = document.getElementById('pt-submit-btn');
    err.textContent = '';
    if (!ptBgValue) {
        err.textContent = 'Please select a blank background PNG, JPG, or WebP first.';
        return;
    }
    save.disabled = true;
    try {
        const id = Number(form.dataset.id || 0);
        await posterTplRequest(id ? 'update_poster_template' : 'create_poster_template', {
            id,
            name: document.getElementById('pt-name').value.trim(),
            poster_type: document.getElementById('pt-type').value,
            preset_key: document.getElementById('pt-preset').value,
            bg_image_url: ptBgValue,
            overlay_image_url: ptOvValue,
            layout_json: collectPosterLayoutJson(),
            priority: Number(document.getElementById('pt-priority').value || 0),
            status: document.getElementById('pt-status').value
        });
        bootstrap.Modal.getInstance(document.getElementById('poster-template-modal'))?.hide();
        await initAdminPosters();
    } catch (e) {
        err.textContent = e.message || 'Unable to save template.';
    } finally {
        save.disabled = false;
    }
}

async function togglePosterTemplateStatus(id, status) {
    try {
        await posterTplRequest('toggle_poster_template_status', { id, status });
        await initAdminPosters();
    } catch (e) {
        alert(e.message);
    }
}

async function deletePosterTemplate(id) {
    if (!confirm('Move this poster template to deleted archive?')) return;
    try {
        await posterTplRequest('delete_poster_template', { id });
        await initAdminPosters();
    } catch (e) {
        alert(e.message);
    }
}
