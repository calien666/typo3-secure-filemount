<?php

declare(strict_types=1);

namespace Calien\SecureFilemount\Tests\Functional\Service;

use Calien\SecureFilemount\Service\FolderAccessService;
use Calien\SecureFilemount\Tests\Functional\AbstractFolderAccessTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class FolderAccessServiceTest extends AbstractFolderAccessTestCase
{
    /**
     * @param int[] $frontendGroupIds
     */
    #[Test]
    #[DataProvider('accessMatrix')]
    public function checkResourceAccessEnforcesTheGate(
        string $loginMode,
        int $frontendUserUid,
        array $frontendGroupIds,
        string $identifier,
        bool $expected
    ): void {
        match ($loginMode) {
            'anonymous' => $this->actAsAnonymous(),
            'backend' => $this->actAsBackendUser(),
            'frontend' => $this->actAsFrontendUser($frontendUserUid, $frontendGroupIds),
            default => self::fail(sprintf('Unknown login mode "%s".', $loginMode)),
        };

        $storage = $this->get(StorageRepository::class)->getStorageObject(1);

        self::assertSame(
            $expected,
            $this->get(FolderAccessService::class)->checkResourceAccess($storage, $identifier)
        );
    }

    public static function accessMatrix(): \Generator
    {
        yield 'anonymous visitor is denied' => [
            'loginMode' => 'anonymous',
            'frontendUserUid' => 0,
            'frontendGroupIds' => [],
            'identifier' => '/secure/restricted/doc.txt',
            'expected' => false,
        ];
        yield 'backend user is granted regardless of groups' => [
            'loginMode' => 'backend',
            'frontendUserUid' => 0,
            'frontendGroupIds' => [],
            'identifier' => '/secure/restricted/doc.txt',
            'expected' => true,
        ];
        yield 'frontend user without matching group is denied' => [
            'loginMode' => 'frontend',
            'frontendUserUid' => 2,
            'frontendGroupIds' => [9],
            'identifier' => '/secure/restricted/doc.txt',
            'expected' => false,
        ];
        yield 'frontend user with matching group is granted' => [
            'loginMode' => 'frontend',
            'frontendUserUid' => 2,
            'frontendGroupIds' => [1],
            'identifier' => '/secure/restricted/doc.txt',
            'expected' => true,
        ];
        yield 'any-login folder (-2) grants any authenticated user' => [
            'loginMode' => 'frontend',
            'frontendUserUid' => 2,
            'frontendGroupIds' => [9],
            'identifier' => '/secure/anylogin/doc.txt',
            'expected' => true,
        ];
        yield 'child file inherits granting parent folder access' => [
            'loginMode' => 'frontend',
            'frontendUserUid' => 2,
            'frontendGroupIds' => [1],
            'identifier' => '/secure/restricted/deep/report.pdf',
            'expected' => true,
        ];
        yield 'child file inherits denying parent folder access' => [
            'loginMode' => 'frontend',
            'frontendUserUid' => 2,
            'frontendGroupIds' => [9],
            'identifier' => '/secure/restricted/deep/report.pdf',
            'expected' => false,
        ];
    }

    /**
     * The file lives in a folder with no tx_securefilemount_folder record on any ancestor, so
     * access must fall back to the storage-level fe_groups. A user in the storage group is granted.
     */
    #[Test]
    public function storageLevelFallbackGrantsMatchingGroup(): void
    {
        $this->actAsFrontendUser(2, [1]);

        $storage = $this->get(StorageRepository::class)->getStorageObject(1);

        self::assertTrue(
            $this->get(FolderAccessService::class)->checkResourceAccess($storage, '/secure/fallback/file.txt')
        );
    }

    /**
     * Same storage-level fallback, but the user is not a member of the storage group and is denied.
     */
    #[Test]
    public function storageLevelFallbackDeniesForeignGroup(): void
    {
        $this->actAsFrontendUser(2, [9]);

        $storage = $this->get(StorageRepository::class)->getStorageObject(1);

        self::assertFalse(
            $this->get(FolderAccessService::class)->checkResourceAccess($storage, '/secure/fallback/file.txt')
        );
    }

    /**
     * Storage 1 keeps its processed files in storage 2, which has other access rights.
     *
     * @param int[] $frontendGroupIds
     */
    #[Test]
    #[DataProvider('processedFileInOtherStorageMatrix')]
    public function processedFileInOtherStorageUsesTheRightsOfTheOriginal(
        string $originalIdentifier,
        array $frontendGroupIds,
        bool $expected
    ): void {
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/processing_storage.csv');
        $connectionPool = $this->get(ConnectionPool::class);
        $connectionPool->getConnectionForTable('sys_file_storage')->update(
            'sys_file_storage',
            ['processingfolder' => '2:/_processed_/'],
            ['uid' => 1]
        );
        $processingStoragePath = Environment::getPublicPath() . '/processing';
        GeneralUtility::mkdir_deep($processingStoragePath . '/_processed_');
        GeneralUtility::mkdir_deep($processingStoragePath . '/secure/restricted');
        GeneralUtility::mkdir_deep($processingStoragePath . '/secure/fallback');
        file_put_contents($processingStoragePath . '/_processed_/csm_file_0123456789.txt', 'processed');

        $storageRepository = $this->get(StorageRepository::class);
        $original = $storageRepository->getStorageObject(1)->getFile($originalIdentifier);
        self::assertInstanceOf(File::class, $original);
        $connectionPool->getConnectionForTable('sys_file_processedfile')->insert(
            'sys_file_processedfile',
            [
                'storage' => 2,
                'original' => $original->getUid(),
                'identifier' => '/_processed_/csm_file_0123456789.txt',
                'name' => 'csm_file_0123456789.txt',
                'task_type' => 'Image.CropScaleMask',
                'configuration' => serialize([]),
            ]
        );
        $this->actAsFrontendUser(2, $frontendGroupIds);

        self::assertSame(
            $expected,
            $this->get(FolderAccessService::class)->checkResourceAccess(
                $storageRepository->getStorageObject(2),
                '/_processed_/csm_file_0123456789.txt'
            )
        );
    }

    public static function processedFileInOtherStorageMatrix(): \Generator
    {
        yield 'same folder in both storages, group of the original is granted' => [
            'originalIdentifier' => '/secure/restricted/doc.txt',
            'frontendGroupIds' => [1],
            'expected' => true,
        ];
        yield 'same folder in both storages, group of the processing storage is denied' => [
            'originalIdentifier' => '/secure/restricted/doc.txt',
            'frontendGroupIds' => [2],
            'expected' => false,
        ];
        yield 'folder only exists in the storage of the original' => [
            'originalIdentifier' => '/secure/anylogin/doc.txt',
            'frontendGroupIds' => [9],
            'expected' => true,
        ];
        yield 'storage-level fallback grants the group of the original storage' => [
            'originalIdentifier' => '/secure/fallback/file.txt',
            'frontendGroupIds' => [1],
            'expected' => true,
        ];
        yield 'storage-level fallback denies the group of the processing storage' => [
            'originalIdentifier' => '/secure/fallback/file.txt',
            'frontendGroupIds' => [2],
            'expected' => false,
        ];
    }

    #[Test]
    public function getProtectedFileStoragesReturnsOnlineNonPublicStorage(): void
    {
        $storages = $this->get(FolderAccessService::class)->getProtectedFileStorages();

        self::assertCount(1, $storages);
        self::assertSame(1, $storages[0]->getUid());
    }
}
