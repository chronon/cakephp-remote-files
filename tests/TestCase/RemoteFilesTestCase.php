<?php
declare(strict_types=1);

namespace RemoteFiles\Test\TestCase;

use Cake\Core\Configure;
use Cake\TestSuite\TestCase;

abstract class RemoteFilesTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('RemoteFiles', [
            'RemoteStorage' => 'S3',
            'S3' => [
                'bucket' => 'test-bucket',
                'prefix' => 'files/test',
                'clientConfig' => [
                    'region' => 'us-east-2',
                    'accessKeyId' => 's3key123',
                    'accessKeySecret' => 's3secret123',
                ],
            ],
            'R2' => [
                'accountId' => 'cfaccount123',
                'bucket' => 'r2-bucket',
                'prefix' => 'files/test',
                'publicUrl' => 'https://files.example.com',
                'clientConfig' => [
                    'accessKeyId' => 'r2key123',
                    'accessKeySecret' => 'r2secret123',
                ],
            ],
            'Cloudflare' => [
                'Images' => [
                    'apiUrl' => 'https://api.cloudflare.com/client/v4/accounts/%s/images/v1',
                    'delivery' => [
                        'url' => 'https://imagedelivery.net',
                        'hash' => 'hash123',
                    ],
                    'Auth' => [
                        'account' => 'cfaccount123',
                        'token' => 'cftoken123',
                    ],
                ],
            ],
        ]);
    }
}
