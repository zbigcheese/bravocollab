<?php
/**
 * upload.php?t=<token> — send files to one card, task or comment without
 * signing in. The address comes from the MCP tool create_upload_link (see
 * core/UploadLinks.php): the AI assistant posts the file with curl, or the
 * user opens the page and drops files.
 *
 * GET shows the page, POST (multipart, field "file" or "file[]") answers in JSON.
 * No cookies are read, so nothing here can act for whoever is signed in.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/core/Auth.php';
require_once __DIR__ . '/core/Controller.php';
require_once __DIR__ . '/core/Model.php';
require_once __DIR__ . '/core/Validator.php';
require_once __DIR__ . '/core/SchemaUpgrades.php';
require_once __DIR__ . '/core/OAuthServer.php';
require_once __DIR__ . '/core/UploadLinks.php';
require_once __DIR__ . '/core/FileIntake.php';

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$nonce  = base64_encode(random_bytes(12));
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");

function upload_json(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    exit;
}

/** $_FILES entries of "file" as a plain list, for one file or several. */
function upload_files(): array
{
    $f = $_FILES['file'] ?? null;
    if (!$f) return [];
    if (!is_array($f['name'])) return [$f];
    $out = [];
    foreach ($f['name'] as $i => $name) {
        $out[] = ['name' => $name, 'tmp_name' => $f['tmp_name'][$i], 'size' => $f['size'][$i], 'error' => $f['error'][$i]];
    }
    return $out;
}

