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
use APP\notification\Notification;
use APP\notification\NotificationManager;
use APP\observers\events\UsageEvent;
use APP\plugins\generic\frontEndCache\classes\SettingsForm;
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
use PKP\navigationMenu\NavigationMenuItemDAO;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\security\Validation;
use SplFileObject;
use Throwable;

class FrontEndCachePlugin extends GenericPlugin
{
    /** A value to invalidate the cache if its structure gets changed in the future */
    private const STRUCTURE_VERSION = 2;
    private const COUNTER_DUPLICATED_CLICK_THRESHOLD = 10;
    private const GZIP_HEADER = "\x1f\x8b";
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
            || Validation::isLoggedIn()
        ) {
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

        $page = $request->getRequestedPage() ?: 'index';
        $operation = $request->getRequestedOp();

        if (!in_array($page, $this->cacheablePages, true) && !$this->isCustomPage($request, $page, $operation)) {
            return false;
        }

        // Skip caching binary files/downloads
        if (in_array("{$page}/{$operation}", $this->nonCacheableOperations, true)) {
            return false;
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
        $id = md5($requestPath . http_build_query($userVars) . Locale::getLocale());
        return $this->cacheFilename = "{$basePath}/{$id}.php";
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
     * @param array{time: int, headers: string[], content: string, hash: int, counted: bool, version: int} $cache
     */
    private function validateClientCache(Request $request, array $cache, DateTimeInterface $cacheDate, bool $triggerStatistics = true): bool
    {
        if (!$this->useCacheHeader) {
            return false;
        }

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
            header("etag: {$cache['hash']}");
        }

        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? null) !== (string) $cache['hash']) {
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

        // Server cache is valid and can be used, so we just need to trigger/emulate the statistics
        $this->triggerStatistics($request, $cache);
        // Here we use the modified date of the cached file as the cache might be very old (e.g. if it was regenerated a long time ago, but still has a valid content)
        $modifiedDate = DateTimeImmutable::createFromFormat('U', filemtime($filename));
        echo $this->sendHeaders($request, $cache, $modifiedDate, false, true) ? '' : $cache['content'];
        return true;
    }

    /**
     * Removes session-specific or dynamically regenerated headers before caching or sending
     *
     * @param string[] $headers
     * @return string[]
     */
    private function filterCacheableHeaders(array $headers): array
    {
        $excludedPrefixes = [
            'set-cookie:',
            'content-length:',
            'content-encoding:',
            'vary:',
            'x-frontend-cache:',
        ];
        if ($this->useCacheHeader) {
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
     * @param ?array{time: int, headers: string[], content: string, hash: int, counted: bool, version: int} $cache
     * @param ?DateTimeInterface $cacheDate If not specified, the function will use the date when the cache was generated
     */
    private function sendHeaders(Request $request, array &$cache, ?DateTimeInterface $cacheDate = null, bool $triggerStatistics = true, bool $isCacheHit = true): bool
    {
        if (!headers_sent()) {
            foreach ($this->filterCacheableHeaders($cache['headers']) as $header) {
                header($header);
            }
            header('Vary: Accept-Encoding');
            header('X-FrontEnd-Cache: ' . ($isCacheHit ? 'HIT' : 'MISS'));
        }

        // Sends caching headers and checks whether the client has a valid version locally
        if ($this->validateClientCache($request, $cache, $cacheDate ?? DateTimeImmutable::createFromFormat('U', $cache['time']), $triggerStatistics)) {
            return true;
        }

        // If the content is gzipped
        if (substr($cache['content'], 0, 2) === static::GZIP_HEADER) {
            // If the client doesn't accept gzip, then we've got to decode the content
            if (!preg_match('/\bgzip\b/i', $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '')) {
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

        ob_start(function (string $output) use (&$cache): string {
            // Only cache 200-300 statuses
            if (!in_array((int) (http_response_code() / 100), [2, 3])) {
                return $output;
            }

            if (stripos($output, '<!doctype html') !== false) {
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

            $cache += [
                'time' => time(),
                'headers' => $this->filterCacheableHeaders(headers_list()),
                'content' => $output = $this->useCompression ? gzencode($output) : $output,
                'hash' => crc32($output),
                'counted' => $this->wasStatisticsTriggered,
                'version' => static::STRUCTURE_VERSION
            ];

            try {
                $request = Application::get()->getRequest();
                $filename = $this->getCacheFilename($request);
                $cacheExists = file_exists($filename);
                $file = new SplFileObject($filename, 'c');
                try {
                    // Acquire a shared lock for reading
                    if ($file->flock(LOCK_SH)) {
                        $existingCache = null;
                        try {
                            $existingCache = $cacheExists ? include $filename : null;
                            if (($existingCache['version'] ?? null) !== static::STRUCTURE_VERSION) {
                                $existingCache = null;
                            }
                        } catch (Throwable $e) {
                            error_log("Failure while including the cache file\n" . $e);
                        }

                        // If the cache is still valid, we don't need to rewrite the file, but we update its modified date as a way to specify that it was revalidated
                        if (($existingCache['hash'] ?? null) === $cache['hash']) {
                            $file->flock(LOCK_UN);
                            touch($filename);
                        } elseif ($file->flock(LOCK_EX | LOCK_NB)) { // Upgrade to an exclusive lock for rewriting the cache
                            $file->ftruncate(0);
                            $file->fwrite('<?php return ' . var_export($cache, true) . ';');
                            $file->fflush();
                            $file->flock(LOCK_UN);
                        }
                    }
                } finally {
                    $file = null;
                }
            } catch (Exception $e) {
                error_log("Failure when generating the cache\n" . $e);
            }

            // It's not needed to trigger the statistics at this point
            return $this->sendHeaders($request, $cache, null, false, false) ? '' : $cache['content'];
        });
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
