/**
 * BravoCollab - Card Detail Modal
 */
const CardModal = {
    currentCard: null,
    boardMembers: [],
    boardLabels: [],
    // Suppression: ignore SSE events for this card for a short window after local action
    _suppressUntil: 0,
    // Files waiting for their comment to be sent, per composer. Kept here so
    // they survive closing and re-rendering the card (not a page reload).
    _staged: {},

    stagedFor(key) {
        return this._staged[key] = this._staged[key] || [];
    },

    // Checklists on the card plus those of its tasks. All render inside this
    // modal and share the handlers below.
    allChecklists() {
        const onTasks = typeof TaskView !== 'undefined' ? TaskView.shownChecklists() : [];
        return [...(this.currentCard?.checklists || []), ...onTasks];
    },

    findChecklist(checklistId) {
        return this.allChecklists().find(cl => parseInt(cl.id) === parseInt(checklistId));
    },

    findChecklistItem(itemId) {
        return this.allChecklists().flatMap(cl => cl.items).find(i => parseInt(i.id) === parseInt(itemId));
    },

    suppressSSE() {
        this._suppressUntil = Date.now() + 3000; // 3 second window
    },

    // True if the open card belongs to the current user's personal board.
    // Used to suppress all member-related affordances (assign, coordinator,
    // watch, mention autocomplete) — they don't apply in single-user space.
    isPersonalBoard() {
        return Boolean(typeof Board !== 'undefined' && Board.isPersonal);
    },

    // Title and description can be edited by the card's creator and by site
    // admins (server-enforced; this is the matching UI gate to hide controls
    // that would only 403).
    canEditCard() {
        if (!this.currentCard) return false;
        if (App.isAdmin) return true;
        const creator = this.currentCard.created_by;
        if (creator == null) return false;
        return parseInt(creator) === App.userId;
    },

    isSuppressed() {
        return Date.now() < this._suppressUntil;
    },

    async open(cardId) {
        try {
            const res = await App.api('cards.get', { id: cardId }, 'GET');
            this.currentCard = res.card;
            this.boardMembers = Board.data?.members || [];
            this.boardLabels = Board.data?.labels || [];
            this.render();
            // URL bookkeeping: always set `?card=N`. The `?task=` param is
            // preserved when re-opening the same card (so deep-links and
            // notification-driven opens that pre-set the URL keep working);
            // dropped when navigating to a different card (otherwise the
            // user would land in a stale task page belonging to the prior
            // card).
            const url = new URL(window.location);
            const currentCardInUrl = parseInt(url.searchParams.get('card') || '0');
            if (currentCardInUrl !== parseInt(cardId)) {
                url.searchParams.delete('task');
            }
            url.searchParams.set('card', cardId);
            history.replaceState(null, '', url);

            // Fire-and-forget: mark any unread notifications for this card
            // as read, then refresh the bell badge / dropdown if loaded.
            // Wrapped so a failure here can never block the modal from opening.
            App.api('notifications.mark_card_read', { card_id: cardId })
                .then((r) => {
                    if (!r || r.marked <= 0 || typeof Notifications === 'undefined') return;
                    Notifications.loadCount?.();
                    // Only refresh the open dropdown — avoid an extra request
                    // when the user isn't even looking at the list.
                    const dd = document.getElementById('notificationDropdown');
                    if (dd && dd.classList.contains('open')) Notifications.loadList?.();
                })
                .catch(() => { /* non-fatal */ });
        } catch (e) {
            App.showToast('Failed to load card', 'error');
        }
    },

    render() {
        const c = this.currentCard;
        const existing = document.getElementById('cardDetailModal');
        // Same card again (a live update or a saved change): stay in place.
        const sameCard = existing && existing.dataset.cardId === String(c.id);
        const scrollTop = sameCard ? existing.scrollTop : 0;
        Drafts.captureFocus();
        if (existing) existing.remove();

        const overlay = document.createElement('div');
        overlay.id = 'cardDetailModal';
        overlay.className = 'modal-overlay card-detail-modal';
        overlay.dataset.cardId = c.id;

        const archivedLabel = c.is_archived == 1
            ? '<span class="card-archived-label">(Archived)&nbsp;</span>'
            : '';

        overlay.innerHTML = `
            <button class="card-detail-side-tool" id="cardDetailMenuBtn" aria-label="Card actions" title="Actions">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
            </button>
            <div class="modal">
                <div class="modal-header">
                    ${archivedLabel}
                    <input type="checkbox" class="card-detail-complete-check" id="cardCompleteCheck"${c.due_complete == 1 ? ' checked' : ''} title="Mark as complete" aria-label="Mark as complete">
                    <textarea class="card-detail-title" id="cardTitle" rows="1"${this.canEditCard() ? '' : ' readonly title="Only the card creator or an administrator can edit the title"'}>${App.escapeHtml(c.title)}</textarea>
                    <button class="modal-close" id="closeCardModal">&times;</button>
                </div>
                <div class="card-detail-sidebar-backdrop" id="cardDetailSidebarBackdrop"></div>
                <div class="modal-body">
                    <div class="card-detail-layout">
                        <div class="card-detail-main">
                            ${this.isPersonalBoard() ? '' : this.renderCoordinatorSection()}
                            ${this.isPersonalBoard() ? '' : this.renderMembersSection()}
                            ${this.renderLabelsSection()}
                            ${this.renderDueDateSection()}
                            ${this.renderDescriptionSection()}
                            ${this.renderTasksSection()}
                            ${this.renderChecklistsSection()}
                            ${this.renderAttachmentsSection()}
                            ${this.renderCommentsSection()}
                        </div>
                        <div class="card-detail-sidebar">
                            <h4 style="font-size: 0.8571rem;color:var(--color-text-light);text-transform:uppercase;margin-bottom:4px;">Add to card</h4>
                            <button class="btn btn-secondary btn-sm" id="sidebarLabels">Labels</button>
                            <button class="btn btn-secondary btn-sm" id="sidebarChecklist">Checklist</button>
                            <button class="btn btn-secondary btn-sm" id="sidebarDueDate">Due Date</button>
                            <button class="btn btn-secondary btn-sm" id="sidebarAttachment">Attachment</button>
                            <hr style="border:none;border-top:1px solid var(--color-border);margin:8px 0;">
                            <h4 style="font-size: 0.8571rem;color:var(--color-text-light);text-transform:uppercase;margin-bottom:4px;">Actions</h4>
                            ${this.isPersonalBoard() ? '' : `
                                <button class="btn btn-secondary btn-sm" id="sidebarMembers">Assign</button>
                                <button class="btn btn-secondary btn-sm" id="sidebarCoordinator">Set Coordinator</button>
                                <button class="btn btn-secondary btn-sm" id="sidebarWatch">${c.is_watching ? 'Unfollow' : 'Watch'}</button>
                            `}
                            <button class="btn btn-secondary btn-sm" id="sidebarCloneCard">Clone</button>
                            ${App.hasFeature('infographic_video') && typeof VideoStudio !== 'undefined'
                                ? '<button class="btn btn-secondary btn-sm" id="sidebarVideo">Infographic video</button>' : ''}
                            ${c.is_archived == 1
                                ? '<button class="btn btn-secondary btn-sm" id="sidebarRestore">Restore</button>'
                                : '<button class="btn btn-secondary btn-sm" id="sidebarMoveToBoard">Move</button><button class="btn btn-secondary btn-sm" id="sidebarArchive">Archive</button>'}
                            <div style="margin-top:16px;padding-top:12px;border-top:1px solid var(--color-border);font-size: 0.8571rem;color:var(--color-text-light);">
                                Created by <strong style="color:var(--color-text);">${App.escapeHtml(c.creator_name)}</strong><br>
                                ${App.formatDateTime(c.created_at)}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        `;

        document.body.appendChild(overlay);
        this.bindModalEvents(overlay);
        this.autoResizeTextarea(document.getElementById('cardTitle'));
        // Tasks subsystem — bootstrap after the modal DOM is in place.
        if (typeof TaskView !== 'undefined') {
            TaskView.bootstrap(this.currentCard, this.boardMembers);
        }
        this.reopenDrafts();
        overlay.scrollTop = scrollTop;
        Drafts.restoreFocus();
    },

    // Put unsent text back, opening the edit / reply form it was typed in.
    reopenDrafts() {
        const c = this.currentCard;
        this.attachChecklistDrafts();
        const comments = c.comments || [];
        comments.filter(cm => Drafts.wantOpen(`comment-edit:${cm.id}`))
            .forEach(cm => this.editComment(cm.id, false));
        // One reply form at a time; the others come back when Reply is clicked.
        const reply = comments.find(cm => Drafts.wantOpen(`card:${c.id}:reply:${cm.id}`));
        if (reply) this.showInlineReplyForm(reply.id, reply.author_name, false);
    },

    attachChecklistDrafts() {
        document.querySelectorAll('#cardDetailModal .add-item-input').forEach(input => {
            Drafts.attach(input, `checklist:${input.dataset.checklistId}:add`, { hint: false });
        });
    },

    renderCoordinatorSection() {
        const c = this.currentCard;
        const coord = c.coordinator;
        const chip = coord ? `
            <span class="card-member-chip card-coordinator-chip" data-user-id="${coord.id}">
                ${App.avatarHtml(coord.display_name, 'sm')}
                ${App.escapeHtml(coord.display_name)}
                <span class="remove" data-remove-coordinator="1">&times;</span>
            </span>
        ` : '<span class="text-muted text-sm">No coordinator assigned</span>';

        return `
            <div class="card-section" id="coordinatorSection">
                <div class="card-section-header">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l2.4 7.4H22l-6.2 4.5 2.4 7.4L12 16.8 5.8 21.3l2.4-7.4L2 9.4h7.6z"/></svg>
                    <h3>Coordinator</h3>
                </div>
                <div class="card-members" id="cardCoordinatorDisplay">${chip}</div>
            </div>
        `;
    },

    renderMembersSection() {
        const c = this.currentCard;
        const chips = (c.assignees || []).map(a => `
            <span class="card-member-chip" data-user-id="${a.id}">
                ${App.avatarHtml(a.display_name, 'sm')}
                ${App.escapeHtml(a.display_name)}
                <span class="remove" data-user-id="${a.id}">&times;</span>
            </span>
        `).join('');

        return `
            <div class="card-section" id="membersSection">
                <div class="card-section-header">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    <h3>Assigned</h3>
                </div>
                <div class="card-members" id="cardMembersList">${chips}</div>
            </div>
        `;
    },

    renderLabelsSection() {
        const c = this.currentCard;
        const pills = (c.labels || []).map(l => `
            <span class="card-label-pill" style="background:${l.color}">${App.escapeHtml(l.name || '')}</span>
        `).join('');

        return `
            <div class="card-section" id="labelsSection">
                <div class="card-section-header">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
                    <h3>Labels</h3>
                </div>
                <div class="card-labels-list" id="cardLabelsList">${pills}</div>
            </div>
        `;
    },

    renderDueDateSection() {
        const c = this.currentCard;
        if (!c.due_date) return '<div id="dueDateSection"></div>';

        const due = App.formatDueDate(c.due_date);
        const cls = c.due_complete ? 'complete' : due.class;
        const datePart = new Date(c.due_date).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
        const timePart = App.formatTimeOnly(c.due_date);
        const display = timePart ? `${datePart} at ${timePart}` : datePart;

        return `
            <div class="card-section" id="dueDateSection">
                <div class="card-section-header">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/></svg>
                    <h3>Due Date</h3>
                </div>
                <span class="due-date-display ${cls}">${display}</span>
            </div>
        `;
    },

    renderDescriptionSection() {
        const c = this.currentCard;
        const hasDesc = c.description && c.description.trim();
        const editable = this.canEditCard();

        // Read-only path for everyone else: show the description if it exists,
        // otherwise hide the section entirely (no point inviting an edit
        // they can't perform).
        if (!editable) {
            if (!hasDesc) return '';
            return `
                <div class="card-section">
                    <div class="card-section-header">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="15" y2="12"/><line x1="3" y1="18" x2="18" y2="18"/></svg>
                        <h3>Description</h3>
                    </div>
                    <div class="card-description-display card-description-readonly">${App.escapeHtml(c.description)}</div>
                </div>
            `;
        }

        return `
            <div class="card-section">
                <div class="card-section-header">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="15" y2="12"/><line x1="3" y1="18" x2="18" y2="18"/></svg>
                    <h3>Description</h3>
                </div>
                <div id="descriptionContainer">
                    <div class="card-description-display" id="descDisplay" ${hasDesc ? '' : 'style="display:none"'}>${App.escapeHtml(c.description || '')}</div>
                    <div class="${hasDesc ? 'card-description-placeholder' : 'card-description-display card-description-placeholder'}" id="descPlaceholder" ${hasDesc ? 'style="display:none"' : ''}>Add a more detailed description...</div>
                    <textarea class="card-description-edit" id="descEdit" style="display:none">${App.escapeHtml(c.description || '')}</textarea>
                    <div id="descActions" style="display:none;margin-top:8px;">
                        <button class="btn btn-primary btn-sm" id="saveDesc">Save</button>
                        <button class="btn btn-secondary btn-sm" id="cancelDesc">Cancel</button>
                    </div>
                </div>
            </div>
        `;
    },

    renderTasksSection() {
        // Lazy-loaded by TaskView once the modal opens — render the empty
        // container plus an "Add task" affordance. TaskView populates the
        // root list with .tasks.list and keeps it in sync with SSE events.
        return `
            <div class="card-section" id="tasksSection">
                <div class="card-section-header">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                    <h3>Tasks</h3>
                    <button type="button" class="btn btn-sm btn-secondary" id="taskAddRootBtn" style="margin-left:auto;">+ Add task</button>
                </div>
                <div id="tasksRootList" class="tasks-root-list"></div>
            </div>
        `;
    },

    renderChecklistsSection() {
        const c = this.currentCard;
        if (!c.checklists || c.checklists.length === 0) return '<div id="checklistsContainer"></div>';

        const html = c.checklists.map(cl => this.renderSingleChecklist(cl)).join('');
        return `<div id="checklistsContainer">${html}</div>`;
    },

    renderChecklistItem(item, checklistId) {
        let meta = '';
        if (item.assigned_to_name) {
            meta += `<span class="cl-item-assignee" title="${App.escapeHtml(item.assigned_to_name)}">${App.avatarHtml(item.assigned_to_name, 'sm')}</span>`;
        }
        if (item.due_date) {
            const due = App.formatDueDate(item.due_date);
            const cls = item.is_checked ? 'complete' : due.class;
            meta += `<span class="cl-item-due ${cls}">${App.escapeHtml(due.text)}</span>`;
        }
        // Accept button — visible only if the current user is the assignee
        // and the item hasn't been accepted yet. Accepted items show a
        // small confirmation pill instead.
        const meAssigned = parseInt(item.assigned_to) === App.userId;
        let acceptHtml = '';
        if (item.accepted_at) {
            acceptHtml = `<span class="cl-item-accepted" title="Accepted on ${App.escapeHtml(item.accepted_at)}">&#10003; Accepted</span>`;
        } else if (meAssigned) {
            acceptHtml = `<button class="cl-item-accept-btn" data-item-id="${item.id}" title="Accept this item">Accept</button>`;
        }
        if (acceptHtml) meta += acceptHtml;

        return `
            <div class="checklist-item ${item.is_checked ? 'checked' : ''}" data-item-id="${item.id}">
                <input type="checkbox" ${item.is_checked ? 'checked' : ''} data-item-id="${item.id}" data-checklist-id="${checklistId}">
                <span class="checklist-item-content">${App.escapeHtml(item.content)}</span>
                <div class="cl-item-meta">${meta}</div>
                <button class="cl-item-edit-btn" data-item-id="${item.id}" data-checklist-id="${checklistId}" title="Edit">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                </button>
                <button class="cl-item-assign-btn" data-item-id="${item.id}" data-checklist-id="${checklistId}" title="Assign / Due date">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="7" r="4"/><path d="M5.5 21v-2a5.5 5.5 0 0 1 11 0v2"/></svg>
                </button>
                <button class="delete-item" data-item-id="${item.id}" data-checklist-id="${checklistId}">&times;</button>
            </div>
        `;
    },

    noDueHeading: '<div class="cl-no-due-heading">Bez roka</div>',

    // Undated items come last. When dated ones precede them, a heading marks
    // where they start.
    renderChecklistItems(cl) {
        const firstUndated = cl.items.findIndex(i => !i.due_date);
        return cl.items.map((item, n) =>
            (n > 0 && n === firstUndated ? this.noDueHeading : '') + this.renderChecklistItem(item, cl.id)
        ).join('');
    },

    // Same heading after an item was added or removed without a re-render.
    updateNoDueHeading(checklistId) {
        const list = document.querySelector(`.checklist-items-list[data-checklist-id="${checklistId}"]`);
        const items = this.findChecklist(checklistId)?.items || [];
        list?.querySelector('.cl-no-due-heading')?.remove();
        const firstUndated = items.findIndex(i => !i.due_date);
        if (firstUndated > 0) {
            list?.querySelector(`.checklist-item[data-item-id="${items[firstUndated].id}"]`)
                ?.insertAdjacentHTML('beforebegin', this.noDueHeading);
        }
    },

    renderSingleChecklist(cl) {
        const total = cl.items.length;
        const checked = cl.items.filter(i => i.is_checked).length;
        const pct = total > 0 ? Math.round((checked / total) * 100) : 0;

        const items = this.renderChecklistItems(cl);

        return `
            <div class="card-section checklist-section" data-checklist-id="${cl.id}">
                <div class="card-section-header">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                    <input class="checklist-title-edit" type="text" data-checklist-id="${cl.id}" value="${App.escapeHtml(cl.title)}" maxlength="255" aria-label="Checklist title">
                    <button class="btn btn-sm btn-secondary delete-checklist" data-checklist-id="${cl.id}" style="margin-left:auto;">Delete</button>
                </div>
                <div class="checklist-progress-bar"><div class="checklist-progress-fill" style="width:${pct}%"></div></div>
                <div class="checklist-items-list" data-checklist-id="${cl.id}">${items}</div>
                <div class="add-checklist-item">
                    <input type="text" placeholder="Add an item..." data-checklist-id="${cl.id}" class="add-item-input">
                    <button class="btn btn-primary btn-sm add-item-btn" data-checklist-id="${cl.id}">Add</button>
                </div>
            </div>
        `;
    },

    renderAttachmentsSection() {
        const c = this.currentCard;
        const items = (c.attachments || []).map(a => this.renderSingleAttachment(a)).join('');

        return `
            <div class="card-section" id="attachmentsSection">
                <div class="card-section-header">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                    <h3>Attachments</h3>
                </div>
                <div class="attachment-list" id="attachmentsList">${items}</div>
            </div>
        `;
    },

    renderSingleAttachment(a) {
        const thumb = a.is_image && a.thumbnail_path
            ? `<img class="attachment-thumb lightbox-trigger" src="api.php?action=attachments.download&id=${a.id}&thumb=1" data-attachment-id="${a.id}" alt="">`
            : `<div class="attachment-icon">${this.getFileExt(a.original_name)}</div>`;
        const size = this.formatFileSize(a.file_size);

        return `
            <div class="attachment-item" data-attachment-id="${a.id}">
                ${thumb}
                <div class="attachment-info">
                    <div class="attachment-name">${App.escapeHtml(a.original_name)}</div>
                    <div class="attachment-meta">${size} &middot; ${App.formatDate(a.created_at)} &middot; ${App.escapeHtml(a.uploader_name || '')}</div>
                </div>
                <div class="attachment-actions">
                    <a href="api.php?action=attachments.download&id=${a.id}" class="btn btn-sm btn-secondary" download>Download</a>
                    <button class="btn btn-sm btn-danger delete-attachment" data-attachment-id="${a.id}">&times;</button>
                </div>
            </div>
        `;
    },

    formatCommentBody(body) {
        let html = App.escapeHtml(body);
        // Linkify http(s) URLs before mention replacement so the mention tags
        // don't interfere with URL matching. Runs on already-escaped text.
        html = html.replace(/(https?:\/\/[^\s<]+)/g, (match) => {
            let url = match, trailing = '';
            while (url.length && /[.,;:!?)\]}>]/.test(url[url.length - 1])) {
                trailing = url[url.length - 1] + trailing;
                url = url.slice(0, -1);
            }
            return `<a href="${url}" target="_blank" rel="noopener noreferrer">${url}</a>${trailing}`;
        });
        // Replace @mentions by matching known board member names (longest first to avoid partial matches)
        const names = this.boardMembers.map(m => m.display_name).sort((a, b) => b.length - a.length);
        for (const name of names) {
            const escaped = App.escapeHtml(name).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            html = html.replace(new RegExp('@' + escaped, 'g'), `<span class="mention-tag">@${App.escapeHtml(name)}</span>`);
        }
        return html;
    },

    renderSingleComment(cm, depthOrIsReply = 0) {
        // Backwards-compat: original callers passed isReply (true|false).
        // Coerce both shapes into a depth integer (0 = root, 1 = reply,
        // 2 = reply-to-reply).
        const depth = typeof depthOrIsReply === 'boolean'
            ? (depthOrIsReply ? 1 : 0)
            : Math.max(0, parseInt(depthOrIsReply) || 0);
        const isReply = depth > 0;
        // Reply button hidden at depth 2 — server caps nesting there and
        // silently flattens further attempts, so a Reply affordance would
        // mislead.
        const canReply = depth < 2;

        // Edit and Delete are for the comment's author and site admins. Server
        // enforces this. The client-side check is purely a UX hint that hides
        // buttons we know won't work — so if EITHER side of the comparison is
        // unreliable (App.userId not yet populated, or user_id absent from
        // the row), default to showing the buttons. Worst case: a click hits
        // the API and gets a 403 toast. That beats silently hiding controls
        // on the user's own comments.
        const myId       = parseInt(App.userId);
        const authorId   = cm.user_id != null ? parseInt(cm.user_id) : NaN;
        const haveBoth   = Number.isFinite(myId) && myId > 0 && Number.isFinite(authorId);
        const canModify  = App.isAdmin || !haveBoth || authorId === myId;
        const editBtn    = canModify ? `<button class="edit-comment" data-comment-id="${cm.id}">Edit</button>` : '';
        const deleteBtn  = canModify ? `<button class="delete-comment" data-comment-id="${cm.id}">Delete</button>` : '';

        const atts = Array.isArray(cm.attachments) ? cm.attachments : [];
        const attsHtml = atts.length
            ? `<div class="comment-attachments">${atts.map(a => this.renderCommentAttachment(a, canModify)).join('')}</div>`
            : '';

        return `
            <div class="comment-item depth-${depth} ${isReply ? 'comment-reply' : ''}" data-comment-id="${cm.id}">
                ${App.avatarHtml(cm.author_name, isReply ? 'sm' : '')}
                <div class="comment-body">
                    <div class="comment-header">
                        <span class="comment-author">${App.escapeHtml(cm.author_name)}</span>
                        <span class="comment-time">${App.formatDate(cm.created_at)}${cm.is_edited ? ' (edited)' : ''}</span>
                    </div>
                    <div class="comment-text">${this.formatCommentBody(cm.body)}</div>
                    ${attsHtml}
                    <div class="comment-actions">
                        ${canReply ? `<button class="reply-comment" data-comment-id="${cm.id}" data-author="${App.escapeHtml(cm.author_name)}">Reply</button>` : ''}
                        ${editBtn}
                        ${deleteBtn}
                    </div>
                </div>
            </div>
        `;
    },

    // Compact attachment renderer for inline-in-comment display. Image
    // thumbnails open the lightbox (which scans both card-level and
    // comment-level images). Non-images get the same icon-tile treatment as
    // card attachments but in a tighter layout.
    renderCommentAttachment(a, canModify) {
        const delBtn = canModify
            ? `<button class="comment-attach-delete delete-attachment" data-attachment-id="${a.id}" title="Remove" aria-label="Remove">&times;</button>`
            : '';
        if (a.is_image) {
            return `
                <div class="comment-attachment is-image" data-attachment-id="${a.id}">
                    <img class="comment-attach-thumb lightbox-trigger"
                         src="api.php?action=attachments.download&id=${a.id}&thumb=1"
                         data-attachment-id="${a.id}" alt="${App.escapeHtml(a.original_name)}">
                    ${delBtn}
                </div>
            `;
        }
        return `
            <div class="comment-attachment is-file" data-attachment-id="${a.id}">
                <a class="comment-attach-link" href="api.php?action=attachments.download&id=${a.id}" download>
                    <span class="comment-attach-icon">${this.getFileExt(a.original_name)}</span>
                    <span class="comment-attach-name">${App.escapeHtml(a.original_name)}</span>
                    <span class="comment-attach-size">${this.formatFileSize(a.file_size)}</span>
                </a>
                ${delBtn}
            </div>
        `;
    },

    renderCommentsSection() {
        const c = this.currentCard;
        const allComments = c.comments || [];

        // Index every comment by its parent_id so the renderer can recurse.
        // Server caps depth at 2, so this can't unbound itself.
        const replyMap = {};
        allComments.forEach(cm => {
            if (cm.parent_id) {
                const pid = parseInt(cm.parent_id);
                if (!replyMap[pid]) replyMap[pid] = [];
                replyMap[pid].push(cm);
            }
        });

        const renderThread = (cm, depth) => {
            let html = this.renderSingleComment(cm, depth);
            const children = replyMap[cm.id] || [];
            if (children.length > 0) {
                html += '<div class="comment-replies">';
                for (const child of children) {
                    html += renderThread(child, Math.min(depth + 1, 2));
                }
                html += '</div>';
            }
            return html;
        };

        const roots = allComments.filter(cm => !cm.parent_id);
        const commentsHtml = roots.map(cm => renderThread(cm, 0)).join('');

        return `
            <div class="card-section" id="commentsSection">
                <div class="card-section-header">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                    <h3>Comments</h3>
                </div>
                <div class="comment-form" style="margin-bottom:12px;">
                    <div style="position:relative;">
                        <textarea id="newComment" placeholder="${this.isPersonalBoard() ? 'Write a note...' : 'Write a comment... Use @ to mention members'}"></textarea>
                        <div id="mentionDropdown" class="mention-dropdown" style="display:none;"></div>
                    </div>
                    <div class="staged-attachments" id="newCommentStaged"></div>
                    <div class="comment-form-actions">
                        <button class="btn btn-primary btn-sm" id="submitComment">Comment</button>
                        <button type="button" class="attach-trigger-btn" id="newCommentAttachBtn" title="Attach file" aria-label="Attach file"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg></button>
                        <button type="button" class="emoji-trigger-btn" id="newCommentEmojiBtn" title="Insert emoji" aria-label="Insert emoji"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg></button>
                    </div>
                </div>
                <div id="commentsList">${commentsHtml || '<p class="text-muted text-sm">No comments yet.</p>'}</div>
            </div>
        `;
    },

    closeModal() {
        const overlay = document.getElementById('cardDetailModal');
        if (Drafts.pendingIn(overlay)) App.showToast('Your unsent text is kept as a draft.', 'info');
        overlay?.remove();
        this.currentCard = null;
        if (typeof TaskView !== 'undefined') TaskView.expanded.clear();
        const url = new URL(window.location);
        url.searchParams.delete('card');
        // Also drop `task` — closing the modal collapses the entire
        // card→task hierarchy back to the board view.
        url.searchParams.delete('task');
        history.replaceState(null, '', url);
    },

    bindModalEvents(overlay) {
        const c = this.currentCard;

        // Close
        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) this.closeModal();
        });
        document.getElementById('closeCardModal').addEventListener('click', () => this.closeModal());

        // Mobile sidebar drawer (burger menu)
        const menuBtn  = document.getElementById('cardDetailMenuBtn');
        const backdrop = document.getElementById('cardDetailSidebarBackdrop');
        const closeDrawer = () => overlay.classList.remove('sidebar-open');
        menuBtn?.addEventListener('click', () => overlay.classList.toggle('sidebar-open'));
        backdrop?.addEventListener('click', closeDrawer);
        // Auto-close drawer after picking any action button inside it.
        overlay.querySelector('.card-detail-sidebar')?.addEventListener('click', (e) => {
            if (e.target.closest('button')) closeDrawer();
        });
        const self = this;
        document.addEventListener('keydown', function handler(e) {
            if (e.key === 'Escape' && document.getElementById('cardDetailModal')) {
                if (document.querySelector('.lightbox-overlay')) return;
                self.closeModal();
                document.removeEventListener('keydown', handler);
            }
        });

        // Title edit — creator or admin. Server enforces the same rule, but
        // we short-circuit here so the readonly textarea can't accidentally
        // 403 if the user manages to dispatch a change event.
        const titleEl = document.getElementById('cardTitle');
        titleEl.addEventListener('blur', async () => {
            if (!this.canEditCard()) return;
            const newTitle = titleEl.value.trim();
            if (newTitle && newTitle !== c.title) {
                this.suppressSSE();
                await App.api('cards.update', { id: c.id, title: newTitle });
                c.title = newTitle;
                this.refreshBoardCard();
            }
        });
        titleEl.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') { e.preventDefault(); titleEl.blur(); }
        });

        // Description
        const descDisplay = document.getElementById('descDisplay');
        const descPlaceholder = document.getElementById('descPlaceholder');
        const descEdit = document.getElementById('descEdit');
        const descActions = document.getElementById('descActions');

        const showDescEdit = (focus = true) => {
            descDisplay.style.display = 'none';
            descPlaceholder.style.display = 'none';
            descEdit.style.display = 'block';
            descActions.style.display = 'block';
            if (focus) descEdit.focus();
        };

        descDisplay?.addEventListener('click', () => showDescEdit());
        descPlaceholder?.addEventListener('click', () => showDescEdit());

        const descKey = `card:${c.id}:desc`;
        if (descEdit) {
            Drafts.attach(descEdit, descKey, { base: c.description || '' });
            if (Drafts.wantOpen(descKey)) showDescEdit(false);
        }

        document.getElementById('saveDesc')?.addEventListener('click', async () => {
            const desc = descEdit.value.trim();
            this.suppressSSE();
            await App.api('cards.update', { id: c.id, description: desc });
            c.description = desc;
            Drafts.clear(descKey, desc);
            descEdit.style.display = 'none';
            descActions.style.display = 'none';
            if (desc) {
                descDisplay.textContent = desc;
                descDisplay.style.display = 'block';
                descPlaceholder.style.display = 'none';
            } else {
                descDisplay.style.display = 'none';
                descPlaceholder.style.display = 'block';
            }
            this.refreshBoardCard();
        });

        document.getElementById('cancelDesc')?.addEventListener('click', () => {
            descEdit.style.display = 'none';
            descActions.style.display = 'none';
            descEdit.value = c.description || '';
            Drafts.clear(descKey);
            if (c.description) {
                descDisplay.style.display = 'block';
            } else {
                descPlaceholder.style.display = 'block';
            }
        });

        // Mark-as-complete checkbox in the header.
        document.getElementById('cardCompleteCheck')?.addEventListener('change', async (e) => {
            const complete = e.target.checked;
            this.suppressSSE();
            try {
                await App.api('cards.update', { id: c.id, due_complete: complete });
                c.due_complete = complete ? 1 : 0;
                // Re-render the due date section so its color reflects complete state.
                this.updateDueDateDOM();
                this.refreshBoardCard();
            } catch (err) {
                e.target.checked = !complete;
                App.showToast(err.message || 'Failed to update card', 'error');
            }
        });

        // Comments
        this._replyToId = null;
        document.getElementById('submitComment')?.addEventListener('click', () => this.addComment());
        document.getElementById('newComment')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && e.ctrlKey) this.addComment();
        });

        // @mention autocomplete — irrelevant on personal boards (no one to tag)
        if (!this.isPersonalBoard()) {
            this.initMentionAutocomplete(
                document.getElementById('newComment'),
                document.getElementById('mentionDropdown')
            );
        }

        // Emoji picker on the main composer.
        if (typeof EmojiPicker !== 'undefined') {
            EmojiPicker.attach(
                document.getElementById('newComment'),
                document.getElementById('newCommentEmojiBtn')
            );
        }

        Drafts.attach(document.getElementById('newComment'), `card:${c.id}:comment`);

        // File staging for the main composer. Files queue up locally; they
        // upload after the comment row is created so they get the right
        // comment_id.
        this._newCommentStaged = this.stagedFor(`card:${c.id}`);
        this.renderStagedFiles(document.getElementById('newCommentStaged'), this._newCommentStaged);
        this.attachFileStaging(
            document.getElementById('newCommentAttachBtn'),
            document.getElementById('newCommentStaged'),
            this._newCommentStaged
        );

        // Delegated actions
        overlay.addEventListener('click', (e) => {
            const editBtn = e.target.closest('.edit-comment');
            if (editBtn) { this.editComment(parseInt(editBtn.dataset.commentId)); return; }

            const deleteBtn = e.target.closest('.delete-comment');
            if (deleteBtn) { this.deleteComment(parseInt(deleteBtn.dataset.commentId)); return; }

            const replyBtn = e.target.closest('.reply-comment');
            if (replyBtn) {
                const commentId = parseInt(replyBtn.dataset.commentId);
                const authorName = replyBtn.dataset.author;
                this.showInlineReplyForm(commentId, authorName);
                return;
            }

            const checkbox = e.target.closest('.checklist-item input[type="checkbox"]');
            if (checkbox) { this.toggleChecklistItem(parseInt(checkbox.dataset.itemId), parseInt(checkbox.dataset.checklistId), checkbox.checked); return; }

            const delItem = e.target.closest('.delete-item');
            if (delItem) { this.deleteChecklistItem(parseInt(delItem.dataset.itemId), parseInt(delItem.dataset.checklistId)); return; }

            const addItemBtn = e.target.closest('.add-item-btn');
            if (addItemBtn) { this.addChecklistItem(parseInt(addItemBtn.dataset.checklistId)); return; }

            const clItemEdit = e.target.closest('.cl-item-edit-btn');
            if (clItemEdit) { this.editChecklistItem(parseInt(clItemEdit.dataset.itemId), parseInt(clItemEdit.dataset.checklistId)); return; }

            const clItemAssign = e.target.closest('.cl-item-assign-btn');
            if (clItemAssign) { this.showChecklistItemEditor(parseInt(clItemAssign.dataset.itemId), parseInt(clItemAssign.dataset.checklistId)); return; }

            const clItemAccept = e.target.closest('.cl-item-accept-btn');
            if (clItemAccept) { this.acceptChecklistItem(parseInt(clItemAccept.dataset.itemId)); return; }

            const delCl = e.target.closest('.delete-checklist');
            if (delCl) { this.deleteChecklist(parseInt(delCl.dataset.checklistId)); return; }

            const delAtt = e.target.closest('.delete-attachment');
            if (delAtt) { this.deleteAttachment(parseInt(delAtt.dataset.attachmentId)); return; }

            const lightboxTrigger = e.target.closest('.lightbox-trigger');
            if (lightboxTrigger) { e.preventDefault(); this.openLightbox(parseInt(lightboxTrigger.dataset.attachmentId)); return; }

            const removeCoord = e.target.closest('.card-coordinator-chip .remove');
            if (removeCoord) { this.setCoordinator(null); return; }

            const removeMember = e.target.closest('.card-member-chip .remove');
            if (removeMember) { this.unassignMember(parseInt(removeMember.dataset.userId)); return; }
        });

        overlay.addEventListener('keydown', (e) => {
            if (e.target.matches('.add-item-input') && e.key === 'Enter') {
                e.preventDefault();
                this.addChecklistItem(parseInt(e.target.dataset.checklistId));
            }
            // Enter on the inline checklist-title editor commits the change
            // (mirrors the card-title behaviour).
            if (e.target.matches('.checklist-title-edit') && e.key === 'Enter') {
                e.preventDefault();
                e.target.blur();
            }
            if (e.target.matches('.checklist-title-edit') && e.key === 'Escape') {
                // Revert to the stored title and lose focus without saving.
                const cl = this.findChecklist(e.target.dataset.checklistId);
                if (cl) e.target.value = cl.title;
                e.target.blur();
            }
        });

        // Save inline checklist title edits on blur. Capture phase because
        // blur doesn't bubble.
        overlay.addEventListener('blur', async (e) => {
            if (!e.target.matches('.checklist-title-edit')) return;
            const id = parseInt(e.target.dataset.checklistId);
            const cl = this.findChecklist(id);
            if (!cl) return;
            const newTitle = e.target.value.trim();
            if (!newTitle) {
                // Empty title isn't allowed by the API; restore the previous one.
                e.target.value = cl.title;
                return;
            }
            if (newTitle === cl.title) return;
            this.suppressSSE();
            try {
                await App.api('checklists.update', { id, title: newTitle });
                cl.title = newTitle;
            } catch (err) {
                e.target.value = cl.title;
                App.showToast(err.message || 'Failed to rename checklist', 'error');
            }
        }, true);

        // Sidebar buttons
        document.getElementById('sidebarCoordinator')?.addEventListener('click', () => this.showCoordinatorPicker());
        document.getElementById('sidebarMembers')?.addEventListener('click', () => this.showMemberPicker());
        document.getElementById('sidebarLabels')?.addEventListener('click', () => this.showLabelPicker());
        document.getElementById('sidebarChecklist')?.addEventListener('click', () => this.addChecklist());
        document.getElementById('sidebarDueDate')?.addEventListener('click', () => this.showDueDatePicker());
        document.getElementById('sidebarAttachment')?.addEventListener('click', () => this.triggerAttachmentUpload());
        document.getElementById('sidebarWatch')?.addEventListener('click', () => this.toggleWatch());
        document.getElementById('sidebarMoveToBoard')?.addEventListener('click', () => this.showMoveToBoardDialog());
        document.getElementById('sidebarCloneCard')?.addEventListener('click', () => this.cloneCard());
        document.getElementById('sidebarVideo')?.addEventListener('click', () => VideoStudio.open(this.currentCard.id));
        document.getElementById('sidebarArchive')?.addEventListener('click', () => this.archiveCard());
        document.getElementById('sidebarRestore')?.addEventListener('click', () => this.restoreCard());
    },

    // ---- @mention autocomplete ----
    // Single entry point used for the main comment box, inline replies, and
    // the comment-edit form. Always re-binds keyboard nav so the dropdown
    // supports ArrowUp/Down to move, Enter/Tab to insert the highlighted
    // member, Escape to close.
    initMentionAutocomplete(textarea, dropdown) {
        if (!textarea || !dropdown) return;

        let members = [];
        let selectedIndex = -1;

        const closeDropdown = () => {
            dropdown.style.display = 'none';
            selectedIndex = -1;
        };

        const paintSelection = () => {
            dropdown.querySelectorAll('.mention-option').forEach((opt, i) => {
                opt.classList.toggle('selected', i === selectedIndex);
            });
        };

        const insertMention = (name) => {
            const cursorPos = textarea.selectionStart;
            const before = textarea.value.substring(0, cursorPos);
            const start = before.lastIndexOf('@');
            if (start < 0) return;
            textarea.value = textarea.value.substring(0, start)
                + '@' + name + ' '
                + textarea.value.substring(cursorPos);
            textarea.selectionStart = textarea.selectionEnd = start + name.length + 2;
            closeDropdown();
            textarea.dispatchEvent(new Event('input', { bubbles: true })); // keeps the draft current
            textarea.focus();
        };

        const refresh = () => {
            const val = textarea.value;
            const cursorPos = textarea.selectionStart;
            const beforeCursor = val.substring(0, cursorPos);
            const match = beforeCursor.match(/@(\w*)$/);

            if (!match) {
                closeDropdown();
                return;
            }

            const query = match[1].toLowerCase();
            members = this.boardMembers.filter(m =>
                m.display_name.toLowerCase().includes(query)
            ).slice(0, 6);

            if (members.length === 0) {
                closeDropdown();
                return;
            }

            // First option is selected by default — Enter without arrow nav
            // picks it. Hover or arrows can shift the selection.
            selectedIndex = 0;
            dropdown.innerHTML = members.map((m, i) => `
                <div class="mention-option${i === 0 ? ' selected' : ''}" data-name="${App.escapeHtml(m.display_name)}" data-index="${i}">
                    ${App.avatarHtml(m.display_name, 'sm')}
                    <span>${App.escapeHtml(m.display_name)}</span>
                </div>
            `).join('');
            dropdown.style.display = 'block';

            dropdown.querySelectorAll('.mention-option').forEach(opt => {
                opt.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                    insertMention(opt.dataset.name);
                });
                opt.addEventListener('mouseenter', () => {
                    selectedIndex = parseInt(opt.dataset.index);
                    paintSelection();
                });
            });
        };

        textarea.addEventListener('input', refresh);

        textarea.addEventListener('keydown', (e) => {
            if (dropdown.style.display !== 'block' || selectedIndex < 0) return;
            const total = members.length;
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                selectedIndex = (selectedIndex + 1) % total;
                paintSelection();
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                selectedIndex = (selectedIndex - 1 + total) % total;
                paintSelection();
            } else if (e.key === 'Enter' || e.key === 'Tab') {
                e.preventDefault();
                e.stopPropagation();
                insertMention(members[selectedIndex].display_name);
            } else if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                closeDropdown();
            }
        });

        textarea.addEventListener('blur', () => {
            // Slight delay so a click on an option still fires.
            setTimeout(closeDropdown, 200);
        });
    },

    // Backwards-compat shim — older call sites passed only the textarea and
    // assumed the global #mentionDropdown element. Resolve it here.
    initMentionAutocompleteOn(textarea, dropdown) {
        this.initMentionAutocomplete(textarea, dropdown);
    },

    // ---- Inline reply form ----
    showInlineReplyForm(parentCommentId, authorName, focus = true) {
        // Remove any existing inline reply form
        document.querySelectorAll('.inline-reply-form').forEach(f => f.remove());

        const commentEl = document.querySelector(`.comment-item[data-comment-id="${parentCommentId}"]`);
        if (!commentEl) return;

        // Find the parent's depth so we can render the optimistic new
        // comment with the correct nesting level (1 if parent is root, 2
        // if parent is itself a reply — server caps further nesting).
        const parentComment = (this.currentCard.comments || []).find(
            x => parseInt(x.id) === parseInt(parentCommentId)
        );
        const parentDepth = (parentComment && parentComment.parent_id) ? 1 : 0;
        const newDepth = Math.min(parentDepth + 1, 2);

        // Find or create the replies container
        let repliesContainer = commentEl.nextElementSibling;
        if (!repliesContainer || !repliesContainer.classList.contains('comment-replies')) {
            repliesContainer = document.createElement('div');
            repliesContainer.className = 'comment-replies';
            commentEl.after(repliesContainer);
        }

        const form = document.createElement('div');
        form.className = 'inline-reply-form';
        form.innerHTML = `
            <div style="position:relative;">
                <textarea class="inline-reply-textarea" placeholder="Reply to ${App.escapeHtml(authorName)}..." rows="2"></textarea>
                <div class="inline-reply-mention-dropdown mention-dropdown" style="display:none;"></div>
            </div>
            <div class="staged-attachments inline-reply-staged"></div>
            <div class="comment-form-actions" style="margin-top:4px;">
                <button class="btn btn-primary btn-sm inline-reply-submit">Reply</button>
                <button class="btn btn-secondary btn-sm inline-reply-cancel">Cancel</button>
                <button type="button" class="attach-trigger-btn inline-reply-attach" title="Attach file" aria-label="Attach file"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg></button>
                <button type="button" class="emoji-trigger-btn inline-reply-emoji" title="Insert emoji" aria-label="Insert emoji"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg></button>
            </div>
        `;
        // Place reply form at top so newest reply lands above existing ones.
        repliesContainer.insertBefore(form, repliesContainer.firstChild);

        const textarea = form.querySelector('.inline-reply-textarea');
        const draftKey = `card:${this.currentCard.id}:reply:${parentCommentId}`;
        Drafts.attach(textarea, draftKey);
        if (focus) textarea.focus();

        // Wire up @mention for this textarea too — but only on regular
        // boards. Personal boards have no other members to tag.
        const dropdown = form.querySelector('.inline-reply-mention-dropdown');
        if (!this.isPersonalBoard()) {
            this.initMentionAutocompleteOn(textarea, dropdown);
        }

        // Emoji picker for the inline reply.
        if (typeof EmojiPicker !== 'undefined') {
            EmojiPicker.attach(textarea, form.querySelector('.inline-reply-emoji'));
        }

        // File staging for the inline reply.
        const replyStaged = this.stagedFor(`reply:${parentCommentId}`);
        this.renderStagedFiles(form.querySelector('.inline-reply-staged'), replyStaged);
        this.attachFileStaging(
            form.querySelector('.inline-reply-attach'),
            form.querySelector('.inline-reply-staged'),
            replyStaged
        );

        form.querySelector('.inline-reply-submit').addEventListener('click', async () => {
            const body = textarea.value.trim();
            if (!body) return;
            const stagedFiles = replyStaged.slice();
            this.suppressSSE();
            try {
                const res = await App.api('comments.create', {
                    card_id: this.currentCard.id,
                    body,
                    parent_id: parentCommentId,
                });
                if (res.success) {
                    const newComment = {
                        id: res.comment_id,
                        parent_id: parentCommentId,
                        user_id: App.userId,
                        body,
                        author_name: document.querySelector('.user-name')?.textContent || 'You',
                        created_at: new Date().toISOString(),
                        is_edited: false,
                        attachments: [],
                    };
                    this.currentCard.comments.push(newComment);
                    Drafts.clear(draftKey);
                    replyStaged.length = 0;
                    form.remove();
                    repliesContainer.insertAdjacentHTML('afterbegin', this.renderSingleComment(newComment, newDepth));
                    if (stagedFiles.length) {
                        await this.uploadCommentAttachments(stagedFiles, newComment.id, { injectIntoCommentDom: true });
                    } else {
                        this.refreshBoardCard();
                    }
                }
            } catch (e) {
                App.showToast(e.message, 'error');
            }
        });

        textarea.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && e.ctrlKey) {
                e.preventDefault();
                form.querySelector('.inline-reply-submit').click();
            }
            if (e.key === 'Escape') {
                form.remove(); // the text stays as a draft; Cancel drops it
            }
        });

        form.querySelector('.inline-reply-cancel').addEventListener('click', () => {
            Drafts.clear(draftKey);
            replyStaged.length = 0;
            form.remove();
        });
    },

    // ---- Comments (local DOM updates) ----
    async addComment() {
        const textarea = document.getElementById('newComment');
        const body = textarea.value.trim();
        const stagedFiles = (this._newCommentStaged || []).slice();
        // Allow comment-less attach-only posts? The card-level UI uploads
        // directly; here we still require a body so the row has visible
        // content. (Kept consistent with existing comments behaviour.)
        if (!body) return;

        const parentId = this._replyToId || null;

        this.suppressSSE();
        try {
            const res = await App.api('comments.create', {
                card_id: this.currentCard.id,
                body,
                parent_id: parentId,
            });
            if (res.success) {
                const newComment = {
                    id: res.comment_id,
                    parent_id: parentId,
                    user_id: App.userId,
                    body: body,
                    author_name: document.querySelector('.user-name')?.textContent || 'You',
                    created_at: new Date().toISOString(),
                    is_edited: false,
                    attachments: [],
                };
                this.currentCard.comments = this.currentCard.comments || [];
                this.currentCard.comments.push(newComment);

                const list = document.getElementById('commentsList');
                const emptyMsg = list.querySelector('.text-muted');
                if (emptyMsg) emptyMsg.remove();

                if (parentId) {
                    // Insert as reply under parent (newest first)
                    const parentEl = list.querySelector(`.comment-item[data-comment-id="${parentId}"]`);
                    let repliesContainer = parentEl?.nextElementSibling;
                    if (!repliesContainer || !repliesContainer.classList.contains('comment-replies')) {
                        repliesContainer = document.createElement('div');
                        repliesContainer.className = 'comment-replies';
                        parentEl.after(repliesContainer);
                    }
                    repliesContainer.insertAdjacentHTML('afterbegin', this.renderSingleComment(newComment, true));
                } else {
                    // Prepend at top (newest first)
                    list.insertAdjacentHTML('afterbegin', this.renderSingleComment(newComment));
                }

                textarea.value = '';
                Drafts.clear(`card:${this.currentCard.id}:comment`);
                textarea.placeholder = this.isPersonalBoard()
                    ? 'Write a note...'
                    : 'Write a comment... Use @ to mention members';
                this._replyToId = null;

                // Drain staged files into the freshly-created comment.
                if (stagedFiles.length) {
                    this._newCommentStaged.length = 0;
                    this.renderStagedFiles(document.getElementById('newCommentStaged'), this._newCommentStaged);
                    await this.uploadCommentAttachments(stagedFiles, newComment.id, { injectIntoCommentDom: true });
                } else {
                    this.refreshBoardCard();
                }
            }
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    editComment(commentId, focus = true) {
        const comment = this.currentCard.comments.find(cm => cm.id === commentId);
        if (!comment) return;

        const commentEl = document.querySelector(`.comment-item[data-comment-id="${commentId}"] .comment-text`);
        if (!commentEl) return;

        const originalText = comment.body;
        // .is-editing strips the bordered/padded display chrome so the inner
        // textarea+actions render cleanly without nested borders.
        commentEl.classList.add('is-editing');
        commentEl.innerHTML = `
            <div class="comment-edit-wrap">
                <textarea class="comment-edit-textarea" rows="3"></textarea>
                <div class="mention-dropdown comment-edit-mention-dropdown" style="display:none;"></div>
            </div>
            <div class="comment-edit-actions">
                <button class="btn btn-primary btn-sm save-edit-comment">Save</button>
                <button class="btn btn-secondary btn-sm cancel-edit-comment">Cancel</button>
                <button type="button" class="attach-trigger-btn comment-edit-attach" title="Attach file" aria-label="Attach file"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg></button>
                <button type="button" class="emoji-trigger-btn comment-edit-emoji" title="Insert emoji" aria-label="Insert emoji"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg></button>
            </div>
        `;

        const editArea = commentEl.querySelector('.comment-edit-textarea');
        const dropdown = commentEl.querySelector('.comment-edit-mention-dropdown');
        const draftKey = `comment-edit:${commentId}`;
        editArea.value = originalText;
        Drafts.attach(editArea, draftKey, { base: originalText });
        if (focus) editArea.focus();
        // Place caret at end so the user can keep typing.
        editArea.selectionStart = editArea.selectionEnd = editArea.value.length;
        // Wire @mention autocomplete to this specific textarea + dropdown pair
        // so adding a new tag mid-edit works. Skipped on personal boards
        // (no other members to mention).
        if (!this.isPersonalBoard()) {
            this.initMentionAutocomplete(editArea, dropdown);
        }

        // Emoji picker on the edit textarea.
        if (typeof EmojiPicker !== 'undefined') {
            EmojiPicker.attach(editArea, commentEl.querySelector('.comment-edit-emoji'));
        }

        // Attach button on edit — uploads immediately to the existing comment.
        const editAttachBtn = commentEl.querySelector('.comment-edit-attach');
        editAttachBtn?.addEventListener('click', () => {
            const input = document.createElement('input');
            input.type = 'file';
            input.multiple = true;
            input.addEventListener('change', async () => {
                const files = Array.from(input.files);
                if (!files.length) return;
                await this.uploadCommentAttachments(files, commentId, { injectIntoCommentDom: true });
            });
            input.click();
        });

        const restoreDisplay = (body) => {
            Drafts.clear(draftKey);
            commentEl.classList.remove('is-editing');
            commentEl.innerHTML = this.formatCommentBody(body);
        };

        commentEl.querySelector('.save-edit-comment').addEventListener('click', async () => {
            const newBody = editArea.value.trim();
            if (!newBody) return;
            if (newBody === originalText) {
                restoreDisplay(originalText);
                return;
            }
            this.suppressSSE();
            try {
                await App.api('comments.update', { id: commentId, body: newBody });
                comment.body = newBody;
                comment.is_edited = true;
                restoreDisplay(newBody);
                // Refresh the "(edited)" timestamp if not already shown.
                const timeEl = commentEl.closest('.comment-body')?.querySelector('.comment-time');
                if (timeEl && !timeEl.textContent.includes('(edited)')) {
                    timeEl.textContent += ' (edited)';
                }
            } catch (e) {
                App.showToast(e.message, 'error'); // the editor stays open with the text
            }
        });

        commentEl.querySelector('.cancel-edit-comment').addEventListener('click', () => {
            restoreDisplay(originalText);
        });
    },

    editChecklistItem(itemId, checklistId) {
        const item = this.findChecklistItem(itemId);
        if (!item) return;

        const itemEl = document.querySelector(`.checklist-item[data-item-id="${itemId}"]`);
        const contentEl = itemEl?.querySelector('.checklist-item-content');
        if (!contentEl || contentEl.querySelector('input')) return; // already editing

        const original = item.content;
        contentEl.innerHTML = `<input type="text" class="cl-item-edit-input" value="${App.escapeHtml(original)}">`;
        const input = contentEl.querySelector('input');
        input.focus();
        input.select();

        let saving = false;
        const restore = (text) => { contentEl.textContent = text; };

        const save = async () => {
            if (saving) return;
            const newContent = input.value.trim();
            if (!newContent || newContent === original) {
                restore(original);
                return;
            }
            saving = true;
            this.suppressSSE();
            try {
                await App.api('checklists.update_item', { id: itemId, content: newContent });
                item.content = newContent;
                restore(newContent);
            } catch (e) {
                App.showToast(e.message, 'error');
                restore(original);
            }
        };

        input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') { e.preventDefault(); input.blur(); }
            if (e.key === 'Escape') { e.preventDefault(); saving = true; restore(original); }
        });
        input.addEventListener('blur', save);
    },

    async deleteComment(commentId) {
        // Only an admin gets here for someone else's comment.
        const comment = this.currentCard.comments.find(cm => cm.id === commentId);
        if (comment && parseInt(comment.user_id) !== App.userId
            && !confirm(`Delete this comment by ${comment.author_name}? Replies to it are deleted too.`)) return;
        this.suppressSSE();
        try {
            await App.api('comments.delete', { id: commentId });
            this.currentCard.comments = this.currentCard.comments.filter(cm => cm.id !== commentId);
            const el = document.querySelector(`.comment-item[data-comment-id="${commentId}"]`);
            // The server deletes the replies along with the comment.
            if (el?.nextElementSibling?.matches('.comment-replies')) el.nextElementSibling.remove();
            el?.remove();
            this.refreshBoardCard();
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    // ---- Checklists (local DOM updates) ----
    // On the card, or on a task when `task` (the open task page) is given.
    async addChecklist(task = null) {
        const title = prompt('Checklist title:', 'Checklist');
        if (!title) return;

        this.suppressSSE();
        try {
            const res = await App.api('checklists.create', {
                card_id: this.currentCard.id,
                task_id: task ? task.id : null,
                title,
            });
            if (res.success) {
                const owner = task || this.currentCard;
                owner.checklists = owner.checklists || [];
                const newCl = { id: res.checklist_id, title, items: [], position: owner.checklists.length };
                owner.checklists.push(newCl);
                const container = document.getElementById(task ? 'taskChecklists' : 'checklistsContainer');
                container.querySelector('.task-empty')?.remove();
                container.insertAdjacentHTML('beforeend', this.renderSingleChecklist(newCl));
                this.attachChecklistDrafts();
                this.refreshBoardCard();
            }
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    async deleteChecklist(checklistId) {
        this.suppressSSE();
        try {
            await App.api('checklists.delete', { id: checklistId });
            [this.currentCard, typeof TaskView !== 'undefined' ? TaskView.openTask : null].forEach(owner => {
                if (owner?.checklists) owner.checklists = owner.checklists.filter(cl => cl.id !== checklistId);
            });
            document.querySelector(`.checklist-section[data-checklist-id="${checklistId}"]`)?.remove();
            this.refreshBoardCard();
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    async toggleChecklistItem(itemId, checklistId, checked) {
        this.suppressSSE();
        try {
            await App.api('checklists.toggle_item', { id: itemId, is_checked: checked });
            const item = this.findChecklistItem(itemId);
            if (item) item.is_checked = checked ? 1 : 0;
            document.querySelector(`.checklist-item[data-item-id="${itemId}"]`)?.classList.toggle('checked', checked);
            this.updateChecklistProgress(checklistId);
            this.refreshBoardCard();
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    async addChecklistItem(checklistId) {
        const input = document.querySelector(`.add-item-input[data-checklist-id="${checklistId}"]`);
        const content = input.value.trim();
        if (!content) return;

        this.suppressSSE();
        try {
            const res = await App.api('checklists.add_item', { checklist_id: checklistId, content });
            if (res.success) {
                const newItem = { id: res.item_id, content, is_checked: 0, position: 0 };
                this.findChecklist(checklistId)?.items.push(newItem);
                document.querySelector(`.checklist-items-list[data-checklist-id="${checklistId}"]`)
                    ?.insertAdjacentHTML('beforeend', this.renderChecklistItem(newItem, checklistId));
                this.updateNoDueHeading(checklistId);
                this.updateChecklistProgress(checklistId);
                Drafts.clear(`checklist:${checklistId}:add`);
                input.value = '';
                input.focus();
                this.refreshBoardCard();
            }
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    updateChecklistProgress(checklistId) {
        if (typeof TaskView !== 'undefined') TaskView.updateRowCount(checklistId);
        const section = document.querySelector(`.checklist-section[data-checklist-id="${checklistId}"]`);
        if (!section) return;
        const boxes = Array.from(section.querySelectorAll('.checklist-item input[type="checkbox"]'));
        const done = boxes.filter(b => b.checked).length;
        const pct = boxes.length ? Math.round((done / boxes.length) * 100) : 0;
        section.querySelector('.checklist-progress-fill').style.width = pct + '%';
    },

    async acceptChecklistItem(itemId) {
        this.suppressSSE();
        try {
            const res = await App.api('checklists.accept_item', { id: itemId });
            // Mark the item locally and swap the button for the accepted pill.
            const item = this.findChecklistItem(itemId);
            if (item) item.accepted_at = res.accepted_at || new Date().toISOString();
            const itemEl = document.querySelector(`.checklist-item[data-item-id="${itemId}"]`);
            const acceptBtn = itemEl?.querySelector('.cl-item-accept-btn');
            if (acceptBtn) {
                acceptBtn.outerHTML = '<span class="cl-item-accepted" title="Accepted just now">&#10003; Accepted</span>';
            }
            App.showToast(res.already_accepted ? 'Already accepted' : 'Item accepted', 'success');
        } catch (e) {
            App.showToast(e.message || 'Failed to accept item', 'error');
        }
    },

    async deleteChecklistItem(itemId, checklistId) {
        this.suppressSSE();
        try {
            await App.api('checklists.delete_item', { id: itemId });
            const cl = this.findChecklist(checklistId);
            if (cl) cl.items = cl.items.filter(i => i.id !== itemId);
            document.querySelector(`.checklist-item[data-item-id="${itemId}"]`)?.remove();
            this.updateNoDueHeading(checklistId);
            this.updateChecklistProgress(checklistId);
            this.refreshBoardCard();
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    showChecklistItemEditor(itemId, checklistId) {
        const itemData = this.findChecklistItem(itemId);
        if (!itemData) return;

        // Stored value can be 'YYYY-MM-DD' (legacy DATE rows) or
        // 'YYYY-MM-DD HH:MM:SS' (new DATETIME rows). Split into the two
        // inputs; a midnight time stays empty so we don't surprise users
        // who never picked one.
        const stored = itemData.due_date || '';
        const datePart = stored.substring(0, 10);
        const timePart = stored.length > 10 && stored.substring(11, 16) !== '00:00'
            ? stored.substring(11, 16)
            : '';

        const memberOpts = this.boardMembers.map(m =>
            `<option value="${m.id}" ${parseInt(itemData.assigned_to) === m.id ? 'selected' : ''}>${App.escapeHtml(m.display_name)}</option>`
        ).join('');

        const modal = App.createModal('clItemEditorModal', 'Checklist Item', `
            <div class="form-group">
                <label>Assign to</label>
                <select id="clItemAssignee" style="width:100%;padding:8px;border:2px solid var(--color-border);border-radius:4px;">
                    <option value="">Unassigned</option>
                    ${memberOpts}
                </select>
            </div>
            <div class="form-group">
                <label>Due Date</label>
                <div style="display:flex;gap:8px;align-items:center;">
                    <input type="date" id="clItemDueDate" value="${datePart}" style="flex:1;padding:8px;border:2px solid var(--color-border);border-radius:4px;">
                    <input type="time" id="clItemDueTime" value="${timePart}" style="width:120px;padding:8px;border:2px solid var(--color-border);border-radius:4px;">
                </div>
                <div style="font-size: 0.8571rem;color:var(--color-text-light);margin-top:4px;">Time is optional — leave empty for an all-day item.</div>
            </div>
        `, `
            <button class="btn btn-secondary btn-sm" id="clItemClearDue">Clear Due Date</button>
            <button class="btn btn-primary btn-sm" id="clItemSave">Save</button>
        `);

        document.getElementById('clItemSave').addEventListener('click', async () => {
            const assignedTo = document.getElementById('clItemAssignee').value || null;
            const dateVal = document.getElementById('clItemDueDate').value;
            const timeVal = document.getElementById('clItemDueTime').value;
            // Combine date + time into a single string for the DATETIME column.
            // No date → null. Date-only → 'YYYY-MM-DD' (DB stores as midnight).
            // Date+time → 'YYYY-MM-DD HH:MM:00'.
            let dueDate = null;
            if (dateVal) {
                dueDate = timeVal ? `${dateVal} ${timeVal}:00` : dateVal;
            }

            this.suppressSSE();
            try {
                await App.api('checklists.update_item', { id: itemId, assigned_to: assignedTo, due_date: dueDate });
                modal.remove();
                // Reload: a new due date can change the order of the items.
                const onCard = (this.currentCard.checklists || []).some(cl => cl.id === checklistId);
                if (onCard) this.open(this.currentCard.id);
                else if (TaskView.openTaskId) TaskView.openTaskPage(TaskView.openTaskId, false);
                else TaskView.refresh();
            } catch (e) {
                App.showToast(e.message, 'error');
            }
        });

        document.getElementById('clItemClearDue').addEventListener('click', () => {
            document.getElementById('clItemDueDate').value = '';
            document.getElementById('clItemDueTime').value = '';
        });
    },

    // ---- Attachments (local DOM updates) ----
    triggerAttachmentUpload() {
        const input = document.createElement('input');
        input.type = 'file';
        input.multiple = true;
        input.addEventListener('change', () => this.uploadFiles(input.files));
        input.click();
    },

    async uploadFiles(files) {
        this.suppressSSE();
        for (const file of files) {
            const formData = new FormData();
            formData.append('file', file);
            formData.append('card_id', this.currentCard.id);

            try {
                const res = await App.upload('attachments.upload', formData);
                if (res.error) throw new Error(res.error);
                if (res.attachment) {
                    const a = res.attachment;
                    a.uploader_name = document.querySelector('.user-name')?.textContent || 'You';
                    a.created_at = new Date().toISOString();
                    this.currentCard.attachments = this.currentCard.attachments || [];
                    this.currentCard.attachments.unshift(a);
                    const list = document.getElementById('attachmentsList');
                    if (list) list.insertAdjacentHTML('afterbegin', this.renderSingleAttachment(a));
                }
                App.showToast('File uploaded', 'success');
            } catch (e) {
                App.showToast(e.message || 'Upload failed', 'error');
            }
        }
        this.refreshBoardCard();
    },

    async deleteAttachment(attachmentId) {
        this.suppressSSE();
        try {
            await App.api('attachments.delete', { id: attachmentId });
            // Strip from card-level list (if it lived there) and from any
            // comment that owns it. IDs round-trip as numbers/strings via
            // SSE; coerce on both sides to keep the filter reliable.
            const target = parseInt(attachmentId);
            this.currentCard.attachments = (this.currentCard.attachments || []).filter(a => parseInt(a.id) !== target);
            (this.currentCard.comments || []).forEach(cm => {
                if (Array.isArray(cm.attachments)) {
                    cm.attachments = cm.attachments.filter(a => parseInt(a.id) !== target);
                }
            });
            document.querySelectorAll(`[data-attachment-id="${attachmentId}"]`).forEach(el => {
                if (el.classList.contains('attachment-item') || el.classList.contains('comment-attachment')) {
                    el.remove();
                }
            });
            this.refreshBoardCard();
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    // Wire a paperclip button + a chip-list container so the user can stage
    // files locally. Returns the staged-list reference (same one passed in)
    // for convenience. Files upload after the comment they belong to is
    // created (or, in edit mode, immediately).
    attachFileStaging(button, listEl, stagedList) {
        if (!button || !listEl) return stagedList;
        button.addEventListener('click', () => {
            const input = document.createElement('input');
            input.type = 'file';
            input.multiple = true;
            input.addEventListener('change', () => {
                for (const f of input.files) {
                    stagedList.push(f);
                }
                this.renderStagedFiles(listEl, stagedList);
            });
            input.click();
        });
        listEl.addEventListener('click', (e) => {
            const rm = e.target.closest('.staged-remove');
            if (!rm) return;
            const idx = parseInt(rm.dataset.idx);
            if (!Number.isFinite(idx)) return;
            stagedList.splice(idx, 1);
            this.renderStagedFiles(listEl, stagedList);
        });
        return stagedList;
    },

    renderStagedFiles(listEl, stagedList) {
        if (!listEl) return;
        if (!stagedList.length) { listEl.innerHTML = ''; return; }
        listEl.innerHTML = stagedList.map((f, i) => `
            <span class="staged-file" title="${App.escapeHtml(f.name)}">
                <span class="staged-file-name">${App.escapeHtml(f.name)}</span>
                <span class="staged-file-size">${this.formatFileSize(f.size)}</span>
                <button type="button" class="staged-remove" data-idx="${i}" aria-label="Remove">&times;</button>
            </span>
        `).join('');
    },

    // Upload a list of staged File objects against a (newly-created or
    // existing) comment. Mutates the in-memory comment object's attachments
    // array and, optionally, appends rendered nodes into the supplied
    // container so the new attachment appears without a full re-render.
    async uploadCommentAttachments(files, commentId, options = {}) {
        if (!files || !files.length) return [];
        this.suppressSSE();
        const uploaded = [];
        for (const file of files) {
            const formData = new FormData();
            formData.append('file', file);
            formData.append('card_id', this.currentCard.id);
            formData.append('comment_id', commentId);
            try {
                const res = await App.upload('attachments.upload', formData);
                if (res.error) throw new Error(res.error);
                if (res.attachment) {
                    const a = res.attachment;
                    a.uploader_name = document.querySelector('.user-name')?.textContent || 'You';
                    a.created_at = new Date().toISOString();
                    uploaded.push(a);
                    // Fold into the in-memory comment so subsequent renders
                    // (and the lightbox sweep) include it.
                    const comment = (this.currentCard.comments || []).find(
                        cm => parseInt(cm.id) === parseInt(commentId)
                    );
                    if (comment) {
                        comment.attachments = comment.attachments || [];
                        comment.attachments.push(a);
                    }
                }
            } catch (e) {
                App.showToast(e.message || 'Upload failed', 'error');
            }
        }
        // Optional DOM injection: append into a comment-attachments container
        // belonging to the comment, creating it if absent.
        if (options.injectIntoCommentDom && uploaded.length) {
            const commentEl = document.querySelector(`.comment-item[data-comment-id="${commentId}"] .comment-body`);
            if (commentEl) {
                let container = commentEl.querySelector('.comment-attachments');
                if (!container) {
                    container = document.createElement('div');
                    container.className = 'comment-attachments';
                    // Insert after .comment-text and before .comment-actions
                    const actions = commentEl.querySelector('.comment-actions');
                    commentEl.insertBefore(container, actions);
                }
                const isOwn = true; // user just uploaded; deletion allowed
                container.insertAdjacentHTML('beforeend',
                    uploaded.map(a => this.renderCommentAttachment(a, isOwn)).join(''));
            }
        }
        this.refreshBoardCard();
        return uploaded;
    },

    // ---- Lightbox ----
    openLightbox(attachmentId) {
        // Sweep both card-level and per-comment attachments so the user can
        // navigate through every image attached anywhere on this card.
        const cardImages = (this.currentCard.attachments || []).filter(a => a.is_image);
        const commentImages = (this.currentCard.comments || [])
            .flatMap(cm => Array.isArray(cm.attachments) ? cm.attachments : [])
            .filter(a => a.is_image);
        const images = [...cardImages, ...commentImages];
        // is_image arrives as a tinyint string from MySQL via JSON — coerce.
        const target = parseInt(attachmentId);
        let currentIdx = images.findIndex(a => parseInt(a.id) === target);
        if (currentIdx === -1) return;

        const overlay = document.createElement('div');
        overlay.className = 'lightbox-overlay';

        const show = (idx) => {
            const img = images[idx];
            overlay.innerHTML = `
                <button class="lightbox-close">&times;</button>
                ${images.length > 1 ? '<button class="lightbox-nav lightbox-prev">&lsaquo;</button>' : ''}
                <img class="lightbox-image" src="api.php?action=attachments.download&id=${img.id}" alt="${App.escapeHtml(img.original_name)}">
                ${images.length > 1 ? '<button class="lightbox-nav lightbox-next">&rsaquo;</button>' : ''}
                ${images.length > 1 ? `<div class="lightbox-counter">${idx + 1} / ${images.length}</div>` : ''}
            `;

            overlay.querySelector('.lightbox-close').addEventListener('click', () => overlay.remove());
            overlay.querySelector('.lightbox-prev')?.addEventListener('click', (e) => {
                e.stopPropagation();
                currentIdx = (currentIdx - 1 + images.length) % images.length;
                show(currentIdx);
            });
            overlay.querySelector('.lightbox-next')?.addEventListener('click', (e) => {
                e.stopPropagation();
                currentIdx = (currentIdx + 1) % images.length;
                show(currentIdx);
            });
        };

        show(currentIdx);
        document.body.appendChild(overlay);

        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) overlay.remove();
        });

        const keyHandler = (e) => {
            if (e.key === 'Escape') { overlay.remove(); document.removeEventListener('keydown', keyHandler); }
            if (e.key === 'ArrowLeft') { currentIdx = (currentIdx - 1 + images.length) % images.length; show(currentIdx); }
            if (e.key === 'ArrowRight') { currentIdx = (currentIdx + 1) % images.length; show(currentIdx); }
        };
        document.addEventListener('keydown', keyHandler);
    },

    // ---- Members (local DOM updates) ----
    showMemberPicker() {
        const assignedIds = (this.currentCard.assignees || []).map(a => a.id);

        // Only show members not yet assigned to this card.
        const available = this.boardMembers.filter(m => !assignedIds.includes(m.id));
        const items = available.length
            ? available.map(m => `
                <label class="member-picker-item member-picker-check">
                    <input type="checkbox" value="${m.id}">
                    ${App.avatarHtml(m.display_name, 'sm')}
                    <span>${App.escapeHtml(m.display_name)}</span>
                </label>
            `).join('')
            : '<p class="text-muted text-sm" style="padding:8px 4px;">All board members are already assigned.</p>';

        const footer = `
            <button class="btn btn-secondary" id="memberPickerCancel">Cancel</button>
            <button class="btn btn-primary" id="memberPickerAssign" disabled>Assign</button>
        `;
        const modal = App.createModal('memberPickerModal', 'Assign', `<div class="label-picker member-picker-list">${items}</div>`, footer);

        const assignBtn = modal.querySelector('#memberPickerAssign');
        const checked = () => [...modal.querySelectorAll('.member-picker-check input:checked')].map(cb => parseInt(cb.value));

        modal.querySelectorAll('.member-picker-check input').forEach(cb => {
            cb.addEventListener('change', () => {
                cb.closest('.member-picker-item').classList.toggle('selected', cb.checked);
                const n = checked().length;
                assignBtn.disabled = n === 0;
                assignBtn.textContent = n > 1 ? `Assign (${n})` : 'Assign';
            });
        });

        modal.querySelector('#memberPickerCancel').addEventListener('click', () => modal.remove());

        assignBtn.addEventListener('click', async () => {
            const userIds = checked();
            if (!userIds.length) return;
            assignBtn.disabled = true;
            this.suppressSSE();
            try {
                const res = await App.api('cards.assign', { card_id: this.currentCard.id, user_ids: userIds });
                const added = (res.assigned || userIds).map(id => parseInt(id));
                added.forEach(id => {
                    const member = this.boardMembers.find(m => m.id === id);
                    if (member && !this.currentCard.assignees.some(a => a.id === id)) {
                        this.currentCard.assignees.push({ id: member.id, display_name: member.display_name });
                    }
                });
                modal.remove();
                this.updateMembersDOM();
                this.refreshBoardCard();
            } catch (e) {
                assignBtn.disabled = false;
                App.showToast(e.message, 'error');
            }
        });
    },

    async unassignMember(userId) {
        this.suppressSSE();
        try {
            await App.api('cards.unassign', { card_id: this.currentCard.id, user_id: userId });
            this.currentCard.assignees = this.currentCard.assignees.filter(a => a.id !== userId);
            this.updateMembersDOM();
            this.refreshBoardCard();
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    updateMembersDOM() {
        const container = document.getElementById('cardMembersList');
        if (!container) return;
        const chips = (this.currentCard.assignees || []).map(a => `
            <span class="card-member-chip" data-user-id="${a.id}">
                ${App.avatarHtml(a.display_name, 'sm')}
                ${App.escapeHtml(a.display_name)}
                <span class="remove" data-user-id="${a.id}">&times;</span>
            </span>
        `).join('');
        container.innerHTML = chips;
    },

    // ---- Coordinator ----
    showCoordinatorPicker() {
        const currentId = this.currentCard.coordinator ? parseInt(this.currentCard.coordinator.id) : null;

        const noneItem = `
            <div class="member-picker-item ${currentId === null ? 'selected' : ''}" data-user-id="">
                <span class="avatar avatar-sm" style="background:var(--color-text-light);">&times;</span>
                <span>No coordinator</span>
                ${currentId === null ? '<span style="margin-left:auto;">&#10003;</span>' : ''}
            </div>
        `;

        const items = this.boardMembers.map(m => `
            <div class="member-picker-item ${currentId === m.id ? 'selected' : ''}" data-user-id="${m.id}">
                ${App.avatarHtml(m.display_name, 'sm')}
                <span>${App.escapeHtml(m.display_name)}</span>
                ${currentId === m.id ? '<span style="margin-left:auto;">&#10003;</span>' : ''}
            </div>
        `).join('');

        const modal = App.createModal('coordinatorPickerModal', 'Coordinator', `<div class="label-picker">${noneItem}${items}</div>`);

        modal.querySelectorAll('.member-picker-item').forEach(el => {
            el.addEventListener('click', () => {
                const raw = el.dataset.userId;
                const userId = raw === '' ? null : parseInt(raw);
                modal.remove();
                this.setCoordinator(userId);
            });
        });
    },

    async setCoordinator(userId) {
        this.suppressSSE();
        try {
            const res = await App.api('cards.set_coordinator', {
                card_id: this.currentCard.id,
                user_id: userId,
            });
            this.currentCard.coordinator = res.coordinator || null;
            this.currentCard.coordinator_id = res.coordinator ? res.coordinator.id : null;
            this.updateCoordinatorDOM();
            this.refreshBoardCard();
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    updateCoordinatorDOM() {
        const container = document.getElementById('cardCoordinatorDisplay');
        if (!container) return;
        const coord = this.currentCard.coordinator;
        container.innerHTML = coord ? `
            <span class="card-member-chip card-coordinator-chip" data-user-id="${coord.id}">
                ${App.avatarHtml(coord.display_name, 'sm')}
                ${App.escapeHtml(coord.display_name)}
                <span class="remove" data-remove-coordinator="1">&times;</span>
            </span>
        ` : '<span class="text-muted text-sm">No coordinator assigned</span>';
    },

    // ---- Labels (local DOM updates) ----
    showLabelPicker() {
        const cardLabelIds = (this.currentCard.labels || []).map(l => l.id);

        const items = this.boardLabels.map(l => `
            <div class="label-picker-item" data-label-id="${l.id}">
                <div class="label-picker-color" style="background:${l.color}">
                    ${App.escapeHtml(l.name || '')}
                    ${cardLabelIds.includes(l.id) ? '<span class="label-picker-check">&#10003;</span>' : ''}
                </div>
            </div>
        `).join('');

        const modal = App.createModal('labelPickerModal', 'Labels', `<div class="label-picker">${items}</div>`);

        modal.querySelectorAll('.label-picker-item').forEach(el => {
            el.addEventListener('click', async () => {
                const labelId = parseInt(el.dataset.labelId);
                const isAttached = cardLabelIds.includes(labelId);
                this.suppressSSE();
                try {
                    if (isAttached) {
                        await App.api('labels.detach', { card_id: this.currentCard.id, label_id: labelId });
                        this.currentCard.labels = this.currentCard.labels.filter(l => l.id !== labelId);
                    } else {
                        await App.api('labels.attach', { card_id: this.currentCard.id, label_id: labelId });
                        const label = this.boardLabels.find(l => l.id === labelId);
                        if (label) this.currentCard.labels.push({ ...label });
                    }
                    modal.remove();
                    this.updateLabelsDOM();
                    this.refreshBoardCard();
                } catch (e) {
                    App.showToast(e.message, 'error');
                }
            });
        });
    },

    updateLabelsDOM() {
        const container = document.getElementById('cardLabelsList');
        if (!container) return;
        const pills = (this.currentCard.labels || []).map(l => `
            <span class="card-label-pill" style="background:${l.color}">${App.escapeHtml(l.name || '')}</span>
        `).join('');
        container.innerHTML = pills;
    },

    // ---- Due Date ----
    _buildInlineCalendar(initialDateStr) {
        const keyOf = (d) =>
            `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

        const state = {
            selected: initialDateStr || null,
            month: initialDateStr ? new Date(initialDateStr + 'T00:00:00') : new Date(),
        };
        state.month = new Date(state.month.getFullYear(), state.month.getMonth(), 1);

        const el = document.createElement('div');
        el.className = 'inline-cal';

        const render = () => {
            const m = state.month;
            const first = new Date(m.getFullYear(), m.getMonth(), 1);
            const last  = new Date(m.getFullYear(), m.getMonth() + 1, 0);
            const lead  = (first.getDay() + 6) % 7; // Monday-start
            const prevLast = new Date(m.getFullYear(), m.getMonth(), 0).getDate();
            const daysInMonth = last.getDate();
            const cells = [];
            for (let i = lead - 1; i >= 0; i--) {
                cells.push({ d: prevLast - i, outside: true, dateObj: new Date(m.getFullYear(), m.getMonth() - 1, prevLast - i) });
            }
            for (let d = 1; d <= daysInMonth; d++) {
                cells.push({ d, outside: false, dateObj: new Date(m.getFullYear(), m.getMonth(), d) });
            }
            while (cells.length % 7 !== 0) {
                const lastCell = cells[cells.length - 1].dateObj;
                cells.push({
                    d: lastCell.getDate() + 1,
                    outside: true,
                    dateObj: new Date(lastCell.getFullYear(), lastCell.getMonth(), lastCell.getDate() + 1),
                });
            }

            const todayKey = keyOf(new Date());
            const monthLabel = m.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });

            el.innerHTML = `
                <div class="inline-cal-head">
                    <button type="button" class="inline-cal-nav" data-nav="prev" aria-label="Previous month">&lsaquo;</button>
                    <div class="inline-cal-title">${monthLabel}</div>
                    <button type="button" class="inline-cal-nav" data-nav="next" aria-label="Next month">&rsaquo;</button>
                </div>
                <div class="inline-cal-grid">
                    ${['Mo','Tu','We','Th','Fr','Sa','Su'].map(n => `<div class="inline-cal-dow">${n}</div>`).join('')}
                    ${cells.map(c => {
                        const k = keyOf(c.dateObj);
                        const classes = ['inline-cal-day'];
                        if (c.outside) classes.push('outside');
                        if (k === todayKey) classes.push('today');
                        if (state.selected === k) classes.push('sel');
                        return `<button type="button" class="${classes.join(' ')}" data-date="${k}">${c.d}</button>`;
                    }).join('')}
                </div>
            `;

            el.querySelector('[data-nav="prev"]').addEventListener('click', () => {
                state.month = new Date(m.getFullYear(), m.getMonth() - 1, 1);
                render();
            });
            el.querySelector('[data-nav="next"]').addEventListener('click', () => {
                state.month = new Date(m.getFullYear(), m.getMonth() + 1, 1);
                render();
            });
            el.querySelectorAll('.inline-cal-day').forEach(btn => {
                btn.addEventListener('click', () => {
                    state.selected = btn.dataset.date;
                    // If user picked an outside-month day, jump the calendar to that month
                    const picked = new Date(btn.dataset.date + 'T00:00:00');
                    state.month = new Date(picked.getFullYear(), picked.getMonth(), 1);
                    render();
                });
            });
        };

        render();
        return { el, getValue: () => state.selected, clear: () => { state.selected = null; render(); } };
    },

    showDueDatePicker() {
        const currentDueDate = this.currentCard.due_date   ? this.currentCard.due_date.substring(0, 10)  : '';
        const currentDueTime = this.currentCard.due_date   ? this.currentCard.due_date.substring(11, 16) : '';
        const currentStart   = this.currentCard.start_date ? this.currentCard.start_date.substring(0, 10): '';

        const modal = App.createModal('dueDateModal', 'Dates', `
            <div class="inline-cal-wrap">
                <div class="inline-cal-col">
                    <div class="inline-cal-label">Start date <span class="inline-cal-hint">(optional, for Timeline)</span></div>
                    <div id="startCalMount"></div>
                </div>
                <div class="inline-cal-col">
                    <div class="inline-cal-label">Due date</div>
                    <div id="dueCalMount"></div>
                    <div class="inline-cal-time-row">
                        <label for="dueTimeInput">Time</label>
                        <input type="time" id="dueTimeInput" value="${currentDueTime || '17:00'}">
                    </div>
                </div>
            </div>
        `, `
            <button class="btn btn-secondary btn-sm" id="removeDueDate">Remove</button>
            <button class="btn btn-primary btn-sm" id="saveDueDate">Save</button>
        `);

        const startCal = this._buildInlineCalendar(currentStart || null);
        const dueCal   = this._buildInlineCalendar(currentDueDate || null);
        document.getElementById('startCalMount').appendChild(startCal.el);
        document.getElementById('dueCalMount').appendChild(dueCal.el);

        document.getElementById('saveDueDate').addEventListener('click', async () => {
            const dueDate = dueCal.getValue();
            const startDate = startCal.getValue();
            if (!dueDate) {
                App.showToast('Please pick a due date', 'error');
                return;
            }
            const time = document.getElementById('dueTimeInput').value || '17:00';
            const dueDateTime = `${dueDate}T${time}`;
            this.suppressSSE();
            try {
                await App.api('cards.update', {
                    id: this.currentCard.id,
                    due_date: dueDateTime,
                    start_date: startDate || null,
                });
                this.currentCard.due_date   = dueDateTime;
                this.currentCard.start_date = startDate || null;
                modal.remove();
                this.updateDueDateDOM();
                this.refreshBoardCard();
            } catch (e) {
                App.showToast(e.message, 'error');
            }
        });

        document.getElementById('removeDueDate').addEventListener('click', async () => {
            this.suppressSSE();
            try {
                await App.api('cards.update', { id: this.currentCard.id, due_date: null, start_date: null });
                this.currentCard.due_date   = null;
                this.currentCard.start_date = null;
                modal.remove();
                this.updateDueDateDOM();
                this.refreshBoardCard();
            } catch (e) {
                App.showToast(e.message, 'error');
            }
        });
    },

    updateDueDateDOM() {
        const section = document.getElementById('dueDateSection');
        if (!section) return;
        const c = this.currentCard;
        if (!c.due_date) {
            section.innerHTML = '';
            return;
        }
        const due = App.formatDueDate(c.due_date);
        const cls = c.due_complete ? 'complete' : due.class;
        const datePart = new Date(c.due_date).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
        const timePart = App.formatTimeOnly(c.due_date);
        const display = timePart ? `${datePart} at ${timePart}` : datePart;
        section.innerHTML = `
            <div class="card-section-header">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/></svg>
                <h3>Due Date</h3>
            </div>
            <span class="due-date-display ${cls}">${display}</span>
        `;
    },

    // ---- Watch ----
    async toggleWatch() {
        const wantWatch = !this.currentCard.is_watching;
        try {
            await App.api(wantWatch ? 'cards.watch' : 'cards.unwatch', { id: this.currentCard.id });
            this.currentCard.is_watching = wantWatch;
            const btn = document.getElementById('sidebarWatch');
            if (btn) btn.textContent = wantWatch ? 'Unfollow' : 'Watch';
            // Keep the board-view eye icon in sync for this card.
            if (Board?.data) {
                for (const list of Board.data.lists) {
                    const c = list.cards.find(x => parseInt(x.id) === parseInt(this.currentCard.id));
                    if (c) { c.is_watching = wantWatch ? 1 : 0; break; }
                }
                const iconBtn = document.querySelector(
                    `.card-item[data-card-id="${this.currentCard.id}"] .card-watch-icon`
                );
                if (iconBtn) iconBtn.classList.toggle('is-watching', wantWatch);
            }
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    // ---- Archive ----
    async cloneCard() {
        if (!this.currentCard) return;
        const sourceId = parseInt(this.currentCard.id);
        this.suppressSSE();
        try {
            const res = await App.api('cards.clone_card', { id: sourceId });
            if (!res || !res.success) {
                App.showToast('Failed to clone card', 'error');
                return;
            }
            App.showToast('Card cloned', 'success');
            this.closeModal();

            // Refresh board so the new card appears in the right list, then
            // pop the new card open for the user to keep editing.
            const newCardId = parseInt(res.card_id || (res.card && res.card.id));
            const reopen = () => {
                if (newCardId) CardModal.open(newCardId);
            };
            if (Board?.refreshBoardData) {
                Board.refreshBoardData().then(reopen).catch(reopen);
            } else {
                reopen();
            }
        } catch (e) {
            App.showToast(e.message || 'Failed to clone card', 'error');
        }
    },

    async showMoveToBoardDialog() {
        const currentBoardId = parseInt(this.currentCard.board_id || Board.boardId);
        const cardTitle = this.currentCard.title;

        let boards = [];
        try {
            const res = await App.api('boards.list', {}, 'GET');
            boards = (res.boards || []).filter(b => b.is_archived != 1);
        } catch (e) {
            App.showToast('Failed to load boards', 'error');
            return;
        }
        if (boards.length === 0) {
            App.showToast('No boards available', 'error');
            return;
        }

        const boardOptions = boards.map(b => {
            const selected = parseInt(b.id) === currentBoardId ? ' selected' : '';
            const suffix = parseInt(b.id) === currentBoardId ? ' (current)' : '';
            return `<option value="${b.id}"${selected}>${App.escapeHtml(b.title)}${suffix}</option>`;
        }).join('');

        const body = `
            <p style="margin:0 0 12px;color:var(--color-text-light);font-size: 0.9286rem;">Moving "<strong style="color:var(--color-text)">${App.escapeHtml(cardTitle)}</strong>"</p>
            <div class="form-group">
                <label for="moveBoardSelect" style="font-weight:600;margin-bottom:4px;display:block;">Board</label>
                <select id="moveBoardSelect" style="width:100%;padding:8px;border:2px solid var(--color-border);border-radius:4px;font-family:var(--font-family);font-size: 1rem;">
                    ${boardOptions}
                </select>
            </div>
            <div class="form-group" style="margin-top:12px;">
                <label for="moveListSelect" style="font-weight:600;margin-bottom:4px;display:block;">List</label>
                <select id="moveListSelect" style="width:100%;padding:8px;border:2px solid var(--color-border);border-radius:4px;font-family:var(--font-family);font-size: 1rem;">
                    <option value="">Loading...</option>
                </select>
            </div>
            <p style="margin:12px 0 0;color:var(--color-text-light);font-size: 0.8571rem;">When moving to a different board, labels are removed (they're board-specific), and any assignees or coordinator who aren't members of the target board are unassigned.</p>
        `;

        const footer = `<button class="btn btn-primary" id="moveCardConfirmBtn" disabled>Move</button>`;
        const modal = App.createModal('moveCardModal', 'Move card', body, footer);

        const boardSelect = modal.querySelector('#moveBoardSelect');
        const listSelect  = modal.querySelector('#moveListSelect');
        const confirmBtn  = modal.querySelector('#moveCardConfirmBtn');

        const loadLists = async (boardId) => {
            listSelect.innerHTML = '<option value="">Loading...</option>';
            confirmBtn.disabled = true;
            try {
                const res = await App.api('lists.for_board', { board_id: boardId }, 'GET');
                const lists = res.lists || [];
                if (lists.length === 0) {
                    listSelect.innerHTML = '<option value="">(no lists on this board)</option>';
                    return;
                }
                listSelect.innerHTML = lists.map(l =>
                    `<option value="${l.id}">${App.escapeHtml(l.title)}</option>`
                ).join('');
                confirmBtn.disabled = false;
            } catch (e) {
                listSelect.innerHTML = '<option value="">(failed to load)</option>';
            }
        };

        boardSelect.addEventListener('change', () => loadLists(parseInt(boardSelect.value)));
        loadLists(parseInt(boardSelect.value));

        confirmBtn.addEventListener('click', async () => {
            const targetBoardId = parseInt(boardSelect.value);
            const targetListId  = parseInt(listSelect.value);
            if (!targetBoardId || !targetListId) return;

            confirmBtn.disabled = true;
            confirmBtn.textContent = 'Moving...';
            this.suppressSSE();

            const cardId = this.currentCard.id;
            const sameBoard = targetBoardId === currentBoardId;

            try {
                await App.api('cards.move_to_board', {
                    card_id: cardId,
                    target_board_id: targetBoardId,
                    target_list_id: targetListId,
                });

                modal.remove();
                this.closeModal();

                if (sameBoard) {
                    // Same-board — the server emits card_moved; also refresh proactively
                    // so the user sees the change without waiting for the SSE poll.
                    Board?.refreshBoardData?.();
                    App.showToast('Card moved', 'success');
                } else {
                    // Remove immediately from the current board view; SSE will follow.
                    Board?.handleCardArchived?.({ card_id: cardId });
                    const target = boards.find(b => parseInt(b.id) === targetBoardId);
                    App.showToast(`Moved to ${target ? target.title : 'board'}`, 'success');
                }
            } catch (e) {
                App.showToast(e.message || 'Failed to move card', 'error');
                confirmBtn.disabled = false;
                confirmBtn.textContent = 'Move';
            }
        });
    },

    async archiveCard() {
        this.suppressSSE();
        try {
            await App.api('cards.archive', { id: this.currentCard.id });
            const archivedCardId = this.currentCard.id;
            this.closeModal();
            Board.handleCardArchived({ card_id: archivedCardId });
            App.showToast('Card archived', 'info');
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    async restoreCard() {
        this.suppressSSE();
        try {
            await App.api('cards.restore', { id: this.currentCard.id });
            const cardId = this.currentCard.id;
            this.closeModal();
            // Pull fresh board data so the card reappears normally in its list.
            if (Board?.refreshBoardData) Board.refreshBoardData();
            else Board?.refreshCardThumbnail?.(cardId);
            App.showToast('Card restored', 'success');
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    // ---- Helpers ----
    refreshBoardCard() {
        if (Board.data) {
            for (const list of Board.data.lists) {
                const idx = list.cards.findIndex(c => parseInt(c.id) === parseInt(this.currentCard.id));
                if (idx !== -1) {
                    Object.assign(list.cards[idx], this.currentCard);
                    Board.renderLists();
                    break;
                }
            }
        }
    },

    autoResizeTextarea(el) {
        if (!el) return;
        el.style.height = 'auto';
        el.style.height = el.scrollHeight + 'px';
        el.addEventListener('input', () => {
            el.style.height = 'auto';
            el.style.height = el.scrollHeight + 'px';
        });
    },

    getFileExt(filename) {
        return (filename.split('.').pop() || '').toUpperCase().substring(0, 4);
    },

    formatFileSize(bytes) {
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' MB';
        if (bytes >= 1024) return (bytes / 1024).toFixed(0) + ' KB';
        return bytes + ' B';
    },
};
