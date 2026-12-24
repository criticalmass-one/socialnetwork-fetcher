<?php declare(strict_types=1);

namespace App\Command;

use App\BrightData\SnapshotRunner;
use App\Entity\BrightDataSnapshot;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:brightdata:sync',
    description: 'Import finished Bright Data collections and request the profiles that are due',
)]
class BrightDataSyncCommand extends Command
{
    public function __construct(
        private readonly SnapshotRunner $runner,
        private readonly LockFactory $lockFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nur anzeigen, welche Profile angefordert würden')
            ->addOption('retry-not-stored', null, InputOption::VALUE_NONE, 'Aufgegebene Sammelabrufe, die sich nicht speichern ließen, ohne neue Bestellung noch einmal einspielen');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = new \DateTimeImmutable();

        if ($input->getOption('dry-run')) {
            $due = $this->runner->findDue($now);

            foreach ($due as $profile) {
                $io->writeln(sprintf('  %d %s', $profile->getId(), $profile->getIdentifier()));
            }

            $io->success(sprintf('[Dry-Run] Würde %d Profile anfordern.', count($due)));

            return Command::SUCCESS;
        }

        $lock = $this->lockFactory->createLock('brightdata-sync', null);

        if (!$lock->acquire()) {
            $io->warning('Vorheriger Lauf noch aktiv, übersprungen.');

            return Command::SUCCESS;
        }

        $failed = false;

        try {
            if ($input->getOption('retry-not-stored')) {
                $io->writeln(sprintf('  %d Sammelabrufe wieder geöffnet', $this->runner->reopenNotStored()));
            }

            foreach ($this->runner->collect($now) as ['snapshot' => $snapshot, 'newItems' => $newItems]) {
                $failed = $this->report($io, $snapshot, sprintf('%d Datensätze, %d neue Beiträge', $snapshot->getRecords() ?? 0, $newItems)) || $failed;
            }

            foreach ($this->runner->request($this->runner->findDue($now), $now) as $snapshot) {
                $failed = $this->report($io, $snapshot, sprintf('%d Profile angefordert', count($snapshot->getProfileUrls()))) || $failed;
            }
        } finally {
            $lock->release();
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    private function report(SymfonyStyle $io, BrightDataSnapshot $snapshot, string $message): bool
    {
        $failed = in_array($snapshot->getStatus(), [BrightDataSnapshot::STATUS_FAILED, BrightDataSnapshot::STATUS_NOT_STORED], true);
        $io->writeln(sprintf(
            '  %s %s: %s',
            $snapshot->getNetwork(),
            $snapshot->getSnapshotId() ?? '-',
            $failed ? sprintf('<error>%s</error>', $snapshot->getError()) : $message,
        ));

        return $failed;
    }
}
