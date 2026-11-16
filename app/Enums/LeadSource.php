<?php

namespace App\Enums;

enum LeadSource: string
{
    case Website = 'website';
    case Referral = 'referral';
    case GoogleAds = 'google_ads';
    case SocialMedia = 'social_media';
    case Email = 'email';
    case Phone = 'phone';
    case WalkIn = 'walk_in';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Website => 'Website',
            self::Referral => 'Referral',
            self::GoogleAds => 'Google Ads',
            self::SocialMedia => 'Social media',
            self::Email => 'Email',
            self::Phone => 'Phone call',
            self::WalkIn => 'Walk-in',
            self::Other => 'Other',
        };
    }

    /**
     * @return array<string, string> value => label
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $s) => [$s->value => $s->label()])->all();
    }
}
