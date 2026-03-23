(() => {
  const state = {
    me: null,
    csrf: null,
    notifications: { incoming: [], outgoing: [], friends: [] },
    friendsCount: 0,
    incomingCount: 0,
    lastIncomingCount: 0,
  };

  const qs = (sel, root = document) => root.querySelector(sel);
  const qsa = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function formatNpr(v) {
    const n = Number(v || 0);
    try { return n.toLocaleString('en-US'); } catch { return String(n); }
  }

  function toast(type, msg) {
    const wrap = qs('#rcToasts') || (() => {
      const d = document.createElement('div');
      d.id = 'rcToasts';
      d.className = 'fixed z-50 bottom-4 right-4 toast-container';
      document.body.appendChild(d);
      return d;
    })();
    const colorMap = {
      success: 'toast-success',
      error: 'toast-error',
      info: 'toast-info',
      warning: 'toast-warning',
    };
    const el = document.createElement('div');
    el.className = `rc-toast rc-shadow-sm max-w-sm border rounded-xl px-4 py-3 text-sm ${colorMap[type] || colorMap.info}`;
    el.innerHTML = `<div class="flex items-start gap-3">
      <div class="mt-0.5 dot-sm rounded-full" style="background:${type === 'success' ? '#10b981' : type === 'error' ? '#f43f5e' : type === 'warning' ? '#f59e0b' : 'var(--rc-sky)'}"></div>
      <div class="flex-1">${escapeHtml(msg)}</div>
      <button class="text-slate-600 hover-text-slate-900" aria-label="Close toast">✕</button>
    </div>`;
    wrap.appendChild(el);
    const close = () => { el.remove(); };
    el.querySelector('button')?.addEventListener('click', close);
    setTimeout(close, 4200);
  }

  function setLoading(btn, loading, label = null) {
    if (!btn) return;
    const orig = btn.dataset.origText || btn.textContent;
    if (!btn.dataset.origText) btn.dataset.origText = orig;
    if (loading) {
      btn.disabled = true;
      btn.classList.add('opacity-80', 'cursor-not-allowed');
      btn.innerHTML = `<span class="inline-flex items-center gap-2">
        <span class="h-4 w-4 rounded-full animate-spin spinner-border"></span>
        <span>${escapeHtml(label || 'Loading...')}</span>
      </span>`;
    } else {
      btn.disabled = false;
      btn.classList.remove('opacity-80', 'cursor-not-allowed');
      btn.textContent = orig;
    }
  }

  async function api(url, { method = 'GET', body = null, headers = {}, isForm = false } = {}) {
    const h = { ...headers };
    if (state.csrf) h['X-CSRF-Token'] = state.csrf;
    let b = body;
    if (body && !isForm && !(body instanceof FormData)) {
      h['Content-Type'] = 'application/x-www-form-urlencoded; charset=UTF-8';
      b = new URLSearchParams(body).toString();
    }
    const res = await fetch(url, {
      method,
      headers: h,
      body: method === 'GET' ? null : b,
      credentials: 'same-origin',
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.ok === false) {
      const msg = data.error || `Request failed (${res.status})`;
      throw new Error(msg);
    }
    return data;
  }

  function getIdParam() {
    const u = new URL(location.href);
    return u.searchParams.get('id');
  }

  function wireModal(modalId) {
    const overlay = qs(modalId);
    if (!overlay) return null;
    const panel = overlay.querySelector('[data-modal-panel]');
    const closeBtns = overlay.querySelectorAll('[data-modal-close]');

    const close = () => {
      overlay.classList.add('hidden');
      panel?.classList.remove('rc-open');
      document.body.classList.remove('overflow-hidden');
    };
    const open = () => {
      overlay.classList.remove('hidden');
      document.body.classList.add('overflow-hidden');
      setTimeout(() => panel?.classList.add('rc-open'), 0);
    };

    closeBtns.forEach((b) => b.addEventListener('click', close));
    overlay.addEventListener('click', (e) => {
      if (e.target === overlay) close();
    });
    window.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && !overlay.classList.contains('hidden')) close();
    });

    return { open, close, overlay, panel };
  }

  function ensureFriendListModal() {
    let el = qs('#rcFriendListModal');
    if (el) return el;
    el = document.createElement('div');
    el.id = 'rcFriendListModal';
    el.className = 'hidden fixed inset-0 z-50 modal-overlay p-4';
    el.innerHTML = `
      <div data-modal-panel class="rc-modal rc-shadow max-w-lg w-full mx-auto mt-8 rounded-3xl border border-slate-200 bg-white overflow-hidden">
        <div class="p-5 border-b border-slate-100 flex items-center justify-between">
          <div class="font-extrabold text-slate-900">Connections</div>
          <button data-modal-close class="text-slate-600 hover-text-slate-900" aria-label="Close">✕</button>
        </div>
        <div class="p-4 border-b border-slate-100 flex gap-2">
          <button class="friendTab rc-btn px-4 py-2 rounded-xl text-sm font-semibold" data-tab="friends">Friends</button>
          <button class="friendTab rc-btn px-4 py-2 rounded-xl text-sm font-semibold btn-outline border border-slate-200 rc-btn-outline" data-tab="incoming">Incoming</button>
          <button class="friendTab rc-btn px-4 py-2 rounded-xl text-sm font-semibold btn-outline border border-slate-200 rc-btn-outline" data-tab="outgoing">Outgoing</button>
        </div>
        <div id="rcFriendListBody" class="max-h-60vh overflow-auto p-4"></div>
      </div>
    `;
    document.body.appendChild(el);
    return el;
  }

  function ensureBookmarkModal() {
    let el = qs('#rcBookmarkModal');
    if (el) return el;
    el = document.createElement('div');
    el.id = 'rcBookmarkModal';
    el.className = 'hidden fixed inset-0 z-50 modal-overlay p-4';
    el.innerHTML = `
      <div data-modal-panel class="rc-modal rc-shadow max-w-2xl w-full mx-auto mt-8 rounded-3xl border border-slate-200 bg-white overflow-hidden">
        <div class="p-5 border-b border-slate-100 flex items-center justify-between">
          <div class="font-extrabold text-slate-900">Bookmarked Rooms</div>
          <button data-modal-close class="text-slate-600 hover-text-slate-900" aria-label="Close">✕</button>
        </div>
        <div id="rcBookmarkBody" class="max-h-60vh overflow-auto p-4"></div>
      </div>
    `;
    document.body.appendChild(el);
    return el;
  }

  function renderFriendList() {
    const body = qs('#rcFriendListBody');
    if (!body) return;
    const tab = state.friendListTab || 'friends';
    if (tab === 'friends') {
      const friends = state.notifications.friends || [];
      body.innerHTML = friends.length ? friends.map(f => `
        <div class="rounded-2xl border border-slate-200 bg-white p-4 mb-3">
          <a href="profile.html?id=${f.id}" class="flex items-center gap-3 hover:opacity-90 transition">
            <div class="h-12 w-12 rounded-full flex items-center justify-center text-white font-bold shrink-0" style="background:var(--rc-maroon)">${escapeHtml((f.full_name||'U').slice(0,1))}</div>
            <div class="flex-1 min-w-0">
              <div class="font-semibold text-slate-900 truncate">${escapeHtml(f.full_name)}</div>
              <div class="text-xs text-slate-500">${escapeHtml(f.user_type)} • ${escapeHtml(f.location || '—')}</div>
            </div>
            <span class="text-slate-400">→</span>
          </a>
          ${f.user_type === 'landlord' ? `<a href="search.html?landlord_id=${f.id}" class="mt-2 block text-xs font-semibold rc-link">View their rooms →</a>` : ''}
        </div>
      `).join('') : '<div class="p-5 text-sm text-slate-600">No connections yet. Connect with landlords to see them here.</div>';
    } else if (tab === 'incoming') {
      const inc = state.notifications.incoming || [];
      body.innerHTML = inc.length ? inc.map(r => `
        <div class="rounded-2xl border border-slate-200 bg-white p-4 mb-3">
          <div class="text-sm font-semibold">${escapeHtml(r.requester_name)}</div>
          <div class="text-xs text-slate-600">${escapeHtml(r.requester_email)}</div>
          <div class="mt-2 flex gap-2">
            <button class="rc-btn px-3 py-2 rounded-xl text-sm font-semibold btn-maroon" data-accept="${r.id}">Accept</button>
            <button class="rc-btn px-3 py-2 rounded-xl text-sm font-semibold btn-outline border border-slate-200 rc-btn-outline" data-reject="${r.id}">Reject</button>
          </div>
        </div>
      `).join('') : '<div class="p-5 text-sm text-slate-600">No incoming requests.</div>';
      qsa('[data-accept]', body).forEach(btn => btn.addEventListener('click', async () => {
        try {
          await api('php/handle_notification.php', { method: 'POST', body: { action: 'respond', id: btn.dataset.accept, decision: 'accepted' } });
          toast('success', 'Connection accepted.');
          await refreshFriendList();
        } catch (e) { toast('error', e.message); }
      }));
      qsa('[data-reject]', body).forEach(btn => btn.addEventListener('click', async () => {
        try {
          await api('php/handle_notification.php', { method: 'POST', body: { action: 'respond', id: btn.dataset.reject, decision: 'rejected' } });
          toast('info', 'Request rejected.');
          await refreshFriendList();
        } catch (e) { toast('error', e.message); }
      }));
    } else {
      const out = state.notifications.outgoing || [];
      body.innerHTML = out.length ? out.map(r => `
        <div class="rounded-2xl border border-slate-200 bg-white p-4 mb-3">
          <div class="text-sm font-semibold">${escapeHtml(r.recipient_name)}</div>
          <div class="text-xs text-slate-600">Pending</div>
        </div>
      `).join('') : '<div class="p-5 text-sm text-slate-600">No outgoing requests.</div>';
    }
  }

  async function refreshFriendList(onUpdate) {
    if (!state.me) return;
    try {
      const data = await api('php/handle_notification.php?action=list');
      state.notifications = data.notifications || { incoming: [], outgoing: [], friends: [] };
      state.incomingCount = (state.notifications.incoming || []).length;
      if (state.incomingCount > state.lastIncomingCount && state.lastIncomingCount > 0) {
        toast('info', 'You have new connection requests!');
      }
      state.lastIncomingCount = state.incomingCount;
      renderFriendList();
      if (typeof onUpdate === 'function') onUpdate();
      const dot = qs('#rcNotifDot');
      if (dot) dot.classList.toggle('hidden', state.incomingCount === 0);
    } catch (_) {}
  }

  async function loadBookmarks() {
    const body = qs('#rcBookmarkBody');
    if (!body) return;
    try {
      const data = await api('php/bookmarks.php?action=list');
      const rooms = data.rooms || [];
      body.innerHTML = rooms.length ? rooms.map(r => `
        <a href="details.html?id=${r.id}" class="block rounded-2xl border border-slate-200 bg-white p-4 mb-3 hover:border-slate-300 transition">
          <div class="flex gap-3">
            <img src="${escapeHtml(r.cover_image || '')}" class="h-16 w-20 rounded-xl object-cover border border-slate-200" alt="" />
            <div class="flex-1 min-w-0">
              <div class="font-semibold text-slate-900 truncate">${escapeHtml(r.title)}</div>
              <div class="text-xs text-slate-600 truncate">${escapeHtml(r.location)}</div>
              <div class="text-sm font-bold" style="color:var(--rc-maroon)">NPR ${formatNpr(r.rent_npr)}</div>
            </div>
          </div>
        </a>
      `).join('') : '<div class="p-5 text-sm text-slate-600">No bookmarked rooms yet. Browse rooms and bookmark ones you like.</div>';
    } catch (_) {
      body.innerHTML = '<div class="p-5 text-sm text-slate-600">Failed to load bookmarks.</div>';
    }
  }

  function renderNavbar() {
    const nav = qs('#rcNavbar');
    if (!nav) return;
    const right = qs('#rcNavRight', nav);
    if (!right) return;

    if (!state.me) {
      right.innerHTML = `
        <a href="search.html" class="rc-btn rounded-xl px-4 py-2 text-sm font-semibold btn-outline border border-slate-200 rc-btn-outline">Search Rooms</a>
        <a href="login.html" class="rc-btn rounded-xl px-4 py-2 text-sm font-semibold btn-sky">Login</a>
        <a href="signup.html" class="rc-btn rounded-xl px-4 py-2 text-sm font-semibold btn-maroon">Sign Up</a>
      `;
      return;
    }

    const dashLink = state.me.user_type === 'landlord'
      ? `<a href="dashboard.html" class="rc-btn rounded-xl px-4 py-2 text-sm font-semibold btn-outline border border-slate-200 rc-btn-outline">Dashboard</a>`
      : `<a href="search.html" class="rc-btn rounded-xl px-4 py-2 text-sm font-semibold btn-outline border border-slate-200 rc-btn-outline">Browse</a>`;

    right.innerHTML = `
      ${dashLink}
      <button id="rcFriendListBtn" class="rc-btn rounded-xl px-4 py-2 text-sm font-semibold btn-outline border border-slate-200 rc-btn-outline" title="Connections">
        <span class="inline-flex items-center gap-1">
          <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>
          <span class="hidden sm-block">Friends</span>
        </span>
      </button>
      <a href="search.html?bookmarked=1" id="rcBookmarkBtn" class="rc-btn rounded-xl px-4 py-2 text-sm font-semibold btn-outline border border-slate-200 rc-btn-outline" title="Bookmarks">
        <span class="inline-flex items-center gap-1">
          <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21l-7-5-7 5V5a2 2 0 012-2h10a2 2 0 012 2z"/></svg>
          <span class="hidden sm-block">Bookmarks</span>
        </span>
      </a>
      <div class="relative">
        <button id="rcNotifBtn" class="rc-btn rounded-xl px-3 py-2 btn-outline border border-slate-200 rc-btn-outline" aria-label="Notifications">
          <span class="relative inline-flex">
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M18 8a6 6 0 10-12 0c0 7-3 7-3 7h18s-3 0-3-7"/>
              <path d="M13.73 21a2 2 0 01-3.46 0"/>
            </svg>
            <span id="rcNotifDot" class="hidden absolute dot-notif notif-dot-pos rounded-full" style="background:var(--rc-maroon)"></span>
          </span>
        </button>
        <div id="rcNotifMenu" class="hidden absolute right-0 mt-2 w-340 max-w-92vw rc-shadow-sm bg-white border border-slate-200 rounded-2xl overflow-hidden">
          <div class="px-4 py-3 border-b border-slate-100 flex items-center justify-between">
            <div class="font-semibold">Notifications</div>
            <button id="rcNotifClose" class="text-slate-600 hover-text-slate-900" aria-label="Close">✕</button>
          </div>
          <div id="rcNotifBody" class="max-h-60vh overflow-auto"></div>
        </div>
      </div>
      <div class="relative">
        <button id="rcUserBtn" class="rc-btn rounded-xl px-3 py-2 btn-outline border border-slate-200 rc-btn-outline flex items-center gap-2">
          <span class="h-7 w-7 rounded-full flex items-center justify-center text-white font-bold" style="background:var(--rc-maroon)">${escapeHtml(state.me.full_name?.slice(0,1) || 'U')}</span>
          <span class="hidden sm-block text-sm font-semibold">${escapeHtml(state.me.full_name || '')}</span>
        </button>
        <div id="rcUserMenu" class="hidden absolute right-0 mt-2 w-48 rc-shadow-sm bg-white border border-slate-200 rounded-2xl overflow-hidden">
          <a class="block px-4 py-3 text-sm hover-bg-slate-50" href="profile.html?id=${encodeURIComponent(state.me.id)}">My Profile</a>
          ${state.me.user_type === 'admin' ? `<a class="block px-4 py-3 text-sm hover-bg-slate-50" href="admin.html">Admin Panel</a>` : ''}
          <button id="rcLogout" class="w-full text-left px-4 py-3 text-sm hover-bg-slate-50">Logout</button>
        </div>
      </div>
    `;

    ensureFriendListModal();
    const friendListOverlay = qs('#rcFriendListModal');
    const friendListPanel = friendListOverlay?.querySelector('[data-modal-panel]');
    state.friendListTab = 'friends';

    qs('#rcFriendListBtn')?.addEventListener('click', (e) => {
      e.preventDefault();
      friendListOverlay?.classList.remove('hidden');
      document.body.classList.add('overflow-hidden');
      setTimeout(() => friendListPanel?.classList.add('rc-open'), 0);
      refreshFriendList();
      renderFriendList();
    });

    friendListOverlay?.querySelectorAll('.friendTab').forEach(t => {
      t.addEventListener('click', () => {
        state.friendListTab = t.dataset.tab;
        friendListOverlay?.querySelectorAll('.friendTab').forEach(x => {
          const on = x.dataset.tab === state.friendListTab;
          x.className = 'friendTab rc-btn px-4 py-2 rounded-xl text-sm font-semibold ' + (on ? 'btn-maroon' : 'btn-outline border border-slate-200 rc-btn-outline');
        });
        renderFriendList();
      });
    });

    friendListOverlay?.addEventListener('click', (e) => {
      if (e.target === friendListOverlay) {
        friendListOverlay.classList.add('hidden');
        friendListPanel?.classList.remove('rc-open');
        document.body.classList.remove('overflow-hidden');
      }
    });
    friendListOverlay?.querySelector('[data-modal-close]')?.addEventListener('click', () => {
      friendListOverlay.classList.add('hidden');
      friendListPanel?.classList.remove('rc-open');
      document.body.classList.remove('overflow-hidden');
    });

    const userBtn = qs('#rcUserBtn');
    const userMenu = qs('#rcUserMenu');
    userBtn?.addEventListener('click', () => userMenu?.classList.toggle('hidden'));
    document.addEventListener('click', (e) => {
      if (!userMenu || userMenu.classList.contains('hidden')) return;
      if (userBtn && (userBtn === e.target || userBtn.contains(e.target))) return;
      if (userMenu === e.target || userMenu.contains(e.target)) return;
      userMenu.classList.add('hidden');
    });
    qs('#rcLogout')?.addEventListener('click', async () => {
      try {
        await api('php/login.php', { method: 'POST', body: { action: 'logout' } });
        toast('success', 'Logged out.');
        setTimeout(() => location.href = 'index.html', 400);
      } catch (e) {
        toast('error', e.message || 'Logout failed');
      }
    });

    const notifBtn = qs('#rcNotifBtn');
    const notifMenu = qs('#rcNotifMenu');
    const notifClose = qs('#rcNotifClose');
    const notifBody = qs('#rcNotifBody');

    function renderNotif() {
      if (!notifBody) return;
      const inc = state.notifications.incoming || [];
      const out = state.notifications.outgoing || [];
      const empty = (inc.length + out.length) === 0;
      qs('#rcNotifDot')?.classList.toggle('hidden', inc.length === 0);

      notifBody.innerHTML = empty ? `
        <div class="p-5 text-sm text-slate-600">No connection requests. Check the Friends button for your connections.</div>
      ` : `
        ${inc.length ? `<div class="px-4 pt-4 pb-2 text-xs font-semibold text-slate-500">INCOMING REQUESTS</div>` : ''}
        ${inc.map(r => `
          <div class="px-4 py-3 border-t border-slate-100">
            <div class="text-sm font-semibold">${escapeHtml(r.requester_name)} wants to connect</div>
            <div class="text-xs text-slate-600">${escapeHtml(r.requester_email)}</div>
            <div class="mt-2 flex gap-2">
              <button class="rc-btn px-3 py-2 rounded-xl text-sm font-semibold btn-maroon" data-accept="${r.id}">Accept</button>
              <button class="rc-btn px-3 py-2 rounded-xl text-sm font-semibold btn-outline border border-slate-200 rc-btn-outline" data-reject="${r.id}">Reject</button>
            </div>
          </div>
        `).join('')}
        ${out.length ? `<div class="px-4 pt-4 pb-2 text-xs font-semibold text-slate-500">OUTGOING (PENDING)</div>` : ''}
        ${out.map(r => `
          <div class="px-4 py-3 border-t border-slate-100">
            <div class="text-sm font-semibold">${escapeHtml(r.recipient_name)}</div>
            <div class="text-xs text-slate-600">Waiting for response</div>
          </div>
        `).join('')}
      `;

      qsa('[data-accept]').forEach(btn => {
        btn.addEventListener('click', async () => {
          try {
            await api('php/handle_notification.php', { method: 'POST', body: { action: 'respond', id: btn.dataset.accept, decision: 'accepted' } });
            toast('success', 'Connection accepted!');
            await refreshFriendList();
          } catch (e) { toast('error', e.message); }
        });
      });
      qsa('[data-reject]').forEach(btn => {
        btn.addEventListener('click', async () => {
          try {
            await api('php/handle_notification.php', { method: 'POST', body: { action: 'respond', id: btn.dataset.reject, decision: 'rejected' } });
            toast('info', 'Request rejected.');
            await refreshFriendList();
          } catch (e) { toast('error', e.message); }
        });
      });
    }

    notifBtn?.addEventListener('click', async () => {
      notifMenu?.classList.toggle('hidden');
      userMenu?.classList.add('hidden');
      if (!notifMenu?.classList.contains('hidden')) {
        await refreshFriendList(renderNotif);
      }
    });
    notifClose?.addEventListener('click', () => notifMenu?.classList.add('hidden'));
    document.addEventListener('click', (e) => {
      if (!notifMenu || notifMenu.classList.contains('hidden')) return;
      if (notifBtn && (notifBtn === e.target || notifBtn.contains(e.target))) return;
      if (notifMenu === e.target || notifMenu.contains(e.target)) return;
      notifMenu.classList.add('hidden');
    });

    setInterval(() => refreshFriendList(renderNotif), 12000);
  }

  async function initSession() {
    try {
      const data = await api('php/handle_notification.php?action=session');
      state.me = data.me || null;
      state.csrf = data.csrf || null;
      state.friendsCount = data.friends_count || 0;
      state.incomingCount = data.incoming_count || 0;
      state.lastIncomingCount = state.incomingCount;
      renderNavbar();
    } catch (_) {
      renderNavbar();
    }
  }

  window.RoomChha = {
    state,
    qs,
    qsa,
    api,
    toast,
    setLoading,
    wireModal,
    escapeHtml,
    formatNpr,
    getIdParam,
    initSession,
  };

  document.addEventListener('DOMContentLoaded', () => {
    initSession();
    const yEl = document.getElementById('y');
    if (yEl) yEl.textContent = new Date().getFullYear();
  });
})();
