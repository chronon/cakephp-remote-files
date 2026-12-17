# RemoteFiles plugin for CakePHP

Uploads files to Cloudflare R2 or Amazon S3, and images to Cloudflare Images, through an ORM behavior, and
builds their URLs in views.

## Requirements

* PHP 8.5+
* CakePHP 5.4.5+

## Installation

```
composer require chronon/remote-files
bin/cake plugin load RemoteFiles
```

## Configuration

Files are stored in Cloudflare R2 by default:

```php
'RemoteFiles' => [
    // Optional, the storage config to use. Defaults to `R2`.
    'RemoteStorage' => 'R2',
    // Optional, prepended to every uploaded file name.
    'globalPrefix' => '',
    'R2' => [
        // Sets the R2 endpoint, `auto` region and path-style requests.
        'accountId' => env('CLOUDFLARE_ACCOUNT_ID'),
        'bucket' => env('R2_BUCKET'),
        'prefix' => 'files/example.com',
        // Required for R2: the bucket's custom domain or r2.dev URL.
        'publicUrl' => env('R2_PUBLIC_URL'),
        // Passed to AsyncAws\S3\S3Client, overriding the defaults set by `accountId`.
        'clientConfig' => [
            'accessKeyId' => env('R2_ACCESS_KEY_ID'),
            'accessKeySecret' => env('R2_SECRET_ACCESS_KEY'),
        ],
    ],
    'Cloudflare' => [
        'Images' => [
            'apiUrl' => 'https://api.cloudflare.com/client/v4/accounts/%s/images/v1',
            'delivery' => [
                'url' => 'https://imagedelivery.net',
                'hash' => 'your-account-hash',
            ],
            'Auth' => [
                'account' => env('CLOUDFLARE_ACCOUNT_ID'),
                'token' => env('CLOUDFLARE_IMAGES_TOKEN'),
            ],
            // Optional, passed to Cake\Http\Client, e.g. a `timeout`, or an `adapter` to stub requests in tests.
            'clientConfig' => [],
        ],
    ],
],
```

To use Amazon S3 instead, set `'RemoteStorage' => 'S3'` and add:

```php
'S3' => [
    'bucket' => env('AWS_S3_BUCKET'),
    'prefix' => 'files/example.com',
    // Optional, e.g. a CDN domain. Defaults to https://<bucket>.s3.amazonaws.com
    'publicUrl' => null,
    'clientConfig' => [
        'region' => env('AWS_S3_REGION'),
        'accessKeyId' => env('AWS_S3_KEY'),
        'accessKeySecret' => env('AWS_S3_SECRET'),
    ],
],
```

Each storage config may also set `managerClass`, a class in `RemoteFiles\Lib` or a fully qualified class
implementing `RemoteManagerInterface`. It defaults to `S3Manager`, which serves both R2 and S3. Tests can point
it at a stub so no requests are made.

## Upload behavior

Each key is an upload field. On save, an uploaded file is sent to remote storage, or to Cloudflare Images when
`cloudflareImage` is set. The field is set to the client file name, and the remote name and extension are stored
in the `remoteField` and `extField` columns.

```php
$this->addBehavior('RemoteFiles.Upload', [
    'image' => [
        'cloudflareImage' => true,
        'prefix' => 'gallery',
    ],
]);
```

| Option            | Default        | Description                                                             |
|-------------------|----------------|-------------------------------------------------------------------------|
| `remoteField`     | `remote`       | Column for the remote file name, without extension                      |
| `extField`        | `extension`    | Column for the file extension                                           |
| `prefix`          | the table name | Prefix of the generated remote file name                                |
| `cloudflareImage` | `false`        | Upload to, and delete from, Cloudflare Images instead of remote storage |
| `deleteEnabled`   | `true`         | Delete the remote file when the entity is deleted or the file replaced  |

Defaults for every field can be changed with the `defaults` key. An empty upload is dropped before marshalling
when the field's validator allows empty values, so editing a record without choosing a file keeps the existing
one.

The upload runs after the row is written, inside the save transaction, so a failed upload rolls the save back
and a failed save uploads nothing. Deleting a record, or replacing its file, removes the old remote file once
the outermost transaction commits, and not at all if it rolls back. This also works for records saved or
deleted through an association. For dependent `hasMany` associations, set `cascadeCallbacks` so the children's
files are deleted too.

Remote deletes run after the commit, so a failed delete is logged, not thrown. Image fields are deleted from
Cloudflare Images only. Building a file URL logs an error and returns an empty string when the storage config
can't build one.

Uploads run while the save transaction is open, so a slow upload holds its row locks. Set a Cloudflare
`timeout` in `clientConfig` to bound it.

Known gaps:

* A file uploaded before the save fails is left behind. This happens when the commit fails after the upload,
  when a later upload field on the same entity fails, or when a later record in the same associated save fails.
* On connections with savepoints enabled, a file can still be deleted after its nested transaction is rolled
  back, because Cake keeps the after-commit callback until the outer transaction commits.
* A save with `'atomic' => false` outside a transaction keeps its row when the upload fails.

## Helper

```php
$this->addHelper('RemoteFiles.RemoteFile');

echo $this->RemoteFile->image($entity->remote, ['alt' => 'Photo', 'variant' => 'thumbnail']);
echo $this->RemoteFile->file($entity->remote, $entity->extension);
```

`image()` uses the Cloudflare Images `default` variant unless `variant` is given, and adds the `img-fluid` class
unless `class` is given. The same URL builders are available outside views through
`RemoteFiles\Lib\RemotePathTrait`.

## Versions

* `1.x`: CakePHP 4
* `2.x`: CakePHP 5, PHP 8.1+
* `3.x`: CakePHP 5.4+, PHP 8.5+
* `4.x`: CakePHP 5.4.5+, PHP 8.5+. R2 by default, direct Cloudflare Images uploads

## Upgrading from 3.x

* Storage config is passed to the manager, and `RemoteStorage` defaults to `R2`. Set `'RemoteStorage' => 'S3'`
  to stay on S3.
* `bucket` moves out of `clientConfig` to the storage config, and `clientConfig` is now passed to
  `AsyncAws\S3\S3Client`: use `accessKeyId` and `accessKeySecret` instead of `credentials`, and drop `version`.
* `deliveryBase` is replaced by `publicUrl`.
* `cloudflareImage` fields upload straight to Cloudflare Images and are no longer written to remote storage.
  Existing image IDs keep working. The copies 3.x stored in S3 are not deleted with their images; remove
  them by key prefix (the table name, e.g. `content_images-`) if they're no longer needed.
* `CloudflareImage::uploadUrl()` is replaced by `upload()`, and its client is a `Cake\Http\Client`.
