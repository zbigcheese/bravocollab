<?php

require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/../config/constants.php';

/** Thrown instead of emitting an error response while running in-process. */
class InternalCallException extends RuntimeException
{
}

class Controller
{
    // ------------------------------------------------------------
    // In-process calls (used by the MCP server, see core/McpTools.php)
    //
    // Lets other server code run a controller action as the current user and
    // get its result back as an array, so permissions, notifications, SSE and
    // calendar sync behave exactly as they do for a click in the web app.
    // CSRF and HTTP-method checks are skipped: the caller authenticated with
    // a bearer token, which a browser never attaches on its own.
    // ------------------------------------------------------------

    /** @var array{body:array,response:array}|null non-null while a call runs */
    private static ?array $internal = null;
    /** @var array<int,array{0:string,1:int[]}> syncs postponed to flushDeferredSyncs() */
    private static array $deferredSyncs = [];

    /**
     * @param string $method camelCase controller method
     * @param array  $body   what the web client would POST as JSON
     * @param array  $query  what the web client would send in the URL
     * @throws InternalCallException carrying the action's error + HTTP status
     */
    public static function callInternal(string $method, array $body = [], array $query = []): array
    {
        $savedGet = $_GET;
        $_GET = $query;
        self::$internal = ['body' => $body, 'response' => []];
        try {
            (new static())->$method();
            return self::$internal['response'];
        } finally {
            self::$internal = null;
            $_GET = $savedGet;
        }
    }

    /** Run Google syncs postponed by in-process calls. Call after responding. */
    public static function flushDeferredSyncs(): void
    {
        $queue = self::$deferredSyncs;
        self::$deferredSyncs = [];
        foreach ($queue as [$type, $ids]) {
            self::runGoogleSync($type, $ids);
        }
    }

    protected function requireAuth(): void
    {
        if (!Auth::isLoggedIn()) {
            $this->json(['error' => 'Authentication required'], 401);
            exit;
        }
    }

    protected function requireAdmin(): void
    {
        $this->requireAuth();
        if (!Auth::isAdmin()) {
            $this->json(['error' => 'Admin access required'], 403);
            exit;
        }
    }

    protected function requireBoardAccess(int $boardId): void
    {
        $this->requireAuth();
        $db = Database::get();

        // Personal boards override the usual "admins see everything" rule —
        // they're strictly visible to their owner, no one else (not even
        // site admins). Done as a single extra SELECT, indexed.
        $bStmt = $db->prepare('SELECT `is_personal`, `created_by` FROM `boards` WHERE `id` = :id');
        $bStmt->execute(['id' => $boardId]);
        $board = $bStmt->fetch();
        if (!$board) {
            $this->json(['error' => 'Board not found'], 404);
            exit;
        }
        if ((int) $board['is_personal'] === 1) {
            if ((int) $board['created_by'] !== Auth::userId()) {
                $this->json(['error' => 'Board access denied'], 403);
                exit;
            }
            return;
        }

        $stmt = $db->prepare(
            'SELECT 1 FROM `board_members` WHERE `board_id` = :board_id AND `user_id` = :user_id LIMIT 1'
        );
        $stmt->execute(['board_id' => $boardId, 'user_id' => Auth::userId()]);

        if (!$stmt->fetch()) {
            // Admins can access any non-personal board
            if (!Auth::isAdmin()) {
                $this->json(['error' => 'Board access denied'], 403);
                exit;
            }
        }
    }

    /**
     * Admin-level operations on a board (rename, change background, edit
     * description, manage labels, archive lists). Allowed for site admins
     * AND for the owner of a personal board (they're the de facto admin
     * of their own space).
     */
    protected function requireBoardAdmin(int $boardId): void
    {
        $this->requireAuth();
        if (Auth::isAdmin()) {
            // Still need to enforce personal-board ownership for admins:
            // a site admin is NOT allowed to administer someone else's
            // personal board. Fall through to the ownership check below.
            $db = Database::get();
            $stmt = $db->prepare('SELECT `is_personal`, `created_by` FROM `boards` WHERE `id` = :id');
            $stmt->execute(['id' => $boardId]);
            $board = $stmt->fetch();
            if (!$board) {
                $this->json(['error' => 'Board not found'], 404);
                exit;
            }
            if ((int) $board['is_personal'] === 1
                && (int) $board['created_by'] !== Auth::userId()
            ) {
                $this->json(['error' => 'Board access denied'], 403);
                exit;
            }
            return;
        }

        // Non-admin: only the owner of a personal board qualifies.
        $db = Database::get();
        $stmt = $db->prepare('SELECT `is_personal`, `created_by` FROM `boards` WHERE `id` = :id');
        $stmt->execute(['id' => $boardId]);
        $board = $stmt->fetch();
        if ($board
            && (int) $board['is_personal'] === 1
            && (int) $board['created_by'] === Auth::userId()
        ) {
            return;
        }

        $this->json(['error' => 'Admin access required'], 403);
        exit;
    }

