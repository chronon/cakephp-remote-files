<?php
declare(strict_types=1);

namespace RemoteFiles\Lib;

use Cake\Core\Configure;
use Cake\Core\Exception\CakeException;

class ManagerFactory
{
    /**
     * Create the manager for the storage named by `RemoteFiles.RemoteStorage` (default `R2`).
     *
     * The storage's config array is passed to the manager. Its `managerClass` (default `S3Manager`) is either a
     * class name in this namespace or a fully qualified class name.
     *
     * @return \RemoteFiles\Lib\RemoteManagerInterface
     * @throws \Cake\Core\Exception\CakeException When the storage config or manager is missing or invalid
     */
    public static function create(): RemoteManagerInterface
    {
        $storage = Configure::read('RemoteFiles.RemoteStorage') ?: 'R2';
        $config = Configure::read("RemoteFiles.{$storage}");
        if (!is_array($config)) {
            throw new CakeException("No RemoteFiles config for storage `{$storage}`");
        }
        $class = $config['managerClass'] ?? null ?: 'S3Manager';
        if (!is_string($class)) {
            throw new CakeException("Invalid RemoteFiles managerClass for storage `{$storage}`");
        }
        if (!str_contains($class, '\\')) {
            $class = __NAMESPACE__ . '\\' . $class;
        }
        if (!is_subclass_of($class, RemoteManagerInterface::class)) {
            throw new CakeException("`{$class}` must implement " . RemoteManagerInterface::class);
        }

        return new $class($config);
    }
}
