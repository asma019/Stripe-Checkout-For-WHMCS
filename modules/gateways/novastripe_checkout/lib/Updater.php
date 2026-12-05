<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Release checker and one-click updater backed by GitHub Releases.
 *
 * The check is a cached, read-only HTTPS request, so it is cheap enough to
 * surface a notice anywhere in the admin area. Applying an update overwrites
 * live payment code, so it is deliberately gated:
 *
 *   - it is off until an administrator enables it,
 *   - it only runs from an authenticated admin POST carrying the WHMCS token,
 *   - the archive must come from this project's own GitHub repository,
 *   - the archive must contain the files this module is made of,
 *   - archive entries are path-checked before anything is written,
 *   - the current files are backed up first and restored if anything fails.
 *
 * @see https://docs.github.com/rest/releases/releases
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

class Updater
{
    const REPOSITORY = 'asma019/Stripe-Checkout-For-WHMCS';
    const RELEASES_URL = 'https://api.github.com/repos/' . self::REPOSITORY . '/releases?per_page=10';
    const RELEASES_PAGE = 'https://github.com/' . self::REPOSITORY . '/releases';

    /**
     * Hosts an update archive may be served from. GitHub redirects release
     * downloads to its CDN, so those hosts are listed too, and the final
     * effective URL is checked against this list after the transfer.
     */
    const ALLOWED_HOSTS = [
        'api.github.com',
        'github.com',
        'codeload.github.com',
        'objects.githubusercontent.com',
        'release-assets.githubusercontent.com',
    ];

    /** Files that must exist in an archive for it to be this module. */
    const REQUIRED_ENTRIES = [
        'modules/gateways/novastripe_checkout.php',
        'modules/gateways/callback/novastripe_checkout.php',
        'modules/gateways/novastripe_checkout/pay.php',
        'modules/gateways/novastripe_checkout/return.php',
        'modules/gateways/novastripe_checkout/lib/Autoloader.php',
        'modules/addons/novastripe_checkout_admin/novastripe_checkout_admin.php',
    ];

    /** Directories an update is allowed to write into, relative to WHMCS root. */
    const MANAGED_PATHS = [
        'modules/gateways/novastripe_checkout.php',
        'modules/gateways/callback/novastripe_checkout.php',
        'modules/gateways/novastripe_checkout',
        'modules/addons/novastripe_checkout_admin',
    ];

    const MAX_ARCHIVE_BYTES = 20971520;

    /**
     * Current state of the installed version against the latest release.
     *
     * @param Config $config
     * @param bool   $force Ignore the cache and ask GitHub now
     * @return array{
     *     current:string, latest:string, available:bool, notes:string,
     *     published:string, url:string, download:string, digest:string,
     *     checked:int, error:string, releases:array, enabled:bool
     * }
     */
    public static function status(Config $config, $force = false)
    {
        $state = self::emptyState($config);

        if (!$config->updateCheckEnabled()) {
            $state['error'] = 'Update checks are disabled in the gateway settings.';

            return $state;
        }

        $cached = Meta::getJson(Meta::UPDATE_CACHE);
        $fresh = is_array($cached)
            && isset($cached['checked'])
            && (time() - (int) $cached['checked']) < $config->updateCheckHours() * 3600;

        if (!$force && $fresh) {
            return self::decorate($config, $cached);
        }

        try {
            $releases = self::fetchReleases();
        } catch (\Throwable $e) {
            ModuleLog::write($config, ModuleLog::WARNING, 'update.check_failed', 'Could not check for updates: ' . $e->getMessage());

            if (is_array($cached)) {
                // A failed refresh should not hide a known result.
                $stale = self::decorate($config, $cached);
                $stale['error'] = 'Last check failed: ' . $e->getMessage();

                return $stale;
            }

            $state['error'] = $e->getMessage();

            return $state;
        }

        $payload = [
            'checked' => time(),
            'releases' => $releases,
        ];
        Meta::setJson(Meta::UPDATE_CACHE, $payload);

        $decorated = self::decorate($config, $payload);
        if ($decorated['available']) {
            ModuleLog::write(
                $config,
                ModuleLog::INFO,
                'update.available',
                sprintf('Version %s is available (running %s).', $decorated['latest'], $decorated['current'])
            );
        }

        return $decorated;
    }

