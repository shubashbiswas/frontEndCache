{**
 * templates/settings.tpl
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Settings page
 *}
{literal}
<style>
	#frontEndCacheSettings {
		--fec-accent: #006798;
		--fec-accent-soft: #eef6fa;
		--fec-border: #e2e8f0;
		--fec-surface: #ffffff;
		--fec-surface-muted: #f8fafc;
		--fec-text: #1e293b;
		--fec-text-muted: #64748b;
		--fec-radius: 6px;
		color: var(--fec-text);
		font-size: 0.9rem;
	}

	#frontEndCacheSettings .fec-lead {
		margin: 0 0 0.65rem 0;
		color: var(--fec-text-muted);
		font-size: 0.85rem;
		line-height: 1.4;
	}

	#frontEndCacheSettings .fec-stats-bar {
		display: grid;
		grid-template-columns: repeat(3, minmax(0, 1fr));
		gap: 0.5rem;
		margin-bottom: 0.75rem;
	}

	#frontEndCacheSettings .fec-stat-pill {
		display: flex;
		align-items: baseline;
		justify-content: space-between;
		gap: 0.5rem;
		background: var(--fec-accent-soft);
		border: 1px solid #cfe4f0;
		border-left: 3px solid var(--fec-accent);
		border-radius: var(--fec-radius);
		padding: 0.45rem 0.7rem;
	}

	#frontEndCacheSettings .fec-stat-label {
		font-size: 0.72rem;
		font-weight: 600;
		text-transform: uppercase;
		letter-spacing: 0.03em;
		color: var(--fec-accent);
		white-space: nowrap;
	}

	#frontEndCacheSettings .fec-stat-value {
		font-size: 0.95rem;
		font-weight: 700;
		color: var(--fec-text);
		white-space: nowrap;
	}

	#frontEndCacheSettings .fec-card {
		background: var(--fec-surface);
		border: 1px solid var(--fec-border);
		border-radius: var(--fec-radius);
		padding: 0.75rem 0.9rem;
		margin-bottom: 0.7rem;
		box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
	}

	#frontEndCacheSettings .fec-card-head {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 0.75rem;
		margin-bottom: 0.6rem;
		padding-bottom: 0.45rem;
		border-bottom: 1px solid var(--fec-border);
	}

	#frontEndCacheSettings .fec-card-title {
		margin: 0;
		font-size: 0.88rem;
		font-weight: 700;
		color: var(--fec-text);
	}

	#frontEndCacheSettings .fec-badge {
		display: inline-block;
		font-size: 0.7rem;
		font-weight: 600;
		padding: 0.15rem 0.5rem;
		border-radius: 999px;
		background: var(--fec-accent-soft);
		color: var(--fec-accent);
		border: 1px solid #cfe4f0;
	}

	#frontEndCacheSettings .fec-badge.is-custom {
		background: #fef3c7;
		color: #92400e;
		border-color: #fde68a;
	}

	#frontEndCacheSettings .fec-card .pkp_helpers_clear,
	#frontEndCacheSettings .fec-card .section {
		margin-bottom: 0.5rem;
		padding-bottom: 0;
		border-bottom: 0;
	}

	#frontEndCacheSettings .fec-card .section:last-child {
		margin-bottom: 0;
	}

	#frontEndCacheSettings .fec-card .section > label,
	#frontEndCacheSettings .fec-card .section > span.label {
		font-size: 0.8rem;
		font-weight: 600;
		color: var(--fec-text);
		margin-bottom: 0.25rem;
		display: block;
	}

	#frontEndCacheSettings .fec-toggle-grid .checkbox_and_radiobutton {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
		gap: 0.4rem;
		margin: 0;
		padding: 0;
	}

	#frontEndCacheSettings .fec-toggle-grid .checkbox_and_radiobutton > li {
		background: var(--fec-surface-muted);
		border: 1px solid var(--fec-border);
		border-radius: 5px;
		padding: 0.4rem 0.6rem;
		margin: 0;
		transition: border-color 0.15s ease, background-color 0.15s ease;
	}

	#frontEndCacheSettings .fec-toggle-grid .checkbox_and_radiobutton > li:hover {
		border-color: #cbd5e1;
		background: #f1f5f9;
	}

	#frontEndCacheSettings .fec-toggle-grid .checkbox_and_radiobutton > li:nth-child(odd):last-child {
		grid-column: 1 / -1;
	}

	#frontEndCacheSettings .fec-toggle-grid .checkbox_and_radiobutton label {
		display: flex;
		align-items: flex-start;
		gap: 0.45rem;
		margin: 0;
		font-size: 0.82rem;
		line-height: 1.3;
		cursor: pointer;
	}

	#frontEndCacheSettings .fec-ttl-row {
		margin-top: 0.6rem;
		padding-top: 0.6rem;
		border-top: 1px dashed var(--fec-border);
	}

	#frontEndCacheSettings .fec-ttl-controls {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 0.5rem;
	}

	#frontEndCacheSettings .fec-ttl-controls input[type="text"] {
		width: 110px;
		border-radius: 5px;
		border: 1px solid #cbd5e1;
		padding: 0.3rem 0.5rem;
		font-size: 0.85rem;
	}

	#frontEndCacheSettings .fec-ttl-presets {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 0.3rem;
	}

	#frontEndCacheSettings .fec-ttl-presets-label {
		font-size: 0.76rem;
		color: var(--fec-text-muted);
		margin-right: 0.15rem;
	}

	#frontEndCacheSettings .fec-preset-btn {
		appearance: none;
		background: var(--fec-surface-muted);
		border: 1px solid var(--fec-border);
		border-radius: 999px;
		color: var(--fec-text);
		cursor: pointer;
		font-size: 0.74rem;
		font-weight: 600;
		padding: 0.16rem 0.55rem;
		transition: all 0.15s ease;
	}

	#frontEndCacheSettings .fec-preset-btn:hover {
		border-color: var(--fec-accent);
		color: var(--fec-accent);
	}

	#frontEndCacheSettings .fec-preset-btn.is-active {
		background: var(--fec-accent);
		border-color: var(--fec-accent);
		color: #ffffff;
	}

	#frontEndCacheSettings .fec-custom-pages-toggle {
		margin-bottom: 0.55rem;
	}

	#frontEndCacheSettings .fec-custom-pages-toggle .checkbox_and_radiobutton {
		margin: 0;
		padding: 0;
	}

	#frontEndCacheSettings .fec-custom-pages-toggle .checkbox_and_radiobutton > li {
		background: var(--fec-surface-muted);
		border: 1px solid var(--fec-border);
		border-radius: 5px;
		padding: 0.4rem 0.6rem;
		margin: 0;
	}

	#frontEndCacheSettings .fec-custom-pages-toggle label {
		display: flex;
		align-items: flex-start;
		gap: 0.45rem;
		margin: 0;
		font-size: 0.82rem;
		line-height: 1.3;
		cursor: pointer;
	}

	#frontEndCacheSettings .fec-rule-help {
		margin: 0 0 0.5rem 0;
		font-size: 0.8rem;
		color: var(--fec-text-muted);
	}

	#frontEndCacheSettings .fec-rule-presets {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
		gap: 0.45rem;
		margin-bottom: 0.6rem;
	}

	#frontEndCacheSettings .fec-rule-preset {
		appearance: none;
		text-align: left;
		background: var(--fec-surface-muted);
		border: 1px solid var(--fec-border);
		border-radius: 5px;
		padding: 0.5rem 0.65rem;
		cursor: pointer;
		transition: all 0.15s ease;
	}

	#frontEndCacheSettings .fec-rule-preset:hover {
		border-color: var(--fec-accent);
		background: var(--fec-accent-soft);
	}

	#frontEndCacheSettings .fec-rule-preset.is-active {
		background: var(--fec-accent-soft);
		border-color: var(--fec-accent);
		box-shadow: inset 0 0 0 1px var(--fec-accent);
	}

	#frontEndCacheSettings .fec-rule-preset-title {
		display: block;
		font-size: 0.82rem;
		font-weight: 700;
		color: var(--fec-text);
		margin-bottom: 0.15rem;
	}

	#frontEndCacheSettings .fec-rule-preset.is-active .fec-rule-preset-title {
		color: var(--fec-accent);
	}

	#frontEndCacheSettings .fec-rule-preset-desc {
		display: block;
		font-size: 0.75rem;
		line-height: 1.3;
		color: var(--fec-text-muted);
	}

	#frontEndCacheSettings .fec-advanced-rules {
		border-top: 1px dashed var(--fec-border);
		padding-top: 0.5rem;
	}

	#frontEndCacheSettings .fec-advanced-rules > summary {
		cursor: pointer;
		font-size: 0.8rem;
		font-weight: 600;
		color: var(--fec-accent);
		user-select: none;
		padding: 0.15rem 0;
	}

	#frontEndCacheSettings .fec-advanced-body {
		margin-top: 0.5rem;
		display: grid;
		gap: 0.5rem;
	}

	#frontEndCacheSettings ul.tagit {
		border: 1px solid #cbd5e1;
		border-radius: 5px;
		background: var(--fec-surface-muted);
		padding: 0.25rem 0.4rem;
		margin: 0;
	}

	#frontEndCacheSettings .fec-card-head-action .section {
		margin: 0;
	}

	#frontEndCacheSettings .fec-card-head-action .checkbox_and_radiobutton {
		margin: 0;
		padding: 0;
	}

	#frontEndCacheSettings .fec-card-head-action .checkbox_and_radiobutton > li {
		margin: 0;
		font-size: 0.8rem;
		font-weight: 600;
	}

	#frontEndCacheSettings .fec-context-grid .checkbox_and_radiobutton {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
		gap: 0.4rem;
		margin: 0;
		padding: 0;
	}

	#frontEndCacheSettings .fec-context-grid .checkbox_and_radiobutton > li {
		background: var(--fec-surface-muted);
		border: 1px solid var(--fec-border);
		border-radius: 5px;
		padding: 0.4rem 0.6rem;
		margin: 0;
	}

	#frontEndCacheSettings .fec-context-grid .checkbox_and_radiobutton label {
		display: flex;
		align-items: flex-start;
		gap: 0.45rem;
		margin: 0;
		font-size: 0.8rem;
		line-height: 1.3;
		cursor: pointer;
	}

	@media (max-width: 600px) {
		#frontEndCacheSettings .fec-stats-bar {
			grid-template-columns: 1fr;
		}
	}
