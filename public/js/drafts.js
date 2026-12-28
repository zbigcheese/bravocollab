/**
 * BravoCollab - Drafts
 *
 * Keeps text that was typed but not yet sent or saved, so closing a card, a
 * reload or a live update from someone else can't lose it. Stored in this
 * browser only (localStorage), per user and per field, for 14 days.
 *
 * Usage:
 *   Drafts.attach(el, key, { base })   after the field is rendered. `base` is
 *                                      the saved text the field starts from.
 *   Drafts.clear(key)                  after sending / saving / cancelling.
 *
 * Views that rebuild their HTML call captureFocus() before and restoreFocus()
 * after, so the cursor stays where the user was typing.
 *
 * Attached files can't be stored this way; they only survive while the page
 * stays open (see CardModal.stagedFor).
 */
const Drafts = {
    MAX_AGE: 14 * 24 * 60 * 60 * 1000,
    _touched: new Set(), // keys typed into since the page was loaded
    _focus: null,

    _name(key) {
        return `draft:${App.userId}:${key}`;
    },

    _norm(text) {
        return String(text ?? '').replace(/\r\n?/g, '\n').trim();
    },

    _read(key) {
        try {
            const d = JSON.parse(localStorage.getItem(this._name(key)));
            return d && Date.now() - d.at < this.MAX_AGE ? d : null;
        } catch (e) {
            return null;
        }
    },

    _fields(key) {
        return document.querySelectorAll(`[data-draft-key="${CSS.escape(key)}"]`);
    },

    has(key) {
        return this._read(key) !== null;
    },

    /** Should the form behind this key be open? (it holds a draft or the cursor) */
    wantOpen(key) {
        return this.has(key) || this._focus?.key === key;
    },

    /** Connect a field to its draft. Returns true when a draft was put back. */
    attach(el, key, { base = '', hint = true } = {}) {
        if (!el) return false;
        el.dataset.draftKey = key;
        el._draftBase = base;
        const draft = this._read(key);
        if (!draft) return false;
        if (this._norm(draft.text) === this._norm(base)) {
            this.clear(key);
            return false;
        }
        el.value = draft.text;
        // Typed on this same page a moment ago: no need to explain, unless
        // someone changed the saved text in the meantime.
        const baseChanged = this._norm(draft.base) !== this._norm(base);
        if (hint && (baseChanged || !this._touched.has(key))) this._showHint(el, key, baseChanged);
        return true;
    },

    _showHint(el, key, baseChanged) {
        const box = document.createElement('div');
        box.className = 'draft-hint' + (baseChanged ? ' is-warning' : '');
        box.dataset.draftHint = key;
        box.append(baseChanged
            ? 'Your unsaved text was restored, but the saved text has changed in the meantime. '
            : 'Your unsaved text was restored. ');
        const discard = document.createElement('button');
        discard.type = 'button';
        discard.textContent = 'Discard';
        discard.addEventListener('click', () => {
            el.value = el._draftBase;
            this.clear(key);
            el.focus();
        });
        box.append(discard);
        el.after(box);
    },

    onInput(el) {
        const key = el.dataset?.draftKey;
        if (!key) return;
        if (this._norm(el.value) === this._norm(el._draftBase)) {
            this.clear(key);
            return;
        }
        // Keep the first base, so "changed in the meantime" stays visible
        // while the user goes on typing.
        const previous = this._read(key);
        try {
            localStorage.setItem(this._name(key), JSON.stringify({
                text: el.value,
                base: previous ? previous.base : el._draftBase,
                at: Date.now(),
            }));
            this._touched.add(key);
        } catch (e) { /* storage full or blocked: typing must still work */ }
    },

    /** Forget a draft. Pass the new saved text when the field stays on screen. */
    clear(key, base) {
        try { localStorage.removeItem(this._name(key)); } catch (e) { /* ignore */ }
        this._touched.delete(key);
        document.querySelectorAll(`[data-draft-hint="${CSS.escape(key)}"]`).forEach(h => h.remove());
        if (base !== undefined) this._fields(key).forEach(el => { el._draftBase = base; });
    },

    /** Did the user leave unsent text in this part of the page just now? */
    pendingIn(root) {
        return Array.from(root?.querySelectorAll('[data-draft-key]') || [])
            .some(el => this._touched.has(el.dataset.draftKey) && this.has(el.dataset.draftKey));
    },

    captureFocus() {
        const el = document.activeElement;
        if (el?.dataset?.draftKey) {
            this._focus = { key: el.dataset.draftKey, start: el.selectionStart, end: el.selectionEnd, at: Date.now() };
        } else if (this._focus && Date.now() - this._focus.at > 5000) {
            this._focus = null;
        }
    },

    restoreFocus() {
        const f = this._focus;
        const el = f && this._fields(f.key)[0];
        if (!el) return; // nothing to restore, or the page with the field is still loading
        this._focus = null;
        const active = document.activeElement;
        if (active && active !== document.body) return; // still there, or the user moved on
        el.focus({ preventScroll: true });
        try { el.setSelectionRange(f.start, f.end); } catch (e) { /* not a text field */ }
    },

    removeExpired() {
        try {
            Object.keys(localStorage).filter(k => k.startsWith('draft:')).forEach(k => {
                let at = 0;
                try { at = JSON.parse(localStorage.getItem(k)).at || 0; } catch (e) { /* unreadable: remove */ }
                if (Date.now() - at >= this.MAX_AGE) localStorage.removeItem(k);
            });
        } catch (e) { /* storage blocked */ }
    },
};

document.addEventListener('input', (e) => Drafts.onInput(e.target));
Drafts.removeExpired();
