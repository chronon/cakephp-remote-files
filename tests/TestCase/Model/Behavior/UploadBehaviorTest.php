<?php
declare(strict_types=1);

namespace RemoteFiles\Test\TestCase\Model\Behavior;

use Cake\Core\Configure;
use Cake\Core\Exception\CakeException;
use Cake\Http\Client;
use Cake\Http\Client\Response;
use Cake\ORM\Table;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use RemoteFiles\Lib\CloudflareImage;
use RemoteFiles\Test\TestApp\Http\QueueAdapter;
use RemoteFiles\Test\TestApp\Lib\RecordingManager;
use RemoteFiles\Test\TestApp\Model\Behavior\TestUploadBehavior;
use RemoteFiles\Test\TestCase\RemoteFilesTestCase;

class UploadBehaviorTest extends RemoteFilesTestCase
{
    protected array $fixtures = ['plugin.RemoteFiles.Uploads', 'plugin.RemoteFiles.Galleries'];

    protected Table $Uploads;

    /**
     * @var list<array{request: \Psr\Http\Message\RequestInterface}>
     */
    protected QueueAdapter $cloudflareAdapter;

    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('RemoteFiles.RemoteStorage', 'Recording');
        Configure::write('RemoteFiles.Recording.managerClass', RecordingManager::class);
        RecordingManager::reset();
        TestUploadBehavior::$cloudflare = null;
        $this->Uploads = $this->table(['filename' => []]);
    }

    /**
     * @param array<string, mixed> $config
     */
    protected function table(array $config): Table
    {
        $this->getTableLocator()->clear();
        $table = $this->getTableLocator()->get('Uploads');
        $table->addBehavior('Upload', ['className' => TestUploadBehavior::class] + $config);

        return $table;
    }

    protected function upload(int $error = UPLOAD_ERR_OK, string $name = 'Report.PDF'): UploadedFile
    {
        $stream = (new StreamFactory())->createStream('file contents');
        $stream->seek(5);

        return new UploadedFile($stream, 13, $error, $name, 'application/pdf');
    }

    protected function fakeCloudflare(int $responses, int $status = 200): void
    {
        $body = (string)json_encode(['success' => $status === 200]);
        $queue = array_fill(0, $responses, new Response(["HTTP/1.1 {$status} Status"], $body));
        $this->cloudflareAdapter = new QueueAdapter($queue);
        TestUploadBehavior::$cloudflare = new CloudflareImage([], new Client(['adapter' => $this->cloudflareAdapter]));
    }

    public function testColumnTypeMapped(): void
    {
        $this->assertSame('remote.file', $this->Uploads->getSchema()->getColumnType('filename'));
        $this->assertSame('string', $this->Uploads->getSchema()->getColumnType('remote'));
    }

    public function testSaveUploadsFile(): void
    {
        $entity = $this->Uploads->newEntity(['filename' => $this->upload()]);

        $this->assertNotFalse($this->Uploads->save($entity));
        $this->assertSame('Report.PDF', $entity->get('filename'));
        $this->assertSame('PDF', $entity->get('extension'));
        $this->assertMatchesRegularExpression('/^uploads-[0-9a-f-]{36}$/', $entity->get('remote'));
        $this->assertSame(
            [$entity->get('remote') . '.PDF' => 'file contents'],
            RecordingManager::$writes,
        );

        $saved = $this->Uploads->get($entity->get('id'));
        $this->assertSame('Report.PDF', $saved->get('filename'));
    }

    public function testPrefixes(): void
    {
        Configure::write('RemoteFiles.globalPrefix', 'site/');
        $Uploads = $this->table(['filename' => ['prefix' => 'cert']]);
        $entity = $Uploads->newEntity(['filename' => $this->upload()]);

        $this->assertNotFalse($Uploads->save($entity));
        $this->assertStringStartsWith('site/cert-', $entity->get('remote'));
    }

    public function testCustomFieldNames(): void
    {
        $Uploads = $this->table(['remote' => ['remoteField' => 'filename', 'extField' => 'extension']]);
        $entity = $Uploads->newEntity(['remote' => $this->upload()]);

        $this->assertNotFalse($Uploads->save($entity));
        $this->assertSame('Report.PDF', $entity->get('remote'));
        $this->assertStringStartsWith('uploads-', $entity->get('filename'));
    }

    public function testUploadErrorThrows(): void
    {
        $entity = $this->Uploads->newEntity(['filename' => $this->upload(UPLOAD_ERR_PARTIAL)]);

        $this->expectException(CakeException::class);
        $this->Uploads->save($entity);
    }

    public function testRemoteWriteFailureRollsBackSave(): void
    {
        RecordingManager::$fail = true;
        $entity = $this->Uploads->newEntity(['filename' => $this->upload()]);

        try {
            $this->Uploads->save($entity);
            $this->fail('Expected a CakeException');
        } catch (CakeException) {
        }
        $this->assertSame(0, $this->Uploads->find()->count());
    }

    public function testRulesFailureUploadsNothing(): void
    {
        $this->Uploads->rulesChecker()->add(fn() => false, 'never');
        $entity = $this->Uploads->newEntity(['filename' => $this->upload()]);

        $this->assertFalse($this->Uploads->save($entity));
        $this->assertSame([], RecordingManager::$writes);
    }

    public function testReplaceDeletesOldFileAfterSave(): void
    {
        $entity = $this->Uploads->newEntity(['filename' => $this->upload()]);
        $this->Uploads->saveOrFail($entity);
        $old = $entity->get('remote');

        $entity = $this->Uploads->patchEntity($this->Uploads->get($entity->get('id')), [
            'filename' => $this->upload(UPLOAD_ERR_OK, 'New.pdf'),
        ]);
        $this->Uploads->saveOrFail($entity);

        $this->assertNotSame($old, $entity->get('remote'));
        $this->assertArrayHasKey($entity->get('remote') . '.pdf', RecordingManager::$writes);
        $this->assertSame(["{$old}.PDF"], RecordingManager::$deletes);
    }

    public function testReplaceRolledBackKeepsOldFile(): void
    {
        $entity = $this->Uploads->newEntity(['filename' => $this->upload()]);
        $this->Uploads->saveOrFail($entity);

        $this->Uploads->getConnection()->transactional(function () use ($entity): bool {
            $entity = $this->Uploads->patchEntity($this->Uploads->get($entity->get('id')), [
                'filename' => $this->upload(UPLOAD_ERR_OK, 'New.pdf'),
            ]);
            $this->Uploads->saveOrFail($entity);

            return false;
        });

        $this->assertSame([], RecordingManager::$deletes);
    }

    public function testReplaceWithDeleteDisabledKeepsOldFile(): void
    {
        $Uploads = $this->table(['filename' => ['deleteEnabled' => false]]);
        $entity = $Uploads->newEntity(['filename' => $this->upload()]);
        $Uploads->saveOrFail($entity);

        $entity = $Uploads->patchEntity($Uploads->get($entity->get('id')), ['filename' => $this->upload()]);
        $Uploads->saveOrFail($entity);

        $this->assertSame([], RecordingManager::$deletes);
    }

    public function testEmptyUploadKeepsValueWhenEmptyAllowed(): void
    {
        $this->Uploads->getValidator()->allowEmptyFile('filename');
        $entity = $this->Uploads->newEntity(['filename' => $this->upload(UPLOAD_ERR_NO_FILE)]);

        $this->assertFalse($entity->has('filename'));
    }

    public function testEmptyUploadKeptWhenEmptyNotAllowed(): void
    {
        $entity = $this->Uploads->newEntity(['filename' => $this->upload(UPLOAD_ERR_NO_FILE)]);

        $this->assertInstanceOf(UploadedFile::class, $entity->get('filename'));
    }

    public function testDeleteRemovesRemoteFile(): void
    {
        $entity = $this->Uploads->newEntity(['filename' => $this->upload()]);
        $this->Uploads->saveOrFail($entity);

        $this->assertTrue($this->Uploads->delete($entity));
        $this->assertSame([$entity->get('remote') . '.PDF'], RecordingManager::$deletes);
    }

    public function testDeleteWithoutRemoteSkipsRemoteCalls(): void
    {
        $Uploads = $this->table(['filename' => ['cloudflareImage' => true]]);
        $entity = $Uploads->newEntity(['filename' => 'legacy.pdf'], ['validate' => false]);
        $Uploads->saveOrFail($entity);

        $this->assertTrue($Uploads->delete($entity));
        $this->assertSame([], RecordingManager::$deletes);
    }

    public function testDeleteWaitsForCommit(): void
    {
        $entity = $this->Uploads->newEntity(['filename' => $this->upload()]);
        $this->Uploads->saveOrFail($entity);

        $this->Uploads->getConnection()->transactional(function () use ($entity): bool {
            $this->Uploads->deleteOrFail($entity);
            $this->assertSame([], RecordingManager::$deletes);

            return true;
        });

        $this->assertSame([$entity->get('remote') . '.PDF'], RecordingManager::$deletes);
    }

    public function testDeleteFailureAfterCommitIsLogged(): void
    {
        Configure::write('RemoteFiles.RemoteStorage', 'S3');
        Configure::delete('RemoteFiles.S3.bucket');
        $Uploads = $this->table(['filename' => []]);
        $entity = $Uploads->newEntity(
            ['filename' => 'Report.pdf', 'remote' => 'uploads-1', 'extension' => 'pdf'],
            ['validate' => false],
        );
        $Uploads->saveOrFail($entity);

        $this->assertTrue($Uploads->delete($entity));
        $this->assertSame(0, $Uploads->find()->count());
    }

    public function testDeleteRolledBackKeepsFile(): void
    {
        $entity = $this->Uploads->newEntity(['filename' => $this->upload()]);
        $this->Uploads->saveOrFail($entity);

        $this->Uploads->getConnection()->transactional(function () use ($entity): bool {
            $this->Uploads->deleteOrFail($entity);

            return false;
        });

        $this->assertSame([], RecordingManager::$deletes);
        $this->assertSame(1, $this->Uploads->find()->count());
    }

    public function testAssociatedSaveUploadsAndReplaces(): void
    {
        $Galleries = $this->getTableLocator()->get('Galleries');
        $Galleries->hasMany('Uploads');

        $gallery = $Galleries->newEntity(
            ['name' => 'Gallery', 'uploads' => [['filename' => $this->upload()]]],
            ['associated' => ['Uploads']],
        );
        $Galleries->saveOrFail($gallery);
        $old = $gallery->get('uploads')[0]->get('remote');
        $this->assertArrayHasKey("{$old}.PDF", RecordingManager::$writes);

        $gallery = $Galleries->get($gallery->get('id'), contain: ['Uploads']);
        $upload = $gallery->get('uploads')[0];
        $gallery = $Galleries->patchEntity(
            $gallery,
            ['uploads' => [['id' => $upload->get('id'), 'filename' => $this->upload(UPLOAD_ERR_OK, 'New.pdf')]]],
            ['associated' => ['Uploads']],
        );
        $Galleries->saveOrFail($gallery);

        $this->assertSame(["{$old}.PDF"], RecordingManager::$deletes);
    }

    public function testDeleteDisabled(): void
    {
        $Uploads = $this->table(['filename' => ['deleteEnabled' => false]]);
        $entity = $Uploads->newEntity(['filename' => $this->upload()]);
        $Uploads->saveOrFail($entity);

        $this->assertTrue($Uploads->delete($entity));
        $this->assertSame([], RecordingManager::$deletes);
    }

    public function testBehaviorOptionsAreNotFields(): void
    {
        $Uploads = $this->table(['priority' => 5, 'filename' => []]);
        $entity = $Uploads->newEntity(['filename' => $this->upload()]);

        $this->assertNotFalse($Uploads->save($entity));
        $this->assertCount(1, RecordingManager::$writes);
    }

    public function testCloudflareImageUploadAndDelete(): void
    {
        $this->fakeCloudflare(2);
        $Uploads = $this->table(['filename' => ['cloudflareImage' => true]]);
        $entity = $Uploads->newEntity(['filename' => $this->upload()]);
        $Uploads->saveOrFail($entity);
        $remote = $entity->get('remote');

        $this->assertSame([], RecordingManager::$writes, 'Images go straight to Cloudflare, not to storage');
        $upload = $this->cloudflareAdapter->requests[0];
        $this->assertSame('POST', $upload->getMethod());
        $body = (string)$upload->getBody();
        $this->assertStringContainsString('file contents', $body);
        $this->assertMatchesRegularExpression("/name=\"id\"\r\n\r\n{$remote}\r\n/", $body);

        $this->assertTrue($Uploads->delete($entity));
        $this->assertSame([], RecordingManager::$deletes, 'Images are deleted from Cloudflare only');
        $delete = $this->cloudflareAdapter->requests[1];
        $this->assertSame('DELETE', $delete->getMethod());
        $this->assertStringEndsWith("/images/v1/{$remote}", (string)$delete->getUri());
    }

    public function testCloudflareImageUploadFailureThrows(): void
    {
        $this->fakeCloudflare(1, 500);
        $Uploads = $this->table(['filename' => ['cloudflareImage' => true]]);
        $entity = $Uploads->newEntity(['filename' => $this->upload()]);

        try {
            $Uploads->save($entity);
            $this->fail('Expected a CakeException');
        } catch (CakeException $e) {
            $this->assertStringContainsString('Cloudflare Images', $e->getMessage());
        }
        $this->assertSame(0, $Uploads->find()->count());
    }
}
