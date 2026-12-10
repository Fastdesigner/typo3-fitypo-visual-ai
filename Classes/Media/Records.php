<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Writes fiTypo's results through TYPO3's DataHandler. In the backend the editor is the author;
 * work started by fiCompress or an AI callback runs without a backend login and writes as fiTypo.
 */
final class Records
{
    /** @return array<string, int>|null uids of created records by their NEW placeholder, or null when TYPO3 refused the write */
    public static function write(array $data): ?array
    {
        return self::process($data, []);
    }

    public static function delete(string $table, array $ids): bool
    {
        return self::process([], [$table => array_fill_keys($ids, ['delete' => 1])]) !== null;
    }

    private static function process(array $data, array $commands): ?array
    {
        $editor = $GLOBALS['BE_USER'] ?? null;
        // DataHandler and its cache handling read the acting user from the global.
        $GLOBALS['BE_USER'] = !empty($editor->user['uid']) ? $editor : self::fitypo();
        try {
            $writer = GeneralUtility::makeInstance(DataHandler::class);
            $writer->start($data, $commands);
            $writer->process_datamap();
            $writer->process_cmdmap();
            return $writer->errorLog === [] ? array_map('intval', $writer->substNEWwithIDs) : null;
        } finally {
            if ($editor === null) {
                unset($GLOBALS['BE_USER']);
            } else {
                $GLOBALS['BE_USER'] = $editor;
            }
        }
    }

    private static function fitypo(): BackendUserAuthentication
    {
        $user = GeneralUtility::makeInstance(BackendUserAuthentication::class);
        $user->initializeUserSessionManager();
        $user->user = ['uid' => 0, 'username' => '_fitypo_', 'realName' => 'fiTypo', 'admin' => 1, 'workspace_id' => 0];
        $user->workspace = 0;
        return $user;
    }
}
