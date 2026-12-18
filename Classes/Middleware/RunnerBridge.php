<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Middleware;

use Fastdesign\FitypoMedia\Media\ApiClient;
use Fastdesign\FitypoMedia\Media\Compression;
use Fastdesign\FitypoMedia\Media\Heartbeat;
use Fastdesign\FitypoMedia\Media\Work;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * The two fiCMS endpoints fiCRM uses for fiCompress, answered for this TYPO3 site: the media
 * queue through `get` on /mcp.php and the result archive on /api/compress. Requests without
 * the installation token pass through to TYPO3 unchanged. Each queue read is also the site's
 * regular work step, so the site needs no cron job.
 */
final readonly class RunnerBridge implements MiddlewareInterface
{
    public function __construct(private ApiClient $api, private Compression $compression, private Heartbeat $heartbeat, private Work $work) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if ($request->getMethod() !== 'POST' || !in_array($path, ['/mcp.php', '/api/compress'], true)
            || !preg_match('/^Bearer (\S+)$/D', $request->getHeaderLine('Authorization'), $auth)
            || !$this->api->isInstallationToken($auth[1])) {
            return $handler->handle($request);
        }
        return EndpointResponse::only($this->answer($request, $path));
    }

    private function answer(ServerRequestInterface $request, string $path): ResponseInterface
    {
        if ($path === '/api/compress') {
            // php://input reports no size; read at most one byte past the limit and let the import reject it.
            $body = $request->getBody();
            $zip = '';
            while (!$body->eof() && strlen($zip) <= 31_391_744) {
                $zip .= $body->read(1_048_576);
            }
            $result = $this->compression->import($zip);
            if (($result['optimized'] ?? 0) > 0) {
                $this->heartbeat->report();
            }
            return new JsonResponse($result, $result['result'] ? 200 : 422);
        }
        $payload = json_decode($request->getBody()->read(65_537), true, 32);
        if (!is_array($payload) || !array_key_exists('id', $payload)) {
            return new JsonResponse(['error' => 'invalid_json'], 400);
        }
        $reply = ['jsonrpc' => '2.0', 'id' => $payload['id']];
        $method = $payload['method'] ?? '';
        $params = $payload['params'] ?? [];
        $tool = ['name' => 'get', 'description' => 'Read the fiCompress queue: type "media", id "pending-optimization", data {"limit":1..20}.',
            'inputSchema' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'enum' => ['media']],
                'id' => ['type' => 'string', 'enum' => ['pending-optimization']], 'data' => ['type' => 'object']], 'required' => ['type', 'id']]];
        if ($method === 'initialize') {
            $result = ['protocolVersion' => $params['protocolVersion'] ?? '2025-06-18', 'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'fitypo-visual-ai-typo3', 'version' => '1']];
        } elseif ($method === 'tools/list') {
            $result = ['tools' => [$tool]];
        } elseif ($method === 'tools/call' && ($params['name'] ?? '') === 'get'
            && ($params['arguments']['type'] ?? '') === 'media' && ($params['arguments']['id'] ?? '') === 'pending-optimization') {
            $this->work->step($request->getUri());
            $queue = $this->compression->candidates((int)($params['arguments']['data']['limit'] ?? 20), $request->getUri()->getHost());
            $result = ['structuredContent' => $queue, 'content' => [['type' => 'text', 'text' => json_encode($queue, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]]];
        } elseif ($method === 'tools/call') {
            $result = ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Only the fiCompress media queue is available on this TYPO3 site.']]];
        } else {
            return new JsonResponse($reply + ['error' => ['code' => -32601, 'message' => 'Method not available']]);
        }
        return new JsonResponse($reply + ['result' => $result]);
    }
}
