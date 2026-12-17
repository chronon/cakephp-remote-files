<?php
declare(strict_types=1);

namespace RemoteFiles\Model\Behavior;

use ArrayObject;
use Cake\Core\Configure;
use Cake\Core\Exception\CakeException;
use Cake\Database\TypeFactory;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\Log\Log;
use Cake\ORM\Behavior;
use Cake\Utility\Text;
use Psr\Http\Message\UploadedFileInterface;
use RemoteFiles\Database\Type\FileType;
use RemoteFiles\Lib\CloudflareImage;
use RemoteFiles\Lib\ManagerFactory;
use RemoteFiles\Lib\RemoteManagerInterface;
use Throwable;
use WeakMap;

/**
 * Uploads files to remote storage or Cloudflare Images on save, and removes them after delete.
 *
 * Each config key other than `defaults` is an upload field, with settings merged over `defaults`.
 */
class UploadBehavior extends Behavior
{
    /**
     * @var array<string, mixed>
     */
    protected array $_defaultConfig = [
        'defaults' => [
            'remoteField' => 'remote',
            'extField' => 'extension',
            'cloudflareImage' => false,
            'deleteEnabled' => true,
        ],
    ];

    protected RemoteManagerInterface $manager;

    /**
     * Uploads queued in `beforeSave` and the files they replace, per entity.
     *
     * @var \WeakMap<\Cake\Datasource\EntityInterface, array{
     *     uploads: list<array{settings: array<string, mixed>, file: \Psr\Http\Message\UploadedFileInterface, remote: string, extension: string}>,
     *     replaced: list<array{settings: array<string, mixed>, remote: string, extension: string}>
     * }>
     */
    protected WeakMap $pending;

    /**
     * @param array<string, mixed> $config The behavior config
     * @return void
     */
    public function initialize(array $config): void
    {
        TypeFactory::map('remote.file', FileType::class);
        $schema = $this->_table->getSchema();
        foreach (array_keys($this->fieldSettings()) as $field) {
            if ($schema->hasColumn($field)) {
                $schema->setColumnType($field, 'remote.file');
            }
        }
        $this->_table->setSchema($schema);

        $this->manager = ManagerFactory::create();
        $this->pending = new WeakMap();
    }

    /**
     * Drop empty uploads for fields that allow empty values, so the existing value is kept.
     *
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event The event
     * @param \ArrayObject<string, mixed> $data The request data
     * @param \ArrayObject<string, mixed> $options The marshal options
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        foreach (array_keys($this->fieldSettings()) as $field) {
            $upload = $data[$field] ?? null;
            if (
                $upload instanceof UploadedFileInterface &&
                $upload->getError() === UPLOAD_ERR_NO_FILE &&
                $this->_table->getValidator()->isEmptyAllowed($field, false)
            ) {
                unset($data[$field]);
            }
        }
    }

    /**
     * Name each new upload and set its fields on the entity, queueing the upload for `afterSave`.
     *
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event The event
     * @param \Cake\Datasource\EntityInterface $entity The entity
     * @param \ArrayObject<string, mixed> $options The save options
     * @return void
     * @throws \Cake\Core\Exception\CakeException When an upload failed
     */
    public function beforeSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $uploads = [];
        $replaced = [];
        foreach ($this->fieldSettings() as $field => $settings) {
            $file = $entity->get($field);
            if (!$file instanceof UploadedFileInterface) {
                continue;
            }
            if ($file->getError() !== UPLOAD_ERR_OK) {
                throw new CakeException("There was an error uploading `{$field}`");
            }

            $oldRemote = $entity->isNew() ? null : $entity->getOriginal($settings['remoteField']);
            if (is_string($oldRemote) && $oldRemote !== '') {
                $replaced[] = [
                    'settings' => $settings,
                    'remote' => $oldRemote,
                    'extension' => (string)$entity->getOriginal($settings['extField']),
                ];
            }

            $prefix = $settings['prefix'] ?? null ?: $this->_table->getTable();
            $clientName = (string)$file->getClientFilename();
            $extension = pathinfo($clientName, PATHINFO_EXTENSION);
            $remote = Configure::read('RemoteFiles.globalPrefix', '') . $prefix . '-' . Text::uuid();

            $entity->set($field, $clientName);
            $entity->set($settings['remoteField'], $remote);
            $entity->set($settings['extField'], $extension);
            $uploads[] = ['settings' => $settings, 'file' => $file, 'remote' => $remote, 'extension' => $extension];
        }

