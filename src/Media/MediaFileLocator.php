<?php declare(strict_types=1);

namespace App\Media;

/** Finds a stored file, also while app:media:relocate has not moved it yet. */
class MediaFileLocator
{
    public function __construct(
        private readonly string $mediaDirectory,
        private readonly string $legacyMediaDirectory,
    ) {
    }

    public function find(string $mediaPath): ?string
    {
        // The new directory once more at the end: the file may just have been moved.
        foreach ([$this->mediaDirectory, $this->legacyMediaDirectory, $this->mediaDirectory] as $directory) {
            $file = $directory . '/' . ltrim($mediaPath, '/');
            clearstatcache(true, $file);

            if (is_file($file)) {
                return $file;
            }
        }

        return null;
    }
}
