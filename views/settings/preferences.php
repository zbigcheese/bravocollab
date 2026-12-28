<?php
require_once __DIR__ . '/../../core/UserPreferences.php';
$prefs = UserPreferences::get(Auth::userId());
?>
<div class="settings-page">
    <div class="settings-card">
        <h1>Settings</h1>
        <p class="settings-lede">
            Control how BravoCollab notifies you and what gets included in
            your daily recap and Google Calendar sync.
        </p>

        <div class="settings-flash" id="prefSavedFlash" style="display:none;">
            Saved.
        </div>

        <h2 class="settings-section-heading">Accessibility</h2>

        <div class="pref-row pref-row-stacked">
            <div class="pref-row-text">
                <div class="pref-row-title">Text size</div>
                <div class="pref-row-help">
                    Makes all text in BravoCollab larger without changing the
                    layout. Saved to your account, so it follows you to every
                    device you sign in on.
                </div>

                <div class="text-scale-control">
                    <input type="range" id="textScaleRange"
                           min="0" max="<?php echo count(UserPreferences::TEXT_SCALES) - 1; ?>" step="1"
                           value="<?php echo (int) array_search(
                               (float) $prefs['text_scale'],
                               UserPreferences::TEXT_SCALES,
                               true
                           ); ?>"
                           aria-label="Text size multiplier"
                           list="textScaleTicks">
                    <datalist id="textScaleTicks">
                        <?php foreach (UserPreferences::TEXT_SCALES as $i => $s): ?>
                            <option value="<?php echo $i; ?>" label="<?php echo rtrim(rtrim(number_format($s, 2), '0'), '.'); ?>x"></option>
                        <?php endforeach; ?>
                    </datalist>
                    <div class="text-scale-ticks" aria-hidden="true">
                        <?php foreach (UserPreferences::TEXT_SCALES as $s): ?>
                            <span><?php echo rtrim(rtrim(number_format($s, 2), '0'), '.'); ?>x</span>
                        <?php endforeach; ?>
                    </div>
                    <div class="text-scale-preview">
                        Preview — this is how card titles and comments will read.
                    </div>
                </div>
            </div>
        </div>

        <h2 class="settings-section-heading">Notification preferences</h2>

        <div class="pref-row">
            <div class="pref-row-text">
                <div class="pref-row-title">Turn on notifications for cards I am the coordinator on</div>
                <div class="pref-row-help">
                    When on, you'll get notifications, daily recap entries, and
                    Google Calendar events for any card where you're the coordinator
                    — even when you're not also assigned. Off by default to avoid noise.
                </div>
            </div>
            <label class="pref-switch">
                <input type="checkbox" data-pref="notify_coordinator_cards" <?php echo $prefs['notify_coordinator_cards'] ? 'checked' : ''; ?>>
                <span class="pref-slider"></span>
            </label>
        </div>

        <div class="pref-row">
            <div class="pref-row-text">
                <div class="pref-row-title">Email notifications</div>
                <div class="pref-row-help">
                    New comments arrive by email with their full text, within
                    about 20 minutes, if you haven't read them in the app by
                    then. Other unread notifications are batched into one email
                    after an hour. Turn off to receive notifications only
                    inside BravoCollab.
                </div>
            </div>
            <label class="pref-switch">
                <input type="checkbox" data-pref="email_notifications" <?php echo $prefs['email_notifications'] ? 'checked' : ''; ?>>
                <span class="pref-slider"></span>
            </label>
        </div>

        <div class="pref-row">
            <div class="pref-row-text">
                <div class="pref-row-title">Daily recap email</div>
                <div class="pref-row-help">
                    The morning "What's next" email summarising cards and
                    tasks due in the next eight days. Sent at 8:00 CET only
                    when there's something due in the next three days.
                </div>
            </div>
            <label class="pref-switch">
                <input type="checkbox" data-pref="daily_recap_email" <?php echo $prefs['daily_recap_email'] ? 'checked' : ''; ?>>
                <span class="pref-slider"></span>
            </label>
        </div>

        <h2 class="settings-section-heading" id="pushSectionHeading">Browser push notifications</h2>

        <div class="pref-row">
            <div class="pref-row-text">
                <div class="pref-row-title" id="pushTitle">Enable push notifications on this device</div>
                <div class="pref-row-help" id="pushHelp">
                    Get a system notification on this browser whenever you'd
                    normally get an in-app notification, plus a daily summary
                    push at 8:00 CET. On iPhone you must "Add to Home Screen"
                    first and open the app from there.
                </div>
                <div id="pushStatus" class="pref-row-help" style="margin-top:6px;color:var(--color-text-light);"></div>
            </div>
            <label class="pref-switch">
                <input type="checkbox" id="pushToggle">
                <span class="pref-slider"></span>
            </label>
        </div>

        <!-- Mobile push checkbox — only rendered visible when running as a
             PWA (display-mode standalone). It binds to the same per-device
             subscription as the toggle above; both are kept in sync, but
             this row makes the option discoverable when someone's already
             inside the installed app on their phone. -->
        <div class="pref-row pref-row-pwa-only" id="mobilePushRow" style="display:none;">
            <div class="pref-row-text">
                <div class="pref-row-title">Mobile push notifications</div>
                <div class="pref-row-help">
                    You're using BravoCollab as an installed app. Toggle this
                    on to receive push notifications on this phone.
                </div>
            </div>
            <label class="pref-switch">
                <input type="checkbox" id="mobilePushToggle">
                <span class="pref-slider"></span>
            </label>
        </div>
    </div>
