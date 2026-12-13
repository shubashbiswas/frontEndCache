<?php

/**
 * @file FrontEndCachePlugin.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class FrontEndCachePlugin
 */

namespace APP\plugins\generic\frontEndCache;

use APP\core\Application;
use APP\core\Request;
use APP\facades\Repo;
use APP\issue\Issue;
use APP\journal\Journal;
use APP\notification\Notification;
use APP\notification\NotificationManager;
use APP\observers\events\UsageEvent;
use APP\plugins\generic\frontEndCache\classes\SettingsForm;
use APP\publication\Publication;
use APP\section\Section;
use APP\submission\Submission;
use APP\template\TemplateManager;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use PKP\announcement\Announcement;
use PKP\config\Config;
use PKP\core\Core;
use PKP\core\JSONMessage;
use PKP\core\PKPComponentRouter;
use PKP\core\PKPPageRouter;
use PKP\db\DAORegistry;
use PKP\facades\Locale;
use PKP\file\FileManager;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\linkAction\request\RemoteActionConfirmationModal;
use PKP\navigationMenu\NavigationMenu;
use PKP\navigationMenu\NavigationMenuItem;
use PKP\navigationMenu\NavigationMenuItemDAO;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\plugins\PluginRegistry;
use PKP\security\Role;
use PKP\security\Validation;
use PKP\submission\PKPSubmission;
use SplFileObject;
use Throwable;

