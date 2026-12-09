define([
    'MagoAssistant_Mago/js/chat/text',
    'MagoAssistant_Mago/js/chat/i18n',
    'MagoAssistant_Mago/js/chat/session-log',
    'MagoAssistant_Mago/js/chat/confirm-text',
    'MagoAssistant_Mago/js/chat/voice-input',
    'MagoAssistant_Mago/js/chat/image-attachments',
    'MagoAssistant_Mago/js/markdown',
    'MagoAssistant_Mago/js/vault-tokens'
], function (text, createTranslator, createSessionLog, createConfirmText, createVoiceInput, createImageAttachments, markdownRenderer, vaultTokens) {
    'use strict';

    /**
     * The host of a chat that has no page to act on: it sees no form, cannot write to one and
     * cannot navigate. See panel-host.js for what each member does for the admin side panel.
     */
    var NO_HOST = {
        start: function () {},
        formAccess: function () { return null; },
        pageContext: function () { return null; },
        whenSettled: function (callback) { callback(); },
        applyDirective: function (directive, onOutcome) { onOutcome(null); }
    };

    /**
     * Builds one chat: wires the conversation markup found under options.root to the endpoints in
     * options.config, using the widget builders in options.ui.
     *
     * @param {{root: (Document|Element), config: Object, ui: Object, host: (Object|undefined),
     *     requestContext: (Function|undefined)}} options
     *   root    where the chat's elements (#mago-messages, #mago-input, ...) are looked up
     *   config  what the server publishes as window.MAGO_CONFIG
     *   ui      the mago-ui module (window.MagoUI)
     *   host    what the chat needs from the page it sits on (see NO_HOST, and panel-host.js for
     *           the admin side panel's); omit it for a chat with no page to act on
     *   requestContext  returns an object of namespaced data to send with every message; optional
     *
     * The body is not re-indented, so that the diff of the move from chat-panel.js stays
     * reviewable (git diff -w shows only the changes that matter).
     */
    return function createChat(options) {
    var root = options.root;

    // Events the chat tells its host about, and the lifetime of everything it binds. A listener
    // that throws must never change what the chat does, so each one runs on its own and a failure
    // is rethrown outside the chat's flow, where it still reaches window.onerror.
    var listeners = {};
    var destroyed = false;
    var lifetime = new AbortController();
    var followObserver = null;

    function on(event, listener) {
        if (destroyed) return function () {};
        (listeners[event] = listeners[event] || []).push(listener);
        return function () { off(event, listener); };
    }

    function off(event, listener) {
        listeners[event] = (listeners[event] || []).filter(function (l) { return l !== listener; });
    }

    function emit(event, detail) {
        (listeners[event] || []).slice().forEach(function (listener) {
            try {
                listener(detail);
            } catch (e) {
                setTimeout(function () { throw e; }, 0);
            }
        });
    }

    // addEventListener that ends with the chat; every element the chat binds goes through here.
    function listen(el, type, handler, capture) {
        el.addEventListener(type, handler, {capture: capture === true, signal: lifetime.signal});
    }

    var esc = text.esc;
    var skillTitle = text.skillTitle;
    var toolLabel = text.toolLabel;
    var summarizeInput = text.summarizeInput;
    var formatDate = text.formatDate;
    var formatTime = text.formatTime;
    var previewValue = text.previewValue;
    var confirmValuePreviewLength = text.confirmValuePreviewLength;

    var config = options.config;
    // What the chat needs from its page. No host means no page to act on: no form to describe or
    // write to, and a navigate directive goes unanswered, so those capabilities report "not here".
    var host = options.host || NO_HOST;
    // Extra, namespaced data a host sends with every message, e.g. {projects: {project_id: 5}}. The
    // server hands each namespace to the prompt contributors that ask for it. A function that throws
    // or returns something else is ignored: sending a message never depends on it.
    function requestContext() {
        if (typeof options.requestContext !== 'function') return {};
        try {
            var value = options.requestContext();
            return value && typeof value === 'object' && !Array.isArray(value) ? value : {};
        } catch (e) {
            setTimeout(function () { throw e; });
            return {};
        }
    }
    var translator = createTranslator(config);
    var t = translator.t;
    var entityLabel = translator.entityLabel;
    var describeEntity = translator.describeEntity;
    var fieldCountText = translator.fieldCountText;
    var confirmText = createConfirmText(function () { return host.formAccess(); }, translator, text);
    var findLiveField = confirmText.findLiveField;
    var liveForm = confirmText.liveForm;
    var isNavigatingWrite = confirmText.isNavigatingWrite;
    var describeLiveForm = confirmText.describeLiveForm;
    var formatFieldChangeLine = confirmText.formatFieldChangeLine;
    var formatWriteFieldsHeading = confirmText.formatWriteFieldsHeading;
    var formatWriteFieldsConfirmMessage = confirmText.formatWriteFieldsConfirmMessage;
    var formatToolConfirmMessage = confirmText.formatToolConfirmMessage;
    var formatConfirmMessage = confirmText.formatConfirmMessage;
    var describeWriteFieldChanges = confirmText.describeWriteFieldChanges;
    var formatWriteFieldsIntro = confirmText.formatWriteFieldsIntro;
    var formatWriteFieldsFooter = confirmText.formatWriteFieldsFooter;
    var formatTargetDescription = confirmText.formatTargetDescription;
    var formatRefusalMessage = confirmText.formatRefusalMessage;
    var failedLabels = confirmText.failedLabels;
    var formatApplyOutcomeMessage = confirmText.formatApplyOutcomeMessage;
    var formKey = config.formKey;
    var skills = config.skills;

    // A tool can name itself (PresentableToolInterface); the rest keep the title derived from the name
    var toolTitles = {};
    (skills || []).forEach(function(s) {
        if (s && s.name && s.title) toolTitles[s.name] = s.title;
    });
    skillTitle = function(toolName) {
        return toolTitles[toolName] || text.skillTitle(toolName);
    };
    toolLabel = function(tool) {
        return skillTitle(tool.name) + (tool.input && tool.input.action ? ' · ' + tool.input.action : '');
    };
    var commands = config.commands || [];
    // Widget and skill-card builders (js/mago-ui.js); loaded before this file by panel.phtml.
    var UI = options.ui;
    // The product form (W22) is drawn from an answer, so its labels are set here, globally.
    UI.labels.formFields = {
        price: t('Price'),
        qty: t('Stock'),
        weight: t('Weight'),
        description: t('Description'),
        short_description: t('Short description'),
        category: t('Category'),
        website: t('Website')
    };
    UI.labels.formRequired = t('required');
    UI.labels.formNote = t('Fill in what you know, the rest can wait.');
    UI.labels.formSubmit = t('Send');
    // A ```mago fenced block holds a widget spec ({"type": "stat", ...} or a
    // list of them) and renders as the matching widget. While the block is
    // still streaming in, the JSON is incomplete and a skeleton holds its place;
    // a block that is still invalid once the answer is complete renders nothing.
    var markdown = markdownRenderer.create({
        adminPath: config.adminPath,
        tableLabel: t('Table'),
        renderFencedBlock: function(lang, code, resolveUrls) {
            if (lang !== 'mago' || !UI) return null;
            return UI.renderJson(code, resolveUrls) || (widgetsStreaming ? UI.skeleton().outerHTML : '');
        }
    });
    var conversationId = null;
    var busy = false;
    var NO_INLINE_SLASH = -1;
    var INLINE_SLASH_PATTERN = /(^|\s)\/([^\s\/]*)$/;
    var SLASH_WORD_REST_PATTERN = /^[^\s\/]*/;
    var NO_HIGHLIGHT = -1;
    var slashActive = false;
    var slashMenuNode = null;
    var announcedSlashCount = null;
    var slashIndex = 0;
    var inlineSlashStart = NO_INLINE_SLASH;
    var inlineSlashEnd = NO_INLINE_SLASH;
    var isOpenedFromSkillsHint = false;
    var filteredItems = [];
    var NAVIGATE_STATUS_CLASS = 'mago-navigate-status';
    /* How close to the bottom, in pixels, still counts as reading the end of the conversation. */
    var END_OF_CONVERSATION_MARGIN = 40;

    // Everything below that touches the page the chat sits on goes through the host (see
    // panel-host.js); the host reaches back into the chat only through these hooks.
    var hostContext = {
        t: t,
        formatTargetDescription: formatTargetDescription,
        showStatus: showNavigateStatus,
        hideStatus: hideNavigateStatus,
        addAssistantMessage: function (message) { addTextMsg('assistant', message); },
        reportOutcome: reportApplyOutcome
    };

    // send() is synchronous and cannot await a module load, so the host is started once here and
    // answers from what it has by then ("no form" until its bridge has loaded, never an exception).
    host.start(hostContext);

    // A request carries what the host saw of the page at that moment (null when there is nothing).
    function buildPageContext(settled) {
        return host.pageContext(settled);
    }

    function applyFormDirective(directive, onOutcome) {
        host.applyDirective(directive, onOutcome, hostContext);
    }

    // The browser leaves for the target page the moment form_navigate arrives, but a product edit
    // page takes a few seconds to answer, and the target page then waits for its form to register
    // before anything is staged. Without this the panel simply goes quiet for that whole stretch.
    // The status is a message of its own, with the same spinner a running tool shows, and locks
    // the input for as long as it is up; on the page being left it also stays the last thing in
    // the panel when the model's reply and the "done" event land after it.
    function showNavigateStatus(text) {
        hideNavigateStatus();
        var el = document.createElement('div');
        el.className = 'mago-message is-assistant ' + NAVIGATE_STATUS_CLASS;
        el.innerHTML = '<div class="mago-tool-status"><span class="mago-tool-status-spinner"></span>'
            + '<span class="mago-tool-status-text">' + esc(text) + '</span></div>';
        msgs.insertBefore(el, loading);
        msgs.scrollTop = msgs.scrollHeight;
        lockInput();
    }

    function hideNavigateStatus() {
        var el = navigateStatusElement();
        if (!el) return;
        el.remove();
        unlockInput();
    }

    function navigateStatusElement() {
        return msgs.querySelector('.' + NAVIGATE_STATUS_CLASS);
    }

    function keepNavigateStatusLast() {
        var el = navigateStatusElement();
        if (!el) return;
        msgs.insertBefore(el, loading);
        msgs.scrollTop = msgs.scrollHeight;
        lockInput();
    }

    // The navigate status shows a spinner of its own, so the panel's own one stays hidden for as
    // long as the status holds the lock.
    function lockInput() {
        setBusy(true);
        loading.style.display = 'none';
    }

    // Every place a turn ends releases the input through here, so the end of the turn that started
    // a navigation does not re-enable it underneath the status the navigation is still showing.
    // The status itself is what releases the input, once the target page has staged its fields or
    // given up waiting for the form.
    function releaseInput() {
        loading.style.display = 'none';
        if (navigateStatusElement()) return;
        unlockInput();
    }

    function unlockInput() {
        setBusy(false);
    }














    function reportApplyOutcome(result) {
        if (!result) return;
        var text = formatApplyOutcomeMessage(result);
        if (!text) return;
        addTextMsg('assistant', text);
    }

    // What a shell stores for the next page load (open, full size, the conversation on screen) may
    // have changed; the core only says so ('state'), whoever listens decides what to keep.
    function saveState() {
        emit('state', {});
    }

    function qs(s) { return root.querySelector(s); }
    var chat = qs('#mago-chat');
    var msgs = qs('#mago-messages');
    var input = qs('#mago-input');
    var loading = qs('#mago-loading');
    var sendBtn = qs('#mago-send');
    var slashMenu = qs('#mago-slash-menu');
    // The slash menu serves the chat's own input and any field attached with attachSlashField() (the
    // chat bar): the field it was opened from, and the container it renders in next to that field.
    var slashField = input;
    var slashHost = slashMenu;
    var slashHosts = new Map();

    // Nothing to bind to without the conversation's own container.
    if (!chat) {
        return null;
    }

    keepLatestInView();

    // Whatever lands at the end of the conversation (the thinking indicator, tool tags, the
    // thumbs, a product image that finishes loading) stays in view while the admin is reading the
    // end, without each of those places having to scroll. Something the admin opens themselves,
    // such as "Show 15 more" or a trace line, is not followed, or what they opened would slide
    // out of view. A sent question and a streaming answer still scroll on their own.
    function keepLatestInView() {
        var isAtEnd = true;
        var isOpenedByAdmin = false;
        function followEnd() {
            if (isAtEnd && !isOpenedByAdmin) msgs.scrollTop = msgs.scrollHeight;
        }
        function readIsAtEnd() {
            isAtEnd = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight <= END_OF_CONVERSATION_MARGIN;
        }
        listen(msgs, 'scroll', readIsAtEnd);
        // What the admin opened grows the conversation without a scroll event, so the end is
        // measured again once it has: a later change then does not jump past what they opened.
        listen(msgs, 'click', function() {
            isOpenedByAdmin = true;
            setTimeout(function() {
                isOpenedByAdmin = false;
                readIsAtEnd();
            }, 0);
        }, true);
        listen(msgs, 'load', followEnd, true);
        followObserver = new MutationObserver(followEnd);
        followObserver.observe(msgs, {
            childList: true, subtree: true, characterData: true,
            attributes: true, attributeFilter: ['style', 'class', 'open']
        });
    }

    function clearMsgs() {
        var hadNavigateStatus = !!navigateStatusElement();
        var nodes = msgs.querySelectorAll('.mago-message, .mago-date-sep');
        for (var i = 0; i < nodes.length; i++) nodes[i].remove();
        loading.style.display = 'none';
        // The cards these would retire were just removed; a stale teardown firing in the next
        // conversation would log a skip that never happened.
        openConfirmCards.length = 0;

        // Starting a new chat or loading another conversation throws the navigate status away with
        // everything else, and the lock it holds on the input has to go with it, or the panel is
        // left unable to send anything.
        if (hadNavigateStatus) unlockInput();
    }

    // The header subtitle names the conversation being viewed; empty on a fresh chat.
    function setSubtitle(text) {
        var el = qs('#mago-subtitle');
        if (el) el.textContent = text || '';
        emit('title', {title: text || ''});
    }

    /**
     * Reads a short message out to screen readers through the panel's hidden status region.
     *
     * @param {string} message
     * @returns {void}
     */
    function announce(message) {
        var region = qs('#mago-announcer');
        if (!region) return;
        // Cleared first so the same message twice in a row is still announced.
        region.textContent = '';
        setTimeout(function() { region.textContent = message; }, 50);
    }

    /**
     * Reads a finished reply out to screen readers. Streaming rewrites the message on every
     * chunk, so the message list itself is not a live region; the reply is announced once, whole.
     *
     * @param {HTMLElement|null} msgEl
     * @returns {void}
     */
    function announceReply(msgEl) {
        if (!msgEl) return;
        var content = msgEl.querySelector('.mago-message-content');
        var answer = content ? content.textContent.replace(/\s+/g, ' ').trim() : '';
        var parts = [];
        if (answer) parts.push(t('%1 replied: %2', config.assistantName, answer));
        if (msgEl.querySelector('.mago-confirm-actions')) parts.push(t('Waiting for your confirmation.'));
        if (parts.length) announce(parts.join(' '));
    }

    // Busy drives the "Working" pill in the header and the send button state.
    function setBusy(state) {
        if (state && !busy) announce(t('%1 is working…', config.assistantName));
        busy = state;
        chat.classList.toggle('is-busy', state);
        loading.style.display = state ? '' : 'none';
        sendBtn.disabled = state;
    }

    // Slash menu: two kinds of entries. Commands ("/cache flush") run directly against
    // Magento and are sent as typed; skills expand to a prompt for the assistant.
    var slashItems = [];
    commands.forEach(function(c) {
        c.subcommands.forEach(function(sub) {
            slashItems.push({
                type: 'command',
                command: c.name,
                full: c.name + ' ' + sub.name,
                label: '/' + c.name + ' ' + sub.name + (sub.args ? ' ' + sub.args : ''),
                description: sub.description,
                readOnly: sub.readOnly
            });
        });
    });
    skills.forEach(function(s) {
        slashItems.push({
            type: 'skill',
            full: s.name,
            label: '/' + s.name,
            description: s.description,
            readOnly: s.readOnly,
            skill: s
        });
    });

    function matchesSlashItem(item, q) {
        // A command only runs as the whole message, so mid-sentence the menu offers skills only,
        // matched on their name: a path like /checkout in a question would otherwise hit a description.
        if (isInlineSlash()) return item.type === 'skill' && item.full.indexOf(q) !== -1;
        if (!q) return true;
        if (item.type === 'command') {
            // Once arguments follow the command the entry drops out, so Enter sends instead of completing.
            return item.full.indexOf(q) !== -1;
        }
        return item.full.indexOf(q) !== -1 || item.description.toLowerCase().indexOf(q) !== -1;
    }

    function showSlashMenu(filter, field) {
        field = field || input;
        if (slashActive && field !== slashField) hideSlashMenu();
        slashField = field;
        slashHost = field === input ? slashMenu : slashHosts.get(field);
        var q = (filter || '').toLowerCase();
        filteredItems = slashItems.filter(function(item) { return matchesSlashItem(item, q); });
        if (!filteredItems.length) {
            hideSlashMenu();
            return;
        }
        slashIndex = hasHighlightOnOpen() ? 0 : NO_HIGHLIGHT;
        slashActive = true;
        slashHost.innerHTML = '';
        // S14 skill menu: one row per entry with its risk colour. Commands and skills
        // get a group heading inside the one menu when both kinds survive the filter.
        var hasCommands = filteredItems.some(function(i) { return i.type === 'command'; });
        var hasSkills = filteredItems.some(function(i) { return i.type === 'skill'; });
        slashMenuNode = UI.skillMenu({
            itemClass: 'mago-slash-item',
            title: hasCommands ? (hasSkills ? 'Commands and skills' : 'Commands') : 'Skills',
            skills: filteredItems.map(function(item) {
                return {
                    name: item.full,
                    title: item.label,
                    description: item.description,
                    risk: item.readOnly ? 'read' : 'write',
                    group: hasCommands && hasSkills ? (item.type === 'command' ? 'Commands' : 'Skills') : null
                };
            }),
            activeIndex: slashIndex,
            onSelect: function(entry, i) { selectSlashItem(filteredItems[i]); }
        });
        slashHost.appendChild(slashMenuNode);
        slashHost.classList.add('is-visible');
        slashField.setAttribute('aria-controls', slashMenuNode.magoListId);
        if (isHighlighted()) {
            slashField.setAttribute('aria-activedescendant', slashMenuNode.magoItems[slashIndex].id);
        } else {
            slashField.removeAttribute('aria-activedescendant');
        }
        if (filteredItems.length !== announcedSlashCount) {
            announcedSlashCount = filteredItems.length;
            announce(slashMenuAnnouncement());
        }
    }

    // Mid-sentence a /word is often a path ("404s on /customer"), so Enter keeps sending until the
    // admin picks a row with the arrow keys; Tab and a click still insert. The skills hint is a
    // request to pick, so its menu starts on the first row.
    function hasHighlightOnOpen() {
        return !isInlineSlash() || isOpenedFromSkillsHint;
    }

    function isHighlighted() {
        return slashIndex !== NO_HIGHLIGHT;
    }

    function slashMenuAnnouncement() {
        if (!isHighlighted()) {
            return filteredItems.length === 1
                ? t('1 skill. Press Tab to insert.')
                : t('%1 skills. Use up and down to choose, Tab to insert.', filteredItems.length);
        }
        return filteredItems.length === 1
            ? t('1 suggestion. Press Enter to insert.')
            : t('%1 suggestions. Use up and down to choose, Enter to insert.', filteredItems.length);
    }

    // S12: every write the assistant ran (or skipped, or that failed) in this browser session,
    // kept in sessionStorage so it survives the page loads an admin makes between questions.
    var logBtn = qs('#mago-log');
    var sessionLog = createSessionLog(logBtn, UI);



    function hideSlashMenu() {
        slashActive = false;
        inlineSlashStart = NO_INLINE_SLASH;
        inlineSlashEnd = NO_INLINE_SLASH;
        isOpenedFromSkillsHint = false;
        slashMenuNode = null;
        announcedSlashCount = null;
        slashHost.classList.remove('is-visible');
        slashHost.innerHTML = '';
        slashField.removeAttribute('aria-controls');
        slashField.removeAttribute('aria-activedescendant');
    }

    function selectSlashItem(item) {
        var field = slashField;
        if (isInlineSlash()) {
            insertSkillAtSlash(item.skill);
        } else {
            field.value = item.type === 'command'
                ? '/' + item.full + ' '
                : 'Use the ' + item.skill.name + ' skill to ';
        }
        if (field === input) autoGrow();
        hideSlashMenu();
        field.focus();
    }

    function isInlineSlash() {
        return inlineSlashStart !== NO_INLINE_SLASH;
    }

    // "Make sure to use /conf" becomes "Make sure to use the config_writer skill ", the rest stays, wherever the caret went.
    function insertSkillAtSlash(skill) {
        var reference = 'the ' + skill.name + ' skill ';
        input.value = input.value.substring(0, inlineSlashStart) + reference + input.value.substring(inlineSlashEnd);
        var newCaret = inlineSlashStart + reference.length;
        input.setSelectionRange(newCaret, newCaret);
    }

    // The input already holds a complete command ("/cache flush") or a bare command name
    // ("/cache", which the backend answers with its usage), so Enter should send, not complete.
    function isTypedCommand(item) {
        if (!item || item.type !== 'command') return false;
        var typed = slashField.value.trim().toLowerCase();
        return typed === '/' + item.full || typed === '/' + item.command;
    }

    function updateSlashHighlight() {
        if (!slashMenuNode) return;
        slashMenuNode.magoSetActive(slashIndex);
        slashField.setAttribute('aria-activedescendant', slashMenuNode.magoItems[slashIndex].id);
    }

    function autoGrow() {
        var MAX = 240;
        // border-box: scrollHeight excludes the border, so add it back or the
        // field ends up 2px short and shows a scrollbar on a single line.
        var border = input.offsetHeight - input.clientHeight;
        input.style.height = 'auto';
        var full = input.scrollHeight + border;
        input.style.height = Math.min(full, MAX) + 'px';
        input.style.overflowY = full > MAX ? 'auto' : 'hidden';
    }

    // Privacy mode (#97 decision 3): non-blocking hint for FP-prone patterns (postcode, loose digit
    // runs) that the server-side scrub deliberately leaves alone; email/IBAN/BSN/VAT/phone are
    // tokenised server-side regardless. Never blocks sending.
    var privacyHint = qs('#mago-privacy-hint');
    var privacyHintPatterns = [
        /\b\d{4}\s?[A-Za-z]{2}\b/,
        /(?:\d[\s\-]?){10,}/,
        /[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i
    ];
    function updatePrivacyHint(v) {
        if (!privacyHint) return;
        var hit = v.length > 5 && privacyHintPatterns.some(function(p) { return p.test(v); });
        if (hit && privacyHint.hidden) announce(privacyHint.textContent.trim());
        privacyHint.hidden = !hit;
    }

    var imagePrivacyHint = qs('#mago-image-privacy-hint');

    function syncSendButton() {
        var hasText = !!input.value.trim();
        var hasImages = !!(imageAttachments && imageAttachments.hasAny());
        sendBtn.classList.toggle('is-idle', !hasText && !hasImages);
        if (imagePrivacyHint) {
            if (hasImages && imagePrivacyHint.hidden) {
                announce(imagePrivacyHint.textContent.trim());
            }
            imagePrivacyHint.hidden = !hasImages;
        }
    }

    listen(input, 'input', function() {
        autoGrow();
        var v = input.value;
        syncSendButton();
        updatePrivacyHint(v);
        if (isStartOfMessageSlash(v)) {
            inlineSlashStart = NO_INLINE_SLASH;
            showSlashMenu(v.replace(/^\s+/, '').substring(1), input);
            return;
        }
        var caret = input.selectionStart;
        var inlineSlash = INLINE_SLASH_PATTERN.exec(v.substring(0, caret));
        if (!inlineSlash) {
            hideSlashMenu();
            return;
        }
        // The /word runs on past the caret when the admin corrects a letter inside it.
        var wordRest = SLASH_WORD_REST_PATTERN.exec(v.substring(caret))[0];
        inlineSlashStart = inlineSlash.index + inlineSlash[1].length;
        inlineSlashEnd = caret + wordRest.length;
        showSlashMenu(inlineSlash[2] + wordRest, input);
    });

    // send() trims the message, so " /cache flush" still runs as a command.
    function isStartOfMessageSlash(value) {
        return value.replace(/^\s+/, '').charAt(0) === '/';
    }

    // #359: the "/ for skills" hint on the welcome screen types the / for the admin: on its own
    // in an empty input, after the question otherwise, so the picked skill lands at the end of it.
    var skillsHint = qs('#mago-skills-hint');
    if (skillsHint) {
        listen(skillsHint, 'click', function() {
            var question = input.value.replace(/\s+$/, '');
            if (!isStartOfMessageSlash(question)) {
                input.value = question === '' ? '/' : question + ' /';
            }
            isOpenedFromSkillsHint = true;
            input.focus();
            input.setSelectionRange(input.value.length, input.value.length);
            input.dispatchEvent(new Event('input'));
        });
    }

    /**
     * Arrow keys, Enter, Tab and Escape while the slash menu is open, for whichever field it serves.
     * Returns true when the key was the menu's; run() sends a complete command as typed.
     */
    function handleSlashKey(e, run) {
        if (!slashActive) return false;
        if (e.keyCode === 13 && !isHighlighted()) { // enter with no row picked sends, see hasHighlightOnOpen
            hideSlashMenu();
            return false;
        }
        if (e.keyCode === 38) { // up
            e.preventDefault();
            slashIndex = Math.max(0, slashIndex - 1);
            updateSlashHighlight();
            return true;
        }
        if (e.keyCode === 40) { // down
            e.preventDefault();
            slashIndex = Math.min(filteredItems.length - 1, slashIndex + 1);
            updateSlashHighlight();
            return true;
        }
        if (e.keyCode === 13 && isTypedCommand(filteredItems[slashIndex])) { // enter on a complete command runs it
            e.preventDefault();
            hideSlashMenu();
            run();
            return true;
        }
        if (e.keyCode === 13 || e.keyCode === 9) { // enter or tab
            e.preventDefault();
            selectSlashItem(filteredItems[isHighlighted() ? slashIndex : 0]);
            return true;
        }
        if (e.keyCode === 27) { // escape
            e.preventDefault();
            hideSlashMenu();
            return true;
        }
        return false;
    }

    /**
     * Gives another text field (the chat bar) the chat's slash menu, rendered in host; run() sends
     * that field's complete command. Only a "/" at the start opens it there, never mid-sentence.
     */
    function attachSlashField(field, host, run) {
        slashHosts.set(field, host);
        listen(field, 'input', function () {
            var v = field.value;
            if (isStartOfMessageSlash(v)) {
                inlineSlashStart = NO_INLINE_SLASH;
                showSlashMenu(v.replace(/^\s+/, '').substring(1), field);
            } else if (slashField === field) {
                hideSlashMenu();
            }
        });
        listen(field, 'keydown', function (e) {
            if (slashField === field) handleSlashKey(e, run);
        });
    }

    input.onkeydown = function(e) {
        if (slashField === input && handleSlashKey(e, send)) return;
        if (e.keyCode === 13 && !e.shiftKey) { e.preventDefault(); send(); }
    };
    sendBtn.onclick = send;

    // Voice input (#141): the browser's speech recognition adds the spoken words to the input. The
    // acknowledgement of the privacy card is remembered per browser; without storage it is asked again.
    var VOICE_CONSENT_KEY = 'mago-voice-consent';

    function hasVoiceConsent() {
        try {
            return localStorage.getItem(VOICE_CONSENT_KEY) === '1';
        } catch (e) {
            return false;
        }
    }

    function rememberVoiceConsent() {
        try {
            localStorage.setItem(VOICE_CONSENT_KEY, '1');
        } catch (e) {
            // Storage is blocked: the card is simply shown again next time.
        }
    }

    function voiceConsentText() {
        var wrap = document.createElement('div');
        [
            t('Speech is turned into text by your browser\'s own speech service (for example Google for Chrome). The audio goes to that vendor, not to %1 or the AI provider, and %1 has no control over how it is handled there. Only the resulting text reaches the assistant, and it is treated exactly like typed text.', config.assistantName),
            t('Avoid speaking customer details aloud.')
        ].forEach(function (sentence) {
            var paragraph = document.createElement('p');
            paragraph.textContent = sentence;
            wrap.appendChild(paragraph);
        });
        return wrap;
    }

    function requireVoiceConsent(proceed) {
        if (hasVoiceConsent()) {
            proceed();
            return;
        }
        if (msgs.querySelector('.mago-voice-consent')) return;
        var holder = addMsg('assistant', '');
        var removeCard = function () {
            holder.remove();
            if (!msgs.querySelector('.mago-message')) chat.classList.add('is-empty');
        };
        var card = UI.skillAsk({
            title: t('Voice input'),
            text: voiceConsentText(),
            params: [],
            allowLabel: t('I understand, turn on the microphone'),
            laterLabel: t('Not now'),
            onAllow: function () {
                rememberVoiceConsent();
                removeCard();
                proceed();
            },
            onLater: function () {
                removeCard();
                // The card had the focus; without this it is lost and Escape no longer closes the panel
                input.focus();
            }
        });
        card.classList.add('mago-voice-consent');
        holder.querySelector('.mago-message-content').appendChild(card);
        msgs.scrollTop = msgs.scrollHeight;
    }

    var voiceInput = config.voiceInput ? createVoiceInput({
        input: input,
        button: qs('#mago-mic'),
        lang: config.voiceLocale,
        t: t,
        requireConsent: requireVoiceConsent,
        onError: function (sentence) { addTextMsg('assistant', sentence); }
    }) : null;

    var imageAttachments = Boolean(config.imageUploadsEnabled) ? createImageAttachments({
        button: qs('#mago-attach'),
        fileInput: qs('#mago-image-input'),
        previewEl: qs('#mago-attachments-preview'),
        dropTargets: [chat],
        input: input,
        t: t,
        onChange: syncSendButton,
        onError: function (sentence) { showError(addMsg('assistant', ''), sentence); }
    }) : null;



    function loadConversation(id, title) {
        clearMsgs();
        if (imageAttachments) imageAttachments.clear();
        lastDateLabel = '';
        conversationId = id;
        chat.classList.remove('is-empty');
        setSubtitle(title || '');
        loading.style.display = '';

        var fd = new FormData();
        fd.append('form_key', formKey);
        fd.append('conversation_id', id);

        fetch(config.loadUrl, {
            method: 'POST',
            headers: {'X-Requested-With':'XMLHttpRequest'},
            body: fd,
            credentials: 'same-origin'
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            loading.style.display = 'none';
            // The saved conversation is gone or owned by another admin (e.g. after logging in as a
            // different user in the same tab); drop the dead id and start fresh, or it fails here on
            // every page load.
            if (data && data.error) {
                conversationId = null;
                saveState();
                showGreeting();
                return;
            }
            var loaded = data.messages || [];
            var tokens = data.tokens || {};
            if (!loaded.length) {
                showGreeting();
                return;
            }
            // Tool calls live on the assistant row that ran them, but the answer they produced is
            // the next row, so they are carried forward until there is a bubble to hang them on.
            var pendingTools = [];
            loaded.forEach(function(m) {
                var tools = parseToolCalls(m).map(function(t) {
                    // Stored impact and caution lines are tokenised like message content; the
                    // rebuilt card must show the real values the admin decides over, as text,
                    // through the same token map as everything else.
                    if (t.impacts && t.impacts.length) {
                        t.impacts = t.impacts.map(function(line) {
                            return vaultTokens.replaceTokens(line, tokens);
                        });
                    }
                    return t;
                });
                if (m.role === 'assistant' && tools.length) {
                    pendingTools = pendingTools.concat(tools);
                }

                // A still-pending proposal can come with text before it ("I will add that note");
                // live, that text and the card share one bubble, so the reload has to rebuild the
                // card there too or the admin is left without Allow / Not now (#364).
                var hasText = !!(m.content || '').trim();
                var isPending = parseInt(m.pending_confirmation, 10) === 1;
                var isConfirmRow = m.role === 'assistant' && tools.length && (!hasText || isPending);
                if (isConfirmRow) {
                    addDateSep(m.created_at);
                    // No timestamp: live this bubble only ever holds the card, and the time of the
                    // turn is printed under the answer that follows it.
                    var confirmEl = addMsg('assistant', hasText ? renderMd(m.content, tokens) : '');
                    replayTools(confirmEl, pendingTools, tools);
                    pendingTools = [];
                    if (isPending) {
                        showConfirmButtons(confirmEl, {messageId: m.entity_id}, tools);
                    } else {
                        restoreWriteResult(confirmEl, tools);
                    }
                } else if ((m.role === 'user' || m.role === 'assistant') && ((m.content || '').trim() || (m.role === 'user' && m.attachments && m.attachments.length))) {
                    addDateSep(m.created_at);
                    // No timestamp: a live bubble never carries one, and a reloaded conversation
                    // that grows them is not the same conversation the admin was just looking at.
                    var msgEl = m.role === 'user'
                        ? addTextMsg('user', vaultTokens.replaceTokens(m.content || '', tokens), m.attachments || [])
                        : addMsg('assistant', renderMd(m.content, tokens));
                    if (m.role === 'assistant') {
                        attachFeedback(msgEl, m.entity_id, m.rating || null);
                    }
                    if (m.role === 'assistant' && pendingTools.length) {
                        replayTools(msgEl, pendingTools);
                        pendingTools = [];
                    }
                }
            });
            saveState();
        })
        .catch(function() {
            loading.style.display = 'none';
            conversationId = null;
            showGreeting();
            saveState();
        });
    }

    var widgetsStreaming = false;

    // Renders an answer that is still coming in: an incomplete widget block shows a skeleton.
    function renderStreamingMd(t, tokens) {
        widgetsStreaming = true;
        try {
            return renderMd(t, tokens);
        } finally {
            widgetsStreaming = false;
        }
    }

    // Only the model's own answer is markdown. Model output is attacker-influenceable (tool results
    // can carry injected instructions), so raw HTML in it shows as text, and what marked renders is
    // sanitized before innerHTML. tokens: the vault values its privacy tokens stand for, which go
    // in as text after sanitizing, so a customer's review or name can never become markup.
    function renderMd(t, tokens) {
        return markdown.renderText(t, tokens);
    }

    var lastDateLabel = '';

    function addDateSep(dateStr) {
        if (!dateStr) return;
        var d = new Date(dateStr.replace(' ', 'T') + 'Z');
        var label = d.toLocaleDateString([], {weekday:'short', month:'short', day:'numeric'});
        var today = new Date();
        if (d.toDateString() === today.toDateString()) label = 'Today';
        var yest = new Date(today); yest.setDate(yest.getDate()-1);
        if (d.toDateString() === yest.toDateString()) label = 'Yesterday';
        if (label !== lastDateLabel) {
            lastDateLabel = label;
            var sep = document.createElement('div');
            sep.className = 'mago-date-sep';
            sep.innerHTML = '<span>' + esc(label) + '</span>';
            msgs.insertBefore(sep, loading);
        }
    }


    function approxAttachmentBytes(att) {
        if (att && typeof att.size_bytes === 'number' && att.size_bytes > 0) {
            return att.size_bytes;
        }
        var url = att && typeof att.data_url === 'string' ? att.data_url : '';
        var idx = url.indexOf(',');
        if (idx === -1) return 0;
        return Math.floor(((url.length - idx - 1) * 3) / 4);
    }

    function formatAttachmentSize(bytes) {
        if (!bytes || bytes < 1024) return (bytes || 0) + ' B';
        if (bytes < 1024 * 1024) return Math.round(bytes / 1024) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    }

    var VALID_IMAGE_DATA_URL = /^data:image\/(png|jpeg|webp|gif);base64,[A-Za-z0-9+\/=]+$/;

    // Anything that is not the model's answer (what the admin typed, the panel's own notices) is
    // shown exactly as written: a text node, never markdown or HTML.
    function addTextMsg(role, text, attachments) {
        const msgEl = addMsg(role, '');
        const contentEl = msgEl.querySelector('.mago-message-content');
        const validAttachments = (attachments || []).filter(function (att) {
            return att && typeof att.data_url === 'string' && VALID_IMAGE_DATA_URL.test(att.data_url);
        });
        if (validAttachments.length) {
            const details = document.createElement('details');
            details.className = 'mago-msg-attachments-toggle';

            const summary = document.createElement('summary');
            summary.className = 'mago-msg-attachments-summary';

            const totalBytes = validAttachments.reduce(function (sum, att) {
                return sum + approxAttachmentBytes(att);
            }, 0);
            const firstMime = validAttachments[0].mime_type || 'image/png';
            const label = validAttachments.length === 1
                ? t('1 image attached (%1, %2)', formatAttachmentSize(totalBytes), firstMime)
                : t('%1 images attached (%2)', validAttachments.length, formatAttachmentSize(totalBytes));

            summary.innerHTML = '<svg class="mago-msg-attachments-chevron" xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 6 15 12 9 18"/></svg>'
                + '<svg class="mago-msg-attachments-clip" xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>';
            const labelSpan = document.createElement('span');
            labelSpan.className = 'mago-msg-attachments-label';
            labelSpan.textContent = label;
            summary.appendChild(labelSpan);

            const gallery = document.createElement('div');
            gallery.className = 'mago-msg-attachments';
            validAttachments.forEach(function (att) {
                const img = document.createElement('img');
                img.className = 'mago-msg-attachment-img';
                img.src = att.data_url;
                img.alt = att.name || t('Attached image');
                img.title = att.name || '';
                gallery.appendChild(img);
            });

            details.appendChild(summary);
            details.appendChild(gallery);
            contentEl.appendChild(details);
        }
        if (text) {
            const paragraph = document.createElement('p');
            paragraph.textContent = text;
            contentEl.appendChild(paragraph);
        }
        return msgEl;
    }

    function addMsg(role, html, timestamp) {
        var cls = role === 'user' ? 'is-user' : 'is-assistant';
        var timeHtml = timestamp ? '<div class="mago-msg-time">' + esc(formatTime(timestamp)) + '</div>' : '';
        var div = document.createElement('div');
        div.className = 'mago-message ' + cls;
        // Tool tags, then the read-only trace (S06), then the answer itself, as in
        // the design: what Mago looked up sits above what it concluded.
        div.innerHTML = '<div class="mago-tool-tags"></div>'
            + '<div class="mago-tool-trace mago-trace is-tight"></div>'
            + '<div class="mago-message-content">' + html + '</div>' + timeHtml;
        chat.classList.remove('is-empty');
        msgs.insertBefore(div, loading);
        msgs.scrollTop = msgs.scrollHeight;
        return div;
    }

    // Thumbs under an answer let the admin say whether it helped. Either thumb
    // copies the turn, with its tool calls and whatever the provider was sent and
    // sent back, into a row the Answer Feedback screen reads. Nothing about the
    // conversation changes, and the copy is what makes the feedback survive the
    // payload purge.
    //
    // A click saves the rating straight away, so one click is all it takes. The
    // S10 card that follows asks for an optional note; leaving it empty, or
    // pressing Escape, keeps the rating as it is.
    var RATINGS = ['up', 'down'];

    function attachFeedback(msgEl, messageId, rating) {
        if (!msgEl || !messageId || msgEl.querySelector('.mago-msg-feedback')) {
            return;
        }

        var group = document.createElement('div');
        group.className = 'mago-msg-feedback';
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', t('Rate this answer'));

        RATINGS.forEach(function (value) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'mago-msg-rate';
            btn.setAttribute('data-rating', value);
            btn.setAttribute('aria-label', value === 'up' ? t('Good answer') : t('Bad answer'));
            btn.title = btn.getAttribute('aria-label');
            btn.innerHTML = UI.icon(value === 'up' ? 'thumbsUp' : 'thumbsDown', 14).outerHTML;
            btn.addEventListener('click', function () {
                var open = msgEl.querySelector('.mago-feedback-ask');
                if (open) {
                    open.remove();
                }
                if (btn.getAttribute('aria-pressed') === 'true') {
                    sendFeedback(msgEl, group, messageId, {remove: true});
                    return;
                }
                sendFeedback(msgEl, group, messageId, {rating: value}, function () {
                    askNote(msgEl, group, messageId, value);
                });
            });
            group.appendChild(btn);
        });

        // Kept empty and in place from the start, so a screen reader announces what lands in it.
        var live = document.createElement('span');
        live.className = 'mago-feedback-live';
        live.setAttribute('role', 'status');
        group.appendChild(live);

        setRating(group, rating);
        msgEl.appendChild(group);
    }

    function setRating(group, rating) {
        group.classList.toggle('is-rated', !!rating);
        Array.prototype.forEach.call(group.querySelectorAll('.mago-msg-rate'), function (btn) {
            btn.setAttribute('aria-pressed', btn.getAttribute('data-rating') === rating ? 'true' : 'false');
        });
    }

    function setFeedbackBusy(group, busy) {
        Array.prototype.forEach.call(group.querySelectorAll('.mago-msg-rate'), function (btn) {
            btn.disabled = busy;
        });
    }

    // S10: the note is optional, so the card says so and an empty submit only
    // closes it. The chips are the reasons a thumbs down comes up with most.
    function askNote(msgEl, group, messageId, rating) {
        var isDown = rating === 'down';
        var question = isDown
            ? t('What was wrong with this answer? (optional)')
            : t('What was helpful about this answer? (optional)');
        var card = UI.paramPrompt({
            text: question,
            placeholder: isDown
                ? t('It said the order was shipped, but it was not')
                : t('It found the right orders straight away'),
            submitLabel: t('Send'),
            chips: isDown ? [
                {label: t('Wrong information'), value: t('Wrong information')},
                {label: t('Did not do what I asked'), value: t('Did not do what I asked')},
                {label: t('Missing something'), value: t('Missing something')}
            ] : null,
            onSubmit: function (note) {
                if (!note.trim()) {
                    card.remove();
                    return;
                }
                sendFeedback(msgEl, group, messageId, {rating: rating, note: note});
            }
        });
        card.classList.add('mago-feedback-ask');
        var input = card.querySelector('input');
        if (input) {
            input.setAttribute('aria-label', question);
            input.maxLength = 2000;
        }
        card.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                // Closes the card, not the panel: the panel only acts on an Escape nobody handled.
                e.preventDefault();
                card.remove();
                var pressed = group.querySelector('.mago-msg-rate[aria-pressed="true"]');
                if (pressed) {
                    pressed.focus();
                }
            }
        });
        msgEl.appendChild(card);
        msgs.scrollTop = msgs.scrollHeight;
        if (card.magoFocus) {
            card.magoFocus();
        }
    }

    // A note replaces the card with one quiet line, so the answer is not left
    // looking as though nothing happened. A plain rating needs no line: the
    // pressed thumb already says it.
    function sendFeedback(msgEl, group, messageId, options, onRated) {
        var card = msgEl.querySelector('.mago-feedback-ask');
        var removing = !!options.remove;
        setFeedbackBusy(group, true);

        fetch(config.flagUrl, {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                message_id: messageId,
                remove: removing,
                rating: options.rating || '',
                note: options.note || '',
                form_key: formKey
            })
        })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                setFeedbackBusy(group, false);
                if (card) {
                    card.remove();
                }
                if (d.error) {
                    showFeedbackLine(
                        msgEl,
                        removing
                            ? t('This feedback can only be removed under Answer Feedback.')
                            : t('Could not save your feedback.'),
                        'failed'
                    );
                    return;
                }
                setRating(group, d.rating || null);
                var line = msgEl.querySelector('.mago-feedback-line');
                if (line) {
                    line.remove();
                }
                if (removing) {
                    showFeedbackLine(msgEl, t('Feedback removed.'), 'done');
                } else if (options.note) {
                    showFeedbackLine(
                        msgEl,
                        d.note_saved ? t('Thanks for your feedback.') : t('This feedback was already resolved, so the note was not added.'),
                        d.note_saved ? 'done' : 'failed'
                    );
                } else if (onRated && d.rating === options.rating) {
                    onRated();
                }
            })
            .catch(function () {
                setFeedbackBusy(group, false);
                if (card) {
                    card.remove();
                }
                showFeedbackLine(msgEl, t('Could not save your feedback.'), 'failed');
            });
    }

    function showFeedbackLine(msgEl, text, state) {
        var existing = msgEl.querySelector('.mago-feedback-line');
        if (existing) {
            existing.remove();
        }
        var line = UI.readLine({text: text, state: state === 'failed' ? 'active' : 'done'});
        line.classList.add('mago-feedback-line');
        var live = msgEl.querySelector('.mago-feedback-live');
        if (live) {
            live.textContent = text;
        }
        if (state === 'failed') {
            line.classList.add('is-failed');
        }
        msgEl.appendChild(line);
        msgs.scrollTop = msgs.scrollHeight;
    }

    // The full result of a list the assistant read, as a file (#298). The server marks the calls
    // that can be downloaded, with a title and a row count; the export runs the call again with the
    // admin's own permissions. The rows only appear once the answer is stored, because the export
    // finds the call there.
    var EXPORT_FORMATS = [
        {
            format: 'csv', label: 'CSV', ariaLabel: 'Download %1 as CSV',
            some: 'Every row as CSV, not only the ones shown', all: 'All %1 rows as CSV',
            one: 'The 1 row as CSV', first: 'The first %1 of %2 rows as CSV'
        },
        {
            format: 'xlsx', label: 'Excel', ariaLabel: 'Download %1 as an Excel file',
            some: 'Every row as an Excel file, not only the ones shown', all: 'All %1 rows as an Excel file',
            one: 'The 1 row as an Excel file', first: 'The first %1 of %2 rows as an Excel file'
        }
    ];

    function exportCall(source) {
        var call = {
            id: source.tool_call_id || source.id,
            title: source.export_title || t('Full result'),
            rowCount: typeof source.export_row_count === 'number' ? source.export_row_count : null
        };
        return call.id && call.rowCount !== 0 ? call : null;
    }

    function exportTooltip(format, rowCount) {
        var max = config.exportMaxRows || 0;
        if (rowCount === null) return t(format.some);
        if (rowCount === 1) return t(format.one);
        if (max && rowCount > max) return t(format.first, UI.formatNumber(max), UI.formatNumber(rowCount));
        return t(format.all, UI.formatNumber(rowCount));
    }

    function exportLinks(call) {
        var base = config.exportUrl + (config.exportUrl.indexOf('?') === -1 ? '?' : '&')
            + 'conversation_id=' + encodeURIComponent(conversationId)
            + '&tool_call_id=' + encodeURIComponent(call.id);
        return EXPORT_FORMATS.map(function(f) {
            return {
                label: f.label,
                href: base + '&format=' + f.format,
                title: exportTooltip(f, call.rowCount),
                ariaLabel: t(f.ariaLabel, call.title)
            };
        });
    }

    function rowCountLabel(call) {
        var max = config.exportMaxRows || 0;
        if (call.rowCount === null) return call.title;
        if (call.rowCount === 1) return t('The 1 row');
        if (max && call.rowCount > max) return t('The first %1 of %2 rows', UI.formatNumber(max), UI.formatNumber(call.rowCount));
        return t('All %1 rows', UI.formatNumber(call.rowCount));
    }

    function exportRow(call, label) {
        return UI.downloadRow({title: label, links: exportLinks(call), labels: {download: t('Download')}});
    }

    // A list the answer drew: a table, a product list, or a markdown table
    var ANSWER_LIST = '.mago-table, .mago-entities, .mago-table-wrap';

    // With one downloadable lookup and a list in the answer, the download sits right under that
    // list, where the admin sees that more exists; a product list's "N more not shown" note becomes
    // the row. Otherwise there is no telling which list belongs to which lookup, so each gets a row
    // between the answer and its thumbs.
    function addExportRows(msgEl, calls) {
        if (!msgEl || !conversationId || !config.exportUrl || msgEl.querySelector('.mago-download-row')) return;
        var exportable = calls.map(exportCall).filter(Boolean);
        if (!exportable.length) return;
        var content = msgEl.querySelector('.mago-message-content');
        var list = exportable.length === 1 ? content.querySelector(ANSWER_LIST) : null;
        if (list) {
            attachToList(list, exportable[0]);
            return;
        }
        var box = document.createElement('div');
        box.className = 'mago-download-rows';
        exportable.forEach(function(call) { box.appendChild(exportRow(call, call.title)); });
        content.after(box);
    }

    function attachToList(list, call) {
        var note = list.querySelector(':scope > .mago-entity-more.is-note');
        var row = exportRow(call, note ? note.textContent : rowCountLabel(call));
        row.classList.add('is-attached');
        if (note) {
            note.replaceWith(row);
            return;
        }
        list.after(row);
    }

    // The file comes in the background, so the admin stays on the page they were on (an unsaved
    // form included) and a refusal shows here instead of on another page. A link opened in a new
    // tab or window still goes straight to the file.
    function downloadExport(link) {
        var row = link.closest('.mago-download-row');
        var previous = row.parentNode.querySelector('.mago-download-error');
        if (previous) previous.remove();
        link.setAttribute('aria-busy', 'true');
        fetch(link.href, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function(r) {
                var disposition = r.headers.get('Content-Disposition') || '';
                if (r.ok && disposition.indexOf('attachment') !== -1) {
                    var name = (disposition.match(/filename="([^"]+)"/) || [])[1] || 'export';
                    return r.blob().then(function(blob) { saveFile(blob, name); });
                }
                return r.json().catch(function() { return {}; }).then(function(d) {
                    throw new Error(d.error || t('Could not download the file.'));
                });
            })
            .catch(function(e) {
                var error = UI.callout({tone: 'danger', text: e.message || t('Could not download the file.')});
                error.classList.add('mago-download-error');
                row.after(error);
            })
            .then(function() { link.removeAttribute('aria-busy'); });
    }

    function saveFile(blob, name) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = name;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function() { URL.revokeObjectURL(url); }, 0);
    }

    listen(msgs, 'click', function(e) {
        var link = e.target.closest('.mago-download-link');
        if (!link || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        e.preventDefault();
        if (link.getAttribute('aria-busy') !== 'true') downloadExport(link);
    });

    // S06: a read-only call is one quiet line above the answer — spinner while
    // it runs, a check when it is done. The lines stay for as long as the answer
    // is on screen, so it is always clear what Mago looked up.
    function updateToolStatus(msgEl, toolName, status, message, doneMessage) {
        if (status === 'running') {
            var el = UI.readLine({text: message || ('Running ' + toolName + '…'), tool: toolName, state: 'active'});
            el.classList.add('mago-tool-status');
            el.setAttribute('data-tool', toolName);
            var trace = msgEl.querySelector('.mago-tool-trace');
            if (trace) {
                trace.insertBefore(el, trace.querySelector(':scope > .mago-tool-more'));
            } else {
                msgEl.querySelector('.mago-message-content').before(el);
            }
            foldTools(msgEl);
            msgs.scrollTop = msgs.scrollHeight;
        } else if (status === 'done' || status === 'failed') {
            var statusEl = msgEl.querySelector('.mago-tool-status[data-tool="' + toolName + '"]:not(.is-done)');
            if (statusEl) {
                statusEl.magoSetState(status, status === 'done' ? doneMessage : null);
                statusEl.classList.add('mago-tool-status', 'mago-readline', 'is-done');
                if (status === 'failed' && message) {
                    statusEl.title = message;
                }
                foldTools(msgEl);
            }
            return statusEl;
        }
        return null;
    }

    // Answer widgets arrive as static HTML from the markdown renderer, so their
    // interactions are wired here once, for built-in and registered widgets alike:
    // data-mago-send sends its value as the next message, data-mago-focus moves the
    // focus to the input, and a value prompt (S10) sends the value the admin typed.
    function askFromWidget(text) {
        if (!text || busy) return;
        input.value = text;
        input.dispatchEvent(new Event('input'));
        send();
    }

    // W22: an empty required field is pointed at instead of sent; a sent form locks, so the same
    // answer cannot go out twice.
    function submitForm(form) {
        if (!form || busy || form.classList.contains('is-sent')) return;
        var answer = UI.formAnswer(form);
        Array.prototype.forEach.call(form.querySelectorAll('.mago-form-input'), function(field) {
            field.removeAttribute('aria-invalid');
            field.parentNode.classList.remove('is-invalid');
        });
        if (answer.missing.length) {
            answer.missing.forEach(function(field) {
                field.setAttribute('aria-invalid', 'true');
                field.parentNode.classList.add('is-invalid');
            });
            answer.missing[0].focus();
            return;
        }
        if (!answer.text) return;
        form.classList.add('is-sent');
        Array.prototype.forEach.call(form.querySelectorAll('input, textarea, button'), function(control) {
            control.disabled = true;
        });
        askFromWidget(answer.text);
    }

    listen(msgs, 'click', function(e) {
        var scope = e.target.closest('.mago-message-content');
        if (!scope) return;
        var focusEl = e.target.closest('[' + UI.focusAttr + ']');
        if (focusEl && scope.contains(focusEl)) {
            e.preventDefault();
            input.focus();
            return;
        }
        var formSubmit = e.target.closest('.mago-form-submit');
        if (formSubmit && scope.contains(formSubmit)) {
            e.preventDefault();
            submitForm(formSubmit.closest('[' + UI.formAttr + ']'));
            return;
        }
        var sendEl = e.target.closest('[' + UI.sendAttr + ']');
        if (sendEl && scope.contains(sendEl)) {
            e.preventDefault();
            askFromWidget(sendEl.getAttribute(UI.sendAttr).trim());
            return;
        }
        // Chips a value prompt draws carry no send value; they still ask their label
        var chip = e.target.closest('.mago-chip, .mago-suggestion:not([href])');
        if (chip) {
            e.preventDefault();
            askFromWidget(chip.textContent.trim());
            return;
        }
        var submit = e.target.closest('.mago-field-row .mago-btn');
        if (submit) {
            var field = submit.parentNode.querySelector('.mago-field-input');
            if (field && field.value.trim()) askFromWidget(field.value.trim());
        }
    });

    listen(msgs, 'keydown', function(e) {
        if (e.key !== 'Enter' || !e.target.classList.contains('mago-field-input') || !e.target.closest('.mago-message-content')) {
            return;
        }
        var form = e.target.closest('[' + UI.formAttr + ']');
        if (form) {
            // Enter in a description starts a new line; in a one-line field it sends the form.
            if (e.target.tagName === 'TEXTAREA') return;
            e.preventDefault();
            submitForm(form);
            return;
        }
        e.preventDefault();
        if (e.target.value.trim()) askFromWidget(e.target.value.trim());
    });

    // An answered write comes back as the card it ended on: the S03 line with its request and
    // duration, the S04 card when it failed, or a muted line when it was declined. Without the
    // stored outcome there is nothing to tell these apart, so the row stays as it was asked.
    // A superseded proposal never ran and was not declined; its line says what happened to it.
    function supersededTitle(title) {
        return title + ' — ' + t('not run, replaced by your newer message');
    }

    function restoreWriteResult(msgEl, tools) {
        var first = tools[0] || null;
        if (!first || !first.status) return;

        var title = skillTitle(first.name);
        if (first.status === 'superseded') {
            title = supersededTitle(title);
        }
        var failed = tools.filter(function(t) { return t.status === 'failed'; })[0];
        if (failed) {
            msgEl.appendChild(UI.skillFailed({
                title: title + ' failed',
                text: failed.status_error || 'The action did not complete.',
                code: tools.length === 1 ? failed.name : null
            }));
            return;
        }

        // The live card sums every tool in the run; the restored one has to add up the same way
        // or a bulk confirmation comes back showing only its first action's time.
        var total = tools.reduce(function(sum, t) { return sum + (parseInt(t.status_duration_ms, 10) || 0); }, 0);
        var single = tools.length === 1 ? first : null;
        msgEl.appendChild(UI.skillLine({
            title: title,
            action: single && single.input ? single.input.action : null,
            duration: formatDuration(total),
            state: first.status === 'skipped' || first.status === 'superseded' ? 'skipped' : 'done',
            request: single ? single.input : undefined
        }));
    }

    // The live card measures in the browser and prints one decimal with a comma; a restored one
    // reads the server's milliseconds and has to land on the same shape.
    function formatDuration(ms) {
        var value = parseInt(ms, 10);
        if (!value) return undefined;

        return (value / 1000).toFixed(1).replace('.', ',') + 's';
    }

    // Draw a stored row's tools the way the live stream drew them: the tag, then the read-only
    // line with the outcome it ended on. A call that was denied or left unticked stored no status
    // and gets no line, exactly as it had none while the answer streamed.
    function replayTools(msgEl, tools, cardTools) {
        tools.forEach(function(t) {
            if (!t.name) return;
            addToolTag(msgEl, t.name);
            // A write is drawn as its own result card, which is what it collapsed into live; a
            // read line beside it would be a step the admin never saw.
            if (cardTools && cardTools.indexOf(t) !== -1) return;
            if (t.status !== 'done' && t.status !== 'failed') return;
            updateToolStatus(msgEl, t.name, 'running', t.status_message);
            updateToolStatus(msgEl, t.name, t.status, t.status_error, t.status_done_message);
        });
        addExportRows(msgEl, tools.filter(function(t) {
            return t.exportable && t.status === 'done' && !(cardTools && cardTools.indexOf(t) !== -1);
        }));
    }

    // Stored tool calls come back as a JSON string from the database and as an array from the
    // stream, and a half-written row can hold neither.
    function parseToolCalls(m) {
        if (!m || !m.tool_calls) return [];
        try {
            var tc = typeof m.tool_calls === 'string' ? JSON.parse(m.tool_calls) : m.tool_calls;
            return Array.isArray(tc) ? tc : [];
        } catch (e) {
            return [];
        }
    }

    function addToolTag(msgEl, toolName) {
        var tags = msgEl.querySelector('.mago-tool-tags');
        if (!tags) return;
        var tag = document.createElement('span');
        tag.className = 'mago-tool-tag';
        tag.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>'
            + esc(toolName);
        tags.insertBefore(tag, tags.querySelector(':scope > .mago-tool-more'));
        foldTools(msgEl);
    }

    // #312: a turn that runs the same read twenty times should not push the answer off screen.
    // Each row shows its first TOOL_FOLD_LIMIT entries and folds the rest behind a toggle; both
    // toggles open both rows. A running or failed line is never folded, the admin has to see what
    // is happening and what broke. Runs after every tag and status change, live and on reload.
    var TOOL_FOLD_LIMIT = 5;

    function foldTools(msgEl) {
        var tags = msgEl.querySelector('.mago-tool-tags');
        var trace = msgEl.querySelector('.mago-tool-trace');
        var tagCount = tags ? foldRow(tags, '.mago-tool-tag:not(.mago-tool-more)', function() { return true; }) : 0;
        var lineCount = trace ? foldRow(trace, '.mago-tool-status', function(line) {
            return line.classList.contains('is-done') && !line.classList.contains('is-failed');
        }) : 0;
        var expanded = msgEl.classList.contains('is-tools-expanded');
        // Open, one "Show less" is enough: under the trace, or on the tags when only they fold.
        var lineLabel = lineCount ? (expanded ? t('Show less') : t('…and %1 more tool calls', lineCount)) : '';
        var tagLabel = tagCount ? (expanded ? (lineLabel ? '' : t('Show less')) : t('+%1', tagCount)) : '';

        if (tags) setFoldToggle(msgEl, tags, tagLabel, 'mago-tool-tag');
        if (trace) setFoldToggle(msgEl, trace, lineLabel, 'mago-readline');
    }

    // Marks the entries past the limit that may fold and returns how many did.
    function foldRow(row, selector, mayFold) {
        var folded = 0;
        row.querySelectorAll(':scope > ' + selector).forEach(function(item, index) {
            var fold = index >= TOOL_FOLD_LIMIT && mayFold(item);
            item.classList.toggle('is-folded', fold);
            if (fold) folded++;
        });
        return folded;
    }

    // The toggle is always the last child of its row; an empty label removes it.
    function setFoldToggle(msgEl, row, label, styleClass) {
        var toggle = row.querySelector(':scope > .mago-tool-more');
        if (!label) {
            if (toggle) toggle.remove();
            return;
        }
        if (!toggle) {
            toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'mago-tool-more ' + styleClass;
            toggle.addEventListener('click', function() {
                msgEl.classList.toggle('is-tools-expanded');
                foldTools(msgEl);
                // Opening removes the +N chip; keep keyboard focus on the toggle that is left
                if (!toggle.isConnected) {
                    var next = msgEl.querySelector('.mago-tool-more');
                    if (next) next.focus();
                }
            });
        }
        toggle.textContent = label;
        toggle.setAttribute('aria-expanded', msgEl.classList.contains('is-tools-expanded') ? 'true' : 'false');
        row.appendChild(toggle);
    }

    // Errors land as a callout (W18) under whatever text already streamed.
    function showError(msgEl, text) {
        msgEl.appendChild(UI.callout({tone: 'danger', text: text || 'Unknown error'}));
        msgs.scrollTop = msgs.scrollHeight;
    }















    function showGreeting() {
        chat.classList.add('is-empty');
        setSubtitle('');
        loadAddons();
    }

    var addonsAsked = false;

    // The newest add-ons, asked for once the welcome state is on screen.
    //
    // This is the whole reason there is an endpoint for it: the panel is on every admin page, so
    // fetching while a page renders would put someone else's server in the path of all of them, and
    // firing on load would cost a request on every page view for a section most of them never show.
    function loadAddons() {
        var host = qs('#mago-addons');
        if (addonsAsked || !host || !config.addonsUrl || !chat.classList.contains('is-open')) {
            return;
        }
        addonsAsked = true;

        fetch(config.addonsUrl, {credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                var addons = (d && d.addons) || [];
                if (!addons.length) {
                    return;
                }

                var label = document.createElement('div');
                label.className = 'mago-welcome-label';
                label.textContent = t('New available add-ons');

                // Heading and link share one row, so the link reads as part of the
                // section rather than as a footer under the last card.
                var head = document.createElement('div');
                head.className = 'mago-addons-head';
                head.appendChild(label);

                if (d.more_url) {
                    var more = document.createElement('a');
                    more.className = 'mago-addons-more';
                    more.href = d.more_url;
                    more.target = '_blank';
                    more.rel = 'noopener noreferrer';
                    more.textContent = t('All add-ons');
                    head.appendChild(more);
                }

                var list = document.createElement('div');
                list.className = 'mago-addons';
                addons.forEach(function (addon) {
                    list.appendChild(addonCard(addon));
                });

                host.appendChild(head);
                host.appendChild(list);
                host.hidden = false;
            })
            .catch(function () {
                // No add-ons is a normal answer; it is never worth telling the admin about.
            });
    }

    // Built node by node with textContent: every value here came off the network.
    function addonCard(addon) {
        var card = document.createElement(addon.url ? 'a' : 'div');
        card.className = 'mago-addon';
        if (addon.url) {
            card.href = addon.url;
            card.target = '_blank';
            card.rel = 'noopener noreferrer';
        }

        var icon = document.createElement('span');
        icon.className = 'mago-addon-icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = addon.icon || '\u25C6';

        var name = document.createElement('span');
        name.className = 'mago-addon-name';
        name.textContent = addon.name || '';

        var title = document.createElement('span');
        title.className = 'mago-addon-title';
        title.appendChild(name);

        var released = releaseDate(addon.released_at);
        if (released) {
            var date = document.createElement('span');
            date.className = 'mago-addon-date';
            date.textContent = released;
            title.appendChild(date);
        }

        var body = document.createElement('span');
        body.className = 'mago-addon-body';
        body.appendChild(title);

        if (addon.description) {
            var text = document.createElement('span');
            text.className = 'mago-addon-text';
            text.textContent = addon.description;
            body.appendChild(text);
        }

        card.appendChild(icon);
        card.appendChild(body);
        return card;
    }

    // The feed dates a release as a plain day (2026-09-24); the card shows it short,
    // in the browser's own locale. A date it cannot read is left out rather than
    // printed as "Invalid Date".
    function releaseDate(value) {
        if (!value) {
            return '';
        }
        var d = new Date(value + 'T00:00:00Z');
        if (isNaN(d.getTime())) {
            return '';
        }
        return d.toLocaleDateString([], {month: 'short', day: 'numeric', timeZone: 'UTC'});
    }

    var starters = chat.querySelectorAll('.mago-starter');
    for (var si = 0; si < starters.length; si++) {
        starters[si].onclick = function() {
            var question = this.getAttribute('data-question');
            if (!question || busy) return;
            input.value = question;
            send();
        };
    }

    function send(sendOptions) {
        var skipAttachments = !!(sendOptions && sendOptions.skipAttachments);
        var text = input.value.trim();
        var attachments = (!skipAttachments && imageAttachments) ? imageAttachments.getAll() : [];
        if ((!text && !attachments.length) || busy) return;
        if (voiceInput) voiceInput.cancel();
        if (!skipAttachments && imageAttachments) imageAttachments.clear();
        hideSlashMenu();
        input.value = '';
        sendBtn.classList.add('is-idle');
        autoGrow();
        updatePrivacyHint('');
        setBusy(true);
        supersedeOpenCards();
        addTextMsg('user', text, attachments);

        var msg = null;
        var content = null;
        var full = '';
        let tokens = {};

        // The host decides when the page is settled enough to describe (a form still registering
        // its fields is waited for, bounded); a host without a page calls back at once.
        host.whenSettled(postMessage);

        function postMessage(settled) {
        var payload = {
            message: text,
            conversation_id: conversationId,
            form_key: formKey,
            page_context: buildPageContext(settled),
            context: requestContext()
        };
        if (attachments.length) {
            payload.attachments = attachments;
        }
        fetch(config.streamUrl, {
            method: 'POST',
            headers: {'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body: JSON.stringify(payload),
            credentials: 'same-origin'
        }).then(function(r) {
            if (!r.ok) {
                throw new Error('HTTP ' + r.status);
            }
            var ct = r.headers.get('content-type') || '';
            if (ct.indexOf('text/event-stream') === -1) {
                return r.text().then(function(t) {
                    throw new Error('Expected SSE but got: ' + ct.substring(0, 50));
                });
            }
            var reader = r.body.getReader();
            var dec = new TextDecoder();
            var buf = '', evt = '';
            var gotDone = false;
            var writeToolDetected = false;
            var exportableCalls = [];
            var applyResult = null;
            var applyPending = false;
            var doneReached = false;

            // apply() now waits on a real signal (its form's provider component, task 009) before
            // writing anything, so its outcome can arrive after the "done" event that already ended
            // the turn. Whichever of the two happens second is what reports it, so the outcome
            // message still lands after the model's own reply either way, exactly as it did when
            // apply() was synchronous.
            function handleApplyOutcome(result) {
                applyPending = false;
                applyResult = result;

                if (doneReached) {
                    reportApplyOutcome(applyResult);
                    applyResult = null;
                }
            }

            function processLine(ln) {
                ln = ln.trim();
                if (ln.indexOf('event: ')===0) { evt=ln.substring(7); }
                else if (ln.indexOf('data: ')===0) {
                    try { var d=JSON.parse(ln.substring(6)); } catch(e){return;}
                    if (evt==='text'&&d.text) {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        tokens = vaultTokens.merge(tokens, d.tokens);
                        full+=d.text; content.innerHTML=renderStreamingMd(full, tokens); msgs.scrollTop=msgs.scrollHeight;
                    }
                    // The server caught a raw JSON/XML dump in the finished reply and is re-presenting it,
                    // or dropped a write proposed before its instructions were read: drop what streamed
                    // so the next answer streams into a clean message.
                    else if (evt==='replace') {
                        if (content) { full=''; content.innerHTML=''; }
                    }
                    else if (evt==='conversation') { conversationId=d.conversation_id; saveState(); }
                    else if (evt==='tool_call') {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        addToolTag(msg, d.name);
                    }
                    else if (evt==='tool_status') {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        updateToolStatus(msg, d.name, d.status, d.message, d.done_message);
                        if (d.status === 'done' && d.exportable) exportableCalls.push(d);
                    }
                    else if (evt==='form_apply') { applyPending = true; applyFormDirective(d, handleApplyOutcome); }
                    else if (evt==='confirm') {
                        writeToolDetected = true;
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        releaseInput();
                        // The event names the stored proposal (#332), so this card's Allow and
                        // Reject act on exactly the message it was drawn for.
                        showConfirmButtons(msg, {messageId: d.message_id, conversationId: conversationId}, d.tools || []);
                    }
                    else if (evt==='done') {
                        gotDone = true;
                        if (content && full) { content.innerHTML = renderMd(full, tokens); }
                        if(d.conversation_id) conversationId=d.conversation_id;
                        saveState(); releaseInput();
                        if (d.message_id && msg && !d.pending_confirmation) {
                            attachFeedback(msg, d.message_id, null);
                            addExportRows(msg, exportableCalls);
                        }
                        exportableCalls = [];
                        if (d.pending_confirmation && msg && !writeToolDetected) {
                            showConfirmButtons(msg, {messageId: d.message_id, conversationId: conversationId}, []);
                        }
                        announceReply(msg);
                        if (!d.pending_confirmation && writeToolDetected) {
                            writeToolDetected = false;
                        }
                        doneReached = true;
                        if (!applyPending) {
                            reportApplyOutcome(applyResult);
                            applyResult = null;
                        }
                        keepNavigateStatusLast();
                    }
                    else if (evt==='error') {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        showError(msg, d.error);
                    }
                }
            }

            function read(res) {
                buf += res.done ? dec.decode() : dec.decode(res.value, {stream:true});
                var lines = buf.split('\n'); buf = res.done ? '' : lines.pop();
                lines.forEach(processLine);
                if (res.done || gotDone) {
                    releaseInput();
                    emit('stream-end', {conversationId: conversationId});
                    return;
                }
                return reader.read().then(read);
            }
            return reader.read().then(read);
        }).catch(function(e) {
            releaseInput();
            emit('stream-end', {conversationId: conversationId});
            if (!msg) { msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
            showError(msg, 'Connection error: ' + e.message);
        });
        }
    }

    // S01: a write action asks first. The card names the skill, lists the
    // parameters it will run with and offers Allow / Not now. Once allowed it
    // turns into the S02 progress card, and when the run finishes into the S03
    // collapsed line; "Not now" leaves a muted line and no call is made.
    function isFormWrite(tool) {
        return !!tool && tool.name === 'page_form' && !!tool.input && tool.input.action === 'write_fields';
    }

    // Cards still waiting for an answer, each as a teardown that retires it. The server supersedes
    // every open proposal when a new message is stored (#332), and the panel mirrors that here so
    // no retired proposal is left with live buttons.
    var openConfirmCards = [];

    function supersedeOpenCards() {
        openConfirmCards.splice(0).forEach(function(retire) { retire(); });
    }

    // ids = {messageId, conversationId}: the confirm endpoints key on the message that asked.
    function showConfirmButtons(msgEl, ids, tools) {
        ids = ids || {};
        // Prevent duplicate confirm cards
        if (msgEl.querySelector('.mago-confirm-actions')) return;

        emit('confirmation-pending', {
            messageId: ids.messageId || null,
            conversationId: ids.conversationId || conversationId
        });
        tools = tools || [];
        var first = tools[0] || null;
        var title = first ? skillTitle(first.name) : 'Confirm action';
        var text = first && first.description ? first.description : 'I want to perform an action. Allow this?';

        /* A form write is the one confirmation the tool's own description cannot describe: what
           matters is which fields change and from what, read off the form open right now. The
           heading comes from chat/confirm-text.js and the field list from UI.fieldChanges, both as
           DOM with every value a text node; every field is listed, a long value folded but never
           cut. It replaces both the description and the parameter table, which would otherwise
           show the raw directive JSON. Every other tool keeps the generic card. */
        var formWriteMessage = isFormWrite(first) ? buildFormWriteMessage(first) : null;
        var hooks = {actions: 'mago-confirm-actions', allow: 'mago-btn--confirm', confirm: 'mago-btn--confirm', later: 'mago-btn--reject', cancel: 'mago-btn--reject'};
        var irreversible = tools.filter(function(t) { return t.irreversible; });
        var cautioned = tools.filter(function(t) { return t.caution; });
        var card;

        if (tools.length > 1) {
            // S08: several writes in one turn become a tick list; only the ticked ones run.
            title = tools.length + ' actions';
            card = UI.skillBulk({
                title: title,
                text: 'Tick each action you want to run. Nothing is ticked for you.',
                labels: {allArguments: t('Show all arguments'), fullValue: t('Show full value')},
                notice: irreversible.length ? UI.callout({tone: 'danger', text: irreversible.length + ' of these cannot be undone: ' + irreversible.map(function(t) { return toolLabel(t); }).join(', ') + '.'})
                    : cautioned.length ? UI.callout({
                        tone: 'warn',
                        text: t('Check these before you run them, and run only what you asked for yourself:') + ' '
                            + cautioned.map(function(c) { return toolLabel(c) + ': ' + (c.impacts || []).slice(0, 2).join(' '); }).join(' ')
                    }) : null,
                items: tools.map(function(t, i) {
                    return {id: t.id || String(i), label: toolLabel(t), meta: summarizeInput(t.input), params: UI.paramsFromInput(t.input), needsAck: !!(t.irreversible || t.caution)};
                }),
                ackLabel: irreversible.length ? t('I understand what these change, and that some cannot be undone') : t('I understand what these change'),
                confirmLabel: function(n) { return 'Run ' + n; },
                classes: hooks,
                // The server runs a ticked irreversible or cautioned write only with this acknowledgement
                onConfirm: function(ids, items, e, acknowledged) { decide(true, ids, acknowledged); },
                onLater: function() { decide(false); }
            });
        } else if (first && (first.irreversible || first.caution)) {
            // S07: the write has no undo, or changes something to weigh first (#245), so it asks with
            // its impact list and a ticked acknowledgement.
            card = UI.skillIrreversible({
                title: title,
                tool: first.name,
                text: text,
                params: UI.paramsFromInput(first.input),
                impacts: first.impacts || [],
                ackLabel: first.irreversible ? 'I understand this cannot be undone' : t('I understand what this changes'),
                confirmLabel: 'Allow',
                classes: hooks,
                // The button only fires once the box is ticked; the server checks that it was
                onConfirm: function() { decide(true, null, true); },
                onCancel: function() { decide(false); }
            });
        } else {
            // S01: a reversible write asks with its parameters and a plain Allow.
            card = UI.skillAsk({
                title: title,
                tool: first ? first.name : null,
                text: formWriteMessage || text,
                params: formWriteMessage || !first ? [] : UI.paramsFromInput(first.input),
                classes: hooks,
                onAllow: function() { decide(true); },
                onLater: function() { decide(false); }
            });
        }
        var actions = card.querySelector('.mago-confirm-actions');
        // A write carrying a value that was masked for privacy (#114) is allowed, but only with that value in plain sight.
        if (tools.some(function(t) { return t.sensitive; })) {
            actions.parentNode.insertBefore(UI.callout({tone: 'warn', text: t('This writes values that were masked for privacy: personal or customer data, such as a name, an email address or an order number. Check them before you allow it.')}), actions);
        }
        msgEl.appendChild(card);
        msgs.scrollTop = msgs.scrollHeight;

        var decided = false;
        // A new message supersedes this proposal on the server (#332); the card follows by turning
        // into a muted line that says so, so it cannot be clicked and does not read as declined.
        openConfirmCards.push(function() {
            if (decided) return;
            decided = true;
            card.replaceWith(UI.skillLine({title: supersededTitle(title), action: first && first.input ? first.input.action : null, state: 'skipped'}));
            sessionLog.write(title, first && first.input ? first.input.action : null, 'skipped');
            emit('confirmation-resolved', {messageId: ids.messageId || null, outcome: 'superseded'});
        });
        // One answer per card: a second click (or a double click) must not send a second confirm.
        // A single card sends no tool_call_ids: its proposal may bundle reads the card never
        // listed, and those must keep running with the write (#332). Only the tick list selects.
        function decide(allowed, selectedIds, acknowledged) {
            if (decided) return;
            decided = true;
            actions.innerHTML = '';
            actions.appendChild(UI.spinner());
            getMessageId(function(mid) {
                if (allowed) {
                    var running = UI.skillRunning({title: title, progress: 30});
                    card.replaceWith(running);
                    var run = {card: running, title: title, tools: tools, startedAt: Date.now(), acknowledged: !!acknowledged};
                    if (selectedIds) {
                        run.selected = selectedIds;
                        run.skipped = tools.filter(function(t, i) { return selectedIds.indexOf(t.id || String(i)) === -1; });
                    }
                    handleConfirm(mid, run);
                } else {
                    card.replaceWith(UI.skillLine({title: title, action: first && first.input ? first.input.action : null, state: 'skipped'}));
                    sessionLog.write(title, first && first.input ? first.input.action : null, 'skipped');
                    handleReject(mid);
                }
            });
        }

        // Only the id the card was built with. Looking up "the conversation's pending proposal"
        // instead answered an older card with the newest proposal (#332), and with nothing pending
        // it polled forever; a card that lost its id hands itself back as failed instead.
        function getMessageId(callback) {
            var messageId = parseInt(ids.messageId, 10);
            if (messageId) {
                callback(messageId);
                return;
            }

            failLookup('The action could not be linked to the message that proposed it. Ask again to get a fresh card.');
        }

        // The spinner replaced the buttons, so a lookup that cannot resolve has to hand the card
        // back rather than sit there: the write never ran and the admin can still ask again.
        function failLookup(text) {
            card.replaceWith(UI.skillFailed({
                title: title + ' failed',
                text: text,
                code: first ? first.name : null
            }));
            setBusy(false);
        }
    }

    function buildFormWriteMessage(tool) {
        var intro = document.createElement('div');
        var footer = document.createElement('div');
        intro.appendChild(formatWriteFieldsIntro(tool));
        [formatWriteFieldsFooter(), t('Allow this?')].forEach(function(sentence) {
            var paragraph = document.createElement('p');
            paragraph.textContent = sentence;
            footer.appendChild(paragraph);
        });
        var message = document.createElement('div');
        message.className = 'mago-form-write-message';
        message.appendChild(intro);
        message.appendChild(UI.fieldChanges({
            changes: describeWriteFieldChanges(tool),
            hiddenLabel: t('(hidden)'),
            previewLength: confirmValuePreviewLength,
            labels: {fullValue: t('Show full value')}
        }));
        message.appendChild(footer);
        return message;
    }

    // run = {card, title, tools, startedAt}: the S02 card that replaced the
    // question; tool_status events feed its step list and "done" collapses it.
    function handleConfirm(messageId, run) {
        setBusy(true);
        var msg = null, content = null, full = '';
        let tokens = {};

        var failureMessage = '';

        // The confirmed turn is over: its stream has ended and the card it answered is resolved.
        function confirmationEnded(outcome) {
            emit('stream-end', {conversationId: conversationId});
            emit('confirmation-resolved', {messageId: messageId, outcome: outcome});
        }

        // The S02 card ends as the S03 line (done) or the S04 card (failed); the log gets a row either way.
        function finishRun(state) {
            if (!run || !run.card || !run.card.parentNode) return;
            var first = run.tools && run.tools[0];
            var action = run.tools && run.tools.length === 1 && first && first.input ? first.input.action : null;
            var seconds = run.durationMs
                ? formatDuration(run.durationMs)
                : ((Date.now() - run.startedAt) / 1000).toFixed(1).replace('.', ',') + 's';
            if (state === 'failed') {
                run.card.replaceWith(UI.skillFailed({
                    title: run.title + ' failed',
                    text: failureMessage || 'The action did not complete.',
                    code: first && run.tools.length === 1 ? first.name : null
                }));
            } else {
                run.card.replaceWith(UI.skillLine({
                    title: run.title,
                    action: action,
                    duration: seconds,
                    state: state,
                    request: run.tools && run.tools.length === 1 && first ? first.input : undefined
                }));
            }
            (run.tools || []).forEach(function(t, i) {
                var skipped = run.skipped && run.skipped.indexOf(t) !== -1;
                sessionLog.write(skillTitle(t.name), t.input ? t.input.action : null, skipped ? 'skipped' : state);
            });
            run.card = null;
        }

        var body = {message_id: messageId, form_key: formKey, page_context: buildPageContext()};
        if (run && run.acknowledged) {
            body.acknowledged = true;
        }
        if (run && run.selected) {
            body.tool_call_ids = run.selected;
        }

        fetch(config.confirmUrl, {
            method: 'POST',
            headers: {'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body: JSON.stringify(body),
            credentials: 'same-origin'
        }).then(function(r) {
            var ct = r.headers.get('content-type') || '';
            if (ct.indexOf('text/event-stream') === -1) {
                return r.json().then(function(d) {
                    releaseInput();
                    finishRun(d.error ? 'failed' : 'done');
                    confirmationEnded(d.error ? 'failed' : 'confirmed');
                    if (d.error) showError(addMsg('assistant', ''), d.error);
                });
            }
            var reader = r.body.getReader();
            var dec = new TextDecoder();
            var buf = '', evt = '';
            var failed = false;
            var activeStep = null;

            var applyResult = null;
            var applyPending = false;
            var chainedTools = null;
            var exportableCalls = [];
            var doneReached = false;

            // See send()'s own copy of this same helper: apply() waits on a real signal (its form's
            // provider component, task 009) before writing anything, so its outcome can arrive after
            // the "done" event that already ended the turn.
            function handleApplyOutcome(result) {
                applyPending = false;
                applyResult = result;

                if (doneReached) {
                    reportApplyOutcome(applyResult);
                    applyResult = null;
                }
            }

            function processLine(ln) {
                ln = ln.trim();
                if (ln.indexOf('event: ')===0) { evt=ln.substring(7); }
                else if (ln.indexOf('data: ')===0) {
                    try { var d=JSON.parse(ln.substring(6)); } catch(e){return;}
                    if (evt==='text'&&d.text) {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        tokens = vaultTokens.merge(tokens, d.tokens);
                        full+=d.text; content.innerHTML=renderStreamingMd(full, tokens); msgs.scrollTop=msgs.scrollHeight;
                    }
                    // The server dropped what streamed (a raw data dump, or a write proposed before its
                    // instructions were read): the next turn streams into a clean message.
                    else if (evt==='replace') {
                        if (content) { full=''; content.innerHTML=''; }
                    }
                    else if (evt==='tool_call') {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        addToolTag(msg, d.name);
                    }
                    else if (evt==='tool_status') {
                        // The confirmed write reports into the progress card; anything
                        // after it (follow-up reads) goes under the new answer.
                        if (run && run.card) {
                            if (d.status === 'running') {
                                activeStep = run.card.magoAddStep({label: d.message || d.name, state: 'active'});
                            } else if (d.status === 'failed') {
                                failed = true;
                                failureMessage = d.message || failureMessage;
                                if (activeStep) { activeStep.magoSetState('failed'); activeStep = null; }
                            } else if (d.status === 'done' && activeStep) {
                                activeStep.magoSetState('done');
                                activeStep = null;
                                run.card.magoUpdate({progress: 90});
                            }
                            // The server timed the write itself. Printing its number instead of
                            // the round trip keeps the card the same after a reload.
                            if (d.duration_ms) { run.durationMs = (run.durationMs || 0) + d.duration_ms; }
                        } else {
                            if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                            updateToolStatus(msg, d.name, d.status, d.message, d.done_message);
                            if (d.status === 'done' && d.exportable) exportableCalls.push(d);
                        }
                    }
                    else if (evt==='form_apply') { applyPending = true; applyFormDirective(d, handleApplyOutcome); }
                    // The follow-up turn proposed another write: its card needs the tools' details
                    // (and their irreversible and caution flags) like a first proposal, or it
                    // asks without the acknowledgement the server requires.
                    else if (evt==='confirm') {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        chainedTools = d.tools || [];
                    }
                    else if (evt==='done') {
                        if (content && full) { content.innerHTML = renderMd(full, tokens); }
                        if (d.conversation_id) conversationId=d.conversation_id;
                        saveState(); releaseInput();
                        finishRun(failed ? 'failed' : 'done');
                        doneReached = true;
                        if (!applyPending) {
                            reportApplyOutcome(applyResult);
                            applyResult = null;
                        }
                        if (d.message_id && msg && !d.pending_confirmation) {
                            attachFeedback(msg, d.message_id, null);
                            addExportRows(msg, exportableCalls);
                        }
                        exportableCalls = [];
                        if (d.pending_confirmation && msg) {
                            showConfirmButtons(msg, {messageId: d.message_id, conversationId: conversationId}, chainedTools || []);
                        }
                        announceReply(msg);
                        keepNavigateStatusLast();
                    }
                    else if (evt==='error') {
                        failed = true;
                        failureMessage = failureMessage || d.error || '';
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        showError(msg, d.error);
                    }
                }
            }

            function read(res) {
                if (res.done) {
                    buf += dec.decode();
                    if (buf.trim()) {
                        var lines = buf.split('\n');
                        lines.forEach(processLine);
                    }
                    releaseInput();
                    finishRun(failed ? 'failed' : 'done');
                    confirmationEnded(failed ? 'failed' : 'confirmed');
                    return;
                }
                buf += dec.decode(res.value, {stream:true});
                var lines = buf.split('\n'); buf = lines.pop();
                lines.forEach(processLine);
                return reader.read().then(read);
            }
            return reader.read().then(read);
        }).catch(function(e) {
            releaseInput();
            finishRun('failed');
            confirmationEnded('failed');
            showError(addMsg('assistant', ''), 'Error confirming action: ' + e.message);
        });
    }

    function handleReject(messageId) {
        fetch(config.rejectUrl, {
            method: 'POST',
            headers: {'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body: JSON.stringify({message_id: messageId, form_key: formKey}),
            credentials: 'same-origin'
        }).then(function(r) { return r.json(); }).then(function(d) {
            if (d && d.error) {
                showError(addMsg('assistant', ''), d.error);
                return;
            }
            addTextMsg('assistant', t('Action rejected. No changes were made.'));
            emit('confirmation-resolved', {messageId: messageId, outcome: 'rejected'});
        }).catch(function(e) {
            showError(addMsg('assistant', ''), e.message);
        });
    }

    // What a shell (see panel-shell.js) or any other host of the chat can do with it.
    return {
        getConversationId: function () { return conversationId; },
        loadConversation: loadConversation,
        // A blank conversation with the welcome state
        newChat: function () {
            clearMsgs();
            if (imageAttachments) imageAttachments.clear();
            conversationId = null;
            showGreeting();
            saveState();
        },
        // Forget the conversation on screen (it was deleted), without the welcome state
        clearConversation: function () {
            conversationId = null;
            clearMsgs();
            if (imageAttachments) imageAttachments.clear();
        },
        showGreetingIfEmpty: function () {
            if (msgs.children.length <= 1 && !conversationId) {
                showGreeting();
            }
        },
        focusInput: function () { input.focus(); },
        hideSlashMenu: hideSlashMenu,
        attachSlashField: attachSlashField,
        announce: announce,
        addAssistantMessage: function (message) { addTextMsg('assistant', message); },
        hasVoiceConsent: hasVoiceConsent,
        requireVoiceConsent: requireVoiceConsent,
        /**
         * Sends text typed somewhere else (the chat bar) as if typed in the input. A draft in the
         * input is never overwritten: it comes back after sending. While a reply is still coming in,
         * the text waits in the input when that is empty ('waiting'), or is not taken when the input
         * holds a draft ('kept'), so the caller leaves it where it was. Otherwise 'sent'.
         */
        submitText: function (message) {
            var draft = input.value;
            if (busy) {
                if (draft.trim()) return 'kept';
                input.value = message;
                input.dispatchEvent(new Event('input'));
                return 'waiting';
            }
            input.value = message;
            send({skipAttachments: true});
            if (!draft) {
                syncSendButton();
                return 'sent';
            }
            // Put back without an input event, which would reopen the slash menu for a draft starting with "/"
            input.value = draft;
            autoGrow();
            syncSendButton();
            updatePrivacyHint(draft);
            return 'sent';
        },
        // Events: 'title' {title}, 'stream-end' {conversationId}, 'confirmation-pending'
        // {messageId, conversationId}, 'confirmation-resolved' {messageId, outcome} and 'state' (the
        // shell's cue to store what it keeps across page loads). on() returns the unsubscribe function.
        on: on,
        off: off,
        // Unbinds everything the chat bound and drops its listeners. Requests already under way
        // finish, but no longer tell anyone. The elements themselves stay the host's to remove.
        destroy: function () {
            if (destroyed) return;
            destroyed = true;
            lifetime.abort();
            if (imageAttachments) imageAttachments.destroy();
            if (followObserver) followObserver.disconnect();
            input.onkeydown = null;
            sendBtn.onclick = null;
            listeners = {};
        },
        sessionLog: sessionLog
    };
    };
});
