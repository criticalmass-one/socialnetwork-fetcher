<?php declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Command\RelocateMediaCommand;
use App\Media\MediaFileLocator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

class RelocateMediaCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/relocate-media-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testMovesEverythingAndCanBeRepeated(): void
    {
        $this->write('old/1/2/photo_0.jpg', 'photo');
        $this->write('old/1/3/video.mp4', 'video');
        $locator = new MediaFileLocator($this->directory . '/new', $this->directory . '/old');
        self::assertSame($this->directory . '/old/1/2/photo_0.jpg', $locator->find('1/2/photo_0.jpg'));

        $this->relocate(['--dry-run' => true]);
        self::assertFileExists($this->directory . '/old/1/2/photo_0.jpg');
        self::assertDirectoryDoesNotExist($this->directory . '/new');

        $this->relocate();
        self::assertStringEqualsFile($this->directory . '/new/1/2/photo_0.jpg', 'photo');
        self::assertStringEqualsFile($this->directory . '/new/1/3/video.mp4', 'video');
        self::assertDirectoryDoesNotExist($this->directory . '/old');
        self::assertSame($this->directory . '/new/1/2/photo_0.jpg', $locator->find('1/2/photo_0.jpg'));
        self::assertNull($locator->find('1/2/photo_1.jpg'));

        $this->relocate();
        self::assertStringEqualsFile($this->directory . '/new/1/2/photo_0.jpg', 'photo');

        $this->relocate(['--back' => true]);
        self::assertStringEqualsFile($this->directory . '/old/1/2/photo_0.jpg', 'photo');
    }

    public function testTheNewerFileWins(): void
    {
        $this->write('old/1/2/photo_0.jpg', 'old', 1000);
        $this->write('new/1/2/photo_0.jpg', 'downloaded again', 2000);
        $this->write('old/1/2/photo_1.jpg', 'newer', 2000);
        $this->write('new/1/2/photo_1.jpg', 'older', 1000);

        $this->relocate();

        self::assertStringEqualsFile($this->directory . '/new/1/2/photo_0.jpg', 'downloaded again');
        self::assertStringEqualsFile($this->directory . '/new/1/2/photo_1.jpg', 'newer');
        self::assertDirectoryDoesNotExist($this->directory . '/old');
    }

    /** @param array<string, bool> $options */
    private function relocate(array $options = []): void
    {
        $tester = new CommandTester(new RelocateMediaCommand($this->directory . '/new', $this->directory . '/old'));

        self::assertSame(0, $tester->execute($options), $tester->getDisplay());
    }

    private function write(string $path, string $content, ?int $time = null): void
    {
        (new Filesystem())->dumpFile($this->directory . '/' . $path, $content);
        touch($this->directory . '/' . $path, $time ?? time());
    }
}
