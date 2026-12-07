<?php

declare(strict_types=1);

namespace Calien\SecureFilemount\Tests\Functional\Middleware;

use Calien\SecureFilemount\Middleware\SecureFilemountMiddleware;
use Calien\SecureFilemount\Tests\Functional\AbstractFolderAccessTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Routing\SiteRouteResult;
use TYPO3\CMS\Core\Site\Entity\NullSite;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * End-to-end wiring proof for the middleware: baseUri matching, identifier extraction and the
 * grant/deny branches. The gate decision itself is covered exhaustively by FolderAccessServiceTest.
 */
final class SecureFilemountMiddlewareTest extends AbstractFolderAccessTestCase
{
    #[Test]
    public function protectedFileIsStreamedForAuthorisedFrontendUser(): void
    {
        $this->actAsFrontendUser(2, [1]);

        $response = $this->processRequest('/secure-dl/secure/restricted/doc.txt');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('restricted', (string)$response->getBody());
    }

    #[Test]
    public function protectedFileIsDeniedForAnonymousVisitor(): void
    {
        $this->actAsAnonymous();

        $response = $this->processRequest('/secure-dl/secure/restricted/doc.txt');

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function processedFileIsStreamedForAuthorisedFrontendUser(): void
    {
        $this->createProcessedFileOfRestrictedDocument();
        $this->actAsFrontendUser(2, [1]);

        $response = $this->processRequest('/secure-dl/_processed_/a/b/csm_doc_0123456789.txt');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertSame('processed', (string)$response->getBody());
    }

    #[Test]
    public function processedFileIsDeniedForFrontendUserWithoutGroupOfTheOriginal(): void
    {
        $this->createProcessedFileOfRestrictedDocument();
        $this->actAsFrontendUser(2, [2]);

        $response = $this->processRequest('/secure-dl/_processed_/a/b/csm_doc_0123456789.txt');

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function unknownProcessedFileIsDelegatedToTheNextHandler(): void
    {
        $this->actAsFrontendUser(2, [1]);

        $response = $this->processRequest('/secure-dl/_processed_/a/b/csm_unknown_0123456789.txt');

        self::assertSame(418, $response->getStatusCode());
    }

    #[Test]
    public function deliveryLeavesNoTemporaryCopy(): void
    {
        $temporaryFiles = Environment::getVarPath() . '/transient/fal-tempfile-*';
        $before = glob($temporaryFiles);
        $this->actAsFrontendUser(2, [1]);

        $response = $this->processRequest('/secure-dl/secure/restricted/doc.txt');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($before, glob($temporaryFiles));
    }

    #[Test]
    public function requestOutsideAnyProtectedStorageIsDelegatedToTheNextHandler(): void
    {
        $this->actAsAnonymous();

        $response = $this->processRequest('/some/public/page');

        self::assertSame(418, $response->getStatusCode());
    }

    private function createProcessedFileOfRestrictedDocument(): void
    {
        $processedPath = Environment::getPublicPath() . '/fileadmin/_processed_/a/b';
        GeneralUtility::mkdir_deep($processedPath);
        file_put_contents($processedPath . '/csm_doc_0123456789.txt', 'processed');

        $original = $this->get(StorageRepository::class)->getStorageObject(1)->getFile('/secure/restricted/doc.txt');
        self::assertInstanceOf(File::class, $original);
        $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_processedfile')->insert(
            'sys_file_processedfile',
            [
                'storage' => 1,
                'original' => $original->getUid(),
                'identifier' => '/_processed_/a/b/csm_doc_0123456789.txt',
                'name' => 'csm_doc_0123456789.txt',
                'task_type' => 'Image.CropScaleMask',
                'configuration' => serialize([]),
            ]
        );
    }

    private function processRequest(string $path): ResponseInterface
    {
        $uri = new Uri($path);
        $request = (new ServerRequest($uri))
            ->withAttribute('routing', new SiteRouteResult($uri, new NullSite()));

        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response('php://memory', 418);
            }
        };

        return $this->get(SecureFilemountMiddleware::class)->process($request, $handler);
    }
}
