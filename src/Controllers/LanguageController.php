<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Response;
use Sernuvio\Core\Translator;
use Sernuvio\Repositories\UserRepository;

final class LanguageController
{
    public function change(array $params = []): void
    {
        // Auch für E-Mails an dieses Konto
        if (Translator::set((string) ($params['locale'] ?? '')) && isset($_SESSION['user_id'])) {
            (new UserRepository())->rememberLocale((int) $_SESSION['user_id'], Translator::locale());
        }

        // Zur vorherigen Seite zurückkehren, aber nur innerhalb dieser
        // Anwendung: übernommen wird allein der Pfad des Verweises, und auch
        // der nur, wenn er wirklich ein Pfad ist (siehe Response::isLocalPath).
        $target = '/';
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');

        if ($referer !== '' && self::sameHost($referer)) {
            $pfad = (string) (parse_url($referer, PHP_URL_PATH) ?? '/');
            $abfrage = (string) (parse_url($referer, PHP_URL_QUERY) ?? '');

            if (Response::isLocalPath($pfad)) {
                $target = $pfad . ($abfrage === '' ? '' : '?' . $abfrage);
            }
        }

        Response::redirect($target);
    }

    /**
     * Zeigt der Verweis auf diese Installation?
     *
     * Verglichen werden beide Seiten ohne Port: `HTTP_HOST` enthält ihn
     * ("panel.example:8443"), der Verweis nach parse_url() nicht. Ohne diese
     * Angleichung schlug der Vergleich auf dem Port der Oberfläche immer
     * fehl — die Sprachwahl landete dann stets auf der Übersicht statt auf
     * der Seite, von der sie aufgerufen wurde.
     */
    private static function sameHost(string $referer): bool
    {
        $verweis = self::normalizeHost((string) (parse_url($referer, PHP_URL_HOST) ?? ''));
        $eigen = self::normalizeHost((string) ($_SERVER['HTTP_HOST'] ?? ''));

        return $verweis !== '' && $verweis === $eigen;
    }

    /** Kleingeschrieben, ohne Port, ohne Klammern um eine IPv6-Adresse. */
    private static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));

        if (str_starts_with($host, '[')) {
            $zu = strpos($host, ']');

            return $zu === false ? $host : substr($host, 1, $zu - 1);
        }

        $doppelpunkt = strrpos($host, ':');

        return $doppelpunkt === false ? $host : substr($host, 0, $doppelpunkt);
    }
}
