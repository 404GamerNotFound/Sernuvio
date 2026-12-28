<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Input;
use Sernuvio\Core\MailActions;
use Sernuvio\Core\Response;

/**
 * Kennwort eines Postfachs ändern, aufgerufen vom Webmail (deploy/roundcube-password.php).
 *
 * Ohne Anmeldung am Panel: Wer das bisherige Kennwort kennt, darf es ändern, mehr nicht. Durchprobieren verhindert
 * MailActions::changeOwnPassword() mit derselben Sperre wie bei der Anmeldung.
 */
final class MailboxPasswordController
{
    public function change(array $params = []): void
    {
        try {
            MailActions::changeOwnPassword(Input::raw('address'), Input::raw('current'), Input::raw('new'));
        } catch (RuntimeException $fehler) {
            Response::json(['ok' => false, 'message' => $fehler->getMessage()], 422);

            return;
        }
        Response::json(['ok' => true]);
    }
}
