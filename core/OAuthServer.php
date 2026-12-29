<?php
/**
 * OAuthServer — minimal OAuth 2.1 authorization server for the MCP endpoint.
 *
 * Lets a user connect Claude or ChatGPT to their own BravoCollab account:
 * authorization code + PKCE (S256), dynamic client registration, rotating
 * refresh tokens. All clients are public (no secrets).
 *
 * Safety choices worth knowing before changing anything here:
 *  - Registration is open (the protocol needs it), so redirect URIs are
 *    restricted to the callback addresses of Claude and ChatGPT plus loopback
 *    (Claude Code and other local tools). Without that, anyone could register
 *    a look-alike client and phish for access.
 *  - Only SHA-256 hashes of codes and tokens are stored.
 *  - All expiry arithmetic happens in SQL (NOW()), never mixed with PHP time.
 */

require_once __DIR__ . '/../config/database.php';

/** Error in the RFC 6749 vocabulary. */
class OAuthException extends RuntimeException
{
    public string $error;
    public int $status;

    public function __construct(string $error, string $description, int $status = 400)
    {
        parent::__construct($description);
        $this->error  = $error;
        $this->status = $status;
    }
}

class OAuthServer
{
    public const SCOPE_READ  = 'collab:read';
    public const SCOPE_WRITE = 'collab:write';

    private const CODE_TTL_MIN      = 5;
    public  const ACCESS_TTL_SEC    = 3600;
    private const REFRESH_TTL_DAYS  = 90;
    /** A just-rotated refresh token still works this long (lost responses, parallel refreshes). */
    private const REFRESH_GRACE_SEC = 60;
    private const MAX_REGISTRATIONS_PER_HOUR = 300;

    private const HOSTED_CALLBACKS = [
        'Claude'  => '~^https://claude\.(?:ai|com)/api/mcp/auth_callback$~D',
        'ChatGPT' => '~^https://chatgpt\.com/(?:connector_platform_oauth_redirect|connector/oauth/[A-Za-z0-9_-]+)$~D',
    ];
    private const LOOPBACK = '~^http://(?:localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?(?:/[A-Za-z0-9._/-]*)?$~D';

    // ---- Addresses ----

    public static function issuer(): string
    {
        $config = require __DIR__ . '/../config/config.php';
        return rtrim($config['base_url'], '/');
    }

    public static function resource(): string
    {
        return self::issuer() . '/mcp';
    }

    public static function enabled(): bool
    {
        $config = require __DIR__ . '/../config/config.php';
        return (bool) ($config['mcp_enabled'] ?? true);
    }

    public static function resourceMetadata(): array
    {
        return [
            'resource'                 => self::resource(),
            'resource_name'            => 'BravoCollab',
            'authorization_servers'    => [self::issuer()],
            'scopes_supported'         => [self::SCOPE_READ, self::SCOPE_WRITE],
            'bearer_methods_supported' => ['header'],
        ];
    }

    public static function serverMetadata(): array
    {
        $iss = self::issuer();
        return [
            'issuer'                                => $iss,
            'authorization_endpoint'                => $iss . '/oauth/authorize',
            'token_endpoint'                        => $iss . '/oauth/token',
            'registration_endpoint'                 => $iss . '/oauth/register',
            'revocation_endpoint'                   => $iss . '/oauth/revoke',
            'response_types_supported'              => ['code'],
            'grant_types_supported'                 => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported'      => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            // offline_access is accepted for clients that look for it; a
            // refresh token is always issued.
            'scopes_supported'                      => [self::SCOPE_READ, self::SCOPE_WRITE, 'offline_access'],
            'authorization_response_iss_parameter_supported' => true,
        ];
    }

    // ---- Clients ----

    /** "Claude" / "ChatGPT" for their hosted callbacks, null for local apps. */
    public static function hostedAppName(string $redirectUri): ?string
    {
        foreach (self::HOSTED_CALLBACKS as $name => $pattern) {
            if (preg_match($pattern, $redirectUri)) return $name;
        }
        return null;
    }

    public static function isAllowedRedirect(string $uri): bool
    {
        return self::hostedAppName($uri) !== null || (bool) preg_match(self::LOOPBACK, $uri);
    }

