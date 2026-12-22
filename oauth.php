<?php
/**
 * OAuth endpoints for the MCP server. Reached through .htaccess rewrites:
 *
 *   /.well-known/oauth-protected-resource[/mcp]    GET   discovery
 *   /.well-known/oauth-authorization-server[/mcp]  GET   discovery
 *   /oauth/register                                POST  dynamic client registration (JSON)
 *   /oauth/authorize                               GET   browser → consent page
 *   /oauth/decide                                  POST  consent page submit
 *   /oauth/token, /oauth/revoke                    POST  form-encoded
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/core/Auth.php';
require_once __DIR__ . '/core/OAuthServer.php';

function oauth_json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function oauth_page_error(string $message, int $status = 400): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    $config = require __DIR__ . '/config/config.php';
    $home = htmlspecialchars(rtrim($config['base_url'], '/') . '/index.php?page=settings_ai', ENT_QUOTES);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1.0"><title>BravoCollab</title>'
       . '<link rel="stylesheet" href="/public/css/app.css"><link rel="stylesheet" href="/public/css/auth.css"></head>'
       . '<body class="auth-page"><div class="auth-container"><div class="auth-card"><div class="auth-header">'
       . '<h1>Could not connect</h1><p>' . htmlspecialchars($message) . '</p></div>'
       . '<p style="text-align:center;"><a href="' . $home . '">Connection instructions</a></p>'
       . '</div></div></body></html>';
    exit;
}

function oauth_redirect(string $url): void
{
    header('Cache-Control: no-store');
    header('Location: ' . $url, true, 303);
    exit;
}

$path     = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
$isPost   = $_SERVER['REQUEST_METHOD'] === 'POST';
$endpoint = null;
if (preg_match('~/\.well-known/oauth-(protected-resource|authorization-server)(?:/mcp)?$~', $path, $m)) {
    $endpoint = $m[1];
} elseif (preg_match('~/oauth/(register|authorize|decide|token|revoke)$~', $path, $m)) {
    $endpoint = $m[1];
}

if ($endpoint === null || !OAuthServer::enabled()) {
    oauth_json(['error' => 'not_found'], 404);
}

if ($isPost !== in_array($endpoint, ['register', 'decide', 'token', 'revoke'], true)) {
    header('Allow: ' . ($isPost ? 'GET' : 'POST'));
    oauth_json(['error' => 'invalid_request', 'error_description' => 'Wrong HTTP method'], 405);
}

$isBrowser = in_array($endpoint, ['authorize', 'decide'], true);

try {
    if ($endpoint === 'protected-resource')   oauth_json(OAuthServer::resourceMetadata());
    if ($endpoint === 'authorization-server') oauth_json(OAuthServer::serverMetadata());

    OAuthServer::ensureSchema();

    if ($endpoint === 'register') {
        $data = json_decode((string) file_get_contents('php://input', false, null, 0, 65536), true);
        if (!is_array($data)) throw new OAuthException('invalid_client_metadata', 'JSON body expected');
        oauth_json(OAuthServer::registerClient($data), 201);
    }
    if ($endpoint === 'token') {
        oauth_json(OAuthServer::token($_POST));
    }
    if ($endpoint === 'revoke') {
        OAuthServer::revokeToken(is_string($_POST['token'] ?? null) ? $_POST['token'] : '');
        oauth_json([]);
    }

    // ---- Browser part ----
    Auth::init();

    if ($endpoint === 'authorize') {
        OAuthServer::validateClient($_GET); // throws → error page
        try {
            $request = OAuthServer::validateAuthorizeParams($_GET);
        } catch (OAuthException $e) {
            $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
            oauth_redirect(OAuthServer::redirectUrl($_GET['redirect_uri'], [
                'error' => $e->error, 'error_description' => $e->getMessage(),
            ], $state));
        }

        // Park the validated request in the session under a short id. The
        // login page can then carry just that id in its `next` parameter.
        $rid = bin2hex(random_bytes(16));
        $pending = array_filter(
            $_SESSION['oauth_requests'] ?? [],
            static fn($r) => $r['created'] > time() - 1800
        );
        $pending[$rid] = $request + ['created' => time()];
        $_SESSION['oauth_requests'] = array_slice($pending, -5, null, true);
        oauth_redirect(OAuthServer::issuer() . '/index.php?page=oauth_authorize&rid=' . $rid);
    }

    // decide
    $csrf = $_POST['csrf_token'] ?? '';
    if (!Auth::isLoggedIn() || !is_string($csrf) || !hash_equals(Auth::csrfToken(), $csrf)) {
        oauth_page_error('Your session has expired. Start connecting again from Claude or ChatGPT.', 403);
    }
    $rid = is_string($_POST['rid'] ?? null) ? $_POST['rid'] : '';
    $request = $_SESSION['oauth_requests'][$rid] ?? null;
    unset($_SESSION['oauth_requests'][$rid]);
    if (!$request || $request['created'] < time() - 1800) {
        oauth_page_error('This request has expired. Start connecting again from Claude or ChatGPT.');
    }

    $decision = $_POST['decision'] ?? '';
    if ($decision !== 'allow') {
        oauth_redirect(OAuthServer::redirectUrl($request['redirect_uri'], ['error' => 'access_denied'], $request['state']));
    }
    // The session may outlive a deactivated account — the token would be
    // refused anyway, but fail here with a clear message.
    $stmt = Database::get()->prepare('SELECT is_active FROM users WHERE id = :id');
    $stmt->execute(['id' => Auth::userId()]);
    if (!$stmt->fetchColumn()) oauth_page_error('This account is not active.', 403);

    $write = $request['wants_write'] && ($_POST['access'] ?? '') === 'write';
    $code  = OAuthServer::issueCode($request, Auth::userId(), $write);
    oauth_redirect(OAuthServer::redirectUrl($request['redirect_uri'], ['code' => $code], $request['state']));

} catch (OAuthException $e) {
    if ($isBrowser) oauth_page_error($e->getMessage(), $e->status);
    oauth_json(['error' => $e->error, 'error_description' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    error_log('oauth.php ' . $endpoint . ' failed: ' . $e->getMessage());
    if ($isBrowser) oauth_page_error('Something went wrong on our side. Please try again.', 500);
    oauth_json(['error' => 'server_error', 'error_description' => 'Internal error'], 500);
}
