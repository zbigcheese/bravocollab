/**
 * BravoCollab - SSE Client
 *
 * The browser reconnects by itself after a dropped connection, but not after
 * an HTTP error, and a phone waking from sleep can be left with a dead
 * connection that reports nothing. Both would leave the board showing old
 * data until a reload, so:
 *   - the server sends something every 5 seconds; a minute of silence means
 *     the connection is dead and is opened again;
 *   - after a gap too long for the server to replay (it keeps events for 10
 *     minutes) the board, the open card and the bell are loaded again.
 */
const SSEClient = {
    SILENCE_LIMIT: 60 * 1000,
    REPLAY_LIMIT: 5 * 60 * 1000,

    source: null,
    boardId: null,
    lastEventId: null,
    lastSeen: 0,      // last message from the server
    startedAt: 0,     // when the current connection was opened
    reconnectAttempts: 0,
    _retryTimer: null,
    _watching: false,

    connect(boardId) {
        this.disconnect();
        if (boardId !== this.boardId) {
            this.lastEventId = null;
            this.lastSeen = 0;
        }
        this.boardId = boardId;
        this.startedAt = Date.now();
        this.watch();

        let url = `sse.php?board_id=${boardId}`;
        if (this.lastEventId) url += `&last_event_id=${this.lastEventId}`;
        this.source = new EventSource(url);

        const on = (type, handler) => this.source.addEventListener(type, (e) => {
            if (e.lastEventId) this.lastEventId = e.lastEventId;
            const gap = this.lastSeen ? Date.now() - this.lastSeen : 0;
            this.lastSeen = Date.now();
            handler(e, gap);
        });

        on('connected', (e, gap) => {
            this.reconnectAttempts = 0;
            if (gap > this.REPLAY_LIMIT) this.resync();
        });

        // Board-level events (always process — these affect the board view)
        on('card_created', (e) => {
            Board.handleCardCreated(JSON.parse(e.data));
        });

        on('card_updated', (e) => {
            const data = JSON.parse(e.data);
            const cardId = parseInt(data.card?.id || data.card_id);
            // Always refresh the board thumbnail (labels/assignees/coordinator need this);
            // modal suppression only applies to the actor's own open modal, not the board.
            const openCardId = CardModal.currentCard ? parseInt(CardModal.currentCard.id) : null;
            if (CardModal.isSuppressed() && openCardId === cardId) return;
            Board.handleCardUpdated(data);
        });

        on('card_moved', (e) => {
            Board.handleCardMoved(JSON.parse(e.data));
        });

        on('card_archived', (e) => {
            Board.handleCardArchived(JSON.parse(e.data));
        });

        on('list_created', (e) => {
            Board.handleListCreated(JSON.parse(e.data));
        });

        on('list_updated', (e) => {
            Board.handleListUpdated(JSON.parse(e.data));
        });

        on('list_reordered', (e) => {
            Board.handleListReordered(JSON.parse(e.data));
        });

        on('list_archived', (e) => {
            Board.handleListArchived(JSON.parse(e.data));
        });

        // Card sub-item events — refresh the board thumbnail (counts/labels) and,
        // if the modal is open on the same card for another user's change, reopen it.
        const handleSubItemEvent = (data) => {
            const cardId = parseInt(data.card_id);
            if (!cardId) return;
            // Always refresh board thumbnail for counts/progress
            Board.refreshCardThumbnail(cardId);
            // Refresh open modal only if it's someone else's change on the currently-open card
            const openCardId = CardModal.currentCard ? parseInt(CardModal.currentCard.id) : null;
            if (openCardId === cardId && !CardModal.isSuppressed()) {
                CardModal.open(cardId);
            }
        };

        on('comment_added', (e) => handleSubItemEvent(JSON.parse(e.data)));
        on('comment_updated', (e) => handleSubItemEvent(JSON.parse(e.data)));
        on('comment_deleted', (e) => handleSubItemEvent(JSON.parse(e.data)));
        on('checklist_changed', (e) => handleSubItemEvent(JSON.parse(e.data)));
        on('attachment_added', (e) => handleSubItemEvent(JSON.parse(e.data)));
        on('attachment_deleted', (e) => handleSubItemEvent(JSON.parse(e.data)));

        // Tasks subsystem — refresh the open card's task tree if it's the
        // currently-open card. Skip when the actor's own SSE suppression
        // window is still active (the local DOM is already up-to-date).
        on('task_changed', (e) => {
            const data = JSON.parse(e.data);
            const cardId = parseInt(data.card_id);
            const openCardId = CardModal.currentCard ? parseInt(CardModal.currentCard.id) : null;
            if (openCardId === cardId && typeof TaskView !== 'undefined' && !CardModal.isSuppressed()) {
                TaskView.refresh();
            }
        });

        // Board-level label changes (created/updated/deleted) — reload board data
        // so all cards pick up new colors/names without reconnecting SSE.
        on('video_job_changed', (e) => {
            if (typeof VideoStudio !== 'undefined') VideoStudio.onSSE(JSON.parse(e.data));
        });

        on('label_changed', () => {
            Board.refreshBoardData();
        });

        // Notification count updates
        on('notification_count', (e) => {
            const data = JSON.parse(e.data);
            Notifications.updateBadge(data.count);
        });

        this.source.onerror = () => {
            // CONNECTING = the browser is already retrying on its own.
            if (this.source?.readyState !== EventSource.CLOSED) return;
            const delay = Math.min(60000, 2000 * 2 ** this.reconnectAttempts++);
            clearTimeout(this._retryTimer);
            this._retryTimer = setTimeout(() => this.connect(this.boardId), delay);
        };
    },

    // Reopen a connection that went silent. Hidden tabs wait until they are
    // looked at again.
    watch() {
        if (this._watching) return;
        this._watching = true;
        const check = () => {
            if (document.hidden || !this.source || this.source.readyState === EventSource.CLOSED) return;
            if (Date.now() - Math.max(this.lastSeen, this.startedAt) > this.SILENCE_LIMIT) {
                this.connect(this.boardId);
            }
        };
        setInterval(check, 15000);
        document.addEventListener('visibilitychange', check);
        window.addEventListener('online', check);
    },

    resync() {
        Board.refreshBoardData();
        Notifications.loadCount();
        if (CardModal.currentCard) CardModal.open(parseInt(CardModal.currentCard.id));
    },

    disconnect() {
        clearTimeout(this._retryTimer);
        if (this.source) {
            this.source.close();
            this.source = null;
        }
    },
};
