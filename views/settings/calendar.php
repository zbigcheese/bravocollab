<?php
require_once __DIR__ . '/../../core/GoogleCalendar.php';

$configured  = GoogleCalendar::isConfigured();
$connected   = $configured && GoogleCalendar::isConnected(Auth::userId());
$account     = $connected ? GoogleCalendar::getAccount(Auth::userId()) : null;
$expired     = $connected && !empty($account['expired_at']);
$flashError  = isset($_GET['error']) ? (string) $_GET['error'] : null;
$flashOk     = isset($_GET['connected']) ? '1' : (isset($_GET['disconnected']) ? ($_GET['disconnected'] === 'kept' ? '3' : '2') : null);
?>
<div class="settings-page">
    <div class="settings-card">
        <h1>Calendar sync</h1>
        <p class="settings-lede">
            Connect BravoCollab to your Google account so cards and tasks
            assigned to you (and anything in your personal board) with a due
            date appear on a dedicated <strong>BravoCollab</strong> calendar.
            Marking something complete shows the event as cancelled in Google.
            Sync runs every 15 minutes.
        </p>

        <?php if ($flashError): ?>
            <div class="settings-flash settings-flash-error">
                <?php if ($flashError === 'not_configured'): ?>
                    Google integration isn't configured on this server. The
                    administrator needs to set <code>google_client_id</code>
                    and <code>google_client_secret</code> in <code>config.php</code>.
                <?php elseif ($flashError === 'access_denied'): ?>
                    You cancelled in Google, so nothing was changed.
                <?php elseif ($flashError === 'missing_code'): ?>
                    Google didn't return an authorization code. Try again.
                <?php else: ?>
                    Couldn't complete connection: <?php echo htmlspecialchars($flashError); ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($flashOk === '1'): ?>
            <div class="settings-flash settings-flash-ok">Connected. Initial sync is running.</div>
        <?php elseif ($flashOk === '2'): ?>
            <div class="settings-flash settings-flash-ok">Disconnected. The BravoCollab calendar has been removed from your Google account.</div>
        <?php elseif ($flashOk === '3'): ?>
            <div class="settings-flash settings-flash-warn">
                Disconnected. We couldn't remove the BravoCollab calendar from
                your Google account, so delete it yourself in Google Calendar.
            </div>
        <?php endif; ?>

        <?php if (!$configured): ?>
            <div class="settings-flash settings-flash-warn">
                Integration is not configured on the server. Please contact
                your administrator.
            </div>
        <?php elseif ($expired): ?>
            <div class="settings-status settings-status-expired">
                <strong>Connection expired</strong>
                <span>Your calendar hasn't been updated since about <?php echo htmlspecialchars(date('j M Y', strtotime($account['expires_at']))); ?>.</span>
            </div>
            <div class="settings-actions">
                <a href="index.php?page=google_connect" class="btn btn-primary">Reconnect</a>
                <button type="button" class="btn btn-secondary" id="disconnectBtn" data-expired="1">Disconnect</button>
            </div>
            <p class="settings-fineprint">
                Choose the same Google account when you reconnect and we'll
                continue in the BravoCollab calendar you already have.
            </p>
        <?php elseif ($connected): ?>
            <div class="settings-status settings-status-on">
                <strong>Connected</strong>
                <span>Since <?php echo htmlspecialchars($account['connected_at']); ?></span>
            </div>
            <div class="settings-actions">
                <button type="button" class="btn btn-secondary" id="syncNowBtn">Sync now</button>
                <button type="button" class="btn btn-danger" id="disconnectBtn">Disconnect</button>
            </div>
            <p class="settings-fineprint">
                Disconnecting removes the BravoCollab calendar (and all the
                events we created in it) from your Google account.
            </p>
            <section class="cal-copies" id="calCopies" hidden>
                <h2>Your BravoCollab calendars</h2>
                <p id="calCopiesMissing" hidden>
                    <strong>The calendar BravoCollab was using is no longer in your Google account.</strong>
                    <span id="calCopiesChoose">Choose one of these to continue.</span>
                    <span id="calCopiesNone"><a href="index.php?page=google_connect">Connect again</a> and we'll make a new one.</span>
                </p>
                <p id="calCopiesIntro">
                    Earlier connections each made a new calendar, so your Google account has
                    <span id="calCopiesCount"></span> with the same name. Only one is kept up to date.
                    You can choose which one.
                </p>
                <ul id="calCopiesList"></ul>
                <p class="settings-fineprint" id="calCopiesNote">
                    The calendar you choose is brought up to date, which removes entries for things that
                    no longer have a due date or are no longer yours. We don't change or delete the other
                    calendars. When you no longer need a copy, open it in Google and delete it there.
                </p>
            </section>
            <p class="settings-fineprint" id="calFind" hidden>
                Do you see more than one BravoCollab calendar in Google?
                <a href="index.php?page=google_connect&amp;find=1">Look for older copies</a>.
                Google will ask for two permissions: tick both boxes, then click Continue.
            </p>
        <?php else: ?>
            <div class="settings-status settings-status-off">
                <strong>Not connected</strong>
            </div>
            <div class="settings-actions">
                <a href="index.php?page=google_connect" class="btn btn-primary">Connect Google Calendar</a>
            </div>
            <p class="settings-fineprint">
                Google will ask you to allow BravoCollab to make its own calendar.
                We can't see or change your other calendars.
                <a href="index.php?page=privacy">Privacy</a>
            </p>
        <?php endif; ?>
    </div>
