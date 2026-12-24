<?php declare(strict_types=1);

namespace App\MediaDownloader;

use Symfony\Component\Filesystem\Filesystem;

class YtDlpPhotoDownloader
{
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

    /** An Instagram carousel has at most 20 pictures. */
    private const int MAX_PHOTOS = 20;

    public function __construct(
        private readonly YtDlpUrlPolicy $urlPolicy,
        private readonly YtDlpRunner $ytDlpRunner,
        private readonly string $mediaDirectory,
        private readonly float $timeout = 120,
    ) {
    }

    /**
     * @return list<string> Relative paths of downloaded photos
     */
    public function download(string $url, int $profileId, int $itemId): array
    {
        // The URL is an item permalink, i.e. third-party data. The policy also
        // insists on a real http(s) URL, so it can never be read as a yt-dlp
        // option (--exec …).
        $arguments = [
            ...$this->urlPolicy->arguments($url),
            '--playlist-items', '1:' . self::MAX_PHOTOS,
            '--write-thumbnail',
            '--skip-download',
            '--convert-thumbnails', 'jpg',
            '-o', 'photo_%(autonumber)s.%(ext)s',
        ];

        return $this->ytDlpRunner->run($arguments, $url, $this->timeout, function (string $directory) use ($profileId, $itemId): array {
            $files = $this->collectImageFiles($directory);
            sort($files);

            $filesystem = new Filesystem();
            $paths = [];

            foreach ($files as $file) {
                $path = sprintf('%d/%d/%s', $profileId, $itemId, basename($file));
                $filesystem->mkdir(dirname($this->mediaDirectory . '/' . $path), 0755);
                $filesystem->rename($file, $this->mediaDirectory . '/' . $path, true);
                $paths[] = $path;
            }

            return $paths;
        });
    }

    /** @return list<string> */
    private function collectImageFiles(string $directory): array
    {
        // yt-dlp may write sidecar files (.info.json, .description, .live_chat.json, …).
        // Only return real image files, and skip zero-byte writes that occasionally
        // happen when a thumbnail extraction partially fails.
        $found = glob(sprintf('%s/photo_*.*', $directory)) ?: [];

        $images = [];
        foreach ($found as $path) {
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!in_array($extension, self::IMAGE_EXTENSIONS, true)) {
                continue;
            }
            if (!is_file($path) || filesize($path) === 0 || filesize($path) > PhotoDownloader::MAX_BYTES) {
                continue;
            }
            $images[] = $path;
        }

        return $images;
    }

    public function isAvailable(): bool
    {
        return $this->ytDlpRunner->isAvailable();
    }
}
