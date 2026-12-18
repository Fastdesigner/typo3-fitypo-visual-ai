<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * What the plugin has achieved on the whole installation, as a daily time course from the
 * first finished job until today. Only recorded job completions are counted; days without
 * a completion carry the previous total.
 */
final readonly class Statistics
{
    /** Image references in visible content elements, as the worker processes them. */
    private const VISIBLE = 'SELECT r.uid, r.uid_local, r.alternative, c.pid, f.mime_type, f.size FROM sys_file_reference r'
        . ' JOIN tt_content c ON c.uid = r.uid_foreign JOIN sys_file f ON f.uid = r.uid_local'
        . " WHERE r.tablenames = 'tt_content' AND r.deleted = 0 AND r.hidden = 0 AND c.deleted = 0 AND c.hidden = 0"
        . " AND f.mime_type LIKE 'image/%'";

    public function __construct(private ConnectionPool $database, private Scope $scope, private Compression $compression) {}

    public function site(): array
    {
        $db = $this->database->getConnectionForTable('sys_file_reference');
        $visible = self::VISIBLE . ' AND ' . $this->scope->pageCondition('c.pid');
        ['total' => $total, 'described' => $described, 'unavailable' => $unavailable] = $this->analysisCounts();
        // First time the AI text was written to each visible reference.
        $descriptions = $db->executeQuery(
            'SELECT MIN(a.changed_at) FROM tx_fitypo_analysis a JOIN (' . $visible . ') v ON v.uid = a.reference_uid'
            . " WHERE a.state = 'applied' GROUP BY a.reference_uid",
        )->fetchFirstColumn();
        // Each current variant visitors load contributes its own completed saving.
        $files = $db->executeQuery(
            'SELECT j.changed_at, j.source_size, j.output_size FROM tx_fitypo_compress j'
            . ' WHERE j.uid IN (' . $this->compression->currentJobs() . ') AND j.source_uid IN (SELECT uid_local FROM (' . $visible . ') v)'
            . " AND j.state = 'ready' AND j.output_size < j.source_size",
        )->fetchAllAssociative();

        $described = min($described, $total);
        $unavailable = min($unavailable, $total - $described);
        $status = array_values(array_filter([
            ['key' => 'described', 'label' => 'Beschrieben', 'count' => $described],
            ['key' => 'pending', 'label' => 'In Arbeit', 'count' => $total - $described - $unavailable],
            ['key' => 'unavailable', 'label' => 'Nicht möglich', 'count' => $unavailable],
        ], static fn (array $part): bool => $part['count'] > 0));
        $source = array_sum(array_column($files, 'source_size'));
        $saved = $source - array_sum(array_column($files, 'output_size'));
        $savings = [];
        foreach ($files as $file) {
            $savings[] = [(int)$file['changed_at'], (int)$file['source_size'] - (int)$file['output_size']];
        }
        return [
            'total' => $total,
            'described' => $described,
            'percent' => $total > 0 ? (int)floor(100 * $described / $total) : 0,
            'status' => $status,
            'source' => self::bytes($source),
            'output' => self::bytes($source - $saved),
            'saved' => self::bytes($saved),
            'saving' => $source > 0 ? (int)round(100 * $saved / $source) : 0,
            'days' => self::days(array_map(static fn ($time): array => [(int)$time, 1], $descriptions), $savings),
        ];
    }

    /** Cheap reference counts shared by the module, heartbeat and pull response; no page context is loaded. */
    public function analysisCounts(): array
    {
        $db = $this->database->getConnectionForTable('sys_file_reference');
        $visible = self::VISIBLE . ' AND ' . $this->scope->pageCondition('c.pid');
        $total = (int)$db->executeQuery('SELECT COUNT(*) FROM (' . $visible . ') v')->fetchOne();
        // Same rule as ImageProgress: a renewed AI text keeps the image described meanwhile.
        $isDescribed = "v.alternative <> '' AND (COALESCE(a.state, '') IN ('applied', 'skipped')"
            . " OR EXISTS (SELECT 1 FROM tx_fitypo_analysis e WHERE e.reference_uid = v.uid AND e.state = 'applied'))";
        $described = (int)$db->executeQuery(
            'SELECT COUNT(*) FROM (' . $visible . ') v JOIN tx_fitypo_analysis a'
            . ' ON a.uid = (SELECT MAX(uid) FROM tx_fitypo_analysis WHERE reference_uid = v.uid)'
            . ' WHERE ' . $isDescribed,
        )->fetchOne();
        $unavailable = (int)$db->executeQuery(
            'SELECT COUNT(*) FROM (' . $visible . ') v LEFT JOIN tx_fitypo_analysis a'
            . ' ON a.uid = (SELECT MAX(uid) FROM tx_fitypo_analysis WHERE reference_uid = v.uid)'
            . " WHERE (NOT (" . AnalysisImage::sqlSupports('v.mime_type') . ") OR a.state = 'unavailable'"
            . " OR (a.state = 'failed' AND (SELECT COUNT(*) FROM tx_fitypo_analysis f WHERE f.reference_uid = v.uid AND f.state = 'failed') >= ?))"
            . ' AND NOT (' . $isDescribed . ')',
            [Analysis::ATTEMPTS],
        )->fetchOne();
        $pending = max(0, $total - $described - $unavailable);
        $open = (int)$db->executeQuery('SELECT COUNT(*) ' . $this->open(), [Analysis::ATTEMPTS])->fetchOne();
        return compact('total', 'described', 'unavailable', 'pending', 'open');
    }

    /** Pages with an image whose AI text can be ordered now, in the worker's order. */
    public function openPages(): array
    {
        return array_map('intval', $this->database->getConnectionForTable('sys_file_reference')->executeQuery(
            'SELECT DISTINCT v.pid ' . $this->open() . ' ORDER BY v.pid', [Analysis::ATTEMPTS],
        )->fetchFirstColumn());
    }

    /** Same rules as Analysis::ensure(); its one parameter is Analysis::ATTEMPTS. */
    private function open(): string
    {
        return 'FROM (' . self::VISIBLE . ' AND ' . $this->scope->pageCondition('c.pid') . ') v LEFT JOIN tx_fitypo_analysis a'
            . ' ON a.uid = (SELECT MAX(uid) FROM tx_fitypo_analysis WHERE reference_uid = v.uid)'
            . ' WHERE ' . AnalysisImage::sqlSupports('v.mime_type')
            . " AND (a.uid IS NULL OR a.state = 'queued' OR (a.state = 'skipped' AND v.alternative = '')"
            . " OR (a.state = 'failed' AND (SELECT COUNT(*) FROM tx_fitypo_analysis f WHERE f.reference_uid = v.uid AND f.state = 'failed') < ?))";
    }

    /** Running totals per calendar day from the first completion until today. */
    private static function days(array $descriptions, array $savings): array
    {
        $events = array_merge($descriptions, $savings);
        if ($events === []) {
            return [];
        }
        $perDay = static function (array $events): array {
            $sums = [];
            foreach ($events as [$time, $value]) {
                $day = date('Y-m-d', $time);
                $sums[$day] = ($sums[$day] ?? 0) + $value;
            }
            return $sums;
        };
        $described = $perDay($descriptions);
        $saved = $perDay($savings);
        $day = new \DateTimeImmutable('@' . min(array_column($events, 0)));
        $day = $day->setTimezone(new \DateTimeZone(date_default_timezone_get()))->setTime(0, 0);
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $rows = [];
        $images = $bytes = 0;
        do {
            $key = $day->format('Y-m-d');
            $images += $described[$key] ?? 0;
            $bytes += $saved[$key] ?? 0;
            $rows[] = ['label' => $day->format('d.m.'), 'described' => $images, 'saved' => $bytes, 'savedText' => self::bytes($bytes)];
            $day = $day->modify('+1 day');
        } while ($key < $today);
        return $rows;
    }

    /** Decimal units, as the charts label them. */
    public static function bytes(int $bytes): string
    {
        return $bytes >= 1_000_000
            ? number_format($bytes / 1_000_000, 1, ',', '.') . ' MB'
            : number_format($bytes / 1_000, 0, ',', '.') . ' KB';
    }
}
