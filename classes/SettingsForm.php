<?php

/**
 * @file classes/SettingsForm.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SettingsForm
 */

namespace APP\plugins\generic\frontEndCache\classes;

use APP\core\Application;
use APP\notification\Notification;
use APP\notification\NotificationManager;
use APP\plugins\generic\frontEndCache\FrontEndCachePlugin;
use APP\template\TemplateManager;
use PKP\core\Core;
use PKP\facades\Locale;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorCustom;
use PKP\form\validation\FormValidatorPost;

class SettingsForm extends Form
{
    /**
     * @copydoc Form::__construct
     */
    public function __construct(public FrontEndCachePlugin $plugin)
    {
        parent::__construct($plugin->getTemplateResource('settings.tpl'));
        $this->plugin = $plugin;
        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
        $this->addCheck(new FormValidatorCustom(
            $this,
            'timeToLiveInSeconds',
            'required',
            'plugins.generic.frontEndCache.timeToLiveInSeconds.invalid',
            static fn (mixed $value): bool => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) !== false
        ));
    }

    /**
     * @copydoc Form::initData
     */
    public function initData(): void
    {
        $contextId = $this->plugin->getCurrentContextId();
        $locale = Locale::getLocale();

        $this->setData('useCacheHeader', (bool) $this->plugin->getSetting($contextId, 'useCacheHeader'));
        $this->setData('useCompression', (bool) $this->plugin->getSetting($contextId, 'useCompression'));
        $this->setData('useStatistics', (bool) $this->plugin->getSetting($contextId, 'useStatistics'));
        $this->setData('cacheCss', (bool) $this->plugin->getSetting($contextId, 'cacheCss'));
        $cacheCustomPages = $this->plugin->getSetting($contextId, 'cacheCustomPages');
        $this->setData('cacheCustomPages', $cacheCustomPages === null ? true : (bool) $cacheCustomPages);
        $cacheLoggedInUsers = $this->plugin->getSetting($contextId, 'cacheLoggedInUsers');
        $this->setData('cacheLoggedInUsers', $cacheLoggedInUsers === null ? true : (bool) $cacheLoggedInUsers);
        $this->setData('timeToLiveInSeconds', (int) $this->plugin->getSetting($contextId, 'timeToLiveInSeconds'));

        $cacheableSetting = $this->plugin->getSetting($contextId, 'cacheablePages');
        $cacheablePages = is_string($cacheableSetting) ? (json_decode($cacheableSetting, true) ?: []) : (array) $cacheableSetting;
        $this->setData('cacheablePages', [$locale => $cacheablePages]);

        $nonCacheableSetting = $this->plugin->getSetting($contextId, 'nonCacheableOperations');
        $nonCacheableOps = is_string($nonCacheableSetting) ? (json_decode($nonCacheableSetting, true) ?: []) : (array) $nonCacheableSetting;
        $this->setData('nonCacheableOperations', [$locale => $nonCacheableOps]);

        $this->setData('clearContexts', []);
        parent::initData();
    }

    /**
     * @copydoc Form::readInputData
     */
    public function readInputData(): void
    {
        $vars = ['timeToLiveInSeconds', 'useCacheHeader', 'useCompression', 'useStatistics', 'cacheCss', 'cacheCustomPages', 'cacheLoggedInUsers', 'clearContexts'];
        $request = Application::get()->getRequest();
        $keywords = (array) $request->getUserVar('keywords');
        $locale = Locale::getLocale();

        $cacheablePages = $keywords['cacheablePages'] ?? ($keywords["{$locale}-cacheablePages"] ?? []);
        $nonCacheableOps = $keywords['nonCacheableOperations'] ?? ($keywords["{$locale}-nonCacheableOperations"] ?? []);

        $this->setData('cacheablePages', [$locale => (array) $cacheablePages]);
        $this->setData('nonCacheableOperations', [$locale => (array) $nonCacheableOps]);

        $this->readUserVars($vars);
        parent::readInputData();
    }

    /**
     * Collect cached file count and size for a directory
     *
     * @return array{count: int, sizeMB: float}
     */
    private function getDirectoryCacheStats(string $dir, bool $recursive = false): array
    {
        $count = 0;
        $bytes = 0;
        if (is_dir($dir)) {
            try {
                $iterator = $recursive
                    ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS))
                    : new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS);
                foreach ($iterator as $file) {
                    if ($file->isFile() && $file->getExtension() === 'php') {
                        $count++;
                        $bytes += $file->getSize();
                    }
                }
            } catch (\Throwable $e) {
                // Ignore if directory unreadable
            }
        }
        return [
            'count' => $count,
            'sizeMB' => round($bytes / 1024 / 1024, 2),
        ];
    }

    /**
     * Build checkbox options for clearing caches per context
     *
     * @return array<int|string, string>
     */
    private function getClearContextOptions(string $baseDir): array
    {
        $contexts = [];
        $cachedLabel = __('plugins.generic.frontEndCache.cachedFiles');
        foreach (Application::getContextDAO()->getAll(false)->toIterator() as $context) {
            $stats = $this->getDirectoryCacheStats("{$baseDir}/{$context->getId()}");
            $contexts[$context->getId()] = "{$context->getLocalizedName()} ({$stats['count']} {$cachedLabel}, {$stats['sizeMB']} MB)";
        }

        if (count($contexts) > 1) {
            $sharedStats = $this->getDirectoryCacheStats($baseDir);
            $sharedLabel = __('plugins.generic.frontEndCache.sharedContent');
            $contexts = ['' => "{$sharedLabel} ({$sharedStats['count']} {$cachedLabel}, {$sharedStats['sizeMB']} MB)"] + $contexts;
        }

        return $contexts;
    }

    /**
     * @copydoc Form::fetch
     */
    public function fetch($request, $template = null, $display = false): string
    {
        $baseDir = Core::getBaseDir() . '/cache/frontEndCache';
        $totalStats = $this->getDirectoryCacheStats($baseDir, true);

        $templateManager = TemplateManager::getManager($request);
        $templateManager->assign([
            'pluginName' => $this->plugin->getName(),
            'cacheFileCount' => $totalStats['count'],
            'cacheTotalSizeMB' => $totalStats['sizeMB'],
            'clearContextsOptions' => $this->getClearContextOptions($baseDir),
            'selectedClearContexts' => (array) $this->getData('clearContexts'),
        ]);
        return parent::fetch($request, $template, $display);
    }

    /**
     * @copydoc Form::execute
     */
    public function execute(...$functionArgs)
    {
        $contextId = $this->plugin->getCurrentContextId();
        $locale = Locale::getLocale();

        $cacheableData = $this->getData('cacheablePages');
        $cacheablePages = is_array($cacheableData) && isset($cacheableData[$locale]) ? $cacheableData[$locale] : (array) $cacheableData;

        $nonCacheableData = $this->getData('nonCacheableOperations');
        $nonCacheableOps = is_array($nonCacheableData) && isset($nonCacheableData[$locale]) ? $nonCacheableData[$locale] : (array) $nonCacheableData;

        $this->plugin->updateSetting($contextId, 'timeToLiveInSeconds', (int) $this->getData('timeToLiveInSeconds'));
        $this->plugin->updateSetting($contextId, 'useCacheHeader', (bool) $this->getData('useCacheHeader'), 'bool');
        $this->plugin->updateSetting($contextId, 'useCompression', (bool) $this->getData('useCompression'), 'bool');
        $this->plugin->updateSetting($contextId, 'useStatistics', (bool) $this->getData('useStatistics'), 'bool');
        $this->plugin->updateSetting($contextId, 'cacheCss', (bool) $this->getData('cacheCss'), 'bool');
        $this->plugin->updateSetting($contextId, 'cacheCustomPages', (bool) $this->getData('cacheCustomPages'), 'bool');
        $this->plugin->updateSetting($contextId, 'cacheLoggedInUsers', (bool) $this->getData('cacheLoggedInUsers'), 'bool');
        $this->plugin->updateSetting($contextId, 'cacheablePages', json_encode(array_values((array) $cacheablePages)));
        $this->plugin->updateSetting($contextId, 'nonCacheableOperations', json_encode(array_values((array) $nonCacheableOps)));

        $notificationMgr = new NotificationManager();
        $notificationMgr->createTrivialNotification(
            Application::get()->getRequest()->getUser()->getId(),
            Notification::NOTIFICATION_TYPE_SUCCESS,
            ['contents' => __('common.changesSaved')]
        );

        $clearContexts = (array) $this->getData('clearContexts');
        foreach ($clearContexts as $clearedContextId) {
            $this->plugin->purgeCache((int) $clearedContextId);
        }

        return parent::execute(...$functionArgs);
    }
}
