<?php
declare(strict_types=1);

namespace RemoteFiles\Lib;

use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\Http\Client\Response;
use Cake\Log\Log;
use InvalidArgumentException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\UploadedFileInterface;

class CloudflareImage
{
    protected readonly string $token;

    protected readonly string $apiUrl;

    public readonly Client $client;

    /**
     * @param array{token?: string, account?: string, apiUrl?: string} $config Overrides for the configured values
     * @param \Cake\Http\Client|null $client HTTP client, defaults to `clientFactory()`
     * @throws \InvalidArgumentException When token, account or apiUrl is missing
     */
    public function __construct(array $config = [], ?Client $client = null)
    {
        $token = $config['token'] ?? null ?: Configure::read('RemoteFiles.Cloudflare.Images.Auth.token');
        $account = $config['account'] ?? null ?: Configure::read('RemoteFiles.Cloudflare.Images.Auth.account');
        $apiUrl = $config['apiUrl'] ?? null ?: Configure::read('RemoteFiles.Cloudflare.Images.apiUrl');

        if (!is_string($token) || !is_string($account) || !is_string($apiUrl) || !$token || !$account || !$apiUrl) {
            throw new InvalidArgumentException('Cloudflare Images token, account and apiUrl are required');
        }

        $this->token = $token;
        $this->apiUrl = sprintf($apiUrl, $account);
        $this->client = $client ?? $this->clientFactory();
    }

    /**
     * A client built from `RemoteFiles.Cloudflare.Images.clientConfig`, e.g. a timeout or a test adapter.
     *
     * @return \Cake\Http\Client
     */
    public function clientFactory(): Client
    {
        return new Client((array)Configure::read('RemoteFiles.Cloudflare.Images.clientConfig', []));
    }

    /**
     * Uploads an image file under the given ID.
     *
     * @param \Psr\Http\Message\UploadedFileInterface $file The image file
     * @param string $id The ID to use for the image
     * @return bool
     */
    public function upload(UploadedFileInterface $file, string $id): bool
    {
        $response = $this->request('post', $this->apiUrl, ['file' => $file, 'id' => $id], $id, __METHOD__);

        return $response !== null && $this->parseResponse($response, $id, __METHOD__);
    }

    /**
     * Deletes an image.
     *
     * @param string $id The image ID
     * @return bool
     */
    public function delete(string $id): bool
    {
        $response = $this->request('delete', "{$this->apiUrl}/{$id}", [], $id, __METHOD__);

        return $response !== null && $this->parseResponse($response, $id, __METHOD__);
    }

    /**
     * Gets an image's details as the raw JSON response.
     *
     * @param string $id The image ID
     * @return string|null
     */
    public function get(string $id): ?string
    {
        $response = $this->request('get', "{$this->apiUrl}/{$id}", [], $id, __METHOD__);

        return $response?->getStatusCode() === 200 ? $response->getStringBody() : null;
    }

    /**
     * Whether a response is a 200 with `success: true`.
     *
     * @param \Cake\Http\Client\Response $response The response
     * @param string $id The image ID, for logging
     * @param string $method The calling method, for logging
     * @return bool
     */
    public function parseResponse(Response $response, string $id, string $method): bool
    {
        $body = $response->getJson();
        if ($response->getStatusCode() === 200 && is_array($body) && ($body['success'] ?? false) === true) {
            return true;
        }
        Log::error("{$method}: Error Id: {$id}: HTTP {$response->getStatusCode()}");

        return false;
    }

    /**
     * Sends an authenticated request, logging and returning null on a network error.
     *
     * @param string $method `get`, `post` or `delete`
     * @param string $url The URL
     * @param array<string, mixed> $data Request data
     * @param string $id The image ID, for logging
     * @param string $caller The calling method, for logging
     * @return \Cake\Http\Client\Response|null
     */
    protected function request(string $method, string $url, array $data, string $id, string $caller): ?Response
    {
        $options = ['headers' => ['Authorization' => 'Bearer ' . $this->token]];
        try {
            return match ($method) {
                'post' => $this->client->post($url, $data, $options),
                'delete' => $this->client->delete($url, [], $options),
                default => $this->client->get($url, [], $options),
            };
        } catch (ClientExceptionInterface $e) {
            Log::error("{$caller}: Error Id: {$id}: " . $e->getMessage());

            return null;
        }
    }
}
