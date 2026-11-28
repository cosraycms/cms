<?php

use function Cosray\escape;

// A user's account and the fields of its type. The form is the editor form:
// the same id, JSON transport, error marks and out-of-band save response.

$this->layout('layer/main');

$user = u($user);
$exists = (bool) $exists;
$locked = (bool) $locked;
$profile = (bool) $profile;
$roles = (array) u($roles);
$fields = (array) u($fields);
$locales = (array) u($locales);
$panelLocaleChoices = (array) u($panelLocaleChoices);
$panelRegionChoices = (array) u($panelRegionChoices);
$panelRegionAuto = u($panelRegionAuto ?? null);
$panelTimezoneChoices = (array) u($panelTimezoneChoices);
$panelTimezoneDefault = (string) $panelTimezoneDefault;
$formatExample = u($formatExample ?? null);
$deleteUrl = u($deleteUrl ?? null);
$notice = u($notice ?? null);
$system = (array) u($system);
$panelBase = (string) u($panelBase);
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT;
?>

<div class="cms-page cms-node cms-user">
	<header class="cms-page-head">
		<div class="cms-page-titles">
			<div class="cms-page-line">
				<nav class="cms-page-breadcrumb" aria-label="<?= escape(__('collection:breadcrumb')) ?>">
					<?php if ($profile): ?>
						<span><?= escape(__('user:profile')) ?></span>
					<?php else: ?>
						<a href="<?= escape((string) $listUrl) ?>"><?= escape(__('user:users')) ?></a>
						<span class="cms-page-sep" aria-hidden="true">/</span>
						<span><?= escape((string) $typeLabel) ?></span>
					<?php endif ?>
					<span class="cms-page-sep" aria-hidden="true">/</span>
				</nav>
				<h1><?= escape((string) $title) ?></h1>
				<?php if ($exists && !$user->active): ?>
					<span class="cms-status is-unpublished"><?= escape(__('user:inactive')) ?></span>
				<?php endif ?>
				<span id="editor-dirty" class="cms-status is-unsaved" hidden>
					<span class="cms-stage-mark" data-stage="mine" data-state="present"><?= \Cosray\Panel\Icon::render(
						\Cosray\Panel\NodeStatus::icon('mine'),
					) ?></span>
					<?= escape(__('editor:unsaved-changes')) ?>
				</span>
			</div>
		</div>

		<div class="cms-page-actions">
			<output id="editor-status" class="cms-node-status" role="status"></output>
			<?php if ($profile): ?>
				<a class="cms-button cms-button-secondary" href="<?= escape((string) $panelPath . '/profile/tokens') ?>">
					<?= escape(__('tokens:title')) ?>
				</a>
			<?php endif ?>
			<?php if (is_string($deleteUrl)): ?>
				<?php // Its own form: forms cannot nest. A refusal answers with the

				// out-of-band status and error box, success with a redirect. ?>
				<form
					method="post"
					action="<?= escape($deleteUrl) ?>"
					hx-swap="none"
					hx-confirm="<?= escape(__('user:delete-confirm')) ?>"
					data-confirm-action="<?= escape(__('editor:delete')) ?>"
					data-confirm-tone="danger"
					data-dirty-bypass>
					<?php $this->include('component/csrf') ?>
					<button class="cms-button cms-button-danger" type="submit">
						<?= \Cosray\Panel\Icon::render('trash3') ?>
						<?= escape(__('editor:delete')) ?>
					</button>
				</form>
			<?php endif ?>
			<button class="cms-button cms-button-primary" type="submit" form="node-editor-form" data-editor-submit>
				<?= \Cosray\Panel\Icon::render('floppy') ?>
				<?= escape(__('editor:save')) ?>
			</button>
		</div>
	</header>

	<form
		id="node-editor-form"
		class="cms-node-panes"
		method="post"
		action="<?= escape((string) $action) ?>"
		hx-swap="none"
		data-json-form
		novalidate>
		<?php $this->include('component/csrf') ?>
		<div class="cms-node-pane">
			<div class="cms-node-pane-scroll">
				<div class="cms-node-column">
					<?php if (is_string($notice)): ?>
						<?php $this->include('component/toast', ['kind' => 'success', 'message' => $notice]) ?>
					<?php endif ?>
					<div id="editor-errors" class="cms-errors" hidden></div>

					<div class="cms-node-sheet">
						<fieldset class="cms-fieldset" data-fieldset="account">
							<legend class="cms-fieldset-legend"><?= escape(__('user:account')) ?></legend>
							<div class="cms-fields cms-fieldset-fields">
								<?php $this->include('user/input', [
									'name' => 'email',
									'label' => __('user:email'),
									'type' => 'email',
									'value' => $user->email,
									'required' => true,
									// Another user's form must not take the editor's own data.
									'autocomplete' => $profile ? 'email' : 'off',
								]) ?>
								<?php $this->include('user/input', [
									'name' => 'username',
									'label' => __('user:username'),
									'value' => $user->username,
									'help' => __('user:username-help'),
									'autocomplete' => $profile ? 'username' : 'off',
								]) ?>
								<?php $this->include('user/input', [
									'name' => 'name',
									'label' => __('user:name'),
									'value' => $user->name ?? '',
									'autocomplete' => $profile ? 'name' : 'off',
								]) ?>
								<?php if (count($panelLocaleChoices) > 1): ?>
									<div class="cms-field" style="grid-column: span 50 / span 50" data-field="panel_locale">
										<label class="cms-field-label" for="user-panel-locale"><div><?= escape(
											__('user:panel-language'),
										) ?></div></label>
										<div class="cms-field-body">
											<div class="cms-field-control">
												<select class="cms-input" id="user-panel-locale" name="panel_locale">
													<option value=""><?= escape(__('user:panel-language-auto')) ?></option>
													<?php foreach ($panelLocaleChoices as $id => $label): ?>
														<option
															value="<?= escape((string) $id) ?>"
															<?= $user->panelLocale === $id ? 'selected' : '' ?>><?= escape((string) $label) ?></option>
													<?php endforeach ?>
												</select>
											</div>
										</div>
									</div>
								<?php endif ?>
								<div class="cms-field" style="grid-column: span 50 / span 50" data-field="panel_region">
									<label class="cms-field-label" for="user-panel-region"><div><?= escape(
										__('user:panel-region'),
									) ?></div></label>
									<div class="cms-field-body">
										<div class="cms-field-control">
											<select
												class="cms-input"
												id="user-panel-region"
												name="panel_region"
												<?= is_string($formatExample) ? 'aria-describedby="user-panel-region-example"' : '' ?>>
												<option value=""><?= escape(
													is_string($panelRegionAuto)
														? __('user:panel-region-auto', ['region' => $panelRegionAuto])
														: __('user:panel-language-auto'),
												) ?></option>
												<?php foreach ($panelRegionChoices as $code => $name): ?>
													<option
														value="<?= escape((string) $code) ?>"
														<?= $user->panelRegion === (string) $code ? 'selected' : '' ?>><?= escape((string) $name) ?></option>
												<?php endforeach ?>
											</select>
										</div>
										<?php if (is_string($formatExample)): ?>
											<div class="cms-field-description" id="user-panel-region-example"><?= escape(
												__('user:panel-format-example', ['example' => $formatExample]),
											) ?></div>
										<?php endif ?>
									</div>
								</div>
								<div class="cms-field" style="grid-column: span 50 / span 50" data-field="panel_timezone">
									<label class="cms-field-label" for="user-panel-timezone"><div><?= escape(
										__('user:panel-timezone'),
									) ?></div></label>
									<div class="cms-field-body">
										<div class="cms-field-control">
											<select class="cms-input" id="user-panel-timezone" name="panel_timezone" data-timezone>
												<option value="" data-zone="<?= escape($panelTimezoneDefault) ?>"><?= escape(
													__('user:panel-timezone-default', ['timezone' => $panelTimezoneDefault]),
												) ?></option>
												<?php foreach ($panelTimezoneChoices as $area => $zones): ?>
													<optgroup label="<?= escape((string) $area) ?>">
														<?php foreach ((array) $zones as $zone => $city): ?>
															<option
																value="<?= escape((string) $zone) ?>"
																<?= $user->panelTimezone === (string) $zone ? 'selected' : '' ?>><?= escape(
																(string) $city,
															) ?></option>
														<?php endforeach ?>
													</optgroup>
												<?php endforeach ?>
											</select>
										</div>
										<button type="button" class="cms-button cms-button-secondary cms-button-small" data-timezone-browser hidden></button>
									</div>
								</div>
								<?php if ($profile): ?>
									<?php $this->include('user/input', [
										'name' => 'current_password',
										'label' => __('user:current-password'),
										'type' => 'password',
										'autocomplete' => 'current-password',
										'help' => __('user:current-password-help'),
										'width' => 100,
									]) ?>
								<?php endif ?>
								<?php $this->include('user/input', [
									'name' => 'password',
									'label' => $exists ? __('user:new-password') : __('user:password'),
									'type' => 'password',
									'required' => !$exists,
									'autocomplete' => 'new-password',
									'help' => $exists ? __('user:password-keep-help') : __('user:password-help'),
								]) ?>
								<?php $this->include('user/input', [
									'name' => 'password_repeat',
									'label' => __('user:password-repeat'),
									'type' => 'password',
									'required' => !$exists,
									'autocomplete' => 'new-password',
								]) ?>
							</div>
						</fieldset>
					</div>

					<?php if ($fields['fields'] !== []): ?>
						<?php $this->include('field/sheet', [
							'fields' => $fields['fields'],
							'fieldsets' => $fields['fieldsets'],
							'content' => $fields['content'],
							'locales' => $locales,
							'defaultLocale' => $defaultLocale,
							'uid' => $user->uid,
						]) ?>
					<?php endif ?>
				</div>
			</div>
		</div>

		<?php if (!$profile): ?>
			<?php $this->include('user/inspector', [
				'user' => $user,
				'roles' => $roles,
				'locked' => $locked,
				'collapsed' => u($panelCookie)->is('inspector', 'collapsed'),
			]) ?>
		<?php endif ?>

		<?php // Truncation sentinel, the last control in the form; see the node editor. ?>
		<input type="hidden" name="_complete" value="1" />
	</form>

	<script id="cosray-system-data" type="application/json"><?= json_encode(
		['panel' => $panelBase, 'system' => $system],
		$jsonFlags,
	) ?></script>
</div>
