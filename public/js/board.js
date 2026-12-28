/**
 * BravoCollab - Board View
 */
const Board = {
    boardId: null,
    data: null,
    listSortable: null,
    cardSortables: [],

    isAdmin: false,
    isPersonal: false,

    // Label filter: set of label IDs (ints). Empty = no filter. AND-mode
    // matches cards that carry ALL selected labels; OR mode matches any.
    labelFilter: new Set(),
    labelFilterMode: 'or', // 'or' | 'and'

    async init() {
        const wrapper = document.getElementById('boardWrapper');
        if (!wrapper) return;

        this.boardId = parseInt(wrapper.dataset.boardId);
        this.isAdmin = wrapper.dataset.isAdmin === '1';
        this.isPersonal = wrapper.dataset.isPersonal === '1';
        this.restoreLabelFilter();
        await this.load();
        this.bindEvents();
        this.initDragScroll();
        if (typeof BoardViews !== 'undefined') BoardViews.init();

        // Auto-open card if ?card=ID is in URL
        const urlParams = new URLSearchParams(window.location.search);
        const cardId = parseInt(urlParams.get('card'));
        if (cardId) {
            CardModal.open(cardId);
        }
    },

    async load() {
        try {
            const res = await App.api('boards.get', { id: this.boardId }, 'GET');
            this.data = res.board;
            this.render();
            this.initSortable();
            SSEClient.connect(this.boardId);
        } catch (e) {
            document.getElementById('listsContainer').innerHTML =
                '<div class="empty-state"><p>Failed to load board.</p></div>';
        }
    },

    render() {
        const board = this.data;
        const wrapper = document.getElementById('boardWrapper');

        // Set background
        wrapper.style.backgroundColor = board.background_color;
        wrapper.setAttribute('data-bg', '1');

        // Title + archived label
        document.getElementById('boardTitle').textContent = board.title;
        const archivedLbl = document.getElementById('boardArchivedLabel');
        if (archivedLbl) archivedLbl.hidden = board.is_archived != 1;
        // Mobile burger panel: only one of Archive/Restore should be visible.
        const archBtn = document.getElementById('mobileArchiveBoard');
        const restBtn = document.getElementById('mobileRestoreBoard');
        if (archBtn) archBtn.hidden = board.is_archived == 1;
        if (restBtn) restBtn.hidden = board.is_archived != 1;

        // Members preview — irrelevant for personal boards (single-user space)
        // so we suppress it entirely to keep the header clean.
        const preview = document.getElementById('boardMembersPreview');
        if (this.isPersonal) {
            preview.style.display = 'none';
            preview.innerHTML = '';
        } else {
            preview.style.display = '';
            preview.innerHTML = board.members.slice(0, 5).map(m => App.avatarHtml(m.display_name, 'sm')).join('');
            if (board.members.length > 5) {
                preview.innerHTML += `<span class="avatar avatar-sm" style="background:#666">+${board.members.length - 5}</span>`;
            }
        }

        // Lists
        this.renderLists();
    },

    renderLists() {
        const container = document.getElementById('listsContainer');

        // Snapshot scroll state so an edit (anywhere in the board) doesn't
        // jump every list back to the top. We capture per-list vertical
        // scroll keyed by list_id, plus the horizontal scroll of the canvas.
        const scrollState = {};
        container.querySelectorAll('.list-cards').forEach(el => {
            const id = el.dataset.listId;
            if (id) scrollState[id] = el.scrollTop;
        });
        const canvas = document.getElementById('boardCanvas');
        const canvasScrollLeft = canvas ? canvas.scrollLeft : 0;
        Drafts.captureFocus();

        container.innerHTML = this.data.lists.map(list => this.listHtml(list)).join('');

        // Keep a half-typed new card open across re-renders and reloads.
        container.querySelectorAll('.add-card-form').forEach(form => {
            const key = `list:${form.dataset.listId}:card`;
            Drafts.attach(form.querySelector('textarea'), key, { hint: false });
            if (Drafts.wantOpen(key)) {
                form.style.display = 'block';
                container.querySelector(`.add-card-btn[data-list-id="${form.dataset.listId}"]`).style.display = 'none';
            }
        });

        // Restore scroll positions before sortables reinit so the layout is final.
        container.querySelectorAll('.list-cards').forEach(el => {
            const id = el.dataset.listId;
            if (id && scrollState[id] !== undefined) el.scrollTop = scrollState[id];
        });
        if (canvas) canvas.scrollLeft = canvasScrollLeft;
        Drafts.restoreFocus();

        // Reinit sortables
        this.initSortable();

        // Let Calendar/Timeline views pick up the new data
        if (typeof BoardViews !== 'undefined') BoardViews.refresh();
    },

    listHtml(list) {
        const visible = list.cards.filter(c => this.cardPassesLabelFilter(c));
        const cardsHtml = visible.map(card => this.cardHtml(card)).join('');

        return `
            <div class="list-column" data-list-id="${list.id}">
                <div class="list-header">
                    <div class="list-title" contenteditable="false" data-list-id="${list.id}">${App.escapeHtml(list.title)}</div>
                    ${this.isAdmin ? `<button class="btn-icon list-menu-btn" data-list-id="${list.id}" title="List actions">&#8943;</button>` : ''}
                </div>
                <div class="list-cards" data-list-id="${list.id}">
                    ${cardsHtml}
                </div>
                <button class="add-card-btn" data-list-id="${list.id}">+ Add a card</button>
                <div class="add-card-form" data-list-id="${list.id}" style="display:none;">
                    <textarea placeholder="Enter a title for this card..." data-list-id="${list.id}"></textarea>
                    <div class="add-card-actions">
                        <button class="btn btn-primary btn-sm add-card-submit" data-list-id="${list.id}">Add Card</button>
                        <button class="btn-icon add-card-cancel" data-list-id="${list.id}">&times;</button>
                    </div>
                </div>
            </div>
        `;
    },

    cardHtml(card) {
        let badges = '';
        let labelsHtml = '';

        // Labels
        if (card.labels && card.labels.length > 0) {
            labelsHtml = '<div class="card-labels">' +
                card.labels.map(l =>
                    `<span class="card-label" style="background:${l.color}" title="${App.escapeHtml(l.name || '')}">${App.escapeHtml(l.name || '')}</span>`
                ).join('') + '</div>';
        }

        // Due date
        if (card.due_date) {
            const due = App.formatDueDate(card.due_date);
            const cls = card.due_complete ? 'complete' : due.class;
            badges += `<span class="card-badge ${cls}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/></svg>
                ${due.text}</span>`;
        }

        // Description indicator
        if (card.description) {
            badges += `<span class="card-badge" title="Has description">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="15" y2="12"/><line x1="3" y1="18" x2="18" y2="18"/></svg>
            </span>`;
        }

        // Comments
        if (card.comment_count > 0) {
            badges += `<span class="card-badge">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                ${card.comment_count}</span>`;
        }

        // Attachments
        if (card.attachment_count > 0) {
            badges += `<span class="card-badge">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                ${card.attachment_count}</span>`;
        }

        // Checklist progress
        if (card.checklist_progress && card.checklist_progress !== '0/0') {
            const [done, total] = card.checklist_progress.split('/');
            const cls = done === total && total !== '0' ? 'complete' : '';
            badges += `<span class="card-badge ${cls}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                ${done}/${total}</span>`;
        }

        // Coordinator (leftmost, with extra border) + assignees (deduped against coordinator)
        let assigneesHtml = '';
        const coord = card.coordinator || null;
        const coordId = coord ? parseInt(coord.id) : null;
        const assignees = (card.assignees || []).filter(a => parseInt(a.id) !== coordId);

        if (coord || assignees.length > 0) {
            let inner = '';
            if (coord) {
                inner += `<span class="card-coordinator-avatar" title="Coordinator: ${App.escapeHtml(coord.display_name)}">${App.avatarHtml(coord.display_name, 'sm')}</span>`;
            }
            inner += assignees.slice(0, 3).map(a => App.avatarHtml(a.display_name, 'sm')).join('');
            assigneesHtml = `<div class="card-assignees">${inner}</div>`;
        }

        const hasBadges = badges || assigneesHtml;
        const archivedCls = card.is_archived == 1 ? ' card-archived' : '';
        const completeCls = card.due_complete == 1 ? ' is-complete' : '';
        const watchingCls = card.is_watching == 1 ? ' is-watching' : '';

        // Mark-as-complete checkbox sits to the left of the watch icon.
        const completeCheckbox = `
            <input type="checkbox" class="card-complete-checkbox" data-card-id="${card.id}"${card.due_complete == 1 ? ' checked' : ''} title="Mark as complete" aria-label="Mark as complete">
        `;

        // Eye icon toggles watch state. Hidden on personal boards — there's
        // no one to notify, so the concept doesn't apply.
        const watchIcon = this.isPersonal ? '' : `
            <button type="button" class="card-watch-icon${watchingCls}" data-card-id="${card.id}" title="Watch this card" aria-label="Watch this card">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
        `;

        return `
            <div class="card-item${archivedCls}${completeCls}" data-card-id="${card.id}" data-list-id="${card.list_id}">
                ${completeCheckbox}
                ${watchIcon}
                ${labelsHtml}
                <div class="card-title">${App.escapeHtml(card.title)}</div>
                ${hasBadges ? `<div class="card-badges">${badges}${assigneesHtml}</div>` : ''}
            </div>
        `;
    },

    initSortable() {
        // Destroy existing
        if (this.listSortable) this.listSortable.destroy();
        this.cardSortables.forEach(s => s.destroy());
        this.cardSortables = [];

        // List sorting (horizontal)
        const listsContainer = document.getElementById('listsContainer');
        if (listsContainer) {
            this.listSortable = new Sortable(listsContainer, {
                animation: 150,
                handle: '.list-header',
                draggable: '.list-column',
                ghostClass: 'sortable-ghost',
                onEnd: (evt) => this.onListReorder(evt),
            });
        }

        // Card sorting (within and between lists).
        // On touch devices we require a long-press before drag starts so the
        // user can scroll the list vertically / board horizontally just by
        // swiping across cards. If the finger moves past touchStartThreshold
        // before the delay expires, Sortable cancels and native scroll takes
        // over. Mouse users bypass the delay (delayOnTouchOnly: true).
        document.querySelectorAll('.list-cards').forEach(el => {
            const s = new Sortable(el, {
                group: 'cards',
                animation: 150,
                draggable: '.card-item',
                filter: '.card-archived',
                preventOnFilter: false,
                ghostClass: 'sortable-ghost',
                dragClass: 'sortable-drag',
                chosenClass: 'sortable-chosen',
                delay: 400,
                delayOnTouchOnly: true,
                touchStartThreshold: 5,
                onEnd: (evt) => this.onCardMove(evt),
            });
            this.cardSortables.push(s);
        });
    },

    async onListReorder(evt) {
        const columns = document.querySelectorAll('.list-column');
        const positions = Array.from(columns).map(c => parseInt(c.dataset.listId));

        try {
            await App.api('lists.reorder', {
                board_id: this.boardId,
                positions: positions,
            });
        } catch (e) {
            App.showToast('Failed to reorder lists', 'error');
            this.renderLists();
        }
    },

    async onCardMove(evt) {
        const cardId = parseInt(evt.item.dataset.cardId);
        const targetListId = parseInt(evt.to.dataset.listId);

        // Get new position based on surrounding cards
        const cards = Array.from(evt.to.querySelectorAll('.card-item'));
        const cardIds = cards.map(c => parseInt(c.dataset.cardId));
        const newIndex = cardIds.indexOf(cardId);

        // Calculate position
        let position;
        if (cards.length === 1) {
            position = POSITION_GAP;
        } else if (newIndex === 0) {
            const nextCard = this.findCardData(cardIds[1]);
            position = nextCard ? Math.floor(nextCard.position / 2) : POSITION_GAP;
        } else if (newIndex === cards.length - 1) {
            const prevCard = this.findCardData(cardIds[newIndex - 1]);
            position = prevCard ? prevCard.position + POSITION_GAP : (newIndex + 1) * POSITION_GAP;
        } else {
            const prevCard = this.findCardData(cardIds[newIndex - 1]);
            const nextCard = this.findCardData(cardIds[newIndex + 1]);
            if (prevCard && nextCard) {
                position = Math.floor((prevCard.position + nextCard.position) / 2);
            } else {
                position = (newIndex + 1) * POSITION_GAP;
            }
        }

        // Update local data
        this.updateCardInData(cardId, targetListId, position);

        try {
            await App.api('cards.move', {
                card_id: cardId,
                target_list_id: targetListId,
                position: position,
            });
        } catch (e) {
            App.showToast('Failed to move card', 'error');
            this.renderLists();
        }
    },

    findCardData(cardId) {
        cardId = parseInt(cardId);
        for (const list of this.data.lists) {
            const card = list.cards.find(c => parseInt(c.id) === cardId);
            if (card) return card;
        }
        return null;
    },

    updateCardInData(cardId, newListId, newPosition) {
        cardId = parseInt(cardId);
        newListId = parseInt(newListId);
        // Remove from old list
        for (const list of this.data.lists) {
            const idx = list.cards.findIndex(c => parseInt(c.id) === cardId);
            if (idx !== -1) {
                const [card] = list.cards.splice(idx, 1);
                card.list_id = newListId;
                card.position = newPosition;
                // Add to new list
                const targetList = this.data.lists.find(l => parseInt(l.id) === newListId);
                if (targetList) {
                    targetList.cards.push(card);
                    targetList.cards.sort((a, b) => a.position - b.position);
                }
                break;
            }
        }
    },

    bindEvents() {
        const container = document.getElementById('boardWrapper');

        // Add list
        document.getElementById('addListBtn')?.addEventListener('click', () => {
            document.getElementById('addListBtn').style.display = 'none';
            document.getElementById('addListForm').style.display = 'block';
            document.getElementById('newListTitle').focus();
        });

        document.getElementById('cancelNewList')?.addEventListener('click', () => {
            document.getElementById('addListBtn').style.display = 'block';
            document.getElementById('addListForm').style.display = 'none';
            document.getElementById('newListTitle').value = '';
        });

        document.getElementById('submitNewList')?.addEventListener('click', () => this.addList());
        document.getElementById('newListTitle')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') { e.preventDefault(); this.addList(); }
            if (e.key === 'Escape') document.getElementById('cancelNewList').click();
        });

        // Delegated events on board container
        container.addEventListener('click', (e) => {
            // Mark-as-complete checkbox -> toggle without opening the modal.
            // The native click already flipped checked, so read the new state.
            const completeBox = e.target.closest('.card-complete-checkbox');
            if (completeBox) {
                e.stopPropagation();
                this.toggleCardComplete(parseInt(completeBox.dataset.cardId), completeBox.checked, completeBox);
                return;
            }

            // Watch eye icon -> toggle watch without opening the modal.
            const watchBtn = e.target.closest('.card-watch-icon');
            if (watchBtn) {
                e.stopPropagation();
                this.toggleCardWatch(parseInt(watchBtn.dataset.cardId), watchBtn);
                return;
            }

            // Card click -> open modal
            const cardEl = e.target.closest('.card-item');
            if (cardEl && !e.target.closest('.card-label')) {
                CardModal.open(parseInt(cardEl.dataset.cardId));
                return;
            }

            // Add card button
            const addCardBtn = e.target.closest('.add-card-btn');
            if (addCardBtn) {
                const listId = addCardBtn.dataset.listId;
                addCardBtn.style.display = 'none';
                const form = document.querySelector(`.add-card-form[data-list-id="${listId}"]`);
                form.style.display = 'block';
                form.querySelector('textarea').focus();
                return;
            }

            // Cancel add card
            const cancelBtn = e.target.closest('.add-card-cancel');
            if (cancelBtn) {
                const listId = cancelBtn.dataset.listId;
                document.querySelector(`.add-card-btn[data-list-id="${listId}"]`).style.display = 'block';
                const form = document.querySelector(`.add-card-form[data-list-id="${listId}"]`);
                form.style.display = 'none';
                form.querySelector('textarea').value = '';
                Drafts.clear(`list:${listId}:card`);
                return;
            }

            // Submit add card
            const submitBtn = e.target.closest('.add-card-submit');
            if (submitBtn) {
                this.addCard(parseInt(submitBtn.dataset.listId));
                return;
            }

            // List menu
            const menuBtn = e.target.closest('.list-menu-btn');
            if (menuBtn) {
                this.showListMenu(parseInt(menuBtn.dataset.listId), menuBtn);
                return;
            }

            // Close any context menus (unless clicking board menu or list menu buttons)
            if (!e.target.closest('#boardMenuBtn') && !e.target.closest('.list-menu-btn')) {
                document.querySelectorAll('.context-menu').forEach(m => m.remove());
            }
        });

        // Add card on Enter
        container.addEventListener('keydown', (e) => {
            if (e.target.matches('.add-card-form textarea') && e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                this.addCard(parseInt(e.target.dataset.listId));
            }
            if (e.target.matches('.add-card-form textarea') && e.key === 'Escape') {
                const listId = e.target.dataset.listId;
                document.querySelector(`.add-card-btn[data-list-id="${listId}"]`).style.display = 'block';
                const form = document.querySelector(`.add-card-form[data-list-id="${listId}"]`);
                form.style.display = 'none';
                form.querySelector('textarea').value = '';
                Drafts.clear(`list:${listId}:card`);
            }
        });

        // List title editing
        container.addEventListener('dblclick', (e) => {
            const titleEl = e.target.closest('.list-title');
            if (titleEl) {
                titleEl.contentEditable = 'true';
                titleEl.focus();
                // Select all text
                const range = document.createRange();
                range.selectNodeContents(titleEl);
                const sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(range);
            }
        });

        container.addEventListener('blur', (e) => {
            if (e.target.matches('.list-title')) {
                e.target.contentEditable = 'false';
                const listId = parseInt(e.target.dataset.listId);
                const title = e.target.textContent.trim();
                if (title) {
                    App.api('lists.update', { id: listId, title }).catch(() => {});
                }
            }
        }, true);

        container.addEventListener('keydown', (e) => {
            if (e.target.matches('.list-title') && e.key === 'Enter') {
                e.preventDefault();
                e.target.blur();
            }
        });

        // Board title editing (admin only)
        if (this.isAdmin) {
            const boardTitle = document.getElementById('boardTitle');
            boardTitle?.addEventListener('dblclick', () => {
                boardTitle.contentEditable = 'true';
                boardTitle.classList.add('editing');
                boardTitle.focus();
            });

            boardTitle?.addEventListener('blur', () => {
                boardTitle.contentEditable = 'false';
                boardTitle.classList.remove('editing');
                const title = boardTitle.textContent.trim();
                if (title && title !== this.data.title) {
                    App.api('boards.update', { id: this.boardId, title }).catch(() => {});
                    this.data.title = title;
                }
            });

            boardTitle?.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') { e.preventDefault(); boardTitle.blur(); }
            });
        }

        // Members preview → view-only drawer
        document.getElementById('boardMembersPreview')?.addEventListener('click', (e) => {
            e.stopPropagation();
            this.toggleMembersDrawer();
        });

        // Mobile burger menu — collapses Show archived + Members + kebab
        // behind a single trigger on phone-sized viewports.
        const burger   = document.getElementById('boardBurgerBtn');
        const controls = document.getElementById('boardHeaderControls');
        if (burger && controls) {
            burger.addEventListener('click', (e) => {
                e.stopPropagation();
                const open = controls.classList.toggle('open');
                burger.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
            // Close when an action button inside is clicked.
            controls.addEventListener('click', (e) => {
                if (e.target.closest('button')) {
                    controls.classList.remove('open');
                    burger.setAttribute('aria-expanded', 'false');
                }
            });
            // Close on outside click.
            document.addEventListener('click', (e) => {
                if (!e.target.closest('#boardHeaderControls') && !e.target.closest('#boardBurgerBtn')) {
                    controls.classList.remove('open');
                    burger.setAttribute('aria-expanded', 'false');
                }
            });
        }

        // Show-archived toggle (per-board, persisted in localStorage)
        const archivedToggle = document.getElementById('showArchivedToggle');
        if (archivedToggle) {
            const key = 'showArchived:' + this.boardId;
            const wrapper = document.getElementById('boardWrapper');
            const initial = localStorage.getItem(key) === '1';
            archivedToggle.checked = initial;
            wrapper.classList.toggle('show-archived', initial);
            archivedToggle.addEventListener('change', () => {
                const on = archivedToggle.checked;
                wrapper.classList.toggle('show-archived', on);
                try { localStorage.setItem(key, on ? '1' : '0'); } catch (e) {}
            });
        }

        // Filter dropdown (label filter)
        document.getElementById('boardFilterBtn')?.addEventListener('click', (e) => {
            e.stopPropagation();
            this.showFilterMenu();
        });
        this.updateFilterBadge();

        // Manage members
        document.getElementById('manageMembersBtn')?.addEventListener('click', () => this.showMembersModal());

        // Mobile burger panel direct actions (admin) — these reuse the same
        // handlers the desktop kebab menu fires.
        document.getElementById('mobileEditLabels')?.addEventListener('click', () => this.showLabelsEditor());
        document.getElementById('mobileEditDescription')?.addEventListener('click', () => this.showEditDescriptionModal());
        document.getElementById('mobileChangeBackground')?.addEventListener('click', () => this.showBackgroundPicker());
        document.getElementById('mobileArchiveBoard')?.addEventListener('click', () => this.archiveBoard());
        document.getElementById('mobileRestoreBoard')?.addEventListener('click', () => this.restoreBoard());

        // Board menu
        document.getElementById('boardMenuBtn')?.addEventListener('click', () => this.showBoardMenu());

        // Close context menus on outside click
        document.addEventListener('click', (e) => {
            if (!e.target.closest('.context-menu') && !e.target.closest('.list-menu-btn') && !e.target.closest('#boardMenuBtn')) {
                document.querySelectorAll('.context-menu').forEach(m => m.remove());
            }
        });
    },

    toggleMembersDrawer() {
        const existing = document.getElementById('boardMembersDrawer');
        if (existing) {
            existing.remove();
            if (this._membersDrawerOutsideHandler) {
                document.removeEventListener('click', this._membersDrawerOutsideHandler, true);
                this._membersDrawerOutsideHandler = null;
            }
            if (this._membersDrawerKeyHandler) {
                document.removeEventListener('keydown', this._membersDrawerKeyHandler);
                this._membersDrawerKeyHandler = null;
            }
            return;
        }

        const preview = document.getElementById('boardMembersPreview');
        if (!preview) return;
        const rect = preview.getBoundingClientRect();
        const members = this.data?.members || [];

        const drawer = document.createElement('div');
        drawer.id = 'boardMembersDrawer';
        drawer.className = 'board-members-drawer';
        drawer.style.top = (rect.bottom + 8) + 'px';
        if (window.innerWidth <= 520) {
            // On phones, pin to both edges with a safe margin so the drawer
            // can never be clipped by the viewport.
            drawer.style.left = '8px';
            drawer.style.right = '8px';
            drawer.style.maxWidth = 'none';
        } else {
            drawer.style.right = Math.max(8, window.innerWidth - rect.right) + 'px';
        }
        drawer.innerHTML = `
            <div class="board-members-drawer-header">Board members (${members.length})</div>
            <div class="board-members-drawer-list">
                ${members.map(m => `
                    <div class="board-members-drawer-item">
                        ${App.avatarHtml(m.display_name, 'sm')}
                        <span class="board-members-drawer-name">${App.escapeHtml(m.display_name)}</span>
                    </div>
                `).join('')}
            </div>
        `;
        document.body.appendChild(drawer);

        this._membersDrawerOutsideHandler = (e) => {
            if (e.target.closest('#boardMembersDrawer')) return;
            if (e.target.closest('#boardMembersPreview')) return; // preview's own handler toggles
            this.toggleMembersDrawer();
        };
        this._membersDrawerKeyHandler = (e) => {
            if (e.key === 'Escape') this.toggleMembersDrawer();
        };
        // Defer registration so the opening click doesn't immediately close.
        setTimeout(() => {
            document.addEventListener('click', this._membersDrawerOutsideHandler, true);
            document.addEventListener('keydown', this._membersDrawerKeyHandler);
        }, 0);
    },

    async addList() {
        const input = document.getElementById('newListTitle');
        const title = input.value.trim();
        if (!title) return;

        try {
            const res = await App.api('lists.create', {
                board_id: this.boardId,
                title: title,
            });
            if (res.success) {
                this.data.lists.push(res.list);
                this.renderLists();
                input.value = '';
                input.focus();
            }
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    async addCard(listId) {
        const textarea = document.querySelector(`.add-card-form[data-list-id="${listId}"] textarea`);
        const title = textarea.value.trim();
        if (!title) return;

        try {
            const res = await App.api('cards.create', {
                list_id: listId,
                title: title,
            });
            if (res.success) {
                const list = this.data.lists.find(l => l.id === listId);
                if (list) {
                    list.cards.push(res.card);
                }
                // Re-render just this list's cards
                const cardsContainer = document.querySelector(`.list-cards[data-list-id="${listId}"]`);
                cardsContainer.innerHTML = list.cards.map(c => this.cardHtml(c)).join('');
                this.initSortable();
                textarea.value = '';
                Drafts.clear(`list:${listId}:card`);
                // Open the new card so the creator can fill in details right away.
                CardModal.open(parseInt(res.card.id));
            }
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    showListMenu(listId, anchor) {
        if (!this.isAdmin) return; // Only admins can archive lists

        document.querySelectorAll('.context-menu').forEach(m => m.remove());

        const menu = document.createElement('div');
        menu.className = 'context-menu';
        menu.innerHTML = `
            <button class="context-menu-item" data-action="archive">Archive List</button>
        `;
        menu.style.top = (anchor.offsetTop + anchor.offsetHeight + 4) + 'px';
        menu.style.right = '8px';

        anchor.closest('.list-column').appendChild(menu);

        menu.querySelector('[data-action="archive"]').addEventListener('click', async () => {
            try {
                await App.api('lists.archive', { id: listId });
                this.data.lists = this.data.lists.filter(l => l.id !== listId);
                this.renderLists();
                App.showToast('List archived', 'info');
            } catch (e) {
                App.showToast(e.message, 'error');
            }
        });
    },

    async showMembersModal() {
        try {
            const usersRes = await App.api('users.list', {}, 'GET');
            const allUsers = usersRes.users || [];
            const currentMemberIds = this.data.members.map(m => m.id);

            let membersHtml = this.data.members.map(m => `
                <div class="member-list-item">
                    ${App.avatarHtml(m.display_name)}
                    <div class="member-info">
                        <div class="member-name">${App.escapeHtml(m.display_name)}</div>
                        <div class="member-email">${App.escapeHtml(m.email)}</div>
                    </div>
                    <button class="btn btn-sm btn-danger remove-member-btn" data-user-id="${m.id}">Remove</button>
                </div>
            `).join('');

            const nonMembers = allUsers.filter(u => !currentMemberIds.includes(u.id));
            let addHtml = '';
            if (nonMembers.length > 0) {
                addHtml = `
                    <div style="margin-top:16px;border-top:1px solid var(--color-border);padding-top:16px;">
                        <label style="font-weight:600;margin-bottom:8px;display:block;">Add Member</label>
                        <select id="addMemberSelect" style="width:100%;padding:8px;border:2px solid var(--color-border);border-radius:4px;">
                            <option value="">Select a user...</option>
                            ${nonMembers.map(u => `<option value="${u.id}">${App.escapeHtml(u.display_name)} (${App.escapeHtml(u.email)})</option>`).join('')}
                        </select>
                        <button class="btn btn-primary btn-sm" id="addMemberBtn" style="margin-top:8px;">Add to Board</button>
                    </div>
                `;
            }

            const modal = App.createModal('membersModal', 'Board Members', membersHtml + addHtml);

            // Add member
            modal.querySelector('#addMemberBtn')?.addEventListener('click', async () => {
                const userId = parseInt(modal.querySelector('#addMemberSelect').value);
                if (!userId) return;
                try {
                    await App.api('boards.add_member', { board_id: this.boardId, user_id: userId });
                    App.showToast('Member added', 'success');
                    modal.remove();
                    await this.load();
                } catch (e) {
                    App.showToast(e.message, 'error');
                }
            });

            // Remove member
            modal.querySelectorAll('.remove-member-btn').forEach(btn => {
                btn.addEventListener('click', async () => {
                    const userId = parseInt(btn.dataset.userId);
                    try {
                        await App.api('boards.remove_member', { board_id: this.boardId, user_id: userId });
                        App.showToast('Member removed', 'info');
                        modal.remove();
                        await this.load();
                    } catch (e) {
                        App.showToast(e.message, 'error');
                    }
                });
            });
        } catch (e) {
            App.showToast('Failed to load members', 'error');
        }
    },

    showBoardMenu() {
        document.querySelectorAll('.context-menu').forEach(m => m.remove());

        const btn = document.getElementById('boardMenuBtn');
        const menu = document.createElement('div');
        menu.className = 'context-menu';
        menu.style.position = 'fixed';
        const rect = btn.getBoundingClientRect();
        menu.style.top = (rect.bottom + 4) + 'px';
        menu.style.right = (window.innerWidth - rect.right) + 'px';
        let menuItems = '';
        if (this.isAdmin) {
            menuItems += '<button class="context-menu-item" data-action="labels">Edit Labels</button>';
            menuItems += '<button class="context-menu-item" data-action="description">Edit Description</button>';
            menuItems += '<button class="context-menu-item" data-action="background">Change Background</button>';
            // Personal boards aren't archivable — they're a fixed user-space
            // artifact that auto-recreates anyway.
            if (!this.isPersonal) {
                menuItems += this.data?.is_archived == 1
                    ? '<button class="context-menu-item" data-action="restore">Restore Board</button>'
                    : '<button class="context-menu-item danger" data-action="archive">Archive Board</button>';
            }
        }
        if (!menuItems) {
            // Nothing to show for regular members
            return;
        }
        menu.innerHTML = menuItems;
        document.body.appendChild(menu);

        menu.querySelector('[data-action="labels"]').addEventListener('click', () => {
            menu.remove();
            this.showLabelsEditor();
        });

        menu.querySelector('[data-action="description"]').addEventListener('click', () => {
            menu.remove();
            this.showEditDescriptionModal();
        });

        menu.querySelector('[data-action="background"]').addEventListener('click', () => {
            menu.remove();
            this.showBackgroundPicker();
        });

        // Archive / restore actions are only present in the menu for
        // non-personal boards (see menuItems construction above).
        menu.querySelector('[data-action="archive"]')?.addEventListener('click', () => {
            menu.remove();
            this.archiveBoard();
        });

        menu.querySelector('[data-action="restore"]')?.addEventListener('click', () => {
            menu.remove();
            this.restoreBoard();
        });
    },

    showEditDescriptionModal() {
        const modal = App.createModal('boardDescModal', 'Board Description', `
            <div class="form-group">
                <label>Description</label>
                <textarea id="boardDescInput" rows="4" style="width:100%;padding:8px 12px;border:2px solid var(--color-border);border-radius:4px;font-size: 1rem;font-family:var(--font-family);resize:vertical;">${App.escapeHtml(this.data.description || '')}</textarea>
            </div>
        `, `<button class="btn btn-primary" id="saveBoardDesc">Save</button>`);

        document.getElementById('boardDescInput').focus();

        document.getElementById('saveBoardDesc').addEventListener('click', async () => {
            const desc = document.getElementById('boardDescInput').value.trim();
            try {
                await App.api('boards.update', { id: this.boardId, description: desc });
                this.data.description = desc;
                App.showToast('Description updated', 'success');
                modal.remove();
            } catch (e) {
                App.showToast(e.message, 'error');
            }
        });
    },

    showBackgroundPicker() {
        const colors = ['#0079BF','#D29034','#519839','#B04632','#89609E','#CD5A91','#4BBF6B','#00AECC','#838C91'];
        const colorOpts = colors.map(c =>
            `<div class="bg-color-option ${c === this.data.background_color ? 'selected' : ''}" data-color="${c}" style="background:${c}"></div>`
        ).join('');

        const modal = App.createModal('boardBgModal', 'Board Background', `
            <div class="bg-color-grid">${colorOpts}</div>
            <style>
                .bg-color-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
                .bg-color-option { height: 56px; border-radius: 8px; cursor: pointer; transition: transform 0.1s, box-shadow 0.1s; position: relative; }
                .bg-color-option:hover { transform: scale(1.05); }
                .bg-color-option.selected::after { content: '\\2713'; position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; color: white; font-size: 1.4286rem; font-weight: bold; }
            </style>
        `);

        modal.querySelectorAll('.bg-color-option').forEach(el => {
            el.addEventListener('click', async () => {
                const color = el.dataset.color;
                try {
                    await App.api('boards.update', { id: this.boardId, background_color: color });
                    this.data.background_color = color;
                    document.getElementById('boardWrapper').style.backgroundColor = color;
                    modal.querySelectorAll('.bg-color-option').forEach(o => o.classList.remove('selected'));
                    el.classList.add('selected');
                    App.showToast('Background updated', 'success');
                    modal.remove();
                } catch (e) {
                    App.showToast(e.message, 'error');
                }
            });
        });
    },

    async restoreBoard() {
        try {
            await App.api('boards.restore', { id: this.boardId });
            this.data.is_archived = 0;
            const archivedLbl = document.getElementById('boardArchivedLabel');
            if (archivedLbl) archivedLbl.hidden = true;
            App.showToast('Board restored', 'success');
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    async archiveBoard() {
        if (!confirm('Archive this board? It will be hidden from the dashboard.')) return;
        try {
            await App.api('boards.archive', { id: this.boardId });
            App.showToast('Board archived', 'info');
            window.location.href = 'index.php?page=dashboard';
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    // ---- Label filter ----
    cardPassesLabelFilter(card) {
        if (this.labelFilter.size === 0) return true;
        const cardLabelIds = new Set((card.labels || []).map(l => parseInt(l.id)));
        if (this.labelFilterMode === 'and') {
            for (const id of this.labelFilter) {
                if (!cardLabelIds.has(id)) return false;
            }
            return true;
        }
        // OR mode
        for (const id of this.labelFilter) {
            if (cardLabelIds.has(id)) return true;
        }
        return false;
    },

    restoreLabelFilter() {
        try {
            const raw = localStorage.getItem('labelFilter:' + this.boardId);
            if (!raw) return;
            const parsed = JSON.parse(raw);
            if (Array.isArray(parsed.ids)) {
                this.labelFilter = new Set(parsed.ids.map(x => parseInt(x)).filter(Boolean));
            }
            if (parsed.mode === 'and' || parsed.mode === 'or') {
                this.labelFilterMode = parsed.mode;
            }
        } catch (e) { /* ignore corrupted state */ }
    },

    persistLabelFilter() {
        try {
            localStorage.setItem(
                'labelFilter:' + this.boardId,
                JSON.stringify({ ids: [...this.labelFilter], mode: this.labelFilterMode })
            );
        } catch (e) { /* ignore quota issues */ }
    },

    updateFilterBadge() {
        const badge = document.getElementById('boardFilterBadge');
        const btn = document.getElementById('boardFilterBtn');
        if (!badge || !btn) return;
        const n = this.labelFilter.size;
        if (n === 0) {
            badge.hidden = true;
            btn.classList.remove('is-active');
        } else {
            badge.hidden = false;
            badge.textContent = n;
            btn.classList.add('is-active');
        }
    },

    showFilterMenu() {
        document.querySelectorAll('.context-menu').forEach(m => m.remove());

        const btn = document.getElementById('boardFilterBtn');
        if (!btn) return;
        const rect = btn.getBoundingClientRect();
        const labels = this.data?.labels || [];

        const menu = document.createElement('div');
        menu.className = 'context-menu board-filter-menu';
        menu.style.position = 'fixed';
        menu.style.top = (rect.bottom + 4) + 'px';
        menu.style.left = Math.max(8, rect.left) + 'px';
        menu.style.minWidth = '240px';
        menu.style.padding = '8px 0';

        const labelsHtml = labels.length
            ? labels.map(l => {
                const checked = this.labelFilter.has(parseInt(l.id)) ? 'checked' : '';
                return `
                    <label class="board-filter-row" style="display:flex;align-items:center;gap:8px;padding:6px 12px;cursor:pointer;">
                        <input type="checkbox" data-label-id="${l.id}" ${checked}>
                        <span class="card-label" style="background:${l.color};color:#fff;padding:2px 8px;border-radius:4px;font-size: 0.8571rem;min-width:40px;display:inline-block;">${App.escapeHtml(l.name || ' ')}</span>
                    </label>
                `;
            }).join('')
            : '<div style="padding:8px 12px;color:var(--color-text-light);font-size: 0.9286rem;">No labels defined on this board.</div>';

        menu.innerHTML = `
            <div style="padding:4px 12px 8px;font-size: 0.8571rem;color:var(--color-text-light);text-transform:uppercase;letter-spacing:0.04em;">Filter by label</div>
            <div class="board-filter-mode" style="padding:0 12px 8px;display:flex;gap:6px;">
                <button type="button" class="btn btn-sm ${this.labelFilterMode==='or' ? 'btn-primary' : 'btn-secondary'}" data-mode="or">Any</button>
                <button type="button" class="btn btn-sm ${this.labelFilterMode==='and' ? 'btn-primary' : 'btn-secondary'}" data-mode="and">All</button>
            </div>
            <div class="board-filter-list" style="max-height:300px;overflow:auto;">${labelsHtml}</div>
            <div style="padding:8px 12px 4px;display:flex;justify-content:space-between;border-top:1px solid var(--color-border);">
                <button type="button" class="btn btn-sm btn-secondary" id="filterClearBtn">Clear</button>
                <button type="button" class="btn btn-sm btn-primary" id="filterDoneBtn">Done</button>
            </div>
        `;
        document.body.appendChild(menu);

        const refreshMenuModeButtons = () => {
            menu.querySelectorAll('.board-filter-mode button').forEach(b => {
                const isSel = b.dataset.mode === this.labelFilterMode;
                b.classList.toggle('btn-primary', isSel);
                b.classList.toggle('btn-secondary', !isSel);
            });
        };

        menu.addEventListener('change', (e) => {
            const cb = e.target.closest('input[type="checkbox"][data-label-id]');
            if (!cb) return;
            const id = parseInt(cb.dataset.labelId);
            if (cb.checked) this.labelFilter.add(id);
            else this.labelFilter.delete(id);
            this.persistLabelFilter();
            this.updateFilterBadge();
            this.renderLists();
        });

        menu.addEventListener('click', (e) => {
            const modeBtn = e.target.closest('[data-mode]');
            if (modeBtn) {
                this.labelFilterMode = modeBtn.dataset.mode;
                this.persistLabelFilter();
                refreshMenuModeButtons();
                this.updateFilterBadge();
                this.renderLists();
                return;
            }
            if (e.target.closest('#filterClearBtn')) {
                this.labelFilter.clear();
                this.persistLabelFilter();
                this.updateFilterBadge();
                this.renderLists();
                menu.querySelectorAll('input[type="checkbox"][data-label-id]').forEach(cb => cb.checked = false);
                return;
            }
            if (e.target.closest('#filterDoneBtn')) {
                menu.remove();
            }
        });

        // Outside-click close — defer one tick so the open click doesn't immediately close it.
        const closeOnOutside = (ev) => {
            if (ev.target.closest('.board-filter-menu') || ev.target.closest('#boardFilterBtn')) return;
            menu.remove();
            document.removeEventListener('click', closeOnOutside, true);
        };
        setTimeout(() => document.addEventListener('click', closeOnOutside, true), 0);
    },

    showLabelsEditor() {
        const PRESET_COLORS = [
            '#61BD4F','#F2D600','#FF9F1A','#EB5A46','#C377E0',
            '#0079BF','#00C2E0','#51E898','#FF78CB','#344563',
        ];

        const renderLabelList = () => {
            return (this.data.labels || []).map(l => `
                <div class="label-editor-item" data-label-id="${l.id}">
                    <span class="label-editor-swatch" style="background:${l.color}"></span>
                    <input type="text" class="label-editor-name" value="${App.escapeHtml(l.name || '')}" placeholder="Label name (optional)" data-label-id="${l.id}">
                    <button class="label-editor-color-btn" data-label-id="${l.id}" data-color="${l.color}" title="Change color">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10 10-4.5 10-10S17.5 2 12 2z"/></svg>
                    </button>
                    <button class="label-editor-delete" data-label-id="${l.id}" title="Delete label">&times;</button>
                </div>
            `).join('');
        };

        const modal = App.createModal('labelsEditorModal', 'Edit Labels', `
            <style>
                .label-editor-item { display:flex; align-items:center; gap:8px; padding:6px 0; border-bottom:1px solid var(--color-bg); }
                .label-editor-item:last-child { border-bottom:none; }
                .label-editor-swatch { width:32px; height:24px; border-radius:4px; flex-shrink:0; }
                .label-editor-name { flex:1; padding:6px 8px; border:1px solid var(--color-border); border-radius:4px; font-size: 0.9286rem; font-family:var(--font-family); }
                .label-editor-name:focus { border-color:var(--color-primary); outline:none; }
                .label-editor-color-btn { background:none; border:none; cursor:pointer; padding:4px; color:var(--color-text-light); border-radius:4px; }
                .label-editor-color-btn:hover { background:var(--color-bg); }
                .label-editor-delete { background:none; border:none; cursor:pointer; font-size: 1.2857rem; color:var(--color-text-light); padding:4px 6px; border-radius:4px; }
                .label-editor-delete:hover { background:#FFF4F4; color:var(--color-danger); }
                .color-palette { display:flex; flex-wrap:wrap; gap:6px; padding:8px 0; }
                .color-palette-swatch { width:28px; height:28px; border-radius:4px; cursor:pointer; border:2px solid transparent; transition:transform 0.1s; }
                .color-palette-swatch:hover { transform:scale(1.15); }
                .color-palette-swatch.selected { border-color:var(--color-text); }
                .label-editor-add { display:flex; align-items:center; gap:8px; margin-top:12px; padding-top:12px; border-top:1px solid var(--color-border); }
                .label-editor-add input { flex:1; padding:6px 8px; border:2px solid var(--color-border); border-radius:4px; font-size: 0.9286rem; }
                .label-editor-add input:focus { border-color:var(--color-primary); outline:none; }
            </style>
            <div id="labelEditorList">${renderLabelList()}</div>
            <div class="label-editor-add">
                <input type="text" id="newLabelName" placeholder="New label name...">
                <div id="newLabelColor" class="label-editor-swatch" style="background:#0079BF;cursor:pointer;" title="Pick color"></div>
                <button class="btn btn-primary btn-sm" id="addLabelBtn">Add</button>
            </div>
            <div id="newLabelPalette" style="display:none;">
                <div class="color-palette">
                    ${PRESET_COLORS.map(c => `<div class="color-palette-swatch" data-color="${c}" style="background:${c}"></div>`).join('')}
                </div>
            </div>
        `);

        let newLabelColorValue = '#0079BF';

        // New label color picker toggle
        document.getElementById('newLabelColor').addEventListener('click', () => {
            const palette = document.getElementById('newLabelPalette');
            palette.style.display = palette.style.display === 'none' ? 'block' : 'none';
        });

        document.getElementById('newLabelPalette').addEventListener('click', (e) => {
            const swatch = e.target.closest('.color-palette-swatch');
            if (!swatch) return;
            newLabelColorValue = swatch.dataset.color;
            document.getElementById('newLabelColor').style.background = newLabelColorValue;
            document.getElementById('newLabelPalette').style.display = 'none';
        });

        // Add label
        document.getElementById('addLabelBtn').addEventListener('click', async () => {
            const name = document.getElementById('newLabelName').value.trim();
            try {
                const res = await App.api('labels.create', {
                    board_id: this.boardId,
                    name: name || null,
                    color: newLabelColorValue,
                });
                if (res.success) {
                    this.data.labels.push({ id: res.label_id, name: name || null, color: newLabelColorValue });
                    document.getElementById('labelEditorList').innerHTML = renderLabelList();
                    document.getElementById('newLabelName').value = '';
                    this.bindLabelEditorEvents(modal, PRESET_COLORS);
                }
            } catch (e) {
                App.showToast(e.message, 'error');
            }
        });

        document.getElementById('newLabelName').addEventListener('keydown', (e) => {
            if (e.key === 'Enter') { e.preventDefault(); document.getElementById('addLabelBtn').click(); }
        });

        this.bindLabelEditorEvents(modal, PRESET_COLORS);
    },

    bindLabelEditorEvents(modal, presetColors) {
        const listEl = document.getElementById('labelEditorList');

        // Name blur → save
        listEl.querySelectorAll('.label-editor-name').forEach(input => {
            input.addEventListener('blur', async () => {
                const labelId = parseInt(input.dataset.labelId);
                const label = this.data.labels.find(l => l.id === labelId);
                const newName = input.value.trim();
                if (label && newName !== (label.name || '')) {
                    try {
                        await App.api('labels.update', { id: labelId, name: newName });
                        label.name = newName || null;
                    } catch (e) {
                        App.showToast(e.message, 'error');
                    }
                }
            });
            input.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') { e.preventDefault(); input.blur(); }
            });
        });

        // Color button → show inline palette
        listEl.querySelectorAll('.label-editor-color-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const labelId = parseInt(btn.dataset.labelId);
                const item = btn.closest('.label-editor-item');
                const existing = item.querySelector('.color-palette');
                if (existing) { existing.remove(); return; }

                // Remove any other open palettes
                listEl.querySelectorAll('.color-palette').forEach(p => p.remove());

                const palette = document.createElement('div');
                palette.className = 'color-palette';
                palette.style.padding = '8px 0 4px 40px';
                palette.innerHTML = presetColors.map(c =>
                    `<div class="color-palette-swatch ${c === btn.dataset.color ? 'selected' : ''}" data-color="${c}" style="background:${c}"></div>`
                ).join('');
                item.after(palette);

                palette.addEventListener('click', async (e) => {
                    const swatch = e.target.closest('.color-palette-swatch');
                    if (!swatch) return;
                    const newColor = swatch.dataset.color;
                    try {
                        await App.api('labels.update', { id: labelId, color: newColor });
                        const label = this.data.labels.find(l => l.id === labelId);
                        if (label) label.color = newColor;
                        btn.dataset.color = newColor;
                        item.querySelector('.label-editor-swatch').style.background = newColor;
                        palette.remove();
                    } catch (e2) {
                        App.showToast(e2.message, 'error');
                    }
                });
            });
        });

        // Delete
        listEl.querySelectorAll('.label-editor-delete').forEach(btn => {
            btn.addEventListener('click', async () => {
                const labelId = parseInt(btn.dataset.labelId);
                try {
                    await App.api('labels.delete', { id: labelId });
                    this.data.labels = this.data.labels.filter(l => l.id !== labelId);
                    btn.closest('.label-editor-item').remove();
                    // Also remove any palette that was open for this label
                    const nextPalette = listEl.querySelector(`.color-palette`);
                    if (nextPalette) nextPalette.remove();
                } catch (e) {
                    App.showToast(e.message, 'error');
                }
            });
        });
    },

    // ---- Live-update fallback: re-fetch a card's thumbnail state on demand ----
    _pendingRefresh: {},

    refreshCardThumbnail(cardId) {
        cardId = parseInt(cardId);
        if (!cardId) return;
        if (this._pendingRefresh[cardId]) return;
        this._pendingRefresh[cardId] = setTimeout(async () => {
            delete this._pendingRefresh[cardId];
            try {
                const res = await App.api('cards.summary', { id: cardId }, 'GET');
                this._mergeCardSummary(res.card);
            } catch (e) {
                // Card may have been archived or deleted — nothing to do
            }
        }, 200);
    },

    _mergeCardSummary(summary) {
        if (!summary) return;
        const cardId = parseInt(summary.id);
        const newListId = parseInt(summary.list_id);

        // If archived, remove from all lists
        if (summary.is_archived) {
            for (const list of this.data.lists) {
                list.cards = list.cards.filter(c => parseInt(c.id) !== cardId);
            }
            this.renderLists();
            return;
        }

        let existing = null;
        let existingListId = null;
        for (const list of this.data.lists) {
            const idx = list.cards.findIndex(c => parseInt(c.id) === cardId);
            if (idx !== -1) {
                if (!existing) {
                    existing = list.cards[idx];
                    existingListId = parseInt(list.id);
                }
                // Strip all copies defensively
                list.cards.splice(idx, 1);
            }
        }

        const target = this.data.lists.find(l => parseInt(l.id) === newListId);
        if (!target) return; // list not on this board

        const merged = existing ? Object.assign(existing, summary) : summary;
        merged.list_id = newListId;
        target.cards.push(merged);
        target.cards.sort((a, b) => a.position - b.position);
        this.renderLists();
    },

    // Click-and-drag to horizontally scroll the board canvas when there are
    // more lists than fit in the viewport. Only starts when the user clicks
    // on empty background — not on a card, list, or interactive control — so
    // it doesn't fight SortableJS or ordinary clicks.
    initDragScroll() {
        const canvas = document.getElementById('boardCanvas');
        if (!canvas) return;

        let isDragging = false;
        let startX = 0;
        let startScroll = 0;
        let movedFar = false;

        const isBackgroundTarget = (el) => {
            if (!el) return false;
            // Allow drag when the mousedown lands on the canvas itself, the
            // lists container (space between/around list columns), or the
            // add-list wrapper (but not the button or form inside it).
            return el === canvas
                || el.classList.contains('lists-container')
                || (el.classList.contains('add-list-wrapper') && !el.closest('.add-list-btn'));
        };

        canvas.addEventListener('mousedown', (e) => {
            if (e.button !== 0) return;
            if (!isBackgroundTarget(e.target)) return;
            isDragging = true;
            movedFar = false;
            startX = e.pageX;
            startScroll = canvas.scrollLeft;
            canvas.classList.add('is-drag-scrolling');
            e.preventDefault();
        });

        document.addEventListener('mousemove', (e) => {
            if (!isDragging) return;
            const dx = e.pageX - startX;
            if (Math.abs(dx) > 3) movedFar = true;
            canvas.scrollLeft = startScroll - dx;
        });

        const end = () => {
            if (!isDragging) return;
            isDragging = false;
            canvas.classList.remove('is-drag-scrolling');
        };
        document.addEventListener('mouseup', end);
        window.addEventListener('blur', end);
    },

    async toggleCardComplete(cardId, complete, checkboxEl) {
        // Find the card so we can mutate it locally and revert on failure.
        let card = null;
        for (const list of (this.data?.lists || [])) {
            const c = list.cards.find(x => parseInt(x.id) === cardId);
            if (c) { card = c; break; }
        }
        const previous = card ? (card.due_complete == 1) : !complete;

        try {
            await App.api('cards.update', { id: cardId, due_complete: complete });
            if (card) card.due_complete = complete ? 1 : 0;

            // Card thumbnail visual: strikethrough title via .is-complete class,
            // and the due-date badge swaps to its `complete` styling.
            const cardEl = checkboxEl.closest('.card-item');
            if (cardEl) {
                cardEl.classList.toggle('is-complete', complete);
                const dueBadge = cardEl.querySelector('.card-badges .card-badge');
                // Best-effort: the first badge is the due-date badge when present.
                // Toggling here keeps things snappy; the SSE update will re-render
                // authoritative state within ~2s anyway.
                if (dueBadge && card?.due_date) {
                    dueBadge.classList.remove('overdue', 'due-today', 'due-soon');
                    dueBadge.classList.toggle('complete', complete);
                }
            }

            // Sync the open card modal if it's showing this card.
            if (typeof CardModal !== 'undefined' && CardModal.currentCard
                && parseInt(CardModal.currentCard.id) === cardId) {
                CardModal.currentCard.due_complete = complete ? 1 : 0;
                const modalCheck = document.getElementById('cardCompleteCheck');
                if (modalCheck) modalCheck.checked = complete;
                CardModal.updateDueDateDOM?.();
            }

            // Refresh calendar/timeline if those views are active so colors update.
            if (typeof BoardViews !== 'undefined') BoardViews.refresh();
        } catch (e) {
            // Roll back the optimistic checkbox state.
            checkboxEl.checked = previous;
            App.showToast(e.message || 'Failed to update card', 'error');
        }
    },

    async toggleCardWatch(cardId, iconEl) {
        // Find the card in local board data to determine current state.
        let card = null;
        for (const list of (this.data?.lists || [])) {
            const c = list.cards.find(x => parseInt(x.id) === cardId);
            if (c) { card = c; break; }
        }
        if (!card) return;
        const wantWatch = card.is_watching != 1;
        try {
            await App.api(wantWatch ? 'cards.watch' : 'cards.unwatch', { id: cardId });
            card.is_watching = wantWatch ? 1 : 0;
            iconEl.classList.toggle('is-watching', wantWatch);
            // Sync the card modal if it happens to be open on this card.
            if (CardModal.currentCard && parseInt(CardModal.currentCard.id) === cardId) {
                CardModal.currentCard.is_watching = wantWatch;
                const mBtn = document.getElementById('sidebarWatch');
                if (mBtn) mBtn.textContent = wantWatch ? 'Unfollow' : 'Watch';
            }
        } catch (e) {
            App.showToast(e.message, 'error');
        }
    },

    async refreshBoardData() {
        try {
            const res = await App.api('boards.get', { id: this.boardId }, 'GET');
            // Preserve SSE connection — only update data and re-render
            this.data = res.board;
            this.renderLists();
        } catch (e) { /* ignore */ }
    },

    // SSE event handlers — coerce IDs to int since SSE JSON may deliver strings
    handleCardCreated(data) {
        const cardId = parseInt(data.card.id);
        const listId = parseInt(data.card.list_id);
        const list = this.data.lists.find(l => parseInt(l.id) === listId);
        if (list && !list.cards.find(c => parseInt(c.id) === cardId)) {
            data.card.id = cardId;
            data.card.list_id = listId;
            list.cards.push(data.card);
            this.renderLists();
        }
    },

    handleCardUpdated(data) {
        const cardId = parseInt(data.card?.id || data.card_id);
        if (!cardId) return;
        // Payloads are inconsistent (flat row, {card_id} only, or nested card with partial fields).
        // Always refresh from server so labels/assignees/coordinator/counts stay in sync.
        this.refreshCardThumbnail(cardId);
    },

    handleCardMoved(data) {
        const cardId = parseInt(data.card_id);
        const targetListId = parseInt(data.target_list_id);
        const position = parseInt(data.position);

        const targetList = this.data.lists.find(l => parseInt(l.id) === targetListId);
        if (!targetList) return;

        // Capture the card first, then strip every copy — fixes the "card disappears" bug
        // where we used to strip before locating it.
        let card = null;
        for (const list of this.data.lists) {
            const kept = [];
            for (const c of list.cards) {
                if (parseInt(c.id) === cardId) {
                    if (!card) card = c;
                } else {
                    kept.push(c);
                }
            }
            list.cards = kept;
        }

        if (!card) {
            // Card isn't in local data — fetch it and _mergeCardSummary will place it
            this.refreshCardThumbnail(cardId);
            return;
        }

        card.list_id = targetListId;
        card.position = position;
        targetList.cards.push(card);
        targetList.cards.sort((a, b) => a.position - b.position);
        this.renderLists();
    },

    handleCardArchived(data) {
        const cardId = parseInt(data.card_id);
        for (const list of this.data.lists) {
            list.cards = list.cards.filter(c => parseInt(c.id) !== cardId);
        }
        this.renderLists();
    },

    handleListCreated(data) {
        const listId = parseInt(data.list.id);
        if (!this.data.lists.find(l => parseInt(l.id) === listId)) {
            this.data.lists.push(data.list);
            this.renderLists();
        }
    },

    handleListUpdated(data) {
        const list = this.data.lists.find(l => l.id === data.list_id);
        if (list) {
            list.title = data.title;
            const titleEl = document.querySelector(`.list-title[data-list-id="${data.list_id}"]`);
            if (titleEl) titleEl.textContent = data.title;
        }
    },

    handleListReordered(data) {
        const posMap = {};
        data.positions.forEach((id, i) => posMap[id] = (i + 1) * 65536);
        this.data.lists.forEach(l => {
            if (posMap[l.id] !== undefined) l.position = posMap[l.id];
        });
        this.data.lists.sort((a, b) => a.position - b.position);
        this.renderLists();
    },

    handleListArchived(data) {
        this.data.lists = this.data.lists.filter(l => l.id !== data.list_id);
        this.renderLists();
    },
};

const POSITION_GAP = 65536;

// Initialize on load
document.addEventListener('DOMContentLoaded', () => Board.init());
