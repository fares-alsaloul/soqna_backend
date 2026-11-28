<?php

/*
| Trusted proxies (approved by the owner on 2026-11-27, with D-159).
|
| The web store's server calls this API for every shopper, so without this all of them would share its IP for
| rate limits, the audit log and referral click counting. List here only the store server (and any reverse proxy
| in front of this API), as IPs or CIDR ranges separated by commas. Only X-Forwarded-For and X-Forwarded-Proto are
| read from them (bootstrap/app.php), and the client is the right-most address that is not a trusted proxy.
|
| Empty (the default) trusts nobody: forwarded headers are ignored. "*" is refused on purpose, because it would let
| any caller choose its own IP and get around the rate limits.
*/

$proxies = array_values(array_filter(
    array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', ''))),
    fn (string $ip): bool => $ip !== '' && $ip !== '*' && $ip !== '**',
));

return [
    'proxies' => $proxies === [] ? null : $proxies,
];
