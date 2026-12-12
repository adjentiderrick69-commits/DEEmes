<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\Message;
use App\Models\User;
use App\Services\ChatLockService;
use App\Services\SecurityService;

start_secure_session();
send_security_headers();

$authUser = AuthMiddleware::requireUser(false);
$pdo = Database::getConnection();
$fullUser = User::findById($pdo, (int) $authUser['id']);
$publicUser = User::toPublicArray($fullUser, true);
$retentionHours = Message::getRetentionHours($pdo);

$bootPayload = [
    'user' => $publicUser,
    'csrfToken' => SecurityService::csrfToken(),
    'apiUrl' => app_url('api/index.php'),
    'loginUrl' => app_url('public/login.php'),
    'logoutUrl' => app_url('auth/logout.php'),
    'googleRecoveryUrl' => app_url('auth/google-login.php?purpose=lock_recovery'),
    'isLockUnlocked' => ChatLockService::isUnlockedInSession(),
    'retentionHours' => $retentionHours,
];
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= e($publicUser['theme_mode'] === 'light' ? 'light' : 'dark') ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, viewport-fit=cover">
  <title>DEE MESSAGING</title>
  <link rel="icon" type="image/svg+xml" href="<?= e(app_url('public/assets/favicon.svg')) ?>">
  <link rel="stylesheet" href="<?= e(app_url('public/css/liquid-glass.css')) ?>">
  <link rel="stylesheet" href="<?= e(app_url('public/css/app.css')) ?>">
