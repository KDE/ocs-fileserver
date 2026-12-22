<?php

declare(strict_types=1);

namespace Ocs\Tests\Functional;

use CURLFile;
use Ocs\Url\UrlSigner;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Base class for tests that drive a running fileserver over HTTP.
 *
 * The tests create and delete real data, so they only run when OCS_TEST_API_URL names the
 * server explicitly. Each test class works with its own random owner id and removes all of its
 * data with the GDPR owner delete afterwards.
 *
 * Environment:
 *   OCS_TEST_API_URL     API base URL as the server sees it, e.g. http://localhost:8081/api
 *                        (signed URLs are checked against this host and port)
 *   OCS_TEST_CONNECT_TO  optional curl connect-to rule, e.g. localhost:8081:localhost:80
 *                        when the tests run inside the server container
 *   OCS_TEST_CLIENT_ID   optional, defaults to the first client in clients.ini
 *   OCS_TEST_CONFIG_DIR  optional, defaults to api_application/configs
 *
 * The client secrets come from clients.ini, download tokens from scripts/mintTestToken, so the
 * tests have to run where the server's configuration is readable (in the container).
 */
abstract class ApiTestCase extends TestCase
{
    protected static string $apiUrl;
    protected static ?string $connectTo = null;
    protected static string $clientId;
    protected static string $secret;
    protected static string $ownerId;

    /** @var array<string, string> [general] section of application.ini */
    private static array $appConfig = [];
    private static string $fixtureDir;
    private static bool $trashExisted = false;

