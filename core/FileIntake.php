<?php
/**
 * FileIntake — puts a file that is already on this server onto a card, task or
 * comment, through the same controllers as an upload in the web app.
 *
 * A target is ['card_id' => n] or ['task_id' => n], optionally with
 * 'comment_id'. Card and task files have separate id sequences.
 */

require_once __DIR__ . '/../controllers/AttachmentController.php';
require_once __DIR__ . '/../controllers/TaskController.php';

class FileIntake
{
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/svg+xml' => 'svg',
        'application/pdf' => 'pdf', 'application/zip' => 'zip', 'application/json' => 'json',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'text/plain' => 'txt', 'text/csv' => 'csv', 'video/mp4' => 'mp4',
    ];

    /**
     * Moves the file into the uploads. Sending the same file to the same place
     * again within ten minutes returns the first copy: assistants repeat calls
     * they got no answer to, and ChatGPT is known to send some twice.
     *
     * @return array the attachment row, plus uploader_name and 'repeated'
     * @throws InternalCallException when the file or the target is refused
     */
    public static function store(array $target, string $path, string $name): array
    {
        $db     = Database::get();
        $onTask = isset($target['task_id']);
        $table  = $onTask ? 'task_attachments' : 'attachments';
        [$parent, $comment] = $onTask ? ['task_id', 'task_comment_id'] : ['card_id', 'comment_id'];
        $parentId  = (int) $target[$parent];
        $commentId = $target['comment_id'] ?? null;
        $name = self::cleanName($name, $path);
        $size = (int) filesize($path);

        $lock = 'bc_attach_' . Auth::userId();
        $db->prepare('SELECT GET_LOCK(:l, 30)')->execute(['l' => $lock]);
        try {
            $same = $db->prepare(
                "SELECT id, stored_name FROM {$table}
                 WHERE {$parent} = :p AND {$comment} <=> :c AND user_id = :u AND original_name = :n AND file_size = :s
                   AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)"
            );
            $same->execute(['p' => $parentId, 'c' => $commentId, 'u' => Auth::userId(), 'n' => $name, 's' => $size]);
            $dir = (require __DIR__ . '/../config/config.php')['upload_dir'] . '/attachments/';
            foreach ($same->fetchAll() as $row) {
                if (is_file($dir . $row['stored_name']) && sha1_file($dir . $row['stored_name']) === sha1_file($path)) {
                    return self::row($table, (int) $row['id']) + ['repeated' => true];
                }
            }

            $file = ['name' => $name, 'tmp_name' => $path, 'size' => $size, 'error' => UPLOAD_ERR_OK];
            $body = [$parent => $parentId, $comment => $commentId ?? '', 'file' => $file];
            $done = $onTask
                ? TaskController::callInternal('uploadAttachment', $body)
                : AttachmentController::callInternal('upload', $body);
            return self::row($table, (int) $done['attachment']['id']) + ['repeated' => false];
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(:l)')->execute(['l' => $lock]);
        }
    }

    private static function row(string $table, int $id): array
    {
        $stmt = Database::get()->prepare(
            "SELECT f.*, u.display_name AS uploader_name FROM {$table} f JOIN users u ON u.id = f.user_id WHERE f.id = :id"
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch();
    }

    /** Bare file name that fits the column and always has an extension. */
    private static function cleanName(string $name, string $path): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = trim(preg_replace('~[\x00-\x1F\x7F]+~', ' ', basename(str_replace('\\', '/', $name))), " .");
        $ext  = pathinfo($name, PATHINFO_EXTENSION);
        if ($ext === '' || mb_strlen($ext) > 10) {
            $ext  = self::EXTENSIONS[(new finfo(FILEINFO_MIME_TYPE))->file($path)] ?? '';
            $name = ($name !== '' ? $name : 'file') . ($ext !== '' ? '.' . $ext : '');
        }
        if (mb_strlen($name) <= 200) return $name;
        return mb_substr($name, 0, 199 - mb_strlen($ext)) . ($ext !== '' ? '.' . $ext : '');
    }
}
