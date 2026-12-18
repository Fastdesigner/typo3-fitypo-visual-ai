<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

/** What the progress view shows for each image and how the page's images fall into categories. */
final class ImageProgress
{
    public const CATEGORIES = [
        'pending' => 'In Arbeit', 'described' => 'Beschrieben', 'optimized' => 'Optimiert', 'unavailable' => 'Nicht möglich',
    ];

    /** @return array{state: string, before: ?string, context: ?array, saving: ?int, sizes: ?string, optimized: bool, busy: bool} */
    public static function forReference(array $reference, ?array $analysis, ?array $compression, bool $vision): array
    {
        $analysisState = $analysis['state'] ?? '';
        // An image whose AI text is being renewed keeps counting as described until the new text arrives.
        $renewing = ($analysis['original_alt'] ?? null) !== null;
        $compressing = $reference['canCompress'] && in_array($compression['state'] ?? '', ['', 'queued', 'running'], true);
        // With fiTypo Media alone an image is done once fiCompress has handled it.
        $state = $vision ? match (true) {
            trim($reference['alt']) !== '' && ($renewing || in_array($analysisState, ['applied', 'skipped'], true)) => 'described',
            !$reference['canAnalyse'] || $analysisState === 'unavailable' => 'unsupported',
            $analysisState === 'failed' && $analysis['failures'] >= Analysis::ATTEMPTS => 'failed',
            default => 'pending',
        } : match (true) {
            !$reference['canCompress'] => 'unsupported',
            $compressing => 'pending',
            ($compression['state'] ?? '') === 'failed' => 'failed',
            default => 'done',
        };
        $aiText = $renewing && $analysisState !== 'skipped';
        $saving = self::saving($compression);
        return [
            'state' => $state,
            // The alt text before fiTypo's first text and the basis of the current one; an editor's own later text has neither.
            'before' => $state !== 'described' || !$aiText ? null
                : ($analysis['original_alt'] === '' ? 'kein Alt-Text' : '„' . $analysis['original_alt'] . '“'),
            'context' => $state === 'described' && $aiText ? $analysis['applied_context'] : null,
            'saving' => $saving,
            'sizes' => $saving === null ? null
                : Statistics::bytes((int)$compression['source_size']) . ' → ' . Statistics::bytes((int)$compression['output_size']),
            'optimized' => $saving !== null,
            'busy' => $state === 'pending' || in_array($analysisState, ['queued', 'running', 'ready'], true) || $compressing,
        ];
    }

    /** Categories with images on the page; an image can be described and optimised at once. */
    public static function categories(array $references): array
    {
        $counts = array_fill_keys(array_keys(self::CATEGORIES), 0);
        foreach ($references as $reference) {
            $category = in_array($reference['state'], ['unsupported', 'failed'], true) ? 'unavailable' : $reference['state'];
            if (isset($counts[$category])) {
                $counts[$category]++;
            }
            $counts['optimized'] += (int)$reference['optimized'];
        }
        $categories = [];
        foreach (self::CATEGORIES as $key => $label) {
            if ($counts[$key] > 0) {
                $categories[] = ['key' => $key, 'label' => $label, 'count' => $counts[$key]];
            }
        }
        return $categories;
    }

    private static function saving(?array $compression): ?int
    {
        if (($compression['state'] ?? '') !== 'ready' || $compression['output_size'] >= $compression['source_size']) {
            return null;
        }
        $saving = (int)round(100 * ($compression['source_size'] - $compression['output_size']) / $compression['source_size']);
        return $saving > 0 ? min(99, $saving) : null;
    }
}
