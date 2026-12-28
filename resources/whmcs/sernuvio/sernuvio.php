<?php
/**
 * WHMCS-Servermodul für Sernuvio. Gehört in WHMCS nach modules/servers/sernuvio/sernuvio.php; Anleitung in docs/whmcs.md.
 * Es spricht nur die REST-API des Panels (/api/v1) und läuft in WHMCS, nicht im Panel.
 *
 * Server in WHMCS: Hostname und Port des Panels, im Feld „Access Hash“ der API-Schlüssel (svt_…). In einer zweiten Zeile
 * darf sha256//… stehen: der öffentliche Schlüssel eines selbst ausgestellten Zertifikats. Ohne ihn muss es gültig sein.
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

function sernuvio_MetaData()
{
    return ['DisplayName' => 'Sernuvio', 'APIVersion' => '1.1', 'RequiresServer' => true, 'DefaultSSLPort' => '8443',
        'ServiceSingleSignOnLabel' => 'Login to control panel'];
}

function sernuvio_ConfigOptions()
{
    return [
        'Plan' => ['Type' => 'text', 'Size' => '30', 'Description' => 'Name of the plan in Sernuvio'],
        'Create website' => ['Type' => 'yesno', 'Description' => 'Create the ordered domain as a website right away'],
        'Delete data' => ['Type' => 'yesno', 'Description' => 'On termination delete websites, databases, mailboxes and DNS zones. Without it, termination fails while the account still has websites'],
    ];
}

/** Adresse und Zugang aus den Servereinstellungen. */
function sernuvio_connection(array $params)
{
    $lines = preg_split('/\s+/', trim((string) ($params['serveraccesshash'] ?? ''))) ?: [];
    $host = trim((string) ($params['serverhostname'] ?? '')) ?: trim((string) ($params['serverip'] ?? ''));

    return [
        'url' => 'https://' . $host . ':' . ((int) ($params['serverport'] ?? 0) ?: 8443) . '/api/v1',
        'token' => (string) ($lines[0] ?? ''),
        'pin' => preg_match('~^sha256//[A-Za-z0-9+/]{43}=$~D', (string) ($lines[1] ?? '')) === 1 ? $lines[1] : '',
    ];
}

/** @throws RuntimeException mit der Meldung des Panels, der Code ist der HTTP-Status */
function sernuvio_call(array $params, $method, $path, ?array $body = null)
{
    $c = sernuvio_connection($params);
    if (strpos($c['token'], 'svt_') !== 0) {
        throw new RuntimeException('The access hash of the server must be a Sernuvio API key (svt_...).');
    }
    $curl = curl_init($c['url'] . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 300,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        // Mit festem Schlüssel zählt nur er; sonst wird das Zertifikat ganz normal geprüft
        CURLOPT_SSL_VERIFYPEER => $c['pin'] === '', CURLOPT_SSL_VERIFYHOST => $c['pin'] === '' ? 2 : 0,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $c['token'], 'Content-Type: application/json', 'Accept: application/json'],
    ]);
    if ($c['pin'] !== '') {
        curl_setopt($curl, CURLOPT_PINNEDPUBLICKEY, $c['pin']);
    }
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode((object) $body));
    }
    $answer = curl_exec($curl);
    $error = curl_error($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if (function_exists('logModuleCall')) {
        $log = $body ?? [];
        logModuleCall('sernuvio', $method . ' ' . $path, $log, is_string($answer) ? $answer : $error, null, array_filter([$c['token'], (string) ($body['password'] ?? '')]));
    }
    $data = is_string($answer) ? json_decode($answer, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($data)) {
        throw new RuntimeException((string) ($data['error']['message'] ?? ($error ?: 'HTTP ' . $status)), $status);
    }

    return $data['data'] ?? null;
}

/** Konto dieser Bestellung. Der Benutzername in WHMCS ist die E-Mail-Adresse des Kontos im Panel. */
function sernuvio_customer(array $params)
{
    $email = trim((string) ($params['username'] ?? ''));
    $found = $email === '' ? [] : sernuvio_call($params, 'GET', '/customers?email=' . rawurlencode($email));
    if (!isset($found[0]['id'])) {
        throw new RuntimeException('No account "' . $email . '" in Sernuvio.');
    }

    return $found[0];
}

