# Editor controls

This reference describes the current boundary between PHP field definitions, server-rendered forms, and custom elements. It is not a fixed panel design: presentation can evolve while preserving correct submission, accessible interaction, and stored values.

[Field\Control](../src/Field/Control.php) describes a field's editor as `{name, props}`. Primitive and structural controls render through [Boiler views](../panel/views/field/); named rich controls resolve through the registry to custom elements inside a form-associated `<cosray-host>`. Labels, descriptions, required state, translation, and layout come from field properties rather than the control descriptor.

## Value shapes

Fields persist locale maps: `zxx` is neutral; translated values use configured locale IDs. The field's `structure()` and validation shape define the actual payload.

| Control | Value per locale |
| --- | --- |
| `text`, `textarea`, `hidden`, `iframe` | String |
| `number` | Number or exact decimal string |
| `checkbox` | Boolean, or boolean/null when nullable |
| `option` | Option value; select or radio presentation |
| `date`, `time` | Local date or time string |
| `datetime` | UTC RFC 3339 instant |
| `color` | Lowercase `#rrggbb` string |
| `youtube` | Video ID |
| `group` | Object of sub-control values under `zxx` |
| `repeater` | List of item values under `zxx` |
| `link` | `{href \| node \| asset, target?, rel?}` or null |
| `entries` | List of `{uid, type, fields}` under `zxx` |
| `blocks` | List of typed rows with layout; see [Blocks](blocks.md#stored-shape) |
| `element` | Whatever the field defines |

Named built-ins resolve to the `cosray-code`, `cosray-richtext`, `cosray-image`, `cosray-file`, `cosray-video`, `cosray-reference`, and `cosray-link` elements. Code values are strings with syntax in field meta; `#[Syntax]` lists the syntaxes a code field offers, the first being the default, and [CodeSyntaxes](../src/Field/CodeSyntaxes.php) names the ones the editor supports: aliases such as `js` become their key, and any other name fails when the field is built. richtext uses the [structured format](richtext-format.md); media values are `{uid, meta?}` lists; references are ordered neutral `{uid}` lists. [Media](media.md) explains catalog lookup and metadata fallback.

`DateTime` writes normalize offsets to UTC whole seconds. The panel converts between that instant and `datetime-local` input using `meta.timezone`, defaulting to UTC. `Date` and `Time` do not carry offsets. The YouTube control accepts a URL or video ID through **Add video** or Enter, then shows a player from `youtube-nocookie.com` without autoplay. **Replace video** immediately clears the current selection and returns to the empty input. Adding another video uses the same **Add video** or Enter action as a fresh field. Only the selected ID is submitted, never a pasted URL or an unconfirmed draft. The aspect ratio uses positive whole numbers. Missing dimensions and invalid dimensions in older content fall back to 16 for width and 9 for height. Loading the player contacts YouTube; the privacy-enhanced origin does not eliminate third-party requests.

### Numeric fields

Use `Number` for native PHP integers and floats. Use `Decimal` for exact quantities and prices. Both accept fractions; clearing an optional field sets it to null.

`Decimal` stores a string. The value object's `value` property and `raw()` return a [`Brick\Math\BigDecimal`](https://github.com/brick/math) or null. String rendering and the [resolved API](api.md#resolved-values) use plain decimal notation and preserve fractional trailing zeros. For a field declared as `private \Cosray\Field\Decimal $price;`:

```php
$price = $product->price;

if ($price !== null) {
    $gross = $price->raw()->multipliedBy('1.19');
    echo $price->currency('EUR');
}
```

Pass a decimal string, an integer or a `BigDecimal` when writing values in PHP. Floats are rejected because their original digits cannot be recovered. The editor uses a text input with a decimal keyboard hint so the browser cannot round or discard the input. Use a decimal point without grouping. Exponents are accepted; the input and its expanded form are each limited to 10,000 digits. The `min` and `max` validators compare exact decimals.

`localize()` and `currency()` show at least two fractional digits by default. Pass `digits: null` for the locale or currency minimum. Neither method rounds extra digits away. For a fixed scale, round explicitly, for example `$gross->toScale(2, \Brick\Math\RoundingMode::HalfEven)`.

For frequent calculations with `Decimal` fields, install the GMP or BCMath PHP extension. `brick/math` automatically uses GMP first, then BCMath if GMP is unavailable. Without either extension, it uses pure PHP with the same precision.

### Groups, repeaters, and fieldsets

`Control::group()` and `Control::repeater()` currently support neutral primitive sub-controls. Group parts can carry width percentages. Embedded fieldsets are separate schema layout metadata: field names stay flat and controls need no embedded-object behavior. Entries and block rows reuse those field declarations. See [embedded fields](content.md#embedded-fields).

### Reference fields

`#[Pick]` determines the eligible set server-side. The picker searches titles across that set and pages results; it does not accept client-defined eligibility rules.

`#[Limit(max: 1)]` gives a single choice. Typing changes the search, not the reference; selecting replaces it, clearing removes it, and dismissing restores the selected title. Multiple-reference fields keep a list of selected values, omit them from search choices, and stop accepting new ones at the limit. Loading, errors/retry, no eligible entries, and no search matches are distinct states. See [keyboard behavior](panel-keyboard.md#reference-fields) and [Reference](../src/Field/Reference.php).

### Checkbox fields

`Cosray\Field\Checkbox` is two-state by default. `#[Nullable]` allows explicit null, presented as Not set/Yes/No. `#[StateLabels]` customizes translated labels without changing stored values:

```php
use Cosray\Field\Checkbox;
use Cosray\Schema\Nullable;
use Cosray\Schema\StateLabels;

#[Nullable, StateLabels(true: 'Enabled', false: 'Disabled', null: 'Automatic')]
public Checkbox $enabled;
```

New ordinary fields default to false, nullable ones to null; `#[DefaultValue]` overrides creation defaults. `structure()` applies a default, whereas `structure(null)` preserves explicit null on a nullable field. Blueprint and nested row values also distinguish omission from explicit null. An omitted patch leaves the value untouched; an explicit null clears it.

`Value\Boolean::raw()` and `json()` preserve null for nullable fields. `isset()` is false for null but true for a stored false. Ordinary fields retain their two-state read behavior, including a stored null read as false. Consumers opting into nullable values must handle `bool|null`.

A required checkbox accepts false: requiring an answer is different from requiring consent. `#[Nullable, Required]` rejects null/missing values. `Nullable` and `StateLabels` currently apply only to Checkbox fields. `#[When]` still treats false and null alike as empty. See [Checkbox](../src/Field/Checkbox.php) and its tests for defaults and validation.

### Option fields

`Cosray\Field\Option` stores one of the values `#[Options]` declares, shown as a select. List the values, or key labels by value; labels are translated, plain values show as they are:

```php
use Cosray\Field\Option;
use Cosray\Schema\Options;

#[Options(['small' => 'Small', 'large' => 'Large'])]
public Option $size;
```

A list such as `['small', 'large']` uses each value as its label. Keys count as values only when the array is not a list, so keyed numeric values must not start at `0` in sequence; give those as `['value' => '0', 'label' => 'None']` entries instead.

A template prints the stored value, `large`; `$node->size->label()` returns its label, translated, `Large`, or the value itself where the field no longer gives it one. A [text column](content.md#columns-and-panel-ordering) over an option field shows the label.

### Color fields

`Cosray\Field\Color` holds an untranslated hex color. Writes accept three or six hex digits, with or without `#`, and store them as lowercase `#rrggbb`; alpha, color names and other CSS notations fail validation. Reading returns an empty string unless the stored text is such a color, so a template can place the value in a `style` attribute or custom property:

```php
use Cosray\Field\Color;

public Color $accent;
```

```php
<section style="--accent: <?= $node->accent ?>">
```

The panel shows a swatch that opens the browser's color picker beside a hex input. The input carries the value, so the field can stay empty; a native color input alone always submits a color. See [Value\Color](../src/Value/Color.php).

`#[Options]` adds a palette of predefined colors beside the free input. As with [option fields](#option-fields), key the names by hex color or list the colors without names:

```php
use Cosray\Field\Color;
use Cosray\Schema\Options;

#[Options([
	'#e30613' => 'Brand red',
	'#1d1d1b' => 'Anthracite',
])]
public Color $accent;
```

Names are translated like other option labels and show as the swatch's accessible name and tooltip. Palette colors must be hex colors and are normalized like stored values. The field stores the chosen hex, not the name, and still accepts any other color, so changing the palette leaves stored content unchanged. `label()` returns the name of the stored color, or an empty string when the palette does not name it:

```php
<span class="badge" style="--accent: <?= $node->accent ?>"><?= $node->accent->label() ?></span>
```

### Content language and fallback previews

One content-language selection switches translated fields across the screen, including nested entries and blocks. It is editor state, not stored content: changing it does not mark the form dirty. The browser remembers the choice, and the next editor opens in it, except that a new node opens in the default locale, where its required values go, and an editor address with `?locale=` opens in the locale it names. Dialogs can mirror it by dispatching a bubbling `content-locale:select` event with `detail.locale`.

An empty selected translation previews the first non-empty value in its configured fallback chain, then `zxx`. The preview is separate from the editable value and identifies its source locale. Image metadata can additionally fall back to catalog metadata. Native text, richtext, code, and media controls use different presentation mechanisms; asymmetric block previews are inert.

Switching language, focusing or blurring, cancelling a dialog, and saving another field must not copy fallback content into the selected locale. Adding media or a block operates on the target's own list. Custom controls receive `locales.all[].fallback` and own their empty-value test and preview UI; resolving a fallback for display is not a value change.

### Richtext tools

Tool selection resolves from the field's `#[Tools(...)]`, then `richtext.tools`, then `Tool::DEFAULT`. The selection replaces rather than extends the default. Preset arrays can appear alongside enum cases in the attribute:

```php
use Cosray\Schema\Tool;
use Cosray\Schema\Tools;

#[Tools(Tool::DEFAULT, Tool::Align, Tool::Source)]
public RichText $body;
```

Inside a block, resolution is the block type property's own `#[Tools]`, then the blocks field's `#[Tools]`, then `Tool::INLINE`. Project toolbar settings do not override that block default. The built-in text block declares `Tool::DEFAULT` of its own, so it offers headings.

The tools decide the menu. A set with a tool that changes the document's structure (headings, alignment, lists, quotes, rules, images, line breaks, the source view) gets a toolbar, because those commands act without a selection. A set of marks only (bold, italic, strike, sub- and superscript, link, clear) gets a bubble over the selection instead, and typing in it never starts a list or heading. Undo and redo do not decide: a toolbar shows them, the bubble leaves them to the keyboard. Configured text styles show in either menu, paragraph classes only in a toolbar. In a block the toolbar shows while the text has focus, docked above it and over whatever is there, clear of the block's own tools and inside the field, and it stays at the pane's top while a long text scrolls past.

The tools also decide what pasting, dropping and typing bring in. A heading takes the nearest level on offer or becomes a paragraph; lists and quotes without their tool leave their paragraphs, a code block becomes paragraphs, and rules and images without their tool are dropped. Marks without a tool go, underline and inline code always, as do paragraph classes and text styles the project does not declare and alignment without its tool; line breaks stay. Shortcuts such as typing `##` and a space, or Ctrl+B, work only for what the field offers, and HTML typed into the source view is read the same way. Stored content keeps what it has, so removing a tool loses nothing.

A `RichLine` is one line of formatted text, for a subtitle or a teaser line:

```php
use Cosray\Field\RichLine;

#[Tools(Tool::Bold, Tool::Italic, Tool::Link)]
protected RichLine $subtitle;
```

It stores a richtext document of one paragraph of text, in the same envelope, and the writer refuses anything more. It looks like a text input and formats through the bubble: Enter does nothing, a paste lands on the line with its marks, and a stored document of several paragraphs opens as one line. It keeps only the tools that mark text, `Tool::MINIMAL` without a list of its own; the project's `richtext.tools` does not reach it. It renders without a `<p>`, so a template can put it into a heading.

[Tool](../src/Schema/Tool.php) defines the vocabulary and presets. Paragraph-class and text-style choices come from `richtext.classes` and `richtext.styles`, independently of the tool set. Hiding a tool does not remove its stored content semantics.

### Link fields

The link control shows where a link points, a page by its title and a file by its name, with buttons to add, change or remove it. Adding and changing open the link dialog richtext and images use, with tabs for an address, a page, images and files, a new-tab option and the `rel` additions. A translated link edits the selected content language and shows the target an empty language falls back to. See [Field\Link](../src/Field/Link.php).

## Entries

An Entries field is a server-rendered typed repeater. Allowed schemas supply row templates; client-side behavior stamps, removes, reorders, and renumbers rows. Element controls upgrade in inserted rows just as on a full page load.

```text
content[f][value][zxx][i][uid]
content[f][value][zxx][i][type]
content[f][value][zxx][i][fields][sub][value][lo]
content[f][value][zxx][i][fields][sub][json]
content[f][value][zxx][i][fields][sub][meta][key][lo]
```

Row UIDs match submitted rows to stored rows across reordering. They are internal 13-character IDs, independent of node/asset UID configuration. Submission order is row order; missing rows are deleted and disallowed row types dropped. Surviving sub-fields are patched individually. Unlike top-level node content, unknown stored field keys inside entry rows do not survive validation; additional persistent values belong in declared fields or supported meta.

Rows currently have collapsible summaries derived from their fields; [EntrySummary](../src/Panel/EntrySummary.php) defines that selection. This presentation is independent of their storage contract. Nested typed repeaters are not supported, and sub-field `#[When]` conditions are not emitted for the editor.

## Field meta

Native fields can expose metadata through `metaControl()`:

```php
public function metaControl(): ?Control
{
    return Control::group([
        ['key' => 'cssClass', 'label' => 'CSS class', 'control' => Control::text()],
    ]);
}
```

Values submit as `content[field][meta][key][zxx]`. Unknown meta keys survive the merge patch. A block can host its sub-fields' meta controls in its settings dialog rather than in the inline content.

Elements report optional field meta alongside value through `cosray-change`; the field's `metaShape()` validates it. Gallery ratio/crop settings are one example.

## Save transport

Every control participates in the editor form through its name; element hosts contribute a `[json]` leaf. At submit time, [form-json.js](../panel/src/lib/form-json.js) encodes the collected bracket names into a single nested JSON body. Its parsing follows PHP's `parse_str()` for generated names, with shared cases in [contract/form-names.json](../contract/form-names.json).

This avoids `max_input_vars` silently truncating a large urlencoded form. Because row lists are replaced on save, truncation could delete content. Both JSON and supported urlencoded submissions require `_complete: "1"`, rendered as the form's final control; the server refuses a body without it.

[FormPatch](../src/Panel/FormPatch.php) merges values into stored content. `#[Immutable]` fields are ignored on save; their editors should expose reading rather than offer changes that will be discarded. Preserve submission semantics when experimenting with form layout or state management.

## Editor status

One class, [Panel\NodeStatus](../src/Panel/NodeStatus.php), derives a node's status for the editor and the lists: online or offline, and online with a draft, the changes saved for later that only a published node holds. A record has no publication and is saved. Beside the status stand the current user's unsaved edits, kept as an autosave. A conflict is an autosave that started from another revision than the working one. Every type is worded alike, online or offline.

- The head shows the status as marks, [component/status-dots](../panel/views/component/status-dots.php), tinted in their colour and joined by lines: a green check while online and a ring with a slash while offline, then the draft and the unsaved edits only while they exist, the edits as a larger mark with "!" while they conflict or fail to save. It is a button whose tooltip and accessible name spell them out and which opens the inspector's status tab. Times there, in the status tab and in the lists are as short as they stay clear: a day of this year without the year, today and yesterday also by name before their date, such as "today, 11/29, 1:00 PM". Beside the breadcrumb and the title come the actions: a menu to take the node offline, open its [history](#history-in-the-editor), duplicate or delete, the preview with a menu that also opens the page on the website, and the buttons of [node/actions](../panel/views/node/actions.php). A published node of a type with drafts offers Save as draft, or Save draft once one exists, and Publish, or Publish changes with a draft; every other node offers Save, which writes the main version, and an unpublished one Publish too. A published node without drafts has only Save, which goes live. Save needs edits of the user's; Publish takes the draft and the unsaved edits along and asks nothing, and on a published node waits for edits or a draft. The menu beside Publish holds the [publish options](application.md#status-notes-and-publish-options) of sites and plugins and, with a draft, Discard draft.
- The status tab, [node/status](../panel/views/node/status.php), is the inspector's first tab and named after the node's type, such as Page, cut short with an ellipsis where the tabs lack the room; a type without a label has Status. It shows the head's marks top to bottom at the head's size, joined by a line, each with its name, its actions as quiet buttons on the name's line, and when and by whom below at full width: online or offline with the main version's and, while online, Take offline, and while there is one the draft with its own, Discard and Compare. The [status notes](application.md#status-notes-and-publish-options) follow, then the user's unsaved edits while they exist, with Discard… and the conflict notice; while there are none, a line says that edits are kept automatically for the user alone. Below come the listing switch, which acts at once, and the [history](#history-in-the-editor). Taking a node offline asks nothing, with a draft too, which becomes its main version. Discarding the draft asks first, [node/discard](../panel/views/node/discard.php), only while the user holds unsaved edits, as it offers to keep them, and the buttons drop their ellipsis while it does not; discarding the unsaved edits themselves always asks, as the history does not keep them. A question opens at the button that asks it, the menu's button for an item of a menu.
- Between saves, [status.js](../panel/src/behaviors/status.js) moves the user's mark through states the server never sees, showing the unsaved line in the status tab while it holds something, from the events [autosave.js](../panel/src/behaviors/autosave.js) dispatches: saving while an autosave is pending or in flight, kept, or failed and retried. It enables Save and Publish to match and shows the toast a form marked `data-done-toast` names once its request succeeded, which outlives the editor the form reloads. The collapsed inspector shows the status and opens the status tab.

A save, a publication and a switch report as a [toast](panel-styles.md#toasts); a save refused with issues keeps the [validation summary](#validation-errors).

### History in the editor

The status tab ends with the node's [history](content.md#history), [node/versions](../panel/views/node/versions.php): up to five earlier versions, newest first, joined as a timeline like the status marks, each with when, by whom and the fields it changed against the state it replaced, worded as the form labels them. On an offline node the version visitors last saw stays among them while it differs from the main version, with the online mark and its label, and a discarded draft is labelled too. A quiet Compare button on each one's first line opens the history dialog at that version, compared with the current state; [loading it into the editor](#autosave) happens there.

The timeline ends in a row with a clock for its marker, which tells how many entries the history has and holds Full history…: like History… in the head's menu, it opens the whole history in a dialog, [node-history](../panel/views/node-history.php), which [versions.js](../panel/src/behaviors/versions.js) loads from `GET /node/{uid}/history` when it opens: every write, newest first and 50 at a time, as a vertical list of tabs on the same timeline as the status tab's list beside the chosen entry's detail. Its markers say what an entry is: the online mark and its label for the version online now or last online, the idle draft mark for a draft's saved state or a discarded one, a ring for a version, filled for the one that created the node, and for a status change alone a small online mark without halo, a small offline mark or a small dot. An entry is worded from its actions together, such as "Taken offline, with draft", and its cause: a restored version, a content migration, or a plugin's or site's `source`, worded by its own message `{source}:history-cause` and named as it is without one. The detail names who and when, offers the same Load, and says when its version was online as far as the events tell. An entry that can be chosen is a card, the chosen one ringed in the accent; a status change alone is a single quiet line that cannot be chosen. A discarded draft is one entry, its discard, which holds the draft's last state and says when and by whom that was saved. Where the events begin later than the node, a line below the oldest entries says that earlier status changes were not recorded. With `revision`, the dialog opens at that version's entry, however far back it lies, and with `against` at a baseline of its comparison.

The detail of an entry with a version shows how it differs from a baseline, the field names it lists at once replaced by the comparison once `GET /node/{uid}/history/{revision}/diff?against={revision}` answers, and kept, with a note, where it fails. A switch, Compared with, offers the baselines that apply: Version before, the state the entry's write replaced, which a first version lacks; Online version, the node's main version, while the node is online with a draft; and Current state, the draft or else the main version, which shows what Load would change. The chosen version is always the later state, and the baseline last chosen holds while the dialog is open, where the next entry offers it. The comparison, [node-history-diff](../panel/views/node-history-diff.php) from [Panel\Comparison](../src/Panel/Comparison.php) over the [node's comparison](content.md#comparing-states), reads like a document: each changed field a section with its label, in the form's order, fields the type no longer has after them, handle and URL paths last; a field with several locales by each one that changed. Short values read old → new as the editor words them, an option by its label, a date in the panel's language; texts with their removed and added words; rich text by paragraph, unchanged ones collapsed to a count and a change of formatting named; images by their thumbnails and other items by name or title, with per-use values that changed as lines; block and entry rows by their type, changed, added, removed or moved, a changed row with its own changed fields, and a change on the grid as a changed position. A site's or plugin's own field class reads as its text output, old → new. Removed text is struck through and added text underlined, both `<del>` and `<ins>` with hidden words that say so to screen readers; loading is announced politely. Compare beside the draft in the status tab opens the dialog at the draft compared with the online version.

Toasts lead into the dialog with their [action](panel-styles.md#toasts): taking a node with a draft offline says that the draft is now its version and offers Last online version; discarding a draft offers Discarded draft; publishing offers Previous version, where it replaced one. Any element marked `data-history-open` with the dialog's address opens it, and `openHistory()` of versions.js does from a script.

A collection's create links open a dialog instead of the whole editor: [create.js](../panel/src/behaviors/create.js) loads `GET /node/create/{type}/dialog`, which asks only for the type's required fields and says what creating means: an entry offline and saved directly until published, or a saved record. The dialog's form takes the editor form's id, so the save transport, the submit guard and the validation display work as in the editor, and Enter creates the entry. A valid submission answers with `HX-Location` to the new node's editor; the links keep their address, so opening one in a new tab, or from an embedding application, shows the full create form.

## Save response

The current save path leaves the form mounted and returns out-of-band updates for status, errors, publication, working-copy state, and preview. Replacing the form would lose unsaved client state. The coupled payload and targets live in [Editor](../src/Controller/Panel/Editor.php), [editor-save.php](../panel/views/editor-save.php), and the [save tests](../tests/End2End/PanelEditorSaveTest.php), not a second list of IDs here.

This is an internal boundary, not a plugin action-slot API. Changes to it need corresponding consumer updates rather than an assumption that the current IDs are permanent.

## Working copies

See [working copies](content.md#working-copies) for live/draft semantics and the Store API. The editor saves, previews, publishes, and discards through those transitions; a save sends `apply=publish` to publish the latest state. Taking the node offline and the listing switch are not part of the editor form: they belong to a form of their own, `#node-editor-visibility`, which takes the node offline with `offline=1` and which [visibility.js](../panel/src/behaviors/visibility.js) submits to `POST /node/{uid}/visibility` on every change of the switch. The response renders the status and the head's actions again out of band and adds a [toast](panel-styles.md#toasts) saying what changed.

## Autosave

While an existing node is edited, [autosave.js](../panel/src/behaviors/autosave.js) sends the form to `POST /node/{uid}/autosave` two seconds after the last edit, and at least every 15 seconds while editing goes on, and once more when the tab is hidden or the page goes. The server keeps the edits as the user's row in `edits`, in the shapes of a working copy but neither validated nor live, so an autosave records no event, rebuilds no index and fires no webhook; edits that leave the node as stored drop the row. Saving and discarding drop it too, and starting a new autosave prunes rows untouched for 14 days. Content migrations rewrite `edits` with the revisions.

Saving, discarding and loading a version replace the user's row, so an autosave must not arrive after them. A form's request in the editor waits for the autosave on its way, at most five seconds, and no new autosave goes out before the request is answered, except the last one of a page that goes.

When the user opens a node they hold an autosave for, the editor shows it without asking, with a mark on every field, setting and inspector tab whose value it changes; a save removes the marks. Discarding the user's own edits in the status tab posts to `POST /node/{uid}/autosave/discard` and loads the stored state again. Discarding the draft drops the user's edits too unless they untick that in its question; kept, they still hold the draft's changes. A request from a form marked `data-autosave-drop`, as both discard forms are while they drop the edits, drops the pending edits instead of sending them on the way out. The browser's own prompt on leaving the page only shows while edits are not autosaved yet; leaving inside the panel asks only where the editor keeps no autosave or the last attempt failed, since the pending edits go out on the way. New nodes and embedded editors keep no autosave.

An autosave keeps the base it started from, the [revision](content.md#history) the editor showed: the draft's, or the main version's without a draft. The editor sends that base with every save. Edits whose base is not the working revision, because someone saved meanwhile, are a conflict, and so are edits that lost their base, which the editor sends as `none`: the status shows it, a banner above the fields names who saved and when, and a save is refused with the edits kept until the user saves anyway (`force`) or discards them. Publishing such edits is refused either way. The banner's Show differences opens what saving anyway would change: `GET /node/{uid}/autosave/diff` compares the working state with the edits the server keeps, worded and marked like the history's comparison, and [edits-diff.js](../panel/src/behaviors/edits-diff.js) sends pending edits there first. Listing, moving or locking a node, and publishing it or taking it offline without a draft, writes no revision, so it leaves open edits current. Discarding the draft moves the edits its user keeps onto the main version; other users' edits from the dropped draft become a conflict.

Loading an earlier version from the history dialog, `POST /node/{uid}/history/{revision}/load`, stores the revision's content, handle and paths as the user's edits, based on the working revision, as an autosave of them would; it needs the type's `change` permission and refuses a locked node. The editor opens again and shows them like any other autosave, marked, with a toast that names the version and says it is not saved yet; a version equal to the working state loads nothing. Saving validates them as usual, and discarding them undoes the load. While the user holds unsaved edits, which loading replaces, Load asks first; its form carries `data-autosave-drop`. A loaded version that is saved is recorded as an ordinary save of its user.

The preview, `POST /node/{uid}/preview`, keeps the form as the user's autosave without saving it and opens the working state with that autosave on top: `/preview/{uid}` puts the signed-in user's autosave on top, and a headless frontend's [preview token](api.md#previews) names the user whose autosave to show.

## Validation errors

Failed saves preserve the mounted form. Messages are in the panel language: [Validators](../src/Validation/Validators.php) translates Sire's own messages, and Cosray's rules translate theirs. The save response lists the issues in the `#editor-errors` summary, each with its Sire path and code:

```html
<button
	type="button"
	data-error-path='["content","title","value","en"]'
	data-error-code="rule.required"
>
	Title (English) is required
</button>
```

[errors.js](../panel/src/behaviors/errors.js) resolves paths to form controls, falling back to containing element hosts for nested values, and groups the issues per field. The summary shows one jump chip per field, and the editor head a problem count whose menu lists the same fields. Each is named by its label, led by those of the fields it sits in and, inside a block or list item, by that row's place and type, as in "Sections › Block 2 (Heading) › Heading text"; a split counts as its parts, the names follow rows that move, and a removed row takes its problems along. A block that holds a problem has a red frame. A missing value (`missing`, `null`, `rule.required`) asks the user to fill in or choose a value at the field, without repeating its label; other issues show their message there. Issues without a resolvable path stay as text in the summary. While the node is online, the summary adds that the online version stays as it is. After the save, focus goes to the first field when it is in view, otherwise to the summary.

A jump reveals hidden targets by switching locale, opening the relevant inspector/tab/dialog, or expanding an entry. Editing a field closes its problem in the summary, the head, and at the field; a required native control counts as fixed only once it holds a value, and opens again on blur when emptied. When every reported field has been edited, the summary says so; nothing is validated in the browser, so only the next save confirms it.

Current styling hooks include `.cms-field[data-invalid='true']`, `.cms-field-error`, and `.has-error`. Native controls receive `aria-invalid` and the messages through `aria-describedby`. An element control receives the ids of its field's messages as `errorIds` (see [the element contract](#the-element-contract)); focusing its host focuses the control's first text entry, else its first button.

## Blocks

[Blocks](blocks.md) documents types, translation, stored shape, form names, and frontend output. The editor shares the repeater machinery with Entries and adds layout, duplication, and a type catalog. Duplication copies live values, not the original server payload, while assigning a fresh UID; media duplication copies references, not files.

The current canvas is an editing surface rather than a rendering of the site. Its controls can use a content-first presentation through `field.presentation = 'block'` and a settings slot, described below. Layout changes update hidden form inputs; the dialog and resize handles apply the same bounds. See [keyboard alternatives](panel-keyboard.md#block-controls).

A press anywhere on a block's empty area puts the caret at the end of its text, as does a press on one of its edges that resizes nothing; a split's own area and the seams between its parts are not a part's. A blank rich text shows its field's placeholder on its empty line; the built-in Text block shows "Write…".

On a multi-column field every block sits at its stored position. Dragging a block by its grip lifts it out of the grid: it follows the pointer, a sunken slot of its size shows where it lands, and the blocks it would push move to where they would end up. The cell under the pointer is where the grabbed cell lands; dropping onto other blocks pushes them down below it, keeping their order, and the pointer on the line between two rows opens a new row there instead, moving everything below down as a whole. Near the top or bottom edge of the scrolling pane the drag scrolls it. Escape puts everything back. Resizing grows a block sideways only into free cells, up to the grid's edge; the start edge moves the block's first column and keeps its end, and a taller block pushes the blocks below it down. Rows no block covers any more are removed, and the form always submits the rows in reading order. Every change of positions animates from where the blocks were, unless the system asks for reduced motion.

The canvas shows its empty cells as ghost blocks: dotted boxes that each appear while the pointer is over their own cells or when they take focus. Clicking a ghost inserts a block that fills that gap exactly, so no other block moves. A field with one block type stamps it at once; otherwise the field's picker opens inside the gap, or beside it when the gap is too small, and the type chosen there or from the catalog lands in the gap. Gaps narrower than the field's minimum width get no ghost. A block added from a row's inserter or duplicated lands in new rows next to that row; the add bar adds below everything.

A block of a multi-column field splits into parts, side by side or stacked, from its action menu: "Split into columns" or "Split into rows" on a block of the grid, "Split" on a part, in its split's direction. A split halves the clicked block — the first one puts a split in the block's place with the block as its first part — and the new part's type comes from the field's picker, opened at the menu's trigger, or is the field's one type. The entries are disabled where there is no room: halves narrower than the field's minimum, or a split taller than six rows. The canvas shows a split as one bordered block with dashed seams between its parts: the split's tools sit at its top end corner as a block's do, each part's inside its bottom end corner. Blocks move between the grid and a split as they are, so an element control keeps its edits. Removing a part hands its space to its neighbour, the previous one or the next for the first, and a split left with one part turns back into that block with the split's layout. A split's parts follow its width in proportion and its height; a part's width trades with its neighbour through its settings, its grip or the seam between them, and a stacked part's rows set the split's height, which has no edge of its own. A split's row submits no type and its parts under `[blocks][j]` ([form names](blocks.md#editor-form-names)).

"Change block type", in a block's or a part's action menu when the field has more than one type, replaces the block with a fresh one of the type picked from the field's picker, opened at the menu's trigger. The new block takes the old one's position and size, or its place in the list or split, and its settings (class and ID); its content does not carry over. A block holding any content asks for confirmation first: a typed value that differs from a fresh block's, or text or files in an element control. Picking the block's own type changes nothing.

Layout preview posts the current form without saving or validating, renders the selected field through its block types, and displays it with the reference stylesheet. It does not include site-specific fonts or styles. The preview iframe uses `sandbox="allow-same-origin"` without script permission; that restriction matters even though block output can contain trusted embed markup. Browser-side YouTube thumbnail replacement also contacts YouTube's image host. See [Editor](../src/Controller/Panel/Editor.php) and the panel behaviors for endpoint and preset details.

## Element controls

A field can select a one-off element with `Control::element('acme-picker', 'acme-shop/picker.js')`, or use `Control::named('acme-map')` registered by a plugin:

```php
$cms->control('acme-map', 'acme-map-picker', 'map.js');
```

Named controls resolve server-side; later registrations replace earlier ones, including built-ins. Hand-written ES modules are sufficient; cosray's own controls need neither a framework nor a build step.

### Module values

| Form | Resolution |
| --- | --- |
| `{pluginId}/{file}` | Plugin asset directory, served under the panel revision; Registrar prefixes its ID automatically |
| `cosray:{entry}` | Built-in panel element from `panel/src/elements/` |
| `https?://...` | Used as supplied |

Modules load once through dynamic `import()` and register their element at module evaluation. Registration should tolerate a definition already existing.

### The element contract

The [host](../panel/src/lib/host.js) assigns JavaScript properties, not attributes:

| Property | Meaning |
| --- | --- |
| `value` | Full stored value shape, usually a locale map |
| `meta` | Field metadata when present |
| `field` | Field properties; `label` names the control, `descriptionId`, when the field has a description, is the id to reference with `aria-describedby`, `immutable` signals read-only, `presentation: 'block'` requests the current content-first block presentation |
| `node` | Owner node UID, or an empty string during creation |
| `locale` | Selected editing locale; neutral controls still use `zxx` |
| `locales` | `{default, all: [{id, title, fallback?}]}` |
| `errorIds` | Ids of the editor's error messages for the field, empty while it has none. Set `aria-invalid="true"` while there are any on the part that carries `field.label`, and add them to its `aria-describedby` after `field.descriptionId`, as the built-in controls do with [`applyControlAria()`](../panel/src/lib/control.js) |
| `assets` | Catalog metadata keyed by asset UID, for resolving previews from `{uid, meta?}` values |
| `settings` | Optional external host for secondary controls, currently a block settings slot |

Values, locale properties and `errorIds` can be reassigned; handle repeated assignments idempotently. A settings slot is assigned once by the current host; without one, secondary UI remains inline.

Report user edits using the full new value and optional meta:

```js
this.dispatchEvent(
	new CustomEvent("cosray-change", {
		detail: { value, meta },
		bubbles: true,
		composed: true,
	}),
);
```

Do not emit edits merely in response to host assignments: that creates feedback loops and can turn display-only changes into saved values. Read-only elements should retain usable reading/selection without offering mutation actions.

## Conditional fields

```php
#[When('multiDay')]
public Date $endDate;
```

`#[When]` supports truthiness, equality, membership, and explicit operators; see [Schema\When](../src/Schema/When.php) and the shared [condition fixtures](../contract/conditions.json).

Inactive controls are hidden without clearing their stored values. Reads present an inactive field as empty; `Field::stored()` bypasses that behavior. Editor condition sources currently need primitive, non-translated fields, and conditions are not emitted inside typed rows. `#[Required]` still validates on the server while a field is inactive, despite browser required state being suspended. These are current limitations, not restrictions on future scoped conditions.

## The window.Cosray bridge

The [bridge](../panel/src/lib/bridge.js) exposes versioned services to element controls:

- `version`: currently `1`; check it before relying on the interface.
- `system()`: panel locale, content locales, paths, upload settings, the session's `csrfToken`, and related runtime metadata. `library` is `false` in an [embedded editor](api.md#embedded-editing) that may not browse the media library: a control then offers uploads only. `pages` is `false` in one whose links may not go to pages. Send the token as `X-CSRF-Token` with requests other than `GET` (see [CSRF protection](application.md#csrf-protection)).
- `upload(type, file)`: uploads to the asset pool with the session CSRF token.
- `modal.open(render, options?)`: mounts content and returns a `close()` handle.
- `toast.success(message)` and `toast.error(message)`: the panel's [toasts](panel-styles.md#toasts).

Upload results include catalog identity and preview information; persist `{uid}` in the value, not the whole response. The bridge is installed from system payloads, so elements mounted outside a configured panel screen need to handle its absence.

### Modal controls

`modal.open()` supplies an empty host in a native dialog. Its renderer may return a cleanup function, run once on closure including navigation or owner removal. Options include `hideClose`, `label`, `size` (`compact`, `wide` or `stage`, which also takes its height from the viewport), and `owner`. Supply an owner for asynchronous callers or controls whose removal is independent of the screen.

Escape and a gesture starting and ending on the backdrop dismiss the dialog; `hideClose` hides only the close button. Dismissal cancels confirmations. Nested dialogs return focus to the underlying dialog; a renderer failure must not leave a modal host behind. Close before an action that focuses new content so restoration cannot override it.

Current internal parts are `.cms-modal-header`, `.cms-modal-title`, `.cms-modal-body`, and `.cms-modal-footer`; `data-dialog-focus` selects initial focus. They are shared markup, not an additional plugin slot API. Server-rendered settings stay inside their editor form and retain live values on closure; media metadata dialogs keep their own draft and Apply/Cancel behavior. An image's details dialog, the only place its per-use texts, focal point and crop are edited, holds one draft per image of a gallery and applies them together, including a replaced image.

[dialogs.js](../panel/src/lib/dialogs.js) and the [action-menu behavior](panel-styles.md#action-menus) coordinate focus and ownership. The panel's own questions, `hx-confirm` and the unsaved-changes guard included, use the same dialogs; see [Dialogs](panel-styles.md#dialogs). Only `beforeunload`, for closing or reloading the tab and leaving the panel, still shows the browser's own prompt, which a page cannot replace; with [autosave](#autosave), only while edits are not kept yet.
