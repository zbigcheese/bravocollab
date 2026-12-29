<?php
/**
 * MCP endpoint (Streamable HTTP, JSON responses only) — /mcp via .htaccess.
 *
 * Authenticates a bearer token issued by oauth.php, then runs tools from
 * core/McpTools.php as that user. Stateless: no PHP session, no MCP session.
 *
 * Speaks both protocol eras: the `initialize` handshake (2025-06-18 and
 * 2025-11-25) and per-request metadata (2026-07-28).
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/core/Auth.php';
require_once __DIR__ . '/core/Controller.php';
require_once __DIR__ . '/core/Model.php';
require_once __DIR__ . '/core/Validator.php';
require_once __DIR__ . '/core/OAuthServer.php';
require_once __DIR__ . '/core/McpTools.php';

const MCP_MODERN        = '2026-07-28';
const MCP_LEGACY        = ['2025-11-25', '2025-06-18'];
const MCP_META_VERSION  = 'io.modelcontextprotocol/protocolVersion';
const MCP_SERVER_INFO   = ['name' => 'bravocollab', 'title' => 'BravoCollab', 'version' => '1.3.0'];
const MCP_MAX_BODY      = 1048576;

function mcp_send(int $status, ?array $body): void
{
    http_response_code($status);
    header('Cache-Control: no-store');
    if ($body === null) return;
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

function mcp_error($id, int $code, string $message, int $status = 200, ?array $data = null): void
{
    $error = ['code' => $code, 'message' => $message];
    if ($data !== null) $error['data'] = $data;
    mcp_send($status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error]);
}

/** Mcp-Name may be wrapped as =?base64?…?= when it isn't plain ASCII. */
function mcp_header_value(string $v): string
{
    if (preg_match('/^=\?base64\?(.*)\?=$/D', $v, $m)) {
        return (string) base64_decode($m[1], true);
    }
    return $v;
}

if (!OAuthServer::enabled()) {
    mcp_send(404, ['error' => 'not_found']);
    exit;
}

// Browsers send Origin; only pages of the assistants themselves may call us.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && !preg_match(
    '~^(?:https://(?:[a-z0-9-]+\.)*(?:claude\.ai|claude\.com|anthropic\.com|chatgpt\.com|openai\.com)|http://(?:localhost|127\.0\.0\.1)(?::\d+)?)$~D',
    $origin
) && $origin !== OAuthServer::issuer()) {
    mcp_send(403, ['error' => 'forbidden_origin']);
    exit;
}

