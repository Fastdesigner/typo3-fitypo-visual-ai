<?php

declare(strict_types=1);

namespace Fastdesign\FicmsMedia\Command;

use Fastdesign\FicmsMedia\Media\Analysis;
use Fastdesign\FicmsMedia\Media\ApiClient;
use Fastdesign\FicmsMedia\Media\Compression;
use Fastdesign\FicmsMedia\Media\Heartbeat;
use Fastdesign\FicmsMedia\Media\PageMedia;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Core\Bootstrap;

#[AsCommand(name: 'ficms-media:work', description: 'Describe and optimise the images of an activated site.')]
final class WorkCommand extends Command
{
    /** New jobs per run, so a large site is taken on gradually. */
    private const QUEUE_LIMIT = 40;

    public function __construct(
        private readonly Analysis $analysis,
        private readonly Compression $compression,
        private readonly PageMedia $media,
        private readonly ApiClient $api,
        private readonly Heartbeat $heartbeat,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Bootstrap::initializeBackendAuthentication();
        $this->analysis->applyReady();
        if ($this->api->status() !== 'active') {
            return self::SUCCESS;
        }
        $queued = 0;
        foreach ($this->media->imagePages() as $pageId) {
            $page = $this->media->context($pageId);
            if ($page) {
                $queued += $this->analysis->ensure($page) + $this->compression->ensure($page);
            }
            if ($queued >= self::QUEUE_LIMIT) {
                break;
            }
        }
        $this->analysis->work(5);
        $this->heartbeat->report();
        return self::SUCCESS;
    }
}
