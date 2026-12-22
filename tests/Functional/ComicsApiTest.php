<?php

declare(strict_types=1);

namespace Ocs\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Extraction and page access of comic book archives and EPUBs.
 */
final class ComicsApiTest extends ApiTestCase
{
    private static string $comicId;
    private static string $ebookId;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $comic = self::uploadIntoNewCollection(self::cbzFixture());
        self::$comicId = $comic['id'];
        self::$ebookId = self::uploadIntoCollection(self::epubFixture(), $comic['collection_id'])['id'];
    }

    public function testComic(): void
    {
        self::assertStatus(200, self::get('/comics/extractcomic', ['id' => self::$comicId]));

        $toc = self::get('/comics/toc', ['id' => self::$comicId]);
        self::assertStatus(200, $toc);
        self::assertStringContainsString('001.png', $toc->body);

        $page = self::request('GET', self::url('/comics/page', ['id' => self::$comicId, 'filename' => '001.png']));
        self::assertStatus(200, $page);
        self::assertSame('image/png', $page->contentType());
    }

    public function testEbook(): void
    {
        self::assertStatus(200, self::get('/comics/extractebook', ['id' => self::$ebookId]));

        $item = self::request('GET', self::url('/comics/pageitem', ['id' => self::$ebookId, 'filename' => 'c1.xhtml']));
        self::assertStatus(200, $item);
        self::assertStringContainsString('Hallo', $item->body);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function comicFormats(): array
    {
        return ['cbz' => ['cbz'], 'cbr' => ['cbr']];
    }

    /**
     * Page names come from the uploaded archive; they used to reach a shell command unescaped.
     * The name has no "/", which would be a directory in the archive, so printf builds the path.
     */
    #[DataProvider('comicFormats')]
    public function testPageNamesFromTheArchiveReachNoShell(string $format): void
    {
        self::localDataDir('comicsDir');
        $marker = 'ocs-phpunit-' . bin2hex(random_bytes(6));
        $entry = "x';touch \$(printf \"\\057tmp\\057$marker\");'.png";
        $comic = self::uploadIntoNewCollection(self::comicFixture($format, [$entry => self::pngFixture()]));

        try {
            self::assertStatus(200, self::get('/comics/extractcomic', ['id' => $comic['id']]));
            self::assertFileDoesNotExist('/tmp/' . $marker, 'A page name from the archive was run as a shell command');
        } finally {
            if (is_file('/tmp/' . $marker)) {
                unlink('/tmp/' . $marker);
            }
        }
    }

    #[DataProvider('comicFormats')]
    public function testWebpPageIsConvertedToPng(string $format): void
    {
        $comic = self::uploadIntoNewCollection(self::comicFixture($format, ['003.webp' => self::webpFixture()]));
        self::assertStatus(200, self::get('/comics/extractcomic', ['id' => $comic['id']]));

        $page = self::request('GET', self::url('/comics/page', ['id' => $comic['id'], 'filename' => '003.webp.png']));

        self::assertStatus(200, $page);
        self::assertSame('image/png', $page->contentType());
        self::assertNotFalse(imagecreatefromstring($page->body), 'Page is no image');
    }

    /**
     * Every extractcomic request unpacks the archive again, so a retry completes an extraction
     * that broke off. rar used to ask whether to overwrite the first page already there and quit.
     */
    #[DataProvider('comicFormats')]
    public function testExtractingAgainRestoresMissingPages(string $format): void
    {
        $comicsDir = self::localDataDir('comicsDir');
        $comic = self::uploadIntoNewCollection(self::comicFixture($format, [
            '001.png' => self::pngFixture(120, 160, 40),
            '002.png' => self::pngFixture(120, 160, 80),
        ]));
        self::assertStatus(200, self::get('/comics/extractcomic', ['id' => $comic['id']]));
        $lastPage = $comicsDir . '/' . $comic['collection_id'] . '/' . $comic['id'] . '/002.png';
        self::assertFileExists($lastPage);
        unlink($lastPage);

        self::assertStatus(200, self::get('/comics/extractcomic', ['id' => $comic['id']]));

        self::assertFileExists($lastPage, 'Extracting again did not restore the missing page');
    }

    /**
     * A symbolic link in a RAR archive must not let the page view read files outside the comic.
     */
    public function testLinksInTheArchiveAreNotServed(): void
    {
        $comic = self::uploadIntoNewCollection(self::cbrFixture(['001.png' => self::pngFixture()], [
            'absolute.png' => '/etc/passwd',
            'relative.png' => str_repeat('../', 12) . 'etc/passwd',
            'inside.png' => '001.png',
        ]));
        self::assertStatus(200, self::get('/comics/extractcomic', ['id' => $comic['id']]));

        foreach (['absolute.png', 'relative.png', 'inside.png'] as $link) {
            $page = self::request('GET', self::url('/comics/page', ['id' => $comic['id'], 'filename' => $link]));
            self::assertStatus(404, $page);
            self::assertStringNotContainsString('root:', $page->body, "The link $link was served");
        }
        self::assertStatus(200, self::request('GET', self::url('/comics/page', ['id' => $comic['id'], 'filename' => '001.png'])));
    }

    /**
     * @param array<string, string> $pages entry name in the archive => path of the image
     */
    private static function comicFixture(string $format, array $pages): string
    {
        return $format === 'cbr' ? self::cbrFixture($pages) : self::cbzFixture($pages);
    }

    public function testPageCannotLeaveTheComic(): void
    {
        self::assertStatus(200, self::get('/comics/extractcomic', ['id' => self::$comicId]));

        $page = self::request('GET', self::url('/comics/page', [
            'id' => self::$comicId,
            'filename' => '../' . self::$comicId . '/001.png',
        ]));

        self::assertStatus(404, $page);
    }

    public function testPageItemCannotLeaveTheEbook(): void
    {
        self::assertStatus(200, self::get('/comics/extractebook', ['id' => self::$ebookId]));

        foreach (['/comics/pageitem', '/comics/page'] as $path) {
            $response = self::request('GET', self::url($path, [
                'id' => self::$ebookId,
                'filename' => str_repeat('../', 12) . 'etc/passwd',
            ]));

            self::assertStatus(404, $response);
            self::assertStringNotContainsString('root:', $response->body, "$path read a file outside the ebook");
        }
    }
}