    public static function registerClient(array $data): array
    {
        $uris = array_filter((array) ($data['redirect_uris'] ?? []), 'is_string');
        $allowed = array_values(array_unique(array_filter($uris, [self::class, 'isAllowedRedirect'])));
        if (!$allowed || count($allowed) > 20) {
            error_log('OAuth registration refused, redirect_uris: ' . substr(json_encode(array_values($uris)), 0, 500));
            throw new OAuthException('invalid_redirect_uri', 'Only Claude, ChatGPT and local (loopback) callback addresses are accepted');
        }

        $db = Database::get();
        $recent = (int) $db->query(
            'SELECT COUNT(*) FROM oauth_clients WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)'
        )->fetchColumn();
        if ($recent >= self::MAX_REGISTRATIONS_PER_HOUR) {
            throw new OAuthException('temporarily_unavailable', 'Too many registrations, try again later', 429);
        }

        $clientId = 'bc_' . bin2hex(random_bytes(16));
        $name = is_string($data['client_name'] ?? null) ? trim($data['client_name']) : '';
        $name = mb_substr($name !== '' ? $name : 'Unnamed app', 0, 100);

        $db->prepare('INSERT INTO oauth_clients (client_id, client_name, redirect_uris) VALUES (:id, :name, :uris)')
           ->execute(['id' => $clientId, 'name' => $name, 'uris' => json_encode($allowed)]);

        return [
            'client_id'                  => $clientId,
            'client_id_issued_at'        => time(),
            'client_name'                => $name,
            'redirect_uris'              => $allowed,
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => 'none',
        ];
    }

