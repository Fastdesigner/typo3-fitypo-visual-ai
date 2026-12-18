<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Middleware;

use Psr\Http\Message\ResponseInterface;

/** An endpoint answers with its JSON alone, whatever other extensions have printed before. */
final class EndpointResponse
{
    /** A byte order mark or a notice ahead of the JSON makes it unreadable for the API. TYPO3 buffers such output. */
    public static function only(ResponseInterface $response): ResponseInterface
    {
        if (ob_get_level() > 0) {
            ob_clean();
        }
        return $response;
    }
}
