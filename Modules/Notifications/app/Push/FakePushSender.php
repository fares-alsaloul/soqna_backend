<?php

namespace Modules\Notifications\Push;

/**
 * The default sender until a Firebase service account is configured (D-127): keeps what would have been sent in
 * memory, so tests can read it, and never calls the network. Can be told to fail, to test retries.
 */
class FakePushSender implements PushSender
{
    /** @var list<array{token: string, title: string, body: string, data: array<string, string>}> */
    public array $sent = [];

    /** @var list<string> tokens the provider would report as no longer valid */
    public array $invalid = [];

    /** Number of calls that throw a temporary failure before succeeding. */
    public int $failTimes = 0;

    public function send(string $token, string $title, string $body, array $data): bool
    {
        if ($this->failTimes > 0) {
            $this->failTimes--;
            throw new PushTemporaryFailure('fake temporary failure');
        }
        if (in_array($token, $this->invalid, true)) {
            return false;
        }
        $this->sent[] = ['token' => $token, 'title' => $title, 'body' => $body, 'data' => $data];

        return true;
    }
}
