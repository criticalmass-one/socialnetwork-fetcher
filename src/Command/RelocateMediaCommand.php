<?php declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Every file is moved with a single rename, so it is available at any time: in
 * public/media the web server delivers it, afterwards the MediaController. The
 * command can be aborted and repeated.
 */
#[AsCommand(
    name: 'app:media:relocate',
    description: 'Move stored media from public/media to var/media',
)]
class RelocateMediaCommand extends Command
{
    public function __construct(
        private readonly string $mediaDirectory,
        private readonly string $legacyMediaDirectory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count the files')
            ->addOption('back', null, InputOption::VALUE_NONE, 'Move back to public/media, before returning to an older version');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        [$source, $target] = $input->getOption('back')
            ? [$this->mediaDirectory, $this->legacyMediaDirectory]
            : [$this->legacyMediaDirectory, $this->mediaDirectory];

        if (!is_dir($source)) {
            $io->success(sprintf('Nothing to do, %s does not exist.', $source));

            return Command::SUCCESS;
        }

        if (!$dryRun) {
            $this->createDirectory($target);

            // Across file systems a rename copies, and half a file would be visible.
            if (stat($source)['dev'] !== stat($target)['dev']) {
                $io->error('Source and target are on different file systems.');

                return Command::FAILURE;
            }
        }

        $moved = $replaced = 0;
        $failed = [];
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            $path = $entry->getPathname();

            if ($entry->isDir() && !$entry->isLink()) {
                // Fails for directories that are not empty (yet), which is fine.
                $dryRun || @rmdir($path);
                continue;
            }

            $destination = $target . substr($path, strlen($source));
            $exists = is_file($destination);

            if (!$dryRun && !$this->move($path, $destination, $exists)) {
                $failed[] = $path;
                continue;
            }

            $exists ? ++$replaced : ++$moved;
        }

        $dryRun || @rmdir($source);

        $io->writeln(sprintf('%s: %d files, %d of them existed in both places.', $dryRun ? 'To move' : 'Moved', $moved + $replaced, $replaced));

        if ($failed !== []) {
            $io->error(sprintf("Not moved: %d files\n%s", count($failed), implode("\n", array_slice($failed, 0, 20))));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /** If a file has been downloaded again in the meantime, the newer one stays. */
    private function move(string $source, string $destination, bool $exists): bool
    {
        if ($exists && filemtime($destination) >= filemtime($source)) {
            return @unlink($source);
        }

        $this->createDirectory(dirname($destination));

        return @rename($source, $destination);
    }

    private function createDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create %s', $directory));
        }
    }
}
