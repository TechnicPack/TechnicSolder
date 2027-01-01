<?php

/**
* Trusted proxies
*
* If your Solder instance runs behind a reverse proxy, you need to tell Laravel
* to trust it in order to process the headers the proxy sent (e.g. X-Forwarded-Proto).
* This ensures, among others, that Solder generates links with appropriate http/https schemes.
*
* It accepts comma-separated IP addresses or CIDR ranges.
* Example: '10.0.0.1,10.0.0.3,192.168.1.1/24'
*
* It is possible to use '*' to trust all hosts, use it only when direct access is blocked
* and the proxy strips or overwrites client-supplied forwarded headers!
*/

return [
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
