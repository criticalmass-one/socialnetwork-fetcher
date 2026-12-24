<?php declare(strict_types=1);

namespace App\Tests\Unit\MediaDownloader;

use App\Http\UrlGuard;
use App\MediaDownloader\YtDlpException;
use App\MediaDownloader\YtDlpPhotoDownloader;
use App\MediaDownloader\YtDlpUrlPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Runs a script in place of yt-dlp. */
class YtDlpPhotoDownloaderTest extends TestCase
{
    private string $directory;
    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/photo-downloader-' . bin2hex(random_bytes(6));
        $this->path = (string) getenv('PATH');
        mkdir($this->directory);
        putenv('PATH=' . $this->directory . ':' . $this->path);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->path);
        (new Filesystem())->remove($this->directory);
    }

    /** @return iterable<string, array{string, string}> */
    public static function failures(): iterable
    {
        yield 'error' => ['echo "details" >&2; exit 2', 'yt-dlp failed (exit code 2)'];
        yield 'timeout' => ['echo "details" >&2; exec sleep 5', 'yt-dlp timed out'];
    }

    #[DataProvider('failures')]
    public function testFailureHasAShortMessage(string $script, string $message): void
    {
        try {
            $this->download($script);
            self::fail('The download has to fail.');
        } catch (YtDlpException $e) {
            self::assertSame($message, $e->getMessage());
            self::assertSame("details\n", $e->output);
        }
    }

    /** @return list<string> */
    private function download(string $script): array
    {
        file_put_contents($this->directory . '/yt-dlp', "#!/bin/sh\n" . $script . "\n");
        chmod($this->directory . '/yt-dlp', 0755);

        return (new YtDlpPhotoDownloader(new YtDlpUrlPolicy(new UrlGuard()), $this->directory . '/media', timeout: 1))
            ->download('https://8.8.8.8/photo', 1, 2);
    }
}
