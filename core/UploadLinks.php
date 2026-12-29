<?php
/**
 * UploadLinks — short-lived addresses for sending files to one card, task or
 * comment without signing in (upload.php). An AI assistant asks for one over
 * MCP, then sends the file itself or gives the address to the user.
 *
 * The address is the key, so only its hash is stored. It adds files under the
 * name of the user who asked for it, and dies with their AI connection.
 */

require_once __DIR__ . '/../config/database.php';

class UploadLinks
{
    public const TTL_MINUTES = 60;
    public const MAX_FILES   = 20;

    /** @return array{token:string,expires:DateTime} */
    public static function create(int $userId, int $grantId, array $target): array
    {
        self::ensureSchema();
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        Database::get()->prepare(
            'INSERT INTO upload_links (token_hash, user_id, grant_id, card_id, task_id, comment_id, expires_at)
             VALUES (:h, :u, :g, :c, :t, :m, DATE_ADD(NOW(), INTERVAL ' . self::TTL_MINUTES . ' MINUTE))'
        )->execute([
            'h' => hash('sha256', $token), 'u' => $userId, 'g' => $grantId,
            'c' => $target['card_id'] ?? null, 't' => $target['task_id'] ?? null, 'm' => $target['comment_id'] ?? null,
        ]);
        return ['token' => $token, 'expires' => new DateTime('+' . self::TTL_MINUTES . ' minutes')];
    }

    /** The link with its user, or null if it expired or their access ended. */
    public static function find(string $token): ?array
    {
        if ($token === '' || strlen($token) > 100) return null;
        self::ensureSchema();
        $stmt = Database::get()->prepare(
            'SELECT k.*, u.role, u.display_name
             FROM upload_links k
             JOIN users u ON u.id = k.user_id
             JOIN oauth_grants g ON g.id = k.grant_id
             WHERE k.token_hash = :h AND k.expires_at > NOW() AND u.is_active = 1 AND g.revoked_at IS NULL'
        );
        $stmt->execute(['h' => hash('sha256', $token)]);
        return $stmt->fetch() ?: null;
    }

    public static function target(array $link): array
    {
        $target = $link['task_id'] !== null ? ['task_id' => (int) $link['task_id']] : ['card_id' => (int) $link['card_id']];
        if ($link['comment_id'] !== null) $target['comment_id'] = (int) $link['comment_id'];
        return $target;
    }

    /** Take one of the link's files; false when all are used up. */
    public static function takeSlot(int $linkId): bool
    {
        $stmt = Database::get()->prepare('UPDATE upload_links SET files = files + 1 WHERE id = :id AND files < ' . self::MAX_FILES);
        $stmt->execute(['id' => $linkId]);
        return $stmt->rowCount() === 1;
    }

    public static function returnSlot(int $linkId): void
    {
        Database::get()->prepare('UPDATE upload_links SET files = files - 1 WHERE id = :id AND files > 0')->execute(['id' => $linkId]);
    }

    public static function prune(): int
    {
        self::ensureSchema();
        return (int) Database::get()->exec('DELETE FROM upload_links WHERE expires_at < NOW()');
    }

    public static function ensureSchema(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        Database::get()->exec(
            'CREATE TABLE IF NOT EXISTS `upload_links` (
                `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `token_hash` CHAR(64) NOT NULL UNIQUE,
                `user_id`    INT UNSIGNED NOT NULL,
                `grant_id`   INT UNSIGNED NOT NULL,
                `card_id`    INT UNSIGNED DEFAULT NULL,
                `task_id`    INT UNSIGNED DEFAULT NULL,
                `comment_id` INT UNSIGNED DEFAULT NULL,
                `files`      INT UNSIGNED NOT NULL DEFAULT 0,
                `expires_at` DATETIME NOT NULL,
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`grant_id`) REFERENCES `oauth_grants`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`card_id`) REFERENCES `cards`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`task_id`) REFERENCES `tasks`(`id`) ON DELETE CASCADE,
                INDEX `idx_expires` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }
}
