# Panel styles

This guide explains the current CSS approach and the constraints worth checking when changing it. Naming, component boundaries, layout, and visual choices are working conventions, not a frozen design system. Experiments may depart from them; assess the result in real screens and the live styleguide rather than treating consistency with this document as the acceptance test.

The stylesheets in [panel/styles/](../panel/styles/) describe the implementation. [tokens.css](../panel/styles/tokens.css) is the token list; the styleguide renders those tokens and component states directly.

## Cascade layers

[layer/document.php](../panel/views/layer/document.php) declares the order before styles load:

```css
@layer tokens, reset, panel, plugin, theme;
```

`tokens` holds design values, `reset` browser normalization, and `panel` built-in components. Plugin CSS uses `plugin`; stylesheets configured through `panel.theme` use `theme`. Layer order beats specificity for normal declarations, allowing project themes to override panel styles without a selector arms race. Unlayered rules and `!important` have different cascade behavior; consider that when debugging an override.

## Tokens and theming

The current tokens have three roles:

- Primitives: palette, spacing, radius, and type-scale values used internally.
- Semantic tokens: values such as `--cms-color-surface`, `--cms-color-text`, and `--cms-color-accent`.
- Component tokens: values such as `--cms-button-primary-bg` and `--cms-sidebar-width`.

Semantic and component tokens are the preferred project override points, but names and boundaries may still change before release. Prefer them over copying palette values into components: a literal light background can defeat dark mode even when everything around it follows the theme.

```css
/* A stylesheet listed under panel.theme. */
@layer theme {
	:root {
		--cms-color-accent: #1f3f72;
		--cms-color-text-on-accent: white;
		--cms-font-family: "Example Sans", ui-sans-serif, system-ui, sans-serif;
	}
}
```

An [embedded editor](api.md#embedded-editing) renders with `data-embedded` on `<html>`, its dialogs and toasts included, so a theme can style only the editors another application frames, for instance to match that application, and leave the panel as it is: write `html[data-embedded]` in place of `:root`. Its value is `fit` where the application sizes the frame to the editor's height, which makes a viewport unit there a share of the editor's own height.

Self-hosted fonts need their `@font-face` declarations as well. Check foreground/background pairs together in both themes. A fixed override applies to both; use `light-dark()` when they need different values.

Keep ordinary raw palette values in `tokens.css` where practical. Fixed-color contexts such as a scrim, arbitrary media, or a document preview need their own judgment. Code controls have `--cms-code-*` tokens for their intentionally dark presentation. Mix hover colors against semantic tokens rather than literal white or black so the direction works in both themes.

### Dark theme and contrast

`color-scheme: light dark` lets `light-dark()` tokens follow the operating system. `data-theme="light"` or `"dark"` on `<html>` forces a scheme: the masthead's theme toggle keeps a choice that differs from the system in the panel cookie (`src/Panel/Cookie.php`), and the server renders it on every page; an embedded editor takes the `scheme` its handoff names; the styleguide forces one with `?theme=`. A component-level `color-scheme` declaration can pin inherited tokens and native controls to one theme; use it only when that local change is intended.

A project can restrict the entire panel to one scheme:

```css
@layer theme {
	:root {
		color-scheme: light;
	}
}
```

This also outranks the styleguide's theme toggle. Theme overrides of border and text tokens can replace the panel's `prefers-contrast: more` adjustments, so verify that mode separately.

Text needs 4.5:1 against its background in the default mode, not only under `prefers-contrast: more`: `--cms-color-text-subtle` is the quietest text color and reaches it on every surface, hover and selected backgrounds included. `--cms-color-text-faint` reaches 3:1 and is for icons, grips, separators and scrollbar thumbs only.

In forced-color modes, shadows and gradients can disappear. Focus and state must remain recognizable without them. Existing controls retain a transparent outline that the system can paint; replacing it with `outline: none` would lose that fallback. System color keywords such as `Canvas`, `ButtonText`, and `Highlight` are appropriate for explicit forced-color adjustments.

### Shared controls and depth

`.cms-input`, `.cms-select`, and `.cms-textarea` provide the standard border, fill, focus, and state styling. `--cms-control-height` coordinates normal control density. Reuse these for ordinary controls; a different presentation, such as a bare block editor, may override them deliberately. Check read-only values remain readable/selectable, disabled states remain distinguishable, and icon-only actions have accessible names.

Depth uses the `--cms-shadow-*`, `--cms-gradient-raised`, and `--cms-pane-shadow` tokens. A flat theme can remove them. Gradients live in `background-image` so a hover can change the background color underneath; removing a control's border and fill may also require removing its shadow.

### Stage marks

A node's status marks (online or offline, the editorial draft, the user's unsaved changes) appear as icons or dots in the editor head, filters, and the status tab, and in lists, which show the unsaved changes as a pill of their colour holding their mark; the head, lists and the status tab join them by lines, a list its pill too. Each icon is a `cms-stage-mark` ([status.css](../panel/styles/status.css)), sized by the `--size` of whatever holds it. The `--cms-color-stage-*` tokens colour them everywhere:

