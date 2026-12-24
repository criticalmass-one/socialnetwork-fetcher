<?php declare(strict_types=1);

namespace App\BrightData;

interface BrightDataInterface
{
    public const NETWORK_INSTAGRAM = 'instagram_profile';
    public const NETWORK_FACEBOOK = 'facebook_page';
    public const NETWORK_THREADS = 'threads_profile';
    public const NETWORK_TIKTOK = 'tiktok';
    public const NETWORKS = [self::NETWORK_INSTAGRAM, self::NETWORK_FACEBOOK, self::NETWORK_THREADS, self::NETWORK_TIKTOK];

    /**
     * Starts one collection for many profiles and returns its snapshot id. The
     * collection runs at Bright Data for minutes; poll it with isReady().
     *
     * @param list<array{url: string, since: \DateTimeInterface, until: \DateTimeInterface, exclude?: list<string>}> $inputs exclude: post ids not to return (and not to bill)
     *
     * @throws InvalidInputException when one address was rejected and nothing was ordered
     * @throws BrightDataException
     */
    public function trigger(string $network, array $inputs): string;

    /**
     * False while the collection is still running.
     *
     * @throws BrightDataSnapshotFailedException when it will never become ready
     * @throws BrightDataException               when the state could not be read
     */
    public function isReady(string $snapshotId): bool;

    /**
     * @return list<array<string, mixed>> posts and error rows; null while the file is still being built
     *
     * @throws BrightDataException
     */
    public function download(string $snapshotId): ?array;
}