    public static function client(string $clientId): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM oauth_clients WHERE client_id = :id');
        $stmt->execute(['id' => $clientId]);
        $row = $stmt->fetch();
        if (!$row) return null;
        $row['redirect_uris'] = json_decode($row['redirect_uris'], true) ?: [];
        return $row;
    }

    /** Exact match, except that loopback ports are ignored (RFC 8252 §7.3). */
    private static function redirectMatches(array $client, string $uri): bool
    {
        if (!self::isAllowedRedirect($uri)) return false;
        if (in_array($uri, $client['redirect_uris'], true)) return true;
        if (!preg_match(self::LOOPBACK, $uri)) return false;
        $noPort = static fn($u) => preg_replace('~^(http://(?:localhost|127\.0\.0\.1|\[::1\])):\d+~', '$1', $u);
        return in_array($noPort($uri), array_map($noPort, $client['redirect_uris']), true);
    }

    // ---- Authorization request ----

    /**
     * Step 1: may we redirect back at all? Failing here must be shown to the
     * user, never redirected.
     */
    public static function validateClient(array $q): array
    {
        $client = self::client(self::str($q, 'client_id'));
        if (!$client) {
            throw new OAuthException('invalid_client', 'This app is not registered with BravoCollab. Remove the connector and add it again.');
        }
        $uri = self::str($q, 'redirect_uri');
        if (!self::redirectMatches($client, $uri)) {
            throw new OAuthException('invalid_request', 'The return address does not belong to this app.');
        }
        return $client;
    }

    /** Step 2: the rest of the request. Errors here go back to the client. */
    public static function validateAuthorizeParams(array $q): array
    {
        if (self::str($q, 'response_type') !== 'code') {
            throw new OAuthException('unsupported_response_type', 'Only response_type=code is supported');
        }
        if (self::str($q, 'code_challenge_method') !== 'S256'
            || !preg_match('/^[A-Za-z0-9_-]{43}$/D', self::str($q, 'code_challenge'))) {
            throw new OAuthException('invalid_request', 'PKCE with code_challenge_method=S256 is required');
        }
        self::checkResource($q);

        // No scope means full access; otherwise write only when asked for.
        // Unknown scopes are ignored.
        $asked = preg_split('/\s+/', self::str($q, 'scope'), -1, PREG_SPLIT_NO_EMPTY);
        $known = array_intersect($asked, [self::SCOPE_READ, self::SCOPE_WRITE]);
        return [
            'client_id'      => self::str($q, 'client_id'),
            'redirect_uri'   => self::str($q, 'redirect_uri'),
            'state'          => self::str($q, 'state'),
            'code_challenge' => self::str($q, 'code_challenge'),
            'wants_write'    => !$known || in_array(self::SCOPE_WRITE, $known, true),
        ];
    }

    private static function checkResource(array $q): void
    {
        $resource = self::str($q, 'resource');
        if ($resource !== '' && !in_array(rtrim($resource, '/'), [self::resource(), self::issuer()], true)) {
            throw new OAuthException('invalid_target', 'Unknown resource');
        }
    }

    /** @param array<string,string> $params */
    public static function redirectUrl(string $redirectUri, array $params, string $state): string
    {
        if ($state !== '') $params['state'] = $state;
        $params['iss'] = self::issuer();
        return $redirectUri . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public static function issueCode(array $request, int $userId, bool $write): string
    {
        $code = self::randomToken();
        Database::get()->prepare(
            'INSERT INTO oauth_codes (code_hash, client_id, user_id, redirect_uri, code_challenge, scope, expires_at)
             VALUES (:h, :c, :u, :r, :cc, :s, DATE_ADD(NOW(), INTERVAL ' . self::CODE_TTL_MIN . ' MINUTE))'
        )->execute([
            'h'  => hash('sha256', $code),
            'c'  => $request['client_id'],
            'u'  => $userId,
            'r'  => $request['redirect_uri'],
            'cc' => $request['code_challenge'],
            's'  => $write ? self::SCOPE_READ . ' ' . self::SCOPE_WRITE : self::SCOPE_READ,
        ]);
        return $code;
    }

    // ---- Token endpoint ----

    public static function token(array $p): array
    {
        switch (self::str($p, 'grant_type')) {
            case 'authorization_code': return self::exchangeCode($p);
            case 'refresh_token':      return self::refresh($p);
        }
        throw new OAuthException('unsupported_grant_type', 'Use authorization_code or refresh_token');
    }

    private static function exchangeCode(array $p): array
    {
        $db = Database::get();
        self::checkResource($p);

        $hash = hash('sha256', self::str($p, 'code'));
        // Claim the code first so two parallel requests can't both use it.
        $claim = $db->prepare('UPDATE oauth_codes SET used_at = NOW() WHERE code_hash = :h AND used_at IS NULL');
        $claim->execute(['h' => $hash]);
        $claimed = $claim->rowCount() === 1;

        $stmt = $db->prepare('SELECT *, (expires_at > NOW()) AS is_fresh FROM oauth_codes WHERE code_hash = :h');
        $stmt->execute(['h' => $hash]);
        $code = $stmt->fetch();
        if (!$code) {
            throw new OAuthException('invalid_grant', 'Unknown authorization code');
        }
        if (!$claimed) {
            // Replay — whoever holds the tokens from the first use loses them.
            if ($code['grant_id']) self::revokeGrant((int) $code['grant_id']);
            throw new OAuthException('invalid_grant', 'Authorization code was already used');
        }

        $challenge = self::base64url(hash('sha256', self::str($p, 'code_verifier'), true));
        if (!$code['is_fresh']
            || !hash_equals($code['client_id'], self::str($p, 'client_id'))
            || !hash_equals($code['redirect_uri'], self::str($p, 'redirect_uri'))
            || !hash_equals($code['code_challenge'], $challenge)) {
            throw new OAuthException('invalid_grant', 'Authorization code is expired or does not match this request');
        }

        $client = self::client($code['client_id']);
        // Reconnecting the same client replaces its previous connection.
        $db->prepare('UPDATE oauth_grants SET revoked_at = NOW() WHERE user_id = :u AND client_id = :c AND revoked_at IS NULL')
           ->execute(['u' => $code['user_id'], 'c' => $code['client_id']]);
        $db->prepare('INSERT INTO oauth_grants (user_id, client_id, app_name, scope) VALUES (:u, :c, :n, :s)')
           ->execute([
               'u' => $code['user_id'],
               'c' => $code['client_id'],
               'n' => self::hostedAppName($code['redirect_uri']) ?? ($client['client_name'] ?? 'Local app'),
               's' => $code['scope'],
           ]);
        $grantId = (int) $db->lastInsertId();
        $db->prepare('UPDATE oauth_codes SET grant_id = :g WHERE code_hash = :h')
           ->execute(['g' => $grantId, 'h' => $hash]);

        return self::issueTokens($grantId, $code['scope']);
    }

    private static function refresh(array $p): array
    {
        $db = Database::get();
        self::checkResource($p);

        $hash = hash('sha256', self::str($p, 'refresh_token'));
        $claim = $db->prepare(
            "UPDATE oauth_tokens SET used_at = NOW() WHERE token_hash = :h AND kind = 'refresh' AND used_at IS NULL"
        );
        $claim->execute(['h' => $hash]);
        $claimed = $claim->rowCount() === 1;

        $stmt = $db->prepare(
            "SELECT g.id AS grant_id, g.client_id, g.scope, g.revoked_at, u.is_active,
                    (t.expires_at > NOW()) AS is_fresh,
                    (t.used_at > DATE_SUB(NOW(), INTERVAL " . self::REFRESH_GRACE_SEC . " SECOND)) AS in_grace
             FROM oauth_tokens t
             JOIN oauth_grants g ON g.id = t.grant_id
             JOIN users u ON u.id = g.user_id
             WHERE t.token_hash = :h AND t.kind = 'refresh'"
        );
        $stmt->execute(['h' => $hash]);
        $row = $stmt->fetch();

        if (!$row || $row['revoked_at'] !== null || !$row['is_active'] || !$row['is_fresh']
            || !hash_equals($row['client_id'], self::str($p, 'client_id'))) {
            throw new OAuthException('invalid_grant', 'Refresh token is no longer valid');
        }
        if (!$claimed && !$row['in_grace']) {
            // An old, already-rotated token resurfaced: treat as stolen.
            self::revokeGrant((int) $row['grant_id']);
            throw new OAuthException('invalid_grant', 'Refresh token was already used');
        }
        return self::issueTokens((int) $row['grant_id'], $row['scope']);
    }

    private static function issueTokens(int $grantId, string $scope): array
    {
        $access  = self::randomToken();
        $refresh = self::randomToken();
        $db = Database::get();
        $db->prepare(
            "INSERT INTO oauth_tokens (token_hash, grant_id, kind, expires_at) VALUES
             (:a, :g1, 'access',  DATE_ADD(NOW(), INTERVAL " . self::ACCESS_TTL_SEC . " SECOND)),
             (:r, :g2, 'refresh', DATE_ADD(NOW(), INTERVAL " . self::REFRESH_TTL_DAYS . " DAY))"
        )->execute([
            'a' => hash('sha256', $access), 'g1' => $grantId,
            'r' => hash('sha256', $refresh), 'g2' => $grantId,
        ]);
        return [
            'access_token'  => $access,
            'token_type'    => 'Bearer',
            'expires_in'    => self::ACCESS_TTL_SEC,
            'refresh_token' => $refresh,
            'scope'         => $scope,
        ];
    }

    // ---- Using and revoking access ----

    /** @return array{user:array,write:bool,grant_id:int,app:string}|null */
    public static function authenticate(string $token): ?array
    {
        $db = Database::get();
        $stmt = $db->prepare(
            "SELECT u.id, u.role, u.display_name, g.id AS grant_id, g.app_name, g.scope,
                    (g.last_used_at IS NULL OR g.last_used_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)) AS is_stale
             FROM oauth_tokens t
             JOIN oauth_grants g ON g.id = t.grant_id
             JOIN users u ON u.id = g.user_id
             WHERE t.token_hash = :h AND t.kind = 'access' AND t.expires_at > NOW()
               AND g.revoked_at IS NULL AND u.is_active = 1"
        );
        $stmt->execute(['h' => hash('sha256', $token)]);
        $row = $stmt->fetch();
        if (!$row) return null;

        if ($row['is_stale']) {
            $db->prepare('UPDATE oauth_grants SET last_used_at = NOW() WHERE id = :id')
               ->execute(['id' => $row['grant_id']]);
        }
        return [
            'user'  => ['id' => (int) $row['id'], 'role' => $row['role'], 'display_name' => $row['display_name']],
            'write' => in_array(self::SCOPE_WRITE, explode(' ', $row['scope']), true),
            'grant_id' => (int) $row['grant_id'],
            'app' => $row['app_name'],
        ];
    }

    /** RFC 7009: revoking either token ends the whole connection. */
    public static function revokeToken(string $token): void
    {
        $stmt = Database::get()->prepare('SELECT grant_id FROM oauth_tokens WHERE token_hash = :h');
        $stmt->execute(['h' => hash('sha256', $token)]);
        $grantId = $stmt->fetchColumn();
        if ($grantId) self::revokeGrant((int) $grantId);
    }

    private static function revokeGrant(int $grantId): void
    {
        Database::get()->prepare('UPDATE oauth_grants SET revoked_at = NOW() WHERE id = :id AND revoked_at IS NULL')
            ->execute(['id' => $grantId]);
    }

    public static function revokeForUser(int $grantId, int $userId): bool
    {
        $stmt = Database::get()->prepare(
            'UPDATE oauth_grants SET revoked_at = NOW() WHERE id = :id AND user_id = :u AND revoked_at IS NULL'
        );
        $stmt->execute(['id' => $grantId, 'u' => $userId]);
        return $stmt->rowCount() === 1;
    }

    public static function revokeAllForEmail(string $email): void
    {
        self::ensureSchema();
        Database::get()->prepare(
            'UPDATE oauth_grants g JOIN users u ON u.id = g.user_id
             SET g.revoked_at = NOW() WHERE u.email = :e AND g.revoked_at IS NULL'
        )->execute(['e' => $email]);
    }

    /** Live connections (still holding an unexpired, unused refresh token). */
    public static function connectionsFor(int $userId): array
    {
        $stmt = Database::get()->prepare(
            "SELECT g.id, g.app_name, g.scope, g.created_at, g.last_used_at
             FROM oauth_grants g
             WHERE g.user_id = :u AND g.revoked_at IS NULL
               AND EXISTS (SELECT 1 FROM oauth_tokens t WHERE t.grant_id = g.id AND t.kind = 'refresh'
                           AND t.used_at IS NULL AND t.expires_at > NOW())
             ORDER BY g.created_at DESC"
        );
        $stmt->execute(['u' => $userId]);
        return $stmt->fetchAll();
    }

    // ---- Maintenance ----

    public static function prune(): int
    {
        self::ensureSchema();
        $db = Database::get();
        // Used refresh tokens are kept until expiry: seeing one again is how
        // theft is detected.
        return $db->exec('DELETE FROM oauth_tokens WHERE expires_at < NOW()')
             + $db->exec('DELETE FROM oauth_codes WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
    }

    public static function ensureSchema(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;

        $db = Database::get();
        $tail = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `oauth_clients` (
                `client_id`     VARCHAR(64) NOT NULL PRIMARY KEY,
                `client_name`   VARCHAR(100) NOT NULL,
                `redirect_uris` TEXT NOT NULL,
                `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_created` (`created_at`)
            ) {$tail}"
        );
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `oauth_grants` (
                `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `user_id`      INT UNSIGNED NOT NULL,
                `client_id`    VARCHAR(64) NOT NULL,
                `app_name`     VARCHAR(100) NOT NULL,
                `scope`        VARCHAR(100) NOT NULL,
                `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `last_used_at` DATETIME DEFAULT NULL,
                `revoked_at`   DATETIME DEFAULT NULL,
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`client_id`) REFERENCES `oauth_clients`(`client_id`) ON DELETE CASCADE,
                INDEX `idx_user_client` (`user_id`, `client_id`)
            ) {$tail}"
        );
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `oauth_codes` (
                `code_hash`      CHAR(64) NOT NULL PRIMARY KEY,
                `client_id`      VARCHAR(64) NOT NULL,
                `user_id`        INT UNSIGNED NOT NULL,
                `redirect_uri`   VARCHAR(500) NOT NULL,
                `code_challenge` CHAR(43) NOT NULL,
                `scope`          VARCHAR(100) NOT NULL,
                `grant_id`       INT UNSIGNED DEFAULT NULL,
                `expires_at`     DATETIME NOT NULL,
                `used_at`        DATETIME DEFAULT NULL,
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`client_id`) REFERENCES `oauth_clients`(`client_id`) ON DELETE CASCADE
            ) {$tail}"
        );
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `oauth_tokens` (
                `token_hash` CHAR(64) NOT NULL PRIMARY KEY,
                `grant_id`   INT UNSIGNED NOT NULL,
                `kind`       ENUM('access','refresh') NOT NULL,
                `expires_at` DATETIME NOT NULL,
                `used_at`    DATETIME DEFAULT NULL,
                FOREIGN KEY (`grant_id`) REFERENCES `oauth_grants`(`id`) ON DELETE CASCADE,
                INDEX `idx_expires` (`expires_at`)
            ) {$tail}"
        );
    }

    // ---- Helpers ----

    /** Request values may arrive as arrays (?a[]=1) — treat those as absent. */
    private static function str(array $from, string $key): string
    {
        $v = $from[$key] ?? '';
        return is_string($v) ? $v : '';
    }

    private static function randomToken(): string
    {
        return self::base64url(random_bytes(32));
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
