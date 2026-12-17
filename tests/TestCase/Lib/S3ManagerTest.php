<?php
declare(strict_types=1);

namespace RemoteFiles\Test\TestCase\Lib;

use AsyncAws\S3\S3Client;
use Cake\Core\Configure;
use Cake\Core\Exception\CakeException;
use RemoteFiles\Lib\S3Manager;
use RemoteFiles\Test\TestCase\RemoteFilesTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class S3ManagerTest extends RemoteFilesTestCase
{
    /**
     * @var list<array{method: string, url: string, body: string, headers: array<string, list<string>>}>
     */
    protected array $requests = [];

    /**
     * A manager for the named storage whose client answers every request with `$status`.
     *
     * @param string $storage The storage config to use
     * @param int $status The HTTP status to answer with
     * @return \RemoteFiles\Lib\S3Manager
     */
    protected function manager(string $storage = 'S3', int $status = 200): S3Manager
    {
        $this->requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($status) {
            $this->requests[] = [
                'method' => $method,
                'url' => $url,
                'body' => (string)($options['body'] ?? ''),
                'headers' => $options['normalized_headers'] ?? [],
            ];
            $body = $status === 200 ? '' : '<Error><Code>AccessDenied</Code><Message>denied</Message></Error>';

            return new MockResponse($body, ['http_code' => $status]);
        });
        $config = Configure::read("RemoteFiles.{$storage}");
        $client = new S3Client((new S3Manager($config))->clientConfig(), null, $http);

        return new S3Manager($config, $client);
    }

    /**
     * The Content-Type of the last request.
     *
     * @return string
     */
    protected function contentType(): string
    {
        $header = $this->requests[0]['headers']['content-type'][0] ?? '';

        return trim(explode(':', $header, 2)[1] ?? '');
    }

    public function testMissingBucketThrowsOnUse(): void
    {
        $manager = new S3Manager(['prefix' => 'files']);

        $this->expectException(CakeException::class);
        $manager->remoteWrite('foo.txt', 'contents');
    }

    public function testMissingBucketAllowedWithPublicUrl(): void
    {
        $manager = new S3Manager(['prefix' => 'files', 'publicUrl' => 'https://files.example.com']);

        $this->assertSame('https://files.example.com/files/foo.pdf', $manager->getRemoteUrl('foo.pdf'));
    }

    public function testRemoteWriteS3(): void
    {
        $this->assertTrue($this->manager()->remoteWrite('foo.txt', 'contents'));
        $this->assertSame('PUT', $this->requests[0]['method']);
        $this->assertSame('https://test-bucket.s3.us-east-2.amazonaws.com/files/test/foo.txt', $this->requests[0]['url']);
        $this->assertSame('contents', $this->requests[0]['body']);
    }

    public function testRemoteWriteSendsDetectedContentType(): void
    {
        $this->assertTrue($this->manager()->remoteWrite('doc.pdf', "%PDF-1.4\n%test\n"));
        $this->assertSame('application/pdf', $this->contentType());

        $this->assertTrue($this->manager()->remoteWrite('notes.txt', 'plain text'));
        $this->assertSame('text/plain', $this->contentType());
    }

    public function testRemoteWriteR2(): void
    {
        $this->assertTrue($this->manager('R2')->remoteWrite('foo.txt', 'contents'));
        $this->assertSame(
            'https://cfaccount123.r2.cloudflarestorage.com/r2-bucket/files/test/foo.txt',
            $this->requests[0]['url'],
        );
    }

    public function testRemoteWriteFailure(): void
    {
        $this->assertFalse($this->manager('S3', 403)->remoteWrite('foo.txt', 'contents'));
    }

    public function testRemoteDelete(): void
    {
        $this->assertTrue($this->manager('R2')->remoteDelete('foo.txt'));
        $this->assertSame('DELETE', $this->requests[0]['method']);
        $this->assertSame(
            'https://cfaccount123.r2.cloudflarestorage.com/r2-bucket/files/test/foo.txt',
            $this->requests[0]['url'],
        );
    }

    public function testRemoteDeleteFailure(): void
    {
        $this->assertFalse($this->manager('R2', 403)->remoteDelete('foo.txt'));
    }

    public function testR2ClientDefaults(): void
    {
        $config = (new S3Manager(Configure::read('RemoteFiles.R2')))->clientConfig();

        $this->assertSame('https://cfaccount123.r2.cloudflarestorage.com', $config['endpoint']);
        $this->assertSame('auto', $config['region']);
        $this->assertSame('true', $config['pathStyleEndpoint']);
    }

    public function testClientConfigOverridesR2Defaults(): void
    {
        $config = (new S3Manager([
            'bucket' => 'b',
            'accountId' => 'abc',
            'clientConfig' => ['region' => 'wnam', 'endpoint' => null],
        ]))->clientConfig();

        $this->assertSame('wnam', $config['region']);
        $this->assertSame('https://abc.r2.cloudflarestorage.com', $config['endpoint'], 'A null value keeps the default');
    }

    public function testGetRemoteUrlS3Default(): void
    {
        $this->assertSame(
            'https://test-bucket.s3.amazonaws.com/files/test/foo.pdf',
            (new S3Manager(Configure::read('RemoteFiles.S3')))->getRemoteUrl('foo.pdf'),
        );
    }

    public function testGetRemoteUrlWithoutPrefix(): void
    {
        $this->assertSame(
            'https://test-bucket.s3.amazonaws.com/foo.pdf',
            (new S3Manager(['bucket' => 'test-bucket', 'prefix' => '']))->getRemoteUrl('foo.pdf'),
        );
    }

    public function testGetRemoteUrlPublicUrl(): void
    {
        $config = ['publicUrl' => 'https://files.example.com/'] + Configure::read('RemoteFiles.R2');

        $this->assertSame(
            'https://files.example.com/files/test/foo.pdf',
            (new S3Manager($config))->getRemoteUrl('foo.pdf'),
        );
    }

    public function testGetRemoteUrlR2WithoutPublicUrlIsEmpty(): void
    {
        $config = ['publicUrl' => ''] + Configure::read('RemoteFiles.R2');

        $this->assertSame('', (new S3Manager($config))->getRemoteUrl('foo.pdf'));
    }

    public function testGetRemoteUrlWithoutBucketOrPublicUrlIsEmpty(): void
    {
        $this->assertSame('', (new S3Manager(['prefix' => 'files']))->getRemoteUrl('foo.pdf'));
    }
}