try {
    OAuthServer::ensureSchema();

    // ---- Authentication ----
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $token  = preg_match('/^Bearer\s+(\S+)$/i', $header, $m) ? $m[1] : '';
    $auth   = $token !== '' ? OAuthServer::authenticate($token) : null;
    if (!$auth) {
        $challenge = 'Bearer resource_metadata="' . OAuthServer::issuer() . '/.well-known/oauth-protected-resource/mcp"'
                   . ', scope="' . OAuthServer::SCOPE_READ . ' ' . OAuthServer::SCOPE_WRITE . '"';
        if ($token !== '') {
            $challenge .= ', error="invalid_token", error_description="The access token is expired or revoked"';
        }
        header('WWW-Authenticate: ' . $challenge);
        mcp_send(401, ['error' => $token !== '' ? 'invalid_token' : 'unauthorized']);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        mcp_send(405, ['error' => 'method_not_allowed']);
        exit;
    }

    // ---- Message ----
    $raw = (string) file_get_contents('php://input', false, null, 0, MCP_MAX_BODY + 1);
    if (strlen($raw) > MCP_MAX_BODY) {
        mcp_error(null, -32600, 'Request too large', 413);
        exit;
    }
    $msg = json_decode($raw, true);
    if (!is_array($msg)) {
        mcp_error(null, -32700, 'Parse error', 400);
        exit;
    }
    $method = $msg['method'] ?? null;
    if (($msg['jsonrpc'] ?? '') !== '2.0' || !is_string($method)) {
        mcp_error(null, -32600, 'Expected a single JSON-RPC 2.0 request', 400);
        exit;
    }
    if (!array_key_exists('id', $msg)) { // notification
        mcp_send(202, null);
        exit;
    }
    $id = $msg['id'];
    if (!is_string($id) && !is_int($id)) {
        mcp_error(null, -32600, 'Invalid request id', 400);
        exit;
    }
    $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

    // ---- Protocol version ----
    $headerVersion = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '';
    $metaVersion   = $params['_meta'][MCP_META_VERSION] ?? null;
    $modern        = $metaVersion !== null || $headerVersion === MCP_MODERN;
    $wanted        = $metaVersion ?? $headerVersion;

    if ($method !== 'initialize' && $wanted !== ''
        && $wanted !== MCP_MODERN && !in_array($wanted, MCP_LEGACY, true)) {
        mcp_error($id, -32022, 'Unsupported protocol version', 400, [
            'supported' => array_merge([MCP_MODERN], MCP_LEGACY),
            'requested' => $wanted,
        ]);
        exit;
    }
    if ($modern) {
        $mismatch = null;
        if ($headerVersion !== $metaVersion) {
            $mismatch = 'MCP-Protocol-Version';
        } elseif (($_SERVER['HTTP_MCP_METHOD'] ?? '') !== $method) {
            $mismatch = 'Mcp-Method';
        } elseif ($method === 'tools/call'
            && mcp_header_value($_SERVER['HTTP_MCP_NAME'] ?? '') !== ($params['name'] ?? null)) {
            $mismatch = 'Mcp-Name';
        }
        if ($mismatch !== null) {
            mcp_error($id, -32020, "Header mismatch: {$mismatch} is missing or differs from the request body", 400);
            exit;
        }
    }

    // ---- Run as the token's user ----
    Auth::actAs($auth['user']);
    $tools = new McpTools($auth['write'], $auth['grant_id'], $auth['app']);
    $extra = $modern ? ['ttlMs' => 300000, 'cacheScope' => 'private'] : [];

    switch ($method) {
        case 'initialize':
            $asked  = $params['protocolVersion'] ?? '';
            $result = [
                'protocolVersion' => in_array($asked, MCP_LEGACY, true) ? $asked : MCP_LEGACY[0],
                'capabilities'    => ['tools' => new stdClass()],
                'serverInfo'      => MCP_SERVER_INFO,
                'instructions'    => $tools->instructions(),
            ];
            break;

        case 'server/discover':
            $result = [
                'supportedVersions' => array_merge([MCP_MODERN], MCP_LEGACY),
                'capabilities'      => ['tools' => new stdClass()],
                'instructions'      => $tools->instructions(),
            ] + $extra;
            break;

        case 'ping':
            $result = [];
            break;

        case 'tools/list':
            $result = ['tools' => $tools->definitions()] + $extra;
            break;

        case 'tools/call':
            $name = $params['name'] ?? null;
            $args = $params['arguments'] ?? [];
            if (!is_string($name) || !$tools->has($name) || !is_array($args)) {
                mcp_error($id, -32602, 'Unknown tool or invalid arguments');
                exit;
            }
            // Same self-heal as api.php, so tools never meet an old schema.
            require_once __DIR__ . '/core/SchemaUpgrades.php';
            require_once __DIR__ . '/core/UserPreferences.php';
            UserPreferences::ensureSchema();
            SchemaUpgrades::ensureAll();
            $result = $tools->call($name, $args);
            break;

        default:
            mcp_error($id, -32601, 'Method not found', $modern ? 404 : 200);
            exit;
    }

    if ($modern) {
        $result['resultType'] = 'complete';
        $result['_meta'] = ['io.modelcontextprotocol/serverInfo' => MCP_SERVER_INFO];
    }
    mcp_send(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result ?: new stdClass()]);

    // Google Calendar pushes are slow — answer first, sync after.
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        @litespeed_finish_request();
    }
    Controller::flushDeferredSyncs();

} catch (Throwable $e) {
    error_log('mcp.php failed: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) mcp_error($id ?? null, -32603, 'Internal error', 500);
}
