<?php

class Board extends Model
{
    protected string $table = 'boards';

    public function getForUser(int $userId, bool $isAdmin = false): array
    {
        // Personal boards are strictly visible to their owner — even site
        // admins don't see someone else's personal board listed. Within each
        // user's view their own personal board floats to the very top
        // (is_personal DESC), then non-archived regular boards by recency.
        if ($isAdmin) {
            return $this->query(
                'SELECT b.*, u.display_name as creator_name,
                    (SELECT COUNT(*) FROM board_members bm WHERE bm.board_id = b.id) as member_count
                 FROM boards b
                 JOIN users u ON b.created_by = u.id
                 WHERE NOT (b.is_personal = 1 AND b.created_by != :user_id)
                 ORDER BY (b.is_personal = 1 AND b.created_by = :user_id_2) DESC,
                          b.is_archived ASC, b.updated_at DESC',
                ['user_id' => $userId, 'user_id_2' => $userId]
            )->fetchAll();
        }

        return $this->query(
            'SELECT b.*, u.display_name as creator_name,
                (SELECT COUNT(*) FROM board_members bm WHERE bm.board_id = b.id) as member_count
             FROM boards b
             JOIN board_members bm ON b.id = bm.board_id
             JOIN users u ON b.created_by = u.id
             WHERE bm.user_id = :user_id
             ORDER BY (b.is_personal = 1 AND b.created_by = :user_id_2) DESC,
                      b.is_archived ASC, b.updated_at DESC',
            ['user_id' => $userId, 'user_id_2' => $userId]
        )->fetchAll();
    }

    /**
     * Ensure the given user has their own personal board. Idempotent —
     * called on every authenticated page load by index.php so newly-onboarded
     * users get one without manual setup. Returns the board id.
     */
    public function ensurePersonalBoard(int $userId): int
    {
        // Self-heal: add the is_personal column on first call if a manual
        // schema migration hasn't been run yet. ALTERs are guarded by a
        // static flag (per-process) so we only attempt them once per request,
        // and the catch swallows the duplicate-column error (MySQL 1060) on
        // already-migrated databases.
        static $schemaChecked = false;
        if (!$schemaChecked) {
            $db0 = Database::get();
            try {
                $db0->exec(
                    "ALTER TABLE `boards` ADD COLUMN `is_personal` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_archived`"
                );
            } catch (PDOException $e) { /* already present — fine */ }
            try {
                $db0->exec(
                    "ALTER TABLE `boards` ADD INDEX `idx_personal` (`created_by`, `is_personal`)"
                );
            } catch (PDOException $e) { /* already present — fine */ }
            $schemaChecked = true;
        }

        $stmt = $this->query(
            'SELECT id FROM boards WHERE created_by = :uid AND is_personal = 1 LIMIT 1',
            ['uid' => $userId]
        );
        $existing = $stmt->fetch();
        if ($existing) return (int) $existing['id'];

        $boardId = $this->insert([
            'title'            => "\u{2B50} My Board",
            'description'      => '',
            'background_color' => '#519839',
            'created_by'       => $userId,
            'is_personal'      => 1,
        ]);

        $db = Database::get();

        // The user is also a board member — keeps existing access checks
        // (board_members lookups) working uniformly.
        $db->prepare(
            'INSERT INTO board_members (board_id, user_id, role) VALUES (:bid, :uid, :role)'
        )->execute(['bid' => $boardId, 'uid' => $userId, 'role' => BOARD_ROLE_OWNER]);

        // Default labels mirror what BoardController::create does for
        // regular boards, so the personal board feels equally outfitted.
        foreach (DEFAULT_LABEL_COLORS as $color) {
            $db->prepare('INSERT INTO labels (board_id, color) VALUES (:bid, :color)')
               ->execute(['bid' => $boardId, 'color' => $color]);
        }

        return $boardId;
    }

