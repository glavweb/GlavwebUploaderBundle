<?php

declare(strict_types=1);

namespace Glavweb\UploaderBundle\Tests\Manager;

use Glavweb\UploaderBundle\Entity\Media;
use Glavweb\UploaderBundle\Entity\MediaMarkEdit;
use Glavweb\UploaderBundle\Entity\MediaMarkRemove;
use Glavweb\UploaderBundle\File\FileInterface;
use Glavweb\UploaderBundle\Manager\UploaderManager;
use Glavweb\UploaderBundle\Model\ModelManagerInterface;
use Glavweb\UploaderBundle\Storage\StorageInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;

/**
 * Проверяет привязку временных файлов к форме и независимость копии от исходного медиа.
 *
 * @author nilov <nilov@glavweb.ru>
 */
final class UploaderManagerTest extends TestCase
{
    public function testUploadOrphansOnlyClaimsTemporaryMediaForCompositeFields(): void
    {
        $temporaryMedia = (new Media())->setRequestId('video');
        $attachedMedia = (new Media())->setRequestId('video')->setIsOrphan(false);
        $modelManager = $this->createMock(ModelManagerInterface::class);
        $modelManager->expects(self::once())
            ->method('findMediasByRequestId')
            ->with('video')
            ->willReturn([$attachedMedia, $temporaryMedia]);

        $uploaderManager = $this->createUploaderManager($modelManager);

        self::assertSame([$temporaryMedia], $uploaderManager->uploadOrphans('video'));
        self::assertFalse($temporaryMedia->getIsOrphan());
        self::assertNull($temporaryMedia->getRequestId());
        self::assertSame('video', $attachedMedia->getRequestId());
    }

    public function testClaimMediasIncludesFilesUploadedWithoutOrphanage(): void
    {
        $attachedMedia = (new Media())->setRequestId('avatar')->setIsOrphan(false);
        $modelManager = $this->createStub(ModelManagerInterface::class);
        $modelManager->method('findMediasByRequestId')->willReturn([$attachedMedia]);
        $uploaderManager = $this->createUploaderManager($modelManager);

        self::assertSame([$attachedMedia], $uploaderManager->claimMedias('avatar'));
        self::assertNull($attachedMedia->getRequestId());
    }

    public function testCopyMediaCreatesAnIndependentRecordWithoutPendingEditsOrRemoval(): void
    {
        $sourceMedia = (new Media())
            ->setContext('cover')
            ->setContentPath('cover.jpg')
            ->setThumbnailPath('cover.jpg')
            ->setRequestId('source')
            ->addMediaMarkEdit(new MediaMarkEdit())
            ->addMediaMarkRemove(new MediaMarkRemove());
        $sourceMedia->prePersist();

        $copiedFile = $this->createStub(FileInterface::class);
        $copiedFile->method('getBasename')->willReturn('cover_copy.jpg');
        $sourceFile = $this->createStub(FileInterface::class);
        $sourceFile->method('copy')->willReturn($copiedFile);
        $storage = $this->createStub(StorageInterface::class);
        $storage->method('getFile')->willReturn($sourceFile);
        $modelManager = $this->createMock(ModelManagerInterface::class);
        $modelManager->expects(self::once())->method('updateMedia')->with(self::isInstanceOf(Media::class));
        $uploaderManager = $this->createUploaderManager($modelManager, $storage);

        $copiedMedia = $uploaderManager->copyMedia($sourceMedia);

        self::assertInstanceOf(Media::class, $copiedMedia);
        self::assertNotNull($copiedMedia->getId());
        self::assertFalse($sourceMedia->getId()->equals($copiedMedia->getId()));
        self::assertSame('cover_copy.jpg', $copiedMedia->getContentPath());
        self::assertSame('cover_copy.jpg', $copiedMedia->getThumbnailPath());
        self::assertNull($copiedMedia->getToken());
        self::assertNull($copiedMedia->getRequestId());
        self::assertFalse($copiedMedia->getIsOrphan());
        self::assertCount(0, $copiedMedia->getMediaMarkEdits());
        self::assertCount(0, $copiedMedia->getMediaMarkRemoves());
        self::assertCount(1, $sourceMedia->getMediaMarkEdits());
        self::assertCount(1, $sourceMedia->getMediaMarkRemoves());
        self::assertSame('cover.jpg', $sourceMedia->getContentPath());
        self::assertSame('source', $sourceMedia->getRequestId());
        self::assertNotNull($sourceMedia->getToken());
    }