</style>
{/literal}

<script>
	$(function () {ldelim}
		const $form = $('#frontEndCacheSettings');
		$form.pkpHandler('$.pkp.controllers.form.AjaxFormHandler');

		const $ttlInput = $form.find('input[name="timeToLiveInSeconds"]');
		const $presetButtons = $form.find('.fec-preset-btn');
		const $ttlStatValue = $form.find('.fec-ttl-stat-value');

		function syncTtlPresets() {ldelim}
			const current = $.trim($ttlInput.val());
			$presetButtons.each(function () {ldelim}
				$(this).toggleClass('is-active', String($(this).data('ttl')) === current);
			{rdelim});
			if ($ttlStatValue.length && current !== '' && !isNaN(current)) {ldelim}
				$ttlStatValue.text(current + 's');
			{rdelim}
		{rdelim}

		$form.on('input', '.checkNumbers', function () {ldelim}
			const val = $(this).val();
			if (isNaN(val)) {ldelim}
				$(this).val(val.replace(/\D/g, ''));
			{rdelim}
			syncTtlPresets();
		{rdelim});

		$form.on('click', '.fec-preset-btn', function () {ldelim}
			$ttlInput.val($(this).data('ttl')).trigger('change');
			syncTtlPresets();
		{rdelim});

		const rulePresets = {ldelim}
			recommended: {ldelim}
				pages: ['about', 'announcement', 'help', 'index', 'information', 'sitemap', 'catalog', 'article', 'issue', 'preprint', 'preprints'],
				ops: ['catalog/fullSize', 'catalog/thumbnail', 'catalog/download', 'article/download', 'issue/download', 'preprint/download', 'preprints/fullSize', 'preprints/thumbnail']
			{rdelim},
			aggressive: {ldelim}
				pages: ['about', 'announcement', 'help', 'index', 'information', 'sitemap', 'catalog', 'article', 'issue', 'preprint', 'preprints'],
				ops: []
			{rdelim},
			reading: {ldelim}
				pages: ['index', 'article', 'issue', 'announcement', 'preprint', 'preprints'],
				ops: ['catalog/fullSize', 'catalog/thumbnail', 'catalog/download', 'article/download', 'issue/download', 'preprint/download', 'preprints/fullSize', 'preprints/thumbnail']
			{rdelim},
			static: {ldelim}
				pages: ['about', 'announcement', 'help', 'index', 'information', 'sitemap'],
				ops: ['catalog/fullSize', 'catalog/thumbnail', 'catalog/download', 'article/download', 'issue/download', 'preprint/download', 'preprints/fullSize', 'preprints/thumbnail']
			{rdelim}
		{rdelim};

		const $pagesList = $form.find('ul[id^="cacheablePages-"]');
		const $opsList = $form.find('ul[id^="nonCacheableOperations-"]');
		const $ruleButtons = $form.find('.fec-rule-preset');
		const $ruleBadge = $form.find('.fec-rule-badge');
		const $advancedRules = $form.find('.fec-advanced-rules');
		let isApplyingPreset = false;

		function sameTagSet(a, b) {ldelim}
			if (a.length !== b.length) {ldelim}
				return false;
			{rdelim}
			const sortedA = a.slice().sort();
			const sortedB = b.slice().sort();
			return sortedA.every((val, idx) => val === sortedB[idx]);
		{rdelim}

		function getTags($list) {ldelim}
			if ($list.length && $list.data('uiTagit')) {ldelim}
				return $list.tagit('assignedTags');
			{rdelim}
			return $list.children('li').not('.tagit-new').map(function () {ldelim}
				return $.trim($(this).find('.tagit-label').text() || $(this).text());
			{rdelim}).get().filter(Boolean);
		{rdelim}

		function setTags($list, tags) {ldelim}
			if (!$list.length || !$list.data('uiTagit')) {ldelim}
				return;
			{rdelim}
			$list.tagit('removeAll');
			tags.forEach(function (tag) {ldelim}
				$list.tagit('createTag', tag);
			{rdelim});
		{rdelim}

		function syncRulePresets(openIfCustom) {ldelim}
			const currentPages = getTags($pagesList);
			const currentOps = getTags($opsList);
			let matchedKey = null;

			$ruleButtons.each(function () {ldelim}
				const key = $(this).data('preset');
				const preset = rulePresets[key];
				const isMatch = preset && sameTagSet(currentPages, preset.pages) && sameTagSet(currentOps, preset.ops);
				$(this).toggleClass('is-active', Boolean(isMatch));
				if (isMatch) {ldelim}
					matchedKey = key;
				{rdelim}
			{rdelim});

			if (matchedKey) {ldelim}
				const label = $ruleButtons.filter('[data-preset="' + matchedKey + '"]').find('.fec-rule-preset-title').text();
				$ruleBadge.text(label).removeClass('is-custom');
			{rdelim} else {ldelim}
				$ruleBadge.text($ruleBadge.data('customLabel')).addClass('is-custom');
				if (openIfCustom) {ldelim}
					$advancedRules.prop('open', true);
				{rdelim}
			{rdelim}
		{rdelim}

		$form.on('click', '.fec-rule-preset', function () {ldelim}
			const preset = rulePresets[$(this).data('preset')];
			if (!preset) {ldelim}
				return;
			{rdelim}
			isApplyingPreset = true;
			setTags($pagesList, preset.pages);
			setTags($opsList, preset.ops);
			isApplyingPreset = false;
			syncRulePresets(false);
		{rdelim});

		$pagesList.add($opsList).on('tagitaftertagadded tagitaftertagremoved', function () {ldelim}
			if (!isApplyingPreset) {ldelim}
				syncRulePresets(false);
			{rdelim}
		{rdelim});

		const $selectAll = $form.find('input[name="selectAllContexts"]');
		const $contextBoxes = $form.find('input[name="clearContexts[]"]');

		function syncSelectAll() {ldelim}
			const total = $contextBoxes.length;
			const checked = $contextBoxes.filter(':checked').length;
			if (total === 0) {ldelim}
				return;
			{rdelim}
			$selectAll.prop('checked', checked === total);
			$selectAll.prop('indeterminate', checked > 0 && checked < total);
		{rdelim}

		$selectAll.on('change', function () {ldelim}
			$contextBoxes.prop('checked', this.checked);
			$selectAll.prop('indeterminate', false);
		{rdelim});

		$contextBoxes.on('change', syncSelectAll);

		syncTtlPresets();
		syncSelectAll();
		setTimeout(function () {ldelim}
			syncRulePresets(true);
		{rdelim}, 0);
	{rdelim});