function sernuvio_run(callable $do)
{
    try {
        $notes = $do();

        // Hinweise stehen im Modulprotokoll; für WHMCS zählt, dass es geklappt hat
        return is_string($notes) ? $notes : 'success';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

function sernuvio_TestConnection(array $params)
{
    try {
        sernuvio_call($params, 'GET', '/plans');

        return ['success' => true, 'error' => ''];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/** Adresse für ein weiteres Paket derselben Person: Ein Konto im Panel hat genau ein Paket. */
function sernuvio_secondEmail($email, $serviceId)
{
    $at = strrpos($email, '@');

    return substr($email, 0, $at) . '+' . (int) $serviceId . substr($email, $at);
}

function sernuvio_CreateAccount(array $params)
{
    return sernuvio_run(static function () use ($params) {
        $client = $params['clientsdetails'];
        $email = trim((string) $client['email']);
        $body = ['email' => $email, 'name' => mb_substr(trim((string) ($client['fullname'] ?? ($client['firstname'] . ' ' . $client['lastname']))) ?: $email, 0, 100),
            'password' => (string) $params['password'], 'plan' => (string) $params['configoption1']];
        try {
            $account = sernuvio_call($params, 'POST', '/customers', $body);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 409 || strpos($email, '@') === false) {
                throw $e;
            }
            // 409 heißt vergeben oder abgelehnt. Eine Ablehnung wiederholt sich beim zweiten Versuch und kommt dann an
            $body['email'] = sernuvio_secondEmail($email, $params['serviceid']);
            $account = sernuvio_call($params, 'POST', '/customers', $body);
        }
        $params['model']->serviceProperties->save(['username' => $account['email']]);
        if (($params['configoption2'] ?? '') === 'on' && trim((string) $params['domain']) !== '') {
            $site = sernuvio_call($params, 'POST', '/websites', ['customer_id' => $account['id'], 'domain' => strtolower(trim((string) $params['domain']))]);
            if (($site['problem'] ?? '') !== '') {
                return 'Account created, but the website is not ready yet: ' . $site['problem'];
            }
        }

        return null;
    });
}

function sernuvio_SuspendAccount(array $params)
{
    return sernuvio_run(static function () use ($params) {
        sernuvio_call($params, 'POST', '/customers/' . (int) sernuvio_customer($params)['id'] . '/suspend', ['reason' => (string) ($params['suspendreason'] ?? '')]);
    });
}

function sernuvio_UnsuspendAccount(array $params)
{
    return sernuvio_run(static function () use ($params) {
        sernuvio_call($params, 'POST', '/customers/' . (int) sernuvio_customer($params)['id'] . '/unsuspend', []);
    });
}

function sernuvio_TerminateAccount(array $params)
{
    return sernuvio_run(static function () use ($params) {
        $account = sernuvio_customer($params);
        sernuvio_call($params, 'POST', '/customers/' . (int) $account['id'] . '/delete',
            ['confirm' => $account['email'], 'purge' => ($params['configoption3'] ?? '') === 'on']);
    });
}

function sernuvio_ChangePassword(array $params)
{
    return sernuvio_run(static function () use ($params) {
        sernuvio_call($params, 'POST', '/customers/' . (int) sernuvio_customer($params)['id'] . '/password', ['password' => (string) $params['password']]);
    });
}

function sernuvio_ChangePackage(array $params)
{
    return sernuvio_run(static function () use ($params) {
        sernuvio_call($params, 'POST', '/customers/' . (int) sernuvio_customer($params)['id'] . '/plan', ['plan' => (string) $params['configoption1']]);
    });
}

function sernuvio_ServiceSingleSignOn(array $params)
{
    try {
        $link = sernuvio_call($params, 'POST', '/customers/' . (int) sernuvio_customer($params)['id'] . '/login', []);

        return ['success' => true, 'redirectTo' => $link['url']];
    } catch (Throwable $e) {
        return ['success' => false, 'errorMsg' => $e->getMessage()];
    }
}

/** Täglich von WHMCS: Speicherplatz und Traffic in MB. */
function sernuvio_UsageUpdate(array $params)
{
    try {
        foreach (sernuvio_call($params, 'GET', '/customers') as $row) {
            $service = \WHMCS\Database\Capsule::table('tblhosting')->where('server', $params['serverid'])->where('username', $row['email'])->first();
            if ($service === null) {
                continue;
            }
            $usage = sernuvio_call($params, 'GET', '/customers/' . (int) $row['id'])['usage'];
            $mb = static fn ($bytes) => (int) round($bytes / 1048576);
            \WHMCS\Database\Capsule::table('tblhosting')->where('id', $service->id)->update([
                'diskusage' => $mb($usage['disk']['used']), 'disklimit' => $mb($usage['disk']['limit']),
                'bwusage' => $mb($usage['traffic']['used']), 'bwlimit' => $mb($usage['traffic']['limit']), 'lastupdate' => date('Y-m-d H:i:s'),
            ]);
        }
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return 'success';
}
