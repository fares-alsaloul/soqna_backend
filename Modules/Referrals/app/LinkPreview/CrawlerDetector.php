<?php

namespace Modules\Referrals\LinkPreview;

use Modules\Settings\Services\StoreSettings;

/**
 * Link-preview fetchers (WhatsApp, Facebook, Telegram, …) get the tags only: no click, no attribution (P12b task 4).
 * The list is the editable setting referrals.crawler_user_agents (case-insensitive substrings); this default is used
 * only while the setting is missing.
 */
class CrawlerDetector
{
    private const DEFAULT = ['facebookexternalhit', 'Facebot', 'WhatsApp', 'TelegramBot', 'Twitterbot', 'LinkedInBot', 'Slackbot', 'Discordbot', 'Googlebot', 'bingbot', 'Applebot'];

    public function __construct(private readonly StoreSettings $settings) {}

    public function isCrawler(?string $userAgent): bool
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return true; // previews and scripts; a browser always sends one
        }

        $list = $this->settings->raw('referrals.crawler_user_agents');
        $patterns = is_array($list) && $list !== [] ? $list : self::DEFAULT;

        foreach ($patterns as $pattern) {
            if (is_string($pattern) && $pattern !== '' && stripos($userAgent, $pattern) !== false) {
                return true;
            }
        }

        return false;
    }
}
