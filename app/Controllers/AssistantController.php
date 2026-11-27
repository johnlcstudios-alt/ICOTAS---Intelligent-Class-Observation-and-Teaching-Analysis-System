<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\RateLimiter;
use App\Services\DeanAssistantService;

/**
 * ICOTAS Assistant — conversational helper for Deans and Academic Heads.
 *
 * The page renders the full-screen assistant; the JSON API powers both this
 * page and the floating widget available on every administrative screen.
 * Access is restricted to administrative roles, rate-limited, and every
 * question is audit-logged (question text only — never response data).
 */
final class AssistantController extends BaseController
{
    public function index(): void
    {
        Auth::requireAdmin();
        $service = new DeanAssistantService();

        $this->view('dean/assistant/index', [
            'pageTitle' => 'ICOTAS Assistant',
            'starters'  => $service->starters(),
        ]);
    }

    public function send(): void
    {
        $this->requirePost();
        Auth::requireAdmin();

        if (RateLimiter::tooMany('assistant.ask', 90, 300)) {
            $this->json(['ok' => false, 'message' => 'You are sending questions very quickly. Please pause for a few minutes.'], 429);
        }

        $payload = $this->postArray('payload');
        $message = '';
        if (isset($payload['message']) && is_string($payload['message'])) {
            $message = trim($payload['message']);
        } elseif (isset($_POST['message']) && is_string($_POST['message'])) {
            $message = trim((string) $_POST['message']);
        }

        if ($message === '') {
            $this->json(['ok' => false, 'message' => 'Type a question first.'], 422);
        }
        if (mb_strlen($message) > 500) {
            $message = mb_substr($message, 0, 500);
        }

        $service = new DeanAssistantService();
        $reply = $service->respond($message);

        // Audit the interaction (question + intent only; never student data).
        $this->audit(
            'assistant.query',
            'assistant',
            null,
            str_limit('Intent ' . ($reply['intent'] ?? 'unknown') . ': ' . $message, 300)
        );

        $this->json([
            'ok'      => true,
            'text'    => $reply['text'],
            'actions' => array_values($reply['actions'] ?? []),
            'chips'   => array_values($reply['chips'] ?? []),
            'intent'  => $reply['intent'] ?? 'unknown',
        ]);
    }
}