    protected function validateCSRF(): void
    {
        if (self::$internal !== null) return;
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (empty($token) || !hash_equals(Auth::csrfToken(), $token)) {
            $this->json(['error' => 'Invalid CSRF token'], 403);
            exit;
        }
    }

    protected function json(array $data, int $status = 200): void
    {
        if (self::$internal !== null) {
            if ($status >= 400) {
                throw new InternalCallException((string) ($data['error'] ?? 'Request failed'), $status);
            }
            self::$internal['response'] = $data;
            return;
        }
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    protected function input(string $key, $default = null)
    {
        return $_POST[$key] ?? $default;
    }

    /**
     * Form fields and file of an upload. In-process callers pass a file that is
     * already on this server; a web request can never name one.
     *
     * @return array{0:array,1:?array,2:bool} [fields, file, file is already here]
     */
    protected function uploadInput(): array
    {
        if (self::$internal !== null) {
            return [self::$internal['body'], self::$internal['body']['file'] ?? null, true];
        }
        return [$_POST, $_FILES['file'] ?? null, false];
    }

    protected function getJSON(): array
    {
        if (self::$internal !== null) return self::$internal['body'];
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    protected function requirePost(): void
    {
        if (self::$internal !== null) return;
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['error' => 'POST method required'], 405);
            exit;
        }
    }

