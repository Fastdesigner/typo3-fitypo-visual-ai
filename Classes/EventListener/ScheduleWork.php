<?php

declare(strict_types=1);

namespace Fastdesign\FicmsMedia\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Package\Event\PackageInitializationEvent;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Scheduler\Task\AbstractTask;

/**
 * Registers the recurring work in TYPO3's own scheduler when the extension is set up,
 * so the site's regular scheduler cron runs it without anyone creating a task.
 */
final readonly class ScheduleWork
{
    private const COMMAND = 'ficms-media:work';
    private const INTERVAL = 60;

    public function __construct(private ConnectionPool $database) {}

    #[AsEventListener('fastdesign/ficms-media/schedule-work')]
    public function __invoke(PackageInitializationEvent $event): void
    {
        if ($event->getExtensionKey() !== 'ficms_media' || $this->scheduled()) {
            return;
        }
        if (!isset($GLOBALS['BE_USER'])) {
            Bootstrap::initializeBackendAuthentication();
        }
        // The same record shape as the scheduler's own form; its validator derives the execution from it.
        $writer = GeneralUtility::makeInstance(DataHandler::class);
        $writer->start(['tx_scheduler_task' => ['NEW1' => [
            'pid' => 0,
            'tasktype' => self::COMMAND,
            'description' => 'fiTypo Visual AI',
            'execution_details' => ['runningType' => AbstractTask::TYPE_RECURRING, 'frequency' => (string)self::INTERVAL, 'start' => time(), 'multiple' => false],
            'parameters' => [],
        ]]], []);
        $writer->process_datamap();
        if ($writer->errorLog !== []) {
            error_log('fiTypo could not register its scheduler task.');
        }
    }

    /** An editor may change or disable the task; it is never created twice. */
    private function scheduled(): bool
    {
        return (bool)$this->database->getConnectionForTable('tx_scheduler_task')
            ->count('uid', 'tx_scheduler_task', ['tasktype' => self::COMMAND, 'deleted' => 0]);
    }
}