    public static function setUpBeforeClass(): void
    {
        $apiUrl = (string)getenv('OCS_TEST_API_URL');
        if ($apiUrl === '') {
            self::markTestSkipped('OCS_TEST_API_URL is not set; functional tests need a running fileserver.');
        }
        self::$apiUrl = rtrim($apiUrl, '/');
        self::$connectTo = getenv('OCS_TEST_CONNECT_TO') ?: null;

        $configDir = getenv('OCS_TEST_CONFIG_DIR') ?: self::rootDir() . '/api_application/configs';
        $clients = parse_ini_file($configDir . '/clients.ini', true);
        if (!$clients) {
            self::fail("Cannot read $configDir/clients.ini");
        }
        self::$clientId = (string)(getenv('OCS_TEST_CLIENT_ID') ?: array_key_first($clients));
        if (empty($clients[self::$clientId]['secret'])) {
            self::fail('No secret for client ' . self::$clientId . " in $configDir/clients.ini");
        }
        self::$secret = (string)$clients[self::$clientId]['secret'];

        $application = parse_ini_file($configDir . '/application.ini', true) ?: [];
        self::$appConfig = $application['general'] ?? [];
        self::$trashExisted = is_dir(self::localDataPath('filesDir', '.trash') ?? '');

        self::$fixtureDir = sys_get_temp_dir() . '/ocs-phpunit-' . bin2hex(random_bytes(6));
        mkdir(self::$fixtureDir);

        // A random owner in a range real member ids do not reach; make sure it owns nothing, as
        // tearDownAfterClass deletes everything it owns.
        self::$ownerId = (string)random_int(990000000, 990999999);
        $existing = self::get('/collections/index', ['client_id' => self::$clientId, 'owner_id' => self::$ownerId]);
        self::assertSame(404, $existing->status, 'Test owner ' . self::$ownerId . ' already owns data');
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$ownerId)) {
            $response = self::adminRequest('DELETE', '/owners/owner', ['id' => self::$ownerId]);
            if ($response->status !== 200) {
                fwrite(STDERR, 'GDPR delete of test owner ' . self::$ownerId . ' failed: ' . $response->describe() . "\n");
            }
            self::removeEmptyTrash();
        }
        if (isset(self::$fixtureDir) && is_dir(self::$fixtureDir)) {
            array_map('unlink', glob(self::$fixtureDir . '/*') ?: []);
            rmdir(self::$fixtureDir);
        }
    }

    // ---- HTTP ---------------------------------------------------------------------------------

    /**
     * @param array{form?: array<string, string|CURLFile>, body?: array<string, string>, headers?: list<string>} $options
     *        form is sent as multipart/form-data, body as application/x-www-form-urlencoded
     */
    protected static function request(string $method, string $url, array $options = []): ApiResponse
    {
        $headers = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        $requestHeaders = $options['headers'] ?? [];
        if ($method === 'HEAD') {
            curl_setopt($ch, CURLOPT_NOBODY, true);
        }
        if (self::$connectTo !== null) {
            curl_setopt($ch, CURLOPT_CONNECT_TO, [self::$connectTo]);
        }
        if (isset($options['form'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $options['form']);
        } elseif (isset($options['body'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($options['body']));
            $requestHeaders[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $requestHeaders);

        $body = curl_exec($ch);
        if ($body === false) {
            self::fail("$method $url failed: " . curl_error($ch));
        }

        return new ApiResponse((int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $headers, (string)$body);
    }

    /**
     * @param array<string, string> $query
     */
    protected static function get(string $path, array $query = [], string $method = 'GET'): ApiResponse
    {
        return self::request($method, self::url($path, $query + ['format' => 'json']));
    }

    /**
     * Request with client_id and secret in the query, as the store sends admin calls.
     *
     * @param array<string, string> $query
     */
    protected static function adminRequest(string $method, string $path, array $query, ?string $secret = null): ApiResponse
    {
        $query = ['client_id' => self::$clientId, 'secret' => $secret ?? self::$secret] + $query + ['format' => 'json'];

        return self::request($method, self::url($path, $query));
    }

    /**
     * POST with client_id and secret in a multipart form.
     *
     * @param array<string, string|CURLFile> $form
     */
    protected static function adminPost(string $path, array $form): ApiResponse
    {
        $form = ['client_id' => self::$clientId, 'secret' => self::$secret] + $form + ['format' => 'json'];

        return self::request('POST', self::url($path), ['form' => $form]);
    }

    /**
     * @param array<string, string> $query
     */
    protected static function url(string $path, array $query = []): string
    {
        return self::$apiUrl . $path . ($query ? '?' . http_build_query($query) : '');
    }

    /**
     * URL signed with the client secret, as the store issues upload tickets.
     *
     * @param array<string, string> $query
     */
    protected static function signedUrl(string $path, array $query): string
    {
        return UrlSigner::getSignedUrl(self::url($path, $query), self::$secret, 60);
    }

    /**
     * Upload with a ticket that signs client_id plus $signed; the form repeats the signed values.
     *
     * @param array<string, string> $signed
     * @param array<string, string> $form     additional form fields
     * @param string|null           $fileName name the file is uploaded under, defaults to its own
     */
    protected static function upload(?string $file, array $signed, array $form = [], ?string $fileName = null): ApiResponse
    {
        $signed = ['client_id' => self::$clientId] + $signed;
        $form = $signed + $form + ['format' => 'json'];
        if ($file !== null) {
            $form['file'] = new CURLFile($file, '', $fileName ?? basename($file));
        }

        return self::request('POST', self::signedUrl('/files/upload', $signed), ['form' => $form]);
    }

    /**
     * Uploads a new file into a new collection of the test owner.
     *
     * @param array<string, string> $form additional form fields
     *
     * @return array{collection_id: string, id: string, name: string}
     */
    protected static function uploadIntoNewCollection(string $file, array $form = []): array
    {
        $response = self::upload($file, ['owner_id' => self::$ownerId], $form);
        self::assertStatus(200, $response);

        return [
            'collection_id' => (string)$response->json('file.collection_id'),
            'id' => (string)$response->json('file.id'),
            'name' => (string)$response->json('file.name'),
        ];
    }

    /**
     * @return array{collection_id: string, id: string, name: string}
     */
    protected static function uploadIntoCollection(string $file, string $collectionId): array
    {
        $response = self::upload($file, ['owner_id' => self::$ownerId, 'collection_id' => $collectionId]);
        self::assertStatus(200, $response);

        return [
            'collection_id' => (string)$response->json('file.collection_id'),
            'id' => (string)$response->json('file.id'),
            'name' => (string)$response->json('file.name'),
        ];
    }

    /**
     * Signed download token from scripts/mintTestToken.
     *
     * @param string $mode valid, legacy, expired, eternal, badhash, anon or ipbind
     */
    protected static function downloadToken(string $collectionId, string $fileId, string $mode = 'valid'): string
    {
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, self::rootDir() . '/scripts/mintTestToken', self::$clientId, $collectionId, $fileId, $mode,
        ]));
        exec($command . ' 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode, 'mintTestToken failed: ' . implode("\n", $output));

        return explode(' ', trim($output[0]))[0];
    }

    protected static function assertStatus(int $expected, ApiResponse $response): void
    {
        self::assertSame($expected, $response->status, $response->describe());
    }

    // ---- fixtures -----------------------------------------------------------------------------

    protected static function textFixture(string $content = ''): string
    {
        $path = self::fixturePath('txt');
        file_put_contents($path, $content !== '' ? $content : 'ocs-fileserver phpunit ' . bin2hex(random_bytes(8)) . "\n");

        return $path;
    }

    protected static function pngFixture(int $width = 64, int $height = 48, int $red = 200): string
    {
        $path = self::fixturePath('png');
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, imagecolorallocate($image, $red, 90, 160));
        imagepng($image, $path);

        return $path;
    }

    /**
     * Mono 16 bit PCM sine with an ID3v2.3 tag in an "id3 " chunk.
     *
     * Albums and artists are shared by all owners of a client, matched by name, so artist and
     * album get a random suffix unless given: an untagged file would join the client's shared
     * "Unknown" album.
     *
     * @param array{artist?: string, album?: string, genre?: string, title?: string, cover?: string} $tags
     *        cover is the path of a PNG that becomes the album cover
     */
    protected static function wavFixture(int $samples = 8000, array $tags = []): string
    {
        $suffix = bin2hex(random_bytes(4));
        $tags += ['artist' => "phpunit artist $suffix", 'album' => "phpunit album $suffix"];
        $frameIds = ['artist' => 'TPE1', 'album' => 'TALB', 'genre' => 'TCON', 'title' => 'TIT2'];
        $frames = '';
        foreach (array_intersect_key($tags, $frameIds) as $key => $text) {
            $frames .= self::id3Frame($frameIds[$key], "\x03" . $text);
        }
        if (isset($tags['cover'])) {
            $frames .= self::id3Frame('APIC', "\x00image/png\x00\x03\x00" . file_get_contents($tags['cover']));
        }
        $size = strlen($frames);
        $id3 = "ID3\x03\x00\x00" . chr(($size >> 21) & 0x7f) . chr(($size >> 14) & 0x7f)
            . chr(($size >> 7) & 0x7f) . chr($size & 0x7f) . $frames;
        $id3Chunk = 'id3 ' . pack('V', strlen($id3)) . $id3 . (strlen($id3) % 2 ? "\x00" : '');

        $rate = 8000;
        $data = '';
        for ($i = 0; $i < $samples; $i++) {
            $data .= pack('v', (int)(8000 * sin($i / 10)));
        }
        $chunks = 'fmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16)
            . 'data' . pack('V', strlen($data)) . $data . $id3Chunk;
        $path = self::fixturePath('wav');
        file_put_contents($path, 'RIFF' . pack('V', 4 + strlen($chunks)) . 'WAVE' . $chunks);

        return $path;
    }

    private static function id3Frame(string $id, string $data): string
    {
        return $id . pack('N', strlen($data)) . "\x00\x00" . $data;
    }

    /**
     * Comic book archive, by default with the pages 001.png and 002.png.
     *
     * @param array<string, string>|null $pages entry name in the archive => path of the image
     */
    protected static function cbzFixture(?array $pages = null): string
    {
        $pages ??= ['001.png' => self::pngFixture(120, 160, 40), '002.png' => self::pngFixture(120, 160, 80)];
        $path = self::fixturePath('cbz');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($pages as $entry => $image) {
            $zip->addFile($image, $entry);
        }
        $zip->close();

        return $path;
    }

    /**
     * Comic book archive in RAR format, which the server unpacks with the rar command. Skips the
     * test where rar is not installed. Entries are stored in the order given, pages first.
     *
     * @param array<string, string> $pages entry name in the archive => path of the image
     * @param array<string, string> $links entry name in the archive => target of a symbolic link
     */
    protected static function cbrFixture(array $pages, array $links = []): string
    {
        exec('command -v rar', $ignored, $exitCode);
        if ($exitCode !== 0) {
            self::markTestSkipped('rar is not installed here.');
        }

        $stage = self::fixturePath('stage');
        mkdir($stage);
        try {
            foreach ($pages as $entry => $image) {
                copy($image, $stage . '/' . $entry);
            }
            foreach ($links as $entry => $target) {
                symlink($target, $stage . '/' . $entry);
            }
            $path = self::fixturePath('cbr');
            $entries = implode(' ', array_map('escapeshellarg', array_map('strval', array_keys($pages + $links))));
            exec('cd ' . escapeshellarg($stage) . ' && rar a -ol -idq -- ' . escapeshellarg($path) . ' ' . $entries . ' 2>&1', $output, $exitCode);
            self::assertSame(0, $exitCode, 'rar failed: ' . implode("\n", $output));
        } finally {
            foreach (array_diff(scandir($stage) ?: [], ['.', '..']) as $entry) {
                unlink($stage . '/' . $entry);
            }
            rmdir($stage);
        }

        return $path;
    }

    protected static function webpFixture(): string
    {
        $path = self::fixturePath('webp');
        $image = imagecreatetruecolor(120, 160);
        imagefilledrectangle($image, 0, 0, 119, 159, imagecolorallocate($image, 30, 160, 90));
        imagewebp($image, $path);

        return $path;
    }

    /**
     * Minimal EPUB 2 with the chapter OEBPS/c1.xhtml.
     */
    protected static function epubFixture(): string
    {
        $path = self::fixturePath('epub');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?>'
            . '<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles>'
            . '<rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/>'
            . '</rootfiles></container>');
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0"?>'
            . '<package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="id">'
            . '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>T</dc:title>'
            . '<dc:identifier id="id">x</dc:identifier><dc:language>en</dc:language></metadata>'
            . '<manifest><item id="c1" href="c1.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/></manifest>'
            . '<spine toc="ncx"><itemref idref="c1"/></spine></package>');
        $zip->addFromString('OEBPS/c1.xhtml', '<html xmlns="http://www.w3.org/1999/xhtml">'
            . '<head><title>c</title></head><body><p>Hallo</p></body></html>');
        $zip->addFromString('OEBPS/toc.ncx', '<?xml version="1.0"?>'
            . '<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1"><head/>'
            . '<docTitle><text>T</text></docTitle><navMap><navPoint id="n1" playOrder="1">'
            . '<navLabel><text>C1</text></navLabel><content src="c1.xhtml"/></navPoint></navMap></ncx>');
        $zip->close();

        return $path;
    }

    private static function fixturePath(string $extension): string
    {
        return self::$fixtureDir . '/fixture-' . bin2hex(random_bytes(4)) . '.' . $extension;
    }

    // ---- cleanup ------------------------------------------------------------------------------

    /**
     * Directory of the server's data, skipping the test when it is not on this machine.
     *
     * @param string $configKey directory key in [general] of application.ini, e.g. comicsDir
     */
    protected static function localDataDir(string $configKey): string
    {
        $dir = self::$appConfig[$configKey] ?? '';
        if ($dir === '' || !is_dir($dir)) {
            self::markTestSkipped("$configKey of the server is not readable here; run the tests on the server.");
        }

        return $dir;
    }

    private static function removeEmptyTrash(): void
    {
        // Collection deletes create filesDir/.trash; leave it only if it was there before.
        $trash = self::localDataPath('filesDir', '.trash');
        if ($trash !== null && !self::$trashExisted && is_dir($trash) && count(scandir($trash)) === 2) {
            rmdir($trash);
        }
    }

    private static function localDataPath(string $configKey, string $relative): ?string
    {
        $dir = self::$appConfig[$configKey] ?? '';

        return $dir !== '' && is_dir($dir) ? $dir . '/' . $relative : null;
    }

    private static function rootDir(): string
    {
        return dirname(__DIR__, 2);
    }
}