    protected function requireGet(): void
    {
        if (self::$internal !== null) return;
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            $this->json(['error' => 'GET method required'], 405);
            exit;
        }
    }

    // Event types where only the latest event per entity matters
    private static array $supersedableEvents = [
        SSE_CARD_UPDATED    => 'card_id',      // keyed by card id in payload or payload.card.id
        SSE_CARD_MOVED      => 'card_id',
        SSE_LIST_UPDATED    => 'list_id',
        SSE_LIST_REORDERED  => null,            // null = one per board (no sub-key)
        SSE_CHECKLIST_CHANGED => 'card_id',
        SSE_TASK_CHANGED    => 'card_id',
        SSE_LABEL_CHANGED   => null,
    ];

    protected function publishSSE(int $boardId, string $eventType, array $payload): void
    {
        $db = Database::get();

        // Prune older superseded events of the same type/entity
        if (isset(self::$supersedableEvents[$eventType])) {
            $entityKey = self::$supersedableEvents[$eventType];

            if ($entityKey === null) {
                // One per board — delete all older events of this type for this board
                $db->prepare(
                    'DELETE FROM `sse_events` WHERE `board_id` = :board_id AND `event_type` = :event_type'
                )->execute(['board_id' => $boardId, 'event_type' => $eventType]);
            } else {
                // Per-entity — extract entity ID from payload
                $entityId = $payload[$entityKey]
                    ?? $payload['card']['id']
                    ?? $payload['list']['id']
                    ?? null;

                if ($entityId !== null) {
                    // JSON paths are safe literals (from $supersedableEvents, not user input)
                    $eKey = addslashes($entityKey);
                    $db->prepare(
                        "DELETE FROM `sse_events`
                         WHERE `board_id` = :board_id
                           AND `event_type` = :event_type
                           AND (JSON_UNQUOTE(JSON_EXTRACT(`payload`, '\$.{$eKey}')) = :eid1
                             OR JSON_UNQUOTE(JSON_EXTRACT(`payload`, '\$.card.id')) = :eid2
                             OR JSON_UNQUOTE(JSON_EXTRACT(`payload`, '\$.list.id')) = :eid3)"
                    )->execute([
                        'board_id'   => $boardId,
                        'event_type' => $eventType,
                        'eid1'       => (string) $entityId,
                        'eid2'       => (string) $entityId,
                        'eid3'       => (string) $entityId,
                    ]);
                }
            }
        }

        $db->prepare(
            'INSERT INTO `sse_events` (`board_id`, `event_type`, `payload`) VALUES (:board_id, :event_type, :payload)'
        )->execute([
            'board_id'   => $boardId,
            'event_type' => $eventType,
            'payload'    => json_encode($payload),
        ]);

        // Inline cleanup (1% of publishes) so sse_events stays bounded even if cron isn't running.
        // Safe because fresh SSE connects skip history (sse.php uses MAX(id) as starting point).
        if (mt_rand(1, 100) === 1) {
            $db->prepare(
                'DELETE FROM `sse_events` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 10 MINUTE)'
            )->execute();
        }
    }

    protected function createNotification(int $userId, string $type, array $data): void
    {
        // Don't notify the actor
        if ($userId === Auth::userId()) {
            return;
        }
        $db = Database::get();
        $stmt = $db->prepare(
            'INSERT INTO `notifications` (`user_id`, `type`, `data`) VALUES (:user_id, :type, :data)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'type'    => $type,
            'data'    => json_encode($data),
        ]);

        // Web Push trigger — best-effort, isolated. The service worker
        // fetches the freshest unread notification on receive, so we don't
        // need to send an encrypted payload.
        try {
            require_once __DIR__ . '/WebPush.php';
            WebPush::sendToUser($userId);
        } catch (Throwable $e) {
            error_log('WebPush createNotification trigger failed: ' . $e->getMessage());
        }
    }

    protected function logActivity(int $boardId, ?int $cardId, string $action, ?array $detail = null): void
    {
        $db = Database::get();
        $stmt = $db->prepare(
            'INSERT INTO `activities` (`board_id`, `card_id`, `user_id`, `action`, `detail`) VALUES (:board_id, :card_id, :user_id, :action, :detail)'
        );
        $stmt->execute([
            'board_id' => $boardId,
            'card_id'  => $cardId,
            'user_id'  => Auth::userId(),
            'action'   => $action,
            'detail'   => $detail ? json_encode($detail) : null,
        ]);
    }

    /**
     * Set of user IDs subscribed to events for this card — assignees,
     * watchers, plus the coordinator IF they've opted into coordinator
     * notifications. Mirrors the recipient set used for comment notifies.
     * Caller is still responsible for filtering out the actor (createNotification
     * does that automatically).
     */
    protected function cardSubscriberIds(int $cardId): array
    {
        $stmt = Database::get()->prepare(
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
        $stmt->execute(['cid_a' => $cardId, 'cid_w' => $cardId, 'cid_c' => $cardId]);
        $ids = [];
        foreach ($stmt->fetchAll() as $row) {
            $ids[(int) $row['user_id']] = true;
        }
        return array_keys($ids);
    }

    /**
     * Helper: notify everyone subscribed to a card about a generic event
     * (completion, item-completed, etc.). Looks up the card title once and
     * deduplicates the recipient set via cardSubscriberIds.
     */
    protected function notifyCardEvent(int $cardId, int $boardId, string $type, array $extraData = []): void
    {
        $stmt = Database::get()->prepare('SELECT title FROM cards WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $cardId]);
        $row = $stmt->fetch();
        $cardTitle = $row['title'] ?? '';

        $payload = array_merge([
            'board_id'   => $boardId,
            'card_id'    => $cardId,
            'card_title' => $cardTitle,
            'actor_name' => Auth::userName(),
        ], $extraData);

        foreach ($this->cardSubscriberIds($cardId) as $uid) {
            $this->createNotification($uid, $type, $payload);
        }
    }

    /**
     * notifyCardEvent for something that happened on a task: the card's
     * subscribers plus everyone assigned to the task, each notified once. The
     * payload carries task_id so the notification opens that task directly.
     */
    protected function notifyTaskEvent(array $task, int $boardId, string $type, array $extraData = []): void
    {
        $cardId = (int) $task['card_id'];
        $payload = array_merge($this->taskNotifPayload($task, $boardId), $extraData);
        $ids = array_unique(array_merge($this->taskAssigneeIds((int) $task['id']), $this->cardSubscriberIds($cardId)));
        foreach ($ids as $uid) {
            $this->createNotification($uid, $type, $payload);
        }
    }

    /** Common notification fields for an event on a task. */
    protected function taskNotifPayload(array $task, int $boardId): array
    {
        $stmt = Database::get()->prepare('SELECT title FROM cards WHERE id = :id');
        $stmt->execute(['id' => $task['card_id']]);
        return [
            'board_id'   => $boardId,
            'card_id'    => (int) $task['card_id'],
            'card_title' => $stmt->fetchColumn() ?: '',
            'task_id'    => (int) $task['id'],
            'task_title' => $task['title'],
            'actor_name' => Auth::userName(),
        ];
    }

    /** @return int[] */
    protected function taskAssigneeIds(int $taskId): array
    {
        $stmt = Database::get()->prepare('SELECT user_id FROM task_assignments WHERE task_id = :tid');
        $stmt->execute(['tid' => $taskId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Due date of a task or checklist item was written: tell the people
     * concerned, but only if the value really changed. Setting the first date
     * is part of setting the work up, so only the assignees hear about it;
     * moving or removing an existing date also goes to the card's subscribers.
     *
     * @param int[] $assigneeIds
     */
    protected function notifyDueChange(?string $old, ?string $new, array $payload, array $assigneeIds): void
    {
        $old = self::normalizeDue($old);
        $new = self::normalizeDue($new);
        if ($old === $new) return;

        $ids = $assigneeIds;
        if ($old !== null) {
            $ids = array_merge($ids, $this->cardSubscriberIds((int) $payload['card_id']));
        }
        foreach (array_unique($ids) as $uid) {
            $this->createNotification((int) $uid, NOTIF_DUE_CHANGED, $payload + ['old_due' => $old, 'new_due' => $new]);
        }
    }

    /**
     * 'YYYY-MM-DD HH:MM:SS' or null. The DB stores that form while clients send
     * 'YYYY-MM-DDTHH:MM' or a bare date, so compare values only through this.
     */
    protected static function normalizeDue($value): ?string
    {
        if ($value === null || $value === '') return null;
        try {
            return (new DateTime($value))->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            return is_string($value) ? $value : null;
        }
    }

    protected function getBoardIdForCard(int $cardId): ?int
    {
        $db = Database::get();
        $stmt = $db->prepare(
            'SELECT l.board_id FROM `cards` c JOIN `lists` l ON c.list_id = l.id WHERE c.id = :id'
        );
        $stmt->execute(['id' => $cardId]);
        $row = $stmt->fetch();
        return $row ? (int) $row['board_id'] : null;
    }

    protected function getBoardIdForList(int $listId): ?int
    {
        $db = Database::get();
        $stmt = $db->prepare('SELECT `board_id` FROM `lists` WHERE `id` = :id');
        $stmt->execute(['id' => $listId]);
        $row = $stmt->fetch();
        return $row ? (int) $row['board_id'] : null;
    }

    protected function listTitle(int $listId): string
    {
        $stmt = Database::get()->prepare('SELECT `title` FROM `lists` WHERE `id` = :id');
        $stmt->execute(['id' => $listId]);
        return (string) $stmt->fetchColumn();
    }

    /**
     * Real-time push to Google Calendar for any user(s) connected. Run as
     * the very last step of a controller method — uses fastcgi_finish_request
     * when available so the JSON response goes back to the browser BEFORE
     * we hit Google's API. Failures are isolated and logged; they cannot
     * affect the response the client sees.
     *
     * $entityIds accepts a list so one call can reconcile a whole cascade
     * (e.g. a deleted task plus the sub-tasks the FK removed with it).
     *
     * @param int|int[] $entityIds
     */
    protected function pushGoogleSync(string $type, $entityIds): void
    {
        $ids = array_values(array_unique(array_map('intval', (array) $entityIds)));
        if (!$ids) return;

        if (self::$internal !== null) {
            self::$deferredSyncs[] = [$type, $ids];
            return;
        }

        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } else {
            // Best-effort flush for non-FPM SAPIs so the body at least starts
            // streaming to the client before we make the outbound call.
            if (function_exists('ob_get_level')) {
                while (ob_get_level() > 0) { @ob_end_flush(); }
            }
            @flush();
        }
        self::runGoogleSync($type, $ids);
    }

    /** @param int[] $ids */
    private static function runGoogleSync(string $type, array $ids): void
    {
        try {
            require_once __DIR__ . '/GoogleCalendar.php';
            foreach ($ids as $entityId) {
                if ($type === 'card') {
                    GoogleCalendar::syncCardForAll($entityId);
                } elseif ($type === 'item') {
                    GoogleCalendar::syncItemForAll($entityId);
                } elseif ($type === 'task') {
                    GoogleCalendar::syncTaskForAll($entityId);
                }
            }
        } catch (Throwable $e) {
            error_log("Google {$type} sync failed: " . $e->getMessage());
        }
    }
}
