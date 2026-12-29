<?php
require_once __DIR__ . '/../../core/OAuthServer.php';
$mcpUrl      = OAuthServer::resource();
$connections = OAuthServer::connectionsFor(Auth::userId());
?>
<div class="settings-page">
    <div class="settings-card">
        <h1>AI assistants</h1>
        <p class="settings-lede">
            Connect Claude or ChatGPT to your BravoCollab account, then ask things like
            &ldquo;what is due this week?&rdquo; or &ldquo;make a card for the Saturday stand and
            assign it to me&rdquo;. The assistant sees only what you can see.
        </p>

        <h2 class="ai-heading">Server address</h2>
        <div class="ai-url">
            <input type="text" id="mcpUrl" readonly aria-label="Server address" value="<?php echo htmlspecialchars($mcpUrl, ENT_QUOTES); ?>">
            <button type="button" class="btn btn-primary" id="copyMcpUrl">Copy</button>
        </div>

        <h2 class="ai-heading">Claude</h2>
        <p class="ai-note">Works on every plan. The free plan allows one custom connector.</p>
        <ol class="ai-steps">
            <li>On a computer, open <a href="https://claude.ai/customize/connectors" target="_blank" rel="noopener">claude.ai/customize/connectors</a>.</li>
            <li>Click <strong>+ Add</strong>, then <strong>Add custom connector</strong>.</li>
            <li>Paste the server address and click <strong>Continue</strong>.</li>
            <li>Name it <strong>BravoCollab</strong>. If asked for a sign-in method, choose <strong>OAuth</strong> and <strong>Automatic registration (DCR)</strong>. Click <strong>Add</strong>.</li>
            <li>Click <strong>Connect</strong>, sign in to BravoCollab and click <strong>Allow</strong>.</li>
            <li>In a chat, check under <strong>+</strong> &rarr; <strong>Connectors</strong> that BravoCollab is on.</li>
        </ol>

        <h2 class="ai-heading">ChatGPT</h2>
        <p class="ai-note">
            OpenAI offers custom servers on Business, Enterprise and Edu workspaces, in the browser.
            On Business, a workspace admin has to add it. If you don't see the option, use Claude.
        </p>
        <ol class="ai-steps">
            <li>Open <a href="https://chatgpt.com/plugins" target="_blank" rel="noopener">chatgpt.com/plugins</a>.</li>
            <li>Click <strong>+</strong>, then <strong>Add custom MCP server</strong>.</li>
            <li>Name it <strong>BravoCollab</strong>, paste the server address and choose <strong>OAuth</strong>.</li>
            <li>Accept the warning and click <strong>Create as a plugin</strong>.</li>
            <li>Install it, sign in to BravoCollab and click <strong>Allow</strong>.</li>
            <li>In a new chat, type <strong>@</strong> and pick BravoCollab.</li>
        </ol>

        <h2 class="ai-heading">Adding files</h2>
        <p class="ai-note">
            Ask the assistant to put a photo or document on a card. ChatGPT can attach files from the chat itself.
            Otherwise the assistant gives you a link that works for one hour: open it and drop the files, no sign-in needed.
        </p>

        <h2 class="ai-heading">Your connections</h2>
        <?php if (!$connections): ?>
            <p class="ai-note">Nothing connected yet.</p>
        <?php endif; ?>
        <?php foreach ($connections as $c): ?>
            <div class="ai-connection">
                <div>
                    <strong><?php echo htmlspecialchars($c['app_name']); ?></strong>
                    <span><?php echo strpos($c['scope'], OAuthServer::SCOPE_WRITE) !== false ? 'Read and edit' : 'Read only'; ?>
                        &middot; connected <?php echo date('M j, Y', strtotime($c['created_at'])); ?>
                        &middot; <?php echo $c['last_used_at'] ? 'last used ' . date('M j, H:i', strtotime($c['last_used_at'])) : 'not used yet'; ?></span>
                </div>
                <button type="button" class="btn btn-secondary" data-disconnect="<?php echo (int) $c['id']; ?>">Disconnect</button>
            </div>
        <?php endforeach; ?>

        <p class="settings-fineprint">
            Whatever the assistant reads from BravoCollab, including attached files and images, is sent to Anthropic (Claude) or OpenAI (ChatGPT).
            Changes it makes appear under your name. It cannot delete anything.
        </p>
    </div>
</div>

<style>
.settings-page { max-width: 720px; margin: 24px auto; padding: 0 16px; }
.settings-card { background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); padding: 28px; }
.settings-card h1 { margin: 0 0 12px; font-size: 1.5714rem; color: #172b4d; }
.settings-lede { color: #5e6c84; line-height: 1.5; margin: 0 0 18px; }
.settings-fineprint { color: #5e6c84; font-size: 0.8571rem; margin: 22px 0 0; line-height: 1.5; }
.ai-heading { font-size: 1.1429rem; color: #172b4d; margin: 24px 0 8px; }
.ai-note { color: #5e6c84; line-height: 1.5; margin: 0 0 8px; }
.ai-steps { margin: 0; padding-left: 22px; line-height: 1.7; }
.ai-url { display: flex; gap: 8px; }
.ai-url input { flex: 1; min-width: 0; padding: 8px 10px; border: 1px solid #DFE1E6; border-radius: 4px; font-family: monospace; font-size: 1rem; }
.ai-connection { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 12px 14px; background: #F4F5F7; border-radius: 6px; margin-bottom: 8px; }
.ai-connection strong { display: block; color: #172b4d; }
.ai-connection span { color: #5e6c84; font-size: 0.9286rem; }
</style>

<script>
document.getElementById('copyMcpUrl').addEventListener('click', async () => {
    const input = document.getElementById('mcpUrl');
    try {
        await navigator.clipboard.writeText(input.value);
        App.showToast('Copied', 'success');
    } catch (e) {
        input.select();
        App.showToast('Press Ctrl+C to copy', 'error');
    }
});
document.querySelectorAll('[data-disconnect]').forEach((btn) => btn.addEventListener('click', async () => {
    btn.disabled = true;
    try {
        await App.api('ai.disconnect', { id: Number(btn.dataset.disconnect) });
        window.location.reload();
    } catch (e) {
        btn.disabled = false;
        App.showToast(e.message || 'Failed to disconnect', 'error');
    }
}));
</script>
