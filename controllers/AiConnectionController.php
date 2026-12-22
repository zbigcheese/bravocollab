<?php

require_once __DIR__ . '/../core/OAuthServer.php';

/** Settings → AI assistants: the user's own Claude / ChatGPT connections. */
class AiConnectionController extends Controller
{
    public function disconnect(): void
    {
        $this->requireAuth();
        $this->requirePost();
        $this->validateCSRF();

        $id = (int) ($this->getJSON()['id'] ?? 0);
        if (!OAuthServer::revokeForUser($id, Auth::userId())) {
            $this->json(['error' => 'Connection not found'], 404);
            return;
        }
        $this->json(['success' => true]);
    }
}
