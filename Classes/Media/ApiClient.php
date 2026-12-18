<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use RuntimeException;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Registry;

final readonly class ApiClient
{
    private const API = 'https://api.ficms.de';

    public function __construct(private RequestFactory $http, private Registry $registry) {}

    public function rememberAccess(array $access): void
    {
        if ($access['status'] === 'unconfigured') {
            $this->registry->remove('fitypo', 'access');
            return;
        }
        $this->registry->set('fitypo', 'access', ['status' => $access['status'], 'checked_at' => time(), 'domains' => $access['domains'] ?? []]);
    }

    /** The frontend only reads the worker's last access check; it never contacts the API. */
    public function hasActiveAccess(): bool
    {
        $access = $this->registry->get('fitypo', 'access', []);
        return !$this->registry->get('fitypo', 'stopped', false) && is_file(self::tokenFile())
            && ($access['status'] ?? '') === 'active' && ($access['checked_at'] ?? 0) >= time() - 7 * 86400;
    }

    /**
     * The booked product as the API resolves it: fiTypo Media optimises images, fiTypo Visual AI
     * includes Media and adds alt texts.
     *
     * @return array{status: string, vision: bool, domains?: string[]}
     */
    public function access(): array
    {
        if ($this->registry->get('fitypo', 'stopped', false) || $this->token() === '') {
            return ['status' => 'unconfigured', 'vision' => false];
        }
        try {
            [$status, $data] = $this->request('GET', '/v1/status', ['timeout' => 5]);
        } catch (\Exception) {
            return ['status' => 'unavailable', 'vision' => false];
        }
        if ($status === 401) {
            return ['status' => 'unauthorized', 'vision' => false];
        }
        if ($status !== 200 || !is_array($data['services'] ?? null)) {
            return ['status' => 'unavailable', 'vision' => false];
        }
        return ['status' => !empty($data['services']['media']['active']) ? 'active' : 'inactive',
            'vision' => !empty($data['services']['vision']['active']), 'domains' => array_values(array_filter((array)($data['domains'] ?? []), 'is_string'))];
    }

    public function connect(#[\SensitiveParameter] string $token, array $siteHosts): bool
    {
        if (!preg_match('/^[a-zA-Z0-9._~-]{20,256}$/D', $token)) {
            return false;
        }
        try {
            [$status, $data] = $this->request('GET', '/v1/status?fields=installation_id,services,domains', ['timeout' => 8], $token);
        } catch (\Exception) {
            return false;
        }
        if ($status !== 200 || !is_string($data['installation_id'] ?? null)
            || !is_array($data['domains'] ?? null) || !array_intersect($siteHosts, $data['domains'])) {
            return false;
        }
        $target = self::tokenFile();
        $temporary = tempnam(dirname($target), '.fitypo-');
        if ($temporary === false) {
            return false;
        }
        $content = "<?php return '" . $token . "';\n";
        try {
            $connected = chmod($temporary, 0600) && file_put_contents($temporary, $content, LOCK_EX) === strlen($content)
                && rename($temporary, $target);
            if ($connected) {
                $this->registry->remove('fitypo', 'stopped');
            }
            return $connected;
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function disconnect(): void
    {
        $this->registry->set('fitypo', 'stopped', true);
        $this->registry->remove('fitypo', 'access');
        $file = self::tokenFile();
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException('Die lokale Aktivierungsdatei konnte nicht entfernt werden.');
        }
    }

    public function hasLocalActivation(): bool
    {
        return is_file(self::tokenFile());
    }

    /** The code was ordered for one of the installation's hosts; a host without a code leaves the attempts untouched. */
    public function activate(array $domains, #[\SensitiveParameter] string $code): bool
    {
        $key = (string)($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '');
        if ($key === '' || !is_writable(dirname(self::tokenFile()))) {
            return false;
        }
        foreach ($domains as $domain) {
            try {
                $response = $this->http->request(self::API . '/v1/sites/activation-code/redeem', 'POST', [
                    'headers' => ['Accept' => 'application/json'],
                    'json' => [
                        'domain' => $domain,
                        'code' => $code,
                        'retry_key' => hash_hmac('sha256', 'fitypo-activation:' . $domain, $key),
                    ],
                    'http_errors' => false,
                    'allow_redirects' => false,
                    'connect_timeout' => 5,
                    'timeout' => 8,
                ]);
                $data = json_decode((string)$response->getBody(), true);
            } catch (\Exception) {
                return false;
            }
            if ($response->getStatusCode() === 200 && is_string($data['installation_token'] ?? null)) {
                return $this->connect($data['installation_token'], $domains);
            }
        }
        return false;
    }

    /** The same demand is returned on pull and resubmitted with its original id after a lost response. */
    public function analysisDemand(string $key, int $reference, array $context, string $image, bool $svg = false): array
    {
        $site = parse_url((string)$context['site']);
        if (($site['scheme'] ?? '') !== 'https' || ($site['host'] ?? '') === '') {
            throw new RuntimeException('The site must be served over HTTPS.');
        }
        $base = 'https://' . $site['host'] . (isset($site['port']) ? ':' . $site['port'] : '');
        $endpoint = $this->endpoint($site['host'], $base);
        $hint = $svg ? "\nFor a logo, name the logo and the brand. The grey background is not part of the image." : '';
        return [
            'task' => 'vision', 'service' => 'vision', 'id' => $key,
            'mcp' => ['url' => $endpoint . '/fitypo-media/mcp', 'headers' => ['Authorization' => 'Bearer ' . $key . '.' . $this->analysisProof($key)]],
            'callback' => $endpoint . '/webhook/ai-run',
            'data' => ['variables' => ['id' => $reference, 'site_url' => $base]],
            'options' => ['store' => false],
            'input' => [['role' => 'user', 'content' => [
                ['type' => 'input_image', 'image_url' => $image],
                ['type' => 'input_text', 'text' => Analysis::GUIDANCE . $hint . "\n\n" . json_encode(array_diff_key($context, ['guidance' => true]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ]]],
        ];
    }

    public function retryAnalysis(array $demand): void
    {
        [$status] = $this->request('POST', '/v1/ai/runs', ['timeout' => 5, 'json' => $demand]);
        if ($status !== 202) {
            throw new RuntimeException('Unable to resubmit analysis.', $status);
        }
    }

    public function workUrl(): string
    {
        $domains = $this->registry->get('fitypo', 'access', [])['domains'] ?? [];
        return $domains === [] ? '' : 'https://' . $domains[0] . '/webhook/ai-work';
    }

    /**
     * The API answers only to the activated domain. Every host of the installation reaches the same
     * endpoints, so pages of its other sites are analysed through the activated one.
     */
    private function endpoint(string $host, string $base): string
    {
        $activated = $this->registry->get('fitypo', 'access', [])['domains'] ?? [];
        return $activated === [] || in_array($host, $activated, true) ? $base : 'https://' . $activated[0];
    }

    public function analysisProof(string $key): string
    {
        $token = $this->token();
        return $token === '' ? '' : hash_hmac('sha256', 'typo3-analysis:' . $key, $token);
    }

    public function verifyCallback(string $time, string $payload, string $signature): bool
    {
        $token = $this->token();
        return $token !== '' && ctype_digit($time) && abs(time() - (int)$time) <= 300
            && hash_equals(hash_hmac('sha256', $time . "\n" . $payload, hash_hmac('sha256', 'ficms-ai-run', $token)), $signature);
    }

    /** Sends heartbeat contributions; true when the API accepted all of them. */
    public function heartbeat(array $contributions): bool
    {
        try {
            [$status, $data] = $this->request('POST', '/v1/status', ['timeout' => 10, 'json' => ['update' => ['contributions' => $contributions]]]);
        } catch (\Exception) {
            return false;
        }
        foreach (array_keys($contributions) as $key) {
            if (empty($data['contributions'][$key]['accepted'])) {
                error_log(sprintf('fiTypo heartbeat %s rejected (%s).', $key, $data['contributions'][$key]['error'] ?? $status));
                return false;
            }
        }
        return $status === 200;
    }

    /** fiCRM addresses this site with the installation token, like a fiCMS installation. */
    public function isInstallationToken(#[\SensitiveParameter] string $bearer): bool
    {
        $token = $this->token();
        return $token !== '' && hash_equals($token, $bearer);
    }

    private function request(string $method, string $path, array $options, #[\SensitiveParameter] ?string $token = null): array
    {
        $token ??= $this->token();
        if ($token === '') {
            throw new RuntimeException('fiCMS installation token is missing.');
        }
        $options['headers'] = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'] + ($options['headers'] ?? []);
        $options += ['http_errors' => false, 'allow_redirects' => false, 'connect_timeout' => 5];
        $response = $this->http->request(self::API . $path, $method, $options);
        return [$response->getStatusCode(), json_decode((string)$response->getBody(), true, 64) ?? []];
    }

    /**
     * The credential lives beside TYPO3's own settings. In classic mode that folder is inside the
     * document root, so the file is PHP that returns nothing to a web request; it is read as text.
     */
    private static function tokenFile(): string
    {
        return Environment::getConfigPath() . '/system/fitypo-media.php';
    }

    private function token(): string
    {
        $file = self::tokenFile();
        $content = is_readable($file) ? (string)file_get_contents($file) : '';
        return preg_match("/^<\\?php return '([a-zA-Z0-9._~-]{20,256})';\n$/D", $content, $match) ? $match[1] : '';
    }
}
