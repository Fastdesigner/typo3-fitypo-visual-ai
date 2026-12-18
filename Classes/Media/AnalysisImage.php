<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use RuntimeException;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Utility\CommandUtility;

/** The formats accepted by both the queue and its SQL statistics; originals are never changed. */
final class AnalysisImage
{
    public const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'];

    public static function sqlSupports(string $column): string
    {
        return $column . " IN ('" . implode("', '", self::MIMES) . "')";
    }

    public static function dataUrl(File $file): string
    {
        if (!Analysis::supports($file)) {
            throw new RuntimeException('Unsupported image.');
        }
        $svg = $file->getMimeType() === 'image/svg+xml';
        $density = $svg ? self::svgDensity($file->getContents()) : 0;
        $target = tempnam(sys_get_temp_dir(), 'fitypo-ai-');
        if ($target === false) {
            throw new RuntimeException('Cannot create analysis image.');
        }
        try {
            $source = $file->getForLocalProcessing(false);
            $parameters = ($svg ? '-density ' . $density . ' ' : '')
                . '-background ' . escapeshellarg('#808080') . ' ' . escapeshellarg($source . '[0]')
                . ' -auto-orient -resize ' . escapeshellarg('1600x1600>')
                . ' -flatten -strip -sampling-factor 2x2 -quality 65 ' . escapeshellarg('jpeg:' . $target);
            $commands = [CommandUtility::imageMagickCommand('convert', $parameters)];
            if ($svg && ($gm = CommandUtility::getCommand('gm'))) {
                $commands[] = escapeshellarg($gm) . ' convert ' . $parameters;
            }
            foreach ($commands as $command) {
                file_put_contents($target, '');
                $output = [];
                $code = 0;
                $answered = CommandUtility::exec($command, $output, $code, 3) !== false;
                clearstatcache(true, $target);
                $size = @getimagesize($target);
                if ($answered && $code === 0 && $size && $size[0] <= 1600 && $size[1] <= 1600 && $size[2] === IMAGETYPE_JPEG) {
                    $image = (string)file_get_contents($target);
                    // A hard ceiling keeps ten base64 images comfortably below the 24 MB response limit.
                    if (strlen($image) <= 1_000_000) {
                        return 'data:image/jpeg;base64,' . base64_encode($image);
                    }
                }
            }
            throw new RuntimeException('Image cannot be rasterised for analysis.');
        } finally {
            unlink($target);
        }
    }

    /** Reject external resources before invoking any image delegate. Rasterise small viewBoxes at source density. */
    private static function svgDensity(string $svg): int
    {
        if (str_contains($svg, '\\') || preg_match('~<!DOCTYPE|<!ENTITY|<\?xml-stylesheet|@import|/\*~i', $svg)) {
            throw new RuntimeException('Unsafe SVG.');
        }
        $document = new \DOMDocument();
        if (!@$document->loadXML($svg, LIBXML_NONET) || $document->doctype !== null
            || $document->documentElement?->localName !== 'svg') {
            throw new RuntimeException('Invalid SVG.');
        }
        $values = $document->textContent;
        foreach ($document->getElementsByTagName('*') as $element) {
            if (in_array(strtolower($element->localName), ['script', 'foreignobject'], true)) {
                throw new RuntimeException('Active SVG.');
            }
            foreach ($element->attributes as $attribute) {
                if (str_starts_with(strtolower($attribute->localName), 'on')) {
                    throw new RuntimeException('Active SVG attribute.');
                }
                $values .= "\n" . $attribute->value;
                if (in_array(strtolower($attribute->localName), ['href', 'src', 'base'], true)
                    && !str_starts_with(trim($attribute->value), '#')) {
                    throw new RuntimeException('External SVG reference.');
                }
            }
        }
        if (str_contains($values, '\\') || preg_match('~@import|/\*~i', $values)) {
            throw new RuntimeException('Unsafe SVG style.');
        }
        preg_match_all('~url\s*\((.*?)\)~is', $values, $urls);
        foreach ($urls[1] as $url) {
            if (!str_starts_with(trim($url, " \t\r\n\"'"), '#')) {
                throw new RuntimeException('External SVG URL.');
            }
        }
        $viewBox = preg_split('/[\s,]+/', trim($document->documentElement->getAttribute('viewBox')));
        $edge = count($viewBox) === 4 ? max((float)$viewBox[2], (float)$viewBox[3]) : 0;
        return $edge > 0 ? (int)max(96, min(2400, ceil(96 * 1600 / $edge))) : 192;
    }
}
