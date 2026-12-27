/**
 * Point d'entrée JavaScript.
 *
 * Module ES2024. Aucun script inline n'est autorisé (CLAUDE.md), et la CSP le
 * bloquerait de toute façon.
 */

import { initKeyRegeneration } from './keys.js';
import { initDisplayPreferences } from './display-prefs.js';
import { initTheme } from './theme.js';
import { applyDataDrivenStyles, initAutoSubmit, initColorSync, initConfirmations, initDropdowns, initSearchShortcut, initSecrets, initSidebar, initSidebarCollapse } from './ui.js';
import { initDashboard } from './dashboard.js';
import { initForum } from './forum.js';
import { initMessageReplies } from './messages-thread.js';
import { initCommentVotes, initNfoModal, initTorrents } from './torrents.js';
import { initCatalogNews } from './catalog-news.js';
import { initRankings } from './rankings.js';
import { initUpload } from './upload.js';
import { initTitleAdvice } from './title-advice.js';
import { initUploadVersions } from './upload-versions.js';
import { initTorrentFilters } from './torrent-filters.js';
import { initTmdbPanel } from './torrent-edit.js';
import { initChatAlerts } from './chat-alerts.js';
import { initCoverViewer } from './cover-viewer.js';
import { initChatMentions } from './chat-mentions.js';
import { initGlobalChat } from './global-chat.js';
import { initTrackerStatus } from './tracker-status.js';
import { initAutocomplete } from './autocomplete.js';
import { initTruncationTooltips } from './truncation.js';
import { initMediaUploads } from './media-upload.js';
import { initTeamOwner } from './team-owner.js';
import { initCredentialStrength } from './credential-strength.js';
import { initLiveErrors } from './live-errors.js';
import { initQuickHelp, initShortcutNav } from './quick-actions.js';
import { initDonationModal } from './donation.js';
import { initNotificationMarks } from './notifications.js';
import { initAppInvite } from './app-invite.js';
import { initMigration } from './migration.js';
import { initPasswordToggles } from './password-toggle.js';

document.addEventListener('DOMContentLoaded', () => {
    initTheme();
    initKeyRegeneration();
    initDisplayPreferences();
    applyDataDrivenStyles();
    initDropdowns();
    initConfirmations();
    initAutoSubmit();
    initSidebar();
    initSidebarCollapse();
    initSearchShortcut();
    initSecrets();
    initColorSync();
    initDashboard();
    initForum();
    initMessageReplies();
    initTorrents();
    initCoverViewer();
    initCatalogNews();
    initNfoModal();
    initCommentVotes();
    initRankings();
    initUpload();
    initTitleAdvice();
    initUploadVersions();
    initTorrentFilters();
    initTmdbPanel();
    initGlobalChat();
    initChatAlerts();
    initChatMentions();
    initTrackerStatus();
    initAutocomplete();
    initTruncationTooltips();
    initMediaUploads();
    initTeamOwner();
    initCredentialStrength();
    initLiveErrors();
    initQuickHelp();
    initShortcutNav();
    initDonationModal();
    initNotificationMarks();
    initAppInvite();
    initMigration();
    initPasswordToggles();
});
