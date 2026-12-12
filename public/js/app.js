/**
 * DEE MESSAGING - Main Chat Application Controller
 */
(() => {
  const boot = window.DEE_BOOT;
  const $ = (id) => document.getElementById(id);

  const state = {
    me: boot.user,
    scope: 'unlocked', // 'unlocked' | 'locked'
    chatFilter: 'all', // 'all' | 'private' | 'group'
    conversations: [],
    lockedCount: 0,
    hasLockPin: Boolean(boot.user.chat_lock_enabled),
    isLockUnlocked: Boolean(boot.isLockUnlocked),
    activeConvId: null,
    activeConv: null,
    activeGroupMembers: [],
    messages: [],
    stickers: [],
    replyTo: null,
    typingByConv: new Map(), // convId -> Map<userId, { name, timer }>
    myTypingSent: false,
    myTypingTimeout: null,
    pickerTab: 'emojis',
    reactionTargetMsgId: null,
    reportTarget: null,
    retentionHours: boot.retentionHours || 72,
    createGroupMembers: new Map(), // userId -> user object
  };

  // ==========================================================================
  // Initialization
  // ==========================================================================
  async function init() {
    applyTheme(localStorage.getItem('dee_theme') || state.me.theme_mode || 'dark');
    renderMyMiniProfile();
    bindUIEvents();
    bindWebSocketEvents();
    await window.DeeCall.init();

    await Promise.all([loadConversations(), loadStickers()]);
    window.DeeWS.connect();

    // Check URL parameters (Google OAuth Chat Lock recovery or Group Invite link)
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('lock_recovery') === 'ready') {
      openLockModal('recover');
      window.history.replaceState({}, '', window.location.pathname);
    } else if (urlParams.get('join_group')) {
      const inviteCode = urlParams.get('join_group').trim();
      window.history.replaceState({}, '', window.location.pathname);
      if (inviteCode) {
        await joinGroup({ invite_code: inviteCode });
      }
    }
  }

  function applyTheme(mode) {
    const effective = mode === 'system'
      ? (window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark')
      : (mode === 'light' ? 'light' : 'dark');
    document.documentElement.setAttribute('data-theme', effective);
    localStorage.setItem('dee_theme', effective);
    const btn = $('btnThemeToggle');
    if (btn) {
      btn.title = effective === 'dark' ? 'Switch to Light Mode' : 'Switch to Dark Mode';
      btn.innerHTML = effective === 'dark'
        ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>'
        : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>';
    }
  }

  // ==========================================================================
  // UI Event Bindings
  // ==========================================================================
  function bindUIEvents() {
    // Theme toggle
    $('btnThemeToggle')?.addEventListener('click', () => {
      const current = document.documentElement.getAttribute('data-theme') || 'dark';
      const next = current === 'dark' ? 'light' : 'dark';
      applyTheme(next);
      window.DeeApi.post('/profile/update', { theme_mode: next }).catch(() => {});
    });

    // Scope Tabs (Chats vs Locked Chats)
    $('tabUnlocked')?.addEventListener('click', () => switchScope('unlocked'));
    $('tabLocked')?.addEventListener('click', () => switchScope('locked'));

    // Chat Type Filter Pills (All / Direct / Groups)
    document.querySelectorAll('[data-chat-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.chatFilter = btn.getAttribute('data-chat-filter') || 'all';
        document.querySelectorAll('[data-chat-filter]').forEach((b) => {
          b.classList.toggle('active', b === btn);
        });
        renderConversationList();
      });
    });

    // Groups Modal Triggers
    $('btnOpenGroupsModal')?.addEventListener('click', () => openGroupsModal('join'));
    $('btnQuickGroups')?.addEventListener('click', () => openGroupsModal('join'));
    $('btnEmptyJoinGroup')?.addEventListener('click', () => openGroupsModal('join'));
    $('btnEmptyCreateGroup')?.addEventListener('click', () => openGroupsModal('create'));
    $('groupsTabJoin')?.addEventListener('click', () => switchGroupsModalTab('join'));
    $('groupsTabCreate')?.addEventListener('click', () => switchGroupsModalTab('create'));
    $('joinByCodeForm')?.addEventListener('submit', handleJoinByCodeSubmit);
    $('createGroupForm')?.addEventListener('submit', handleCreateGroupSubmit);
    $('btnRefreshPublicGroups')?.addEventListener('click', () => {
      loadDiscoverableGroups($('discoverGroupsSearch')?.value.trim() || '');
    });

    let discoverTimer = null;
    $('discoverGroupsSearch')?.addEventListener('input', (e) => {
      const q = e.target.value.trim();
      clearTimeout(discoverTimer);
      discoverTimer = setTimeout(() => loadDiscoverableGroups(q), 220);
    });

    let createMemberSearchTimer = null;
    $('createGroupMemberSearch')?.addEventListener('input', (e) => {
      const q = e.target.value.trim();
      clearTimeout(createMemberSearchTimer);
      if (!q) {
        $('createGroupMemberResults')?.classList.add('hidden');
        return;
      }
      createMemberSearchTimer = setTimeout(() => searchMembersForGroupCreation(q), 220);
    });

    // Group Details Panel Actions
    $('btnCopyGroupCode')?.addEventListener('click', () => {
      const code = state.activeConv?.group?.invite_code;
      if (code) copyText(code, `Copied group invite code: ${code}`);
    });
    $('btnCopyGroupLink')?.addEventListener('click', () => {
      const code = state.activeConv?.group?.invite_code;
      if (code) {
        const url = `${window.location.origin}${window.location.pathname}?join_group=${encodeURIComponent(code)}`;
        copyText(url, 'Copied group invite link!');
      }
    });
    $('btnRegenerateInvite')?.addEventListener('click', handleRegenerateInvite);
    $('btnOpenEditGroup')?.addEventListener('click', openEditGroupModal);
    $('editGroupForm')?.addEventListener('submit', handleEditGroupSubmit);
    $('groupAvatarFileInput')?.addEventListener('change', handleUploadGroupAvatar);
    $('btnRemoveGroupAvatar')?.addEventListener('click', handleRemoveGroupAvatar);
    $('btnGroupLockToggle')?.addEventListener('click', handleToggleChatLock);
    $('btnGroupMuteToggle')?.addEventListener('click', handleToggleMute);
    $('btnLeaveGroup')?.addEventListener('click', handleLeaveGroup);
    $('btnDeleteGroup')?.addEventListener('click', handleDeleteGroup);

    let addMemberTimer = null;
    $('groupAddMemberInput')?.addEventListener('input', (e) => {
      const q = e.target.value.trim();
      clearTimeout(addMemberTimer);
      if (!q) {
        $('groupAddMemberResults')?.classList.add('hidden');
        return;
      }
      addMemberTimer = setTimeout(() => searchUsersToAddToGroup(q), 220);
    });

    // Search Users & 5-Char Case-Sensitive ID Lookup
    let searchTimer = null;
    $('userSearchInput')?.addEventListener('input', (e) => {
      const q = e.target.value.trim();
      clearTimeout(searchTimer);
      if (!q) {
        $('searchResultsBox').classList.add('hidden');
        return;
      }
      searchTimer = setTimeout(() => performUserSearch(q), 220);
    });

    // Copy own 5-char User ID
    $('btnCopyMyCode')?.addEventListener('click', (e) => {
      e.stopPropagation();
      copyText(state.me.user_code, `Copied your ID: ${state.me.user_code}`);
    });

    // Open Profile Modal
    $('meProfileTrigger')?.addEventListener('click', openProfileModal);
    $('btnNewChatModal')?.addEventListener('click', () => {
      $('userSearchInput')?.focus();
      window.DeeToast.show('Type a 5-character case-sensitive ID (e.g. A7kP2) or name to start chatting.', 'info');
    });

    // Chat Header Actions
    $('btnMobileBack')?.addEventListener('click', () => {
      $('appShell').classList.remove('mobile-chat-open');
    });
    $('btnToggleDetails')?.addEventListener('click', toggleDetailsPanel);
    $('chatPeerTrigger')?.addEventListener('click', toggleDetailsPanel);
    $('btnCloseDetails')?.addEventListener('click', () => $('appShell').classList.add('details-closed'));

    $('btnVoiceCall')?.addEventListener('click', () => {
      if (state.activeConv?.type === 'private' && state.activeConv.peer) {
        window.DeeCall.startCall(state.activeConv.id, state.activeConv.peer, 'voice');
      }
    });
    $('btnVideoCall')?.addEventListener('click', () => {
      if (state.activeConv?.type === 'private' && state.activeConv.peer) {
        window.DeeCall.startCall(state.activeConv.id, state.activeConv.peer, 'video');
      }
    });

    // Composer: Send, Enter key, Typing Indicator
    $('btnSendMsg')?.addEventListener('click', sendCurrentTextMessage);
    $('msgInput')?.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendCurrentTextMessage();
      }
    });
    $('msgInput')?.addEventListener('input', handleComposerTyping);

    // Reply cancel
    $('btnCancelReply')?.addEventListener('click', clearReply);

    // File Upload (Images, Videos, Files)
    $('btnAttachFile')?.addEventListener('click', () => $('fileUploadInput')?.click());
    $('fileUploadInput')?.addEventListener('change', handleFileSelected);

    // Voice Note Recording
    $('btnVoiceRecord')?.addEventListener('click', startVoiceRecording);
    $('btnCancelRecording')?.addEventListener('click', () => {
      window.DeeRecorder.cancel();
      toggleRecordingUI(false);
    });
    $('btnStopSendRecording')?.addEventListener('click', () => {
      window.DeeRecorder.stop();
      toggleRecordingUI(false);
    });

    // Emoji & Sticker Picker
    $('btnTogglePicker')?.addEventListener('click', (e) => {
      e.stopPropagation();
      togglePickerPopover();
    });
    $('pickerTabEmojis')?.addEventListener('click', () => {
      state.pickerTab = 'emojis';
      renderPickerContent();
    });
    $('pickerTabStickers')?.addEventListener('click', () => {
      state.pickerTab = 'stickers';
      renderPickerContent();
    });
    document.addEventListener('click', (e) => {
      const pop = $('pickerPopover');
      if (pop && !pop.classList.contains('hidden') && !pop.contains(e.target) && e.target.id !== 'btnTogglePicker') {
        pop.classList.add('hidden');
      }
    });

    // Details Panel Actions
    $('btnLockToggleChat')?.addEventListener('click', handleToggleChatLock);
    $('btnMuteChat')?.addEventListener('click', handleToggleMute);
    $('btnBlockToggleUser')?.addEventListener('click', handleToggleBlockUser);
    $('btnReportUser')?.addEventListener('click', () => {
      if (state.activeConv?.type === 'private' && state.activeConv.peer) {
        openReportModal(state.activeConv.peer.id, state.activeConv.id, null);
      }
    });
    $('btnCopyPeerCode')?.addEventListener('click', () => {
      if (state.activeConv?.type === 'private' && state.activeConv.peer) {
        copyText(state.activeConv.peer.user_code, `Copied ID: ${state.activeConv.peer.user_code}`);
      }
    });

    // Profile Modal Controls
    $('profileForm')?.addEventListener('submit', saveProfile);
    $('avatarFileInput')?.addEventListener('change', uploadAvatar);
    $('btnRemoveAvatar')?.addEventListener('click', removeAvatar);
    $('btnOpenLockSettings')?.addEventListener('click', () => {
      closeModal('profileModal');
      openLockModal(state.hasLockPin ? 'change' : 'setup');
    });

    // Lock Modal Form
    $('lockForm')?.addEventListener('submit', handleLockFormSubmit);
    $('btnSwitchToRecovery')?.addEventListener('click', () => openLockModal('recover'));
    $('btnRelockNow')?.addEventListener('click', relockVault);

    // Report Modal Form
    $('reportForm')?.addEventListener('submit', submitReport);

    // Logout button
    $('btnLogout')?.addEventListener('click', async () => {
      try {
        window.DeeWS.close();
        await fetch(boot.logoutUrl, {
          method: 'POST',
          headers: { 'X-CSRF-Token': boot.csrfToken, Accept: 'application/json' },
          credentials: 'same-origin',
        });
      } finally {
        window.location.href = boot.loginUrl;
      }
    });

    // Close modals on backdrop click or close button
    document.querySelectorAll('[data-close-modal]').forEach((btn) => {
      btn.addEventListener('click', () => closeModal(btn.getAttribute('data-close-modal')));
    });
    document.querySelectorAll('.modal-backdrop').forEach((bg) => {
      bg.addEventListener('click', (e) => {
        if (e.target === bg) bg.classList.remove('open');
      });
    });
  }

  // ==========================================================================
  // WebSocket Real-Time Handlers
  // ==========================================================================
  function bindWebSocketEvents() {
    window.DeeWS.on('connected', (data) => {
      $('wsStatusDot')?.classList.add('connected');
      $('wsStatusText').textContent = 'Connected';
      if (Array.isArray(data.online_peers)) {
        const onlineSet = new Set(data.online_peers.map(Number));
        state.conversations.forEach((c) => {
          if (c.type === 'private' && c.peer) {
            c.peer.is_online = onlineSet.has(Number(c.peer.id));
          }
        });
        renderConversationList();
        renderActiveChatHeader();
      }
    });

    window.DeeWS.on('disconnected', () => {
      $('wsStatusDot')?.classList.remove('connected');
      $('wsStatusText').textContent = 'Reconnecting...';
    });

    window.DeeWS.on('presence', (data) => {
      const uid = Number(data.user_id);
      let updated = false;
      state.conversations.forEach((c) => {
        if (c.type === 'private' && c.peer && Number(c.peer.id) === uid) {
          c.peer.is_online = Boolean(data.is_online);
          c.peer.last_seen_at = data.last_seen_at || c.peer.last_seen_at;
          updated = true;
        }
      });

      let groupMemberUpdated = false;
      state.activeGroupMembers.forEach((m) => {
        if (Number(m.id) === uid) {
          m.is_online = Boolean(data.is_online);
          m.last_seen_at = data.last_seen_at || m.last_seen_at;
          groupMemberUpdated = true;
        }
      });

      if (groupMemberUpdated && state.activeConv?.type === 'group' && state.activeConv.group) {
        state.activeConv.group.online_count = state.activeGroupMembers.filter((m) => m.is_online).length;
        renderActiveChatHeader();
        renderDetailsPanel();
      }

      if (updated) {
        renderConversationList();
        if (state.activeConv?.type === 'private' && state.activeConv.peer && Number(state.activeConv.peer.id) === uid) {
          state.activeConv.peer.is_online = Boolean(data.is_online);
          state.activeConv.peer.last_seen_at = data.last_seen_at;
          renderActiveChatHeader();
          renderDetailsPanel();
        }
      }
    });

    window.DeeWS.on('typing_start', (data) => {
      const cid = Number(data.conversation_id);
      const uid = Number(data.user_id || 0);
      if (!state.typingByConv.has(cid)) {
        state.typingByConv.set(cid, new Map());
      }
      const convTypers = state.typingByConv.get(cid);
      const existing = convTypers.get(uid);
      if (existing) clearTimeout(existing.timer);
      const timer = setTimeout(() => {
        convTypers.delete(uid);
        if (!convTypers.size) state.typingByConv.delete(cid);
        renderConversationList();
        if (state.activeConvId === cid) renderActiveChatHeader();
      }, 4500);
      convTypers.set(uid, { name: data.display_name || 'Someone', timer });
      renderConversationList();
      if (state.activeConvId === cid) renderActiveChatHeader();
    });

    window.DeeWS.on('typing_stop', (data) => {
      const cid = Number(data.conversation_id);
      const uid = Number(data.user_id || 0);
      const convTypers = state.typingByConv.get(cid);
      if (convTypers) {
        const existing = convTypers.get(uid);
        if (existing) clearTimeout(existing.timer);
        convTypers.delete(uid);
        if (!convTypers.size) state.typingByConv.delete(cid);
      }
      renderConversationList();
      if (state.activeConvId === cid) renderActiveChatHeader();
    });

    window.DeeWS.on('new_message', async (data) => {
      const cid = Number(data.conversation_id);
      const msg = data.message;
      if (!msg) return;

      const isMine = Number(msg.sender_id) === Number(state.me.id);

      // Acknowledge delivery immediately
      if (!isMine && msg.id) {
        window.DeeWS.send({ type: 'message_delivered', message_id: msg.id, conversation_id: cid });
      }

      if (state.activeConvId === cid && !data.is_locked_for_recipient) {
        if (!state.messages.some((m) => Number(m.id) === Number(msg.id))) {
          state.messages.push(msg);
          renderMessages(true);
        }
        if (!isMine) {
          window.DeeApi.post('/messages/read', { conversation_id: cid }).catch(() => {});
        }
      } else if (!isMine && data.notification) {
        // Locked chats automatically have masked title/body from server
        window.DeeToast.show(`${data.notification.title}: ${data.notification.body}`, 'info', 4000);
      }

      await loadConversations();
    });

    window.DeeWS.on('message_status', (data) => {
      const mid = Number(data.message_id);
      const msg = state.messages.find((m) => Number(m.id) === mid);
      if (msg && msg.status !== 'read') {
        msg.status = data.status;
        renderMessages(false);
      }
    });

    window.DeeWS.on('messages_read', (data) => {
      if (state.activeConvId === Number(data.conversation_id) && Array.isArray(data.message_ids)) {
        const set = new Set(data.message_ids.map(Number));
        state.messages.forEach((m) => {
          if (set.has(Number(m.id))) m.status = 'read';
        });
        renderMessages(false);
      }
    });

    window.DeeWS.on('message_reaction', (data) => {
      if (state.activeConvId === Number(data.conversation_id)) {
        const msg = state.messages.find((m) => Number(m.id) === Number(data.message_id));
        if (msg) {
          msg.reactions = data.reactions || [];
          renderMessages(false);
        }
      }
    });

    window.DeeWS.on('message_deleted', (data) => {
      if (state.activeConvId === Number(data.conversation_id)) {
        const msg = state.messages.find((m) => Number(m.id) === Number(data.message_id));
        if (msg) {
          msg.is_deleted = true;
          msg.body = null;
          msg.attachments = [];
          msg.sticker = null;
          msg.reactions = [];
          renderMessages(false);
        }
      }
      loadConversations();
    });

    window.DeeWS.on('messages_expired', (data) => {
      if (state.activeConvId === Number(data.conversation_id) && Array.isArray(data.message_ids)) {
        const expSet = new Set(data.message_ids.map(Number));
        state.messages = state.messages.filter((m) => !expSet.has(Number(m.id)));
        renderMessages(false);
      }
      loadConversations();
    });

    window.DeeWS.on('profile_updated', (data) => {
      if (!data.user) return;
      const uid = Number(data.user.id);
      state.conversations.forEach((c) => {
        if (c.type === 'private' && c.peer && Number(c.peer.id) === uid) {
          Object.assign(c.peer, data.user);
        }
      });
      if (state.activeConv?.type === 'private' && state.activeConv.peer && Number(state.activeConv.peer.id) === uid) {
        Object.assign(state.activeConv.peer, data.user);
        renderActiveChatHeader();
        renderDetailsPanel();
      }
      renderConversationList();
    });

    window.DeeWS.on('badges_updated', (data) => {
      if (Number(data.user_id) === Number(state.me.id)) {
        state.me.badges = data.badges || [];
        renderMyMiniProfile();
        window.DeeToast.show('Your verification badges were updated!', 'success');
      }
    });

    window.DeeWS.on('block_updated', () => {
      loadConversations();
      if (state.activeConvId) openConversation(state.activeConvId);
    });

    window.DeeWS.on('group_updated', async (data) => {
      const cid = Number(data.conversation_id);
      if (data.action === 'added' && data.group_name) {
        window.DeeToast.show(`${data.actor_name || 'Someone'} added you to "${data.group_name}"`, 'success', 4200);
      }
      await loadConversations();
      if (state.activeConvId === cid) {
        await refreshActiveGroupDetails();
      }
    });

    window.DeeWS.on('group_removed', async (data) => {
      const cid = Number(data.conversation_id);
      if (data.reason) {
        window.DeeToast.show(data.reason, 'info', 4500);
      }
      if (state.activeConvId === cid) {
        resetActiveChatToEmpty();
      }
      await loadConversations();
    });
  }

  // ==========================================================================
  // Conversations & Discovery
  // ==========================================================================
  async function switchScope(scope) {
    if (scope === 'locked') {
      if (!state.hasLockPin) {
        openLockModal('setup');
        return;
      }
      if (!state.isLockUnlocked) {
        openLockModal('unlock');
        return;
      }
    }
    state.scope = scope;
    $('tabUnlocked').classList.toggle('active', scope === 'unlocked');
    $('tabLocked').classList.toggle('active', scope === 'locked');
    $('lockedBarActions').classList.toggle('hidden', scope !== 'locked');
    $('chatFilterRow')?.classList.toggle('hidden', scope === 'locked');
    await loadConversations();
  }

  function resetActiveChatToEmpty() {
    state.activeConvId = null;
    state.activeConv = null;
    state.activeGroupMembers = [];
    state.messages = [];
    clearReply();
    $('chatActiveView')?.classList.add('hidden');
    $('chatEmptyState')?.classList.remove('hidden');
    $('appShell')?.classList.remove('mobile-chat-open');
  }

  async function loadConversations() {
    try {
      const res = await window.DeeApi.get('/conversations', { scope: state.scope });
      state.conversations = res.conversations || [];
      state.lockedCount = Number(res.locked_count || 0);
      state.isLockUnlocked = Boolean(res.is_lock_unlocked);
      if (typeof res.has_lock_pin === 'boolean') state.hasLockPin = res.has_lock_pin;

      $('lockedCountBadge').textContent = String(state.lockedCount);
      if (state.activeConvId) {
        const refreshed = state.conversations.find((c) => Number(c.id) === Number(state.activeConvId));
        if (refreshed) {
          state.activeConv = refreshed;
          renderActiveChatHeader();
        }
      }
      renderConversationList();
    } catch (err) {
      if (err.code === 'LOCK_REQUIRED') {
        state.isLockUnlocked = false;
        state.scope = 'unlocked';
        $('tabUnlocked').classList.add('active');
        $('tabLocked').classList.remove('active');
        $('lockedBarActions').classList.add('hidden');
        $('chatFilterRow')?.classList.remove('hidden');
        openLockModal('unlock');
      }
    }
  }

  async function performUserSearch(query) {
    const box = $('searchResultsBox');
    try {
      const [userRes, groupRes] = await Promise.all([
        window.DeeApi.get('/users/search', { q: query }),
        window.DeeApi.get('/groups/discover', { q: query, limit: 8 }).catch(() => ({ groups: [] })),
      ]);
      const users = userRes.users || [];
      const groups = groupRes.groups || [];
      box.classList.remove('hidden');

      if (!users.length && !groups.length) {
        box.innerHTML = `<div style="padding:10px;font-size:0.83rem;color:var(--text-muted);text-align:center;">
          No users or public groups found for <strong>${window.escHtml(query)}</strong>.
        </div>`;
        return;
      }

      const sections = [];

      if (groups.length) {
        sections.push(`<div class="search-section-label">Groups</div>`);
        sections.push(groups.map((g) => `
          <div class="search-result-item" data-search-group="${g.id}" data-search-group-code="${window.escHtml(g.invite_code || '')}" data-search-group-member="${g.is_member ? '1' : '0'}">
            ${renderGroupAvatarHtml(g, 'sm')}
            <div style="flex:1;min-width:0;">
              <div style="font-weight:650;font-size:0.88rem;display:flex;align-items:center;gap:5px;">
                <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${window.escHtml(g.name)}</span>
                <span style="font-size:0.7rem;">${g.is_public ? '🌐' : '🔐'}</span>
              </div>
              <div style="font-size:0.74rem;color:var(--text-muted);display:flex;align-items:center;gap:6px;">
                <span>${g.member_count} ${g.member_count === 1 ? 'member' : 'members'}</span>
                ${g.exact_code_match ? '<span style="color:var(--accent-green);font-weight:700;">Invite match</span>' : ''}
              </div>
            </div>
            <span class="btn ${g.is_member ? 'btn-glass' : 'btn-primary'}" style="padding:5px 11px;font-size:0.76rem;">${g.is_member ? 'Open' : 'Join'}</span>
          </div>
        `).join(''));
      }

      if (users.length) {
        sections.push(`<div class="search-section-label">People</div>`);
        sections.push(users.map((u) => `
          <div class="search-result-item" data-start-user="${u.id}">
            ${renderAvatarHtml(u, 'sm', u.is_online)}
            <div style="flex:1;min-width:0;">
              <div style="font-weight:650;font-size:0.88rem;display:flex;align-items:center;gap:5px;">
                <span>${window.escHtml(u.display_name)}</span>
                ${renderBadgesHtml(u.badges, true)}
              </div>
              <div style="font-size:0.75rem;color:var(--text-muted);display:flex;align-items:center;gap:6px;">
                <span class="code-pill" style="padding:1px 6px;font-size:0.7rem;">${window.escHtml(u.user_code)}</span>
                ${u.exact_code_match ? '<span style="color:var(--accent-green);font-weight:700;">Exact ID match</span>' : ''}
              </div>
            </div>
            <span class="btn btn-primary" style="padding:5px 11px;font-size:0.76rem;">Chat</span>
          </div>
        `).join(''));
      }

      box.innerHTML = sections.join('');

      box.querySelectorAll('[data-start-user]').forEach((el) => {
        el.addEventListener('click', () => startConversationWith(Number(el.getAttribute('data-start-user'))));
      });
      box.querySelectorAll('[data-search-group]').forEach((el) => {
        el.addEventListener('click', async () => {
          const gid = Number(el.getAttribute('data-search-group'));
          const code = el.getAttribute('data-search-group-code') || '';
          const isMember = el.getAttribute('data-search-group-member') === '1';
          $('userSearchInput').value = '';
          $('searchResultsBox').classList.add('hidden');
          if (isMember) {
            await openConversation(gid);
          } else if (code) {
            await joinGroup({ invite_code: code });
          } else {
            await joinGroup({ conversation_id: gid });
          }
        });
      });
    } catch (err) {
      box.classList.add('hidden');
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function startConversationWith(targetUserId) {
    try {
      const res = await window.DeeApi.post('/conversations/start', { user_id: targetUserId });
      $('userSearchInput').value = '';
      $('searchResultsBox').classList.add('hidden');
      const conv = res.conversation;
      if (conv.is_locked && state.scope !== 'locked') {
        await switchScope('locked');
      } else {
        await loadConversations();
      }
      await openConversation(conv.id, conv);
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  function renderConversationList() {
    const list = $('convList');
    if (!list) return;

    const visible = state.scope === 'unlocked' && state.chatFilter !== 'all'
      ? state.conversations.filter((c) => (c.type || 'private') === state.chatFilter)
      : state.conversations;

    if (!visible.length) {
      let emptyMsg = 'No conversations yet. Search by a 5-character User ID or create/join a group!';
      if (state.scope === 'locked') {
        emptyMsg = 'No locked chats yet. Open any conversation details to lock it privately.';
      } else if (state.chatFilter === 'group') {
        emptyMsg = 'You have not joined any groups yet. Click "+ Group" above to create or join one!';
      } else if (state.chatFilter === 'private') {
        emptyMsg = 'No direct messages yet. Search by a 5-character User ID above to start chatting!';
      }
      list.innerHTML = `<div style="padding:36px 18px;text-align:center;color:var(--text-muted);font-size:0.86rem;">
        ${emptyMsg}
      </div>`;
      return;
    }

    list.innerHTML = visible.map((c) => {
      const isActive = Number(c.id) === Number(state.activeConvId);
      const isGroup = c.type === 'group' && c.group;
      const typingLabel = formatTypingText(Number(c.id), isGroup);
      const fallbackPreview = isGroup ? `${c.group.member_count} members` : 'Start a conversation';
      const preview = typingLabel
        ? `<span class="typing-badge"><span class="typing-kbd-icon"><span></span><span></span><span></span></span> ${window.escHtml(typingLabel)}</span>`
        : `<span class="conv-preview">${window.escHtml(c.last_message ? c.last_message.preview : fallbackPreview)}</span>`;

      if (isGroup) {
        return `
          <div class="conv-item ${isActive ? 'active' : ''}" data-conv-id="${c.id}">
            ${renderGroupAvatarHtml(c.group, '', c.group.member_count)}
            <div class="conv-meta">
              <div class="conv-top-line">
                <div class="conv-name">
                  <span>${window.escHtml(c.group.name)}</span>
                  <span title="${c.group.is_public ? 'Public group' : 'Private group'}" style="font-size:0.72rem;opacity:0.8;">${c.group.is_public ? '🌐' : '🔐'}</span>
                  ${c.is_locked ? '<span title="Locked group" style="font-size:0.74rem;">🔒</span>' : ''}
                </div>
                <span class="conv-time">${formatShortTime(c.last_message_at)}</span>
              </div>
              <div class="conv-bottom-line">
                ${preview}
                ${c.unread_count > 0 ? `<span class="unread-pill">${c.unread_count}</span>` : ''}
              </div>
            </div>
          </div>
        `;
      }

      return `
        <div class="conv-item ${isActive ? 'active' : ''}" data-conv-id="${c.id}">
          ${renderAvatarHtml(c.peer, '', c.peer.is_online)}
          <div class="conv-meta">
            <div class="conv-top-line">
              <div class="conv-name">
                <span>${window.escHtml(c.peer.display_name)}</span>
                ${renderBadgesHtml(c.peer.badges, true)}
                ${c.is_locked ? '<span title="Locked chat" style="font-size:0.74rem;">🔒</span>' : ''}
              </div>
              <span class="conv-time">${formatShortTime(c.last_message_at)}</span>
            </div>
            <div class="conv-bottom-line">
              ${preview}
              ${c.unread_count > 0 ? `<span class="unread-pill">${c.unread_count}</span>` : ''}
            </div>
          </div>
        </div>
      `;
    }).join('');

    list.querySelectorAll('[data-conv-id]').forEach((el) => {
      el.addEventListener('click', () => openConversation(Number(el.getAttribute('data-conv-id'))));
    });
  }

  async function openConversation(convId, fallbackConv = null) {
    const conv = state.conversations.find((c) => Number(c.id) === Number(convId)) || fallbackConv;
    if (!conv) return;

    state.activeConvId = Number(conv.id);
    state.activeConv = conv;
    state.activeGroupMembers = [];
    clearReply();

    $('chatEmptyState').classList.add('hidden');
    $('chatActiveView').classList.remove('hidden');
    $('appShell').classList.add('mobile-chat-open');

    renderConversationList();
    renderActiveChatHeader();
    renderDetailsPanel();

    try {
      const promises = [window.DeeApi.get('/messages', { conversation_id: conv.id, limit: 60 })];
      if (conv.type === 'group') {
        promises.push(window.DeeApi.get('/groups/details', { conversation_id: conv.id }));
      }
      const [msgRes, grpRes] = await Promise.all(promises);

      state.messages = msgRes.messages || [];
      if (msgRes.retention_hours) state.retentionHours = msgRes.retention_hours;
      $('retentionBannerText').textContent = `Messages & media auto-delete after ${state.retentionHours} hours (${(state.retentionHours / 24).toFixed(state.retentionHours % 24 === 0 ? 0 : 1)} days).`;

      if (grpRes && grpRes.conversation) {
        state.activeConv = grpRes.conversation;
        state.activeGroupMembers = grpRes.members || [];
        renderActiveChatHeader();
        renderDetailsPanel();
      }

      conv.unread_count = 0;
      renderConversationList();
      renderMessages(true);
    } catch (err) {
      if (err.code === 'LOCK_REQUIRED') {
        openLockModal('unlock');
      } else {
        window.DeeToast.show(err.message, 'error');
      }
    }
  }

  function renderActiveChatHeader() {
    const conv = state.activeConv;
    if (!conv) return;

    const isGroup = conv.type === 'group' && conv.group;
    $('btnVoiceCall')?.classList.toggle('hidden', Boolean(isGroup));
    $('btnVideoCall')?.classList.toggle('hidden', Boolean(isGroup));

    if (isGroup) {
      const g = conv.group;
      $('chatHeaderAvatar').innerHTML = renderGroupAvatarHtml(g, 'sm');
      $('chatPeerName').innerHTML = `<span>${window.escHtml(g.name)}</span> <span class="role-pill" style="font-size:0.65rem;">${g.is_public ? 'Public' : 'Private'}</span>`;

      const typingLabel = formatTypingText(Number(conv.id), true);
      if (typingLabel) {
        $('chatPeerSub').innerHTML = `<span class="typing-badge">
          <span class="typing-kbd-icon"><span></span><span></span><span></span></span>
          <span>${window.escHtml(typingLabel)}</span>
        </span>`;
      } else {
        const memberWord = g.member_count === 1 ? 'member' : 'members';
        const onlinePart = g.online_count > 0
          ? ` · <span style="color:var(--accent-green);font-weight:600;">${g.online_count} online</span>`
          : '';
        $('chatPeerSub').innerHTML = `<span>${g.member_count} ${memberWord}</span>${onlinePart}`;
      }

      $('composerDisabledNotice').classList.add('hidden');
      $('composerNormalWrap').classList.remove('hidden');
      return;
    }

    $('chatHeaderAvatar').innerHTML = renderAvatarHtml(conv.peer, 'sm', conv.peer.is_online);
    $('chatPeerName').innerHTML = `<span>${window.escHtml(conv.peer.display_name)}</span> ${renderBadgesHtml(conv.peer.badges, false)}`;

    const typingLabel = formatTypingText(Number(conv.id), false);
    if (typingLabel) {
      $('chatPeerSub').innerHTML = `<span class="typing-badge">
        <span class="typing-kbd-icon"><span></span><span></span><span></span></span>
        <span>Typing...</span>
      </span>`;
    } else if (conv.peer.is_online) {
      $('chatPeerSub').innerHTML = `<span style="color:var(--accent-green);font-weight:600;">Online</span> · ID ${window.escHtml(conv.peer.user_code)}`;
    } else if (conv.peer.last_seen_at) {
      $('chatPeerSub').textContent = `Last seen ${formatFullTime(conv.peer.last_seen_at)} · ID ${conv.peer.user_code}`;
    } else {
      $('chatPeerSub').textContent = `Offline · ID ${conv.peer.user_code}`;
    }

    // Block notice in composer
    const blocked = conv.blocked_by_me || conv.blocked_by_other;
    $('composerDisabledNotice').classList.toggle('hidden', !blocked);
    $('composerNormalWrap').classList.toggle('hidden', blocked);
    if (blocked) {
      $('composerDisabledNotice').textContent = conv.blocked_by_me
        ? 'You blocked this user. Unblock them in chat details to resume messaging.'
        : 'You cannot send messages in this conversation.';
    }
  }

  function renderDetailsPanel() {
    const conv = state.activeConv;
    if (!conv) return;

    const isGroup = conv.type === 'group' && conv.group;
    $('detailsPanelTitle').textContent = isGroup ? 'Group Info' : 'Contact Info';
    $('directDetailsBody')?.classList.toggle('hidden', Boolean(isGroup));
    $('groupDetailsBody')?.classList.toggle('hidden', !isGroup);

    if (isGroup) {
      const g = conv.group;
      const canManage = g.my_role === 'owner' || g.my_role === 'admin';
      const isOwner = g.my_role === 'owner';

      $('groupDetailsAvatar').innerHTML = renderGroupAvatarHtml(g, 'lg');
      $('groupDetailsName').textContent = g.name;
      $('groupDetailsMeta').innerHTML = `
        <span>${g.is_public ? '🌐 Public Group' : '🔐 Private Group'}</span>
        <span>·</span>
        <span>${g.member_count} ${g.member_count === 1 ? 'member' : 'members'}</span>
      `;
      $('groupDetailsDesc').textContent = g.description || 'No group description set.';
      $('groupDetailsInviteCode').textContent = g.invite_code || '—';

      $('btnOpenEditGroup')?.classList.toggle('hidden', !canManage);
      $('btnRegenerateInvite')?.classList.toggle('hidden', !canManage);
      $('groupAddMemberWrap')?.classList.toggle('hidden', !canManage);
      $('btnDeleteGroup')?.classList.toggle('hidden', !isOwner);

      $('btnGroupLockToggle').textContent = conv.is_locked ? '🔓 Remove Chat Lock' : '🔒 Lock This Group';
      $('btnGroupMuteToggle').textContent = conv.is_muted ? '🔔 Unmute Notifications' : '🔕 Mute Notifications';

      renderGroupMembersList();
      return;
    }

    $('detailsAvatar').innerHTML = renderAvatarHtml(conv.peer, 'lg', conv.peer.is_online);
    $('detailsName').innerHTML = `<span>${window.escHtml(conv.peer.display_name)}</span>`;
    $('detailsBadges').innerHTML = renderBadgesHtml(conv.peer.badges, false);
    $('detailsCode').textContent = conv.peer.user_code;
    $('detailsBio').textContent = conv.peer.bio || 'No bio set.';
    $('detailsStatusText').textContent = conv.peer.is_online
      ? 'Online now'
      : (conv.peer.last_seen_at ? `Last seen ${formatFullTime(conv.peer.last_seen_at)}` : 'Offline');

    $('btnLockToggleChat').textContent = conv.is_locked ? '🔓 Remove Chat Lock' : '🔒 Lock This Chat';
    $('btnMuteChat').textContent = conv.is_muted ? '🔔 Unmute Notifications' : '🔕 Mute Notifications';
    $('btnBlockToggleUser').textContent = conv.blocked_by_me ? '✅ Unblock User' : '🚫 Block User';
  }

  function toggleDetailsPanel() {
    $('appShell').classList.toggle('details-closed');
  }

  // ==========================================================================
  // Messages Rendering & Actions
  // ==========================================================================
  function renderMessages(scrollToBottom = false) {
    const box = $('messagesScroll');
    if (!box) return;

    const wasNearBottom = (box.scrollHeight - box.scrollTop - box.clientHeight) < 140;

    if (!state.messages.length) {
      box.innerHTML = `<div style="margin:auto;text-align:center;color:var(--text-muted);font-size:0.88rem;padding:24px;">
        Say hello! All messages in DEE MESSAGING vanish automatically after ${state.retentionHours} hours.
      </div>`;
      return;
    }

    let lastDateStr = '';
    let lastSenderId = null;
    const isGroupChat = state.activeConv?.type === 'group';
    const htmlParts = [];

    for (const m of state.messages) {
      const dateStr = formatDateHeading(m.created_at);
      if (dateStr !== lastDateStr) {
        htmlParts.push(`<div class="date-divider">${window.escHtml(dateStr)}</div>`);
        lastDateStr = dateStr;
        lastSenderId = null;
      }

      if (m.message_type === 'system') {
        htmlParts.push(`
          <div class="msg-row system-log" data-msg-id="${m.id}">
            <div class="system-pill">${window.escHtml(m.body || 'Group update')} · ${formatClock(m.created_at)}</div>
          </div>
        `);
        lastSenderId = null;
        continue;
      }

      if (m.message_type === 'call') {
        htmlParts.push(`
          <div class="msg-row call-log" data-msg-id="${m.id}">
            <div class="date-divider" style="margin:2px 0;">📞 ${window.escHtml(m.body || 'Call')} · ${formatClock(m.created_at)}</div>
          </div>
        `);
        lastSenderId = null;
        continue;
      }

      const isMine = Number(m.sender_id) === Number(state.me.id);
      const isSticker = m.message_type === 'sticker' && !m.is_deleted && m.sticker;
      const showGroupSender = isGroupChat && !isMine && Number(m.sender_id) !== lastSenderId;
      lastSenderId = Number(m.sender_id);

      let contentHtml = '';
      if (m.is_deleted) {
        contentHtml = '🚫 This message was deleted';
      } else {
        if (m.reply_to) {
          contentHtml += `<div class="msg-reply-quote" data-jump-msg="${m.reply_to.id}">
            <div class="msg-reply-author">${window.escHtml(m.reply_to.sender_name || 'Message')}</div>
            <div>${window.escHtml(m.reply_to.body || `[${m.reply_to.type}]`)}</div>
          </div>`;
        }

        if (isSticker) {
          contentHtml += `<img class="msg-sticker-img" src="${window.escHtml(m.sticker.url)}" alt="${window.escHtml(m.sticker.title)}">`;
        }

        if (Array.isArray(m.attachments) && m.attachments.length) {
          for (const att of m.attachments) {
            if (m.message_type === 'image') {
              contentHtml += `<img class="msg-media-img" src="${window.escHtml(att.url)}" alt="${window.escHtml(att.original_name)}" data-lightbox="${window.escHtml(att.url)}">`;
            } else if (m.message_type === 'video') {
              contentHtml += `<video class="msg-media-video" controls preload="metadata" src="${window.escHtml(att.url)}"></video>`;
            } else if (m.message_type === 'voice') {
              contentHtml += renderVoicePlayerHtml(att);
            } else {
              contentHtml += `<a class="msg-file-card" href="${window.escHtml(att.download_url)}" target="_blank" rel="noopener">
                <span style="font-size:1.35rem;">📎</span>
                <div>
                  <div class="msg-file-name">${window.escHtml(att.original_name)}</div>
                  <div class="msg-file-size">${formatBytes(att.file_size)}</div>
                </div>
              </a>`;
            }
          }
        }

        if (m.body) {
          contentHtml += `<div style="${m.attachments?.length ? 'margin-top:6px;' : ''}">${window.escHtml(m.body)}</div>`;
        }
      }

      const reactionsHtml = renderReactionsHtml(m);
      const receiptHtml = isMine && !m.is_deleted ? renderReceiptHtml(m.status) : '';

      const actionsHtml = !m.is_deleted ? `
        <div class="msg-actions">
          <button class="msg-action-btn" title="React" data-act="react" data-id="${m.id}">😊</button>
          <button class="msg-action-btn" title="Reply" data-act="reply" data-id="${m.id}">↩</button>
          ${m.body ? `<button class="msg-action-btn" title="Copy text" data-act="copy" data-id="${m.id}">📋</button>` : ''}
          ${isMine
            ? `<button class="msg-action-btn" title="Delete" data-act="delete" data-id="${m.id}">🗑</button>`
            : `<button class="msg-action-btn" title="Report message" data-act="report" data-id="${m.id}">🚩</button>`
          }
        </div>
      ` : '';

      const senderHeaderHtml = showGroupSender ? `
        <div class="msg-group-sender" style="color:${getSenderColor(m.sender_id)};">
          <span class="msg-group-sender-avatar">
            ${m.sender_avatar_url
              ? `<img src="${window.escHtml(m.sender_avatar_url)}" alt="${window.escHtml(m.sender_name || '')}">`
              : window.escHtml((m.sender_name || 'U').trim().charAt(0).toUpperCase())}
          </span>
          <span>${window.escHtml(m.sender_name || 'Member')}</span>
        </div>
      ` : '';

      htmlParts.push(`
        <div class="msg-row ${isMine ? 'sent' : 'recv'}" data-msg-id="${m.id}">
          ${senderHeaderHtml}
          <div class="msg-bubble-wrap">
            <div class="msg-bubble ${isSticker ? 'sticker-bubble' : ''} ${m.is_deleted ? 'deleted-bubble' : ''}">${contentHtml}</div>
            ${actionsHtml}
          </div>
          ${reactionsHtml}
          <div class="msg-footer">
            <span>${formatClock(m.created_at)}</span>
            ${receiptHtml}
          </div>
        </div>
      `);
    }

    box.innerHTML = htmlParts.join('');
    bindRenderedMessageEvents(box);

    if (scrollToBottom || wasNearBottom) {
      box.scrollTop = box.scrollHeight;
    }
  }

  function renderVoicePlayerHtml(att) {
    const dur = att.duration_seconds ? formatDuration(att.duration_seconds) : '0:00';
    return `
      <div class="voice-player" data-voice-src="${window.escHtml(att.url)}">
        <button type="button" class="voice-play-btn" data-voice-toggle>▶</button>
        <div class="voice-track">
          <input type="range" class="voice-progress" min="0" max="100" value="0" data-voice-seek>
          <div class="voice-meta-row">
            <span data-voice-time>${dur}</span>
            <a class="voice-dl-link" href="${window.escHtml(att.download_url)}" download title="Download voice note">⬇ Save</a>
          </div>
        </div>
        <audio preload="metadata" src="${window.escHtml(att.url)}"></audio>
      </div>
    `;
  }

  function renderReactionsHtml(msg) {
    if (!Array.isArray(msg.reactions) || !msg.reactions.length) return '';
    const grouped = new Map();
    for (const r of msg.reactions) {
      const entry = grouped.get(r.emoji) || { count: 0, mine: false };
      entry.count++;
      if (Number(r.user_id) === Number(state.me.id)) entry.mine = true;
      grouped.set(r.emoji, entry);
    }
    const chips = [];
    grouped.forEach((info, emoji) => {
      chips.push(`<button type="button" class="reaction-chip ${info.mine ? 'mine' : ''}" data-quick-react="${msg.id}" data-emoji="${window.escHtml(emoji)}">
        <span>${emoji}</span><span>${info.count}</span>
      </button>`);
    });
    return `<div class="msg-reactions">${chips.join('')}</div>`;
  }

  function renderReceiptHtml(status) {
    if (status === 'read') return '<span class="receipt-icon read" title="Read">✓✓</span>';
    if (status === 'delivered') return '<span class="receipt-icon" title="Delivered">✓✓</span>';
    return '<span class="receipt-icon" title="Sent">✓</span>';
  }

  function bindRenderedMessageEvents(container) {
    container.querySelectorAll('[data-act]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const act = btn.getAttribute('data-act');
        const id = Number(btn.getAttribute('data-id'));
        const msg = state.messages.find((m) => Number(m.id) === id);
        if (!msg) return;

        if (act === 'reply') setReply(msg);
        else if (act === 'copy') copyText(msg.body || '', 'Message copied to clipboard');
        else if (act === 'delete') deleteMessage(id);
        else if (act === 'react') openReactionPicker(id);
        else if (act === 'report') openReportModal(msg.sender_id, msg.conversation_id, msg.id);
      });
    });

    container.querySelectorAll('[data-quick-react]').forEach((btn) => {
      btn.addEventListener('click', () => {
        sendReaction(Number(btn.getAttribute('data-quick-react')), btn.getAttribute('data-emoji'));
      });
    });

    container.querySelectorAll('[data-lightbox]').forEach((img) => {
      img.addEventListener('click', () => {
        $('lightboxImg').src = img.getAttribute('data-lightbox');
        $('lightboxModal').classList.add('open');
      });
    });

    container.querySelectorAll('[data-jump-msg]').forEach((el) => {
      el.addEventListener('click', () => {
        const target = container.querySelector(`[data-msg-id="${el.getAttribute('data-jump-msg')}"]`);
        if (target) {
          target.scrollIntoView({ behavior: 'smooth', block: 'center' });
          target.style.filter = 'brightness(1.35)';
          setTimeout(() => (target.style.filter = ''), 900);
        }
      });
    });

    // Bind custom Voice Note players
    container.querySelectorAll('.voice-player').forEach((player) => {
      const audio = player.querySelector('audio');
      const toggleBtn = player.querySelector('[data-voice-toggle]');
      const seek = player.querySelector('[data-voice-seek]');
      const timeLabel = player.querySelector('[data-voice-time]');
      if (!audio || !toggleBtn || !seek) return;

      toggleBtn.addEventListener('click', () => {
        if (audio.paused) {
          document.querySelectorAll('.voice-player audio').forEach((other) => {
            if (other !== audio && !other.paused) other.pause();
          });
          audio.play().catch(() => {});
        } else {
          audio.pause();
        }
      });
      audio.addEventListener('play', () => (toggleBtn.textContent = '⏸'));
      audio.addEventListener('pause', () => (toggleBtn.textContent = '▶'));
      audio.addEventListener('ended', () => {
        toggleBtn.textContent = '▶';
        seek.value = '0';
      });
      audio.addEventListener('timeupdate', () => {
        if (audio.duration && isFinite(audio.duration)) {
          seek.value = String((audio.currentTime / audio.duration) * 100);
          timeLabel.textContent = `${formatDuration(audio.currentTime)} / ${formatDuration(audio.duration)}`;
        }
      });
      seek.addEventListener('input', () => {
        if (audio.duration && isFinite(audio.duration)) {
          audio.currentTime = (Number(seek.value) / 100) * audio.duration;
        }
      });
    });
  }

  // ==========================================================================
  // Sending Messages, Attachments, Stickers, Voice Notes, Reactions
  // ==========================================================================
  async function sendCurrentTextMessage() {
    if (!state.activeConvId) return;
    const input = $('msgInput');
    const text = input.value.trim();
    if (!text) return;

    input.value = '';
    input.style.height = 'auto';
    stopMyTyping();

    const replyId = state.replyTo ? state.replyTo.id : null;
    clearReply();

    try {
      const res = await window.DeeApi.post('/messages/send', {
        conversation_id: state.activeConvId,
        message_type: 'text',
        body: text,
        reply_to_message_id: replyId,
      });
      if (res.message && !state.messages.some((m) => Number(m.id) === Number(res.message.id))) {
        state.messages.push(res.message);
        renderMessages(true);
      }
      loadConversations();
    } catch (err) {
      input.value = text;
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function sendSticker(stickerId) {
    if (!state.activeConvId) return;
    $('pickerPopover').classList.add('hidden');
    const replyId = state.replyTo ? state.replyTo.id : null;
    clearReply();

    try {
      const res = await window.DeeApi.post('/messages/send', {
        conversation_id: state.activeConvId,
        message_type: 'sticker',
        sticker_id: stickerId,
        reply_to_message_id: replyId,
      });
      if (res.message && !state.messages.some((m) => Number(m.id) === Number(res.message.id))) {
        state.messages.push(res.message);
        renderMessages(true);
      }
      loadConversations();
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function handleFileSelected(e) {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file || !state.activeConvId) return;

    const formData = new FormData();
    formData.append('conversation_id', String(state.activeConvId));
    formData.append('file', file);
    if (state.replyTo) formData.append('reply_to_message_id', String(state.replyTo.id));
    const caption = $('msgInput').value.trim();
    if (caption) {
      formData.append('body', caption);
      $('msgInput').value = '';
    }
    clearReply();

    window.DeeToast.show(`Uploading ${file.name}...`, 'info', 2200);
    try {
      const res = await window.DeeApi.upload('/messages/upload', formData);
      if (res.message && !state.messages.some((m) => Number(m.id) === Number(res.message.id))) {
        state.messages.push(res.message);
        renderMessages(true);
      }
      loadConversations();
    } catch (err) {
      window.DeeToast.show(err.message, 'error', 4500);
    }
  }

  async function startVoiceRecording() {
    if (!state.activeConvId) return;
    try {
      toggleRecordingUI(true);
      await window.DeeRecorder.start(
        (label) => { $('recordingTimer').textContent = label; },
        async ({ blob, durationSec, filename }) => {
          const formData = new FormData();
          formData.append('conversation_id', String(state.activeConvId));
          formData.append('attachment_kind', 'voice');
          formData.append('duration_seconds', String(durationSec));
          formData.append('file', blob, filename);
          if (state.replyTo) formData.append('reply_to_message_id', String(state.replyTo.id));
          clearReply();

          try {
            const res = await window.DeeApi.upload('/messages/upload', formData);
            if (res.message && !state.messages.some((m) => Number(m.id) === Number(res.message.id))) {
              state.messages.push(res.message);
              renderMessages(true);
            }
            loadConversations();
          } catch (err) {
            window.DeeToast.show(err.message, 'error');
          }
        }
      );
    } catch (err) {
      toggleRecordingUI(false);
      window.DeeToast.show(err.message || 'Microphone access denied.', 'error');
    }
  }

  function toggleRecordingUI(isRecording) {
    $('composerNormalWrap').classList.toggle('hidden', isRecording);
    $('recordingBar').classList.toggle('hidden', !isRecording);
  }

  function handleComposerTyping() {
    const input = $('msgInput');
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, 120) + 'px';

    if (!state.activeConvId) return;
    if (!state.myTypingSent) {
      state.myTypingSent = true;
      window.DeeWS.send({ type: 'typing_start', conversation_id: state.activeConvId });
    }
    clearTimeout(state.myTypingTimeout);
    state.myTypingTimeout = setTimeout(stopMyTyping, 2600);
  }

  function stopMyTyping() {
    if (state.myTypingSent && state.activeConvId) {
      window.DeeWS.send({ type: 'typing_stop', conversation_id: state.activeConvId });
    }
    state.myTypingSent = false;
    clearTimeout(state.myTypingTimeout);
  }

  function setReply(msg) {
    state.replyTo = msg;
    $('replyBanner').classList.remove('hidden');
    $('replyBannerAuthor').textContent = `Replying to ${msg.sender_name || 'Message'}`;
    $('replyBannerText').textContent = msg.body || `[${msg.message_type}]`;
    $('msgInput')?.focus();
  }

  function clearReply() {
    state.replyTo = null;
    $('replyBanner')?.classList.add('hidden');
  }

  function openReactionPicker(messageId) {
    state.reactionTargetMsgId = messageId;
    const modal = $('reactionModal');
    const grid = $('reactionQuickGrid');
    grid.innerHTML = window.DeeEmojis.quickReactions.map((em) =>
      `<button type="button" class="emoji-btn" style="font-size:1.75rem;" data-pick-react="${em}">${em}</button>`
    ).join('');
    grid.querySelectorAll('[data-pick-react]').forEach((btn) => {
      btn.addEventListener('click', () => {
        sendReaction(state.reactionTargetMsgId, btn.getAttribute('data-pick-react'));
        closeModal('reactionModal');
      });
    });
    modal.classList.add('open');
  }

  async function sendReaction(messageId, emoji) {
    try {
      const res = await window.DeeApi.post('/messages/react', { message_id: messageId, emoji });
      const msg = state.messages.find((m) => Number(m.id) === Number(messageId));
      if (msg) {
        msg.reactions = res.reactions || [];
        renderMessages(false);
      }
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function deleteMessage(messageId) {
    if (!confirm('Delete this message for everyone?')) return;
    try {
      await window.DeeApi.post('/messages/delete', { message_id: messageId });
      const msg = state.messages.find((m) => Number(m.id) === Number(messageId));
      if (msg) {
        msg.is_deleted = true;
        msg.body = null;
        msg.attachments = [];
        msg.sticker = null;
        msg.reactions = [];
        renderMessages(false);
      }
      loadConversations();
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  // ==========================================================================
  // Emoji & Sticker Picker
  // ==========================================================================
  async function loadStickers() {
    try {
      const res = await window.DeeApi.get('/stickers');
      state.stickers = res.stickers || [];
    } catch {
      state.stickers = [];
    }
  }

  function togglePickerPopover() {
    const pop = $('pickerPopover');
    const willOpen = pop.classList.contains('hidden');
    pop.classList.toggle('hidden', !willOpen);
    if (willOpen) renderPickerContent();
  }

  function renderPickerContent() {
    $('pickerTabEmojis').classList.toggle('active', state.pickerTab === 'emojis');
    $('pickerTabStickers').classList.toggle('active', state.pickerTab === 'stickers');
    const body = $('pickerBody');

    if (state.pickerTab === 'emojis') {
      body.innerHTML = Object.entries(window.DeeEmojis.categories).map(([cat, list]) => `
        <div style="font-size:0.74rem;font-weight:700;color:var(--text-muted);margin:6px 0;">${cat}</div>
        <div class="emoji-grid">
          ${list.map((em) => `<button type="button" class="emoji-btn" data-insert-emoji="${em}">${em}</button>`).join('')}
        </div>
      `).join('');

      body.querySelectorAll('[data-insert-emoji]').forEach((btn) => {
        btn.addEventListener('click', () => {
          const inp = $('msgInput');
          inp.value += btn.getAttribute('data-insert-emoji');
          inp.focus();
        });
      });
    } else {
      body.innerHTML = `<div class="sticker-grid">
        ${state.stickers.map((s) => `
          <button type="button" class="sticker-tile" data-send-sticker="${s.id}">
            <img src="${window.escHtml(s.url)}" alt="${window.escHtml(s.title)}">
            <span>${window.escHtml(s.title)}</span>
          </button>
        `).join('')}
      </div>`;

      body.querySelectorAll('[data-send-sticker]').forEach((btn) => {
        btn.addEventListener('click', () => sendSticker(Number(btn.getAttribute('data-send-sticker'))));
      });
    }
  }

  // ==========================================================================
  // Chat Locking & Privacy
  // ==========================================================================
  function openLockModal(mode) {
    const modal = $('lockModal');
    modal.dataset.mode = mode;
    $('lockRecoveryOutput').classList.add('hidden');
    $('lockForm').reset();

    const titles = {
      setup: 'Set Up Chat Lock PIN',
      unlock: 'Unlock Locked Chats',
      change: 'Update Chat Lock PIN',
      recover: 'Recover & Reset Chat Lock PIN',
    };
    $('lockModalTitle').textContent = titles[mode] || 'Chat Lock';
    $('lockCurrentPinWrap').classList.toggle('hidden', mode !== 'change');
    $('lockRecoveryCodeWrap').classList.toggle('hidden', mode !== 'recover');
    $('lockGoogleRecoverLink').classList.toggle('hidden', mode !== 'recover');
    $('btnSwitchToRecovery').classList.toggle('hidden', mode !== 'unlock');
    $('lockPinLabel').textContent = mode === 'unlock' ? 'Enter Chat Lock PIN' : 'New Chat Lock PIN (4-12 chars)';
    $('lockSubmitBtn').textContent = mode === 'unlock' ? 'Unlock Chats' : 'Save PIN';

    modal.classList.add('open');
  }

  async function handleLockFormSubmit(e) {
    e.preventDefault();
    const mode = $('lockModal').dataset.mode;
    const pin = $('lockPinInput').value.trim();
    const currentPin = $('lockCurrentPinInput').value.trim();
    const recoveryCode = $('lockRecoveryCodeInput').value.trim();

    try {
      if (mode === 'unlock') {
        await window.DeeApi.post('/locks/unlock', { pin });
        state.isLockUnlocked = true;
        closeModal('lockModal');
        await switchScope('locked');
        window.DeeToast.show('Locked chats unlocked.', 'success');
      } else if (mode === 'setup' || mode === 'change') {
        const res = await window.DeeApi.post('/locks/setup-pin', {
          pin,
          current_pin: mode === 'change' ? currentPin : undefined,
        });
        state.hasLockPin = true;
        state.isLockUnlocked = true;
        $('lockRecoveryValue').textContent = res.recovery_code;
        $('lockRecoveryOutput').classList.remove('hidden');
        window.DeeToast.show('Chat Lock PIN saved! Copy your recovery code.', 'success', 5000);
      } else if (mode === 'recover') {
        const res = await window.DeeApi.post('/locks/recover', {
          new_pin: pin,
          recovery_code: recoveryCode,
        });
        state.hasLockPin = true;
        state.isLockUnlocked = true;
        $('lockRecoveryValue').textContent = res.recovery_code;
        $('lockRecoveryOutput').classList.remove('hidden');
        window.DeeToast.show('Chat Lock PIN reset successfully!', 'success', 5000);
      }
    } catch (err) {
      window.DeeToast.show(err.message, 'error', 4500);
    }
  }

  async function relockVault() {
    await window.DeeApi.post('/locks/relock', {});
    state.isLockUnlocked = false;
    if (state.activeConv?.is_locked) {
      state.activeConvId = null;
      state.activeConv = null;
      $('chatActiveView').classList.add('hidden');
      $('chatEmptyState').classList.remove('hidden');
    }
    await switchScope('unlocked');
    window.DeeToast.show('Locked chats vault secured.', 'info');
  }

  async function handleToggleChatLock() {
    if (!state.activeConv) return;
    const conv = state.activeConv;

    if (!conv.is_locked) {
      if (!state.hasLockPin) {
        openLockModal('setup');
        window.DeeToast.show('Create a Chat Lock PIN first, then lock this chat.', 'info');
        return;
      }
      try {
        await window.DeeApi.post('/locks/conversation/lock', { conversation_id: conv.id });
        window.DeeToast.show('Conversation moved to Locked Chats.', 'success');
        state.activeConvId = null;
        state.activeConv = null;
        $('chatActiveView').classList.add('hidden');
        $('chatEmptyState').classList.remove('hidden');
        await loadConversations();
      } catch (err) {
        window.DeeToast.show(err.message, 'error');
      }
    } else {
      try {
        await window.DeeApi.post('/locks/conversation/unlock', { conversation_id: conv.id });
        window.DeeToast.show('Chat lock removed. Moved back to main inbox.', 'success');
        conv.is_locked = false;
        await switchScope('unlocked');
        await openConversation(conv.id);
      } catch (err) {
        window.DeeToast.show(err.message, 'error');
      }
    }
  }

  async function handleToggleMute() {
    if (!state.activeConv) return;
    try {
      const res = await window.DeeApi.post('/conversations/mute', { conversation_id: state.activeConv.id });
      state.activeConv.is_muted = Boolean(res.is_muted);
      renderDetailsPanel();
      window.DeeToast.show(res.is_muted ? 'Conversation muted.' : 'Conversation unmuted.', 'info');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function handleToggleBlockUser() {
    if (!state.activeConv || state.activeConv.type !== 'private' || !state.activeConv.peer) return;
    const peer = state.activeConv.peer;
    const endpoint = state.activeConv.blocked_by_me ? '/users/unblock' : '/users/block';
    try {
      const res = await window.DeeApi.post(endpoint, { user_id: peer.id });
      state.activeConv.blocked_by_me = Boolean(res.blocked);
      renderActiveChatHeader();
      renderDetailsPanel();
      window.DeeToast.show(res.blocked ? `${peer.display_name} blocked.` : `${peer.display_name} unblocked.`, 'info');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  // ==========================================================================
  // Groups: Create, Discover, Join & Manage
  // ==========================================================================
  function openGroupsModal(initialTab = 'join') {
    $('groupsModal')?.classList.add('open');
    switchGroupsModalTab(initialTab);
  }

  function switchGroupsModalTab(tab) {
    const isCreate = tab === 'create';
    $('groupsTabJoin')?.classList.toggle('active', !isCreate);
    $('groupsTabCreate')?.classList.toggle('active', isCreate);
    $('groupsPaneJoin')?.classList.toggle('hidden', isCreate);
    $('createGroupForm')?.classList.toggle('hidden', !isCreate);

    if (isCreate) {
      $('createGroupForm')?.reset();
      state.createGroupMembers.clear();
      renderSelectedCreationMembers();
      $('createGroupMemberResults')?.classList.add('hidden');
      $('createGroupName')?.focus();
    } else {
      loadDiscoverableGroups($('discoverGroupsSearch')?.value.trim() || '');
    }
  }

  async function loadDiscoverableGroups(query = '') {
    const list = $('discoverGroupsList');
    if (!list) return;
    list.innerHTML = `<div style="padding:18px;text-align:center;color:var(--text-muted);font-size:0.84rem;">Loading groups...</div>`;

    try {
      const res = await window.DeeApi.get('/groups/discover', { q: query, limit: 35 });
      const groups = res.groups || [];
      if (!groups.length) {
        list.innerHTML = `<div style="padding:20px 12px;text-align:center;color:var(--text-muted);font-size:0.84rem;">
          ${query
            ? `No public groups matched "<strong>${window.escHtml(query)}</strong>". Have a private invite code? Paste it above!`
            : 'No public groups yet. Switch to "Create Group" to start the first one!'}
        </div>`;
        return;
      }

      list.innerHTML = groups.map((g) => `
        <div class="discover-group-card">
          ${renderGroupAvatarHtml(g, '', g.member_count)}
          <div class="discover-group-info">
            <div class="discover-group-name">
              <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${window.escHtml(g.name)}</span>
              <span class="role-pill" style="font-size:0.62rem;">${g.is_public ? 'Public' : 'Private'}</span>
            </div>
            ${g.description ? `<div class="discover-group-desc">${window.escHtml(g.description)}</div>` : ''}
            <div class="discover-group-stats">
              <span>${g.member_count} ${g.member_count === 1 ? 'member' : 'members'}</span>
              ${g.online_count > 0 ? `<span style="color:var(--accent-green);">● ${g.online_count} online</span>` : ''}
            </div>
          </div>
          ${g.is_member
            ? `<button type="button" class="btn btn-glass" style="padding:6px 13px;font-size:0.78rem;" data-open-existing-group="${g.id}">Open</button>`
            : `<button type="button" class="btn btn-primary" style="padding:6px 14px;font-size:0.78rem;" data-join-group-id="${g.id}" data-join-group-code="${window.escHtml(g.invite_code || '')}">Join</button>`
          }
        </div>
      `).join('');

      list.querySelectorAll('[data-open-existing-group]').forEach((btn) => {
        btn.addEventListener('click', async () => {
          closeModal('groupsModal');
          await openConversation(Number(btn.getAttribute('data-open-existing-group')));
        });
      });

      list.querySelectorAll('[data-join-group-id]').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const gid = Number(btn.getAttribute('data-join-group-id'));
          const code = btn.getAttribute('data-join-group-code') || '';
          btn.disabled = true;
          btn.textContent = 'Joining...';
          await joinGroup(code ? { invite_code: code } : { conversation_id: gid });
        });
      });
    } catch (err) {
      list.innerHTML = `<div style="padding:16px;text-align:center;color:var(--accent-red);font-size:0.84rem;">${window.escHtml(err.message)}</div>`;
    }
  }

  async function handleJoinByCodeSubmit(e) {
    e.preventDefault();
    const input = $('joinGroupCodeInput');
    const code = input.value.trim();
    if (!code) return;
    const ok = await joinGroup({ invite_code: code });
    if (ok) input.value = '';
  }

  async function joinGroup(payload) {
    try {
      const res = await window.DeeApi.post('/groups/join', payload);
      closeModal('groupsModal');
      const conv = res.conversation;
      if (conv.is_locked && state.scope !== 'locked') {
        await switchScope('locked');
      } else {
        if (state.scope === 'locked') {
          await switchScope('unlocked');
        } else {
          await loadConversations();
        }
      }
      await openConversation(conv.id, conv);
      window.DeeToast.show(
        res.already_member
          ? `Opened "${conv.group?.name || 'Group'}"`
          : `Joined "${conv.group?.name || 'Group'}"!`,
        'success'
      );
      return true;
    } catch (err) {
      window.DeeToast.show(err.message, 'error', 4200);
      loadDiscoverableGroups($('discoverGroupsSearch')?.value.trim() || '');
      return false;
    }
  }

  async function searchMembersForGroupCreation(query) {
    const box = $('createGroupMemberResults');
    if (!box) return;
    try {
      const res = await window.DeeApi.get('/users/search', { q: query });
      const users = (res.users || []).filter((u) => !state.createGroupMembers.has(Number(u.id)));
      box.classList.remove('hidden');
      if (!users.length) {
        box.innerHTML = `<div style="padding:8px;font-size:0.8rem;color:var(--text-muted);text-align:center;">No matching users to add.</div>`;
        return;
      }
      box.innerHTML = users.map((u) => `
        <div class="search-result-item" style="padding:7px 8px;" data-pick-create-member="${u.id}">
          ${renderAvatarHtml(u, 'sm', u.is_online)}
          <div style="flex:1;min-width:0;">
            <div style="font-weight:650;font-size:0.84rem;">${window.escHtml(u.display_name)}</div>
            <div style="font-size:0.72rem;color:var(--text-muted);">${window.escHtml(u.user_code)}</div>
          </div>
          <span class="btn btn-glass" style="padding:3px 9px;font-size:0.74rem;">+ Add</span>
        </div>
      `).join('');

      box.querySelectorAll('[data-pick-create-member]').forEach((el) => {
        el.addEventListener('click', () => {
          const uid = Number(el.getAttribute('data-pick-create-member'));
          const userObj = users.find((u) => Number(u.id) === uid);
          if (userObj) {
            state.createGroupMembers.set(uid, userObj);
            renderSelectedCreationMembers();
            $('createGroupMemberSearch').value = '';
            box.classList.add('hidden');
          }
        });
      });
    } catch {
      box.classList.add('hidden');
    }
  }

  function renderSelectedCreationMembers() {
    const wrap = $('createGroupSelectedMembers');
    if (!wrap) return;
    const chips = [];
    state.createGroupMembers.forEach((u, uid) => {
      chips.push(`
        <span class="member-chip">
          <span>${window.escHtml(u.display_name)}</span>
          <button type="button" data-remove-create-member="${uid}" title="Remove">✕</button>
        </span>
      `);
    });
    wrap.innerHTML = chips.join('');
    wrap.querySelectorAll('[data-remove-create-member]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.createGroupMembers.delete(Number(btn.getAttribute('data-remove-create-member')));
        renderSelectedCreationMembers();
      });
    });
  }

  async function handleCreateGroupSubmit(e) {
    e.preventDefault();
    const name = $('createGroupName').value.trim();
    const description = $('createGroupDesc').value.trim();
    const visRadio = document.querySelector('input[name="groupVisibility"]:checked');
    const isPublic = !visRadio || visRadio.value === 'public';
    const memberIds = Array.from(state.createGroupMembers.keys());

    const submitBtn = $('btnCreateGroupSubmit');
    if (submitBtn) submitBtn.disabled = true;

    try {
      const res = await window.DeeApi.post('/groups/create', {
        name,
        description,
        is_public: isPublic,
        member_ids: memberIds,
      });
      closeModal('groupsModal');
      if (state.scope === 'locked') {
        await switchScope('unlocked');
      } else {
        await loadConversations();
      }
      await openConversation(res.conversation.id, res.conversation);
      window.DeeToast.show(`Group "${name}" created!`, 'success');
    } catch (err) {
      window.DeeToast.show(err.message, 'error', 4200);
    } finally {
      if (submitBtn) submitBtn.disabled = false;
    }
  }

  async function refreshActiveGroupDetails() {
    if (!state.activeConv || state.activeConv.type !== 'group') return;
    try {
      const res = await window.DeeApi.get('/groups/details', { conversation_id: state.activeConv.id });
      if (res.conversation) {
        state.activeConv = res.conversation;
        state.activeGroupMembers = res.members || [];
        renderActiveChatHeader();
        renderDetailsPanel();
      }
    } catch {
      // ignore if user left or removed
    }
  }

  function renderGroupMembersList() {
    const wrap = $('groupMembersList');
    const heading = $('groupMembersHeading');
    if (!wrap || !state.activeConv?.group) return;

    const members = state.activeGroupMembers || [];
    const myRole = state.activeConv.group.my_role;
    if (heading) {
      heading.textContent = `Members (${members.length || state.activeConv.group.member_count})`;
    }

    if (!members.length) {
      wrap.innerHTML = `<div style="font-size:0.8rem;color:var(--text-muted);padding:6px 0;">Loading members...</div>`;
      return;
    }

    wrap.innerHTML = members.map((m) => {
      const isMe = Number(m.id) === Number(state.me.id);
      const roleBadge = m.role === 'owner'
        ? '<span class="role-pill owner">Owner</span>'
        : (m.role === 'admin' ? '<span class="role-pill">Admin</span>' : '');
      const canPromote = myRole === 'owner' && !isMe && m.role === 'member';
      const canDemote = myRole === 'owner' && !isMe && m.role === 'admin';
      const canRemove = !isMe && (
        (myRole === 'owner' && m.role !== 'owner') ||
        (myRole === 'admin' && m.role === 'member')
      );

      return `
        <div class="group-member-row">
          ${renderAvatarHtml(m, 'sm', m.is_online)}
          <div class="group-member-info">
            <div class="group-member-name">
              <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${window.escHtml(m.display_name)}${isMe ? ' (You)' : ''}</span>
              ${renderBadgesHtml(m.badges, true)}
              ${roleBadge}
            </div>
            <div class="group-member-sub">
              <span>${window.escHtml(m.user_code)}</span>
              ${m.is_online ? '<span style="color:var(--accent-green);">· Online</span>' : ''}
            </div>
          </div>
          <div class="group-member-actions">
            ${!isMe ? `<button type="button" class="msg-action-btn" title="Direct Message" data-dm-member="${m.id}">💬</button>` : ''}
            ${canPromote ? `<button type="button" class="msg-action-btn" title="Make Admin" data-role-member="${m.id}" data-role-next="admin">⬆</button>` : ''}
            ${canDemote ? `<button type="button" class="msg-action-btn" title="Remove Admin" data-role-member="${m.id}" data-role-next="member">⬇</button>` : ''}
            ${canRemove ? `<button type="button" class="msg-action-btn" title="Remove from Group" data-kick-member="${m.id}" data-kick-name="${window.escHtml(m.display_name)}">✕</button>` : ''}
          </div>
        </div>
      `;
    }).join('');

    wrap.querySelectorAll('[data-dm-member]').forEach((btn) => {
      btn.addEventListener('click', () => startConversationWith(Number(btn.getAttribute('data-dm-member'))));
    });

    wrap.querySelectorAll('[data-role-member]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const uid = Number(btn.getAttribute('data-role-member'));
        const nextRole = btn.getAttribute('data-role-next');
        try {
          const res = await window.DeeApi.post('/groups/members/role', {
            conversation_id: state.activeConv.id,
            user_id: uid,
            role: nextRole,
          });
          state.activeConv = res.conversation;
          state.activeGroupMembers = res.members || [];
          renderDetailsPanel();
          window.DeeToast.show(nextRole === 'admin' ? 'Member promoted to admin.' : 'Admin role removed.', 'success');
        } catch (err) {
          window.DeeToast.show(err.message, 'error');
        }
      });
    });

    wrap.querySelectorAll('[data-kick-member]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const uid = Number(btn.getAttribute('data-kick-member'));
        const name = btn.getAttribute('data-kick-name') || 'this member';
        if (!confirm(`Remove ${name} from the group?`)) return;
        try {
          const res = await window.DeeApi.post('/groups/members/remove', {
            conversation_id: state.activeConv.id,
            user_id: uid,
          });
          state.activeConv = res.conversation;
          state.activeGroupMembers = res.members || [];
          renderActiveChatHeader();
          renderDetailsPanel();
          loadConversations();
          window.DeeToast.show(`${name} was removed from the group.`, 'info');
        } catch (err) {
          window.DeeToast.show(err.message, 'error');
        }
      });
    });
  }

  async function searchUsersToAddToGroup(query) {
    const box = $('groupAddMemberResults');
    if (!box || !state.activeConv?.group) return;
    try {
      const res = await window.DeeApi.get('/users/search', { q: query });
      const memberIds = new Set(state.activeGroupMembers.map((m) => Number(m.id)));
      const users = (res.users || []).filter((u) => !memberIds.has(Number(u.id)));
      box.classList.remove('hidden');
      if (!users.length) {
        box.innerHTML = `<div style="padding:8px;font-size:0.78rem;color:var(--text-muted);text-align:center;">No matching users to add.</div>`;
        return;
      }
      box.innerHTML = users.map((u) => `
        <div class="search-result-item" style="padding:6px 8px;" data-add-group-user="${u.id}">
          ${renderAvatarHtml(u, 'sm', u.is_online)}
          <div style="flex:1;min-width:0;">
            <div style="font-weight:650;font-size:0.82rem;">${window.escHtml(u.display_name)}</div>
            <div style="font-size:0.7rem;color:var(--text-muted);">${window.escHtml(u.user_code)}</div>
          </div>
          <span class="btn btn-primary" style="padding:3px 9px;font-size:0.72rem;">Add</span>
        </div>
      `).join('');

      box.querySelectorAll('[data-add-group-user]').forEach((el) => {
        el.addEventListener('click', async () => {
          const uid = Number(el.getAttribute('data-add-group-user'));
          try {
            const addRes = await window.DeeApi.post('/groups/members/add', {
              conversation_id: state.activeConv.id,
              user_id: uid,
            });
            $('groupAddMemberInput').value = '';
            box.classList.add('hidden');
            state.activeConv = addRes.conversation;
            state.activeGroupMembers = addRes.members || [];
            renderActiveChatHeader();
            renderDetailsPanel();
            loadConversations();
            window.DeeToast.show('Member added to the group!', 'success');
          } catch (err) {
            window.DeeToast.show(err.message, 'error');
          }
        });
      });
    } catch {
      box.classList.add('hidden');
    }
  }

  async function handleRegenerateInvite() {
    if (!state.activeConv?.group) return;
    if (!confirm('Generate a new invite code? The previous code and link will stop working.')) return;
    try {
      const res = await window.DeeApi.post('/groups/invite/regenerate', { conversation_id: state.activeConv.id });
      state.activeConv.group.invite_code = res.invite_code;
      renderDetailsPanel();
      window.DeeToast.show(`New invite code: ${res.invite_code}`, 'success');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  function openEditGroupModal() {
    const g = state.activeConv?.group;
    if (!g) return;
    $('editGroupAvatarPreview').innerHTML = renderGroupAvatarHtml(g, 'xl');
    $('editGroupName').value = g.name || '';
    $('editGroupDesc').value = g.description || '';
    $('editGroupIsPublic').checked = Boolean(g.is_public);
    $('editGroupModal').classList.add('open');
  }

  async function handleEditGroupSubmit(e) {
    e.preventDefault();
    if (!state.activeConv?.group) return;
    try {
      const res = await window.DeeApi.post('/groups/update', {
        conversation_id: state.activeConv.id,
        name: $('editGroupName').value.trim(),
        description: $('editGroupDesc').value.trim(),
        is_public: $('editGroupIsPublic').checked,
      });
      state.activeConv = res.conversation;
      state.activeGroupMembers = res.members || state.activeGroupMembers;
      closeModal('editGroupModal');
      renderActiveChatHeader();
      renderDetailsPanel();
      loadConversations();
      window.DeeToast.show('Group settings updated!', 'success');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function handleUploadGroupAvatar(e) {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file || !state.activeConv?.group) return;
    const fd = new FormData();
    fd.append('conversation_id', String(state.activeConv.id));
    fd.append('avatar', file);
    try {
      const res = await window.DeeApi.upload('/groups/avatar', fd);
      state.activeConv = res.conversation;
      $('editGroupAvatarPreview').innerHTML = renderGroupAvatarHtml(state.activeConv.group, 'xl');
      renderActiveChatHeader();
      renderDetailsPanel();
      loadConversations();
      window.DeeToast.show('Group photo updated!', 'success');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function handleRemoveGroupAvatar() {
    if (!state.activeConv?.group) return;
    try {
      const res = await window.DeeApi.post('/groups/avatar/remove', { conversation_id: state.activeConv.id });
      state.activeConv = res.conversation;
      $('editGroupAvatarPreview').innerHTML = renderGroupAvatarHtml(state.activeConv.group, 'xl');
      renderActiveChatHeader();
      renderDetailsPanel();
      loadConversations();
      window.DeeToast.show('Group photo removed.', 'info');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function handleLeaveGroup() {
    if (!state.activeConv?.group) return;
    const name = state.activeConv.group.name;
    if (!confirm(`Leave "${name}"?`)) return;
    try {
      await window.DeeApi.post('/groups/leave', { conversation_id: state.activeConv.id });
      resetActiveChatToEmpty();
      await loadConversations();
      window.DeeToast.show(`You left "${name}".`, 'info');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function handleDeleteGroup() {
    if (!state.activeConv?.group) return;
    const name = state.activeConv.group.name;
    if (!confirm(`Permanently delete "${name}" and all its messages for everyone? This cannot be undone.`)) return;
    try {
      await window.DeeApi.post('/groups/delete', { conversation_id: state.activeConv.id });
      resetActiveChatToEmpty();
      await loadConversations();
      window.DeeToast.show(`Group "${name}" was deleted.`, 'info');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  // ==========================================================================
  // User Profile, Avatar & Active Devices
  // ==========================================================================
  function renderMyMiniProfile() {
    $('meMiniAvatar').innerHTML = renderAvatarHtml(state.me, 'sm', true);
    $('meMiniName').innerHTML = `<span>${window.escHtml(state.me.display_name)}</span> ${renderBadgesHtml(state.me.badges, true)}`;
    $('meMiniCode').textContent = state.me.user_code;
  }

  async function openProfileModal() {
    $('profAvatarPreview').innerHTML = renderAvatarHtml(state.me, 'xl', true);
    $('profUserCode').textContent = state.me.user_code;
    $('profEmail').textContent = state.me.email || '';
    $('profBadges').innerHTML = renderBadgesHtml(state.me.badges, false);
    $('profDisplayName').value = state.me.display_name || '';
    $('profBio').value = state.me.bio || '';
    $('profStatusMsg').value = state.me.status_message || '';
    $('profShowLastSeen').checked = Boolean(state.me.show_last_seen);
    $('profShowReadReceipts').checked = Boolean(state.me.show_read_receipts);

    $('profileModal').classList.add('open');

    // Load active sessions for user's own devices
    try {
      const res = await window.DeeApi.get('/sessions');
      const wrap = $('mySessionsList');
      wrap.innerHTML = (res.sessions || []).map((s) => `
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 10px;border-radius:12px;background:var(--glass-bg-elevated);border:1px solid var(--glass-border);">
          <div style="font-size:0.8rem;">
            <div style="font-weight:700;">${window.escHtml(s.device_name)} ${s.is_current ? '<span style="color:var(--accent-green);">(This device)</span>' : ''}</div>
            <div style="color:var(--text-muted);">${window.escHtml(s.browser)} · ${window.escHtml(s.os)} · ${window.escHtml(s.ip_address)}</div>
          </div>
          ${!s.is_current ? `<button type="button" class="btn btn-danger" style="padding:4px 10px;font-size:0.74rem;" data-revoke-my-sess="${s.id}">Revoke</button>` : ''}
        </div>
      `).join('');

      wrap.querySelectorAll('[data-revoke-my-sess]').forEach((btn) => {
        btn.addEventListener('click', async () => {
          await window.DeeApi.post('/sessions/revoke', { session_id: Number(btn.getAttribute('data-revoke-my-sess')) });
          window.DeeToast.show('Session revoked.', 'success');
          openProfileModal();
        });
      });
    } catch {
      // non-fatal
    }
  }

  async function saveProfile(e) {
    e.preventDefault();
    try {
      const res = await window.DeeApi.post('/profile/update', {
        display_name: $('profDisplayName').value.trim(),
        bio: $('profBio').value.trim(),
        status_message: $('profStatusMsg').value.trim(),
        show_last_seen: $('profShowLastSeen').checked,
        show_read_receipts: $('profShowReadReceipts').checked,
      });
      state.me = res.user;
      renderMyMiniProfile();
      closeModal('profileModal');
      window.DeeToast.show('Profile updated.', 'success');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function uploadAvatar(e) {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    const fd = new FormData();
    fd.append('avatar', file);
    try {
      const res = await window.DeeApi.upload('/profile/avatar', fd);
      state.me = res.user;
      renderMyMiniProfile();
      $('profAvatarPreview').innerHTML = renderAvatarHtml(state.me, 'xl', true);
      window.DeeToast.show('Profile picture updated!', 'success');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function removeAvatar() {
    try {
      const res = await window.DeeApi.post('/profile/avatar/remove', {});
      state.me = res.user;
      renderMyMiniProfile();
      $('profAvatarPreview').innerHTML = renderAvatarHtml(state.me, 'xl', true);
      window.DeeToast.show('Profile picture removed.', 'info');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  // ==========================================================================
  // Reports
  // ==========================================================================
  function openReportModal(reportedUserId, conversationId, messageId) {
    state.reportTarget = { reportedUserId, conversationId, messageId };
    $('reportForm').reset();
    $('reportModal').classList.add('open');
  }

  async function submitReport(e) {
    e.preventDefault();
    if (!state.reportTarget) return;
    try {
      await window.DeeApi.post('/reports', {
        reported_user_id: state.reportTarget.reportedUserId,
        conversation_id: state.reportTarget.conversationId,
        message_id: state.reportTarget.messageId,
        reason: $('reportReason').value,
        details: $('reportDetails').value.trim(),
      });
      closeModal('reportModal');
      window.DeeToast.show('Report submitted. Thank you for helping keep DEE MESSAGING safe.', 'success', 4000);
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  // ==========================================================================
  // Helpers
  // ==========================================================================
  function closeModal(id) {
    $(id)?.classList.remove('open');
  }

  function renderAvatarHtml(user, size = '', isOnline = false) {
    const initial = (user.display_name || 'D').trim().charAt(0).toUpperCase();
    const imgHtml = user.avatar_url
      ? `<img src="${window.escHtml(user.avatar_url)}" alt="${window.escHtml(user.display_name)}" loading="lazy">`
      : window.escHtml(initial);
    return `
      <span class="avatar-wrap">
        <span class="avatar ${size}">${imgHtml}</span>
        <span class="online-dot ${isOnline ? '' : 'hidden'}"></span>
      </span>
    `;
  }

  function renderGroupAvatarHtml(group, size = '', memberCountBadge = null) {
    const name = (group?.name || 'Group').trim();
    const parts = name.split(/\s+/).filter(Boolean);
    const initials = parts.length >= 2
      ? (parts[0][0] + parts[1][0]).toUpperCase()
      : name.slice(0, 2).toUpperCase();
    const imgHtml = group?.avatar_url
      ? `<img src="${window.escHtml(group.avatar_url)}" alt="${window.escHtml(name)}" loading="lazy">`
      : window.escHtml(initials || 'G');
    const badgeHtml = memberCountBadge !== null
      ? `<span class="group-count-badge" title="${memberCountBadge} members">${memberCountBadge > 99 ? '99+' : memberCountBadge}</span>`
      : '';
    return `
      <span class="avatar-wrap">
        <span class="avatar group-avatar ${size}">${imgHtml}</span>
        ${badgeHtml}
      </span>
    `;
  }

  function formatTypingText(convId, isGroup) {
    const convTypers = state.typingByConv.get(Number(convId));
    if (!convTypers || !convTypers.size) return '';
    if (!isGroup) return 'typing...';
    const names = Array.from(convTypers.values()).map((t) => t.name || 'Someone');
    if (names.length === 1) return `${names[0]} is typing...`;
    if (names.length === 2) return `${names[0]} and ${names[1]} are typing...`;
    return `${names.length} people are typing...`;
  }

  function getSenderColor(userId) {
    const palette = ['#38BDF8', '#A78BFA', '#34D399', '#FBBF24', '#F472B6', '#FB7185', '#60A5FA', '#2DD4BF'];
    return palette[Math.abs(Number(userId) || 0) % palette.length];
  }

  function renderBadgesHtml(badges, compact = false) {
    if (!Array.isArray(badges) || !badges.length) return '';
    if (compact) {
      const b = badges[0];
      return `<span class="v-badge-icon" style="background:${window.escHtml(b.color_hex || '#0A84FF')}" title="${window.escHtml(b.name)} (${window.escHtml(b.tag_label)})">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
      </span>`;
    }
    return badges.map((b) => `
      <span class="v-badge" style="background:${window.escHtml(b.color_hex || '#0A84FF')}" title="${window.escHtml(b.name)}">
        ✓ ${window.escHtml(b.tag_label)}
      </span>
    `).join('');
  }

  function copyText(text, toastMsg) {
    navigator.clipboard?.writeText(text).then(() => {
      window.DeeToast.show(toastMsg || 'Copied!', 'success', 2000);
    }).catch(() => {
      window.DeeToast.show(text, 'info');
    });
  }

  function formatBytes(bytes) {
    if (!bytes) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB'];
    let i = 0;
    let val = Number(bytes);
    while (val >= 1024 && i < units.length - 1) { val /= 1024; i++; }
    return `${val.toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
  }

  function formatDuration(sec) {
    const s = Math.max(0, Math.floor(Number(sec) || 0));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
  }

  function parseUtc(dt) {
    if (!dt) return null;
    const normalized = String(dt).replace(' ', 'T');
    return new Date(normalized.endsWith('Z') ? normalized : normalized + 'Z');
  }

  function formatClock(dt) {
    const d = parseUtc(dt);
    return d ? d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '';
  }

  function formatShortTime(dt) {
    const d = parseUtc(dt);
    if (!d) return '';
    const now = new Date();
    if (d.toDateString() === now.toDateString()) return formatClock(dt);
    return d.toLocaleDateString([], { month: 'short', day: 'numeric' });
  }

  function formatFullTime(dt) {
    const d = parseUtc(dt);
    return d ? d.toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '';
  }

  function formatDateHeading(dt) {
    const d = parseUtc(dt);
    if (!d) return '';
    const now = new Date();
    if (d.toDateString() === now.toDateString()) return 'Today';
    const yest = new Date(now.getTime() - 86400000);
    if (d.toDateString() === yest.toDateString()) return 'Yesterday';
    return d.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' });
  }

  document.addEventListener('DOMContentLoaded', init);
})();
