<?php

/**
 * Checklists sit either on a card (task_id NULL) or on one of its tasks /
 * sub-tasks (task_id set). card_id is always filled in, so access checks and
 * card-level lookups work the same for both.
 */
class ChecklistController extends Controller
{
    public function create(): void
    {
        $this->requireAuth();
        $this->requirePost();
        $this->validateCSRF();

        $data = $this->getJSON();
        $cardId = (int) ($data['card_id'] ?? 0);
        $taskId = (int) ($data['task_id'] ?? 0) ?: null;
        $title = trim((string) ($data['title'] ?? '')) ?: 'Checklist';

        // On a task: the task decides which card this belongs to.
        if ($taskId !== null) {
            $stmt = Database::get()->prepare('SELECT card_id FROM tasks WHERE id = :id');
            $stmt->execute(['id' => $taskId]);
            $taskCardId = (int) $stmt->fetchColumn();
            if (!$taskCardId || ($cardId && $cardId !== $taskCardId)) {
                $this->json(['error' => 'Task not found on this card'], 404);
                return;
            }
            $cardId = $taskCardId;
        }

        $boardId = $this->getBoardIdForCard($cardId);
        if (!$boardId) {
            $this->json(['error' => 'Card not found'], 404);
            return;
        }
        $this->requireBoardAccess($boardId);

        $db = Database::get();

        // Get next position
        $stmt = $db->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM checklists WHERE card_id = :cid AND task_id <=> :tid');
        $stmt->execute(['cid' => $cardId, 'tid' => $taskId]);
        $position = (int) $stmt->fetchColumn();

        $db->prepare('INSERT INTO checklists (card_id, task_id, title, position) VALUES (:cid, :tid, :title, :pos)')
           ->execute(['cid' => $cardId, 'tid' => $taskId, 'title' => $title, 'pos' => $position]);
        $checklistId = (int) $db->lastInsertId();

        $this->publishChange($boardId, ['card_id' => $cardId, 'task_id' => $taskId]);

        $this->json(['success' => true, 'checklist_id' => $checklistId]);
    }

