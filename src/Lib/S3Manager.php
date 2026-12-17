<?php
declare(strict_types=1);

namespace RemoteFiles\Lib;

use AsyncAws\Core\Exception\Exception as AsyncAwsException;
use AsyncAws\S3\S3Client;
use Cake\Core\Exception\CakeException;
use Cake\Log\Log;
use finfo;

/**
 * Stores files through the S3 API, on Cloudflare R2 or Amazon S3.
 *
 * Config keys:
 *
 * - `bucket`: required
 * - `prefix`: prepended to every key
 * - `publicUrl`: base URL files are served from. Required for R2; defaults to the bucket's S3 URL otherwise
 * - `accountId`: Cloudflare account ID. Sets the R2 endpoint, `auto` region and path-style requests
 * - `clientConfig`: passed to `AsyncAws\S3\S3Client`, overriding the R2 defaults
 */
class S3Manager implements RemoteManagerInterface
{
    protected ?S3Client $client;

    /**
     * @param array<string, mixed> $config Storage config
     * @param \AsyncAws\S3\S3Client|null $client Client to use instead of one built from the config
     */
    public function __construct(protected array $config = [], ?S3Client $client = null)
    {
        $this->client = $client;
    }

    /**
     * @inheritDoc
     */
    public function remoteWrite(string $path, string $contents): bool
    {
        try {
            $this->client()->putObject([
                'Bucket' => $this->bucket(),
                'Key' => $this->key($path),
                'Body' => $contents,
                'ContentType' => (new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream',
            ])->resolve();
        } catch (AsyncAwsException $exception) {
            Log::error(__METHOD__ . ": {$path}: " . $exception->getMessage());

            return false;
        }

        return true;
    }

    /**
     * @inheritDoc
     */
    public function remoteDelete(string $remote): bool
    {
        try {
            $this->client()->deleteObject([
                'Bucket' => $this->bucket(),
                'Key' => $this->key($remote),
            ])->resolve();
        } catch (AsyncAwsException $exception) {
            Log::error(__METHOD__ . ": {$remote}: " . $exception->getMessage());

            return false;
        }

        return true;
    }

    /**
     * The public URL of a remote file, or an empty string, logged, when the config can't build one.
     *
     * @param string $remote The remote path
     * @return string
     */
    public function getRemoteUrl(string $remote): string
    {
        $base = (string)($this->config['publicUrl'] ?? '');
        if ($base === '') {
            $bucket = $this->config['bucket'] ?? null;
            if (isset($this->clientConfig()['endpoint']) || !is_string($bucket) || $bucket === '') {
                Log::error('RemoteFiles: storage config needs a `publicUrl` (or, for S3, a `bucket`) to build URLs');

                return '';
            }
            $base = "https://{$bucket}.s3.amazonaws.com";
        }

        return rtrim($base, '/') . '/' . $this->key($remote);
    }

    /**
     * Client config, with the R2 defaults when `accountId` is set.
     *
     * @return array<\AsyncAws\Core\Configuration::OPTION_*, string>
     */
    public function clientConfig(): array
    {
        $defaults = [];
        $accountId = (string)($this->config['accountId'] ?? '');
        if ($accountId !== '') {
            $defaults = [
                'endpoint' => "https://{$accountId}.r2.cloudflarestorage.com",
                'region' => 'auto',
                'pathStyleEndpoint' => 'true',
            ];
        }

        /** @var array<\AsyncAws\Core\Configuration::OPTION_*, string> $config */
        $config = array_filter((array)($this->config['clientConfig'] ?? []), fn($value) => $value !== null);

        return $config + $defaults;
    }

    /**
     * The object key for a remote path.
     *
     * @param string $path The remote path
     * @return string
     */
    protected function key(string $path): string
    {
        $prefix = trim((string)($this->config['prefix'] ?? ''), '/');

        return $prefix === '' ? $path : "{$prefix}/{$path}";
    }

    /**
     * @return string
     * @throws \Cake\Core\Exception\CakeException When `bucket` is missing
     */
    protected function bucket(): string
    {
        $bucket = $this->config['bucket'] ?? null;
        if (!is_string($bucket) || $bucket === '') {
            throw new CakeException('RemoteFiles storage config requires a `bucket`');
        }

        return $bucket;
    }

    /**
     * @return \AsyncAws\S3\S3Client
     */
    protected function client(): S3Client
    {
        return $this->client ??= new S3Client($this->clientConfig());
    }
}
