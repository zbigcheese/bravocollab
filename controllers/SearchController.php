<?php
/**
 * SearchController — global search across card titles, descriptions, tasks,
 * checklist items, comments and file names. Results are always scoped to boards the
 * current user has access to (board membership for regular users, all
 * non-personal boards plus their own personal board for site admins, with
 * the strict "personal boards are owner-only" exception).
 *
 * Two entry points:
 *   - quick(q):  small JSON for the live dropdown — top N matches across all
 *                source kinds, ranked by a simple priority (title > desc >
 *                task / checklist > comment > file name).
 *   - full(q):   complete result list grouped by source kind for the
 *                dedicated search page.
 *
 * Both return matched-snippet "highlight" data so the client can render the
 * matched phrase in bold without re-running the regex.
 */

class SearchController extends Controller
{
    /** Hard cap on result size to keep query + render cheap. */
    private const QUICK_LIMIT = 8;
    private const FULL_LIMIT  = 60;
    /** Minimum query length — single letters explode result sets. */
    private const MIN_QUERY   = 2;
    /** Highlight snippet window (chars before/after the match). */
    private const SNIPPET_PAD = 60;

    public function quick(): void
    {
        $this->requireAuth();
        $this->requireGet();

        $q = trim((string) ($_GET['q'] ?? ''));
        if (strlen($q) < self::MIN_QUERY) {
            $this->json(['results' => [], 'query' => $q]);
            return;
        }

        $rows = $this->search($q, self::QUICK_LIMIT, true);
        $this->json(['results' => $rows, 'query' => $q]);
    }

    public function full(): void
    {
        $this->requireAuth();
        $this->requireGet();

        $q = trim((string) ($_GET['q'] ?? ''));
        if (strlen($q) < self::MIN_QUERY) {
            $this->json(['results' => [], 'query' => $q, 'total' => 0]);
            return;
        }

        // Archived cards and boards on request only (used by the AI assistants).
        $rows = $this->search($q, self::FULL_LIMIT, false, !empty($_GET['include_archived']));
        $this->json(['results' => $rows, 'query' => $q, 'total' => count($rows)]);
    }

    /**
     * Run the query for each kind of text, merge by card_id keeping the highest-priority
     * match per card (so the dropdown isn't cluttered with duplicates), then
     * trim to $limit. When $dedupePerCard is false the full-page view keeps
     * every match so users can see all hit kinds for the same card.
     *
     * @return array<int,array<string,mixed>>
     */
    private function search(string $q, int $limit, bool $dedupePerCard, bool $includeArchived = false): array
    {
        $db = Database::get();
        $userId = Auth::userId();
        $isAdmin = Auth::isAdmin();

        // Board-access predicate. Personal boards are strict-owner; everything
        // else is "member of the board OR site admin". Compiled once so each
        // sub-query gets the same scoping.
        $accessClause = '(
            (b.is_personal = 1 AND b.created_by = :uid_p)
            OR (b.is_personal = 0 AND (
                :is_admin = 1
                OR EXISTS (SELECT 1 FROM board_members bm
                           WHERE bm.board_id = b.id AND bm.user_id = :uid_m)
            ))
        )';
        $accessParams = [
            'uid_p'    => $userId,
            'uid_m'    => $userId,
            'is_admin' => $isAdmin ? 1 : 0,
        ];

        $like = '%' . $this->escapeLike($q) . '%';

        $activeOnly = $includeArchived ? '' : 'c.is_archived = 0 AND b.is_archived = 0 AND';

        // Every source is the same query over visible cards, plus the join
        // that brings in the text to look through.
        $find = function (string $kind, int $priority, string $text, string $joins = '', string $fields = '')
            use ($db, $accessClause, $accessParams, $like, $activeOnly): array {
            $stmt = $db->prepare(
                "SELECT c.id AS card_id, c.title AS card_title, l.board_id, b.title AS board_title,
                        {$text} AS match_text, '{$kind}' AS kind, {$priority} AS priority,
                        (c.is_archived = 1 OR b.is_archived = 1) AS is_archived {$fields}
                 FROM cards c
                 JOIN lists l ON c.list_id = l.id
                 JOIN boards b ON b.id = l.board_id
                 {$joins}
                 WHERE {$activeOnly} {$text} LIKE :q
                   AND {$accessClause}
                 LIMIT 200"
            );
            $stmt->execute($accessParams + ['q' => $like]);
            return $stmt->fetchAll();
        };

