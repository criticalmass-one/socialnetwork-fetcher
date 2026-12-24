<?php declare(strict_types=1);

namespace App\MediaDownloader;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs yt-dlp in a directory of its own, which is removed in any case. What is
 * to be kept has to be moved out of it by the caller.
 */
class YtDlpRunner
{
    /** yt-dlp's own --max-filesize does not cover downloads in fragments (HLS) and thumbnails. */
    public const int MAX_FILE_BYTES = 100 * 1024 * 1024;

    private const int STALE_SECONDS = 86400;

    public function __construct(
        private readonly string $mediaDirectory,
        private readonly string $ytDlpCookiesFile = '',
    ) {
    }

    /**
     * @template T
     *
     * @param list<string>        $arguments output templates are relative to the working directory
     * @param callable(string): T $collect   gets the working directory after a successful run
     *
     * @return T
     *
     * @throws YtDlpException
     */
    public function run(array $arguments, string $url, float $timeout, callable $collect): mixed
    {
        $filesystem = new Filesystem();
        // On the same file system as the media, so that finished files can be moved with a rename.
        $baseDirectory = $this->mediaDirectory . '-incoming';
        $this->removeStaleDirectories($baseDirectory, $filesystem);

        $directory = $baseDirectory . '/' . bin2hex(random_bytes(8));
        $filesystem->mkdir($directory, 0755);

        try {
            $this->execute($arguments, $url, $timeout, $directory);

            return $collect($directory);
        } finally {
            $filesystem->remove($directory);
        }
    }

    public function isAvailable(): bool
    {
        $process = new Process(['yt-dlp', '--version']);
        $process->setTimeout(5);

        try {
            $process->run();

            return $process->isSuccessful();
        } catch (\Exception) {
            return false;
        }
    }

    /** @param list<string> $arguments */
    private function execute(array $arguments, string $url, float $timeout, string $directory): void
    {
        $process = new Process([
            // The operating system enforces the limit for every file. The unit is 512 bytes in
            // dash; bash counts in 1024 bytes, so the callers check the finished file as well.
            'sh', '-c', sprintf('ulimit -f %d && exec "$@"', intdiv(self::MAX_FILE_BYTES, 512)), 'sh',
            'yt-dlp',
            '--no-playlist',
            ...$this->cookieArgs(),
            ...$arguments,
            '--',
            $url,
        ], $directory);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            // The original message contains the whole command line.
            throw new YtDlpException('yt-dlp timed out', $process->getErrorOutput() ?: $process->getOutput());
        } catch (ProcessSignaledException) {
            throw new YtDlpException('yt-dlp was killed', $process->getErrorOutput() ?: $process->getOutput());
        }

        if (!$process->isSuccessful()) {
            throw new YtDlpException(
                sprintf('yt-dlp failed (exit code %d)', $process->getExitCode()),
                $process->getErrorOutput() ?: $process->getOutput(),
            );
        }
    }

    /**
     * yt-dlp cookie arguments for sites that require a login (e.g. Instagram).
     * Only applied when a non-empty cookies file is configured and present.
     *
     * @return list<string>
     */
    private function cookieArgs(): array
    {
        $file = $this->ytDlpCookiesFile;

        if ($file !== '' && is_file($file) && filesize($file) > 0) {
            return ['--cookies', (string) realpath($file)];
        }

        return [];
    }

    /** Left over when the whole run was killed. */
    private function removeStaleDirectories(string $baseDirectory, Filesystem $filesystem): void
    {
        foreach (glob($baseDirectory . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (@filemtime($directory) < time() - self::STALE_SECONDS) {
                $filesystem->remove($directory);
            }
        }
    }
}