</div>

<style>
.settings-page { max-width: 720px; margin: 24px auto; padding: 0 16px; }
.settings-card { background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); padding: 28px; }
.settings-card h1 { margin: 0 0 12px; font-size: 1.5714rem; color: #172b4d; }
.settings-lede { color: #5e6c84; line-height: 1.5; margin: 0 0 18px; }
.settings-flash { padding: 10px 14px; border-radius: 4px; margin-bottom: 18px; font-size: 1rem; line-height: 1.5; background: #E3FCEF; color: #006644; }

.settings-section-heading {
    font-size: 0.9286rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #5e6c84;
    margin: 18px 0 4px;
    font-weight: 700;
}

.pref-row {
    display: flex; align-items: flex-start; gap: 18px;
    padding: 16px 0;
    border-top: 1px solid var(--color-border);
}
.pref-row:first-of-type { border-top: 0; padding-top: 4px; }
.pref-row-text { flex: 1; min-width: 0; }
.pref-row-title { font-weight: 600; color: var(--color-text); font-size: 1rem; margin-bottom: 4px; }
.pref-row-help  { color: var(--color-text-light); font-size: 0.9286rem; line-height: 1.5; }

/* Text size slider. The row stacks because the control is full-width rather
   than a switch sitting to the right of the copy. */
.pref-row-stacked { display: block; }
.text-scale-control { margin-top: 14px; }
.text-scale-control input[type="range"] { width: 100%; max-width: 380px; display: block; accent-color: var(--color-primary); cursor: pointer; }
.text-scale-ticks {
    display: flex; justify-content: space-between;
    width: 100%; max-width: 380px;
    margin-top: 4px;
    color: var(--color-text-light); font-size: 0.8571rem;
}
.text-scale-preview {
    margin-top: 14px; padding: 12px 14px;
    background: var(--color-bg); border-radius: 4px;
    color: var(--color-text); line-height: 1.5;
}

/* Toggle switch */
.pref-switch { position: relative; display: inline-block; width: 44px; height: 24px; flex-shrink: 0; cursor: pointer; }
.pref-switch input { opacity: 0; width: 0; height: 0; }
.pref-slider { position: absolute; inset: 0; background: #c1c7d0; border-radius: 999px; transition: background 0.15s; }
.pref-slider::before {
    content: ""; position: absolute; left: 2px; top: 2px; width: 20px; height: 20px;
    background: #fff; border-radius: 50%;
    transition: transform 0.15s; box-shadow: 0 1px 2px rgba(0,0,0,0.2);
}
.pref-switch input:checked + .pref-slider { background: #61BD4F; }
.pref-switch input:checked + .pref-slider::before { transform: translateX(20px); }
.pref-switch input:disabled + .pref-slider { opacity: 0.6; cursor: wait; }
</style>

<script>
// Wrapped so the footer-loaded PWA module is defined by the time refreshState
// runs (script tags in <body> run before DOMContentLoaded; the deferred
// external scripts in footer.php load before the event fires).
document.addEventListener('DOMContentLoaded', function () {
    const flash = document.getElementById('prefSavedFlash');
    let flashTimer = null;

    document.querySelectorAll('.pref-switch input[data-pref]').forEach(cb => {
        cb.addEventListener('change', async () => {
            const key = cb.dataset.pref;
            const desired = cb.checked;
            cb.disabled = true;
            try {
                await App.api('users.update_preferences', { [key]: desired ? 1 : 0 });
                flash.style.display = 'block';
                clearTimeout(flashTimer);
                flashTimer = setTimeout(() => { flash.style.display = 'none'; }, 1800);
            } catch (e) {
                cb.checked = !desired;
                App.showToast(e.message || 'Failed to save', 'error');
            } finally {
                cb.disabled = false;
            }
        });
    });

    // ---- Text size ----
    // The slider carries an index into TEXT_SCALES rather than the multiplier
    // itself, so the offered steps live in one place (UserPreferences) and the
    // control can't produce a value the server would reject.
    const TEXT_SCALES = <?php echo json_encode(UserPreferences::TEXT_SCALES); ?>;
    const scaleRange  = document.getElementById('textScaleRange');

    if (scaleRange) {
        let savedIndex = parseInt(scaleRange.value, 10);

        // Applied to <html> inline, which outranks the :root rule that
        // header.php inlines for the stored value.
        const applyScale = (i) => {
            document.documentElement.style.setProperty('--text-scale', TEXT_SCALES[i]);
        };

        // Live feedback while dragging; only persist once they settle, so a
        // drag across the track doesn't fire a request per step.
        scaleRange.addEventListener('input', () => applyScale(parseInt(scaleRange.value, 10)));

        scaleRange.addEventListener('change', async () => {
            const index = parseInt(scaleRange.value, 10);
            if (index === savedIndex) return;
            try {
                await App.api('users.update_preferences', { text_scale: TEXT_SCALES[index] });
                savedIndex = index;
                flash.style.display = 'block';
                clearTimeout(flashTimer);
                flashTimer = setTimeout(() => { flash.style.display = 'none'; }, 1800);
            } catch (e) {
                scaleRange.value = savedIndex;
                applyScale(savedIndex);
                App.showToast(e.message || 'Failed to save', 'error');
            }
        });
    }

    // ---- Push notifications toggle ----
    // Two toggles are wired against the same per-device subscription:
    // the always-shown "browser" one and the PWA-only "mobile" one. We
    // keep them in sync because they control the same underlying state.
    const pushCb         = document.getElementById('pushToggle');
    const mobileRow      = document.getElementById('mobilePushRow');
    const mobileCb       = document.getElementById('mobilePushToggle');
    const pushStatus     = document.getElementById('pushStatus');
    const pushHeading    = document.getElementById('pushSectionHeading');
    const pushTitle      = document.getElementById('pushTitle');
    if (!pushCb) return;

    const setStatus = (text) => { pushStatus.textContent = text; };

    // When running as a PWA, surface the mobile-specific row + adapt the
    // section copy to make it obvious which device this controls.
    if (PWA.isStandalone()) {
        mobileRow.style.display = '';
        pushHeading.textContent = 'Push notifications';
        pushTitle.textContent   = 'Enable push notifications on this device';
    }

    if (!PWA.isPushSupported()) {
        pushCb.disabled = true;
        if (mobileCb) mobileCb.disabled = true;
        setStatus('This browser does not support web push notifications.');
        return;
    }

    async function refreshState() {
        const status = await PWA.getStatus(true);
        if (!status.configured) {
            pushCb.disabled = true;
            if (mobileCb) mobileCb.disabled = true;
            setStatus('Push isn\'t configured on this server. (Admin: run tools/generate_vapid.php and add the keys to config.php.)');
            return;
        }

        const sub = await PWA.getCurrentSubscription();
        const subscribed = !!sub;
        pushCb.checked = subscribed;
        if (mobileCb) mobileCb.checked = subscribed;

        if (Notification.permission === 'denied') {
            pushCb.disabled = true;
            if (mobileCb) mobileCb.disabled = true;
            setStatus('Notifications are blocked in this browser. Re-enable them in browser settings, then toggle this on.');
            return;
        }

        pushCb.disabled = false;
        if (mobileCb) mobileCb.disabled = false;
        setStatus(subscribed ? 'Active on this device.' : 'Off on this device.');
    }

    async function applyToggle(desired, sourceCb) {
        // Mirror the source state to the other toggle so they stay in sync.
        const otherCb = sourceCb === pushCb ? mobileCb : pushCb;
        sourceCb.disabled = true;
        if (otherCb) { otherCb.disabled = true; otherCb.checked = desired; }
        try {
            if (desired) {
                const ok = await PWA.enablePush();
                if (!ok) {
                    sourceCb.checked = false;
                    if (otherCb) otherCb.checked = false;
                    setStatus('Permission denied — push not enabled.');
                    return;
                }
                setStatus('Active on this device.');
            } else {
                await PWA.disablePush();
                setStatus('Off on this device.');
            }
        } catch (e) {
            sourceCb.checked  = !desired;
            if (otherCb) otherCb.checked = !desired;
            App.showToast(e.message || 'Push toggle failed', 'error');
        } finally {
            sourceCb.disabled = false;
            if (otherCb) otherCb.disabled = false;
        }
    }

    pushCb.addEventListener('change', () => applyToggle(pushCb.checked, pushCb));
    mobileCb?.addEventListener('change', () => applyToggle(mobileCb.checked, mobileCb));

    refreshState();
});
</script>