class FrontEndCachePlugin extends GenericPlugin
{
    /** A value to invalidate the cache if its structure gets changed in the future */
    private const STRUCTURE_VERSION = 3;
    private const COUNTER_DUPLICATED_CLICK_THRESHOLD = 10;
    private const GZIP_HEADER = "\x1f\x8b";
    private const MENU_SLOT_START_PREFIX = '<!--fec:menu:';
    private const MENU_SLOT_END_PREFIX = '<!--/fec:menu:';
    private const MENU_SLOT_TAG_SUFFIX = '-->';
    /** Navigation menu item types whose output varies by authenticated user */
    private const USER_DEPENDENT_MENU_TYPES = [
        NavigationMenuItem::NMI_TYPE_USER_LOGIN,
        NavigationMenuItem::NMI_TYPE_USER_REGISTER,
        NavigationMenuItem::NMI_TYPE_USER_LOGOUT,
        NavigationMenuItem::NMI_TYPE_USER_PROFILE,
        NavigationMenuItem::NMI_TYPE_USER_DASHBOARD,
        NavigationMenuItem::NMI_TYPE_ADMINISTRATION,
        'NMI_TYPE_MY_SUBSCRIPTIONS',
    ];
    /** Query parameters ignored for cacheability and cache key generation */
    private const TRACKING_PARAMS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
        'fbclid', 'gclid', 'msclkid', 'ref',
    ];
    /** Built-in dynamic/authenticated pages skipped before checking custom page DAOs */
    private const NON_CUSTOM_PAGES = [
        'admin', 'authorDashboard', 'dashboard', 'decision', 'dois', 'gateway',
        'install', 'invitation', 'libraryFiles', 'login', 'management', 'manager',
        'notification', 'oai', 'orcid', 'payment', 'payments', 'reviewer',
        'search', 'stats', 'submission', 'submissions', 'user', 'workflow',
    ];
    /** Whether to send cache headers to the client */
    private bool $useCacheHeader = true;
    /** Whether to use GZIP compression */
    private bool $useCompression = true;
    /** Whether to trigger statistics when serving cached content */
    private bool $useStatistics = true;
    /** Whether to cache CSS files */
    private bool $cacheCss = true;
    /** Whether to automatically cache Navigation Menu & Static Pages custom pages */
    private bool $cacheCustomPages = true;
    /** Whether to serve and populate cache for logged-in users using personalized user slots */
    private bool $cacheLoggedInUsers = true;
    /** Time to live of the cache in seconds */
    private int $timeToLiveInSeconds = 3600;
    /** @var string[] List of cacheable pages */
    private array $cacheablePages = [
        'about', 'announcement', 'help', 'index', 'information', 'sitemap', 'catalog',
        // OJS
        'article', 'issue',
        // OPS
        'preprint', 'preprints'
    ];
    /**
     * @var string[] List of non-cacheable pages/operations */
    private array $nonCacheableOperations = [
        'catalog/fullSize', 'catalog/thumbnail', 'catalog/download',
        // OJS
        'article/download',
        'issue/download',
        // OPS
        'preprint/download',
        'preprints/fullSize', 'preprints/thumbnail'
    ];
    /** Cached filename */
    private ?string $cacheFilename = null;
    /** Keeps track if statistics were generated for the current request */
    private bool $wasStatisticsTriggered = false;

    /**
     * @copydoc Plugin::register
     *
     * @param null|int $mainContextId
     */
    public function register($category, $path, $mainContextId = null): bool
    {
        $success = parent::register($category, $path, $mainContextId);
        if (!$success || !$this->getEnabled()) {
            return $success;
        }

        $this->useCacheHeader = (bool) $this->getSetting($this->getCurrentContextId(), 'useCacheHeader');
        $this->useCompression = function_exists('gzencode') && (bool) $this->getSetting($this->getCurrentContextId(), 'useCompression');
        $this->useStatistics = (bool) $this->getSetting($this->getCurrentContextId(), 'useStatistics');
        $this->cacheCss = (bool) $this->getSetting($this->getCurrentContextId(), 'cacheCss');
        $cacheCustomPagesSetting = $this->getSetting($this->getCurrentContextId(), 'cacheCustomPages');
        $this->cacheCustomPages = $cacheCustomPagesSetting === null ? true : (bool) $cacheCustomPagesSetting;
        $cacheLoggedInUsersSetting = $this->getSetting($this->getCurrentContextId(), 'cacheLoggedInUsers');
        $this->cacheLoggedInUsers = $cacheLoggedInUsersSetting === null ? true : (bool) $cacheLoggedInUsersSetting;
        $this->timeToLiveInSeconds = (int) $this->getSetting($this->getCurrentContextId(), 'timeToLiveInSeconds');
        $this->cacheablePages = (array) json_decode($this->getSetting($this->getCurrentContextId(), 'cacheablePages')) ?: [];
        $this->nonCacheableOperations = (array) json_decode($this->getSetting($this->getCurrentContextId(), 'nonCacheableOperations')) ?: [];
        $this->installDispatcherHook();
        return $success;
    }


    /**
     * Setups the main plugin hooks including auto-invalidation on content events
     */
    private function installDispatcherHook(): void
    {
        Hook::add('Dispatcher::dispatch', function (string $hookName, array $args){
            /** @var Request $request */
            [$request] = $args;
            try {
                if (!$this->isCacheable($request)) {
                    return false;
                }

                if ($this->trySendCache($request)) {
                    exit;
                }

                $this->cacheContent($request);
                return false;
            } catch (Throwable $e) {
                error_log("Unexpected failure at cache plugin\n" . $e);
                return false;
            }
        });

        // Auto-purge cache when publications, issues, announcements, or context settings change
        Hook::add('Publication::publish', function (string $hookName, array $args): bool {
            $submission = $args[2] ?? null;
            $this->purgeCache($submission instanceof Submission ? (int) $submission->getData('contextId') : null);
            return false;
        });
        Hook::add('Publication::unpublish', function (string $hookName, array $args): bool {
            $submission = $args[2] ?? null;
            $this->purgeCache($submission instanceof Submission ? (int) $submission->getData('contextId') : null);
            return false;
        });
        Hook::add('Publication::edit', function (string $hookName, array $args): bool {
            $newPublication = $args[0] ?? null;
            $oldPublication = $args[1] ?? null;
            $isPublished = ($newPublication && (int) $newPublication->getData('status') === Submission::STATUS_PUBLISHED)
                || ($oldPublication && (int) $oldPublication->getData('status') === Submission::STATUS_PUBLISHED);
            if ($isPublished && $newPublication) {
                $submission = Repo::submission()->get((int) $newPublication->getData('submissionId'));
                $this->purgeCache($submission ? (int) $submission->getData('contextId') : null);
            }
            return false;
        });
        Hook::add('Issue::edit', function (string $hookName, array $args): bool {
            $newIssue = $args[0] ?? null;
            $this->purgeCache($newIssue instanceof Issue ? (int) $newIssue->getJournalId() : null);
            return false;
        });
        Hook::add('Announcement::add', function (string $hookName, array $args): bool {
            $announcement = $args[0] ?? null;
            if ($announcement instanceof Announcement) {
                $assocId = $announcement->getAttribute('assocId');
                $this->purgeCache(is_numeric($assocId) ? (int) $assocId : Application::SITE_CONTEXT_ID);
            } else {
                $this->purgeCache();
            }
            return false;
        });
        Hook::add('Context::edit', function (string $hookName, array $args): bool {
            $newContext = $args[0] ?? null;
            if ($newContext && method_exists($newContext, 'getId')) {
                $this->purgeCache((int) $newContext->getId());
                $this->purgeCache(Application::SITE_CONTEXT_ID);
            } else {
                $this->purgeCache();
            }
            return false;
        });
        Hook::add('Site::edit', function (): bool {
            $this->purgeCache(Application::SITE_CONTEXT_ID);
            return false;
        });
        Hook::add('pkpnavigationmenuitemsform::execute', function (string $hookName, array $args): bool {
            $form = $args[0] ?? null;
            $contextId = ($form && method_exists($form, 'getContextId')) ? $form->getContextId() : null;
            $this->purgeCache($contextId ?? Application::SITE_CONTEXT_ID);
            return false;
        });
        Hook::add('navigationmenuform::execute', function (string $hookName, array $args): bool {
            $form = $args[0] ?? null;
            $contextId = ($form && property_exists($form, '_contextId')) ? $form->_contextId : null;
            $this->purgeCache($contextId ?? Application::SITE_CONTEXT_ID);
            return false;
        });
        Hook::add('staticpageform::execute', function (string $hookName, array $args): bool {
            $form = $args[0] ?? null;
            $contextId = ($form && property_exists($form, 'contextId')) ? $form->contextId : null;
            $this->purgeCache(is_numeric($contextId) ? (int) $contextId : Application::SITE_CONTEXT_ID);
            return false;
        });
    }

    /**
     * Purges cached files for all contexts or a specific context ID
     */
    public function purgeCache(?int $contextId = null): void
    {
        $contextIds = [];
        if ($contextId !== null) {
            $contextIds[] = $contextId;
        } else {
            $contextIds[] = null;
            try {
                foreach (Application::getContextDAO()->getAll(false)->toIterator() as $context) {
                    $contextIds[] = $context->getId();
                }
            } catch (Throwable $e) {
                // Fallback if DB context DAO unavailable
            }
        }

        foreach ($contextIds as $cId) {
            $basePath = Core::getBaseDir() . '/cache/frontEndCache' . ($cId ? "/{$cId}" : '');
            if (is_dir($basePath) && ($files = glob("{$basePath}/*.php")) !== false) {
                foreach ($files as $file) {
                    @unlink($file);
                }
            }
        }
    }

    /**
     * Determine whether or not the request is cacheable.
     */
    private function isCacheable(Request $request): bool
    {
        if (
            defined('SESSION_DISABLE_INIT')
            || !Config::getVar('general', 'installed')
            || !empty($_POST)
            || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)
        ) {
            return false;
        }

        $isLoggedIn = Validation::isLoggedIn();
        if ($isLoggedIn && !$this->cacheLoggedInUsers) {
            return false;
        }

        // Allow explicitly bypassing cache via query param
        if (isset($_GET['nocache']) || isset($_GET['bypassCache'])) {
            return false;
        }

        $router = $request->getRouter();
        if ($router instanceof PKPComponentRouter) {
            return $this->cacheCss && str_contains($request->getRequestPath(), \COMPONENT_ROUTER_PATHINFO_MARKER . '/page/page/css');
        }
        if (!$router instanceof PKPPageRouter) {
            return false;
        }

        // Filter out analytics/tracking parameters so marketing links are still cached
        $getParams = $_GET;
        foreach (self::TRACKING_PARAMS as $param) {
            unset($getParams[$param]);
        }

        if (!empty($getParams)) {
            return false;
        }

        $context = $request->getContext();
        // Disabled or login-restricted contexts must never share public cache
        if ($context && (!$context->getEnabled() || $context->getData('restrictSiteAccess'))) {
            return false;
        }

        $page = $request->getRequestedPage() ?: 'index';
        $operation = $request->getRequestedOp();

        if (!in_array($page, $this->cacheablePages, true) && !$this->isCustomPage($request, $page, $operation)) {
            return false;
        }

        // Skip caching binary files/downloads
        if (in_array("{$page}/{$operation}", $this->nonCacheableOperations, true)) {
            return false;
        }

        if ($context) {
            if (class_exists(Journal::class)) {
                $publishingMode = (int) $context->getData('publishingMode');
                if ($publishingMode === Journal::PUBLISHING_MODE_NONE && in_array($page, ['article', 'issue'], true)) {
                    return false;
                }
                // Subscription journals render per-user access badges on issue/article/index pages
                if ($isLoggedIn && $publishingMode === Journal::PUBLISHING_MODE_SUBSCRIPTION && in_array($page, ['article', 'issue', 'index'], true)) {
                    return false;
                }
            }

            // Galley views require login when restrictArticleAccess is enabled
            if ($context->getData('restrictArticleAccess') && $operation === 'view' && in_array($page, ['article', 'issue'], true)) {
                $args = $request->getRequestedArgs();
                if ($page === 'issue' && count($args) >= 2) {
                    return false;
                }
                if ($page === 'article' && count($args) >= 2 && !(count($args) === 3 && $args[1] === 'version')) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Check whether the requested path corresponds to a custom Navigation Menu item or Static Page
     */
    private function isCustomPage(Request $request, string $page, string $operation): bool
    {
        if (!$this->cacheCustomPages || in_array($page, self::NON_CUSTOM_PAGES, true)) {
            return false;
        }

        $path = $page;
        if ($operation !== 'index') {
            $path .= "/{$operation}";
        }
        if ($args = $request->getRequestedArgs()) {
            $path .= '/' . implode('/', $args);
        }

        $contextId = $request->getContext()?->getId() ?? Application::SITE_CONTEXT_ID;

        /** @var NavigationMenuItemDAO $navigationMenuItemDao */
        $navigationMenuItemDao = DAORegistry::getDAO('NavigationMenuItemDAO');
        if ($navigationMenuItemDao->getByPath($contextId, $path)) {
            return true;
        }

        $daos = DAORegistry::getDAOs();
        $staticPagesDao = $daos['StaticPagesDAO'] ?? null;
        if ($staticPagesDao && method_exists($staticPagesDao, 'getByPath') && $staticPagesDao->getByPath($contextId, $path)) {
            return true;
        }

        return false;
    }

    /**
     * @copydoc PKPRouter::getCacheFilename()
     */
    private function getCacheFilename(Request $request): string
    {
        if (isset($this->cacheFilename)) {
            return $this->cacheFilename;
        }

        $context = $request->getContext();
        $fileManager = new FileManager();
        $basePath = Core::getBaseDir() . '/cache/frontEndCache' . ($context ? "/{$context->getId()}" : '');
        if (!$fileManager->fileExists($basePath)) {
            $fileManager->mkdir($basePath);
        }

        $userVars = $request->getUserVars();
        foreach (self::TRACKING_PARAMS as $param) {
            unset($userVars[$param]);
        }

        $requestPath = $request->getRequestPath() ?: ($_SERVER['PATH_INFO'] ?? 'index');
        $id = md5($requestPath . http_build_query($userVars) . Locale::getLocale() . $this->getCacheKeySuffix($request));
        return $this->cacheFilename = "{$basePath}/{$id}.php";
    }

    /**
     * Returns a cache key suffix only for pages whose body varies by authentication or role
     */
    private function getCacheKeySuffix(Request $request): string
    {
        $router = $request->getRouter();
        if (!$router instanceof PKPPageRouter) {
            return '';
        }

        $page = $request->getRequestedPage() ?: 'index';
        $operation = $request->getRequestedOp();
        if ($page !== 'about' || $operation !== 'submissions' || !Validation::isLoggedIn()) {
            return '';
        }

        $user = $request->getUser();
        $context = $request->getContext();
        $isEditorial = $user && (
            $user->hasRole([Role::ROLE_ID_SITE_ADMIN], Application::SITE_CONTEXT_ID)
            || ($context && $user->hasRole([Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR], $context->getId()))
        );

        return $isEditorial ? ':submissions-editor' : ':submissions-auth';
    }

    /**
     * Retrieves the cache
     *
     * @return ?array{time: int, headers: string[], content: string, hash: int, counted: bool, version: int}
     */
    public function getCache(string $filename, bool $validateExpiration = false): ?array
    {
        try {
            if (!file_exists($filename)) {
                return null;
            }

            if ($validateExpiration && filemtime($filename) + $this->timeToLiveInSeconds <= time()) {
                return null;
            }

            $cache = include $filename;
            if (($cache['version'] ?? null) !== static::STRUCTURE_VERSION) {
                return null;
            }

            return $cache;
        } catch (Throwable $e) {
            error_log("Failure while including the cache file\n" . $e);
            return null;
        }
    }

    /**
     * Validate the client cache
     *
     * @param array{time: int, headers: string[], content: string, hash: int, etag?: string, counted: bool, version: int} $cache
     */
    private function validateClientCache(Request $request, array $cache, DateTimeInterface $cacheDate, bool $triggerStatistics = true): bool
    {
        $isLoggedIn = Validation::isLoggedIn();
        $isCss = $request->getRouter() instanceof PKPComponentRouter;
        if (!$this->useCacheHeader) {
            if ($isLoggedIn && !$isCss && !headers_sent()) {
                header('cache-control: private, no-store');
            }
            return false;
        }

        $etag = (string) ($cache['etag'] ?? $cache['hash']);
        if ($isLoggedIn && !$isCss) {
            if (!headers_sent()) {
                header('cache-control: private, no-cache, must-revalidate');
                header("etag: {$etag}");
            }
        } else {
            $expiry = $cacheDate->getTimestamp() + $this->timeToLiveInSeconds;
            $timeToLiveInSeconds = max(0, $expiry - time());
            // According to the COUNTER specs, if the same URL receives N views under 30 seconds, then it be counted as a single view
            // In case the URL leads to an entry in the statistics, we setup the max-age to 30 seconds
            // Then, if the user visits the same URL, it won't trigger a new request, and the user will be able to benefit from a longer cache
            if ($cache['counted']) {
                $timeToLiveInSeconds = min(static::COUNTER_DUPLICATED_CLICK_THRESHOLD, $timeToLiveInSeconds);
            }

            if (!headers_sent()) {
                header("cache-control: public, max-age={$timeToLiveInSeconds}, must-revalidate");
                header("etag: {$etag}");
            }
        }

        $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), "\"' ");
        if ($ifNoneMatch === '' || $ifNoneMatch !== $etag) {
            return false;
        }

        if ($triggerStatistics) {
            $this->triggerStatistics($request, $cache);
        }

        if (!headers_sent()) {
            header('HTTP/1.1 304 Not Modified', true, 304);
        }
        return true;
    }

    /**
     * Attempts to send the cached data
     */
    private function trySendCache(Request $request): bool
    {
        $filename = $this->getCacheFilename($request);
        // Cache is stale, need to revalidate
        if (!($cache = $this->getCache($filename, true))) {
            return false;
        }

        $isLoggedIn = Validation::isLoggedIn();
        $needsHydration = ($isLoggedIn && !empty($cache['isHtml'])) || !empty($cache['requiresHydration']);
        $originalMtime = filemtime($filename) ?: time();
        $responseCache = $cache;

        if ($needsHydration) {
            $plainHtml = null;
            $hydrated = $this->hydrateCacheForRequest($request, $cache, $isLoggedIn, $plainHtml);
            if ($hydrated === null) {
                return false;
            }
            $responseCache = $hydrated;

            // Upgrade a logged-in-generated cache file on first guest hit so subsequent guests avoid decoding
            if (!$isLoggedIn && !empty($cache['requiresHydration']) && $plainHtml !== null) {
                $this->upgradeHydratedGuestCache($filename, $cache, $plainHtml, $originalMtime);
            }
        }

        // Server cache is valid and can be used, so we just need to trigger/emulate the statistics
        $this->triggerStatistics($request, $responseCache);
        // Here we use the modified date of the cached file as the cache might be very old (e.g. if it was regenerated a long time ago, but still has a valid content)
        $modifiedDate = DateTimeImmutable::createFromFormat('U', (string) $originalMtime) ?: new DateTimeImmutable();
        echo $this->sendHeaders($request, $responseCache, $modifiedDate, false, true) ? '' : $responseCache['content'];
        return true;
    }

    /**
     * Removes session-specific or dynamically regenerated headers before caching or sending
     *
     * @param string[] $headers
     * @return string[]
     */
    private function filterCacheableHeaders(array $headers, bool $stripCacheHeaders = false): array
    {
        $excludedPrefixes = [
            'set-cookie:',
            'content-length:',
            'content-encoding:',
            'vary:',
            'x-frontend-cache:',
            'connection:',
            'keep-alive:',
            'transfer-encoding:',
        ];
        if ($this->useCacheHeader || $stripCacheHeaders) {
            array_push($excludedPrefixes, 'cache-control:', 'pragma:', 'expires:', 'etag:');
        }

        return array_values(array_filter($headers, static function (string $header) use ($excludedPrefixes): bool {
            $lower = strtolower($header);
            foreach ($excludedPrefixes as $prefix) {
                if (str_starts_with($lower, $prefix)) {
                    return false;
                }
            }
            return true;
        }));
    }

    /**
     * Send the headers, returns true if the client has a valid cache
     *
     * @param ?array{time: int, headers: string[], content: string, hash: int, etag?: string, counted: bool, version: int} $cache
     * @param ?DateTimeInterface $cacheDate If not specified, the function will use the date when the cache was generated
     */
    private function sendHeaders(Request $request, array &$cache, ?DateTimeInterface $cacheDate = null, bool $triggerStatistics = true, bool $isCacheHit = true): bool
    {
        $isLoggedIn = Validation::isLoggedIn();
        $isCss = $request->getRouter() instanceof PKPComponentRouter;
        if (!headers_sent()) {
            foreach ($this->filterCacheableHeaders($cache['headers'], $isLoggedIn && !$isCss) as $header) {
                header($header);
            }
            if ($isLoggedIn && !$isCss) {
                $request->getSessionGuard()->sendCookies();
            }
            // Include Cookie so browsers/caches do not reuse logged-out HTML after login changes OJSSID
            header($isCss ? 'Vary: Accept-Encoding' : 'Vary: Accept-Encoding, Cookie');
            header('X-FrontEnd-Cache: ' . ($isCacheHit ? 'HIT' : 'MISS'));
        }

        // Sends caching headers and checks whether the client has a valid version locally
        if ($this->validateClientCache($request, $cache, $cacheDate ?? DateTimeImmutable::createFromFormat('U', (string) $cache['time']) ?: new DateTimeImmutable(), $triggerStatistics)) {
            return true;
        }

        // If the content is gzipped
        if (substr($cache['content'], 0, 2) === static::GZIP_HEADER) {
            // If the client doesn't accept gzip, then we've got to decode the content
            if (!$this->clientAcceptsGzip()) {
                $cache['content'] = gzdecode($cache['content']);
            } elseif (!headers_sent()) {
                header('content-encoding: gzip');
            }
        }

        if (!headers_sent()) {
            header('content-length: ' . strlen($cache['content']));
        }
        return false;
    }

    /**
     * Feed data for OJS 3.5 UsageEvent logging and legacy statistics hooks
     *
     * @param ?array{time: int, headers: string[], content: string, hash: int, counted: bool, version: int, usageEvent?: array<string, mixed>} $cache
     */
    private function triggerStatistics(Request $request, array $cache): void
    {
        if (!$this->useStatistics || !$cache['counted'] || $this->wasStatisticsTriggered) {
            return;
        }
        $this->wasStatisticsTriggered = true;

        if ($this->dispatchCachedUsageEvent($request, $cache['usageEvent'] ?? null)
            && !Hook::getHooks('UsageEventPlugin::getUsageEvent')) {
            return;
        }

        $templateManager = TemplateManager::getManager($request);
        $templateManager->assign('currentContext', $request->getContext());

        // OJS
        if (($issueId = $cache['issue'] ?? null) && class_exists(Issue::class)) {
            $templateManager->assign('issue', Repo::issue()->get($issueId));
        }

        // OMP
        if (($seriesId = $cache['series'] ?? null) && class_exists(Section::class)) {
            $templateManager->assign('series', Repo::section()->get($seriesId));
        }

        // Submission
        foreach (['article', 'publishedSubmission', 'preprint'] as $variable) {
            if ($id = $cache[$variable] ?? null) {
                $templateManager->assign($variable, Repo::submission()->get($id));
            }
        }

        $output = $template = '';
        Hook::call('TemplateManager::display', [$templateManager, &$template, &$output]);
    }

    /**
     * Reconstruct and dispatch OJS 3.5 UsageEvent so LogUsageEvent records cached hits
     *
     * @param ?array{assocType: int, contextId: int, submissionId: ?int, representationId: ?int, submissionFileId: ?int, issueId: ?int, issueGalleyId: ?int} $eventData
     */
    private function dispatchCachedUsageEvent(Request $request, ?array $eventData): bool
    {
        if (!$eventData || !class_exists(UsageEvent::class)) {
            return false;
        }

        try {
            $assocType = (int) ($eventData['assocType'] ?? 0);
            $context = $request->getContext() ?? app()->get('context')->get((int) ($eventData['contextId'] ?? 0));
            if (!$context || !$assocType) {
                return false;
            }

            $submission = !empty($eventData['submissionId']) ? Repo::submission()->get((int) $eventData['submissionId']) : null;
            $galley = !empty($eventData['representationId']) ? Repo::galley()->get((int) $eventData['representationId']) : null;
            $submissionFile = !empty($eventData['submissionFileId']) ? Repo::submissionFile()->get((int) $eventData['submissionFileId']) : null;
            $issue = (!empty($eventData['issueId']) && class_exists(Issue::class))
                ? Repo::issue()->get((int) $eventData['issueId'])
                : null;
            $issueGalley = (!empty($eventData['issueGalleyId']) && class_exists(Issue::class))
                ? DAORegistry::getDAO('IssueGalleyDAO')->getById((int) $eventData['issueGalleyId'], $issue?->getId())
                : null;

            if (!$this->hasRequiredUsageEventEntities($assocType, $submission, $galley, $submissionFile, $issue, $issueGalley)) {
                return false;
            }

            $usageEvent = ($issue !== null || $issueGalley !== null)
                ? new UsageEvent($assocType, $context, $submission, $galley, $submissionFile, $issue, $issueGalley)
                : new UsageEvent($assocType, $context, $submission, $galley, $submissionFile);

            event($usageEvent);
            return true;
        } catch (Throwable $e) {
            error_log("Failure while dispatching cached UsageEvent\n" . $e);
            return false;
        }
    }

    /**
     * Ensure entities required by UsageEvent::getCanonicalUrl() and LogUsageEvent still exist
     */
    private function hasRequiredUsageEventEntities(
        int $assocType,
        ?Submission $submission,
        mixed $galley,
        mixed $submissionFile,
        ?Issue $issue,
        mixed $issueGalley
    ): bool {
        return match ($assocType) {
            Application::ASSOC_TYPE_SUBMISSION => $submission !== null,
            Application::ASSOC_TYPE_SUBMISSION_FILE,
            Application::ASSOC_TYPE_SUBMISSION_FILE_COUNTER_OTHER => $submission !== null && $galley !== null && $submissionFile !== null,
            default => match (true) {
                defined(Application::class . '::ASSOC_TYPE_ISSUE') && $assocType === Application::ASSOC_TYPE_ISSUE => $issue !== null,
                defined(Application::class . '::ASSOC_TYPE_ISSUE_GALLEY') && $assocType === Application::ASSOC_TYPE_ISSUE_GALLEY => $issue !== null && $issueGalley !== null,
                default => $assocType === Application::getContextAssocType(),
            },
        };
    }

    /**
     * Cache the output in a local file
     */
    private function cacheContent(Request $request): void
    {
        $cache = [];
        $menuSlots = [];
        $seenMenuObjectIds = [];
        $isRenderingMenuSlot = false;

        // Capture OJS 3.5 UsageEvent payloads so cached hits can replay LogUsageEvent
        if (class_exists(UsageEvent::class)) {
            app('events')->listen(UsageEvent::class, function (UsageEvent $usageEvent) use (&$cache): void {
                $this->wasStatisticsTriggered = true;
                $cache['usageEvent'] = [
                    'assocType' => $usageEvent->assocType,
                    'contextId' => $usageEvent->context->getId(),
                    'submissionId' => $usageEvent->submission?->getId(),
                    'representationId' => $usageEvent->representation?->getId(),
                    'submissionFileId' => $usageEvent->submissionFile?->getId(),
                    'issueId' => property_exists($usageEvent, 'issue') ? $usageEvent->issue?->getId() : null,
                    'issueGalleyId' => property_exists($usageEvent, 'issueGalley') ? $usageEvent->issueGalley?->getId() : null,
                ];
            });
        }

        // Retrieve and store useful IDs from the template at the end of the processing
        Hook::add('UsageEventPlugin::getUsageEvent', function (string $hookName, array $args) use ($request, &$cache) {
            $templateManager = TemplateManager::getManager($request);
            $this->wasStatisticsTriggered = $this->wasStatisticsTriggered || (bool) ($args[1] ?? false);
            $variableClassMap = [
                // OJS
                'issue' => Issue::class,
                'article' => Submission::class,
                // OMP
                'series' => Section::class,
                'publishedSubmission' => Submission::class,
                // OPS
                'preprint' => Submission::class
            ];

            foreach ($variableClassMap as $variable => $className) {
                if (($object = $templateManager->getTemplateVars($variable)) && class_exists($className) && is_a($object, $className)) {
                    $cache += [$variable => $object->getId()];
                }
            }

            return false;
        }, Hook::SEQUENCE_LAST);

        // Wrap user-dependent navigation menus so cached HTML can be personalized per session
        Hook::add('TemplateManager::fetch', function (string $hookName, array $args) use (&$menuSlots, &$seenMenuObjectIds, &$isRenderingMenuSlot): bool {
            if ($isRenderingMenuSlot) {
                return false;
            }

            /** @var TemplateManager $templateMgr */
            $templateMgr = $args[0];
            $template = $args[1] ?? null;
            $cacheId = $args[2] ?? null;
            $compileId = $args[3] ?? null;
            $result = &$args[4];

            if (!is_string($template) || str_contains($template, 'dashboardMenuItem')) {
                return false;
            }

            $navigationMenu = $templateMgr->getTemplateVars('navigationMenu');
            if (!$navigationMenu instanceof NavigationMenu) {
                return false;
            }

            $objectId = spl_object_id($navigationMenu);
            if (isset($seenMenuObjectIds[$objectId])) {
                return false;
            }
            $seenMenuObjectIds[$objectId] = true;

            if (!$this->isUserDependentMenu($navigationMenu)) {
                return false;
            }

            $slotIndex = count($menuSlots);
            $menuSlots[$slotIndex] = [
                'area' => $navigationMenu->getAreaName(),
                'id' => (string) ($templateMgr->getTemplateVars('id') ?? ''),
                'ulClass' => (string) ($templateMgr->getTemplateVars('ulClass') ?? ''),
                'liClass' => (string) ($templateMgr->getTemplateVars('liClass') ?? ''),
                'template' => $template,
            ];

            $isRenderingMenuSlot = true;
            try {
                $rendered = $templateMgr->fetch($template, $cacheId, $compileId);
            } finally {
                $isRenderingMenuSlot = false;
            }

            $result = $this->wrapMenuSlot($slotIndex, (string) $rendered);
            return true;
        });

        ob_start(function (string $output, int $phase) use (&$cache, &$menuSlots): string {
            if (($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0 || ($phase & PHP_OUTPUT_HANDLER_FINAL) === 0) {
                return $this->stripMenuSlotMarkers($output);
            }
            $request = Application::get()->getRequest();
            $isLoggedIn = Validation::isLoggedIn();
            $statusCode = (int) http_response_code();
            $headers = headers_list();

            if ($isLoggedIn) {
                // Only cache verified 200 OK public pages when generated by a logged-in user
                if ($statusCode !== 200 || $this->hasLocationHeader($headers) || !$this->isSafePublicResponse($request)) {
                    return $this->stripMenuSlotMarkers($output);
                }
            } elseif (!in_array((int) ($statusCode / 100), [2, 3], true) || $this->hasLoginRedirect($headers)) {
                return $this->stripMenuSlotMarkers($output);
            }

            $isHtml = $this->isHtmlOutput($output, $headers);
            if ($isHtml && stripos($output, '<!doctype html') !== false) {
                $output = preg_replace_callback(
                    '/<img\s+([^>]*)>/i',
                    function (array $matches) {
                        $attrs = $matches[1];
                        // Skip if already has loading attribute
                        return preg_match('/\bloading\s*=/i', $attrs) ? $matches[0] : "<img loading=\"lazy\" {$attrs}>";
                    },
                    $output
                ) ?? $output;
            }

            $responseHtml = $isLoggedIn ? $this->stripMenuSlotMarkers($output) : $output;
            $cacheHtml = ($isLoggedIn && $isHtml)
                ? $this->sanitizeHtmlForSharedCache($request, $output, $menuSlots)
                : $output;

            $compressedCacheContent = $this->useCompression ? gzencode($cacheHtml) : $cacheHtml;
            $cacheToStore = $cache + [
                'time' => time(),
                'headers' => $this->filterCacheableHeaders($headers, true),
                'content' => $compressedCacheContent,
                'hash' => crc32($compressedCacheContent),
                'counted' => $this->wasStatisticsTriggered,
                'version' => static::STRUCTURE_VERSION,
                'isHtml' => $isHtml,
                'menuSlots' => $menuSlots,
                'requiresHydration' => $isLoggedIn && $isHtml,
            ];

            try {
                $filename = $this->getCacheFilename($request);
                $this->writeCacheFile($filename, $cacheToStore);
            } catch (Exception $e) {
                error_log("Failure when generating the cache\n" . $e);
            }

            if ($isLoggedIn) {
                $responseContent = ($this->useCompression && $this->clientAcceptsGzip())
                    ? gzencode($responseHtml)
                    : $responseHtml;
                $responsePayload = $cacheToStore;
                $responsePayload['content'] = $responseContent;
                $responsePayload['etag'] = $this->computeResponseEtag($responseHtml, $cacheToStore['hash'], true);
                return $this->sendHeaders($request, $responsePayload, null, false, false) ? '' : $responsePayload['content'];
            }

            // It's not needed to trigger the statistics at this point
            return $this->sendHeaders($request, $cacheToStore, null, false, false) ? '' : $cacheToStore['content'];
        });
    }

    /**
     * Check whether the client accepts gzip encoding
     */
    private function clientAcceptsGzip(): bool
    {
        return (bool) preg_match('/\bgzip\b/i', $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '');
    }

    /**
     * Check whether a navigation menu contains items that vary by user session/roles
     */
    private function isUserDependentMenu(NavigationMenu $navigationMenu): bool
    {
        if ($navigationMenu->getAreaName() === 'user') {
            return true;
        }

        return $this->menuAssignmentsHaveUserItems((array) ($navigationMenu->menuTree ?? []));
    }

    /**
     * Recursively check menu item assignments for user-dependent types or template variables
     */
    private function menuAssignmentsHaveUserItems(array $assignments): bool
    {
        foreach ($assignments as $assignment) {
            $item = method_exists($assignment, 'getMenuItem') ? $assignment->getMenuItem() : ($assignment->navigationMenuItem ?? null);
            if ($item) {
                if (in_array($item->getType(), self::USER_DEPENDENT_MENU_TYPES, true)) {
                    return true;
                }
                $title = (string) ($item->getLocalizedTitle() ?: $item->getTitleLocaleKey());
                if (str_contains($title, '{$loggedInUsername}') || str_contains($title, '{$unreadNotificationCount}') || str_contains($title, '{$currentUser')) {
                    return true;
                }
            }
            if (!empty($assignment->children) && $this->menuAssignmentsHaveUserItems((array) $assignment->children)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Wrap a rendered menu slot in internal HTML markers
     */
    private function wrapMenuSlot(int $slotIndex, string $html): string
    {
        return static::MENU_SLOT_START_PREFIX . $slotIndex . static::MENU_SLOT_TAG_SUFFIX
            . $html
            . static::MENU_SLOT_END_PREFIX . $slotIndex . static::MENU_SLOT_TAG_SUFFIX;
    }

    /**
     * Strip internal menu slot markers from HTML output
     */
    private function stripMenuSlotMarkers(string $html): string
    {
        if (!str_contains($html, static::MENU_SLOT_START_PREFIX)) {
            return $html;
        }
        return preg_replace('/<!--\/?fec:menu:\d+-->/', '', $html) ?? $html;
    }

    /**
     * Check whether response output is HTML
     *
     * @param string[] $headers
     */
    private function isHtmlOutput(string $output, array $headers): bool
    {
        foreach ($headers as $header) {
            if (stripos($header, 'content-type:') === 0) {
                return stripos($header, 'text/html') !== false;
            }
        }
        return stripos($output, '<!doctype html') !== false || stripos($output, '<html') !== false;
    }

    /**
     * Check whether response headers include a redirect Location header
     *
     * @param string[] $headers
     */
    private function hasLocationHeader(array $headers): bool
    {
        foreach ($headers as $header) {
            if (stripos($header, 'location:') === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check whether guest response headers redirect to the login page
     *
     * @param string[] $headers
     */
    private function hasLoginRedirect(array $headers): bool
    {
        foreach ($headers as $header) {
            if (stripos($header, 'location:') === 0 && preg_match('#/login\b#i', $header)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ensure a logged-in 200 OK page is genuinely public before writing to shared cache
     */
    private function isSafePublicResponse(Request $request): bool
    {
        $router = $request->getRouter();
        if (!$router instanceof PKPPageRouter) {
            return true;
        }

        $context = $request->getContext();
        if ($context && (!$context->getEnabled() || $context->getData('restrictSiteAccess'))) {
            return false;
        }

        $page = $request->getRequestedPage() ?: 'index';
        $operation = $request->getRequestedOp();

        if (!in_array($page, ['article', 'issue', 'preprint', 'preprints'], true)) {
            return true;
        }

        $templateMgr = TemplateManager::getManager($request);
        if ($page === 'article') {
            $article = $templateMgr->getTemplateVars('article');
            $publication = $templateMgr->getTemplateVars('publication');
            $issue = $templateMgr->getTemplateVars('issue');
            if (!$article instanceof Submission || (int) $article->getData('status') !== PKPSubmission::STATUS_PUBLISHED) {
                return false;
            }
            if (!$publication instanceof Publication || (int) $publication->getData('status') !== PKPSubmission::STATUS_PUBLISHED) {
                return false;
            }
            if (class_exists(Issue::class) && $issue instanceof Issue && !$issue->getPublished()) {
                return false;
            }
            return true;
        }

        if ($page === 'issue') {
            $issue = $templateMgr->getTemplateVars('issue');
            if ($issue instanceof Issue && !$issue->getPublished()) {
                return false;
            }
            if ($operation === 'view' && !$issue instanceof Issue) {
                return false;
            }
            return true;
        }

        $preprint = $templateMgr->getTemplateVars('preprint');
        if ($preprint instanceof Submission && (int) $preprint->getData('status') !== PKPSubmission::STATUS_PUBLISHED) {
            return false;
        }

        return true;
    }

    /**
     * Strip user-specific session CSRF, menu contents, and manager edit links before writing shared cache
     *
     * @param array<int, array{area: string, id: string, ulClass: string, liClass: string, template: string}> $menuSlots
     */
    private function sanitizeHtmlForSharedCache(Request $request, string $html, array $menuSlots): string
    {
        $html = $this->replaceCsrfMetaToken($html, '');
        foreach ($menuSlots as $index => $slot) {
            $html = $this->replaceMenuSlotContent($html, $index, '', true);
        }

        // Remove manager-only inline edit links unless this is a role-scoped cache variant
        if ($this->getCacheKeySuffix($request) === '') {
            $html = preg_replace('/<a\b[^>]*\bclass=["\'][^"\']*\bcmp_edit_link\b[^"\']*["\'][^>]*>.*?<\/a>/is', '', $html) ?? $html;
        }

        return $html;
    }

    /**
     * Replace the <meta name="csrf-token" ...> content attribute safely
     */
    private function replaceCsrfMetaToken(string $html, string $token): string
    {
        $escaped = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
        return preg_replace_callback(
            '/<meta\b[^>]*\bname=["\']csrf-token["\'][^>]*>/i',
            static function (array $matches) use ($escaped): string {
                $tag = $matches[0];
                if (preg_match('/\bcontent=["\'][^"\']*["\']/i', $tag)) {
                    return preg_replace_callback(
                        '/\bcontent=(["\'])[^"\']*\1/i',
                        static fn (array $m): string => 'content=' . $m[1] . $escaped . $m[1],
                        $tag
                    ) ?? $tag;
                }
                return $tag;
            },
            $html
        ) ?? $html;
    }

    /**
     * Replace a wrapped menu slot using exact marker offsets (no regex backtracking)
     */
    private function replaceMenuSlotContent(string $html, int $slotIndex, string $replacementHtml, bool $keepMarkers): string
    {
        $startTag = static::MENU_SLOT_START_PREFIX . $slotIndex . static::MENU_SLOT_TAG_SUFFIX;
        $endTag = static::MENU_SLOT_END_PREFIX . $slotIndex . static::MENU_SLOT_TAG_SUFFIX;

        $startPos = strpos($html, $startTag);
        if ($startPos === false) {
            return $html;
        }
        $endPos = strpos($html, $endTag, $startPos + strlen($startTag));
        if ($endPos === false) {
            return $html;
        }

        $replacement = $keepMarkers ? ($startTag . $replacementHtml . $endTag) : $replacementHtml;
        return substr_replace($html, $replacement, $startPos, ($endPos + strlen($endTag)) - $startPos);
    }

    /**
     * Hydrate cached HTML with the current session's CSRF token and navigation menus
     *
     * @param array{time: int, headers: string[], content: string, hash: int, counted: bool, version: int, isHtml?: bool, menuSlots?: array, requiresHydration?: bool} $cache
     */
    private function hydrateCacheForRequest(Request $request, array $cache, bool $isLoggedIn, ?string &$plainHtml = null): ?array
    {
        $html = $cache['content'];
        if (substr($html, 0, 2) === static::GZIP_HEADER) {
            $decoded = gzdecode($html);
            if ($decoded === false) {
                return null;
            }
            $html = $decoded;
        }

        try {
            $sessionToken = $request->getSession()->token();
            $html = $this->replaceCsrfMetaToken($html, $sessionToken);

            $menuSlots = (array) ($cache['menuSlots'] ?? []);
            if (!empty($menuSlots)) {
                if (empty(PluginRegistry::getPlugins('themes'))) {
                    PluginRegistry::loadCategory('themes', true);
                }
                $templateMgr = TemplateManager::getManager($request);
                if ($isLoggedIn && !$templateMgr->getTemplateVars('loggedInUsername') && ($user = $request->getUser())) {
                    $templateMgr->assign([
                        'isUserLoggedIn' => true,
                        'isUserLoggedInAs' => (bool) Validation::loggedInAs(),
                        'currentUser' => $user,
                        'loggedInUsername' => $user->getUsername(),
                        'unreadNotificationCount' => Notification::getUnreadNotificationsCount($user->getId()),
                    ]);
                }
                $keepMarkers = !$isLoggedIn;
                foreach ($menuSlots as $index => $slot) {
                    $params = [
                        'name' => $slot['area'] ?: 'user',
                        'id' => $slot['id'] ?? 'navigationUser',
                        'ulClass' => $slot['ulClass'] ?? '',
                        'liClass' => $slot['liClass'] ?? '',
                    ];
                    if (!empty($slot['template']) && $slot['template'] !== 'frontend/components/navigationMenu.tpl') {
                        $params['path'] = $slot['template'];
                    }
                    $renderedMenu = (string) $templateMgr->smartyLoadNavigationMenuArea($params, $templateMgr);
                    $html = $this->replaceMenuSlotContent($html, (int) $index, $renderedMenu, $keepMarkers);
                }
            }

            if ($isLoggedIn) {
                $html = $this->stripMenuSlotMarkers($html);
            }
        } catch (Throwable $e) {
            error_log("Failure while hydrating cached page\n" . $e);
            return null;
        }

        $plainHtml = $html;
        $useGzip = $this->useCompression && $this->clientAcceptsGzip();
        $etag = $this->computeResponseEtag($html, $cache['hash'], $isLoggedIn);
        $content = $useGzip ? gzencode($html) : $html;

        $hydrated = $cache;
        $hydrated['content'] = $content;
        $hydrated['etag'] = $etag;
        return $hydrated;
    }

    /**
     * Compute a response ETag incorporating auth state, personalization, and Accept-Encoding
     */
    private function computeResponseEtag(string $plainHtml, int|string $baseHash, bool $isLoggedIn): string
    {
        if (!$isLoggedIn) {
            return (string) $baseHash;
        }
        $encodingVariant = $this->clientAcceptsGzip() ? 'gz' : 'plain';
        $userId = (int) (Application::get()->getRequest()->getSessionGuard()->getUserId() ?? 0);
        $loggedInAs = (int) (Validation::loggedInAs() ?? 0);
        return sprintf('%u', crc32($plainHtml . '|' . $userId . '|' . $loggedInAs . '|' . $encodingVariant));
    }

    /**
     * Upgrade a cache file initially warmed by a logged-in user into a zero-decode guest cache
     */
    private function upgradeHydratedGuestCache(string $filename, array $cache, string $plainHtml, int $originalMtime): void
    {
        try {
            $storedContent = $this->useCompression ? gzencode($plainHtml) : $plainHtml;
            $upgraded = $cache;
            $upgraded['content'] = $storedContent;
            $upgraded['hash'] = crc32($storedContent);
            $upgraded['requiresHydration'] = false;
            unset($upgraded['etag']);

            $file = new SplFileObject($filename, 'c');
            try {
                if ($file->flock(LOCK_EX | LOCK_NB)) {
                    $file->ftruncate(0);
                    $file->fwrite('<?php return ' . var_export($upgraded, true) . ';');
                    $file->fflush();
                    $file->flock(LOCK_UN);
                }
            } finally {
                $file = null;
            }
            @touch($filename, $originalMtime);
        } catch (Throwable $e) {
            // Non-fatal: cache file remains usable via hydration
        }
    }

    /**
     * Atomically write or refresh a cache file on disk
     */
    private function writeCacheFile(string $filename, array $cacheToStore): void
    {
        $cacheExists = file_exists($filename);
        $file = new SplFileObject($filename, 'c');
        try {
            $existingHash = null;
            $existingRequiresHydration = null;
            if ($cacheExists && $file->flock(LOCK_SH)) {
                try {
                    $existingCache = include $filename;
                    if (($existingCache['version'] ?? null) === static::STRUCTURE_VERSION) {
                        $existingHash = $existingCache['hash'] ?? null;
                        $existingRequiresHydration = $existingCache['requiresHydration'] ?? false;
                    }
                } catch (Throwable $e) {
                    error_log("Failure while including the cache file\n" . $e);
                } finally {
                    $file->flock(LOCK_UN);
                }
            }

            // If the cache is still valid and guest-ready, only touch mtime to revalidate
            if ($existingHash === $cacheToStore['hash'] && $existingRequiresHydration === ($cacheToStore['requiresHydration'] ?? false)) {
                touch($filename);
            } elseif ($file->flock(LOCK_EX | LOCK_NB)) {
                $file->ftruncate(0);
                $file->fwrite('<?php return ' . var_export($cacheToStore, true) . ';');
                $file->fflush();
                $file->flock(LOCK_UN);
            }
        } finally {
            $file = null;
        }
    }

    /**
     * @copydoc Plugin::getActions()
     */
    public function getActions($request, $actionArgs): array
    {
        $actions = parent::getActions($request, $actionArgs);
        if (!$this->getEnabled()) {
            return $actions;
        }

        $router = $request->getRouter();
        array_unshift(
            $actions,
            new LinkAction(
                'settings',
                new AjaxModal($router->url($request, null, null, 'manage', null, ['verb' => 'settings', 'plugin' => $this->getName(), 'category' => 'generic']), $this->getDisplayName()),
                __('manager.plugins.settings'),
                null
            ),
            new LinkAction(
                'clearCache',
                new RemoteActionConfirmationModal(
                    $request->getSession(),
                    __('plugins.generic.frontEndCache.confirmClearCache'),
                    __('plugins.generic.frontEndCache.clearCache'),
                    $router->url($request, null, null, 'manage', null, ['verb' => 'clearCache', 'plugin' => $this->getName(), 'category' => 'generic']),
                    'modal_delete'
                ),
                __('plugins.generic.frontEndCache.clearCache'),
                null
            )
        );
        return $actions;
    }

    /**
     * Generate a JSONMessage response to display the settings
     */
    private function displaySettings(): JSONMessage
    {
        $form = new SettingsForm($this);
        $request = Application::get()->getRequest();
        if ($request->getUserVar('save')) {
            $form->readInputData();
            if ($form->validate()) {
                $form->execute();
                return new JSONMessage(true);
            }
        } else {
            $form->initData();
        }
        return new JSONMessage(true, $form->fetch($request));
    }

    /**
     * @copydoc Plugin::manage()
     */
    public function manage($args, $request): JSONMessage
    {
        if ($request->getUserVar('verb') === 'settings') {
            return $this->displaySettings();
        }

        if ($request->getUserVar('verb') === 'clearCache') {
            $this->purgeCache();
            $notificationManager = new NotificationManager();
            $notificationManager->createTrivialNotification(
                $request->getUser()->getId(),
                Notification::NOTIFICATION_TYPE_SUCCESS,
                ['contents' => __('plugins.generic.frontEndCache.cacheCleared')]
            );
            return new JSONMessage(true);
        }

        return parent::manage($args, $request);
    }

    /**
     * @copydoc Plugin::getName()
     */
    public function getName(): string
    {
        $class = explode('\\', __CLASS__);
        return end($class);
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName(): string
    {
        return __('plugins.generic.frontEndCache.name');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription(): string
    {
        return __('plugins.generic.frontEndCache.description');
    }

    /**
     * @copydoc Plugin::getSeq()
     */
    public function getSeq(): int
    {
        return -1;
    }

    /**
     * @copydoc Plugin::isSitePlugin()
     */
    public function isSitePlugin() : bool
    {
        return true;
    }

    /**
     * Overrides to always return the site context
     * @copydoc Plugin::getCurrentContextId()
     */
    public function getCurrentContextId(): ?int
    {
        return Application::SITE_CONTEXT_ID;
    }

    /**
     * @copydoc Plugin::getInstallSitePluginSettingsFile()
     */
    public function getInstallSitePluginSettingsFile(): string
    {
        return $this->getPluginPath() . '/settings.xml';
    }
}