    public function update(): void
    {
        $this->requireAuth();
        $this->requirePost();
        $this->validateCSRF();

        $data = $this->getJSON();
        $id = (int) ($data['id'] ?? 0);
        $title = trim($data['title'] ?? '');

        if (empty($title)) {
            $this->json(['error' => 'Title is required'], 400);
            return;
        }

        $db = Database::get();
        $stmt = $db->prepare('SELECT card_id, task_id FROM checklists WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $checklist = $stmt->fetch();
        if (!$checklist) {
            $this->json(['error' => 'Checklist not found'], 404);
            return;
        }

        $boardId = $this->getBoardIdForCard($checklist['card_id']);
        $this->requireBoardAccess($boardId);

        $db->prepare('UPDATE checklists SET title = :title WHERE id = :id')
           ->execute(['title' => $title, 'id' => $id]);

        $this->publishChange($boardId, $checklist);

        $this->json(['success' => true]);
    }

    public function delete(): void
    {
        $this->requireAuth();
        $this->requirePost();
        $this->validateCSRF();

        $data = $this->getJSON();
        $id = (int) ($data['id'] ?? 0);

        $db = Database::get();
        $stmt = $db->prepare('SELECT card_id, task_id FROM checklists WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $checklist = $stmt->fetch();
        if (!$checklist) {
            $this->json(['error' => 'Checklist not found'], 404);
            return;
        }

        $boardId = $this->getBoardIdForCard($checklist['card_id']);
        $this->requireBoardAccess($boardId);

        $db->prepare('DELETE FROM checklists WHERE id = :id')->execute(['id' => $id]);

        $this->publishChange($boardId, $checklist);

        $this->json(['success' => true]);
    }

    public function addItem(): void
    {
        $this->requireAuth();
        $this->requirePost();
        $this->validateCSRF();

        $data = $this->getJSON();
        $checklistId = (int) ($data['checklist_id'] ?? 0);
        $content = trim($data['content'] ?? '');

        if (empty($content)) {
            $this->json(['error' => 'Content is required'], 400);
            return;
        }

        $db = Database::get();
        $stmt = $db->prepare('SELECT card_id, task_id FROM checklists WHERE id = :id');
        $stmt->execute(['id' => $checklistId]);
        $checklist = $stmt->fetch();
        if (!$checklist) {
            $this->json(['error' => 'Checklist not found'], 404);
            return;
        }

        $boardId = $this->getBoardIdForCard($checklist['card_id']);
        $this->requireBoardAccess($boardId);

        $posStmt = $db->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM checklist_items WHERE checklist_id = :clid');
        $posStmt->execute(['clid' => $checklistId]);
        $position = (int) $posStmt->fetchColumn();

        $db->prepare('INSERT INTO checklist_items (checklist_id, content, position) VALUES (:clid, :content, :pos)')
           ->execute(['clid' => $checklistId, 'content' => $content, 'pos' => $position]);
        $itemId = (int) $db->lastInsertId();

        $this->publishChange($boardId, $checklist);

        $this->json(['success' => true, 'item_id' => $itemId]);
        $this->pushGoogleSync('item', $itemId);
    }

    public function toggleItem(): void
    {
        $this->requireAuth();
        $this->requirePost();
        $this->validateCSRF();

        $data = $this->getJSON();
        $itemId = (int) ($data['id'] ?? 0);
        $isChecked = $data['is_checked'] ?? false;

        $db = Database::get();
        $stmt = $db->prepare(
            'SELECT ci.*, cl.card_id, cl.task_id FROM checklist_items ci JOIN checklists cl ON ci.checklist_id = cl.id WHERE ci.id = :id'
        );
        $stmt->execute(['id' => $itemId]);
        $item = $stmt->fetch();
        if (!$item) {
            $this->json(['error' => 'Item not found'], 404);
            return;
        }

        $boardId = $this->getBoardIdForCard($item['card_id']);
        $this->requireBoardAccess($boardId);

        $wasChecked = (int) ($item['is_checked'] ?? 0) === 1;

        $db->prepare('UPDATE checklist_items SET is_checked = :checked, checked_by = :by, checked_at = :at WHERE id = :id')
           ->execute([
               'checked' => $isChecked ? 1 : 0,
               'by'      => $isChecked ? Auth::userId() : null,
               'at'      => $isChecked ? date('Y-m-d H:i:s') : null,
               'id'      => $itemId,
           ]);

        // Notify subscribers only on the unchecked → checked transition
        // (un-checking is silent — it's usually a correction, not an event).
        if ($isChecked && !$wasChecked) {
            $extra = ['item_content' => $item['content'] ?? ''];
            $task  = $this->taskOf($item);
            if ($task) {
                $this->notifyTaskEvent($task, $boardId, NOTIF_ITEM_COMPLETED, $extra);
            } else {
                $this->notifyCardEvent((int) $item['card_id'], $boardId, NOTIF_ITEM_COMPLETED, $extra);
            }
        }

        $this->publishChange($boardId, $item);

        $this->json(['success' => true]);
        $this->pushGoogleSync('item', $itemId);
    }

    public function deleteItem(): void
    {
        $this->requireAuth();
        $this->requirePost();
        $this->validateCSRF();

        $data = $this->getJSON();
        $itemId = (int) ($data['id'] ?? 0);

        $db = Database::get();
        $stmt = $db->prepare(
            'SELECT cl.card_id, cl.task_id FROM checklist_items ci JOIN checklists cl ON ci.checklist_id = cl.id WHERE ci.id = :id'
        );
        $stmt->execute(['id' => $itemId]);
        $item = $stmt->fetch();
        if (!$item) {
            $this->json(['error' => 'Item not found'], 404);
            return;
        }

        $boardId = $this->getBoardIdForCard($item['card_id']);
        $this->requireBoardAccess($boardId);

        $db->prepare('DELETE FROM checklist_items WHERE id = :id')->execute(['id' => $itemId]);

        $this->publishChange($boardId, $item);

        $this->json(['success' => true]);
        // syncItemForAll runs against existing event mappings so it still
        // finds the now-orphaned event and removes it from Google.
        $this->pushGoogleSync('item', $itemId);
    }

    /**
     * Acceptance is a one-shot per-item ack from the assigned user. Mirrors
     * the task-acceptance flow: writing accepted_at = NOW() and notifying
     * the card coordinator (if any). Only the assignee can accept their own
     * item; admins are not allowed to accept on someone else's behalf (the
     * point of the action is that the assignee has personally confirmed).
     */
    public function acceptItem(): void
    {
        $this->requireAuth();
        $this->requirePost();
        $this->validateCSRF();

        $data = $this->getJSON();
        $itemId = (int) ($data['id'] ?? 0);
        if (!$itemId) {
            $this->json(['error' => 'Item ID required'], 400);
            return;
        }

        $db = Database::get();
        $stmt = $db->prepare(
            'SELECT ci.*, cl.card_id, cl.task_id FROM checklist_items ci
             JOIN checklists cl ON ci.checklist_id = cl.id
             WHERE ci.id = :id'
        );
        $stmt->execute(['id' => $itemId]);
        $item = $stmt->fetch();
        if (!$item) {
            $this->json(['error' => 'Item not found'], 404);
            return;
        }

        $boardId = $this->getBoardIdForCard($item['card_id']);
        $this->requireBoardAccess($boardId);

        $userId = Auth::userId();
        if ((int) ($item['assigned_to'] ?? 0) !== $userId) {
            $this->json(['error' => 'Only the assigned user can accept this item'], 403);
            return;
        }
        if (!empty($item['accepted_at'])) {
            // Idempotent — already accepted. Don't re-notify the coordinator.
            $this->json(['success' => true, 'already_accepted' => true]);
            return;
        }

        $now = date('Y-m-d H:i:s');
        $db->prepare('UPDATE checklist_items SET accepted_at = :at WHERE id = :id')
           ->execute(['at' => $now, 'id' => $itemId]);

        // Notify card coordinator (single recipient) so they know the
        // assignee has explicitly taken on the item.
        $coordStmt = $db->prepare('SELECT coordinator_id FROM cards WHERE id = :id');
        $coordStmt->execute(['id' => $item['card_id']]);
        $coordinatorId = (int) $coordStmt->fetchColumn();
        if ($coordinatorId > 0) {
            $this->createNotification($coordinatorId, NOTIF_CHECKLIST_ACCEPTED, $this->itemPayload($item, $boardId));
        }

        $this->publishChange($boardId, $item);

        $this->json(['success' => true, 'accepted_at' => $now]);
    }

    public function updateItem(): void
    {
        $this->requireAuth();
        $this->requirePost();
        $this->validateCSRF();

        $data = $this->getJSON();
        $itemId = (int) ($data['id'] ?? 0);

        $db = Database::get();
        $stmt = $db->prepare(
            'SELECT ci.*, cl.card_id, cl.task_id FROM checklist_items ci JOIN checklists cl ON ci.checklist_id = cl.id WHERE ci.id = :id'
        );
        $stmt->execute(['id' => $itemId]);
        $item = $stmt->fetch();
        if (!$item) {
            $this->json(['error' => 'Item not found'], 404);
            return;
        }

        $boardId = $this->getBoardIdForCard($item['card_id']);
        $this->requireBoardAccess($boardId);

        $updates = [];
        $params = ['id' => $itemId];
        if (array_key_exists('assigned_to', $data)) {
            $updates[] = '`assigned_to` = :assigned_to';
            $params['assigned_to'] = $data['assigned_to'] ? (int) $data['assigned_to'] : null;
        }
        if (array_key_exists('due_date', $data)) {
            $updates[] = '`due_date` = :due_date';
            $params['due_date'] = $data['due_date'] ?: null;
        }
        if (isset($data['content'])) {
            $content = trim($data['content']);
            if (!empty($content)) {
                $updates[] = '`content` = :content';
                $params['content'] = $content;
            }
        }

        if (!empty($updates)) {
            $db->prepare('UPDATE `checklist_items` SET ' . implode(', ', $updates) . ' WHERE `id` = :id')
               ->execute($params);
        }

        // The editor always sends assignee and date together, so compare with
        // the old row and notify only about what really changed.
        $payload = $this->itemPayload(['content' => $params['content'] ?? $item['content']] + $item, $boardId);
        $oldAssignee = (int) $item['assigned_to'];
        $newAssignee = array_key_exists('assigned_to', $params) ? (int) $params['assigned_to'] : $oldAssignee;
        if ($newAssignee && $newAssignee !== $oldAssignee) {
            $this->createNotification($newAssignee, NOTIF_CARD_ASSIGNED, [
                'card_title' => $payload['card_title'] . ' (' . $payload['item_content'] . ')',
            ] + $payload);
        }
        if (array_key_exists('due_date', $params)) {
            // Someone assigned in this same save already gets the line above.
            $assignees = ($newAssignee && $newAssignee === $oldAssignee) ? [$newAssignee] : [];
            $this->notifyDueChange($item['due_date'], $params['due_date'], $payload, $assignees);
        }

        $this->publishChange($boardId, $item);

        $this->json(['success' => true]);
        $this->pushGoogleSync('item', $itemId);
    }

    // ---- Internal helpers ----

    /** The task a checklist (or item) row belongs to, or null for a card checklist. */
    private function taskOf(array $row): ?array
    {
        if (empty($row['task_id'])) return null;
        $stmt = Database::get()->prepare('SELECT * FROM tasks WHERE id = :id');
        $stmt->execute(['id' => $row['task_id']]);
        return $stmt->fetch() ?: null;
    }

    /** Notification fields for an event on a checklist item. */
    private function itemPayload(array $item, int $boardId): array
    {
        $task = $this->taskOf($item);
        if ($task) {
            $payload = $this->taskNotifPayload($task, $boardId);
        } else {
            $stmt = Database::get()->prepare('SELECT title FROM cards WHERE id = :id');
            $stmt->execute(['id' => $item['card_id']]);
            $payload = [
                'board_id'   => $boardId,
                'card_id'    => (int) $item['card_id'],
                'card_title' => $stmt->fetchColumn() ?: '',
                'actor_name' => Auth::userName(),
            ];
        }
        return $payload + ['item_content' => $item['content'] ?? ''];
    }

    /** Refresh other viewers: the task page for task checklists, else the card. */
    private function publishChange(int $boardId, array $row): void
    {
        $this->publishSSE(
            $boardId,
            empty($row['task_id']) ? SSE_CHECKLIST_CHANGED : SSE_TASK_CHANGED,
            ['card_id' => (int) $row['card_id']]
        );
    }
}
