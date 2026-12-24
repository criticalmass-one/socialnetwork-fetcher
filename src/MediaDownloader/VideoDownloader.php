<?php declare(strict_types=1);

namespace App\MediaDownloader;

use Symfony\Component\Filesystem\Filesystem;

class VideoDownloader
{
    private const VIDEO_EXTENSIONS = ['mp4', 'webm', 'mov', 'mkv', 'm4v', 'avi'];

    public function __construct(
        private readonly YtDlpUrlPolicy $urlPolicy,
        private readonly YtDlpRunner $ytDlpRunner,
        private readonly string $mediaDirectory,
        private readonly float $timeout = 300,
    ) {
    }

    public function download(string $url, int $profileId, int $itemId): string
    {
        // The URL is an item permalink, i.e. third-party data. The policy also
        // insists on a real http(s) URL, so it can never be read as a yt-dlp
        // option (--exec …).
        $arguments = [
            ...$this->urlPolicy->arguments($url),
            '--max-filesize', (string) YtDlpRunner::MAX_FILE_BYTES,
            '-o', 'video.%(ext)s',
        ];

        return $this->ytDlpRunner->run($arguments, $url, $this->timeout, function (string $directory) use ($profileId, $itemId): string {
            // yt-dlp also writes sidecars (.info.json, .description,
            // .live_chat.json, .vtt, …) which would otherwise match.
            $file = $this->findVideoFile($directory)
                ?? throw new \RuntimeException('yt-dlp produced no video output file');

            $path = sprintf('%d/%d/%s', $profileId, $itemId, basename($file));
            $filesystem = new Filesystem();
            $filesystem->mkdir(dirname($this->mediaDirectory . '/' . $path), 0755);
            $filesystem->rename($file, $this->mediaDirectory . '/' . $path, true);

            return $path;
        });
    }

    private function findVideoFile(string $directory): ?string
    {
        $found = glob(sprintf('%s/video.*', $directory)) ?: [];

        foreach ($found as $path) {
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!in_array($extension, self::VIDEO_EXTENSIONS, true)) {
                continue;
            }
            if (!is_file($path) || filesize($path) === 0 || filesize($path) > YtDlpRunner::MAX_FILE_BYTES) {
                continue;
            }
            return $path;
        }

        return null;
    }

    public function isAvailable(): bool
    {
        return $this->ytDlpRunner->isAvailable();
    }
}
