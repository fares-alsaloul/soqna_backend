<?php

namespace Modules\Referrals\Listeners;

use Modules\Auth\Events\UserRegistered;
use Modules\Referrals\Services\VisitorService;

/** Links the anonymous visitor (and its referral attributions) to the account created with its token (P12). */
class LinkVisitorOnRegistration
{
    public function __construct(private readonly VisitorService $visitors) {}

    public function handle(UserRegistered $event): void
    {
        $visitor = $this->visitors->find($event->visitorToken);
        if ($visitor !== null) {
            $this->visitors->linkToUser($visitor, $event->user);
        }
    }
}