    /**
     * Release state from the cache only.
     *
     * Used wherever a page is being rendered: the gateway settings page and
     * the dashboard widget must not block on GitHub, even for a few seconds,
     * and never on a cold cache. The cron refreshes the cache, and the
     * Updates tab can still ask GitHub directly.
     *
     * @param Config $config
     * @return array{available:bool,latest:string,current:string,url:string}
     */
    public static function cachedNotice(Config $config)
    {
        $current = self::normalise(Config::VERSION);
        $blank = ['available' => false, 'latest' => '', 'current' => $current, 'url' => self::RELEASES_PAGE];

        try {
            if (!$config->updateCheckEnabled()) {
                return $blank;
            }

            $cached = Meta::getJson(Meta::UPDATE_CACHE);
            if (!is_array($cached) || empty($cached['releases'])) {
                return $blank;
            }

            $state = self::decorate($config, $cached);

            return [
                'available' => $state['available'],
                'latest' => $state['latest'],
                'current' => $state['current'],
                'url' => $state['url'] !== '' ? $state['url'] : self::RELEASES_PAGE,
            ];
        } catch (\Throwable $e) {
            return $blank;
        }
    }

    /**
     * Release state, refreshing from GitHub when the cache has expired.
     *
     * @param Config $config
     * @return array{available:bool,latest:string,current:string,url:string}
     */
    public static function notice(Config $config)
    {
        $status = self::status($config, false);

        return [
            'available' => $status['available'],
            'latest' => $status['latest'],
            'current' => $status['current'],
            'url' => $status['url'] !== '' ? $status['url'] : self::RELEASES_PAGE,
        ];
    }

    /**
     * Download and install a release.
     *
     * @param Config $config
     * @param string $version Version the administrator confirmed
     * @return array{ok:bool,message:string,steps:string[]}
     */
    public static function apply(Config $config, $version)
    {
        $steps = [];

        try {
            if (!$config->allowOneClickUpdate()) {
                throw new \RuntimeException('One-click updates are disabled in the gateway settings.');
            }
            if (!class_exists('\\ZipArchive')) {
                throw new \RuntimeException('The PHP zip extension is required to install an update.');
            }

            $status = self::status($config, true);
            if ($status['error'] !== '' && $status['latest'] === '') {
                throw new \RuntimeException($status['error']);
            }
            if (!$status['available']) {
                throw new \RuntimeException('No newer release is available.');
            }
            if (self::normalise($version) !== self::normalise($status['latest'])) {
                throw new \RuntimeException(sprintf(
                    'Confirmed version %s does not match the available release %s. Re-check and try again.',
                    $version,
                    $status['latest']
                ));
            }
            if ($status['download'] === '') {
                throw new \RuntimeException('The release has no downloadable archive.');
            }

            $root = self::whmcsRoot();
            self::assertWritable($root);
            $steps[] = 'Verified the module directories are writable.';

            $archive = self::download($status['download']);
            $steps[] = sprintf('Downloaded %s (%s KB).', basename($status['download']), number_format(filesize($archive) / 1024, 1));

            try {
                $steps[] = self::verifyDigest($archive, (string) $status['digest']);

                $prefix = self::validateArchive($archive);
                $steps[] = 'Validated the archive contents.';

                $backup = self::backup($root);
                $steps[] = 'Backed up the current files to ' . self::relative($root, $backup) . '.';

                try {
                    $written = self::extract($archive, $prefix, $root);
                    $steps[] = sprintf('Installed %d file(s).', $written);
                } catch (\Throwable $e) {
                    self::restore($backup, $root);
                    $steps[] = 'Installation failed, the previous files were restored.';

                    throw $e;
                }
            } finally {
                @unlink($archive);
            }

            $pruned = self::pruneBackups($root);
            if ($pruned > 0) {
                $steps[] = sprintf('Removed %d older backup(s).', $pruned);
            }

            PaymentStore::flushSchemaCache();
            $repaired = PaymentStore::ensureSchema();
            if ($repaired) {
                $steps[] = 'Database updated: ' . implode('; ', $repaired) . '.';
            }

            Meta::set(Meta::INSTALLED_VERSION, self::normalise($status['latest']));
            Meta::setJson(Meta::UPDATE_CACHE, ['checked' => 0, 'releases' => []]);

            $message = sprintf('Updated to version %s.', $status['latest']);
            ModuleLog::write($config, ModuleLog::INFO, 'update.applied', $message, ['steps' => $steps]);
            if (function_exists('logActivity')) {
                logActivity('NovaStripe Checkout updated to version ' . $status['latest'] . '.');
            }

            return ['ok' => true, 'message' => $message, 'steps' => $steps];
        } catch (\Throwable $e) {
            ModuleLog::write($config, ModuleLog::ERROR, 'update.failed', 'Update failed: ' . $e->getMessage(), ['steps' => $steps]);

            return ['ok' => false, 'message' => $e->getMessage(), 'steps' => $steps];
        }
    }