$link = $place = null;
$maxSize = 0;
try {
    if (OAuthServer::enabled()) {
        SchemaUpgrades::ensureAll();
        OAuthServer::ensureSchema();
        $token = $_GET['t'] ?? '';
        $link  = is_string($token) ? UploadLinks::find($token) : null;
    }
    if ($link) {
        Auth::actAs(['id' => $link['user_id'], 'role' => $link['role'], 'display_name' => $link['display_name']]);
        $config  = require __DIR__ . '/config/config.php';
        $maxSize = (int) $config['max_upload_size'];
        $stmt = Database::get()->prepare(
            $link['task_id'] !== null
                ? 'SELECT t.title, c.title AS card FROM tasks t JOIN cards c ON c.id = t.card_id WHERE t.id = :id'
                : 'SELECT c.title, NULL AS card FROM cards c WHERE c.id = :id'
        );
        $stmt->execute(['id' => $link['task_id'] ?? $link['card_id']]);
        $place = $stmt->fetch();
    }

    if ($isPost) {
        if (!$link) upload_json(410, ['error' => 'This upload link has expired. Ask your assistant for a new one.']);
        $files = upload_files();
        if (!$files) {
            // PHP drops the whole body when it is over post_max_size.
            $tooLarge = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && !$_POST;
            upload_json($tooLarge ? 413 : 400, ['error' => 'No file received. Send it as the multipart field "file".']);
        }

        $target = UploadLinks::target($link);
        $on     = isset($target['task_id']) ? 'task' : 'card';
        $out    = [];
        $saved  = 0;
        foreach ($files as $file) {
            $name = (string) $file['name'];
            $slot = false;
            try {
                if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                    throw new InternalCallException('The file did not arrive in full, or it is larger than the server accepts', 400);
                }
                if ($file['size'] > $maxSize) {
                    throw new InternalCallException('File exceeds maximum size of ' . floor($maxSize / 1048576) . ' MB', 400);
                }
                $slot = UploadLinks::takeSlot((int) $link['id']);
                if (!$slot) throw new InternalCallException('This link has reached its limit of ' . UploadLinks::MAX_FILES . ' files', 400);

                $row = FileIntake::store($target, $file['tmp_name'], $name);
                if ($row['repeated']) UploadLinks::returnSlot((int) $link['id']);
                $saved++;
                $out[] = [
                    'file_id' => $on . '-' . $row['id'], 'name' => $row['original_name'],
                    'type' => $row['mime_type'], 'size_bytes' => (int) $row['file_size'],
                ] + ($row['repeated'] ? ['note' => 'Already attached a moment ago, not added again'] : []);
            } catch (InternalCallException $e) {
                if ($slot) UploadLinks::returnSlot((int) $link['id']);
                $out[] = ['name' => $name, 'error' => $e->getMessage()];
            }
        }
        upload_json($saved ? 200 : 400, ['success' => $saved === count($files), 'files' => $out] + $target);
    }
} catch (Throwable $e) {
    error_log('upload.php failed: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    if ($isPost) upload_json(500, ['error' => 'Something went wrong on the server. Check the card before trying again.']);
    $link = null;
}

if (!$link) http_response_code(410);
$h = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add files - BravoCollab</title>
    <link rel="icon" type="image/png" href="public/img/favicon.png">
    <style nonce="<?php echo $nonce; ?>">
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #f4f5f7; color: #172b4d; line-height: 1.5; }
        header { background: #F16820; color: #fff; padding: 12px 16px; font-weight: 700; }
        main { max-width: 560px; margin: 24px auto; padding: 0 16px; }
        .box { background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,.1); padding: 24px; }
        h1 { margin: 0 0 6px; font-size: 1.4rem; }
        p { margin: 0 0 16px; color: #5e6c84; overflow-wrap: anywhere; }
        p strong { color: #172b4d; }
        .drop { display: block; border: 2px dashed #97a0af; border-radius: 8px; padding: 32px 16px; text-align: center; cursor: pointer; }
        .drop:hover, .drop.over, .drop:focus-within { border-color: #0c66e4; background: #f0f6ff; }
        .drop b { display: block; font-size: 1.05rem; }
        .drop span { color: #5e6c84; font-size: .9rem; }
        .drop input { position: absolute; width: 1px; height: 1px; opacity: 0; }
        ul { list-style: none; margin: 16px 0 0; padding: 0; }
        li { padding: 10px 0; border-top: 1px solid #dfe1e6; }
        li div { display: flex; gap: 12px; justify-content: space-between; }
        li .name { overflow-wrap: anywhere; }
        li .state { flex-shrink: 0; color: #5e6c84; }
        li.ok .state { color: #216e4e; font-weight: 600; }
        li.bad .state { color: #ae2a19; font-weight: 600; }
        li small { color: #ae2a19; }
        .fine { font-size: .85rem; margin: 16px 0 0; }
    </style>
</head>
<body>
<header>BravoCollab</header>
<main>
    <div class="box">
    <?php if (!$link || !$place): ?>
        <h1>This link has expired</h1>
        <p>Upload links work for one hour. Ask your AI assistant for a new one, or add the files on the card in BravoCollab.</p>
    <?php else: ?>
        <h1>Add files</h1>
        <p>They will be attached to the <?php echo $link['task_id'] !== null ? 'task' : 'card'; ?>
            <strong><?php echo $h($place['title']); ?></strong><?php
            if ($place['card'] !== null) echo ' on the card <strong>' . $h($place['card']) . '</strong>';
            if ($link['comment_id'] !== null) echo ', under a comment'; ?>,
            in the name of <?php echo $h($link['display_name']); ?>.</p>
        <label class="drop" id="drop">
            <b>Choose files or drop them here</b>
            <span>Up to <?php echo UploadLinks::MAX_FILES; ?> files, <?php echo (int) floor($maxSize / 1048576); ?> MB each</span>
            <input type="file" id="files" multiple>
        </label>
        <ul id="list" aria-live="polite"></ul>
        <p class="fine">No sign-in needed. The link works until <?php
            echo (new DateTime($link['expires_at']))->format('H:i'); ?>; don't share it with others.</p>
    <?php endif; ?>
    </div>
</main>
<?php if ($link && $place): ?>
<script nonce="<?php echo $nonce; ?>">
(function () {
    const input = document.getElementById('files');
    const drop  = document.getElementById('drop');
    const list  = document.getElementById('list');
    const queue = [];
    let busy = false;

    function add(files) {
        for (const file of files) {
            const li = document.createElement('li');
            li.innerHTML = '<div><span class="name"></span><span class="state">Waiting</span></div>';
            li.querySelector('.name').textContent = file.name;
            list.append(li);
            queue.push({ file, li });
        }
        next();
    }

    function finish(li, error) {
        li.className = error ? 'bad' : 'ok';
        li.querySelector('.state').textContent = error ? 'Not added' : 'Added';
        if (error) {
            const small = document.createElement('small');
            small.textContent = error;
            li.append(small);
        }
        busy = false;
        next();
    }

    function next() {
        if (busy || !queue.length) return;
        busy = true;
        const { file, li } = queue.shift();
        const state = li.querySelector('.state');
        const body = new FormData();
        body.append('file', file);
        const xhr = new XMLHttpRequest();
        xhr.open('POST', window.location.href);
        xhr.upload.onprogress = (e) => {
            if (e.lengthComputable) state.textContent = Math.round(e.loaded / e.total * 100) + '%';
        };
        xhr.onload = () => {
            let r = {};
            try { r = JSON.parse(xhr.responseText); } catch (e) { /* not our answer */ }
            const f = (r.files || [])[0];
            finish(li, f && f.file_id ? '' : ((f && f.error) || r.error || 'The server refused the file (' + xhr.status + ')'));
        };
        xhr.onerror = () => finish(li, 'Connection problem. Try again.');
        xhr.send(body);
    }

    input.addEventListener('change', () => { add(input.files); input.value = ''; });
    window.addEventListener('dragover', (e) => { e.preventDefault(); drop.classList.add('over'); });
    window.addEventListener('dragleave', (e) => { if (!e.relatedTarget) drop.classList.remove('over'); });
    window.addEventListener('drop', (e) => {
        e.preventDefault();
        drop.classList.remove('over');
        add(e.dataTransfer.files);
    });
    window.addEventListener('beforeunload', (e) => { if (busy) e.preventDefault(); });
})();
</script>
<?php endif; ?>
</body>
</html>
