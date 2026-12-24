<?php declare(strict_types=1);

namespace App\Tests\Unit\MediaDownloader;

use App\Http\UrlGuard;
use App\MediaDownloader\VideoDownloader;
use App\MediaDownloader\YtDlpException;
use App\MediaDownloader\YtDlpRunner;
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
        $this->assertFailure('echo part > video.mp4.part; echo "details" >&2; exit 2', 'yt-dlp failed (exit code 2)');
    }

    public function testTimeoutHasAShortMessage(): void
    {
        $this->assertFailure('echo part > video.mp4.part; echo "details" >&2; exec sleep 20', 'yt-dlp timed out');
    }

    public function testOnlyTheFinishedVideoIsKept(): void
    {
        self::assertSame('1/2/video.mp4', $this->download('echo video > video.mp4; echo "{}" > video.info.json; echo part > video.f1.mp4.part'));
        self::assertStringEqualsFile($this->directory . '/media/1/2/video.mp4', "video\n");
        self::assertCount(1, glob($this->directory . '/media/1/2/*'));
        $this->assertNoRemains();
    }

    public function testFileSizeIsLimited(): void
    {
        // Sparse files. Depending on the shell, the operating system stops at one or two times the limit.
        $write = 'dd if=/dev/zero of=video.mp4 bs=1 count=1 seek=%d 2>/dev/null || exit 3';

        self::assertSame('1/2/video.mp4', $this->download(sprintf($write, YtDlpRunner::MAX_FILE_BYTES - 1)));

        foreach ([1, 2] as $factor) {
            try {
                $this->download(sprintf($write, $factor * YtDlpRunner::MAX_FILE_BYTES));
                self::fail('The file is too large.');
            } catch (\RuntimeException $e) {
                $factor === 1 || self::assertSame('yt-dlp failed (exit code 3)', $e->getMessage());
            }

            $this->assertNoRemains();
        }
    }

    public function testRemainsOfAKilledRunAreRemoved(): void
    {
        mkdir($this->directory . '/media-incoming/old', recursive: true);
        touch($this->directory . '/media-incoming/old/video.mp4.part');
        touch($this->directory . '/media-incoming/old', time() - 2 * 86400);
        mkdir($this->directory . '/media-incoming/running');

        $this->download('echo video > video.mp4');

        self::assertSame([$this->directory . '/media-incoming/running'], glob($this->directory . '/media-incoming/*'));
    }

    private function assertFailure(string $script, string $message): void
    {
        try {
            $this->download($script);
            self::fail('The download has to fail.');
        } catch (YtDlpException $e) {
            self::assertSame($message, $e->getMessage());
            self::assertSame("details\n", $e->output);
            self::assertDirectoryDoesNotExist($this->directory . '/media/1/2');
            $this->assertNoRemains();
        }
    }

    private function assertNoRemains(): void
    {
        self::assertSame([], glob($this->directory . '/media-incoming/*'));
    }

    private function download(string $script): string
    {
        file_put_contents($this->directory . '/yt-dlp', "#!/bin/sh\n" . $script . "\n");
        chmod($this->directory . '/yt-dlp', 0755);
        $media = $this->directory . '/media';

        return (new VideoDownloader(new YtDlpUrlPolicy(new UrlGuard()), new YtDlpRunner($media), $media, timeout: 5))
            ->download('https://8.8.8.8/video', 1, 2);
    }
}