</div>

<style>
.settings-page { max-width: 720px; margin: 24px auto; padding: 0 16px; }
.settings-card { background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); padding: 28px; }
.settings-card h1 { margin: 0 0 12px; font-size: 1.5714rem; color: #172b4d; }
.settings-lede { color: #5e6c84; line-height: 1.5; margin: 0 0 18px; }
.settings-flash { padding: 10px 14px; border-radius: 4px; margin-bottom: 18px; font-size: 1rem; line-height: 1.5; }
.settings-flash-error { background: #FFEBE6; color: #BF2600; }
.settings-flash-warn  { background: #FFFAE6; color: #974F0C; }
.settings-flash-ok    { background: #E3FCEF; color: #006644; }
.settings-status { display: flex; flex-direction: column; gap: 4px; padding: 14px 16px; border-radius: 6px; margin-bottom: 14px; }
.settings-status-on  { background: #E3FCEF; }
.settings-status-off { background: #F4F5F7; }
.settings-status-expired { background: #FFFAE6; }
.settings-status strong { color: #172b4d; font-size: 1.1429rem; }
.settings-status span { color: #5e6c84; font-size: 0.9286rem; }
.settings-actions { display: flex; gap: 10px; margin-bottom: 8px; }
.settings-fineprint { color: #5e6c84; font-size: 0.8571rem; margin: 8px 0 0; line-height: 1.5; }
.cal-copies { border-top: 1px solid #dfe1e6; margin-top: 22px; padding-top: 18px; }
.cal-copies h2 { margin: 0 0 6px; font-size: 1.1429rem; color: #172b4d; }
.cal-copies p { color: #5e6c84; line-height: 1.5; margin: 0 0 8px; }
.cal-copies ul { list-style: none; margin: 0; padding: 0; }
.cal-copies .settings-fineprint { margin-top: 12px; font-size: 0.8571rem; }
.cal-copy { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; padding: 12px 0; border-bottom: 1px solid #dfe1e6; }
.cal-copy-color { width: 14px; height: 14px; border-radius: 3px; background: #c1c7d0; flex-shrink: 0; }
.cal-copy-text { flex: 1 1 220px; min-width: 0; color: #172b4d; line-height: 1.5; }
.cal-copy-text details { color: #5e6c84; font-size: 0.9286rem; }
.cal-copy-text summary { cursor: pointer; }
.cal-copy-text details div { overflow-wrap: anywhere; }
.cal-copy-used { background: #E3FCEF; color: #006644; font-weight: 600; border-radius: 4px; padding: 4px 10px; }
</style>

<script>
document.getElementById('disconnectBtn')?.addEventListener('click', async (e) => {
    const question = e.currentTarget.dataset.expired
        ? 'Disconnect Google Calendar? The connection has expired, so the BravoCollab calendar will stay in your Google account until you delete it there.'
        : 'Disconnect Google Calendar? The BravoCollab calendar will be removed from your Google account.';
    if (!confirm(question)) return;
    try {
        const res = await App.api('google_calendar.disconnect', {});
        window.location.href = 'index.php?page=settings_calendar&disconnected=' + (res.calendar_removed ? '1' : 'kept');
    } catch (e) {
        App.showToast(e.message || 'Failed to disconnect', 'error');
    }
});

// Copies left over from earlier connections. Reading them from Google takes a
// moment, so the page doesn't wait for it.
document.addEventListener('DOMContentLoaded', async () => {
    const section = document.getElementById('calCopies');
    if (!section) return;
    let calendars, missing, can_list;
    try {
        ({ calendars, missing, can_list } = await App.api('google_calendar.calendars', {}, 'GET'));
    } catch (e) { return; }
    const find = document.getElementById('calFind');
    find.hidden = can_list;
    find.querySelector('a').addEventListener('click', () => sessionStorage.setItem('calFind', '1'));
    if (can_list && sessionStorage.getItem('calFind')) {
        sessionStorage.removeItem('calFind');
        if (calendars.length < 2) App.showToast('No other BravoCollab calendars found', 'success');
    }
    if (calendars.length < 2 && !missing) return;
    document.getElementById('calCopiesMissing').hidden = !missing;
    document.getElementById('calCopiesChoose').hidden = !calendars.length;
    document.getElementById('calCopiesNone').hidden = !!calendars.length;
    document.getElementById('calCopiesNote').hidden = !calendars.length;
    document.getElementById('calCopiesIntro').hidden = calendars.length < 2;

    const day = (v) => v ? new Date(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
    const entries = (n) => n === 1 ? '1 entry' : `${n} entries`;
    document.getElementById('calCopiesCount').textContent = calendars.length;
    document.getElementById('calCopiesList').innerHTML = calendars.map((c) => `
        <li class="cal-copy">
            <span class="cal-copy-color" title="Its colour in Google Calendar"></span>
            <div class="cal-copy-text">
                ${entries(c.events)}, last changed ${day(c.updated)}${c.hidden ? ' (hidden in Google)' : ''}
                ${c.only_here.length ? `<details><summary>${entries(c.only_here.length)} not in the calendar in use</summary>
                    ${c.only_here.slice(0, 50).map((e) => `<div>${App.escapeHtml(day(e.date))}: ${App.escapeHtml(e.title)}</div>`).join('')}
                    ${c.only_here.length > 50 ? `<div>and ${c.only_here.length - 50} more</div>` : ''}</details>` : ''}
            </div>
            <a href="${App.escapeHtml(c.url)}" target="_blank" rel="noopener">Open in Google</a>
            ${c.in_use ? '<span class="cal-copy-used">In use</span>' : '<button type="button" class="btn btn-secondary">Use this one</button>'}
        </li>`).join('');
    section.querySelectorAll('.cal-copy').forEach((li, i) => {
        if (/^#[0-9a-f]{6}$/i.test(calendars[i].color)) li.querySelector('.cal-copy-color').style.background = calendars[i].color;
        li.querySelector('button')?.addEventListener('click', async (e) => {
            if (!confirm('Continue in this calendar? BravoCollab will bring it up to date and stop updating the one in use now.')) return;
            const buttons = section.querySelectorAll('button');
            buttons.forEach((b) => { b.disabled = true; });
            e.target.textContent = 'Updating…';
            try {
                await App.api('google_calendar.use_calendar', { calendar_id: calendars[i].id });
                window.location.href = 'index.php?page=settings_calendar';
            } catch (err) {
                App.showToast(err.message || 'Failed to switch', 'error');
                buttons.forEach((b) => { b.disabled = false; });
                e.target.textContent = 'Use this one';
            }
        });
    });
    section.hidden = false;
});

document.getElementById('syncNowBtn')?.addEventListener('click', async (e) => {
    const btn = e.currentTarget;
    btn.disabled = true;
    const original = btn.textContent;
    btn.textContent = 'Syncing…';
    try {
        const res = await App.api('google_calendar.sync_now', {});
        if (res.expired) { window.location.href = 'index.php?page=settings_calendar'; return; }
        const r = res.result || {};
        const failed = r.failed ? `, ${r.failed} failed` : '';
        App.showToast(`Synced: ${r.created||0} created, ${r.updated||0} updated, ${r.deleted||0} removed${failed}.`, r.failed ? 'error' : 'success');
    } catch (err) {
        App.showToast(err.message || 'Sync failed', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = original;
    }
});
</script>