</script>

<form class="pkp_form" id="frontEndCacheSettings" method="POST" action="{url router=PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="frontEndCacheSettingsFormNotification"}
	{include file="common/formErrors.tpl"}

	<p class="fec-lead">{translate key="plugins.generic.frontEndCache.description"}</p>

	<div class="fec-stats-bar">
		<div class="fec-stat-pill">
			<span class="fec-stat-label">{translate key="plugins.generic.frontEndCache.statusTitle"}</span>
			<span class="fec-stat-value">{$cacheFileCount|escape} {translate key="plugins.generic.frontEndCache.cachedFiles"}</span>
		</div>
		<div class="fec-stat-pill">
			<span class="fec-stat-label">{translate key="plugins.generic.frontEndCache.storageSize"}</span>
			<span class="fec-stat-value">{$cacheTotalSizeMB|escape} MB</span>
		</div>
		<div class="fec-stat-pill">
			<span class="fec-stat-label">{translate key="plugins.generic.frontEndCache.ttlSummary"}</span>
			<span class="fec-stat-value fec-ttl-stat-value">{$timeToLiveInSeconds|escape}s</span>
		</div>
	</div>

	{fbvFormArea id="frontEndCacheFormArea"}
		<div class="fec-card">
			<div class="fec-card-head">
				<h3 class="fec-card-title">{translate key="plugins.generic.frontEndCache.general"}</h3>
			</div>
			<div class="fec-toggle-grid">
				{fbvFormSection list="true"}
					{fbvElement type="checkbox" id="useCacheHeader" checked=$useCacheHeader label="plugins.generic.frontEndCache.useCacheHeader" translate="true"}
					{fbvElement type="checkbox" id="useCompression" checked=$useCompression label="plugins.generic.frontEndCache.useCompression" translate="true"}
					{fbvElement type="checkbox" id="useStatistics" checked=$useStatistics label="plugins.generic.frontEndCache.useStatistics" translate="true"}
					{fbvElement type="checkbox" id="cacheCss" checked=$cacheCss label="plugins.generic.frontEndCache.cacheCss" translate="true"}
					{fbvElement type="checkbox" id="cacheLoggedInUsers" checked=$cacheLoggedInUsers label="plugins.generic.frontEndCache.cacheLoggedInUsers" translate="true"}
				{/fbvFormSection}
			</div>
			<div class="fec-ttl-row">
				{fbvFormSection label="plugins.generic.frontEndCache.timeToLiveInSeconds" for="timeToLiveInSeconds" required="true"}
					<div class="fec-ttl-controls">
						{fbvElement type="text" id="timeToLiveInSeconds" class="checkNumbers" value=$timeToLiveInSeconds required="true"}
						<div class="fec-ttl-presets">
							<span class="fec-ttl-presets-label">{translate key="plugins.generic.frontEndCache.ttlPresets"}</span>
							<button type="button" class="fec-preset-btn" data-ttl="300">5m</button>
							<button type="button" class="fec-preset-btn" data-ttl="3600">1h</button>
							<button type="button" class="fec-preset-btn" data-ttl="21600">6h</button>
							<button type="button" class="fec-preset-btn" data-ttl="86400">24h</button>
						</div>
					</div>
				{/fbvFormSection}
			</div>
		</div>

		<div class="fec-card">
			<div class="fec-card-head">
				<h3 class="fec-card-title">{translate key="plugins.generic.frontEndCache.routingRules"}</h3>
				<span class="fec-badge fec-rule-badge" data-custom-label="{translate key="plugins.generic.frontEndCache.preset.custom"|escape}">{translate key="plugins.generic.frontEndCache.preset.recommended"}</span>
			</div>
			<div class="fec-custom-pages-toggle">
				{fbvFormSection list="true"}
					{fbvElement type="checkbox" id="cacheCustomPages" checked=$cacheCustomPages label="plugins.generic.frontEndCache.cacheCustomPages" translate="true"}
				{/fbvFormSection}
			</div>
			<p class="fec-rule-help">{translate key="plugins.generic.frontEndCache.rulesPresetHelp"}</p>
			<div class="fec-rule-presets">
				<button type="button" class="fec-rule-preset" data-preset="recommended">
					<span class="fec-rule-preset-title">{translate key="plugins.generic.frontEndCache.preset.recommended"}</span>
					<span class="fec-rule-preset-desc">{translate key="plugins.generic.frontEndCache.preset.recommendedDesc"}</span>
				</button>
				<button type="button" class="fec-rule-preset" data-preset="aggressive">
					<span class="fec-rule-preset-title">{translate key="plugins.generic.frontEndCache.preset.aggressive"}</span>
					<span class="fec-rule-preset-desc">{translate key="plugins.generic.frontEndCache.preset.aggressiveDesc"}</span>
				</button>
				<button type="button" class="fec-rule-preset" data-preset="reading">
					<span class="fec-rule-preset-title">{translate key="plugins.generic.frontEndCache.preset.reading"}</span>
					<span class="fec-rule-preset-desc">{translate key="plugins.generic.frontEndCache.preset.readingDesc"}</span>
				</button>
				<button type="button" class="fec-rule-preset" data-preset="static">
					<span class="fec-rule-preset-title">{translate key="plugins.generic.frontEndCache.preset.static"}</span>
					<span class="fec-rule-preset-desc">{translate key="plugins.generic.frontEndCache.preset.staticDesc"}</span>
				</button>
			</div>
			<details class="fec-advanced-rules">
				<summary>{translate key="plugins.generic.frontEndCache.customizeRules"}</summary>
				<div class="fec-advanced-body">
					{fbvFormSection}
						{fbvElement type="keyword" id="cacheablePages" current=$cacheablePages label="plugins.generic.frontEndCache.cacheablePages"}
					{/fbvFormSection}
					{fbvFormSection}
						{fbvElement type="keyword" id="nonCacheableOperations" current=$nonCacheableOperations label="plugins.generic.frontEndCache.nonCacheableOperations"}
					{/fbvFormSection}
				</div>
			</details>
		</div>
	{/fbvFormArea}

	{fbvFormArea id="frontEndCacheContexts"}
		<div class="fec-card">
			<div class="fec-card-head">
				<h3 class="fec-card-title">{translate key="plugins.generic.frontEndCache.clearCacheInstruction"}</h3>
				<div class="fec-card-head-action">
					{fbvFormSection list="true"}
						{fbvElement type="checkbox" id="selectAllContexts" name="selectAllContexts" label="common.selectAll"}
					{/fbvFormSection}
				</div>
			</div>
			<div class="fec-context-grid">
				{fbvFormSection for="clearContexts[]" list="true"}
					{fbvElement type="checkboxgroup" name="clearContexts" id="clearContexts" from=$clearContextsOptions selected=$selectedClearContexts translate=false}
				{/fbvFormSection}
			</div>
		</div>
	{/fbvFormArea}

	{fbvFormButtons submitText="common.save"}
</form>
