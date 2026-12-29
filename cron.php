<?php
// BravoCollab - Cron Job
// Run every 15 minutes via cPanel: "/15 * * * *" /usr/bin/php /path/to/cron.php
// (the crontab "*/15" notation is omitted from this comment because
//  PHP's block-comment terminator "*/" would close the comment early.)
//
// Tasks:
//   1. Clean up old SSE events (older than 10 minutes)
//   2. Clean up expired invitations
//   3. Clean up old login attempts
//   4. Send due-date reminders for cards and tasks (due within 24 hours)
//   5. Email new comments (unread for 5+ minutes), then a digest of the other
//      notifications that stayed unread for an hour
//   6. Daily "What's next" recap at 8:00 Belgrade time
//   7. Google Calendar sync
//   Finally: log this run and prune runs older than 10 days

// Only allow CLI execution
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/core/Mailer.php';

$db = Database::get();

// Self-heal: ensure the user_preferences and push_subscriptions tables exist.
// Cron must be safe on deployments that haven't applied the schema migration.
require_once __DIR__ . '/core/UserPreferences.php';
require_once __DIR__ . '/core/WebPush.php';
UserPreferences::ensureSchema();
WebPush::ensureSchema();

// Cron can fire before anyone hits an authenticated page after a pull, and the
// queries below already use the newest task / checklist columns.
require_once __DIR__ . '/core/SchemaUpgrades.php';
SchemaUpgrades::ensureAll();

// Self-heal: widen checklist_items.due_date from DATE to DATETIME so items
// can carry an optional time. Idempotent — modifying to the same type is a
// no-op MySQL-wide; existing DATE values get '00:00:00' appended (which our
// "non-midnight = timed" convention treats as date-only, so semantics survive).
try {
    $db->exec("ALTER TABLE `checklist_items` MODIFY COLUMN `due_date` DATETIME DEFAULT NULL");
} catch (Throwable $e) { /* already correct or insufficient priv — non-fatal */ }

// Self-heal: attachments may now belong to a specific comment in addition to
// a card. Add comment_id + matching index + FK on existing installs. Each
// statement is wrapped because re-running them on an already-migrated DB
// raises duplicate-column / duplicate-key errors that we want to ignore.
try { $db->exec("ALTER TABLE `attachments` ADD COLUMN `comment_id` INT UNSIGNED DEFAULT NULL AFTER `card_id`"); }
catch (Throwable $e) { /* already added */ }
try { $db->exec("ALTER TABLE `attachments` ADD INDEX `idx_comment` (`comment_id`)"); }
catch (Throwable $e) { /* already added */ }
try { $db->exec("ALTER TABLE `attachments` ADD CONSTRAINT `fk_attachment_comment` FOREIGN KEY (`comment_id`) REFERENCES `comments`(`id`) ON DELETE CASCADE"); }
catch (Throwable $e) { /* already added */ }

