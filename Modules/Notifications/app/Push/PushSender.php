<?php

namespace Modules\Notifications\Push;

/**
 * Sends one push to one device token (P18, D-127).
 *
 * Returns true when delivered to the provider, false when the token is no longer valid (it is then deleted).
 * Throws PushTemporaryFailure for anything worth retrying (rate limit, provider down, network).
 */
interface PushSender
{
    /** @param  array<string, string>  $data  deep-link data; FCM accepts string values only */
    public function send(string $token, string $title, string $body, array $data): bool;
}
