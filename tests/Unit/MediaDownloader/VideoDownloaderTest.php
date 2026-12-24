<?php declare(strict_types=1);

namespace App\Tests\Unit\MediaDownloader;

use App\Http\UrlGuard;
use App\MediaDownloader\VideoDownloader;
use App\MediaDownloader\YtDlpException;
use App\MediaDownloader\YtDlpUrlPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Runs a script in place of yt-dlp. */
class VideoDownloaderTest extends TestCase
{
    private string $directory;
    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/video-downloader-' . bin2hex(random_bytes(6));
        $this->path = (string) getenv('PATH');
        mkdir($this->directory);
        putenv('PATH=' . $this->directory . ':' . $this->path);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->path);
        (new Filesystem())->remove($this->directory);
    }

    public function testErrorHasAShortMessage(): void
    {
        $this->assertFailure('echo "details" >&2; exit 2', 'yt-dlp failed (exit code 2)');
    }

    public function testTimeoutHasAShortMessage(): void
    {
        $this->assertFailure('echo "details" >&2; exec sleep 5', 'yt-dlp timed out');
    }

    private function assertFailure(string $script, string $message): void
    {
        file_put_contents($this->directory . '/yt-dlp', "#!/bin/sh\n" . $script . "\n");
        chmod($this->directory . '/yt-dlp', 0755);
        $downloader = new VideoDownloader(new YtDlpUrlPolicy(new UrlGuard()), $this->directory . '/media', timeout: 1);

        try {
            $downloader->download('https://8.8.8.8/video', 1, 2);
            self::fail('The download has to fail.');
        } catch (YtDlpException $e) {
            self::assertSame($message, $e->getMessage());
            self::assertSame("details\n", $e->output);
            self::assertDirectoryDoesNotExist($this->directory . '/media/1/2');
        }
    }
}