// Self-heal: ensure the whats_next_sent table exists for the daily 8am CET
// digest. Idempotent; lets fresh `git pull` deployments run without a manual
// schema migration step.
$db->exec(
    "CREATE TABLE IF NOT EXISTS `whats_next_sent` (
        `user_id`   INT UNSIGNED NOT NULL,
        `sent_date` DATE NOT NULL,
        `sent_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`user_id`, `sent_date`),
        FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

// Log the start of this cron run; status will be updated at the end.
$db->exec("INSERT INTO cron_runs (started_at, status) VALUES (NOW(), 'running')");
$cronRunId = (int) $db->lastInsertId();

// Buffer output so we can both print it for the operator AND store it in the log.
ob_start();
$cronStatus = 'success';
try {

// 1. Clean up old SSE events (>10 min old — supersedable events are already pruned at insert time)
$deleted = $db->exec("DELETE FROM sse_events WHERE created_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
echo "Cleaned up {$deleted} old SSE events.\n";

// 1b. Hard cap: keep max 1000 events per board to prevent unbounded growth
$boards = $db->query("SELECT DISTINCT board_id FROM sse_events")->fetchAll(PDO::FETCH_COLUMN);
foreach ($boards as $bid) {
    $db->exec("DELETE FROM sse_events WHERE board_id = {$bid} AND id NOT IN (SELECT id FROM (SELECT id FROM sse_events WHERE board_id = {$bid} ORDER BY id DESC LIMIT 1000) AS keep)");
}

// 1c. Clean up old password resets
$deleted = $db->exec("DELETE FROM password_resets WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)");
echo "Cleaned up {$deleted} old password resets.\n";

// 2. Clean up expired invitations (older than 30 days past expiry)
$deleted = $db->exec("DELETE FROM invitations WHERE expires_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
echo "Cleaned up {$deleted} expired invitations.\n";

// 3. Clean up old login attempts (older than 1 hour)
$deleted = $db->exec("DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)");
echo "Cleaned up {$deleted} old login attempts.\n";

// 3b. Clean up expired remember-me tokens
$deleted = $db->exec("DELETE FROM remember_tokens WHERE expires_at < NOW()");
echo "Cleaned up {$deleted} expired remember tokens.\n";

// 4. Due-date reminders - cards due within 24 hours that haven't been notified yet
$stmt = $db->query(
    "SELECT c.id, c.title, c.due_date, l.board_id
     FROM cards c
     JOIN lists l ON c.list_id = l.id
     WHERE c.due_date IS NOT NULL
       AND c.due_complete = 0
       AND c.is_archived = 0
       AND c.due_date BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 24 HOUR)
       AND c.id NOT IN (
           SELECT JSON_UNQUOTE(JSON_EXTRACT(data, '$.card_id'))
           FROM notifications
           WHERE type = 'due_soon'
             AND JSON_EXTRACT(data, '$.task_id') IS NULL
             AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)
       )"
);
$dueSoonCards = $stmt->fetchAll();

$notifStmt = $db->prepare(
    "INSERT INTO notifications (user_id, type, data) VALUES (:uid, :type, :data)"
);

$count = 0;
foreach ($dueSoonCards as $card) {
    // Notify assignees + watchers + opted-in coordinators (union).
    // Distinct placeholder names — emulated PDO prepares disallow reusing the same name.
    $recipients = $db->prepare(
        'SELECT user_id FROM card_assignments WHERE card_id = :cid_a
         UNION
         SELECT user_id FROM card_watchers WHERE card_id = :cid_w
         UNION
         SELECT c.coordinator_id AS user_id
         FROM cards c
         LEFT JOIN user_preferences up ON up.user_id = c.coordinator_id
         WHERE c.id = :cid_c
           AND c.coordinator_id IS NOT NULL
           AND COALESCE(up.notify_coordinator_cards, 0) = 1'
    );
    $recipients->execute(['cid_a' => $card['id'], 'cid_w' => $card['id'], 'cid_c' => $card['id']]);

    foreach ($recipients->fetchAll() as $r) {
        $notifStmt->execute([
            'uid'  => $r['user_id'],
            'type' => NOTIF_DUE_SOON,
            'data' => json_encode([
                'board_id'   => $card['board_id'],
                'card_id'    => $card['id'],
                'card_title' => $card['title'],
                'due_date'   => $card['due_date'],
            ]),
        ]);
        $count++;
    }
}

// 4b. The same for tasks and sub-tasks: their assignees, or the owner when the
//     card is on a personal board.
$dueSoonTasks = $db->query(
    "SELECT t.id, t.title, t.due_date, t.card_id, c.title AS card_title, l.board_id, r.user_id
     FROM tasks t
     JOIN cards c ON c.id = t.card_id
     JOIN lists l ON l.id = c.list_id
     JOIN boards b ON b.id = l.board_id
     JOIN (
         SELECT task_id, user_id FROM task_assignments
         UNION
         SELECT t2.id, b2.created_by FROM tasks t2
         JOIN cards c2 ON c2.id = t2.card_id
         JOIN lists l2 ON l2.id = c2.list_id
         JOIN boards b2 ON b2.id = l2.board_id AND b2.is_personal = 1
     ) r ON r.task_id = t.id
     WHERE t.is_complete = 0
       AND c.is_archived = 0
       AND b.is_archived = 0
       AND t.due_date BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 24 HOUR)
       AND NOT EXISTS (
           SELECT 1 FROM notifications n
           WHERE n.user_id = r.user_id
             AND n.type = 'due_soon'
             AND JSON_UNQUOTE(JSON_EXTRACT(n.data, '$.task_id')) = t.id
             AND n.created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)
       )"
)->fetchAll();
foreach ($dueSoonTasks as $t) {
    $notifStmt->execute([
        'uid'  => $t['user_id'],
        'type' => NOTIF_DUE_SOON,
        'data' => json_encode([
            'board_id'   => $t['board_id'],
            'card_id'    => $t['card_id'],
            'card_title' => $t['card_title'],
            'task_id'    => $t['id'],
            'task_title' => $t['title'],
            'due_date'   => $t['due_date'],
        ]),
    ]);
    $count++;
}
echo "Sent {$count} due-date reminder notifications.\n";

// 5a. Comments go out on their own, with the full text (one email per card or
//     task). The 5-minute wait lets someone who is in the app read them there
//     first and groups quick exchanges. After a day of failed sending they fall
//     through to the digest below.
$commentTypes = "'comment_added','comment_mention','comment_reply'";
$pending = $db->query(
    "SELECT n.id, n.user_id, n.type, n.data, n.created_at, u.email, u.display_name
     FROM notifications n
     JOIN users u ON u.id = n.user_id AND u.is_active = 1
     LEFT JOIN user_preferences up ON up.user_id = n.user_id
     WHERE n.is_read = 0 AND n.emailed_at IS NULL
       AND n.type IN ({$commentTypes})
       AND COALESCE(up.email_notifications, 1) = 1
       AND n.created_at <= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
       AND n.created_at >  DATE_SUB(NOW(), INTERVAL 24 HOUR)
     ORDER BY n.id ASC"
)->fetchAll();

$groups = [];
foreach ($pending as $n) {
    $n['data'] = json_decode((string) $n['data'], true) ?: [];
    $groups[$n['user_id'] . ':' . ($n['data']['card_id'] ?? 0) . ':' . ($n['data']['task_id'] ?? 0)][] = $n;
}

// Current text and files of a comment, or null when it was deleted meanwhile.
$loadComment = function (array $data) use ($db): ?array {
    $onTask = !empty($data['task_comment_id']);
    $id = (int) ($data['task_comment_id'] ?? $data['comment_id'] ?? 0);
    if (!$id) return ['body' => (string) ($data['body'] ?? ''), 'files' => []]; // notified by an older version
    $c = $db->prepare($onTask ? 'SELECT body FROM task_comments WHERE id = :id' : 'SELECT body FROM comments WHERE id = :id');
    $c->execute(['id' => $id]);
    $body = $c->fetchColumn();
    if ($body === false) return null;
    $f = $db->prepare($onTask
        ? 'SELECT original_name FROM task_attachments WHERE task_comment_id = :id ORDER BY id'
        : 'SELECT original_name FROM attachments WHERE comment_id = :id ORDER BY id');
    $f->execute(['id' => $id]);
    return ['body' => (string) $body, 'files' => $f->fetchAll(PDO::FETCH_COLUMN)];
};

$commentMails = 0;
foreach ($groups as $group) {
    $comments = [];
    foreach ($group as $n) {
        $c = $loadComment($n['data']);
        if ($c === null) continue;
        $comments[] = $c + ['type' => $n['type'], 'author' => $n['data']['actor_name'] ?? 'Someone', 'at' => $n['created_at']];
    }
    $last = end($group);
    if ($comments && !Mailer::sendCommentEmail($last['email'], $last['display_name'], $last['data'] + ['card_title' => 'a card'], $comments)) {
        continue;
    }
    $ids = array_column($group, 'id');
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $db->prepare("UPDATE notifications SET emailed_at = NOW() WHERE id IN ($ph)")->execute($ids);
    if ($comments) $commentMails++;
}
echo "Sent {$commentMails} comment emails.\n";

// Left out of the digest: the morning recap (it is an email of its own) and
// comments that 5a is still responsible for.
$digestable = "type <> 'whats_next'
       AND NOT (type IN ({$commentTypes}) AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR))";

// 5b. Email digest for users whose oldest unread, not-yet-emailed notification is >= 1 hour old.
//    When a user qualifies, we send ALL currently-unread, not-yet-emailed notifications in one email.
//    Users who turned off email_notifications in their preferences are excluded — their
//    notifications still pile up in-app, just not in email form.
$digestUsers = $db->query(
    "SELECT n.user_id
     FROM (SELECT * FROM notifications WHERE is_read = 0 AND emailed_at IS NULL AND {$digestable}) n
     LEFT JOIN user_preferences up ON up.user_id = n.user_id
     WHERE COALESCE(up.email_notifications, 1) = 1
     GROUP BY n.user_id
     HAVING MIN(n.created_at) <= DATE_SUB(NOW(), INTERVAL 1 HOUR)"
)->fetchAll(PDO::FETCH_COLUMN);

$digestSent = 0;
foreach ($digestUsers as $uid) {
    $userStmt = $db->prepare('SELECT email, display_name FROM users WHERE id = :id AND is_active = 1');
    $userStmt->execute(['id' => $uid]);
    $user = $userStmt->fetch();
    if (!$user) continue;

    $notifStmt = $db->prepare(
        "SELECT id, type, data, created_at
         FROM notifications
         WHERE user_id = :uid AND is_read = 0 AND emailed_at IS NULL AND {$digestable}
         ORDER BY created_at ASC"
    );
    $notifStmt->execute(['uid' => $uid]);
    $notifs = $notifStmt->fetchAll();
    if (empty($notifs)) continue;

    if (Mailer::sendNotificationDigest($user['email'], $user['display_name'], $notifs)) {
        $ids = array_column($notifs, 'id');
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("UPDATE notifications SET emailed_at = NOW() WHERE id IN ($ph)")
           ->execute($ids);
        $digestSent++;
    }
}
echo "Sent {$digestSent} notification digest emails.\n";

// 6. Daily "What's next" overview at 8am CET, one per user per day.
//    Triggers only when the user has at least one assignment (card or task)
//    due today / tomorrow / day-after-tomorrow. Email body covers an 8-day
//    window: today + next 7 days. Cron fires every 15min so during the
//    08:00–08:59 CET hour we get up to 4 retry attempts; INSERT IGNORE on
//    (user_id, sent_date) prevents duplicate sends.
$cetTz   = new DateTimeZone('Europe/Belgrade');
$cetNow  = new DateTime('now', $cetTz);
$cetHour = (int) $cetNow->format('G');
$cetDate = $cetNow->format('Y-m-d');
$wnSent  = 0;

if ($cetHour === 8) {
    // Today / tomorrow / day after — anchors for the trigger guard.
    $nearTermDates = [];
    for ($i = 0; $i < 3; $i++) {
        $nearTermDates[] = (clone $cetNow)->setTime(0, 0, 0)->modify("+{$i} day")->format('Y-m-d');
    }

    // Skip users who turned off the daily recap. COALESCE keeps users
    // without a preferences row on the default (on).
    $users = $db->query(
        'SELECT u.id, u.email, u.display_name
         FROM users u
         LEFT JOIN user_preferences up ON up.user_id = u.id
         WHERE u.is_active = 1
           AND COALESCE(up.daily_recap_email, 1) = 1'
    )->fetchAll();

    $alreadySent = $db->prepare(
        'SELECT 1 FROM whats_next_sent WHERE user_id = :uid AND sent_date = :sd'
    );
    $markSent = $db->prepare(
        'INSERT IGNORE INTO whats_next_sent (user_id, sent_date) VALUES (:uid, :sd)'
    );

    foreach ($users as $user) {
        $uid = (int) $user['id'];

        $alreadySent->execute(['uid' => $uid, 'sd' => $cetDate]);
        if ($alreadySent->fetch()) continue;

        $sections = Mailer::buildWhatsNextSectionsForUser($db, $uid, $cetNow);
        if (empty($sections)) continue;

        // Trigger guard: send if there's anything overdue OR anything due
        // within today / tomorrow / day-after. Overdue items always count
        // (they're already a problem). Without overdue we still require a
        // near-term entry so the email isn't sent for purely-distant work.
        $hasReason = false;
        foreach ($sections as $sec) {
            if (!empty($sec['is_overdue'])
                && (count($sec['cards']) > 0 || count($sec['items']) > 0)
            ) {
                $hasReason = true; break;
            }
            foreach ($sec['cards'] as $c) {
                if (in_array(substr($c['due_date'], 0, 10), $nearTermDates, true)) {
                    $hasReason = true; break 2;
                }
            }
            foreach ($sec['items'] as $it) {
                // Items can carry a time component now — compare date part only.
                if (in_array(substr((string) $it['due_date'], 0, 10), $nearTermDates, true)) {
                    $hasReason = true; break 2;
                }
            }
        }
        if (!$hasReason) continue;

        // A failed send is retried on the next run (until 9:00); the in-app
        // notification waits for it too, so it is never added twice.
        if (!Mailer::sendWhatsNext($user['email'], $user['display_name'], $sections)) continue;
        $markSent->execute(['uid' => $uid, 'sd' => $cetDate]);
        $wnSent++;

        // Push the same recap as a notification — service worker will pull
        // the latest unread notification but we drop a special whats_next
        // notification first so the title says "What's next today" rather
        // than whatever else is unread.
        $cardsTotal = array_sum(array_map(fn($s) => count($s['cards']), $sections));
        $itemsTotal = array_sum(array_map(fn($s) => count($s['items']), $sections));
        $db->prepare(
            'INSERT INTO notifications (user_id, type, data) VALUES (:uid, :t, :d)'
        )->execute([
            'uid' => $uid,
            't'   => 'whats_next',
            'd'   => json_encode([
                'cards_total' => $cardsTotal,
                'items_total' => $itemsTotal,
                'date'        => $cetDate,
                // Click target: the dedicated daily page.
                'board_id'    => 0,
                'card_id'     => 0,
            ]),
        ]);
        try { WebPush::sendToUser($uid); } catch (Throwable $e) { /* best-effort */ }
    }
}
echo "Sent {$wnSent} 'what's next' digest emails.\n";

// 7. Google Calendar sync — push assigned cards / checklist items / tasks
//    with due dates to each connected user's dedicated BravoCollab calendar.
//    Cron-driven so we never block a user-facing action on a Google API call.
//    Failures per-user are isolated; we log and move on.
require_once __DIR__ . '/core/GoogleCalendar.php';
GoogleCalendar::ensureSchema();
$gcalAccounts = $db->query('SELECT user_id FROM google_calendar_accounts')->fetchAll(PDO::FETCH_COLUMN);
$gcalSummary = ['users' => 0, 'created' => 0, 'updated' => 0, 'deleted' => 0, 'failed' => 0, 'entity_failed' => 0, 'expired' => 0];
foreach ($gcalAccounts as $gUid) {
    $gcalSummary['users']++;
    try {
        $r = GoogleCalendar::syncUser((int) $gUid);
        if (($r['skipped'] ?? '') === 'expired') {
            $gcalSummary['users']--;
            $gcalSummary['expired']++;
            continue;
        }
        $gcalSummary['created']  += (int) ($r['created']  ?? 0);
        $gcalSummary['updated']  += (int) ($r['updated']  ?? 0);
        $gcalSummary['deleted']  += (int) ($r['deleted']  ?? 0);
        $gcalSummary['entity_failed'] += (int) ($r['failed'] ?? 0);
        foreach ($r['errors'] ?? [] as $msg) {
            echo "Google sync user {$gUid} — {$msg}\n";
        }
    } catch (Throwable $e) {
        $gcalSummary['failed']++;
        echo "Google sync failed for user {$gUid}: " . $e->getMessage() . "\n";
    }
}
echo "Google Calendar: synced {$gcalSummary['users']} user(s) — "
   . "{$gcalSummary['created']} created, {$gcalSummary['updated']} updated, "
   . "{$gcalSummary['deleted']} removed, {$gcalSummary['failed']} failed, "
   . "{$gcalSummary['entity_failed']} event(s) rejected, "
   . "{$gcalSummary['expired']} expired connection(s) waiting for a reconnect.\n";

// Expired AI-assistant (OAuth) codes and tokens.
require_once __DIR__ . '/core/OAuthServer.php';
$oauthPruned = OAuthServer::prune();
echo "Pruned {$oauthPruned} expired AI-assistant codes/tokens.\n";
require_once __DIR__ . '/core/UploadLinks.php';
UploadLinks::prune();

echo "Cron job complete.\n";

} catch (Throwable $e) {
    $cronStatus = 'failed';
    echo "ERROR: " . $e->getMessage() . "\n";
    echo "  at " . $e->getFile() . ":" . $e->getLine() . "\n";
}

$cronOutput = ob_get_clean();
echo $cronOutput; // preserve visibility for anyone watching CLI output

// Update the log row with outcome + captured output.
$stmt = $db->prepare(
    "UPDATE cron_runs SET finished_at = NOW(), status = :status, summary = :summary WHERE id = :id"
);
$stmt->execute([
    'status'  => $cronStatus,
    'summary' => mb_substr($cronOutput, 0, 65000),
    'id'      => $cronRunId,
]);

// Prune log entries older than 10 days so the table never grows unbounded.
$db->exec("DELETE FROM cron_runs WHERE started_at < DATE_SUB(NOW(), INTERVAL 10 DAY)");