    public function getWithDetails(int $boardId): ?array
    {
        $board = $this->find($boardId);
        if (!$board) return null;

        // Get lists with cards
        $lists = $this->query(
            'SELECT * FROM lists WHERE board_id = :board_id AND is_archived = 0 ORDER BY position ASC',
            ['board_id' => $boardId]
        )->fetchAll();

        $currentUid = Auth::userId() ?: 0;
        foreach ($lists as &$list) {
            $list['cards'] = $this->query(
                'SELECT c.*,
                    GROUP_CONCAT(DISTINCT cl.label_id) as label_ids,
                    (SELECT COUNT(*) FROM card_assignments ca WHERE ca.card_id = c.id) as assignee_count,
                    (SELECT COUNT(*) FROM attachments a WHERE a.card_id = c.id) as attachment_count,
                    (SELECT COUNT(*) FROM comments cm WHERE cm.card_id = c.id) as comment_count,
                    (EXISTS(SELECT 1 FROM card_watchers cw WHERE cw.card_id = c.id AND cw.user_id = :uid)) as is_watching,
                    (SELECT CONCAT(
                        (SELECT COUNT(*) FROM checklist_items ci JOIN checklists ch ON ci.checklist_id = ch.id WHERE ch.card_id = c.id AND ch.task_id IS NULL AND ci.is_checked = 1),
                        "/",
                        (SELECT COUNT(*) FROM checklist_items ci JOIN checklists ch ON ci.checklist_id = ch.id WHERE ch.card_id = c.id AND ch.task_id IS NULL)
                    )) as checklist_progress
                 FROM cards c
                 LEFT JOIN card_labels cl ON c.id = cl.card_id
                 WHERE c.list_id = :list_id
                 GROUP BY c.id
                 ORDER BY c.position ASC',
                ['list_id' => $list['id'], 'uid' => $currentUid]
            )->fetchAll();

            // Get assignees for each card
            foreach ($list['cards'] as &$card) {
                $card['assignees'] = $this->query(
                    'SELECT u.id, u.display_name FROM card_assignments ca
                     JOIN users u ON ca.user_id = u.id
                     WHERE ca.card_id = :card_id',
                    ['card_id' => $card['id']]
                )->fetchAll();

                $card['coordinator'] = null;
                if (!empty($card['coordinator_id'])) {
                    $card['coordinator'] = $this->query(
                        'SELECT id, display_name FROM users WHERE id = :id',
                        ['id' => $card['coordinator_id']]
                    )->fetch() ?: null;
                }

                $card['labels'] = $card['label_ids']
                    ? $this->query(
                        'SELECT l.* FROM labels l
                         JOIN card_labels cl ON l.id = cl.label_id
                         WHERE cl.card_id = :card_id',
                        ['card_id' => $card['id']]
                    )->fetchAll()
                    : [];
            }
        }

        // Get members — exclude deactivated users so they don't appear as
        // assignable / visible board members anywhere in the UI.
        $members = $this->query(
            'SELECT u.id, u.display_name, u.email, bm.role as board_role
             FROM board_members bm
             JOIN users u ON bm.user_id = u.id
             WHERE bm.board_id = :board_id AND u.is_active = 1
             ORDER BY u.display_name ASC',
            ['board_id' => $boardId]
        )->fetchAll();

        // Get labels
        $labels = $this->query(
            'SELECT * FROM labels WHERE board_id = :board_id ORDER BY id ASC',
            ['board_id' => $boardId]
        )->fetchAll();

        // Due-dated checklist items across the whole board. Calendar view
        // renders these alongside cards; we surface card_archived so the
        // client can dim items belonging to archived cards. Includes items
        // on archived cards on purpose so they show with strikethrough
        // styling rather than vanishing silently.
        $dueItems = $this->query(
            'SELECT ci.id, ci.checklist_id, ci.content, ci.is_checked, ci.due_date,
                    ci.assigned_to, ua.display_name AS assigned_to_name,
                    ch.card_id, ch.task_id, c.is_archived AS card_archived, c.title AS card_title
             FROM checklist_items ci
             JOIN checklists ch ON ci.checklist_id = ch.id
             JOIN cards c       ON ch.card_id = c.id
             JOIN lists l       ON c.list_id  = l.id
             LEFT JOIN users ua ON ci.assigned_to = ua.id
             WHERE l.board_id = :board_id AND ci.due_date IS NOT NULL
             ORDER BY ci.due_date ASC',
            ['board_id' => $boardId]
        )->fetchAll();

        // Due-dated tasks / sub-tasks across the whole board. Same contract as
        // $dueItems above (calendar + timeline render them next to cards) with
        // the extra `parent_title` so a sub-task can show its parent chain.
        $dueTasks = $this->query(
            'SELECT t.id, t.card_id, t.parent_task_id, t.title, t.is_complete, t.due_date,
                    p.title AS parent_title,
                    c.is_archived AS card_archived, c.title AS card_title
             FROM tasks t
             JOIN cards c       ON t.card_id = c.id
             JOIN lists l       ON c.list_id = l.id
             LEFT JOIN tasks p  ON t.parent_task_id = p.id
             WHERE l.board_id = :board_id AND t.due_date IS NOT NULL
             ORDER BY t.due_date ASC',
            ['board_id' => $boardId]
        )->fetchAll();

        $board['lists']     = $lists;
        $board['members']   = $members;
        $board['labels']    = $labels;
        $board['due_items'] = $dueItems;
        $board['due_tasks'] = $dueTasks;

        return $board;
    }
}
