<?php
/**
 * Consent page: "Allow Claude / ChatGPT to use your BravoCollab account?"
 * The request was validated and parked in the session by oauth.php.
 */
require_once __DIR__ . '/../../core/OAuthServer.php';

$rid     = is_string($_GET['rid'] ?? null) ? $_GET['rid'] : '';
$request = $_SESSION['oauth_requests'][$rid] ?? null;
$valid   = $request && $request['created'] >= time() - 1800 && OAuthServer::enabled();

$app = $detail = '';
if ($valid) {
    // Trust the return address, not the name an app gives itself.
    $app = OAuthServer::hostedAppName($request['redirect_uri']);
    if ($app !== null) {
        $detail = parse_url($request['redirect_uri'], PHP_URL_HOST);
    } else {
        $client = OAuthServer::client($request['client_id']);
        $app    = 'An app on this computer';
        $detail = 'calls itself "' . ($client['client_name'] ?? 'unknown') . '"';
    }
}
$user = Auth::currentUser() ?: ['display_name' => '', 'email' => ''];
$h = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" href="public/img/favicon.png">
    <title>Connect - BravoCollab</title>
    <link rel="stylesheet" href="public/css/app.css">
    <link rel="stylesheet" href="public/css/auth.css">
    <style>
        .consent p, .consent li { font-size: 14px; line-height: 1.5; }
        .consent-account { background: #F4F5F7; border-radius: 6px; padding: 10px 14px; margin: 0 0 16px; overflow-wrap: anywhere; }
        .consent-option { display: flex; gap: 10px; align-items: flex-start; border: 1px solid #DFE1E6; border-radius: 6px; padding: 12px; margin-bottom: 8px; cursor: pointer; font-size: 14px; line-height: 1.45; }
        .consent-option input { margin-top: 3px; accent-color: var(--color-primary); }
        .consent-option small { display: block; color: #5e6c84; font-size: 12px; }
        .consent-note { color: #5e6c84; margin: 14px 0; }
        .consent-actions { display: flex; gap: 10px; }
        .consent-actions .btn { flex: 1; justify-content: center; }
    </style>
</head>
<body class="auth-page">
    <div class="auth-container">
        <div class="auth-card consent">
        <?php if (!$valid): ?>
            <div class="auth-header">
                <h1>Request expired</h1>
                <p>Start connecting again from Claude or ChatGPT.</p>
            </div>
            <p style="text-align:center;"><a href="index.php?page=settings_ai">Connection instructions</a></p>
        <?php else: ?>
            <div class="auth-header">
                <h1>Connect <?php echo $h($app); ?>?</h1>
                <p><?php echo $h($detail); ?></p>
            </div>
            <p class="consent-account">
                Signed in as <strong><?php echo $h($user['display_name']); ?></strong><br><?php echo $h($user['email']); ?>
            </p>
            <form method="post" action="oauth/decide">
                <input type="hidden" name="csrf_token" value="<?php echo $h(Auth::csrfToken()); ?>">
                <input type="hidden" name="rid" value="<?php echo $h($rid); ?>">
                <?php if ($request['wants_write']): ?>
                <label class="consent-option">
                    <input type="radio" name="access" value="write" checked>
                    <span>Read and edit
                        <small>Can also create and change what you can change yourself, such as cards, tasks and comments, under your name. It cannot delete anything.</small></span>
                </label>
                <?php endif; ?>
                <label class="consent-option">
                    <input type="radio" name="access" value="read"<?php echo $request['wants_write'] ? '' : ' checked'; ?>>
                    <span>Read only
                        <small>Can see the boards you can see, including your personal board.</small></span>
                </label>
                <p class="consent-note">
                    What the assistant reads is sent to the company that runs it.
                    You can disconnect at any time in BravoCollab under AI assistants.
                </p>
                <div class="consent-actions">
                    <button type="submit" name="decision" value="deny" class="btn btn-secondary">Cancel</button>
                    <button type="submit" name="decision" value="allow" class="btn btn-primary">Allow</button>
                </div>
            </form>
        <?php endif; ?>
        </div>
    </div>
</body>
</html>