    /**
     * @return array<int,array{version:string,name:string,notes:string,published:string,url:string,download:string,prerelease:bool}>
     * @throws \RuntimeException
     */
    private static function fetchReleases()
    {
        $body = self::request(self::RELEASES_URL);
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('GitHub returned an unreadable release list.');
        }

        $releases = [];
        foreach ($decoded as $release) {
            if (!is_array($release) || !empty($release['draft'])) {
                continue;
            }

            $version = self::normalise((string) ($release['tag_name'] ?? ''));
            if ($version === '') {
                continue;
            }

            // A release may carry several archives. Prefer one named after
            // the module over a generic "modules.zip", and keep the checksum
            // GitHub publishes alongside it.
            $candidates = [];
            foreach ((array) ($release['assets'] ?? []) as $asset) {
                if (!is_array($asset) || ($asset['state'] ?? '') !== 'uploaded') {
                    continue;
                }
                $url = (string) ($asset['browser_download_url'] ?? '');
                $name = strtolower((string) ($asset['name'] ?? ''));
                if ($url === '' || substr($name, -4) !== '.zip' || !self::hostAllowed($url)) {
                    continue;
                }
                $candidates[] = [
                    'rank' => strpos($name, 'novastripe') !== false ? 0 : 1,
                    'name' => $name,
                    'url' => $url,
                    'digest' => (string) ($asset['digest'] ?? ''),
                ];
            }
            usort($candidates, static function (array $a, array $b) {
                return $a['rank'] <=> $b['rank'] ?: strcmp($a['name'], $b['name']);
            });

            $download = $candidates ? $candidates[0]['url'] : '';
            $digest = $candidates ? $candidates[0]['digest'] : '';
            if ($download === '' && !empty($release['zipball_url']) && self::hostAllowed((string) $release['zipball_url'])) {
                // GitHub's generated source archive has no published checksum.
                $download = (string) $release['zipball_url'];
                $digest = '';
            }

            $releases[] = [
                'version' => $version,
                // The display name is rendered in the admin area, so it is
                // kept to the version rather than whatever the release is called.
                'name' => 'Version ' . $version,
                'notes' => (string) ($release['body'] ?? ''),
                'published' => (string) ($release['published_at'] ?? ''),
                'url' => (string) ($release['html_url'] ?? self::RELEASES_PAGE),
                'download' => $download,
                'digest' => $digest,
                'prerelease' => !empty($release['prerelease']),
            ];
        }

        if (!$releases) {
            throw new \RuntimeException('No published releases were found.');
        }

