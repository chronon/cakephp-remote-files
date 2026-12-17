<?php
declare(strict_types=1);

namespace RemoteFiles\Test\TestCase\Lib;

use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\Http\Client\Exception\NetworkException;
use Cake\Http\Client\Request;
use Cake\Http\Client\Response;
use InvalidArgumentException;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Psr\Http\Message\RequestInterface;
use RemoteFiles\Lib\CloudflareImage;
use RemoteFiles\Test\TestApp\Http\QueueAdapter;
use RemoteFiles\Test\TestCase\RemoteFilesTestCase;

class CloudflareImageTest extends RemoteFilesTestCase
{
    protected QueueAdapter $adapter;

    /**
     * @param list<\Cake\Http\Client\Response|\Throwable> $queue Responses or exceptions, in order
     * @param array{token?: string, account?: string, apiUrl?: string} $config Config overrides
     * @return \RemoteFiles\Lib\CloudflareImage
     */
    protected function cloudflare(array $queue, array $config = []): CloudflareImage
    {
        $this->adapter = new QueueAdapter($queue);

        return new CloudflareImage($config, new Client(['adapter' => $this->adapter]));
    }

    protected function response(int $status, string $body = ''): Response
    {
        return new Response(["HTTP/1.1 {$status} Status"], $body);
    }

    protected function lastRequest(): RequestInterface
    {
        $this->assertCount(1, $this->adapter->requests);

        return $this->adapter->requests[0];
    }

    protected function image(): UploadedFile
    {
        $stream = (new StreamFactory())->createStream('image bytes');
        $stream->seek(3);

        return new UploadedFile($stream, 11, UPLOAD_ERR_OK, 'photo.jpg', 'image/jpeg');
    }

    public function testDefaultClient(): void
    {
        $this->assertInstanceOf(Client::class, (new CloudflareImage())->client);
    }

    public function testClientConfig(): void
    {
        $adapter = new QueueAdapter([$this->response(200, '{"success":true}')]);
        Configure::write('RemoteFiles.Cloudflare.Images.clientConfig', ['adapter' => $adapter, 'timeout' => 5]);

        $cloudflare = new CloudflareImage();
        $this->assertSame(5, $cloudflare->client->getConfig('timeout'));
        $this->assertTrue($cloudflare->delete('17'));
        $this->assertCount(1, $adapter->requests);
    }

    public function testMissingConfigThrows(): void
    {
        Configure::delete('RemoteFiles.Cloudflare.Images.Auth.token');

        $this->expectException(InvalidArgumentException::class);
        new CloudflareImage();
    }

    public function testConfigOverridesAndEmptyValuesFallBack(): void
    {
        $cloudflare = $this->cloudflare(
            [$this->response(200, '{"success":true}')],
            ['token' => 'override-token', 'account' => '', 'apiUrl' => 'https://cf.test/%s/images'],
        );

        $this->assertTrue($cloudflare->delete('img'));
        $request = $this->lastRequest();
        $this->assertSame('https://cf.test/cfaccount123/images/img', (string)$request->getUri());
        $this->assertSame('Bearer override-token', $request->getHeaderLine('Authorization'));
    }

    public function testUploadSuccess(): void
    {
        $cloudflare = $this->cloudflare([$this->response(200, '{"success":true,"result":{"id":"17"}}')]);

        $this->assertTrue($cloudflare->upload($this->image(), '17'));
        $request = $this->lastRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame(
            'https://api.cloudflare.com/client/v4/accounts/cfaccount123/images/v1',
            (string)$request->getUri(),
        );
        $this->assertSame('Bearer cftoken123', $request->getHeaderLine('Authorization'));
        $this->assertStringStartsWith('multipart/form-data', $request->getHeaderLine('Content-Type'));
        $body = (string)$request->getBody();
        $this->assertStringContainsString('name="file"; filename="photo.jpg"', $body);
        $this->assertStringContainsString('image bytes', $body);
        $this->assertMatchesRegularExpression('/name="id"\r\n\r\n17\r\n/', $body);
    }

    public function testUploadUnsuccessfulBody(): void
    {
        $cloudflare = $this->cloudflare([$this->response(200, '{"success":false}')]);

        $this->assertFalse($cloudflare->upload($this->image(), '17'));
    }

    public function testUploadInvalidJson(): void
    {
        $cloudflare = $this->cloudflare([$this->response(200, 'not json')]);

        $this->assertFalse($cloudflare->upload($this->image(), '17'));
    }

    public function testUploadServerError(): void
    {
        $cloudflare = $this->cloudflare([$this->response(500)]);

        $this->assertFalse($cloudflare->upload($this->image(), '17'));
    }

    public function testUploadConnectionError(): void
    {
        $request = new Request('https://cf.test', 'POST');
        $cloudflare = $this->cloudflare([new NetworkException('down', $request)]);

        $this->assertFalse($cloudflare->upload($this->image(), '17'));
    }

    public function testDelete(): void
    {
        $cloudflare = $this->cloudflare([$this->response(200, '{"success":true}')]);

        $this->assertTrue($cloudflare->delete('17'));
        $request = $this->lastRequest();
        $this->assertSame('DELETE', $request->getMethod());
        $this->assertStringEndsWith('/images/v1/17', (string)$request->getUri());
    }

    public function testDeleteNotFound(): void
    {
        $cloudflare = $this->cloudflare([$this->response(404)]);

        $this->assertFalse($cloudflare->delete('17'));
    }

    public function testGet(): void
    {
        $cloudflare = $this->cloudflare([$this->response(200, '{"success":true,"result":{"id":"17"}}')]);

        $this->assertSame('{"success":true,"result":{"id":"17"}}', $cloudflare->get('17'));
        $this->assertSame('GET', $this->lastRequest()->getMethod());
    }

    public function testGetFailure(): void
    {
        $cloudflare = $this->cloudflare([$this->response(404)]);

        $this->assertNull($cloudflare->get('17'));
    }
}