    public function testExternalVideoCopiesAndRemovesOnlyItsOwnThumbnail(): void
    {
        $video = (new Media())->setContext('cover')->setThumbnailPath('preview.jpg');
        $copiedThumbnail = $this->createStub(FileInterface::class);
        $copiedThumbnail->method('getBasename')->willReturn('preview_copy.jpg');
        $originalThumbnail = $this->createStub(FileInterface::class);
        $originalThumbnail->method('copy')->willReturn($copiedThumbnail);
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects(self::exactly(2))->method('getFile')->willReturnMap([
            ['covers', 'preview.jpg', $originalThumbnail],
            ['covers', 'preview_copy.jpg', $copiedThumbnail],
        ]);
        $storage->expects(self::once())->method('isFile')->with('covers', 'preview_copy.jpg')->willReturn(true);
        $storage->expects(self::once())->method('removeFile')->with(self::identicalTo($copiedThumbnail));
        $uploaderManager = $this->createUploaderManager($this->createStub(ModelManagerInterface::class), $storage);

        $copiedVideo = $uploaderManager->copyMedia($video);
        $uploaderManager->removeMediaFromStorage($copiedVideo);

        self::assertNull($copiedVideo->getContentPath());
        self::assertSame('preview_copy.jpg', $copiedVideo->getThumbnailPath());
        self::assertSame('preview.jpg', $video->getThumbnailPath());
    }

    public function testDropzoneSendsChunkNumbersAsFormStrings(): void
    {
        $chunk = new File(__FILE__);
        $request = Request::create('/upload', 'POST', [
            'dzuuid' => 'upload-id',
            'dzchunkindex' => '0',
            'dztotalchunkcount' => '2',
        ]);
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects(self::once())->method('addFileChunk')->with($chunk, 'upload-id', 0);
        $storage->expects(self::once())->method('hasAllFileChunks')->with('upload-id', 2)->willReturn(false);
        $uploaderManager = $this->createUploaderManager($this->createStub(ModelManagerInterface::class), $storage);

        self::assertNull($uploaderManager->handleChunkUpload($request, $chunk));
    }

    public function testMissingChunkIndexIsRejectedBeforeWritingToStorage(): void
    {
        $request = Request::create('/upload', 'POST', [
            'dzuuid' => 'upload-id',
            'dztotalchunkcount' => '2',
        ]);
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects(self::never())->method('addFileChunk');
        $uploaderManager = $this->createUploaderManager($this->createStub(ModelManagerInterface::class), $storage);

        $this->expectException(BadRequestException::class);
        $uploaderManager->handleChunkUpload($request, new File(__FILE__));
    }

    private function createUploaderManager(ModelManagerInterface $modelManager, ?StorageInterface $storage = null): UploaderManager
    {
        $container = new Container();
        $container->set('model_manager', $modelManager);

        if ($storage) {
            $container->set('storage', $storage);
        }

        return new UploaderManager([
            'model_manager' => 'model_manager',
            'storage' => 'storage',
            'chunk_upload' => [
                'file_id_request_parameter' => 'dzuuid',
                'current_index_request_parameter' => 'dzchunkindex',
                'total_count_request_parameter' => 'dztotalchunkcount',
            ],
            'mappings' => ['cover' => ['upload_directory' => 'covers']],
        ], $container, new EventDispatcher());
    }
}