        return $releases;
    }

    /**
     * Work out the newest usable release from a cached payload.
     *
     * @param Config $config
     * @param array  $payload
     * @return array
     */
    private static function decorate(Config $config, array $payload)
    {
        $state = self::emptyState($config);
        $state['checked'] = (int) ($payload['checked'] ?? 0);
        $releases = is_array($payload['releases'] ?? null) ? $payload['releases'] : [];

        $catalogue = [];
        foreach ($releases as $release) {
            if (!is_array($release) || empty($release['version'])) {
                continue;
            }
            if (!empty($release['prerelease']) && !$config->includePrereleases()) {
                continue;
            }
            $catalogue[] = $release;
        }

        usort($catalogue, static function ($a, $b) {
            return version_compare((string) $b['version'], (string) $a['version']);
        });
        $state['releases'] = $catalogue;

        if (!$catalogue) {
            return $state;
        }

        $latest = $catalogue[0];
        $state['latest'] = (string) $latest['version'];
        $state['notes'] = (string) $latest['notes'];
        $state['published'] = (string) $latest['published'];
        $state['url'] = (string) $latest['url'];
        $state['download'] = (string) $latest['download'];
        $state['digest'] = (string) ($latest['digest'] ?? '');
        $state['available'] = version_compare($state['latest'], $state['current'], '>');

        return $state;
    }

    /**
     * @param Config $config
     * @return array
     */
    private static function emptyState(Config $config)
    {
        return [
            'current' => self::normalise(Config::VERSION),
            'latest' => '',
            'available' => false,
            'notes' => '',
            'published' => '',
            'url' => self::RELEASES_PAGE,
            'download' => '',
            'digest' => '',
            'checked' => 0,
            'error' => '',
            'releases' => [],
            'enabled' => $config->allowOneClickUpdate(),
        ];
    }

    /**
     * Reduce a release tag to a version number.
     *
     * The result is compared with version_compare and rendered into admin
     * HTML, so anything that is not a plain version is rejected rather than
     * passed through. A tag is attacker-influenced only if this repository is
     * compromised, but a release name is not a reason to trust a string.
     *
     * @param string $version
     * @return string Empty when the tag is not a version number
     */
    private static function normalise($version)
    {
        $version = ltrim(trim((string) $version), 'vV');

        return preg_match('/^\d+(?:\.\d+){0,3}(?:-[A-Za-z0-9.]{1,20})?$/', $version) ? $version : '';
    }

    /**
     * @param string $url
     * @return bool
     */
    private static function hostAllowed($url)
    {
        $parts = parse_url((string) $url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return false;
        }

        return in_array(strtolower($parts['host']), self::ALLOWED_HOSTS, true);
    }

    /**
     * @param string $url
     * @return string Response body
     * @throws \RuntimeException
     */
    private static function request($url)
    {
        if (!self::hostAllowed($url)) {
            throw new \RuntimeException('Refused to contact an unexpected host.');
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The PHP cURL extension is required.');
        }

        $curl = curl_init();
        if ($curl === false) {
            throw new \RuntimeException('Unable to start the request.');
        }

        curl_setopt_array($curl, self::transferOptions($url) + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
        ]);

        $body = curl_exec($curl);
        $error = curl_error($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $effective = (string) curl_getinfo($curl, CURLINFO_EFFECTIVE_URL);
        unset($curl);

        if ($body === false) {
            throw new \RuntimeException('Request failed: ' . ($error ?: 'no response'));
        }
        if (!self::hostAllowed($effective)) {
            throw new \RuntimeException('The request was redirected to an unexpected host.');
        }
        if ($code === 403) {
            throw new \RuntimeException('GitHub rate limit reached. Try again later.');
        }
        if ($code < 200 || $code >= 300) {
            throw new \RuntimeException('GitHub returned HTTP ' . $code . '.');
        }

        return (string) $body;
    }

    /**
     * @param string $url
     * @return string Path to the downloaded file
     * @throws \RuntimeException
     */
    private static function download($url)
    {
        if (!self::hostAllowed($url)) {
            throw new \RuntimeException('Refused to download from an unexpected host.');
        }

        $path = tempnam(sys_get_temp_dir(), 'nsc-update-');
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary file.');
        }

        $handle = fopen($path, 'wb');
        if ($handle === false) {
            @unlink($path);

            throw new \RuntimeException('Could not open a temporary file for writing.');
        }

        $curl = curl_init();
        if ($curl === false) {
            fclose($handle);
            @unlink($path);

            throw new \RuntimeException('Unable to start the download.');
        }

        curl_setopt_array($curl, self::transferOptions($url) + [
            CURLOPT_FILE => $handle,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static function ($resource, $downloadSize, $downloaded) {
                // Abort rather than fill the disk if the archive is implausible.
                return ($downloaded > self::MAX_ARCHIVE_BYTES || $downloadSize > self::MAX_ARCHIVE_BYTES) ? 1 : 0;
            },
        ]);

        $ok = curl_exec($curl);
        $error = curl_error($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $effective = (string) curl_getinfo($curl, CURLINFO_EFFECTIVE_URL);
        unset($curl);
        fclose($handle);

        if ($ok === false || $code < 200 || $code >= 300) {
            @unlink($path);

            throw new \RuntimeException('Download failed: ' . ($error ?: 'HTTP ' . $code));
        }
        if (!self::hostAllowed($effective)) {
            @unlink($path);

            throw new \RuntimeException('The download was redirected to an unexpected host.');
        }
        if (filesize($path) <= 0) {
            @unlink($path);

            throw new \RuntimeException('The downloaded archive was empty.');
        }

        return $path;
    }

    /**
     * Compare the download against the checksum GitHub publishes for the
     * asset. A release without one is still installable, because the transfer
     * was authenticated by TLS to GitHub, but the step says so plainly.
     *
     * @param string $archive
     * @param string $digest Format "sha256:<hex>"
     * @return string Step description
     * @throws \RuntimeException on a mismatch
     */
    private static function verifyDigest($archive, $digest)
    {
        if ($digest === '' || strpos($digest, ':') === false) {
            return 'Archive checksum not published by GitHub; relied on the verified HTTPS transfer.';
        }

        [$algorithm, $expected] = explode(':', $digest, 2);
        $algorithm = strtolower(trim($algorithm));
        $expected = strtolower(trim($expected));

        if (!in_array($algorithm, ['sha256', 'sha512'], true) || !preg_match('/^[a-f0-9]{64,128}$/', $expected)) {
            return 'Archive checksum was in an unrecognised format and was not used.';
        }

        $actual = hash_file($algorithm, $archive);
        if ($actual === false) {
            throw new \RuntimeException('Could not checksum the downloaded archive.');
        }
        if (!hash_equals($expected, strtolower($actual))) {
            throw new \RuntimeException('The downloaded archive failed its ' . $algorithm . ' checksum.');
        }

        return 'Verified the archive ' . $algorithm . ' checksum.';
    }

    /**
     * @param string $url
     * @return array cURL options shared by both transfers
     */
    private static function transferOptions($url)
    {
        return [
            CURLOPT_URL => $url,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_USERAGENT => 'WHMCS-NovaStripeCheckout/' . Config::VERSION . ' (+https://mehedims.com)',
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'X-GitHub-Api-Version: 2022-11-28',
            ],
        ];
    }

    /**
     * Confirm the archive really is this module and find the prefix its files
     * sit under, which differs between a release asset and a GitHub zipball.
     *
     * @param string $archive
     * @return string
     * @throws \RuntimeException
     */
    private static function validateArchive($archive)
    {
        $zip = new \ZipArchive();
        if ($zip->open($archive) !== true) {
            throw new \RuntimeException('The downloaded file is not a readable zip archive.');
        }

        try {
            $anchor = 'modules/gateways/novastripe_checkout.php';
            $prefix = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (self::isCruft($name)) {
                    continue;
                }
                if (substr($name, -strlen($anchor)) === $anchor) {
                    $prefix = substr($name, 0, strlen($name) - strlen($anchor));
                    break;
                }
            }
            if ($prefix === null) {
                throw new \RuntimeException('The archive does not contain NovaStripe Checkout.');
            }
            if ($prefix !== '' && !preg_match('#^[A-Za-z0-9._-]+/$#', $prefix)) {
                throw new \RuntimeException('The archive has an unexpected directory layout.');
            }

            foreach (self::REQUIRED_ENTRIES as $entry) {
                if ($zip->locateName($prefix . $entry) === false) {
                    throw new \RuntimeException('The archive is incomplete: ' . $entry . ' is missing.');
                }
            }

            return $prefix;
        } finally {
            $zip->close();
        }
    }

    /**
     * @param string $archive
     * @param string $prefix
     * @param string $root
     * @return int Files written
     * @throws \RuntimeException
     */
    private static function extract($archive, $prefix, $root)
    {
        $zip = new \ZipArchive();
        if ($zip->open($archive) !== true) {
            throw new \RuntimeException('The archive could not be reopened.');
        }

        $written = 0;

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (self::isCruft($name)) {
                    continue;
                }
                if ($prefix !== '' && strpos($name, $prefix) !== 0) {
                    continue;
                }

                $relative = $prefix === '' ? $name : substr($name, strlen($prefix));
                if ($relative === '' || substr($relative, -1) === '/') {
                    continue;
                }
                if (!self::isManaged($relative)) {
                    // Only the module's own files are ever replaced; anything
                    // else in the archive, such as the README, is ignored.
                    continue;
                }

                $target = $root . '/' . $relative;
                if (!self::withinRoot($root, $target)) {
                    throw new \RuntimeException('The archive tried to write outside the module directories.');
                }

                $directory = dirname($target);
                if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                    throw new \RuntimeException('Could not create ' . self::relative($root, $directory) . '.');
                }

                $contents = $zip->getFromIndex($i);
                if ($contents === false) {
                    throw new \RuntimeException('Could not read ' . $relative . ' from the archive.');
                }
                if (file_put_contents($target, $contents) === false) {
                    throw new \RuntimeException('Could not write ' . self::relative($root, $target) . '.');
                }

                $written++;
            }
        } finally {
            $zip->close();
        }

        if ($written === 0) {
            throw new \RuntimeException('The archive contained no installable files.');
        }

        return $written;
    }

    /**
     * Archives built with the macOS Finder carry a parallel __MACOSX tree of
     * AppleDouble files. They are never installable, and skipping them also
     * removes any chance of one being mistaken for a real module file.
     *
     * @param string $name Archive entry name
     * @return bool
     */
    private static function isCruft($name)
    {
        $name = str_replace('\\', '/', (string) $name);
        if (strpos($name, '__MACOSX/') === 0 || strpos($name, '/__MACOSX/') !== false) {
            return true;
        }

        $basename = basename($name);

        return strpos($basename, '._') === 0 || $basename === '.DS_Store';
    }

    /**
     * @param string $relative
     * @return bool Whether the path belongs to this module
     */
    private static function isManaged($relative)
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if (strpos($relative, '..') !== false) {
            return false;
        }

        foreach (self::MANAGED_PATHS as $managed) {
            if ($relative === $managed || strpos($relative, $managed . '/') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $root
     * @param string $path
     * @return bool
     */
    private static function withinRoot($root, $path)
    {
        $normalisedRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $normalisedPath = str_replace('\\', '/', $path);

        return strpos($normalisedPath, $normalisedRoot) === 0 && strpos($normalisedPath, '..') === false;
    }

    /**
     * @param string $root
     * @throws \RuntimeException
     */
    private static function assertWritable($root)
    {
        $targets = [
            $root . '/modules/gateways',
            $root . '/modules/gateways/callback',
            $root . '/modules/gateways/novastripe_checkout',
            $root . '/modules/addons/novastripe_checkout_admin',
        ];

        $blocked = [];
        foreach ($targets as $target) {
            if (!is_dir($target) || !is_writable($target)) {
                $blocked[] = self::relative($root, $target);
            }
        }
        if ($blocked) {
            throw new \RuntimeException('These directories are not writable: ' . implode(', ', $blocked) . '.');
        }
    }

    /**
     * @param string $root
     * @return string Backup directory
     * @throws \RuntimeException
     */
    private static function backup($root)
    {
        $backup = $root . '/modules/addons/novastripe_checkout_admin/backups/' . gmdate('Ymd-His');
        if (!mkdir($backup, 0755, true) && !is_dir($backup)) {
            throw new \RuntimeException('Could not create a backup directory.');
        }

        // Keep the backups directory private even if it sits under a web root.
        $guard = dirname($backup) . '/.htaccess';
        if (!is_file($guard)) {
            @file_put_contents($guard, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        if (!is_file(dirname($backup) . '/index.php')) {
            @file_put_contents(dirname($backup) . '/index.php', "<?php\nhttp_response_code(403);\n");
        }

        foreach (self::MANAGED_PATHS as $managed) {
            $source = $root . '/' . $managed;
            if (!file_exists($source)) {
                continue;
            }
            if (strpos($managed, 'novastripe_checkout_admin') !== false) {
                // Do not copy the backups directory into itself.
                self::copyPath($source, $backup . '/' . $managed, ['backups']);
                continue;
            }
            self::copyPath($source, $backup . '/' . $managed, []);
        }

        return $backup;
    }

    /**
     * Keep only the newest few backups, so repeated updates cannot fill the
     * disk. Only directories directly inside the module's own backups folder
     * whose names are exactly a backup timestamp are ever considered.
     *
     * @param string $root
     * @param int    $keep
     * @return int Backups removed
     */
    private static function pruneBackups($root, $keep = 3)
    {
        $directory = $root . '/modules/addons/novastripe_checkout_admin/backups';
        if (!is_dir($directory)) {
            return 0;
        }

        $backups = [];
        foreach (scandir($directory) ?: [] as $entry) {
            if (preg_match('/^\d{8}-\d{6}$/', $entry) && is_dir($directory . '/' . $entry)) {
                $backups[] = $entry;
            }
        }
        rsort($backups);

        $removed = 0;
        foreach (array_slice($backups, max(1, (int) $keep)) as $old) {
            if (self::deleteBackup($directory, $old)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Delete one backup directory.
     *
     * Deliberately narrow: the parent must be the module's own backups folder,
     * the name must be exactly a backup timestamp, and symlinks are removed
     * rather than followed, so this cannot be pointed at anything else.
     *
     * @param string $parent
     * @param string $name
     * @return bool
     */
    private static function deleteBackup($parent, $name)
    {
        if (!preg_match('/^\d{8}-\d{6}$/', $name)) {
            return false;
        }
        if (substr($parent, -strlen('/novastripe_checkout_admin/backups')) !== '/novastripe_checkout_admin/backups') {
            return false;
        }

        return self::removeTree($parent . '/' . $name);
    }

    /**
     * @param string $path
     * @return bool
     */
    private static function removeTree($path)
    {
        if (is_link($path) || is_file($path)) {
            return @unlink($path);
        }
        if (!is_dir($path)) {
            return false;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }

        return @rmdir($path);
    }

    /**
     * @param string $backup
     * @param string $root
     */
    private static function restore($backup, $root)
    {
        foreach (self::MANAGED_PATHS as $managed) {
            $source = $backup . '/' . $managed;
            if (file_exists($source)) {
                self::copyPath($source, $root . '/' . $managed, []);
            }
        }
    }

    /**
     * @param string   $source
     * @param string   $destination
     * @param string[] $skip Directory names to leave out
     * @throws \RuntimeException
     */
    private static function copyPath($source, $destination, array $skip)
    {
        if (is_file($source)) {
            $directory = dirname($destination);
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new \RuntimeException('Could not create ' . $directory . '.');
            }
            if (!copy($source, $destination)) {
                throw new \RuntimeException('Could not copy ' . $source . '.');
            }

            return;
        }
        if (!is_dir($source)) {
            return;
        }
        if (!is_dir($destination) && !mkdir($destination, 0755, true) && !is_dir($destination)) {
            throw new \RuntimeException('Could not create ' . $destination . '.');
        }

        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $skip, true)) {
                continue;
            }
            self::copyPath($source . '/' . $entry, $destination . '/' . $entry, $skip);
        }
    }

    /** @return string WHMCS installation root */
    private static function whmcsRoot()
    {
        // lib -> novastripe_checkout -> gateways -> modules -> root
        return dirname(__DIR__, 4);
    }

    /**
     * @param string $root
     * @param string $path
     * @return string
     */
    private static function relative($root, $path)
    {
        $prefix = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $normalised = str_replace('\\', '/', $path);

        return strpos($normalised, $prefix) === 0 ? substr($normalised, strlen($prefix)) : $normalised;
    }
}