- `main`, `draft`, `mine`, and `problem` colour a stage that holds something.
- `idle` colours an empty stage's icon, `offline` the ring with a slash of a main version that is not published, grey like `idle` unless a theme sets it. Dots show the latter as a ring.
- Each of these six has an `-ink` variant for the icon drawn on its circle: white on a stage's solid colour in light mode (dark yellow on the draft's), the stage's own colour in dark mode.
- `empty` fills the dot of an empty stage and draws the lines between stages.

The `--cms-stage-*` tokens shape them:

- `mark-size` and `mark-size-sm` size the icons (head and lists), `dot-size` the dots.
- An icon that holds something is a solid circle in its stage's colour in light mode, and in dark mode a wash of it, `fill-dark` strong. `tint` sets the wash behind an empty stage's icon.
- A halo rings every stage that holds something. `halo` sets an icon's ring width as a share of its size, rounded to whole pixels; `halo-strength` and `halo-strength-dark` how much colour it shows in each mode. Dots have a fixed `dot-halo` width and `dot-halo-strength`.
- `halo-gap` and `dot-halo-gap` move the ring off the mark, and `halo-color` gives every ring one colour instead of each stage's own. Neighbouring marks move apart by the halo's reach.

```css
@layer theme {
	:root {
		--cms-stage-halo: 0.1;
		--cms-stage-halo-gap: 1.5px;
		--cms-stage-dot-halo-gap: 1.5px;
		--cms-color-stage-mine: light-dark(#c2410c, #fdba74);
	}
}
```

Sizes, gaps and the dots' halo width need units, also when zero, because they are used in `calc()`; an icon's `halo` is a plain number. The editor head's tooltip is dark in both themes and draws its marks with the dark theme's values. The styleguide's status section shows each look, also with a few of these tokens set.

## Class names

Every class the panel defines or looks up starts with `cms-` and names its component: the root is `cms-<component>`, a part `cms-<component>-<part>`, and a variant `cms-<component>-<variant>`. States stay short as `is-`/`has-` classes, always beside a component's class. Rules for parts nest under their root:

```css
.cms-list {
	& .cms-list-row {
		&.is-selected {
			background: var(--cms-color-selected);
		}
	}
}
```

```html
<button class="cms-button cms-button-primary cms-button-small">Save</button>
```

Panel markup may meet a site's stylesheet, and components nest inside each other, so a short part name such as `.row` or `.title` would match far beyond its own component. A part keeps its component's name however deep it sits; a part that grows parts of its own and appears elsewhere becomes a component with its own root. Utilities follow the same prefix, such as `cms-sr-only`.

Stylesheets group related components by area, such as [shell.css](../panel/styles/shell.css) or [media-field.css](../panel/styles/media-field.css), and each component's rules sit together in exactly one of them. File names need no prefix, as nothing outside the panel meets them; [panel.css](../panel/styles/panel.css) imports them in cascade order.

Classes that third-party code sets, such as ProseMirror's and the code editor's syntax tokens, keep their names. The site's block rendering starts its classes with `cosray-` by default, so `cms-` belongs to the panel alone: the blocks field is `cms-blocks-editor` and each of its blocks a `cms-block`. [class-names.test.ts](../panel/tests/class-names.test.ts) checks the rule in the panel's stylesheets, views and scripts and lists the foreign classes each may use.

Prefer shallow selectors. Element selectors are useful where the markup is owned; classes help when a part varies or needs a behavior hook. Local custom properties suit value variations, but extra selectors or a component of its own can be clearer for structural differences.

