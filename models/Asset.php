<?php

/**
 * Pimcore
 *
 * This source file is available under two different licenses:
 * - GNU General Public License version 3 (GPLv3)
 * - Pimcore Commercial License (PCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 * @copyright  Copyright (c) Pimcore GmbH (http://www.pimcore.org)
 * @license    http://www.pimcore.org/license GPLv3 and PCL
 */

namespace Pimcore\Model;

use Doctrine\DBAL\Exception\DeadlockException;
use Exception;
use InvalidArgumentException;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToProvideChecksum;
use League\Flysystem\UnableToRetrieveMetadata;
use LogicException;
use Pimcore;
use Pimcore\Cache;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Config;
use Pimcore\Event\AssetEvents;
use Pimcore\Event\FrontendEvents;
use Pimcore\Event\Model\AssetEvent;
use Pimcore\File;
use Pimcore\Helper\TemporaryFileHelperTrait;
use Pimcore\Image;
use Pimcore\Loader\ImplementationLoader\Exception\UnsupportedException;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Logger;
use Pimcore\Messenger\AssetUpdateTasksMessage;
use Pimcore\Messenger\VersionDeleteMessage;
use Pimcore\Model\Asset\Dao;
use Pimcore\Model\Asset\Folder;
use Pimcore\Model\Asset\Image\Thumbnail\Config as ThumbnailConfig;
use Pimcore\Model\Asset\Listing;
use Pimcore\Model\Asset\MetaData\ClassDefinition\Data\Data;
use Pimcore\Model\Asset\MetaData\ClassDefinition\Data\DataDefinitionInterface;
use Pimcore\Model\Element\DuplicateFullPathException;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Service;
use Pimcore\Model\Element\Traits\ScheduledTasksTrait;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\Exception\NotFoundException;
use Pimcore\SystemSettingsConfig;
use Pimcore\Tool;
use Pimcore\Tool\Serialize;
use Pimcore\Tool\Storage;
use RuntimeException;
use stdClass;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\UnserializableKeyException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * @method Dao getDao()
 * @method bool __isBasedOnLatestData()
 * @method int getChildAmount($user = null)
 * @method string|null getCurrentFullPath()
 * @method Version|null getLatestVersion(?int $userId = null, bool $includingPublished = false)
 */
class Asset extends Element\AbstractElement
{
    use ScheduledTasksTrait;
    use TemporaryFileHelperTrait;

    public const string CUSTOM_SETTING_PROCESSING_FAILED = 'pimcore-asset-processing-failed';

    public const string TYPE_ARCHIVE = 'archive';

    public const string TYPE_AUDIO = 'audio';

    public const string TYPE_DOCUMENT = 'document';

    public const string TYPE_FOLDER = 'folder';

    public const string TYPE_IMAGE = 'image';

    public const string TYPE_TEXT = 'text';

    public const string TYPE_UNKNOWN = 'unknown';

    public const string TYPE_VIDEO = 'video';

    /**
     * @internal
     *
     */
    protected string $type = '';

    /**
     * @internal
     *
     */
    protected ?string $filename = null;

    /**
     * @internal
     *
     */
    protected ?string $mimetype = null;

    /**
     * @internal
     *
     * @var resource|null
     */
    protected $stream;

    /**
     * @internal
     *
     */
    protected ?array $versions = null;

    /**
     * @internal
     *
     */
    protected array $metadata = [];

    /**
     * List of some custom settings  [key] => value
     * Here there can be stored some data, eg. the video thumbnail files, ...  of the asset, ...
     *
     * @internal
     *
     */
    protected array $customSettings = [];

    /**
     * @internal
     *
     * @var bool whether custom settings should go into the cache or not -> depending on the size of the data stored there
     */
    protected bool $customSettingsCanBeCached = true;

    /**
     * @internal
     */
    protected bool $customSettingsNeedRefresh = false;

    /**
     * @internal
     *
     */
    protected bool $hasMetaData = false;

    /**
     * @internal
     *
     */
    protected ?Listing $siblings = null;

    /**
     * @internal
     *
     */
    protected bool $dataChanged = false;

    /**
     * @internal
     */
    protected ?int $dataModificationDate = null;

    /**
     * Undo steps for the storage changes of the running save(), applied in reverse order when its transaction fails
     *
     * @internal
     *
     * @var list<callable(): void>
     */
    protected array $storageCompensations = [];

    /**
     * Backups of replaced or removed asset files of the running save(), deleted once its transaction is committed
     *
     * @internal
     *
     * @var list<string>
     */
    protected array $storageBackups = [];

    /**
     * Ids of the assets deleted by the running outermost delete(); their versions are deleted once it is committed
     *
     * @var list<int>|null
     */
    private static ?array $deletedAssetIds = null;

    public function getDataModificationDate(): ?int
    {
        return $this->dataModificationDate;
    }

    /**
     * @return $this
     */
    public function setDataModificationDate(?int $dataModificationDate): static
    {
        $this->dataModificationDate = $dataModificationDate;

        return $this;
    }

    protected function getBlockedVars(): array
    {
        $blockedVars = ['scheduledTasks', 'versions', 'stream', 'storageCompensations', 'storageBackups'];

        if (!$this->isInDumpState()) {
            // for caching asset
            $blockedVars = array_merge($blockedVars, ['children', 'properties']);

            if ($this->customSettingsCanBeCached === false) {
                $blockedVars[] = 'customSettings';
            }
        }

        return $blockedVars;
    }

    public static function getTypes(): array
    {
        $assetsConfig = Config::getSystemConfiguration('assets');
        if (isset($assetsConfig['type_definitions']['map']) && is_array($assetsConfig['type_definitions']['map'])) {
            return array_keys($assetsConfig['type_definitions']['map']);
        }

        return [];
    }

