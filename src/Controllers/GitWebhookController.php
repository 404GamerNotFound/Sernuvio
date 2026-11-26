<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\GitManager;
use Sernuvio\Core\GitWebhook;
use Sernuvio\Repositories\GitRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Empfängt Pushes vom Git-Dienst und stößt das Veröffentlichen an.
 *
 * Die Route ist ohne Anmeldung und ohne CSRF-Feld erreichbar, weil der Git-Dienst sie
 * aufruft. Angenommen wird nur eine Anfrage mit gültiger Signatur.
 */
final class GitWebhookController
{
    private const MAX_BODY = 1048576;

    public function receive(array $params = []): void
    {
        if (!GitManager::isEnabled()) {
            $this->answer(404, 'disabled');
        }

        $id = (int) ($params['id'] ?? 0);
        $repositories = new GitRepository();
        $verschluesselt = $repositories->webhookSecret($id);
        if ($verschluesselt === null || $verschluesselt === '') {
            $this->answer(404, 'not found');
        }

        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($body) > self::MAX_BODY) {
            $this->answer(413, 'too large');
        }

        $signatur = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
        if (!GitWebhook::signatureValid($body, $signatur, Crypto::decrypt($verschluesselt))) {
            $this->answer(403, 'invalid signature');
        }

        $ereignis = (string) ($_SERVER['HTTP_X_GITHUB_EVENT'] ?? '');
        if ($ereignis === 'ping') {
            $this->answer(200, 'pong');
        }
        if ($ereignis !== 'push') {
            $this->answer(202, 'ignored event');
        }

        $repository = $repositories->find($id);
        if ($repository === null || GitWebhook::pushedBranch($body) !== (string) $repository['branch']) {
            $this->answer(202, 'ignored branch');
        }

        $website = (new WebsiteRepository())->find((int) $repository['website_id']);
        $git = new GitManager();
        if ($website === null || !$git->isCloned($website)) {
            $this->answer(409, 'not cloned');
        }
        if ($git->hasUnfinishedJob($id)) {
            $this->answer(409, 'busy');
        }

        try {
            $git->createJob('update', $id);
            $git->startWorker();
        } catch (RuntimeException) {
            $this->answer(503, 'worker unavailable');
        }

        $this->answer(202, 'queued');
    }

    private function answer(int $status, string $text): never
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo $text . "\n";
        exit;
    }
}
