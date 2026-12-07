<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use TYPO3\CMS\Core\Site\Entity\Site;

final class BusinessContext
{
    public static function forSite(Site $site, array $root): array
    {
        $settings = $site->getSettings();
        $name = self::plain($settings->get('fitypo.companyName'), 160);
        $description = self::plain($settings->get('fitypo.companyDescription'), 650);
        return [
            'name' => $name !== '' ? $name : self::plain($site->getConfiguration()['websiteTitle'] ?? '', 160),
            'description' => $description !== '' ? $description : self::plain($root['description'] ?? '', 650),
        ];
    }

    private static function plain(mixed $value, int $limit): string
    {
        if (!is_string($value)) {
            return '';
        }
        return mb_substr(trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5)), 0, $limit);
    }
}