Markup that changes place keeps one form. A block of the blocks canvas renders the same on the field's grid and as a part of a split, because splitting and removing parts move blocks between the two; its place-dependent controls — the inserter, the resize edges, the action menu's entries, the settings dialog's layout numbers — list the places they serve in `data-places` (`block`, `columns`, `rows`), and [blocks.css](../panel/styles/blocks.css) shows them from where the block sits: on the field's grid (`.cms-blocks-editor-grid > .cms-block`), or among the parts (`.cms-block-parts > .cms-block`) of a split (`.cms-block.is-split`) whose `data-split` names the direction. The split's own chrome carries no places.

## Layout and scrolling

The current shell uses bounded, independently scrolling regions on larger screens and document scrolling on small or short viewports. See [shell.css](../panel/styles/shell.css), with the page frame, and each area stylesheet for actual breakpoints and pane geometry rather than maintaining another numeric specification here.

That compact layout has one condition: a script in the head of [layer/document.php](../panel/views/layer/document.php) sets `data-compact` on `<html>` from one media query before the first paint, and keeps it current. Stylesheets write `:where(html[data-compact]) {…}`, or `:where(html[data-compact]) & {…}` inside a rule, in place of a media query, and scripts read the attribute; `:where()` keeps the specificity a media query had. An [embedded editor](api.md#embedded-editing) whose host fits the frame to its content is as low as its layout makes it, so there the width alone decides.

Constraints to consider when trying another layout:

- A flex scroller and its flex ancestors need `min-height: 0` to shrink; otherwise content can grow instead of scrolling.
- Nested scrollers interact with mobile address bars and on-screen keyboards. Test short viewports as well as narrow ones.
- A scrollable region needs a keyboard path into its content. Add a focus target when none exists, not an extra empty tab stop ahead of already focusable controls.
- Container queries fit components whose available width changes with surrounding rails; viewport queries fit shell-level decisions. These are useful defaults, not a restriction on additional breakpoints.
- Shared pane tokens coordinate edges where screens meet the frame. Changing the shell may require changing their consumers together.

[scroll.js](../panel/src/behaviors/scroll.js) preserves collection-list position across a tree swap. Account for navigation, expanded trees, and focus restoration when changing scroll ownership.

## Action menus

Built-in PHP and script-built action menus use `.cms-action-menu` with `popover="auto"` and `data-action-menu`. Triggers use `type="button"`, `popovertarget`, and `aria-haspopup="menu"`. Keep a menu beside its trigger inside the owning form; top-layer painting avoids clipping without reparenting controls out of their submission context.

[The shared behavior](../panel/src/lib/action-menu.js) supplies expanded state, naming, keyboard movement, focus restoration, and placement. `data-align` accepts `start`, `end`, or `center`; `--width` changes the menu width. A trigger carrying `data-menu-inside` gets the menu inside its own box when there is room: centred, with the top edge at the trigger's middle so the first choice sits under a centred mark, or centred outright when the lower half is too short; a smaller trigger gets the usual placement below or above. Items hold icons and text; an icon from outside the panel's set, such as a block type's, sits in a `.cms-action-menu-icon`. `hr` separates groups, native `disabled` or `aria-disabled="true"` marks unavailable actions, `.cms-action-menu-danger` destructive actions, which turn red under the pointer or keyboard focus only, as a delete button does, and `.is-active` a selected choice.

Activation closes the menu before the consumer handler runs, so opening a dialog or focusing new content is not undone by later cleanup. An item may be a submit button with a `form` attribute; its submitter name/value still reaches the server. `.cms-split-button` pairs a default action with alternatives behind its `.cms-split-button-toggle`; use a single menu trigger when there is no useful default action.

These hooks describe the current shared behavior. If changing the markup, update its PHP and JavaScript consumers together and verify the [keyboard behavior](panel-keyboard.md#action-menus).

## Dialogs

Every panel dialog is a `.cms-modal`, a native dialog with `.cms-modal-header`, `.cms-modal-title`, `.cms-modal-body` and an optional `.cms-modal-footer`; `data-size` selects `compact`, `wide` or `stage`. [Modal lifecycle](controls.md#modal-controls) documents cancellation, cleanup, ownership and focus. There are three ways to one, by what it holds:

- A question before an action on a form or link: `hx-confirm` with the question, plus `data-confirm-action` for the button's label and `data-confirm-tone="danger"` when the action destroys something; `data-confirm-title` titles the dialog when the action alone does not. A global handler asks it in a panel dialog before htmx sends the request.
- A question at the button that asks it: a `popover` marked `data-confirm`, named by the button's `popovertarget`, with `role="dialog"` and a title for `aria-labelledby`. [confirm.js](../panel/src/behaviors/confirm.js) places it below or above the button, at its end with `data-align="end"`, focuses the element marked `data-confirm-focus`, and closes it on `data-confirm-cancel` or its submit button. Use it where the question shows what the action takes along, as applying and discarding in the node editor do.
- A question or notice from a script: `confirm()` and `alert()` of [modal.js](../panel/src/lib/modal.js), which resolve with the answer. `question(element, message)` reads the same `data-confirm-*` attributes, so a script-driven action is annotated like an `hx-confirm` one. `frame()` and `button()` build the parts of other script-built dialogs, which `openModal()` mounts.
- Content rendered on the server, such as settings or a gated bulk action: the [dialog component](../panel/views/component/dialog.php) with a `title`, an optional `size`, and a `name` that becomes `data-dialog`; its slot holds the body and footer. A button with `data-dialog-open` naming it opens the nearest dialog of that name, the first an ancestor holds as a direct child, so a block's settings button reaches its own dialog and not the field's around it.

A footer puts Cancel (`cms-button-secondary`) first and the action last: `cms-button-primary`, or `cms-button-danger cms-button-solid` when it destroys something. Label the action with what it does, such as Delete or Discard changes, never OK or Yes. A destructive question starts on Cancel, any other on its action; Escape, the backdrop and the close button always cancel.

## Toasts

A toast reports an event that has no place of its own on the page: a finished upload, a refused action, a background failure. State that belongs to a place stays there, such as the editor's save state in its head or validation errors at their fields. Toasts gather in the document's `#cms-toasts` live region; [toast.js](../panel/src/lib/toast.js) shows successes and notes for five seconds, paused under the pointer or focus, and keeps warnings and errors until closed. Toasts raised while a modal dialog is open wait until it closes or leaves the document.

A toast can carry one action, such as opening the [history](controls.md#editor-status) at a version. It is announced with the message but takes no focus. Such a toast lingers twice as long, ten seconds, paused under the pointer or focus like any other, as the action is a shortcut: what it opens is reachable from the page too. Using the action closes the toast and returns focus to where it was before it reached the toast.

- From a script: `toast(kind, message)` of toast.js, with `success`, `info`, `warning` or `error`. Element controls reach it through the [bridge](controls.md#the-windowcosray-bridge).
- From a response: include [component/toast](../panel/views/component/toast.php) with `kind`, `message` and, optionally, an `action` with its `label` and the button's `attributes`. It appends a plain `data-toast` element to the region out of band, which toast.js turns into a toast after the swap; on a full page load, toast.js moves it into the region first. A route whose response is only a toast renders the `toast` view.
- Across a redirect: the action adds a `notice` query param, which the page it leads to turns into toasts and [bulk.js](../panel/src/behaviors/bulk.js) strips from the address. Collections read `key:count` pairs, such as the bulk results or `deleted:1` after a delete in the editor; users and menus read one key each. A notice that offers an action, such as undoing a menu move, stays a banner on the page.

## Shared shells and fields

`.cms-tabs` and [tabs.js](../panel/src/behaviors/tabs.js) provide tab selection with labelled panels and roving focus. Built-in icons come from [panel/icons/](../panel/icons/README.md) through PHP and JavaScript adapters; put an accessible name on the action rather than its decorative SVG.

Field grids align neighboring controls while descriptions and errors remain associated with their own field. [Fallback previews](controls.md#content-language-and-fallback-previews) are display-only: visual experiments must preserve the distinction between a preview and the editable target value, including a usable focus path.

## Styleguide

`{panel.path}/styleguide` is available when `app.debug` is enabled, behind panel authentication. It is a laboratory for current components and difficult states, not a visual specification that every experiment must preserve.

`?section=<key>` isolates a section and `?theme=light|dark` selects a theme. `data-section` and `data-sample` hooks make states addressable for browser checks. Tokens are read from the stylesheet; existing component samples render shared partials where possible, avoiding copies that silently drift.

Add samples when they help expose a meaningful state or compare alternatives. Check empty, error, disabled, read-only, long-content, narrow-viewport, light/dark, and keyboard states as relevant. A successful experiment can change the shared component and its samples together; it does not need a new permanent rule to justify it.