        if ($uploads) {
            $this->pending[$entity] = ['uploads' => $uploads, 'replaced' => $replaced];
        }
    }

    /**
     * Upload the queued files, then delete the files they replaced once the transaction commits.
     *
     * This runs inside the save transaction, so a failed upload rolls the save back.
     *
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event The event
     * @param \Cake\Datasource\EntityInterface $entity The entity
     * @param \ArrayObject<string, mixed> $options The save options
     * @return void
     * @throws \Cake\Core\Exception\CakeException When an upload fails
     */
    public function afterSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $pending = $this->pending[$entity] ?? null;
        if ($pending === null) {
            return;
        }
        unset($this->pending[$entity]);

        foreach ($pending['uploads'] as $upload) {
            $this->upload($upload['settings'], $upload['file'], $upload['remote'], $upload['extension']);
        }
        foreach ($pending['replaced'] as $old) {
            $this->deleteAfterCommit($old['settings'], $old['remote'], $old['extension']);
        }
    }

    /**
     * Delete the entity's remote files once the transaction commits.
     *
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event The event
     * @param \Cake\Datasource\EntityInterface $entity The deleted entity
     * @param \ArrayObject<string, mixed> $options The delete options
     * @return void
     */
    public function afterDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        foreach ($this->fieldSettings() as $settings) {
            $remote = $entity->get($settings['remoteField']);
            if (is_string($remote) && $remote !== '') {
                $this->deleteAfterCommit($settings, $remote, (string)$entity->get($settings['extField']));
            }
        }
    }

    /**
     * Upload a file to Cloudflare Images for image fields, or to remote storage otherwise.
     *
     * @param array<string, mixed> $settings The field settings
     * @param \Psr\Http\Message\UploadedFileInterface $file The uploaded file
     * @param string $remote The remote name, without extension
     * @param string $extension The file extension
     * @return void
     * @throws \Cake\Core\Exception\CakeException When the upload fails
     */
    protected function upload(array $settings, UploadedFileInterface $file, string $remote, string $extension): void
    {
        $fileName = "{$remote}.{$extension}";
        if ($settings['cloudflareImage']) {
            if (!$this->cloudflare()->upload($file, $remote)) {
                throw new CakeException("There was an error uploading `{$fileName}` to Cloudflare Images");
            }

            return;
        }

        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        if (!$this->manager->remoteWrite($fileName, $stream->getContents())) {
            throw new CakeException("There was an error remote writing `{$fileName}`");
        }
    }

    /**
     * Delete a remote file after the outermost transaction commits, or now if there is none.
     *
     * Failures are logged, not thrown.
     *
     * @param array<string, mixed> $settings The field settings
     * @param string $remote The remote name, without extension
     * @param string $extension The file extension
     * @return void
     */
    protected function deleteAfterCommit(array $settings, string $remote, string $extension): void
    {
        if ($settings['deleteEnabled'] !== true) {
            return;
        }
        $this->_table->getConnection()->afterCommit(function () use ($settings, $remote, $extension): void {
            try {
                if ($settings['cloudflareImage']) {
                    $this->cloudflare()->delete($remote);
                } else {
                    $this->manager->remoteDelete("{$remote}.{$extension}");
                }
            } catch (Throwable $e) {
                Log::error("RemoteFiles: could not delete `{$remote}`: " . $e->getMessage());
            }
        });
    }

    /**
     * @return \RemoteFiles\Lib\CloudflareImage
     */
    protected function cloudflare(): CloudflareImage
    {
        return new CloudflareImage();
    }

    /**
     * Upload field settings merged over `defaults`. Non-array config values are behavior options, not fields.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function fieldSettings(): array
    {
        $config = $this->getConfig();
        $defaults = $config['defaults'];
        unset($config['defaults']);

        return array_map(fn(array $settings): array => $settings + $defaults, array_filter($config, 'is_array'));
    }
}