</head>
<body>
  <div class="liquid-ambient"></div>
  <div id="toastContainer" class="toast-container"></div>

  <div id="appShell" class="app-shell">
    <!-- ================================================================
         LEFT COLUMN: CONVERSATIONS, DISCOVERY & LOCKED CHATS
    ================================================================= -->
    <aside class="sidebar-panel glass-panel">
      <div class="sidebar-top">
        <div class="brand-row">
          <div class="brand-mark">
            <img src="<?= e(app_url('public/assets/logo.svg')) ?>" alt="DEE MESSAGING">
            <div>
              <div class="brand-title">DEE MESSAGING</div>
              <div class="brand-sub">
                <span id="wsStatusDot" class="ws-pill"></span>
                <span id="wsStatusText">Connecting...</span>
              </div>
            </div>
          </div>
          <div class="top-actions">
            <button type="button" id="btnOpenGroupsModal" class="icon-btn" title="Create or Join Group">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            </button>
            <button type="button" id="btnNewChatModal" class="icon-btn" title="Find user by 5-char ID">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M5 12h14"/></svg>
            </button>
            <button type="button" id="btnThemeToggle" class="icon-btn" title="Toggle Light/Dark Mode">◐</button>
          </div>
        </div>

        <div class="glass-tabs">
          <button type="button" id="tabUnlocked" class="glass-tab active">Chats</button>
          <button type="button" id="tabLocked" class="glass-tab">
            <span>🔒 Locked</span>
            <span id="lockedCountBadge" class="tab-badge">0</span>
          </button>
        </div>

        <div id="chatFilterRow" class="chat-filter-row">
          <div class="filter-pills">
            <button type="button" class="filter-pill active" data-chat-filter="all">All</button>
            <button type="button" class="filter-pill" data-chat-filter="private">Direct</button>
            <button type="button" class="filter-pill" data-chat-filter="group">Groups</button>
          </div>
          <button type="button" id="btnQuickGroups" class="filter-action-pill" title="Create or Join a Group">+ Group</button>
        </div>

        <div id="lockedBarActions" class="hidden" style="display:flex;justify-content:space-between;align-items:center;font-size:0.78rem;color:var(--text-secondary);">
          <span>🔓 Vault unlocked</span>
          <button type="button" id="btnRelockNow" class="btn btn-glass" style="padding:4px 10px;font-size:0.74rem;">Lock Vault Now</button>
        </div>

        <div class="search-box">
          <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="text" id="userSearchInput" class="glass-input" placeholder="Search users, 5-char ID, or groups..." autocomplete="off">
        </div>
      </div>

      <div id="searchResultsBox" class="search-results-dropdown hidden"></div>

      <div id="convList" class="conv-list"></div>

      <div class="sidebar-profile-bar">
        <div id="meProfileTrigger" class="me-trigger" title="Edit Profile & Active Devices">
          <span id="meMiniAvatar"></span>
          <div class="me-info">
            <div id="meMiniName" class="me-name"></div>
            <div class="me-code-row">
              <span>ID:</span>
              <span id="meMiniCode" class="code-pill" style="padding:1px 6px;font-size:0.7rem;"></span>
              <button type="button" id="btnCopyMyCode" class="msg-action-btn" title="Copy my 5-char ID" style="width:20px;height:20px;font-size:0.72rem;">📋</button>
            </div>
          </div>
        </div>
        <button type="button" id="btnLogout" class="icon-btn" title="Log Out">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
        </button>
      </div>
    </aside>

    <!-- ================================================================
         CENTER COLUMN: ACTIVE CONVERSATION STREAM & COMPOSER
    ================================================================= -->
    <main class="chat-panel glass-panel">
      <section id="chatEmptyState" class="chat-empty-state">
        <img src="<?= e(app_url('public/assets/logo.svg')) ?>" alt="DEE MESSAGING">
        <h2>Welcome to DEE MESSAGING</h2>
        <p>Select a conversation or search for someone using their unique 5-character case-sensitive ID. Messages automatically disappear after <?= (int) $retentionHours ?> hours.</p>
        <div style="display:flex;align-items:center;gap:10px;margin-top:6px;">
          <span style="font-size:0.86rem;color:var(--text-muted);">Your User ID:</span>
          <span class="code-pill" style="font-size:0.95rem;padding:5px 14px;"><?= e($publicUser['user_code']) ?></span>
        </div>
        <div style="display:flex;flex-wrap:wrap;justify-content:center;gap:10px;margin-top:10px;">
          <button type="button" id="btnEmptyCreateGroup" class="btn btn-primary" style="padding:9px 18px;font-size:0.86rem;">Create Group</button>
          <button type="button" id="btnEmptyJoinGroup" class="btn btn-glass" style="padding:9px 18px;font-size:0.86rem;">Join a Group</button>
        </div>
      </section>

      <section id="chatActiveView" class="chat-active-view hidden">
        <header class="chat-header">
          <div class="chat-header-left">
            <button type="button" id="btnMobileBack" class="icon-btn mobile-back-btn" title="Back to Chats">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg>
            </button>
            <div id="chatHeaderAvatar"></div>
            <div id="chatPeerTrigger" class="chat-peer-info">
              <div id="chatPeerName" class="chat-peer-name"></div>
              <div id="chatPeerSub" class="chat-peer-sub"></div>
            </div>
          </div>

          <div class="chat-header-actions">
            <button type="button" id="btnVoiceCall" class="icon-btn" title="Start Voice Call">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
            </button>
            <button type="button" id="btnVideoCall" class="icon-btn" title="Start Video Call">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2" ry="2"/></svg>
            </button>
            <button type="button" id="btnToggleDetails" class="icon-btn" title="Conversation Details">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
            </button>
          </div>
        </header>

        <div id="retentionBannerText" class="retention-banner">
          Messages &amp; media auto-delete after <?= (int) $retentionHours ?> hours.
        </div>

        <div id="messagesScroll" class="messages-scroll"></div>

        <!-- Reply Preview Banner -->
        <div id="replyBanner" class="reply-banner hidden">
          <div class="reply-banner-content">
            <div id="replyBannerAuthor" style="font-weight:700;color:var(--accent-cyan);"></div>
            <div id="replyBannerText" style="color:var(--text-secondary);"></div>
          </div>
          <button type="button" id="btnCancelReply" class="icon-btn" style="width:28px;height:28px;">✕</button>
        </div>

        <!-- Emoji & Sticker Popover -->
        <div id="pickerPopover" class="picker-popover glass-strong hidden">
          <div class="picker-header">
            <button type="button" id="pickerTabEmojis" class="glass-tab active" style="flex:1;">😀 Emojis</button>
            <button type="button" id="pickerTabStickers" class="glass-tab" style="flex:1;">✨ Stickers</button>
          </div>
          <div id="pickerBody" class="picker-body"></div>
        </div>

        <!-- Composer Bar -->
        <div class="composer-bar">
          <div id="composerDisabledNotice" class="hidden" style="flex:1;text-align:center;font-size:0.86rem;color:var(--text-muted);padding:8px;"></div>

          <div id="composerNormalWrap" style="display:flex;align-items:flex-end;gap:8px;flex:1;">
            <input type="file" id="fileUploadInput" class="hidden" accept="image/*,video/*,.pdf,.txt,.csv,.zip,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.json,.mp3,.wav">
            <button type="button" id="btnAttachFile" class="icon-btn" title="Attach Image, Video, or File">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
            </button>
            <button type="button" id="btnTogglePicker" class="icon-btn" title="Emojis & Stickers">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>
            </button>
            <div class="composer-input-wrap">
              <textarea id="msgInput" class="composer-textarea" rows="1" placeholder="Message..."></textarea>
            </div>
            <button type="button" id="btnVoiceRecord" class="icon-btn" title="Record Voice Note">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="23"/><line x1="8" y1="23" x2="16" y2="23"/></svg>
            </button>
            <button type="button" id="btnSendMsg" class="icon-btn active" title="Send Message">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
            </button>
          </div>

          <div id="recordingBar" class="recording-bar hidden">
            <div style="display:flex;align-items:center;gap:10px;">
              <span class="rec-pulse"></span>
              <strong style="font-size:0.86rem;">Recording Voice Note</strong>
              <span id="recordingTimer" style="font-family:var(--font-mono);font-size:0.84rem;">00:00</span>
            </div>
            <div style="display:flex;gap:8px;">
              <button type="button" id="btnCancelRecording" class="btn btn-glass" style="padding:6px 12px;font-size:0.8rem;">Cancel</button>
              <button type="button" id="btnStopSendRecording" class="btn btn-primary" style="padding:6px 14px;font-size:0.8rem;">Send</button>
            </div>
          </div>
        </div>
      </section>
    </main>

    <!-- ================================================================
         RIGHT COLUMN: PEER / GROUP INFO & PRIVACY CONTROLS
    ================================================================= -->
    <aside class="details-panel glass-panel">
      <div style="display:flex;justify-content:space-between;align-items:center;">
        <span id="detailsPanelTitle" class="details-section-title">Contact Info</span>
        <button type="button" id="btnCloseDetails" class="icon-btn" style="width:30px;height:30px;">✕</button>
      </div>

      <!-- Direct Chat Details -->
      <div id="directDetailsBody" class="details-body">
        <div class="details-hero">
          <div id="detailsAvatar"></div>
          <h3 id="detailsName" style="margin:6px 0 0;font-size:1.1rem;"></h3>
          <div id="detailsBadges" style="display:flex;flex-wrap:wrap;justify-content:center;gap:5px;"></div>
          <div id="detailsStatusText" style="font-size:0.8rem;color:var(--text-secondary);"></div>
          <div style="display:flex;align-items:center;gap:6px;margin-top:4px;">
            <span id="detailsCode" class="code-pill"></span>
            <button type="button" id="btnCopyPeerCode" class="btn btn-glass" style="padding:4px 10px;font-size:0.74rem;">Copy ID</button>
          </div>
        </div>

        <div class="details-section">
          <span class="details-section-title">About</span>
          <div id="detailsBio" style="font-size:0.88rem;color:var(--text-secondary);line-height:1.45;"></div>
        </div>

        <div class="details-section">
          <span class="details-section-title">Privacy &amp; Controls</span>
          <button type="button" id="btnLockToggleChat" class="btn btn-glass" style="justify-content:flex-start;">🔒 Lock This Chat</button>
          <button type="button" id="btnMuteChat" class="btn btn-glass" style="justify-content:flex-start;">🔕 Mute Notifications</button>
          <button type="button" id="btnBlockToggleUser" class="btn btn-danger" style="justify-content:flex-start;">🚫 Block User</button>
          <button type="button" id="btnReportUser" class="btn btn-danger" style="justify-content:flex-start;">🚩 Report Account</button>
        </div>
      </div>

      <!-- Group Chat Details -->
      <div id="groupDetailsBody" class="details-body hidden">
        <div class="details-hero">
          <div id="groupDetailsAvatar"></div>
          <h3 id="groupDetailsName" style="margin:6px 0 0;font-size:1.1rem;"></h3>
          <div id="groupDetailsMeta" style="font-size:0.8rem;color:var(--text-secondary);display:flex;align-items:center;gap:6px;flex-wrap:wrap;justify-content:center;"></div>
          <button type="button" id="btnOpenEditGroup" class="btn btn-glass hidden" style="padding:5px 12px;font-size:0.78rem;margin-top:4px;">✏️ Edit Group</button>
        </div>

        <div class="details-section">
          <span class="details-section-title">Description</span>
          <div id="groupDetailsDesc" style="font-size:0.86rem;color:var(--text-secondary);line-height:1.45;"></div>
        </div>

        <div class="details-section">
          <span class="details-section-title">Invite Others</span>
          <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;">
            <span id="groupDetailsInviteCode" class="code-pill"></span>
            <div style="display:flex;gap:5px;">
              <button type="button" id="btnCopyGroupCode" class="btn btn-glass" style="padding:4px 9px;font-size:0.72rem;">Copy Code</button>
              <button type="button" id="btnCopyGroupLink" class="btn btn-glass" style="padding:4px 9px;font-size:0.72rem;">Copy Link</button>
            </div>
          </div>
          <button type="button" id="btnRegenerateInvite" class="btn btn-glass hidden" style="padding:5px 10px;font-size:0.74rem;justify-content:center;">↻ Regenerate Invite Code</button>
        </div>

        <div class="details-section">
          <div style="display:flex;align-items:center;justify-content:space-between;">
            <span id="groupMembersHeading" class="details-section-title">Members</span>
          </div>
          <div id="groupAddMemberWrap" class="hidden" style="display:flex;flex-direction:column;gap:6px;">
            <input type="text" id="groupAddMemberInput" class="glass-input" style="padding:8px 11px;font-size:0.82rem;" placeholder="Add member by name or 5-char ID..." autocomplete="off">
            <div id="groupAddMemberResults" class="group-picker-results hidden"></div>
          </div>
          <div id="groupMembersList" class="group-members-list"></div>
        </div>

        <div class="details-section">
          <span class="details-section-title">Group Controls</span>
          <button type="button" id="btnGroupLockToggle" class="btn btn-glass" style="justify-content:flex-start;">🔒 Lock This Group</button>
          <button type="button" id="btnGroupMuteToggle" class="btn btn-glass" style="justify-content:flex-start;">🔕 Mute Notifications</button>
          <button type="button" id="btnLeaveGroup" class="btn btn-danger" style="justify-content:flex-start;">🚪 Leave Group</button>
          <button type="button" id="btnDeleteGroup" class="btn btn-danger hidden" style="justify-content:flex-start;">🗑 Delete Group</button>
        </div>
      </div>
    </aside>
  </div>

  <!-- ==================================================================
       WEBRTC VOICE & VIDEO CALL OVERLAY
  =================================================================== -->
  <div id="callOverlay" class="call-overlay hidden">
    <div class="call-stage">
      <video id="remoteVideo" class="remote-video hidden" autoplay playsinline></video>
      <video id="localVideo" class="local-video-pip hidden" autoplay playsinline muted></video>
      <audio id="remoteAudio" autoplay playsinline></audio>

      <div id="callAvatarStage" class="call-avatar-stage">
        <div class="call-avatar-pulse">
          <div id="callPeerAvatar" class="avatar xl"></div>
        </div>
        <h2 id="callPeerName" style="margin:0;font-size:1.5rem;"></h2>
        <div id="callStatusText" style="font-size:0.96rem;color:#BAE6FD;font-family:var(--font-mono);">Calling...</div>
        <div id="callRemoteStatusNote" style="font-size:0.82rem;color:#FDE68A;"></div>
      </div>

      <div class="call-controls-dock">
        <button type="button" id="btnToggleMic" class="call-btn" title="Mute / Unmute Microphone">🎙️</button>
        <button type="button" id="btnToggleCam" class="call-btn" title="Enable / Disable Camera">📷</button>
        <button type="button" id="btnSwitchCam" class="call-btn" title="Switch Front / Rear Camera">🔄</button>
        <button type="button" id="btnAcceptCall" class="call-btn accept hidden" title="Accept Call">📞</button>
        <button type="button" id="btnRejectCall" class="call-btn hangup hidden" title="Reject Call">✕</button>
        <button type="button" id="btnEndCall" class="call-btn hangup" title="End Call">📵</button>
      </div>
    </div>
  </div>

  <!-- ==================================================================
       PROFILE & DEVICE SESSIONS MODAL
  =================================================================== -->
  <div id="profileModal" class="modal-backdrop">
    <div class="modal-card glass-strong">
      <div class="modal-header">
        <h3 class="modal-title">My Profile &amp; Security</h3>
        <button type="button" class="icon-btn" data-close-modal="profileModal" style="width:32px;height:32px;">✕</button>
      </div>

      <div style="display:flex;flex-direction:column;align-items:center;gap:10px;margin-bottom:18px;">
        <div id="profAvatarPreview"></div>
        <div id="profBadges" style="display:flex;flex-wrap:wrap;justify-content:center;gap:6px;"></div>
        <div style="display:flex;gap:8px;align-items:center;">
          <span style="font-size:0.82rem;color:var(--text-muted);">5-Char ID:</span>
          <span id="profUserCode" class="code-pill"></span>
        </div>
        <div id="profEmail" style="font-size:0.82rem;color:var(--text-muted);"></div>
        <div style="display:flex;gap:8px;margin-top:4px;">
          <label class="btn btn-glass" style="padding:7px 14px;font-size:0.82rem;cursor:pointer;">
            Upload / Change Photo
            <input type="file" id="avatarFileInput" class="hidden" accept="image/jpeg,image/png,image/gif,image/webp">
          </label>
          <button type="button" id="btnRemoveAvatar" class="btn btn-danger" style="padding:7px 14px;font-size:0.82rem;">Remove Photo</button>
        </div>
      </div>

      <form id="profileForm" style="display:flex;flex-direction:column;gap:12px;">
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Display Name</label>
          <input type="text" id="profDisplayName" class="glass-input" maxlength="100" required>
        </div>
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Bio</label>
          <textarea id="profBio" class="glass-textarea" rows="2" maxlength="300"></textarea>
        </div>
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Status Message</label>
          <input type="text" id="profStatusMsg" class="glass-input" maxlength="120" placeholder="Available, Busy, At work...">
        </div>
        <div style="display:flex;gap:16px;font-size:0.84rem;">
          <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
            <input type="checkbox" id="profShowLastSeen"> Show Last Seen
          </label>
          <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
            <input type="checkbox" id="profShowReadReceipts"> Send Read Receipts
          </label>
        </div>
        <div style="display:flex;gap:8px;margin-top:6px;">
          <button type="submit" class="btn btn-primary" style="flex:1;">Save Profile</button>
          <button type="button" id="btnOpenLockSettings" class="btn btn-glass">🔒 Chat Lock PIN</button>
        </div>
      </form>

      <div style="margin-top:20px;padding-top:14px;border-top:1px solid var(--divider);">
        <div class="details-section-title" style="margin-bottom:8px;">Active Logged-In Devices</div>
        <div id="mySessionsList" style="display:flex;flex-direction:column;gap:8px;"></div>
      </div>
    </div>
  </div>

  <!-- ==================================================================
       CHAT LOCK PIN / UNLOCK / RECOVERY MODAL
  =================================================================== -->
  <div id="lockModal" class="modal-backdrop">
    <div class="modal-card glass-strong">
      <div class="modal-header">
        <h3 id="lockModalTitle" class="modal-title">Chat Lock</h3>
        <button type="button" class="icon-btn" data-close-modal="lockModal" style="width:32px;height:32px;">✕</button>
      </div>

      <form id="lockForm" style="display:flex;flex-direction:column;gap:12px;">
        <div id="lockCurrentPinWrap" class="hidden">
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Current PIN</label>
          <input type="password" id="lockCurrentPinInput" class="glass-input" autocomplete="off">
        </div>
        <div id="lockRecoveryCodeWrap" class="hidden">
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Recovery Code (or verify with Google below)</label>
          <input type="text" id="lockRecoveryCodeInput" class="glass-input" placeholder="DEE-XXXX-XXXX-XXXX" autocomplete="off">
        </div>
        <div>
          <label id="lockPinLabel" style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Chat Lock PIN</label>
          <input type="password" id="lockPinInput" class="glass-input" minlength="4" maxlength="12" required autocomplete="off">
        </div>

        <button type="submit" id="lockSubmitBtn" class="btn btn-primary">Confirm</button>

        <button type="button" id="btnSwitchToRecovery" class="btn btn-glass hidden">Forgot PIN? Recover Lock</button>

        <a id="lockGoogleRecoverLink" href="<?= e(app_url('auth/google-login.php?purpose=lock_recovery')) ?>" class="btn btn-glass hidden">
          Re-verify with Google Account to Reset PIN
        </a>
      </form>

      <div id="lockRecoveryOutput" class="hidden" style="margin-top:16px;padding:12px;border-radius:14px;background:rgba(48,209,88,0.14);border:1px solid rgba(48,209,88,0.4);">
        <div style="font-size:0.8rem;font-weight:700;margin-bottom:6px;">Save Your One-Time Recovery Code:</div>
        <div id="lockRecoveryValue" class="code-pill" style="display:inline-block;font-size:0.95rem;"></div>
      </div>
    </div>
  </div>

  <!-- ==================================================================
       REPORT USER / MESSAGE MODAL
  =================================================================== -->
  <div id="reportModal" class="modal-backdrop">
    <div class="modal-card glass-strong">
      <div class="modal-header">
        <h3 class="modal-title">Report Violation</h3>
        <button type="button" class="icon-btn" data-close-modal="reportModal" style="width:32px;height:32px;">✕</button>
      </div>
      <form id="reportForm" style="display:flex;flex-direction:column;gap:12px;">
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Reason</label>
          <select id="reportReason" class="glass-select" required>
            <option value="Spam or scam">Spam or scam</option>
            <option value="Harassment or abuse">Harassment or abuse</option>
            <option value="Inappropriate content">Inappropriate content</option>
            <option value="Impersonation">Impersonation</option>
            <option value="Privacy violation">Privacy violation</option>
            <option value="Other">Other</option>
          </select>
        </div>
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Additional Details (Optional)</label>
          <textarea id="reportDetails" class="glass-textarea" rows="3" maxlength="1000" placeholder="Describe what happened..."></textarea>
        </div>
        <button type="submit" class="btn btn-danger">Submit Report</button>
      </form>
    </div>
  </div>

  <!-- Quick Reaction Picker Modal -->
  <div id="reactionModal" class="modal-backdrop">
    <div class="modal-card glass-strong" style="max-width:340px;text-align:center;">
      <div class="modal-header">
        <h3 class="modal-title">React to Message</h3>
        <button type="button" class="icon-btn" data-close-modal="reactionModal" style="width:30px;height:30px;">✕</button>
      </div>
      <div id="reactionQuickGrid" style="display:flex;flex-wrap:wrap;justify-content:center;gap:8px;"></div>
    </div>
  </div>

  <!-- ==================================================================
       GROUPS MODAL (JOIN PUBLIC / INVITE CODE & CREATE GROUP)
  =================================================================== -->
  <div id="groupsModal" class="modal-backdrop">
    <div class="modal-card glass-strong" style="max-width:540px;">
      <div class="modal-header">
        <h3 class="modal-title">Groups</h3>
        <button type="button" class="icon-btn" data-close-modal="groupsModal" style="width:32px;height:32px;">✕</button>
      </div>

      <div class="glass-tabs" style="margin-bottom:16px;">
        <button type="button" id="groupsTabJoin" class="glass-tab active">Join a Group</button>
        <button type="button" id="groupsTabCreate" class="glass-tab">Create Group</button>
      </div>

      <!-- Join Tab -->
      <div id="groupsPaneJoin" style="display:flex;flex-direction:column;gap:14px;">
        <form id="joinByCodeForm" style="display:flex;flex-direction:column;gap:8px;padding:12px;border-radius:var(--radius-md);background:var(--glass-bg-elevated);border:1px solid var(--glass-border);">
          <label style="font-size:0.78rem;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:var(--text-muted);">Join with Invite Code or Link</label>
          <div style="display:flex;gap:8px;">
            <input type="text" id="joinGroupCodeInput" class="glass-input" placeholder="e.g. A7K9M2PX or invite link..." autocomplete="off" required>
            <button type="submit" class="btn btn-primary" style="padding:10px 18px;">Join</button>
          </div>
        </form>

        <div style="display:flex;flex-direction:column;gap:8px;">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
            <span class="details-section-title">Discover Public Groups</span>
            <button type="button" id="btnRefreshPublicGroups" class="btn btn-glass" style="padding:4px 10px;font-size:0.74rem;">↻ Refresh</button>
          </div>
          <input type="text" id="discoverGroupsSearch" class="glass-input" placeholder="Search public groups by name or topic..." autocomplete="off">
          <div id="discoverGroupsList" class="discover-groups-list"></div>
        </div>
      </div>

      <!-- Create Tab -->
      <form id="createGroupForm" class="hidden" style="display:flex;flex-direction:column;gap:12px;">
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Group Name</label>
          <input type="text" id="createGroupName" class="glass-input" minlength="2" maxlength="100" placeholder="e.g. Weekend Builders, Study Club..." required>
        </div>
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Description (Optional)</label>
          <textarea id="createGroupDesc" class="glass-textarea" rows="2" maxlength="300" placeholder="What is this group about?"></textarea>
        </div>
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:6px;">Group Visibility</label>
          <div class="visibility-grid">
            <label class="visibility-option">
              <input type="radio" name="groupVisibility" value="public" checked>
              <div>
                <strong>🌐 Public Group</strong>
                <span>Discoverable in search — anyone can join.</span>
              </div>
            </label>
            <label class="visibility-option">
              <input type="radio" name="groupVisibility" value="private">
              <div>
                <strong>🔐 Private Group</strong>
                <span>Only joinable via invite code or admin add.</span>
              </div>
            </label>
          </div>
        </div>
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Add Members (Optional)</label>
          <div id="createGroupSelectedMembers" class="selected-member-chips"></div>
          <input type="text" id="createGroupMemberSearch" class="glass-input" placeholder="Search users by name or 5-char ID..." autocomplete="off">
          <div id="createGroupMemberResults" class="group-picker-results hidden"></div>
        </div>
        <button type="submit" id="btnCreateGroupSubmit" class="btn btn-primary" style="margin-top:4px;">Create Group</button>
      </form>
    </div>
  </div>

  <!-- ==================================================================
       EDIT GROUP MODAL (OWNER / ADMIN)
  =================================================================== -->
  <div id="editGroupModal" class="modal-backdrop">
    <div class="modal-card glass-strong" style="max-width:460px;">
      <div class="modal-header">
        <h3 class="modal-title">Edit Group Settings</h3>
        <button type="button" class="icon-btn" data-close-modal="editGroupModal" style="width:32px;height:32px;">✕</button>
      </div>

      <div style="display:flex;flex-direction:column;align-items:center;gap:10px;margin-bottom:16px;">
        <div id="editGroupAvatarPreview"></div>
        <div style="display:flex;gap:8px;">
          <label class="btn btn-glass" style="padding:6px 13px;font-size:0.8rem;cursor:pointer;">
            Upload Group Photo
            <input type="file" id="groupAvatarFileInput" class="hidden" accept="image/jpeg,image/png,image/gif,image/webp">
          </label>
          <button type="button" id="btnRemoveGroupAvatar" class="btn btn-danger" style="padding:6px 13px;font-size:0.8rem;">Remove</button>
        </div>
      </div>

      <form id="editGroupForm" style="display:flex;flex-direction:column;gap:12px;">
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Group Name</label>
          <input type="text" id="editGroupName" class="glass-input" minlength="2" maxlength="100" required>
        </div>
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Description</label>
          <textarea id="editGroupDesc" class="glass-textarea" rows="3" maxlength="300"></textarea>
        </div>
        <label style="display:flex;align-items:center;gap:8px;font-size:0.86rem;cursor:pointer;">
          <input type="checkbox" id="editGroupIsPublic"> Publicly discoverable group
        </label>
        <button type="submit" class="btn btn-primary">Save Changes</button>
      </form>
    </div>
  </div>

  <!-- Image Lightbox Modal -->
  <div id="lightboxModal" class="modal-backdrop">
    <img id="lightboxImg" class="lightbox-img" src="" alt="Preview">
  </div>

  <script>
    window.DEE_BOOT = <?= json_encode($bootPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
  </script>
  <script src="<?= e(app_url('public/js/api.js')) ?>"></script>
  <script src="<?= e(app_url('public/js/ws.js')) ?>"></script>
  <script src="<?= e(app_url('public/js/webrtc.js')) ?>"></script>
  <script src="<?= e(app_url('public/js/recorder.js')) ?>"></script>
  <script src="<?= e(app_url('public/js/stickers-emojis.js')) ?>"></script>
  <script src="<?= e(app_url('public/js/app.js')) ?>"></script>
</body>
</html>
