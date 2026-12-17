<?php
declare(strict_types=1);

namespace RemoteFiles\Test\TestCase\Lib;

use Cake\Core\Configure;
use Cake\Core\Exception\CakeException;
use RemoteFiles\Lib\ManagerFactory;
use RemoteFiles\Lib\S3Manager;
use RemoteFiles\Test\TestApp\Lib\RecordingManager;
use RemoteFiles\Test\TestCase\RemoteFilesTestCase;
use stdClass;

class ManagerFactoryTest extends RemoteFilesTestCase
{
    public function testDefaultsToR2WithS3Manager(): void
    {
        Configure::delete('RemoteFiles.RemoteStorage');

        $manager = ManagerFactory::create();
        $this->assertInstanceOf(S3Manager::class, $manager);
        $this->assertSame('https://files.example.com/files/test/foo.pdf', $manager->getRemoteUrl('foo.pdf'));
    }

    public function testPassesStorageConfig(): void
    {
        $manager = ManagerFactory::create();

        $this->assertSame('https://test-bucket.s3.amazonaws.com/files/test/foo.pdf', $manager->getRemoteUrl('foo.pdf'));
    }

    public function testShortClassName(): void
    {
        Configure::write('RemoteFiles.S3.managerClass', 'S3Manager');

        $this->assertInstanceOf(S3Manager::class, ManagerFactory::create());
    }

    public function testFullyQualifiedClassName(): void
    {
        Configure::write('RemoteFiles.RemoteStorage', 'Recording');
        Configure::write('RemoteFiles.Recording.managerClass', RecordingManager::class);

        $this->assertInstanceOf(RecordingManager::class, ManagerFactory::create());
    }

    public function testMissingStorageConfig(): void
    {
        Configure::write('RemoteFiles.RemoteStorage', 'Nope');

        $this->expectException(CakeException::class);
        ManagerFactory::create();
    }

    public function testClassNotImplementingInterface(): void
    {
        Configure::write('RemoteFiles.S3.managerClass', stdClass::class);

        $this->expectException(CakeException::class);
        ManagerFactory::create();
    }
}
