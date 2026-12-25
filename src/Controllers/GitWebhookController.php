<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\GitManager;
use Sernuvio\Core\GitWebhook;
use Sernuvio\Core\HostedSite;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Empfängt Pushes vom Git-Dienst und stößt das Veröffentlichen an.
 *
 * Die Route ist ohne Anmeldung und ohne CSRF-Feld erreichbar, weil der Git-Dienst sie
 * aufruft. Angenommen wird nur eine Anfrage mit gültiger Signatur.
 */
final class GitWebhookController
{
    public function receive(array $params = []): void
    {
        if (!GitManager::isEnabled()) {
            $this->answer(404, 'disabled');
        }

        $body = (string) file_get_contents('php://input', false, null, 0, GitWebhook::MAX_BODY + 1);
        [$status, $text] = GitWebhook::handle((int) ($params['id'] ?? 0), $body,
            (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''), (string) ($_SERVER['HTTP_X_GITHUB_EVENT'] ?? ''));
        $this->answer($status, $text);
    }

    /**
     * Webhook für eine Webseite auf einem Hosting-Knoten. Geheimnis und Klon
     * liegen dort; der Hauptserver reicht den Aufruf über die signierte Leitung
     * weiter und gibt die Antwort des Knotens zurück. Vorher nur, was ohne
     * Geheimnis geht: Webseite auf einem Knoten, Größe, Form der Signatur.
     */
    public function receiveHosted(array $params = []): void
    {
        if (!GitManager::isEnabled()) {
            $this->answer(404, 'disabled');
        }
        $site = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        if ($site === null || $site['hosting_server_id'] === null || $site['status'] !== 'active'
            || !HostedSite::validKey($site['hosting_key'] ?? null)) {
            $this->answer(404, 'not found');
        }
        $body = (string) file_get_contents('php://input', false, null, 0, GitWebhook::MAX_BODY + 1);
        if (strlen($body) > GitWebhook::MAX_BODY) {
            $this->answer(413, 'too large');
        }
        $signature = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
        if (preg_match('/^sha256=[a-f0-9]{64}$/D', $signature) !== 1) {
            $this->answer(403, 'invalid signature');
        }
        $event = (string) ($_SERVER['HTTP_X_GITHUB_EVENT'] ?? '');
        try {
            $answer = ClusterHosting::request($site, 'git-webhook', ['body' => base64_encode($body),
                'signature' => $signature, 'event' => substr($event, 0, 40)], 4, 20);
        } catch (RuntimeException) {
            $this->answer(502, 'node unavailable');
        }
        $status = $answer['status'] ?? 502;
        $text = $answer['text'] ?? '';
        $this->answer(is_int($status) && $status >= 200 && $status < 600 ? $status : 502,
            is_string($text) && preg_match('/^[a-z ]{1,40}$/D', $text) === 1 ? $text : 'node error');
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
