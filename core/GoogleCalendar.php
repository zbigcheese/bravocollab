<?php
/**
 * GoogleCalendar — service that handles the OAuth dance with Google,
 * persists tokens, and reconciles BravoCollab assignments to a dedicated
 * "BravoCollab" calendar in the user's Google account.
 *
 * Sync model is "cron-driven reconciliation": every cron run, for each
 * connected user, we figure out the desired set of events (assigned cards
 * with due_date + assigned checklist items with due_date), diff it against
 * what we've already pushed (google_calendar_events table), and bring the
 * Google calendar in line. Idempotent — same desired state always yields
 * the same Google state.
 *
 * Completion is reflected by updating the event's STATUS to "cancelled"
 * (Google strikes through cancelled events). Archive / unassign / delete
 * removes the event entirely.
 */

require_once __DIR__ . '/../config/database.php';

class GoogleCalendar
{
    private const AUTH_URL    = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL   = 'https://oauth2.googleapis.com/token';
    private const REVOKE_URL  = 'https://oauth2.googleapis.com/revoke';
    private const API_BASE    = 'https://www.googleapis.com/calendar/v3';
    // Only the calendars BravoCollab makes itself. Google counts this as a
    // non-sensitive permission: no "unverified app" warning, no user limit.
    private const SCOPE       = 'https://www.googleapis.com/auth/calendar.app.created';
    // The list of the user's calendars, asked for only to find older copies.
    private const SCOPE_LIST  = 'https://www.googleapis.com/auth/calendar.calendarlist.readonly';
    private const CAL_NAME    = 'BravoCollab';
    private const CAL_ABOUT   = 'Cards and tasks assigned to you in BravoCollab.';