        $taskJoin = 'JOIN tasks t ON t.card_id = c.id';
        $taskFields = ', t.id AS task_id, t.title AS task_title';
        $all = array_merge(
            $find('title', 1, 'c.title'),
            $find('description', 2, 'c.description'),
            $find('task', 3, 't.title', $taskJoin, $taskFields),
            $find('task', 3, 't.description', $taskJoin, $taskFields),
            $find('checklist', 3, 'ci.content',
                'JOIN checklists ch ON ch.card_id = c.id JOIN checklist_items ci ON ci.checklist_id = ch.id LEFT JOIN tasks t ON t.id = ch.task_id',
                ', ci.id AS item_id' . $taskFields),
            $find('comment', 4, 'cm.body',
                'JOIN comments cm ON cm.card_id = c.id JOIN users u ON u.id = cm.user_id',
                ', cm.id AS comment_id, u.display_name AS author_name'),
            // Task comments have ids of their own, hence the separate name.
            $find('comment', 4, 'tc.body',
                $taskJoin . ' JOIN task_comments tc ON tc.task_id = t.id JOIN users u ON u.id = tc.user_id',
                $taskFields . ', tc.id AS task_comment_id, u.display_name AS author_name'),
            $find('file', 5, 'a.original_name',
                'JOIN attachments a ON a.card_id = c.id JOIN users u ON u.id = a.user_id',
                ", CONCAT('card-', a.id) AS file_id, u.display_name AS author_name"),
            $find('file', 5, 'ta.original_name',
                $taskJoin . ' JOIN task_attachments ta ON ta.task_id = t.id JOIN users u ON u.id = ta.user_id',
                $taskFields . ", CONCAT('task-', ta.id) AS file_id, u.display_name AS author_name")
        );

        // Stable sort: priority ascending (title first), then card_id.
        usort($all, function ($a, $b) {
            $p = (int) $a['priority'] <=> (int) $b['priority'];
            if ($p !== 0) return $p;
            return (int) $b['card_id'] <=> (int) $a['card_id'];
        });

        // Per-card dedupe for the dropdown: keep the highest-priority hit only.
        if ($dedupePerCard) {
            $seen = [];
            $deduped = [];
            foreach ($all as $row) {
                $cid = (int) $row['card_id'];
                if (isset($seen[$cid])) continue;
                $seen[$cid] = true;
                $deduped[] = $row;
            }
            $all = $deduped;
        }

        $all = array_slice($all, 0, $limit);

        // Add highlight snippet + lowercase match offset for client rendering.
        foreach ($all as &$row) {
            $row['snippet'] = $this->buildSnippet((string) $row['match_text'], $q);
            $row['card_id'] = (int) $row['card_id'];
            $row['board_id'] = (int) $row['board_id'];
            foreach (['item_id', 'task_id', 'comment_id', 'task_comment_id'] as $id) {
                if (isset($row[$id])) $row[$id] = (int) $row[$id];
            }
        }
        unset($row);

        return $all;
    }

    /**
     * Escape the user query for safe LIKE matching — back-slash escapes the
     * three LIKE-special characters so a search for "50%" doesn't match
     * everything.
     */
    private function escapeLike(string $q): string
    {
        return strtr($q, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * Center a window around the first case-insensitive occurrence of $q in
     * $text, ellipsizing the parts that don't fit. Returns the slice; the
     * client highlights matches inside it.
     */
    private function buildSnippet(string $text, string $q): string
    {
        $text = (string) $text;
        if ($text === '') return '';
        $pos = mb_stripos($text, $q);
        if ($pos === false) {
            return mb_substr($text, 0, self::SNIPPET_PAD * 2);
        }
        $start = max(0, $pos - self::SNIPPET_PAD);
        $len   = self::SNIPPET_PAD * 2 + mb_strlen($q);
        $slice = mb_substr($text, $start, $len);
        if ($start > 0)  $slice = '…' . $slice;
        $rawEnd = $start + $len;
        if ($rawEnd < mb_strlen($text)) $slice .= '…';
        return $slice;
    }
}
