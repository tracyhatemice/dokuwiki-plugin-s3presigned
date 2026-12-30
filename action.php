<?php

/**
 * DokuWiki Plugin s3presigned (Action Component)
 *
 * Sets CloudFront signed cookies for pages using {{cf://...?cookies}} syntax.
 *
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 * @author  tracyhatemice
 */

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
use dokuwiki\Logger;
use dokuwiki\plugin\s3presigned\CloudFrontSigner;

if (!defined('DOKU_INC')) die();

class action_plugin_s3presigned extends ActionPlugin
{
    public function register(EventHandler $controller)
    {
        $controller->register_hook('ACTION_HEADERS_SEND', 'BEFORE', $this, 'handleCookies');
    }

    /**
     * Set CloudFront signed cookies before headers are flushed if the current
     * request is a readable `show` view of an existing, non-hidden page that
     * declares cf:// cookie entries in its metadata.
     */
    public function handleCookies(Event $event, $param)
    {
        global $ID, $ACT, $REV;
        if (headers_sent()) return;

        $act = is_string($ACT) || (is_array($ACT) && $ACT !== []) ? act_clean($ACT) : '';
        if (!$this->shouldSendCookies((string)$ID, $act, $REV)) return;

        $cookieEntries = p_get_metadata($ID, 'plugin_s3presigned_cf_cookies');
        if (empty($cookieEntries) || !is_array($cookieEntries)) return;

        $this->sendCookiesForEntries($cookieEntries);
    }

    /**
     * Decide whether the current page request is eligible to receive CloudFront signed cookies.
     */
    protected function shouldSendCookies(string $id, string $act, $rev): bool
    {
        if ($act !== 'show' || !empty($rev) || $id === '') {
            return false;
        }
        if (!page_exists($id) || isHiddenPage($id)) {
            return false;
        }
        return auth_quickaclcheck($id) >= AUTH_READ;
    }

    /**
     * Send CloudFront cookies for each unique (domain, path) entry in page metadata.
     *
     * Separated from handleCookies() so the emission path can be tested: that
     * method's headers_sent() guard is unreachable-past in a test process.
     */
    protected function sendCookiesForEntries(array $cookieEntries)
    {
        $helper = $this->loadHelper('s3presigned');
        if (!$helper) return;

        // Deduplicate by exact (domain, path) while counting distinct paths per domain
        $uniqueEntries = [];
        $pathsPerDomain = [];
        foreach ($cookieEntries as $entry) {
            if (!is_array($entry) || empty($entry['domain']) || !isset($entry['path'])) {
                continue;
            }
            $domain = (string)$entry['domain'];
            $path = (string)$entry['path'];
            $domainKey = strtolower($domain);
            $normPath = ltrim($path, '/');
            $entryKey = $domainKey . "\0" . $normPath;
            if (!isset($uniqueEntries[$entryKey])) {
                $uniqueEntries[$entryKey] = ['domain' => $domain, 'path' => $path, 'normPath' => $normPath];
                $pathsPerDomain[$domainKey] = ($pathsPerDomain[$domainKey] ?? 0) + 1;
            }
        }

        $configuredCookiePath = (string)$this->getConf('cf_cookie_path');
        $defaultRootPath = ($configuredCookiePath === '' || $configuredCookiePath === '/');

        foreach ($uniqueEntries as $entry) {
            $opts = [];
            $domainKey = strtolower($entry['domain']);
            if ($defaultRootPath && ($pathsPerDomain[$domainKey] ?? 0) > 1) {
                $scopedPath = self::deriveCookiePath($entry['normPath']);
                if ($scopedPath !== null) {
                    $opts['cookie_path'] = $scopedPath;
                }
            }

            try {
                $helper->sendCloudFrontCookies($entry['domain'], $entry['path'], $opts);
            } catch (\Throwable $e) {
                // A misconfigured key or invalid cookie option must not break page rendering,
                // and one entry's failure must not suppress the remaining entries' cookies.
                Logger::error('s3presigned: failed to send CloudFront cookies: ' . $e->getMessage());
                continue;
            }
        }
    }

    /**
     * Derive a directory cookie path prefix (e.g. 'videos/*' -> '/videos/', 'docs/a.pdf' -> '/docs/').
     */
    protected static function deriveCookiePath(string $normalizedPath): ?string
    {
        $slashPos = strrpos($normalizedPath, '/');
        if ($slashPos === false) {
            return null;
        }
        $dir = trim(substr($normalizedPath, 0, $slashPos), '/');
        if ($dir === '' || str_contains($dir, '*') || str_contains($dir, '?')) {
            return null;
        }
        return '/' . CloudFrontSigner::encodePath($dir) . '/';
    }
}
