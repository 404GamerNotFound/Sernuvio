<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\ApiTokenRepository;
use Sernuvio\Repositories\NotificationRepository;
use Sernuvio\Repositories\PasswordResetRepository;
use Sernuvio\Repositories\SessionRepository;
use Sernuvio\Repositories\UserRepository;
use Throwable;

/**
 * Passwort zurücksetzen per Link in der E-Mail.
 *
 * Die Antwort an den Besucher ist immer dieselbe, ob es ein Konto gibt oder
 * nicht. Der Versand nutzt die SMTP-Einstellungen der Benachrichtigungen; ohne
 * die und ohne eingetragene Adresse (app.url) ist die Funktion abgeschaltet.
 * Aus der Anfrage kommt die Adresse nie: Den Host-Header bestimmt der Absender,
 * und der Schlüssel im Link landete sonst auf einem fremden Server.
 */
final class PasswordReset
{
    /** Ist ein Versand möglich, damit der Link ankommt? */
    public static function available(): bool
    {
        return self::url() !== '' && self::smtp() !== null;
    }

    private static function url(): string
    {
        return rtrim(trim((string) App::config('url', '')), '/');
    }

    /**
     * Dasselbe, aber erst nach der Antwort: Sonst verriete die Dauer des Versands, welche Konten es gibt.
     */
    public static function requestLater(string $email): void
    {
        register_shutdown_function(static function () use ($email): void {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            self::request($email);
        });
    }

    /** Schickt den Link, wenn das Konto existiert und das Limit nicht erreicht ist. */
    public static function request(string $email): void
    {
        $email = trim($email);
        $user = $email === '' ? null : (new UserRepository())->findByEmail($email);
        if ($user === null || !self::available()) {
            return;
        }

        $repository = new PasswordResetRepository();
        if ($repository->recentCount((int) $user['id']) >= PasswordResetRepository::MAX_PER_HOUR) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $repository->create((int) $user['id'], self::hash($token));

        $url = self::url() . '/password/reset?token=' . $token;
        try {
            Mailer::send(
                self::smtp() ?? [],
                (string) $user['email'],
                t('reset.mail_subject'),
                t('reset.mail_body', ['minutes' => PasswordResetRepository::LIFETIME_MINUTES, 'url' => $url])
            );
        } catch (Throwable $fehler) {
            // Der Besucher bekommt trotzdem dieselbe Meldung; die Ursache bleibt im Protokoll.
            error_log('Passwort zurücksetzen: Versand fehlgeschlagen: ' . $fehler->getMessage());
        }
    }

    /** Das Konto zu einem Schlüssel aus dem Link, oder null bei ungültig, benutzt oder abgelaufen. @return array<string, mixed>|null */
    public static function verify(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        return (new PasswordResetRepository())->findActive(self::hash($token));
    }

    /** Das neue Passwort setzen, alle Sitzungen des Kontos beenden und den Link verbrauchen. */
    public static function complete(string $token, string $passwordHash): bool
    {
        $konto = self::verify($token);
        if ($konto === null) {
            return false;
        }

        $repository = new PasswordResetRepository();
        if (!$repository->consume(self::hash($token))) {
            return false;
        }

        $userId = (int) $konto['user_id'];
        (new UserRepository())->updatePassword($userId, $passwordHash);
        (new SessionRepository())->deleteAll($userId);
        (new ApiTokenRepository())->deleteAll($userId);
        $repository->invalidateOpen($userId);

        return true;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Versandeinstellungen, oder null, wenn keine nutzbaren hinterlegt sind. @return array<string, mixed>|null */
    private static function smtp(): ?array
    {
        $einstellungen = (new NotificationRepository())->settings();
        if (trim((string) ($einstellungen['smtp_host'] ?? '')) === ''
            || trim((string) ($einstellungen['from_address'] ?? '')) === '') {
            return null;
        }

        $kennwort = (string) ($einstellungen['smtp_password'] ?? '');

        return [
            'host' => (string) $einstellungen['smtp_host'],
            'port' => (int) ($einstellungen['smtp_port'] ?? 587),
            'encryption' => (string) ($einstellungen['smtp_encryption'] ?? 'starttls'),
            'user' => (string) ($einstellungen['smtp_user'] ?? ''),
            'password' => $kennwort === '' ? '' : Crypto::decrypt($kennwort),
            'from' => (string) $einstellungen['from_address'],
        ];
    }
}
