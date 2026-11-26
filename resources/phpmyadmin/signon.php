<?php
declare(strict_types=1);

// phpMyAdmin's signon plugin calls this after loading the request configuration.
function get_login_credentials(string $ignored): array
{
    return \Sernuvio\Core\PhpMyAdmin::credentials();
}
