<?php declare(strict_types=1);

namespace App\Tests\Unit\FeedFetcher;

use App\Entity\Profile as EntityProfile;
use App\FeedFetcher\FetchScheduler;
use App\Model\Profile;
use App\Repository\ItemRepository;
use App\Settings\AppSettings;
use PHPUnit\Framework\TestCase;

class FetchSchedulerTest extends TestCase
{
    private const NOW = '2026-12-14 12:00:00';

    public function testProfileWithoutOwnRhythmIsFetchedEveryRun(): void
    {
        $profile = $this->profile(1)->setLastFetchSuccessDateTime($this->ago('1 minute'));

        self::assertTrue($this->scheduler()->isDue($profile, $this->now()));
        self::assertNull($this->scheduler()->intervalMinutes($profile));
    }

    public function testFixedIntervalWaitsForTheLastAttempt(): void
    {
        $profile = fn (): Profile => $this->profile(1)->setFetchMode('interval')->setFetchIntervalHours(24);
        $scheduler = $this->scheduler();

        self::assertTrue($scheduler->isDue($profile(), $this->now()), 'never fetched');
        self::assertFalse($scheduler->isDue($profile()->setLastFetchSuccessDateTime($this->ago('20 hours')), $this->now()));
        self::assertTrue($scheduler->isDue($profile()->setLastFetchSuccessDateTime($this->ago('24 hours')), $this->now()));
        // A failure counts as an attempt, otherwise a broken profile is asked every run.
        self::assertFalse($scheduler->isDue(
            $profile()
                ->setLastFetchSuccessDateTime($this->ago('10 days'))
                ->setLastFetchFailureDateTime($this->ago('2 hours')),
            $this->now(),
        ));
    }

    public function testSlackKeepsTheProfileInItsCronSlot(): void
    {
        // Fetched a bit after yesterday's noon slot: still due at today's noon slot.
        $profile = $this->profile(1)->setFetchMode('interval')->setFetchIntervalHours(24)
            ->setLastFetchSuccessDateTime(new \DateTimeImmutable('2026-12-13 12:00:40'));

        self::assertTrue($this->scheduler()->isDue($profile, $this->now()));
    }

    public function testIntervalModeWithoutHoursFallsBackToEveryRun(): void
    {
        $profile = $this->profile(1)->setFetchMode('interval')->setLastFetchSuccessDateTime($this->ago('1 minute'));

        self::assertTrue($this->scheduler()->isDue($profile, $this->now()));
    }

    public function testSmartIntervalFollowsPostingFrequency(): void
    {
        $scheduler = $this->scheduler();

        self::assertSame(72 * 60, $scheduler->smartIntervalMinutes(0), 'quiet profile: maximum');
        self::assertSame(72 * 60, $scheduler->smartIntervalMinutes(8), 'about one post a week: maximum');
        self::assertSame(24 * 60, $scheduler->smartIntervalMinutes(60), 'one post a day: daily');
        self::assertSame(12 * 60, $scheduler->smartIntervalMinutes(120), 'two posts a day: twice a day');
        self::assertSame(3 * 60, $scheduler->smartIntervalMinutes(1000), 'very active: minimum');
    }

    public function testSmartBoundsAndWindowComeFromTheSettings(): void
    {
        $scheduler = new FetchScheduler($this->createStub(ItemRepository::class), $this->settings(30, 6, 48));

        self::assertSame(30, $scheduler->getWindowDays());
        self::assertSame(48 * 60, $scheduler->smartIntervalMinutes(0));
        self::assertSame(24 * 60, $scheduler->smartIntervalMinutes(30), 'one post a day over 30 days');
        self::assertSame(6 * 60, $scheduler->smartIntervalMinutes(500));
    }

    public function testFilterDueCountsRecentItemsOnlyForSmartProfiles(): void
    {
        $repository = $this->createMock(ItemRepository::class);
        $repository->expects(self::once())
            ->method('countByProfileIdsSince')
            ->with([2, 3], new \DateTimeImmutable('2026-10-15 12:00:00'))
            ->willReturn([2 => 120]); // profile 3 posted nothing

        $everyRun = $this->profile(1)->setLastFetchSuccessDateTime($this->ago('5 minutes'));
        $activeSmart = $this->profile(2)->setFetchMode('smart')->setLastFetchSuccessDateTime($this->ago('13 hours'));
        $quietSmart = $this->profile(3)->setFetchMode('smart')->setLastFetchSuccessDateTime($this->ago('13 hours'));

        $due = (new FetchScheduler($repository, $this->settings(60)))->filterDue([$everyRun, $activeSmart, $quietSmart], $this->now());

        self::assertSame([$everyRun, $activeSmart], $due);
    }

    public function testWorksWithTheEntityToo(): void
    {
        $profile = (new EntityProfile())->setFetchMode('interval')->setFetchIntervalHours(6)
            ->setLastFetchSuccessDateTime(new \DateTimeImmutable('2026-12-14 09:00:00'));

        self::assertEquals(new \DateTimeImmutable('2026-12-14 15:00:00'), $this->scheduler()->nextDue($profile));
        self::assertFalse($this->scheduler()->isDue($profile, $this->now()));
    }

    private function scheduler(): FetchScheduler
    {
        return new FetchScheduler($this->createStub(ItemRepository::class), $this->settings(60));
    }

    private function settings(int $windowDays, int $min = 3, int $max = 72): AppSettings
    {
        $settings = $this->createStub(AppSettings::class);
        $settings->method('getSmartFetchMinHours')->willReturn($min);
        $settings->method('getSmartFetchMaxHours')->willReturn($max);
        $settings->method('getSmartFetchWindowDays')->willReturn($windowDays);

        return $settings;
    }

    private function profile(int $id): Profile
    {
        return (new Profile())->setId($id)->setIdentifier('https://www.instagram.com/p' . $id)->setNetwork('instagram_profile');
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }

    private function ago(string $interval): \DateTimeImmutable
    {
        return $this->now()->modify('-' . $interval);
    }
}
