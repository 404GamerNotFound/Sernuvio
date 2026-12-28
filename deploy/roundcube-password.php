<?php

/**
 * Sernuvio: Kennwort des Postfachs aus dem Webmail heraus ändern (Treiber für das Roundcube-Plugin „password“).
 *
 * Die Kennwörter verwaltet das Panel. Es prüft das bisherige noch einmal selbst, deshalb braucht Roundcube kein
 * Geheimnis. Gefragt wird derselbe Webserver, der diese Seite ausliefert, über seine eigene Adresse: Der öffentliche
 * Name führt hinter einem Router oft nicht zurück, und das Zertifikat ist dort meist selbst ausgestellt. Die Verbindung
 * verlässt den Server nicht.
 */
class rcube_sernuvio_password
{
    public function save($curpass, $newpass, $username)
    {
        $port = (int) ($_SERVER['SERVER_PORT'] ?? 443);
        $address = (string) ($_SERVER['SERVER_ADDR'] ?? '127.0.0.1');
        $address = strpos($address, ':') !== false ? '[' . trim($address, '[]') . ']' : $address;
        $https = !in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['', 'off'], true);
        $host = preg_replace('/[^A-Za-z0-9.-]/', '', (string) ($_SERVER['SERVER_NAME'] ?? ''));
        $host = $host === '' ? 'localhost' : $host;

        $request = curl_init(($https ? 'https' : 'http') . '://' . $host . ':' . $port . '/mail/password');
        curl_setopt_array($request, [
            CURLOPT_CONNECT_TO => ['::' . $address . ':' . $port],
            CURLOPT_POSTFIELDS => http_build_query(['address' => $username, 'current' => $curpass, 'new' => $newpass]),
            CURLOPT_HTTPHEADER => ['Accept-Language: ' . preg_replace('/[^A-Za-z0-9,;=.* -]/', '', (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'en'))],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $body = curl_exec($request);
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        $answer = is_string($body) ? json_decode($body, true) : null;

        if ($status === 200 && is_array($answer) && ($answer['ok'] ?? false) === true) {
            return PASSWORD_SUCCESS;
        }
        if (is_array($answer) && is_string($answer['message'] ?? null)) {
            return ['code' => PASSWORD_ERROR, 'message' => $answer['message']];
        }

        return PASSWORD_CONNECT_ERROR;
    }
}
