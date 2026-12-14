<?php declare(strict_types=1);

namespace App\Settings;

use App\Entity\Setting;
use App\Repository\SettingRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Settings an admin changes in the Web-UI (/settings) instead of the .env.
 * A setting that was never saved falls back to its default; the defaults for
 * the smart fetch bounds still come from SMART_FETCH_MIN_HOURS/_MAX_HOURS.
 */
class AppSettings
{
    public const SMART_FETCH_MIN_HOURS = 'smart_fetch_min_hours';
    public const SMART_FETCH_MAX_HOURS = 'smart_fetch_max_hours';
    public const SMART_FETCH_WINDOW_DAYS = 'smart_fetch_window_days';
    public const SCRAPECREATORS_PRICE_PER_1000 = 'scrapecreators_price_per_1000';

    public const DEFAULT_WINDOW_DAYS = 60;

    /** USD per 1,000 credits in the 25,000-credit package (47 $). */
    public const DEFAULT_PRICE_PER_1000 = 1.88;

    /** @var array<string, ?string>|null */
    private ?array $values = null;

    public function __construct(
        private readonly SettingRepository $settingRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly int $smartFetchMinHours = 3,
        private readonly int $smartFetchMaxHours = 72,
    ) {
    }

    public function getSmartFetchMinHours(): int
    {
        return max(1, $this->getInt(self::SMART_FETCH_MIN_HOURS) ?? $this->smartFetchMinHours);
    }

    public function getSmartFetchMaxHours(): int
    {
        return max($this->getSmartFetchMinHours(), $this->getInt(self::SMART_FETCH_MAX_HOURS) ?? $this->smartFetchMaxHours);
    }

    public function getSmartFetchWindowDays(): int
    {
        return max(1, $this->getInt(self::SMART_FETCH_WINDOW_DAYS) ?? self::DEFAULT_WINDOW_DAYS);
    }

    public function getScrapeCreatorsPricePer1000(): float
    {
        $value = $this->get(self::SCRAPECREATORS_PRICE_PER_1000);

        return $value !== null && is_numeric($value) ? max(0.0, (float) $value) : self::DEFAULT_PRICE_PER_1000;
    }

    /**
     * @param array<string, int|float|string|null> $values name => value; null resets to the default
     */
    public function save(array $values): void
    {
        $this->load();

        foreach ($values as $name => $value) {
            $setting = $this->settingRepository->find($name);
            $stringValue = $value === null ? null : (string) $value;

            if ($setting === null) {
                $setting = new Setting($name);
                $this->entityManager->persist($setting);
            }

            $setting->setValue($stringValue);
            $this->values[$name] = $stringValue;
        }

        $this->entityManager->flush();
    }

    private function getInt(string $name): ?int
    {
        $value = $this->get($name);

        return $value !== null && is_numeric($value) ? (int) $value : null;
    }

    private function get(string $name): ?string
    {
        $this->load();

        return $this->values[$name] ?? null;
    }

    private function load(): void
    {
        $this->values ??= $this->settingRepository->findAllAsMap();
    }
}