    /** Self-heal: create our two tables if they don't exist yet. */
    public static function ensureSchema(): void
    {
        static $checked = false;
        if ($checked) return;
        $db = Database::get();
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `google_calendar_accounts` (
                `user_id`       INT UNSIGNED PRIMARY KEY,
                `access_token`  TEXT NOT NULL,
                `refresh_token` TEXT NOT NULL,
                `expires_at`    DATETIME NOT NULL,
                `calendar_id`   VARCHAR(255) NOT NULL,
                `connected_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `expired_at`    DATETIME DEFAULT NULL,
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `google_calendar_events` (
                `id`              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `user_id`         INT UNSIGNED NOT NULL,
                `entity_type`     ENUM('card', 'item', 'task') NOT NULL,
                `entity_id`       INT UNSIGNED NOT NULL,
                `google_event_id` VARCHAR(255) NOT NULL,
                `payload_hash`    CHAR(40) DEFAULT NULL,
                `synced_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uk_user_entity` (`user_id`, `entity_type`, `entity_id`),
                INDEX `idx_user` (`user_id`),
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // A calendar that stayed in Google when the user disconnected, so the
        // next connection can go on in it.
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `google_calendar_left` (
                `user_id`     INT UNSIGNED PRIMARY KEY,
                `calendar_id` VARCHAR(255) NOT NULL,
                `left_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Existing deployments were created with ENUM('card','item') — widen it
        // so task rows can be mapped. Idempotent: only fires when 'task' is
        // missing from the column definition.
        try {
            $col = $db->query("SHOW COLUMNS FROM `google_calendar_events` LIKE 'entity_type'")->fetch();
            if ($col && strpos((string) ($col['Type'] ?? ''), "'task'") === false) {
                $db->exec(
                    "ALTER TABLE `google_calendar_events`
                     MODIFY COLUMN `entity_type` ENUM('card', 'item', 'task') NOT NULL"
                );
            }
        } catch (Throwable $e) {
            error_log('Widening google_calendar_events.entity_type failed: ' . $e->getMessage());
        }

        // Set once Google refuses our refresh token (see markExpired()).
        try {
            if (!$db->query("SHOW COLUMNS FROM `google_calendar_accounts` LIKE 'expired_at'")->fetch()) {
                $db->exec("ALTER TABLE `google_calendar_accounts` ADD COLUMN `expired_at` DATETIME DEFAULT NULL");
            }
        } catch (PDOException $e) {
            // 1060 = a parallel request added the column a moment ago.
            if ((int) ($e->errorInfo[1] ?? 0) !== 1060) {
                error_log('Adding google_calendar_accounts.expired_at failed: ' . $e->getMessage());
            }
        }

        $checked = true;
    }

    public static function isConfigured(): bool
    {
        $config = self::config();
        return !empty($config['google_client_id']) && !empty($config['google_client_secret']);
    }

    public static function isConnected(int $userId): bool
    {
        self::ensureSchema();
        $stmt = Database::get()->prepare(
            'SELECT 1 FROM google_calendar_accounts WHERE user_id = :uid LIMIT 1'
        );
        $stmt->execute(['uid' => $userId]);
        return (bool) $stmt->fetch();
    }

    public static function getAccount(int $userId): ?array
    {
        self::ensureSchema();
        $stmt = Database::get()->prepare(
            'SELECT * FROM google_calendar_accounts WHERE user_id = :uid LIMIT 1'
        );
        $stmt->execute(['uid' => $userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Connected once, but Google no longer accepts the connection. */
    public static function isExpired(int $userId): bool
    {
        $account = self::getAccount($userId);
        return $account !== null && !empty($account['expired_at']);
    }

    /**
     * Build the Google OAuth consent URL. State is HMAC-bound to the user
     * so the callback can verify the round-trip wasn't tampered with.
     *
     * With one permission Google shows a plain "Allow". With two it shows empty
     * checkboxes that are easy to miss, so the second one is only requested
     * ($findCopies) when the user wants to look for older calendars.
     */
    public static function authorizationUrl(int $userId, bool $findCopies = false): string
    {
        $config = self::config();
        $state = self::makeState($userId);
        $params = [
            'client_id'     => $config['google_client_id'],
            'redirect_uri'  => self::redirectUri(),
            'response_type' => 'code',
            'scope'         => self::SCOPE . ($findCopies ? ' ' . self::SCOPE_LIST : ''),
            'access_type'   => 'offline',
            'prompt'        => 'consent', // always re-issue refresh_token
            'state'         => $state,
            // fragment mode puts the response params in the URL hash, which
            // browsers never transmit to the server. Server only sees the
            // clean redirect_uri — no query, no body. Sidesteps WAFs that
            // reject "https://" anywhere in the request, on either query
            // or POST body. JS on the callback page then extracts the hash
            // and POSTs the data (base64-encoded) to our finish endpoint.
            'response_mode' => 'fragment',
        ];
        return self::AUTH_URL . '?' . http_build_query($params);
    }

    /**
     * Exchange the OAuth code for tokens, then create our dedicated calendar
     * and store everything. If an earlier connection left a calendar in this
     * Google account we go on in that one, so the user doesn't end up with
     * several. Returns true on success.
     */
    public static function handleCallback(int $userId, string $code, string $state): bool
    {
        if (!self::verifyState($userId, $state)) {
            throw new RuntimeException('Invalid OAuth state');
        }

        self::ensureSchema();
        $config = self::config();

        $tokenRes = self::http('POST', self::TOKEN_URL, [
            'client_id'     => $config['google_client_id'],
            'client_secret' => $config['google_client_secret'],
            'code'          => $code,
            'grant_type'    => 'authorization_code',
            'redirect_uri'  => self::redirectUri(),
        ], false);

        if (empty($tokenRes['access_token']) || empty($tokenRes['refresh_token'])) {
            throw new RuntimeException('Token exchange failed: ' . json_encode($tokenRes));
        }

        $granted = explode(' ', $tokenRes['scope'] ?? '');
        if (!in_array(self::SCOPE, $granted, true)) {
            throw new RuntimeException('Google says the permission to make a calendar was not given. Connect again and tick every box Google shows.');
        }

        $accessToken  = $tokenRes['access_token'];
        $refreshToken = $tokenRes['refresh_token'];
        $expiresIn    = (int) ($tokenRes['expires_in'] ?? 3600);
        $expiresAt    = date('Y-m-d H:i:s', time() + $expiresIn - 60);

        $previous = self::getAccount($userId);
        if ($previous && self::isUsable($accessToken, $previous['calendar_id'])) {
            $calendarId = $previous['calendar_id'];
            $events     = null; // our links to its events are still right
        } else {
            [$calendarId, $events] = self::earlierCalendar($userId, $accessToken, in_array(self::SCOPE_LIST, $granted, true))
                ?? [self::createCalendar($accessToken), []];
        }

        self::locked($userId, static function () use ($userId, $accessToken, $refreshToken, $expiresAt, $calendarId, $events) {
            // Persist (REPLACE so a re-connect cleanly overwrites stale tokens).
            Database::get()->prepare(
                'REPLACE INTO google_calendar_accounts
                    (user_id, access_token, refresh_token, expires_at, calendar_id)
                 VALUES (:uid, :at, :rt, :exp, :cid)'
            )->execute([
                'uid' => $userId, 'at' => $accessToken, 'rt' => $refreshToken,
                'exp' => $expiresAt, 'cid' => $calendarId,
            ]);
            if ($events !== null) self::linkEvents($userId, $events);
            Database::get()->prepare('DELETE FROM google_calendar_left WHERE user_id = :uid')->execute(['uid' => $userId]);
        });

        // Initial bulk push so the user sees their data immediately rather
        // than waiting up to 15 min for the next cron pass.
        try { self::syncUser($userId); } catch (Throwable $e) { /* best-effort */ }

        return true;
    }

    /**
     * Whether this Google account still has the calendar. False when the user
     * deleted it, or has now signed in with a different Google account.
     */
    private static function isUsable(string $accessToken, string $calendarId): bool
    {
        try {
            $res = self::apiCallRaw($accessToken, 'GET', '/calendars/' . rawurlencode($calendarId) . '/events?maxResults=1&fields=accessRole');
        } catch (RuntimeException $e) {
            if (in_array($e->getCode(), [403, 404, 410], true)) return false;
            throw $e;
        }
        return ($res['accessRole'] ?? '') === 'owner';
    }

    /**
     * A calendar of ours that an earlier connection left in this Google
     * account, with its events: the one we remember from disconnecting or, if
     * we may see the list, the newest one there.
     *
     * @return array{0:string,1:array}|null
     */
    private static function earlierCalendar(int $userId, string $accessToken, bool $mayList): ?array
    {
        $stmt = Database::get()->prepare(
            'SELECT calendar_id FROM google_calendar_left
             WHERE user_id = :uid AND calendar_id NOT IN (SELECT calendar_id FROM google_calendar_accounts WHERE user_id <> :uid2)'
        );
        $stmt->execute(['uid' => $userId, 'uid2' => $userId]);
        $id = $stmt->fetchColumn();
        if ($id && self::isUsable($accessToken, $id)) return [$id, self::readCalendar($accessToken, $id)['events']];
        if (!$mayList) return null;

        // Not one the user has hidden: they wouldn't see their cards in it.
        $left = array_filter(self::ownCalendars($userId, $accessToken), static fn($c) => !$c['hidden']);
        usort($left, static fn($a, $b) => strcmp($b['updated'], $a['updated']));
        return $left ? [$left[0]['id'], $left[0]['events']] : null;
    }

    /** Create the dedicated calendar so we never touch the user's primary. */
    private static function createCalendar(string $accessToken): string
    {
        $res = self::apiCallRaw($accessToken, 'POST', '/calendars', [
            'summary'     => self::CAL_NAME,
            'timeZone'    => 'Europe/Belgrade',
            'description' => self::CAL_ABOUT,
        ]);
        if (empty($res['id'])) {
            throw new RuntimeException('Calendar creation failed: ' . json_encode($res));
        }
        return $res['id'];
    }

    /**
     * Every calendar our connections made in this Google account and what is in
     * it. $currentId counts as ours even if the user renamed it. Calendars of
     * other BravoCollab users who connected the same Google account are left out.
     *
     * @return array<int,array{id:string,color:string,hidden:bool,updated:string,events:array}>
     */
    private static function ownCalendars(int $userId, string $accessToken, ?string $currentId = null): array
    {
        $stmt = Database::get()->prepare('SELECT calendar_id FROM google_calendar_accounts WHERE user_id <> :uid');
        $stmt->execute(['uid' => $userId]);
        $taken = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $out = [];
        $page = null;
        do {
            $res = self::apiCallRaw($accessToken, 'GET', '/users/me/calendarList?' . http_build_query(
                ['minAccessRole' => 'owner', 'maxResults' => 250, 'showHidden' => 'true'] + ($page ? ['pageToken' => $page] : [])
            ));
            foreach ($res['items'] ?? [] as $c) {
                $ours = $c['id'] === $currentId
                    || (($c['summary'] ?? '') === self::CAL_NAME && ($c['description'] ?? '') === self::CAL_ABOUT);
                if (!$ours || !empty($c['deleted']) || in_array($c['id'], $taken, true)) continue;
                try {
                    $content = self::readCalendar($accessToken, $c['id']);
                } catch (RuntimeException $e) {
                    // Looks like ours, but BravoCollab didn't make it.
                    if (in_array($e->getCode(), [403, 404, 410], true)) continue;
                    throw $e;
                }
                $out[] = ['id' => $c['id'], 'color' => $c['backgroundColor'] ?? '', 'hidden' => !empty($c['hidden'])] + $content;
            }
            $page = $res['nextPageToken'] ?? null;
        } while ($page);
        return $out;
    }

    /** @return array{updated:string,events:array} */
    private static function readCalendar(string $accessToken, string $calendarId): array
    {
        $events = [];
        $page = null;
        do {
            $res = self::apiCallRaw($accessToken, 'GET', '/calendars/' . rawurlencode($calendarId) . '/events?' . http_build_query([
                'maxResults' => 2500,
                'fields'     => 'updated,nextPageToken,items(id,summary,description,start,source,extendedProperties)',
            ] + ($page ? ['pageToken' => $page] : [])));
            $events = array_merge($events, $res['items'] ?? []);
            $page = $res['nextPageToken'] ?? null;
        } while ($page);
        return ['updated' => $res['updated'] ?? '', 'events' => $events];
    }

    /**
     * Which card, task or checklist item an event was made for; null if it
     * isn't one of ours (the user added it by hand). Newer events say so
     * themselves, older ones are recognised by their link and title. An item's
     * id is 0 when no item with that text is left on the card.
     *
     * @return array{type:string,id:int,key:string}|null
     */
    private static function eventEntity(array $event): ?array
    {
        $tag = $event['extendedProperties']['private']['bravocollab'] ?? '';
        if (preg_match('/^(card|task|item):(\d+)$/D', $tag, $m)) {
            return ['type' => $m[1], 'id' => (int) $m[2], 'key' => $tag];
        }
        $link = $event['source']['url'] ?? '';
        if ($link === '' && preg_match('/Open in BravoCollab: (\S+)/', $event['description'] ?? '', $m)) $link = $m[1];
        $base = rtrim(self::config()['base_url'], '/') . '/index.php?page=board&';
        if (strpos($link, $base) !== 0 || !preg_match('/&card=(\d+)(?:&task=(\d+))?$/D', $link, $m)) return null;

        $cardId = (int) $m[1];
        $taskId = (int) ($m[2] ?? 0);
        $title  = $event['summary'] ?? '';
        if (strpos($title, '☑ ') !== 0) {
            [$type, $id] = $taskId ? ['task', $taskId] : ['card', $cardId];
            return ['type' => $type, 'id' => $id, 'key' => "{$type}:{$id}"];
        }
        $stmt = Database::get()->prepare(
            'SELECT ci.id FROM checklist_items ci JOIN checklists ch ON ch.id = ci.checklist_id
             WHERE ch.card_id = :c AND COALESCE(ch.task_id, 0) = :t AND ci.content = :x ORDER BY ci.id LIMIT 1'
        );
        $stmt->execute(['c' => $cardId, 't' => $taskId, 'x' => mb_substr($title, 2)]);
        $id = (int) $stmt->fetchColumn();
        return ['type' => 'item', 'id' => $id, 'key' => $id ? "item:{$id}" : "{$link} {$title}"];
    }

    /**
     * Rebuild the links between our cards/tasks and the events of the calendar
     * now in use. The next sync then updates those events instead of adding
     * them again. Events we can't place stay as they are.
     */
    private static function linkEvents(int $userId, array $events): void
    {
        $db = Database::get();
        $db->prepare('DELETE FROM google_calendar_events WHERE user_id = :uid')->execute(['uid' => $userId]);
        $insert = $db->prepare(
            'INSERT IGNORE INTO google_calendar_events (user_id, entity_type, entity_id, google_event_id)
             VALUES (:uid, :et, :eid, :geid)'
        );
        foreach ($events as $event) {
            $entity = self::eventEntity($event);
            if (!$entity || !$entity['id']) continue;
            $insert->execute(['uid' => $userId, 'et' => $entity['type'], 'eid' => $entity['id'], 'geid' => $event['id']]);
        }
    }

    /**
     * The user's BravoCollab calendars for the settings page, the one in use
     * first. can_list is false when the user hasn't let us see the list;
     * missing is true when the calendar in use was deleted in Google.
     *
     * @return array{calendars:array,can_list:bool,missing:bool}
     */
    public static function calendars(int $userId): array
    {
        $token   = self::validAccessToken($userId);
        $current = self::getAccount($userId)['calendar_id'];
        try {
            $list = self::ownCalendars($userId, $token, $current);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 403 || stripos($e->getMessage(), 'insufficient') === false) throw $e;
            return ['calendars' => [], 'can_list' => false, 'missing' => !self::isUsable($token, $current)];
        }
        usort($list, static fn($a, $b) => [$b['id'] === $current, $b['updated']] <=> [$a['id'] === $current, $a['updated']]);

        $inUse = [];
        $out = [];
        foreach ($list as $cal) {
            $only = [];
            foreach ($cal['events'] as $event) {
                $key = self::eventEntity($event)['key'] ?? null;
                if ($cal['id'] === $current) {
                    if ($key !== null) $inUse[$key] = true;
                } elseif ($key === null || !isset($inUse[$key])) {
                    $only[] = ['title' => $event['summary'] ?? '(no title)', 'date' => substr($event['start']['dateTime'] ?? $event['start']['date'] ?? '', 0, 10)];
                }
            }
            $out[] = [
                'id'        => $cal['id'],
                'color'     => $cal['color'],
                'in_use'    => $cal['id'] === $current,
                'hidden'    => $cal['hidden'],
                'updated'   => $cal['updated'],
                'events'    => count($cal['events']),
                'only_here' => $only,
                'url'       => 'https://calendar.google.com/calendar/r/settings/calendar/' . rtrim(base64_encode($cal['id']), '='),
            ];
        }
        return ['calendars' => $out, 'can_list' => true, 'missing' => !in_array(true, array_column($out, 'in_use'), true)];
    }

    /**
     * Go on in another of the user's BravoCollab calendars. The one used until
     * now stays in Google as it is.
     */
    public static function useCalendar(int $userId, string $calendarId): array
    {
        $token = self::validAccessToken($userId);
        return self::locked($userId, static function () use ($userId, $token, $calendarId) {
            $current = self::getAccount($userId)['calendar_id'];
            if ($calendarId !== $current) {
                $found = array_values(array_filter(self::ownCalendars($userId, $token), static fn($c) => $c['id'] === $calendarId));
                if (!$found) throw new RuntimeException('That calendar is no longer in your Google account');
                Database::get()->prepare('UPDATE google_calendar_accounts SET calendar_id = :c WHERE user_id = :uid')
                    ->execute(['c' => $calendarId, 'uid' => $userId]);
                self::linkEvents($userId, $found[0]['events']);
            }
            return self::syncUser($userId);
        });
    }

    /**
     * One sync per user at a time: two at once (cron and "Sync now") would both
     * miss an event and add it twice. Calls may be nested.
     */
    private static function locked(int $userId, callable $work, int $waitSec = 60)
    {
        $db   = Database::get();
        $lock = 'bc_gcal_' . $userId;
        $stmt = $db->prepare('SELECT GET_LOCK(:l, :s)');
        $stmt->execute(['l' => $lock, 's' => $waitSec]);
        if ((int) $stmt->fetchColumn() !== 1) throw new RuntimeException('Another calendar sync is still running, try again in a minute');
        try {
            return $work();
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(:l)')->execute(['l' => $lock]);
        }
    }

    /**
     * Disconnect: revoke at Google, delete the calendar (which removes all
     * events server-side), drop our local rows.
     *
     * Returns false when the calendar had to stay in the user's Google account
     * (an expired connection can't delete it).
     */
    public static function disconnect(int $userId): bool
    {
        self::ensureSchema();
        $account = self::getAccount($userId);
        if (!$account) return true;

        $calendarRemoved = true;

        // Try to delete the calendar (Google removes all events with it).
        try {
            $token = self::validAccessToken($userId);
            self::apiCallRaw(
                $token,
                'DELETE',
                '/calendars/' . rawurlencode($account['calendar_id'])
            );
        } catch (Throwable $e) {
            // Best-effort — keep going so local cleanup still happens.
            // 404/410: the user had already deleted the calendar.
            $calendarRemoved = in_array($e->getCode(), [404, 410], true);
        }

        // Revoke the token so the user sees the app removed in their Google
        // account permissions.
        try {
            self::http('POST', self::REVOKE_URL, ['token' => $account['refresh_token']], false);
        } catch (Throwable $e) { /* best-effort */ }

        $db = Database::get();
        if (!$calendarRemoved) {
            $db->prepare('REPLACE INTO google_calendar_left (user_id, calendar_id) VALUES (:uid, :cid)')
               ->execute(['uid' => $userId, 'cid' => $account['calendar_id']]);
        }
        $db->prepare('DELETE FROM google_calendar_events WHERE user_id = :uid')
           ->execute(['uid' => $userId]);
        $db->prepare('DELETE FROM google_calendar_accounts WHERE user_id = :uid')
           ->execute(['uid' => $userId]);
        return $calendarRemoved;
    }

    /**
     * Reconcile a single user's Google calendar against the current set of
     * assigned cards and items with due dates. Idempotent.
     */
    public static function syncUser(int $userId): array
    {
        self::ensureSchema();
        return self::locked($userId, static fn() => self::syncUserNow($userId));
    }

    private static function syncUserNow(int $userId): array
    {
        $account = self::getAccount($userId);
        if (!$account) return ['skipped' => 'not connected'];
        if (!empty($account['expired_at'])) return ['skipped' => 'expired'];

        $token = self::validAccessToken($userId);
        $calendarId = $account['calendar_id'];

        // Desired events (what SHOULD be in the calendar).
        $desired = self::desiredEntities($userId);

        // Existing mapped events.
        $existingStmt = Database::get()->prepare(
            'SELECT * FROM google_calendar_events WHERE user_id = :uid'
        );
        $existingStmt->execute(['uid' => $userId]);
        $existing = [];
        foreach ($existingStmt->fetchAll() as $row) {
            $key = $row['entity_type'] . ':' . (int) $row['entity_id'];
            $existing[$key] = $row;
        }

        $created = 0; $updated = 0; $deleted = 0; $unchanged = 0; $failed = 0;
        $errors = []; // first few failure messages, surfaced in the cron log

        // Push: create or update. Each entity is isolated — one event Google
        // rejects must not abort the run, or everything after it in the list
        // (tasks come last) would never sync.
        foreach ($desired as $entity) {
            $key = $entity['entity_type'] . ':' . $entity['entity_id'];
            try {
                $outcome = self::upsertEvent($token, $calendarId, $userId, $entity, $existing[$key] ?? null);
                if ($outcome === 'created')       $created++;
                elseif ($outcome === 'updated')   $updated++;
                elseif ($outcome === 'unchanged') $unchanged++;
            } catch (Throwable $e) {
                $failed++;
                if (count($errors) < 5) $errors[] = "{$key}: " . $e->getMessage();
                error_log("Google sync {$key} failed for user {$userId}: " . $e->getMessage());
            }
            unset($existing[$key]);
        }

        // Anything left in $existing is no longer desired — delete.
        foreach ($existing as $row) {
            try {
                self::apiCallRaw(
                    $token,
                    'DELETE',
                    '/calendars/' . rawurlencode($calendarId) . '/events/' . rawurlencode($row['google_event_id'])
                );
            } catch (Throwable $e) { /* probably already deleted on Google side */ }
            Database::get()->prepare('DELETE FROM google_calendar_events WHERE id = :id')
               ->execute(['id' => $row['id']]);
            $deleted++;
        }

        return compact('created', 'updated', 'deleted', 'unchanged', 'failed', 'errors');
    }

    /**
     * Real-time sync entry point. Reconciles a single card across every
     * user who currently holds, or recently held, an event for it. Called
     * from the card controllers right after the data mutation. Idempotent
     * and per-user-isolated — one user's failure can't break another's
     * sync.
     */
    public static function syncCardForAll(int $cardId): void
    {
        self::ensureSchema();
        $stmt = Database::get()->prepare(
            'SELECT DISTINCT u.user_id FROM (
                SELECT ca.user_id FROM card_assignments ca WHERE ca.card_id = :cid_a
                UNION
                SELECT b.created_by AS user_id
                FROM cards c
                JOIN lists l ON c.list_id = l.id
                JOIN boards b ON b.id = l.board_id
                WHERE c.id = :cid_b AND b.is_personal = 1
                UNION
                -- Coordinator (only if they opted in via user_preferences).
                SELECT c.coordinator_id AS user_id
                FROM cards c
                LEFT JOIN user_preferences up ON up.user_id = c.coordinator_id
                WHERE c.id = :cid_co
                  AND c.coordinator_id IS NOT NULL
                  AND COALESCE(up.notify_coordinator_cards, 0) = 1
                UNION
                SELECT user_id FROM google_calendar_events
                WHERE entity_type = "card" AND entity_id = :cid_e
             ) u
             JOIN google_calendar_accounts gca ON gca.user_id = u.user_id'
        );
        $stmt->execute([
            'cid_a' => $cardId, 'cid_b' => $cardId,
            'cid_co' => $cardId, 'cid_e' => $cardId,
        ]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            try {
                self::syncEntityForUser((int) $uid, 'card', $cardId);
            } catch (Throwable $e) {
                error_log("Google sync card {$cardId} failed for user {$uid}: " . $e->getMessage());
            }
        }
    }

    /** Same shape as syncCardForAll but for a single checklist item. */
    public static function syncItemForAll(int $itemId): void
    {
        self::ensureSchema();
        $stmt = Database::get()->prepare(
            'SELECT DISTINCT u.user_id FROM (
                SELECT ci.assigned_to AS user_id
                FROM checklist_items ci
                WHERE ci.id = :iid_a AND ci.assigned_to IS NOT NULL
                UNION
                SELECT b.created_by AS user_id
                FROM checklist_items ci
                JOIN checklists ch ON ci.checklist_id = ch.id
                JOIN cards c ON ch.card_id = c.id
                JOIN lists l ON c.list_id = l.id
                JOIN boards b ON b.id = l.board_id
                WHERE ci.id = :iid_b AND b.is_personal = 1
                UNION
                SELECT user_id FROM google_calendar_events
                WHERE entity_type = "item" AND entity_id = :iid_e
             ) u
             JOIN google_calendar_accounts gca ON gca.user_id = u.user_id'
        );
        $stmt->execute(['iid_a' => $itemId, 'iid_b' => $itemId, 'iid_e' => $itemId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            try {
                self::syncEntityForUser((int) $uid, 'item', $itemId);
            } catch (Throwable $e) {
                error_log("Google sync item {$itemId} failed for user {$uid}: " . $e->getMessage());
            }
        }
    }

    /**
     * Same shape as syncCardForAll but for a single task / sub-task. Tasks
     * can carry several assignees (unlike checklist items), so the assignee
     * arm reads task_assignments rather than a single column.
     *
     * Safe to call after the task row is gone (delete flow) — the
     * google_calendar_events arm still resolves the users that hold a stale
     * event, and desiredEntityFor() then returns null so the event is removed.
     */
    public static function syncTaskForAll(int $taskId): void
    {
        self::ensureSchema();
        $stmt = Database::get()->prepare(
            'SELECT DISTINCT u.user_id FROM (
                SELECT ta.user_id FROM task_assignments ta WHERE ta.task_id = :tid_a
                UNION
                SELECT b.created_by AS user_id
                FROM tasks t
                JOIN cards c ON t.card_id = c.id
                JOIN lists l ON c.list_id = l.id
                JOIN boards b ON b.id = l.board_id
                WHERE t.id = :tid_b AND b.is_personal = 1
                UNION
                SELECT user_id FROM google_calendar_events
                WHERE entity_type = "task" AND entity_id = :tid_e
             ) u
             JOIN google_calendar_accounts gca ON gca.user_id = u.user_id'
        );
        $stmt->execute(['tid_a' => $taskId, 'tid_b' => $taskId, 'tid_e' => $taskId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            try {
                self::syncEntityForUser((int) $uid, 'task', $taskId);
            } catch (Throwable $e) {
                error_log("Google sync task {$taskId} failed for user {$uid}: " . $e->getMessage());
            }
        }
    }

    /**
     * Reconcile a single entity for a single user. Used by both the cron
     * pass (via syncUser) and the real-time hooks (via syncCardForAll /
     * syncItemForAll). Decides between create / patch / delete / no-op
     * based on the desired state vs. the existing event mapping.
     */
    public static function syncEntityForUser(int $userId, string $entityType, int $entityId): void
    {
        $account = self::getAccount($userId);
        if (!$account || !empty($account['expired_at'])) return;
        self::locked($userId, static fn() => self::syncEntityNow($userId, $entityType, $entityId), 20);
    }

    private static function syncEntityNow(int $userId, string $entityType, int $entityId): void
    {
        $account = self::getAccount($userId);
        if (!$account || !empty($account['expired_at'])) return;

        $token = self::validAccessToken($userId);
        $calendarId = $account['calendar_id'];

        $desired = self::desiredEntityFor($userId, $entityType, $entityId);

        $stmt = Database::get()->prepare(
            'SELECT * FROM google_calendar_events
             WHERE user_id = :uid AND entity_type = :et AND entity_id = :eid LIMIT 1'
        );
        $stmt->execute(['uid' => $userId, 'et' => $entityType, 'eid' => $entityId]);
        $existing = $stmt->fetch();

        if ($desired === null) {
            // Should NOT be in calendar — delete event if mapped.
            if ($existing) {
                try {
                    self::apiCallRaw(
                        $token, 'DELETE',
                        '/calendars/' . rawurlencode($calendarId)
                            . '/events/' . rawurlencode($existing['google_event_id'])
                    );
                } catch (Throwable $e) { /* probably already gone */ }
                Database::get()->prepare('DELETE FROM google_calendar_events WHERE id = :id')
                   ->execute(['id' => $existing['id']]);
            }
            return;
        }

        self::upsertEvent($token, $calendarId, $userId, $desired, $existing ?: null);
    }

    /**
     * Create or patch the Google event for one desired entity and keep the
     * mapping row in step. Shared by syncUser (cron / "Sync now") and
     * syncEntityForUser (real-time hooks).
     *
     * A PATCH answered with 404/410 means Google no longer has the event —
     * the user deleted it, or Google purged one we'd marked cancelled. Left
     * alone, that entity would fail on every run forever, so drop the stale
     * mapping and create a fresh event instead.
     *
     * @return string 'created' | 'updated' | 'unchanged' | 'skipped'
     */
    private static function upsertEvent(string $token, string $calendarId, int $userId, array $entity, ?array $existing): string
    {
        $db   = Database::get();
        $hash = self::hashEntity($entity);
        $body = self::entityToEventBody($entity);
        $eventsPath = '/calendars/' . rawurlencode($calendarId) . '/events';

        if ($existing) {
            if ($existing['payload_hash'] === $hash) return 'unchanged';
            try {
                $res = self::apiCallRaw(
                    $token, 'PATCH',
                    $eventsPath . '/' . rawurlencode($existing['google_event_id']),
                    $body
                );
                if (empty($res['id'])) return 'skipped';
                $db->prepare(
                    'UPDATE google_calendar_events SET payload_hash = :hash WHERE id = :id'
                )->execute(['hash' => $hash, 'id' => $existing['id']]);
                return 'updated';
            } catch (RuntimeException $e) {
                if (!in_array($e->getCode(), [404, 410], true)) throw $e;
                $db->prepare('DELETE FROM google_calendar_events WHERE id = :id')
                   ->execute(['id' => $existing['id']]);
            }
        }

        $res = self::apiCallRaw($token, 'POST', $eventsPath, $body);
        if (empty($res['id'])) return 'skipped';
        $db->prepare(
            'INSERT INTO google_calendar_events
             (user_id, entity_type, entity_id, google_event_id, payload_hash)
             VALUES (:uid, :et, :eid, :geid, :hash)'
        )->execute([
            'uid' => $userId, 'et' => $entity['entity_type'], 'eid' => $entity['entity_id'],
            'geid' => $res['id'], 'hash' => $hash,
        ]);
        return 'created';
    }

    /**
     * Returns the desired-state row for a single (user, entity) pair, or
     * null if the entity should NOT be in the user's calendar (no due_date,
     * archived, unassigned, etc.).
     */
    private static function desiredEntityFor(int $userId, string $type, int $entityId): ?array
    {
        $db = Database::get();

        if ($type === 'card') {
            $stmt = $db->prepare(
                "SELECT c.id, c.title, c.description, c.due_date,
                        c.due_complete, c.is_archived, l.board_id, b.title AS board_title
                 FROM cards c
                 JOIN lists l ON c.list_id = l.id
                 JOIN boards b ON b.id = l.board_id
                 LEFT JOIN card_assignments ca ON ca.card_id = c.id AND ca.user_id = :uid_a
                 LEFT JOIN user_preferences up ON up.user_id = :uid_pref
                 WHERE c.id = :cid
                   AND c.due_date IS NOT NULL
                   AND c.is_archived = 0
                   AND b.is_archived = 0
                   AND (ca.user_id = :uid_a2
                        OR (b.is_personal = 1 AND b.created_by = :uid_p)
                        OR (c.coordinator_id = :uid_co
                            AND COALESCE(up.notify_coordinator_cards, 0) = 1))
                 LIMIT 1"
            );
            $stmt->execute([
                'cid' => $entityId, 'uid_a' => $userId,
                'uid_a2' => $userId, 'uid_p' => $userId,
                'uid_co' => $userId, 'uid_pref' => $userId,
            ]);
            $r = $stmt->fetch();
            if (!$r) return null;
            return [
                'entity_type' => 'card',
                'entity_id'   => (int) $r['id'],
                'title'       => $r['title'],
                'description' => $r['description'] ?? '',
                'due_date'    => $r['due_date'],
                'completed'   => (int) $r['due_complete'] === 1,
                'board_id'    => (int) $r['board_id'],
                'board_title' => $r['board_title'],
                'card_id'     => (int) $r['id'],
            ];
        }

        if ($type === 'task') {
            $stmt = $db->prepare(
                "SELECT t.id, t.title, t.description, t.due_date, t.is_complete,
                        t.card_id, c.title AS card_title,
                        l.board_id, b.title AS board_title
                 FROM tasks t
                 JOIN cards c ON t.card_id = c.id
                 JOIN lists l ON c.list_id = l.id
                 JOIN boards b ON b.id = l.board_id
                 LEFT JOIN task_assignments ta ON ta.task_id = t.id AND ta.user_id = :uid_a
                 WHERE t.id = :tid
                   AND t.due_date IS NOT NULL
                   AND c.is_archived = 0
                   AND b.is_archived = 0
                   AND (ta.user_id = :uid_a2
                        OR (b.is_personal = 1 AND b.created_by = :uid_p))
                 LIMIT 1"
            );
            $stmt->execute([
                'tid' => $entityId, 'uid_a' => $userId,
                'uid_a2' => $userId, 'uid_p' => $userId,
            ]);
            $r = $stmt->fetch();
            if (!$r) return null;
            return [
                'entity_type' => 'task',
                'entity_id'   => (int) $r['id'],
                'title'       => $r['title'],
                'description' => $r['description'] ?? '',
                'due_date'    => $r['due_date'],
                'completed'   => (int) $r['is_complete'] === 1,
                'board_id'    => (int) $r['board_id'],
                'board_title' => $r['board_title'],
                'card_id'     => (int) $r['card_id'],
                'card_title'  => $r['card_title'],
            ];
        }

        // item
        $stmt = $db->prepare(
            "SELECT ci.id, ci.content, ci.due_date, ci.is_checked,
                    ch.card_id, ch.task_id, c.title AS card_title,
                    l.board_id, b.title AS board_title
             FROM checklist_items ci
             JOIN checklists ch ON ci.checklist_id = ch.id
             JOIN cards c ON ch.card_id = c.id
             JOIN lists l ON c.list_id = l.id
             JOIN boards b ON b.id = l.board_id
             WHERE ci.id = :iid
               AND ci.due_date IS NOT NULL
               AND c.is_archived = 0
               AND b.is_archived = 0
               AND (ci.assigned_to = :uid_a
                    OR (b.is_personal = 1 AND b.created_by = :uid_p))
             LIMIT 1"
        );
        $stmt->execute(['iid' => $entityId, 'uid_a' => $userId, 'uid_p' => $userId]);
        $r = $stmt->fetch();
        if (!$r) return null;
        return [
            'entity_type' => 'item',
            'entity_id'   => (int) $r['id'],
            'task_id'     => (int) $r['task_id'],
            'title'       => $r['content'],
            'description' => '',
            'due_date'    => $r['due_date'],
            'completed'   => (int) $r['is_checked'] === 1,
            'board_id'    => (int) $r['board_id'],
            'board_title' => $r['board_title'],
            'card_id'     => (int) $r['card_id'],
            'card_title'  => $r['card_title'],
        ];
    }

    /**
     * Desired set of (entity_type, entity_id, due_date, completed, …) for
     * the user. Same filters as the daily digest plus personal-board cards.
     */
    private static function desiredEntities(int $userId): array
    {
        $db = Database::get();
        $out = [];

        // Cards: assigned OR personal-board OR coordinator-with-opt-in,
        // with a due_date. Archived cards drop out; completed cards stay
        // but get STATUS=cancelled.
        $cardStmt = $db->prepare(
            "SELECT DISTINCT c.id, c.title, c.description, c.due_date,
                    c.due_complete, c.is_archived, l.board_id, b.title AS board_title
             FROM cards c
             JOIN lists l ON c.list_id = l.id
             JOIN boards b ON b.id = l.board_id
             LEFT JOIN card_assignments ca ON ca.card_id = c.id AND ca.user_id = :uid_a
             LEFT JOIN user_preferences up ON up.user_id = :uid_pref
             WHERE c.due_date IS NOT NULL
               AND c.is_archived = 0
               AND b.is_archived = 0
               AND (ca.user_id = :uid_a2
                    OR (b.is_personal = 1 AND b.created_by = :uid_p)
                    OR (c.coordinator_id = :uid_co
                        AND COALESCE(up.notify_coordinator_cards, 0) = 1))"
        );
        $cardStmt->execute([
            'uid_a' => $userId, 'uid_a2' => $userId, 'uid_p' => $userId,
            'uid_co' => $userId, 'uid_pref' => $userId,
        ]);
        foreach ($cardStmt->fetchAll() as $r) {
            $out[] = [
                'entity_type'  => 'card',
                'entity_id'    => (int) $r['id'],
                'title'        => $r['title'],
                'description'  => $r['description'] ?? '',
                'due_date'     => $r['due_date'],
                'completed'    => (int) $r['due_complete'] === 1,
                'board_id'     => (int) $r['board_id'],
                'board_title'  => $r['board_title'],
                'card_id'      => (int) $r['id'],
            ];
        }

        // Checklist items: assigned to user (or sitting on personal board).
        $itemStmt = $db->prepare(
            "SELECT DISTINCT ci.id, ci.content, ci.due_date, ci.is_checked,
                    ch.card_id, ch.task_id, c.title AS card_title, c.is_archived AS card_archived,
                    l.board_id, b.title AS board_title
             FROM checklist_items ci
             JOIN checklists ch ON ci.checklist_id = ch.id
             JOIN cards c ON ch.card_id = c.id
             JOIN lists l ON c.list_id = l.id
             JOIN boards b ON b.id = l.board_id
             WHERE ci.due_date IS NOT NULL
               AND c.is_archived = 0
               AND b.is_archived = 0
               AND (ci.assigned_to = :uid_a
                    OR (b.is_personal = 1 AND b.created_by = :uid_p))"
        );
        $itemStmt->execute(['uid_a' => $userId, 'uid_p' => $userId]);
        foreach ($itemStmt->fetchAll() as $r) {
            $out[] = [
                'entity_type'  => 'item',
                'entity_id'    => (int) $r['id'],
                'task_id'      => (int) $r['task_id'],
                'title'        => $r['content'],
                'description'  => '',
                'due_date'     => $r['due_date'],
                'completed'    => (int) $r['is_checked'] === 1,
                'board_id'     => (int) $r['board_id'],
                'board_title'  => $r['board_title'],
                'card_id'      => (int) $r['card_id'],
                'card_title'   => $r['card_title'],
            ];
        }

        // Tasks / sub-tasks: assigned to user (or sitting on personal board).
        // Tasks allow multiple assignees, hence the join on task_assignments.
        $taskStmt = $db->prepare(
            "SELECT DISTINCT t.id, t.title, t.description, t.due_date, t.is_complete,
                    t.card_id, c.title AS card_title,
                    l.board_id, b.title AS board_title
             FROM tasks t
             JOIN cards c ON t.card_id = c.id
             JOIN lists l ON c.list_id = l.id
             JOIN boards b ON b.id = l.board_id
             LEFT JOIN task_assignments ta ON ta.task_id = t.id AND ta.user_id = :uid_a
             WHERE t.due_date IS NOT NULL
               AND c.is_archived = 0
               AND b.is_archived = 0
               AND (ta.user_id = :uid_a2
                    OR (b.is_personal = 1 AND b.created_by = :uid_p))"
        );
        $taskStmt->execute(['uid_a' => $userId, 'uid_a2' => $userId, 'uid_p' => $userId]);
        foreach ($taskStmt->fetchAll() as $r) {
            $out[] = [
                'entity_type'  => 'task',
                'entity_id'    => (int) $r['id'],
                'title'        => $r['title'],
                'description'  => $r['description'] ?? '',
                'due_date'     => $r['due_date'],
                'completed'    => (int) $r['is_complete'] === 1,
                'board_id'     => (int) $r['board_id'],
                'board_title'  => $r['board_title'],
                'card_id'      => (int) $r['card_id'],
                'card_title'   => $r['card_title'],
            ];
        }

        return $out;
    }

    private static function entityToEventBody(array $entity): array
    {
        $config  = self::config();
        $baseUrl = rtrim($config['base_url'], '/');
        $cardUrl = $baseUrl . '/index.php?page=board&id=' . (int) $entity['board_id']
                 . '&card=' . (int) $entity['card_id'];
        // Tasks (and items on a task's checklist) deep-link to the task page.
        $taskId = $entity['entity_type'] === 'task' ? $entity['entity_id'] : ($entity['task_id'] ?? 0);
        if ($taskId) {
            $cardUrl .= '&task=' . (int) $taskId;
        }

        // If the stored due_date carries a non-midnight time component
        // (cards do — the picker defaults to 17:00 and the user can pick
        // any time), render it as a 1-hour timed event in the app's local
        // timezone. Date-only values (checklist items, schema column DATE)
        // and midnight-stamped datetimes fall back to all-day events.
        $tz       = 'Europe/Belgrade';
        $dueRaw   = (string) $entity['due_date'];
        $hasClock = strlen($dueRaw) > 10 && substr($dueRaw, 11, 8) !== '00:00:00';

        if ($hasClock) {
            try {
                $start = new DateTime($dueRaw, new DateTimeZone($tz));
                $end   = (clone $start)->modify('+1 hour');
                $startSpec = ['dateTime' => $start->format('Y-m-d\TH:i:s'), 'timeZone' => $tz];
                $endSpec   = ['dateTime' => $end->format('Y-m-d\TH:i:s'),   'timeZone' => $tz];
            } catch (Throwable $e) {
                // Malformed string — degrade to all-day so the sync doesn't
                // crash on one bad row.
                $hasClock = false;
            }
        }
        if (!$hasClock) {
            $startDate = substr($dueRaw, 0, 10);
            $startSpec = ['date' => $startDate];
            $endSpec   = ['date' => (new DateTime($startDate))->modify('+1 day')->format('Y-m-d')];
        }

        $title = $entity['title'];
        if ($entity['entity_type'] === 'item') {
            $title = '☑ ' . $title; // distinguishes checklist items from cards
        } elseif ($entity['entity_type'] === 'task') {
            $title = '▣ ' . $title; // and tasks from both
        }

        $description = '';
        if ($entity['entity_type'] === 'item') {
            $description .= "Checklist item on card: " . ($entity['card_title'] ?? '') . "\n";
        } elseif ($entity['entity_type'] === 'task') {
            $description .= "Task on card: " . ($entity['card_title'] ?? '') . "\n";
        }
        $description .= "Board: " . $entity['board_title'] . "\n\n";
        if (!empty($entity['description'])) {
            $description .= $entity['description'] . "\n\n";
        }
        $description .= 'Open in BravoCollab: ' . $cardUrl;

        return [
            'summary'     => $title,
            'description' => $description,
            'start'       => $startSpec,
            'end'         => $endSpec,
            'status'      => $entity['completed'] ? 'cancelled' : 'confirmed',
            'source'      => ['title' => 'BravoCollab', 'url' => $cardUrl],
            // Lets eventEntity() recognise the event if our link to it is lost.
            'extendedProperties' => ['private' => ['bravocollab' => $entity['entity_type'] . ':' . $entity['entity_id']]],
        ];
    }

    private static function hashEntity(array $entity): string
    {
        return sha1(json_encode([
            $entity['title'], $entity['description'] ?? '',
            // Full due_date string (incl. time) — moving from 17:00 to 18:00
            // on the same day must invalidate the cached hash so we PATCH
            // the Google event with the new time.
            $entity['due_date'],
            $entity['completed'] ? 1 : 0,
            $entity['board_title'],
            $entity['card_title'] ?? null,
        ]));
    }

    /**
     * Returns a non-expired access token, refreshing via refresh_token if
     * needed and persisting the new expiry.
     */
    private static function validAccessToken(int $userId): string
    {
        $account = self::getAccount($userId);
        if (!$account) throw new RuntimeException('No Google connection for user');

        if (strtotime($account['expires_at']) > time() + 30) {
            return $account['access_token'];
        }

        $config = self::config();
        try {
            $res = self::http('POST', self::TOKEN_URL, [
                'client_id'     => $config['google_client_id'],
                'client_secret' => $config['google_client_secret'],
                'refresh_token' => $account['refresh_token'],
                'grant_type'    => 'refresh_token',
            ], false);
        } catch (RuntimeException $e) {
            if (strpos($e->getMessage(), 'invalid_grant') === false) throw $e;
            self::markExpired($userId, $account['refresh_token']);
            throw new RuntimeException('Google connection expired, the user has to reconnect');
        }

        if (empty($res['access_token'])) {
            throw new RuntimeException('Token refresh failed: ' . json_encode($res));
        }
        $expiresIn = (int) ($res['expires_in'] ?? 3600);
        $expiresAt = date('Y-m-d H:i:s', time() + $expiresIn - 60);

        Database::get()->prepare(
            'UPDATE google_calendar_accounts
             SET access_token = :at, expires_at = :exp WHERE user_id = :uid'
        )->execute(['at' => $res['access_token'], 'exp' => $expiresAt, 'uid' => $userId]);

        return $res['access_token'];
    }

    /**
     * Google answered "invalid_grant": the refresh token is dead for good
     * (revoked, or older than the 7 days an unpublished Google app gets).
     * Syncing stops until the user reconnects, which replaces the whole row.
     * Matching on the token keeps a reconnect that finished meanwhile intact.
     */
    private static function markExpired(int $userId, string $refreshToken): void
    {
        Database::get()->prepare(
            'UPDATE google_calendar_accounts SET expired_at = NOW()
             WHERE user_id = :uid AND refresh_token = :rt AND expired_at IS NULL'
        )->execute(['uid' => $userId, 'rt' => $refreshToken]);
    }

    /** Calendar API call with bearer token. */
    private static function apiCallRaw(string $accessToken, string $method, string $path, array $body = null): array
    {
        $url = self::API_BASE . $path;
        $headers = ['Authorization: Bearer ' . $accessToken];
        return self::http($method, $url, $body, true, $headers);
    }

    /**
     * Tiny cURL wrapper. $bodyAsJson=true sends JSON, false sends form
     * (for the OAuth token endpoint). $extraHeaders are appended.
     */
    private static function http(string $method, string $url, ?array $body, bool $bodyAsJson, array $extraHeaders = []): array
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

        $headers = $extraHeaders;
        if ($body !== null) {
            if ($bodyAsJson) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            } else {
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($body));
            }
        }
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $response = curl_exec($ch);
        $code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new RuntimeException("HTTP error: {$error}");
        }
        if ($code >= 400) {
            // Status as the exception code so callers can react to 404/410.
            throw new RuntimeException("HTTP {$code}: " . substr($response, 0, 500), $code);
        }

        // Some calls (DELETE, calendar deletion) return empty body on success.
        if ($response === '' || $response === null) return [];
        $decoded = json_decode($response, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function redirectUri(): string
    {
        $config = self::config();
        return rtrim($config['base_url'], '/') . '/index.php?page=google_callback';
    }

    private static function config(): array
    {
        static $config;
        if ($config === null) {
            $config = require __DIR__ . '/../config/config.php';
        }
        return $config;
    }

    /**
     * Sign user_id with the app's CSRF secret so the OAuth callback can
     * verify the round-trip wasn't tampered with cross-account. We also
     * include a short random nonce to prevent replay across requests.
     */
    private static function makeState(int $userId): string
    {
        if (session_status() === PHP_SESSION_NONE) session_start();
        $nonce = bin2hex(random_bytes(8));
        $_SESSION['google_oauth_state'] = $nonce;
        $payload = $userId . '.' . $nonce;
        $sig = hash_hmac('sha256', $payload, self::stateKey());
        return base64_encode($payload . '.' . $sig);
    }

    private static function verifyState(int $userId, string $state): bool
    {
        $raw = base64_decode($state, true);
        if ($raw === false) return false;
        $parts = explode('.', $raw);
        if (count($parts) !== 3) return false;
        [$uid, $nonce, $sig] = $parts;
        if ((int) $uid !== $userId) return false;
        $expected = hash_hmac('sha256', $uid . '.' . $nonce, self::stateKey());
        if (!hash_equals($expected, $sig)) return false;
        $sessionNonce = $_SESSION['google_oauth_state'] ?? null;
        unset($_SESSION['google_oauth_state']);
        return $sessionNonce && hash_equals($sessionNonce, $nonce);
    }

    private static function stateKey(): string
    {
        $config = self::config();
        return ($config['db_pass'] ?? '') . '|' . ($config['google_client_secret'] ?? '');
    }
}
