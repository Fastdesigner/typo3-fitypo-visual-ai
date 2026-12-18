<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Middleware;

use Fastdesign\FitypoMedia\Media\Analysis;
use Fastdesign\FitypoMedia\Media\ApiClient;
use Fastdesign\FitypoMedia\Media\Work;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\Response;

final readonly class AnalysisBridge implements MiddlewareInterface
{
    public function __construct(private Analysis $analysis, private ApiClient $api, private Work $work) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (!in_array($path, ['/fitypo-media/mcp', '/webhook/ai-run'], true)) {
            return $handler->handle($request);
        }
        return EndpointResponse::only($this->answer($request, $path));
    }

    private function answer(ServerRequestInterface $request, string $path): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return new JsonResponse(['error' => 'method_not_allowed'], 405);
        }
        $body = $request->getBody()->read(65_537);
        if (strlen($body) > 65_536) {
            return new JsonResponse(['error' => 'payload_too_large'], 413);
        }
        $payload = json_decode($body, true, 32);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'invalid_json'], 400);
        }
        if ($path === '/webhook/ai-run') {
            if (!$this->api->verifyCallback($request->getHeaderLine('X-FiCMS-Time'), $body, $request->getHeaderLine('X-FiCMS-Signature'))) {
                return new JsonResponse(['error' => 'unauthorized'], 401);
            }
            $key = $payload['task_id'] ?? '';
            $status = $payload['status'] ?? '';
            if (is_string($key) && preg_match('/^[a-f0-9]{48}$/D', $key) && is_string($status)) {
                $this->analysis->finished($key, $status);
                if (in_array($status, ['completed', 'failed', 'cancelled'], true)) {
                    $this->work->continueAnalysis();
                }
            }
            return new Response(null, 204);
        }
        if (!preg_match('/^Bearer ([a-f0-9]{48})\.([a-f0-9]{64})$/D', $request->getHeaderLine('Authorization'), $auth)
            || !hash_equals($this->api->analysisProof($auth[1]), $auth[2])) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        if (!array_key_exists('id', $payload)) {
            return new Response(null, 202);
        }
        $method = $payload['method'] ?? '';
        $params = $payload['params'] ?? [];
        $reply = ['jsonrpc' => '2.0', 'id' => $payload['id']];
        if ($method === 'initialize') {
            $result = ['protocolVersion' => $params['protocolVersion'] ?? '2025-03-26',
                'capabilities' => ['tools' => new \stdClass()], 'serverInfo' => ['name' => 'fitypo-media-typo3', 'version' => '0.2']];
        } elseif ($method === 'ping') {
            $result = new \stdClass();
        } elseif ($method === 'tools/list') {
            $result = ['tools' => [
                ['name' => 'skill', 'description' => 'Read the media analysis instructions for this TYPO3 reference.',
                    'inputSchema' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'enum' => ['media']]], 'required' => ['name']]],
                ['name' => 'reply', 'description' => 'Return the proposed alternative text and tags for this one TYPO3 reference.',
                    'inputSchema' => ['type' => 'object', 'properties' => [
                        'alt' => ['type' => 'string', 'maxLength' => 300],
                        'tags' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 5, 'items' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 40]],
                    ], 'required' => ['alt', 'tags']]],
            ]];
        } elseif ($method === 'tools/call') {
            $args = $params['arguments'] ?? [];
            if (($params['name'] ?? '') === 'skill' && ($args['name'] ?? '') === 'media' && $this->analysis->isRunning($auth[1])) {
                $result = ['content' => [['type' => 'text', 'text' => Analysis::GUIDANCE]]];
            } elseif (($params['name'] ?? '') === 'reply' && $request->getHeaderLine('X-FiCMS-Reply') === '1'
                && is_string($args['alt'] ?? null) && is_array($args['tags'] ?? null) && $this->analysis->accept($auth[1], $args['alt'], $args['tags'])) {
                $result = ['content' => [['type' => 'text', 'text' => 'The TYPO3 proposal was saved.']]];
            } else {
                $result = ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Tool or argument unavailable.']]];
            }
        } else {
            return new JsonResponse($reply + ['error' => ['code' => -32601, 'message' => 'Method not available']]);
        }
        return new JsonResponse($reply + ['result' => $result]);
    }
}