    /**
     * Static helper to get an asset by the passed path
     *
     *
     */
    public static function getByPath(string $path, array $params = []): static|null
    {
        if (!$path) {
            return null;
        }

        $path = Element\Service::correctPath($path);

        try {
            $asset = new static();
            $asset->getDao()->getByPath($path);

            return static::getById(
                $asset->getId(),
                Service::prepareGetByIdParams($params)
            );
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * @internal
     *
     *
     */
    protected static function typeMatch(Asset $asset): bool
    {
        $staticType = static::class;
        if ($staticType !== Asset::class) {
            if (!$asset instanceof $staticType) {
                return false;
            }
        }

        return true;
    }

    public static function getById(int|string $id, array $params = []): ?static
    {
        if (is_string($id)) {
            trigger_deprecation(
                'pimcore/pimcore',
                '11.0',
                sprintf('Passing id as string to method %s is deprecated', __METHOD__)
            );
            $id = is_numeric($id) ? (int)$id : 0;
        }
        if ($id < 1) {
            return null;
        }

        $cacheKey = self::getCacheKey($id);

        $params = Service::prepareGetByIdParams($params);

        if (!$params['force'] && RuntimeCache::isRegistered($cacheKey)) {
            $asset = RuntimeCache::get($cacheKey);
            if ($asset && static::typeMatch($asset)) {
                return $asset;
            }
        }

        if ($params['force'] || !($asset = Cache::load($cacheKey))) {
            $asset = new static();

            try {
                $asset->getDao()->getById($id);

                $className = Pimcore::getContainer()->get('pimcore.class.resolver.asset')->resolve($asset->getType());
                /** @var Asset $newAsset */
                $newAsset = self::getModelFactory()->build($className);

                if (get_class($asset) !== get_class($newAsset)) {
                    $asset = $newAsset;
                    $asset->getDao()->getById($id);
                }

                RuntimeCache::set($cacheKey, $asset);
                if ($asset->getModificationDate() !== null) {
                    $asset->__setDataVersionTimestamp($asset->getModificationDate());
                }

                $asset->resetDirtyMap();

                Cache::save($asset, $cacheKey);
            } catch (NotFoundException|UnsupportedException) {
                $asset = null;
            }
        } else {
            RuntimeCache::set($cacheKey, $asset);
        }

        if ($asset && static::typeMatch($asset)) {
            if ($params['post_load_event']) {
                Pimcore::getEventDispatcher()->dispatch(
                    new AssetEvent($asset, ['params' => $params]),
                    AssetEvents::POST_LOAD
                );
            }
        } else {
            $asset = null;
        }

        return $asset;
    }

    public static function create(int $parentId, array $data = [], bool $save = true): Asset
    {
        // create already the real class for the asset type, this is especially for images, because a system-thumbnail
        // (tree) is generated immediately after creating an image
        $type = self::TYPE_UNKNOWN;
        $tmpFile = null;
        $sourcePath = null;
        try {
            if (
                array_key_exists('filename', $data) &&
                (
                    array_key_exists('data', $data) ||
                    array_key_exists('sourcePath', $data) ||
                    array_key_exists('stream', $data)
                )
            ) {
                $mimeType = 'directory';
                $mimeTypeGuessData = null;
                if (array_key_exists('data', $data) || array_key_exists('stream', $data)) {
                    $tmpFile = PIMCORE_SYSTEM_TEMP_DIRECTORY . '/asset-create-tmp-file-' . uniqid() . '.' . pathinfo($data['filename'], PATHINFO_EXTENSION);
                    $mimeTypeGuessData = $tmpFile;

                    if (!str_starts_with($tmpFile, PIMCORE_SYSTEM_TEMP_DIRECTORY)) {
                        throw new InvalidArgumentException('Invalid filename');
                    }

                    if (array_key_exists('data', $data)) {
                        $filesystem = new Filesystem();
                        $filesystem->dumpFile($tmpFile, $data['data']);
                    } else {
                        $streamMeta = stream_get_meta_data($data['stream']);
                        if (file_exists($streamMeta['uri'])) {
                            // stream is a local file, so we don't have to write a tmp file
                            $mimeTypeGuessData = $streamMeta['uri'];
                        } else {
                            // write a tmp file because the stream isn't a pointer to the local filesystem
                            $isRewindable = @rewind($data['stream']);
                            $dest = fopen($tmpFile, 'w+', false, File::getContext());
                            if ($dest === false) {
                                throw new RuntimeException('Unable to open the temporary file ' . $tmpFile);
                            }
                            stream_copy_to_stream($data['stream'], $dest);
                            $mimeTypeGuessData = $tmpFile;

                            if (!$isRewindable) {
                                $data['stream'] = $dest;
                            } else {
                                // keep the tmp file, the mime type guess and the max pixels check still need it
                                fclose($dest);
                            }
                        }
                    }
                    $mimeType = MimeTypes::getDefault()->guessMimeType($mimeTypeGuessData) ?? 'application/octet-stream';
                } else {
                    $sourcePath = $data['sourcePath'];
                    unset($data['sourcePath']);
                    if (!is_dir($sourcePath)) {
                        $mimeTypeGuessData = $sourcePath;
                        $mimeType = MimeTypes::getDefault()->guessMimeType($mimeTypeGuessData) ?? 'application/octet-stream';
                    }
                }

                $type = self::getTypeFromMimeMapping($mimeType, $data['filename']);
                // only check maxpixels if it is an image
                if ($type === 'image' && $mimeTypeGuessData) {
                    self::checkMaxPixels($mimeTypeGuessData, $data);
                }

                // opened after the max pixels check, so a rejected image does not leak the handle
                if ($sourcePath !== null && is_file($sourcePath)) {
                    $data['stream'] = fopen($sourcePath, 'rb', false, File::getContext());
                    if ($data['stream'] === false) {
                        throw new RuntimeException('Unable to read the source file ' . $sourcePath);
                    }
                }

                if (array_key_exists('type', $data)) {
                    unset($data['type']);
                }
            } elseif (array_key_exists('type', $data)) {
                $type = $data['type'];
                unset($data['type']);
            }

            $className = Pimcore::getContainer()->get('pimcore.class.resolver.asset')->resolve($type)
                ?? throw new InvalidArgumentException('Invalid asset type provided');

            /** @var Asset $asset */
            $asset = self::getModelFactory()->build($className);
            $asset->setParentId($parentId);
            self::checkCreateData($data);
            $asset->setValues($data);

            if ($save) {
                $asset->save();
            }

            return $asset;
        } finally {
            if ($tmpFile !== null && file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    private static function checkMaxPixels(string $localPath, array $data): void
    {
        // this check is intentionally done in Asset::create() because in Asset::update() it would result
        // in an additional download from remote storage if configured, so in terms of performance
        // this is the more efficient way
        $maxPixels = (int)Config::getSystemConfiguration('assets')['image']['max_pixels'];
        if ($maxPixels && $size = @getimagesize($localPath)) {
            $imagePixels = (int)($size[0] * $size[1]);
            if ($imagePixels > $maxPixels) {
                Logger::error("Image to be created $localPath (temp. path) exceeds max pixel size of $maxPixels, you can change the value in config pimcore.assets.image.max_pixels");

                $diff = sqrt(1 + $imagePixels / $maxPixels);
                $suggestion_0 = (int)round($size[0] / $diff, -2, PHP_ROUND_HALF_DOWN);
                $suggestion_1 = (int)round($size[1] / $diff, -2, PHP_ROUND_HALF_DOWN);

                $mp = $maxPixels / 1_000_000;
                $filename = htmlspecialchars((string) $data['filename'], ENT_QUOTES);

                throw new ValidationException("<p>Image dimensions of <em>$filename</em> are too large.</p>
<p>Max size: <code>$mp</code> <abbr title='Million pixels'>Megapixels</abbr></p>
<p>Suggestion: resize to <code>$suggestion_0&times;$suggestion_1</code> pixels or smaller.</p>");
            }
        }
    }

    /**
     *
     *
     * @throws Exception
     */
    public static function getList(array $config = []): Listing
    {
        $listClass = Listing::class;

        /** @var Listing $list */
        $list = self::getModelFactory()->build($listClass);
        $list->setValues($config);

        return $list;
    }

    /**
     *
     *
     * @internal
     */
    public static function getTypeFromMimeMapping(string $mimeType, string $filename): string
    {
        if ($mimeType == 'directory') {
            return 'folder';
        }

        $type = null;
        $assetTypes = Config::getSystemConfiguration('assets')['type_definitions']['map'];

        foreach ($assetTypes as $assetType => $assetTypeConfiguration) {
            foreach ($assetTypeConfiguration['matching'] as $pattern) {
                if (preg_match($pattern, $mimeType . ' .' . pathinfo($filename, PATHINFO_EXTENSION))) {
                    $type = $assetType;

                    break;
                }
            }

            // break at first match
            if ($type) {
                break;
            }
        }

        if (!$type) {
            $type = self::TYPE_UNKNOWN;
        }

        return $type;
    }

    public function save(array $parameters = []): static
    {
        $isUpdate = false;
        $differentOldPath = null;

        try {
            $preEvent = new AssetEvent($this, $parameters);

            if ($this->getId()) {
                $isUpdate = true;
                $this->dispatchEvent($preEvent, AssetEvents::PRE_UPDATE);
            } else {
                $this->dispatchEvent($preEvent, AssetEvents::PRE_ADD);
            }

            $parameters = $preEvent->getArguments();

            $this->correctPath();

            $parameters['isUpdate'] = $isUpdate; // need for $this->update() for certain types (image, video, document)

            // we wrap the save actions in a loop here, to restart the database transactions in the case it fails
            // if a transaction fails it gets restarted $maxRetries times, then the exception is thrown out
            // especially useful to avoid problems with deadlocks in multi-threaded environments (forked workers, ...)
            $maxRetries = 5;
            // storage changes are kept across deadlock retries (a retry reads the binary back from the storage)
            // and undone only when the save finally fails
            $this->storageCompensations = [];
            $this->storageBackups = [];
            for ($retries = 0; $retries < $maxRetries; $retries++) {
                $this->beginTransaction();

                try {
                    if (!$isUpdate) {
                        $this->getDao()->create();
                    }

                    // get the old path from the database before the update is done
                    $oldPath = null;
                    if ($isUpdate) {
                        $oldPath = $this->getDao()->getCurrentFullPath();
                    }

                    // new binary data has to be processed again: drop the failure flag before it is written to the DB
                    if ($this->getDataChanged()) {
                        $this->removeCustomSetting(Asset::CUSTOM_SETTING_PROCESSING_FAILED);
                    }

                    $this->update($parameters);

                    $storage = Storage::get('asset');
                    // if the old path is different from the new path, update all children
                    $updatedChildren = [];
                    if ($oldPath && $oldPath != $this->getRealFullPath()) {
                        $differentOldPath = $oldPath;

                        // First make DB updates:
                        $this->getDao()->updateWorkspaces();
                        $updatedChildren = $this->getDao()->updateChildPaths($oldPath);

                        // then update thumbnails
                        // TODO: determine if failure on moving thumbnails should be ignored
                        $this->relocateThumbnails($oldPath);

                        // finally move the actual assets themselves
                        // We do this last so that any prior errors don't require a rollback
                        // on potentially a remote service.
                        $newPath = $this->getRealFullPath();

                        try {
                            $storage->move($oldPath, $newPath);
                            $this->storageCompensations[] = static fn () => $storage->move($newPath, $oldPath);
                        } catch (UnableToMoveFile) {
                            //update children, if unable to move parent
                            $this->updateChildPaths($storage, $oldPath);
                            $this->storageCompensations[] = fn () => $this->updateChildPaths($storage, $newPath, $oldPath, true);
                        }
                    }

                    // lastly create a new version if necessary
                    // this has to be after the registry update and the DB update, otherwise this would cause problem in the
                    // $this->__wakeUp() method which is called by $version->save(); (path correction for version restore)
                    if ($this->getType() != 'folder') {
                        $this->saveVersion(false, false, $parameters['versionNote'] ?? null);
                    }

                    $this->commit();
                    $this->removeStorageBackups();

                    break; // transaction was successfully completed, so we cancel the loop here -> no restart required
                } catch (Throwable $e) {
                    try {
                        $this->rollBack();
                    } catch (Exception $er) {
                        // PDO adapter throws exceptions if rollback fails
                        Logger::error((string)$er);
                    }

                    // we try to start the transaction $maxRetries times again (deadlocks, ...)
                    if ($e instanceof DeadlockException && $retries < ($maxRetries - 1)) {
                        $run = $retries + 1;
                        $waitTime = rand(1, 5) * 100000; // microseconds
                        Logger::warn('Unable to finish transaction (' . $run . ". run) because of the following reason '" . $e->getMessage() . "'. --> Retrying in " . $waitTime . ' microseconds ... (' . ($run + 1) . ' of ' . $maxRetries . ')');

                        usleep($waitTime); // wait specified time until we restart the transaction
                    } else {
                        Logger::error('Unable to save Asset: ' . $e);

                        $this->rollBackStorage();

                        // if the transaction still fail after $maxRetries retries, we throw out the exception
                        throw $e;
                    }
                }
            }

            $additionalTags = [];
            if (isset($updatedChildren)) {
                foreach ($updatedChildren as $assetId) {
                    $tag = 'asset_' . $assetId;
                    $additionalTags[] = $tag;

                    // remove the child also from registry (internal cache) to avoid path inconsistencies during long running scripts, such as CLI
                    RuntimeCache::set($tag, null);
                }
            }
            $this->clearDependentCache($additionalTags);

            if ($differentOldPath) {
                $this->renewInheritedProperties();
            }

            // add to queue that saves dependencies
            $this->addToDependenciesQueue();

            if ($this->getDataChanged()) {
                $this->removeCustomSetting(Asset::CUSTOM_SETTING_PROCESSING_FAILED);
                if (in_array($this->getType(), [self::TYPE_IMAGE, self::TYPE_VIDEO, self::TYPE_DOCUMENT])) {
                    $this->addToUpdateTaskQueue();
                }
            }

            $this->setDataChanged(false);

            $postEvent = new AssetEvent($this, $parameters);
            if ($isUpdate) {
                if ($differentOldPath) {
                    $postEvent->setArgument('oldPath', $differentOldPath);
                }
                $this->dispatchEvent($postEvent, AssetEvents::POST_UPDATE);
            } else {
                $this->dispatchEvent($postEvent, AssetEvents::POST_ADD);
            }

            return $this;
        } catch (Throwable $e) {
            $failureEvent = new AssetEvent($this, $parameters);
            $failureEvent->setArgument('exception', $e);
            if ($isUpdate) {
                $this->dispatchEvent($failureEvent, AssetEvents::POST_UPDATE_FAILURE);
            } else {
                $this->dispatchEvent($failureEvent, AssetEvents::POST_ADD_FAILURE);
            }

            throw $e;
        }
    }

    /**
     * @throws Exception|DuplicateFullPathException
     * @internal
     *
     */
    public function correctPath(): void
    {
        // set path
        if ($this->getId() != 1) { // not for the root node
            if (!Element\Service::isValidKey($this->getKey(), 'asset')) {
                throw new Exception("invalid filename '" . $this->getKey() . "' for asset with id [ " . $this->getId() . ' ]');
            }

            if (!$this->getParentId()) {
                throw new Exception('ParentID is mandatory and can´t be null. If you want to add the element as a child to the tree´s root node, consider setting ParentID to 1.');
            }

            if ($this->getParentId() == $this->getId()) {
                throw new Exception("ParentID and ID are identical, an element can't be the parent of itself in the tree.");
            }

            if ($this->getFilename() === '..' || $this->getFilename() === '.') {
                throw new Exception('Cannot create asset called ".." or "."');
            }

            $parent = Asset::getById($this->getParentId());
            if (!$parent) {
                throw new Exception('ParentID not found.');
            }

            // use the parent's path from the database here (getCurrentFullPath),
            //to ensure the path really exists and does not rely on the path
            // that is currently in the parent asset (in memory),
            //because this might have changed but wasn't not saved
            $parentPath = $parent->getCurrentFullPath();
            if ($parentPath === null) {
                throw new Exception('ParentID not found.');
            }
            $this->setPath(str_replace('//', '/', $parentPath . '/'));
        } elseif ($this->getId() == 1) {
            // some data in root node should always be the same
            $this->setParentId(0);
            $this->setPath('/');
            $this->setFilename('');
            $this->setType('folder');
        }

        // do not allow PHP and .htaccess files
        if (preg_match("@\\.ph(p[\\d+]?|t|tml|ps|ar)\$@i", $this->getFilename()) || $this->getFilename() == '.htaccess') {
            $this->setFilename($this->getFilename() . '.txt');
        }

        if (mb_strlen($this->getFilename()) > 255) {
            throw new Exception('Filenames longer than 255 characters are not allowed');
        }

        if (Asset\Service::pathExists($this->getRealFullPath())) {
            $duplicate = Asset::getByPath($this->getRealFullPath());
            if ($duplicate instanceof Asset && $duplicate->getId() != $this->getId()) {
                $duplicateFullPathException = new DuplicateFullPathException('Duplicate full path [ ' . $this->getRealFullPath() . ' ] - cannot save asset');
                $duplicateFullPathException->setDuplicateElement($duplicate);
                $duplicateFullPathException->setCauseElement($this);

                throw $duplicateFullPathException;
            }
        }

        $this->validatePathLength();
    }

    /**
     * @param array $params additional parameters (e.g. "versionNote" for the version note)
     *
     * @throws Exception
     *
     * @internal
     */
    protected function update(array $params = []): void
    {
        $storage = Storage::get('asset');
        $this->updateModificationInfos();

        $path = $this->getRealFullPath();
        $typeChanged = false;

        if ($this->getType() != 'folder') {
            if ($this->getDataChanged()) {
                // without a new stream the binary is read back from the storage; if that fails, the file must not be
                // rewritten as an empty one
                $src = $this->openStream(true);

                $fileExists = $storage->fileExists($path);
                if (!$fileExists || !stream_is_local($storage->readStream($path))) {
                    // write stream directly if target file doesn't exist or if target is a remote storage
                    // this is because we don't have hardlinks there, so we don't need to consider them (see below)
                    if ($fileExists) {
                        // copied, not moved: the source stream may still read from this file
                        $this->backupStorageFile($storage, $path, false);
                    } else {
                        $this->storageCompensations[] = static function () use ($storage, $path): void {
                            if ($storage->fileExists($path)) {
                                $storage->delete($path);
                            }
                        };
                    }
                    $storage->writeStream($path, $src);
                } else {
                    // We don't open a stream on existing files, because they could be possibly used by versions
                    // using hardlinks, so it's safer to write them to a temp file first, so the inode and therefore
                    // also the versioning information persists. Using the stream on the existing file would overwrite the
                    // contents of the inode and therefore leads to wrong version data
                    // The temp file stays in the same directory (same filesystem), so the move is an atomic rename()
                    // that replaces the existing file; it is hidden (dot prefix) and removed again if anything fails.
                    $pathInfo = pathinfo($this->getFilename());
                    $tempFilePath = $this->getRealPath() . uniqid('.temp_');
                    if ($pathInfo['extension'] ?? false) {
                        $tempFilePath .= '.' . $pathInfo['extension'];
                    }

                    try {
                        $storage->writeStream($tempFilePath, $src);
                        // the current file is renamed away, so it can be put back if the transaction fails
                        $this->backupStorageFile($storage, $path, true);
                        $storage->move($tempFilePath, $path);
                    } catch (Throwable $e) {
                        try {
                            if ($storage->fileExists($tempFilePath)) {
                                $storage->delete($tempFilePath);
                            }
                        } catch (Throwable $cleanupException) {
                            Logger::error('Unable to delete temporary asset file ' . $tempFilePath . ': ' . $cleanupException->getMessage());
                        }

                        throw $e;
                    }
                }

                // the checksum is saved together with the other custom settings by the Dao
                $checksum = $this->computeChecksum();
                if ($checksum !== null) {
                    $this->setCustomSetting('checksum', $checksum);
                }

                // remove old legacy file if exists (deleted on commit); the lookup yields null on a DB error or for a missing row
                $dbPath = $this->getDao()->getCurrentFullPath();
                if ($dbPath && $dbPath !== $path && $storage->fileExists($dbPath)) {
                    $this->backupStorageFile($storage, $dbPath, true);
                }

                $this->closeStream(); // set stream to null, so that the source stream isn't used anymore after saving

                try {
                    $mimeType = $storage->mimeType($path);
                } catch (UnableToRetrieveMetadata) {
                    $mimeType = 'application/octet-stream';
                }
                $this->setMimeType($mimeType);

                // set type
                $type = self::getTypeFromMimeMapping($mimeType, $this->getFilename());
                if ($type != $this->getType()) {
                    $this->setType($type);
                    $typeChanged = true;
                }

                // not only check if the type is set but also if the implementation can be found
                $className = Pimcore::getContainer()->get('pimcore.class.resolver.asset')->resolve($type);

                if (!self::getModelFactory()->supports($className)) {
                    throw new Exception('unable to resolve asset implementation with type: ' . $this->getType());
                }
            }
        } else {
            $storage->createDirectory($path);
        }

        if (!$this->getType()) {
            $this->setType(self::TYPE_UNKNOWN);
        }

        $this->postPersistData();

        if ($this->isFieldDirty('properties')) {
            // save properties
            $properties = $this->getProperties();
            $this->getDao()->deleteAllProperties();
            foreach ($properties as $property) {
                if (!$property->getInherited()) {
                    $property->setDao(null);
                    $property->setCid($this->getId());
                    $property->setCtype('asset');
                    $property->setCpath($this->getRealFullPath());
                    $property->save();
                }
            }
        }

        $this->getDao()->update();

        // set asset to registry
        $cacheKey = self::getCacheKey($this->getId());
        RuntimeCache::set($cacheKey, $this);
        if (static::class === Asset::class || $typeChanged) {
            // get concrete type of asset
            // this is important because at the time of creating an asset it's not clear which type (resp. class) it will have
            // the type (image, document, ...) depends on the mime-type
            RuntimeCache::set($cacheKey, null);
            Asset::getById($this->getId()); // call it to load it to the runtime cache again
        }

        $this->closeStream();
    }

    /**
     * @internal
     */
    protected function postPersistData(): void
    {
        // hook for the save process, can be overwritten in implementations, such as Image
    }

    /**
     * @param string|null $versionNote version note
     *
     * @throws Exception
     */
    public function saveVersion(bool $setModificationDate = true, bool $saveOnlyVersion = true, ?string $versionNote = null): ?Version
    {
        try {
            // hook should be also called if "save only new version" is selected
            if ($saveOnlyVersion) {
                $event = new AssetEvent($this, [
                    'saveVersionOnly' => true,
                ]);
                $this->dispatchEvent($event, AssetEvents::PRE_UPDATE);
            }

            // set date
            if ($setModificationDate) {
                $this->setModificationDate(time());
            }

            // scheduled tasks are saved always, they are not versioned!
            $this->saveScheduledTasks();

            // create version
            $version = null;

            // only create a new version if there is at least 1 allowed
            // or if saveVersion() was called directly (it's a newer version of the asset)
            $assetsConfig = SystemSettingsConfig::get()['assets'];
            if ((is_null($assetsConfig['versions']['days'] ?? null) && is_null($assetsConfig['versions']['steps'] ?? null))
                || (!empty($assetsConfig['versions']['steps']))
                || !empty($assetsConfig['versions']['days'])
                || $setModificationDate) {
                $saveStackTrace = !($assetsConfig['versions']['disable_stack_trace'] ?? false);
                $version = $this->doSaveVersion($versionNote, $saveOnlyVersion, $saveStackTrace);
            }

            // hook should be also called if "save only new version" is selected
            if ($saveOnlyVersion) {
                $event = new AssetEvent($this, [
                    'saveVersionOnly' => true,
                ]);
                $this->dispatchEvent($event, AssetEvents::POST_UPDATE);
            }

            return $version;
        } catch (Exception $e) {
            $event = new AssetEvent($this, [
                'saveVersionOnly' => true,
                'exception' => $e,
            ]);
            $this->dispatchEvent($event, AssetEvents::POST_UPDATE_FAILURE);

            throw $e;
        }
    }

    public function getFullPath(): string
    {
        $path = $this->getPath() . $this->getFilename();

        if (Tool::isFrontend()) {
            return $this->getFrontendFullPath();
        }

        return $path;
    }

    /**
     * Returns the full path of the asset (listener aware)
     *
     *
     * @internal
     */
    public function getFrontendFullPath(): string
    {
        $path = $this->getPath() . $this->getFilename();
        $path = urlencode_ignore_slash($path);

        $prefix = Config::getSystemConfiguration('assets')['frontend_prefixes']['source'];
        $path = $prefix . $path;

        $event = new GenericEvent($this, [
            'frontendPath' => $path,
        ]);

        $this->dispatchEvent($event, FrontendEvents::ASSET_PATH);

        return $event->getArgument('frontendPath');
    }

    public function getRealPath(): ?string
    {
        return $this->path;
    }

    public function getRealFullPath(): string
    {
        return $this->getRealPath() . $this->getFilename();
    }

    public function getSiblings(): Listing
    {
        if ($this->siblings === null) {
            if ($this->getParentId()) {
                $list = new Asset\Listing();
                $list->addConditionParam('parentId = ?', $this->getParentId());
                if ($this->getId()) {
                    $list->addConditionParam('id != ?', $this->getId());
                }
                $list->setOrderKey('filename');
                $list->setOrder('asc');
                $this->siblings = $list;
            } else {
                $list = new Asset\Listing();
                $list->setAssets([]);
                $this->siblings = $list;
            }
        }

        return $this->siblings;
    }

    public function hasSiblings(): bool
    {
        return $this->getDao()->hasSiblings();
    }

    public function hasChildren(): bool
    {
        return false;
    }

    public function getChildren(): Listing
    {
        return new Listing()->setAssets([]);
    }

    /**
     * @throws FilesystemException
     */
    private function deletePhysicalFile(): void
    {
        $storage = Storage::get('asset');
        if ($this->getType() != 'folder') {
            $storage->delete($this->getRealFullPath());
        } else {
            $storage->deleteDirectory($this->getRealFullPath());
        }
    }

    public function delete(bool $isNested = false): void
    {
        if ($this->getId() == 1) {
            throw new Exception('root-node cannot be deleted');
        }

        $this->dispatchEvent(new AssetEvent($this), AssetEvents::PRE_DELETE);

        $isOutermostDelete = self::$deletedAssetIds === null;
        if ($isOutermostDelete) {
            self::$deletedAssetIds = [];
        }

        $this->beginTransaction();
        // dispatched after the commit, a sanity check run before it would restore the rows of this asset
        $dispatchesSanityChecks = Dependency::collectSanityChecks();

        try {
            $this->closeStream();

            // remove children
            if ($this->hasChildren()) {
                foreach ($this->getChildren() as $child) {
                    $child->delete(true);
                }
            }

            // the versions are deleted after the commit, a non-transactional transport would not roll back with it
            self::$deletedAssetIds[] = $this->getId();

            // remove all properties
            $this->getDao()->deleteAllProperties();

            // remove all tasks
            $this->getDao()->deleteAllTasks();

            // remove dependencies
            $d = $this->getDependencies();
            $d->cleanAllForElement($this);
            $this->dependencies = null;

            // remove from resource
            $this->getDao()->delete();

            $this->commit();

            if ($dispatchesSanityChecks) {
                Dependency::dispatchSanityChecks();
            }
        } catch (Throwable $e) {
            if ($isOutermostDelete) {
                self::$deletedAssetIds = null;
            }
            if ($dispatchesSanityChecks) {
                Dependency::discardSanityChecks();
            }

            try {
                $this->rollBack();
            } catch (Exception $er) {
                // PDO adapter throws exceptions if rollback fails
                Logger::info((string)$er);
            }

            $failureEvent = new AssetEvent($this);
            $failureEvent->setArgument('exception', $e);
            $this->dispatchEvent($failureEvent, AssetEvents::POST_DELETE_FAILURE);
            Logger::crit((string)$e);

            throw $e;
        }

        if ($isOutermostDelete) {
            $deletedAssetIds = self::$deletedAssetIds;
            self::$deletedAssetIds = null;

            foreach ($deletedAssetIds as $deletedAssetId) {
                try {
                    // Dispatch Symfony Message Bus to delete versions
                    Pimcore::getContainer()->get('messenger.bus.pimcore-core')->dispatch(
                        new VersionDeleteMessage('asset', $deletedAssetId)
                    );
                } catch (Throwable $e) {
                    Logger::error(sprintf('Asset %d was deleted, but deleting its versions failed: %s', $deletedAssetId, $e));
                }
            }
        }

        // the DB rows are gone at this point, so storage errors cannot be rolled back and must not fail the delete
        try {
            // remove file on filesystem
            if (!$isNested) {
                $fullPath = $this->getRealFullPath();
                if ($fullPath != '/..' && !str_contains($fullPath, '/../')
                    && $this->getKey() !== '.' && $this->getKey() !== '..') {
                    $this->deletePhysicalFile();
                }

                //remove target parent folder preview thumbnails
                $this->clearFolderThumbnails($this);
            }

            $this->clearThumbnails(true);
        } catch (Throwable $e) {
            Logger::error(sprintf('Asset %d was deleted, but cleaning up its files failed: %s', $this->getId(), $e));
        }

        // empty asset cache
        $this->clearDependentCache();

        // clear asset from registry
        RuntimeCache::set(self::getCacheKey($this->getId()), null);

        $this->dispatchEvent(new AssetEvent($this), AssetEvents::POST_DELETE);
    }

    public function clearDependentCache(array $additionalTags = []): void
    {
        try {
            $tags = [$this->getCacheTag(), 'asset_properties', 'output'];
            $tags = array_merge($tags, $additionalTags);

            Cache::clearTags($tags);
        } catch (Exception $e) {
            Logger::crit((string)$e);
        }
    }

    public function getFilename(): ?string
    {
        return $this->filename;
    }

    public function getKey(): ?string
    {
        return $this->getFilename();
    }

    public function getType(): string
    {
        return $this->type;
    }

    /**
     * @return $this
     */
    public function setFilename(string $filename): static
    {
        $this->filename = $filename;

        return $this;
    }

    public function setKey(string $key): static
    {
        return $this->setFilename($key);
    }

    public function setType(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    /**
     * @return string|false
     */
    public function getData(): bool|string
    {
        $stream = $this->getStream();
        if ($stream) {
            return stream_get_contents($stream);
        }

        return '';
    }

    /**
     * @return $this
     */
    public function setData(mixed $data): static
    {
        $handle = tmpfile();
        fwrite($handle, $data);
        $this->setStream($handle);

        return $this;
    }

    /**
     * @return resource|null
     */
    public function getStream()
    {
        return $this->openStream(false);
    }

    /**
     * @param bool $failOnMissingBinary throw instead of substituting an empty stream when the binary cannot be read
     *
     * @return resource|null
     *
     * @throws FilesystemException
     */
    private function openStream(bool $failOnMissingBinary)
    {
        if ($this->stream) {
            if (get_resource_type($this->stream) !== 'stream') {
                $this->stream = null;
            } elseif (!@rewind($this->stream)) {
                $this->closeStream();
            }
        }

        if (!$this->stream && $this->getType() !== 'folder') {
            try {
                $this->stream = Storage::get('asset')->readStream($this->getRealFullPath());
            } catch (Exception $e) {
                if ($failOnMissingBinary) {
                    throw $e;
                }

                Logger::error('Unable to read the binary of asset ' . $this->getId() . ' (' . $this->getRealFullPath() . '), using an empty stream: ' . $e->getMessage());
                $this->stream = tmpfile();
            }
        }

        return $this->stream;
    }

    public function getChecksum(): string
    {
        if (!$checksum = $this->getCustomSetting('checksum')) {
            $this->generateChecksum();
            $checksum = $this->getCustomSetting('checksum');
        }

        // generateChecksum may fail to set the checksum, in which case we fall back to empty string.
        return $checksum ?? '';
    }

    /**
     * @internal
     */
    public function generateChecksum(): void
    {
        $checksum = $this->computeChecksum();
        if ($checksum === null) {
            return;
        }

        $this->setCustomSetting('checksum', $checksum);
        // only persist the checksum, not other unsaved changes of the custom settings
        $this->getDao()->updateCustomSetting('checksum', $checksum);
    }

    private function computeChecksum(): ?string
    {
        try {
            return Storage::get('asset')->checksum($this->getRealFullPath());
        } catch (UnableToProvideChecksum $e) {
            // There are circumstances in which the adapter is unable to calculate the checksum for a given file.
            // In those cases, we ignore the exception.
            Logger::error((string)$e);

            return null;
        }
    }

    /**
     * @param resource|null $stream
     *
     * @return $this
     */
    public function setStream($stream): static
    {
        // close existing stream
        if ($stream !== $this->stream) {
            $this->closeStream();
        }

        if (is_resource($stream)) {
            $this->setDataChanged();
            $this->setDataModificationDate(time());
            $this->stream = $stream;

            $isRewindable = @rewind($this->stream);

            if (!$isRewindable) {
                $tempFile = static::getLocalFileFromStream($this->stream);
                $dest = fopen($tempFile, 'rb', false, File::getContext());
                $this->stream = $dest;
            }
        } elseif (is_null($stream)) {
            $this->stream = null;
        }

        return $this;
    }

    private function closeStream(): void
    {
        if (is_resource($this->stream)) {
            @fclose($this->stream);
            $this->stream = null;
        }
    }

    public function getDataChanged(): bool
    {
        return $this->dataChanged;
    }

    /**
     * @return $this
     */
    public function setDataChanged(bool $changed = true): static
    {
        $this->dataChanged = $changed;

        return $this;
    }

    public function getVersions(): array
    {
        if ($this->versions === null) {
            $this->setVersions($this->getDao()->getVersions());
        }

        return $this->versions;
    }

    /**
     * @param Version[] $versions
     *
     * @return $this
     */
    public function setVersions(array $versions): static
    {
        $this->versions = $versions;

        return $this;
    }

    /**
     * @param bool $keep whether to delete this file on shutdown or not
     *
     * @throws Exception
     * @internal
     *
     */
    public function getTemporaryFile(bool $keep = false): string
    {
        return self::getTemporaryFileFromStream($this->getStream(), $keep);
    }

    /**
     * @throws Exception
     * @internal
     *
     */
    public function getLocalFile(): string
    {
        return self::getLocalFileFromStream($this->getStream());
    }

    private function refreshCustomSettings(): void
    {
        if ($this->customSettingsNeedRefresh === true) {
            $customSettings = $this->getDao()->getCustomSettings();
            $this->setCustomSettings($customSettings);
            $this->customSettingsNeedRefresh = false;
        }
    }

    /**
     * @return $this
     */
    public function setCustomSetting(string $key, mixed $value): static
    {
        $this->refreshCustomSettings();
        $this->customSettings[$key] = $value;

        return $this;
    }

    public function getCustomSetting(string $key): mixed
    {
        $this->refreshCustomSettings();

        return $this->customSettings[$key] ?? null;
    }

    public function removeCustomSetting(string $key): void
    {
        $this->refreshCustomSettings();
        unset($this->customSettings[$key]);
    }

    public function getCustomSettings(): array
    {
        $this->refreshCustomSettings();

        return $this->customSettings;
    }

    /**
     * @return $this
     */
    public function setCustomSettings(mixed $customSettings): static
    {
        if (is_string($customSettings)) {
            if (strlen($customSettings) > 10e6) {
                $this->customSettingsCanBeCached = false;
            }

            $customSettings = Serialize::unserialize($customSettings);
        }

        if ($customSettings instanceof stdClass) {
            $customSettings = (array)$customSettings;
        }

        if (!is_array($customSettings)) {
            $customSettings = [];
        }

        $this->customSettings = $customSettings;

        return $this;
    }

    public function getMimeType(): ?string
    {
        return $this->mimetype;
    }

    /**
     * @return $this
     */
    public function setMimeType(string $mimetype): static
    {
        $this->mimetype = $mimetype;

        return $this;
    }

    /**
     * @param array $metadata for each array item: mandatory keys: name, type - optional keys: data, language
     *
     * @return $this
     *
     * @internal
     *
     */
    public function setMetadataRaw(array $metadata): static
    {
        $this->metadata = $metadata;
        if ($this->metadata) {
            $this->setHasMetaData(true);
        }

        return $this;
    }

    /**
     * @param array[]|stdClass[] $metadata for each array item: mandatory keys: name, type - optional keys: data, language
     *
     * @return $this
     */
    public function setMetadata(array $metadata): static
    {
        $this->metadata = [];
        $this->setHasMetaData(false);
        if (!empty($metadata)) {
            foreach ($metadata as $metaItem) {
                $metaItem = (array)$metaItem; // also allow object with appropriate keys
                $this->addMetadata($metaItem['name'], $metaItem['type'], $metaItem['data'] ?? null, $metaItem['language'] ?? null);
            }
        }

        return $this;
    }

    public function getHasMetaData(): bool
    {
        return $this->hasMetaData;
    }

    /**
     * @return $this
     */
    public function setHasMetaData(bool $hasMetaData): static
    {
        $this->hasMetaData = $hasMetaData;

        return $this;
    }

    /**
     * @param string $type can be "asset", "checkbox", "date", "document", "input", "object", "select" or "textarea"
     *
     * @return $this
     */
    public function addMetadata(string $name, string $type, mixed $data = null, ?string $language = null): static
    {
        if ($name && $type) {
            $tmp = [];
            $name = self::normalizeMetadataName($name);

            foreach ($this->metadata as $item) {
                if ($item['name'] != $name || $language != $item['language']) {
                    $tmp[] = $item;
                }
            }

            $item = [
                'name' => $name,
                'type' => $type,
                'data' => $data,
                'language' => $language,
            ];

            $loader = Pimcore::getContainer()->get('pimcore.implementation_loader.asset.metadata.data');

            try {
                /** @var Data $instance */
                $instance = $loader->build($item['type']);
                $transformedData = $instance->transformSetterData($data, $item);
                $item['data'] = $transformedData;
            } catch (UnsupportedException) {
            }

            $tmp[] = $item;
            $this->metadata = $tmp;

            $this->setHasMetaData(true);
        }

        return $this;
    }

    /**
     * @return $this
     */
    public function removeMetadata(string $name, ?string $language = null): static
    {
        if ($name) {
            $tmp = [];
            $name = self::normalizeMetadataName($name);

            foreach ($this->metadata as $item) {
                if ($item['name'] === $name && ($language == $item['language'] || $language === '*')) {
                    continue;
                }
                $tmp[] = $item;
            }

            $this->metadata = $tmp;
            $this->setHasMetaData(!empty($this->metadata));
        }

        return $this;
    }

    public function getMetadata(?string $name = null, ?string $language = null, bool $strictMatchLanguage = false, bool $raw = false): mixed
    {
        $preEvent = new AssetEvent($this);
        $preEvent->setArgument('metadata', $this->metadata);
        $this->dispatchEvent($preEvent, AssetEvents::PRE_GET_METADATA);
        // the listener result only affects the returned value, it must not end up in the model (and be saved)
        $metaData = $preEvent->getArgument('metadata');

        if ($name) {
            return $this->findMetadataByName($metaData, $name, $language, $strictMatchLanguage, $raw);
        }

        $result = [];
        $metaDataWithLanguage = [];
        if (is_array($metaData)) {
            foreach ($metaData as $md) {
                $md = (array)$md;

                if ((empty($md['language']) && !$strictMatchLanguage) || ($language == $md['language']) || !$language) {
                    if (!$raw) {
                        $md['data'] = $this->transformMetadata($md);
                    }
                    $result[] = $md;
                }

                if (!empty($md['language'])) {
                    $metaDataWithLanguage[$md['language']][$md['name']] = $md;
                }
            }
        }

        if ($language && !$strictMatchLanguage) {
            foreach ($result as $key => &$item) {
                if (!$item['language'] && isset($metaDataWithLanguage[$language][$item['name']])) {
                    $itemWithLanguage = $metaDataWithLanguage[$language][$item['name']];
                    if (!in_array($itemWithLanguage, $result)) {
                        $item = $itemWithLanguage;
                    } else {
                        unset($result[$key]);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Metadata names are stored with `~` replaced by `---`, so every lookup has to use the same form.
     */
    private static function normalizeMetadataName(string $name): string
    {
        return str_replace('~', '---', $name);
    }

    private function transformMetadata(array $metaData): mixed
    {
        $loader = Pimcore::getContainer()->get('pimcore.implementation_loader.asset.metadata.data');
        $transformedData = $metaData['data'];

        try {
            /** @var Data $instance */
            $instance = $loader->build($metaData['type']);
            $transformedData = $instance->transformGetterData($metaData['data'], $metaData);
        } catch (UnsupportedException $e) {
            Logger::error((string)$e);
        }

        return $transformedData;
    }

    protected function getMetadataByName(
        string  $name,
        ?string $language = null,
        bool    $strictMatchLanguage = false,
        bool    $raw = false
    ): mixed
    {
        return $this->findMetadataByName($this->metadata, $name, $language, $strictMatchLanguage, $raw);
    }

    private function findMetadataByName(
        array   $metadata,
        string  $name,
        ?string $language,
        bool    $strictMatchLanguage,
        bool    $raw
    ): mixed
    {
        $result = null;
        $data = null;
        if ($language === null) {
            $language = Pimcore::getContainer()->get(LocaleServiceInterface::class)->findLocale();
        }

        $name = self::normalizeMetadataName($name);
        $fallback = null;
        foreach ($metadata as $md) {
            $md = (array)$md;
            if ($md['name'] == $name) {
                if ($language == $md['language']) {
                    $data = $md;

                    break;
                }

                // the language-neutral entry is only used when there is no entry for the requested language
                if ($fallback === null && empty($md['language']) && !$strictMatchLanguage) {
                    $fallback = $md;
                }
            }
        }

        $data ??= $fallback;

        if ($data) {
            $result = $raw ? $data : $this->transformMetadata($data);
        }

        return $result;
    }

    public function getFileSize(bool $formatted = false, int $precision = 2): int|string
    {
        try {
            $bytes = Storage::get('asset')->fileSize($this->getRealFullPath());
        } catch (Exception) {
            $bytes = 0;
        }

        if ($formatted) {
            return formatBytes($bytes, $precision);
        }

        return $bytes;
    }

    public function getParent(): ?Asset
    {
        $parent = parent::getParent();

        return $parent instanceof Asset ? $parent : null;
    }

    /**
     * @throws InvalidArgumentException if the parent is not an asset
     */
    public function setParent(?ElementInterface $parent): static
    {
        if ($parent !== null && !$parent instanceof Asset) {
            throw new InvalidArgumentException('The parent of an asset must be an asset, ' . get_debug_type($parent) . ' given');
        }

        $this->setParentId($parent?->getId());
        $this->parent = $parent;

        return $this;
    }

    public function __wakeup(): void
    {
        if ($this->isInDumpState()) {
            // set current parent and path, this is necessary because the serialized data can have a different path than the original element (element was moved)
            $originalElement = Asset::getById($this->getId());
            if ($originalElement) {
                $this->setParentId($originalElement->getParentId());
                $this->setPath($originalElement->getRealPath());
            }
        }

        if ($this->isInDumpState() && $this->properties !== null) {
            $this->renewInheritedProperties();
        }

        if (!$this->isInDumpState() && $this->customSettingsCanBeCached === false) {
            $this->customSettingsNeedRefresh = true;
        }

        $this->setInDumpState(false);
    }

    public function __destruct()
    {
        // close open streams
        $this->closeStream();
    }

    public function resolveDependencies(): array
    {
        if (!Config::getSystemConfiguration()['dependency']['enabled']) {
            return [];
        }
        $dependencies = [parent::resolveDependencies()];

        if ($this->hasMetaData) {
            $loader = Pimcore::getContainer()->get('pimcore.implementation_loader.asset.metadata.data');

            foreach ($this->getMetadata() as $metaData) {
                if (!empty($metaData['data'])) {
                    /** @var ElementInterface $elementData */
                    $elementData = $metaData['data'];
                    $elementType = $metaData['type'];

                    try {
                        /** @var DataDefinitionInterface $implementation */
                        $implementation = $loader->build($elementType);
                        $dependencies[] = $implementation->resolveDependencies($elementData, $metaData);
                    } catch (UnsupportedException) {
                        //nothing to log here
                    }
                }
            }
        }

        return array_merge(...$dependencies);
    }

    public function __clone(): void
    {
        parent::__clone();
        $this->parent = null;
        $this->versions = null;
        $this->siblings = null;
        $this->scheduledTasks = null;

        // the handle is shared with the original, closing it here would drop the original's pending data
        $stream = $this->stream;
        $this->stream = null;
        if ($this->getDataChanged() && is_resource($stream) && @rewind($stream)) {
            // pending new data: give the clone its own copy (e.g. for the version created from a clone)
            $copy = fopen('php://temp', 'w+b');
            stream_copy_to_stream($stream, $copy);
            rewind($stream);
            rewind($copy);
            $this->stream = $copy;
        }
    }

    public function clearThumbnails(bool $force = false): void
    {
        if ($this->getDataChanged() || $force) {
            foreach (['thumbnail', 'asset_cache'] as $storageName) {
                $storage = Storage::get($storageName);
                $storage->deleteDirectory($this->getRealPath() . $this->getId());
            }

            $this->getDao()->deleteFromThumbnailCache();
        }
    }

    /**
     * @throws FilesystemException
     */
    private function updateChildPaths(
        FilesystemOperator $storage,
        string             $oldPath,
        ?string            $newPath = null,
        bool               $skipError = false
    ): void
    {
        if ($newPath === null) {
            $newPath = $this->getRealFullPath();
        }

        try {
            $movedFiles = [];
            // the listing wraps a single generator, counting it would exhaust it before the loop
            $children = $storage->listContents($oldPath, true)->toArray();
            $oldPrefix = rtrim($oldPath, '/') . '/';

            if ($children !== []) {
                // only files are moved, directories are removed together with the old path
                $files = array_filter($children, static fn (StorageAttributes $child) => $child instanceof FileAttributes);
                $totalFiles = count($files);

                /** @var FileAttributes $file */
                foreach ($files as $file) {
                    $src = $file['path'];
                    if (!str_starts_with('/' . $src, $oldPrefix)) {
                        throw new LogicException(sprintf('File %s is not located below %s', $src, $oldPath));
                    }
                    $dest = rtrim($newPath, '/') . '/' . substr('/' . $src, strlen($oldPrefix));
                    $storage->move($src, $dest);
                    $movedFiles[$dest] = $src;
                }

                $movedCount = count($movedFiles);

                if ($movedCount === $totalFiles) {
                    $storage->deleteDirectory($oldPath);
                } else {
                    Logger::info(
                        sprintf(
                            'Moved %d/%d files from %s to %s. No exception was thrown for %d files,
                            so the source directory was not deleted.',
                            $movedCount, $totalFiles, $oldPath, $newPath, $totalFiles - $movedCount
                        )
                    );
                }
            }
        } catch (Throwable $e) {
            Logger::error(sprintf('Asset Move to %s failed: %s', $newPath, $e->getMessage()));

            if ($skipError) {
                return;
            }

            // rollback moved files
            foreach ($movedFiles as $movedTo => $movedFrom) {
                $storage->move($movedTo, $movedFrom);
            }

            // trigger database rollback
            throw $e;
        }
    }

    /**
     * Keeps the current content of $path in a hidden file next to it until the save is committed, and registers
     * putting it back as the undo step
     */
    private function backupStorageFile(FilesystemOperator $storage, string $path, bool $move): void
    {
        $backupPath = rtrim(dirname($path), '/') . '/' . uniqid('.backup_');

        if ($move) {
            $storage->move($path, $backupPath);
        } else {
            $storage->copy($path, $backupPath);
        }

        $this->storageBackups[] = $backupPath;
        $this->storageCompensations[] = static function () use ($storage, $path, $backupPath): void {
            if ($storage->fileExists($path)) {
                $storage->delete($path);
            }
            $storage->move($backupPath, $path);
        };
    }

    private function rollBackStorage(): void
    {
        foreach (array_reverse($this->storageCompensations) as $compensation) {
            try {
                $compensation();
            } catch (Throwable $e) {
                Logger::error('Unable to undo a storage change of asset ' . $this->getId() . ': ' . $e->getMessage());
            }
        }

        $this->storageCompensations = [];
        $this->storageBackups = [];
    }

    private function removeStorageBackups(): void
    {
        $storage = Storage::get('asset');
        foreach ($this->storageBackups as $backupPath) {
            try {
                if ($storage->fileExists($backupPath)) {
                    $storage->delete($backupPath);
                }
            } catch (Throwable $e) {
                Logger::error('Unable to delete the asset file backup ' . $backupPath . ': ' . $e->getMessage());
            }
        }

        $this->storageCompensations = [];
        $this->storageBackups = [];
    }

    /**
     * @throws FilesystemException
     */
    private function relocateThumbnails(string $oldPath): void
    {
        if ($this instanceof Folder) {
            $oldThumbnailsPath = $oldPath;
            $newThumbnailsPath = $this->getRealFullPath();
        } else {
            $oldThumbnailsPath = dirname($oldPath) . '/' . $this->getId();
            $newThumbnailsPath = $this->getRealPath() . $this->getId();
        }

        if ($oldThumbnailsPath === $newThumbnailsPath) {
            //path is equal, probably file name changed - so clear all thumbnails
            $this->clearThumbnails(true);
        } else {
            //remove source parent folder preview thumbnails
            $sourceFolder = Asset::getByPath(dirname($oldPath));
            if ($sourceFolder) {
                $this->clearFolderThumbnails($sourceFolder);
            }

            //remove target parent folder preview thumbnails
            $this->clearFolderThumbnails($this);

            foreach (['thumbnail', 'asset_cache'] as $storageName) {
                $storage = Storage::get($storageName);

                try {
                    $storage->move($oldThumbnailsPath, $newThumbnailsPath);
                    $this->storageCompensations[] = static fn () => $storage->move($newThumbnailsPath, $oldThumbnailsPath);
                } catch (UnableToMoveFile) {
                    //update children, if unable to move parent
                    //if there is an error, we can ignore it
                    $this->updateChildPaths($storage, $oldThumbnailsPath, $newThumbnailsPath, true);
                    $this->storageCompensations[] = fn () => $this->updateChildPaths($storage, $newThumbnailsPath, $oldThumbnailsPath, true);
                }
            }
        }
    }

    private function clearFolderThumbnails(Asset $asset): void
    {
        do {
            if ($asset instanceof Folder) {
                $asset->clearThumbnails(true);
            }

            $asset = $asset->getParent();
        } while ($asset !== null);
    }

    public function clearThumbnail(string $name): void
    {
        try {
            Storage::get('thumbnail')->deleteDirectory($this->getRealPath() . '/' . $this->getId() . '/image-thumb__' . $this->getId() . '__' . $name);
            $this->getDao()->deleteFromThumbnailCache($name);
        } catch (Exception) {
            // noting to do
        }
    }

    /**
     * @internal
     * public because it's also used by pimcore/admin-ui-classic-bundle
     */
    public function addToUpdateTaskQueue(): void
    {
        if (!$this->getCustomSetting(self::CUSTOM_SETTING_PROCESSING_FAILED)) {
            $this->triggerUpdateTask();
        }
    }

    /**
     * @internal
     */
    public function triggerUpdateTask(): void
    {
        // the lock is held until the handler picks up the message (or the TTL expires), so saving the asset again
        // while the message is queued doesn't enqueue another one
        $key = new Key($this->getUpdateQueueLockId());
        $lock = Pimcore::getContainer()->get(LockFactory::class)->createLockFromKey($key, autoRelease: false);
        if (!$lock->acquire()) {
            return;
        }

        try {
            serialize($key);
        } catch (UnserializableKeyException) {
            // process-local store (flock, semaphore): the handler can't release the lock in another process
            $lock->release();
            $key = null;
        }

        $bus = Pimcore::getContainer()->get('messenger.bus.pimcore-core');
        $bus->dispatch(new AssetUpdateTasksMessage($this->getId(), $key));
    }

    /**
     * @internal
     */
    public function getUpdateQueueLockId(): string
    {
        return 'asset-update-queue-' . $this->getId();
    }

    public function getFrontendPath(): string
    {
        $path = $this->getFullPath();
        if (!preg_match('@^(https?|data):@', $path)) {
            $path = Tool::getHostUrl() . $path;
        }

        return $path;
    }

    /**
     * @throws Exception
     * @internal
     *
     */
    public function addThumbnailFileToCache(string $localFile, string $filename, ThumbnailConfig $config): void
    {
        $dimensions = self::readImageFileDimensions($localFile);

        if (!empty($dimensions)) {
            $this->getDao()->addToThumbnailCache(
                $config->getName(),
                $filename,
                filesize($localFile),
                $dimensions['width'],
                $dimensions['height']
            );
        }
    }

    /**
     * @return array{width?: int, height?: int}
     *
     * @throws Exception
     *
     * @internal
     */
    public static function readImageFileDimensions(string $localFile): array
    {
        //try to get the dimensions with getimagesize because it is much faster than e.g. the Imagick-Adapter
        if ($imageSize = @getimagesize($localFile)) {
            return [
                'width' => $imageSize[0],
                'height' => $imageSize[1],
            ];
        }

        //fallback to Default Adapter
        $image = Image::getInstance();
        if ($image->load($localFile)) {
            return [
                'width' => $image->getWidth(),
                'height' => $image->getHeight(),
            ];
        }

        return [];
    }
}
