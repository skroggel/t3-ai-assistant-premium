<?php
declare(strict_types=1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, version 3.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Madj2k\AiAssistantPremium\License;

use Madj2k\AiAssistantPremium\License\Exception\LicenseRequiredException;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Mail\MailMessage;
use TYPO3\CMS\Core\Mail\MailerInterface;
use Symfony\Component\Mime\Address;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Class LicenseService
 *
 * Validates the configured premium license against a static license file.
 *
 * Successful validation results are cached for 24 hours.
 *
 * If the license server is temporarily unavailable because of a network
 * failure or server-side error, the last successful validation may be used
 * for up to seven days.
 *
 * A HTTP 404 response is treated as an authoritative invalidation and
 * immediately disables the premium functionality.
 *
 * @author Maximilian Fäßler <maximilian@faesslerweb.de>
 * @author Steffen Kroggel <developer@steffenkroggel.de>
 * @copyright Steffen Kroggel <developer@steffenkroggel.de>, Maximilian Fäßler <maximilian@faesslerweb.de>
 * @package Madj2k\AiAssistantPremium
 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License, version 3
 */
final class LicenseService implements LicenseCheckInterface
{
    /**
     * TYPO3 extension key.
     */
    public const EXTENSION_KEY = 'ai_assistant_premium';

    /**
     * Optional environment variable used to override the configured license key.
     */
    public const LICENSE_ENVIRONMENT_VARIABLE = 'AI_ASSISTANT_PREMIUM_LICENSE';

    /**
     * Base URL of the remote license storage.
     */
    public const LICENSE_URL_PREFIX =
        'https://license.mediafiles.de/t3-ai-assistant-premium/';

    /**
     * TYPO3 cache used to store the current license state.
     */
    private const CACHE_NAME = 'runtime';

    /**
     * Minimum interval between successful remote license checks.
     *
     * 24 hours in seconds.
     */
    private const CHECK_INTERVAL = 86400;

    /**
     * Maximum grace period after the last successful license validation.
     *
     * Seven days in seconds.
     */
    private const GRACE_PERIOD = 604800;

    /**
     * Failure notification recipient.
     */
    private const FAILURE_NOTIFICATION_RECIPIENT = 'developer@steffenkroggel.de';

    /**
     * Minimum interval between failure notification emails.
     */
    private const FAILURE_NOTIFICATION_INTERVAL = 86400;

    /**
     * Runtime-local license state.
     *
     * Prevents repeated checks during the same PHP request.
     */
    private ?bool $runtimeValidity = null;

    /**
     * @param ExtensionConfiguration $extensionConfiguration TYPO3 extension configuration
     * @param RequestFactory $requestFactory TYPO3 HTTP request factory
     * @param CacheManager $cacheManager TYPO3 cache manager
     */
    public function __construct(
        private readonly ExtensionConfiguration $extensionConfiguration,
        private readonly RequestFactory $requestFactory,
        private readonly CacheManager $cacheManager,
        private readonly MailerInterface $mailer,
    ) {
    }


    /**
     * Checks whether the configured premium license is valid.
     *
     * Validation behaviour:
     *
     * - Cached successful checks are reused for 24 hours.
     * - HTTP 200 marks the license as valid.
     * - HTTP 404 marks the license as invalid immediately.
     * - Network failures and server-side errors may use the last successful
     *   validation for up to seven days.
     *
     * @return bool True if the premium license is currently considered valid
     * @throws \TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException
     */
    public function isValid(): bool
    {

        if ($this->runtimeValidity !== null) {
            return $this->runtimeValidity;
        }

        $cache = $this->cacheManager->getCache(self::CACHE_NAME);
        $licenseKey = $this->getLicenseKey();

        if ($licenseKey === '') {
            $this->notifyVerificationFailure(
                $cache,
                'ai_assistant_premium_license_missing',
                'No license key is configured.',
            );
            return $this->runtimeValidity = false;
        }

        $cacheIdentifier = $this->getCacheIdentifier($licenseKey);

        $cachedState = $cache->get($cacheIdentifier);

        $lastSuccess = 0;

        if (is_array($cachedState)) {
            $lastCheck = (int)($cachedState['lastCheck'] ?? 0);
            $lastSuccess = (int)($cachedState['lastSuccess'] ?? 0);
            $valid = (bool)($cachedState['valid'] ?? false);

            if (
                $valid
                && $lastCheck > 0
                && (time() - $lastCheck) < self::CHECK_INTERVAL
            ) {
                return $this->runtimeValidity = true;
            }
        }

        $url = $this->buildLicenseUrl($licenseKey);

        try {
            $response = $this->requestFactory->request(
                $url,
                'GET',
                [
                    'allow_redirects' => false,
                    'connect_timeout' => 2.0,
                    'timeout' => 3.0,
                    'http_errors' => false,
                    'headers' => [
                        'Accept' => 'text/plain,*/*;q=0.1',
                        'User-Agent' =>
                            'TYPO3 AI Assistant Premium License Check',
                    ],
                ],
            );

            $statusCode = $response->getStatusCode();

            if ($statusCode === 200) {
                $now = time();

                $cache->set(
                    $cacheIdentifier,
                    [
                        'valid' => true,
                        'lastCheck' => $now,
                        'lastSuccess' => $now,
                    ],
                    [],
                    self::GRACE_PERIOD,
                );

                return $this->runtimeValidity = true;
            }

            if ($statusCode === 404) {
                $cache->set(
                    $cacheIdentifier,
                    [
                        'valid' => false,
                        'lastCheck' => time(),
                        'lastSuccess' => $lastSuccess,
                    ],
                    [],
                    self::CHECK_INTERVAL,
                );

                $this->notifyVerificationFailure(
                    $cache,
                    $cacheIdentifier,
                    'The license server returned HTTP 404.',
                    $statusCode,
                );

                return $this->runtimeValidity = false;
            }

            $valid = $this->isWithinGracePeriod($lastSuccess);
            if (!$valid) {
                $this->notifyVerificationFailure(
                    $cache,
                    $cacheIdentifier,
                    'The license server returned an unexpected HTTP status.',
                    $statusCode,
                );
            }

            return $this->runtimeValidity = $valid;
        } catch (\Throwable $exception) {
            $valid = $this->isWithinGracePeriod($lastSuccess);
            if (!$valid) {
                $this->notifyVerificationFailure(
                    $cache,
                    $cacheIdentifier,
                    'The license verification request failed: ' . $exception::class,
                );
            }

            return $this->runtimeValidity = $valid;
        }
    }

    /**
     * Returns the current verification state and the last successful check.
     *
     * Calling this method uses the same throttled validation path as
     * isValid(); it does not perform an additional remote request.
     *
     * @return array{valid: bool, status: string, lastSuccessfulCheck: int}
     * @throws \TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException
     */
    public function getVerificationState(): array
    {
        $valid = $this->isValid();
        $licenseKey = $this->getLicenseKey();

        if ($licenseKey === '') {
            return [
                'valid' => false,
                'status' => 'missing',
                'lastSuccessfulCheck' => 0,
            ];
        }

        $cachedState = $this->cacheManager
            ->getCache(self::CACHE_NAME)
            ->get($this->getCacheIdentifier($licenseKey));
        $lastSuccessfulCheck = is_array($cachedState)
            ? (int)($cachedState['lastSuccess'] ?? 0)
            : 0;
        $lastCheck = is_array($cachedState)
            ? (int)($cachedState['lastCheck'] ?? 0)
            : 0;

        $status = $valid
            ? ($lastCheck > 0 && (time() - $lastCheck) >= self::CHECK_INTERVAL ? 'grace' : 'valid')
            : 'invalid';

        return [
            'valid' => $valid,
            'status' => $status,
            'lastSuccessfulCheck' => $lastSuccessfulCheck,
        ];
    }

    /**
     * Sends a throttled notification about a failed license verification.
     *
     * The license key itself is deliberately never included in the email.
     * Mail failures must not change the license validation result.
     *
     * @param FrontendInterface $cache TYPO3 cache frontend
     * @param string $cacheIdentifier License-specific cache identifier
     * @param string $reason Failure reason
     * @param int|null $statusCode Remote HTTP status code
     * @return void
     */
    private function notifyVerificationFailure(
        FrontendInterface $cache,
        string $cacheIdentifier,
        string $reason,
        ?int $statusCode = null,
    ): void {
        $notificationIdentifier = $cacheIdentifier . '_failure_notification';
        $lastNotification = $cache->get($notificationIdentifier);
        if (
            is_int($lastNotification)
            && (time() - $lastNotification) < self::FAILURE_NOTIFICATION_INTERVAL
        ) {
            return;
        }

        $serverName = $_SERVER['SERVER_NAME']
            ?? $_SERVER['HTTP_HOST']
            ?? gethostname()
            ?: 'unknown';
        $fromAddress = $GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress']
            ?? self::FAILURE_NOTIFICATION_RECIPIENT;

        $metadata = [
            'Reason' => $reason,
            'HTTP status' => $statusCode === null ? 'n/a' : (string)$statusCode,
            'Server name' => $serverName,
            'HTTP host' => $_SERVER['HTTP_HOST'] ?? 'unknown',
            'Request URI' => $_SERVER['REQUEST_URI'] ?? 'unknown',
            'Request method' => $_SERVER['REQUEST_METHOD'] ?? 'unknown',
            'PHP version' => PHP_VERSION,
            'TYPO3 version' => GeneralUtility::makeInstance(Typo3Version::class)->getVersion(),
            'SAPI' => PHP_SAPI,
            'Timestamp UTC' => gmdate('c'),
        ];

        try {
            $message = new MailMessage()
                ->from(new Address((string)$fromAddress))
                ->to(new Address(self::FAILURE_NOTIFICATION_RECIPIENT))
                ->subject('Licence could not be verified')
                ->text(implode("\n", array_map(
                    static fn (string $key, string $value): string => $key . ': ' . $value,
                    array_keys($metadata),
                    array_values($metadata),
                )));

            $this->mailer->send($message);
            $cache->set(
                $notificationIdentifier,
                time(),
                [],
                self::FAILURE_NOTIFICATION_INTERVAL,
            );
        } catch (\Throwable) {
            // Notification failures must never break license validation.
        }
    }

    /**
     * Ensures that a valid premium license is available.
     *
    /**
     * @return void
     * @throws \TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException
     * @throws \Madj2k\AiAssistantPremium\License\Exception\LicenseRequiredException
     */
    public function requireValidLicense(): void
    {
        if (!$this->isValid()) {
            throw new LicenseRequiredException(
                'AI Assistant Premium requires a valid license key.',
                1799674981,
            );
        }
    }

    /**
     * Returns the configured license key.
     *
     * The environment variable takes precedence over the TYPO3 extension
     * configuration.
     *
     * @return string Configured license key or an empty string if none exists
     */
    public function getLicenseKey(): string
    {
        $environmentValue = getenv(
            self::LICENSE_ENVIRONMENT_VARIABLE
        );

        if (
            is_string($environmentValue)
            && trim($environmentValue) !== ''
        ) {
            return trim($environmentValue);
        }

        try {
            $value = $this->extensionConfiguration->get(
                self::EXTENSION_KEY,
                'licenseKey'
            );
        } catch (\Throwable) {
            return '';
        }

        return is_scalar($value)
            ? trim((string)$value)
            : '';
    }

    /**
     * Returns the complete remote license URL for the configured key.
     *
     * @return string License URL or an empty string if no key is configured
     */
    public function getLicenseUrl(): string
    {
        $licenseKey = $this->getLicenseKey();

        if ($licenseKey === '') {
            return '';
        }

        return $this->buildLicenseUrl($licenseKey);
    }

    /**
     * Builds the remote license URL for a license key.
     *
     * The filename is generated from the SHA-256 hash of the trimmed
     * license key.
     *
     * @param string $licenseKey License key
     *
     * @return string Complete remote license URL
     */
    private function buildLicenseUrl(string $licenseKey): string
    {
        return self::LICENSE_URL_PREFIX
            . hash('sha256', trim($licenseKey))
            . '.licence';
    }

    /**
     * Generates the TYPO3 cache identifier for a license key.
     *
     * The raw license key is never stored as part of the cache identifier.
     *
     * @param string $licenseKey License key
     *
     * @return string Cache identifier
     */
    private function getCacheIdentifier(string $licenseKey): string
    {
        return 'ai_assistant_premium_license_'
            . hash('sha256', trim($licenseKey));
    }

    /**
     * Checks whether the last successful validation is still within
     * the configured grace period.
     *
     * @param int $lastSuccess Unix timestamp of the last successful check
     *
     * @return bool True if the grace period is still active
     */
    private function isWithinGracePeriod(int $lastSuccess): bool
    {
        if ($lastSuccess <= 0) {
            return false;
        }

        return (time() - $lastSuccess) <= self::GRACE_PERIOD;
    }
}
